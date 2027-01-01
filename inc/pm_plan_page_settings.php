<?php
/* OP-105: "Settings" of _maint/pm_plan.php - orders ahead and effort, free days, groups. The page checked manage_pm.
   Uses the page's $pdo, $e, $self, $csrf, $levels, $months. Saved by inc/pm_plan_settings.php. */
require_once __DIR__ . '/i18n.php';
/**
 * @var PDO $pdo
 * @var callable(mixed): string $e
 * @var string $self
 * @var string $csrf
 * @var array<int, array<string,mixed>> $levels
 * @var array<int,string> $months
 * @var string $today
 */
require_once __DIR__ . '/kpi.php';
$set = wcc_pm_plan_settings($pdo);
$groups = wcc_pm_plan_groups($pdo);
$cal = wcc_pm_plan_calendar($pdo, ['holidays' => true, 'weekdays' => []] + $set);
$places = [];
foreach ($pdo->query('SELECT w.workshop_id, w.name AS shop, l.line_id, l.name AS line FROM workshops w LEFT JOIN production_lines l ON l.workshop_id = w.workshop_id ORDER BY w.display_order, w.name, l.name') as $r) {
    $places[(int)$r['workshop_id']]['name'] = (string)$r['shop'];
    if ($r['line_id'] !== null) { $places[(int)$r['workshop_id']]['lines'][(int)$r['line_id']] = (string)$r['line']; }
}
$dow = static fn(int $d): string => wcc_date('D', (int)strtotime('2026-01-04 +' . $d . ' day'));   /* 2026-01-04 is a Sunday, 1 = Monday */
$soon = count(array_filter(array_keys($cal['holidays']), static fn(string $d): bool => $d >= $today));

