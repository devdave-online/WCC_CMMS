<?php
/**
 * How the yearly plan is made (OP-105): the settings, the groups and the shut-down periods, saved from the plan's own page.
 * Every save is checked, audited and answered with an error in words, or null. manage_pm; the page checks it.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pm_plan.php';

const WCC_PM_PLAN_DAY_MINUTES_MAX = 60000;

/** Orders ahead, effort, free days. Fields: lead, effort, minutes, holidays, days_mode (calendar|own), weekdays[], cat_minutes[id]. */
function wcc_pm_plan_settings_save(PDO $pdo, array $in): ?string
{
    $s = static fn(string $k): string => is_scalar($in[$k] ?? null) ? trim((string)$in[$k]) : '';
    if (!in_array($s('lead'), WCC_PM_PLAN_LEADS, true) || !in_array($s('effort'), ['checklist', 'category'], true)) { return __('pm_plan.err.setting'); }
    if (!ctype_digit($s('minutes')) || (int)$s('minutes') < 1 || (int)$s('minutes') > 10000) { return __('pm_plan.err.minutes'); }
    $days = [];
    if ($s('days_mode') === 'own') {
        foreach (is_array($in['weekdays'] ?? null) ? $in['weekdays'] : [] as $d) { if (is_string($d) && preg_match('/^[1-7]$/', $d) === 1) { $days[(int)$d] = (int)$d; } }
        if ($days === []) { return __('pm_plan.err.weekdays'); }
        sort($days);
    }
    $cats = [];
    foreach (is_array($in['cat_minutes'] ?? null) ? $in['cat_minutes'] : [] as $id => $v) {
        $v = is_string($v) ? trim($v) : '';
        if ($v !== '' && (!ctype_digit($v) || (int)$v < 1 || (int)$v > 10000)) { return __('pm_plan.err.minutes'); }
        $cats[(int)$id] = $v === '' ? null : (int)$v;
    }
    return wcc_pm_tx($pdo, static function () use ($pdo, $s, $days, $cats): ?string {
        $was = wcc_pm_plan_settings($pdo);
        $now = ['lead' => $s('lead'), 'effort' => $s('effort'), 'minutes' => (int)$s('minutes'), 'holidays' => $s('holidays') === '1', 'weekdays' => $days, 'rest' => $was['rest']];
        $catWas = array_map(static fn($v): ?int => $v !== null ? (int)$v : null, $pdo->query('SELECT category_id, pm_minutes FROM equipment_categories')->fetchAll(PDO::FETCH_KEY_PAIR));
        $cats = array_filter(array_intersect_key($cats, $catWas), static fn(?int $v, int $id): bool => $catWas[$id] !== $v, ARRAY_FILTER_USE_BOTH);
        if ($was === $now && $cats === []) { return null; }
        $st = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Maintenance', ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        foreach (['lead' => $now['lead'], 'effort' => $now['effort'], 'minutes' => (string)$now['minutes'], 'holidays' => $now['holidays'] ? '1' : '0', 'weekdays' => (string)json_encode($days)] as $k => $v) { $st->execute(['pm.plan.' . $k, $v]); }
        $up = $pdo->prepare('UPDATE equipment_categories SET pm_minutes = ? WHERE category_id = ?');
        foreach ($cats as $id => $v) { $up->execute([$v, $id]); }
        wcc_audit_log('pm_plan.settings', 'app_settings', 'pm.plan', $was + ['category_minutes' => array_intersect_key($catWas, $cats)], $now + ['category_minutes' => $cats], 'Yearly plan');
        return null;
    });
}

/** The way a group is planned, from its form. Fields: use_pattern, pattern[level][] = month, spread, day_hours. @return array<string,mixed>|string */
function wcc_pm_plan_way_in(PDO $pdo, array $in): array|string
{
    $hours = is_scalar($in['day_hours'] ?? null) ? str_replace(',', '.', trim((string)$in['day_hours'])) : '';
    if ($hours !== '' && (!is_numeric($hours) || (float)$hours < 0 || (float)$hours * 60 > WCC_PM_PLAN_DAY_MINUTES_MAX)) { return __('pm_plan.err.day_hours'); }
    $spread = is_string($in['spread'] ?? null) ? $in['spread'] : '';
    if (!in_array($spread, WCC_PM_PLAN_SPREADS, true)) { return __('pm_plan.err.setting'); }
    $way = wcc_pm_plan_way(['use_pattern' => ($in['use_pattern'] ?? '') === '1', 'pattern' => is_array($in['pattern'] ?? null) ? $in['pattern'] : [], 'spread' => $spread, 'day_minutes' => (int)round((float)$hours * 60)]);
    $way['pattern'] = array_intersect_key($way['pattern'], wcc_pm_levels($pdo));
    if ($way['use_pattern'] && $way['pattern'] === []) { return __('pm_plan.err.pattern'); }
    return $way;
}

/** Machines in no group. */
function wcc_pm_plan_rest_save(PDO $pdo, array $in): ?string
{
    $way = wcc_pm_plan_way_in($pdo, $in);
    if (is_string($way)) { return $way; }
    $was = wcc_pm_plan_settings($pdo)['rest'];
    if ($was === $way) { return null; }
    $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Maintenance', 'pm.plan.rest', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([json_encode($way)]);
    wcc_audit_log('pm_plan.settings', 'app_settings', 'pm.plan.rest', $was, $way, 'Yearly plan');
    return null;
}

