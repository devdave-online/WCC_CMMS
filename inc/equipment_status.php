<?php
/**
 * OP-98 A (David 2026-11-04): "keep a status history, so each period uses the state the machine had then".
 *
 * equipment.is_active is the machine's Active / Production Ready box: 1 is ONLINE, anything else OFFLINE (the vault's own
 * reading). equipment_status_history (migration 0092) keeps every change of in_service - the box ticked and the machine not
 * retired - on the database clock; wcc_kpi_in_service() in inc/kpi.php reads it, so a period counts the state the machine had
 * then. _audit/verify_kpi_status_history.php fails a file that writes the flag or deleted_at without calling this.
 *
 *   wcc_equipment_status_note($pdo, $equipId, $source)
 *
 * Call it after the write, in the same transaction. The state comes from the row, so a caller cannot report a wrong one, and a
 * save that changed nothing adds no row. A placeholder is no machine and has no history.
 */
function wcc_equipment_status_note(PDO $pdo, int $equipId, string $source): void
{
    $pdo->prepare("INSERT INTO equipment_status_history (equip_id, in_service, source)
                   SELECT e.equip_id, (COALESCE(e.is_active, 0) = 1 AND e.deleted_at IS NULL), ?
                     FROM equipment e
                    WHERE e.equip_id = ? AND e.is_placeholder = 0
                      AND (COALESCE(e.is_active, 0) = 1 AND e.deleted_at IS NULL) <> COALESCE(
                          (SELECT h.in_service FROM equipment_status_history h WHERE h.equip_id = e.equip_id
                            ORDER BY h.changed_at DESC, h.history_id DESC LIMIT 1), -1)")
        ->execute([$source, $equipId]);
}
