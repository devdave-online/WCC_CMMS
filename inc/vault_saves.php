<?php
/**
 * The setup-vault saves that must not erase what they do not edit (OP-59, 2026-10-15).
 *
 * Found by reading the code, then reproduced over HTTPS before anything was changed:
 *   1. every equipment save wrote equipment.workshop_name / line_name from POST fields the form never had, so
 *      each save blanked the stored names that tickets, the maintenance-record export, labels and the daily and
 *      weekly reports print;
 *   2. the tooling form offered 8 fixed categories while the toolings use other values, so saving any tooling
 *      wrote NULL over a category the person never touched;
 *   3. a PM action code's category was never written at all;
 *   4. saving an equipment's PM schedules deleted them all and inserted new rows: new ids (work orders'
 *      pm_schedule_id and PCM pm_plan responsibilities then point at nothing, and the engine's open-work dedupe
 *      stops seeing the open work), and next_run_date, last_run_*, level, cycle interval and target,
 *      description, parts, assignee, active and created_at were gone - a re-created row has no next_run_date,
 *      so it never fired again.
 *
 * David's decisions (2026-10-15): the names come from the workshop and line tables by id, server-side, on every
 * create and update, web form and REST alike; the tooling category is free text with the categories in use as
 * suggestions and is never overwritten unless the person changed it; the PM category is saved; schedules are
 * updated in place - ids and history kept, rows added only for new schedules, removed only when removed.
 *
 * Guarded by _audit/verify_setup_saves.php (HTTPS, baits, and mutation probes that plant each old behaviour).
 */

require_once __DIR__ . '/audit.php';

/** Longest category the toolings table holds (varchar(80)); this database has no STRICT mode, so more is cut silently. */
const WCC_TOOLING_CATEGORY_MAX = 80;
/** pm_action_codes.category is varchar(100). */
const WCC_PM_ACTION_CATEGORY_MAX = 100;

/**
 * An id from a form or a JSON body: null when empty, a positive int, or false when it is neither.
 *
 * @param mixed $raw
 * @return int|null|false
 */
function wcc_vault_id($raw)
{
    if ($raw === null || $raw === '') {
        return null;
    }
    if (is_int($raw)) {
        return $raw > 0 ? $raw : false;
    }
    if (is_string($raw) && ctype_digit($raw) && strlen($raw) <= 10 && (int)$raw > 0) {
        return (int)$raw;
    }
    return false;
}

/**
 * Where an equipment row is: the ids that will be stored and the name copies that go with them.
 *
 * A line belongs to exactly one workshop, so a line chosen without a workshop takes its own, and a line from
 * another workshop is refused rather than stored half-true. The names are always read from the tables by id.
 * When an id is empty and the stored row had no id either, the stored name is kept: the installer's import
 * writes names without ids, and a save that did not touch the location must not erase them.
 *
 * Error codes: workshop_not_found, line_not_found, line_in_other_workshop.
 *
 * @param array<string,mixed>|null $stored the row as stored now (null on create)
 * @return array{ok:bool, error:string, workshop_id:?int, line_id:?int, workshop_name:?string, line_name:?string}
 */
function wcc_equipment_location(PDO $pdo, ?int $workshopId, ?int $lineId, ?array $stored = null): array
{
    $out = ['ok' => false, 'error' => '', 'workshop_id' => null, 'line_id' => null,
            'workshop_name' => null, 'line_name' => null];

    if ($lineId !== null) {
        $st = $pdo->prepare('SELECT workshop_id, name FROM production_lines WHERE line_id = ?');
        $st->execute([$lineId]);
        $line = $st->fetch(PDO::FETCH_ASSOC);
        if (!$line) {
            $out['error'] = 'line_not_found';
            return $out;
        }
        $lineWorkshop = (int)$line['workshop_id'];
        if ($workshopId === null) {
            $workshopId = $lineWorkshop;
        } elseif ($workshopId !== $lineWorkshop) {
            $out['error'] = 'line_in_other_workshop';
            return $out;
        }
        $out['line_id']   = $lineId;
        $out['line_name'] = mb_substr((string)$line['name'], 0, 100, 'UTF-8');   /* equipment.line_name is varchar(100) */
    } elseif ($stored !== null && ($stored['line_id'] ?? null) === null) {
        $out['line_name'] = isset($stored['line_name']) ? (string)$stored['line_name'] : null;
    }

    if ($workshopId !== null) {
        $st = $pdo->prepare('SELECT name FROM workshops WHERE workshop_id = ?');
        $st->execute([$workshopId]);
        $name = $st->fetchColumn();
        if ($name === false) {
            $out['error'] = 'workshop_not_found';
            return $out;
        }
        $out['workshop_id']   = $workshopId;
        $out['workshop_name'] = mb_substr((string)$name, 0, 100, 'UTF-8');   /* varchar(100), like wcc_line_sync_machines */
    } elseif ($stored !== null && ($stored['workshop_id'] ?? null) === null) {
        $out['workshop_name'] = isset($stored['workshop_name']) ? (string)$stored['workshop_name'] : null;
    }

    $out['ok'] = true;
    return $out;
}