/** Add or change a group. Fields: group_id (0 = new), name, workshops[], lines[] and those of wcc_pm_plan_way_in(). A workshop or line of another group is refused. */
function wcc_pm_plan_group_save(PDO $pdo, array $in): ?string
{
    $id = is_string($in['group_id'] ?? null) && ctype_digit($in['group_id']) ? (int)$in['group_id'] : 0;
    $name = is_string($in['name'] ?? null) ? trim((string)$in['name']) : '';
    if ($name === '' || mb_strlen($name, 'UTF-8') > 100) { return __('pm_plan.err.group_name'); }
    $way = wcc_pm_plan_way_in($pdo, $in);
    if (is_string($way)) { return $way; }
    $ids = static fn(string $k): array => array_values(array_unique(array_map('intval', array_filter(is_array($in[$k] ?? null) ? $in[$k] : [], static fn($v): bool => is_string($v) && ctype_digit($v)))));
    $shops = $ids('workshops');
    $lines = $ids('lines');
    if ($shops === [] && $lines === []) { return __('pm_plan.err.group_empty'); }
    return wcc_pm_tx($pdo, static function () use ($pdo, $id, $name, $way, $shops, $lines): ?string {
        $pdo->query('SELECT group_id FROM pm_plan_groups FOR UPDATE')->fetchAll();
        $groups = wcc_pm_plan_groups($pdo);
        if ($id > 0 && !isset($groups[$id])) { return __('pm_plan.err.group_gone'); }
        foreach ($groups as $gid => $g) {
            if ($gid === $id) { continue; }
            if (mb_strtolower((string)$g['name'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) { return __('pm_plan.err.group_taken', ['name' => $name]); }
            if (array_intersect($g['workshops'], $shops) !== [] || array_intersect($g['lines'], $lines) !== []) { return __('pm_plan.err.member_taken', ['name' => $g['name']]); }
        }
        $row = [$name, $way['use_pattern'] ? 1 : 0, json_encode((object)$way['pattern']), $way['spread'], $way['day_minutes']];
        if ($id > 0) {
            $pdo->prepare('UPDATE pm_plan_groups SET name = ?, use_pattern = ?, pattern = ?, spread = ?, day_minutes = ? WHERE group_id = ?')->execute([...$row, $id]);
            $pdo->prepare('DELETE FROM pm_plan_group_members WHERE group_id = ?')->execute([$id]);
        } else {
            $pdo->prepare('INSERT INTO pm_plan_groups (name, use_pattern, pattern, spread, day_minutes, sort_order) SELECT ?, ?, ?, ?, ?, COALESCE(MAX(sort_order), 0) + 1 FROM pm_plan_groups')->execute($row);
        }
        $gid = $id > 0 ? $id : (int)$pdo->lastInsertId();
        $st = $pdo->prepare('INSERT INTO pm_plan_group_members (group_id, workshop_id, line_id) VALUES (?, ?, ?)');
        foreach ($shops as $s) { $st->execute([$gid, $s, null]); }
        foreach ($lines as $l) { $st->execute([$gid, null, $l]); }
        wcc_audit_log($id > 0 ? 'pm_plan.group_update' : 'pm_plan.group_create', 'pm_plan_groups', (string)$gid, $groups[$id] ?? null, ['name' => $name, 'workshops' => $shops, 'lines' => $lines] + $way, 'Yearly plan');
        return null;
    });
}

/** Its machines are in no group then; days already planned stay. */
function wcc_pm_plan_group_delete(PDO $pdo, int $id): ?string
{
    $g = wcc_pm_plan_groups($pdo)[$id] ?? null;
    if ($g === null) { return __('pm_plan.err.group_gone'); }
    $pdo->prepare('DELETE FROM pm_plan_groups WHERE group_id = ?')->execute([$id]);
    wcc_audit_log('pm_plan.group_delete', 'pm_plan_groups', (string)$id, $g, null, 'Yearly plan');
    return null;
}

/** Fields: name, date_from, date_to, group (empty = every group). */
function wcc_pm_plan_closure_add(PDO $pdo, array $in): ?string
{
    $s = static fn(string $k): string => is_string($in[$k] ?? null) ? trim((string)$in[$k]) : '';
    $day = static function (string $v): bool { $d = DateTime::createFromFormat('!Y-m-d', $v); return $d !== false && $d->format('Y-m-d') === $v; };
    if ($s('name') === '' || mb_strlen($s('name'), 'UTF-8') > 100) { return __('pm_plan.err.closure_name'); }
    if (!$day($s('date_from')) || !$day($s('date_to')) || $s('date_to') < $s('date_from') || wcc_pm_days_apart($s('date_from'), $s('date_to')) > 366) { return __('pm_plan.err.closure_dates'); }
    $group = ctype_digit($s('group')) && (int)$s('group') > 0 ? (int)$s('group') : null;
    if ($group !== null && !isset(wcc_pm_plan_groups($pdo)[$group])) { return __('pm_plan.err.group_gone'); }
    $pdo->prepare('INSERT INTO pm_plan_closures (name, date_from, date_to, group_id) VALUES (?, ?, ?, ?)')->execute([$s('name'), $s('date_from'), $s('date_to'), $group]);
    wcc_audit_log('pm_plan.closure_add', 'pm_plan_closures', (string)$pdo->lastInsertId(), null, ['name' => $s('name'), 'from' => $s('date_from'), 'to' => $s('date_to'), 'group' => $group], 'Yearly plan');
    return null;
}

function wcc_pm_plan_closure_delete(PDO $pdo, int $id): void
{
    $st = $pdo->prepare('SELECT name, date_from, date_to, group_id FROM pm_plan_closures WHERE closure_id = ?');
    $st->execute([$id]);
    $was = $st->fetch(PDO::FETCH_ASSOC);
    if (!$was) { return; }
    $pdo->prepare('DELETE FROM pm_plan_closures WHERE closure_id = ?')->execute([$id]);
    wcc_audit_log('pm_plan.closure_delete', 'pm_plan_closures', (string)$id, $was, null, 'Yearly plan');
}
