<?php
/**
 * A comment on a ticket - one writer for the web (api/add_comment.php) and the companion app
 * (api/companion/ticket_comments.php).
 *
 * X-09 (David's grill answers 2026-10-22): a comment is never refused because the ticket is closed or voided - it is
 * kept and marked 'after close-out' / 'after void' (Q13 for the PC; Q1 for the phone). A comment the phone queued is
 * taken once (inc/client_actions.php: a resend gets the first answer) and keeps when it was written.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/client_actions.php';

/**
 * @param array{id:string, made_at:string, made_claimed:?string, made_flag:string}|null $ca  the queued action, or null (PC)
 * @return array{ok:bool, error:string, code:int, after_state:?string, comment_id:int}
 */
function wcc_ticket_comment_add(PDO $pdo, string $ticketId, string $text, string $author, ?array $ca = null): array
{
    $fail = static fn(string $e, int $code): array => ['ok' => false, 'error' => $e, 'code' => $code, 'after_state' => null, 'comment_id' => 0];
    $text = trim($text);
    if ($ticketId === '' || $text === '') {
        return $fail('required', 422);
    }
    $st = $pdo->prepare('SELECT status FROM active_tickets WHERE ticket_id = ?');
    $st->execute([$ticketId]);
    $status = $st->fetchColumn();
    if ($status === false) {
        return $fail('not_found', 404);
    }
    $after = wcc_client_action_after_state((string)$status);
    $pdo->prepare('INSERT INTO ticket_comments (ticket_id, user_name, comment_text, made_at, client_action_id, after_state) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$ticketId, $author, $text, $ca['made_at'] ?? null, $ca['id'] ?? null, $after]);
    $id = (int)$pdo->lastInsertId();
    wcc_client_action_link($pdo, $ca, 'ticket', $ticketId, $after);
    return ['ok' => true, 'error' => '', 'code' => 200, 'after_state' => $after, 'comment_id' => $id];
}

/** The words for a refusal of wcc_ticket_comment_add(). */
function wcc_ticket_comment_error_text(string $code): string
{
    return match ($code) {
        'required'  => __('ticket.comment_required'),
        default     => __('ticket.not_found'),
    };
}
