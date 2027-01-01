<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/version.php';   /* wcc_asset() */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_equipment');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/equipment_export.php';   /* OP-108: the list's search columns and filter texts */
require_once __DIR__ . '/../inc/currency.php';   /* amounts are in the plant's currency */
$pdo = get_wcc_db_connection();
$plant_currency = wcc_plant_currency($pdo);

/* OP-67 (David, 2026-10-21): a machine's PM schedules and its interval on record are shown on its record, and holders of
   the PM permission - manage_pm since 2026-10-22 (OP-67: its own key, Admin + Engineer; it was manage_equipment) - add
   or change a schedule here. Both writes are inc/pm_setup.php's (wcc_pm_schedule_create / wcc_pm_schedule_update):
   checked, audited, one set of rules. */
require_once __DIR__ . '/../inc/pm_setup.php';
require_once __DIR__ . '/../inc/csrf.php';
$pm_can_edit = can('manage_pm');
/* OP-71 (David 2026-10-21): the machine's override of the site's repair start limit - a ticket workflow setting, so
   manage_settings, as on the Admin Panel's Ticket workflow card. inc/ticket_backfill.php validates and audits it. */
require_once __DIR__ . '/../inc/ticket_backfill.php';
$limit_can_edit = can('manage_settings');
$limit_site = wcc_start_limit_site($pdo);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_once __DIR__ . '/../inc/csrf.php';
    wcc_csrf_require();
    $pmAction = (string)($_POST['action'] ?? '');
    require_perm($pmAction === 'start_limit_set' ? 'manage_settings' : 'manage_pm');
    $pmEquip = (is_string($_POST['pm_equipment_id'] ?? null) && ctype_digit($_POST['pm_equipment_id'])) ? (int)$_POST['pm_equipment_id'] : 0;
    $pmActor = (int)($_SESSION['user_id'] ?? 0);
    if ($pmAction === 'start_limit_set') {
        $live = $pdo->prepare('SELECT 1 FROM equipment WHERE equip_id = ? AND deleted_at IS NULL');
        $live->execute([$pmEquip]);
        try {
            if (!$live->fetchColumn()) { throw new InvalidArgumentException(); }
            wcc_start_limit_set_machine($pdo, $pmEquip, $_POST['start_limit'] ?? '');
            $_SESSION['start_limit_flash'] = ['ok' => true, 'msg' => __('eam.equipment.start_limit_saved')];
        } catch (InvalidArgumentException $e) {
            $_SESSION['start_limit_flash'] = ['ok' => false, 'msg' => __('eam.equipment.start_limit_invalid')];
        }
        $back = [];
        foreach (['q', 'page', 'per'] as $k) { if (is_string($_POST[$k] ?? null) && $_POST[$k] !== '') { $back[$k] = $_POST[$k]; } }
        header('Location: /_eam/equipment.php' . ($back ? '?' . http_build_query($back) : '') . '#acc-' . $pmEquip, true, 303);
        exit;
    }
    if ($pmAction === 'pm_add') {
        $r = wcc_pm_schedule_create($pdo, $_POST, $pmActor);
        $_SESSION['pm_flash'] = $r['ok'] ? ['ok' => true, 'msg' => __('eam.equipment.pm_added', ['wo' => wcc_wo_label($r['wo_id'])])]
                                         : ['ok' => false, 'msg' => __('pm_setup.err.' . $r['error'])];
    } elseif ($pmAction === 'pm_update') {
        $sid = (is_string($_POST['schedule_id'] ?? null) && ctype_digit($_POST['schedule_id'])) ? (int)$_POST['schedule_id'] : 0;
        /* a schedule is changed from its own machine's record only */
        $own = $pdo->prepare('SELECT 1 FROM pm_schedules WHERE schedule_id = ? AND equipment_id = ?');
        $own->execute([$sid, $pmEquip]);
        $r = $own->fetchColumn() ? wcc_pm_schedule_update($pdo, $sid, $_POST, $pmActor) : ['ok' => false, 'error' => 'no_schedule', 'changed' => false];
        /* DR-07: pausing with open work orders needs the tick - the refusal says which ones */
        $_SESSION['pm_flash'] = !$r['ok'] ? ['ok' => false, 'msg' => $r['error'] === 'need_ack'
                                    ? $r['warning'] . ' ' . __('eam.equipment.pm_tick_to_pause') : __('pm_setup.err.' . $r['error'])]
                              : ['ok' => true, 'msg' => $r['changed'] ? __('eam.equipment.pm_updated') : __('eam.equipment.pm_unchanged')];
    }
    $back = ['pm_open' => $pmEquip];
    foreach (['q', 'page', 'per'] as $k) { if (is_string($_POST[$k] ?? null) && $_POST[$k] !== '') { $back[$k] = $_POST[$k]; } }
    header('Location: /_eam/equipment.php?' . http_build_query($back), true, 303);
    exit;
}
$pm_flash = is_array($_SESSION['pm_flash'] ?? null) ? $_SESSION['pm_flash'] : null;
unset($_SESSION['pm_flash']);
$limit_flash = is_array($_SESSION['start_limit_flash'] ?? null) ? $_SESSION['start_limit_flash'] : null;
unset($_SESSION['start_limit_flash']);

