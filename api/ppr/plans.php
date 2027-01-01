<?php
/**
 * Shift production plans (plan qty per line for a business date + shift).
 * GET  ?businessDate=&shiftId=  → { plans: [{ lineId, planQuantity, ... }] }
 * POST { businessDate, shiftId, plans: [{ lineId, planQuantity, productId, notes }] }
 */
require_once __DIR__ . '/db.php';

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $viewer = ppr_require_perm('ppr.view');
        $businessDate = trim((string)($_GET['businessDate'] ?? date('Y-m-d')));
        $shiftId = trim((string)($_GET['shiftId'] ?? ''));
        if ($shiftId === '') ppr_err('shiftId required');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate)) ppr_err('Invalid businessDate');
        $st = $pdo->prepare('SELECT * FROM ppr_shift_plans WHERE business_date = ? AND shift_id = ?');
        $st->execute([$businessDate, $shiftId]);
        $plans = [];
        foreach ($st->fetchAll() as $r) {
            $plans[] = [
                'lineId' => $r['line_id'],
                'planQuantity' => $r['plan_quantity'] !== null ? (float)$r['plan_quantity'] : null,
                'productId' => $r['product_id'],
                'notes' => $r['notes'],
                'updatedByName' => $r['updated_by_name'],
                'updatedAt' => $r['updated_at'],
            ];
        }
        ppr_ok([
            'businessDate' => $businessDate,
            'shiftId' => $shiftId,
            'plans' => $plans,
            'canEdit' => ppr_user_has_perm($viewer, 'ppr.planning') || ppr_actor_is_master($viewer),
        ]);
    }

    if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
        $actor = ppr_require_perm('ppr.planning');
        $in = ppr_json_input();
        $businessDate = trim((string)($in['businessDate'] ?? ''));
        $shiftId = trim((string)($in['shiftId'] ?? ''));
        if ($shiftId === '' || $businessDate === '') ppr_err('businessDate and shiftId required');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate)) ppr_err('Invalid businessDate');
        $sstmt = $pdo->prepare('SELECT id FROM ppr_shifts WHERE id = ?');
        $sstmt->execute([$shiftId]);
        if (!$sstmt->fetch()) ppr_err('Shift not found', 404);

        $rows = is_array($in['plans'] ?? null) ? $in['plans'] : [];
        if (!$rows) ppr_err('plans required');
        $find = $pdo->prepare('SELECT * FROM ppr_lines WHERE id = ?');
        $upsert = $pdo->prepare('INSERT INTO ppr_shift_plans
            (business_date, shift_id, line_id, plan_quantity, product_id, notes, updated_by, updated_by_name, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE
                plan_quantity = VALUES(plan_quantity),
                product_id = VALUES(product_id),
                notes = VALUES(notes),
                updated_by = VALUES(updated_by),
                updated_by_name = VALUES(updated_by_name),
                updated_at = VALUES(updated_at)');
        $delete = $pdo->prepare('DELETE FROM ppr_shift_plans WHERE business_date=? AND shift_id=? AND line_id=?');
        $now = date('c');
        $saved = 0;
        $cleared = 0;
        foreach ($rows as $p) {
            $lineId = trim((string)($p['lineId'] ?? ''));
            if ($lineId === '') continue;
            $find->execute([$lineId]);
            $line = $find->fetch();
            if (!$line) ppr_err('Line not found: ' . $lineId, 404);
            ppr_require_line_access($actor, $line);
            $qtyRaw = $p['planQuantity'] ?? null;
            $qty = ($qtyRaw === '' || $qtyRaw === null) ? null : max(0, (float)$qtyRaw);
            $productId = trim((string)($p['productId'] ?? ''));
            $notes = trim((string)($p['notes'] ?? ''));
            if ($qty === null && $productId === '' && $notes === '') {
                $delete->execute([$businessDate, $shiftId, $lineId]);
                $cleared++;
                continue;
            }
            $upsert->execute([
                $businessDate,
                $shiftId,
                $lineId,
                $qty,
                $productId !== '' ? $productId : null,
                $notes !== '' ? $notes : null,
                $actor['id'] ?? null,
                $actor['displayName'] ?? $actor['username'] ?? '',
                $now,
            ]);
            $saved++;
        }
        ppr_audit_log($pdo, [
            'action' => 'plan.save',
            'entityType' => 'shift_plan',
            'entityId' => $shiftId,
            'entityLabel' => $businessDate . ' / ' . $shiftId,
            'summary' => ($actor['username'] ?? '') . " saved {$saved} plan row(s) ({$cleared} cleared) for {$businessDate}",
            'userId' => $actor['id'] ?? null,
            'username' => $actor['username'] ?? null,
            'displayName' => $actor['displayName'] ?? null,
        ]);
        ppr_ok(['message' => 'Saved', 'saved' => $saved, 'cleared' => $cleared]);
    }

    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
