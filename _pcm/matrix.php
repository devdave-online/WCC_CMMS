<?php
/**
 * People & Competence - the skills matrix: people x skills, each cell a validated level.
 *
 * Who sees it: pcm.people.view (everyone's levels) or pcm.skills.assess.
 * Who changes a cell: an assessor (pcm.skills.assess, any level) or a trainer on THAT skill (up to 3) -
 * never on their own row. The rule is pcm_assess_rule(); this page only decides which cells to offer,
 * and the server decides again on every write.
 *
 *   GET  ?cat=  ?ws=  ?dept=  ?q=  ?show=holders|all|requests   filters (default: people holding a level)
 *   POST (JSON) {action: assess|reject, user, skill, level, note} -> {ok, error?}
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../inc/pcm.php';
/* a trainer may open it too, to qualify people on the skills they train - and sees only those columns */
$trainerOnly = !can('pcm.people.view') && !can('pcm.skills.assess');
if ($trainerOnly && !pcm_is_trainer()) {
    require_perm('pcm.people.view');
}
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_skills.php';
require_once __DIR__ . '/../inc/pcm_experience.php';
require_once __DIR__ . '/../inc/pcm_credentials.php';

$pdo   = get_wcc_db_connection();
$actor = (int)$_SESSION['user_id'];

