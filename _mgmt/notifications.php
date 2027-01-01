<?php
/**
 * Notifications - who hears which event (OP-66, David 2026-10-22: "Yes, in Notifications page").
 *
 * Every event of the registry (inc/notify_events.php) with the groups it reaches: the people named on the record or
 * around it (the reporter, the assignee, the supervisors...) and everyone holding a permission. Gated by
 * manage_notifications (default Admin; a role without the key follows manage_settings): settings live with their
 * domain. Each save goes through wcc_notify_groups_save() - checked, audited, an approval may never reach nobody - as a
 * POST with a CSRF token followed by a redirect. The fixed rules (never the actor, active accounts only) are not here.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('manage_notifications');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/notify_events.php';

$pdo = get_wcc_db_connection();
$self = '/_mgmt/notifications.php';
wcc_demo_guard_post(['save_event' => 'Notifications', 'reset_event' => 'Notifications']);

$evLabel = static fn(string $ev): string => __('notify.ev.' . $ev);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = (string)($_POST['action'] ?? '');
    $actor = (int)($_SESSION['user_id'] ?? 0);
    $notice = ['err', __('notify.page.err_event')];
    $event = is_string($_POST['event'] ?? null) ? (string)$_POST['event'] : '';
    if (($action === 'save_event' || $action === 'reset_event') && isset(WCC_NOTIFY_EVENTS[$event])) {
        if ($action === 'reset_event') {
            $groups = WCC_NOTIFY_EVENTS[$event]['default'];
        } else {
            $groups = array_values(array_filter((array)($_POST['groups'] ?? []), 'is_string'));
            $add = is_string($_POST['add_perm'] ?? null) ? trim((string)$_POST['add_perm']) : '';
            if ($add !== '') {
                $groups[] = 'perm:' . $add;
            }
        }
        $r = wcc_notify_groups_save($pdo, $event, $groups, $actor);
        $notice = match (true) {
            $r['ok'] && $r['changed'] => ['ok', __('notify.page.saved', ['event' => $evLabel($event)])],
            $r['ok']                  => ['ok', __('notify.page.unchanged', ['event' => $evLabel($event)])],
            $r['error'] === 'empty'   => ['err', __('notify.page.err_empty', ['event' => $evLabel($event)])],
            default                   => ['err', __('notify.page.err_group', ['event' => $evLabel($event)])],
        };
    }
    $_SESSION['notify_notice'] = $notice;
    header('Location: ' . $self . ($event !== '' && isset(WCC_NOTIFY_EVENTS[$event]) ? '#ev-' . str_replace('.', '-', $event) : ''));
    exit;
}
$notice = $_SESSION['notify_notice'] ?? null;
unset($_SESSION['notify_notice']);

require_once __DIR__ . '/../rbac.php';
/* in the reader's language (wcc_perm_label), as Roles & permissions shows them - this page always named them in English */
$permLabel = static fn(string $k): string => wcc_perm_label($k);
$permsByGroup = [];
foreach (PERMISSION_LABELS as $k => $p) { $permsByGroup[(string)$p['group']][$k] = wcc_perm_label($k); }
ksort($permsByGroup);
$holders = [];
$holderCount = static function (string $perm) use (&$holders): int {
    return $holders[$perm] ??= count(wcc_notif_holders([$perm]));
};
$byModule = [];
foreach (WCC_NOTIFY_EVENTS as $ev => $e) { $byModule[$e['module']][$ev] = $e; }
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');

