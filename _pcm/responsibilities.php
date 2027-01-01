<?php
/**
 * People & Competence - the responsibility matrix (RACI): who does the work (R), who answers for it (A - one
 * per scope), who is consulted (C) and who is kept informed (I), for each workshop, line, machine, machine
 * category, PPCL process and PM plan.
 *
 *   /_pcm/responsibilities.php                 every scope with assignments, and what is wrong with each today
 *   /_pcm/responsibilities.php?scope=T:REF     one scope: its assignments (ended ones too) and the form
 *   /_pcm/responsibilities.php?edit=N          that form, holding assignment N
 *   /_pcm/responsibilities.php?type=line       only one kind of scope
 *
 * Viewing: pcm.people.view or pcm.resp.manage. Changing: pcm.resp.manage. The rules are inc/pcm_resp.php.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('pcm.people.view') && !can('pcm.resp.manage')) { require_perm('pcm.resp.manage'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_resp.php';

$pdo     = get_wcc_db_connection();
$self    = (int)$_SESSION['user_id'];
$perms   = pcm_perms_of($pdo, $self);
$manager = !empty($perms['pcm.resp.manage']);
$options = pcm_resp_scope_options($pdo);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $back = '/_pcm/responsibilities.php';
    switch ((string)($_POST['action'] ?? '')) {
        case 'save':
            $r = pcm_resp_save($pdo, $self, $perms, $_POST);
            $msg = __('pcm.resp.saved');
            $back .= '?scope=' . rawurlencode((string)($_POST['scope'] ?? ''));
            break;
        case 'end':
        case 'remove':
            $r = pcm_resp_end($pdo, $self, $perms, (int)($_POST['resp_id'] ?? 0), $_POST['action'] === 'remove');
            $msg = __($_POST['action'] === 'remove' ? 'pcm.resp.removed' : 'pcm.resp.ended');
            $back .= '?scope=' . rawurlencode((string)($_POST['scope'] ?? ''));
            break;
        default:
            $r = ['ok' => false, 'error' => __('pcm.ladder.err_action')];
            $msg = '';
    }
    $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', $msg] : ['err', (string)($r['error'] ?? '')];
    header('Location: ' . $back);
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$type = isset($_GET['type']) && in_array($_GET['type'], PCM_RESP_SCOPES, true) ? (string)$_GET['type'] : '';
$matrix = pcm_resp_matrix($pdo, $type !== '' ? $type : null);
/* a scope key is "type:ref" */
$labelOf = static function (string $key) use ($options): string { [$t, $r] = array_pad(explode(':', $key, 2), 2, ''); return pcm_resp_scope_label($t, $r, $options); };
uksort($matrix, static fn($a, $b) => strnatcasecmp($labelOf((string)$a), $labelOf((string)$b)));

