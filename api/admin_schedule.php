<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
include __DIR__ . '/../auth.php';
/* a JSON endpoint: require_perm() answered a refusal with a whole HTML page, which the schedule script read as
   "Could not reach the server" (OP-39) */
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('manage_settings');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/schedule_lib.php';
$pdo = get_wcc_db_connection();
wcc_schedule_ensure_schema($pdo);

header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    echo json_encode(['status' => 'error', 'message' => __('api.msg.invalid_json')]);
    exit;
}
wcc_csrf_require_json($input['csrf'] ?? null);

$action = $input['action'] ?? '';

$upsertSql = "
    INSERT INTO user_schedules (user_id, shift_date, shift_start, shift_end, shift_type, notes)
    VALUES (?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE
    shift_start = VALUES(shift_start), shift_end = VALUES(shift_end), shift_type = VALUES(shift_type), notes = VALUES(notes)
";

try {
    if ($action === 'update_settings') {
        $weekends = isset($input['show_weekends']) && (string)$input['show_weekends'] === '1' ? '1' : '0';
        $entries = wcc_schedule_parse_holiday_entries($input['holidays'] ?? []);
        $dates = [];
        $labels = [];
        foreach ($entries as $e) {
            $dates[] = $e['date'];
            $lab = $e['label'];
            if ($lab !== '') {
                $labels[$e['date']] = $lab;
            }
        }
        $holidays = json_encode(array_values($dates));
        $holidayLabels = json_encode($labels, JSON_UNESCAPED_UNICODE);
        $colorsRaw = $input['schedule_colors'] ?? null;

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Schedule', ?, ?) ON DUPLICATE KEY UPDATE setting_value = ?");
        $stmt->execute(['schedule_show_weekends', $weekends, $weekends]);
        $stmt->execute(['plant_holidays', $holidays, $holidays]);
        $stmt->execute(['plant_holiday_labels', $holidayLabels, $holidayLabels]);
        if ($colorsRaw !== null) {
            $merged = wcc_schedule_merge_colors($colorsRaw);
            $colorsJson = json_encode($merged);
            $stmt->execute(['schedule_colors', $colorsJson, $colorsJson]);
        }
        $pdo->commit();
        echo json_encode(['status' => 'success']);
    } elseif ($action === 'assign_shift') {
        $row = wcc_schedule_prepare_write($input);
        if (!$row) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.missing_required_fields')]);
            exit;
        }
        $pdo->beginTransaction();
        wcc_schedule_apply_pto($pdo, $row['user_id'], $row['shift_date'], $row['shift_type']);
        wcc_schedule_write_cell($pdo, $row);   /* the one cell writer (inc/schedule_lib.php) */
        $pdo->commit();
        echo json_encode(['status' => 'success']);
    } elseif ($action === 'batch_assign_shifts') {
        $shifts = $input['shifts'] ?? [];
        if (!is_array($shifts)) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.shifts_must_be_an_array')]);
            exit;
        }
        $pdo->beginTransaction();
        $wrote = 0;
        foreach ($shifts as $s) {
            if (!is_array($s)) continue;
            $row = wcc_schedule_prepare_write($s);
            if (!$row) continue;
            wcc_schedule_apply_pto($pdo, $row['user_id'], $row['shift_date'], $row['shift_type']);
            wcc_schedule_write_cell($pdo, $row);
            $wrote++;
        }
        $pdo->commit();
        echo json_encode(['status' => 'success', 'count' => $wrote]);
    } elseif ($action === 'toggle_roster') {
        $roster_data = $input['roster_data'] ?? [];
        if (!is_array($roster_data)) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.invalid_roster')]);
            exit;
        }
        if (count($roster_data) === 0) {
            if (empty($input['confirm_wipe'])) {
                echo json_encode(['status' => 'error', 'message' => __('api.msg.roster_save_would_clear_everyone_confirm_wipe_to_156a')]);
                exit;
            }
            $pdo->exec("UPDATE users SET in_master_schedule = 0");
            echo json_encode(['status' => 'success']);
            exit;
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE users SET in_master_schedule = ?, schedule_type = ? WHERE user_id = ?");
        foreach ($roster_data as $data) {
            if (!is_array($data) || empty($data['user_id'])) continue;
            $in_sched = !empty($data['in_master_schedule']) ? 1 : 0;
            $type = in_array($data['schedule_type'] ?? '', ['shift', 'central'], true) ? $data['schedule_type'] : 'shift';
            $stmt->execute([$in_sched, $type, (int)$data['user_id']]);
        }
        $pdo->commit();
        echo json_encode(['status' => 'success']);
    } elseif ($action === 'clone_rolling_scheme') {
        $source_user = (int)($input['source_user'] ?? 0);
        $source_start = (string)($input['source_start'] ?? '');
        $source_end = (string)($input['source_end'] ?? '');
        $target_users = $input['target_users'] ?? [];
        $roll_until = (string)($input['roll_until'] ?? '');

        if (!$source_user || !wcc_schedule_valid_date($source_start) || !wcc_schedule_valid_date($source_end) || !is_array($target_users) || empty($target_users) || !wcc_schedule_valid_date($roll_until)) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.missing_fields')]);
            exit;
        }
        if ($source_start > $source_end) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.start_date_after_end_date')]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT shift_date, shift_start, shift_end, shift_type, notes FROM user_schedules WHERE user_id = ? AND shift_date BETWEEN ? AND ? ORDER BY shift_date ASC");
        $stmt->execute([$source_user, $source_start, $source_end]);
        $source_shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sStart = new DateTime($source_start);
        $sEnd = new DateTime($source_end);
        $patternLength = $sStart->diff($sEnd)->days + 1;

        $patternMap = [];
        foreach ($source_shifts as $ss) {
            $diff = (new DateTime($ss['shift_date']))->diff($sStart)->days;
            $patternMap[$diff] = $ss;
        }

        $pdo->beginTransaction();
        $insStmt = $pdo->prepare($upsertSql);
        $rollEnd = new DateTime($roll_until);

        foreach ($target_users as $target_id) {
            $target_id = (int)$target_id;
            if ($target_id <= 0) continue;
            $currentDate = new DateTime($source_start);
            $dayOffset = 0;
            while ($currentDate <= $rollEnd) {
                $pIndex = $dayOffset % $patternLength;
                if (isset($patternMap[$pIndex])) {
                    $p = $patternMap[$pIndex];
                    $type = wcc_schedule_normalize_type((string)$p['shift_type']);
                    $iso = $currentDate->format('Y-m-d');
                    wcc_schedule_apply_pto($pdo, $target_id, $iso, $type);
                    $insStmt->execute([
                        $target_id,
                        $iso,
                        $p['shift_start'],
                        $p['shift_end'],
                        $type,
                        $p['notes']
                    ]);
                }
                $currentDate->modify('+1 day');
                $dayOffset++;
            }
        }
        $pdo->commit();
        echo json_encode(['status' => 'success']);
    } else {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.unknown_action')]);
    }
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $msg = __('api.msg.could_not_save_the_schedule');
    echo json_encode(['status' => 'error', 'message' => $msg]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[WCC schedule] admin: ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => __('api.msg.database_error')]);
}
