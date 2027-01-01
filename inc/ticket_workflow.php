<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * How much workflow a ticket goes through - the one place that decides.
 *
 * Until 2026-09-22 there was one workflow, the long one, and it was spread across three files
 * that each assumed it: register.php created an OPEN ticket, takeover set PENDING, closeout set
 * CLOSED. David asked for the choice to be made once, per site:
 *
 *   MODE 1  one pass. register_s1.php carries the whole job - what broke, when work started and
 *           ended, what was done - and writes a CLOSED record straight to history. Nothing
 *           appears in the active hub unless it is ESCALATED, and an escalated one then closes
 *           under mode 2 rules.
 *   MODE 2  two passes. Register as usual; a technician takes it over, fills the record and
 *           FINISHING ARCHIVES IT. Escalation is unchanged.
 *   MODE 3  three passes, and the default: finishing sends the ticket for a supervisor sign-off
 *           in _maint/closeout.php. This is what WCC has always done.
 *
 * Two rules this file exists to hold, both learned the hard way elsewhere in this codebase:
 *
 *   1. THE SERVER DECIDES. Hiding a page or a hub tile disables nothing - api/submit_stage1.php
 *      is reachable by anyone who knows the URL. Every surface asks the functions here, and every
 *      endpoint refuses on its own account. inc/quick_resolve.php says the same thing for the
 *      same reason, and api/submit_instant_resolve.php:33 is what enforcing it looks like.
 *   2. A BAD SETTING IS REPORTED, NOT ABSORBED. A stored mode that is not 1, 2 or 3 falls back to
 *      3 and writes to the error log. It is never clamped into range: clamping hides the bad
 *      value and leaves an administrator looking at a setting the application is not using.
 */

require_once __DIR__ . '/db.php';

const WCC_TICKET_MODE_KEY     = 'ticket_workflow_mode';
const WCC_TICKET_MODE_DEFAULT = 3;

/** A void reason shorter than this is not a reason: api/submit_void.php refuses it, and the void dialogs say so first. */
const WCC_VOID_REASON_MIN = 8;

/**
 * The three modes in the words a site configuring them would use. One source, so the Admin panel
 * card, the first-run wizard step and the docs cannot drift apart.
 *
 * name: what the audit trail records. name_key, detail_key: what a person reads.
 *
 * @var array<int,array{name:string,name_key:string,detail_key:string}>
 */
const WCC_TICKET_MODES = [
    1 => ['name' => 'One pass', 'name_key' => 'ticket.mode.one_pass', 'detail_key' => 'ticket.mode.one_pass_detail'],
    2 => ['name' => 'Two passes', 'name_key' => 'ticket.mode.two_passes', 'detail_key' => 'ticket.mode.two_passes_detail'],
    3 => ['name' => 'Three passes, with sign-off', 'name_key' => 'ticket.mode.three_passes', 'detail_key' => 'ticket.mode.three_passes_detail'],
];

/** Set by wcc_ticket_mode(), cleared by the setter so a change is visible in the same request. */
$GLOBALS['__wcc_ticket_mode_cache'] = null;

/**
 * The workflow this site runs: 1, 2 or 3.
 *
 * Never throws. A missing settings table is not a reason to stop logging tickets, and the safe
 * answer when the setting cannot be read is the longest workflow - the one with the most review
 * in it - not the shortest.
 */
function wcc_ticket_mode(PDO $pdo): int
{
    if ($GLOBALS['__wcc_ticket_mode_cache'] !== null) {
        return (int)$GLOBALS['__wcc_ticket_mode_cache'];
    }

    $raw = null;
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_TICKET_MODE_KEY]);
        $v = $st->fetchColumn();
        $raw = ($v === false) ? null : (string)$v;
    } catch (PDOException $e) {
        error_log('[WCC ticket_workflow] settings read failed: ' . $e->getMessage());
    }

    $mode = wcc_ticket_mode_valid($raw);
    if ($mode === null) {
        if ($raw !== null) {
            /* A row exists and says something we do not implement. Say so - do not round it. */
            error_log('[WCC ticket_workflow] ' . WCC_TICKET_MODE_KEY . ' is "' . $raw
                    . '", which is not 1, 2 or 3 - using ' . WCC_TICKET_MODE_DEFAULT);
        }
        $mode = WCC_TICKET_MODE_DEFAULT;
    }

    $GLOBALS['__wcc_ticket_mode_cache'] = $mode;
    return $mode;
}

/**
 * Validate a mode coming from anywhere - a settings row, a form post, an API body.
 * Returns null for REFUSE. Callers must not substitute the default on null when the value came
 * from a request: a refused write that silently succeeds as something else is worse than an error.
 */
