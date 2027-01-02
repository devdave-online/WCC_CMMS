<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_tickets');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/client_actions.php';   /* X-09: comment marks (made / synced / after close-out) */
require_once __DIR__ . '/../inc/kpi.php';
$pdo = get_wcc_db_connection();

/* People by name, not badge number (F006). ticket_actions.escalated_to and ticket_comments.user_name
   hold whatever the write path stamped - a badge number from wcc_tech_name(), now and then a username - so
   they are resolved here, at display time; the stored value is never rewritten. A value that matches no
   account shows as stored, and the 'None' placeholder the takeover form writes (or an empty one) is left
   alone rather than looked up. wcc_resolve_badge_to_name() caches per request, so a list of many tickets
   costs one query per distinct person. */
require_once __DIR__ . '/../inc/techident.php';
$wcc_person = static function ($stored): string {
    $v = trim((string)$stored);
    if ($v === '' || strcasecmp($v, 'None') === 0) {
        return (string)$stored;
    }
    return wcc_resolve_badge_to_name($v);
};
/* An action escalated to someone: a real value, not empty and not the 'None' placeholder. */
$wcc_escalated = static function ($stored): bool {
    $v = trim((string)$stored);
    return $v !== '' && strcasecmp($v, 'None') !== 0;
};

try {
    // Query includes the 48-hour Repeat Offender sub-query and Equipment Join
    $stmt = $pdo->query("
        SELECT a.*, e.equip_name, e.asset_uuid, pl.name as pl_name, " . wcc_kpi_sql_machine_check('a.ticket_id') . ",
        u_ann.full_name as announced_by_fname, u_ann.username as announced_by_uname,
        u_pic.full_name as pic_fname, u_pic.username as pic_uname,
        (SELECT COUNT(*) FROM active_tickets t2 WHERE t2.equip_id = a.equip_id AND t2.created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR) AND t2.status <> 'VOIDED' -- AND t2.deleted_at IS NULL
        ) as recent_count
        FROM active_tickets a
        LEFT JOIN equipment e ON a.equip_id = e.equip_id
        LEFT JOIN production_lines pl ON e.line_id = pl.line_id
        LEFT JOIN users u_ann ON a.announced_by = u_ann.badge_number
        LEFT JOIN users u_pic ON a.pic = u_pic.badge_number
        WHERE a.status IN ('OPEN', 'ESCALATED', 'PENDING', 'HOLD')
          -- AND a.deleted_at IS NULL   (uncomment after running migration 0005)
        ORDER BY a.created_at DESC
    ");
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* Which workflow this site runs, asked once for the whole list. Rows are then checked
       against it individually - a ticket registered under a different workflow can be left
       with no next step, and pretending its Takeover button still works is how it would sit
       here for ever. */
    require_once __DIR__ . '/../inc/ticket_workflow.php';
    require_once __DIR__ . '/../inc/workorders.php';   /* wcc_wo_can_open() */
    $wf_mode = wcc_ticket_mode($pdo);
    $count_stranded = 0;
    foreach ($tickets as $t) {
        if (wcc_ticket_stranded($t, $wf_mode) !== null) { $count_stranded++; }
    }

    /* A ticket on hold is neither waiting for a technician nor waiting for close-out, so the header
       counts it on its own (it used to be filed under "waiting for review or close-out"). */
    $count_not_overtaken = 0;
    $count_review = 0;
    $count_hold = 0;
    foreach ($tickets as $t) {
        if ($t['status'] === 'OPEN' || $t['status'] === 'ESCALATED') {
            $count_not_overtaken++;
        } elseif ($t['status'] === 'HOLD') {
            $count_hold++;
        } else {
            $count_review++;
        }
    }

    // Fetch timeline actions for these tickets
    $ticket_ids = array_column($tickets, 'ticket_id');
    $actions_by_ticket = [];
    if (!empty($ticket_ids)) {
        $inQuery = implode(',', array_fill(0, count($ticket_ids), '?'));
        $stmtAct = $pdo->prepare("SELECT ta.*, u.full_name as tech_full_name, u.username as tech_username FROM ticket_actions ta LEFT JOIN users u ON ta.tech_name = u.badge_number WHERE ta.ticket_id IN ($inQuery) ORDER BY ta.action_start ASC");
        $stmtAct->execute($ticket_ids);
        $actions = $stmtAct->fetchAll(PDO::FETCH_ASSOC);
        foreach ($actions as $act) {
            $actions_by_ticket[$act['ticket_id']][] = $act;
        }
    }
    $photos_by_ticket = wcc_ticket_photos($pdo, $ticket_ids);   /* X-09 Q8: the phone's photos, with their marks */

    // Fetch comments for these tickets
    $comments_by_ticket = [];
    if (!empty($ticket_ids)) {
        $stmtCmt = $pdo->prepare("SELECT * FROM ticket_comments WHERE ticket_id IN ($inQuery) ORDER BY COALESCE(made_at, created_at) ASC, comment_id ASC");   /* X-09: where it was written */
        $stmtCmt->execute($ticket_ids);
        $comments = $stmtCmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($comments as $cmt) {
            $comments_by_ticket[$cmt['ticket_id']][] = $cmt;
        }
    }
    // ================= FACTORY HEALTH CALCULATION =================
    // One count for this page and the phone: the machines in service now, and how many have a live ticket
    $health_now = wcc_kpi_available_now($pdo);
    $total_machines = $health_now['total'];
    $down_machines = $health_now['down'];
    $health_pct = $health_now['pct'];
    $health_var = $health_pct >= 90 ? 'var(--success)' : ($health_pct >= 75 ? 'var(--warning)' : 'var(--danger)');

    // Trailing-30-day operations snapshot, from the single KPI engine (same maths as
    // the dashboard) so the chips never disagree with _rpt/statistics.php.
    require_once __DIR__ . '/../inc/kpi.php';
    $op_kpis = wcc_kpi_glance($pdo);
    // ==============================================================

    // ================= WORK ORDERS (SCHEDULED) ====================
    $stmtWO = $pdo->query("
        SELECT w.*, e.equip_name, COALESCE(NULLIF(u.full_name, ''), u.username) AS assigned_user
        FROM work_orders w
        LEFT JOIN equipment e ON w.equipment_id = e.equip_id
        LEFT JOIN users u ON w.assigned_to = u.user_id
        WHERE w.status IN ('Scheduled', 'In Progress')
        ORDER BY (w.scheduled_date < CURDATE()) DESC, w.scheduled_date ASC
        LIMIT 30
    ");
    $active_wos = $stmtWO->fetchAll(PDO::FETCH_ASSOC);

    $db_today = $pdo->query("SELECT CURDATE()")->fetchColumn();

} catch (PDOException $e) { wcc_user_error(__('error.load.active_tickets'), $e->getMessage()); }

/* Each control is offered only to someone the page behind it lets in: an Operator was shown Takeover
   and met Access Denied (usability walkthrough 2026-10-15). The checks are the target pages' own -
   _maint/takeover.php takes takeover_tickets, a hold (api/submit_hold.php) hold_tickets, _maint/closeout.php
   closeout_tickets, _maint/wo_takeover.php manage or supervise_work_orders, register.php create_tickets,
   _maint/pm_calendar.php view_work_orders. Hiding a link decides nothing: each target still checks. */
$can_takeover = can('takeover_tickets');
$can_closeout = can('closeout_tickets');
$can_wo_takeover = wcc_wo_can_open();
$can_register = can('create_tickets');
$can_pm_calendar = can('view_work_orders');
$can_hold = can('hold_tickets');   /* OP-64: any open ticket, every mode - Supervisors too */
$can_void = can('void_tickets');   /* OP-99 G (David 2026-11-04): any open ticket, every mode; api/submit_void.php is the one writer */

/* The latest hold of a ticket, read back from the marker api/submit_hold.php writes (root_cause
   'On Hold', action_taken "PLACED ON HOLD / Reason: ... / Explanation: ..."): when it began and why.
   The stored text stays as written (inc/kpi.php recognises the marker by it); only its display is
   put in the reader's language. */
require_once __DIR__ . '/../inc/kpi.php';
require_once __DIR__ . '/../inc/ticket_timeline.php';   /* the entries, and with it inc/ticket_hold.php: wcc_ticket_hold_info() */
$wcc_hold_info = wcc_ticket_hold_info(...);
/* the five reasons the hold form offers are stored in English; show them in the reader's language (inc/ticket_hold.php) */
require_once __DIR__ . '/../inc/ticket_hold.php';
require_once __DIR__ . '/../inc/ticket_report_floor.php';
$wcc_hold_reason = static function (string $stored): string {
    return wcc_ticket_hold_reason_label($stored);
};
$page_title = __('ticket.active_title');
require_once __DIR__ . '/../inc/version.php';   /* wcc_asset() */
$extra_css = [wcc_asset('/css/ticket-forms.css')];   /* the repair entries (inc/ticket_timeline.php) */
require_once __DIR__ . '/../inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    /* ------------------------------------------------------------------
       Table fit: no horizontal scrollbar.

       This table used to force white-space:nowrap on every header and cell,
       which pinned it at ~1423px inside a 1248px box and pushed the overflow
       into a horizontal scrollbar. Nothing can compress when every column
       refuses to wrap, so widening the container alone could never fix it.

       Now: nowrap is kept ONLY where wrapping would actually look broken
       (IDs, status/priority pills, action buttons), and the text-heavy
       columns may wrap and give back their slack. The table then fits at
       1440 wide with the sidebar expanded, and degrades by wrapping further
       on smaller windows instead of scrolling sideways.
       Scoped >=641px so the mobile card-collapse still wraps freely.
       ------------------------------------------------------------------ */
    @media (min-width: 641px) {
        /* Roomier box on this page - it carries the widest table in the app. */
        .dashboard-container {
            max-width: 1680px;
            padding-left: var(--space-6);
            padding-right: var(--space-6);
        }

        .data-table { width: 100%; }

        /* Columns that must stay on one line. */
        .data-table th:nth-child(1), .parent-row td:nth-child(1),   /* Ticket ID */
        .data-table th:nth-child(3), .parent-row td:nth-child(3),   /* Priority  */
        .data-table th:nth-child(4), .parent-row td:nth-child(4),   /* Status    */
        .data-table th:nth-child(8), .parent-row td:nth-child(8) {  /* Action    */
            white-space: nowrap;
        }

        /* Columns free to wrap, with sane ceilings so one long value cannot
           blow the layout back out again. */
        .parent-row td:nth-child(2) { white-space: normal; max-width: 175px; }  /* Equipment   */
        .parent-row td:nth-child(5) { white-space: normal; min-width: 190px; max-width: 190px; }  /* Ongoing: its clocks need the room */
        .parent-row td:nth-child(6) { white-space: normal; max-width: 105px; }  /* Announced   */
        .parent-row td:nth-child(7) { white-space: normal; min-width: 118px; max-width: 118px; }  /* Person in charge */

        /* Long equipment names break rather than overflow. */
        .parent-row td { overflow-wrap: anywhere; }
    }

    /* The ticket ID on one line on a desktop. js/wcc-ui.js switches a table that cannot fit one line
       per cell to wrapping (data-wcc-wrap), and its rule outranked the nowrap above, so at 1440 px
       "TK-261015-091739" broke at a hyphen (usability walkthrough 2026-10-15). The id selector wins;
       wcc-ui.js measures each column's min-content after setting data-wcc-wrap, so the column is
       given the ID's full width and the room comes out of the columns that can wrap. */
    @media (min-width: 1201px) {
        #activeTicketsTable tbody tr.parent-row > td.at-id { white-space: nowrap; overflow-wrap: normal; }
    }

    /* A laptop window with the menu open: eight columns in about 950 to 1350 px. The air between the columns
       and the one-line buttons give up their room first, so the badges, the ID and the clocks keep theirs. */
    @media (min-width: 1201px) and (max-width: 1700px) {
        #activeTicketsTable thead th, #activeTicketsTable tr.parent-row > td { padding-left: 6px; padding-right: 6px; }
        #activeTicketsTable tr.parent-row > td:nth-child(5) { min-width: 168px; }
        #activeTicketsTable tr.parent-row > td:nth-child(7) { min-width: 84px; }
        #activeTicketsTable .at-actions .action-btn { white-space: normal; padding-left: 8px; padding-right: 8px; }
    }
    @media (min-width: 1201px) and (max-width: 1340px) {
        #activeTicketsTable thead th, #activeTicketsTable tr.parent-row > td { padding-left: 4px; padding-right: 4px; }
    }

    /* Cells holding several pieces keep them in ONE block, so on a phone (the .table-cards collapse in
       css/global.css makes each cell a flex row: label, then content) they stack under each other
       instead of standing side by side past the card's edge. */
    .at-stack { min-width: 0; }
    .at-time { display: flex; flex-direction: column; gap: 4px; }
    .at-reported { color: var(--text-secondary); font-size: 0.8em; margin-bottom: 4px; }
    .at-time-row { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 4px 10px; }
    .at-time-label { font-size: 0.75em; color: var(--text-secondary); text-transform: uppercase; font-weight: 700; }
    .at-timer {
        padding: 2px 10px; border-radius: 12px; font-weight: bold; font-family: monospace; font-size: 0.85em;
        white-space: normal; border: 1px solid transparent;   /* a multi-day hold wraps instead of running into the next column at 1280 */
    }
    .at-timer-wait    { background: var(--danger-bg);  color: var(--danger);  border-color: var(--danger-border); }
    .at-timer-done    { background: var(--surface-1);  color: var(--text-secondary); border-color: var(--panel-border); }
    .at-timer-pending { background: var(--warning-bg); color: var(--warning); border-color: var(--warning-border); }
    .at-timer-hold    { background: var(--info-bg);    color: var(--info);    border-color: var(--info-border); }
    .at-hold-reason { margin-top: 6px; font-size: var(--fs-xs); font-weight: 700; color: var(--warning); white-space: normal; }
    .at-hold-expl { margin-top: 2px; max-width: 26ch; font-size: var(--fs-xs); font-style: italic; color: var(--text-muted); white-space: normal; overflow-wrap: anywhere; }
    .at-actions { display: flex; flex-direction: column; align-items: stretch; gap: 5px; }
    .at-actions .action-btn { margin: 0; }
    .at-hold-btn { background: var(--warning-bg); color: var(--warning); border: 1px solid var(--warning-border); }
    .at-void-btn { background: var(--danger-bg); color: var(--danger); border: 1px solid var(--danger-border); }
    .at-noaction { color: var(--text-muted); }
    .at-comment-row { display: flex; gap: 10px; margin-top: 10px; }
    .at-comment-row input { flex: 1 1 auto; min-width: 0; }
    .at-comment-row button { flex: 0 0 auto; }
    .at-entered { margin: -2px 0 4px; font-size: var(--fs-xs); color: var(--text-secondary); }
    .at-clock { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 0 8px; margin-top: 4px; padding-top: 5px; border-top: 1px dashed var(--panel-border); }
    .at-clock + .at-clock { margin-top: 2px; padding-top: 0; border-top: none; }
    .at-clock .at-time-label { flex: 1 1 0; min-width: min-content; line-height: 1.25; }
    .at-clock-val.at-clock-stamp { flex: 0 0 auto; font-family: monospace; font-size: 0.82em; font-weight: 700; color: var(--text-primary); white-space: nowrap; line-height: 1.25; }
    .at-clock-val.at-clock-none { flex: 0 0 auto; font-size: 0.82em; font-weight: 600; color: var(--text-muted); white-space: nowrap; line-height: 1.25; }
    .at-clock-val.live-timer { display: inline; flex: 0 0 auto; width: auto; margin: 0; padding: 0; background: transparent; box-shadow: none; letter-spacing: 0;
        font-family: monospace; font-size: 0.82em; font-weight: 700; color: var(--text-primary); white-space: nowrap; line-height: 1.25; }

    @media (max-width: 640px) {
        #activeTicketsTable td > .at-stack { flex: 1 1 auto; text-align: end; }
        #activeTicketsTable .at-time-row { justify-content: flex-end; }
        #activeTicketsTable .at-clock { justify-content: flex-end; }
        #activeTicketsTable .at-actions { flex-direction: row; flex-wrap: wrap; justify-content: flex-end; }
        #activeTicketsTable .at-hold-expl { max-width: none; }
        /* The card collapse displays every row as a block, which outranked .child-row's display:none:
           every ticket's details stood open under its card, and tapping one (wcc-ui.js toggles an
           inline display:table-row) squeezed it into a 53 px column. Closed until tapped, then a
           full-width block. */
        #activeTicketsTable tbody tr.child-row { display: none; }
        #activeTicketsTable tbody tr.child-row[style*="table-row"] { display: block !important; }
    }

    /* Compact tier: between the mobile card-collapse and a roomy desktop there
       is a band where even the wrapping columns cannot give back enough, because
       the four nowrap columns alone claim ~594px. Here we also tighten cell
       padding, drop a type size, and let the ticket ID wrap - enough to stay
       scrollbar-free down to the tablet breakpoint. */
    @media (min-width: 641px) and (max-width: 1200px) {
        .data-table th, .parent-row td {
            padding-left: 8px;
            padding-right: 8px;
            font-size: var(--fs-sm);
        }
        .data-table th:nth-child(1), .parent-row td:nth-child(1) { white-space: normal; }
        .parent-row td:nth-child(2) { max-width: 170px; }
        .parent-row td:nth-child(5) { max-width: 130px; }
        .parent-row td:nth-child(6) { max-width: 110px; }
        .parent-row td:nth-child(7) { max-width: 110px; }
    }

    .health-panel {
        background: var(--panel-bg);
        border-radius: var(--radius-lg);
        padding: var(--space-5);
        margin-bottom: var(--space-6);
        border: 1px solid var(--panel-border);
        border-top: 1px solid var(--panel-border-top);
        box-shadow: var(--shadow-1);
    }
    .health-chip {
        padding: 4px 10px;
        border-radius: var(--radius-sm);
        font-size: var(--fs-sm);
        border: 1px solid transparent;
        white-space: nowrap;
    }
    .health-meta { font-size: var(--fs-sm); color: var(--text-secondary); margin-top: 12px; font-weight: 600; display: flex; justify-content: space-between; align-items: center; gap: var(--space-3); flex-wrap: wrap; }

    .repeat-chip {
        font-size: var(--fs-xs); background: var(--warning-bg); color: var(--status-escalated-text);
        padding: 2px 6px; border-radius: var(--radius-sm); margin-left: 5px;
        vertical-align: top; border: 1px solid var(--status-escalated-border);
    }
    /* A badge is one line, like the status pill above it. Only where the table has no room left for that
       (data-wcc-tight, set by js/wcc-ui.js: a small window or a long language) may it take two even lines. */
    .repeat-chip, .idle-chip { display: inline-block; max-width: 100%; white-space: nowrap; }
    .repeat-chip { margin-left: 0; }   /* it stands under the machine name as often as behind it */
    table[data-wcc-tight] .repeat-chip, table[data-wcc-tight] .idle-chip { white-space: normal; text-wrap: balance; line-height: 1.25; }
    .hold-chip { background: var(--warning-bg) !important; color: var(--warning) !important; border: 1px solid var(--warning-border) !important; }
    .idle-chip {
        display: inline-block; margin-top: 6px; font-size: var(--fs-xs);
        background: rgba(168, 85, 247, 0.15); color: #c084fc;
        padding: 3px 8px; border-radius: var(--radius-sm);
        border: 1px solid rgba(168, 85, 247, 0.4); font-weight: bold;
    }
    .light-theme .idle-chip { background: #f3e8ff; color: #7e22ce; border-color: #d8b4fe; }
    .comment-bubble {
        background: var(--surface-1);
        padding: 8px 12px; border-radius: var(--radius-sm);
        border-left: 3px solid var(--accent);
    }

/* A ticket the current workflow cannot move has to be impossible to scroll past, because it
   will not resolve itself and nothing else in this list is going to mention it. Red, and
   breathing - but it stops breathing for anyone who has asked their system not to animate
   things, where the colour and the border carry it on their own. */
.action-btn.btn-void-fill {
    background: var(--danger-bg);
    color: var(--danger);
    border: 1px solid var(--danger);
    font-weight: 800;
    letter-spacing: 0.02em;
    animation: wcc-void-pulse 1.6s ease-in-out infinite;
}
.action-btn.btn-void-fill:hover {
    background: var(--danger);
    color: #fff;
    animation: none;
}
@keyframes wcc-void-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.55); }
    50%      { box-shadow: 0 0 0 7px rgba(239, 68, 68, 0); }
}
@media (prefers-reduced-motion: reduce) {
    .action-btn.btn-void-fill { animation: none; box-shadow: 0 0 0 2px rgba(239, 68, 68, 0.5); }
}
</style>
<?php include __DIR__ . '/../nav.php'; ?>