/** The distinct tooling categories in use, for the form's suggestions. */
function wcc_tooling_categories_in_use(PDO $pdo): array
{
    return $pdo->query("SELECT DISTINCT category FROM toolings
                         WHERE category IS NOT NULL AND category <> '' ORDER BY category")
               ->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * The tooling category a save should store.
 *
 * write = false means "leave the stored category exactly as it is": on an update when the field was not sent at
 * all, or was sent unchanged. That is what keeps a category nobody touched, whatever the form looks like.
 * Error codes: not_text, too_long.
 *
 * @param array<string,mixed> $src $_POST or a JSON body
 * @return array{ok:bool, write:bool, value:?string, error:string}
 */
function wcc_tooling_category_input(array $src, ?string $stored, bool $isUpdate): array
{
    if (!array_key_exists('category', $src)) {
        return ['ok' => true, 'write' => !$isUpdate, 'value' => null, 'error' => ''];
    }
    $raw = $src['category'];
    if ($raw !== null && !is_string($raw)) {
        return ['ok' => false, 'write' => false, 'value' => null, 'error' => 'not_text'];
    }
    $v = trim((string)$raw);
    if (mb_strlen($v, 'UTF-8') > WCC_TOOLING_CATEGORY_MAX) {
        return ['ok' => false, 'write' => false, 'value' => null, 'error' => 'too_long'];
    }
    if ($isUpdate && $v === trim((string)$stored)) {
        return ['ok' => true, 'write' => false, 'value' => $stored, 'error' => ''];
    }
    return ['ok' => true, 'write' => true, 'value' => $v === '' ? null : $v, 'error' => ''];
}

/**
 * The PM action-code categories a person may pick: GLOBAL_DEFAULT first, then every category that has a code
 * rule or is already used by an action code - so a stored category is always one of the choices.
 *
 * @return list<string>
 */
function wcc_pm_action_categories(PDO $pdo): array
{
    $rules = $pdo->query("SELECT DISTINCT category FROM uuid_rules
                           WHERE target_entity = 'PM_Action_Code' AND category IS NOT NULL AND category <> ''")
                 ->fetchAll(PDO::FETCH_COLUMN);
    $used  = $pdo->query("SELECT DISTINCT category FROM pm_action_codes
                           WHERE category IS NOT NULL AND category <> ''")
                 ->fetchAll(PDO::FETCH_COLUMN);
    $all = array_values(array_unique(array_map('strval', array_merge($rules, $used))));
    $all = array_values(array_filter($all, static fn($c) => $c !== 'GLOBAL_DEFAULT'));
    sort($all, SORT_NATURAL | SORT_FLAG_CASE);
    array_unshift($all, 'GLOBAL_DEFAULT');
    return $all;
}

/**
 * The PM action-code category a save should store: empty means none (NULL; code generation then uses
 * GLOBAL_DEFAULT), anything else must be one of wcc_pm_action_categories(). Not sent on an update = keep.
 *
 * @param array<string,mixed> $src
 * @return array{ok:bool, write:bool, value:?string, error:string}
 */
function wcc_pm_action_category_input(PDO $pdo, array $src, ?string $stored, bool $isUpdate): array
{
    if (!array_key_exists('category', $src)) {
        return ['ok' => true, 'write' => !$isUpdate, 'value' => $isUpdate ? $stored : null, 'error' => ''];
    }
    $raw = $src['category'];
    if ($raw !== null && !is_string($raw)) {
        return ['ok' => false, 'write' => false, 'value' => null, 'error' => 'not_text'];
    }
    $v = trim((string)$raw);
    if ($v === '') {
        return ['ok' => true, 'write' => true, 'value' => null, 'error' => ''];
    }
    if (mb_strlen($v, 'UTF-8') > WCC_PM_ACTION_CATEGORY_MAX
        || ($v !== (string)$stored && !in_array($v, wcc_pm_action_categories($pdo), true))) {
        return ['ok' => false, 'write' => false, 'value' => null, 'error' => 'unknown'];
    }
    return ['ok' => true, 'write' => true, 'value' => $v, 'error' => ''];
}

/**
 * Save the PM schedules of one equipment the way its vault modal posts them, IN PLACE.
 *
 * The modal posts one row per schedule: pm_schedule_ids[] (empty for a row added in the modal), pm_titles[],
 * pm_frequencies[] and checklist_ids[]. A posted id keeps its row: only title, checklist and frequency are
 * written, and only when they changed, so next_run_date, last_run_*, level, cycles, description, parts,
 * assignee, active and created_at stay as they are - and so do the work orders and PCM responsibilities that
 * point at the id. A row without an id is created the one way every schedule is (DR-07 A3, inc/pm_setup.php
 * wcc_pm_schedule_insert): due one interval from today, with its first work order, as PM setup makes it. A stored schedule whose id is not posted was removed by the person and is deleted.
 *
 * All or nothing: one bad row refuses the whole save. Error codes: no_equipment, bad_rows, bad_id,
 * foreign_schedule, duplicate_id, bad_title, bad_frequency, bad_checklist, no_checklist.
 *
 * @param array<string,mixed> $post
 * @return array{ok:bool, error:string, created:list<int>, updated:list<int>, deleted:list<int>, kept:list<int>, open_work?:list<array{wo_id:int, title:string, scheduled_date:?string, status:string}>}
 */
function wcc_pm_schedules_save(PDO $pdo, int $equipId, array $post): array
{
    $res = ['ok' => false, 'error' => '', 'created' => [], 'updated' => [], 'deleted' => [], 'kept' => []];

    $eq = $pdo->prepare('SELECT 1 FROM equipment WHERE equip_id = ? AND deleted_at IS NULL');
    $eq->execute([$equipId]);
    if ($equipId <= 0 || !$eq->fetchColumn()) {
        $res['error'] = 'no_equipment';
        return $res;
    }

    $cols = [];
    foreach (['pm_schedule_ids', 'pm_titles', 'pm_frequencies', 'checklist_ids'] as $k) {
        $v = $post[$k] ?? [];
        if (!is_array($v)) {
            $res['error'] = 'bad_rows';
            return $res;
        }
        $cols[$k] = array_values($v);
    }
    $n = max(count($cols['pm_titles']), count($cols['pm_frequencies']), count($cols['checklist_ids']));

    $st = $pdo->prepare('SELECT * FROM pm_schedules WHERE equipment_id = ?');
    $st->execute([$equipId]);
    $existing = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $existing[(int)$row['schedule_id']] = $row;
    }
    $checklistOk = $pdo->prepare('SELECT 1 FROM pm_checklists WHERE checklist_id = ?');

    $rows = [];
    $seen = [];
    for ($i = 0; $i < $n; $i++) {
        $sid = wcc_vault_id($cols['pm_schedule_ids'][$i] ?? null);
        if ($sid === false) { $res['error'] = 'bad_id'; return $res; }
        $sid = (int)$sid;
        if ($sid > 0) {
            if (!isset($existing[$sid])) { $res['error'] = 'foreign_schedule'; return $res; }
            if (isset($seen[$sid]))      { $res['error'] = 'duplicate_id';     return $res; }
            $seen[$sid] = true;
        }
        $title = $cols['pm_titles'][$i] ?? '';
        $title = is_string($title) ? trim($title) : '';
        if ($title === '' || mb_strlen($title, 'UTF-8') > 255) { $res['error'] = 'bad_title'; return $res; }
        $freqRaw = $cols['pm_frequencies'][$i] ?? '';
        $freq = is_string($freqRaw) || is_int($freqRaw) ? trim((string)$freqRaw) : '';
        if (!ctype_digit($freq) || (int)$freq < 1 || (int)$freq > 36500) { $res['error'] = 'bad_frequency'; return $res; }
        $cl = wcc_vault_id($cols['checklist_ids'][$i] ?? null);
        if ($cl === false) { $res['error'] = 'bad_checklist'; return $res; }
        if ($cl === null) {
            /* an existing schedule without a checklist (the PM configurator allows one) keeps what it has */
            if ($sid === 0) { $res['error'] = 'no_checklist'; return $res; }
            $cl = $existing[$sid]['checklist_id'] !== null ? (int)$existing[$sid]['checklist_id'] : null;
        } else {
            $checklistOk->execute([$cl]);
            if (!$checklistOk->fetchColumn()) { $res['error'] = 'bad_checklist'; return $res; }
        }
        $rows[] = ['schedule_id' => $sid, 'title' => $title, 'frequency_days' => (int)$freq, 'checklist_id' => $cl];
    }

    /* DR-07 (David 2026-10-22, "Refuse while open work"): a schedule with a Scheduled or In Progress work order is not
       deleted - the whole save is refused, naming the work orders. Deleting it used to leave them behind. */
    require_once __DIR__ . '/pm_setup.php';
    $open = wcc_pm_open_work($pdo, array_keys(array_diff_key($existing, $seen)));
    if ($open !== []) {
        $res['error'] = 'open_work';
        $res['open_work'] = array_merge(...array_values($open));
        return $res;
    }

    $pdo->beginTransaction();
    try {
        foreach ($existing as $sid => $before) {
            if (!isset($seen[$sid])) {
                $pdo->prepare('DELETE FROM pm_schedules WHERE schedule_id = ? AND equipment_id = ?')->execute([$sid, $equipId]);
                $res['deleted'][] = $sid;
                wcc_audit_log('pm_schedule.delete', 'pm_schedules', (string)$sid, $before, null, 'Equipment vault, equipment ' . $equipId);
            }
        }
        $upd = $pdo->prepare('UPDATE pm_schedules SET title = ?, checklist_id = ?, frequency_days = ?
                               WHERE schedule_id = ? AND equipment_id = ?');
        require_once __DIR__ . '/pm_setup.php';   /* DR-07 A3: a new row is made the one way a schedule is made */
        $clLevel = $pdo->prepare('SELECT level_id FROM pm_checklists WHERE checklist_id = ?');
        foreach ($rows as $r) {
            $sid = $r['schedule_id'];
            if ($sid > 0) {
                $b = $existing[$sid];
                $was = ['title' => (string)$b['title'],
                        'checklist_id' => $b['checklist_id'] !== null ? (int)$b['checklist_id'] : null,
                        'frequency_days' => $b['frequency_days'] !== null ? (int)$b['frequency_days'] : null];
                $now = ['title' => $r['title'], 'checklist_id' => $r['checklist_id'], 'frequency_days' => $r['frequency_days']];
                if ($was === $now) {
                    $res['kept'][] = $sid;
                    continue;
                }
                $upd->execute([$r['title'], $r['checklist_id'], $r['frequency_days'], $sid, $equipId]);
                $res['updated'][] = $sid;
                wcc_audit_log('pm_schedule.update', 'pm_schedules', (string)$sid,
                    array_diff_assoc($was, $now), array_diff_assoc($now, $was), 'Equipment vault, equipment ' . $equipId);
            } else {
                $clLevel->execute([$r['checklist_id']]);
                $lv = $clLevel->fetchColumn();
                $made = wcc_pm_schedule_insert($pdo, ['title' => $r['title'], 'desc' => '', 'equipment_id' => $equipId, 'parts_json' => (string)json_encode([]),
                    'checklist_id' => $r['checklist_id'], 'days' => $r['frequency_days'], 'level_id' => null, 'cycles' => null, 'next_cycles' => null,
                    'wo_level' => ($lv !== false && $lv !== null) ? (int)$lv : null]);
                $new = $made['schedule_id'];
                $res['created'][] = $new;
                wcc_audit_log('pm_schedule.create', 'pm_schedules', (string)$new, null,
                    ['equipment_id' => $equipId, 'title' => $r['title'], 'checklist_id' => $r['checklist_id'],
                     'frequency_days' => $r['frequency_days'], 'first_work_order' => $made['wo_id']], 'Equipment vault');
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    $res['ok'] = true;
    return $res;
}

/**
 * The columns that changed between two rows, as [before, after] for wcc_audit_log - only the keys in $after.
 *
 * @param array<string,mixed> $before
 * @param array<string,mixed> $after
 * @return array{0:array<string,mixed>, 1:array<string,mixed>}
 */
function wcc_vault_diff(array $before, array $after): array
{
    $b = [];
    $a = [];
    foreach ($after as $k => $v) {
        $old = $before[$k] ?? null;
        if ((string)($old ?? "\0null") !== (string)($v ?? "\0null")) {
            $b[$k] = $old;
            $a[$k] = $v;
        }
    }
    return [$b, $a];
}
