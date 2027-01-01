<?php
/**
 * What a new order will hold (OP-106), before it is made: the closest checklists of a machine, and for a machine with a checklist
 * the tasks per level, the parts and the safety note. The same composing as the order itself (inc/pm_levels.php). Reads only.
 *
 * GET machine, level (optional), checklist (optional), parts[] (optional part ids of the schedule)
 * -> { status, standards: [{level_id, checklist_id, title, scope}], order: null | {levels: [{name, title, own, tasks: [{text, mins}]}],
 *      missing: [level names], twice, minutes, parts: [{name, qty}], safety_note} }
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_login();
/* whoever makes schedules or orders */
if (!can('manage_pm') && !can('manage_settings') && !can('manage_equipment')) { api_guard_perm('manage_work_orders'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pm_levels.php';

$id = static fn(string $k): ?int => is_string($_GET[$k] ?? null) && ctype_digit($_GET[$k]) && (int)$_GET[$k] > 0 ? (int)$_GET[$k] : null;
try {
    $pdo = get_wcc_db_connection();
    $machine = $id('machine');
    if ($machine === null) {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => __('pm_setup.err.no_equipment')]);
        exit;
    }
    $standards = [];
    foreach (wcc_pm_standards($pdo, $machine) as $level => $s) { $standards[] = ['level_id' => $level] + $s; }
    $order = null;
    if ($id('checklist') !== null) {
        $parts = array_values(array_filter(array_map(static fn($v): int => is_string($v) && ctype_digit($v) ? (int)$v : 0, (array)($_GET['parts'] ?? []))));
        $c = wcc_pm_compose($pdo, $machine, $id('checklist'), $id('level'), json_encode($parts));
        $levels = [];
        foreach ($c['levels'] as $l) {
            if ($l['checklist_id'] === null) { continue; }
            $levels[] = ['name' => $l['name'], 'title' => $l['title'], 'own' => $l['own'],
                         'tasks' => array_values(array_map(static fn(array $t): array => ['text' => (string)$t['task_desc'], 'mins' => (int)$t['expected_time_mins']],
                             array_filter($c['tasks'], static fn(array $t): bool => !isset($t['level_name']) || $t['level_id'] === $l['level_id'])))];
        }
        if ($levels === []) {   /* a checklist without a level */
            $levels[] = ['name' => '', 'title' => '', 'own' => true, 'tasks' => array_map(static fn(array $t): array => ['text' => (string)$t['task_desc'], 'mins' => (int)$t['expected_time_mins']], $c['tasks'])];
        }
        $order = ['levels' => $levels, 'missing' => $c['missing'], 'twice' => $c['twice'], 'minutes' => $c['minutes'],
                  'parts' => array_map(static fn(array $p): array => ['name' => $p['name'], 'qty' => $p['qty']], wcc_pm_parts_named($pdo, $c['parts_json'])), 'safety_note' => $c['safety_note']];
    }
    echo json_encode(['status' => 'success', 'standards' => $standards, 'order' => $order], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('[WCC pm_preview] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('api.msg.database_error')]);
}