<script nonce="<?= WCC_CN ?>">
    async function submitComment(ticketId) {
        const input = document.getElementById('commentInput_' + ticketId);
        const text = input.value.trim();
        if (!text) return;

        try {
            const res = await fetch('/api/add_comment.php', {
                method: 'POST',
                headers: wccJsonHeaders(),
                body: JSON.stringify(wccWithCsrf({ ticket_id: ticketId, comment_text: text }))
            });
            const data = await res.json();
            if (data.status === 'success') {
                input.value = '';
                refreshComments(ticketId);
            } else {
                showToast(data.message || (typeof t === 'function' ? t('ticket.comment_failed') : 'Failed to add comment'), 'error');
            }
        } catch (err) {
            console.error(err);
            showToast(typeof t === 'function' ? t('ticket.comment_error') : 'Error submitting comment', 'error');
        }
    }

    async function refreshComments(ticketId) {
        try {
            const res = await fetch('/api/get_comments.php?ticket_id=' + encodeURIComponent(ticketId));
            const data = await res.json();
            if (data.status === 'success') {
                const container = document.getElementById('commentsList_' + ticketId);
                if (container) {
                    container.innerHTML = data.html;
                }
            }
        } catch (e) {
            console.error('Error fetching comments:', e);
        }
    }
</script>

