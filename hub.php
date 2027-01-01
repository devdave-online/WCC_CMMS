<?php


require_once __DIR__ . '/inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include 'auth.php';

// Enterprise centralized DB connection (highest quality, single source of truth)
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/workorders.php';
require_once __DIR__ . '/inc/quick_resolve.php';
$pdo = get_wcc_db_connection();

/* Quick Resolve is switchable in Admin Panel -> Quick Resolve. Hiding this tile is only
   the cosmetic half: _maint/quick_resolve.php redirects and api/submit_instant_resolve.php
   returns 403 on their own account. */
$quick_resolve_on = wcc_quick_resolve_enabled($pdo);

// Shared definition (inc/workorders.php) so this badge and the Work Orders list
// can never disagree — they previously used different rules and showed different
// numbers for the same thing.
$overdue_pm_count = wcc_wo_overdue_count($pdo);

/* Each tile shows only to a role its page lets in - the permission is the one that page's require_perm() checks.
   Until 2026-10-15 every tile showed to everyone, so a Storekeeper or a custom role met four doors that all
   answered "Access denied" (OP-33 role walk). The pages stay the protection; this only stops offering dead ends. */
$hub_tiles = [
    'overdue'  => $overdue_pm_count > 0 && can('view_work_orders'),
    'register' => can('create_tickets'),
    'active'   => can('view_tickets'),
    'instant'  => $quick_resolve_on && can('create_tickets'),
    'history'  => can('view_history'),
    'boards'   => can('boards.view'),   /* DR-02 Boards: its hub tile */
];
/* the open board points waiting for this person, on the tile; a database without the board tables (migration 0087 not
   applied yet) shows the tile without a number instead of breaking the hub */
$boards_waiting = 0;
if ($hub_tiles['boards']) {
    try {
        require_once __DIR__ . '/inc/boards.php';
        $__uid = (int)($_SESSION['user_id'] ?? 0);
        $boards_waiting = boards_my_open_count($pdo, $__uid, boards_perms_of($pdo, $__uid));
    } catch (Throwable $e) {
        error_log('[WCC hub] boards count: ' . $e->getMessage());
    }
}

$page_title = __('ticket.hub_title');
require_once __DIR__ . '/inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    .menu-grid { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-7); max-width: 800px; width: 100%; margin: var(--space-8) auto; }

    .menu-card {
        background: var(--panel-bg);
        backdrop-filter: blur(15px);
        -webkit-backdrop-filter: blur(15px);
        border: 1px solid var(--panel-border);
        border-top: 1px solid var(--panel-border-top);
        padding: var(--space-8) var(--space-5);
        border-radius: var(--radius-xl);
        box-shadow: var(--shadow-2);
        text-align: center;
        text-decoration: none;
        color: var(--text-primary);
        transition: transform 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275), background 0.3s ease, box-shadow 0.3s ease, border 0.3s ease;
    }
    .menu-card:hover {
        transform: translateY(-8px);
        background: var(--btn-hover-bg);
        box-shadow: 0 20px 40px 0 rgba(0, 0, 0, 0.2);
        border: 1px solid var(--btn-hover-border);
    }
    .menu-card .icon { font-size: 3.5em; margin-bottom: 15px; filter: drop-shadow(0 4px 10px rgba(0, 0, 0, 0.5)); transition: transform 0.3s ease; }
    .menu-card:hover .icon { transform: scale(1.1) rotate(3deg); }
    .menu-card h2 { margin: 0 0 10px 0; font-size: 1.5em; font-weight: 600; color: var(--text-accent); }
    .menu-card p { margin: 0; color: var(--text-muted); font-size: 0.95em; line-height: 1.5; font-weight: 400; }

    .menu-card.card-alert { border-color: var(--danger-border); grid-column: 1 / -1; background: var(--danger-bg); }
    .menu-card.card-alert h2, .menu-card.card-alert p { color: var(--danger); }
    .menu-card.card-fast { border-color: var(--warning-border); }
    .menu-card.card-fast h2 { color: var(--warning); }

    .hub-wrap { display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 80vh; }
    .hub-title { color: var(--text-accent); margin: 0; font-size: 2.8em; font-weight: 600; letter-spacing: -0.5px; }
    .hub-subtitle { color: var(--text-muted); font-size: 1.1em; font-weight: 500; letter-spacing: 2px; text-transform: uppercase; margin-top: 10px; }
    .hub-empty { color: var(--text-muted); max-width: 560px; text-align: center; line-height: 1.6; margin: var(--space-6) auto 0; }

    @media (max-width: 768px) {
        .menu-grid { grid-template-columns: 1fr; gap: var(--space-4); }
        .hub-wrap { min-height: unset; }
        .hub-title { font-size: 2em; }
        .menu-card { padding: var(--space-6) var(--space-4); }
    }
