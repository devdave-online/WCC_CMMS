<?php
/**
 * Entries the companion app queued offline and sends later (X-09, David's grill answers 2026-10-22): each is taken ONCE,
 * and keeps when it was made.
 *
 * The app sends every queued action with two headers (companion CA-04):
 *   X-Client-Action-Id  one id per action (the phone's queue id) - a resend carries the same one
 *   X-Client-Made-At    when the person pressed Save, ISO 8601, already corrected to server time
 * A request without X-Client-Action-Id is an ordinary one (the web pages) and this file does nothing for it.
 *
 *   $ca = wcc_client_action_start($pdo, 'photo', $uid, $reportedAt);   // right after the endpoint authenticated
 *   ... the endpoint's own work, using $ca['made_at'] when $ca is not null ...
 *   wcc_client_action_link($pdo, $ca, 'ticket', $ticketId, 'closed'); // what it touched, and if it came after close-out
 *
 * start() records the id as 'pending' before any work, so the same id arriving twice at once runs once (the second
 * gets 409 and the phone retries). When the request ends - however it ends: every echo-and-exit path - the answer is
 * stored with it; a resend of that id gets that same answer back (with X-Client-Action-Replay: 1) and does nothing
 * again, so the phone clears its queue. An answer of 500 or more is not kept: the id is released and a retry runs.
 * An id sent by another account is refused (409): it is not that person's action.
 *
 * The made time: the phone's claim is used unless it is unreadable, more than 5 minutes ahead of the server, or
 * before the ticket was reported / the work order was started (the $floor given) - then the server's own time is used
 * and the claim kept beside it, flagged (David: "accept + flag").
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';   /* the marks below */

const WCC_CLIENT_ACTION_FUTURE_SLACK = 300;   /* seconds a made time may lie ahead of the server (as inc/action_window.php) */
const WCC_CLIENT_ACTION_STALE = 120;          /* seconds after which a 'pending' row is a crashed request, not a running one */
const WCC_CLIENT_ACTION_ID_RE = '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,63}$/';   /* an action id, a sync id */
/**
 * What the review list holds (X-09 step 12, _maint/phone_entries.php): the answer kept with the id is a refusal, so the same id gets the same
 * answer; the door refused it before taking it (parked; a resend runs again); a completion kept and marked as refused (OP-97 E); and a
 * work-order entry kept after the order closed, which no other page shows. Never a tick of a task: Complete carries its time again.
 */
const WCC_CLIENT_ACTION_REVIEW_SQL = "(kind <> 'wo.tick' AND state IN ('done', 'parked') AND (http_code BETWEEN 400 AND 499 OR after_state = 'refused'
                                       OR (kind IN ('wo.start', 'wo.complete') AND after_state IN ('completed', 'cancelled', 'missed'))))";

/** The action id the app sent, or null for an ordinary request. A malformed one is refused (422). */
function wcc_client_action_id(): ?string
{
    $raw = $_SERVER['HTTP_X_CLIENT_ACTION_ID'] ?? null;
    if ($raw === null || trim((string)$raw) === '') {
        return null;
    }
    $id = trim((string)$raw);
    if (!preg_match(WCC_CLIENT_ACTION_ID_RE, $id)) {
        wcc_client_action_answer(422, ['status' => 'error', 'reason' => 'bad_action_id', 'message' => 'X-Client-Action-Id must be 8 to 64 letters, digits or . _ : -']);
    }
    return $id;
}

/**
 * Send a JSON answer and stop. Every refusal of this file carries a machine-readable 'reason' - the app decides on it,
 * never on the message text (companion, 2026-10-28): 'in_progress' (retry later; also Retry-After), 'other_account'
 * (never retry as this person), 'bad_action_id'.
 */
function wcc_client_action_answer(int $code, array $body): never
{
    http_response_code($code);
    if (!headers_sent()) {
        header('Content-Type: application/json');
        if (($body['reason'] ?? '') === 'in_progress') { header('Retry-After: 5'); }
    }
    echo json_encode($body);
    exit;
}