function wcc_ticket_mode_valid($raw): ?int
{
    if (is_string($raw)) { $raw = trim($raw); }
    if ($raw === null || $raw === '' || is_bool($raw) || is_array($raw)) { return null; }
    if (is_float($raw) && $raw != (int)$raw) { return null; }
    if (is_string($raw) && !ctype_digit($raw)) { return null; }
    /* '03' is refused rather than read as 3. Nothing but wcc_ticket_mode_set() and migration 0041
       writes this setting, and they write '1', '2' or '3' - so a value that merely resembles one
       is a sign something else has been writing here, which is worth seeing rather than absorbing. */
    if (is_string($raw) && (string)(int)$raw !== $raw) { return null; }
    $n = (int)$raw;
    return array_key_exists($n, WCC_TICKET_MODES) ? $n : null;
}

/**
 * A rejected value, rendered so it can appear in a message and a log without carrying anything.
 *
 * Alphanumerics, dash and underscore only, capped at 32 characters - which cannot express markup,
 * a CR/LF, or a SQL fragment. A non-string is reported by type, because "an array was given" is
 * the useful fact in that case.
 *
 * @param mixed $value
 */
function wcc_ticket_describe($value): string
{
    if (!is_string($value)) { return "(" . gettype($value) . ")"; }
    $safe = (string)preg_replace("/[^A-Za-z0-9_-]/", "", substr($value, 0, 32));
    return $safe === "" ? "(empty or non-printable)" : $safe;
}

/**
 * Store a new mode. The caller has already decided the actor is allowed to; this records what
 * happened and makes the change visible to the rest of this request.
 *
 * @throws InvalidArgumentException when the mode is not one this application implements
 */
function wcc_ticket_mode_set(PDO $pdo, $mode): int
{
    $new = wcc_ticket_mode_valid($mode);
    if ($new === null) {
        /* Described, not echoed - see wcc_ticket_describe(). Psalm reported the old
           var_export($mode) as TaintedHtml: the value arrives from a request, was just refused
           by the allow-list, and an exception message is one ini setting away from being
           rendered rather than logged. */
        throw new InvalidArgumentException('not a ticket workflow mode: ' . wcc_ticket_describe($mode));
    }
    $old = wcc_ticket_mode($pdo);

    $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value)
                   VALUES (\'Tickets\', ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute([WCC_TICKET_MODE_KEY, (string)$new]);

    $GLOBALS['__wcc_ticket_mode_cache'] = $new;

    if ($old !== $new) {
        require_once __DIR__ . '/audit.php';
        wcc_audit_log(
            'ticket.workflow_mode',
            'app_settings',
            WCC_TICKET_MODE_KEY,
            ['mode' => $old, 'name' => WCC_TICKET_MODES[$old]['name']],
            ['mode' => $new, 'name' => WCC_TICKET_MODES[$new]['name']],
            'Ticket workflow changed'
        );
    }
    return $new;
}

/** Tests and long-running processes: forget what was read, ask the database again. */
function wcc_ticket_mode_refresh(): void
{
    $GLOBALS['__wcc_ticket_mode_cache'] = null;
}

/** Does finishing a job send it for a supervisor sign-off, or archive it? */
function wcc_ticket_requires_signoff(PDO $pdo): bool
{
    return wcc_ticket_mode($pdo) === 3;
}

/** Is this site on the one-pass workflow? */
function wcc_ticket_stage1(PDO $pdo): bool
{
    return wcc_ticket_mode($pdo) === 1;
}

/**
 * Why this ticket cannot move forward under this mode - or null when it can.
 *
 * The rule lives here, in one function, so the hub, the VOID/FILL page, the endpoint and the
 * tests all answer the question the same way. It takes the mode as an argument rather than
 * reading it, so a caller rendering a hundred rows asks the database once.
 *
 * Today there is exactly one stranded case. Mode 1 has no takeover step, so a ticket left OPEN by
 * an earlier mode has nobody to pick it up: no form in mode 1 reaches it, and it has no repair
 * record of its own. ESCALATED, PENDING and HOLD always have a next step in every mode - an
 * escalated ticket is taken over, a pending one is finished or signed off - which is why closeout
 * stays reachable in every mode rather than being switched off with the workflow.
 *
 * @param array $ticket a row from active_tickets (status is the only field read today)
 */
function wcc_ticket_stranded(array $ticket, int $mode): ?string
{
    $status = strtoupper(trim((string)($ticket['status'] ?? '')));

    if ($mode === 1 && $status === 'OPEN') {
        return __('ticket.mode.stranded_one_pass');
    }
    return null;
}
