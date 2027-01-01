<?php
/**
 * People & Competence - agent access: the accounts of headless system agents and their API keys.
 *
 * Moved here from the CMMS Admin Panel on 2026-10-20 (OP-86 phase C, David: "Move to People & Competence");
 * /_mgmt/agent_access.php redirects here. The page keeps its gate (manage_settings) and the key actions keep
 * manage_api_keys. What changed with the move (DR-07, fixed as found): creating an agent account needs manage_users
 * and deleting one needs delete_users with the People page's checks, as for any other account - both used to need
 * manage_settings only, and the delete skipped every check; revoking a key is audited (inc/crypto.php).
 */
require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/version.php';   /* wcc_asset() */

include __DIR__ . '/../auth.php';
require_perm('manage_settings');
require_once __DIR__ . '/../inc/crypto.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/batch_rules.php';

$page_title = __('pcm.page.agent_access');
$body_class = 'bg-app text-app antialiased';
$wcc_nav_module = 'pcm';
$extra_css = [wcc_asset('/css/pcm.css')];

// Enterprise centralized DB connection
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

// 1. Ensure "System Agent" role exists (Level 99)
$agent_role_level = 99; // Using a high level to separate it
$stmt = $pdo->prepare("SELECT role_level FROM role_definitions WHERE role_level = ?");
$stmt->execute([$agent_role_level]);
if (!$stmt->fetch()) {
    // We create the System Agent role. Permissions are set later in Roles & permissions.
    $pdo->prepare("INSERT INTO role_definitions (role_level, name, permissions_json) VALUES (?, ?, ?)")
        ->execute([$agent_role_level, 'System Agent', '{}']);
}

