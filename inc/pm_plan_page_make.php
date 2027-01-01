<?php
/* OP-105: "make the plan" on _maint/pm_plan.php - what to plan, the numbers it would give, and the button. The page checked manage_pm.
   Uses the page's $pdo, $e, $num, $today, $self, $csrf, $options, $months. */
require_once __DIR__ . '/i18n.php';
/**
 * @var PDO $pdo
 * @var callable(mixed): int $num
 * @var string $today
 * @var string $self
 * @var string $csrf
 * @var callable(array<string,mixed>): array{missing:bool, create:bool, group:?int} $options
 * @var array<int,string> $months
 * @var callable(mixed): string $e
 */
$years = wcc_pm_plan_years($today);
$yr = in_array($num($_GET['year'] ?? ''), $years, true) ? $num($_GET['year']) : ((int)substr($today, 5, 2) >= 9 ? $years[1] : $years[0]);
$opt = $options($_GET);
$groups = wcc_pm_plan_groups($pdo);
$set = wcc_pm_plan_settings($pdo);
?>
    <section class="pmp-panel" aria-labelledby="pmMakeTitle">
        <h2 id="pmMakeTitle"><?= __e('pm_plan.make') ?></h2>
        <p class="pmp-note"><?= __e('pm_plan.make_intro') ?></p>
        <form method="get" action="<?= $self ?>" class="pmp-form" id="pmMakeForm">
            <input type="hidden" name="view" value="make"><input type="hidden" name="preview" value="1">
            <label class="pmp-short"><?= __e('pm_plan.year') ?><select name="year"><?php foreach ($years as $y): ?><option<?= $y === $yr ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select></label>
            <?php if ($groups !== []): ?>
            <label class="pmp-short"><?= __e('pm_plan.group') ?><select name="group"><option value=""><?= __e('pm_plan.all_machines') ?></option>
                <?php foreach ($groups as $id => $g): ?><option value="<?= $id ?>"<?= $opt['group'] === $id ? ' selected' : '' ?>><?= $e($g['name']) ?></option><?php endforeach; ?>
                <option value="0"<?= $opt['group'] === 0 ? ' selected' : '' ?>><?= __e('pm_plan.other_machines') ?></option></select></label>
            <?php endif; ?>
            <fieldset><legend><?= __e('pm_plan.what') ?></legend>
                <label class="pmp-choice"><input type="radio" name="what" value="all"<?= $opt['missing'] ? '' : ' checked' ?>> <span><?= __e('pm_plan.what_all') ?></span></label>
                <label class="pmp-choice"><input type="radio" name="what" value="missing"<?= $opt['missing'] ? ' checked' : '' ?>> <span><?= __e('pm_plan.what_missing') ?></span></label>
            </fieldset>
            <label class="pmp-choice"><input type="checkbox" name="create" value="1"<?= $opt['create'] ? ' checked' : '' ?>> <span><?= __e('pm_plan.create') ?></span></label>
            <button type="submit" class="pill-btn pill-success"><?= __e('pm_plan.preview') ?></button>
        </form>
    </section>
<?php if (($_GET['preview'] ?? '') === '1'):
    $b = wcc_pm_plan_build($pdo, $yr, $opt, $today);
    $sum = static fn(string $k): int => array_sum(array_column($b['months'], $k));
    $new = $sum('new'); ?>
    <section class="pmp-panel" aria-labelledby="pmPrevTitle" id="pmPlanPreview">
        <h2 id="pmPrevTitle"><?= __e('pm_plan.preview_title', ['year' => $yr]) ?></h2>
        <?php if (!empty($b['too_many'])): ?><p class="pmp-err"><?= __e('pm_plan.err.too_many') ?></p>
        <?php else: ?>
        <div class="pmp-table-wrap"><table class="pmp-prev">
            <thead><tr><th scope="col"><?= __e('pm_plan.month') ?></th><th scope="col"><?= __e('pm_plan.c_new') ?></th><th scope="col"><?= __e('pm_plan.c_kept') ?></th><th scope="col"><?= __e('pm_plan.c_removed') ?></th><th scope="col"><?= __e('pm_plan.hours') ?></th></tr></thead>
            <tbody><?php foreach ($b['months'] as $m => $x): ?><tr data-m="<?= $m ?>"><th scope="row"><?= $e($months[$m]) ?></th><td><?= $x['new'] ?></td><td><?= $x['kept'] ?></td><td><?= $x['removed'] ?></td><td><?= $e(wcc_pm_plan_hours($x['minutes'])) ?></td></tr><?php endforeach; ?></tbody>
            <tfoot><tr><th scope="row"><?= __e('pm_plan.sum') ?></th><td><?= $new ?></td><td><?= $sum('kept') ?></td><td><?= $sum('removed') ?></td><td><?= $e(wcc_pm_plan_hours($sum('minutes'))) ?></td></tr></tfoot>
        </table></div>
        <ul class="pmp-facts">
            <?php foreach (['early' => $b['early'], 'create' => count($b['create']), 'over' => $b['over'], 'free' => $b['free'], 'no_interval' => $b['no_interval'], 'no_schedule' => $b['no_schedule'] - count(array_unique(array_column($b['create'], 'equip_id')))] as $k => $n):
                if ($n < 1) { continue; }
                $t = match ($k) { 'early' => __n('pm_plan.fact.early', $n, ['year' => $yr]), 'create' => __n('pm_plan.fact.create', $n), 'over' => __n('pm_plan.fact.over', $n), 'free' => __n('pm_plan.fact.free', $n),
                    'no_interval' => __n('pm_plan.fact.no_interval', $n), default => __n('pm_plan.fact.no_schedule', $n) }; ?>
            <li data-fact="<?= $k ?>"><?= $e($t) ?></li><?php endforeach; ?>
            <?php if ($set['holidays'] && array_filter(array_keys(wcc_pm_plan_calendar($pdo, $set)['holidays']), static fn(string $d): bool => str_starts_with($d, $yr . '-')) === []): ?><li data-fact="no_holidays"><?= __e('pm_plan.fact.no_holidays', ['year' => $yr]) ?></li><?php endif; ?>
            <li><?= __e('pm_plan.fact.keep') ?></li>
            <li><?= __e('pm_plan.fact.orders', ['date' => wcc_pm_plan_day(wcc_pm_plan_horizon($set['lead'], $today))]) ?></li>
        </ul>
        <?php if ($new + $sum('removed') + $b['early'] + count($b['adopt']) + count($b['hold']) === 0): ?><p id="pmPlanNothing"><strong><?= __e('pm_plan.nothing') ?></strong></p>
        <?php else: ?>
        <form method="post" action="<?= $self ?>" id="pmPlanMake"><?= $csrf ?><input type="hidden" name="action" value="make"><input type="hidden" name="hash" value="<?= $e($b['hash']) ?>">
            <input type="hidden" name="year" value="<?= $yr ?>"><input type="hidden" name="what" value="<?= $opt['missing'] ? 'missing' : 'all' ?>"><input type="hidden" name="create" value="<?= $opt['create'] ? '1' : '' ?>"><input type="hidden" name="group" value="<?= $e($opt['group'] ?? '') ?>">
            <button type="submit" class="pill-btn pill-success"><?= __e('pm_plan.apply', ['year' => $yr]) ?></button></form>
        <?php endif; endif; ?>
    </section>
<?php endif;
