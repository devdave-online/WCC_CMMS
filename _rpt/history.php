<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_history');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/client_actions.php';   /* X-09: comment marks (made / synced / after close-out) */
require_once __DIR__ . '/../inc/kpi.php';
$pdo = get_wcc_db_connection();

/* People by name, not badge number (F006): "escalated to" and comment authors are stored as whatever
   the write path stamped (a badge from wcc_tech_name(), now and then a username) and are resolved here for
   display only - the archive is never rewritten. No match shows the value as stored; the 'None' placeholder
   and empty values are left alone. Same rule as _maint/active_tickets.php. */
require_once __DIR__ . '/../inc/techident.php';
$wcc_person = static function ($stored): string {
    $v = trim((string)$stored);
    if ($v === '' || strcasecmp($v, 'None') === 0) {
        return (string)$stored;
    }
    return wcc_resolve_badge_to_name($v);
};

try {
    $load_all = isset($_GET['all']) && $_GET['all'] == 1;
    $limit_clause = $load_all ? "" : "LIMIT 50";
    
    /* CLOSED and VOIDED. A voided ticket never happened as a repair - which is why every KPI
       query in the application still says `status = 'CLOSED'` and so excludes it untouched - but
       it did happen as an event on that machine, and the record says who voided it and why. */
    $countStmt = $pdo->query("SELECT COUNT(*) FROM active_tickets WHERE UPPER(TRIM(status)) IN ('CLOSED','VOIDED')");
    $total_events = $countStmt->fetchColumn();

    /* closed_by is a username or a badge: two joins, each on its own index. One join with OR cannot use them and compared
       every ticket with every user - 4 seconds with 30,000 tickets (load test 2027-01-01). */
    // CLOSED tickets only. Sort by close time so newly closed events surface first
    // (created_at alone buries long-running tickets that closed today).
    try {
        $stmt = $pdo->query("
            SELECT a.*, e.equip_name, e.asset_uuid, COALESCE(uc.full_name, ucb.full_name) as verifier_name,
            u_ann.full_name as announced_by_fname, u_ann.username as announced_by_uname,
            u_pic.full_name as pic_fname, u_pic.username as pic_uname
            FROM active_tickets a
            LEFT JOIN equipment e ON a.equip_id = e.equip_id
            LEFT JOIN users uc ON uc.username = a.closed_by
            LEFT JOIN users ucb ON ucb.badge_number = a.closed_by AND uc.user_id IS NULL
            LEFT JOIN users u_ann ON a.announced_by = u_ann.badge_number
            LEFT JOIN users u_pic ON a.pic = u_pic.badge_number
            WHERE UPPER(TRIM(a.status)) IN ('CLOSED','VOIDED')
            ORDER BY COALESCE(a.closed_at, a.created_at) DESC, a.ticket_id DESC
            $limit_clause
        ");
    } catch (PDOException $eNoCol) {
        // Pre-migration fallback without closed_at
        $stmt = $pdo->query("
            SELECT a.*, e.equip_name, e.asset_uuid, COALESCE(uc.full_name, ucb.full_name) as verifier_name,
            u_ann.full_name as announced_by_fname, u_ann.username as announced_by_uname,
            u_pic.full_name as pic_fname, u_pic.username as pic_uname
            FROM active_tickets a
            LEFT JOIN equipment e ON a.equip_id = e.equip_id
            LEFT JOIN users uc ON uc.username = a.closed_by
            LEFT JOIN users ucb ON ucb.badge_number = a.closed_by AND uc.user_id IS NULL
            LEFT JOIN users u_ann ON a.announced_by = u_ann.badge_number
            LEFT JOIN users u_pic ON a.pic = u_pic.badge_number
            WHERE UPPER(TRIM(a.status)) IN ('CLOSED','VOIDED')
            ORDER BY a.created_at DESC, a.ticket_id DESC
            $limit_clause
        ");
    }
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Only load actions/comments for closed tickets shown (not entire history tables)
    $ticket_ids = array_values(array_filter(array_map(static function ($t) {
        return $t['ticket_id'] ?? null;
    }, $tickets)));
    $actions_by_ticket = [];
    $comments_by_ticket = [];
    if ($ticket_ids) {
        $inQuery = implode(',', array_fill(0, count($ticket_ids), '?'));
        $stmtActions = $pdo->prepare("SELECT ta.*, u.full_name as tech_full_name, u.username as tech_username FROM ticket_actions ta LEFT JOIN users u ON ta.tech_name = u.badge_number WHERE ta.ticket_id IN ($inQuery) ORDER BY ta.action_start ASC");
        $stmtActions->execute($ticket_ids);
        foreach ($stmtActions->fetchAll(PDO::FETCH_ASSOC) as $action) {
            $actions_by_ticket[$action['ticket_id']][] = $action;
        }
        /* X-09 Q8: the phone's photos, with their marks - only to who may open them (evidence_file.php asks view_tickets) */
        $photos_by_ticket = can('view_tickets') ? wcc_ticket_photos($pdo, $ticket_ids) : [];
        try {
            $stmtCmt = $pdo->prepare("SELECT * FROM ticket_comments WHERE ticket_id IN ($inQuery) ORDER BY COALESCE(made_at, created_at) ASC, comment_id ASC");   /* X-09: where it was written */
            $stmtCmt->execute($ticket_ids);
            foreach ($stmtCmt->fetchAll(PDO::FETCH_ASSOC) as $cmt) {
                $comments_by_ticket[$cmt['ticket_id']][] = $cmt;
            }
        } catch (PDOException $eCmt) {
            // comments table optional on very old installs
        }
    }
} catch (PDOException $e) { wcc_user_error(__('error.load.history'), $e->getMessage()); }
?>
<?php
$page_title = __('nav.event_history');
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .filter-token {
            background: var(--panel-bg);
            border: 1px solid var(--text-accent);
            border-radius: 16px;
            padding: 4px 12px;
            font-size: 0.85em;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
            backdrop-filter: blur(10px);
            animation: fadeIn 0.2s ease-out;
        }
        .filter-token span { font-weight: bold; color: var(--text-accent); }
        .filter-token-close { cursor: pointer; color: #ef4444; font-weight: bold; transition: transform 0.2s; }
        .filter-token-close:hover { transform: scale(1.2); }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }

        @keyframes pulse-critical {
            0% { color: #ef4444; text-shadow: 0 0 0 rgba(239, 68, 68, 0); }
            50% { color: #ff6b6b; text-shadow: 0 0 8px rgba(239, 68, 68, 0.8); }
            100% { color: #ef4444; text-shadow: 0 0 0 rgba(239, 68, 68, 0); }
        }
        .pulsing-red {
            animation: pulse-critical 1.5s infinite;
            font-weight: bold;
        }

        /* Prevent header wrap for multi-word columns */
        th:nth-child(5), th:nth-child(6) {
            white-space: nowrap !important;
        }

        /* Base for ticket ID cells */
        #historyTable .parent-row td:first-child {
            white-space: nowrap;
        }

        /* Prevent Fault Description from expanding too wide */
        #historyTable .parent-row td:nth-child(8) {
            max-width: 300px;
            white-space: normal;
            word-wrap: break-word;
        }

        .prio-text {
            /* text part only - orb/emoji keeps badge font size */
        }
        /* A voided event sits in history beside real repairs, so it has to read differently at a
           glance: muted rather than green, with who voided it and why underneath. */
        .status-voided {
            display: inline-block;
            padding: 4px 10px;
            border-radius: var(--radius-sm);
            font-size: var(--fs-xs);
            font-weight: 700;
            letter-spacing: 0.04em;
            background: var(--warning-bg);
            color: var(--warning);
            border: 1px solid var(--warning-border);
        }
        .void-note {
            margin-top: 4px;
            font-size: var(--fs-xs);
            color: var(--text-secondary);
            white-space: nowrap;
        }
        /* OP-71: a repair entry that starts before the ticket was reported */
        .backfill-chip {
            display: inline-block; margin-top: 4px; padding: 2px 8px; border-radius: var(--radius-sm);
            font-size: var(--fs-xs); font-weight: 700;
            background: var(--info-bg); color: var(--info); border: 1px solid var(--info-border);
        }
        .void-reason {
            margin-top: 2px;
            max-width: 22ch;
            font-size: var(--fs-xs);
            font-style: italic;
            color: var(--text-muted);
        }

        /* the search box and the Hub button share the header row and wrap rather than push the button
           off a phone's edge (it ended at 380 px on a 375 px screen) */
        .hs-search-wrap { display: flex; gap: 15px; align-items: center; flex-wrap: wrap; min-width: 0; }
        .hs-search { position: relative; flex: 1 1 220px; min-width: 0; }
        .hs-search-icon { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: var(--text-secondary); pointer-events: none; font-size: 1.1em; }
        .hs-search-wrap .nav-btn { flex: 0 0 auto; white-space: nowrap; }
        .hs-stack { min-width: 0; }
        /* the detail header: title, total time and report on one side, the people on the other - each
           group wraps instead of running past the card */
        .hs-export { display: inline-flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-inline-start: auto; }
        .hs-detail-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;
                          margin-bottom: 12px; border-bottom: 2px solid rgba(30, 58, 138, 0.2); padding-bottom: 6px; }
        .hs-detail-left, .hs-detail-right { display: flex; align-items: center; flex-wrap: wrap; gap: 10px 15px; min-width: 0; }

        /* Phones: one card per event, each value beside its label (.table-cards in css/global.css - the
           same collapse Active Tickets uses). Eight columns squeezed into 317 px put one letter per line
           in every heading (usability walkthrough 2026-10-15). */
        @media (max-width: 640px) {
            #historyTable .parent-row td { white-space: normal !important; overflow-wrap: anywhere; max-width: none; }
            #historyTable td > .hs-stack { flex: 1 1 auto; text-align: end; }
            #historyTable .void-note { white-space: normal; }
            #historyTable .void-reason { max-width: none; }
            /* the collapse displays every row as a block, which outranked .child-row's display:none (every
               event's details stood open), and a tap (wcc-ui.js sets an inline display:table-row) squeezed
               the details into a sliver. Closed until tapped, then full width. */
            #historyTable tbody tr.child-row { display: none; }
            #historyTable tbody tr.child-row[style*="table-row"] { display: block !important; }
            .hs-detail-head { flex-direction: column; align-items: flex-start; }
        }
    </style>
    <script nonce="<?= WCC_CN ?>">

        function handleSearchInput(ev) {
            filterTable();
        }

        /* "1 event" / "12 events", or "3 of 12" while a filter is on. js/wcc-ui.js's shared counter says
           ":total records" for any number, so a single event read "1 records" (walkthrough 2026-10-15). */
        function historyMatchCount(rows, filtering) {
            var el = document.getElementById('searchMatchCount');
            if (!el) return;
            var total = 0, visible = 0;
            for (var i = 0; i < rows.length; i++) {
                total++;
                if (rows[i].style.display !== 'none') visible++;
            }
            if (filtering) {
                el.textContent = (typeof t === 'function') ? t('search.n_of_total', { visible: visible, total: total }) : (visible + ' / ' + total);
            } else if (typeof tn === 'function') {
                el.textContent = tn('rpt.history.n_events', total);
            }
        }

        function filterTable() {
            var globalInput = document.getElementById("ledgerSearch");
            var globalFilter = globalInput ? globalInput.value.toUpperCase() : "";
            var table = document.querySelector(".data-table"); // Find the table
            if(!table) return;
            var tr = table.getElementsByClassName("parent-row");
            var colFilters = document.querySelectorAll(".col-filter");

            for (let i = 0; i < tr.length; i++) {
                let matchFound = true;
                let tds = tr[i].getElementsByTagName("td");

                const cellMatch = (typeof wccTableCellMatches === 'function')
                    ? wccTableCellMatches
                    : function (cell, q) {
                        const txt = (cell.textContent || cell.innerText || '').toUpperCase();
                        return txt.indexOf(String(q || '').toUpperCase()) !== -1;
                    };

                // Column filters
                for (let input of colFilters) {
                    let colIdx = parseInt(input.getAttribute("data-col"));
                    let q = input.value.toUpperCase();
                    if (q !== "") {
                        let cell = tds[colIdx];
                        if (cell && !cellMatch(cell, q)) { matchFound = false; break; }
                    }
                }

                // Dropdown Candy Filters
                if (typeof activeCandyFilters !== 'undefined') {
                    if (matchFound && activeCandyFilters.Workshop && activeCandyFilters.Workshop.length > 0) {
                        let rPlant = tr[i].getAttribute('data-plant') || '';
                        if (!activeCandyFilters.Workshop.includes(rPlant)) matchFound = false;
                    }
                    if (matchFound && activeCandyFilters.Line && activeCandyFilters.Line.length > 0) {
                        let rLine = tr[i].getAttribute('data-line') || '';
                        if (!activeCandyFilters.Line.includes(rLine)) matchFound = false;
                    }
                    if (matchFound && activeCandyFilters.Category && activeCandyFilters.Category.length > 0) {
                        let rCat = tr[i].getAttribute('data-cat') || '';
                        if (!activeCandyFilters.Category.includes(rCat)) matchFound = false;
                    }
                }

                // Global filter
                if (matchFound && globalFilter !== "") {
                    let globalMatch = false;
                    for (let j = 0; j < tds.length; j++) {
                        if (tds[j] && cellMatch(tds[j], globalFilter)) { globalMatch = true; break; }
                    }
                    if (!globalMatch) matchFound = false;
                }

                if (matchFound) {
                    tr[i].style.display = "";
                } else {
                    tr[i].style.display = "none";
                    tr[i].classList.remove('is-expanded');
                    let nextRow = tr[i].nextElementSibling;
                    if (nextRow && nextRow.classList.contains('child-row')) {
                        nextRow.style.display = "none";
                    }
                }
            }

            let anyColFilter = Array.from(colFilters).some(inp => inp.value !== "");
            historyMatchCount(tr, globalFilter !== '' || anyColFilter);
        }


        // search match count init — show total on load
        (function () {
            function wccInitSearchMatchCount() {
                if (typeof filterTable === 'function') filterTable();
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', wccInitSearchMatchCount);
            } else {
                wccInitSearchMatchCount();
            }
        })();
    </script>
<?php include __DIR__ . '/../nav.php'; ?>

<main class="dashboard-container">
    <div class="page-header" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px;">
        <h1><?= __e('nav.event_history') ?></h1>
        <div id="searchWrapper" class="hs-search-wrap">
            <div id="searchContainerOrig" class="hs-search">
                <span class="hs-search-icon" aria-hidden="true">🔍</span>
                <input type="text" id="ledgerSearch" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)" placeholder="<?= __e('rpt.history.search_placeholder') ?>" aria-label="<?= __e('rpt.history.search_placeholder') ?>" data-css="width:100%; padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">
            </div>
            <a href="/hub.php" class="nav-btn">🏠 <?= __e('common.hub') ?></a>
        </div>
    </div>
    <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"><?= htmlspecialchars(__n('rpt.history.n_events', count($tickets)), ENT_QUOTES, 'UTF-8') ?></span>
            <?php if(!$load_all && $total_events > 50): ?>
                <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-css="background:rgba(255,255,255,0.05); border:1px solid var(--text-accent); margin-left:10px; color:var(--text-primary);" data-on-click="confirmLoadAll()"><?= __e('rpt.history.load_all') ?></button>
                <script nonce="<?= WCC_CN ?>">
                    function confirmLoadAll() {
                        var msg = <?= __js('rpt.history.load_all_confirm', ['n' => (string)(int)$total_events]) ?>;
                        if (typeof openWccConfirm === 'function') {
                            openWccConfirm(msg, function() {
                                window.location.href = '?all=1';
                            }, <?= __js('rpt.history.load_all_btn') ?>);
                        } else if(confirm(msg)) {
                            window.location.href = '?all=1';
                        }
                    }
                </script>
            <?php elseif($load_all): ?>
                <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary); margin-left:10px;"><?= htmlspecialchars(__n('rpt.history.showing_all', (int)$total_events), ENT_QUOTES, 'UTF-8') ?></span>
                <a href="?all=0" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-css="background:rgba(255,255,255,0.05); border:1px solid var(--text-accent); margin-left:10px; color:var(--text-primary);"><?= __e('rpt.history.show_latest') ?></a>
            <?php endif; ?>
            <?php if ($total_events > 0): /* the whole history, whatever the filters on this page show: the number says so */ ?>
            <span class="hs-export" data-history-export>
                <a class="btn btn-sm" href="/api/tickets_export.php?scope=history&amp;format=csv">⬇ <?= __e('ppcl.records.export_csv') ?></a>
                <a class="btn btn-sm" href="/api/tickets_export.php?scope=history&amp;format=xlsx">⬇ <?= __e('ppcl.records.export_xlsx') ?></a>
                <span class="text-muted">(<?= htmlspecialchars(__n('rpt.history.n_events', (int)$total_events), ENT_QUOTES, 'UTF-8') ?>)</span>
            </span>
            <?php endif; ?>
        </div>

    <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x:auto;">
        <table class="data-table table-cards" id="historyTable">
            <thead>
                <tr>
                    <th  class="col-min"><?= __e('rpt.history.ticket_id') ?></th>
                    <th  class="col-main"><?= __e('rpt.history.equipment_details') ?></th>
                    <th  class="col-min"><?= __e('rpt.history.priority') ?></th>
                    <th  class="col-min"><?= __e('rpt.history.status') ?></th>
                    <th  class="col-min"><?= __e('rpt.history.closed_at') ?></th>
                    <th  class="col-min"><?= __e('rpt.history.reported') ?></th>
                    <th  class="col-min"><?= __e('rpt.history.announced_by') ?></th>
                    <th  class="col-main"><?= __e('rpt.history.fault_description') ?></th>
                </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('rpt.history.filter') ?>" aria-label="<?= __e('rpt.history.filter') ?> <?= __e('rpt.history.ticket_id') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('rpt.history.filter') ?>" aria-label="<?= __e('rpt.history.filter') ?> <?= __e('rpt.history.equipment_details') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('rpt.history.filter') ?>" aria-label="<?= __e('rpt.history.filter') ?> <?= __e('rpt.history.priority') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('rpt.history.filter') ?>" aria-label="<?= __e('rpt.history.filter') ?> <?= __e('rpt.history.status') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('rpt.history.filter') ?>" aria-label="<?= __e('rpt.history.filter') ?> <?= __e('rpt.history.closed_at') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('rpt.history.filter') ?>" aria-label="<?= __e('rpt.history.filter') ?> <?= __e('rpt.history.reported') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="6" placeholder="<?= __e('rpt.history.filter') ?>" aria-label="<?= __e('rpt.history.filter') ?> <?= __e('rpt.history.announced_by') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="7" placeholder="<?= __e('rpt.history.filter') ?>" aria-label="<?= __e('rpt.history.filter') ?> <?= __e('rpt.history.fault_description') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
            </thead>
            <tbody>
            <?php if (count($tickets) > 0): ?>
                <?php foreach ($tickets as $ticket):
                    $prio = !empty($ticket['priority']) ? strtolower((string)$ticket['priority']) : 'normal';
                    $badgeClass = "badge-" . $prio;
                    $dot = ($prio=='critical')?'🔴':(($prio=='high')?'🟠':(($prio=='low')?'🟢':'🔵'));
                    $closedAt = $ticket['closed_at'] ?? null;
                    $closedLabel = $closedAt ? $closedAt : ($ticket['created_at'] ?? '—');
                    $reportedLabel = trim(
                        (!empty($ticket['report_date']) ? $ticket['report_date'] : '') . ' ' .
                        (!empty($ticket['report_time']) ? $ticket['report_time'] : '')
                    );
                    if ($reportedLabel === '') {
                        $reportedLabel = $ticket['created_at'] ?? '—';
                    }
                ?>
                    <tr class="parent-row" >
                        <td data-label="<?= __e('rpt.history.ticket_id') ?>" data-cn="<?= WCC_CN ?>" data-css="font-weight: 600; color: var(--text-accent);"><span class="row-arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></span><?= htmlspecialchars((string)$ticket['ticket_id']) ?></td>

                        <td data-label="<?= __e('rpt.history.equipment_details') ?>">
                          <div class="hs-stack">
                            <div data-cn="<?= WCC_CN ?>" data-css="font-weight: 700; color: var(--text-accent); font-size: 1.1em;"><?= htmlspecialchars($ticket['equip_name'] ?? __('ticket.unknown_machine')) ?></div>
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em; color: var(--text-secondary); margin-top: 2px; font-weight: 500; font-family: ui-monospace, monospace;"><?= htmlspecialchars((string)($ticket['asset_uuid'] ?? '') !== '' ? $ticket['asset_uuid'] : __('rpt.history.no_uuid')) ?></div>
                          </div>
                        </td>
                        <td data-label="<?= __e('rpt.history.priority') ?>" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;"><span class="prio-badge <?= htmlspecialchars((string)($badgeClass), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)($dot), ENT_QUOTES, 'UTF-8') ?> <span class="prio-text"><?= htmlspecialchars(__enum('ticket.prio', (string)$prio), ENT_QUOTES, 'UTF-8') ?></span></span></td>

                        <?php $__voided = strtoupper(trim((string)($ticket['status'] ?? ''))) === 'VOIDED'; ?>
                        <td data-label="<?= __e('rpt.history.status') ?>">
                          <div class="hs-stack">
                            <span class="<?= $__voided ? 'status-voided' : 'status-closed' ?>"><?= htmlspecialchars(__enum('ticket.state', (string)$ticket['status'])) ?></span>
                            <?php if (!empty($ticket['backfill'])): ?>
                                <span class="backfill-chip" data-backfill="ticket" title="<?= htmlspecialchars(__('ticket.backfill.ticket_badge_title'), ENT_QUOTES, 'UTF-8') ?>"><?= __e('ticket.backfill.badge') ?></span>
                            <?php endif; ?>
                            <?php if ($__voided): ?>
                                <div class="void-note" title="<?= htmlspecialchars((string)($ticket['void_reason'] ?? '')) ?>">
                                    <?= htmlspecialchars((string)($ticket['voided_by'] ?? '')) ?><?php
                                        if (!empty($ticket['voided_at'])): ?> &middot; <?= htmlspecialchars(wcc_date('d M Y H:i', strtotime((string)$ticket['voided_at']))) ?><?php endif; ?>
                                </div>
                                <?php if (!empty($ticket['void_reason'])): ?>
                                    <div class="void-reason"><?= htmlspecialchars((string)$ticket['void_reason']) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                          </div>
                        </td>
                        <td data-label="<?= __e('rpt.history.closed_at') ?>" data-search="|<?= htmlspecialchars(strtoupper((string)$closedLabel)) ?>|" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap; font-family:monospace; font-size:0.9em;"><?= htmlspecialchars((string)$closedLabel) ?></td>
                        <td data-label="<?= __e('rpt.history.reported') ?>" data-search="|<?= htmlspecialchars(strtoupper((string)$reportedLabel)) ?>|" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap; font-size:0.9em;"><?= htmlspecialchars((string)$reportedLabel) ?></td>
                        <td data-label="<?= __e('rpt.history.announced_by') ?>"><?= htmlspecialchars(!empty($ticket['announced_by_fname']) ? $ticket['announced_by_fname'] : ($ticket['announced_by_uname'] ?? $ticket['announced_by'] ?? '')) ?></td>
                        <td data-label="<?= __e('rpt.history.fault_description') ?>"><?= htmlspecialchars($ticket['fault_desc'] ?? '') ?></td>
                    </tr>

                    <tr class="child-row" id="child-<?= htmlspecialchars((string)$ticket['ticket_id']) ?>">
                        <td colspan="8" data-cn="<?= WCC_CN ?>" data-css="padding: 0;">
                            <div class="child-content">
                                <?php
                                    $firstActionStart = null;
                                    $lastActionEnd = null;
                                    $totalRepairMins = 0;
                                    $firstTech = __('common.unknown');

                                    if(isset($actions_by_ticket[$ticket['ticket_id']])) {
                                        $ticketActions = $actions_by_ticket[$ticket['ticket_id']];
                                        foreach($ticketActions as $idx => $act) {
                                            $st = !empty($act['action_start']) ? strtotime((string)$act['action_start']) : null;
                                            $ed = !empty($act['action_end']) ? strtotime((string)$act['action_end']) : null;

                                            /* OP-64: taken over = the first REAL action; a hold marker before any work is waiting */
                                            if ($firstActionStart === null && !wcc_kpi_is_hold_marker($act)) {
                                                $firstActionStart = $st;
                                                $firstTech = !empty($act['tech_full_name']) ? $act['tech_full_name'] : ($act['tech_username'] ?? $act['tech_name'] ?? __('common.unknown'));
                                            }
                                            if ($ed) {
                                                $lastActionEnd = $ed;
                                            }

                                            if ($st && $ed && $ed > $st) {
                                                $totalRepairMins += round(($ed - $st) / 60);
                                            }
                                        }
                                    }

                                    $createdTime = strtotime((string)$ticket['created_at']);
                                    $reportDt = trim(($ticket['report_date'] ?? '') . ' ' . ($ticket['report_time'] ?? ''));
                                    $reportedTime = $reportDt ? strtotime($reportDt) : $createdTime;
                                    $closedTime = !empty($ticket['closed_at']) ? strtotime((string)$ticket['closed_at']) : null;

                                    $waitToOvertakeMins = ($firstActionStart) ? max(0, round(($firstActionStart - $reportedTime) / 60)) : 0;
                                    $waitToConfirmMins = ($closedTime && $lastActionEnd) ? max(0, round(($closedTime - $lastActionEnd) / 60)) : 0;
                                    $totalLifecycleMins = $closedTime ? max(0, round(($closedTime - $reportedTime) / 60)) : 0;

                                    /* the event class in the reader's language (it used to print the English constant) */
                                    $evClass = strtolower(trim((string)($ticket['event_class'] ?? 'failure')));
                                    if ($evClass === '') $evClass = 'failure';
                                    $evLabel = __('ticket.event_class.' . $evClass);
                                    if ($evLabel === 'ticket.event_class.' . $evClass) {
                                        $evLabel = defined('WCC_EVENT_CLASSES') && isset(WCC_EVENT_CLASSES[$evClass])
                                            ? (string)WCC_EVENT_CLASSES[$evClass] : ucfirst(str_replace('_', ' ', $evClass));
                                    }
                                    $evTone = match ($evClass) {
                                        'setup' => ['#f59e0b', 'rgba(245,158,11,0.15)', 'rgba(245,158,11,0.35)'],
                                        'induced' => ['#fb7185', 'rgba(239,68,68,0.12)', 'rgba(239,68,68,0.35)'],
                                        'inspection' => ['#38bdf8', 'rgba(56,189,248,0.12)', 'rgba(56,189,248,0.35)'],
                                        'no_fault' => ['#94a3b8', 'rgba(148,163,184,0.12)', 'rgba(148,163,184,0.3)'],
                                        'request' => ['#a78bfa', 'rgba(167,139,250,0.12)', 'rgba(167,139,250,0.35)'],
                                        default => ['#f87171', 'rgba(239,68,68,0.12)', 'rgba(239,68,68,0.35)'],
                                    };
                                    $closerName = (string)($ticket['verifier_name'] ?? $ticket['closed_by'] ?? '');
                                    if ($closerName === '') { $closerName = __('common.unknown'); }
                                ?>
                                <?php /* Plain words throughout (walkthrough 2026-10-15): this used to say "Interrogation
                                         Timeline", "First Overtake", "min wrench" and "Verified By". */ ?>
                                <div class="hs-detail-head">
                                    <div class="hs-detail-left">
                                        <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: 1.1em;"><?= __e('rpt.history.timeline_title') ?></span>
                                        <?php if($closedTime): ?>
                                            <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em; color: var(--text-secondary); background: rgba(255,255,255,0.05); padding: 4px 10px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.1);">
                                                <?= htmlspecialchars(__n('rpt.history.open_for', (int)$totalLifecycleMins), ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        <?php endif; ?>
                                        <a href="/api/report.php?ticket=<?= urlencode((string)$ticket['ticket_id']) ?>" target="_blank" data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em; color: #60a5fa; background: rgba(59, 130, 246, 0.1); padding: 4px 10px; border-radius: 12px; border: 1px solid rgba(59, 130, 246, 0.3); text-decoration: none; display: inline-flex; align-items: center; gap: 5px;">
                                            📄 <?= __e('rpt.history.view_report') ?>
                                        </a>
                                    </div>

                                    <div class="hs-detail-right">
                                        <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 700; color: #b91c1c; background: rgba(239, 68, 68, 0.1); padding: 5px 14px; border-radius: 8px; font-size: 0.9em; border: 1px solid rgba(239, 68, 68, 0.3); box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
                                            <?= htmlspecialchars(__('rpt.history.pic', ['name' => !empty($ticket['pic_fname']) ? $ticket['pic_fname'] : ($ticket['pic_uname'] ?? $ticket['pic'] ?? __('common.unknown'))]), ENT_QUOTES, 'UTF-8') ?>
                                            <?php if (!empty($ticket['pic_unlisted'])): /* OP-69: kept as sent, marked */ ?> · <span class="pic-unlisted" title="<?= __e('ticket.pic_unlisted_hint') ?>">⚠ <?= __e('ticket.pic_unlisted') ?></span><?php endif; ?>
                                        </span>

                                        <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 700; color: #047857; background: rgba(16, 185, 129, 0.1); padding: 5px 14px; border-radius: 8px; font-size: 0.9em; border: 1px solid rgba(16, 185, 129, 0.3); box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
                                            <?= htmlspecialchars(__('rpt.history.closed_by', ['name' => $closerName]), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </div>
                                </div>
                                <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:15px; margin-bottom: 20px;">
                                    <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.2); padding: 10px; border-radius: 8px; border: 1px solid var(--panel-border);">
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary); text-transform:uppercase;"><?= __e('rpt.history.step_reported') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary); margin-top: 4px;"><?= htmlspecialchars(__('rpt.history.reported_at', ['date' => $reportedTime ? wcc_date('M j, Y H:i', $reportedTime) : '—']), ENT_QUOTES, 'UTF-8') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-primary); margin-bottom: 4px;"><?= htmlspecialchars(__('rpt.history.entered_at', ['date' => $createdTime ? wcc_date('M j, Y H:i', $createdTime) : '—']), ENT_QUOTES, 'UTF-8') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= htmlspecialchars(__('rpt.history.by', ['name' => !empty($ticket['announced_by_fname']) ? $ticket['announced_by_fname'] : ($ticket['announced_by_uname'] ?? $ticket['announced_by'] ?? __('common.unknown'))]), ENT_QUOTES, 'UTF-8') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:6px;">
                                            <span data-cn="<?= WCC_CN ?>" data-css="display:inline-block; padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700; color:<?= htmlspecialchars((string)($evTone[0]), ENT_QUOTES, 'UTF-8') ?>; background:<?= htmlspecialchars((string)($evTone[1]), ENT_QUOTES, 'UTF-8') ?>; border:1px solid <?= htmlspecialchars((string)($evTone[2]), ENT_QUOTES, 'UTF-8') ?>;"><?= htmlspecialchars($evLabel) ?></span>
                                        </div>
                                        <?php
                                            $isRetro = false;
                                            if (($createdTime - $reportedTime) > 600) { // 10 minutes buffer for form filling
                                                $isRetro = true;
                                            }
                                            if ($firstActionStart && $firstActionStart < ($createdTime - 600)) { // Intervention logged > 10 mins before creation
                                                $isRetro = true;
                                            }
                                        ?>
                                        <?php if($isRetro): ?>
                                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:#ef4444; margin-top:4px; font-weight:bold;" title="<?= __e('rpt.history.this_ticket_was_reported_into') ?>">⚠️ <?= __e('rpt.history.retroactive') ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.2); padding: 10px; border-radius: 8px; border: 1px solid var(--panel-border);">
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary); text-transform:uppercase;"><?= __e('rpt.history.step_taken') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary); margin-top: 4px;"><?= htmlspecialchars(__('rpt.history.reported_at', ['date' => wcc_date('M j, Y H:i', $reportedTime)]), ENT_QUOTES, 'UTF-8') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-primary); margin-bottom: 4px;"><?= htmlspecialchars(__('rpt.history.taken_at', ['date' => $firstActionStart ? wcc_date('M j, Y H:i', $firstActionStart) : '—']), ENT_QUOTES, 'UTF-8') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= htmlspecialchars(__('rpt.history.technician', ['name' => $firstTech]), ENT_QUOTES, 'UTF-8') ?></div>
                                        <?php if ($firstActionStart && intdiv((int)$firstActionStart, 60) < intdiv((int)$reportedTime, 60)): /* OP-71: no response time - the work started before the report */ ?>
                                        <div class="backfill-chip" data-backfill="wait"><?= __e('ticket.backfill.badge') ?></div>
                                        <?php elseif($firstActionStart):
                                            $ovtColor = '#10b981';
                                            $ovtClass = '';
                                            if ($waitToOvertakeMins == 0) {
                                                $ovtColor = '#3b82f6';
                                            } elseif ($waitToOvertakeMins > 5 && $waitToOvertakeMins <= 15) {
                                                $ovtColor = '#f59e0b';
                                            } elseif ($waitToOvertakeMins > 15 && $waitToOvertakeMins <= 45) {
                                                $ovtColor = '#ef4444';
                                            } elseif ($waitToOvertakeMins > 45) {
                                                $ovtColor = '';
                                                $ovtClass = 'pulsing-red';
                                            }
                                        ?>
                                        <div class="<?= htmlspecialchars((string)($ovtClass), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; <?= $ovtColor ? 'color:'.$ovtColor.';' : '' ?> margin-top:4px;">
                                            <?= htmlspecialchars(__n('rpt.history.wait_tech', (int)$waitToOvertakeMins), ENT_QUOTES, 'UTF-8') ?> <?= $waitToOvertakeMins == 0 ? '⭐' : '' ?>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.2); padding: 10px; border-radius: 8px; border: 1px solid var(--panel-border);">
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary); text-transform:uppercase;"><?= __e('rpt.history.step_repair') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-primary); margin: 4px 0; font-size:1.4em;"><?= htmlspecialchars((string)($totalRepairMins), ENT_QUOTES, 'UTF-8') ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.5em; color:var(--text-secondary);"><?= htmlspecialchars(__n('rpt.history.hands_on_unit', (int)$totalRepairMins), ENT_QUOTES, 'UTF-8') ?></span></div>
                                    </div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.2); padding: 10px; border-radius: 8px; border: 1px solid var(--panel-border);">
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary); text-transform:uppercase;"><?= __e('rpt.history.step_closed') ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-primary); margin: 4px 0;"><?= $closedTime ? htmlspecialchars(wcc_date('M j, Y H:i', $closedTime), ENT_QUOTES, 'UTF-8') : '—' ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= htmlspecialchars(__('rpt.history.closed_by', ['name' => $closerName]), ENT_QUOTES, 'UTF-8') ?></div>
                                        <?php if($closedTime && $lastActionEnd): ?>
                                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary); margin-top:4px;"><?= htmlspecialchars(__n('rpt.history.wait_close', (int)$waitToConfirmMins), ENT_QUOTES, 'UTF-8') ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: 0.9em; text-transform: uppercase; margin-bottom: 10px; display: block;">🛠️ <?= __e('rpt.history.work_done') ?></span>
                                <?php if(isset($actions_by_ticket[$ticket['ticket_id']])): ?>
                                    <?php foreach($actions_by_ticket[$ticket['ticket_id']] as $act): ?>
                                        <?php
                                            /* by name, not badge (F006): the same rule as the first-technician card above */
                                            $actTech = !empty($act['tech_full_name']) ? $act['tech_full_name'] : ($act['tech_username'] ?? $act['tech_name'] ?? __('common.unknown'));
                                            $na = __('common.na');
                                        ?>
                                        <div class="timeline-item">
                                            <strong><?= htmlspecialchars(__('rpt.history.technician', ['name' => (string)$actTech]), ENT_QUOTES, 'UTF-8') ?></strong>
                                            <?php if (!empty($act['backfill'])): ?><span class="backfill-chip" data-backfill="action" title="<?= htmlspecialchars(__('ticket.backfill.badge_title', ['reason' => (string)($act['backfill_reason'] ?? '')]), ENT_QUOTES, 'UTF-8') ?>"><?= __e('ticket.backfill.badge') ?></span><?php endif; ?>
                                            <span data-cn="<?= WCC_CN ?>" data-css="color:#64748b; font-size:0.9em;"> <?= htmlspecialchars(__('rpt.history.from_to', ['from' => (string)($act['action_start'] ?? ''), 'to' => (string)($act['action_end'] ?? '')]), ENT_QUOTES, 'UTF-8') ?></span><?= wcc_entry_marks_html($act['made_at'] ?? null, $act['timestamp_logged'] ?? null, $act['after_state'] ?? null) /* X-09 Q8 */ ?>
                                            <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 8px; font-size: 0.95em; color: var(--text-primary);">
                                                <strong><?= __e('rpt.history.fault_type') ?></strong> <?= htmlspecialchars($act['fault_type'] ?? $na) ?> |
                                                <strong><?= __e('rpt.history.root_cause') ?></strong> <?= htmlspecialchars($act['root_cause'] ?? $na) ?><br>
                                                <strong><?= __e('rpt.history.action_taken') ?></strong> <?= htmlspecialchars($act['action_taken'] ?? $na) ?><br>
                                                <strong><?= __e('rpt.history.parts_used') ?></strong> <?= htmlspecialchars($act['parts_used'] ?? $na) ?>
                                                <?php $escalated = trim((string)($act['escalated_to'] ?? 'None')); if(strcasecmp($escalated, 'None') !== 0 && $escalated !== ''): ?>
                                                    <br><span class="esc-to" data-cn="<?= WCC_CN ?>" data-css="color:#ea580c; font-weight: bold;"><?= __e('ticket.escalated_to_label', ['name' => $wcc_person($escalated)]) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <em data-cn="<?= WCC_CN ?>" data-css="color:#64748b;"><?= __e('rpt.history.no_work') ?></em>
                                <?php endif; ?>
                                <?= wcc_ticket_photos_html($photos_by_ticket[$ticket['ticket_id']] ?? []) ?>
                            </div>

                            <!-- Relational Comments Feed Archive -->
                            <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 20px; border-top: 1px solid rgba(255,255,255,0.1); padding-top: 15px;">
                                <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: 0.9em; text-transform: uppercase; margin-bottom: 10px; display: block;">💬 <?= __e('rpt.history.comments') ?></span>

                                <div class="comments-container" data-cn="<?= WCC_CN ?>" data-css="max-height: 300px; overflow-y: auto; display: flex; flex-direction: column; gap: 8px; margin-bottom: 10px; padding-right: 5px;">
                                    <?php if (!empty($comments_by_ticket[$ticket['ticket_id']])): ?>
                                        <?php foreach($comments_by_ticket[$ticket['ticket_id']] as $cmt): ?>
                                            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(255,255,255,0.05); padding: 8px 12px; border-radius: 8px; border-left: 3px solid #38bdf8;">
                                                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 0.85em;">
                                                    <strong class="cmt-author" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-primary);"><?= htmlspecialchars($wcc_person($cmt['user_name'])) ?></strong>
                                                    <span data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary);"><?= htmlspecialchars(wcc_date('M d, H:i', strtotime((string)$cmt['created_at']))) ?><?= wcc_entry_marks_html($cmt['made_at'] ?? null, (string)$cmt['created_at'], $cmt['after_state'] ?? null) ?></span>
                                                </div>
                                                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.95em; color: #e2e8f0;">
                                                    <?= nl2br(htmlspecialchars((string)$cmt['comment_text'])) ?>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; color: var(--text-secondary); font-style: italic;"><?= __e('rpt.history.no_comments') ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="8" data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 40px; color: var(--text-secondary);"><?= __e('rpt.history.empty') ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>