</style>
<?php include 'nav.php'; ?>

<main class="dashboard-container hub-wrap">
    <div data-cn="<?= WCC_CN ?>" data-css="text-align: center; margin-bottom: 20px;">
        <h1 class="hub-title"><?= __e('ticket.hub_title') ?></h1>
        <?php if (in_array(true, $hub_tiles, true)): ?><p class="hub-subtitle"><?= __e('ticket.hub_subtitle') ?></p><?php endif; ?>
        <?php if (($_GET['msg'] ?? '') === 'quick_resolve_off'): /* _maint/quick_resolve.php sends people here when it is switched off - they bounced back with no word */ ?><p class="hub-empty" role="status"><?= __e('ticket.quick_resolve_off_notice') ?></p><?php endif; ?>
    </div>

    <?php if (!in_array(true, $hub_tiles, true)): ?>
    <p class="hub-empty" role="status"><?= __e('ticket.hub_empty') ?></p>
    <?php endif; ?>
    <div class="menu-grid">
        <?php if ($hub_tiles['overdue']): ?>
        <a href="/_maint/work_orders.php" class="menu-card card-alert">
            <div class="icon" aria-hidden="true">⚠️</div>
            <h2><?= __e('ticket.hub_overdue_title') ?></h2>
            <p><?= __e($overdue_pm_count === 1 ? 'ticket.hub_overdue_one' : 'ticket.hub_overdue_many', ['count' => $overdue_pm_count]) ?></p>
        </a>
        <?php endif; ?>

        <?php if ($hub_tiles['register']): ?>
        <a href="/register.php" class="menu-card">
            <div class="icon" aria-hidden="true">📝</div>
            <h2><?= __e('ticket.new_ticket') ?></h2>
            <p><?= __e('ticket.hub_register_desc') ?></p>
        </a>
        <?php endif; ?>

        <?php if ($hub_tiles['active']): ?>
        <a href="/_maint/active_tickets.php" class="menu-card">
            <div class="icon" aria-hidden="true">📋</div>
            <h2><?= __e('ticket.active_title') ?></h2>
            <p><?= __e('ticket.hub_active_desc') ?></p>
        </a>
        <?php endif; ?>

<?php if ($hub_tiles['instant']): ?>
        <a href="/_maint/quick_resolve.php" class="menu-card card-fast">
            <div class="icon" aria-hidden="true">⚡</div>
            <h2><?= __e('ticket.quick_resolve_title') ?></h2>
            <p><?= __e('ticket.hub_instant_desc') ?></p>
        </a>
<?php endif; ?>

        <?php if ($hub_tiles['history']): ?>
        <a href="/_rpt/history.php" class="menu-card">
            <div class="icon" aria-hidden="true">🗄️</div>
            <h2><?= __e('nav.event_history') ?></h2>
            <p><?= __e('ticket.hub_history_desc') ?></p>
        </a>
        <?php endif; ?>

        <?php if ($hub_tiles['boards']): ?>
        <a href="/_boards/index.php" class="menu-card">
            <div class="icon" aria-hidden="true">📌</div>
            <h2><?= __e('boards.hub.title') ?></h2>
            <p><?= $boards_waiting > 0 ? htmlspecialchars(__n('boards.hub.mine', $boards_waiting), ENT_QUOTES, 'UTF-8') : __e('boards.hub.desc') ?></p>
        </a>
        <?php endif; ?>
    </div>
</main>

</body>
</html>
