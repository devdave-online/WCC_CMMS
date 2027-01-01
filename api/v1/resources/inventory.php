<?php
/**
 * Inventory Resource Handler
 *
 * Writes follow the Parts page (_logi/setup_vault_parts.php), all behind manage_inventory (DR-01, David 2026-10-22:
 * parts belong to whoever manages inventory - Admin and Storekeeper by default), all through inc/parts_rules.php:
 *   POST    registers a part: wcc_part_register() - code (unique, 409 when taken) and name required, whole numbers of
 *           0 or more, a price with two decimals, the plant currency or an active one; audited as inventory.create.
 *   PUT     part_name, cost_per_unit, currency, minimum_threshold: wcc_part_update(), audited, a raised minimum runs
 *           the reorder check (reorder_po); and/or a stock-count adjustment: stock_level plus a mandatory reason -
 *           never below zero, an inventory_ledger row, an audit row, the reorder check after a decrease, and
 *           refused (409) while the part is in an open stock count.
 *   DELETE  retires the part (lifecycle_status 'Obsolete'), as the Parts page does, and audits it. A hard DELETE
 *           was a 500 for any part with ledger or PO history and left BOM lines pointing at nothing.
 */

/**
 * A whole number in [0, 2147483647] (int(11) columns), or null. Booleans are not numbers here,
 * although filter_var() would read true as 1.
 */
function api_v1_inventory_count($value): ?int
{
    if (is_bool($value) || is_array($value) || $value === null) {
        return null;
    }
    $n = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
    return $n === false ? null : $n;
}

