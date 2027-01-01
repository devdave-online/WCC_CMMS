<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_users');
require_once __DIR__ . '/../inc/pagination.php';

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/techident.php';
$pdo = get_wcc_db_connection();

try {
    /* OB1.5.0 (P1): the sibling of _mgmt/users.php, reached from nav.php, and it had
       the same unbounded query - 3,683,659 bytes at 428 users. Fixing one page and
       not its twin is how a defect survives a fix. */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
        'username', 'full_name', 'badge_number', 'email', 'department', 'phone',
    ]);
    $where = $searchSql ? (' WHERE ' . $searchSql) : '';
    $c = $pdo->prepare('SELECT COUNT(*) FROM users' . $where);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare('SELECT * FROM users' . $where . ' ORDER BY user_id ASC' . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch PTO
    $ptoBalances = [];
    $ptoLogs = [];
    $ptoBooked = [];
    $ptoYearNow = (int)date('Y');
    try {
        $ptoBStmt = $pdo->query("SELECT * FROM user_pto_balances ORDER BY pto_year DESC");
        foreach($ptoBStmt->fetchAll(PDO::FETCH_ASSOC) as $pb) {
            $ptoBalances[$pb['user_id']][$pb['pto_year']] = $pb;
        }
        $ptoLStmt = $pdo->query("SELECT * FROM pto_logs ORDER BY created_at DESC, id DESC");
        foreach($ptoLStmt->fetchAll(PDO::FETCH_ASSOC) as $pl) {
            $ptoLogs[$pl['user_id']][] = $pl;
        }
        /* days taken this year by the ledger (a half day is 0.5) - it counted PTO cells until DR-07 A14 */
        $bookStmt = $pdo->query("SELECT user_id, COALESCE(-SUM(amount), 0) AS c FROM pto_logs WHERE pto_year = " . $ptoYearNow . " AND action_type IN ('consume', 'refund') GROUP BY user_id");
        foreach ($bookStmt->fetchAll(PDO::FETCH_ASSOC) as $br) {
            $ptoBooked[(int)$br['user_id']] = round((float)$br['c'], 2);
        }
    } catch(Exception $e) {}
    require_once __DIR__ . '/../inc/pto_monthly.php';
    $ptoHint = wcc_pto_monthly_hint($pdo);   /* OP-110: when the next monthly days come */

} catch (PDOException $e) { wcc_user_error(__('error.load.user_list'), $e->getMessage()); }
?>
<?php
$page_title = __('nav.users');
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
    </style>
    <script nonce="<?= WCC_CN ?>">
        
        function handleSearchInput(ev) {
            filterTable();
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
        
            if (typeof wccRefreshSearchMatchCount === 'function') {
                let anyColFilter = Array.from(colFilters).some(inp => inp.value !== "");
                wccRefreshSearchMatchCount(tr, globalFilter !== '' || anyColFilter);
            }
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
    <style nonce="<?= WCC_CN ?>">
        /* Tighten table to fit exactly inside the 1400px container */
        #usersListTable th, #usersListTable td {
            padding: 10px 8px;
            font-size: 0.9em;
        }
    </style>
