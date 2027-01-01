<?php
/**
 * The draft of the ticket take-over form (DR-12): what a person has typed, kept while they type and given back when they return.
 *
 * One per person and ticket, in user_drafts. The account is always the caller's session, never a request field. A closed or
 * voided ticket keeps none. The draft is rebuilt here field by field: unknown keys are dropped and every value is typed. It is a
 * convenience, not a record, so a value of the wrong shape becomes the field's empty value; only its size is refused.
 *
 * Written through api/ticket_draft.php, read by _maint/takeover.php, removed when the form goes in (api/submit_takeover.php) and
 * when the ticket is closed or voided (inc/ticket_close.php, inc/ticket_void.php).
 */
require_once __DIR__ . '/ticket_timeline.php';   /* WCC_FAULT_TYPES */

/** The stored draft at most: the same number as chk_user_drafts_size. */
const WCC_TICKET_DRAFT_MAX_BYTES = 32768;
/** The statuses under which nothing more is typed. */
const WCC_TICKET_DRAFT_DONE = ['CLOSED', 'VOIDED'];

/**
 * @param array<mixed> $d
 * @return array{times:bool,action_start:string,action_end:string,backfill_mode:string,backfill_reason:string,fault_type:string,escalated_to:string,root_cause:string,action_taken:string,parts:list<array{id:int,qty:int}>,parts_note:string}
 */
function wcc_ticket_draft_normalize(array $d): array
{
    $stamp = static fn(mixed $v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) === 1 ? $v : '';
    $text = static fn(mixed $v, int $max = 0): string => !is_string($v) ? '' : ($max > 0 ? mb_substr($v, 0, $max, 'UTF-8') : $v);
    $int = static fn(mixed $v, int $max): int => (is_int($v) || (is_string($v) && preg_match('/^\d{1,9}$/', $v) === 1)) && (int)$v >= 1 && (int)$v <= $max ? (int)$v : 0;

    $parts = [];
    foreach (is_array($d['parts'] ?? null) ? $d['parts'] : [] as $p) {
        if (!is_array($p)) { continue; }
        $id = $int($p['id'] ?? null, 2147483647);
        $qty = $int($p['qty'] ?? null, 100000);
        if ($id > 0 && $qty > 0) { $parts[$id] ??= ['id' => $id, 'qty' => $qty]; }
        if (count($parts) >= 200) { break; }
    }
    $start = $stamp($d['action_start'] ?? null);
    $end = $stamp($d['action_end'] ?? null);
    $mode = $text($d['backfill_mode'] ?? null);
    $fault = $text($d['fault_type'] ?? null);
    return [
        'times'           => ($d['times'] ?? false) === true && $start !== '' && $end !== '',
        'action_start'    => $start,
        'action_end'      => $end,
        'backfill_mode'   => in_array($mode, ['correct_report', 'backfill'], true) ? $mode : '',
        'backfill_reason' => $text($d['backfill_reason'] ?? null, 200),
        'fault_type'      => isset(WCC_FAULT_TYPES[$fault]) ? $fault : '',
        'escalated_to'    => $text($d['escalated_to'] ?? null, 100),
        'root_cause'      => $text($d['root_cause'] ?? null),
        'action_taken'    => $text($d['action_taken'] ?? null),
        'parts'           => array_values($parts),
        'parts_note'      => $text($d['parts_note'] ?? null, 500),
    ];
}

/**
 * This person's draft for this ticket, or null.
 * @return array{draft:array<string,mixed>, saved_at:string}|null
 */
function wcc_ticket_draft_load(PDO $pdo, int $userId, string $ticketId): ?array
{
    $st = $pdo->prepare("SELECT d.draft_json, d.updated_at FROM user_drafts d JOIN active_tickets t ON t.ticket_id = d.ticket_id
                          WHERE d.user_id = ? AND d.ticket_id = ? AND t.deleted_at IS NULL AND COALESCE(t.status, '') NOT IN ('CLOSED', 'VOIDED')");
    $st->execute([$userId, $ticketId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $d = is_array($r) ? json_decode((string)$r['draft_json'], true) : null;
    return is_array($d) ? ['draft' => wcc_ticket_draft_normalize($d), 'saved_at' => (string)$r['updated_at']] : null;
}

/**
 * Keep the draft. Whether the ticket is still open is asked inside the write, so a save that meets the close cannot bring one back.
 * @return string|null when it was saved, or null when the ticket is closed, voided or gone
 */
function wcc_ticket_draft_store(PDO $pdo, int $userId, string $ticketId, string $json): ?string
{
    $pdo->prepare("INSERT INTO user_drafts (user_id, ticket_id, draft_json)
                   SELECT ?, t.ticket_id, ? FROM active_tickets t WHERE t.ticket_id = ? AND t.deleted_at IS NULL AND COALESCE(t.status, '') NOT IN ('CLOSED', 'VOIDED')
                   ON DUPLICATE KEY UPDATE draft_json = VALUES(draft_json), updated_at = CURRENT_TIMESTAMP")->execute([$userId, $json, $ticketId]);
    $st = $pdo->prepare("SELECT d.updated_at FROM user_drafts d JOIN active_tickets t ON t.ticket_id = d.ticket_id
                          WHERE d.user_id = ? AND d.ticket_id = ? AND COALESCE(t.status, '') NOT IN ('CLOSED', 'VOIDED')");
    $st->execute([$userId, $ticketId]);
    $at = $st->fetchColumn();
    return $at === false ? null : (string)$at;
}

/** Remove one person's draft of a ticket, or everybody's ($userId null: the ticket is done). A leftover draft must never undo what was just saved: logs, never throws. */
function wcc_ticket_draft_drop(PDO $pdo, string $ticketId, ?int $userId = null): int
{
    try {
        $st = $pdo->prepare('DELETE FROM user_drafts WHERE ticket_id = ?' . ($userId !== null ? ' AND user_id = ?' : ''));
        $st->execute($userId !== null ? [$ticketId, $userId] : [$ticketId]);
        return $st->rowCount();
    } catch (PDOException $e) {
        error_log('[WCC ticket_draft] drop for ' . $ticketId . ': ' . $e->getMessage());
        return 0;
    }
}