<main class="dashboard-container">
    <div class="page-header">
        <h1 data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; flex-wrap: wrap; gap: 10px;">
            <?= __e('ticket.active_title') ?>
            <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.6em; color: var(--text-secondary); font-weight: 500; background: var(--surface-1); padding: 4px 12px; border-radius: var(--radius-full); border: 1px solid var(--panel-border); margin-left: 5px;">
                <?= count($tickets) ?> <?= __e('ticket.active.count_detail', ['open' => (string)(int)$count_not_overtaken, 'review' => (string)(int)$count_review, 'hold' => (string)(int)$count_hold]) ?>
            </span>
        </h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px;"><a href="/hub.php" class="nav-btn">🏠 <?= __e('common.hub') ?></a><?php if ($can_register): ?><a href="../register.php" class="nav-btn primary">+ <?= __e('ticket.new_ticket') ?></a><?php endif; ?></div>
    </div>

    <div class="health-panel">
        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; margin-bottom: 10px; align-items: flex-end; gap: var(--space-3); flex-wrap: wrap;">
            <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: 1.1em; letter-spacing: 1px;">🏭 <?= __e('health.factory_title') ?></span>
            <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: <?= htmlspecialchars((string)($health_var), ENT_QUOTES, 'UTF-8') ?>; font-size: 1.4em;"><?= __e('health.available_now', ['pct' => $health_pct]) ?></span>
        </div>
        <div data-cn="<?= WCC_CN ?>" data-css="width: 100%; background: rgba(0,0,0,0.2); border-radius: 10px; height: 12px; overflow: hidden; box-shadow: inset 0 1px 3px rgba(0,0,0,0.5);" role="img" aria-label="<?= __e('health.uptime_aria', ['pct' => $health_pct]) ?>">
            <div data-cn="<?= WCC_CN ?>" data-css="width: <?= htmlspecialchars((string)($health_pct), ENT_QUOTES, 'UTF-8') ?>%; background: <?= htmlspecialchars((string)($health_var), ENT_QUOTES, 'UTF-8') ?>; height: 100%; transition: width 1.5s ease-in-out;"></div>
        </div>
        <div class="health-meta">
            <span><?= __e('health.machines_operational', ['up' => $total_machines - $down_machines, 'total' => $total_machines]) ?></span>
            <span data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 10px; flex-wrap: wrap;">
                <?php /* MTBF in plain words; with no failure this month there is no average to show, and the
                         chip says so instead of a bare dash. It is the PLANT figure - every machine's running time over
                         the failures - so the title says so, and the number is grouped as on the PM Calendar: an
                         unexplained "113696 h" read as a mistake (UX walkthrough, OP-39) */ ?>
                <span class="health-chip" data-cn="<?= WCC_CN ?>" data-css="background: var(--success-bg); border-color: var(--success-border); color: var(--success);"
                      title="<?= $op_kpis['mtbf'] === null ? htmlspecialchars(__n('health.mtbf_title', 0, ['from' => (string)$op_kpis['from'], 'to' => (string)$op_kpis['to']]), ENT_QUOTES, 'UTF-8') : __e('pm.mtbf_chip_title', ['from' => (string)$op_kpis['from'], 'to' => (string)$op_kpis['to'], 'machines' => (int)($op_kpis['machines'] ?? 0), 'failures' => (int)$op_kpis['failures']]) ?>">
                    🛡️ <?= __e('health.mtbf_plain') ?> <strong><?= $op_kpis['mtbf'] === null ? __e('health.mtbf_none') : htmlspecialchars(__('health.hours', ['n' => number_format((float)$op_kpis['mtbf'], 1, '.', "\u{202F}")]), ENT_QUOTES, 'UTF-8') ?></strong>
                </span>
                <span class="health-chip" data-cn="<?= WCC_CN ?>" data-css="background: var(--warning-bg); border-color: var(--warning-border); color: var(--warning);"
                      title="<?= htmlspecialchars(__('health.labour_title', ['from' => (string)$op_kpis['from'], 'to' => (string)$op_kpis['to']]), ENT_QUOTES, 'UTF-8') ?>">
                    🔧 <?= __e('health.repair_labour') ?> <strong><?= htmlspecialchars(__('health.minutes', ['n' => (string)$op_kpis['labour']]), ENT_QUOTES, 'UTF-8') ?></strong>
                </span>
            </span>
        </div>
    </div>

    <div class="table-wrap">
    <table class="data-table table-cards" id="activeTicketsTable" data-cn="<?= WCC_CN ?>" data-css="width: 100%;">
        <thead>
            <tr>
                <th><?= __e('th.ticket_id') ?></th>
                <th><?= __e('th.equipment_details') ?></th>
                <th><?= __e('th.priority') ?></th>
                <th><?= __e('th.status') ?></th>
                <th><?= __e('th.ongoing_time') ?></th>
                <th><?= __e('th.announced_by') ?></th>
                <th><?= __e('ticket.active.th_pic') ?></th>
                <th><?= __e('th.actions') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($tickets) > 0): ?>
                <?php foreach ($tickets as $ticket):
                    $safe_timestamp = str_replace(' ', 'T', $ticket['created_at']);
                    
                    // Stage logic
                    $isPending = in_array($ticket['status'], ['PENDING', 'IN_PROGRESS', 'HOLD']);
                    $stage2_safe = null;
                    $stage1_duration = "00m 00s";
                    if ($isPending && !empty($actions_by_ticket[$ticket['ticket_id']])) {
                        $acts = $actions_by_ticket[$ticket['ticket_id']];
                        $last_act = end($acts);
                        $stage2_start = $last_act['timestamp_logged'];
                        $stage2_safe = str_replace(' ', 'T', $stage2_start);
                        
                        $created_ts = strtotime((string)$ticket['created_at']);
                        $taken_ts = strtotime($stage2_start);
                        $diff = max(0, $taken_ts - $created_ts);
                        
                        if ($diff >= 3600) {
                            $stage1_duration = sprintf("%02dh %02dm %02ds", floor($diff / 3600), floor(($diff % 3600) / 60), $diff % 60);
                        } else {
                            $stage1_duration = sprintf("%02dm %02ds", floor($diff / 60), $diff % 60);
                        }
                    }
                    /* on hold: why, and since when (the hold timer counts from the hold, not from the last action) */
                    $hold = ($ticket['status'] === 'HOLD') ? $wcc_hold_info($actions_by_ticket[$ticket['ticket_id']] ?? []) : null;
                    if ($hold !== null && $hold['since'] !== '') {
                        $stage2_safe = str_replace(' ', 'T', $hold['since']);
                    }

                    $form_date = !empty($ticket['report_date']) ? $ticket['report_date'] . ' ' . $ticket['report_time'] : $ticket['created_at'];
                    $long_date = wcc_date('d M Y, H:i:s', strtotime($form_date));
                    /* OP-95 (David 2026-10-30): the state's own clock and IDLE stay on when the ticket was entered; a separate
                       counter runs from when the breakdown occurred - the report, or an earlier first entry, where downtime
                       starts too. Calendar time: only the start is shared with the KPIs, not their working minutes. */
                    $entered_ts = (int)strtotime((string)$ticket['created_at']);
                    $report_ts = wcc_ticket_reported_ts($ticket['report_date'] ?? null, $ticket['report_time'] ?? null);
                    $down_win = $report_ts !== null ? wcc_kpi_downtime_window($ticket, $actions_by_ticket[$ticket['ticket_id']] ?? []) : null;
                    $down_ts = $down_win['start'] ?? $report_ts ?? $entered_ts;
                    /* OP-95 (David 2026-11-04): "since ticket is created, so ticket lifetime is also caught, work start time
                       is a separate parameter". The lifetime counts from created_at and the page lists open tickets only, so
                       it runs until the ticket closes. */
                    $work_ts = wcc_kpi_first_work_start($actions_by_ticket[$ticket['ticket_id']] ?? []);
                    $stat = $ticket['status'];
                    $prio = !empty($ticket['priority']) ? strtolower((string)$ticket['priority']) : 'normal';

                    // The Idle Ticket Logic (Over 45 mins and nobody has taken it)
                    $minutes_open = round((time() - strtotime((string)$ticket['created_at'])) / 60);
                    $isIdle = ($stat == 'OPEN' && $minutes_open > 45);
                    $isRepeat = ($ticket['recent_count'] >= 2);

                    // Row Styling Hierarchy
                    if ($isIdle) {
                        $rowClass = "priority-idle";
                    } elseif ($prio == 'critical' && $isRepeat) {
                        $rowClass = "priority-critical-repeat";
                    } elseif ($isRepeat) {
                        $rowClass = "priority-repeat";
                    } else {
                        $rowClass = "priority-" . $prio;
                    }

                    $badgeClass = "badge-" . $prio;
                    $dot = ($prio=='critical')?'🔴':(($prio=='high')?'🟠':(($prio=='low')?'🟢':'🔵'));
                ?>
                    <tr class="<?= htmlspecialchars((string)($rowClass), ENT_QUOTES, 'UTF-8') ?> parent-row" data-id="<?= htmlspecialchars((string)$ticket['ticket_id']) ?>">
                        <td class="at-id" data-label="<?= __e('th.ticket_id') ?>" data-cn="<?= WCC_CN ?>" data-css="font-weight: 600; color: var(--text-accent);">
                            <span class="row-arrow">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                            </span>
                            <?= htmlspecialchars((string)$ticket['ticket_id']) ?>
                        </td>

                        <td data-label="<?= __e('nav.equipment') ?>">
                          <div class="at-stack">
                            <div data-cn="<?= WCC_CN ?>" data-css="font-weight: 700; color: var(--text-accent); font-size: 0.95em; line-height: 1.3;">
                                <?= htmlspecialchars($ticket['equip_name'] ?? __('ticket.unknown_machine')) ?>
                                <?php if($isRepeat): ?>
                                    <span class="repeat-chip">⚠️ <?= __e('ticket.repeat_offender') ?></span>
                                <?php endif; ?>
                            </div>
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size: var(--fs-sm); color: var(--text-secondary); margin-top: 2px; font-weight: 500;">
                                <?= !empty($ticket['asset_uuid']) ? htmlspecialchars((string)$ticket['asset_uuid']) : '' ?>
                            </div>
                            <?php if(!empty($ticket['pl_name'])): ?>
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size: var(--fs-xs); color: var(--text-muted); margin-top: 3px; font-weight: 600; background: rgba(0,0,0,0.2); padding: 2px 6px; border-radius: 4px; display: inline-block;">
                                🏭 <?= htmlspecialchars((string)$ticket['pl_name']) ?>
                            </div>
                            <?php endif; ?>
                          </div>
                        </td>

                        <td data-label="<?= __e('th.priority') ?>"><span class="prio-badge <?= htmlspecialchars((string)($badgeClass), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)($dot), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars(__enum('ticket.prio', $prio)) ?></span></td>

                        <td data-label="<?= __e('th.status') ?>">
                          <div class="at-stack">
                            <?php
                            $class = ($stat=='OPEN') ? 'status-open' : (($stat=='ESCALATED') ? 'status-escalated' : (($stat=='HOLD') ? 'status-escalated' : 'status-pending'));
                            if ($stat == 'HOLD') {
                                echo "<span class='$class hold-chip'>" . htmlspecialchars(__('ticket.on_hold')) . "</span>";
                                /* why it waits - the row used to give no reason at all (walkthrough 2026-10-15) */
                                if ($hold !== null && $hold['parsed']) {
                                    if ($hold['reason'] !== '') {
                                        echo "<div class='at-hold-reason'>⏸ " . htmlspecialchars($wcc_hold_reason($hold['reason'])) . "</div>";
                                    }
                                    if ($hold['explanation'] !== '') {
                                        echo "<div class='at-hold-expl' title='" . htmlspecialchars((string)$hold['explanation'], ENT_QUOTES, 'UTF-8') . "'>"
                                            . htmlspecialchars(mb_strimwidth($hold['explanation'], 0, 90, '…', 'UTF-8')) . "</div>";
                                    }
                                }
                            } elseif ($stat == 'ESCALATED') {
                                /* the latest real escalation target, by name; 'None' is the placeholder, not a person */
                                $esc_to = __('common.unknown');
                                if (!empty($actions_by_ticket[$ticket['ticket_id']])) {
                                    foreach (array_reverse($actions_by_ticket[$ticket['ticket_id']]) as $act) {
                                        if ($wcc_escalated($act['escalated_to'] ?? '')) {
                                            $esc_to = $wcc_person($act['escalated_to']);
                                            break;
                                        }
                                    }
                                }
                                echo "<span class='$class'>" . htmlspecialchars(__enum('ticket.state', $stat)) . "</span>";
                                echo "<br><span class='esc-to' data-cn='{$GLOBALS['WCC_CN']}' data-css='display: inline-block; margin-top: 6px; font-size: 0.85em; background: rgba(249, 115, 22, 0.15); color: #f97316; padding: 4px 10px; border-radius: var(--radius-sm, 6px); border: 1px solid rgba(249, 115, 22, 0.4); font-weight: 800; max-width: 160px; white-space: normal; line-height: 1.2; text-align: center; text-transform: uppercase;'>👉 " . htmlspecialchars($esc_to) . "</span>";
                            } else {
                                echo "<span class='$class'>" . htmlspecialchars(__enum('ticket.state', $stat)) . "</span>";
                            }

                            /* OP-71: a repair entry starts before the report */
                            if (!empty($ticket['backfill'])) {
                                echo "<br><span class='backfill-chip' data-backfill='ticket' title='" . htmlspecialchars(__('ticket.backfill.ticket_badge_title'), ENT_QUOTES, 'UTF-8') . "'>" . htmlspecialchars(__('ticket.backfill.badge')) . "</span>";
                            }

                            // The IDLE Warning Badge
                            if ($isIdle) {
                                echo "<br><span class='idle-chip'>⏳ " . htmlspecialchars(__('ticket.idle_badge')) . "</span>";
                            }
                            ?>
                          </div>
                        </td>

                        <?php /* Each timer is labelled with what it measures in this status (walkthrough 2026-10-15:
                                 a timer called "Repair" ran while nobody had taken the ticket - that is waiting):
                                   OPEN / ESCALATED   waiting for a technician, live from registration;
                                   PENDING            registration until the work was logged, then waiting for
                                                      review or close-out, live from that log;
                                   HOLD               registration until the hold, then on hold, live from the hold. */ ?>
                        <td data-label="<?= __e('th.ongoing_time') ?>">
                          <div class="at-stack at-time">
                            <div class="at-reported">
                                <?= __e('ticket.active.reported_at') ?> <strong title="<?= htmlspecialchars((string)($long_date), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(wcc_date('d M, H:i', (int)strtotime($form_date)), ENT_QUOTES, 'UTF-8') ?></strong>
                            </div>
                            <?php if ($report_ts !== null && $entered_ts - $report_ts > 600): /* back-dated, as Event History marks it past 10 minutes */ ?>
                            <div class="at-entered"><?= __e('ticket.active.entered_at') ?> <strong title="<?= htmlspecialchars(wcc_date('d M Y, H:i:s', $entered_ts), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(wcc_date('d M, H:i', $entered_ts), ENT_QUOTES, 'UTF-8') ?></strong></div>
                            <?php endif; ?>
                            <?php if (!$isPending): ?>
                                <div class="at-time-row">
                                    <span class="at-time-label"><?= __e('ticket.active.t_waiting_tech') ?></span>
                                    <span class="live-timer at-timer at-timer-wait" data-start="<?= htmlspecialchars((string)($safe_timestamp), ENT_QUOTES, 'UTF-8') ?>">...</span>
                                </div>
                            <?php else: ?>
                                <div class="at-time-row">
                                    <span class="at-time-label"><?= __e($stat === 'HOLD' ? 'ticket.active.t_until_hold' : 'ticket.active.t_until_logged') ?></span>
                                    <span class="at-timer at-timer-done"><?= htmlspecialchars((string)($stage1_duration), ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <div class="at-time-row">
                                    <span class="at-time-label"><?= __e($stat === 'HOLD' ? 'ticket.active.t_on_hold' : 'ticket.active.t_waiting_close') ?></span>
                                    <span class="live-timer at-timer <?= $stat === 'HOLD' ? 'at-timer-hold' : 'at-timer-pending' ?>" data-start="<?= htmlspecialchars((string)($stage2_safe), ENT_QUOTES, 'UTF-8') ?>">...</span>
                                </div>
                            <?php endif; ?>
                            <div class="at-clock" data-clock="lifetime">
                                <span class="at-time-label"><?= __e('ticket.active.t_lifetime') ?></span>
                                <span class="live-timer at-clock-val" data-bare="1" data-start="<?= htmlspecialchars(date('Y-m-d\TH:i:s', $entered_ts), ENT_QUOTES, 'UTF-8') ?>">...</span>
                            </div>
                            <div class="at-clock" data-clock="work-start">
                                <span class="at-time-label"><?= __e('ticket.active.t_work_started') ?></span>
                                <?php if ($work_ts === null): ?>
                                <span class="at-clock-val at-clock-none"><?= __e('ticket.active.t_not_started') ?></span>
                                <?php else: ?>
                                <span class="at-clock-val at-clock-stamp" title="<?= htmlspecialchars(wcc_date('d M Y, H:i:s', $work_ts), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(wcc_date('d M, H:i', $work_ts), ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if (empty($ticket['machine_check'])): /* OP-98 F: a machine not found is no breakdown */ ?>
                            <div class="at-clock" data-clock="breakdown">
                                <span class="at-time-label"><?= __e('ticket.active.t_since_breakdown') ?></span>
                                <span class="live-timer at-clock-val" data-bare="1" data-start="<?= htmlspecialchars(date('Y-m-d\TH:i:s', $down_ts), ENT_QUOTES, 'UTF-8') ?>">...</span>
                            </div>
                            <?php endif; ?>
                          </div>
                        </td>
                        <td data-label="<?= __e('th.announced_by') ?>"><?= htmlspecialchars((string)(!empty($ticket['announced_by_fname']) ? $ticket['announced_by_fname'] : ($ticket['announced_by_uname'] ?? $ticket['announced_by']))) ?></td>

                        <td data-label="<?= __e('ticket.active.th_pic') ?>">
                            <div data-cn="<?= WCC_CN ?>" data-css="font-weight: 700; color: var(--text-accent);">👨‍🔧 <?= htmlspecialchars(!empty($ticket['pic_fname']) ? $ticket['pic_fname'] : ($ticket['pic_uname'] ?? ($ticket['pic'] ?? __('common.unassigned')))) ?></div>
                            <?php if (!empty($ticket['pic_unlisted'])): /* OP-69: kept as sent, marked */ ?>
                                <div class="pic-unlisted" data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; color: var(--warning);" title="<?= __e('ticket.pic_unlisted_hint') ?>">⚠ <?= __e('ticket.pic_unlisted') ?></div>
                            <?php endif; ?>
                        </td>

                        <td data-label="<?= __e('th.actions') ?>">
                          <div class="at-stack at-actions">
                            <?php $__stranded = wcc_ticket_stranded($ticket, $wf_mode); $__offered = 0; ?>
                            <?php if ($__stranded !== null && ($can_takeover || can('void_tickets'))): $__offered++; /* filling is a take-over, voiding is void_tickets: an operator met a page that refused both (2026-10-28) */ ?>
                                <a href="/_maint/void_or_fill.php?id=<?= urlencode((string)$ticket['ticket_id']) ?>"
                                   class="action-btn btn-void-fill"
                                   title="<?= htmlspecialchars($__stranded) ?>"><?= __e('ticket.void_or_fill') ?></a>
                            <?php elseif ($stat == 'OPEN' || $stat == 'ESCALATED'): ?>
                                <?php if ($can_takeover): $__offered++; ?>
                                <a href="/_maint/takeover.php?id=<?= urlencode((string)$ticket['ticket_id']) ?>" class="action-btn btn-take"><?= __e('ticket.takeover_btn') ?></a>
                                <?php endif; ?>
                            <?php elseif ($stat == 'PENDING' || $stat == 'IN_PROGRESS'): ?>
                                <?php if ($can_closeout): $__offered++; ?>
                                <a href="/_maint/closeout.php?id=<?= urlencode((string)$ticket['ticket_id']) ?>" class="action-btn btn-close"><?= __e('ticket.review_close') ?></a>
                                <?php endif; ?>
                            <?php elseif ($stat == 'HOLD'): ?>
                                <?php if ($can_takeover): $__offered++; ?>
                                <a href="/_maint/takeover.php?id=<?= urlencode((string)$ticket['ticket_id']) ?>" class="action-btn btn-take"><?= __e('ticket.resume_job') ?></a>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($can_hold && in_array($stat, ['OPEN', 'ESCALATED', 'PENDING', 'IN_PROGRESS', 'HOLD'], true)): $__offered++; ?>
                                <?php /* OP-64: any open ticket, also an untouched or stranded one; on a held ticket it changes the reason */ ?>
                                <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="openHoldModal('<?= htmlspecialchars(addslashes($ticket['ticket_id'])) ?>'); event.stopPropagation();" class="action-btn at-hold-btn"><?= __e($stat === 'HOLD' ? 'ticket.hold_change_reason_btn' : 'ticket.put_on_hold_btn') ?></button>
                            <?php endif; ?>
                            <?php if ($can_void): $__offered++; ?>
                                <button type="button" data-cn="<?= WCC_CN ?>" data-ticket="<?= htmlspecialchars((string)$ticket['ticket_id'], ENT_QUOTES, 'UTF-8') ?>" data-on-click="openVoidModal(this); event.stopPropagation();" class="action-btn at-void-btn"><?= __e('ticket.void_btn') ?></button>
                            <?php endif; ?>
                            <?php if ($__offered === 0): ?>
                                <span class="at-noaction" title="<?= __e('ticket.active.no_action') ?>">—<span class="visually-hidden"> <?= __e('ticket.active.no_action') ?></span></span>
                            <?php endif; ?>
                          </div>
                        </td>
                    </tr>

                    <tr class="child-row">
                        <td colspan="12">
                            <div class="child-content">
                                <?php
                                    $evClass = strtolower(trim((string)($ticket['event_class'] ?? 'failure')));
                                    if ($evClass === '') $evClass = 'failure';
                                    $evKey = 'ticket.event_class.' . $evClass;
                                    $evLabel = __($evKey);
                                    if ($evLabel === $evKey) {
                                        $evLabel = $evClass === 'setup' ? 'Setup / Changeover' : ($evClass === 'failure' ? 'Failure / Breakdown' : ucfirst(str_replace('_', ' ', $evClass)));
                                    }
                                    $evTone = match ($evClass) {
                                        'setup' => ['#f59e0b', 'rgba(245,158,11,0.15)', 'rgba(245,158,11,0.35)'],
                                        'induced' => ['#fb7185', 'rgba(239,68,68,0.12)', 'rgba(239,68,68,0.35)'],
                                        'inspection' => ['#38bdf8', 'rgba(56,189,248,0.12)', 'rgba(56,189,248,0.35)'],
                                        'no_fault' => ['#94a3b8', 'rgba(148,163,184,0.12)', 'rgba(148,163,184,0.3)'],
                                        'request' => ['#a78bfa', 'rgba(167,139,250,0.12)', 'rgba(167,139,250,0.35)'],
                                        default => ['#f87171', 'rgba(239,68,68,0.12)', 'rgba(239,68,68,0.35)'],
                                    };
                                ?>
                                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:6px;">
                                    <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: var(--fs-sm); text-transform: uppercase;"><?= __e('ticket.original_fault') ?></span>
                                    <span data-cn="<?= WCC_CN ?>" data-css="display:inline-block; padding:3px 10px; border-radius:999px; font-size:0.75rem; font-weight:700; letter-spacing:0.03em; color:<?= htmlspecialchars((string)($evTone[0]), ENT_QUOTES, 'UTF-8') ?>; background:<?= htmlspecialchars((string)($evTone[1]), ENT_QUOTES, 'UTF-8') ?>; border:1px solid <?= htmlspecialchars((string)($evTone[2]), ENT_QUOTES, 'UTF-8') ?>;"><?= htmlspecialchars($evLabel) ?></span>
                                    <?php if ($can_closeout): /* OP-99 H: a supervisor corrects it until the ticket closes */ ?>
                                        <button type="button" class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-ticket="<?= htmlspecialchars((string)$ticket['ticket_id'], ENT_QUOTES, 'UTF-8') ?>" data-class="<?= htmlspecialchars($evClass, ENT_QUOTES, 'UTF-8') ?>" data-on-click="openEventClassModal(this)"><?= __e('ticket.event_class_correct') ?></button>
                                    <?php endif; ?>
                                </div>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.95em; line-height: 1.4; display: inline-block; margin-top: 5px; margin-bottom: 10px;"><?= nl2br(htmlspecialchars((string)$ticket['fault_desc'])) ?></span>

                                <?php if (!empty($actions_by_ticket[$ticket['ticket_id']])): ?>
                                    <div data-cn="<?= WCC_CN ?>" data-css="border-top: 1px solid var(--panel-border); padding-top: 15px; margin-top: 5px;">
                                        <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: var(--fs-sm); text-transform: uppercase; margin-bottom: 10px; display: block;"><?= __e('ticket.intervention_timeline') ?></span>
                                        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; flex-direction: column; gap: 10px;">
                                            <?php foreach($actions_by_ticket[$ticket['ticket_id']] as $idx => $act): ?>
                                                <?= wcc_ticket_timeline_entry($act, 'hub') ?>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <?= wcc_ticket_photos_html($photos_by_ticket[$ticket['ticket_id']] ?? []) ?>

                                <!-- Relational Comments Feed -->
                                <div data-cn="<?= WCC_CN ?>" data-css="border-top: 1px solid var(--panel-border); padding-top: 15px; margin-top: 15px;">
                                    <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: var(--fs-sm); text-transform: uppercase; margin-bottom: 10px; display: block;">💬 <?= __e('ticket.live_comments') ?></span>

                                    <div class="comments-container" id="commentsList_<?= htmlspecialchars((string)$ticket['ticket_id']) ?>" data-cn="<?= WCC_CN ?>" data-css="max-height: 300px; overflow-y: auto; display: flex; flex-direction: column; gap: 8px; margin-bottom: 10px; padding-right: 5px;">
                                        <?php if (!empty($comments_by_ticket[$ticket['ticket_id']])): ?>
                                            <?php foreach($comments_by_ticket[$ticket['ticket_id']] as $cmt): ?>
                                                <div class="comment-bubble">
                                                    <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: var(--fs-sm);">
                                                        <strong class="cmt-author" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-primary);"><?= htmlspecialchars($wcc_person($cmt['user_name'])) ?></strong>
                                                        <span data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary);"><?= htmlspecialchars(wcc_date('M d, H:i', strtotime((string)$cmt['created_at']))) ?><?= wcc_entry_marks_html($cmt['made_at'] ?? null, (string)$cmt['created_at'], $cmt['after_state'] ?? null) ?></span>
                                                    </div>
                                                    <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.95em; color: var(--text-primary);">
                                                        <?= nl2br(htmlspecialchars((string)$cmt['comment_text'])) ?>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <div data-cn="<?= WCC_CN ?>" data-css="font-size: var(--fs-sm); color: var(--text-muted); font-style: italic;"><?= __e('ticket.no_comments_yet') ?></div>
                                        <?php endif; ?>
                                    </div>

                                    <!-- Add Comment Form -->
                                    <?php /* the input may shrink (min-width:0 in .at-comment-row) so Send stays inside the card on a phone */ ?>
                                    <div class="at-comment-row">
                                        <input type="text" id="commentInput_<?= htmlspecialchars((string)$ticket['ticket_id']) ?>" placeholder="<?= __e('ticket.comment_placeholder') ?>" aria-label="<?= __e('ticket.comment_placeholder') ?> <?= htmlspecialchars((string)$ticket['ticket_id']) ?>" data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-radius: var(--radius-sm); border: 1px solid var(--text-accent); background: var(--input-bg); color: var(--text-primary); box-sizing: border-box;" data-on-keypress="if(event.key === 'Enter') submitComment('<?= htmlspecialchars(addslashes($ticket['ticket_id'])) ?>')">
                                        <button data-cn="<?= WCC_CN ?>" data-on-click="submitComment('<?= htmlspecialchars(addslashes($ticket['ticket_id'])) ?>')" class="action-btn btn-take" data-css="margin: 0; padding: 0 20px;"><?= __e('common.send') ?></button>
                                    </div>
                                </div>

                            </div>
                        </td>
                    </tr>

                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="12"><div class="wcc-empty"><span class="empty-icon" aria-hidden="true">🎉</span><p><?= __e('ticket.no_active') ?></p></div></td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>

    <div class="page-header" data-cn="<?= WCC_CN ?>" data-css="margin-top: 50px; margin-bottom: 15px;">
        <h2 data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin: 0; font-size: var(--fs-xl);">🛠️ <?= __e('ticket.pending_wos') ?></h2>
        <div>
            <?php if ($can_pm_calendar): ?>
            <a href="/_maint/pm_calendar.php" class="nav-btn primary">🗓️ <?= __e('ticket.open_pm_calendar') ?></a>
            <?php endif; ?>
        </div>
    </div>

    <div class="table-wrap">
    <table class="data-table table-cards">
        <thead>
            <tr>
                <th><?= __e('th.wo_num') ?></th>
                <th><?= __e('th.title_instructions') ?></th>
                <th><?= __e('th.target_equipment') ?></th>
                <th><?= __e('th.scheduled_date') ?></th>
                <th><?= __e('th.assigned_tech') ?></th>
                <th><?= __e('th.actions') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($active_wos) > 0): ?>
                <?php foreach ($active_wos as $wo):
                    $diff = (strtotime($db_today) - strtotime((string)$wo['scheduled_date'])) / (60 * 60 * 24);
                    if ($wo['status'] !== 'Scheduled') { $diff = -1; }   /* work in flight is not overdue (inc/workorders.php), whatever its date */
                    $rowStyle = "";
                    if ($diff > 0) $rowStyle = "background: var(--danger-bg); border-left: 4px solid var(--red-500);";
                    elseif ($diff == 0) $rowStyle = "background: var(--warning-bg); border-left: 4px solid var(--amber-500);";
                ?>
                    <tr data-cn="<?= WCC_CN ?>" data-css="<?= htmlspecialchars((string)($rowStyle), ENT_QUOTES, 'UTF-8') ?>">
                        <td data-label="<?= __e('th.wo_num') ?>" data-cn="<?= WCC_CN ?>" data-css="font-weight: 600; color: var(--text-accent);">
                            WO-<?= htmlspecialchars((string)$wo['wo_id']) ?>
                            <?php if ($diff > 0): ?>
                                <br><span data-cn="<?= WCC_CN ?>" data-css="display:inline-block; margin-top:6px; font-size:var(--fs-xs); background: var(--danger-bg); color: var(--danger); padding: 3px 10px; border-radius: var(--radius-full); border: 1px solid var(--danger-border); font-weight: 800; letter-spacing: 0.5px;"><?= __e('common.overdue') ?></span>
                            <?php elseif ($diff == 0): ?>
                                <br><span data-cn="<?= WCC_CN ?>" data-css="display:inline-block; margin-top:6px; font-size:var(--fs-xs); background: var(--warning-bg); color: var(--warning); padding: 3px 10px; border-radius: var(--radius-full); border: 1px solid var(--warning-border); font-weight: 800; letter-spacing: 0.5px;"><?= __e('common.today') ?></span>
                            <?php endif; ?>
                        </td>
                        <td data-label="<?= __e('th.title') ?>"><strong data-cn="<?= WCC_CN ?>" data-css="color: var(--text-primary);"><?= htmlspecialchars((string)$wo['title']) ?></strong>
                            <?php
                                $wo_stat = $wo['status'];
                                $stat_col = $wo_stat === 'In Progress' ? 'var(--info, #38bdf8)' : 'var(--text-secondary)';
                            ?>
                            <br><span data-cn="<?= WCC_CN ?>" data-css="font-size:var(--fs-xs); color: <?= htmlspecialchars((string)($stat_col), ENT_QUOTES, 'UTF-8') ?>; font-weight:600;"><?= htmlspecialchars(__enum('wo.status', (string)$wo_stat)) ?></span>
                        </td>
                        <td data-label="<?= __e('nav.equipment') ?>"><?= htmlspecialchars($wo['equip_name'] ?? __('common.unknown')) ?></td>
                        <td data-label="<?= __e('th.scheduled_date') ?>" data-cn="<?= WCC_CN ?>" data-css="font-weight: bold;">
                            <?php if ($diff > 0): ?>
                                <span data-cn="<?= WCC_CN ?>" data-css="color: var(--danger); margin-right: 5px;">⚠️</span>
                            <?php elseif ($diff == 0): ?>
                                <span data-cn="<?= WCC_CN ?>" data-css="color: var(--warning); margin-right: 5px;">⚠️</span>
                            <?php endif; ?>
                            <span data-cn="<?= WCC_CN ?>" data-css="<?= $diff > 0 ? 'color: var(--danger);' : ($diff == 0 ? 'color: var(--warning);' : '') ?>"><?= htmlspecialchars((string)$wo['scheduled_date']) ?></span>
                        </td>
                        <td data-label="<?= __e('th.assigned_to') ?>">👨‍🔧 <?= htmlspecialchars($wo['assigned_user'] ?? __('common.unassigned')) ?></td>
                        <td data-label="<?= __e('th.actions') ?>">
                            <?php if ($can_wo_takeover): ?>
                            <a href="/_maint/wo_takeover.php?wo_id=<?= urlencode((string)$wo['wo_id']) ?>" class="action-btn btn-take"><?= __e('ticket.takeover_btn') ?></a>
                            <?php else: ?>
                            <span class="at-noaction" title="<?= __e('ticket.active.no_action') ?>">—<span class="visually-hidden"> <?= __e('ticket.active.no_action') ?></span></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="6"><div class="wcc-empty"><span class="empty-icon" aria-hidden="true">📭</span><p><?= __e('wo.no_pending') ?></p></div></td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