try {
    /* OB1.5.0 (P1): this used to fetch and render every asset on every request.
 At 322 assets the page was 1.7 MB; the cost is linear in the fleet size. */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], wcc_equipment_search_columns());
    $base = ' FROM equipment e
             LEFT JOIN workshops w ON e.workshop_id = w.workshop_id
             LEFT JOIN production_lines l ON e.line_id = l.line_id
             WHERE e.deleted_at IS NULL' . ($searchSql ? ' AND ' . $searchSql : '');

    $cnt = $pdo->prepare('SELECT COUNT(*)' . $base);
    $cnt->execute($searchBind);
    $totalItems = (int)$cnt->fetchColumn();

    $stmt = $pdo->prepare('SELECT e.*, w.name as plant_name, l.name as line_name' . $base
        . ' ORDER BY e.equip_id ASC' . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Group schedules by equipment
    /* the machines on this page only, and only what the dialog shows (OP-67) */
    $pageIds = array_map(static fn($i) => (int)$i['equip_id'], $items);
    $equip_schedules = [];
    $equip_interval = [];
    if ($pageIds !== []) {
        $all_schedules = $pdo->query("
            SELECT s.schedule_id, s.equipment_id, s.title, s.frequency_days, s.frequency_cycles, s.next_run_date, s.last_run_date,
                   s.active, c.title AS checklist_title, ml.level_name
            FROM pm_schedules s
            LEFT JOIN pm_checklists c ON s.checklist_id = c.checklist_id
            LEFT JOIN maintenance_levels ml ON ml.id = s.level_id
            WHERE s.equipment_id IN (" . implode(',', $pageIds) . ")
            ORDER BY s.active DESC, s.frequency_days ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        /* DR-07: what pausing a schedule would leave open - shown before the person pauses it */
        $openWork = wcc_pm_open_work($pdo, array_map(static fn($s) => (int)$s['schedule_id'], $all_schedules));
        foreach ($all_schedules as $sch) {
            $ow = $openWork[(int)$sch['schedule_id']] ?? [];
            $sch['open_work_warn'] = $ow !== [] ? __n('pm.open_work.pause', count($ow), ['n' => count($ow), 'list' => wcc_pm_open_work_list($ow)]) : '';
            $equip_schedules[$sch['equipment_id']][] = $sch;
        }
        foreach ($items as $i) {
            if ((int)($i['pm_days_interval'] ?? 0) > 0) { $equip_interval[(int)$i['equip_id']] = (int)$i['pm_days_interval']; }
        }
    }
    $pm_checklists = $pm_can_edit ? $pdo->query('SELECT checklist_id, title FROM pm_checklists ORDER BY title')->fetchAll(PDO::FETCH_ASSOC) : [];
    $pm_levels = $pm_can_edit ? $pdo->query('SELECT id, level_name FROM maintenance_levels ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC) : [];

    /* OB1.5.0 (P1): these dropdowns used to be built from $items. Once $items is one
 page, that would silently shrink the filter lists to whatever happened to be on
 screen - so they are read from the whole table instead. */
    $filterPlants = $pdo->query('SELECT DISTINCT w.name FROM equipment e
        JOIN workshops w ON e.workshop_id = w.workshop_id
        WHERE e.deleted_at IS NULL AND w.name <> "" ORDER BY w.name')->fetchAll(PDO::FETCH_COLUMN);
    require_once __DIR__ . '/../inc/equipment_categories.php';
    $filterCategories = wcc_eqcat_in_use($pdo);   /* each spelling once, as the rows are filtered (OP-109) */
    $filterLinesData = [];
    foreach (
        $pdo->query('SELECT DISTINCT l.name AS line_name, w.name AS plant_name FROM equipment e
        JOIN production_lines l ON e.line_id = l.line_id
        LEFT JOIN workshops w ON e.workshop_id = w.workshop_id
        WHERE e.deleted_at IS NULL ORDER BY l.name') as $r
    ) {
        $filterLinesData[$r['line_name']] = $r['plant_name'] ?? '';
    }
    sort($filterPlants);
    ksort($filterLinesData);
    sort($filterCategories);
} catch (PDOException $e) {
    wcc_user_error(__('error.load.equipment'), $e->getMessage());
}
?>
<?php
$page_title = __('nav.equipment');
require_once __DIR__ . '/../inc/version.php';
$extra_head = ($extra_head ?? '') . '<script src="' . htmlspecialchars(wcc_asset('/js/equipment-export.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n";
$extra_css = array_merge($extra_css ?? [], [wcc_asset('/css/pm-levels.css')]);   /* OP-106 */
$extra_head = $extra_head . '<script src="' . htmlspecialchars(wcc_asset('/js/pm-preview.js'), ENT_QUOTES, 'UTF-8') . '" nonce="' . WCC_CN . '" defer></script>' . "\n";
require_once __DIR__ . '/../inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    .data-table th,
    .data-table td {
        padding: 8px 10px !important;
        white-space: nowrap;
    }

    .data-table .pill-btn {
        padding: 4px 8px !important;
        font-size: 0.8em !important;
    }

    #ledgerSearch {
        width: min(360px, 100%);
    }

    .layer-panel {
        background: transparent !important;
        border: 1px solid var(--panel-border) !important;
        border-radius: 8px;
        padding: 15px;
        box-shadow: none !important;
    }

    .layer-panel h4 {
        margin-top: 0;
        color: var(--text-accent);
        border-bottom: 1px solid var(--panel-border);
        padding-bottom: 5px;
        margin-bottom: 15px;
    }

    .data-pair {
        margin-bottom: 8px;
        font-size: 0.9em;
    }

    .data-pair strong {
        color: var(--text-secondary);
        display: inline-block;
        width: 140px;
    }

    .data-pair span {
        color: var(--text-primary);
        font-family: monospace;
    }

    /* Draggable Search Bar styling */
    .search-container {
        margin-bottom: 20px;
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 15px;
    }

    .search-input {
        padding: 10px 15px;
        border-radius: 20px;
        border: 1px solid var(--panel-border);
        background: var(--panel-bg);
        color: var(--text-primary);
        width: 300px;
        transition: border 0.3s;
    }

    .search-input:focus {
        outline: none;
        border-color: var(--text-accent);
    }

    /* Token Filter Styles */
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
        box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
        backdrop-filter: blur(10px);
        animation: fadeIn 0.2s ease-out;
    }

    .filter-token span {
        font-weight: bold;
        color: var(--text-accent);
    }

    .filter-token-close {
        cursor: pointer;
        color: var(--danger);
        font-weight: bold;
        transition: transform 0.2s;
    }

    .filter-token-close:hover {
        transform: scale(1.2);
    }

    @keyframes fadeIn {
        from {
            opacity: 0;
            transform: translateY(-5px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    /* Candy Buttons Dropdowns */
    .candy-filters {
        display: flex;
        gap: 15px;
        margin-bottom: 20px;
        align-items: center;
    }

    .candy-btn {
        background: linear-gradient(135deg, var(--panel-bg), rgba(255, 255, 255, 0.05));
        border: 1px solid var(--panel-border);
        border-radius: 25px;
        padding: 8px 20px;
        color: var(--text-primary);
        font-weight: 600;
        font-size: 0.9em;
        cursor: pointer;
        box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        backdrop-filter: blur(5px);
        appearance: none;
        -webkit-appearance: none;
        -moz-appearance: none;
        outline: none;
        transition: all 0.2s ease;
    }

    .candy-btn:hover,
    .candy-btn:focus {
        border-color: var(--text-accent);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2);
    }

    .candy-btn option {
        background: var(--bg-dark);
        color: var(--text-primary);
    }

    /* Custom Multi-Select Dropdowns */
    .candy-dropdown {
        position: relative;
        display: inline-block;
    }

    .candy-dropdown-menu {
        display: none;
        position: absolute;
        top: 100%;
        left: 0;
        margin-top: 8px;
        background: rgba(15, 23, 42, 0.95);
        border: 1px solid var(--text-accent);
        border-radius: 12px;
        padding: 10px;
        min-width: 220px;
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.5);
        backdrop-filter: blur(15px);
        z-index: 1000;
        max-height: 300px;
        overflow-y: auto;
    }

    .candy-dropdown-menu.show {
        display: block;
        animation: fadeIn 0.15s ease-out;
    }

    .candy-dropdown-item {
        display: flex;
        align-items: center;
        padding: 6px 8px;
        cursor: pointer;
        border-radius: 6px;
        color: var(--text-primary);
        transition: background 0.1s;
    }

    .candy-dropdown-item:hover {
        background: rgba(255, 255, 255, 0.1);
    }

    .candy-dropdown-item input[type="checkbox"] {
        margin-right: 10px;
        cursor: pointer;
        accent-color: var(--text-accent);
        transform: scale(1.1);
    }

    .candy-search {
        width: 100%;
        padding: 6px 10px;
        margin-bottom: 8px;
        box-sizing: border-box;
        background: rgba(0, 0, 0, 0.2);
        border: 1px solid var(--panel-border);
        border-radius: 6px;
        color: var(--text-primary);
        outline: none;
    }

    .candy-search:focus {
        border-color: var(--text-accent);
    }

    .candy-options {
        max-height: 250px;
        overflow-y: auto;
    }

    .candy-dropdown-item.hidden-by-search {
        display: none !important;
    }

    .candy-dropdown-item.hidden-by-cascade {
        display: none !important;
    }
/* OP-67: the PM dialog */
.pm-sched { background: var(--input-bg); border: 1px solid var(--panel-border); border-radius: 6px; padding: 12px 15px; display: flex; flex-direction: column; gap: 6px; }
.pm-sched.is-paused { opacity: 0.75; }
/* DR-07: the warning a pause with open work orders shows */
.pm-pause-warn { margin: 8px 0; padding: 8px 10px; border: 1px solid var(--warning-border); border-radius: 8px; background: var(--warning-bg); color: var(--text-primary); }
.pm-pause-warn[hidden] { display: none; }
.pm-pause-warn p { margin: 0 0 6px; }
.pm-pause-warn { flex-basis: 100%; }
.pm-pause-warn label.pm-pause-ack { display: flex; flex-direction: row; align-items: center; gap: 8px; margin: 0; font-weight: 600; }
.pm-pause-warn input[type=checkbox] { width: auto; margin: 0; }
.pm-sched-head { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; }
.pm-sched-title { color: var(--text-accent); font-size: 1.05em; overflow-wrap: anywhere; }
.pm-badge { background: var(--panel-border); padding: 2px 8px; border-radius: 12px; font-size: 0.85em; white-space: nowrap; }
.pm-badge.is-paused { background: var(--warning-bg); color: var(--warning); }
.pm-sched-meta { color: var(--text-secondary); font-size: 0.9em; margin: 0; }
.pm-modal-empty { text-align: center; padding: 16px; color: var(--text-secondary); line-height: 1.5; }
.pm-empty-head { display: block; color: var(--text-primary); margin-bottom: 6px; }
.pm-interval-note { color: var(--text-secondary); font-size: 0.9em; margin: 0; }
.pm-edit summary { cursor: pointer; color: var(--text-accent); font-weight: 600; }
.pm-form { display: flex; flex-wrap: wrap; gap: 10px 14px; align-items: flex-end; margin-top: 10px; }
.pm-form .pm-field { display: flex; flex-direction: column; gap: 4px; font-size: 0.9em; min-width: 0; }
.pm-form .pm-field input[type=text] { min-width: 220px; }
.pm-form .pm-field input[type=number] { width: 110px; }
.pm-form button { width: auto; margin: 0; }
.pm-flash { margin: 0; font-weight: 600; }
.pm-flash.is-ok { color: var(--success); }
.pm-flash.is-err { color: var(--danger); }
    /* OP-71: the machine's repair start limit */
    .start-limit-form { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin: 4px 0 10px; }
    .start-limit-form select { max-width: 100%; padding: 4px 8px; border-radius: var(--radius-sm); background: var(--input-bg); color: var(--text-primary); border: 1px solid var(--panel-border); }
    .start-limit-src { color: var(--text-muted); font-size: var(--fs-xs); }
    .start-limit-flash { margin: 0 0 12px; padding: 10px 14px; border-radius: var(--radius-sm); border: 1px solid var(--info-border); background: var(--info-bg); color: var(--text-primary); }
    .start-limit-flash.is-err { border-color: var(--danger); background: var(--danger-bg); }
</style>
<script nonce="<?= WCC_CN ?>">
    // Candy Multi-Select Logic
    let activeCandyFilters = {
        Workshop: [],
        Line: [],
        Category: []
    };

    /* the keys above are data; this is what a person reads for each */
    function candyLabel(name) {
        return t({ Workshop: 'filter.workshop', Line: 'filter.line', Category: 'filter.category' }[name] || name);
    }

    function toggleCandyMenu(id) {
        document.querySelectorAll('.candy-dropdown-menu').forEach(el => {
            if (el.id !== id) el.classList.remove('show');
        });
        document.getElementById(id).classList.toggle('show');
    }

    document.addEventListener('click', function(e) {
        if (!e.target.closest('.candy-dropdown')) {
            document.querySelectorAll('.candy-dropdown-menu').forEach(el => el.classList.remove('show'));
        }
    });

    function updateCandyFilter(filterName, menuId) {
        let menu = document.getElementById(menuId);
        let checks = menu.querySelectorAll('input[type="checkbox"]:checked');
        let vals = Array.from(checks).map(cb => cb.value);
        activeCandyFilters[filterName] = vals;

        let btn = menu.previousElementSibling;
        if (vals.length === 0) {
            btn.textContent = t('filter.chip_all', { name: candyLabel(filterName) }) + ' ▾';
            btn.style.borderColor = '';
            btn.style.background = '';
        } else if (vals.length === 1) {
            btn.textContent = t('filter.chip_one', { name: candyLabel(filterName), value: vals[0] }) + ' ▾';
            btn.style.borderColor = 'var(--text-accent)';
            btn.style.background = 'rgba(56, 189, 248, 0.1)';
        } else {
            btn.textContent = t('filter.chip_n', { name: candyLabel(filterName), n: vals.length }) + ' ▾';
            btn.style.borderColor = 'var(--text-accent)';
            btn.style.background = 'rgba(56, 189, 248, 0.1)';
        }

        if (filterName === 'Workshop') {
            let lineItems = document.querySelectorAll('#menuLine .line-item');
            let lineChanged = false;
            lineItems.forEach(item => {
                let w = item.getAttribute('data-plant');
                if (vals.length === 0 || vals.includes(w)) {
                    item.classList.remove('hidden-by-cascade');
                } else {
                    item.classList.add('hidden-by-cascade');
                    let cb = item.querySelector('input');
                    if (cb.checked) {
                        cb.checked = false;
                        lineChanged = true;
                    }
                }
            });
            if (lineChanged) {
                let checksLine = document.getElementById('menuLine').querySelectorAll('input[type="checkbox"]:checked');
                activeCandyFilters['Line'] = Array.from(checksLine).map(cb => cb.value);
                let btnLine = document.getElementById('menuLine').previousElementSibling;
                if (activeCandyFilters['Line'].length === 0) {
                    btnLine.textContent = t('filter.chip_all', { name: candyLabel('Line') }) + ' ▾';
                    btnLine.style.borderColor = '';
                    btnLine.style.background = '';
                } else if (activeCandyFilters['Line'].length === 1) {
                    btnLine.textContent = t('filter.chip_one', { name: candyLabel('Line'), value: activeCandyFilters['Line'][0] }) + ' ▾';
                } else {
                    btnLine.textContent = t('filter.chip_n', { name: candyLabel('Line'), n: activeCandyFilters['Line'].length }) + ' ▾';
                }
            }
        }

        if (typeof filterTable === 'function') filterTable();
    }

    function filterCandyOptions(menuId, query) {
        let menu = document.getElementById(menuId);
        let labels = menu.querySelectorAll('.candy-dropdown-item');
        query = query.toLowerCase();
        labels.forEach(lbl => {
            let text = lbl.textContent.toLowerCase();
            if (text.includes(query)) {
                lbl.classList.remove('hidden-by-search');
            } else {
                lbl.classList.add('hidden-by-search');
            }
        });
    }

    // Draggable Search Filter Logic (Tokenized)
    let activeFilters = [];
    let filterIdCounter = 0;
    let activeColumnIndex = -1;

    function getColumnName(index) {
        let th = document.querySelector("#ledgerTable thead tr").children[index];
        return th ? (th.innerText || th.textContent).trim() : "Column";
    }

    function createFilterToken(colIndex, query) {
        let colName = getColumnName(colIndex);
        let id = 'filter-' + filterIdCounter++;
        activeFilters.push({
            id: id,
            colIndex: colIndex,
            query: query.toUpperCase()
        });

        let area = document.getElementById('activeFiltersArea');
        let token = document.createElement('div');
        token.id = id;
        token.className = 'filter-token';
        token.innerHTML = '<span>' + escapeHtml(colName) + ':</span> ' + escapeHtml(query) + ' <div class="filter-token-close" data-cn="<?= WCC_CN ?>" data-on-click="removeFilterToken(\'' + id + '\')">✖</div>';
        if (typeof wccAppendFilterToken === 'function') {
            wccAppendFilterToken(area, token);
        } else {
            area.appendChild(token);
        }
    }

    function removeFilterToken(id) {
        activeFilters = activeFilters.filter(f => f.id !== id);
        let token = document.getElementById(id);
        if (token) token.remove();
        filterTable();
    }

    function handleSearchInput(ev) {
        if (ev.key === 'Enter' && activeColumnIndex > -1 && ev.target.value.trim() !== '') {
            lockToken();
        } else {
            filterTable();
        }
    }

    function lockToken() {
        var input = document.getElementById("ledgerSearch");
        var query = input.value.trim();
        if (query !== '' && activeColumnIndex > -1) {
            createFilterToken(activeColumnIndex, query);
            input.value = '';
            resetSearchPosition();
        }
    }

    function filterTable() {
        var input = document.getElementById("ledgerSearch");
        /* the search the server already ran is not filtered again here: it also looks in columns the table does not show
           (brand, model, serial), and those rows used to vanish (OP-108) */
        var served = (new URL(window.location.href).searchParams.get('q') || '').trim().toUpperCase();
        var globalFilter = input ? input.value.trim().toUpperCase() : "";
        if (globalFilter === served) globalFilter = "";
        var table = document.getElementById("ledgerTable");
        var tr = table.getElementsByClassName("parent-row");
        var colFilters = document.querySelectorAll(".col-filter");

        let visibleCount = 0;

        for (let i = 0; i < tr.length; i++) {
            let matchFound = true;
            let tds = tr[i].getElementsByTagName("td");

            // Handle Global Filter
            if (globalFilter) {
                let globalMatch = false;
                for (let j = 0; j < tds.length; j++) {
                    let cell = tds[j];
                    if (cell) {
                        let txt = (cell.getAttribute('data-search') || cell.textContent || cell.innerText || '').toUpperCase();
                        if (txt.indexOf(globalFilter) > -1) {
                            globalMatch = true;
                            break;
                        }
                    }
                }
                if (!globalMatch) matchFound = false;
            }

            // Handle Column Filters (from table headers)
            if (matchFound) {
                for (let cf of colFilters) {
                    let colIdx = parseInt(cf.getAttribute('data-col'));
                    let filterValue = cf.value.trim().toUpperCase();
                    if (filterValue !== '') {
                        let cell = tds[colIdx];
                        if (cell) {
                            let txt = (cell.getAttribute('data-search') || cell.textContent || cell.innerText || '').toUpperCase();
                            if (txt.indexOf(filterValue) === -1) {
                                matchFound = false;
                                break;
                            }
                        }
                    }
                }
            }

            // Dropdown Candy Filters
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

            if (matchFound) {
                tr[i].style.display = "";
                visibleCount++;
                let childId = 'acc-' + tr[i].getAttribute('data-id');
                let childRow = document.getElementById(childId);
                if (childRow && childRow.classList.contains('expanded')) {
                    childRow.style.display = "";
                }
            } else {
                tr[i].style.display = "none";
                let childId = 'acc-' + tr[i].getAttribute('data-id');
                let childRow = document.getElementById(childId);
                if (childRow) {
                    childRow.style.display = "none";
                }
            }
        }
        
        let countEl = document.getElementById("searchMatchCount");
        if (countEl) countEl.innerText = t('search.matches', { n: visibleCount });

        if (typeof wccRefreshSearchMatchCount === 'function') {
            wccRefreshSearchMatchCount(tr, globalFilter !== '' || activeFilters.length > 0);
        }
    }

    function allowDrop(ev) {
        ev.preventDefault();
    }

    function dragSearch(ev) {
        ev.dataTransfer.setData("text", ev.target.id);
    }

    function dropSearch(ev, thElement) {
        ev.preventDefault();
        var container = document.getElementById("searchContainerOrig");
        var input = document.getElementById("ledgerSearch");
        var lockBtn = document.getElementById("lockTokenBtn");
        var colIndex = Array.from(thElement.parentNode.children).indexOf(thElement);
        var query = input.value.trim();

        if (query !== '') {
            createFilterToken(colIndex, query);
            input.value = '';
            resetSearchPosition();
        } else {
            thElement.appendChild(container);
            container.style.marginTop = '10px';
            input.style.width = '100%';
            input.placeholder = t('search.type_click_to_lock');
            activeColumnIndex = colIndex;
            lockBtn.style.display = 'block';
            input.focus();
            filterTable();
        }
    }

    function resetSearchPosition() {
        let wrapper = document.getElementById('searchWrapper');
        let container = document.getElementById('searchContainerOrig');
        let input = document.getElementById('ledgerSearch');
        let lockBtn = document.getElementById('lockTokenBtn');

        wrapper.appendChild(container);
        container.style.marginTop = '0';
        input.style.width = '';
        input.placeholder = (typeof t === 'function' ? t('search.placeholder_equipment') : 'Search by name, uuid, brand... (Drag to column)');
        lockBtn.style.display = 'none';
        activeColumnIndex = -1;
        filterTable();
    }

    // search match count init — show total on load
    (function() {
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
    <?php if ($limit_flash !== null): ?>
    <div class="start-limit-flash <?= $limit_flash['ok'] ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$limit_flash['msg'], ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <div class="page-header">
        <h1><?= __e('nav.equipment') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:flex-end;">
            <a class="pill-btn" href="/_eam/plant_map.php" data-cn="<?= WCC_CN ?>" data-css="text-decoration:none;"><?= __e('plant_map.title') ?></a>
            <button type="button" class="pill-btn pill-info" id="equipExportBtn" data-table="ledgerTable" data-page="list" data-csrf="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>" title="<?= __e('eam.equipment_export.hint') ?>" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="wccEquipmentExport(this)">⬇️ <?= __e('eam.equipment_export.button') ?></button>
        <div id="searchWrapper">
            <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" draggable="true" data-on-dragstart="dragSearch(event)">
                <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;" aria-hidden="true">🔍</span>
                <input type="text" id="ledgerSearch" aria-label="<?= __e('search.aria_equipment') ?>" data-cn="<?= WCC_CN ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;" data-on-keyup="handleSearchInput(event)" placeholder="<?= __e('search.placeholder_equipment') ?>"
                    data-on-dblclick="resetSearchPosition()">
                <span id="lockTokenBtn" data-cn="<?= WCC_CN ?>" data-on-click="lockToken()" data-css="display:none; position:absolute; right:10px; top:50%; transform:translateY(-50%); cursor:pointer; font-size:1.1em; transition: transform 0.2s;" title="<?= __e('search.lock_token') ?>" data-on-mouseover="this.style.transform='translateY(-50%) scale(1.2)'" data-on-mouseout="this.style.transform='translateY(-50%) scale(1)'">🔒</span>
            </div>
        </div>
        </div>
    </div>

    <div class="candy-filters">
        <div class="candy-dropdown" id="dropdownPlant">
            <button class="candy-btn" data-cn="<?= WCC_CN ?>" data-on-click="toggleCandyMenu('menuPlant')"><?= __e('filter.chip_all', ['name' => __('filter.workshop')]) ?> ▾</button>
            <div class="candy-dropdown-menu" id="menuPlant">
                <input type="text" class="candy-search" placeholder="<?= __e('eam.vault_equipment.search_workshop') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterCandyOptions('menuPlant', this.value)" data-on-click="event.stopPropagation()">
                <div class="candy-options">
                    <?php foreach ($filterPlants as $p): ?>
                        <label class="candy-dropdown-item">
                            <input type="checkbox" value="<?= htmlspecialchars($p) ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateCandyFilter('Workshop', 'menuPlant')">
                            <?= htmlspecialchars($p) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="candy-dropdown" id="dropdownLine">
            <button class="candy-btn" data-cn="<?= WCC_CN ?>" data-on-click="toggleCandyMenu('menuLine')"><?= __e('filter.chip_all', ['name' => __('filter.line')]) ?> ▾</button>
            <div class="candy-dropdown-menu" id="menuLine">
                <input type="text" class="candy-search" placeholder="<?= __e('eam.vault_equipment.search_line') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterCandyOptions('menuLine', this.value)" data-on-click="event.stopPropagation()">
                <div class="candy-options">
                    <?php foreach ($filterLinesData as $l => $w): ?>
                        <label class="candy-dropdown-item line-item" data-plant="<?= htmlspecialchars($w) ?>">
                            <input type="checkbox" value="<?= htmlspecialchars($l) ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateCandyFilter('Line', 'menuLine')">
                            <?= htmlspecialchars($l) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="candy-dropdown" id="dropdownCategory">
            <button class="candy-btn" data-cn="<?= WCC_CN ?>" data-on-click="toggleCandyMenu('menuCategory')"><?= __e('filter.chip_all', ['name' => __('filter.category')]) ?> ▾</button>
            <div class="candy-dropdown-menu" id="menuCategory">
                <input type="text" class="candy-search" placeholder="<?= __e('eam.vault_equipment.search_category') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterCandyOptions('menuCategory', this.value)" data-on-click="event.stopPropagation()">
                <div class="candy-options">
                    <?php foreach ($filterCategories as $c): ?>
                        <label class="candy-dropdown-item">
                            <input type="checkbox" value="<?= htmlspecialchars($c) ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateCandyFilter('Category', 'menuCategory')">
                            <?= htmlspecialchars($c) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
        <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
    </div>
    <?= wcc_pager_html($pg, $totalItems, 'assets') ?>
    <table class="data-table" id="ledgerTable" data-cn="<?= WCC_CN ?>" data-css="table-layout: fixed; width: 100%;">
        <colgroup>
            <col data-cn="<?= WCC_CN ?>" data-css="width: auto;"> <!-- Asset Name -->
            <col data-cn="<?= WCC_CN ?>" data-css="width: 180px;"> <!-- UUID -->
            <col data-cn="<?= WCC_CN ?>" data-css="width: 200px;"> <!-- Category -->
            <col data-cn="<?= WCC_CN ?>" data-css="width: 180px;"> <!-- Criticality -->
            <col data-cn="<?= WCC_CN ?>" data-css="width: 250px;"> <!-- Plant/Line -->
            <col data-cn="<?= WCC_CN ?>" data-css="width: 120px;"> <!-- Status -->
        </colgroup>
        <thead>
            <tr>
                <th data-field="name"><?= __e('eam.equipment.asset_name') ?></th>
                <th data-field="uuid">UUID</th>
                <th data-field="category"><?= __e('eam.equipment.category') ?></th>
                <th data-field="criticality"><?= __e('eam.equipment.criticality') ?></th>
                <th data-field="location"><?= __e('eam.equipment.plant_line') ?></th>
                <th data-field="active" data-cn="<?= WCC_CN ?>" data-css="text-align: right;"><?= __e('common.status') ?></th>
            </tr>
            <tr class="filter-row">
                <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('eam.equipment.filter_asset') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('eam.equipment.filter_uuid') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                <th>
                    <select class="col-filter" data-col="2" aria-label="<?= __e('eam.equipment.filter_by_category') ?>" data-cn="<?= WCC_CN ?>" data-on-change="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);">
                        <option value=""><?= __e('eam.equipment.all_categories') ?></option>
                        <?php foreach ($filterCategories as $c): ?>
                            <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </th>
                <th>
                    <select class="col-filter" data-col="3" aria-label="<?= __e('eam.equipment.filter_by_criticality') ?>" data-cn="<?= WCC_CN ?>" data-on-change="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);">
                        <option value=""><?= __e('eam.equipment.all_criticalities') ?></option>
                        <option value="CLASS A"><?= __e('eam.equipment.class_a_critical') ?></option>
                        <option value="CLASS B"><?= __e('eam.equipment.class_b_important') ?></option>
                        <option value="CLASS C"><?= __e('eam.equipment.class_c_standard') ?></option>
                    </select>
                </th>
                <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('eam.equipment.filter_location') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                <th>
                    <select class="col-filter" data-col="5" aria-label="<?= __e('eam.equipment.filter_by_status') ?>" data-cn="<?= WCC_CN ?>" data-on-change="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);">
                        <option value=""><?= __e('eam.equipment.all_statuses') ?></option>
                        <option value="ONLINE"><?= __e('eam.equipment.online') ?></option>
                        <option value="OFFLINE"><?= __e('eam.equipment.offline') ?></option>
                    </select>
                </th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $i):
                $cid = $i['equip_id'];
                $war_status = "Unknown";
                $war_color = "var(--text-secondary)";
                if ($i['warranty_expiry']) {
                    if (strtotime((string)$i['warranty_expiry']) > time()) {
                        $war_status = "Active";
                        $war_color = "var(--success)";
                    } else {
                        $war_status = "Expired";
                        $war_color = "var(--danger)";
                    }
                }
                // Criticality A/B/C -> the design system's real badge classes, computed
                // once and used for both the table cell and the detail panel below.
                $crit = strtoupper($i['criticality'] ?? 'B');
                $critMap = [
                    'A' => [__('eam.vault_equipment.crit_critical'), 'badge-critical'],
                    'B' => [__('eam.vault_equipment.crit_important'), 'badge-crit-b'],
                    'C' => [__('eam.vault_equipment.crit_standard'), 'badge-crit-c'],
                ];
                [$critLabel, $critClass] = $critMap[$crit] ?? [__('eam.vault_equipment.crit_unrated'), 'badge-normal'];
                $seek = wcc_equipment_cell_texts($i, 'list');   /* what the filters compare, here and in the Excel export */
            ?>
                <tr class="parent-row" data-id="<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>" data-plant="<?= htmlspecialchars($i['plant_name'] ?? '') ?>" data-line="<?= htmlspecialchars($i['line_name'] ?? '') ?>" data-cat="<?= htmlspecialchars($i['category'] ?? '') ?>">
                    <td data-search="<?= htmlspecialchars((string)$seek['name'], ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color: var(--text-accent);">
                        <span class="row-arrow">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                                <polyline points="9 18 15 12 9 6"></polyline>
                            </svg>
                        </span>
                        <?= htmlspecialchars((string)$i['equip_name']) ?>
                        <span data-cn="<?= WCC_CN ?>" data-css="display:none;"><?= htmlspecialchars(!empty($i['asset_purchase_id']) ? $i['asset_purchase_id'] : '') ?></span>
                    </td>
                    <td data-search="<?= htmlspecialchars((string)$seek['uuid'], ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; font-size: 0.8em; color: var(--text-secondary);"><?= htmlspecialchars(!empty($i['asset_uuid']) ? $i['asset_uuid'] : __('common.na')) ?></td>
                    <td data-search="<?= htmlspecialchars((string)$seek['category'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(!empty($i['category']) ? $i['category'] : __('common.na')) ?></td>
                    <td data-search="<?= htmlspecialchars((string)$seek['criticality'], ENT_QUOTES, 'UTF-8') ?>">
                        <span class="<?= htmlspecialchars((string)($critClass), ENT_QUOTES, 'UTF-8') ?> prio-badge" title="<?= __e('eam.vault_equipment.criticality_is', ['label' => $critLabel]) ?>"><?= __e('eam.vault_equipment.class_badge', ['c' => $crit]) ?></span>
                    </td>
                    <td data-search="<?= htmlspecialchars((string)$seek['location'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(!empty($i['plant_name']) ? $i['plant_name'] : __('common.na')) ?> / <?= htmlspecialchars(!empty($i['line_name']) ? $i['line_name'] : __('common.na')) ?></td>
                    <td data-search="<?= htmlspecialchars((string)$seek['active'], ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="text-align: right;">
                        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: flex-end; align-items: center; gap: 8px;">
                            <?php if ($i['is_active']): ?>
                                <span class="status-closed" data-cn="<?= WCC_CN ?>" data-css="padding: 2px 8px; border-radius: 10px; font-size: 0.8em;"><?= __e('eam.equipment.online_badge') ?></span>
                            <?php else: ?>
                                <span class="status-open" data-cn="<?= WCC_CN ?>" data-css="padding: 2px 8px; border-radius: 10px; font-size: 0.8em;"><?= __e('eam.equipment.offline_badge') ?></span>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <tr id="acc-<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>" class="child-row">
                    <td colspan="6">
                        <div class="child-content" data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px;">

                            <div class="layer-panel">
                                <h4><?= __e('eam.equipment.identity_context') ?></h4>
                                <div class="data-pair"><strong><?= __e('eam.equipment.criticality') ?>:</strong> <span><span class="<?= htmlspecialchars((string)($critClass), ENT_QUOTES, 'UTF-8') ?> prio-badge"><?= __e('eam.vault_equipment.class_badge', ['c' => $crit]) ?></span> <?= htmlspecialchars((string)($critLabel), ENT_QUOTES, 'UTF-8') ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.oem_brand') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_brand']) ? $i['oem_brand'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.oem_model') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_model']) ? $i['oem_model'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.oem_serial') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_serial']) ? $i['oem_serial'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.plant_location') ?>:</strong> <span><?= htmlspecialchars(!empty($i['plant_name']) ? $i['plant_name'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.building_no_short') ?>:</strong> <span><?= htmlspecialchars(!empty($i['building_nr']) ? $i['building_nr'] : __('common.na')) ?></span></div>
                            </div>

                            <div class="layer-panel">
                                <h4><?= __e('eam.equipment.lifecycle_finance') ?></h4>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.asset_purchase_id_po') ?>:</strong> <span><?= htmlspecialchars(!empty($i['asset_purchase_id']) ? $i['asset_purchase_id'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.legacy_code') ?>:</strong> <span><?= htmlspecialchars(!empty($i['legacy_code']) ? $i['legacy_code'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.purchase_order_value_short') ?>:</strong> <span><?= htmlspecialchars(wcc_fx_money((float)($i['po_value'] ?? 0), $plant_currency)) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.lifecycle_horizon') ?>:</strong> <span><?= __e('eam.vault_equipment.n_years', ['n' => !empty($i['lifecycle_years']) ? $i['lifecycle_years'] : '10']) ?></span></div>
                                <?php
                                $tech_details = json_decode($i['technical_details'] ?? '{}', true);
                                $fat_display = !empty($tech_details['fat_na']) ? '<span data-cn="' . WCC_CN . '" data-css="text-decoration:line-through; color:var(--text-muted);">' . __e('common.na') . '</span>' : htmlspecialchars(!empty($i['fat_date']) ? $i['fat_date'] : __('common.pending'));
                                $sat_display = !empty($tech_details['sat_na']) ? '<span data-cn="' . WCC_CN . '" data-css="text-decoration:line-through; color:var(--text-muted);">' . __e('common.na') . '</span>' : htmlspecialchars(!empty($i['sat_date']) ? $i['sat_date'] : __('common.pending'));
                                ?>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.fat_signoff') ?>:</strong> <span><?= $fat_display ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.sat_signoff') ?>:</strong> <span><?= $sat_display ?></span></div>
                            </div>

                            <div class="layer-panel">
                                <h4><?= __e('eam.equipment.ops_parameters') ?></h4>
                                <div class="data-pair"><strong><?= __e('eam.equipment.base_voltage') ?>:</strong> <span><?= htmlspecialchars(!empty($i['base_voltage']) ? $i['base_voltage'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.equipment.base_pressure') ?>:</strong> <span><?= htmlspecialchars(!empty($i['base_pressure']) ? $i['base_pressure'] : __('common.na')) ?></span></div>

                                <?php $pmN = count($equip_schedules[(int)$i['equip_id']] ?? []); ?>
                                <div class="data-pair"><strong><?= __e('eam.vault_equipment.pm_schedules_2') ?>:</strong> <span><a href="#" class="pm-open-link" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); font-weight:600;" data-on-click="openViewPMsModal(<?= (int)$i['equip_id'] ?>, <?= wcc_jsa((string)$i['equip_name']) ?>); return false;"><?= $pmN > 0 ? htmlspecialchars(__n('eam.equipment.pm_count', $pmN), ENT_QUOTES, 'UTF-8') : __e('eam.equipment.show_pm_schedules') ?></a></span></div>
                                <?php /* OP-71: how far before the report a repair may start on this machine */
                                $limOverride = in_array($i['start_limit'] ?? null, WCC_START_LIMITS, true) ? (string)$i['start_limit'] : null;
                                $limEffective = $limOverride ?? $limit_site; ?>
                                <div class="data-pair" data-start-limit="<?= htmlspecialchars($limEffective, ENT_QUOTES, 'UTF-8') ?>"><strong><?= __e('eam.equipment.start_limit') ?>:</strong> <span><?= __e('admin.start_limit.' . $limEffective) ?> <em class="start-limit-src"><?= __e($limOverride === null ? 'eam.equipment.start_limit_site' : 'eam.equipment.start_limit_machine') ?></em></span></div>
                                <?php if ($limit_can_edit): ?>
                                <form method="POST" class="start-limit-form">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="start_limit_set">
                                    <input type="hidden" name="pm_equipment_id" value="<?= (int)$i['equip_id'] ?>">
                                    <?php foreach (['q', 'page', 'per'] as $__k): if (is_string($_GET[$__k] ?? null) && $_GET[$__k] !== ''): ?>
                                    <input type="hidden" name="<?= $__k ?>" value="<?= htmlspecialchars((string)$_GET[$__k], ENT_QUOTES, 'UTF-8') ?>">
                                    <?php endif; endforeach; ?>
                                    <label class="visually-hidden" for="startLimit<?= (int)$i['equip_id'] ?>"><?= __e('eam.equipment.start_limit') ?></label>
                                    <select name="start_limit" id="startLimit<?= (int)$i['equip_id'] ?>">
                                        <option value="" <?= $limOverride === null ? 'selected' : '' ?>><?= __e('eam.equipment.start_limit_use_site', ['site' => __('admin.start_limit.' . $limit_site)]) ?></option>
                                        <?php foreach (WCC_START_LIMITS as $__lim): ?>
                                        <option value="<?= htmlspecialchars($__lim) ?>" <?= $limOverride === $__lim ? 'selected' : '' ?>><?= __e('admin.start_limit.' . $__lim) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="pill-btn"><?= __e('eam.equipment.start_limit_save') ?></button>
                                </form>
                                <?php endif; ?>
                                <?php if ((int)($i['pm_days_interval'] ?? 0) > 0): ?>
                                <div class="data-pair"><strong><?= __e('eam.equipment.pm_interval_on_record') ?>:</strong> <span><?= htmlspecialchars(__n('eam.equipment.n_days', (int)$i['pm_days_interval']), ENT_QUOTES, 'UTF-8') ?></span></div>
                                <?php endif; ?>

                                <?php
                                $tech_details = json_decode($i['technical_details'] ?? '{}', true);
                                $custom_fields = $tech_details['custom_fields'] ?? [];
                                if (empty($custom_fields) && isset($tech_details['custom_name'])) {
                                    $custom_fields[] = ['key' => $tech_details['custom_name'], 'value' => $tech_details['custom_val']];
                                }
                                foreach ($custom_fields as $cf): if (!empty($cf['key'])):
                                ?>
                                        <div class="data-pair"><strong><?= htmlspecialchars((string)$cf['key']) ?>:</strong> <span><?= htmlspecialchars((string)$cf['value']) ?></span></div>
                                <?php endif;
                                endforeach; ?>
                                <div class="data-pair"><strong><?= __e('eam.equipment.bom_spares') ?>:</strong> <span><a href="#" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent);" data-on-click="openBOMModal(<?= $i['equip_id'] ?>, '<?= htmlspecialchars(addslashes($i['equip_name'])) ?>'); return false;"><?= __e('eam.equipment.view_linked_parts') ?></a></span></div>
                                <div class="data-pair"><strong><?= __e('eam.equipment.safety_sop') ?>:</strong> <span><a href="#" data-cn="<?= WCC_CN ?>" data-css="color:var(--danger);" data-on-click="openDocsModal(<?= (int)$i['equip_id'] ?>, <?= wcc_jsa((string)$i['equip_name']) ?>); return false;"><?= __e('eam.equipment.read_protocol') ?></a></span></div>
                            </div>

                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </main>

    <!-- BOM Modal -->
    <div id="wccBomModal" class="wcc-modal" data-cn="<?= WCC_CN ?>" data-css="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); z-index: 9999; align-items: center; justify-content: center;">
        <div class="wcc-modal-content" data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; padding: 30px; width: 90%; max-width: 600px; box-shadow: 0 15px 40px rgba(0,0,0,0.4);">
            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                <h3 id="bomModalTitle" data-cn="<?= WCC_CN ?>" data-css="margin: 0; color: var(--text-accent);"><?= __e('eam.equipment.linked_bom_spares') ?></h3>
                <button data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('wccBomModal').style.display='none'" data-css="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5em; line-height: 1;">&times;</button>
            </div>
            <input type="text" id="bomSearch" placeholder="<?= __e('search.placeholder_linked_parts') ?>" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.1); background: rgba(0,0,0,0.2); color: white; margin-bottom: 15px; box-sizing: border-box;" data-on-keyup="filterBOM()">
            <div data-cn="<?= WCC_CN ?>" data-css="max-height: 400px; overflow-y: auto;">
                <table class="wcc-table" data-cn="<?= WCC_CN ?>" data-css="width: 100%; text-align: left;">
                    <thead>
                        <tr>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border);"><?= __e('eam.vault_equipment.part_name') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border);">SKU</th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border);"><?= __e('eam.equipment.qty') ?></th>
                        </tr>
                    </thead>
                    <tbody id="bomTableBody">
                        <tr>
                            <td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 20px;"><?= __e('common.loading') ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Documents Modal -->
    <div id="wccDocsModal" class="wcc-modal" data-cn="<?= WCC_CN ?>" data-css="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); z-index: 9999; align-items: center; justify-content: center;">
        <div class="wcc-modal-content" data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; padding: 30px; width: 90%; max-width: 600px; box-shadow: 0 15px 40px rgba(0,0,0,0.4);">
            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                <h3 id="docsModalTitle" data-cn="<?= WCC_CN ?>" data-css="margin: 0; color: var(--text-accent);"><?= __e('eam.equipment.equipment_documents') ?></h3>
                <button data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('wccDocsModal').style.display='none'" data-css="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5em; line-height: 1;">&times;</button>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="max-height: 400px; overflow-y: auto; display: flex; flex-direction: column; gap: 10px;" id="docsListContainer">
                <div data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 20px; color: var(--text-secondary);"><?= __e('common.loading') ?></div>
            </div>
        </div>
    </div>

    <script nonce="<?= WCC_CN ?>">
        /* a link to one machine (#acc-<id>: the plant map, a saved PM schedule) opens its record */
        document.addEventListener('DOMContentLoaded', function () {
            const row = /^#acc-\d+$/.test(location.hash) ? document.getElementById(location.hash.slice(1)) : null;
            if (!row) return;
            row.style.display = 'table-row';
            row.previousElementSibling.classList.add('is-expanded');
            row.previousElementSibling.scrollIntoView({ block: 'center' });
        });

        function toggleChild(id) {
            const row = document.getElementById('acc-' + id);
            if (row.style.display === 'table-row') {
                row.style.display = 'none';
            } else {
                row.style.display = 'table-row';
            }
        }

        async function openBOMModal(equipId, equipName) {
            document.getElementById('bomModalTitle').innerText = t('eam.equipment.linked_bom_for', { name: equipName });
            document.getElementById('wccBomModal').style.display = 'flex';
            document.getElementById('bomTableBody').innerHTML = '<tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 20px;">' + escapeHtml(t('common.loading')) + '</td></tr>';
            document.getElementById('bomSearch').value = '';

            try {
                const resp = await fetch('/api/get_equipment_bom.php?equip_id=' + equipId);
                const result = await resp.json();
                if (result.status === 'success') {
                    if (result.data.length === 0) {
                        document.getElementById('bomTableBody').innerHTML = '<tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 20px; color: var(--text-secondary);">' + escapeHtml(t('eam.equipment.no_linked_parts')) + '</td></tr>';
                        return;
                    }
                    let html = '';
                    const esc = (typeof escapeHtml === 'function') ? escapeHtml : (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                    result.data.forEach(p => {
                        html += `<tr>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border); color: white;">${esc(p.part_name)}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border); color: var(--text-secondary);">${esc(p.sku)}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border); color: var(--text-secondary);">${esc(p.quantity)}</td>
                    </tr>`;
                    });
                    document.getElementById('bomTableBody').innerHTML = html;
                } else {
                    const esc = (typeof escapeHtml === 'function') ? escapeHtml : (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                    document.getElementById('bomTableBody').innerHTML = `<tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; color: #ef4444;">${esc(result.message)}</td></tr>`;
                }
            } catch (e) {
                document.getElementById('bomTableBody').innerHTML = `<tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; color: #ef4444;">${escapeHtml(t('eam.equipment.error_loading_bom'))}</td></tr>`;
            }
        }

        function filterBOM() {
            const q = document.getElementById('bomSearch').value.toLowerCase();
            const rows = document.getElementById('bomTableBody').getElementsByTagName('tr');
            for (let r of rows) {
                if (r.cells.length < 3) continue;
                const text = r.innerText.toLowerCase();
                r.style.display = text.includes(q) ? '' : 'none';
            }
        }

        /* DR-07 A16: the list, and for manage_equipment upload and delete (js/wcc-docs.js) */
        function openDocsModal(equipId, equipName) {
            return wccDocsOpen({ entity: 'equipment', id: equipId, name: equipName, canEdit: <?= can('manage_equipment') ? 'true' : 'false' ?>,
                                 csrf: <?= json_encode(wcc_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> });
        }
    </script>


    <!-- View PMs Modal -->
    <div id="viewPMsModal" class="modal">
        <div class="modal-content" role="dialog" aria-modal="true" aria-labelledby="viewPMsTitle" data-cn="<?= WCC_CN ?>" data-css="max-width: 600px;">
            <?php /* The header wrapped its title after two words and floated the x mid-width (UX walkthrough 2026-10-15):
                     global.css gives every .modal-content button width:100% and margin-top:20px, so the close button
                     claimed the row. It now takes only its own size; the title takes the rest and wraps only if it must. */ ?>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom: 20px;">
                <h3 id="viewPMsTitle" data-cn="<?= WCC_CN ?>" data-css="margin:0; flex:1 1 auto; min-width:0; overflow-wrap:anywhere;">⚙️ <?= __e('eam.equipment.active_pm_schedules') ?></h3>
                <button type="button" aria-label="<?= __e('common.close') ?>" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('viewPMsModal').style.display='none'" data-css="flex:0 0 auto; width:auto; margin:0; padding:0 4px; background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5em; line-height: 1;">&times;</button>
            </div>

            <div id="pmListContainer" data-cn="<?= WCC_CN ?>" data-css="display:flex; flex-direction:column; gap:10px;">
                <!-- PMs injected here -->
            </div>
        </div>
    </div>

    <script nonce="<?= WCC_CN ?>">
        /* OP-67: the machine's PM schedules - next due, last done, paused - and, for the PM permission, the forms that
           add or change one (posted to this page; inc/pm_setup.php checks and audits). Built with the DOM: no stored
           text is ever parsed as markup. */
        const equipSchedules = <?= json_encode($equip_schedules, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const equipInterval = <?= json_encode((object)$equip_interval, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const PM_EDIT = <?= json_encode($pm_can_edit ? [
            'csrf' => wcc_csrf_token(),
            'checklists' => array_map(static fn($c) => [(int)$c['checklist_id'], (string)$c['title']], $pm_checklists),
            'levels' => array_map(static fn($l) => [(int)$l['id'], (string)$l['level_name']], $pm_levels),
            'back' => array_filter(['q' => $pg['q'] ?? '', 'page' => (string)($pg['page'] ?? ''), 'per' => (string)($pg['per'] ?? '')], static fn($v) => $v !== '' && $v !== '1'),
        ] : null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const PM_FLASH = <?= json_encode($pm_flash, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        function pmEl(tag, cls, text) {
            const e = document.createElement(tag);
            if (cls) e.className = cls;
            if (text !== undefined && text !== null) e.textContent = String(text);
            return e;
        }
        function pmField(form, labelText, input) {
            const l = pmEl('label', 'pm-field');
            l.appendChild(pmEl('span', '', labelText));
            l.appendChild(input);
            form.appendChild(l);
        }
        function pmInput(type, name, value, attrs) {
            const i = document.createElement('input');
            i.type = type; i.name = name;
            if (value !== undefined && value !== null) i.value = String(value);
            Object.keys(attrs || {}).forEach(k => i.setAttribute(k, attrs[k]));
            return i;
        }
        function pmForm(action, equipId) {
            const f = document.createElement('form');
            f.method = 'post'; f.action = '/_eam/equipment.php'; f.className = 'pm-form';
            f.appendChild(pmInput('hidden', 'csrf', PM_EDIT.csrf));
            f.appendChild(pmInput('hidden', 'action', action));
            f.appendChild(pmInput('hidden', 'pm_equipment_id', equipId));
            Object.keys(PM_EDIT.back || {}).forEach(k => f.appendChild(pmInput('hidden', k, PM_EDIT.back[k])));
            return f;
        }
        function pmSelect(name, options, emptyLabel) {
            const s = document.createElement('select');
            s.name = name;
            const o0 = pmEl('option', '', emptyLabel); o0.value = ''; s.appendChild(o0);
            options.forEach(([id, label]) => { const o = pmEl('option', '', label); o.value = String(id); s.appendChild(o); });
            return s;
        }
        function pmDate(iso) {
            if (!iso) return '—';
            const d = new Date(iso + 'T00:00:00');
            return (typeof wccFormatDate === 'function') ? wccFormatDate(d, { day: '2-digit', month: 'short', year: 'numeric' }) : iso;
        }

        function openViewPMsModal(equipId, equipName) {
            document.getElementById('viewPMsTitle').innerText = '⚙️ ' + t('eam.equipment.pm_schedules_for', { name: equipName });
            const container = document.getElementById('pmListContainer');
            container.textContent = '';
            const params = new URLSearchParams(location.search);
            if (PM_FLASH && params.get('pm_open') === String(equipId)) {
                const msg = pmEl('p', 'pm-flash ' + (PM_FLASH.ok ? 'is-ok' : 'is-err'), PM_FLASH.msg);
                msg.setAttribute('role', 'status');
                msg.id = 'pmFlash';
                container.appendChild(msg);
            }

            const interval = equipInterval[equipId] || 0;
            const schedules = equipSchedules[equipId] || [];
            schedules.forEach(s => {
                const card = pmEl('div', 'pm-sched' + (String(s.active) === '1' ? '' : ' is-paused'));
                card.dataset.scheduleId = s.schedule_id;
                const head = pmEl('div', 'pm-sched-head');
                head.appendChild(pmEl('strong', 'pm-sched-title', s.title || ('#' + s.schedule_id)));
                let every = t('eam.equipment.every_n_days', { n: s.frequency_days });
                if (s.frequency_cycles) every += ' · ' + t('eam.equipment.or_n_cycles', { n: s.frequency_cycles });
                head.appendChild(pmEl('span', 'pm-badge', every));
                if (String(s.active) !== '1') head.appendChild(pmEl('span', 'pm-badge is-paused', t('eam.equipment.pm_paused')));
                card.appendChild(head);
                card.appendChild(pmEl('div', 'pm-sched-meta', t('eam.equipment.pm_next_last', { next: pmDate(s.next_run_date), last: pmDate(s.last_run_date) })));
                card.appendChild(pmEl('div', 'pm-sched-meta', t('eam.equipment.checklist_is', { name: s.checklist_title || t('eam.equipment.none_assigned') })
                    + (s.level_name ? ' · ' + t('eam.equipment.pm_level_is', { name: s.level_name }) : '')));
                if (PM_EDIT) {
                    const det = pmEl('details', 'pm-edit');
                    det.appendChild(pmEl('summary', '', t('eam.equipment.pm_change')));
                    const f = pmForm('pm_update', equipId);
                    f.appendChild(pmInput('hidden', 'schedule_id', s.schedule_id));
                    pmField(f, t('eam.equipment.pm_every_days'), pmInput('number', 'pm_frequency', s.frequency_days, { min: '1', max: '36500', required: 'required' }));
                    pmField(f, t('eam.equipment.pm_next_due'), pmInput('date', 'pm_next_date', s.next_run_date || '', { required: 'required' }));
                    const act = pmInput('checkbox', 'pm_active', '1');
                    act.checked = String(s.active) === '1';
                    pmField(f, t('eam.equipment.pm_active'), act);
                    if (s.open_work_warn && String(s.active) === '1') {
                        /* DR-07: pausing leaves its open work orders open - said first, and ticked to go on (logged) */
                        const warn = pmEl('div', 'pm-pause-warn');
                        warn.hidden = true;
                        warn.appendChild(pmEl('p', '', s.open_work_warn));
                        const ack = pmInput('checkbox', 'pm_ack', '1');
                        const al = pmEl('label', 'pm-pause-ack');
                        al.appendChild(ack);
                        al.appendChild(document.createTextNode(' ' + t('eam.equipment.pm_ack')));
                        warn.appendChild(al);
                        f.appendChild(warn);
                        const sync = () => { warn.hidden = act.checked; ack.required = !act.checked; if (act.checked) ack.checked = false; };
                        act.addEventListener('change', sync);
                        sync();
                    }
                    const b = pmEl('button', 'btn btn-primary btn-sm', t('eam.equipment.pm_save')); b.type = 'submit';
                    f.appendChild(b);
                    det.appendChild(f);
                    card.appendChild(det);
                }
                container.appendChild(card);
            });

            if (!schedules.length) {
                /* no schedule: say so AND say where schedules come from (the same guidance as the PM Calendar) */
                const empty = pmEl('div', 'pm-modal-empty');
                empty.appendChild(pmEl('strong', 'pm-empty-head', t('eam.equipment.no_pm_schedules')));
                empty.appendChild(pmEl('span', '', PM_EDIT ? t('eam.equipment.pm_add_here') : t('pm.how_schedules_are_created')));
                container.appendChild(empty);
            }
            if (interval > 0) {
                container.appendChild(pmEl('p', 'pm-interval-note', schedules.length ? t('eam.equipment.pm_interval_note', { n: interval }) : t('eam.equipment.pm_interval_unused', { n: interval })));
            }

            if (PM_EDIT) {
                const det = pmEl('details', 'pm-edit pm-add');
                if (!schedules.length) det.open = true;
                det.appendChild(pmEl('summary', '', t('eam.equipment.pm_add')));
                const f = pmForm('pm_add', equipId);
                f.id = 'pmAddForm';
                pmField(f, t('eam.equipment.pm_title'), pmInput('text', 'pm_title', t('eam.equipment.pm_default_title', { name: equipName }), { maxlength: '255', required: 'required' }));
                pmField(f, t('eam.equipment.pm_every_days'), pmInput('number', 'pm_frequency', interval || 30, { min: '1', max: '36500', required: 'required' }));
                /* OP-106: the level first - it proposes the closest checklist - and what the order will hold below */
                const pmLevel = pmSelect('pm_level_id', PM_EDIT.levels, t('eam.equipment.none_assigned'));
                const pmList = pmSelect('pm_checklist_id', PM_EDIT.checklists, t('eam.equipment.none_assigned'));
                pmField(f, t('eam.equipment.pm_level'), pmLevel);
                pmField(f, t('eam.equipment.pm_checklist'), pmList);
                const pmBox = pmEl('div', 'pm-preview');
                pmBox.hidden = true;
                f.appendChild(pmBox);
                wccPmPreview({ machine: () => equipId, level: pmLevel, checklist: pmList, parts: null, box: pmBox });
                f.appendChild(pmInput('hidden', 'pm_desc', ''));
                f.appendChild(pmEl('p', 'pm-sched-meta', t('eam.equipment.pm_add_hint')));
                const b = pmEl('button', 'btn btn-primary btn-sm', t('eam.equipment.pm_add_button')); b.type = 'submit';
                f.appendChild(b);
                det.appendChild(f);
                container.appendChild(det);
            }

            document.getElementById('viewPMsModal').style.display = 'flex';
        }

        /* back from a save: open the machine's dialog again, with the result (once the page's handlers are wired) */
        window.addEventListener('load', function () {
            const id = new URLSearchParams(location.search).get('pm_open');
            if (!id || !/^\d+$/.test(id)) return;
            const link = document.querySelector('.pm-open-link[data-on-click^="openViewPMsModal(' + id + ',"]');
            if (link) { link.click(); }
        });
    </script>

    <?= wcc_pager_script($pg, $totalItems) ?>
    <script src="<?= wcc_asset('/js/wcc-docs.js') ?>"></script>
    </body>

    </html>