$page_title = __('notify.page.title');
$extra_css = [wcc_asset('/css/pcm.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <div>
            <h1><?= __e('notify.page.title') ?></h1>
            <p><?= __e('notify.page.intro') ?></p>
        </div>
    </header>

    <?php if (is_array($notice)): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status" id="notifyNotice"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <?php foreach ($byModule as $module => $events): ?>
    <section class="pcm-panel" aria-labelledby="notifyMod-<?= htmlspecialchars($module) ?>">
        <h2 id="notifyMod-<?= htmlspecialchars($module) ?>"><?= __e('notify.module.' . $module) ?> <span class="pcm-chip"><?= count($events) ?></span></h2>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack notify-table">
            <thead><tr>
                <th><?= __e('notify.page.col_event') ?></th>
                <th><?= __e('notify.page.col_who') ?></th>
                <th><?= __e('notify.page.col_reach') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($events as $ev => $e):
                $inForce = wcc_notify_groups($pdo, $ev);
                $a = $inForce; sort($a);
                $d = $e['default']; sort($d);
                $custom = $a !== $d;
                $permGroups = array_values(array_filter($inForce, static fn($g) => str_starts_with($g, 'perm:')));
                $byPerm = 0;
                foreach ($permGroups as $g) { $byPerm += $holderCount(substr($g, 5)); }
                $anchor = 'ev-' . str_replace('.', '-', $ev);
            ?>
                <tr id="<?= htmlspecialchars($anchor) ?>" data-event="<?= htmlspecialchars($ev) ?>">
                    <td data-label="<?= __e('notify.page.col_event') ?>">
                        <strong><?= htmlspecialchars($evLabel($ev)) ?></strong>
                        <br><span class="pcm-chip <?= $custom ? 'is-info' : '' ?>"><?= __e($custom ? 'notify.page.custom' : 'notify.page.default') ?></span>
                        <?php if ($e['must_reach']): ?> <span class="pcm-chip is-warn"><?= __e('notify.page.must_reach') ?></span><?php endif; ?>
                    </td>
                    <td data-label="<?= __e('notify.page.col_who') ?>">
                        <form method="POST" action="<?= $self ?>" class="notify-form">
                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="save_event">
                            <input type="hidden" name="event" value="<?= htmlspecialchars($ev) ?>">
                            <?php foreach ($e['groups'] as $g): ?>
                            <label class="check"><input type="checkbox" name="groups[]" value="<?= htmlspecialchars($g) ?>"<?= in_array($g, $inForce, true) ? ' checked' : '' ?>> <?= __e('notify.group.' . $g) ?></label>
                            <?php endforeach; ?>
                            <?php foreach ($permGroups as $g): $pk = substr($g, 5); ?>
                            <label class="check"><input type="checkbox" name="groups[]" value="<?= htmlspecialchars($g) ?>" checked> <?= __e('notify.page.by_perm', ['perm' => $permLabel($pk)]) ?></label>
                            <?php endforeach; ?>
                            <label class="notify-add"><span class="visually-hidden"><?= __e('notify.page.add_perm') ?></span>
                                <select name="add_perm">
                                    <option value=""><?= __e('notify.page.add_perm') ?></option>
                                    <?php foreach ($permsByGroup as $grp => $perms): ?>
                                    <optgroup label="<?= htmlspecialchars(wcc_perm_group((string)$grp)) ?>">
                                        <?php foreach ($perms as $pk => $pl): if (in_array('perm:' . $pk, $inForce, true)) { continue; } ?>
                                        <option value="<?= htmlspecialchars($pk) ?>"><?= htmlspecialchars($pl) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                    <?php endforeach; ?>
                                </select></label>
                            <div class="notify-actions">
                                <button type="submit" class="pill-btn pill-success"><?= __e('notify.page.save') ?></button>
                            </div>
                        </form>
                        <?php if ($custom): ?>
                        <form method="POST" action="<?= $self ?>" class="notify-form">
                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="reset_event">
                            <input type="hidden" name="event" value="<?= htmlspecialchars($ev) ?>">
                            <button type="submit" class="pill-btn"><?= __e('notify.page.reset') ?></button>
                        </form>
                        <?php endif; ?>
                    </td>
                    <td data-label="<?= __e('notify.page.col_reach') ?>" class="pcm-empty"><?= __e('notify.page.reach_hint', ['n' => (string)$byPerm]) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>
    <?php endforeach; ?>
</main>
</body>
</html>
