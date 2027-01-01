<?php
/**
 * People & Competence - the proficiency ladder: hours of real work, in total and per skill.
 *
 *   /_pcm/ladder.php           your own ladder
 *   /_pcm/ladder.php?id=N      someone else's: pcm.people.view or manage_users (the person-record rule)
 *
 * Every figure comes from inc/pcm_experience.php, on the KPI engine's labour. Holders of pcm.people.view
 * also see the team and the work the ladder could not count; pcm.skills.manage sets the tier thresholds
 * and can rebuild everyone now.
 *
 * Viewing a ladder that was last counted before today re-counts that one person first (a single person's
 * work, cheap): hours stay current through the close hooks, but "the last 12 months" moves with the
 * calendar even for someone who logged nothing new.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_skills.php';
require_once __DIR__ . '/../inc/pcm_experience.php';
require_once __DIR__ . '/../inc/csrf.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$id   = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : $self;
$canTeam   = can('pcm.people.view') || can('manage_users');
$canManage = can('pcm.skills.manage');
if ($id !== $self && !$canTeam) {
    require_perm('pcm.people.view');   /* the standard 403 for this user, who lacks it */
}
$back = '/_pcm/ladder.php' . ($id !== $self ? '?id=' . $id : '');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'thresholds' && $canManage) {
        $err = pcm_ladder_save_hours($pdo, [$_POST['h1'] ?? '', $_POST['h2'] ?? '', $_POST['h3'] ?? '', $_POST['h4'] ?? '', $_POST['h5'] ?? ''], $self);
        $_SESSION['pcm_notice'] = $err === null ? ['ok', __('pcm.ladder.saved')] : ['err', $err];
    } elseif ($action === 'rebuild' && $canManage) {
        $r = pcm_experience_refresh($pdo, null, true);
        $_SESSION['pcm_notice'] = ['ok', __('pcm.ladder.rebuilt', ['people' => $r['people'], 'rows' => $r['rows'], 'raised' => $r['raised']])];
    } else {
        $_SESSION['pcm_notice'] = ['err', __('pcm.ladder.err_action')];
    }
    header('Location: ' . $back);
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$st = $pdo->prepare("SELECT user_id, username, COALESCE(NULLIF(TRIM(full_name), ''), username) AS name FROM users WHERE user_id = ?");
$st->execute([$id]);
$person = $st->fetch(PDO::FETCH_ASSOC);
if (!$person) {
    wcc_user_error(__('pcm.person.not_found'), '', 404);
}

$rows = pcm_experience_of($pdo, $id);
$counted = $rows === [] ? '' : min(array_map(static fn($r) => (string)$r['computed_at'], $rows));
if ($counted === '' || $counted < date('Y-m-d 00:00:00')) {
    try {
        pcm_experience_refresh($pdo, [$id]);
        $rows = pcm_experience_of($pdo, $id);
    } catch (Throwable $e) {
        error_log('[WCC pcm ladder] refresh of user ' . $id . ' failed: ' . $e->getMessage());
    }
}
$hours  = pcm_ladder_hours($pdo);
$career = $rows[0] ?? null;
$skills = pcm_skills($pdo);
$ctx    = pcm_context_options($pdo);
$today  = date('Y-m-d');

$levels = [];
$ps = $pdo->prepare('SELECT skill_id, level, valid_until, requested_level FROM pcm_person_skills WHERE user_id = ?');
$ps->execute([$id]);
foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $r) { $levels[(int)$r['skill_id']] = $r; }

$bySkill = [];
foreach ($rows as $sid => $r) {
    if ($sid === 0 || !isset($skills[$sid]) || ((int)$r['minutes'] === 0 && (int)$r['estimated_minutes'] === 0)) { continue; }
    $bySkill[$sid] = $r + ['standing' => pcm_ladder_standing((int)$r['minutes'], $hours),
                           'status' => pcm_ladder_status((int)$r['minutes'], $levels[$sid] ?? null, $hours, $today)];
}
uasort($bySkill, static fn($a, $b) => [$b['standing']['tier'], (int)$b['minutes']] <=> [$a['standing']['tier'], (int)$a['minutes']]);

