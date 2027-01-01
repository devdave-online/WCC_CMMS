<?php
/**
 * People & Competence (PCM) - the module's landing page.
 *
 * DTMS reworked (David, 2026-10-01). The shell is the CMMS one - inc/head.php plus nav.php in the
 * 'pcm' module context - and the tiles come from inc/pcm.php, the same list as the sidebar, so a
 * tile exists exactly when its page does.
 *
 * "My readiness" comes first: what is waiting for THIS person, before any navigation. It grows with
 * the module (skills and certifications join it in later phases).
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

$pdo = get_wcc_db_connection();
$uid = (int)$_SESSION['user_id'];

$pages = pcm_visible_pages();
$hrefOf = static function (string $key) use ($pages): ?string {
    foreach ($pages as $p) { if ($p['key'] === $key) { return $p['href']; } }
    return null;
};

/* training waiting for me: open assignments of current versions */
$openTraining = 0;
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM pcm_assignments a JOIN pcm_doc_versions v ON v.version_id = a.version_id AND v.status = 'approved'
                          WHERE a.user_id = ? AND a.status = 'open'");
    $st->execute([$uid]);
    $openTraining = (int)$st->fetchColumn();
} catch (PDOException $e) {
    error_log('pcm landing: open training count: ' . $e->getMessage());
}

