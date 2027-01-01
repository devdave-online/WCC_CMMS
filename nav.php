<?php

require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
// Fragment, not a page. Included by 48 files; fetched directly it rendered 156 KB
// of sidebar markup to an anonymous caller. Audit 2026-09-06.
require_once __DIR__ . '/inc/partial_only.php';
// nav.php — Side Navigation Bar (WCC shell)
// Markup + permission gating only. Styles: css/global.css (sidebar section).
// Behavior: js/wcc-ui.js. Shared <head>: inc/head.php (WCC_HEAD guard below).

// 1. Bulletproof Session Starter
if (session_status() === PHP_SESSION_NONE) {
require_once __DIR__ . '/inc/session.php'; // hardened session bootstrap
}

// 2. Fail-safe include to ensure the can() function is always available
require_once 'rbac.php';

require_once __DIR__ . '/inc/version.php';
require_once __DIR__ . '/inc/i18n.php';
require_once __DIR__ . '/inc/notifications.php';
require_once __DIR__ . '/inc/csrf.php';
if (session_status() === PHP_SESSION_ACTIVE) {
    wcc_i18n_boot();
}
$__nav_uid      = (int)($_SESSION['user_id'] ?? 0);
$__notif_unread = wcc_unread_count($__nav_uid);
$__notif_list   = wcc_recent_notifications($__nav_uid, 30);
$__notif_aria   = __e('nav.notifications') . ($__notif_unread > 0 ? ' ' . __e('notif.unread_suffix', ['n' => $__notif_unread]) : '');