/* the team: everyone with credited work, most hours first */
$team = [];
$teamCap = 200;
$q = trim((string)($_GET['q'] ?? ''));
if ($canTeam) {
    $sql = "SELECT e.user_id, e.minutes, e.recent_minutes, e.actions, e.last_activity,
                   COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS name
              FROM pcm_experience e JOIN users u ON u.user_id = e.user_id
             WHERE e.skill_id = 0 AND (e.minutes > 0 OR e.estimated_minutes > 0)";
    $args = [];
    if ($q !== '') {
        $sql .= ' AND (u.full_name LIKE ? OR u.username LIKE ? OR u.badge_number LIKE ?)';
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $args = [$like, $like, $like];
    }
    $st = $pdo->prepare($sql . ' ORDER BY e.minutes DESC, name LIMIT ' . ($teamCap + 1));
    $st->execute($args);
    $team = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($team !== []) {
        $ids = array_map(static fn($r) => (int)$r['user_id'], array_slice($team, 0, $teamCap));
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $sk  = $pdo->prepare("SELECT e.user_id, e.skill_id, e.minutes, ps.level, ps.valid_until, ps.requested_level
                                FROM pcm_experience e JOIN pcm_skills s ON s.skill_id = e.skill_id AND s.active = 1
                           LEFT JOIN pcm_person_skills ps ON ps.user_id = e.user_id AND ps.skill_id = e.skill_id
                               WHERE e.skill_id > 0 AND e.minutes > 0 AND e.user_id IN ($in)");
        $sk->execute($ids);
        $agg = [];
        foreach ($sk->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $u = (int)$r['user_id'];
            $agg[$u]['skills'] = ($agg[$u]['skills'] ?? 0) + 1;
            if (pcm_ladder_status((int)$r['minutes'], $r, $hours, $today) === 'ready') { $agg[$u]['ready'] = ($agg[$u]['ready'] ?? 0) + 1; }
        }
        foreach ($team as &$t) { $t += ['skills' => $agg[(int)$t['user_id']]['skills'] ?? 0, 'ready' => $agg[(int)$t['user_id']]['ready'] ?? 0]; }
        unset($t);
    }
}
$rebuild = $canTeam ? pcm_experience_last_rebuild($pdo) : null;

$page_title = $id === $self ? __('pcm.page.ladder') : __('pcm.ladder.viewing', ['name' => (string)$person['name']]);
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';

$hm = static fn($m): string => pcm_ladder_hm((int)$m);
$fmtDate = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '—';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= htmlspecialchars($page_title) ?></h1>
        <p><?= __e('pcm.ladder.intro') ?></p>
        <?php if ($id !== $self): ?>
            <p><a href="/_pcm/person.php?id=<?= (int)$id ?>"><?= htmlspecialchars((string)$person['name']) ?></a> · <a href="/_pcm/ladder.php"><?= __e('pcm.ladder.back_mine') ?></a></p>
        <?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmLadderCareer">
        <h2 id="pcmLadderCareer"><?= __e('pcm.ladder.career') ?></h2>
        <?php if ($career === null || ((int)$career['minutes'] === 0 && (int)$career['estimated_minutes'] === 0)): ?>
            <p class="pcm-empty"><?= __e('pcm.ladder.no_hours') ?></p>
        <?php else: $cs = pcm_ladder_standing((int)$career['minutes'], $hours); ?>
            <div class="pcm-ladder-career">
                <div class="pcm-ladder-badge">
                    <?= pcm_ladder_badge($cs['tier']) ?>
                    <p class="pcm-ladder-blurb"><?= htmlspecialchars(pcm_ladder_tier_blurb($cs['tier'])) ?></p>
                    <div><?= pcm_ladder_meter($cs) ?></div>
                </div>
                <dl class="pcm-facts">
                    <dt><?= __e('pcm.ladder.hours') ?></dt><dd class="pcm-num"><?= htmlspecialchars($hm($career['minutes'])) ?></dd>
                    <dt><?= __e('pcm.ladder.recent_asof', ['date' => $fmtDate((string)$career['computed_at'])]) ?></dt><dd class="pcm-num"><?= htmlspecialchars($hm($career['recent_minutes'])) ?></dd>
                    <dt><?= __e('pcm.ladder.actions') ?></dt><dd class="pcm-num"><?= (int)$career['actions'] ?></dd>
                    <dt><?= __e('pcm.ladder.last_activity') ?></dt><dd><?= htmlspecialchars($fmtDate($career['last_activity'])) ?></dd>
                    <?php if ((int)$career['estimated_minutes'] > 0): ?>
                    <dt><?= __e('pcm.ladder.estimated') ?></dt><dd><span class="pcm-num"><?= htmlspecialchars($hm($career['estimated_minutes'])) ?></span> <span class="pcm-empty">— <?= __e('pcm.ladder.estimated_hint') ?></span></dd>
                    <?php endif; ?>
                </dl>
            </div>
            <?php if ((int)$career['unmapped_minutes'] > 0): ?>
                <p class="pcm-empty"><?= __e('pcm.ladder.unmapped', ['hours' => $hm($career['unmapped_minutes'])]) ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmLadderSkills">
        <h2 id="pcmLadderSkills"><?= __e('pcm.ladder.by_skill') ?></h2>
        <?php if ($bySkill === []): ?>
            <p class="pcm-empty"><?= __e('pcm.ladder.no_skills') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-ladder-table">
                <thead><tr>
                    <th><?= __e('pcm.ladder.skill') ?></th>
                    <th><?= __e('pcm.ladder.tier_col') ?></th>
                    <th><?= __e('pcm.ladder.hours') ?></th>
                    <th><?= __e('pcm.ladder.recent') ?></th>
                    <th><?= __e('pcm.ladder.progress') ?></th>
                    <th><?= __e('pcm.ladder.validated') ?></th>
                    <th><?= __e('pcm.ladder.status') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($bySkill as $sid => $r):
                    $s = $skills[$sid];
                    $lv = $levels[$sid] ?? null;
                    $lvl = $lv === null ? 0 : (int)$lv['level'];
                    $lapsed = $lv !== null && $lvl > 0 && $lv['valid_until'] !== null && (string)$lv['valid_until'] < $today; ?>
                    <tr>
                        <td><?= htmlspecialchars((string)$s['name']) ?><br><span class="pcm-empty"><?= htmlspecialchars(pcm_context_label($s, $ctx)) ?></span></td>
                        <td><?= pcm_ladder_badge($r['standing']['tier']) ?></td>
                        <td><span class="pcm-num"><?= htmlspecialchars($hm($r['minutes'])) ?></span>
                            <?php if ((int)$r['estimated_minutes'] > 0): ?><br><span class="pcm-empty"><?= __e('pcm.ladder.estimated') ?>: <?= htmlspecialchars($hm($r['estimated_minutes'])) ?></span><?php endif; ?></td>
                        <td class="pcm-num"><?= htmlspecialchars($hm($r['recent_minutes'])) ?></td>
                        <td><?= pcm_ladder_meter($r['standing']) ?></td>
                        <td><?= pcm_level_glyph($lvl, $lv !== null && $lv['requested_level'] !== null, $lapsed) ?> <?= htmlspecialchars(pcm_level_name($lvl)) ?>
                            <?php if ($lapsed): ?> <span class="pcm-chip is-warn"><?= __e('pcm.person.lapsed') ?></span><?php endif; ?></td>
                        <td><?php if ($r['status'] === 'ready'): ?>
                                <span class="pcm-chip is-ok"><?= __e('pcm.ladder.st_ready') ?></span>
                                <?php if ($id === $self): ?><br><a href="/_pcm/person.php#pcmPersonSkills"><?= __e('pcm.ladder.ask') ?></a>
                                <?php elseif (can('pcm.skills.assess')): ?><br><a href="/_pcm/matrix.php?show=all&amp;q=<?= rawurlencode((string)$person['username']) ?>"><?= __e('pcm.person.assess_in_matrix') ?></a><?php endif; ?>
                            <?php elseif ($r['status'] === 'request'): ?>
                                <span class="pcm-chip is-warn"><?= __e('pcm.ladder.st_request') ?></span>
                            <?php else: ?>—<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($canTeam): ?>
    <section class="pcm-panel" aria-labelledby="pcmLadderTeam">
        <h2 id="pcmLadderTeam"><?= __e('pcm.ladder.team') ?></h2>
        <p class="pcm-empty"><?= __e('pcm.ladder.team_intro') ?></p>
        <form method="GET" action="/_pcm/ladder.php" class="pcm-toolbar">
            <?php if ($id !== $self): ?><input type="hidden" name="id" value="<?= (int)$id ?>"><?php endif; ?>
            <input type="search" name="q" value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= __e('pcm.ladder.search') ?>" aria-label="<?= __e('pcm.ladder.search') ?>">
            <button type="submit" class="pill-btn pill-info"><?= __e('pcm.matrix.apply') ?></button>
        </form>
        <?php if ($team === []): ?>
            <p class="pcm-empty"><?= __e('pcm.ladder.no_team') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table">
                <thead><tr>
                    <th><?= __e('pcm.ladder.person') ?></th>
                    <th><?= __e('pcm.ladder.tier_col') ?></th>
                    <th><?= __e('pcm.ladder.hours') ?></th>
                    <th><?= __e('pcm.ladder.recent') ?></th>
                    <th><?= __e('pcm.ladder.skills_count') ?></th>
                    <th><?= __e('pcm.ladder.ready_count') ?></th>
                    <th><?= __e('pcm.ladder.last_activity') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach (array_slice($team, 0, $teamCap) as $t): ?>
                    <tr<?= (int)$t['user_id'] === $id ? ' class="is-current"' : '' ?>>
                        <td><a href="/_pcm/ladder.php?id=<?= (int)$t['user_id'] ?>"><?= htmlspecialchars((string)$t['name']) ?></a></td>
                        <td><?= pcm_ladder_badge(pcm_ladder_tier((int)$t['minutes'], $hours)) ?></td>
                        <td class="pcm-num"><?= htmlspecialchars($hm($t['minutes'])) ?></td>
                        <td class="pcm-num"><?= htmlspecialchars($hm($t['recent_minutes'])) ?></td>
                        <td class="pcm-num"><?= (int)$t['skills'] ?></td>
                        <td><?= (int)$t['ready'] > 0 ? '<span class="pcm-chip is-ok">' . (int)$t['ready'] . '</span>' : '—' ?></td>
                        <td><?= htmlspecialchars($fmtDate($t['last_activity'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($team) > $teamCap): ?><p class="pcm-empty"><?= __e('pcm.ladder.team_more', ['n' => $teamCap]) ?></p><?php endif; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmLadderHow">
        <details class="pcm-how">
            <summary><h2 id="pcmLadderHow"><?= __e('pcm.ladder.how') ?></h2></summary>
            <div class="pcm-table-wrap">
                <table class="data-table pcm-table">
                    <thead><tr>
                        <th><?= __e('pcm.ladder.tier_col') ?></th>
                        <th><?= __e('pcm.ladder.hours') ?></th>
                        <th><?= __e('pcm.ladder.suggests') ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach (PCM_LADDER_TIERS as $t => $key): ?>
                        <tr>
                            <td><?= pcm_ladder_badge($t) ?><br><span class="pcm-empty"><?= htmlspecialchars(pcm_ladder_tier_blurb($t)) ?></span></td>
                            <td class="pcm-num"><?= $t === 0 ? __e('pcm.ladder.under_hours', ['hours' => $hours[0]]) : __e('pcm.ladder.from_hours', ['hours' => $hours[$t - 1]]) ?></td>
                            <td><?= pcm_level_glyph(PCM_LADDER_SUGGESTS[$t]) ?> <?= htmlspecialchars(pcm_level_name(PCM_LADDER_SUGGESTS[$t])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <ul class="pcm-rules">
                <li><?= __e('pcm.ladder.rule_counts') ?></li>
                <li><?= __e('pcm.ladder.rule_not') ?></li>
                <li><?= __e('pcm.ladder.rule_skill') ?></li>
                <li><?= __e('pcm.ladder.rule_level') ?></li>
            </ul>
        </details>
    </section>

    <?php if ($canTeam): ?>
    <section class="pcm-panel" aria-labelledby="pcmLadderQuality">
        <h2 id="pcmLadderQuality"><?= __e('pcm.ladder.quality') ?></h2>
        <?php if ($rebuild === null): ?>
            <p class="pcm-empty"><?= __e('pcm.ladder.quality_never') ?></p>
        <?php else: ?>
            <p class="pcm-empty"><?= __e('pcm.ladder.quality_at', ['at' => wcc_date('j M Y, H:i', (int)strtotime((string)$rebuild['at']))]) ?></p>
            <dl class="pcm-facts">
                <dt><?= __e('pcm.ladder.q_reversed') ?></dt><dd class="pcm-num"><?= (int)$rebuild['reversed'] ?></dd>
                <dt><?= __e('pcm.ladder.q_unusable') ?></dt><dd class="pcm-num"><?= (int)$rebuild['unusable'] ?></dd>
                <dt><?= __e('pcm.ladder.q_unattributed') ?></dt><dd class="pcm-num"><?= (int)$rebuild['unattributed'] ?></dd>
            </dl>
            <p class="pcm-empty"><?= __e('pcm.ladder.q_hint') ?></p>
        <?php endif; ?>
        <?php if ($canManage): ?>
            <form method="POST" action="<?= htmlspecialchars($back, ENT_QUOTES, 'UTF-8') ?>" class="pcm-toolbar">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="rebuild">
                <button type="submit" class="pill-btn pill-info"><?= __e('pcm.ladder.rebuild') ?></button>
                <span class="pcm-empty grow"><?= __e('pcm.ladder.rebuild_hint') ?></span>
            </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canManage): ?>
    <section class="pcm-panel" aria-labelledby="pcmLadderThresholds">
        <h2 id="pcmLadderThresholds"><?= __e('pcm.ladder.thresholds') ?></h2>
        <form method="POST" action="<?= htmlspecialchars($back, ENT_QUOTES, 'UTF-8') ?>" class="pcm-form pcm-thresholds">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="thresholds">
            <p class="hint full"><?= __e('pcm.ladder.thresholds_hint') ?></p>
            <?php foreach ($hours as $i => $h): ?>
                <label><?= pcm_ladder_badge($i + 1) ?> <?= __e('pcm.ladder.reach', ['tier' => pcm_ladder_tier_name($i + 1)]) ?>
                    <input type="number" name="h<?= $i + 1 ?>" value="<?= (int)$h ?>" min="1" max="100000" step="1" required></label>
            <?php endforeach; ?>
            <div class="full"><button type="submit" class="pill-btn pill-info"><?= __e('pcm.ladder.save') ?></button></div>
        </form>
    </section>
    <?php endif; ?>
</main>
</body>
</html>