/* my skills: what lapses soon, what already has, how many I hold */
$skillsHeld = 0; $renewSoon = 0; $lapsed = 0; $requestsWaiting = 0;
try {
    $st = $pdo->prepare("SELECT ps.level, ps.valid_until FROM pcm_person_skills ps
                           JOIN pcm_skills s ON s.skill_id = ps.skill_id AND s.active = 1
                          WHERE ps.user_id = ? AND ps.level > 0");
    $st->execute([$uid]);
    $today = date('Y-m-d');
    $soon = date('Y-m-d', strtotime('+30 days'));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $skillsHeld++;
        if ($r['valid_until'] === null) { continue; }
        if ($r['valid_until'] < $today) { $lapsed++; } elseif ($r['valid_until'] <= $soon) { $renewSoon++; }
    }
    /* requests I could answer: an assessor any, a trainer those on the skills they train */
    if (can('pcm.skills.assess')) {
        $requestsWaiting = (int)$pdo->query("SELECT COUNT(*) FROM pcm_person_skills ps JOIN pcm_skills s ON s.skill_id = ps.skill_id AND s.active = 1
                                             JOIN users u ON u.user_id = ps.user_id AND u.status = 'active'
                                            WHERE ps.requested_level IS NOT NULL AND ps.user_id <> " . $uid)->fetchColumn();
    } else {
        $rq = $pdo->prepare("SELECT COUNT(*) FROM pcm_person_skills ps
                               JOIN pcm_person_skills me ON me.skill_id = ps.skill_id AND me.user_id = ? AND me.level = " . PCM_LEVEL_MAX . "
                               JOIN users u ON u.user_id = ps.user_id AND u.status = 'active'
                              WHERE ps.requested_level IS NOT NULL AND ps.requested_level < " . PCM_LEVEL_MAX . " AND ps.user_id <> ?");
        $rq->execute([$uid, $uid]);
        $requestsWaiting = (int)$rq->fetchColumn();
    }
} catch (PDOException $e) {
    error_log('pcm landing: skills: ' . $e->getMessage());
}
/* my ladder: the career tier, and the skills whose hours suggest asking to be assessed */
$ladderCareer = null; $ladderReady = 0;
try {
    $lr = pcm_experience_of($pdo, $uid);
    $lh = pcm_ladder_hours($pdo);
    if (isset($lr[0]) && (int)$lr[0]['minutes'] > 0) { $ladderCareer = pcm_ladder_standing((int)$lr[0]['minutes'], $lh); }
    $lv = $pdo->prepare('SELECT skill_id, level, valid_until, requested_level FROM pcm_person_skills WHERE user_id = ?');
    $lv->execute([$uid]);
    $mine = [];
    foreach ($lv->fetchAll(PDO::FETCH_ASSOC) as $r) { $mine[(int)$r['skill_id']] = $r; }
    $active = pcm_skills($pdo);
    foreach ($lr as $sid => $r) {
        if ($sid > 0 && isset($active[$sid]) && (int)$r['minutes'] > 0 && pcm_ladder_status((int)$r['minutes'], $mine[$sid] ?? null, $lh) === 'ready') { $ladderReady++; }
    }
} catch (Throwable $e) {
    error_log('pcm landing: ladder: ' . $e->getMessage());
}
/* credentials: the day's expiry notices go out from here (WCC ships no scheduled jobs), then mine */
pcm_cred_sweep_if_due($pdo);
$credExpired = 0; $credExpiring = 0; $credPending = 0; $approvalsWaiting = 0;
try {
    $credLead = pcm_cred_lead_days($pdo);
    $cs = $pdo->prepare("SELECT status, expires_on FROM pcm_credentials WHERE user_id = ? AND status IN ('active', 'pending')");
    $cs->execute([$uid]);
    foreach ($cs->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $state = pcm_cred_state($c, $credLead)['state'];
        if ($state === 'expired') { $credExpired++; } elseif ($state === 'expiring') { $credExpiring++; } elseif ($state === 'pending') { $credPending++; }
    }
    if (can('pcm.certs.approve')) {
        $aw = $pdo->prepare("SELECT COUNT(*) FROM pcm_credentials WHERE status = 'pending' AND user_id <> ?");
        $aw->execute([$uid]);
        $approvalsWaiting = (int)$aw->fetchColumn();
    }
} catch (Throwable $e) {
    error_log('pcm landing: credentials: ' . $e->getMessage());
}
$recordHref = $hrefOf('my_record');
$matrixHref = $hrefOf('matrix');

$page_title = __('pcm.name');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.name') ?></h1>
        <p><?= __e('pcm.subtitle') ?></p>
    </header>

    <section class="pcm-ready" aria-labelledby="pcmReadyTitle">
        <h2 id="pcmReadyTitle"><?= __e('pcm.landing.my_readiness') ?></h2>
        <?php $anyDue = false;
        if ($openTraining > 0 && ($trainingHref = $hrefOf('my_training')) !== null): $anyDue = true; ?>
            <a class="pcm-ready-item is-due" href="<?= htmlspecialchars($trainingHref, ENT_QUOTES, 'UTF-8') ?>">
                <b><?= $openTraining ?></b><span><?= htmlspecialchars(__n('pcm.landing.open_training', $openTraining)) ?></span>
            </a>
        <?php endif; ?>
        <?php if ($lapsed > 0 && $recordHref !== null): $anyDue = true; ?>
            <a class="pcm-ready-item is-due" href="<?= htmlspecialchars($recordHref, ENT_QUOTES, 'UTF-8') ?>">
                <b><?= $lapsed ?></b><span><?= htmlspecialchars(__n('pcm.landing.lapsed', $lapsed)) ?></span></a>
        <?php endif; ?>
        <?php if ($renewSoon > 0 && $recordHref !== null): $anyDue = true; ?>
            <a class="pcm-ready-item is-due" href="<?= htmlspecialchars($recordHref, ENT_QUOTES, 'UTF-8') ?>">
                <b><?= $renewSoon ?></b><span><?= htmlspecialchars(__n('pcm.landing.renew_soon', $renewSoon)) ?></span></a>
        <?php endif; ?>
        <?php if ($requestsWaiting > 0 && $matrixHref !== null): $anyDue = true; ?>
            <a class="pcm-ready-item is-due" href="/_pcm/matrix.php?show=requests">
                <b><?= $requestsWaiting ?></b><span><?= htmlspecialchars(__n('pcm.landing.requests', $requestsWaiting)) ?></span></a>
        <?php endif; ?>
        <?php if ($ladderReady > 0 && ($ladderHref = $hrefOf('ladder')) !== null): $anyDue = true; ?>
            <a class="pcm-ready-item is-due" href="<?= htmlspecialchars($ladderHref, ENT_QUOTES, 'UTF-8') ?>">
                <b><?= $ladderReady ?></b><span><?= htmlspecialchars(__n('pcm.landing.ready_assess', $ladderReady)) ?></span></a>
        <?php endif; ?>
        <?php $credHref = $hrefOf('credentials');
        foreach ([['n' => $credExpired, 'key' => 'pcm.landing.cred_expired'], ['n' => $credExpiring, 'key' => 'pcm.landing.cred_expiring']] as $it):
            if ($it['n'] > 0 && $credHref !== null): $anyDue = true; ?>
            <a class="pcm-ready-item is-due" href="<?= htmlspecialchars($credHref, ENT_QUOTES, 'UTF-8') ?>">
                <b><?= $it['n'] ?></b><span><?= htmlspecialchars(__n($it['key'], $it['n'])) ?></span></a>
        <?php endif; endforeach; ?>
        <?php if ($approvalsWaiting > 0 && ($apHref = $hrefOf('approvals')) !== null): $anyDue = true; ?>
            <a class="pcm-ready-item is-due" href="<?= htmlspecialchars($apHref, ENT_QUOTES, 'UTF-8') ?>">
                <b><?= $approvalsWaiting ?></b><span><?= htmlspecialchars(__n('pcm.landing.approvals', $approvalsWaiting)) ?></span></a>
        <?php endif; ?>
        <?php if (!$anyDue): ?>
            <span class="pcm-ready-empty"><?= __e('pcm.landing.nothing_due') ?></span>
        <?php endif; ?>
        <?php if ($credPending > 0 && $credHref !== null): ?>
            <a class="pcm-ready-item" href="<?= htmlspecialchars($credHref, ENT_QUOTES, 'UTF-8') ?>">
                <b><?= $credPending ?></b><span><?= htmlspecialchars(__n('pcm.landing.cred_pending', $credPending)) ?></span></a>
        <?php endif; ?>
        <?php if ($ladderCareer !== null && ($ladderHref = $hrefOf('ladder')) !== null): ?>
            <a class="pcm-ready-item" href="<?= htmlspecialchars($ladderHref, ENT_QUOTES, 'UTF-8') ?>">
                <b aria-hidden="true"><?= PCM_LADDER_ICONS[$ladderCareer['tier']] ?></b><span><?= __e('pcm.landing.ladder', ['tier' => pcm_ladder_tier_name($ladderCareer['tier']), 'hours' => pcm_ladder_hm($ladderCareer['minutes'])]) ?></span></a>
        <?php endif; ?>
        <?php if ($skillsHeld > 0 && $recordHref !== null): ?>
            <a class="pcm-ready-item" href="<?= htmlspecialchars($recordHref, ENT_QUOTES, 'UTF-8') ?>">
                <b><?= $skillsHeld ?></b><span><?= htmlspecialchars(__n('pcm.landing.skills_held', $skillsHeld)) ?></span></a>
        <?php endif; ?>
        <?php /* what this person answers for or does, in force today (People & Competence RACI) */
        require_once __DIR__ . '/../inc/pcm_resp.php';
        $myResp = count(pcm_resp_rows($pdo, null, null, (int)$_SESSION['user_id'], true));
        if ($myResp > 0 && $recordHref !== null): ?>
            <a class="pcm-ready-item" href="<?= htmlspecialchars($recordHref, ENT_QUOTES, 'UTF-8') ?>#pcmPersonResp">
                <b><?= $myResp ?></b><span><?= htmlspecialchars(__n('pcm.landing.responsibilities', $myResp)) ?></span></a>
        <?php endif; ?>
    </section>

<?php foreach (PCM_SECTIONS as $section):
    if ($section === 'overview') { continue; }
    $tiles = array_values(array_filter($pages, static fn($p) => $p['section'] === $section));
    if ($tiles === []) { continue; } ?>
    <h2 class="pcm-section-title"><?= __e('pcm.section.' . $section) ?></h2>
    <div class="pcm-grid">
    <?php foreach ($tiles as $p): ?>
        <a class="pcm-tile" href="<?= htmlspecialchars((string)$p['href'], ENT_QUOTES, 'UTF-8') ?>">
            <span class="icon" aria-hidden="true"><?= $p['icon'] ?></span>
            <h3><?= __e('pcm.page.' . $p['key']) ?></h3>
            <p><?= __e('pcm.page.' . $p['key'] . '_desc') ?></p>
        </a>
    <?php endforeach; ?>
    </div>
<?php endforeach; ?>
</main>

</body>
</html>
