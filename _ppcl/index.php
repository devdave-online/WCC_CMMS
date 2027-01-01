<?php
/**
 * Process Parameters (PPCL) - the module's landing page (rebuild of 2026-10-13: the CMMS shell, like People & Competence).
 *
 * The tiles come from inc/ppcl.php, the same list as the sidebar, so a tile exists exactly when its page does;
 * pages of the rebuild that are not there yet open the studio view that does the job today.
 *
 * "Today" comes first, like People & Competence's "My readiness": the records registered today and those with a
 * FAIL (each a link into the register, filtered), and this person's unfinished checklists. Each is counted on its
 * own (a failing count drops only its item) and shown only to someone who may open the page it links to. The
 * day is the server's, by the register's own rule (inc/ppcl_insight.php).
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ppcl.php';
require_once __DIR__ . '/../inc/ppcl_insight.php';

$pages = ppcl_visible_pages();
$hrefOf = static function (string $key) use ($pages): ?string {
    foreach ($pages as $p) { if ($p['key'] === $key) { return $p['href']; } }
    return null;
};

/* today: only through the rebuilt pages (a studio fallback cannot take the filter) */
$today = date('Y-m-d');
$recordsHref = $hrefOf('records') === '/_ppcl/records.php' ? '/_ppcl/records.php' : null;
$executeHref = $hrefOf('execute') === '/_ppcl/execute.php' ? '/_ppcl/execute.php' : null;
$todayItems = [];
try {
    $pdo = get_wcc_db_connection();
    if ($recordsHref !== null) {
        $n = ppcl_ins_count_day($pdo, $today, false);
        if ($n !== null) {
            $todayItems[] = ['kind' => 'registered', 'n' => $n, 'due' => false, 'key' => 'ppcl.landing.registered',
                             'href' => $recordsHref . '?' . http_build_query(['from' => $today, 'to' => $today])];
        }
        $n = ppcl_ins_count_day($pdo, $today, true);
        if ($n !== null) {
            $todayItems[] = ['kind' => 'fails', 'n' => $n, 'due' => $n > 0, 'key' => 'ppcl.landing.fails',
                             'href' => $recordsHref . '?' . http_build_query(['status' => 'FAIL', 'from' => $today, 'to' => $today])];
        }
    }
    if ($executeHref !== null) {
        $n = ppcl_ins_count_drafts($pdo, (int)$_SESSION['user_id']);
        if ($n !== null && $n > 0) {
            $todayItems[] = ['kind' => 'drafts', 'n' => $n, 'due' => false, 'key' => 'ppcl.landing.drafts', 'href' => $executeHref . '#ppclExeMine'];
        }
    }
} catch (Throwable $e) {
    error_log('ppcl landing: today: ' . $e->getMessage());
}

$page_title = __('ppcl.name');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('ppcl.name') ?></h1>
        <p><?= __e('ppcl.subtitle') ?></p>
    </header>

    <?php if ($todayItems !== []): ?>
    <section class="pcm-ready" aria-labelledby="ppclTodayTitle">
        <h2 id="ppclTodayTitle"><?= __e('ppcl.landing.today', ['date' => wcc_date('l j F Y')]) ?></h2>
        <?php foreach ($todayItems as $it): ?>
            <a class="pcm-ready-item<?= $it['due'] ? ' is-due' : '' ?>" data-today="<?= htmlspecialchars((string)$it['kind'], ENT_QUOTES, 'UTF-8') ?>" href="<?= htmlspecialchars((string)$it['href'], ENT_QUOTES, 'UTF-8') ?>">
                <b><?= (int)$it['n'] ?></b><span><?= htmlspecialchars(__n($it['key'], (int)$it['n'])) ?></span></a>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

<?= wcc_module_tiles_html('ppcl', PPCL_SECTIONS, $pages) ?>
</main>

</body>
</html>