function handle_inventory($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            require_api_perm('view_inventory');
            if ($id) {
                $stmt = $pdo->prepare("SELECT * FROM inventory_parts WHERE part_id = ?");
                $stmt->execute([$id]);
                $item = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$item) api_error('Part not found', 404);
                api_response(true, $item);
            } else {
                list($page, $per_page, $offset) = get_pagination();
                $search = $_GET['search'] ?? '';
                $sql = "SELECT * FROM inventory_parts WHERE 1=1";
                $params = [];
                if ($search) {
                    $sql .= " AND (part_name LIKE ? OR internal_code LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                $sql .= " ORDER BY part_name LIMIT ? OFFSET ?";
                $params[] = $per_page;
                $params[] = $offset;
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $meta = ['page' => $page, 'per_page' => $per_page, 'returned' => count($items)];
                api_response(true, $items, '', 200, $meta);
            }
            break;

        case 'POST':
            /* DR-01 (David 2026-10-22): parts belong to manage_inventory, on the web page and here alike; one registration
               (inc/parts_rules.php wcc_part_register) - checked, audited as inventory.create. */
            require_api_perm('manage_inventory');
            if (!is_array($input)) {
                api_error('A JSON object body is required', 400);
            }
            require_once __DIR__ . '/../../../inc/parts_rules.php';
            $reg = wcc_part_register($pdo, $input, ' (REST v1)');
            if ($reg['duplicate']) {
                api_error('internal_code already exists', 409);
            }
            if (!$reg['ok']) {
                $bad = [];
                foreach ($reg['errors'] as $col => $why) { $bad[] = $col . ' (' . $why . ')'; }
                api_error('Refused: ' . implode(', ', $bad) . '. part_name and internal_code (50) are required; stock_level and '
                    . 'minimum_threshold whole numbers of 0 or more; cost_per_unit 0 or more with two decimals; currency the plant '
                    . 'currency or an active one.', 422);
            }
            api_response(true, ['part_id' => $reg['part_id']], 'Part created', 201);
            break;

        case 'PUT':
            require_api_perm('manage_inventory');
            if (!$id || !ctype_digit((string)$id)) api_error('Part ID required');
            if (!is_array($input)) {
                api_error('A JSON object body is required', 400);
            }
            /* DR-01 (David 2026-10-22: "Editable, audited"): name, price, currency and minimum change as on the Parts page
               (inc/parts_rules.php wcc_part_update - checked, audited, a raised minimum runs the reorder check); the stock
               changes only with a reason, on the inventory ledger. */
            $partFields = ['part_name', 'cost_per_unit', 'currency', 'minimum_threshold'];
            foreach (array_keys($input) as $field) {
                if (!in_array($field, $partFields, true) && $field !== 'stock_level' && $field !== 'reason') {
                    api_error("'$field' cannot be changed through the API. Editable: part_name, cost_per_unit, currency, "
                        . "minimum_threshold, and stock_level with a reason.", 422);
                }
            }
            $fieldIn = array_intersect_key($input, array_flip($partFields));
            $fieldsChanged = [];
            $fieldReorder = null;
            if ($fieldIn !== []) {
                require_once __DIR__ . '/../../../inc/parts_rules.php';
                $upd = wcc_part_update($pdo, (int)$id, $fieldIn, ' (REST v1)');
                if ($upd['gone']) {
                    api_error('Part not found, or retired', 404);
                }
                if (!$upd['ok']) {
                    $bad = [];
                    foreach ($upd['errors'] as $col => $why) { $bad[] = $col . ' (' . $why . ')'; }
                    api_error('Refused: ' . implode(', ', $bad), 422);
                }
                $fieldsChanged = $upd['changed'];
                $fieldReorder = $upd['reorder'] ?? null;
            }
            if (!array_key_exists('stock_level', $input)) {
                if ($fieldIn === []) {
                    api_error('Nothing to change: send part_name, cost_per_unit, currency or minimum_threshold, or stock_level with a reason', 422);
                }
                api_response(true, ['part_id' => (int)$id, 'changed' => $fieldsChanged, 'reorder_po' => $fieldReorder],
                    $fieldsChanged === [] ? 'Nothing changed' : 'Part updated');
            }
            $newStock = api_v1_inventory_count($input['stock_level']);
            if ($newStock === null) {
                // Every UI stock movement floors at zero (GREATEST(stock_level - ?, 0)).
                api_error('stock_level must be a whole number of 0 or more', 422);
            }
            $reason = $input['reason'] ?? null;
            if (!is_string($reason) || trim($reason) === '') {
                api_error('reason is required: say why the count changed (it is kept on the inventory ledger)', 422);
            }
            $reason = trim($reason);
            if (mb_strlen($reason) > 255) {
                api_error('reason is limited to 255 characters', 422);
            }
            // The UI's closest stock write, receipt, is blocked in the public demo ('Receiving stock').
            require_once __DIR__ . '/../../../inc/demo_mode.php';
            if (wcc_demo_mode()) {
                api_error('Stock adjustments are disabled in the public demo.', 403);
            }

            $partId = (int)$id;
            $actor = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
            /* DR-07 A12 (David, 2026-10-21: "owner: count approval"): while the part is in an open stock count, the count
               owns its correction. An adjustment here, then the count's approval, applied the same difference twice. */
            require_once __DIR__ . '/../../../inc/inventory_checks.php';
            invc_expire_due($pdo);   /* a check whose window is over no longer holds the part */
            $inCount = invc_open_check_for($pdo, 'parts', $partId);
            if ($inCount !== null) {
                api_error('This part is in open stock count #' . $inCount . ': the count and its approval correct the stock. Adjust it after that count is closed.', 409);
            }
            $pdo->beginTransaction();
            try {
                // Locked read: the ledger row must carry the delta from the stock this write replaces,
                // not from a value another movement has changed in between.
                $cur = $pdo->prepare('SELECT stock_level FROM inventory_parts WHERE part_id = ? FOR UPDATE');
                $cur->execute([$partId]);
                $oldStock = $cur->fetchColumn();
                if ($oldStock === false) {
                    $pdo->rollBack();
                    api_error('Part not found', 404);
                }
                $oldStock = (int)$oldStock;
                if ($oldStock === $newStock) {
                    $pdo->rollBack();
                    api_response(true, ['part_id' => $partId, 'stock_level' => $newStock, 'change_qty' => 0, 'reorder_po' => null],
                        'Stock level unchanged - nothing recorded');
                }
                $delta = $newStock - $oldStock;
                $pdo->prepare('UPDATE inventory_parts SET stock_level = ? WHERE part_id = ?')->execute([$newStock, $partId]);
                // reason stays the code 'adjustment' (labelled "Adjustment (API)" on the Inventory Audit page,
                // lang inv.reason.adjustment); the caller's free text goes to notes, which that page searches.
                $pdo->prepare("INSERT INTO inventory_ledger (part_id, change_qty, reason, reference_type, reference_id, notes, actor_user_id) VALUES (?, ?, 'adjustment', 'api', ?, ?, ?)")
                    ->execute([$partId, $delta, (string)$partId, $reason, $actor]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('inventory.adjust', 'inventory_parts', (string)$partId,
                ['stock_level' => $oldStock], ['stock_level' => $newStock, 'qty' => $delta], 'REST v1 adjustment: ' . $reason);
            // After the commit: wcc_check_and_reorder() opens its own transaction. Same call, same guards
            // (auto_reorder flag, Active, at/below minimum, no open order) as every UI consumption path.
            $reorderPo = null;
            if ($delta < 0) {
                require_once __DIR__ . '/../../../inc/reorder.php';
                $reorderPo = wcc_check_and_reorder($pdo, $partId, $actor);
            }
            api_response(true, ['part_id' => $partId, 'stock_level' => $newStock, 'change_qty' => $delta, 'reorder_po' => $reorderPo],
                'Inventory item updated');
            break;

        case 'DELETE':
            // The UI never deletes a part; it retires one (the Parts page, manage_inventory since DR-01). deleted_at is
            // NOT set: no page or query reads inventory_parts.deleted_at, so a part marked that way would look untouched
            // everywhere and could not be restored from the UI.
            require_api_perm('manage_inventory');
            if (!$id || !ctype_digit((string)$id)) api_error('Part ID required');
            $partId = (int)$id;
            $cur = $pdo->prepare('SELECT lifecycle_status FROM inventory_parts WHERE part_id = ?');
            $cur->execute([$partId]);
            $row = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$row) api_error('Part not found', 404);
            if ($row['lifecycle_status'] === 'Obsolete') {
                api_response(true, ['part_id' => $partId, 'lifecycle_status' => 'Obsolete'], 'Part is already retired (Obsolete) - nothing changed');
            }
            $upd = $pdo->prepare("UPDATE inventory_parts SET lifecycle_status = 'Obsolete'
                                  WHERE part_id = ? AND (lifecycle_status IS NULL OR lifecycle_status <> 'Obsolete')");
            $upd->execute([$partId]);
            if ($upd->rowCount() === 1) {
                require_once __DIR__ . '/../../../inc/audit.php';
                wcc_audit_log('inventory.retire', 'inventory_parts', (string)$partId,
                    ['lifecycle_status' => $row['lifecycle_status']], ['lifecycle_status' => 'Obsolete'],
                    'REST v1 DELETE: retired, not deleted');
            }
            api_response(true, ['part_id' => $partId, 'lifecycle_status' => 'Obsolete'],
                'Part retired (lifecycle_status Obsolete). Parts are not deleted: its ledger, order lines and BOM lines '
                . 'keep pointing at it. Restore it from Admin Panel > Inventory Health.');
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