/* ------------------------------------------------------------------ writes (JSON) */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json');
    $body = json_decode((string)file_get_contents('php://input'), true);
    $body = is_array($body) ? $body : [];
    wcc_csrf_require_json(isset($body['csrf']) ? (string)$body['csrf'] : null);
    $act   = (string)($body['action'] ?? '');
    $user  = (int)($body['user'] ?? 0);
    $skill = (int)($body['skill'] ?? 0);
    $note  = isset($body['note']) ? (string)$body['note'] : null;
    if ($act === 'assess') {
        $r = pcm_assess($pdo, $actor, $user, $skill, (int)($body['level'] ?? -1), $note);
    } elseif ($act === 'reject') {
        $r = pcm_reject_request($pdo, $actor, $user, $skill, $note);
    } else {
        $r = ['ok' => false, 'error' => __('pcm.matrix.err_action')];
    }
    if (!$r['ok']) { http_response_code(422); }
    echo json_encode(['ok' => (bool)$r['ok'], 'error' => $r['error'] ?? null], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ------------------------------------------------------------------ filters */
$cat  = trim((string)($_GET['cat'] ?? ''));
$ws   = isset($_GET['ws']) && ctype_digit((string)$_GET['ws']) ? (int)$_GET['ws'] : 0;
$dept = trim((string)($_GET['dept'] ?? ''));
$show = in_array($_GET['show'] ?? '', ['all', 'requests'], true) ? (string)$_GET['show'] : 'holders';
$pg   = wcc_page_params(50);

$allSkills = pcm_skills($pdo);
$skills = $cat === '' ? $allSkills : array_filter($allSkills, static fn($s) => (string)$s['category'] === $cat);
if ($trainerOnly) {
    $trains = $pdo->prepare('SELECT skill_id FROM pcm_person_skills WHERE user_id = ? AND level = ' . PCM_LEVEL_MAX);
    $trains->execute([$actor]);
    $trainSet = array_flip(array_map('intval', $trains->fetchAll(PDO::FETCH_COLUMN)));
    $skills = array_filter($skills, static fn($s) => isset($trainSet[(int)$s['skill_id']]), ARRAY_FILTER_USE_BOTH);
}
$skillIds = array_keys($skills);
$categories = array_values(array_unique(array_filter(array_map(static fn($s) => (string)$s['category'], $allSkills))));
sort($categories);
$workshops = $pdo->query('SELECT workshop_id, name FROM workshops ORDER BY display_order, name')->fetchAll(PDO::FETCH_KEY_PAIR);
$departments = $pdo->query("SELECT DISTINCT department FROM users WHERE status = 'active' AND department IS NOT NULL AND department <> '' ORDER BY department")->fetchAll(PDO::FETCH_COLUMN);

$where = ["u.status = 'active'"];
$bind = [];
if ($ws > 0)      { $where[] = 'u.workshop_id = ?'; $bind[] = $ws; }
if ($dept !== '') { $where[] = 'u.department = ?';  $bind[] = $dept; }
if ($pg['q'] !== '') {
    $where[] = '(u.username LIKE ? OR u.full_name LIKE ? OR u.badge_number LIKE ?)';
    $like = '%' . $pg['q'] . '%';
    array_push($bind, $like, $like, $like);
}
if ($show !== 'all' && $skillIds !== []) {
    $in = implode(',', array_map('intval', $skillIds));
    $where[] = $show === 'requests'
        ? "EXISTS (SELECT 1 FROM pcm_person_skills ps WHERE ps.user_id = u.user_id AND ps.skill_id IN ($in) AND ps.requested_level IS NOT NULL)"
        : "EXISTS (SELECT 1 FROM pcm_person_skills ps WHERE ps.user_id = u.user_id AND ps.skill_id IN ($in) AND (ps.level > 0 OR ps.requested_level IS NOT NULL))";
}
$sqlWhere = ' WHERE ' . implode(' AND ', $where);
$cnt = $pdo->prepare('SELECT COUNT(*) FROM users u' . $sqlWhere);
$cnt->execute($bind);
$total = (int)$cnt->fetchColumn();
$people = [];
if ($skillIds !== []) {
    $st = $pdo->prepare('SELECT u.user_id, u.username, u.full_name, u.department FROM users u' . $sqlWhere
                      . ' ORDER BY COALESCE(NULLIF(u.full_name, \'\'), u.username)' . wcc_limit_clause($pg));
    $st->execute($bind);
    $people = $st->fetchAll(PDO::FETCH_ASSOC);
}

/* the cells */
$cells = [];
$uIn = $sIn = '';
if ($people !== [] && $skillIds !== []) {
    $uIn = implode(',', array_map(static fn($p) => (int)$p['user_id'], $people));
    $sIn = implode(',', array_map('intval', $skillIds));
    foreach ($pdo->query("SELECT * FROM pcm_person_skills WHERE user_id IN ($uIn) AND skill_id IN ($sIn)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cells[(int)$c['user_id']][(int)$c['skill_id']] = $c;
    }
}
/* the ladder behind each cell: hours of real work on that skill (inc/pcm_experience.php) */
$ladder = [];
$ladderHours = pcm_ladder_hours($pdo);
if ($people !== [] && $skillIds !== []) {
    foreach ($pdo->query("SELECT user_id, skill_id, minutes FROM pcm_experience WHERE minutes > 0 AND user_id IN ($uIn) AND skill_id IN ($sIn)")->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $ladder[(int)$e['user_id']][(int)$e['skill_id']] = (int)$e['minutes'];
    }
}
$requestsWaiting = (int)$pdo->query("SELECT COUNT(*) FROM pcm_person_skills ps JOIN users u ON u.user_id = ps.user_id AND u.status = 'active'
                                     JOIN pcm_skills s ON s.skill_id = ps.skill_id AND s.active = 1 WHERE ps.requested_level IS NOT NULL")->fetchColumn();

/* which skills may I assess, and up to which level */
$isAssessor = can('pcm.skills.assess');
$myTrainer = [];
foreach ($pdo->query('SELECT skill_id FROM pcm_person_skills WHERE user_id = ' . $actor . ' AND level = ' . PCM_LEVEL_MAX)->fetchAll(PDO::FETCH_COLUMN) as $sid) {
    $myTrainer[(int)$sid] = true;
}
$maxFor = static fn(int $sid): int => $isAssessor ? PCM_LEVEL_MAX : (isset($myTrainer[$sid]) ? PCM_LEVEL_MAX - 1 : -1);
$coverage = pcm_coverage($pdo);
$credTypeNames = array_map(static fn($t) => (string)$t['name'], pcm_cred_types($pdo, true));
$today = date('Y-m-d');

$page_title = __('pcm.page.matrix');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$personName = static fn(array $p): string => trim((string)$p['full_name']) !== '' ? (string)$p['full_name'] : (string)$p['username'];
?>
<main class="dashboard-container pcm-wrap pcm-wide">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('pcm.page.matrix') ?></h1>
            <p><?= __e('pcm.matrix.intro') ?></p>
        </div>
        <?php if ($requestsWaiting > 0 && ($isAssessor || $myTrainer)): ?>
            <a class="pill-btn pill-warning" href="/_pcm/matrix.php?show=requests"><?= htmlspecialchars(__n('pcm.matrix.requests_waiting', $requestsWaiting)) ?></a>
        <?php endif; ?>
        <?php if (can('pcm.people.view')): ?><a class="pill-btn" href="/_pcm/export.php?what=matrix">⬇ <?= __e('pcm.export.download') ?></a><?php endif; ?>
    </header>

    <form method="GET" action="/_pcm/matrix.php" class="pcm-toolbar" role="search">
        <input type="search" name="q" value="<?= htmlspecialchars((string)$pg['q'], ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= __e('pcm.matrix.search') ?>" aria-label="<?= __e('pcm.matrix.search') ?>">
        <select name="cat" aria-label="<?= __e('pcm.matrix.f_category') ?>">
            <option value=""><?= __e('pcm.matrix.all_categories') ?></option>
            <?php foreach ($categories as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>"<?= $c === $cat ? ' selected' : '' ?>><?= htmlspecialchars($c) ?></option><?php endforeach; ?>
        </select>
        <select name="ws" aria-label="<?= __e('pcm.matrix.f_workshop') ?>">
            <option value=""><?= __e('pcm.matrix.all_workshops') ?></option>
            <?php foreach ($workshops as $id => $n): ?><option value="<?= (int)$id ?>"<?= (int)$id === $ws ? ' selected' : '' ?>><?= htmlspecialchars((string)$n) ?></option><?php endforeach; ?>
        </select>
        <select name="dept" aria-label="<?= __e('pcm.matrix.f_department') ?>">
            <option value=""><?= __e('pcm.matrix.all_departments') ?></option>
            <?php foreach ($departments as $d): ?><option value="<?= htmlspecialchars((string)$d, ENT_QUOTES, 'UTF-8') ?>"<?= (string)$d === $dept ? ' selected' : '' ?>><?= htmlspecialchars((string)$d) ?></option><?php endforeach; ?>
        </select>
        <select name="show" aria-label="<?= __e('pcm.matrix.f_show') ?>">
            <option value="holders"<?= $show === 'holders' ? ' selected' : '' ?>><?= __e('pcm.matrix.show_holders') ?></option>
            <option value="all"<?= $show === 'all' ? ' selected' : '' ?>><?= __e('pcm.matrix.show_all') ?></option>
            <option value="requests"<?= $show === 'requests' ? ' selected' : '' ?>><?= __e('pcm.matrix.show_requests') ?></option>
        </select>
        <button type="submit" class="pill-btn pill-info"><?= __e('pcm.matrix.apply') ?></button>
    </form>

    <?php if ($allSkills === []): ?>
        <section class="pcm-panel"><p class="pcm-empty"><?= __e('pcm.matrix.no_skills') ?>
            <?php if (can('pcm.skills.manage')): ?> <a href="/_pcm/skills.php?new=1"><?= __e('pcm.skills.new') ?></a><?php endif; ?></p></section>
    <?php elseif ($people === []): ?>
        <section class="pcm-panel"><p class="pcm-empty"><?= __e($show === 'holders' ? 'pcm.matrix.nobody_yet' : 'pcm.matrix.nobody') ?></p>
            <?php if ($show === 'holders'): ?><p><a href="/_pcm/matrix.php?show=all<?= $cat !== '' ? '&amp;cat=' . rawurlencode($cat) : '' ?>"><?= __e('pcm.matrix.show_all') ?></a></p><?php endif; ?></section>
    <?php else: ?>
    <?= wcc_pager_html($pg, $total, 'people') ?>
    <div class="pcm-matrix-wrap">
        <table class="pcm-matrix">
            <thead><tr>
                <th class="pcm-person" scope="col"><?= __e('pcm.matrix.person') ?></th>
                <?php foreach ($skills as $sid => $s): ?>
                    <th scope="col" title="<?= htmlspecialchars((string)$s['name'] . ' — ' . pcm_level_name((int)$s['target_level']) . ' +', ENT_QUOTES, 'UTF-8') ?>">
                        <div class="pcm-skill-h<?= (int)$s['critical'] === 1 ? ' is-critical' : '' ?>"><?= htmlspecialchars((string)$s['name']) ?></div></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($people as $p): $pid = (int)$p['user_id']; ?>
                <tr>
                    <th class="pcm-person" scope="row"><a href="/_pcm/person.php?id=<?= $pid ?>"><?= htmlspecialchars($personName($p)) ?></a></th>
                    <?php foreach ($skills as $sid => $s):
                        $c = $cells[$pid][$sid] ?? null;
                        $lvl = $c ? (int)$c['level'] : 0;
                        $req = $c && $c['requested_level'] !== null;
                        $lapsed = $c && $lvl > 0 && $c['valid_until'] !== null && $c['valid_until'] < $today;
                        $max = $maxFor($sid);
                        $glyph = pcm_level_glyph($lvl, $req, $lapsed);
                        $mins = $ladder[$pid][$sid] ?? 0;
                        $ready = $mins > 0 && pcm_ladder_status($mins, $c, $ladderHours, $today) === 'ready';
                        $tip = $mins > 0 ? __('pcm.ladder.matrix_tip', ['hours' => pcm_ladder_hm($mins), 'tier' => pcm_ladder_tier_name(pcm_ladder_tier($mins, $ladderHours))])
                                         . ($ready ? ' · ' . __('pcm.ladder.st_ready') : '') : '';
                        $lacks = $coverage[$sid]['missing'][$pid] ?? [];
                        if ($lacks !== []) {   /* at the level, but not qualified: a credential the skill needs is missing or lapsed */
                            $tip = trim(__('pcm.skills.needs', ['list' => implode(', ', array_map(static fn($t) => $credTypeNames[$t] ?? '#' . $t, $lacks))]) . ($tip !== '' ? ' · ' . $tip : ''));
                        } ?>
                    <td class="pcm-cell<?= $ready ? ' is-ready' : '' ?><?= $lacks !== [] ? ' is-lacking' : '' ?>"<?= $tip !== '' ? ' title="' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
                        <?php if ($max >= 0 && $pid !== $actor): ?>
                            <button type="button" class="pcm-cell-btn" data-user="<?= $pid ?>" data-skill="<?= (int)$sid ?>" data-level="<?= $lvl ?>"
                                    data-max="<?= $max ?>" data-req="<?= $req ? (int)$c['requested_level'] : '' ?>"
                                    data-person="<?= htmlspecialchars($personName($p), ENT_QUOTES, 'UTF-8') ?>" data-skillname="<?= htmlspecialchars((string)$s['name'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-cn="<?= WCC_CN ?>" data-on-click="pcmOpenAssess(this)"
                                    aria-label="<?= htmlspecialchars(__('pcm.matrix.assess_aria', ['person' => $personName($p), 'skill' => (string)$s['name']]), ENT_QUOTES, 'UTF-8') ?>"><?= $glyph ?></button>
                        <?php else: ?><?= $glyph ?><?php endif; ?>
                        <?php if ($ready): ?><span class="sr-only"><?= __e('pcm.ladder.st_ready') ?></span><?php endif; ?>
                        <?php if ($lacks !== []): ?><span class="sr-only"><?= htmlspecialchars($tip) ?></span><?php endif; ?>
                    </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr>
                <th class="pcm-person" scope="row"><?= __e('pcm.matrix.coverage') ?></th>
                <?php foreach ($skills as $sid => $s): $cv = $coverage[$sid];
                    $cls = $cv['gap'] > 0 ? 'is-gap' : ($cv['spof'] ? 'is-spof' : 'is-ok');
                    $tip = $cv['gap'] > 0 ? __('pcm.matrix.tip_gap', ['n' => $cv['gap']]) : ($cv['spof'] ? __('pcm.matrix.tip_spof') : __('pcm.matrix.tip_ok')); ?>
                    <td><span class="pcm-cov <?= $cls ?>" title="<?= htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') ?>"><?= $cv['count'] ?>/<?= (int)$s['min_qualified'] ?></span></td>
                <?php endforeach; ?>
            </tr></tfoot>
        </table>
    </div>
    <div class="pcm-legend" aria-label="<?= __e('pcm.matrix.legend') ?>">
        <?php for ($l = 0; $l <= PCM_LEVEL_MAX; $l++): ?><span><?= pcm_level_glyph($l) ?> <?= htmlspecialchars(pcm_level_name($l)) ?></span><?php endfor; ?>
        <span><?= pcm_level_glyph(2, true) ?> <?= __e('pcm.matrix.legend_requested') ?></span>
        <span><?= pcm_level_glyph(2, false, true) ?> <?= __e('pcm.matrix.legend_lapsed') ?></span>
        <span><span class="pcm-ready-key" aria-hidden="true"></span> <?= __e('pcm.ladder.st_ready') ?></span>
        <span><span class="pcm-lacking-key" aria-hidden="true"></span> <?= __e('pcm.matrix.legend_lacking') ?></span>
    </div>
    <?php endif; ?>
</main>

<div class="wcc-modal" id="pcmAssessModal" role="dialog" aria-modal="true" aria-labelledby="pcmAssessTitle">
    <div class="wcc-modal-content wcc-modal-md">
        <div class="wcc-modal-header">
            <h3 id="pcmAssessTitle"></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('pcmAssessModal')" aria-label="<?= __e('btn.close') ?>">✕</button>
        </div>
        <div class="pcm-modal-body">
            <p id="pcmAssessReq" class="pcm-notice is-ok" hidden></p>
            <div class="pcm-levels" id="pcmAssessLevels" role="radiogroup" aria-label="<?= __e('pcm.matrix.level') ?>">
                <?php for ($l = 0; $l <= PCM_LEVEL_MAX; $l++): ?>
                <label data-level="<?= $l ?>"><input type="radio" name="pcmLevel" value="<?= $l ?>"> <?= pcm_level_glyph($l) ?>
                    <span><?= htmlspecialchars(pcm_level_name($l)) ?><small><?= __e('pcm.level.hint.' . $l) ?></small></span></label>
                <?php endfor; ?>
            </div>
            <label class="pcm-form-note"><?= __e('pcm.matrix.note') ?>
                <input type="text" id="pcmAssessNote" maxlength="255" placeholder="<?= __e('pcm.matrix.note_ph') ?>"></label>
            <p id="pcmAssessErr" class="pcm-notice is-err" hidden role="alert"></p>
        </div>
        <div class="wcc-modal-footer">
            <button type="button" class="pill-btn pill-danger" id="pcmRejectBtn" hidden data-cn="<?= WCC_CN ?>" data-on-click="pcmSubmitAssess('reject')"><?= __e('pcm.matrix.reject') ?></button>
            <button type="button" class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-on-click="pcmSubmitAssess('assess')"><?= __e('pcm.matrix.save') ?></button>
        </div>
    </div>
</div>

<?= wcc_pager_script($pg, $total) ?>
<script nonce="<?= WCC_CN ?>">
var pcmAssessCtx = null;
function pcmOpenAssess(btn) {
    var d = btn.dataset;
    pcmAssessCtx = { user: +d.user, skill: +d.skill };
    document.getElementById('pcmAssessTitle').textContent = d.person + ' · ' + d.skillname;
    var max = +d.max, cur = +d.level, req = d.req === '' ? null : +d.req;
    document.querySelectorAll('#pcmAssessLevels label').forEach(function (lab) {
        var l = +lab.getAttribute('data-level');
        lab.hidden = l > max;
        lab.querySelector('input').checked = l === (req !== null && req <= max ? req : cur);
    });
    var reqEl = document.getElementById('pcmAssessReq');
    reqEl.hidden = req === null;
    if (req !== null) { reqEl.textContent = t('pcm.matrix.request_for', { level: req }); }
    document.getElementById('pcmRejectBtn').hidden = req === null;
    document.getElementById('pcmAssessNote').value = '';
    document.getElementById('pcmAssessErr').hidden = true;
    openWccModal('pcmAssessModal');
}
function pcmSubmitAssess(action) {
    if (!pcmAssessCtx) { return; }
    var chosen = document.querySelector('#pcmAssessLevels input:checked');
    var body = { action: action, user: pcmAssessCtx.user, skill: pcmAssessCtx.skill,
                 level: chosen ? +chosen.value : -1, note: document.getElementById('pcmAssessNote').value,
                 csrf: (typeof wccCsrfToken === 'function') ? wccCsrfToken() : (window.WCC_CSRF || '') };
    fetch('/_pcm/matrix.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
        .then(function (r) { return r.json().then(function (j) { return j; }, function () { return { ok: false }; }); })
        .then(function (j) {
            if (j && j.ok) {
                try { sessionStorage.setItem('pcm_matrix_flash', t(action === 'reject' ? 'pcm.matrix.rejected' : 'pcm.matrix.saved')); } catch (e) {}
                location.reload();
                return;
            }
            var err = document.getElementById('pcmAssessErr');
            err.textContent = (j && j.error) || t('pcm.matrix.err_save');
            err.hidden = false;
        });
}
document.addEventListener('DOMContentLoaded', function () {
    var msg = null;
    try { msg = sessionStorage.getItem('pcm_matrix_flash'); sessionStorage.removeItem('pcm_matrix_flash'); } catch (e) {}
    if (msg && typeof showToast === 'function') { showToast(msg, 'success'); }
});
</script>
</body>
</html>