/* how a group is planned: the same fields for each group and for the machines in none */
$way = static function (array $w, string $id) use ($e, $levels, $months): void { ?>
    <fieldset><legend><?= __e('pm_plan.pattern') ?></legend>
        <label class="pmp-choice"><input type="radio" name="use_pattern" value="0"<?= $w['use_pattern'] ? '' : ' checked' ?>> <span><?= __e('pm_plan.pattern_own') ?></span></label>
        <label class="pmp-choice"><input type="radio" name="use_pattern" value="1"<?= $w['use_pattern'] ? ' checked' : '' ?>> <span><?= __e('pm_plan.pattern_months') ?></span></label>
        <div class="pmp-table-wrap pmp-pattern"><table><thead><tr><th scope="col"><?= __e('pm_plan.level') ?></th><?php foreach ($months as $m): ?><th scope="col"><?= $e($m) ?></th><?php endforeach; ?></tr></thead><tbody>
            <?php foreach ($levels as $lid => $l): ?><tr><th scope="row" dir="auto"><?= $e($l['name']) ?></th><?php foreach ($months as $k => $m): ?><td><label><span class="visually-hidden"><?= $e($l['name'] . ', ' . $m) ?></span><input type="checkbox" name="pattern[<?= $lid ?>][]" value="<?= $k ?>"<?= in_array($k, $w['pattern'][$lid] ?? [], true) ? ' checked' : '' ?>></label></td><?php endforeach; ?></tr><?php endforeach; ?>
        </tbody></table></div>
        <p class="pmp-note"><?= __e('pm_plan.pattern_note') ?></p>
    </fieldset>
    <fieldset><legend><?= __e('pm_plan.spread') ?></legend>
        <?php foreach (['even' => __('pm_plan.spread_even'), 'line' => __('pm_plan.spread_line'), 'same_day' => __('pm_plan.spread_same_day')] as $k => $t): ?>
        <label class="pmp-choice"><input type="radio" name="spread" value="<?= $k ?>"<?= $w['spread'] === $k ? ' checked' : '' ?>> <span><?= $e($t) ?></span></label><?php endforeach; ?>
    </fieldset>
    <label class="pmp-short" for="<?= $e($id) ?>h"><?= __e('pm_plan.day_hours') ?><input type="text" inputmode="decimal" id="<?= $e($id) ?>h" name="day_hours" maxlength="6" value="<?= $w['day_minutes'] > 0 ? $e(rtrim(rtrim(number_format($w['day_minutes'] / 60, 2, '.', ''), '0'), '.')) : '' ?>"></label>
    <p class="pmp-note"><?= __e('pm_plan.day_hours_note') ?></p>
<?php };
$form = static function (?array $g) use ($e, $self, $csrf, $places, $groups, $way): void {
    $id = (int)($g['id'] ?? 0);
    $taken = ['workshops' => [], 'lines' => []];
    foreach ($groups as $gid => $o) { if ($gid !== $id) { foreach (['workshops', 'lines'] as $k) { foreach ($o[$k] as $x) { $taken[$k][$x] = $o['name']; } } } }
    $box = static function (string $k, int $x, string $name) use ($g, $taken, $e): string {
        return '<label class="pmp-choice"><input type="checkbox" name="' . $k . '[]" value="' . $x . '"' . (in_array($x, $g[$k] ?? [], true) ? ' checked' : '') . (isset($taken[$k][$x]) ? ' disabled' : '') . '> <span dir="auto">' . $e($name)
            . (isset($taken[$k][$x]) ? ' <small>' . __e('pm_plan.in_group', ['name' => $taken[$k][$x]]) . '</small>' : '') . '</span></label>';
    }; ?>
    <form method="post" action="<?= $self ?>" class="pmp-form"><?= $csrf ?><input type="hidden" name="action" value="group"><input type="hidden" name="group_id" value="<?= $id ?>">
        <label class="pmp-short"><?= __e('pm_plan.group_name') ?><input type="text" name="name" maxlength="100" required value="<?= $e($g['name'] ?? '') ?>"></label>
        <fieldset><legend><?= __e('pm_plan.group_places') ?></legend><p class="pmp-note"><?= __e('pm_plan.group_places_note') ?></p>
            <div class="pmp-places"><?php foreach ($places as $sid => $p): ?><div><?= $box('workshops', $sid, $p['name']) ?><?php foreach ($p['lines'] ?? [] as $lid => $l): ?><div class="pmp-sub"><?= $box('lines', $lid, $l) ?></div><?php endforeach; ?></div><?php endforeach; ?></div>
        </fieldset>
        <?php $way($g ?? wcc_pm_plan_way([]), 'pmG' . $id); ?>
        <button type="submit" class="pill-btn pill-success"><?= __e('pm_plan.save') ?></button>
    </form>
<?php }; ?>
    <section class="pmp-panel" aria-labelledby="pmSetTitle"><h2 id="pmSetTitle"><?= __e('pm_plan.set_general') ?></h2>
        <form method="post" action="<?= $self ?>" class="pmp-form" id="pmPlanSettings"><?= $csrf ?><input type="hidden" name="action" value="settings">
            <label class="pmp-short"><?= __e('pm_plan.lead') ?><select name="lead"><?php foreach (['day' => __('pm_plan.lead_day'), 'week' => __('pm_plan.lead_week'), 'month' => __('pm_plan.lead_month'), 'two_months' => __('pm_plan.lead_two_months')] as $k => $t): ?><option value="<?= $k ?>"<?= $set['lead'] === $k ? ' selected' : '' ?>><?= $e($t) ?></option><?php endforeach; ?></select></label>
            <p class="pmp-note"><?= __e('pm_plan.lead_note') ?></p>
            <fieldset><legend><?= __e('pm_plan.effort') ?></legend>
                <label class="pmp-choice"><input type="radio" name="effort" value="checklist"<?= $set['effort'] === 'checklist' ? ' checked' : '' ?>> <span><?= __e('pm_plan.effort_checklist') ?></span></label>
                <label class="pmp-choice"><input type="radio" name="effort" value="category"<?= $set['effort'] === 'category' ? ' checked' : '' ?>> <span><?= __e('pm_plan.effort_category') ?></span></label>
                <label class="pmp-short"><?= __e('pm_plan.minutes') ?><input type="number" name="minutes" min="1" max="10000" required value="<?= $set['minutes'] ?>"></label>
                <details<?= $set['effort'] === 'category' ? ' open' : '' ?>><summary><?= __e('pm_plan.cat_minutes') ?></summary><div class="pmp-cats"><?php foreach ($pdo->query('SELECT category_id, name, pm_minutes FROM equipment_categories WHERE is_active = 1 OR pm_minutes IS NOT NULL ORDER BY name') as $c): ?>
                    <label><span dir="auto"><?= $e($c['name']) ?></span><input type="number" min="1" max="10000" name="cat_minutes[<?= (int)$c['category_id'] ?>]" value="<?= $e($c['pm_minutes'] ?? '') ?>"></label><?php endforeach; ?></div></details>
            </fieldset>
            <fieldset><legend><?= __e('pm_plan.free_days') ?></legend>
                <label class="pmp-choice"><input type="radio" name="days_mode" value="calendar"<?= $set['weekdays'] === [] ? ' checked' : '' ?>> <span><?= __e('pm_plan.days_calendar', ['days' => implode(', ', array_map($dow, $cal['weekdays']))]) ?></span></label>
                <label class="pmp-choice"><input type="radio" name="days_mode" value="own"<?= $set['weekdays'] !== [] ? ' checked' : '' ?>> <span><?= __e('pm_plan.days_own') ?></span></label>
                <div class="pmp-days"><?php for ($d = 1; $d <= 7; $d++): ?><label class="pmp-choice"><input type="checkbox" name="weekdays[]" value="<?= $d ?>"<?= in_array($d, $set['weekdays'] !== [] ? $set['weekdays'] : $cal['weekdays'], true) ? ' checked' : '' ?>> <span><?= $e($dow($d)) ?></span></label><?php endfor; ?></div>
                <label class="pmp-choice"><input type="checkbox" name="holidays" value="1"<?= $set['holidays'] ? ' checked' : '' ?>> <span><?= $e(__n('pm_plan.holidays', $soon)) ?></span></label>
            </fieldset>
            <button type="submit" class="pill-btn pill-success"><?= __e('pm_plan.save') ?></button>
        </form>
    </section>
    <section class="pmp-panel" aria-labelledby="pmCloseTitle" id="pmPlanClosures"><h2 id="pmCloseTitle"><?= __e('pm_plan.closures') ?></h2>
        <?php if ($cal['closures'] === []): ?><p class="pmp-note"><?= __e('pm_plan.closures_none') ?></p><?php endif; ?>
        <ul class="pmp-list"><?php foreach ($pdo->query('SELECT c.*, g.name AS group_name FROM pm_plan_closures c LEFT JOIN pm_plan_groups g ON g.group_id = c.group_id ORDER BY c.date_from, c.closure_id') as $c): ?>
            <li><span><strong dir="auto"><?= $e($c['name']) ?></strong> <?= $e(wcc_pm_plan_day((string)$c['date_from'])) ?> – <?= $e(wcc_pm_plan_day((string)$c['date_to'])) ?>, <span dir="auto"><?= $c['group_name'] !== null ? $e($c['group_name']) : __e('pm_plan.all_machines') ?></span></span>
                <form method="post" action="<?= $self ?>"><?= $csrf ?><input type="hidden" name="action" value="closure_delete"><input type="hidden" name="closure_id" value="<?= (int)$c['closure_id'] ?>"><button type="submit" class="pill-btn pill-sm" aria-label="<?= __e('pm_plan.delete_name', ['name' => $c['name']]) ?>"><?= __e('pm_plan.delete') ?></button></form></li><?php endforeach; ?></ul>
        <form method="post" action="<?= $self ?>" class="pmp-form pmp-inline"><?= $csrf ?><input type="hidden" name="action" value="closure">
            <label><?= __e('pm_plan.closure_name') ?><input type="text" name="name" maxlength="100" required></label>
            <label><?= __e('pm_plan.date_from') ?><input type="date" name="date_from" required></label><label><?= __e('pm_plan.date_to') ?><input type="date" name="date_to" required></label>
            <?php if ($groups !== []): ?><label><?= __e('pm_plan.group') ?><select name="group"><option value=""><?= __e('pm_plan.all_machines') ?></option><?php foreach ($groups as $gid => $g): ?><option value="<?= $gid ?>"><?= $e($g['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
            <button type="submit" class="pill-btn pill-success"><?= __e('pm_plan.closure_add') ?></button></form>
    </section>
    <section class="pmp-panel" aria-labelledby="pmGroupTitle" id="pmPlanGroups"><h2 id="pmGroupTitle"><?= __e('pm_plan.groups') ?></h2><p class="pmp-note"><?= __e('pm_plan.groups_note') ?></p>
        <?php foreach ($groups as $gid => $g): ?><details class="pmp-group" data-group="<?= $gid ?>"><summary dir="auto"><?= $e($g['name']) ?></summary><?php $form($g); ?>
            <form method="post" action="<?= $self ?>" class="pmp-del" data-confirm="<?= __e('pm_plan.group_delete_ask', ['name' => $g['name']]) ?>"><?= $csrf ?><input type="hidden" name="action" value="group_delete"><input type="hidden" name="group_id" value="<?= $gid ?>"><button type="submit" class="pill-btn"><?= __e('pm_plan.group_delete') ?></button></form></details><?php endforeach; ?>
        <details class="pmp-group" data-group="rest"><summary><?= __e($groups === [] ? 'pm_plan.all_machines' : 'pm_plan.other_machines') ?></summary>
            <form method="post" action="<?= $self ?>" class="pmp-form"><?= $csrf ?><input type="hidden" name="action" value="rest"><?php $way($set['rest'], 'pmRest'); ?><button type="submit" class="pill-btn pill-success"><?= __e('pm_plan.save') ?></button></form></details>
        <details class="pmp-group" data-group="new"><summary>+ <?= __e('pm_plan.group_new') ?></summary><?php $form(null); ?></details>
    </section>
<?php