<script src="/timer.js"></script>
<script nonce="<?= WCC_CN ?>">
    function toggleDetails(ticketId) {
        const childRow = document.getElementById('child-' + ticketId);
        if (childRow.style.display === 'table-row') {
            childRow.style.display = 'none';
        } else {
            childRow.style.display = 'table-row';
        }
    }

    function adjustColumnFonts() {
        const table = document.getElementById('historyTable');
        if (!table) return;

        const headerRow = table.querySelector('thead tr');
        const parentRows = table.querySelectorAll('.parent-row');
        if (!headerRow || parentRows.length === 0) return;

        /* On a phone the table is one card per event and its header row is hidden: every column then
           measured 0 px wide and this shrank the ticket ID to 9 px. The cards need no fitting. */
        if (getComputedStyle(table.tHead).display === 'none') {
            parentRows.forEach(row => {
                row.children[0].style.fontSize = '';
                const textSpan = row.children[2].querySelector('.prio-text');
                if (textSpan) textSpan.style.fontSize = '';
            });
            return;
        }

        // Helper to get column width from header
        function getColWidth(colIndex) {
            const th = headerRow.children[colIndex];
            return th ? th.offsetWidth : 100;
        }

        // --- Ticket ID column (index 0) ---
        const ticketColW = getColWidth(0);
        let maxTicketLen = 0;
        parentRows.forEach(row => {
            const td = row.children[0];
            // text after the arrow span
            let txt = td.textContent || '';
            const arrowSpan = td.querySelector('.row-arrow');
            if (arrowSpan) {
                txt = txt.replace(arrowSpan.textContent || '', '').trim();
            }
            maxTicketLen = Math.max(maxTicketLen, txt.length);
        });

        // Estimate: ~7px per char at base 13-14px + extra for arrow/padding
        const ticketBase = 13;
        let ticketNeeded = maxTicketLen * 7.5 + 35;
        let ticketSize = ticketBase;
        if (ticketNeeded > ticketColW * 0.92) {
            ticketSize = Math.max(9, Math.floor(ticketBase * (ticketColW * 0.92 / ticketNeeded)));
        }
        parentRows.forEach(row => {
            row.children[0].style.fontSize = ticketSize + 'px';
            row.children[0].style.fontWeight = '600';
        });

        // --- Priority column (index 2) ---
        const prioColW = getColWidth(2);
        let maxPrioLen = 0;
        parentRows.forEach(row => {
            const textSpan = row.children[2].querySelector('.prio-text');
            if (textSpan) {
                maxPrioLen = Math.max(maxPrioLen, (textSpan.textContent || '').length);
            }
        });

        // Base for prio text ~11px (0.75em), emoji stays at badge size
        const prioBase = 11;
        let prioNeeded = maxPrioLen * 7 + 22; // orb takes space but we don't shrink it
        let prioSize = prioBase;
        if (prioNeeded > prioColW * 0.85) {
            prioSize = Math.max(8, Math.floor(prioBase * (prioColW * 0.85 / prioNeeded)));
        }
        parentRows.forEach(row => {
            const textSpan = row.children[2].querySelector('.prio-text');
            if (textSpan) {
                textSpan.style.fontSize = prioSize + 'px';
            }
        });
    }

    // Run on load and after any resize/filter that might change widths
    document.addEventListener('DOMContentLoaded', () => {
        adjustColumnFonts();
        // Re-run on resize in case column widths change
        window.addEventListener('resize', () => {
            // debounce lightly
            clearTimeout(window._adjustTimer);
            window._adjustTimer = setTimeout(adjustColumnFonts, 150);
        });
    });
</script>

</body>
</html>