<?php include __DIR__ . '/../nav.php'; ?>
<main class="dashboard-container">
    <div class="page-header" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px;">
        <h1><?= __e('nav.users') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center;">
            <?php /* this directory is read-only; accounts are managed in People & Competence (2026-10-01) */ ?>
            <a href="/_pcm/people.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">🎓 <?= __e('pcm.people.manage_in_pcm') ?></a>
            <div id="searchWrapper">
                <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                    <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                    <input type="text" id="ledgerSearch" aria-label="<?= __e('mgmt.users_list.search_users') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)"  placeholder="<?= __e('search.placeholder_users') ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">
                    
                </div>
            </div>
        </div>
    </div>
    
    <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
    </div>

    <?= wcc_pager_html($pg, $totalItems, 'accounts') ?>
    <table class="data-table" id="usersListTable">
        <thead>
            <tr>
                <th  class="col-min"><?= __e('mgmt.users_list.badge') ?></th>
                <th  class="col-main"><?= __e('mgmt.users_list.username') ?></th>
                <th  class="col-main"><?= __e('mgmt.users_list.full_name') ?></th>
                <th  class="col-min"><?= __e('mgmt.users_list.role_level') ?></th>
                <th  class="col-min"><?= __e('mgmt.users_list.status') ?></th>
                <th  class="col-min"><?= __e('mgmt.users_list.created_at') ?></th>
            </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
        </thead>
        <tbody>
            <?php foreach($items as $i):
                $role_label = get_role_name((int)$i['role_level']);
                $has_overrides = !empty($i['permissions_json']);
            ?>
            <tr class="parent-row" >
                <td data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;"><span class="row-arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></span><?= htmlspecialchars($i['badge_number'] ?? __('common.na')) ?></td>
                <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color: var(--text-accent); white-space:nowrap;"><?= htmlspecialchars((string)$i['username']) ?></td>
                <td><?= htmlspecialchars($i['full_name'] ?? __('common.na')) ?></td>
                <td data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">
                    <?= __e('mgmt.users_list.level_role', ['n' => (int)$i['role_level'], 'role' => $role_label]) ?>
                    <?php if($has_overrides): ?>
                        <span data-cn="<?= WCC_CN ?>" data-css="background: var(--info-bg); color: var(--info); padding: 2px 6px; border-radius: 4px; font-size: 0.75em; margin-left: 6px;"><?= __e('mgmt.users_list.custom') ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php $st = $i['status'] ?? 'active'; $stColor = $st === 'active' ? '#10b981' : ($st === 'inactive' ? '#ef4444' : '#f59e0b'); ?>
                    <span data-cn="<?= WCC_CN ?>" data-css="background:<?= htmlspecialchars((string)($stColor), ENT_QUOTES, 'UTF-8') ?>22; color:<?= htmlspecialchars((string)($stColor), ENT_QUOTES, 'UTF-8') ?>; padding:2px 8px; border-radius:10px; font-size:0.8em; font-weight:600; text-transform:uppercase;"><?= htmlspecialchars(__enum('mgmt.users', $st)) ?></span>
                </td>
                <td data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;"><?= htmlspecialchars((string)$i['created_at']) ?></td>
            </tr>
            <tr class="child-row" id="child-user-<?= htmlspecialchars((string)($i['user_id']), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="display:none;">
                <td colspan="6" data-cn="<?= WCC_CN ?>" data-css="padding: 0;">
                    <div class="child-content">
                        <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 10px;">
                            <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.user_id') ?>:</span> <span data-cn="<?= WCC_CN ?>" data-css="color:white;"><?= htmlspecialchars((string)$i['user_id']) ?></span>
                            &nbsp;&nbsp;
                            <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.badge_label') ?>:</span> <span data-cn="<?= WCC_CN ?>" data-css="color:#a78bfa; font-weight: bold;"><?= htmlspecialchars($i['badge_number'] ?? __('common.na')) ?></span>
                            &nbsp;&nbsp;
                            <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.role_label') ?>:</span> <span data-cn="<?= WCC_CN ?>" data-css="color:#a78bfa; font-weight: bold;"><?= htmlspecialchars((string)($role_label), ENT_QUOTES, 'UTF-8') ?></span>
                        </div>

                        <!-- User Data (view only) -->
                        <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:15px; padding:10px; background:var(--panel-bg); border-radius:8px; border:1px solid var(--panel-border);">
                            <div data-cn="<?= WCC_CN ?>" data-css="font-weight:600; margin-bottom:6px; color:var(--text-accent);"><?= __e('mgmt.users_list.user_data') ?></div>
                            <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:8px; font-size:0.85em;">
                                <div>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.email') ?>:</span><br>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars($i['email'] ?? __('common.na')) ?></span>
                                </div>
                                <div>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.full_name') ?>:</span><br>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars($i['full_name'] ?? __('common.na')) ?></span>
                                </div>
                                <div>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.phone') ?>:</span><br>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars($i['phone'] ?? __('common.na')) ?></span>
                                </div>
                                <div>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.department') ?>:</span><br>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars($i['department'] ?? __('common.na')) ?></span>
                                </div>
                                <div>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.status') ?>:</span><br>
                                    <?php $st = $i['status'] ?? 'active'; $stColor = $st === 'active' ? '#10b981' : ($st === 'inactive' ? '#ef4444' : '#f59e0b'); ?>
                                    <span data-cn="<?= WCC_CN ?>" data-css="background:<?= htmlspecialchars((string)($stColor), ENT_QUOTES, 'UTF-8') ?>22; color:<?= htmlspecialchars((string)($stColor), ENT_QUOTES, 'UTF-8') ?>; padding:2px 8px; border-radius:10px; font-size:0.8em; font-weight:600; text-transform:uppercase;"><?= htmlspecialchars(__enum('mgmt.users', $st)) ?></span>
                                </div>
                                <div>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.last_login') ?>:</span><br>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= !empty($i['last_login']) ? date('Y-m-d H:i', strtotime((string)$i['last_login'])) : '—' ?></span>
                                </div>
                            </div>
                            <div data-cn="<?= WCC_CN ?>" data-css="margin-top:6px;">
                                <span data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8;"><?= __e('mgmt.users_list.notes') ?>:</span><br>
                                <span data-cn="<?= WCC_CN ?>" data-css="color:#cbd5e1; font-size:0.85em;"><?= htmlspecialchars($i['notes'] ?? '—') ?></span>
                            </div>
                        </div>
                        
                        <!-- PTO Management Box (Read Only in this view) -->
                        <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:15px; padding:10px; background:var(--panel-bg); border-radius:8px; border:1px solid var(--panel-border);">
                            <div data-cn="<?= WCC_CN ?>" data-css="font-weight:600; margin-bottom:10px; color:var(--text-accent);"><?= __e('mgmt.user_detail_frag.pto_ledger') ?></div>
                            <?php
                                $currentYear = (int)date('Y');
                                $userPtoThisYear = $ptoBalances[$i['user_id']][$currentYear] ?? ['balance' => 0, 'replenish_rate' => 0];
                                $userPtoBooked = (float)($ptoBooked[$i['user_id']] ?? 0);
                                $userPtoBal = (float)$userPtoThisYear['balance'];
                                $userYearLogs = array_values(array_filter($ptoLogs[$i['user_id']] ?? [], static function ($log) use ($currentYear) {
                                    return (int)($log['pto_year'] ?? 0) === $currentYear;
                                }));
                            ?>
                            <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:15px;">
                                <div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; margin-bottom:5px;"><?= __e('mgmt.users_list.current_year', ['year' => $currentYear]) ?></div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center; margin-bottom:10px;">
                                        <div data-cn="<?= WCC_CN ?>" data-css="flex:1;">
                                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('mgmt.user_detail_frag.pto_balance_days') ?></div>
                                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:1.2em; font-weight:bold; color:<?= $userPtoBal < 0 ? 'var(--danger)' : 'var(--text-primary)' ?>;"><?= htmlspecialchars((string)$userPtoThisYear['balance']) ?></div>
                                        </div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="flex:1;">
                                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('mgmt.user_detail_frag.monthly_replenish_rate') ?></div>
                                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:1.2em; color:var(--text-primary); font-weight:bold;"><?= htmlspecialchars((string)$userPtoThisYear['replenish_rate']) ?></div>
                                            <?php if ((float)$userPtoThisYear['replenish_rate'] > 0 && $ptoHint !== ''): ?><div class="pto-rate-hint" data-cn="<?= WCC_CN ?>" data-css="font-size:0.72rem; color:var(--text-muted); margin-top:2px;"><?= htmlspecialchars($ptoHint, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                                        </div>
                                    </div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __n('mgmt.user_detail_frag.booked_this_year', $userPtoBooked, ['count' => '<strong data-cn="' . WCC_CN . '" data-css="color:var(--text-primary);">' . htmlspecialchars(rtrim(rtrim(number_format($userPtoBooked, 2, '.', ''), '0'), '.')) . '</strong>'])?></div>
                                </div>
                                <div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; margin-bottom:5px;"><?= __e('mgmt.user_detail_frag.pto_log', ['year' => $currentYear]) ?></div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="max-height: 120px; overflow-y:auto; border: 1px solid var(--panel-border); border-radius:4px; padding:5px; background: rgba(0,0,0,0.2); font-size: 0.8em; color:var(--text-secondary);">
                                        <?php if (!empty($userYearLogs)): ?>
                                            <?php foreach ($userYearLogs as $log): ?>
                                                <div data-cn="<?= WCC_CN ?>" data-css="border-bottom: 1px solid rgba(255,255,255,0.05); padding-bottom:3px; margin-bottom:3px;">
                                                    <strong><?= date('Y-m-d', strtotime((string)$log['created_at'])) ?></strong> - 
                                                    <span data-cn="<?= WCC_CN ?>" data-css="color: <?= $log['amount'] < 0 ? '#ef4444' : '#10b981' ?>; font-weight:bold;">
                                                        <?= $log['amount'] > 0 ? '+' : '' ?><?= htmlspecialchars((string)($log['amount']), ENT_QUOTES, 'UTF-8') ?>
                                                    </span> 
                                                    (<?= htmlspecialchars(__enum('pto.action', $log['action_type'])) ?>) - <?= htmlspecialchars(wcc_pto_log_text($log), ENT_QUOTES, 'UTF-8') ?>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <div data-cn="<?= WCC_CN ?>" data-css="font-style:italic;"><?= __e('mgmt.user_detail_frag.no_pto_history') ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</main>
<script nonce="<?= WCC_CN ?>">
    function toggleDetails(id) {
        const row = document.getElementById('child-' + id);
        if (row.style.display === 'table-row') {
            row.style.display = 'none';
        } else {
            row.style.display = 'table-row';
        }
    }
</script>


<?= wcc_pager_script($pg, $totalItems) ?>
</body>
</html>

