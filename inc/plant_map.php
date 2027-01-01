<?php
/**
 * Plant map (OP-113): workshops, their lines and the machines on them, as one tree to read.
 *
 * Where a machine stands: a machine with a line is in that line's workshop, whatever workshop its own record names - the
 * Line-Equipment Audit page is where the two are compared. A line or workshop that no longer exists counts as none.
 * Empty line slots (placeholders) and retired machines are not in the tree.
 */
require_once __DIR__ . '/db.php';

/** Machines with a live ticket. A ticket a machine check
 *  raised is about the register, not a fault (the same rule as wcc_kpi_available_now()). @return array<int,int> bit 1 open, bit 2 on hold */
function wcc_plant_map_tickets(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query("SELECT t.equip_id, t.status FROM active_tickets t
                           WHERE t.equip_id IS NOT NULL AND t.status IN ('OPEN', 'ESCALATED', 'PENDING', 'HOLD')
                             AND NOT EXISTS (SELECT 1 FROM inventory_check_items ici WHERE ici.ticket_id = t.ticket_id)
                           GROUP BY t.equip_id, t.status") as $r) {
        $id = (int)$r['equip_id'];
        $out[$id] = ($out[$id] ?? 0) | ($r['status'] === 'HOLD' ? 2 : 1);
    }
    return $out;
}

/**
 * The whole tree, short enough to send at once: 5,000 machines are read with four queries and grouped here.
 * A machine is a list, not an object, to keep the answer small: [equip_id, name, code, type, state], state = the sum of
 * 1 open ticket, 2 ticket on hold, 4 out of use.
 *
 * @return array{workshops:list<array{id:int,name:string,location:string,lines:list<array{id:int,name:string,machines:list<array{int,string,string,string,int}>}>,machines:list<array{int,string,string,string,int}>}>,machines:list<array{int,string,string,string,int}>,tickets:bool}
 */
function wcc_plant_map(PDO $pdo, bool $withTickets): array
{
    $tickets = $withTickets ? wcc_plant_map_tickets($pdo) : [];
    $workshops = [];
    foreach ($pdo->query('SELECT workshop_id, name, location FROM workshops ORDER BY display_order, name, workshop_id') as $w) {
        $workshops[(int)$w['workshop_id']] = ['id' => (int)$w['workshop_id'], 'name' => (string)$w['name'],
                                              'location' => (string)($w['location'] ?? ''), 'lines' => [], 'machines' => []];
    }
    $lineAt = [];   /* line => [workshop, position]; a line whose workshop is gone is left out, its machines then stand where their own record says */
    $lines = $pdo->query('SELECT line_id, workshop_id, name FROM production_lines ORDER BY CAST(sub_segment_id AS UNSIGNED), line_id');
    foreach ($lines as $l) {
        $ws = (int)$l['workshop_id'];
        if (!isset($workshops[$ws])) {
            continue;
        }
        $lineAt[(int)$l['line_id']] = [$ws, count($workshops[$ws]['lines'])];
        $workshops[$ws]['lines'][] = ['id' => (int)$l['line_id'], 'name' => (string)$l['name'], 'machines' => []];
    }

    $rows = $pdo->query('SELECT equip_id, equip_name, asset_uuid, equipment_type, is_active, workshop_id, line_id FROM equipment
                          WHERE deleted_at IS NULL AND is_placeholder = 0')->fetchAll(PDO::FETCH_ASSOC);
    usort($rows, static fn(array $a, array $b): int => strnatcasecmp((string)$a['equip_name'], (string)$b['equip_name']) ?: (int)$a['equip_id'] <=> (int)$b['equip_id']);
    $none = [];
    foreach ($rows as $r) {
        $id = (int)$r['equip_id'];
        $m = [$id, (string)$r['equip_name'], (string)($r['asset_uuid'] ?? ''), (string)($r['equipment_type'] ?? ''),
              ($tickets[$id] ?? 0) + ((int)$r['is_active'] === 1 ? 0 : 4)];
        $at = $lineAt[(int)$r['line_id']] ?? null;
        if ($at !== null) {
            $workshops[$at[0]]['lines'][$at[1]]['machines'][] = $m;
        } elseif (isset($workshops[(int)$r['workshop_id']])) {
            $workshops[(int)$r['workshop_id']]['machines'][] = $m;
        } else {
            $none[] = $m;
        }
    }
    return ['workshops' => array_values($workshops), 'machines' => $none, 'tickets' => $withTickets];
}