// 3. Fallback shell for pages that have not adopted inc/head.php yet.
//    Migrated pages define WCC_HEAD and get all of this from the head partial.
if (!defined('WCC_HEAD')): ?>
<?= wcc_csp_script_tag() ?>
<script nonce="<?= WCC_CN ?>">
(function () {
    try {
        if (localStorage.getItem('wcc-theme') === 'light') {
            document.documentElement.classList.add('light-theme');
            if (document.body) document.body.classList.add('light-theme');
        }
        if (window.innerWidth > 768) {
            var ml = localStorage.getItem('sidebarState') === 'open' ? '240px' : '60px';
            var s = document.createElement('style');
            s.nonce = (window.WCC && WCC.cn) || '';   /* the strict policy admits a created style element only with the nonce */
            s.textContent = 'body { margin-left: ' + ml + ' !important; transition: none !important; }';
            document.head.appendChild(s);
            window.__sidebarSnapStyle = s;
        }
    } catch (e) {}
})();
</script>
<script nonce="<?= WCC_CN ?>">window.WCC_LOCALE = window.WCC_LOCALE || <?= json_encode(wcc_locale(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<?php /* the locale and the pack's mtime belong in the URL, as in inc/head.php: the dictionary is served with a
      one-day public cache, and without them a language switch - or a new translation - kept serving yesterday's */ ?>
<script src="<?= htmlspecialchars(wcc_i18n_js_url(wcc_locale()), ENT_QUOTES, 'UTF-8') ?>" defer></script>
<script src="<?= wcc_asset('/js/wcc-i18n.js') ?>" defer></script>
<link rel="stylesheet" href="/css/global.css?v=<?= WCC_UI_VERSION ?>">
<script src="<?= wcc_asset('/js/wcc-ui.js') ?>" defer></script>
<?php /* R21: this shell includes the confirm dialog (_confirm_modal.php, below) but never loaded the code
      that opens and closes it - every openWccConfirm() on a page without inc/head.php was a ReferenceError
      (45 delete buttons on Workshops & Lines alone). */ ?>
<script src="<?= wcc_asset('/js/modals.js') ?>" defer></script>
<script src="/js/xmb-wave.js?v=<?= WCC_UI_VERSION ?>" defer></script>
<script nonce="<?= WCC_CN ?>">
/* nav.php sits inside <body>: body exists — mirror theme class for legacy selectors */
if (document.documentElement.classList.contains('light-theme') && document.body) {
    document.body.classList.add('light-theme');
}
</script>
<?php endif; ?>

<div class="sidebar-backdrop" id="sidebarBackdrop" data-cn="<?= WCC_CN ?>" data-on-click="toggleSidebar()"></div>
<button type="button" id="mobileNavToggle" data-cn="<?= WCC_CN ?>" data-on-click="toggleSidebar()" aria-label="<?= __e('nav.open_menu') ?>">☰</button>

<nav class="wcc-sidebar" id="wccSidebar" aria-label="<?= __e('nav.main') ?>">
    <div class="wcc-brand">
        <button type="button" class="menu-toggle" data-cn="<?= WCC_CN ?>" data-on-click="toggleSidebar()" aria-label="<?= __e('nav.toggle_sidebar') ?>">☰</button>
        <span class="brand-text" id="wccBrandText" data-cn="<?= WCC_CN ?>" data-css="cursor: pointer;" data-on-click="openAboutModal()" title="<?= __e('nav.about') ?>">
            <img src="/img/wcc-orb.png" alt="" class="wcc-brand-mark" width="28" height="28" decoding="async">
            <?= __e('app.short') ?>
        </span>
    </div>
    <div class="wcc-sidebar-nav">
    <div class="anchored-pointer"></div>

    <?php
    /* Module context. A People & Competence page sets $wcc_nav_module = 'pcm' before including this
       file and gets PCM's sections here (_pcm/nav_sections.php); the frame around them - brand, profile,
       notifications, theme, back to the hub - is the same for every module. Everything else is CMMS. */
    if (($wcc_nav_module ?? 'cmms') === 'pcm'):
        require __DIR__ . '/_pcm/nav_sections.php';
    /* PPR and PPCL, rebuilt in the same shell (2026-10-13): inc/ppr.php, inc/ppcl.php */
    elseif (($wcc_nav_module ?? 'cmms') === 'ppr'):
        require __DIR__ . '/_ppr/nav_sections.php';
    elseif (($wcc_nav_module ?? 'cmms') === 'ppcl'):
        require __DIR__ . '/_ppcl/nav_sections.php';
    else: ?>
    <!-- Operations -->
    <?php if(can('view_tickets') || can('view_work_orders') || can('boards.view')): ?>
    <div class="nav-section"><?= __e('nav.section.operations') ?></div>
    <?php endif; ?>

    <?php if(can('view_tickets')): ?>
    <a href="/hub.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'hub.php' || basename((string)$_SERVER['PHP_SELF']) == 'active_tickets.php' ? 'active' : '' ?>">
        <span class="icon">🎫</span><span class="text"><?= __e('nav.tickets') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('view_work_orders')): ?>
    <a href="/_maint/work_orders.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'work_orders.php' ? 'active' : '' ?>">
        <span class="icon">🛠️</span><span class="text"><?= __e('nav.work_orders') ?></span>
    </a>
    <a href="/_maint/pm_calendar.php" class="wcc-nav-link <?= in_array(basename((string)$_SERVER['PHP_SELF']), ['pm_calendar.php', 'pm_plan.php'], true) ? 'active' : '' ?>">
        <span class="icon">🗓️</span><span class="text"><?= __e('nav.pm_calendar') ?></span>
    </a>
    <?php endif; ?>

    <?php
    /* X-09 step 12 (David 2026-11-04): whoever can sign off tickets, and an author with an entry waiting. A failure hides the link, nothing else. */
    $__phoneNav = can('closeout_tickets');
    if (!$__phoneNav && isset($_SESSION['user_id'])) {
        try {
            require_once __DIR__ . '/inc/client_actions.php';
            $__phoneNav = wcc_client_action_has_review(get_wcc_db_connection(), (int)$_SESSION['user_id']);
        } catch (Throwable $e) {
            error_log('[WCC nav] phone entries link: ' . $e->getMessage());
        }
    }
    if ($__phoneNav): ?>
    <a href="/_maint/phone_entries.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'phone_entries.php' ? 'active' : '' ?>">
        <span class="icon">📲</span><span class="text"><?= __e('nav.phone_entries') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('boards.view')): /* DR-02 Boards (David 2026-10-28): its own menu entry */ ?>
    <a href="/_boards/index.php" class="wcc-nav-link <?= str_starts_with((string)($_SERVER['PHP_SELF'] ?? ''), '/_boards/') ? 'active' : '' ?>">
        <span class="icon">📌</span><span class="text"><?= __e('nav.boards') ?></span>
    </a>
    <?php endif; ?>


    <!-- Assets -->
    <?php if(can('view_equipment') || can('view_toolings') || can('view_inventory') || can('view_production_lines')): ?>
    <div class="nav-section"><?= __e('nav.section.assets') ?></div>
    <?php endif; ?>

    <?php if(can('view_equipment')): ?>
    <a href="/_eam/equipment_list.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'equipment_list.php' || basename((string)$_SERVER['PHP_SELF']) == 'equipment.php' ? 'active' : '' ?>">
        <span class="icon">⚙️</span><span class="text"><?= __e('nav.equipment') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('view_toolings')): ?>
    <a href="/_eam/toolings.php" class="wcc-nav-link <?= in_array(basename((string)$_SERVER['PHP_SELF']), ['toolings.php','toolings_list.php','setup_vault_toolings.php'], true) ? 'active' : '' ?>">
        <span class="icon">🔧</span><span class="text"><?= __e('nav.tooling') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('view_production_lines')): ?>
    <a href="/_prod/setup_vault_lines.php" class="wcc-nav-link <?= in_array(basename((string)$_SERVER['PHP_SELF']), ['setup_vault_lines.php', 'lines_matrix.php', 'setup_vault_line_matrix.php']) ? 'active' : '' ?>">
        <span class="icon">🏭</span><span class="text"><?= __e('lines.title') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('view_equipment')): /* OP-113 */ ?>
    <a href="/_eam/plant_map.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'plant_map.php' ? 'active' : '' ?>">
        <span class="icon">🗺️</span><span class="text"><?= __e('plant_map.title') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('view_inventory')): ?>
    <a href="/_logi/inventory.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'inventory.php' ? 'active' : '' ?>">
        <span class="icon">📦</span><span class="text"><?= __e('nav.inventory') ?></span>
    </a>
    <?php endif; ?>
    <?php if(can('manage_inventory')): /* DR-01 (David 2026-10-22): register and edit parts - Admin and Storekeeper */ ?>
    <a href="/_logi/setup_vault_parts.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'setup_vault_parts.php' ? 'active' : '' ?>">
        <span class="icon">🗃️</span><span class="text"><?= __e('parts.title') ?></span>
    </a>
    <?php endif; ?>

    <!-- Records -->
    <?php if(can('view_history') || can('view_vendors') || can('view_purchase_requests') || can('approve_purchase_orders') || can('fulfill_purchase_orders') || can('manage_currencies')): ?>
    <div class="nav-section"><?= __e('nav.section.records') ?></div>
    <?php endif; ?>

    <?php if(can('view_history')): ?>
    <a href="/_rpt/history.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'history.php' ? 'active' : '' ?>">
        <span class="icon">🗄️</span><span class="text"><?= __e('nav.event_history') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('view_vendors')): ?>
    <a href="/_logi/vendors_list.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'vendors_list.php' || basename((string)$_SERVER['PHP_SELF']) == 'vendors.php' ? 'active' : '' ?>">
        <span class="icon">🏢</span><span class="text"><?= __e('nav.vendors') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('view_purchase_requests')): ?>
    <a href="/_logi/purchase_requests.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'purchase_requests.php' ? 'active' : '' ?>">
        <span class="icon">🛒</span><span class="text"><?= __e('nav.purchase_requests') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('manage_currencies')): /* 0067 (OP-47): plant currency, exchange rates, the auto-approve policy */ ?>
    <a href="/_logi/currencies.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'currencies.php' ? 'active' : '' ?>">
        <span class="icon">💱</span><span class="text"><?= __e('nav.currencies') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('approve_purchase_orders') || can('fulfill_purchase_orders')):
        /* The ledger was reachable only through the Admin Panel tile and the bells (2026-10-28, writing the Storekeeper's
           chapter): a Storekeeper, who receives the goods there and has no Admin Panel, had no way in once the bell
           was gone. Shown to whoever the page itself lets in. */ ?>
    <a href="/_logi/purchase_orders.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'purchase_orders.php' ? 'active' : '' ?>">
        <span class="icon">📝</span><span class="text"><?= __e('nav.purchase_orders') ?></span>
    </a>
    <?php endif; ?>

    <!-- People -->
    <?php if(can('manage_users') || isset($_SESSION['user_id'])): ?>
    <div class="nav-section"><?= __e('nav.section.people') ?></div>
    
    <?php if(isset($_SESSION['user_id'])): ?>
    <a href="/master_schedule.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'master_schedule.php' ? 'active' : '' ?>">
        <span class="icon">📅</span><span class="text"><?= __e('nav.master_schedule') ?></span>
    </a>
    <?php endif; ?>

    <?php if(can('manage_users')): ?>
    <a href="/_mgmt/users_list.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) === 'users_list.php' ? 'active' : '' ?>">
        <span class="icon">👥</span><span class="text"><?= __e('nav.users') ?></span>
    </a>
    <?php endif; ?>
    <?php endif; ?>

    <!-- Insights -->
    <?php if(can('view_statistics')): ?>
    <div class="nav-section"><?= __e('nav.section.insights') ?></div>
    <a href="/_rpt/statistics.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'statistics.php' ? 'active' : '' ?>">
        <span class="icon">📊</span><span class="text"><?= __e('nav.analytics') ?></span>
    </a>
    <?php endif; ?>

    <?php endif; /* module context */ ?>

    <div class="wcc-sidebar-footer">
        <div class="sidebar-widget-container sidebar-widget-timer">
            <?php
            $wcc_timer_mode = 'sidebar';
            $wcc_timer_include_js = false;
            require __DIR__ . '/inc/timer_widget.php';
            ?>
        </div>

        <div class="sidebar-widget-container">
            <a href="/my_profile.php" class="collapsed-widget sidebar-profile-icon <?= basename((string)$_SERVER['PHP_SELF']) == 'my_profile.php' ? 'active' : '' ?>" title="<?= __e('nav.my_profile') ?>" aria-label="<?= __e('nav.my_profile') ?>">
                <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="#a78bfa" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                    <circle cx="12" cy="7" r="4"></circle>
                </svg>
            </a>
            <a href="/my_profile.php" class="expanded-widget sidebar-profile-card <?= basename((string)$_SERVER['PHP_SELF']) == 'my_profile.php' ? 'active' : '' ?>">
                <div class="sidebar-profile-meta">
                    <?php $role_name = strtoupper(get_role_name((int)($_SESSION['role_level'] ?? 1))); ?>
                    <span class="meta-key"><?= __e('nav.role') ?></span> <span class="meta-role"><?= htmlspecialchars((string)($role_name), ENT_QUOTES, 'UTF-8') ?></span><br>
                    <span class="meta-key"><?= __e('nav.user') ?></span> <span class="meta-user"><?= isset($_SESSION['badge_number']) ? htmlspecialchars((string)$_SESSION['badge_number']) : (isset($_SESSION['username']) ? htmlspecialchars(strtoupper((string)$_SESSION['username'])) : 'GUEST') ?></span>
                </div>
            </a>
        </div>

        <?php $__navPanel = wcc_admin_panel_opens();   /* OP-99 A: whoever holds a tile's permission has the Admin Panel */ ?>
        <?php if ($__navPanel): ?>
        <div class="nav-section"><?= __e('nav.section.admin') ?></div>
        <a href="/_mgmt/admin_panel.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'admin_panel.php' ? 'active' : '' ?>">
            <span class="icon">🛡️</span><span class="text"><?= __e('nav.admin_panel') ?></span>
        </a>
        <?php endif; ?>
        <?php if(can('manage_settings')): ?>
        <a href="/_mgmt/app_settings.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'app_settings.php' ? 'active' : '' ?>">
            <span class="icon">⚙️</span><span class="text"><?= __e('admin.tile.app_settings') ?></span>
        </a>
        <?php endif; ?>
        <?php if (can('manage_notifications') && !can('manage_settings')): /* OP-66: a notifications manager without the whole panel; the heading is above */ ?>
        <a href="/_mgmt/notifications.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'notifications.php' ? 'active' : '' ?>">
            <span class="icon">🔔</span><span class="text"><?= __e('nav.notifications_setup') ?></span>
        </a>
        <?php endif; ?>
        <?php
        /* OP-44: someone without the Admin Panel who may work on an open inventory check (or manages checks) gets a way in
           that is not a notification link. The library is loaded only for holders of a check permission, and a failure
           here (an older database without the tables) hides the link instead of breaking every page. */
        $__invcNav = false;
        if (!can('manage_settings') && (can('manage_inventory_checks') || can('tick_equipment_checks') || can('count_stock_checks') || can('approve_stock_counts'))) {
            try {
                require_once __DIR__ . '/inc/inventory_checks.php';
                $__invcNav = invc_can_open_page(get_wcc_db_connection());
            } catch (Throwable $e) {
                error_log('[WCC nav] inventory checks link: ' . $e->getMessage());
            }
        }
        if ($__invcNav): ?>
        <?php if (!$__navPanel): ?><div class="nav-section"><?= __e('nav.section.admin') ?></div><?php endif; ?>
        <a href="/_mgmt/inventory_checks.php" class="wcc-nav-link <?= basename((string)$_SERVER['PHP_SELF']) == 'inventory_checks.php' ? 'active' : '' ?>">
            <span class="icon">🧾</span><span class="text"><?= __e('admin.tile.inventory_checks') ?></span>
        </a>
        <?php endif; ?>

        <button type="button" id="wccNotifBell" class="wcc-nav-link" data-cn="<?= WCC_CN ?>" data-on-click="openWccModal('wccNotifModal'); requestOSNotificationPermission();" title="<?= __e('nav.notifications') ?>" aria-label="<?= htmlspecialchars((string)($__notif_aria), ENT_QUOTES, 'UTF-8') ?>">
            <span class="icon wcc-notif-icon" aria-hidden="true">🔔<?php if($__notif_unread > 0): ?><span class="wcc-notif-dot"></span><?php endif; ?></span>
            <span class="text"><?= __e('nav.notifications') ?><?php if($__notif_unread > 0): ?> <span class="wcc-notif-count"><?= htmlspecialchars((string)($__notif_unread), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></span>
        </button>

        <button type="button" id="wccThemeToggle" class="wcc-nav-link" data-cn="<?= WCC_CN ?>" data-on-click="toggleTheme()" aria-pressed="false" title="<?= __e('nav.switch_theme') ?>">
            <span class="icon" id="wccThemeIcon" aria-hidden="true">🌙</span><span class="text" id="wccThemeLabel"><?= __e('nav.theme_dark') ?></span>
        </button>

        <a href="/index.php" class="wcc-nav-link wcc-nav-logout" data-cn="<?= WCC_CN ?>" data-css="color: #f43f5e;">
            <span class="icon">🚪</span><span class="text"><?= __e('nav.back_to_hub') ?></span>
        </a>
    </div>
    </div>
</nav>

<!-- About WCC Welcome Modal Overlay (Lazy Loaded) -->
<div id="wccAboutModalContainer"></div>

<!-- Global Confirmation Modal Overlay (Included) -->
<?php include __DIR__ . '/_confirm_modal.php'; ?>

<!-- Notification Center Overlay -->
<div class="wcc-modal" id="wccNotifModal" role="dialog" aria-modal="true" aria-labelledby="wccNotifTitle">
    <div class="wcc-modal-content wcc-modal-md">
        <div class="wcc-modal-header">
            <h3 id="wccNotifTitle">🔔 <?= __e('notif.title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('wccNotifModal')" aria-label="<?= __e('notif.close') ?>">✕</button>
        </div>
        <div class="wcc-notif-list" id="wccNotifList">
            <?php if(empty($__notif_list)): ?>
                <div class="wcc-notif-empty">🌱 <?= __e('notif.empty') ?></div>
            <?php else: foreach($__notif_list as $n): ?>
                <div class="wcc-notif-item <?= $n['is_read'] ? '' : 'unread' ?>" data-id="<?= (int)$n['id'] ?>">
                    <span class="wcc-notif-ico"><?= wcc_notif_icon($n['severity']) ?></span>
                    <div class="wcc-notif-body">
                        <?php if(!empty($n['link'])): ?>
                            <a href="<?= htmlspecialchars((string)$n['link']) ?>" class="wcc-notif-msg" data-cn="<?= WCC_CN ?>" data-on-click="wccMarkNotifRead(<?= (int)$n['id'] ?>)"><?= htmlspecialchars(wcc_notif_text($n)) ?></a>
                        <?php else: ?>
                            <span class="wcc-notif-msg"><?= htmlspecialchars(wcc_notif_text($n)) ?></span>
                        <?php endif; ?>
                        <span class="wcc-notif-time"><?= wcc_notif_ago($n['created_at']) ?></span>
                    </div>
                </div>
            <?php endforeach; endif; ?>
        </div>
        <div class="wcc-modal-footer">
            <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="wccNotifAction('mark_all_read')"><?= __e('notif.mark_all_read') ?></button>
            <button type="button" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmThen(<?= __jsa('notif.delete_all_confirm') ?>, <?= __jsa('notif.delete_all') ?>, wccNotifAction, 'delete_all')"><?= __e('notif.delete_all') ?></button><?php /* deletes for good: asked first (P3-270) */ ?>
        </div>
    </div>
</div>
<script nonce="<?= WCC_CN ?>">
    const WCC_NOTIF_CSRF = '<?= wcc_csrf_token() ?>';
    async function wccNotifAction(action) {
        try {
            const r = await fetch('/api/notifications.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: action, csrf: WCC_NOTIF_CSRF })
            });
            const res = await r.json();
            if (res.status === 'success') { location.reload(); }
            else { showToast(res.message || (typeof t === 'function' ? t('notif.action_failed') : 'Action failed.'), 'error'); }
        } catch (e) { showToast(typeof t === 'function' ? t('notif.update_failed') : 'Could not update notifications.', 'error'); }
    }
    function wccMarkNotifRead(id) {
        // fire-and-forget; the link navigation proceeds regardless
        try {
            fetch('/api/notifications.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'mark_read', id: id, csrf: WCC_NOTIF_CSRF }),
                keepalive: true
            });
        } catch (e) {}
    }

    let lastNotifId = 0;
    document.querySelectorAll('.wcc-notif-item').forEach(el => {
        const id = parseInt(el.getAttribute('data-id'), 10);
        if (id > lastNotifId) lastNotifId = id;
    });

    function requestOSNotificationPermission() {
        if ("Notification" in window && Notification.permission !== "granted" && Notification.permission !== "denied") {
            Notification.requestPermission();
        }
    }

    async function pollNotifications() {
        try {
            const r = await fetch('/api/notifications.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'poll', last_id: lastNotifId, csrf: WCC_NOTIF_CSRF })
            });
            /* this session was locked in another tab (lock.php): leave the page rather than keep showing it */
            if (r.status === 423) { window.location.href = '/lock.php'; return; }
            const res = await r.json();
            if (res.status === 'success' && res.notifications && res.notifications.length > 0) {
                const list = document.getElementById('wccNotifList');
                const emptyMsg = list.querySelector('.wcc-notif-empty');
                if (emptyMsg) emptyMsg.remove();

                let newUnreadCount = 0;

                res.notifications.forEach(n => {
                    if (n.id > lastNotifId) lastNotifId = n.id;
                    newUnreadCount++;
                    
                    const div = document.createElement('div');
                    div.className = 'wcc-notif-item unread';
                    div.setAttribute('data-id', n.id);
                    
                    /* Built with DOM nodes and textContent, not innerHTML. This used to interpolate
                       n.message and n.link straight into a template - and a new-ticket notification
                       carries the first 60 characters of the ticket's fault description, which any
                       operator writes. `<img src=x onerror=...>` fits in 41 of them, and it ran in
                       the browser of every technician, supervisor and admin whose page polled while
                       it arrived. The server-rendered list (above) always escaped it; only this live
                       path did not, which is why a check of rendered pages never saw it.
                       Found by the 2026-09-16 ZAP baseline (a `${n.link}` URL in the crawl). */
                    const ico = document.createElement('span');
                    ico.className = 'wcc-notif-ico';
                    ico.textContent = String(n.icon ?? '');
                    const body = document.createElement('div');
                    body.className = 'wcc-notif-body';
                    /* a link must be an in-app path: no javascript:, no //other-host */
                    const href = typeof n.link === 'string' && /^\/(?!\/)/.test(n.link) ? n.link : '';
                    const msg = document.createElement(href ? 'a' : 'span');
                    msg.className = 'wcc-notif-msg';
                    msg.textContent = String(n.message ?? '');
                    if (href) {
                        msg.setAttribute('href', href);
                        const nid = parseInt(n.id, 10);
                        msg.addEventListener('click', () => wccMarkNotifRead(nid));
                    }
                    const when = document.createElement('span');
                    when.className = 'wcc-notif-time';
                    when.textContent = String(n.ago ?? '');
                    body.append(msg, when);
                    div.append(ico, body);
                    list.insertBefore(div, list.firstChild);

                    if ("Notification" in window && Notification.permission === "granted") {
                        new Notification(<?= __js('notif.new_alert') ?>, { body: String(n.message ?? '') });
                    }
                });

                if (newUnreadCount > 0) {
                    const bellIcon = document.querySelector('.wcc-notif-icon');
                    /* nodes, not innerHTML +=: the markup was constant, but += re-parsed the bell's contents on
                       every poll, and the two sinks sat on every page the JS lint counts (2026-10-15) */
                    if (!bellIcon.querySelector('.wcc-notif-dot')) {
                        const dot = document.createElement('span');
                        dot.className = 'wcc-notif-dot';
                        bellIcon.appendChild(dot);
                    }

                    const bellText = document.querySelector('#wccNotifBell .text');
                    let countSpan = bellText.querySelector('.wcc-notif-count');
                    if (!countSpan) {
                        bellText.appendChild(document.createTextNode(' '));
                        countSpan = document.createElement('span');
                        countSpan.className = 'wcc-notif-count';
                        countSpan.textContent = '0';
                        bellText.appendChild(countSpan);
                    }
                    countSpan.innerText = parseInt(countSpan.innerText || '0', 10) + newUnreadCount;
                }
            }
        } catch (e) {
            console.error('Polling failed', e);
        }
    }

    setInterval(pollNotifications, 30000);
</script>

<script src="/timer.js?v=<?= (int)(@filemtime(__DIR__ . '/timer.js') ?: time()) ?>"></script>