/**
 * The made time to use, from the phone's claim. $now and $floor are 'Y-m-d H:i:s' on the database clock; $floorFlag
 * names the floor a claim fell before: 'before_report' (a ticket) or 'before_start' (a work order).
 * @return array{made_at:string, claimed:?string, flag:string}
 */
function wcc_client_action_made(?string $claim, string $now, ?string $floor = null, string $floorFlag = 'before_report'): array
{
    $claim = $claim !== null ? trim($claim) : null;
    if ($claim === null || $claim === '') {
        return ['made_at' => $now, 'claimed' => null, 'flag' => ''];
    }
    $claimed = mb_substr($claim, 0, 64);
    try {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $claim)) { throw new ValueError('shape'); }
        $dt = new DateTimeImmutable($claim);
    } catch (Throwable $e) {
        return ['made_at' => $now, 'claimed' => $claimed, 'flag' => 'unreadable'];
    }
    $made = $dt->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    if (strtotime($made) > strtotime($now) + WCC_CLIENT_ACTION_FUTURE_SLACK) {
        return ['made_at' => $now, 'claimed' => $claimed, 'flag' => 'future'];
    }
    if ($floor !== null && $floor !== '' && strtotime($made) < strtotime($floor)) {
        return ['made_at' => $now, 'claimed' => $claimed, 'flag' => $floorFlag];
    }
    return ['made_at' => $made, 'claimed' => $claimed, 'flag' => ''];
}

/**
 * Take a queued action once. Returns null for an ordinary request (no X-Client-Action-Id); otherwise the context to
 * use, after recording the id as 'pending'. A resend of a finished action is answered here, with the stored answer,
 * and the request ends. $floor: the earliest sensible made time (e.g. when the ticket was reported), $floorFlag what
 * a claim before it is flagged.
 * @return array{id:string, made_at:string, made_claimed:?string, made_flag:string}|null
 */