</main>

<!-- HOLD MODAL -->
<?php $wcc_hold_confirm = 'submitHold()'; include __DIR__ . '/../inc/hold_modal.php';   /* OP-64: one dialog, the server's reasons and limit */ ?>

<?php if ($can_void): /* OP-99 G: the reason and the rules are api/submit_void.php's, as on the VOID / FILL page */ ?>
<div id="voidModal" class="wcc-modal" role="dialog" aria-modal="true" aria-labelledby="voidModalTitle">
    <div class="wcc-modal-content wcc-modal-sm">
        <div class="wcc-modal-header">
            <h3 id="voidModalTitle"><?= __e('ticket.void_confirm') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('voidModal')" aria-label="<?= __e('btn.close') ?>">&times;</button>
        </div>
        <input type="hidden" id="void_ticket_id">
        <p data-cn="<?= WCC_CN ?>" data-css="margin: 0 0 12px; color: var(--text-secondary); font-size: var(--fs-sm);"><?= __e('ticket.void_hint') ?></p>
        <div class="field">
            <label for="void_reason"><?= __e('ticket.void_reason_label') ?></label>
            <textarea id="void_reason" rows="3" required data-min="<?= (int)WCC_VOID_REASON_MIN ?>" placeholder="<?= __e('ticket.void_reason_placeholder') ?>"></textarea>
        </div>
        <div class="wcc-modal-footer">
            <button type="button" class="btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('voidModal')"><?= __e('btn.cancel') ?></button>
            <button type="button" class="btn at-void-btn" id="voidConfirmBtn" data-cn="<?= WCC_CN ?>" data-on-click="submitVoid()"><?= __e('ticket.void_confirm') ?></button>
        </div>
    </div>
