<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_work_orders');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/partslist.php';
require_once __DIR__ . '/../inc/workorders.php';
$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/csrf.php';

/* David 2026-11-04: an Engineer holds Manage Work Orders but could raise an order only in the Admin Panel, which an Engineer cannot
   open. The same form as the Panel's and the same function (inc/workorders.php), so nothing is duplicated. */
$wo_can_create = can('manage_work_orders');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'add_ad_hoc_wo') {
    require_perm('manage_work_orders');
    wcc_csrf_require();
    $made = wcc_wo_create_adhoc($pdo, $_POST, (int)($_SESSION['user_id'] ?? 0), 'Work Orders page');
    $_SESSION['wo_new_result'] = $made['ok'] ? ['ok', __('wo.new.created', ['id' => $made['wo_id']])] : ['err', $made['message']];
    header('Location: /_maint/work_orders.php');
    exit;
}
$wo_new_result = $_SESSION['wo_new_result'] ?? null;
unset($_SESSION['wo_new_result']);
$wo_new_machines = $wo_new_people = $wo_new_checklists = $wo_new_levels = [];
if ($wo_can_create) {
    require_once __DIR__ . '/../inc/people.php';
    $wo_new_machines = $pdo->query('SELECT equip_id, equip_name FROM equipment WHERE deleted_at IS NULL ORDER BY equip_name ASC')->fetchAll(PDO::FETCH_ASSOC);
    $wo_new_people = wcc_people_rows_for_audience($pdo, 'wo.assignee') ?? [];
    $wo_new_checklists = $pdo->query('SELECT checklist_id, title FROM pm_checklists ORDER BY title ASC')->fetchAll(PDO::FETCH_ASSOC);
    require_once __DIR__ . '/../inc/pm_levels.php';
    $wo_new_levels = wcc_pm_levels($pdo);
}

