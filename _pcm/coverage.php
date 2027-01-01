<?php
/**
 * People & Competence - coverage and risks: for every tracked skill, how many people are qualified
 * (level at or above the skill's target, not lapsed), against how many the plant needs.
 *
 * Gaps first (fewer than needed), then single points of failure (exactly one person - the day they
 * are away, nobody can do it), then what is covered. With a day chosen, and the master schedule
 * holding shifts for it, each shift is counted on its own - a skill held only on the day shift is a
 * night-shift gap.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.people.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_skills.php';

$pdo = get_wcc_db_connection();
$day = isset($_GET['day']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['day']) ? (string)$_GET['day'] : date('Y-m-d');

/* the shifts planned for that day. The master schedule marks a working day as shift_type 'work' (PTO is
   'pto') and tells shifts apart by their hours, so a shift here is its window: "06:00–14:00". */
$shifts = [];
$st = $pdo->prepare("SELECT shift_start, shift_end, user_id FROM user_schedules WHERE shift_date = ? AND shift_type = 'work'");
$st->execute([$day]);
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $shifts[substr((string)$r['shift_start'], 0, 5) . '–' . substr((string)$r['shift_end'], 0, 5)][] = (int)$r['user_id'];
}
ksort($shifts);

$views = $shifts === [] ? ['' => pcm_coverage($pdo)] : array_map(static fn($ids) => pcm_coverage($pdo, $ids), $shifts);
$options = pcm_context_options($pdo);
$names = [];
foreach ($pdo->query("SELECT user_id, COALESCE(NULLIF(full_name, ''), username) FROM users")->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $n) { $names[(int)$id] = (string)$n; }

$page_title = __('pcm.page.coverage');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';

$who = static function (array $ids) use ($names): string {
    if ($ids === []) { return '—'; }
    return implode(', ', array_map(static fn($id) => '<a href="/_pcm/person.php?id=' . (int)$id . '">' . htmlspecialchars($names[$id] ?? ('#' . $id)) . '</a>', $ids));
};
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.page.coverage') ?></h1>
        <p><?= __e('pcm.coverage.intro') ?></p>
    </header>

    <form method="GET" action="/_pcm/coverage.php" class="pcm-toolbar">
        <label><?= __e('pcm.coverage.day') ?> <input type="date" name="day" value="<?= htmlspecialchars($day, ENT_QUOTES, 'UTF-8') ?>"></label>
        <button type="submit" class="pill-btn pill-info"><?= __e('pcm.matrix.apply') ?></button>
    </form>
    <?php if ($shifts === []): ?>
        <p class="pcm-notice is-ok"><?= __e('pcm.coverage.no_plan', ['day' => wcc_date('j M Y', (int)strtotime($day))]) ?></p>
    <?php endif; ?>

    <?php foreach ($views as $shift => $cov):
        $gaps = array_filter($cov, static fn($c) => $c['gap'] > 0);
        $spof = array_filter($cov, static fn($c) => $c['gap'] === 0 && $c['spof']);
        $okay = array_filter($cov, static fn($c) => $c['gap'] === 0 && !$c['spof']); ?>
    <section class="pcm-panel">
        <h2><?= $shift === '' ? __e('pcm.coverage.everyone') : htmlspecialchars(__('pcm.coverage.shift', ['shift' => $shift])) ?>
            <span class="pcm-chip<?= $gaps ? ' is-warn' : ' is-ok' ?>"><?= htmlspecialchars(__('pcm.coverage.summary', ['gaps' => count($gaps), 'spof' => count($spof), 'ok' => count($okay)])) ?></span></h2>
        <?php if ($cov === []): ?>
            <p class="pcm-empty"><?= __e('pcm.matrix.no_skills') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table">
            <thead><tr>
                <th><?= __e('pcm.skills.c_skill') ?></th>
                <th><?= __e('pcm.coverage.state') ?></th>
                <th><?= __e('pcm.skills.c_qualified') ?></th>
                <th><?= __e('pcm.coverage.who') ?></th>
                <th><?= __e('pcm.coverage.trainers') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ([[$gaps, 'is-gap', 'pcm.coverage.state_gap'], [$spof, 'is-spof', 'pcm.coverage.state_spof'], [$okay, 'is-ok', 'pcm.coverage.state_ok']] as [$group, $cls, $label]):
                foreach ($group as $c): $s = $c['skill']; ?>
                <tr>
                    <td><strong><?= htmlspecialchars((string)$s['name']) ?></strong><?php if ((int)$s['critical'] === 1): ?> <span class="pcm-chip is-warn"><?= __e('pcm.skills.critical') ?></span><?php endif; ?>
                        <br><span class="pcm-empty"><?= htmlspecialchars(pcm_context_label($s, $options)) ?></span></td>
                    <td><span class="pcm-cov <?= $cls ?>"><?= __e($label) ?></span></td>
                    <td><span class="pcm-cov <?= $cls ?>"><?= htmlspecialchars(__('pcm.skills.of_needed', ['n' => $c['count'], 'm' => (int)$s['min_qualified']])) ?></span></td>
                    <td><?= $who($c['qualified']) ?></td>
                    <td><?= $who($c['trainers']) ?></td>
                </tr>
            <?php endforeach; endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</main>
</body>
</html>