</div>
<?php endif; ?>
<?php if ($can_closeout) { include __DIR__ . '/../inc/event_class_modal.php'; }   /* OP-99 H */ ?>

<script nonce="<?= WCC_CN ?>">
    function openHoldModal(ticketId) {
        document.getElementById('hold_ticket_id').value = ticketId;
        openWccModal('holdModal');
    }

    function openVoidModal(btn) {
        document.getElementById('void_ticket_id').value = btn.getAttribute('data-ticket');
        document.getElementById('void_reason').value = '';
        openWccModal('voidModal');
    }

    async function submitVoid() {
        const box = document.getElementById('void_reason');
        const reason = box.value.trim();
        if (reason.length < parseInt(box.getAttribute('data-min'), 10)) {
            showToast(typeof t === 'function' ? t('ticket.void_need_reason') : 'Say why this ticket is being voided.', 'warning');
            box.focus();
            return;
        }
        const btn = document.getElementById('voidConfirmBtn');
        btn.disabled = true;
        try {
            const res = await fetch('/api/submit_void.php', {
                method: 'POST',
                headers: wccJsonHeaders(),
                body: JSON.stringify(wccWithCsrf({ ticket_id: document.getElementById('void_ticket_id').value, reason: reason }))
            });
            const data = await res.json();
            if (data.status === 'success') {
                showToast(data.message, 'success');
                setTimeout(function () { window.location.reload(); }, 600);
            } else {
                showToast(data.message || (typeof t === 'function' ? t('ticket.could_not_void') : 'Could not void the ticket.'), 'error');
                btn.disabled = false;
            }
        } catch (e) {
            showToast(typeof t === 'function' ? t('common.network_error') : 'Network error.', 'error');
            btn.disabled = false;
        }
    }

    async function submitHold() {
        const ticketId = document.getElementById('hold_ticket_id').value;
        const hv = wccHoldValues();   /* inc/hold_modal.php */
        if (!hv.ok) { showToast(hv.message, 'warning'); return; }
        const reason = hv.reason;
        const explanation = hv.explanation;

        const payload = {
            ticket_id: ticketId,
            reason: reason,
            explanation: explanation
        };

        try {
            const res = await fetch('/api/submit_hold.php', {
                method: 'POST',
                headers: wccJsonHeaders(),
                body: JSON.stringify(wccWithCsrf(payload))
            });
            const data = await res.json();
            if (data.status === 'success') {
                if (typeof showToast === 'function') {
                    showToast(data.message || (typeof t === 'function' ? t('ticket.put_on_hold') : 'Ticket put on hold.'), 'success');
                }
                setTimeout(function () { window.location.reload(); }, 600);
            } else {
                showToast((typeof t === 'function' ? t('common.error') : 'Error') + ': ' + (data.message || (typeof t === 'function' ? t('common.action_failed') : 'Could not put ticket on hold.')), 'error');
            }
        } catch (e) {
            showToast(typeof t === 'function' ? t('common.network_error') : 'Network error.', 'error');
        }
    }

    function updateTimers() {
        const timers = document.querySelectorAll('.live-timer');
        const now = new Date();
        timers.forEach(timer => {
            const startTime = new Date(timer.getAttribute('data-start'));
            if (isNaN(startTime)) { timer.innerText = (typeof t === 'function' ? t('common.time_error') : 'Time Error'); return; }
            const diff = now - startTime;
            if (diff < 0) { timer.innerText = (typeof t === 'function' ? t('common.just_now') : 'Just now…'); return; }
            const d = Math.floor(diff / (1000 * 60 * 60 * 24));
            const h = Math.floor((diff / (1000 * 60 * 60)) % 24);
            const m = Math.floor((diff / 1000 / 60) % 60);
            const s = Math.floor((diff / 1000) % 60);
            let timeString = "";
            if (d > 0) timeString += d + "d ";
            if (h > 0 || d > 0) timeString += String(h).padStart(2, '0') + "h ";
            timeString += String(m).padStart(2, '0') + "m " + String(s).padStart(2, '0') + "s";
            timer.innerText = (timer.hasAttribute('data-bare') ? '' : "⏱️ ") + timeString;
        });
    }

    window.onload = function() {
        updateTimers();
        setInterval(updateTimers, 1000);

        /* OP-104: a link that names a ticket (?ticket=...) opens its row; one that is no longer listed changes nothing */
        const wanted = new URLSearchParams(window.location.search).get('ticket');
        const row = wanted ? Array.from(document.querySelectorAll('.parent-row')).find(function (r) { return r.getAttribute('data-id') === wanted; }) : null;
        if (row) {
            if (!row.classList.contains('is-expanded')) { row.click(); }
            row.scrollIntoView({ block: 'center' });
        }

        // Poll for new comments in expanded accordions
        setInterval(function() {
            const expandedRows = document.querySelectorAll('.parent-row.is-expanded');
            expandedRows.forEach(row => {
                const ticketId = row.getAttribute('data-id');
                if (ticketId) {
                    refreshComments(ticketId);
                }
            });
        }, 3000);
    };
</script>
</body>
</html>