function wcc_client_action_start(PDO $pdo, string $kind, int $uid, ?string $floor = null, string $floorFlag = 'before_report'): ?array
{
    $id = wcc_client_action_id();
    if ($id === null) {
        return null;
    }
    $now = (string)$pdo->query('SELECT NOW()')->fetchColumn();
    $made = wcc_client_action_made(isset($_SERVER['HTTP_X_CLIENT_MADE_AT']) ? (string)$_SERVER['HTTP_X_CLIENT_MADE_AT'] : null, $now, $floor, $floorFlag);
    $device = isset($_SESSION['wcc_device_id']) ? (int)$_SESSION['wcc_device_id'] : null;
    $GLOBALS['wcc_client_action_taken'] = true;   /* this door answers for it now: wcc_client_action_watch() has nothing to park */
    /* X-09 step 13: one phone sync (the app's id; none = grouped per device within 2 minutes), and work left unsent at sign-out */
    $sync = trim((string)($_SERVER['HTTP_X_CLIENT_SYNC_ID'] ?? ''));
    $sync = preg_match(WCC_CLIENT_ACTION_ID_RE, $sync) ? $sync : null;
    $unsent = (string)($_SERVER['HTTP_X_CLIENT_LEFT_UNSENT'] ?? '') === '1' ? 1 : 0;

    $ins = $pdo->prepare('INSERT IGNORE INTO client_actions (client_action_id, user_id, device_id, sync_id, left_unsent, kind, state, made_at, made_claimed, made_flag, request)
                          VALUES (?, ?, ?, ?, ?, ?, \'pending\', ?, ?, ?, ?)');
    $ins->execute([$id, $uid, $device, $sync, $unsent, mb_substr($kind, 0, 40), $made['made_at'], $made['claimed'], $made['flag'], wcc_client_action_request()]);
    if ($ins->rowCount() !== 1) {
        $st = $pdo->prepare('SELECT user_id, state, http_code, response, received_at FROM client_actions WHERE client_action_id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            wcc_client_action_answer(409, ['status' => 'error', 'reason' => 'in_progress', 'message' => 'This action is being processed - send it again in a moment.']);
        }
        if ((int)$row['user_id'] !== $uid) {
            wcc_client_action_answer(409, ['status' => 'error', 'reason' => 'other_account', 'message' => 'This action id belongs to another account; it is not taken for you.']);
        }
        if ($row['state'] === 'done') {
            http_response_code((int)$row['http_code']);
            if (!headers_sent()) { header('Content-Type: application/json'); header('X-Client-Action-Replay: 1'); }
            echo (string)$row['response'];
            exit;
        }
        if ($row['state'] !== 'parked' && strtotime($now) - strtotime((string)$row['received_at']) < WCC_CLIENT_ACTION_STALE) {
            wcc_client_action_answer(409, ['status' => 'error', 'reason' => 'in_progress', 'message' => 'This action is being processed - send it again in a moment.']);
        }
        /* a request that died without an answer, or one refused before a door took it (parked): this one takes the id over */
        $pdo->prepare('UPDATE client_actions SET state = \'pending\', http_code = NULL, response = NULL, kind = ?, sync_id = ?, left_unsent = ?, request = ?, received_at = NOW(), made_at = ?, made_claimed = ?, made_flag = ?, device_id = ? WHERE client_action_id = ? AND state IN (\'pending\', \'parked\')')
            ->execute([mb_substr($kind, 0, 40), $sync, $unsent, wcc_client_action_request(), $made['made_at'], $made['claimed'], $made['flag'], $device, $id]);
    }

    /* the answer, whichever way the endpoint ends, is kept with the id */
    ob_start();
    register_shutdown_function(static function () use ($pdo, $id): void {
        $body = (string)ob_get_contents();
        $code = http_response_code();
        $code = is_int($code) ? $code : 200;
        $err = error_get_last();
        $fatal = $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true);
        try {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }   /* never commit what a dying request left open */
            if ($code >= 500 || $fatal) {
                $pdo->prepare('DELETE FROM client_actions WHERE client_action_id = ? AND state = \'pending\'')->execute([$id]);
            } else {
                /* OP-104: an endpoint that answered with a question (the machine has an open ticket) sets this. The entry waits
                   on the review list, and the same id sent again - with the answer - runs instead of getting the question back */
                $park = !empty($GLOBALS['wcc_client_action_park']) && $code >= 400;
                $pdo->prepare('UPDATE client_actions SET state = ?, http_code = ?, response = ?, done_at = NOW() WHERE client_action_id = ?')
                    ->execute([$park ? 'parked' : 'done', $code, mb_substr($body, 0, 60000), $id]);
                if ($code < 400) {   /* X-09 step 13: the late-entry bell; a refusal goes to the review list instead */
                    require_once __DIR__ . '/client_action_bell.php';
                    wcc_client_action_late_bell($pdo, $id);
                }
            }
        } catch (Throwable $e) {
            error_log('[WCC client action] ' . $id . ': ' . $e->getMessage());
        }
        if (ob_get_level() > 0) { ob_end_flush(); }
    });
    return ['id' => $id, 'made_at' => $made['made_at'], 'made_claimed' => $made['claimed'], 'made_flag' => $made['flag']];
}