try {
    /* The user list that used to be fetched here ("SELECT user_id, username FROM users WHERE
       role_level >= 2") was never rendered: nothing on this page reads $users. It scanned
       every account on every page load to fill a variable that went nowhere. Removed with E7
       (2026-09-16); the work-order assignee picker lives in the Admin Panel's ad-hoc form and
       resolves through the 'wo.assignee' audience in inc/people.php. */

    // Fetch Data for View Pane
    $workshops = $pdo->query("SELECT * FROM workshops ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $lines = $pdo->query("SELECT * FROM production_lines ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Sort logic
    $sort = $_GET['sort'] ?? 'default';
    $order_by = 'w.scheduled_date ASC';
    switch ($sort) {
        case 'id_asc': $order_by = 'w.wo_id ASC'; break;
        case 'id_desc': $order_by = 'w.wo_id DESC'; break;
        case 'title_asc': $order_by = 'w.title ASC'; break;
        case 'title_desc': $order_by = 'w.title DESC'; break;
        case 'date_desc': $order_by = 'w.scheduled_date DESC'; break;
        case 'date_asc': $order_by = 'w.scheduled_date ASC'; break;
        case 'default':
        default:
            // Overdue first, using the shared predicate so the ordering, the row
            // highlight and the dashboard badge all agree on what "overdue" is.
            $order_by = "
                CASE WHEN " . wcc_wo_overdue_sql('w') . " THEN 1
                     WHEN w.status IN ('Scheduled', 'In Progress') THEN 2
                     WHEN w.status = 'Completed' THEN 3
                     ELSE 4 END ASC,
                CASE WHEN w.status IN ('Scheduled', 'In Progress') THEN w.scheduled_date END ASC,   /* OP-105: orders are made ahead, the next one first */
                w.completed_date DESC, w.wo_id DESC
            ";
            break;
    }

    /* OB1.5.0 (P1). $order_by is built above from a fixed switch, never from request
       data, so it stays interpolated; only the search value is bound. */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
        'w.title',
        'w.description',
        'w.status',
        'u.username',
        'u.full_name',
        'e.equip_name',
    ]);
    /* OP-97: a Missed order is closed and flagged: it sorts with the closed ones, so it can be listed on its own */
    $woMissedOnly = ($_GET['status'] ?? '') === 'Missed';
    $woMissedCount = (int)$pdo->query("SELECT COUNT(*) FROM work_orders WHERE status = 'Missed'")->fetchColumn();
    $base = ' FROM work_orders w
               LEFT JOIN users u ON w.assigned_to = u.user_id
               LEFT JOIN equipment e ON w.equipment_id = e.equip_id
               WHERE 1=1' . ($searchSql ? ' AND ' . $searchSql : '') . ($woMissedOnly ? " AND w.status = 'Missed'" : '');
    $c = $pdo->prepare('SELECT COUNT(*)' . $base);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare("SELECT w.*, COALESCE(NULLIF(u.full_name, ''), u.username) AS assigned_user, e.equip_name" . $base . ' ORDER BY ' . $order_by . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $db_today = $pdo->query("SELECT CURDATE()")->fetchColumn();
    /* each task's measured time, for the orders on this page */
    require_once __DIR__ . '/../inc/wo_times.php';
    $wo_steps = [];
    foreach ($items as $it) {
        if ((string)($it['checklist_data'] ?? '') !== '') { $wo_steps[(int)$it['wo_id']] = wcc_wo_steps($pdo, (int)$it['wo_id']); }
    }
    
    $all_parts = $pdo->query("SELECT part_id, part_name, internal_code FROM inventory_parts")->fetchAll(PDO::FETCH_ASSOC);
    $parts_map = [];
    foreach($all_parts as $p) $parts_map[$p['part_id']] = $p['part_name'] . ' (' . $p['internal_code'] . ')';
} catch (PDOException $e) { wcc_user_error(__('error.load.work_orders'), $e->getMessage()); }
?>
<?php
$page_title = __('wo.title');
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../inc/ticketid.php';
$extra_css = [wcc_asset('/css/pm-levels.css')];
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        #ledgerSearch { width: min(360px, 100%); }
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
        .filter-token-close { cursor: pointer; color: var(--danger); font-weight: bold; transition: transform 0.2s; }
        .filter-token-close:hover { transform: scale(1.2); }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }
        th.active-filter-col { background: rgba(56, 189, 248, 0.2) !important; border-bottom: 2px solid var(--text-accent); }
    </style>
    <script nonce="<?= WCC_CN ?>">
        
        function handleSearchInput(ev) {
            filterTable();
        }

        function filterTable() {
            try {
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
        
            if (typeof wccRefreshSearchMatchCount === 'function') {
                let anyColFilter = Array.from(colFilters).some(inp => inp.value !== "");
                wccRefreshSearchMatchCount(tr, globalFilter !== '' || anyColFilter);
            }
            } catch (e) { console.error('filterTable', e); }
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
        <?php if ($wo_new_result !== null): ?><div class="wcc-gate-notice <?= $wo_new_result[0] === 'ok' ? 'is-override' : 'is-block' ?>" role="status" id="wo_new_result"><p dir="auto"><?= htmlspecialchars((string)$wo_new_result[1], ENT_QUOTES, 'UTF-8') ?></p></div><?php endif; ?>
        <div class="page-header" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px;">
            <h1><?= __e('wo.title') ?></h1>
            <div id="searchWrapper">
                <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                    <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;" aria-hidden="true">🔍</span>
                    <input type="text" id="ledgerSearch" aria-label="<?= __e('search.aria_wo') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)"  placeholder="<?= __e('search.placeholder_wo') ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">
                    
                </div>            </div>
        </div>
        <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
        
        <?php if ($wo_can_create): ?>
        <details id="wo_new" data-cn="<?= WCC_CN ?>" data-css="margin: 0 0 15px;">
            <summary class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-css="display: inline-block; cursor: pointer;">+ <?= __e('mgmt.admin_panel.create_work_order') ?></summary>
            <form method="POST" action="/_maint/work_orders.php" data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; margin-top: 12px;">
                <input type="hidden" name="action" value="add_ad_hoc_wo">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <div>
                    <label for="wo_new_title"><?= __e('mgmt.admin_panel.title_2') ?></label>
                    <input type="text" id="wo_new_title" name="title" required maxlength="100" data-cn="<?= WCC_CN ?>" data-css="width: 100%; box-sizing: border-box;">
                </div>
                <div>
                    <label for="wo_new_machine"><?= __e('mgmt.admin_panel.target_equipment') ?></label>
                    <select id="wo_new_machine" name="equipment_id" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; box-sizing: border-box;">
                        <option value=""><?= __e('mgmt.admin_panel.select_equipment') ?></option>
                        <?php foreach ($wo_new_machines as $m): ?><option value="<?= (int)$m['equip_id'] ?>"><?= htmlspecialchars((string)$m['equip_name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="wo_new_date"><?= __e('mgmt.admin_panel.scheduled_date') ?></label>
                    <input type="date" id="wo_new_date" name="scheduled_date" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; box-sizing: border-box;">
                </div>
                <div>
                    <label for="wo_new_person"><?= __e('mgmt.admin_panel.assigned_to') ?></label>
                    <select id="wo_new_person" name="assigned_to" data-cn="<?= WCC_CN ?>" data-css="width: 100%; box-sizing: border-box;">
                        <option value=""><?= __e('mgmt.admin_panel.unassigned') ?></option>
                        <?php foreach ($wo_new_people as $p): ?><option value="<?= (int)$p['user_id'] ?>"><?= htmlspecialchars((string)($p['full_name'] ?: $p['username']), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="wo_new_level"><?= __e('pm_levels.level_optional') ?></label>
                    <select id="wo_new_level" name="level_id" data-cn="<?= WCC_CN ?>" data-css="width: 100%; box-sizing: border-box;">
                        <option value=""><?= __e('mgmt.app_settings.none_inherit_from_checklist') ?></option>
                        <?php foreach ($wo_new_levels as $l): ?><option value="<?= $l['id'] ?>"><?= htmlspecialchars((string)$l['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="wo_new_checklist"><?= __e('mgmt.admin_panel.attach_checklist_optional') ?></label>
                    <select id="wo_new_checklist" name="checklist_id" data-cn="<?= WCC_CN ?>" data-css="width: 100%; box-sizing: border-box;">
                        <option value=""><?= __e('mgmt.admin_panel.no_checklist') ?></option>
                        <?php foreach ($wo_new_checklists as $c): ?><option value="<?= (int)$c['checklist_id'] ?>"><?= htmlspecialchars((string)$c['title'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="grid-column: 1 / -1;">
                    <label for="wo_new_description"><?= __e('mgmt.admin_panel.description') ?></label>
                    <textarea id="wo_new_description" name="description" rows="2" data-cn="<?= WCC_CN ?>" data-css="width: 100%; box-sizing: border-box;"></textarea>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="grid-column: 1 / -1;">
                    <div class="pm-preview" data-pm-preview data-machine="#wo_new_machine" data-level="#wo_new_level" data-checklist="#wo_new_checklist" hidden></div>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="grid-column: 1 / -1;">
                    <button type="submit" class="pill-btn pill-info"><?= __e('mgmt.admin_panel.create_work_order') ?></button>
                </div>
            </form>
        </details>
        <script src="<?= htmlspecialchars(wcc_asset('/js/pm-preview.js'), ENT_QUOTES, 'UTF-8') ?>" nonce="<?= WCC_CN ?>"></script>
        <?php endif; ?>
        <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x:auto;">
            <?php if ($woMissedCount > 0 || $woMissedOnly): ?>
            <p id="woMissedFilter" data-cn="<?= WCC_CN ?>" data-css="margin:0 0 10px;">
                <?php if ($woMissedOnly): ?><a class="pill-btn" href="/_maint/work_orders.php"><?= __e('wo.filter_all') ?></a>
                <?php else: ?><a class="pill-btn" href="/_maint/work_orders.php?status=Missed" data-wo-filter="missed">⚑ <?= __e('wo.filter_missed', ['n' => $woMissedCount]) ?></a><?php endif; ?>
            </p>
            <?php endif; ?>
            <?= wcc_pager_html($pg, $totalItems, 'work orders') ?>
            <table class="data-table" id="woTable">
                <thead>
                    <tr>
                        <th  class="col-min">
                            <a href="?sort=<?= $sort === 'id_asc' ? 'id_desc' : 'id_asc' ?>" data-cn="<?= WCC_CN ?>" data-css="color: inherit; text-decoration: none; display: flex; align-items: center; justify-content: space-between;">
                                <?= __e('th.wo_num') ?>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; opacity: <?= strpos($sort, 'id') !== false ? '1' : '0.3' ?>;">
                                    <?= $sort === 'id_desc' ? '▼' : '▲' ?>
                                </span>
                            </a>
                        </th>
                        <th  class="col-min">
                            <a href="?sort=<?= $sort === 'title_asc' ? 'title_desc' : 'title_asc' ?>" data-cn="<?= WCC_CN ?>" data-css="color: inherit; text-decoration: none; display: flex; align-items: center; justify-content: space-between;">
                                <?= __e('th.title') ?>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; opacity: <?= strpos($sort, 'title') !== false ? '1' : '0.3' ?>;">
                                    <?= $sort === 'title_desc' ? '▼' : '▲' ?>
                                </span>
                            </a>
                        </th>
                        <th  class="col-min"><?= __e('th.equipment') ?></th>
                        <th  class="col-min"><?= __e('th.assigned_to_cap') ?></th>
                        <th  class="col-min"><?= __e('th.status') ?></th>
                        <th  class="col-min">
                            <a href="?sort=<?= $sort === 'date_asc' ? 'date_desc' : 'date_asc' ?>" data-cn="<?= WCC_CN ?>" data-css="color: inherit; text-decoration: none; display: flex; align-items: center; justify-content: space-between;">
                                <?= __e('th.scheduled_date') ?>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; opacity: <?= strpos($sort, 'date') !== false ? '1' : '0.3' ?>;">
                                    <?= $sort === 'date_desc' ? '▼' : '▲' ?>
                                </span>
                            </a>
                        </th>
                    </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('maint.work_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('maint.work_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('maint.work_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('maint.work_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('maint.work_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('maint.work_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
                </thead>
                <tbody>
            <?php if ($totalItems === 0): /* an empty list said nothing at all (UX walkthrough 2026-10-15): say why, and where work orders come from */ ?>
                <tr class="wo-empty-row">
                    <td colspan="6" class="wcc-empty" id="woEmptyState">
                        <?php if ((string)($pg['q'] ?? '') !== ''): ?>
                            <?= __e('wo.empty_search') ?>
                        <?php else: ?>
                            <strong><?= __e('wo.empty_none') ?></strong>
                            <?= __e('pm.how_schedules_are_created') ?> <?= __e('wo.empty_adhoc') ?>
                            <?php if (wcc_admin_panel_opens()): ?> <a href="/_mgmt/admin_panel.php"><?= __e('pm.empty_open_admin') ?></a><?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endif; ?>
            <?php foreach($items as $i): ?>
            <?php 
                // Shared rule (inc/workorders.php) — identical to the dashboard badge.
                $is_overdue = wcc_wo_is_overdue($i, $db_today);
                $rowStyle = $is_overdue ? "background: var(--danger-bg); border-left: 3px solid var(--red-500);"
                          : ($i['status'] === 'Missed' ? "border-left: 3px solid var(--warning);" : "");
            ?>
            <tr class="parent-row" data-id="<?= htmlspecialchars((string)$i['wo_id']) ?>" data-cn="<?= WCC_CN ?>" data-css="<?= htmlspecialchars((string)($rowStyle), ENT_QUOTES, 'UTF-8') ?>">
                <td data-cn="<?= WCC_CN ?>" data-css="font-weight: 600; color: var(--text-accent);">
                    <span class="row-arrow">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                    </span>
                    WO-<?= htmlspecialchars((string)$i['wo_id']) ?>
                </td>
                <td><strong data-cn="<?= WCC_CN ?>" data-css="color: var(--text-primary);"><?= htmlspecialchars((string)$i['title']) ?></strong></td>
                <td><?= htmlspecialchars($i['equip_name'] ?? __('common.unknown')) ?></td>
                <td>👨‍🔧 <?= htmlspecialchars($i['assigned_user'] ?? __('common.unassigned')) ?></td>
                <td>
                    <?php
                        $stat = $i['status'];
                        if ($is_overdue) {
                            echo "<span class='status-escalated'>" . __e('common.overdue') . "</span>";
                        } elseif ($stat === 'Completed') {
                            // Stored DB enum — display raw value
                            echo "<span class='status-closed'>" . htmlspecialchars($stat) . "</span>";
                            if (($i['fast_reason'] ?? null) !== null) {   /* David 2026-12-19: marked, and the supervisor sees why */
                                echo " <span class='status-pending' data-wo-flag='fast' title='" . htmlspecialchars((string)$i['fast_reason'], ENT_QUOTES, 'UTF-8') . "'>" . __e('wo.fast.badge') . "</span>";
                            }
                        } elseif ($stat === 'Missed') {
                            /* OP-97: closed, and flagged */
                            echo "<span class='status-open' data-wo-flag='missed'>⚑ " . __e('wo.status.missed') . "</span>";
                        } elseif (($i['covered_by_wo_id'] ?? null) !== null) {   /* OP-106: closed because a higher order holds its work */
                            $covered = __e('pm_overlap.covered_title', ['wo' => wcc_wo_label($i['covered_by_wo_id'])]);
                            echo wcc_wo_can_open() ? "<a class='status-pending' data-wo-flag='covered' href='/_maint/wo_takeover.php?wo_id=" . (int)$i['covered_by_wo_id'] . "'>" . $covered . '</a>'
                                : "<span class='status-pending' data-wo-flag='covered'>" . $covered . '</span>';
                        } elseif ($stat === 'Cancelled') {
                            echo "<span class='status-open'>" . htmlspecialchars($stat) . "</span>";
                        } else {
                            $class = ($stat == 'Scheduled') ? 'status-pending' : 'status-open';
                            echo "<span class='$class'>" . htmlspecialchars($stat) . "</span>";
                        }
                    ?>
                </td>
                <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold;">
                    <?php if ($is_overdue): ?>
                        <span data-cn="<?= WCC_CN ?>" data-css="color: var(--danger); font-size: 0.9em; margin-right: 5px;">⚠️</span>
                    <?php endif; ?>
                    <?= htmlspecialchars($i['scheduled_date'] ?? __('common.tbd')) ?>
                </td>
            </tr>
            <tr class="child-row">
                <td colspan="6">
                    <div class="child-content">
                        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 10px;">
                            <div data-cn="<?= WCC_CN ?>" data-css="padding-right: 20px;">
                                <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: 0.9em; text-transform: uppercase;"><?= __e('wo.instructions') ?></span><br>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.95em; line-height: 1.4; display: inline-block; margin-top: 5px;"><?= nl2br(htmlspecialchars($i['description'] ?? __('wo.no_instructions'))) ?></span>
                            </div>
                            <?php if (($i['status'] === 'Scheduled' || $i['status'] === 'In Progress' || $i['status'] === 'Overdue') && wcc_wo_can_open()): ?>
                                <a href="/_maint/wo_takeover.php?wo_id=<?= urlencode((string)$i['wo_id']) ?>" class="btn btn-primary btn-sm">🚀 <?= __e('wo.takeover_btn') ?></a>
                            <?php endif; ?>
                        </div>
                        <?php 
                        // Accepts both stored shapes (see inc/partslist.php). Decoding
                        // raw here is what broke this page: a completed work order
                        // stores objects, and using one as an array key was fatal.
                        $parts = wcc_parts_list_decode($i['parts_list'] ?? null);
                        if (!empty($parts)):
                        ?>
                            <div data-cn="<?= WCC_CN ?>" data-css="border-top: 1px solid rgba(255,255,255,0.1); padding-top: 15px; margin-top: 5px;">
                                <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: 0.9em; text-transform: uppercase; margin-bottom: 10px; display: block;"><?= __e($i['status'] === 'Completed' ? 'ticket.parts_used' : 'wo.required_parts') ?></span>
                                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 10px; flex-wrap: wrap;">
                                    <?php foreach($parts as $part): ?>
                                        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.2); border: 1px solid var(--panel-border); padding: 5px 10px; border-radius: 6px; font-size: 0.85em; color: var(--text-secondary);">
                                            📦 <?= htmlspecialchars($parts_map[$part['part_id']] ?? __('wo.unknown_part')) ?><?php if ($part['qty'] > 1): ?>
                                                <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);">&times;<?= (int)$part['qty'] ?></strong>
                                            <?php endif; ?><?php if (isset($part['taken'])): ?> <?= __e('wo.parts_from_stock', ['n' => $part['taken']]) ?><?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                        <?php 
                        $chk_data = json_decode($i['checklist_data'] ?? '[]', true);
                        if (!empty($chk_data)): 
                        ?>
                            <div data-cn="<?= WCC_CN ?>" data-css="border-top: 1px solid rgba(255,255,255,0.1); padding-top: 15px; margin-top: 15px;">
                                <span data-cn="<?= WCC_CN ?>" data-css="font-weight: 800; color: var(--text-accent); font-size: 0.9em; text-transform: uppercase; margin-bottom: 10px; display: block;"><?= __e('wo.checklist_audit') ?></span>
                                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; flex-direction: column; gap: 8px;">
                                    <?php $level_shown = null; foreach($chk_data as $idx => $chk): ?>
                                        <?php if (isset($chk['level_name']) && $chk['level_name'] !== $level_shown): $level_shown = $chk['level_name']; ?><h4 class="pm-level-head" dir="auto"><?= htmlspecialchars((string)$level_shown, ENT_QUOTES, 'UTF-8') ?></h4><?php endif; ?>
                                        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.2); border: 1px solid var(--panel-border); padding: 8px 12px; border-radius: 6px; font-size: 0.9em; color: var(--text-primary); display: flex; justify-content: space-between; align-items: center;">
                                            <span><?= ($i['status'] ?? '') === 'Completed' || !empty($chk['completed']) ? '✔️' : '○' /* ticks are stored as they are made (step times, 2026-12-24) */ ?> <?= htmlspecialchars($chk['task_desc'] ?? '') ?> <small data-cn="<?= WCC_CN ?>" data-css="color: var(--text-muted);">(<?= (int)($chk['expected_time_mins'] ?? 0) > 0 ? (int)$chk['expected_time_mins'] . ' ' . __e('common.mins') : __e('wo.step.no_target') ?><?php $__step = $wo_steps[(int)$i['wo_id']][$idx] ?? null; if ($__step !== null && $__step['secs'] !== null): ?> · <?= __e('wo.step.took', ['mins' => (string)wcc_wo_mins_up((int)$__step['secs'])]) ?><?php endif; ?>)</small></span>
                                            <?php 
                                            $paths = [];
                                            if (!empty($chk['photo_paths']) && is_array($chk['photo_paths'])) {
                                                $paths = $chk['photo_paths'];
                                            } elseif (!empty($chk['photo_path'])) {
                                                $paths = [$chk['photo_path']];
                                            }
                                            $paths = array_filter($paths, function($p) { return !empty(trim($p)); });
                                            
                                            if (!empty($paths)): 
                                            ?>
                                                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 5px;">
                                                <?php foreach($paths as $pNum => $path): ?>
                                                    <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="openImageOverlay('<?= htmlspecialchars($path) ?>')" data-css="background: var(--info-bg); border: 1px solid var(--info-border); color: var(--info); padding: 4px 10px; border-radius: var(--radius-sm); cursor: pointer; display: flex; align-items: center; gap: 5px; font-family: inherit;">📸 <?= count($paths) > 1 ? __e('wo.view_photo_n', ['n' => $pNum + 1]) : __e('wo.view_photo') ?></button>
                                                <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
                </tbody>
            </table>
</div>
<div id="imageOverlay" data-cn="<?= WCC_CN ?>" data-on-click="closeImageOverlay(event)" data-css="display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.8); z-index: 9999; justify-content: center; align-items: center; backdrop-filter: blur(5px); cursor: pointer;">
    <div data-cn="<?= WCC_CN ?>" data-css="position: relative; max-width: 90%; max-height: 90%; cursor: default;" data-on-click="event.stopPropagation()">
        <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('imageOverlay').style.display='none'" aria-label="<?= __e('common.close_photo') ?>" data-css="position: absolute; top: -15px; right: -15px; background: var(--red-500); color: white; width: 30px; height: 30px; border: none; border-radius: 50%; display: flex; justify-content: center; align-items: center; cursor: pointer; font-weight: bold; font-size: 18px; box-shadow: 0 4px 10px rgba(0,0,0,0.5);">×</button>
        <img id="overlayImg" alt="<?= __e('wo.photo_alt') ?>" data-cn="<?= WCC_CN ?>" data-css="max-width: 100%; max-height: 90vh; border-radius: var(--radius-sm); box-shadow: 0 10px 30px rgba(0,0,0,0.8);">
    </div>
</div>
</main>
<script nonce="<?= WCC_CN ?>">
function openImageOverlay(src) {
    document.getElementById('overlayImg').src = src;
    document.getElementById('imageOverlay').style.display = 'flex';
}
function closeImageOverlay(e) {
    document.getElementById('imageOverlay').style.display = 'none';
}
</script>
<?= wcc_pager_script($pg, $totalItems) ?>
</body>
</html>
