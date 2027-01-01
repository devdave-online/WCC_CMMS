<?php
/**
 * Vendors: the one delete the vendors page and REST v1 share (2026-10-21).
 *
 * Both used to run a bare DELETE: unaudited; for a vendor with purchase orders the foreign key refused it, which the
 * page showed as its error page (REST mapped it to a 409); and REST said "deleted" for an id that did not exist. A
 * vendor's parts and machines point at it without a foreign key, so deleting it left them pointing at nothing. Since
 * OP-90 (David, 2026-10-21) that is refused too, naming how many, the way purchase orders already were: give them
 * another vendor first (the Spare parts page's batch bar moves many at once). Retired machines are not counted -
 * nothing lists them, so nothing could move them; the audit row records how many were left. Auto-reorder still
 * reports a part whose vendor is gone (inc/reorder.php) instead of failing in silence.
 *
 *   wcc_vendor_delete($pdo, $id, $how)   ['ok' => bool, 'code' => int, 'message' => string]
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';

/** @return array{ok:bool, code:int, message:string} */
function wcc_vendor_delete(PDO $pdo, int $id, string $how): array
{
    $st = $pdo->prepare('SELECT vendor_id, vendor_name, vendor_type FROM vendors_suppliers WHERE vendor_id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'code' => 404, 'message' => __('vendor.delete.gone')];
    }
    $count = static function (string $sql) use ($pdo, $id): int { $c = $pdo->prepare($sql); $c->execute([$id]); return (int)$c->fetchColumn(); };
    $orders = $count('SELECT COUNT(*) FROM purchase_orders WHERE vendor_id = ?');
    if ($orders > 0) {
        return ['ok' => false, 'code' => 409, 'message' => __n('vendor.delete.has_orders', $orders, ['n' => $orders])];
    }
    $parts = $count('SELECT COUNT(*) FROM inventory_parts WHERE primary_vendor_id = ?');
    $machines = $count('SELECT COUNT(*) FROM equipment WHERE vendor_id = ? AND deleted_at IS NULL');
    if ($parts + $machines > 0) {
        return ['ok' => false, 'code' => 409, 'message' => __('vendor.delete.in_use', ['parts' => $parts, 'machines' => $machines])];
    }
    $retired = $count('SELECT COUNT(*) FROM equipment WHERE vendor_id = ? AND deleted_at IS NOT NULL');
    try {
        $pdo->prepare('DELETE FROM vendors_suppliers WHERE vendor_id = ?')->execute([$id]);
    } catch (PDOException $e) {
        /* 1451 only: an order written between the count and the delete. Any other failure is logged, not shown. */
        if ((int)($e->errorInfo[1] ?? 0) === 1451) {
            return ['ok' => false, 'code' => 409, 'message' => __n('vendor.delete.has_orders', 1, ['n' => 1])];
        }
        error_log('[WCC vendors] delete of vendor ' . $id . ' failed: ' . $e->getMessage());
        return ['ok' => false, 'code' => 500, 'message' => __('vendor.delete.failed')];
    }
    wcc_audit_log('vendor.delete', 'vendors_suppliers', (string)$id, $row,
        ['retired_machines_left_without_vendor' => $retired], $how);
    return ['ok' => true, 'code' => 200, 'message' => ''];
}