/** What the phone sent, for the review list (X-09 step 12): the JSON body, or the form fields and the file's name. Never a token, a password or a drawn signature. */
function wcc_client_action_request(): string
{
    $raw = (string)file_get_contents('php://input', false, null, 0, 200000);
    $in = json_decode($raw, true);
    $in = is_array($in) ? $in : $_POST;
    foreach (array_keys($in) as $k) {
        if (preg_match('/csrf|token|pass|signature/i', (string)$k)) { unset($in[$k]); }
    }
    if (isset($_FILES['file']['name']) && is_string($_FILES['file']['name'])) { $in['file'] = $_FILES['file']['name']; }
    return mb_substr((string)json_encode($in, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0, 60000);
}

/**
 * X-09 step 12: a queued action refused BEFORE a door took it (no permission, unknown ticket, a bad upload) left no trace: only the phone knew.
 * inc/api_guard.php calls this once the person is known. Such a refusal is parked, so it reaches the review list; a resend is not answered from it
 * but runs again, because the permission or the ticket may have come meanwhile. 401 and 423 are not refusals: the phone sends those again itself.
 */
function wcc_client_action_watch(PDO $pdo, int $uid): void
{
    $id = trim((string)($_SERVER['HTTP_X_CLIENT_ACTION_ID'] ?? ''));
    if ($uid <= 0 || !empty($GLOBALS['wcc_client_action_watching']) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' || !preg_match(WCC_CLIENT_ACTION_ID_RE, $id)) {
        return;
    }
    $GLOBALS['wcc_client_action_watching'] = true;
    ob_start();
    register_shutdown_function(static function () use ($pdo, $uid, $id): void {
        if (!empty($GLOBALS['wcc_client_action_taken'])) {
            return;   /* wcc_client_action_start() keeps the answer */
        }
        $code = http_response_code();
        if (is_int($code) && $code >= 400 && $code < 500 && $code !== 401 && $code !== 423) {
            try {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $doors = ['submit_takeover.php' => 'ticket.takeover', 'submit_hold.php' => 'ticket.hold', 'submit_closeout.php' => 'ticket.closeout',
                          'submit_ticket.php' => 'ticket.create', 'ticket_comments.php' => 'ticket.comment', 'evidence_upload.php' => 'photo', 'work_order.php' => 'wo.action'];
                $door = basename((string)($_SERVER['PHP_SELF'] ?? ''));
                if ($door === 'work_order.php' && (json_decode(wcc_client_action_request(), true)['action'] ?? '') === 'tick') {
                    if (ob_get_level() > 0) { ob_end_flush(); }
                    return;   /* a refused tick is nobody's to review (step times, 2026-12-24) */
                }
                $made = wcc_client_action_made(isset($_SERVER['HTTP_X_CLIENT_MADE_AT']) ? (string)$_SERVER['HTTP_X_CLIENT_MADE_AT'] : null, (string)$pdo->query('SELECT NOW()')->fetchColumn());
                $pdo->prepare('INSERT IGNORE INTO client_actions (client_action_id, user_id, device_id, kind, state, made_at, made_claimed, made_flag, http_code, response, request, done_at)
                               VALUES (?, ?, ?, ?, \'parked\', ?, ?, ?, ?, ?, ?, NOW())')
                    ->execute([$id, $uid, isset($_SESSION['wcc_device_id']) ? (int)$_SESSION['wcc_device_id'] : null, mb_substr($doors[$door] ?? $door, 0, 40),
                               $made['made_at'], $made['claimed'], $made['flag'], $code, mb_substr((string)ob_get_contents(), 0, 60000), wcc_client_action_request()]);
            } catch (Throwable $e) {
                error_log('[WCC client action] parking ' . $id . ': ' . $e->getMessage());
            }
        }
        if (ob_get_level() > 0) { ob_end_flush(); }
    });
}

/** Has this person an entry waiting on the review list? For the menu: an author sees the page only then. */
function wcc_client_action_has_review(PDO $pdo, int $uid): bool
{
    $st = $pdo->prepare('SELECT 1 FROM client_actions WHERE user_id = ? AND dismissed_at IS NULL AND ' . WCC_CLIENT_ACTION_REVIEW_SQL . ' LIMIT 1');
    $st->execute([$uid]);
    return (bool)$st->fetchColumn();
}

/**
 * X-09 step 16 (Q14; David 2026-11-04, D: "changed after making", the monthly report only): how many phone entries changed a saved monthly report's
 * month after the file was written. The file name carries the month (_rpt/monthly_report.php). The report lists the closed tickets reported in that
 * month, so an entry counts when it is a work entry, a hold or the sign-off that closed the ticket (comments and photos are not in the report, nor a second
 * sign-off), was taken on such a ticket, reached the server after the file was written, and was made before that or kept and marked: work made after
 * the report on a ticket closed since is not "late". Epoch seconds on both sides: the file's time is PHP's, the stamps the database's. No table: saving
 * the month again moves the file's time and clears the mark.
 * @return array{n:int, newest:?int}
 */
function wcc_report_late_entries(PDO $pdo, string $fileName, int $fileTime): array
{
    if (!preg_match('/^Maintenance_Report_(\d{4})_(\d{2})\.html$/', $fileName, $m)) {
        return ['n' => 0, 'newest' => null];
    }
    $from = $m[1] . '-' . $m[2] . '-01';
    $st = $pdo->prepare("SELECT COUNT(*) AS n, UNIX_TIMESTAMP(MAX(c.received_at)) AS newest
                           FROM client_actions c JOIN active_tickets t ON t.ticket_id = c.entity_id
                          WHERE c.entity_type = 'ticket' AND c.kind IN ('ticket.takeover', 'ticket.hold', 'ticket.closeout')
                            AND NOT (c.kind = 'ticket.closeout' AND c.after_state IS NOT NULL)
                            AND c.state = 'done' AND c.http_code < 300 AND t.status = 'CLOSED'
                            AND t.report_date >= ? AND t.report_date <= LAST_DAY(?)
                            AND UNIX_TIMESTAMP(c.received_at) > ?
                            AND (c.after_state IS NOT NULL OR UNIX_TIMESTAMP(c.made_at) < ?)");
    $st->execute([$from, $from, $fileTime, $fileTime]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['n' => (int)($r['n'] ?? 0), 'newest' => isset($r['newest']) ? (int)$r['newest'] : null];
}

/** Record what the action touched, and whether it came after the ticket / work order was closed, completed or voided. */
function wcc_client_action_link(PDO $pdo, ?array $ca, string $entityType, string $entityId, ?string $afterState = null): void
{
    if ($ca === null) {
        return;
    }
    $pdo->prepare('UPDATE client_actions SET entity_type = ?, entity_id = ?, after_state = ? WHERE client_action_id = ?')
        ->execute([mb_substr($entityType, 0, 30), mb_substr($entityId, 0, 64), $afterState, $ca['id']]);
}

/**
 * X-09 Q3 (David 2026-10-22): on a ticket, the newest entry by when it was made sets the status. A queued entry ($ca)
 * made before the newest entry that already set it is kept and marked 'superseded': it changes no status and rings
 * nobody. A live entry (no $ca - the PC) is the present and always counts. The entries that set a ticket's status are
 * its take-over rows and hold markers (ticket_actions); one marked after close-out, void or a newer entry set nothing
 * and is not counted; a PC entry was made when it was stored. Call inside the caller's transaction, with the ticket's
 * row locked, before the entry is written. Returns 'superseded' or null.
 */
function wcc_client_action_superseded(PDO $pdo, ?array $ca, string $ticketId): ?string
{
    if ($ca === null) {
        return null;
    }
    $st = $pdo->prepare('SELECT MAX(COALESCE(made_at, timestamp_logged)) FROM ticket_actions WHERE ticket_id = ? AND after_state IS NULL');
    $st->execute([$ticketId]);
    $newest = $st->fetchColumn();
    if (!is_string($newest) || $newest === '') {
        return null;
    }
    return strtotime($newest) > strtotime((string)$ca['made_at']) ? 'superseded' : null;
}

/** 'closed' / 'voided' / 'completed' / 'cancelled' / 'missed' for a state an entry can arrive after, else null. */
function wcc_client_action_after_state(?string $status): ?string
{
    return match (strtoupper(trim((string)$status))) {
        'CLOSED'    => 'closed',
        'VOIDED'    => 'voided',
        'COMPLETED' => 'completed',
        'CANCELLED' => 'cancelled',
        'MISSED'    => 'missed',   /* a work order's own final status (0086) */
        default     => null,
    };
}

/**
 * The marks an entry carries in a ticket's or work order's history (X-09 Q8): "made ..., synced ..." only when the
 * phone sent it more than 5 minutes after it was made, and "after close-out" / "after void" / ... always. $madeAt is
 * null for an entry made where it was stored (the PC). HTML, escaped.
 */
function wcc_entry_marks_html(?string $madeAt, ?string $syncedAt, ?string $afterState): string
{
    $out = '';
    $phone = $madeAt !== null && $madeAt !== '';
    if ($phone && $syncedAt !== null && $syncedAt !== '' && strtotime($syncedAt) - strtotime($madeAt) > 300) {
        $out .= '<span class="entry-mark">' . htmlspecialchars(__('entry.made_synced', [
            'made' => wcc_date('M d, H:i', (int)strtotime($madeAt)), 'synced' => wcc_date('M d, H:i', (int)strtotime($syncedAt))]), ENT_QUOTES, 'UTF-8') . '</span>';
    }
    $text = match ((string)$afterState) {
        'closed'    => $phone ? __('entry.synced_after.closed') : __('entry.after.closed'),
        'voided'    => $phone ? __('entry.synced_after.voided') : __('entry.after.voided'),
        'completed' => $phone ? __('entry.synced_after.completed') : __('entry.after.completed'),
        'cancelled' => $phone ? __('entry.synced_after.cancelled') : __('entry.after.cancelled'),
        'missed'    => $phone ? __('entry.synced_after.missed') : __('entry.after.missed'),
        'superseded' => $phone ? __('entry.superseded') : '',   /* Q3: made before a newer entry - kept, changed nothing */
        default     => '',
    };
    if ($text !== '') {
        $out .= '<span class="entry-mark is-after">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    return $out;
}

/**
 * The photos of these tickets, oldest first by when they were taken, keyed by ticket (X-09 Q8: evidence from the phone
 * belongs in the lifecycle - until 2026-10-28 it was shown on no web page at all). @return array<string, list<array>>
 */
function wcc_ticket_photos(PDO $pdo, array $ticketIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ticketIds), static fn(string $t): bool => $t !== '')));
    if ($ids === []) {
        return [];
    }
    $st = $pdo->prepare('SELECT a.id, a.ticket_id, a.caption, a.uploaded_at, a.made_at, a.after_state, u.full_name, u.username
                           FROM ticket_attachments a LEFT JOIN users u ON u.user_id = a.uploaded_by
                          WHERE a.ticket_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                          ORDER BY COALESCE(a.made_at, a.uploaded_at), a.id');
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['ticket_id']][] = $r;
    }
    return $out;
}

