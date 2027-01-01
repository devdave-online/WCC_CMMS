<?php
/**
 * X-09 step 13: the late-entry bell (David 2026-10-22, Q6 and Q7; 2026-11-04, C: the machine's line and workshop Accountable).
 *
 * An entry the phone queued rings when it reached the server after the ticket or work order was closed, voided, completed, cancelled
 * or marked missed; or more than an hour after it was made; or when the app says it was left unsent at sign-out; or when one of its
 * parts was taken as a duplicate. It rings the machine's supervisors and whoever closed the record, never its author: the event
 * entry.late, the site's choice on the Notifications page. Tickets and work orders only: PPR and PPCL have no machine.
 *
 * ONE BELL PER PERSON PER SYNC. The phone sends one request per entry, one at a time, and the server cannot know which is the last.
 * So the first rings, and each next entry of that sync updates that person's bell in place: the count, the records, the reasons,
 * unread again. A sync is the X-Client-Sync-Id the app sends; without one, the same person on the same device within 2 minutes.
 *
 * Called from the shutdown of inc/client_actions.php, once the answer is kept. Never throws: telling people is not the entry.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/notify_events.php';
require_once __DIR__ . '/ticket_notify.php';   /* wcc_ticket_supervisors(), wcc_ticket_person_id() */

const WCC_LATE_BELL_SECS = 3600;         /* "more than 1 h late" (Q7) */
const WCC_LATE_BELL_GROUP_SECS = 120;    /* no sync id: the same person and device within this */
const WCC_LATE_BELL_RECORDS = 5;         /* records named in the bell; the rest are counted */
const WCC_LATE_BELL_WHY = [
    'after_close' => 'entry.late_why.after_close',
    'left_unsent' => 'entry.late_why.left_unsent',
    'over_hour'   => 'entry.late_why.over_hour',
    'duplicate'   => 'entry.late_why.duplicate',
];