// 2. Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !wcc_csrf_valid($_POST['csrf_token'])) {
        http_response_code(403);
        die(__e('mgmt.agent_access.invalid_csrf_token'));
    }
    
    $action = $_POST['action'] ?? '';
    
    // Create new System Agent user
    if ($action === 'create_agent') {
        if (!can('manage_users')) {
            http_response_code(403);
            die(__e('common.access_denied'));
        }
        $agent_name = trim($_POST['agent_name'] ?? 'New Agent');
        if ($agent_name === '') $agent_name = 'Headless Agent';
        
        // Ensure uniqueness for username
        /* lower-cased BEFORE stripping: the other order dropped every capital ("Scraper Bot" became "craperot") */
        $base_username = preg_replace('/[^a-z0-9]/', '', strtolower($agent_name));
        if (empty($base_username)) $base_username = 'agent';
        $username = $base_username . '_' . bin2hex(random_bytes(3));
        
        // Random secure password (they will never log in via UI anyway, but required by schema)
        $password = bin2hex(random_bytes(16));
        $hash = password_hash($password, PASSWORD_DEFAULT);
        
        $pdo->prepare("INSERT INTO users (username, full_name, password_hash, role_level, status) VALUES (?, ?, ?, ?, 'active')")
            ->execute([$username, $agent_name, $hash, $agent_role_level]);
            
        header("Location: agent_access.php?msg=created");
        exit;
    }
    
    // Generate API Key
    if ($action === 'generate_api_key') {
        if (!can('manage_api_keys')) {
            http_response_code(403);
            die(__e('mgmt.agent_access.denied_manage_keys'));
        }
        $edit_uid = (int)($_POST['agent_user_id'] ?? 0);
        /* agents only, as before (the UPDATE was restricted to the agent role); the key itself comes from
           the one issuing function the People page and REST v1 use (inc/crypto.php) */
        $isAgent = $pdo->prepare('SELECT 1 FROM users WHERE user_id = ? AND role_level = ?');
        $isAgent->execute([$edit_uid, $agent_role_level]);
        if ($edit_uid > 0 && $isAgent->fetchColumn()) {
            $api_key = wcc_issue_api_key($pdo, $edit_uid);
            if ($api_key !== null) {
                $_SESSION['wcc_api_key_flash'] = [
                    'user_id' => $edit_uid,
                    'api_key' => $api_key
                ];
            }
        }
        header("Location: agent_access.php?api_key_generated=1");
        exit;
    }
    
    // View API Key (requires password)
    if ($action === 'view_api_key') {
        if (!can('manage_api_keys')) {
            http_response_code(403);
            die(__e('mgmt.agent_access.denied_view_keys'));
        }
        $edit_uid = (int)($_POST['agent_user_id'] ?? 0);
        $admin_password = $_POST['admin_password'] ?? '';
        
        if ($edit_uid > 0 && !empty($admin_password)) {
            // Verify current active user's password
            /* throttled (inc/signin.php) - this check had no limit until 2026-10-12 */
            require_once dirname(__DIR__) . '/inc/signin.php';
            if (wcc_signin_reauth($pdo, (int)$_SESSION['user_id'], (string)$admin_password)) {
                // Password is correct, fetch the agent's key
                $stmt = $pdo->prepare("SELECT api_key FROM users WHERE user_id = ? AND role_level = ?");
                $stmt->execute([$edit_uid, $agent_role_level]);
                $enc_key = $stmt->fetchColumn();
                
                if ($enc_key) {
                    $decrypted = wcc_decrypt_api_key($enc_key);
                    if ($decrypted) {
                        $_SESSION['wcc_api_key_flash'] = [
                            'user_id' => $edit_uid,
                            'api_key' => $decrypted
                        ];
                        header("Location: agent_access.php?api_key_generated=1");
                        exit;
                    }
                }
            }
        }
        
        // Invalid password or other failure
        header("Location: agent_access.php?msg=invalid_password");
        exit;
    }
    
    // Revoke API Key
    if ($action === 'revoke_api_key') {
        if (!can('manage_api_keys')) {
            http_response_code(403);
            die(__e('mgmt.agent_access.denied_manage_keys'));
        }
        $edit_uid = (int)($_POST['agent_user_id'] ?? 0);
        wcc_revoke_api_key($pdo, $edit_uid, $agent_role_level);   /* agents only; audited */
        header("Location: agent_access.php?api_key_revoked=1");
        exit;
    }
    
    // Delete Agent
    if ($action === 'delete_agent') {
        if (!can(WCC_USER_DELETE_PERM)) {
            http_response_code(403);
            die(__e('common.access_denied'));
        }
        $del_uid = (int)($_POST['agent_user_id'] ?? 0);
        $isAgent = $pdo->prepare('SELECT 1 FROM users WHERE user_id = ? AND role_level = ?');
        $isAgent->execute([$del_uid, $agent_role_level]);
        $why = $isAgent->fetchColumn() ? wcc_user_delete_refusal($pdo, (int)$_SESSION['user_id'], $del_uid) : __('mgmt.users.err_user_not_found');
        if ($why !== null) {
            $_SESSION['agent_access_refused'] = $why;
            header("Location: agent_access.php?msg=refused");
            exit;
        }
        try {
            wcc_user_delete($pdo, $del_uid, ' (agent)');
        } catch (PDOException $e) {
            $_SESSION['agent_access_refused'] = __('mgmt.users.err_in_use_history', ['n' => 1]);
            header("Location: agent_access.php?msg=refused");
            exit;
        }
        header("Location: agent_access.php?msg=deleted");
        exit;
    }
}

// 3. Fetch all System Agents
$stmt = $pdo->prepare("SELECT * FROM users WHERE role_level = ? ORDER BY created_at DESC");
$stmt->execute([$agent_role_level]);
$agents = $stmt->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../inc/head.php';
require_once __DIR__ . '/../nav.php';
?>