/**
 * A ticket's photos as a strip: each opens full size (through the guarded evidence endpoint, view_tickets), with who took
 * it, when, and its marks (made / synced, after close-out). Empty when there are none. HTML, escaped.
 */
function wcc_ticket_photos_html(array $photos): string
{
    if ($photos === []) {
        return '';
    }
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $out = '<div class="ticket-photos" data-photos="' . count($photos) . '"><div class="ticket-photos-head">📷 '
         . $h(__n('ticket.photos.count', count($photos))) . '</div><div class="ticket-photos-row">';
    foreach ($photos as $p) {
        $url = '/api/companion/evidence_file.php?type=ticket&id=' . (int)$p['id'];
        $who = (string)(($p['full_name'] ?? '') !== '' ? $p['full_name'] : ($p['username'] ?? ''));
        $when = (string)($p['made_at'] ?? $p['uploaded_at'] ?? '');
        $meta = trim($who . ($when !== '' ? ' · ' . wcc_date('M d, H:i', (int)strtotime($when)) : ''), ' ·');
        $cap = trim((string)($p['caption'] ?? ''));
        $out .= '<figure class="ticket-photo" data-photo-id="' . (int)$p['id'] . '">'
              . '<a href="' . $h($url) . '" target="_blank" rel="noopener"><img src="' . $h($url) . '" alt="' . $h($cap !== '' ? $cap : __('ticket.photos.alt')) . '" loading="lazy"></a>'
              . '<figcaption>' . ($cap !== '' ? '<span class="ticket-photo-cap">' . $h($cap) . '</span>' : '')
              . '<span class="ticket-photo-meta">' . $h($meta) . '</span>'
              . wcc_entry_marks_html($p['made_at'] ?? null, $p['uploaded_at'] ?? null, $p['after_state'] ?? null) . '</figcaption></figure>';
    }
    return $out . '</div></div>';
}