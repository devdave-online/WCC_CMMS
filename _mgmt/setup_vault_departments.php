<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('approve_purchase_orders');   /* OP-99 B (David 2026-11-04): budgets go with cost sign-off */
require_once __DIR__ . '/../inc/demo_mode.php';
wcc_demo_guard_destructive_get();   // public demo: block ?delete_*=… handlers before they run

// Enterprise centralized DB connection (Phase 1 fix)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/currency.php';   /* amounts are in the plant's currency */
$pdo = get_wcc_db_connection();
$plant_currency = wcc_plant_currency($pdo);

try {
    // Handle Delete Department
    if (isset($_GET['delete_id'])) {
        wcc_csrf_require();
        $stmt = $pdo->prepare("DELETE FROM departments WHERE dept_id = ?");
        $stmt->execute([$_GET['delete_id']]);
        header("Location: setup_vault_departments.php");
        exit;
    }

    // Handle form submissions
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        /* One check covering every POST branch on this page, rather than one per branch -
           the pattern my_profile.php already uses, and the one a future branch cannot
           forget. Departments hold the budget that purchase-order receipts consume, so an
           allocate / revoke / relocate forged through an administrator's browser moves
           real money. There was no token check here at all until 2026-09-11, and neither
           form carried a token either; both halves are fixed. */
        wcc_csrf_require();
        $action = $_POST['action'] ?? '';
        
        if ($action === 'add_dept') {
            $name = $_POST['dept_name'] ?? '';
            $initial = (float)($_POST['initial_budget'] ?? 0);
            
            $stmt = $pdo->prepare("INSERT INTO departments (dept_name, budget_allocated, budget_consumed) VALUES (?, ?, 0)");
            $stmt->execute([$name, $initial]);
            $dept_id = $pdo->lastInsertId();
            
            if ($initial > 0) {
                $log = $pdo->prepare("INSERT INTO department_budget_logs (dept_id, action_type, amount, notes, changed_by) VALUES (?, 'Allocate', ?, 'Initial Allocation', ?)");
                $log->execute([$dept_id, $initial, $_SESSION['user_id']]);
            }
        } 
        elseif ($action === 'modify_budget') {
            $dept_id = (int)($_POST['dept_id'] ?? 0);
            $mod_action = $_POST['mod_action'] ?? ''; // Allocate, Revoke, Relocate
            $amount = (float)($_POST['amount'] ?? 0);
            $notes = $_POST['notes'] ?? '';

            // Never allow a negative amount, and never let a Revoke/Relocate drive
            // a department's allocation below zero (which would corrupt budgets and,
            // for Relocate, mint phantom money into the target).
            $current_allocated = (float)$pdo->query("SELECT budget_allocated FROM departments WHERE dept_id = " . (int)$dept_id)->fetchColumn();
            if ($amount <= 0) {
                header("Location: /_mgmt/setup_vault_departments.php?err=amount");
                exit;
            }
            if (($mod_action === 'Revoke' || $mod_action === 'Relocate') && $amount > $current_allocated) {
                header("Location: /_mgmt/setup_vault_departments.php?err=insufficient");
                exit;
            }

            if ($mod_action === 'Allocate') {
                $pdo->prepare("UPDATE departments SET budget_allocated = budget_allocated + ? WHERE dept_id = ?")->execute([$amount, $dept_id]);
                $pdo->prepare("INSERT INTO department_budget_logs (dept_id, action_type, amount, notes, changed_by) VALUES (?, 'Allocate', ?, ?, ?)")->execute([$dept_id, $amount, $notes, $_SESSION['user_id']]);
            }
            elseif ($mod_action === 'Revoke') {
                $pdo->prepare("UPDATE departments SET budget_allocated = budget_allocated - ? WHERE dept_id = ?")->execute([$amount, $dept_id]);
                $pdo->prepare("INSERT INTO department_budget_logs (dept_id, action_type, amount, notes, changed_by) VALUES (?, 'Revoke', ?, ?, ?)")->execute([$dept_id, $amount, $notes, $_SESSION['user_id']]);
            }
            elseif ($mod_action === 'Relocate') {
                $target_dept_id = (int)($_POST['target_dept_id'] ?? 0);
                if ($target_dept_id && $target_dept_id !== $dept_id) {
                    // Deduct from source
                    $pdo->prepare("UPDATE departments SET budget_allocated = budget_allocated - ? WHERE dept_id = ?")->execute([$amount, $dept_id]);
                    $pdo->prepare("INSERT INTO department_budget_logs (dept_id, action_type, amount, notes, changed_by) VALUES (?, 'Relocate (Out)', ?, ?, ?)")->execute([$dept_id, $amount, "Transferred to Dept ID: $target_dept_id. $notes", $_SESSION['user_id']]);
                    
                    // Add to target
                    $pdo->prepare("UPDATE departments SET budget_allocated = budget_allocated + ? WHERE dept_id = ?")->execute([$amount, $target_dept_id]);
                    $pdo->prepare("INSERT INTO department_budget_logs (dept_id, action_type, amount, notes, changed_by) VALUES (?, 'Relocate (In)', ?, ?, ?)")->execute([$target_dept_id, $amount, "Received from Dept ID: $dept_id. $notes", $_SESSION['user_id']]);
                }
            }
        }
        
        header("Location: /_mgmt/setup_vault_departments.php");
        exit;
    }

    $stmt = $pdo->query("SELECT * FROM departments ORDER BY dept_name ASC");
    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch all logs for the history modal (to inject via JS)
    $logs_stmt = $pdo->query("
        SELECT l.log_id, l.dept_id, l.action_type, l.amount, l.notes, l.created_at, d.dept_name, u.username 
        FROM department_budget_logs l 
        LEFT JOIN departments d ON l.dept_id = d.dept_id 
        LEFT JOIN users u ON l.changed_by = u.user_id 
    ");
    $all_logs = $logs_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch POs linked to departments to act as expenditures
    $po_stmt = $pdo->query("
        SELECT p.po_id as log_id, p.dept_id, 'PO Expenditure' as action_type, COALESCE(p.total_plant, p.total_amount) as amount, /* OP-47: budgets are plant-currency amounts, an order stored before 0067 without one shows its old total */
               CONCAT('PO #', p.po_number, ' - ', v.vendor_name, ' (Status: ', p.status, ')') as notes, 
               p.created_at, u.username, d.dept_name
        FROM purchase_orders p
        LEFT JOIN departments d ON p.dept_id = d.dept_id
        LEFT JOIN users u ON p.created_by = u.user_id
        LEFT JOIN vendors_suppliers v ON p.vendor_id = v.vendor_id
        WHERE p.dept_id IS NOT NULL AND p.status != 'Cancelled'
    ");
    $all_pos = $po_stmt->fetchAll(PDO::FETCH_ASSOC);

    $all_transactions = array_merge($all_logs, $all_pos);
    usort($all_transactions, function($a, $b) {
        return strtotime((string)$b['created_at']) <=> strtotime((string)$a['created_at']);
    });

    $logs_by_dept = [];
    foreach($all_transactions as $log) {
        $logs_by_dept[$log['dept_id']][] = $log;
    }

} catch (PDOException $e) { wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */ }
?>
<?php
$page_title = __('admin.tile.departments');
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .vault-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .dept-card {
            background: rgba(255,255,255,0.05);
            border: 1px solid var(--panel-border);
            padding: 20px; border-radius: 12px;
            display: flex; flex-direction: column; gap: 10px;
        }
        .dept-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 10px; }
        .dept-title { color: var(--text-accent); font-size: 1.2em; font-weight: bold; margin: 0; }
        .stat-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; margin-top: 10px; }
        .stat-box { background: rgba(0,0,0,0.2); padding: 10px; border-radius: 8px; text-align: center; }
        .stat-label { font-size: 0.8em; color: var(--text-secondary); text-transform: uppercase; }
        .stat-val { font-size: 1.1em; color: var(--text-primary); font-family: monospace; margin-top: 5px; font-weight: bold; }
        .actions-flex { display: flex; gap: 10px; margin-top: 15px; }
    </style>
    <script nonce="<?= WCC_CN ?>">
        const logsData = <?= json_encode($logs_by_dept, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        function toggleLedger(deptId, deptName) {
            const container = document.getElementById('ledgerContainer');
            const tbody = document.getElementById('ledgerTableBody');
            const title = document.getElementById('ledgerTitle');
            
            // If already open for this dept, close it
            if (container.style.display === 'block' && container.dataset.deptId == deptId) {
                container.style.display = 'none';
                return;
            }
            
            container.style.display = 'block';
            container.dataset.deptId = deptId;
            title.innerText = t('mgmt.setup_vault_departments.budget_ledger_for', { name: deptName });
            
            tbody.innerHTML = '';
            
            const logs = logsData[deptId] || [];
            if(logs.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" data-cn="<?= WCC_CN ?>" data-css="text-align:center;">' + escapeHtml(<?= __js('mgmt.setup_vault_departments.no_transactions_found') ?>) + '</td></tr>';
                container.scrollIntoView({ behavior: 'smooth', block: 'start' });
                return;
            }
            
            logs.forEach(log => {
                let color = log.action_type.includes('Allocate') || log.action_type.includes('In') ? '#22c55e' : (log.action_type.includes('Revoke') || log.action_type.includes('Out') || log.action_type.includes('PO Expenditure') ? '#ef4444' : '#eab308');
                let sign = (log.action_type.includes('Allocate') || log.action_type === 'Relocate (In)') ? '+' : '-';

                let row = `<tr>
                    <td>${escapeHtml(log.created_at)}</td>
                    <td><span data-cn="<?= WCC_CN ?>" data-css="color:${color}; font-weight:bold;">${escapeHtml(log.action_type)}</span></td>
                    <td data-cn="<?= WCC_CN ?>" data-css="font-family:monospace; color:${color};">${sign}${budgetMoney(log.amount)}</td>
                    <td>${escapeHtml(log.username || <?= __js('mgmt.setup_vault_departments.system_user') ?>)}</td>
                    <td data-cn="<?= WCC_CN ?>" data-css="font-size:0.9em; color:var(--text-secondary);">${escapeHtml(log.notes || '')}</td>
                </tr>`;
                tbody.innerHTML += row;
            });

            container.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        
        /* an amount with the plant's currency, as wcc_fx_money() writes it */
        const budgetCurrency = <?= json_encode($plant_currency, JSON_HEX_TAG) ?>;
        const budgetMoney = (v) => escapeHtml((parseFloat(v) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + budgetCurrency);

        function openTransactionModal(deptId, deptName) {
            document.getElementById('mod_dept_id').value = deptId;
            document.getElementById('modTitle').innerText = t('mgmt.setup_vault_departments.budget_transaction_for', { name: deptName });
            document.getElementById('modModal').style.display = 'block';
        }
        
        function openHistoryModal(deptId, deptName) {
            document.getElementById('histTitle').innerText = t('mgmt.setup_vault_departments.transaction_history_for', { name: deptName });
            let tbody = document.getElementById('histTableBody');
            tbody.innerHTML = '';
            
            if (logsData[deptId] && logsData[deptId].length > 0) {
                logsData[deptId].forEach(log => {
                    let color = log.action_type.includes('Allocate') || log.action_type.includes('In') ? '#22c55e' : (log.action_type.includes('Revoke') || log.action_type.includes('Out') ? '#ef4444' : '#eab308');
                    let row = `<tr>
                        <td>${escapeHtml(log.created_at)}</td>
                        <td><span data-cn="<?= WCC_CN ?>" data-css="color:${color}; font-weight:bold;">${escapeHtml(log.action_type)}</span></td>
                        <td data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;">${budgetMoney(log.amount)}</td>
                        <td>${escapeHtml(log.username || <?= __js('mgmt.setup_vault_departments.system_user') ?>)}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="font-size:0.9em; color:var(--text-secondary);">${escapeHtml(log.notes || '')}</td>
                    </tr>`;
                    tbody.innerHTML += row;
                });
            } else {
                tbody.innerHTML = '<tr><td colspan="5" data-cn="<?= WCC_CN ?>" data-css="text-align:center;">' + escapeHtml(<?= __js('mgmt.setup_vault_departments.no_history_for_vault') ?>) + '</td></tr>';
            }
            
            document.getElementById('histModal').style.display = 'block';
        }
        
        function toggleTargetDept() {
            let action = document.getElementById('mod_action').value;
            document.getElementById('target_dept_container').style.display = (action === 'Relocate') ? 'block' : 'none';
        }
    </script>
<?php include __DIR__ . '/../nav.php'; ?>
    <?php require_once __DIR__ . '/../rbac.php'; ?>
    <main class="dashboard-container">
        <div class="page-header">
            <h2>🏬 <?= __e('admin.tile.departments') ?></h2>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:15px;">
                <?php if (wcc_admin_panel_opens()): ?>
                <a href="/_mgmt/admin_panel.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">← <?= __e('settings.return_admin') ?></a>
                <?php endif; ?>
                <button class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="document.getElementById('addModal').style.display='block'">+ <?= __e('mgmt.setup_vault_departments.add_budget_vault') ?></button>
            </div>
        </div>

        <div class="vault-grid">
            <?php foreach($departments as $d): 
                $alloc = (float)$d['budget_allocated'];
                $cons = (float)$d['budget_consumed'];
                $rem = $alloc - $cons;
                $rem_color = $rem < 0 ? '#ef4444' : ($rem < ($alloc * 0.1) ? '#ca8a04' : '#22c55e');
            ?>
            <div class="dept-card">
                <div class="dept-header">
                    <h3 class="dept-title" data-cn="<?= WCC_CN ?>" data-css="cursor:pointer;" title="<?= __e('mgmt.setup_vault_departments.click_to_view_ledger') ?>" data-on-click="toggleLedger(<?= $d['dept_id'] ?>, <?= wcc_jsa($d['dept_name']) ?>)">
                        <?= htmlspecialchars((string)$d['dept_name']) ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.7em; color:var(--text-secondary); font-weight:normal;"><?= __e('mgmt.setup_vault_departments.view_ledger') ?></span>
                    </h3>
                    <a href="#" data-cn="<?= WCC_CN ?>" data-on-click="openWccConfirm(<?= __jsa('mgmt.setup_vault_departments.confirm_delete_vault') ?>, '?delete_id=<?= htmlspecialchars((string)($d['dept_id']), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= wcc_csrf_token() ?>'); return false;" data-css="color:#ef4444; font-size:0.9em; text-decoration:none;">✖ <?= __e('common.delete') ?></a>
                </div>
                <div class="stat-grid">
                    <div class="stat-box">
                        <div class="stat-label"><?= __e('mgmt.setup_vault_departments.allocated_budget') ?></div>
                        <div class="stat-val"><?= htmlspecialchars(wcc_fx_money((float)$alloc, $plant_currency)) ?></div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-label"><?= __e('mgmt.setup_vault_departments.consumed_budget') ?></div>
                        <div class="stat-val" data-cn="<?= WCC_CN ?>" data-css="color:#ef4444;"><?= htmlspecialchars(wcc_fx_money((float)$cons, $plant_currency)) ?></div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-label"><?= __e('mgmt.setup_vault_departments.remaining') ?></div>
                        <div class="stat-val" data-cn="<?= WCC_CN ?>" data-css="color:<?= htmlspecialchars((string)($rem_color), ENT_QUOTES, 'UTF-8') ?>;"><?= htmlspecialchars(wcc_fx_money((float)$rem, $plant_currency)) ?></div>
                    </div>
                </div>
                <div class="actions-flex">
                    <button class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-css="flex:1;" data-on-click="openTransactionModal(<?= $d['dept_id'] ?>, <?= wcc_jsa($d['dept_name']) ?>)"><?= __e('mgmt.setup_vault_departments.modify_budget') ?></button>
                    <button class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-css="flex:1;" data-on-click="openHistoryModal(<?= $d['dept_id'] ?>, <?= wcc_jsa($d['dept_name']) ?>)"><?= __e('dept.history') ?></button>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Inline Ledger Container -->
        <div id="ledgerContainer" class="dept-card" data-cn="<?= WCC_CN ?>" data-css="display:none; margin-top:30px; border: 1px solid var(--panel-border);">
            <div class="dept-header" data-cn="<?= WCC_CN ?>" data-css="border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 15px; display:flex; justify-content:space-between; align-items:center;">
                <h3 class="dept-title" id="ledgerTitle" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= __e('mgmt.setup_vault_departments.budget_ledger') ?></h3>
                <span data-cn="<?= WCC_CN ?>" data-css="cursor:pointer; color:var(--text-secondary); font-size:1.5em; line-height:1;" data-on-click="document.getElementById('ledgerContainer').style.display='none'">&times;</span>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="max-height: 500px; overflow-y:auto; margin-top:20px;">
                <table class="data-table" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    <thead>
                        <tr>
                            <th data-cn="<?= WCC_CN ?>" data-css="text-align:left; padding:8px;"><?= __e('mgmt.setup_vault_departments.date_time') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="text-align:left; padding:8px;"><?= __e('mgmt.setup_vault_departments.transaction_type_col') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="text-align:left; padding:8px;"><?= __e('mgmt.setup_vault_departments.amount_2') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="text-align:left; padding:8px;"><?= __e('mgmt.setup_vault_departments.user') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="text-align:left; padding:8px;"><?= __e('mgmt.setup_vault_departments.notes') ?></th>
                        </tr>
                    </thead>
                    <tbody id="ledgerTableBody">
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <!-- Add Dept Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="max-width:500px;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('addModal').style.display='none'">&times;</span>
            <h2><?= __e('dept.create_vault') ?></h2>
            <form method="POST">
                <input type="hidden" name="action" value="add_dept">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <label><?= __e('mgmt.setup_vault_departments.vault_name') ?></label>
                <input type="text" name="dept_name" required>
                <label><?= __e('mgmt.setup_vault_departments.initial_budget_allocation', ['currency' => $plant_currency]) ?></label>
                <input type="number" step="0.01" name="initial_budget" value="0.00">
                <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:20px;">💾 <?= __e('mgmt.setup_vault_departments.save_budget_vault') ?></button>
            </form>
        </div>
    </div>

    <!-- Modify Budget Modal -->
    <div id="modModal" class="modal">
        <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="max-width:500px;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('modModal').style.display='none'">&times;</span>
            <h2 id="modTitle"><?= __e('dept.transaction') ?></h2>
            <form method="POST">
                <input type="hidden" name="action" value="modify_budget">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="dept_id" id="mod_dept_id">
                
                <label><?= __e('mgmt.setup_vault_departments.transaction_type') ?></label>
                <select name="mod_action" id="mod_action" required data-cn="<?= WCC_CN ?>" data-on-change="toggleTargetDept()">
                    <option value="Allocate"><?= __e('mgmt.setup_vault_departments.allocate_add_funds') ?></option>
                    <option value="Revoke"><?= __e('mgmt.setup_vault_departments.revoke_remove_funds') ?></option>
                    <option value="Relocate"><?= __e('mgmt.setup_vault_departments.relocate_transfer_to_another_dept') ?></option>
                </select>

                <div id="target_dept_container" data-cn="<?= WCC_CN ?>" data-css="display:none;">
                    <label><?= __e('mgmt.setup_vault_departments.transfer_to') ?></label>
                    <select name="target_dept_id">
                        <option value=""><?= __e('mgmt.setup_vault_departments.select_target_department') ?></option>
                        <?php foreach($departments as $d): ?>
                            <option value="<?= htmlspecialchars((string)($d['dept_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$d['dept_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <label><?= __e('mgmt.setup_vault_departments.amount', ['currency' => $plant_currency]) ?></label>
                <input type="number" step="0.01" name="amount" required min="0.01">

                <label><?= __e('mgmt.setup_vault_departments.transaction_notes') ?></label>
                <textarea name="notes" rows="3" placeholder="<?= __e('mgmt.setup_vault_departments.reason_for_modification') ?>"></textarea>

                <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:20px;"><?= __e('mgmt.setup_vault_departments.execute_transaction') ?></button>
            </form>
        </div>
    </div>

    <!-- History Modal -->
    <div id="histModal" class="modal">
        <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="max-width:800px;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('histModal').style.display='none'">&times;</span>
            <h2 id="histTitle"><?= __e('dept.history') ?></h2>
            <div data-cn="<?= WCC_CN ?>" data-css="max-height: 400px; overflow-y:auto; margin-top:20px;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th><?= __e('mgmt.setup_vault_departments.date_time') ?></th>
                            <th><?= __e('mgmt.setup_vault_departments.action') ?></th>
                            <th><?= __e('mgmt.setup_vault_departments.amount_2') ?></th>
                            <th><?= __e('mgmt.setup_vault_departments.user') ?></th>
                            <th><?= __e('mgmt.setup_vault_departments.notes') ?></th>
                        </tr>
                    </thead>
                    <tbody id="histTableBody">
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>


