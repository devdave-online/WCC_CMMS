<?php
/**
 * Production Performance (PPR) - the module's landing page (rebuild of 2026-10-13: the CMMS shell, like People & Competence).
 *
 * The tiles come from inc/ppr.php, the same list as the sidebar, so a tile exists exactly when its page does;
 * pages of the rebuild that are not there yet open the studio view that does the job today.
 *
 * "Today" comes first, like People & Competence's "My readiness": the lines on the shift running now, the WorkBlocks
 * still open on today's business date and the plan attainment so far - over the lines this person may see (every
 * line for ppr.supervise or an all-projects account). Each number is worked out on its own and a failure only drops
 * that number; an item links to the hour board or the Live board when that page is built and the person may open it.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ppr.php';
require_once __DIR__ . '/../inc/ppr_schedule.php';
require_once __DIR__ . '/../inc/ppr_analytics.php';

$pages = ppr_visible_pages();

/* the rebuilt page for a registry key, when it exists and this person may open it (never the studio fallback) */
$builtHref = static function (string $key) use ($pages): ?string {
    foreach ($pages as $p) {
        if ($p['key'] === $key && str_starts_with((string)$p['href'], '/_ppr/')) { return (string)$p['href']; }
    }
    return null;
};

$today = null; $linesOn = null; $openBlocks = null; $attain = null;
try {
    $pdo = get_wcc_db_connection();
    $actor = ppr_current_user();
    $shifts = ppr_analytics_shifts($pdo);
    $now = ppr_analytics_current_shift($shifts);
    $shiftName = '';
    foreach ($shifts as $s) { if ((string)$s['id'] === $now['shiftId']) { $shiftName = (string)$s['name']; } }
    $today = ['date' => $now['businessDate'], 'shiftId' => $now['running'] ? $now['shiftId'] : '', 'shiftName' => $now['running'] ? $shiftName : ''];
    $myLines = ppr_analytics_lines($pdo, $actor);
    try {
        if ($today['shiftId'] !== '') { $linesOn = ppr_schedule_today_lines_on($pdo, $myLines, $today['date'], $today['shiftId']); }
    } catch (Throwable $e) {
        error_log('ppr landing: lines on shift: ' . $e->getMessage());
    }
    try {
        $openBlocks = ppr_schedule_today_open_blocks($pdo, $myLines, $today['date']);
    } catch (Throwable $e) {
        error_log('ppr landing: open WorkBlocks: ' . $e->getMessage());
    }
    try {
        $attain = ppr_schedule_today_attainment($pdo, $myLines, $today['date']);
    } catch (Throwable $e) {
        error_log('ppr landing: plan attainment: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    error_log('ppr landing: today: ' . $e->getMessage());
}
$logHref = $builtHref('logging');
$boardHref = $builtHref('dashboard');
$boardDay = ($boardHref !== null && $today !== null) ? $boardHref . '?' . http_build_query(['date' => $today['date'], 'shift' => '']) : null;

$page_title = __('ppr.name');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-schedule.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
/** one strip item: a link when there is somewhere to go, plain text otherwise */
$item = static function (?string $href, string $key, string $value, string $text, bool $due = false) use ($h): string {
    $attrs = ' class="pcm-ready-item' . ($due ? ' is-due' : '') . '" data-today-item="' . $h($key) . '" data-value="' . $h($value) . '"';
    $inner = '<b>' . $h($value) . '</b><span>' . $h($text) . '</span>';
    return $href !== null ? '<a href="' . $h($href) . '"' . $attrs . '>' . $inner . '</a>' : '<span' . $attrs . '>' . $inner . '</span>';
};
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('ppr.name') ?></h1>
        <p><?= __e('ppr.subtitle') ?></p>
    </header>

    <section class="pcm-ready ppr-today" aria-labelledby="pprTodayTitle" data-today="<?= $h($today['date'] ?? '') ?>">
        <h2 id="pprTodayTitle"><?= $today !== null && $today['shiftName'] !== ''
            ? __e('ppr.today.title_shift', ['shift' => $today['shiftName'], 'date' => wcc_date('j M', (int)strtotime((string)$today['date']))])
            : __e('ppr.today.title') ?></h2>
        <?php $any = false;
        if ($linesOn !== null && $linesOn['of'] > 0): $any = true;
            echo $item($logHref ?? $boardDay, 'lines', (string)$linesOn['on'], __n('ppr.today.lines_on', $linesOn['on'], ['of' => $linesOn['of']]));
        endif;
        if ($openBlocks !== null && $openBlocks > 0): $any = true;
            echo $item($boardDay, 'open', (string)$openBlocks, __n('ppr.today.open_blocks', $openBlocks));
        endif;
        if ($attain !== null && $attain['planned'] > 0): $any = true;
            echo $item($boardDay, 'attainment', ppr_analytics_num($attain['pct'], 0) . '%',
                __('ppr.today.attainment', ['good' => ppr_analytics_num($attain['good']), 'planned' => ppr_analytics_num($attain['planned'])]));
        endif;
        if (!$any): ?>
            <span class="pcm-ready-empty" data-today-item="none"><?= __e($today === null ? 'ppr.today.unavailable' : 'ppr.today.nothing') ?></span>
        <?php elseif ($openBlocks === 0 && ($attain === null || $attain['planned'] <= 0)): ?>
            <span class="pcm-ready-empty"><?= __e('ppr.today.no_blocks_no_plan') ?></span>
        <?php endif; ?>
    </section>

<?= wcc_module_tiles_html('ppr', PPR_SECTIONS, $pages) ?>
</main>

</body>
</html>