<main class="dashboard-container">
    <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <h1 data-cn="<?= WCC_CN ?>" data-css="margin:0; font-size:1.8em; color:var(--text-primary);"><?= __e('pcm.page.agent_access') ?></h1>
            <p data-cn="<?= WCC_CN ?>" data-css="margin:4px 0 0 0; color:var(--text-secondary); font-size:0.9em;"><?= __e('pcm.page.agent_access_desc') ?></p>
        </div>
        <?php if (can('manage_users')): ?>
        <button type="button" class="pill-btn pill-primary" data-cn="<?= WCC_CN ?>" data-on-click="openWccModal('createAgentModal')">
            <?= __('mgmt.agent_access.create_system_agent') ?>
        </button>
        <?php endif; ?>
    </div>

    <!-- Flash Messages -->
    <?php if (isset($_GET['api_key_generated']) && isset($_SESSION['wcc_api_key_flash'])): ?>
        <?php 
            $api_flash = $_SESSION['wcc_api_key_flash'];
            unset($_SESSION['wcc_api_key_flash']);
        ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background:var(--panel-bg); border:1px solid #10b981; color:#10b981; padding:15px; margin-bottom:20px; border-radius:8px; box-shadow:0 4px 15px rgba(16, 185, 129, 0.1);">
            <div data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; margin-bottom:8px; display:flex; align-items:center; gap:8px;">
                <span data-cn="<?= WCC_CN ?>" data-css="font-size:1.2em;">⚠️</span> <?= __e('mgmt.agent_access.key_generated_for', ['id' => (int)$api_flash['user_id']]) ?>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px; color:var(--text-primary);">
                <?= __e('mgmt.agent_access.copy_key_now') ?>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px;">
                <code id="tempPwBox" data-cn="<?= WCC_CN ?>" data-css="background:#0f172a; border:1px dashed #10b981; padding:8px 15px; border-radius:6px; font-size:1.1em; letter-spacing:1px; user-select:all;"><?= htmlspecialchars((string)$api_flash['api_key'], ENT_QUOTES, 'UTF-8') ?></code>
                <button type="button" class="pill-btn pill-secondary" data-cn="<?= WCC_CN ?>" data-on-click="wccCopyFrom(this, 'tempPwBox')"><?= __e('common.copy') ?></button>
            </div>
        </div>
    <?php elseif (isset($_GET['api_key_revoked'])): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background:var(--panel-bg); border:1px solid #ef4444; color:#ef4444; padding:15px; margin-bottom:20px; border-radius:8px; font-weight:bold; box-shadow:0 4px 15px rgba(239, 68, 68, 0.2);">
            ✅ <?= __e('mgmt.agent_access.the_api_key_has_been') ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'created'): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(16, 185, 129, 0.2); color: #10b981; padding: 10px; border-radius: 8px; margin-bottom: 20px;">
            ✅ <?= __e('mgmt.agent_access.system_agent_created_successfully_you') ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(239, 68, 68, 0.2); color: #ef4444; padding: 10px; border-radius: 8px; margin-bottom: 20px;">
            🗑️ <?= __e('mgmt.agent_access.system_agent_deleted') ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'refused' && isset($_SESSION['agent_access_refused'])): ?>
        <div class="pcm-notice is-err" role="status">❌ <?= htmlspecialchars((string)$_SESSION['agent_access_refused'], ENT_QUOTES, 'UTF-8') ?></div>
        <?php unset($_SESSION['agent_access_refused']); ?>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'invalid_password'): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background:var(--panel-bg); border:1px solid #ef4444; color:#ef4444; padding:15px; margin-bottom:20px; border-radius:8px; font-weight:bold; box-shadow:0 4px 15px rgba(239, 68, 68, 0.2);">
            ❌ <?= __e('mgmt.agent_access.incorrect_password_access_denied') ?>
        </div>
    <?php endif; ?>

    <div data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border-radius: 12px; border: 1px solid var(--panel-border); overflow: hidden; box-shadow: 0 4px 6px rgba(0,0,0,0.05);">
        <div data-cn="<?= WCC_CN ?>" data-css="padding: 16px 20px; border-bottom: 1px solid var(--panel-border); background: var(--surface-1); display: flex; align-items: center; justify-content: space-between;">
            <h2 data-cn="<?= WCC_CN ?>" data-css="margin: 0; font-size: 1.1em; font-weight: 600; color: var(--text-primary);"><?= __e('mgmt.agent_access.configured_agents') ?></h2>
            <a href="/_pcm/roles.php?tab=roles" class="pill-btn pill-secondary pill-sm"><?= __e('mgmt.agent_access.configure_agent_permissions') ?></a>
        </div>
        
        <div data-cn="<?= WCC_CN ?>" data-css="padding: 20px;">
            <?php if (empty($agents)): ?>
                <div data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 40px 20px; color: var(--text-muted);">
                    <div data-cn="<?= WCC_CN ?>" data-css="font-size: 3em; margin-bottom: 10px;">🤖</div>
                    <p data-cn="<?= WCC_CN ?>" data-css="margin: 0;"><?= __e('mgmt.agent_access.no_agents_yet') ?></p>
                    <p data-cn="<?= WCC_CN ?>" data-css="margin: 5px 0 0 0; font-size: 0.9em;"><?= __e('mgmt.agent_access.create_agent_hint') ?></p>
                </div>
            <?php else: ?>
                <div data-cn="<?= WCC_CN ?>" data-css="display: grid; gap: 16px; grid-template-columns: repeat(auto-fill, minmax(380px, 1fr));">
                    <?php foreach ($agents as $agent): ?>
                        <div data-cn="<?= WCC_CN ?>" data-css="border: 1px solid var(--panel-border); border-radius: 8px; background: rgba(255,255,255,0.02); padding: 16px;">
                            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 12px;">
                                <div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="font-weight: 600; font-size: 1.1em; color: var(--text-primary);">
                                        <?= htmlspecialchars((string)$agent['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em; color: var(--text-secondary); margin-top: 2px;">
                                        <?= __e('mgmt.agent_access.agent_id', ['id' => (string)$agent['user_id']]) ?> &nbsp;|&nbsp; <?= htmlspecialchars((string)$agent['username'], ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                </div>
                                <?php if (can(WCC_USER_DELETE_PERM)): ?>
                                <form method="POST" data-cn="<?= WCC_CN ?>" data-css="margin:0;" data-on-submit="return confirm(<?= __jsa('mgmt.agent_access.confirm_delete_agent') ?>);">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="delete_agent">
                                    <input type="hidden" name="agent_user_id" value="<?= htmlspecialchars((string)($agent['user_id']), ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="submit" class="pill-btn pill-danger pill-sm" title="<?= __e('mgmt.agent_access.delete_agent') ?>">🗑</button>
                                </form>
                                <?php endif; ?>
                            </div>
                            
                            <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--panel-border);">
                                <?php if (!empty($agent['api_key'])): ?>
                                    <?php /* the key is shown only after a password check (view_api_key); it used to be decrypted
                                             here on every page view and then not used */ ?>
                                    <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 12px;">
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; color: var(--text-secondary); margin-bottom: 4px;"><?= __e('mgmt.agent_access.active_api_key') ?></div>
                                        <input type="password" value="*********" readonly data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 6px 10px; border: 1px solid var(--input-border); border-radius: 4px; background: rgba(0,0,0,0.2); color: var(--text-primary); font-family: monospace; font-size: 0.9em; opacity:0.7;">
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.75em; color:var(--text-muted); margin-top:4px;"><?= __e('mgmt.agent_access.key_protected') ?></div>
                                    </div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 8px; flex-wrap:wrap;">
                                        <?php if (can('manage_api_keys')): ?>
                                            <button type="button" class="pill-btn pill-primary pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openViewKeyModal(<?= $agent['user_id'] ?>)">👁 <?= __e('mgmt.agent_access.view_key') ?></button>
                                            <form method="POST" data-cn="<?= WCC_CN ?>" data-css="margin:0;" data-on-submit="return confirm(<?= __jsa('mgmt.agent_access.confirm_regenerate') ?>);">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="action" value="generate_api_key">
                                                <input type="hidden" name="agent_user_id" value="<?= htmlspecialchars((string)($agent['user_id']), ENT_QUOTES, 'UTF-8') ?>">
                                                <button type="submit" class="pill-btn pill-secondary pill-sm"><?= __e('mgmt.agent_access.regenerate_key') ?></button>
                                            </form>
                                            <form method="POST" data-cn="<?= WCC_CN ?>" data-css="margin:0;" data-on-submit="return confirm(<?= __jsa('mgmt.agent_access.confirm_revoke') ?>);">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="action" value="revoke_api_key">
                                                <input type="hidden" name="agent_user_id" value="<?= htmlspecialchars((string)($agent['user_id']), ENT_QUOTES, 'UTF-8') ?>">
                                                <button type="submit" class="pill-btn pill-danger pill-sm">🚫 <?= __e('mgmt.agent_access.revoke') ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; color: var(--text-secondary); margin-bottom: 12px; font-style:italic;">
                                        <?= __e('mgmt.agent_access.no_api_key_generated_this') ?>
                                    </div>
                                    <?php if (can('manage_api_keys')): ?>
                                        <form method="POST" data-cn="<?= WCC_CN ?>" data-css="margin:0;" data-on-submit="return confirm(<?= __jsa('mgmt.agent_access.confirm_generate') ?>);">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="generate_api_key">
                                            <input type="hidden" name="agent_user_id" value="<?= htmlspecialchars((string)($agent['user_id']), ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit" class="pill-btn pill-info pill-sm">🔑 <?= __e('mgmt.agent_access.generate_api_key') ?></button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<!-- Create Agent Modal -->
<div class="wcc-modal" id="createAgentModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="wcc-modal-content" data-cn="<?= WCC_CN ?>" data-css="max-width: 400px;">
        <div class="wcc-modal-header">
            <h3><?= __e('mgmt.agent_access.create_system_agent_2') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('createAgentModal')">✕</button>
        </div>
        <div class="wcc-modal-body">
            <form method="POST" action="agent_access.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="create_agent">
                
                <div class="wcc-field">
                    <label><?= __e('mgmt.agent_access.agent_name') ?></label>
                    <input type="text" name="agent_name" required placeholder="<?= __e('mgmt.agent_access.e_g_scraper_bot') ?>" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 8px; border: 1px solid var(--input-border); border-radius: 4px; background: var(--input-bg); color: var(--text-primary);">
                </div>
                
                <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 20px; display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" class="pill-btn pill-secondary" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('createAgentModal')"><?= __e('btn.cancel') ?></button>
                    <button type="submit" class="pill-btn pill-primary"><?= __e('mgmt.agent_access.create') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- View Key Modal -->
<div class="wcc-modal" id="viewKeyModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="wcc-modal-content" data-cn="<?= WCC_CN ?>" data-css="max-width: 400px;">
        <div class="wcc-modal-header">
            <h3><?= __e('mgmt.agent_access.view_api_key') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('viewKeyModal')">✕</button>
        </div>
        <div class="wcc-modal-body">
            <form method="POST" action="agent_access.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="view_api_key">
                <input type="hidden" name="agent_user_id" id="viewKeyAgentId" value="">
                
                <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 15px; font-size:0.9em; color:var(--text-secondary);">
                    <?= __e('mgmt.agent_access.for_security_purposes_please_confirm') ?>
                </div>

                <div class="wcc-field">
                    <label><?= __e('mgmt.agent_access.your_password') ?></label>
                    <input type="password" name="admin_password" required placeholder="<?= __e('mgmt.agent_access.enter_your_password') ?>" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 8px; border: 1px solid var(--input-border); border-radius: 4px; background: var(--input-bg); color: var(--text-primary);">
                </div>
                
                <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 20px; display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" class="pill-btn pill-secondary" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('viewKeyModal')"><?= __e('btn.cancel') ?></button>
                    <button type="submit" class="pill-btn pill-primary"><?= __e('mgmt.agent_access.verify_view') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
function openViewKeyModal(agentId) {
    document.getElementById('viewKeyAgentId').value = agentId;
    openWccModal('viewKeyModal');
    // Focus the password input after a short delay
    setTimeout(() => {
        const input = document.querySelector('#viewKeyModal input[type="password"]');
        if (input) input.focus();
    }, 100);
}
</script>


</body>
</html>
