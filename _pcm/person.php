<?php
/**
 * People & Competence - one person's record.
 *
 *   /_pcm/person.php            your own record
 *   /_pcm/person.php?id=N       someone else's: pcm.people.view or manage_users
 *
 * The page every other PCM view links a name to. It starts with the account and the training
 * record; skills, certifications, the proficiency ladder and responsibilities join it as their
 * phases land - a section appears when there is something real to show, never as an empty frame.
 *
 * The scope check is the point of the page: DTMS let any reader fetch any document and any
 * signature by id (P3-49), so "whose record is this, and may I see it" is decided here, before a
 * single row is read.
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
require_once __DIR__ . '/../inc/pcm_credentials.php';
require_once __DIR__ . '/../inc/pcm_resp.php';
require_once __DIR__ . '/../inc/csrf.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$id   = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : $self;
if ($id !== $self && !can('pcm.people.view') && !can('manage_users')) {
    require_perm('pcm.people.view');   /* renders the standard 403 for this user, who lacks it */
}

$st = $pdo->prepare("SELECT u.user_id, u.username, u.full_name, u.badge_number, u.role_level, u.status, u.department,
                            u.email, u.phone, u.last_login, u.created_at, w.name AS workshop_name
                       FROM users u LEFT JOIN workshops w ON w.workshop_id = u.workshop_id
                      WHERE u.user_id = ?");
$st->execute([$id]);
$p = $st->fetch(PDO::FETCH_ASSOC);
if (!$p) {
    wcc_user_error(__('pcm.person.not_found'), '', 404);
}
$name = trim((string)($p['full_name'] ?? '')) !== '' ? (string)$p['full_name'] : (string)$p['username'];

/* a request to be assessed - always for the person signed in, never for an id from the request */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    if (($_POST['action'] ?? '') === 'request_level') {
        $r = pcm_request_level($pdo, $self, (int)($_POST['skill_id'] ?? 0), (int)($_POST['level'] ?? 0), (string)($_POST['note'] ?? ''));
        $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', __('pcm.person.request_sent')] : ['err', (string)$r['error']];
    }
    header('Location: /_pcm/person.php');
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

/* skills: every skill this person holds a level in, or has asked for */
$sk = $pdo->prepare("SELECT ps.*, s.name, s.code, s.target_level, s.critical,
                            COALESCE(NULLIF(a.full_name, ''), a.username) AS assessor
                       FROM pcm_person_skills ps
                       JOIN pcm_skills s ON s.skill_id = ps.skill_id AND s.active = 1
                       LEFT JOIN users a ON a.user_id = ps.assessed_by
                      WHERE ps.user_id = ? AND (ps.level > 0 OR ps.requested_level IS NOT NULL)
                      ORDER BY s.name");
$sk->execute([$id]);
$mySkills = $sk->fetchAll(PDO::FETCH_ASSOC);
$allSkills = $id === $self ? pcm_skills($pdo) : [];
$today = date('Y-m-d');

/* credentials: what this person holds now (and what waits for approval); prerequisites a level needs */
$credLead  = pcm_cred_lead_days($pdo);
$credTypes = pcm_cred_types($pdo, true);
$cr = $pdo->prepare("SELECT c.*, t.name AS type_name FROM pcm_credentials c JOIN pcm_credential_types t ON t.type_id = c.type_id
                      WHERE c.user_id = ? AND c.status IN ('active', 'pending') ORDER BY t.name, c.issued_on DESC");
$cr->execute([$id]);
$creds = $cr->fetchAll(PDO::FETCH_ASSOC);
$prereqs = pcm_skill_prereqs($pdo);
$holdsTypes = pcm_cred_valid_types($pdo, [$id], $today)[$id] ?? [];

/* training record: every assignment that still counts, open first, with when it was signed */
$training = [];
try {
    $tr = $pdo->prepare("SELECT d.title, v.major AS major_version, v.minor AS minor_version, a.kind,
                                CASE a.status WHEN 'signed' THEN 'completed' ELSE 'pending' END AS status, a.assigned_at,
                                (SELECT MAX(s.signed_at) FROM pcm_signatures s WHERE s.assignment_id = a.assignment_id AND s.voided_at IS NULL) AS signed_at
                           FROM pcm_assignments a JOIN pcm_doc_versions v ON v.version_id = a.version_id JOIN pcm_documents d ON d.document_id = v.document_id
                          WHERE a.user_id = ? AND a.status <> 'voided' ORDER BY (a.status = 'open') DESC, a.assigned_at DESC");
    $tr->execute([$id]);
    $training = $tr->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('pcm person: training record: ' . $e->getMessage());
}
$pending = count(array_filter($training, static fn($t) => $t['status'] === 'pending'));

/* the proficiency ladder, in brief - the full view is _pcm/ladder.php (same scope rule as this page) */
$ladderRows  = pcm_experience_of($pdo, $id);
$ladderHours = pcm_ladder_hours($pdo);
$ladderCareer = $ladderRows[0] ?? null;
$ladderReady = 0;
$ladderLevels = [];
foreach ($mySkills as $s) { $ladderLevels[(int)$s['skill_id']] = $s; }
foreach ($ladderRows as $sid => $r) {
    if ($sid > 0 && (int)$r['minutes'] > 0 && pcm_ladder_status((int)$r['minutes'], $ladderLevels[$sid] ?? null, $ladderHours, $today) === 'ready') { $ladderReady++; }
}

$page_title = $id === $self ? __('pcm.person.my_record') : $name;
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';

$fmtDate = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '—';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= htmlspecialchars($name) ?></h1>
            <p><?= htmlspecialchars(get_role_name((int)$p['role_level'])) ?>
               <?php if (!empty($p['badge_number'])): ?> · <?= __e('pcm.person.badge') ?> <?= htmlspecialchars((string)$p['badge_number']) ?><?php endif; ?>
               <?php if ($p['status'] !== 'active'): ?> · <span class="pcm-chip is-warn"><?= htmlspecialchars(__enum('mgmt.users', (string)$p['status'])) ?></span><?php endif; ?></p>
        </div>
        <div class="pcm-toolbar">
            <a class="pill-btn" href="/_pcm/record.php<?= $id === $self ? '' : '?id=' . (int)$id ?>">🖨 <?= __e('pcm.record.link') ?></a>
            <?php if (can('manage_users')): ?>
                <a class="pill-btn pill-info" href="/_pcm/people.php?q=<?= rawurlencode((string)$p['username']) ?>"><?= __e('pcm.person.edit_account') ?></a>
            <?php endif; ?>
        </div>
    </header>

    <section class="pcm-panel" aria-labelledby="pcmPersonAccount">
        <h2 id="pcmPersonAccount"><?= __e('pcm.person.account') ?></h2>
        <dl class="pcm-facts">
            <dt><?= __e('pcm.person.username') ?></dt><dd><?= htmlspecialchars((string)$p['username']) ?></dd>
            <dt><?= __e('pcm.person.department') ?></dt><dd><?= htmlspecialchars((string)($p['department'] ?: '—')) ?></dd>
            <dt><?= __e('pcm.person.workshop') ?></dt><dd><?= htmlspecialchars((string)($p['workshop_name'] ?: '—')) ?></dd>
            <?php if ($id === $self || can('manage_users')): /* contact details: the person and account managers */ ?>
            <dt><?= __e('pcm.person.email') ?></dt><dd><?= htmlspecialchars((string)($p['email'] ?: '—')) ?></dd>
            <dt><?= __e('pcm.person.phone') ?></dt><dd><?= htmlspecialchars((string)($p['phone'] ?: '—')) ?></dd>
            <?php endif; ?>
            <dt><?= __e('pcm.person.member_since') ?></dt><dd><?= htmlspecialchars($fmtDate($p['created_at'])) ?></dd>
            <dt><?= __e('pcm.person.last_login') ?></dt><dd><?= htmlspecialchars($p['last_login'] ? wcc_date('j M Y, H:i', (int)strtotime((string)$p['last_login'])) : '—') ?></dd>
        </dl>
    </section>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmPersonSkills">
        <h2 id="pcmPersonSkills"><?= __e('pcm.person.skills') ?>
            <?php if ($id !== $self && (can('pcm.skills.assess') || can('pcm.people.view'))): ?>
                <a class="pill-btn pill-sm" href="/_pcm/matrix.php?show=all&amp;q=<?= rawurlencode((string)$p['username']) ?>"><?= __e('pcm.person.assess_in_matrix') ?></a>
            <?php endif; ?></h2>
        <?php if ($mySkills === []): ?>
            <p class="pcm-empty"><?= __e($id === $self ? 'pcm.person.no_skills_self' : 'pcm.person.no_skills') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table">
                <thead><tr>
                    <th><?= __e('pcm.person.col_skill') ?></th>
                    <th><?= __e('pcm.person.col_level') ?></th>
                    <th><?= __e('pcm.person.col_counts') ?></th>
                    <th><?= __e('pcm.person.col_renew') ?></th>
                    <th><?= __e('pcm.person.col_by') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($mySkills as $s):
                    $lvl = (int)$s['level'];
                    $lapsed = $lvl > 0 && $s['valid_until'] !== null && $s['valid_until'] < $today;
                    $counts = !$lapsed && $lvl >= (int)$s['target_level'];
                    $lacks = array_values(array_filter($prereqs[(int)$s['skill_id']] ?? [], static fn($t) => !isset($holdsTypes[$t]))); ?>
                    <tr>
                        <td><?= htmlspecialchars((string)$s['name']) ?><?php if ((int)$s['critical'] === 1): ?> <span class="pcm-chip is-warn"><?= __e('pcm.skills.critical') ?></span><?php endif; ?></td>
                        <td><?= pcm_level_glyph($lvl, $s['requested_level'] !== null, $lapsed) ?> <?= htmlspecialchars(pcm_level_name($lvl)) ?>
                            <?php if ($s['requested_level'] !== null): ?><br><span class="pcm-chip is-warn"><?= htmlspecialchars(__('pcm.person.asked_for', ['level' => (int)$s['requested_level']])) ?></span><?php endif; ?></td>
                        <td><?php if ($lapsed): ?><span class="pcm-chip is-warn"><?= __e('pcm.person.lapsed') ?></span>
                            <?php elseif ($counts && $lacks !== []): ?><span class="pcm-chip is-warn"><?= __e('pcm.skills.needs', ['list' => implode(', ', array_map(static fn($t) => (string)($credTypes[$t]['name'] ?? '#' . $t), $lacks))]) ?></span>
                            <?php else: ?><?= __e($counts ? 'pcm.person.yes' : 'pcm.person.no') ?><?php endif; ?></td>
                        <td><?= htmlspecialchars($s['valid_until'] ? $fmtDate((string)$s['valid_until']) : '—') ?></td>
                        <td><?= htmlspecialchars((string)($s['assessor'] ?? '—')) ?><?php if ($s['assessed_at']): ?><br><span class="pcm-empty"><?= htmlspecialchars($fmtDate((string)$s['assessed_at'])) ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if ($id === $self && $allSkills !== []): ?>
        <form method="POST" action="/_pcm/person.php" class="pcm-form pcm-request">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="request_level">
            <h3 class="full"><?= __e('pcm.person.request_title') ?></h3>
            <label><?= __e('pcm.person.request_skill') ?>
                <select name="skill_id" required>
                    <?php foreach ($allSkills as $sid => $s): ?><option value="<?= (int)$sid ?>"><?= htmlspecialchars((string)$s['name']) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('pcm.person.request_level') ?>
                <select name="level" required>
                    <?php for ($l = 1; $l <= PCM_LEVEL_MAX; $l++): ?><option value="<?= $l ?>"><?= $l ?> — <?= htmlspecialchars(pcm_level_name($l)) ?></option><?php endfor; ?>
                </select></label>
            <label class="full"><?= __e('pcm.person.request_note') ?>
                <input type="text" name="note" maxlength="255"></label>
            <div class="full"><button type="submit" class="pill-btn pill-info"><?= __e('pcm.person.request_send') ?></button></div>
        </form>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmPersonCreds">
        <h2 id="pcmPersonCreds"><?= __e('pcm.page.credentials') ?>
            <a class="pill-btn pill-sm" href="/_pcm/credentials.php<?= $id !== $self ? '?person=' . (int)$id : '' ?>"><?= __e('pcm.cred.open_all') ?></a></h2>
        <?php if ($creds === []): ?>
            <p class="pcm-empty"><?= __e($id === $self ? 'pcm.cred.none_mine' : 'pcm.cred.none_person') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table">
                <thead><tr>
                    <th><?= __e('pcm.cred.c_credential') ?></th>
                    <th><?= __e('pcm.cred.c_expires') ?></th>
                    <th><?= __e('pcm.cred.c_state') ?></th>
                    <th><?= __e('pcm.cred.c_evidence') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($creds as $c): ?>
                    <tr>
                        <td><?= htmlspecialchars((string)$c['type_name']) ?></td>
                        <td class="pcm-num"><?= $c['expires_on'] ? htmlspecialchars($fmtDate((string)$c['expires_on'])) : __e('pcm.cred.no_expiry') ?></td>
                        <td><?= pcm_cred_chip(pcm_cred_state($c, $credLead, $today)) ?></td>
                        <td><?= empty($c['evidence_file']) ? '—' : '<a href="/_pcm/evidence.php?id=' . (int)$c['credential_id'] . '" target="_blank" rel="noopener">' . __e('pcm.cred.view_evidence') . '</a>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmPersonLadder">
        <h2 id="pcmPersonLadder"><?= __e('pcm.page.ladder') ?>
            <a class="pill-btn pill-sm" href="/_pcm/ladder.php<?= $id !== $self ? '?id=' . (int)$id : '' ?>"><?= __e('pcm.ladder.open') ?></a></h2>
        <?php if ($ladderCareer === null || (int)$ladderCareer['minutes'] === 0): ?>
            <p class="pcm-empty"><?= __e('pcm.ladder.no_hours') ?></p>
        <?php else: $ls = pcm_ladder_standing((int)$ladderCareer['minutes'], $ladderHours); ?>
            <dl class="pcm-facts">
                <dt><?= __e('pcm.ladder.career') ?></dt><dd><?= pcm_ladder_badge($ls['tier']) ?> <span class="pcm-num"><?= htmlspecialchars(pcm_ladder_hm((int)$ladderCareer['minutes'])) ?></span></dd>
                <dt><?= __e('pcm.ladder.recent') ?></dt><dd class="pcm-num"><?= htmlspecialchars(pcm_ladder_hm((int)$ladderCareer['recent_minutes'])) ?></dd>
                <?php if ($ladderReady > 0): ?>
                <dt><?= __e('pcm.ladder.st_ready') ?></dt><dd><span class="pcm-chip is-ok"><?= $ladderReady ?></span></dd>
                <?php endif; ?>
            </dl>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmPersonTraining">
        <h2 id="pcmPersonTraining"><?= __e('pcm.person.training') ?>
            <?php if ($pending > 0): ?><span class="pcm-chip is-warn"><?= htmlspecialchars(__n('pcm.person.pending', $pending)) ?></span><?php endif; ?></h2>
        <?php if ($training === []): ?>
            <p class="pcm-empty"><?= __e($id === $self ? 'pcm.person.no_training_self' : 'pcm.person.no_training') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table">
                <thead><tr>
                    <th><?= __e('pcm.person.col_document') ?></th>
                    <th><?= __e('pcm.person.col_version') ?></th>
                    <th><?= __e('pcm.person.col_assigned') ?></th>
                    <th><?= __e('pcm.person.col_status') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($training as $t): ?>
                    <tr>
                        <td><?= htmlspecialchars((string)$t['title']) ?></td>
                        <td>v<?= (int)$t['major_version'] ?>.<?= (int)$t['minor_version'] ?></td>
                        <td><?= htmlspecialchars($fmtDate($t['assigned_at'])) ?></td>
                        <td><?php if ($t['status'] === 'completed'): ?>
                                <span class="pcm-chip is-ok"><?= htmlspecialchars(__('pcm.person.signed_on', ['date' => $fmtDate($t['signed_at'])])) ?></span>
                            <?php else: ?>
                                <span class="pcm-chip is-warn"><?= __e('pcm.person.to_sign') ?></span>
                            <?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <?php /* responsibilities: what this person does, answers for, is consulted on or kept informed about - in force or planned */
    $respToday = date('Y-m-d');
    $resp = array_values(array_filter(pcm_resp_rows($pdo, null, null, $id), static fn($r) => $r['valid_to'] === null || (string)$r['valid_to'] >= $respToday));
    $respOpts = $resp !== [] ? pcm_resp_scope_options($pdo) : [];
    $respLink = can('pcm.people.view') || can('pcm.resp.manage'); ?>
    <section class="pcm-panel" aria-labelledby="pcmPersonResp">
        <h2 id="pcmPersonResp"><?= __e('pcm.person.responsibilities') ?> <span class="pcm-chip"><?= count($resp) ?></span></h2>
        <?php if ($resp === []): ?>
            <p class="pcm-empty"><?= __e($id === $self ? 'pcm.person.no_resp_self' : 'pcm.person.no_resp') ?></p>
        <?php else: ?>
        <ul class="pcm-resp-list">
            <?php foreach ($resp as $r): $label = pcm_resp_scope_label($r['scope_type'], $r['scope_ref'], $respOpts); ?>
                <li><span class="pcm-raci is-<?= strtolower((string)$r['raci']) ?>" aria-hidden="true"><?= htmlspecialchars((string)$r['raci']) ?></span>
                    <span><?= __e('pcm.resp.raci.' . strtolower((string)$r['raci'])) ?><?= (int)$r['is_backup'] === 1 ? ' (' . __e('pcm.resp.backup') . ')' : '' ?> —
                    <?php if ($respLink): ?><a href="/_pcm/responsibilities.php?scope=<?= htmlspecialchars(rawurlencode($r['scope_type'] . ':' . $r['scope_ref']), ENT_QUOTES, 'UTF-8') ?>#pcmRespForm"><?= htmlspecialchars($label) ?></a><?php else: ?><?= htmlspecialchars($label) ?><?php endif; ?>
                    <?php if ($r['valid_from'] !== null && (string)$r['valid_from'] > $respToday): ?> <span class="pcm-chip is-info"><?= __e('pcm.resp.from', ['date' => $fmtDate($r['valid_from'])]) ?></span>
                    <?php elseif ($r['valid_to'] !== null): ?> <span class="pcm-empty"><?= __e('pcm.resp.until', ['date' => $fmtDate($r['valid_to'])]) ?></span><?php endif; ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