/** Ring for this action if it is late. The action's answer is already kept. */
function wcc_client_action_late_bell(PDO $pdo, string $id): void
{
    try {
        $st = $pdo->prepare("SELECT c.*, TIMESTAMPDIFF(SECOND, c.made_at, c.received_at) AS late_secs, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS person
                               FROM client_actions c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.client_action_id = ?");
        $st->execute([$id]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a || (string)$a['kind'] === 'wo.tick' || !in_array((string)$a['entity_type'], ['ticket', 'work_order'], true) || (string)$a['entity_id'] === '') {
            return;
        }
        $why = wcc_late_bell_why($pdo, $a);
        $place = $why !== null ? wcc_late_bell_place($pdo, (string)$a['entity_type'], (string)$a['entity_id']) : null;
        if ($why === null || $place === null) {
            return;
        }
        $group = wcc_late_bell_group($pdo, $a);
        $pdo->prepare('UPDATE client_actions SET sync_id = ?, late_why = ? WHERE client_action_id = ?')->execute([$group, $why, $id]);
        $to = wcc_notify_audience($pdo, 'entry.late', [
            'supervisors' => static fn(): array => wcc_ticket_supervisors($pdo, $place['equip']),
            'closer'      => [$place['closer']],
        ], (int)$a['user_id']);
        foreach ($to as $u) {
            wcc_late_bell_ring($pdo, (int)$u, $group, (string)$a['person'], $place['record'], $why, $place['link']);
        }
    } catch (Throwable $e) {
        error_log('[WCC late bell] ' . $id . ': ' . $e->getMessage());
    }
}

/**
 * Why this entry rings, or null when it does not.
 * @param array<string,mixed> $a  the client_actions row with late_secs
 */
function wcc_late_bell_why(PDO $pdo, array $a): ?string
{
    if (in_array((string)$a['after_state'], ['closed', 'voided', 'completed', 'cancelled', 'missed'], true)) {
        return 'after_close';
    }
    if ((int)$a['left_unsent'] === 1) {
        return 'left_unsent';
    }
    if ((int)$a['late_secs'] > WCC_LATE_BELL_SECS) {
        return 'over_hour';
    }
    $dup = $pdo->prepare("SELECT 1 FROM inventory_ledger l JOIN ticket_actions t ON t.action_id = l.action_id
                           WHERE t.client_action_id = ? AND l.reason = 'ticket_consume_dup' LIMIT 1");
    $dup->execute([(string)$a['client_action_id']]);
    return $dup->fetchColumn() ? 'duplicate' : null;
}

/**
 * The machine, who closed the record (a stored name that matches no one account tells nobody) and how the bell names it.
 * @return array{equip:int, closer:?int, record:string, link:string}|null
 */
function wcc_late_bell_place(PDO $pdo, string $type, string $id): ?array
{
    if ($type === 'ticket') {
        $st = $pdo->prepare('SELECT equip_id, status, closed_by, voided_by FROM active_tickets WHERE ticket_id = ?');
        $st->execute([$id]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) {
            return null;
        }
        $status = strtoupper((string)$t['status']);
        $closer = $status === 'VOIDED' ? (string)$t['voided_by'] : ($status === 'CLOSED' ? (string)$t['closed_by'] : '');
        return ['equip' => (int)$t['equip_id'], 'closer' => wcc_ticket_person_id($pdo, $closer), 'record' => $id,
                'link' => in_array($status, ['CLOSED', 'VOIDED'], true) ? '/_rpt/history.php' : '/_maint/active_tickets.php'];
    }
    $st = $pdo->prepare('SELECT equipment_id, status, completed_by FROM work_orders WHERE wo_id = ?');
    $st->execute([(int)$id]);
    $w = $st->fetch(PDO::FETCH_ASSOC);
    if (!$w) {
        return null;
    }
    $closer = (int)$w['completed_by'];
    if (in_array((string)$w['status'], ['Cancelled', 'Missed'], true)) {
        $au = $pdo->prepare("SELECT actor_user_id FROM audit_log WHERE entity_type = 'work_orders' AND entity_id = ? AND action = ? ORDER BY log_id DESC LIMIT 1");
        $au->execute([$id, 'work_order.' . strtolower((string)$w['status'])]);
        $closer = (int)$au->fetchColumn();
    }
    return ['equip' => (int)$w['equipment_id'], 'closer' => $closer > 0 ? $closer : null, 'record' => 'WO #' . $id, 'link' => '/_maint/work_orders.php'];
}

/**
 * The sync this entry belongs to: the app's id, or the group of this person's last late entry on this device within 2 minutes, or a new one.
 * @param array<string,mixed> $a
 */
function wcc_late_bell_group(PDO $pdo, array $a): string
{
    if ((string)($a['sync_id'] ?? '') !== '') {
        return (string)$a['sync_id'];
    }
    $st = $pdo->prepare('SELECT sync_id FROM client_actions WHERE user_id = ? AND device_id <=> ? AND late_why IS NOT NULL AND sync_id LIKE \'auto-%\' AND client_action_id <> ?
                           AND received_at >= DATE_SUB(?, INTERVAL ' . WCC_LATE_BELL_GROUP_SECS . ' SECOND) ORDER BY received_at DESC LIMIT 1');
    $st->execute([(int)$a['user_id'], $a['device_id'], (string)$a['client_action_id'], (string)$a['received_at']]);
    $found = $st->fetchColumn();
    return is_string($found) && $found !== '' ? $found : mb_substr('auto-' . (string)$a['client_action_id'], 0, 64);
}

/** This person's bell for this sync: a new one, or the one they have, updated in place. */
function wcc_late_bell_ring(PDO $pdo, int $to, string $group, string $name, string $record, string $why, string $link): void
{
    $st = $pdo->prepare("SELECT id, msg_vars FROM notifications WHERE user_id = ? AND type = 'entry_late'
                          AND JSON_UNQUOTE(JSON_EXTRACT(msg_vars, '$.group')) = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$to, $group]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $was = $row ? (json_decode((string)$row['msg_vars'], true) ?: []) : [];
    $n = (int)($was['n'] ?? 0) + 1;
    $ids = array_values(array_unique(array_merge((array)($was['ids'] ?? []), [$record])));
    $whys = array_values(array_unique(array_merge((array)($was['whys'] ?? []), [$why])));
    $parts = [];
    foreach ($whys as $i => $w) {
        if ($i > 0) { $parts[] = ', '; }
        $parts[] = ['t' => WCC_LATE_BELL_WHY[$w] ?? WCC_LATE_BELL_WHY['over_hour']];
    }
    $more = count($ids) - WCC_LATE_BELL_RECORDS;
    /* ids and whys are arrays, so they are not shown (wcc_notif_value): they rebuild the text for the next entry */
    $vars = ['group' => $group, 'n' => $n, 'name' => $name, 'ids' => $ids, 'whys' => $whys,
             'records' => implode(', ', array_slice($ids, 0, WCC_LATE_BELL_RECORDS)) . ($more > 0 ? ' +' . $more : ''),
             'why' => ['parts' => $parts]];
    $key = $n === 1 ? 'entry.late_bell.one' : 'entry.late_bell.other';
    if ($row === false) {
        wcc_notify_key($to, 'entry_late', $key, $vars, $link, 'warning');
        return;
    }
    $en = wcc_notif_in_locale('en', static fn(): string => wcc_notif_render($key, $vars) ?? $key);
    $pdo->prepare('UPDATE notifications SET message = ?, msg_key = ?, msg_vars = ?, is_read = 0 WHERE id = ?')
        ->execute([$en, $key, json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), (int)$row['id']]);
}