/* the scope being looked at (and the assignment being edited) */
$edit = null;
if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) {
    $st = $pdo->prepare('SELECT * FROM pcm_responsibilities WHERE resp_id = ?');
    $st->execute([(int)$_GET['edit']]);
    $edit = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
$focus = $edit ? $edit['scope_type'] . ':' . $edit['scope_ref'] : (string)($_GET['scope'] ?? '');
if ($focus !== '' && (!str_contains($focus, ':') || !isset($options[explode(':', $focus, 2)[0]][explode(':', $focus, 2)[1]]))) { $focus = ''; }
$focusRows = $focus !== '' ? pcm_resp_rows($pdo, ...explode(':', $focus, 2)) : [];

$skills = pcm_skills($pdo);
$people = $manager ? $pdo->query("SELECT user_id, COALESCE(NULLIF(TRIM(full_name), ''), username) AS name, username FROM users WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) : [];
$noA = count(array_filter($matrix, static fn($m) => $m['a'] === 0));
$noR = count(array_filter($matrix, static fn($m) => $m['r'] === 0));
$unq = array_sum(array_map(static fn($m) => count($m['unqualified']), $matrix));
$today = date('Y-m-d');

$page_title = __('pcm.page.raci');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');
$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$fmtD = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '';
/* a person in a cell: name, backup, and when the assignment is not in force today, its dates */
$chip = static function (array $r) use ($e, $fmtD, $today): string {
    $h = '<a href="/_pcm/person.php?id=' . (int)$r['user_id'] . '">' . $e($r['person']) . '</a>';
    if ((int)$r['is_backup'] === 1) { $h .= ' <span class="pcm-chip">' . __e('pcm.resp.backup') . '</span>'; }
    if ($r['valid_from'] !== null && (string)$r['valid_from'] > $today) { $h .= ' <span class="pcm-chip is-info">' . __e('pcm.resp.from', ['date' => $fmtD($r['valid_from'])]) . '</span>'; }
    elseif ($r['valid_to'] !== null) { $h .= ' <span class="pcm-empty">' . __e('pcm.resp.until', ['date' => $fmtD($r['valid_to'])]) . '</span>'; }
    return '<li>' . $h . '</li>';
};
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.page.raci') ?></h1>
        <p><?= __e('pcm.resp.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-ready" aria-label="<?= __e('pcm.resp.summary') ?>">
        <h2><?= __e('pcm.resp.summary') ?></h2>
        <span class="pcm-ready-item"><b><?= count($matrix) ?></b> <span><?= __e('pcm.resp.n_scopes') ?></span></span>
        <span class="pcm-ready-item<?= $noA ? ' is-due' : '' ?>"><b><?= $noA ?></b> <span><?= __e('pcm.resp.n_no_a') ?></span></span>
        <span class="pcm-ready-item<?= $noR ? ' is-due' : '' ?>"><b><?= $noR ?></b> <span><?= __e('pcm.resp.n_no_r') ?></span></span>
        <span class="pcm-ready-item<?= $unq ? ' is-due' : '' ?>"><b><?= $unq ?></b> <span><?= __e('pcm.resp.n_unqualified') ?></span></span>
    </section>

    <form method="GET" action="/_pcm/responsibilities.php" class="pcm-toolbar">
        <label><?= __e('pcm.resp.f_kind') ?>
            <select name="type">
                <option value=""><?= __e('pcm.resp.all_kinds') ?></option>
                <?php foreach (PCM_RESP_SCOPES as $t): ?><option value="<?= $t ?>"<?= $type === $t ? ' selected' : '' ?>><?= __e('pcm.resp.scope.' . $t) ?></option><?php endforeach; ?>
            </select></label>
        <button type="submit" class="pill-btn pill-info"><?= __e('pcm.matrix.apply') ?></button>
        <span class="grow"></span>
        <?php if ($manager): ?><a class="pill-btn pill-success" href="/_pcm/responsibilities.php?scope=#pcmRespForm">+ <?= __e('pcm.resp.add') ?></a><?php endif; ?>
    </form>

    <?php if ($focus !== '' || ($manager && isset($_GET['scope']))): ?>
    <section class="pcm-panel" id="pcmRespForm" aria-labelledby="pcmRespFocus">
        <h2 id="pcmRespFocus"><?= $focus !== '' ? $e($labelOf($focus)) : __e('pcm.resp.add') ?></h2>
        <?php if ($focusRows !== []): ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr><th><?= __e('pcm.ladder.person') ?></th><th><?= __e('pcm.resp.c_role') ?></th><th><?= __e('pcm.resp.c_dates') ?></th><th><?= __e('pcm.resp.c_note') ?></th><?php if ($manager): ?><th><span class="sr-only"><?= __e('pcm.resp.c_actions') ?></span></th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($focusRows as $r): $now = pcm_resp_current($r); ?>
                    <tr<?= $now ? '' : ' class="is-ended"' ?>>
                        <td data-label="<?= __e('pcm.ladder.person') ?>"><a href="/_pcm/person.php?id=<?= (int)$r['user_id'] ?>"><?= $e($r['person']) ?></a><?= $r['user_status'] !== 'active' ? ' <span class="pcm-chip is-err">' . __e('pcm.resp.inactive') . '</span>' : '' ?></td>
                        <td data-label="<?= __e('pcm.resp.c_role') ?>"><span class="pcm-raci is-<?= strtolower((string)$r['raci']) ?>"><?= $e($r['raci']) ?></span> <?= __e('pcm.resp.raci.' . strtolower((string)$r['raci'])) ?><?= (int)$r['is_backup'] === 1 ? ' · ' . __e('pcm.resp.backup') : '' ?></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.resp.c_dates') ?>"><?= $r['valid_from'] || $r['valid_to'] ? $e($fmtD($r['valid_from']) ?: '…') . ' – ' . $e($fmtD($r['valid_to']) ?: '…') : __e('pcm.resp.open_ended') ?><?= $now ? '' : ' <span class="pcm-chip">' . __e((string)$r['valid_from'] > $today ? 'pcm.resp.not_yet' : 'pcm.resp.ended_chip') . '</span>' ?></td>
                        <td data-label="<?= __e('pcm.resp.c_note') ?>" dir="auto"><?= $e($r['note'] ?? '') ?: '—' ?></td>
                        <?php if ($manager): ?>
                        <td><div class="pcm-row-actions">
                            <a class="pill-btn pill-sm" href="/_pcm/responsibilities.php?edit=<?= (int)$r['resp_id'] ?>#pcmRespForm"><?= __e('pcm.resp.edit') ?></a>
                            <form method="POST" action="/_pcm/responsibilities.php" class="pcm-inline-form">
                                <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="resp_id" value="<?= (int)$r['resp_id'] ?>">
                                <input type="hidden" name="scope" value="<?= $e($focus) ?>">
                                <?php if ($now && $r['valid_to'] === null): ?><button type="submit" name="action" value="end" class="pill-btn pill-sm"><?= __e('pcm.resp.end') ?></button><?php endif; ?>
                                <button type="submit" name="action" value="remove" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('pcm.resp.confirm_remove') ?>)"><?= __e('pcm.resp.remove') ?></button>
                            </form>
                        </div></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php elseif ($focus !== ''): ?>
            <p class="pcm-empty"><?= __e('pcm.resp.scope_empty') ?></p>
        <?php endif; ?>

        <?php if ($manager): ?>
        <h3 class="pcm-sub"><?= __e($edit ? 'pcm.resp.edit_title' : 'pcm.resp.add') ?></h3>
        <form method="POST" action="/_pcm/responsibilities.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="resp_id" value="<?= $edit ? (int)$edit['resp_id'] : 0 ?>">
            <?php if ($edit): ?>
                <input type="hidden" name="scope" value="<?= $e($focus) ?>">
            <?php else: ?>
            <label class="full"><?= __e('pcm.resp.f_scope') ?>
                <select name="scope" required>
                    <option value=""><?= __e('common.select') ?></option>
                    <?php foreach ($options as $t => $refs): if ($refs === []) { continue; } ?>
                        <optgroup label="<?= __e('pcm.resp.scope.' . $t) ?>">
                        <?php foreach ($refs as $ref => $label): $v = $t . ':' . $ref; ?>
                            <option value="<?= $e($v) ?>"<?= $focus === $v ? ' selected' : '' ?>><?= $e($label) ?></option>
                        <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <label><?= __e('pcm.ladder.person') ?>
                <select name="user_id" required>
                    <option value=""><?= __e('common.select') ?></option>
                    <?php foreach ($people as $p): ?><option value="<?= (int)$p['user_id'] ?>"<?= $edit && (int)$edit['user_id'] === (int)$p['user_id'] ? ' selected' : '' ?>><?= $e($p['name']) ?> (<?= $e($p['username']) ?>)</option><?php endforeach; ?>
                </select></label>
            <label><?= __e('pcm.resp.c_role') ?>
                <select name="raci" required>
                    <?php foreach (PCM_RACI as $x): ?><option value="<?= $x ?>"<?= ($edit['raci'] ?? 'R') === $x ? ' selected' : '' ?>><?= $x ?> — <?= __e('pcm.resp.raci.' . strtolower($x)) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('pcm.resp.f_from') ?><input type="date" name="valid_from" value="<?= $e($edit['valid_from'] ?? '') ?>"></label>
            <label><?= __e('pcm.resp.f_to') ?><input type="date" name="valid_to" value="<?= $e($edit['valid_to'] ?? '') ?>"></label>
            <label class="check"><input type="checkbox" name="is_backup" value="1"<?= !empty($edit['is_backup']) ? ' checked' : '' ?>> <?= __e('pcm.resp.f_backup') ?></label>
            <label class="full"><?= __e('pcm.resp.c_note') ?><input type="text" name="note" maxlength="255" dir="auto" value="<?= $e($edit['note'] ?? '') ?>"></label>
            <p class="full hint"><?= __e('pcm.resp.rules_hint') ?></p>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('pcm.resp.save') ?></button>
                <?php if ($edit): ?><a class="pill-btn" href="/_pcm/responsibilities.php?scope=<?= $e(rawurlencode($focus)) ?>#pcmRespForm"><?= __e('pcm.resp.cancel') ?></a><?php endif; ?>
            </div>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmRespMatrix">
        <h2 id="pcmRespMatrix"><?= __e('pcm.resp.matrix') ?> <span class="pcm-chip"><?= count($matrix) ?></span></h2>
        <?php if ($matrix === []): ?>
            <p class="pcm-empty"><?= __e($manager ? 'pcm.resp.empty_manager' : 'pcm.resp.empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack pcm-raci-table">
                <thead><tr><th><?= __e('pcm.resp.c_scope') ?></th>
                    <?php foreach (PCM_RACI as $x): ?><th><span class="pcm-raci is-<?= strtolower($x) ?>"><?= $x ?></span> <?= __e('pcm.resp.raci.' . strtolower($x)) ?></th><?php endforeach; ?>
                    <th><?= __e('pcm.resp.c_checks') ?></th></tr></thead>
                <tbody>
                <?php foreach ($matrix as $k => $m):
                    $by = array_fill_keys(PCM_RACI, []);
                    foreach ($m['rows'] as $r) { if ($r['user_status'] === 'active' && ($r['valid_to'] === null || (string)$r['valid_to'] >= $today)) { $by[$r['raci']][] = $r; } } ?>
                    <tr>
                        <td data-label="<?= __e('pcm.resp.c_scope') ?>"><a href="/_pcm/responsibilities.php?scope=<?= $e(rawurlencode($k)) ?>#pcmRespForm"><?= $e(pcm_resp_scope_label($m['type'], $m['ref'], $options)) ?></a></td>
                        <?php foreach (PCM_RACI as $x): ?>
                            <td data-label="<?= __e('pcm.resp.raci.' . strtolower($x)) ?>"><?php if ($by[$x] === []): ?>—<?php else: ?><ul class="pcm-raci-people"><?= implode('', array_map($chip, $by[$x])) ?></ul><?php endif; ?></td>
                        <?php endforeach; ?>
                        <td data-label="<?= __e('pcm.resp.c_checks') ?>"><div class="pcm-raci-checks">
                            <?php if ($m['a'] === 0): ?><span class="pcm-chip is-err"><?= __e('pcm.resp.chk_no_a') ?></span><?php endif; ?>
                            <?php if ($m['r'] === 0): ?><span class="pcm-chip is-warn"><?= __e('pcm.resp.chk_no_r') ?></span><?php endif; ?>
                            <?php foreach ($m['unqualified'] as $uid => $sids):
                                $who = '';
                                foreach ($m['rows'] as $r) { if ((int)$r['user_id'] === $uid) { $who = (string)$r['person']; break; } } ?>
                                <span class="pcm-chip is-warn" title="<?= $e(implode(', ', array_map(static fn($s) => (string)($skills[$s]['name'] ?? '#' . $s), $sids))) ?>"><?= __e('pcm.resp.chk_unqualified', ['name' => $who, 'skills' => implode(', ', array_map(static fn($s) => (string)($skills[$s]['name'] ?? '#' . $s), $sids))]) ?></span>
                            <?php endforeach; ?>
                            <?php if ($m['a'] > 0 && $m['r'] > 0 && $m['unqualified'] === []): ?><span class="pcm-chip is-ok"><?= __e('pcm.resp.chk_ok') ?></span><?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
