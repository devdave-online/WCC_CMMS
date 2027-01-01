<?php
/**
 * PPCL - running a process checklist and registering the record, SERVER-AUTHORITATIVE (rebuild of 2026-10-13).
 *
 * David's decision: the browser sends READINGS only. Everything that makes the record a quality record is decided
 * here: which parameters apply on this line (the configuration's per-line limit overrides), each parameter's
 * PASS / FAIL / N/A, the overall result, whether an out-of-limit value carries a valid engineer approval
 * (inc/ppcl_override.php, bound to caller, configuration, parameter and value), the record number (allocated
 * under a row lock, never reused), who filled it in (the signed-in account) and the signature's form and size.
 * The studio computed all of that in the browser and records.php stored what it was sent.
 *
 * A person's checklist in progress is a draft row keyed by (configuration, person) - migration 0060. The draft
 * holds the readings of each set, the engineer approvals the server issued, which set is current and the
 * sign-off fields; it is written only by the functions below and deleted when the record is registered.
 *
 * The qualification check (People & Competence, inc/pcm_gate.php) refuses nobody (David 2026-11-04, OP-101 D). What it finds is
 * recorded where the work starts - when the first reading is kept - and where it is REGISTERED, and the page shows the warning.
 *
 * SIGNATURES (OP-12, David 2026-10-14) - mandate or nothing, per set and per record:
 *   - a set whose requireSignature is ticked is signed WHEN IT IS FINISHED, on its own screen, by the person filling
 *     it in (complete_set refuses without the drawing); every engineer who approves an out-of-limit value in such a
 *     set draws a signature too, in the approval dialog, besides their password. An unticked set has no pad at all.
 *   - the configuration's require_record_signature ("sign off the record", 0064) makes the sign-off signature
 *     mandatory; unticked, the sign-off has no pad.
 *   - every drawing is kept with the signer's display name (the signed-in account, or the approver the server
 *     verified) and the SERVER time: in the draft as {png, at, userId, username, displayName}, in the record as the
 *     set's signature / signedAt / filledBy, the set's approverSignatures [] and the record's signature (signed by
 *     filledBy at createdAt).
 *   - a required signature that is missing refuses the registration, naming every set and signer
 *     (ppcl_exe_signature_gaps) - the run page and the device API alike. A set that is not ticked uses no signature:
 *     a drawing sent for it is not read. The record's own "signature" a device sends where the configuration does not
 *     mandate one is checked and kept, as before 0064 (devices send it "as today"); the page offers no pad there.
 * REGISTRATION LIMIT (OP-12 decision 6): a registration above the schedule's daily rate x the configuration's
 * allowance is accepted and flagged (inc/ppcl_overrate.php), inside the registering transaction.
 * HISTORY (OP-112): what happened with a value that was not OK is kept by the server in the run ("trail") and goes into
 * the record (parameterResults[].history), inc/ppcl_history.php. Nothing of it is read from a request.
 * PINS (OP-15): a pin is one person's (ppcl_s_config_pins, 0064); the shared ppcl_s_processes.pinned is not read.
 *
 * Pure functions: PDO and arguments in, arrays out. No echo, no exit, no headers.
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ppcl_core.php';
require_once __DIR__ . '/ppcl_override.php';
require_once __DIR__ . '/module_settings.php';
require_once __DIR__ . '/signin.php';
require_once __DIR__ . '/pcm_gate.php';
require_once __DIR__ . '/ppcl_overrate.php';
require_once __DIR__ . '/ppcl_override_queue.php';   /* X-10: approvals that wait for an engineer */
require_once __DIR__ . '/ppcl_history.php';          /* OP-112: what happened with a value that was not OK */

const PPCL_EXE_SIG_MAX_BYTES = 204800;       /* 200 KB, decoded */
const PPCL_EXE_BODY_MAX      = 1048576;      /* a request body: a signature plus readings */
const PPCL_EXE_SHIFTS        = ['Day', 'Evening', 'Night', 'A', 'B', 'C'];   /* when the configuration names no shifts */
const PPCL_EXE_SAMPLES_MAX   = 20;           /* readings per check (the configuration contract, inc/ppcl_params.php) */
const PPCL_EXE_TYPES         = ['number', 'text', 'textarea', 'select', 'checkbox', 'yesno', 'date', 'time', 'datetime-local'];
const PPCL_EXE_DOOR_START    = 'ppcl.start';  /* pcm gate: where the work starts */
const PPCL_EXE_DOOR_RECORD   = 'ppcl.record'; /* pcm gate: where it is recorded (the same door api/ppcl/records.php uses) */
const PPCL_EXE_SKEW          = 300;          /* "completed at" may run 5 minutes ahead of the server clock */
const PPCL_EXE_TEXT_MAX      = 2000;

/* ============================================================== identity */

/**
 * The signed-in CMMS account as the module sees it. Built from the session's user row - never from
 * ppcl_current_user(), which prefers a module API key sent in a header over the person signed in.
 * @return array{id:string, userId:int, username:string, displayName:string, role:string, active:bool, permissions:list<string>, authType:string}|null
 */
function ppcl_exe_actor(PDO $pdo, int $userId): ?array
{
    $st = $pdo->prepare('SELECT * FROM users WHERE user_id = ?');
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !ppcl_cmms_row_active($row)) { return null; }
    $u = ppcl_user_from_cmms_row($row);
    return [
        'id' => (string)$u['id'], 'userId' => (int)$row['user_id'], 'username' => (string)$u['username'],
        'displayName' => (string)$u['displayName'], 'role' => (string)$u['role'], 'active' => (bool)$u['active'],
        'permissions' => array_values(array_map('strval', (array)$u['permissions'])), 'authType' => 'cmms_session',
    ];
}

/** People who may approve an out-of-limit value (ppcl.override.approve), never the caller. @return list<array{id:string, username:string, displayName:string}> */
function ppcl_exe_engineers(PDO $pdo, int $exceptUserId): array
{
    $out = [];
    foreach (ppcl_users_with_perm($pdo, 'ppcl.override.approve') as $u) {
        if ((int)$u['id'] === $exceptUserId) { continue; }
        $out[] = ['id' => (string)$u['id'], 'username' => (string)$u['username'], 'displayName' => (string)$u['displayName']];
    }
    return $out;
}

/* ============================================================== where: buildings, lines, configurations */

/** @return array<string,string> id => name */
function ppcl_exe_buildings(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, name FROM ppcl_s_buildings ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['id']] = (string)$r['name'];
    }
    return $out;
}

/** Active lines of a building plus the lines that belong to no building (the studio's rule). @return list<array<string,mixed>> */
function ppcl_exe_lines(PDO $pdo, string $buildingId): array
{
    if ($buildingId === '') {
        return $pdo->query('SELECT id, name, code, building_id FROM ppcl_s_production_lines WHERE active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    }
    $st = $pdo->prepare('SELECT id, name, code, building_id FROM ppcl_s_production_lines
                          WHERE active = 1 AND (building_id IS NULL OR building_id = \'\' OR building_id = ?) ORDER BY name');
    $st->execute([$buildingId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string,mixed>|null an ACTIVE line */
function ppcl_exe_line(PDO $pdo, string $lineId): ?array
{
    if ($lineId === '') { return null; }
    $st = $pdo->prepare('SELECT id, name, code, building_id FROM ppcl_s_production_lines WHERE id = ? AND active = 1');
    $st->execute([$lineId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
}

function ppcl_exe_line_label(array $line): string
{
    $code = trim((string)($line['code'] ?? ''));
    return (string)$line['name'] . ($code !== '' ? ' (' . $code . ')' : '');
}

/**
 * Configurations assigned to a line (Option C): THIS PERSON's pins first (OP-15, ppcl_s_config_pins), then by name.
 * The shared ppcl_s_processes.pinned is not read (cleared by 0064; kept only because api/ppcl/store.php returns it).
 * @return list<array{id:string, name:string, pinned:bool, revision:int, sc:int}>
 */
function ppcl_exe_configs_for_line(PDO $pdo, string $lineId, int $userId = 0): array
{
    if ($lineId === '') { return []; }
    $mine = array_fill_keys(ppcl_exe_pins_of($pdo, $userId), true);
    $out = [];
    foreach ($pdo->query('SELECT id, name, revision, assigned_line_ids_json, parameters_json, parameter_sets_json FROM ppcl_s_processes')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $lines = ppcl_jdec($r['assigned_line_ids_json'] ?? null, []);
        if (!in_array($lineId, array_map('strval', $lines), true)) { continue; }
        $sc = 0;
        foreach (ppcl_exe_sets(ppcl_jdec($r['parameter_sets_json'] ?? null, []), ppcl_jdec($r['parameters_json'] ?? null, [])) as $s) {
            foreach ($s['parameters'] as $p) { if ($p['isSpecialCharacteristic']) { $sc++; } }
        }
        $out[] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'pinned' => isset($mine[(string)$r['id']]), 'revision' => max(1, (int)$r['revision']), 'sc' => $sc];
    }
    usort($out, static fn(array $a, array $b): int => [$b['pinned'] ? 1 : 0, mb_strtolower((string)$a['name'])] <=> [$a['pinned'] ? 1 : 0, mb_strtolower((string)$b['name'])]);
    return $out;
}

/**
 * The configurations most recently registered on this line that are still assigned to it.
 * @param list<array{id:string, name:string, pinned:bool, revision:int, sc:int}> $assigned
 * @return list<array{id:string, name:string, last:string, n:int}>
 */
function ppcl_exe_recent_configs(PDO $pdo, string $lineId, array $assigned, int $limit = 5): array
{
    if ($lineId === '' || $assigned === []) { return []; }
    $names = [];
    foreach ($assigned as $c) { $names[$c['id']] = $c['name']; }
    /* process_id: the configuration, a stored column computed from the payload (migration 0062) */
    $st = $pdo->prepare("SELECT process_id AS pid, MAX(completed_at) AS last, COUNT(*) AS n
                           FROM ppcl_s_records WHERE production_line_id = ? AND voided = 0 AND process_id IS NOT NULL
                          GROUP BY process_id ORDER BY last DESC LIMIT 25");
    $st->execute([$lineId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $pid = (string)($r['pid'] ?? '');
        if (!isset($names[$pid])) { continue; }
        $out[] = ['id' => $pid, 'name' => $names[$pid], 'last' => (string)$r['last'], 'n' => (int)$r['n']];
        if (count($out) >= $limit) { break; }
    }
    return $out;
}

/* ============================================================== pins (OP-15, migration 0064) */

/** The configurations this person pinned. @return list<string> */
function ppcl_exe_pins_of(PDO $pdo, int $userId): array
{
    if ($userId <= 0) { return []; }
    try {
        $st = $pdo->prepare('SELECT process_id FROM ppcl_s_config_pins WHERE user_id = ? ORDER BY process_id');
        $st->execute([$userId]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        return [];   /* 0064 not applied: nobody has pins */
    }
}

/** Has this person pinned this configuration? */
function ppcl_exe_is_pinned(PDO $pdo, int $userId, string $processId): bool
{
    return in_array($processId, ppcl_exe_pins_of($pdo, $userId), true);
}

/**
 * Pin or unpin the configuration on the run page - for this person only (ppcl.execute, the page's rule). The
 * configuration must be one this line runs (the page's context). Audited when something changed.
 * @return array{ok:bool, status:int, error?:string, pinned?:bool}
 */
function ppcl_exe_action_pin(PDO $pdo, array $actor, array $body): array
{
    $ctx = ppcl_exe_context($pdo, (string)($body['process'] ?? ''), (string)($body['line'] ?? ''));
    if (!$ctx['ok']) { return ['ok' => false, 'status' => (int)$ctx['status'], 'error' => (string)$ctx['error']]; }
    $pid = (string)$ctx['proc']['id'];
    $want = ($body['pinned'] ?? null) === true || ($body['pinned'] ?? null) === 1 || ($body['pinned'] ?? null) === '1';
    $uid = (int)$actor['userId'];
    if ($want) {
        $st = $pdo->prepare('INSERT IGNORE INTO ppcl_s_config_pins (user_id, process_id) VALUES (?, ?)');
    } else {
        $st = $pdo->prepare('DELETE FROM ppcl_s_config_pins WHERE user_id = ? AND process_id = ?');
    }
    $st->execute([$uid, $pid]);
    if ($st->rowCount() > 0) {
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'], 'username' => $actor['username'], 'displayName' => $actor['displayName'],
            'action' => $want ? 'config.pin' : 'config.unpin', 'entityType' => 'configuration', 'entityId' => $pid,
            'entityLabel' => (string)$ctx['proc']['name'], 'pathLabel' => ppcl_exe_path_label($ctx['proc']),
            'summary' => $actor['username'] . ($want ? ' pinned ' : ' unpinned ') . $ctx['proc']['name'] . ' (own list)',
            'meta' => ['process_id' => $pid, 'user_id' => $uid],
        ]);
    }
    return ['ok' => true, 'status' => 200, 'pinned' => $want];
}

/* ============================================================== the configuration */

/** A number as stored in a configuration (number or numeric text), or null. */
function ppcl_exe_num(mixed $v): int|float|null
{
    if ($v === null || is_bool($v) || is_array($v) || is_object($v)) { return null; }
    if (is_int($v)) { return $v; }
    if (is_float($v)) { return is_finite($v) ? ($v == floor($v) && abs($v) < 1e15 ? (int)$v : $v) : null; }
    $s = trim((string)$v);
    if ($s === '' || !is_numeric($s)) { return null; }
    $f = (float)$s;
    if (!is_finite($f)) { return null; }
    return ($f == floor($f) && abs($f) < 1e15) ? (int)$f : $f;
}

/** One parameter of a configuration, normalised the way the studio's normalizeParam() read it. @return array<string,mixed>|null */
function ppcl_exe_norm_param(mixed $p, int $i): ?array
{
    if (!is_array($p)) { return null; }
    $id = trim((string)($p['id'] ?? ''));
    if ($id === '') { return null; }
    $type = (string)($p['type'] ?? 'text');
    if (!in_array($type, PPCL_EXE_TYPES, true)) { $type = 'text'; }
    $step = ppcl_exe_num($p['step'] ?? null);
    $vl = ppcl_exe_num($p['varLength'] ?? null);
    $sc = ppcl_exe_num($p['sampleCount'] ?? null);
    $options = [];
    if (is_array($p['options'] ?? null)) {
        foreach ($p['options'] as $o) { if (is_scalar($o) && trim((string)$o) !== '') { $options[] = (string)$o; } }
    }
    return [
        'id' => $id,
        'label' => trim((string)($p['label'] ?? $p['name'] ?? '')) !== '' ? (string)($p['label'] ?? $p['name']) : $id,
        'type' => $type,
        'unit' => is_scalar($p['unit'] ?? null) ? (string)$p['unit'] : '',
        'min' => ppcl_exe_num($p['min'] ?? null),
        'max' => ppcl_exe_num($p['max'] ?? null),
        'step' => $step !== null && $step > 0 ? $step : null,
        'varLength' => $vl !== null && $vl > 0 ? (int)floor((float)$vl) : null,
        'sampleCount' => $type === 'number' && $sc !== null && $sc >= 1 ? (int)min(PPCL_EXE_SAMPLES_MAX, floor((float)$sc)) : 1,
        'options' => $options,
        'required' => !empty($p['required']),
        'isSpecialCharacteristic' => !empty($p['isSpecialCharacteristic']),
        'controlMethod' => is_scalar($p['controlMethod'] ?? null) ? (string)$p['controlMethod'] : '',
        'measurementMethod' => is_scalar($p['measurementMethod'] ?? null) ? (string)$p['measurementMethod'] : '',
        'helpText' => is_scalar($p['helpText'] ?? null) ? (string)$p['helpText'] : '',
        'order' => is_numeric($p['order'] ?? null) ? (float)$p['order'] : (float)$i,
    ];
}

/**
 * The ordered parameter sets of a configuration; a legacy configuration with only a flat list is one set.
 * @return list<array{id:string, name:string, order:float, requireSignature:bool, parameters:list<array<string,mixed>>}>
 */
function ppcl_exe_sets(array $setsJson, array $flat): array
{
    $norm = static function (array $list): array {
        $out = [];
        foreach (array_values($list) as $i => $p) { if (($n = ppcl_exe_norm_param($p, $i)) !== null) { $out[] = $n; } }
        usort($out, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
        return $out;
    };
    $sets = [];
    if ($setsJson !== [] && array_is_list($setsJson)) {
        foreach ($setsJson as $i => $s) {
            if (!is_array($s)) { continue; }
            $sets[] = [
                'id' => trim((string)($s['id'] ?? '')) !== '' ? (string)$s['id'] : 'set_' . $i,
                'name' => trim((string)($s['name'] ?? '')) !== '' ? (string)$s['name'] : __('ppcl.execute.set_n', ['n' => $i + 1]),
                'order' => is_numeric($s['order'] ?? null) ? (float)$s['order'] : (float)$i,
                'requireSignature' => !empty($s['requireSignature']),
                'parameters' => $norm(is_array($s['parameters'] ?? null) ? $s['parameters'] : []),
            ];
        }
        usort($sets, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
    }
    if ($sets === []) {
        $sets[] = ['id' => 'main', 'name' => __('ppcl.execute.main_checks'), 'order' => 0.0, 'requireSignature' => false, 'parameters' => $norm($flat)];
    }
    return $sets;
}

/**
 * A configuration with its sets, line assignment, per-line overrides and its place in the hierarchy.
 * @return array<string,mixed>|null
 */
function ppcl_exe_process(PDO $pdo, string $processId): ?array
{
    if ($processId === '' || strlen($processId) > 64) { return null; }
    $st = $pdo->prepare('SELECT c.*, pr.id AS product_id_, pr.name AS product_name, f.id AS family_id, f.name AS family_name,
                                pj.id AS project_id, pj.name AS project_name, b.id AS building_id, b.name AS building_name
                           FROM ppcl_s_processes c
                      LEFT JOIN ppcl_s_products pr ON pr.id = c.product_id
                      LEFT JOIN ppcl_s_product_families f ON f.id = pr.product_family_id
                      LEFT JOIN ppcl_s_projects pj ON pj.id = f.project_id
                      LEFT JOIN ppcl_s_buildings b ON b.id = pj.building_id
                          WHERE c.id = ?');
    $st->execute([$processId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) { return null; }
    $ov = ppcl_jdec($r['line_param_overrides_json'] ?? null, []);
    return [
        'id' => (string)$r['id'], 'name' => (string)$r['name'], 'description' => (string)($r['description'] ?? ''),
        'revision' => max(1, (int)$r['revision']),
        /* 0064: "sign off the record" and the registration allowance (no column yet = not required / the default) */
        'recordSignature' => (int)($r['require_record_signature'] ?? 0) === 1,
        'rateAllowance' => ppcl_rate_allowance_of($r['rate_allowance'] ?? null),
        'sets' => ppcl_exe_sets(ppcl_jdec($r['parameter_sets_json'] ?? null, []), ppcl_jdec($r['parameters_json'] ?? null, [])),
        'assignedLineIds' => array_values(array_map('strval', ppcl_jdec($r['assigned_line_ids_json'] ?? null, []))),
        'lineOverrides' => is_array($ov) ? $ov : [],
        'schedule' => ppcl_jdec($r['schedule_json'] ?? null, null),   /* migration 0059; null = none */
        'path' => [
            'buildingId' => $r['building_id'], 'buildingName' => $r['building_name'],
            'projectId' => $r['project_id'], 'projectName' => $r['project_name'],
            'familyId' => $r['family_id'], 'familyName' => $r['family_name'],
            'productId' => $r['product_id_'] ?? $r['product_id'], 'productName' => $r['product_name'],
        ],
    ];
}

/**
 * The shifts a person may record for this configuration. A configuration checked per shift (schedule_json mode
 * "shift", 0059) names its own shifts and Coverage counts a registration for each by that name - so those names,
 * and the shift is then required. Otherwise the studio's list, and the shift is optional.
 * @return array{list:list<string>, scheduled:bool}
 */
function ppcl_exe_shifts(array $proc): array
{
    $s = is_array($proc['schedule'] ?? null) ? $proc['schedule'] : [];
    if (($s['mode'] ?? '') === 'shift' && is_array($s['shifts'] ?? null)) {
        $names = [];
        foreach ($s['shifts'] as $n) {
            if (is_scalar($n) && trim((string)$n) !== '') { $names[mb_strtolower(trim((string)$n))] = mb_substr(trim((string)$n), 0, 40); }
        }
        if ($names !== []) { return ['list' => array_values($names), 'scheduled' => true]; }
    }
    return ['list' => PPCL_EXE_SHIFTS, 'scheduled' => false];
}

/**
 * What a phone needs to fill in a configuration the way registration will judge it (companion CA-65, CA-66): the shifts
 * a record may name, and whether one must be named, from ppcl_exe_shifts(); and whether the record itself must be
 * signed off (0064, ppcl_exe_signature_gaps()). GET /api/ppcl/store.php sends both with every configuration. The row is
 * read the way ppcl_exe_process() reads it, so the phone and the server cannot disagree.
 *
 * @param array<string,mixed> $row a ppcl_s_processes row
 * @return array{shifts: array{list: list<string>, scheduled: bool}, recordSignature: bool}
 */
function ppcl_exe_device_rules(array $row): array
{
    return [
        'shifts' => ppcl_exe_shifts(['schedule' => ppcl_jdec($row['schedule_json'] ?? null, null)]),
        'recordSignature' => (int)($row['require_record_signature'] ?? 0) === 1,
    ];
}

/** "Building > Project > Family > Product > Configuration" */
function ppcl_exe_path_label(array $proc): string
{
    $p = $proc['path'];
    return implode(' › ', array_filter([(string)($p['buildingName'] ?? ''), (string)($p['projectName'] ?? ''), (string)($p['familyName'] ?? ''),
                                        (string)($p['productName'] ?? ''), (string)$proc['name']], static fn(string $s): bool => $s !== ''));
}

/**
 * The parameters of one set as they apply on this line: the configuration's per-line limit overrides on top
 * (the studio's effectiveParameters()).
 * @return list<array<string,mixed>>
 */
function ppcl_exe_effective(array $proc, string $lineId, array $set): array
{
    $ovAll = is_array($proc['lineOverrides'][$lineId] ?? null) ? $proc['lineOverrides'][$lineId] : [];
    $out = [];
    foreach ($set['parameters'] as $p) {
        $o = is_array($ovAll[$p['id']] ?? null) ? $ovAll[$p['id']] : [];
        $applied = false;
        foreach (['min', 'max'] as $k) {
            if (array_key_exists($k, $o) && ($n = ppcl_exe_num($o[$k])) !== null) { $p[$k] = $n; $applied = true; }
        }
        if (array_key_exists('step', $o) && ($n = ppcl_exe_num($o['step'])) !== null && $n > 0) { $p['step'] = $n; $applied = true; }
        if (is_scalar($o['unit'] ?? null) && trim((string)$o['unit']) !== '') { $p['unit'] = (string)$o['unit']; $applied = true; }
        if (is_bool($o['required'] ?? null)) { $p['required'] = $o['required']; $applied = true; }
        $p['lineOverrideApplied'] = $applied;
        $out[] = $p;
    }
    return $out;
}

/* ============================================================== judging one reading */

/** Decimal places of a number written plainly (the studio's stepDecimals()). */
function ppcl_exe_decimals(int|float $x): int
{
    $s = rtrim(rtrim(sprintf('%.10F', abs((float)$x)), '0'), '.');
    $dot = strpos($s, '.');
    return $dot === false ? 0 : strlen($s) - $dot - 1;
}

/** Whether a value lies on the step grid from base (the studio's valueMatchesStep()). */
function ppcl_exe_on_step(float $v, int|float|null $step, float $base): bool
{
    if ($step === null || $step <= 0) { return true; }
    $dec = max(ppcl_exe_decimals($step), ppcl_exe_decimals($v), ppcl_exe_decimals($base), 6);
    $scale = 10 ** $dec;
    $si = (int)round((float)$step * $scale);
    if ($si === 0) { return true; }
    return ((int)round(($v - $base) * $scale)) % $si === 0;
}

/** 'below' | 'above' | null */
function ppcl_exe_limit_dir(float $v, int|float|null $min, int|float|null $max): ?string
{
    if ($min !== null && $v < (float)$min) { return 'below'; }
    if ($max !== null && $v > (float)$max) { return 'above'; }
    return null;
}

/**
 * Judge one reading of one parameter - the rule the page mirrors in js/ppcl-execute.js:
 *   number: within min..max (line overrides applied) and on the step grid -> PASS, outside -> FAIL (needs an
 *           engineer's approval), empty -> N/A; with n samples every sample must be within the limits, the value
 *           is their mean (on the step grid), and once one sample is entered all n are needed
 *   yes/no: Yes -> PASS, No -> FAIL;  checkbox: checked -> PASS, else N/A;  choice: one of the options -> PASS
 *   text: filled (within the length limit) -> PASS;  date/time: a valid one -> PASS;  empty -> N/A
 *   a required parameter must be filled (a required checkbox checked); a value that is not a number, off the
 *   step grid, too long or not one of the options is an error, not a result.
 *
 * @param array<string,mixed> $p      an effective parameter
 * @param array<string,mixed> $reading ['value' => .., 'samples' => list|null, 'comment' => ..]
 * @return array{value:mixed, samples:?list<int|float|null>, status:string, errors:list<string>, oos:?string, approvalValue:?string, display:string}
 */
function ppcl_exe_judge(array $p, array $reading): array
{
    $label = (string)$p['label'];
    $errors = [];
    $raw = $reading['value'] ?? '';
    $out = ['value' => '', 'samples' => null, 'status' => 'N/A', 'errors' => [], 'oos' => null, 'approvalValue' => null, 'display' => ''];
    $str = is_scalar($raw) ? trim((string)$raw) : '';
    if ((is_array($raw) || is_object($raw)) && $p['type'] !== 'checkbox') { $errors[] = __('ppcl.execute.err_value', ['label' => $label]); }
    $empty = true;

    switch ($p['type']) {
        case 'number':
            $base = $p['min'] !== null ? (float)$p['min'] : 0.0;
            if ((int)$p['sampleCount'] > 1) {
                $n = (int)$p['sampleCount'];
                $in = is_array($reading['samples'] ?? null) ? array_values($reading['samples']) : [];
                $samples = [];
                $filled = [];
                $dirs = [];
                for ($i = 0; $i < $n; $i++) {
                    $s = $in[$i] ?? null;
                    $s = is_scalar($s) ? trim((string)$s) : '';
                    if ($s === '') { $samples[] = null; continue; }
                    if (!is_numeric($s) || !is_finite((float)$s)) {
                        $errors[] = __('ppcl.execute.err_sample_number', ['label' => $label, 'n' => $i + 1]);
                        $samples[] = null;
                        continue;
                    }
                    $v = ppcl_exe_num($s);
                    $samples[] = $v;
                    $filled[] = (float)$s;
                    if (!ppcl_exe_on_step((float)$s, $p['step'], $base)) {
                        $errors[] = __('ppcl.execute.err_step', ['label' => $label, 'step' => (string)$p['step']]);
                    }
                    if (($d = ppcl_exe_limit_dir((float)$s, $p['min'], $p['max'])) !== null) { $dirs[$d] = true; }
                }
                $out['samples'] = $samples;
                if ($filled !== []) {
                    $empty = false;
                    if (count($filled) < $n) { $errors[] = __('ppcl.execute.err_samples_all', ['label' => $label, 'n' => $n]); }
                    $mean = array_sum($filled) / count($filled);
                    if ($p['step'] !== null) {
                        $mean = round(round($mean / (float)$p['step']) * (float)$p['step'], max(ppcl_exe_decimals($p['step']), 0) + 6);
                    } else {
                        $mean = round($mean, 6);
                    }
                    $out['value'] = ppcl_exe_num($mean);
                    $out['status'] = $dirs === [] ? 'PASS' : 'FAIL';
                    if ($dirs !== []) {
                        $out['oos'] = count($dirs) > 1 ? 'both' : (string)array_key_first($dirs);
                        $out['approvalValue'] = implode(';', array_map(static fn($x): string => $x === null ? '' : ppcl_approval_value($x), $samples));
                    }
                    $out['display'] = implode('; ', array_map(static fn($x): string => $x === null ? '—' : ppcl_approval_value($x), $samples));
                }
                break;
            }
            if ($str !== '') {
                $empty = false;
                if (!is_numeric($str) || !is_finite((float)$str)) {
                    $errors[] = __('ppcl.execute.err_number', ['label' => $label]);
                    $out['value'] = mb_substr($str, 0, 40);
                    $out['status'] = 'FAIL';
                    break;
                }
                $v = (float)$str;
                $out['value'] = ppcl_exe_num($str);
                if (!ppcl_exe_on_step($v, $p['step'], $base)) {
                    $errors[] = __('ppcl.execute.err_step', ['label' => $label, 'step' => (string)$p['step']]);
                }
                $out['oos'] = ppcl_exe_limit_dir($v, $p['min'], $p['max']);
                $out['status'] = $out['oos'] === null ? 'PASS' : 'FAIL';
                if ($out['oos'] !== null) { $out['approvalValue'] = ppcl_approval_value($out['value']); }
                $out['display'] = ppcl_approval_value($out['value']);
            }
            break;

        case 'checkbox':
            $on = $raw === true || $raw === 1 || in_array(strtolower($str), ['true', '1', 'on', 'yes'], true);
            $out['value'] = $on;
            $out['status'] = $on ? 'PASS' : 'N/A';
            $empty = !$on;
            $out['display'] = $on ? '✓' : '';
            break;

        case 'yesno':
            if ($str !== '') {
                $empty = false;
                $l = strtolower($str);
                if (in_array($l, ['yes', 'y', '1', 'true'], true))      { $out['value'] = 'Yes'; $out['status'] = 'PASS'; }
                elseif (in_array($l, ['no', 'n', '0', 'false'], true))  { $out['value'] = 'No';  $out['status'] = 'FAIL'; }
                else { $errors[] = __('ppcl.execute.err_option', ['label' => $label]); $out['value'] = mb_substr($str, 0, 40); }
                $out['display'] = (string)$out['value'];
            }
            break;

        case 'select':
            if ($str !== '') {
                $empty = false;
                $out['value'] = mb_substr($str, 0, 200);
                if ($p['options'] !== [] && !in_array($str, $p['options'], true)) {
                    $errors[] = __('ppcl.execute.err_option', ['label' => $label]);
                } else {
                    $out['status'] = 'PASS';
                }
                $out['display'] = (string)$out['value'];
            }
            break;

        case 'date':
        case 'time':
        case 'datetime-local':
            if ($str !== '') {
                $empty = false;
                $out['value'] = mb_substr($str, 0, 25);
                $okFmt = match ($p['type']) {
                    'date' => (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $str, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]),
                    'time' => (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $str),
                    default => (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $str, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]),
                };
                if ($okFmt) { $out['status'] = 'PASS'; } else { $errors[] = __('ppcl.execute.err_date', ['label' => $label]); }
                $out['display'] = (string)$out['value'];
            }
            break;

        default:   /* text, textarea */
            $txt = is_scalar($raw) ? (string)$raw : '';
            if (trim($txt) !== '') {
                $empty = false;
                $len = mb_strlen($txt);
                $out['value'] = mb_substr($txt, 0, PPCL_EXE_TEXT_MAX);
                if (($p['varLength'] !== null && $len > (int)$p['varLength']) || $len > PPCL_EXE_TEXT_MAX) {
                    $errors[] = __('ppcl.execute.err_length', ['label' => $label, 'max' => (int)($p['varLength'] ?? PPCL_EXE_TEXT_MAX), 'n' => $len]);
                    $out['status'] = 'FAIL';
                } else {
                    $out['status'] = 'PASS';
                }
                $out['display'] = (string)$out['value'];
            }
    }
    if ($empty && !empty($p['required'])) {
        $errors[] = __($p['type'] === 'checkbox' ? 'ppcl.execute.err_required_check' : 'ppcl.execute.err_required', ['label' => $label]);
    }
    $out['errors'] = $errors;
    return $out;
}

/* ============================================================== engineer approvals */

/**
 * The approval's claims when it is genuine, for this caller, configuration, parameter and value, within its
 * time, and from an engineer who is still active and may still approve - never the caller. Null otherwise.
 * @return array<string,mixed>|null
 */
function ppcl_exe_approval_valid(PDO $pdo, string $token, string $callerId, string $processId, string $paramId, string $value): ?array
{
    if ($token === '') { return null; }
    $claims = ppcl_approval_check($token, $callerId, $processId, $paramId, $value);
    if ($claims === null || (string)$claims['a'] === $callerId) { return null; }
    $st = $pdo->prepare('SELECT * FROM users WHERE user_id = ?');
    $st->execute([(int)$claims['a']]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !ppcl_cmms_row_active($row)) { return null; }
    $u = ppcl_user_from_cmms_row($row);
    return in_array('ppcl.override.approve', (array)$u['permissions'], true) ? $claims : null;
}

/* ============================================================== drafts (migration 0060) */

/** @return array<string,mixed>|null this person's draft of this configuration */
function ppcl_exe_draft_get(PDO $pdo, string $processId, int $userId): ?array
{
    $st = $pdo->prepare('SELECT payload_json, updated_at FROM ppcl_s_drafts WHERE process_id = ? AND user_id = ?');
    $st->execute([$processId, $userId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) { return null; }
    $d = ppcl_jdec($r['payload_json'], null);
    if (!is_array($d) || ($d['kind'] ?? '') !== 'execute') { return null; }
    $d['savedAt'] = (string)($r['updated_at'] ?? '');
    return $d;
}

function ppcl_exe_draft_put(PDO $pdo, string $processId, int $userId, array $draft): void
{
    unset($draft['savedAt']);
    $draft['kind'] = 'execute';
    $pdo->prepare('INSERT INTO ppcl_s_drafts (process_id, user_id, payload_json, updated_at) VALUES (?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), updated_at = VALUES(updated_at)')
        ->execute([$processId, $userId, ppcl_jenc($draft), date('c')]);
}

function ppcl_exe_draft_delete(PDO $pdo, string $processId, int $userId): int
{
    $st = $pdo->prepare('DELETE FROM ppcl_s_drafts WHERE process_id = ? AND user_id = ?');
    $st->execute([$processId, $userId]);
    return $st->rowCount();
}

/** This person's checklists in progress. @return list<array{processId:string, processName:string, lineId:string, setIndex:int, savedAt:string}> */
function ppcl_exe_drafts_of(PDO $pdo, int $userId): array
{
    $st = $pdo->prepare('SELECT d.process_id, d.payload_json, d.updated_at, c.name FROM ppcl_s_drafts d
                           JOIN ppcl_s_processes c ON c.id = d.process_id WHERE d.user_id = ? ORDER BY d.updated_at DESC');
    $st->execute([$userId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = ppcl_jdec($r['payload_json'], []);
        if (($d['kind'] ?? '') !== 'execute') { continue; }
        $out[] = ['processId' => (string)$r['process_id'], 'processName' => (string)$r['name'], 'lineId' => (string)($d['lineId'] ?? ''),
                  'setIndex' => (int)($d['currentSet'] ?? 0), 'savedAt' => (string)$r['updated_at']];
    }
    return $out;
}

/**
 * Readings of one set from a request, kept only for this set's parameters and in a bounded shape.
 * @param list<array<string,mixed>> $params
 * @return array<string,array{value:mixed, samples:?list<?string>, comment:string}>
 */
function ppcl_exe_clean_readings(array $params, mixed $in): array
{
    $in = is_array($in) ? $in : [];
    $out = [];
    foreach ($params as $p) {
        $r = $in[$p['id']] ?? null;
        if (!is_array($r)) { continue; }
        $v = $r['value'] ?? '';
        if ($p['type'] === 'checkbox') { $v = $v === true || $v === 1 || in_array(strtolower(is_scalar($v) ? (string)$v : ''), ['true', '1', 'on', 'yes'], true); }
        else { $v = is_scalar($v) ? mb_substr((string)$v, 0, PPCL_EXE_TEXT_MAX + 1) : ''; }
        $samples = null;
        if ((int)$p['sampleCount'] > 1 && is_array($r['samples'] ?? null)) {
            $samples = [];
            foreach (array_slice(array_values($r['samples']), 0, (int)$p['sampleCount']) as $s) {
                $samples[] = is_scalar($s) && trim((string)$s) !== '' ? mb_substr(trim((string)$s), 0, 40) : null;
            }
        }
        $out[$p['id']] = ['value' => $v, 'samples' => $samples,
                          'comment' => is_scalar($r['comment'] ?? null) ? mb_substr(trim((string)$r['comment']), 0, 500) : ''];
    }
    return $out;
}

/** The sign-off fields from a request, bounded (checked properly only at registration). @return array<string,string> */
function ppcl_exe_clean_meta(mixed $in): array
{
    $in = is_array($in) ? $in : [];
    $s = static fn(string $k, int $max): string => is_scalar($in[$k] ?? null) ? mb_substr(trim((string)$in[$k]), 0, $max) : '';
    /* a time is kept as the form's value (Y-m-dTH:i): the date picker's display form (m/d/Y H:i) is converted, so a
       draft saved from it re-opens with the time it holds rather than an empty field the picker fills with "now" */
    $t = static function (string $v): string {
        return preg_match('#^(\d{2})/(\d{2})/(\d{4}) (\d{2}):(\d{2})$#', $v, $x) === 1 ? "$x[3]-$x[1]-$x[2]T$x[4]:$x[5]" : $v;
    };
    return ['batch' => $s('batch', 100), 'shift' => $s('shift', 40), 'notes' => $s('notes', PPCL_EXE_TEXT_MAX),
            'reaction' => $s('reaction', 500), 'startedAt' => $t($s('startedAt', 25)), 'completedAt' => $t($s('completedAt', 25))];
}

/* ============================================================== the run */

/**
 * The configuration and line a request names, checked: the line is active and the configuration assigned to it.
 * @return array{ok:bool, status?:int, error?:string, proc?:array<string,mixed>, line?:array<string,mixed>}
 */
function ppcl_exe_context(PDO $pdo, string $processId, string $lineId): array
{
    $proc = ppcl_exe_process($pdo, $processId);
    $line = ppcl_exe_line($pdo, $lineId);
    if ($proc === null || $line === null || !in_array((string)$line['id'], $proc['assignedLineIds'], true)) {
        return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_context')];
    }
    return ['ok' => true, 'proc' => $proc, 'line' => $line];
}

/**
 * This person's run of a configuration on a line. With a draft: it (or why it cannot go on here). Without one:
 * the qualification check where the work STARTS. It stops nobody; what it finds is recorded once, when the draft is
 * created ($create), and a would-be block tells the supervisors (pcm_gate_note).
 * @return array{ok:bool, status?:int, error?:string, draft:?array<string,mixed>, gate?:array<string,mixed>}
 */
function ppcl_exe_run(PDO $pdo, array $actor, array $proc, array $line, bool $create): array
{
    $draft = ppcl_exe_draft_get($pdo, (string)$proc['id'], (int)$actor['userId']);
    if ($draft !== null) {
        if ((string)($draft['lineId'] ?? '') !== (string)$line['id']) {
            return ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_other_line'), 'draft' => $draft];
        }
        if ((int)($draft['configRevision'] ?? 0) !== (int)$proc['revision']) {
            return ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_revision', ['old' => (int)($draft['configRevision'] ?? 0), 'new' => (int)$proc['revision']]), 'draft' => $draft];
        }
        return ['ok' => true, 'draft' => $draft];
    }
    $gate = pcm_gate_check($pdo, (int)$actor['userId'], ['process_id' => (string)$proc['id']]);
    if (!$create) { return ['ok' => true, 'draft' => null, 'gate' => $gate]; }
    if ($gate['verdict'] !== 'ok') { pcm_gate_note($pdo, (int)$actor['userId'], $gate, PPCL_EXE_DOOR_START, (string)$proc['id']); }
    $draft = [
        'kind' => 'execute', 'v' => 1, 'processId' => (string)$proc['id'], 'lineId' => (string)$line['id'],
        'configRevision' => (int)$proc['revision'], 'startedAt' => date('c'), 'currentSet' => 0, 'sets' => new stdClass(), 'meta' => new stdClass(),
        'gate' => ['verdict' => $gate['verdict'], 'at' => date('c')],
    ];
    ppcl_exe_draft_put($pdo, (string)$proc['id'], (int)$actor['userId'], $draft);
    return ['ok' => true, 'draft' => ppcl_exe_draft_get($pdo, (string)$proc['id'], (int)$actor['userId']), 'gate' => $gate];
}

/** @return array<string,mixed> the stored part of one set in a draft */
function ppcl_exe_set_draft(array $draft, string $setId): array
{
    $s = $draft['sets'][$setId] ?? null;
    return is_array($s) ? $s : ['readings' => [], 'approvals' => []];
}

/**
 * One set judged on the server from the readings in the draft.
 * @return array{results:list<array<string,mixed>>, errors:list<string>, needApproval:list<array<string,mixed>>, status:string}
 */
function ppcl_exe_evaluate_set(PDO $pdo, array $actor, array $proc, string $lineId, array $set, array $setDraft): array
{
    $readings = is_array($setDraft['readings'] ?? null) ? $setDraft['readings'] : [];
    $approvals = is_array($setDraft['approvals'] ?? null) ? $setDraft['approvals'] : [];
    $results = []; $errors = []; $need = [];
    foreach (ppcl_exe_effective($proc, $lineId, $set) as $p) {
        $rd = is_array($readings[$p['id']] ?? null) ? $readings[$p['id']] : [];
        $j = ppcl_exe_judge($p, $rd);
        array_push($errors, ...$j['errors']);
        $limitOverride = null;
        if ($j['oos'] !== null && $j['errors'] === []) {
            $ap = is_array($approvals[$p['id']] ?? null) ? $approvals[$p['id']] : [];
            $claims = ppcl_exe_approval_valid($pdo, (string)($ap['token'] ?? ''), (string)$actor['id'], (string)$proc['id'], (string)$p['id'], (string)$j['approvalValue']);
            if ($claims === null) {
                $need[] = ['paramId' => $p['id'], 'label' => $p['label'], 'value' => $j['display'], 'min' => $p['min'], 'max' => $p['max'],
                           'unit' => $p['unit'], 'direction' => $j['oos'], 'setId' => $set['id'], 'setName' => $set['name'],
                           'approvalValue' => (string)$j['approvalValue']];
            } else {
                $limitOverride = [
                    'approved' => true, 'direction' => $j['oos'], 'value' => $j['approvalValue'],
                    'min' => $p['min'], 'max' => $p['max'], 'unit' => $p['unit'],
                    'approvedByUserId' => (string)$claims['a'], 'approvedByUsername' => (string)$claims['n'],
                    'approvedByDisplayName' => (string)$claims['d'] !== '' ? (string)$claims['d'] : (string)$claims['n'],
                    'approvedAt' => date('c', (int)$claims['t']), 'approval' => $ap['token'] ?? '',
                    'reason' => is_scalar($ap['reason'] ?? null) ? (string)$ap['reason'] : '', 'paramLabel' => $p['label'],
                    'verifiedByServer' => true,
                ];
                /* X-10 Q13: an engineer rejected this value before another approved it - the record says who, when, why */
                $rej = ppcl_ovq_rejections($pdo, (int)($actor['userId'] ?? 0), (string)$proc['id'], $lineId, (string)$set['id'], (string)$p['id'], (string)$j['approvalValue']);
                if ($rej !== []) { $limitOverride['earlierRejections'] = $rej; }
            }
        }
        $results[] = [
            'paramId' => $p['id'], 'label' => $p['label'], 'type' => $p['type'], 'unit' => $p['unit'] !== '' ? $p['unit'] : null,
            'min' => $p['min'], 'max' => $p['max'], 'step' => $p['step'], 'varLength' => $p['varLength'],
            'sampleCount' => $p['sampleCount'], 'samples' => $j['samples'], 'options' => $p['options'] !== [] ? $p['options'] : null,
            'value' => $j['value'], 'status' => $j['status'],
            'comment' => is_scalar($rd['comment'] ?? null) ? mb_substr(trim((string)$rd['comment']), 0, 500) : '',
            'required' => (bool)$p['required'], 'isSpecialCharacteristic' => (bool)$p['isSpecialCharacteristic'],
            'controlMethod' => $p['controlMethod'], 'measurementMethod' => $p['measurementMethod'],
            'lineOverrideApplied' => (bool)$p['lineOverrideApplied'], 'setId' => $set['id'], 'setName' => $set['name'],
            'limitOverride' => $limitOverride, 'display' => $j['display'],
        ];
    }
    return ['results' => $results, 'errors' => $errors, 'needApproval' => $need, 'status' => ppcl_exe_overall(array_column($results, 'status'))];
}

/** PASS | FAIL | N/A from a list of statuses (the studio's rule). @param list<string> $statuses */
function ppcl_exe_overall(array $statuses): string
{
    if (in_array('FAIL', $statuses, true)) { return 'FAIL'; }
    if ($statuses === [] || count(array_filter($statuses, static fn(string $s): bool => $s !== 'N/A')) === 0) { return 'N/A'; }
    return 'PASS';
}

/**
 * Every set judged again from the draft - what the sign-off shows and what registration stores. recordSignature:
 * the configuration's "sign off the record" (OP-12; per-set signatures are in each set's requireSignature).
 * @return array{sets:list<array<string,mixed>>, errors:list<string>, needApproval:list<array<string,mixed>>, overall:string, recordSignature:bool}
 */
function ppcl_exe_evaluate_all(PDO $pdo, array $actor, array $proc, string $lineId, array $draft): array
{
    $sets = []; $errors = []; $need = []; $statuses = [];
    foreach ($proc['sets'] as $i => $set) {
        $sd = ppcl_exe_set_draft($draft, $set['id']);
        $ev = ppcl_exe_evaluate_set($pdo, $actor, $proc, $lineId, $set, $sd);
        $sets[] = ['set' => $set, 'index' => $i, 'eval' => $ev, 'completedAt' => (string)($sd['completedAt'] ?? '')];
        array_push($errors, ...$ev['errors']);
        array_push($need, ...$ev['needApproval']);
        array_push($statuses, ...array_column($ev['results'], 'status'));
    }
    return ['sets' => $sets, 'errors' => array_values(array_unique($errors)), 'needApproval' => $need, 'overall' => ppcl_exe_overall($statuses),
            'recordSignature' => !empty($proc['recordSignature'])];
}

/* ============================================================== actions (the page's JSON writes) */

/**
 * Store the current set's readings and the sign-off fields (the page's debounced autosave). The first save
 * starts the run - that is where the qualification check bites.
 * @return array<string,mixed>
 */
function ppcl_exe_action_save(PDO $pdo, array $actor, array $body): array
{
    $ctx = ppcl_exe_context($pdo, (string)($body['process'] ?? ''), (string)($body['line'] ?? ''));
    if (!$ctx['ok']) { return $ctx; }
    $run = ppcl_exe_run($pdo, $actor, $ctx['proc'], $ctx['line'], true);
    if (!$run['ok']) { return $run; }
    $draft = (array)$run['draft'];
    $merged = ppcl_exe_merge_body($ctx['proc'], $draft, $body);
    if (!$merged['ok']) { return $merged; }
    ppcl_exe_draft_put($pdo, (string)$ctx['proc']['id'], (int)$actor['userId'], $merged['draft']);
    return ['ok' => true, 'savedAt' => date('c'), 'history' => ppcl_exe_history_answer($pdo, $actor, $ctx['proc'], $merged['draft'])];
}

/**
 * What the page shows under each value of the current set (OP-112): paramId => lines, or [] when the set is done.
 * @return array<string,list<array<string,string>>>
 */
function ppcl_exe_history_answer(PDO $pdo, array $actor, array $proc, array $draft): array
{
    $set = $proc['sets'][(int)($draft['currentSet'] ?? 0)] ?? null;
    if ($set === null) { return []; }
    $out = [];
    $all = ppcl_hist_run($pdo, $actor, $draft);
    foreach ($set['parameters'] as $p) { $out[(string)$p['id']] = ppcl_hist_lines($all[$set['id'] . '|' . $p['id']] ?? []); }
    return $out;
}

/**
 * Put a request's readings (for the set it says it is on, which must be the current one) and sign-off fields
 * into a draft. Anything else in the request - statuses, approvals, names - is not read.
 * @return array{ok:bool, status?:int, error?:string, draft:array<string,mixed>}
 */
function ppcl_exe_merge_body(array $proc, array $draft, array $body): array
{
    $cur = (int)($draft['currentSet'] ?? 0);
    $sets = $proc['sets'];
    if (array_key_exists('readings', $body)) {
        if (!isset($body['set']) || (int)$body['set'] !== $cur || $cur >= count($sets)) {
            return ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_stale'), 'draft' => $draft];
        }
        $set = $sets[$cur];
        $draftSets = is_array($draft['sets'] ?? null) ? $draft['sets'] : [];
        $sd = ppcl_exe_set_draft($draft, $set['id']);
        $sd['readings'] = ppcl_exe_clean_readings($set['parameters'], $body['readings']);
        $draftSets[$set['id']] = $sd;
        $draft['sets'] = $draftSets;
        $draft = ppcl_hist_observe($draft, $proc, $set);   /* OP-112: a value that was not OK is not forgotten when it is typed over */
    }
    if (array_key_exists('meta', $body)) {
        $draft['meta'] = ppcl_exe_clean_meta($body['meta']);
    }
    return ['ok' => true, 'draft' => $draft];
}

/**
 * "Complete set & continue": the current set is judged on the server; refused with the errors, or with the
 * out-of-limit values that still need an engineer; otherwise it is closed (server time) and the next one opens.
 * A set whose requireSignature is ticked is signed HERE, before moving on (OP-12): body "signature" (the PNG of the
 * person filling it in) is required, and every engineer who approved a value of the set must have drawn theirs with
 * the approval - an approval without the drawing is asked for again (needApproval). An unticked set takes no
 * signature: one sent is not read.
 * @return array<string,mixed>
 */
function ppcl_exe_action_complete(PDO $pdo, array $actor, array $body): array
{
    $ctx = ppcl_exe_context($pdo, (string)($body['process'] ?? ''), (string)($body['line'] ?? ''));
    if (!$ctx['ok']) { return $ctx; }
    $proc = $ctx['proc'];
    $run = ppcl_exe_run($pdo, $actor, $proc, $ctx['line'], true);
    if (!$run['ok']) { return $run; }
    $draft = (array)$run['draft'];
    $cur = (int)($draft['currentSet'] ?? 0);
    if ($cur >= count($proc['sets'])) { return ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_sets_done')]; }
    $merged = ppcl_exe_merge_body($proc, $draft, $body);
    if (!$merged['ok']) { return $merged; }
    $set = $proc['sets'][$cur];
    $draft = ppcl_hist_observe($merged['draft'], $proc, $set, true);   /* the values are handed in: each counts now (OP-112) */
    $draft = ppcl_ovq_merge_draft($pdo, $actor, $proc, (string)$ctx['line']['id'], $draft);   /* X-10: approved requests */
    $ev = ppcl_exe_evaluate_set($pdo, $actor, $proc, (string)$ctx['line']['id'], $set, ppcl_exe_set_draft($draft, $set['id']));
    ppcl_exe_draft_put($pdo, (string)$proc['id'], (int)$actor['userId'], $draft);
    if ($ev['errors'] !== []) {
        return ['ok' => false, 'status' => 422, 'error' => $ev['errors'][0], 'errors' => array_values(array_unique($ev['errors']))];
    }
    /* X-10 (Q1): a value waiting for an engineer's decision does not stop the run - only registering waits. A value
       nobody was asked about still needs an approval (the queue or the password window) before the set closes. */
    $waiting = ppcl_ovq_pending_for_run($pdo, (int)$actor['userId'], (string)$proc['id'], (string)$ctx['line']['id']);
    $unasked = array_values(array_filter($ev['needApproval'], static fn(array $n): bool =>
        ($waiting[$n['setId'] . '|' . $n['paramId']]['value'] ?? null) !== ppcl_approval_value((string)($n['approvalValue'] ?? ''))));
    if ($unasked !== []) {
        return ['ok' => false, 'status' => 422, 'error' => __n('ppcl.execute.err_need_approval', count($unasked)), 'needApproval' => $unasked];
    }
    $sd = ppcl_exe_set_draft($draft, $set['id']);
    $signed = false;
    if ($set['requireSignature']) {
        $have = is_array($sd['approverSignatures'] ?? null) ? $sd['approverSignatures'] : [];
        $again = []; $names = [];
        foreach (ppcl_exe_set_approvers($ev['results']) as $aid => $ap) {
            if (ppcl_exe_sig_read($have[$aid] ?? null) !== null) { continue; }
            $names[] = $ap['displayName'] !== '' ? $ap['displayName'] : $ap['username'];
            foreach ($ev['results'] as $r) { if (in_array((string)$r['paramId'], $ap['paramIds'], true)) { $again[] = ppcl_exe_need_again($r); } }
        }
        if ($again !== []) {
            return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_sign_approver', ['name' => implode(', ', $names), 'set' => (string)$set['name']]),
                    'needApproval' => $again];
        }
        $sig = ppcl_exe_signature($body['signature'] ?? null);
        if (!$sig['ok']) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_signature', ['kb' => (int)(PPCL_EXE_SIG_MAX_BYTES / 1024)])]; }
        if ($sig['value'] === null) {
            return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_sign_set', ['set' => (string)$set['name']]), 'signatureMissing' => true];
        }
        $sd['signature'] = ppcl_exe_sig_entry($sig['value'], $actor);
        $signed = true;
    }
    $sd['completedAt'] = date('c');
    $sd['status'] = $ev['status'];
    $sets = is_array($draft['sets'] ?? null) ? $draft['sets'] : [];
    $sets[$set['id']] = $sd;
    $draft['sets'] = $sets;
    $draft['currentSet'] = $cur + 1;
    ppcl_exe_draft_put($pdo, (string)$proc['id'], (int)$actor['userId'], $draft);
    /* X-10 (found 2026-10-28): the set closed with its final readings - a request for a value it no longer holds (retyped,
       or back within its limits) withdraws itself instead of waiting with the engineers */
    ppcl_ovq_withdraw_stale($pdo, $actor, $proc, (string)$ctx['line']['id'], $draft);
    ppcl_audit_log($pdo, [
        'userId' => $actor['id'], 'username' => $actor['username'], 'displayName' => $actor['displayName'],
        'action' => 'set.complete', 'entityType' => 'execution', 'entityId' => (string)$proc['id'], 'entityLabel' => (string)$set['name'],
        'pathLabel' => ppcl_exe_path_label($proc), 'newValue' => $ev['status'],
        'summary' => $actor['username'] . ($signed ? ' completed and signed set "' : ' completed set "') . $set['name'] . '" (' . $ev['status'] . ') of ' . $proc['name'] . ' on ' . ppcl_exe_line_label($ctx['line']),
        'meta' => ['process_id' => $proc['id'], 'line_id' => $ctx['line']['id'], 'set_id' => $set['id'], 'set' => $cur + 1, 'of' => count($proc['sets']), 'signed' => $signed],
    ]);
    return ['ok' => true, 'status' => 200, 'done' => $cur + 1 >= count($proc['sets'])];
}

/**
 * An engineer approves one out-of-limit value on the operator's device: their own password (the shared sign-in
 * throttle), ppcl.override.approve, never the caller themselves, a reason. The server issues the approval for
 * this caller, configuration, parameter and value and keeps it in the draft - the browser never holds it.
 * In a set whose requireSignature is ticked the engineer ALSO draws a signature (body "signature", OP-12): it is
 * refused without one - before the password is tried - and kept per set and engineer with the engineer's name and
 * the server time. The password approval stays exactly as it was.
 * @return array<string,mixed>
 */
function ppcl_exe_action_approve(PDO $pdo, array $actor, array $body): array
{
    $ctx = ppcl_exe_context($pdo, (string)($body['process'] ?? ''), (string)($body['line'] ?? ''));
    if (!$ctx['ok']) { return $ctx; }
    $proc = $ctx['proc'];
    $run = ppcl_exe_run($pdo, $actor, $proc, $ctx['line'], true);
    if (!$run['ok']) { return $run; }
    $draft = (array)$run['draft'];
    if (array_key_exists('readings', $body)) {
        $merged = ppcl_exe_merge_body($proc, $draft, $body);
        if (!$merged['ok']) { return $merged; }
        $draft = ppcl_hist_observe($merged['draft'], $proc, $proc['sets'][(int)($draft['currentSet'] ?? 0)], true, (string)($body['paramId'] ?? ''));
        ppcl_exe_draft_put($pdo, (string)$proc['id'], (int)$actor['userId'], $draft);
    }
    /* the parameter, in the current set or one already completed */
    $paramId = (string)($body['paramId'] ?? '');
    $cur = (int)($draft['currentSet'] ?? 0);
    $found = null;
    foreach ($proc['sets'] as $i => $set) {
        if ($i > $cur) { break; }
        foreach (ppcl_exe_effective($proc, (string)$ctx['line']['id'], $set) as $p) {
            if ($p['id'] === $paramId) { $found = [$set, $p]; break 2; }
        }
    }
    if ($found === null) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_param')]; }
    [$set, $p] = $found;
    $sd = ppcl_exe_set_draft($draft, $set['id']);
    $j = ppcl_exe_judge($p, is_array($sd['readings'][$paramId] ?? null) ? $sd['readings'][$paramId] : []);
    if ($j['errors'] !== []) { return ['ok' => false, 'status' => 422, 'error' => $j['errors'][0]]; }
    if ($j['oos'] === null) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_not_out', ['label' => $p['label']])]; }

    $engineer = trim(is_scalar($body['engineer'] ?? null) ? (string)$body['engineer'] : '');
    $password = is_scalar($body['password'] ?? null) ? (string)$body['password'] : '';
    $reason = trim(is_scalar($body['reason'] ?? null) ? (string)$body['reason'] : '');
    if ($engineer === '' || $password === '') { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_engineer_missing')]; }
    if ($reason === '' || mb_strlen($reason) > 200) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_reason')]; }
    $apSig = null;
    if ($set['requireSignature']) {
        $sg = ppcl_exe_signature($body['signature'] ?? null);
        if (!$sg['ok']) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_signature', ['kb' => (int)(PPCL_EXE_SIG_MAX_BYTES / 1024)])]; }
        if ($sg['value'] === null) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_ap_signature', ['set' => (string)$set['name']])]; }
        $apSig = $sg['value'];
    }

    $chk = wcc_signin_check($pdo, $engineer, $password);
    if ($chk['reason'] === 'throttled') {
        return ['ok' => false, 'status' => 429, 'error' => __('ppcl.execute.err_throttled', ['n' => (int)ceil($chk['retry_in'] / 60)])];
    }
    $row = $chk['ok'] ? $chk['row'] : null;
    $mapped = is_array($row) ? ppcl_user_from_cmms_row($row) : null;
    if ($mapped === null || !in_array('ppcl.override.approve', (array)$mapped['permissions'], true)) {
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'], 'username' => $actor['username'], 'displayName' => $actor['displayName'],
            'action' => 'override.verify_fail', 'entityType' => 'override', 'entityId' => mb_substr($engineer, 0, 100), 'entityLabel' => mb_substr($engineer, 0, 100),
            'summary' => $actor['username'] . ' failed engineer password check for "' . mb_substr($engineer, 0, 80) . '" (' . $p['label'] . ')',
            'meta' => ['process_id' => $proc['id'], 'line_id' => $ctx['line']['id'], 'param_id' => $paramId],
        ]);
        return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_engineer_auth')];
    }
    if ((string)$mapped['id'] === (string)$actor['id']) {
        return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_self_approve')];
    }
    /* X-10 Q11: an engineer who already rejected this value cannot approve it here either */
    if (in_array((int)$mapped['id'], ppcl_ovq_rejecters($pdo, (int)$actor['userId'], (string)$proc['id'], (string)$ctx['line']['id'], (string)$set['id'],
            $paramId, ppcl_approval_value((string)$j['approvalValue'])), true)) {
        return ['ok' => false, 'status' => 409, 'error' => __('ppcl.ovq.err.same_engineer')];
    }
    /* X-10 Q12: a value rejected twice is measured again or discarded - on this path too, as in the queue (a third engineer
       could approve it here, found 2026-10-28) */
    if (count(ppcl_ovq_rejections($pdo, (int)$actor['userId'], (string)$proc['id'], (string)$ctx['line']['id'], (string)$set['id'],
            $paramId, (string)$j['approvalValue'])) >= 2) {
        return ['ok' => false, 'status' => 409, 'error' => __('ppcl.ovq.err.asked_twice')];
    }
    $approver = ['id' => (string)$mapped['id'], 'username' => (string)$mapped['username'], 'displayName' => (string)$mapped['displayName']];
    $token = ppcl_approval_issue($approver, (string)$actor['id'], (string)$proc['id'], $paramId, (string)$j['approvalValue'],
        ppcl_ovq_shift_end($pdo, time()));   /* X-10 Q11: valid until the end of the shift, as from the queue */
    /* a request waiting for this value is answered by this approval: it withdraws itself */
    $waitingHere = ppcl_ovq_pending_for_run($pdo, (int)$actor['userId'], (string)$proc['id'], (string)$ctx['line']['id'])[$set['id'] . '|' . $paramId] ?? null;
    if ($waitingHere !== null) {
        ppcl_ovq_withdraw($pdo, (int)$waitingHere['request_id'], (int)$actor['userId'], 'device', true);
    }
    $approvals = is_array($sd['approvals'] ?? null) ? $sd['approvals'] : [];
    $approvals[$paramId] = ['token' => $token, 'reason' => $reason, 'value' => $j['approvalValue'], 'by' => $approver['username'],
                            'byName' => $approver['displayName'], 'at' => date('c')];
    $sd['approvals'] = $approvals;
    if ($apSig !== null) {
        $aps = is_array($sd['approverSignatures'] ?? null) ? $sd['approverSignatures'] : [];
        $aps[$approver['id']] = ppcl_exe_sig_entry($apSig, $approver);
        $sd['approverSignatures'] = $aps;
    }
    $sets = is_array($draft['sets'] ?? null) ? $draft['sets'] : [];
    $sets[$set['id']] = $sd;
    $draft['sets'] = $sets;
    $draft = ppcl_hist_approved($draft, (string)$set['id'], $paramId, $j['display'], (string)$p['unit'], $approver, $reason);
    ppcl_exe_draft_put($pdo, (string)$proc['id'], (int)$actor['userId'], $draft);
    ppcl_audit_log($pdo, [
        'userId' => $actor['id'], 'username' => $actor['username'], 'displayName' => $actor['displayName'],
        'action' => 'override.approve', 'entityType' => 'override', 'entityId' => $proc['id'] . '/' . $paramId,
        'entityLabel' => $p['label'], 'newValue' => (string)$j['approvalValue'],
        'oldValue' => $j['oos'] === 'below' ? (string)$p['min'] : (string)$p['max'],
        'summary' => $approver['username'] . ' approved' . ($apSig !== null ? ' and signed' : '') . ' the out-of-limit value ' . $j['display'] . ' of "' . $p['label'] . '" for ' . $actor['username'],
        'meta' => ['approver_id' => $approver['id'], 'approver' => $approver['username'], 'process_id' => $proc['id'], 'line_id' => $ctx['line']['id'],
                   'set_id' => $set['id'], 'param_id' => $paramId, 'direction' => $j['oos'], 'reason' => $reason, 'signed' => $apSig !== null],
    ]);
    return ['ok' => true, 'status' => 200, 'approver' => $approver['displayName'], 'paramId' => $paramId,
            'history' => ppcl_exe_history_answer($pdo, $actor, $proc, $draft)];
}

/**
 * X-10: ask an engineer to approve one out-of-limit value of this run - the current set or one already completed -
 * instead of handing the device over. The run goes on; registering waits for the decision (Q1). The rules are
 * inc/ppcl_override_queue.php's; this finds the value as the run holds it now.
 * @return array<string,mixed>
 */
function ppcl_exe_action_request(PDO $pdo, array $actor, array $body): array
{
    $ctx = ppcl_exe_context($pdo, (string)($body['process'] ?? ''), (string)($body['line'] ?? ''));
    if (!$ctx['ok']) { return $ctx; }
    $proc = $ctx['proc'];
    $run = ppcl_exe_run($pdo, $actor, $proc, $ctx['line'], true);
    if (!$run['ok']) { return $run; }
    $draft = (array)$run['draft'];
    if (array_key_exists('readings', $body)) {
        $merged = ppcl_exe_merge_body($proc, $draft, $body);
        if (!$merged['ok']) { return $merged; }
        $draft = ppcl_hist_observe($merged['draft'], $proc, $proc['sets'][(int)($draft['currentSet'] ?? 0)], true, (string)($body['paramId'] ?? ''));
        ppcl_exe_draft_put($pdo, (string)$proc['id'], (int)$actor['userId'], $draft);
    }
    $draft = ppcl_ovq_merge_draft($pdo, $actor, $proc, (string)$ctx['line']['id'], $draft);   /* an approved value needs no new request */
    $paramId = (string)($body['paramId'] ?? '');
    $cur = (int)($draft['currentSet'] ?? 0);
    foreach ($proc['sets'] as $i => $set) {
        if ($i > $cur) { break; }
        $ev = ppcl_exe_evaluate_set($pdo, $actor, $proc, (string)$ctx['line']['id'], $set, ppcl_exe_set_draft($draft, $set['id']));
        foreach ($ev['needApproval'] as $need) {
            if ((string)$need['paramId'] !== $paramId) { continue; }
            $r = ppcl_ovq_raise($pdo, $actor, $proc, $ctx['line'], $set, $need, is_scalar($body['note'] ?? null) ? (string)$body['note'] : '');
            if (!$r['ok']) { return ['ok' => false, 'status' => $r['code'], 'error' => ppcl_ovq_error_text($r['error']), 'reason' => $r['error']]; }
            return ['ok' => true, 'status' => 201, 'request' => ['id' => (int)$r['request']['request_id'], 'status' => 'pending',
                    'expiresAt' => date('c', (int)strtotime((string)$r['request']['expires_at'])), 'attempt' => (int)$r['request']['attempt']], 'paramId' => $paramId];
        }
    }
    return ['ok' => false, 'status' => 422, 'error' => ppcl_ovq_error_text('not_out_of_limit'), 'reason' => 'not_out_of_limit'];
}

/**
 * X-10 Q12 (David 2026-10-28): measure one value of a set already completed again - after an engineer rejected it, or
 * its request ran out or was withdrawn. Only a value that still needs an approval is re-opened: one in limits or
 * approved stays as recorded. Body: set (the completed set's index), paramId, reading {value | samples, comment}, and
 * for a set that must be signed a new drawing of the person (signature) - their earlier one signed the old reading.
 * A request still waiting for the old value is withdrawn (Q16). Answers needApproval when the new value is out of
 * limits too, so the page can ask again.
 * @return array<string,mixed>
 */
function ppcl_exe_action_remeasure(PDO $pdo, array $actor, array $body): array
{
    $ctx = ppcl_exe_context($pdo, (string)($body['process'] ?? ''), (string)($body['line'] ?? ''));
    if (!$ctx['ok']) { return $ctx; }
    $proc = $ctx['proc'];
    $lineId = (string)$ctx['line']['id'];
    $run = ppcl_exe_run($pdo, $actor, $proc, $ctx['line'], false);
    if (!$run['ok'] || $run['draft'] === null) { return $run['ok'] ? ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_stale')] : $run; }
    $draft = (array)$run['draft'];
    $cur = (int)($draft['currentSet'] ?? 0);
    $idx = is_numeric($body['set'] ?? null) ? (int)$body['set'] : -1;
    if ($idx < 0 || $idx >= $cur || !isset($proc['sets'][$idx])) {
        return ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_stale')];
    }
    $set = $proc['sets'][$idx];
    $paramId = (string)($body['paramId'] ?? '');
    $p = null;
    foreach (ppcl_exe_effective($proc, $lineId, $set) as $x) { if ($x['id'] === $paramId) { $p = $x; } }
    if ($p === null) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_param')]; }
    /* only a value that still needs an approval (the queue's approvals read in, as everywhere) */
    $merged = ppcl_ovq_merge_draft($pdo, $actor, $proc, $lineId, $draft);
    $ev = ppcl_exe_evaluate_set($pdo, $actor, $proc, $lineId, $set, ppcl_exe_set_draft($merged, (string)$set['id']));
    if (!in_array($paramId, array_column($ev['needApproval'], 'paramId'), true)) {
        return ['ok' => false, 'status' => 409, 'error' => __('ppcl.ovq.err.remeasure_not_needed', ['label' => $p['label']])];
    }
    $sd = ppcl_exe_set_draft($draft, (string)$set['id']);
    $readings = is_array($sd['readings'] ?? null) ? $sd['readings'] : [];
    $old = ppcl_exe_judge($p, is_array($readings[$paramId] ?? null) ? $readings[$paramId] : []);
    $clean = ppcl_exe_clean_readings([$p], [$paramId => $body['reading'] ?? null]);
    if (!isset($clean[$paramId])) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_param')]; }
    $new = ppcl_exe_judge($p, $clean[$paramId]);
    if ($new['errors'] !== []) { return ['ok' => false, 'status' => 422, 'error' => $new['errors'][0], 'errors' => $new['errors']]; }
    if ($set['requireSignature']) {
        $sig = ppcl_exe_signature($body['signature'] ?? null);
        if (!$sig['ok']) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_signature', ['kb' => (int)(PPCL_EXE_SIG_MAX_BYTES / 1024)])]; }
        if ($sig['value'] === null) { return ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.js_sign_set'), 'signatureMissing' => true]; }
        $sd['signature'] = ppcl_exe_sig_entry($sig['value'], $actor);
    }
    $readings[$paramId] = $clean[$paramId];
    $sd['readings'] = $readings;
    $sd['status'] = ppcl_exe_evaluate_set($pdo, $actor, $proc, $lineId, $set, $sd)['status'];
    $sets = is_array($draft['sets'] ?? null) ? $draft['sets'] : [];
    $draft = ppcl_hist_observe($draft, $proc, $set, true, $paramId);   /* the old reading, for a run that began before OP-112 */
    $sets[$set['id']] = $sd;
    $draft['sets'] = $sets;
    $draft = ppcl_hist_observe($draft, $proc, $set, true, $paramId, true);
    ppcl_exe_draft_put($pdo, (string)$proc['id'], (int)$actor['userId'], $draft);
    $waiting = ppcl_ovq_pending_for_run($pdo, (int)$actor['userId'], (string)$proc['id'], $lineId)[$set['id'] . '|' . $paramId] ?? null;
    if ($waiting !== null && $waiting['value'] !== ppcl_approval_value((string)($new['approvalValue'] ?? ''))) {
        ppcl_ovq_withdraw($pdo, (int)$waiting['request_id'], (int)$actor['userId'], 'remeasured', true);
    }
    ppcl_audit_log($pdo, [
        'userId' => $actor['id'], 'username' => $actor['username'], 'displayName' => $actor['displayName'],
        'action' => 'reading.remeasure', 'entityType' => 'execution', 'entityId' => (string)$proc['id'], 'entityLabel' => (string)$p['label'],
        'pathLabel' => ppcl_exe_path_label($proc), 'oldValue' => (string)$old['display'], 'newValue' => (string)$new['display'],
        'summary' => $actor['username'] . ' measured "' . $p['label'] . '" of set "' . $set['name'] . '" again: ' . $old['display'] . ' -> ' . $new['display'],
        'meta' => ['process_id' => $proc['id'], 'line_id' => $lineId, 'set_id' => $set['id'], 'param_id' => $paramId, 'signed' => $set['requireSignature']],
    ]);
    $need = [];
    if ($new['oos'] !== null) {
        $need[] = ['paramId' => $p['id'], 'label' => $p['label'], 'value' => $new['display'], 'min' => $p['min'], 'max' => $p['max'], 'unit' => $p['unit'],
                   'direction' => $new['oos'], 'setId' => $set['id'], 'setName' => $set['name'], 'approvalValue' => (string)$new['approvalValue']];
    }
    return ['ok' => true, 'status' => 200, 'needApproval' => $need];
}

/** A drawn signature: '' (none) or a PNG data URL of at most 200 KB that really decodes to a PNG. @return array{ok:bool, value:?string} */
function ppcl_exe_signature(mixed $in): array
{
    if ($in === null || $in === '' || $in === false) { return ['ok' => true, 'value' => null]; }
    if (!is_string($in) || !str_starts_with($in, 'data:image/png;base64,') || strlen($in) > (int)ceil(PPCL_EXE_SIG_MAX_BYTES * 4 / 3) + 64) {
        return ['ok' => false, 'value' => null];
    }
    $bin = base64_decode(substr($in, 22), true);
    if ($bin === false || strlen($bin) > PPCL_EXE_SIG_MAX_BYTES || strncmp($bin, "\x89PNG\r\n\x1a\n", 8) !== 0) {
        return ['ok' => false, 'value' => null];
    }
    return ['ok' => true, 'value' => $in];
}

/**
 * A drawing as the draft keeps it: the PNG with who drew it (the signed-in account, or the approver the server
 * verified) and the SERVER time it reached the server.
 * @param array<string,mixed> $who id, username, displayName
 * @return array{png:string, at:string, userId:string, username:string, displayName:string}
 */
function ppcl_exe_sig_entry(string $png, array $who): array
{
    $u = (string)($who['username'] ?? '');
    $d = (string)($who['displayName'] ?? '');
    return ['png' => $png, 'at' => date('c'), 'userId' => (string)($who['id'] ?? ''), 'username' => $u, 'displayName' => $d !== '' ? $d : $u];
}

/** A stored drawing entry read back (a draft row is data), or null when it is not a valid one. @return array{png:string, at:string, userId:string, username:string, displayName:string}|null */
function ppcl_exe_sig_read(mixed $e): ?array
{
    if (!is_array($e) || !is_string($e['png'] ?? null) || $e['png'] === '' || ppcl_exe_signature($e['png'])['value'] === null) { return null; }
    $s = static fn(string $k): string => is_scalar($e[$k] ?? null) ? (string)$e[$k] : '';
    return ['png' => $e['png'], 'at' => $s('at'), 'userId' => $s('userId'), 'username' => $s('username'), 'displayName' => $s('displayName')];
}

/**
 * The engineers who approved an out-of-limit value of one judged set (the approvals the server verified).
 * @param list<array<string,mixed>> $results ppcl_exe_evaluate_set()['results']
 * @return array<string, array{userId:string, username:string, displayName:string, paramIds:list<string>, labels:list<string>}> keyed by the approver's id
 */
function ppcl_exe_set_approvers(array $results): array
{
    $out = [];
    foreach ($results as $r) {
        $ov = $r['limitOverride'] ?? null;
        if (!is_array($ov) || empty($ov['approved'])) { continue; }
        $aid = (string)($ov['approvedByUserId'] ?? '');
        if ($aid === '') { continue; }
        $out[$aid] ??= ['userId' => $aid, 'username' => (string)($ov['approvedByUsername'] ?? ''),
                        'displayName' => (string)($ov['approvedByDisplayName'] ?? ''), 'paramIds' => [], 'labels' => []];
        $out[$aid]['paramIds'][] = (string)$r['paramId'];
        $out[$aid]['labels'][] = (string)$r['label'];
    }
    return $out;
}

/** An approved result as an entry of needApproval (the approval dialog asks for it again). @param array<string,mixed> $r */
function ppcl_exe_need_again(array $r): array
{
    $ov = is_array($r['limitOverride'] ?? null) ? $r['limitOverride'] : [];
    $val = is_array($r['samples'] ?? null)
        ? implode('; ', array_map(static fn($x): string => $x === null ? '—' : ppcl_approval_value($x), $r['samples']))
        : ppcl_approval_value($r['value'] ?? '');
    return ['paramId' => $r['paramId'], 'label' => $r['label'], 'value' => $val, 'min' => $r['min'], 'max' => $r['max'],
            'unit' => (string)($r['unit'] ?? ''), 'direction' => (string)($ov['direction'] ?? ''), 'setId' => $r['setId'], 'setName' => $r['setName'],
            'signature' => true];
}

/**
 * Every signature the configuration requires that the run does not hold (OP-12): for each set whose requireSignature
 * is ticked, the person filling it in and every engineer who approved an out-of-limit value in it; the record's
 * sign-off when the configuration says "sign off the record". Each gap names the set and the signer.
 * @param array<string,mixed> $all ppcl_exe_evaluate_all()
 * @return list<array{kind:string, setId:?string, setName:?string, who:string, paramIds:list<string>, text:string}>
 */
function ppcl_exe_signature_gaps(array $proc, array $all, array $draft, bool $hasRecordSignature): array
{
    $gaps = [];
    foreach ($all['sets'] as $s) {
        $set = $s['set'];
        if (!$set['requireSignature']) { continue; }
        $sd = ppcl_exe_set_draft($draft, (string)$set['id']);
        if (ppcl_exe_sig_read($sd['signature'] ?? null) === null) {
            $gaps[] = ['kind' => 'filler', 'setId' => (string)$set['id'], 'setName' => (string)$set['name'], 'who' => '', 'paramIds' => [],
                       'text' => __('ppcl.execute.sig_gap_filler', ['set' => (string)$set['name']])];
        }
        $have = is_array($sd['approverSignatures'] ?? null) ? $sd['approverSignatures'] : [];
        foreach (ppcl_exe_set_approvers($s['eval']['results']) as $aid => $ap) {
            if (ppcl_exe_sig_read($have[$aid] ?? null) !== null) { continue; }
            $who = $ap['displayName'] !== '' ? $ap['displayName'] : $ap['username'];
            $gaps[] = ['kind' => 'approver', 'setId' => (string)$set['id'], 'setName' => (string)$set['name'], 'who' => $who, 'paramIds' => $ap['paramIds'],
                       'text' => __('ppcl.execute.sig_gap_approver', ['set' => (string)$set['name'], 'name' => $who])];
        }
    }
    if (!empty($proc['recordSignature']) && !$hasRecordSignature) {
        $gaps[] = ['kind' => 'record', 'setId' => null, 'setName' => null, 'who' => '', 'paramIds' => [], 'text' => __('ppcl.execute.sig_gap_record')];
    }
    return $gaps;
}

/** A datetime-local field (server time zone) as a timestamp, or null. */
function ppcl_exe_local_ts(string $s): ?int
{
    /* every form the page-wide picker may send, read the one shared way (inc/local_datetime.php) */
    require_once __DIR__ . '/local_datetime.php';
    $d = wcc_local_datetime($s);
    return $d === null ? null : $d->getTimestamp();
}

/**
 * Register the record. Every set is judged again from the draft, every approval checked again; the sign-off
 * fields and the signature are validated; the number is allocated under a lock in the same transaction that
 * writes the record, and the draft is deleted with it.
 * @return array<string,mixed>
 */
function ppcl_exe_action_register(PDO $pdo, array $actor, array $body): array
{
    $ctx = ppcl_exe_context($pdo, (string)($body['process'] ?? ''), (string)($body['line'] ?? ''));
    if (!$ctx['ok']) { return $ctx; }
    $proc = $ctx['proc'];
    $line = $ctx['line'];
    $draft = ppcl_exe_draft_get($pdo, (string)$proc['id'], (int)$actor['userId']);
    if ($draft === null) { return ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_no_run')]; }
    $run = ppcl_exe_run($pdo, $actor, $proc, $line, false);
    if (!$run['ok']) { return $run; }
    if ((int)($draft['currentSet'] ?? 0) < count($proc['sets'])) {
        return ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_sets_open')];
    }
    if (array_key_exists('meta', $body)) {
        $draft['meta'] = ppcl_exe_clean_meta($body['meta']);
        ppcl_exe_draft_put($pdo, (string)$proc['id'], (int)$actor['userId'], $draft);
    }
    ppcl_ovq_withdraw_stale($pdo, $actor, $proc, (string)$line['id'], $draft);   /* X-10: a request for a value no longer read */
    $draft = ppcl_ovq_merge_draft($pdo, $actor, $proc, (string)$line['id'], $draft);   /* X-10: approved requests */
    $all = ppcl_exe_evaluate_all($pdo, $actor, $proc, (string)$line['id'], $draft);
    if ($all['errors'] !== []) {
        return ['ok' => false, 'status' => 422, 'error' => $all['errors'][0], 'errors' => $all['errors']];
    }
    if ($all['needApproval'] !== []) {
        /* X-10 (Q1): values still waiting for an engineer - registering waits (409); values nobody was asked about - 422 */
        $waiting = ppcl_ovq_pending_for_run($pdo, (int)$actor['userId'], (string)$proc['id'], (string)$line['id']);
        $allWaiting = array_filter($all['needApproval'], static fn(array $n): bool =>
            ($waiting[$n['setId'] . '|' . $n['paramId']]['value'] ?? null) === ppcl_approval_value((string)($n['approvalValue'] ?? ''))) === $all['needApproval'];
        return ['ok' => false, 'status' => $allWaiting ? 409 : 422, 'waiting' => $allWaiting,
                'error' => $allWaiting ? __n('ppcl.ovq.register_waits', count($all['needApproval'])) : __n('ppcl.execute.err_need_approval', count($all['needApproval'])),
                'needApproval' => $all['needApproval']];
    }

    /* the sign-off */
    $m = ppcl_exe_clean_meta($draft['meta'] ?? []);
    $so = ppcl_exe_signoff_check($proc, $all, $m, $body['signature'] ?? null, $draft);
    if ($so['errors'] !== []) {
        return ['ok' => false, 'status' => 422, 'error' => $so['errors'][0], 'errors' => $so['errors'],
                'signatureGaps' => array_map(static fn(array $g): array => ['kind' => $g['kind'], 'setId' => $g['setId'], 'text' => $g['text']], $so['gaps'])];
    }

    $record = ppcl_exe_build_record($pdo, $actor, $proc, $line, $draft, $all, $m, (int)$so['startTs'], (int)$so['doneTs'], $so['signature']);

    /* the number and the record, in one transaction (with this person's draft deleted in it) */
    $stored = ppcl_exe_store_record($pdo, $actor, $proc, $line, $record, (int)$actor['userId'], 'execute');
    if (!$stored['ok']) { return $stored; }
    $record = $stored['record'];

    /* recorded after the fact: never refused here, but what the qualification check finds is logged */
    pcm_gate_recorded($pdo, (int)$actor['userId'], ['process_id' => (string)$proc['id']], PPCL_EXE_DOOR_RECORD, $record['recordNumber']);
    return ['ok' => true, 'status' => 200, 'recordId' => $record['id'], 'recordNumber' => $record['recordNumber'], 'overallStatus' => $record['overallStatus']];
}

/**
 * The sign-off rules registration applies (the run page and the device API alike): a batch / lot, a shift from the
 * configuration's list (required when it is checked per shift), started and completed times in order and not in the
 * future, a reaction note when anything FAILed, a record signature that is a PNG of at most 200 KB when one is sent,
 * and every REQUIRED signature present (OP-12, ppcl_exe_signature_gaps): the record's when the configuration says
 * "sign off the record", each ticked set's and the engineers' who approved a value in it - one message naming
 * every set and signer that is missing.
 * @param array<string,string> $m the cleaned sign-off fields (ppcl_exe_clean_meta)
 * @param array<string,mixed> $draft the run (the sets' signatures)
 * @return array{errors:list<string>, startTs:?int, doneTs:?int, signature:?string, gaps:list<array<string,mixed>>}
 */
function ppcl_exe_signoff_check(array $proc, array $all, array $m, mixed $signatureIn, array $draft): array
{
    $errs = [];
    if ($m['batch'] === '') { $errs[] = __('ppcl.execute.err_batch'); }
    $shifts = ppcl_exe_shifts($proc);
    if ($m['shift'] !== '' && !in_array($m['shift'], $shifts['list'], true)) { $errs[] = __('ppcl.execute.err_shift'); }
    if ($m['shift'] === '' && $shifts['scheduled']) { $errs[] = __('ppcl.execute.err_shift_required'); }
    $now = time();
    $startTs = ppcl_exe_local_ts($m['startedAt']);
    $doneTs = ppcl_exe_local_ts($m['completedAt']);
    if ($startTs === null || $doneTs === null) { $errs[] = __('ppcl.execute.err_times'); }
    elseif ($startTs > $doneTs) { $errs[] = __('ppcl.execute.err_times_order'); }
    elseif ($doneTs > $now + PPCL_EXE_SKEW) { $errs[] = __('ppcl.execute.err_times_future'); }
    if ($all['overall'] === 'FAIL' && $m['reaction'] === '') { $errs[] = __('ppcl.execute.err_reaction'); }
    $sig = ppcl_exe_signature($signatureIn);
    if (!$sig['ok']) { $errs[] = __('ppcl.execute.err_signature', ['kb' => (int)(PPCL_EXE_SIG_MAX_BYTES / 1024)]); }
    /* a bad drawing is reported above - not again as "missing" */
    $gaps = ppcl_exe_signature_gaps($proc, $all, $draft, !$sig['ok'] || $sig['value'] !== null);
    if ($gaps !== []) { $errs[] = __('ppcl.execute.err_sig_missing', ['list' => implode('; ', array_column($gaps, 'text'))]); }
    return ['errors' => $errs, 'startTs' => $startTs, 'doneTs' => $doneTs, 'signature' => $sig['value'], 'gaps' => $gaps];
}

/**
 * Number the record and store it - the ONE allocator (the run page and the device API): the counter row is locked,
 * the number is max(counter, highest PPCL-##### stored) + 1, the record is a plain INSERT, the configuration's use
 * count goes up, the draft of $draftUserId (the page's run) is deleted and the registration is audited - all in one
 * transaction. The webhook goes out after the commit.
 * @param array<string,mixed> $record built by ppcl_exe_build_record(); its recordNumber is set here
 * @return array{ok:bool, status:int, error?:string, record?:array<string,mixed>}
 */
function ppcl_exe_store_record(PDO $pdo, array $actor, array $proc, array $line, array $record, ?int $draftUserId, string $source): array
{
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT IGNORE INTO app_settings (category, setting_key, setting_value) VALUES ('PPCL', 'ppcl.record_seq', '0')")->execute();
        $seq = (int)$pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'ppcl.record_seq' FOR UPDATE")->fetchColumn();
        $high = (int)$pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(record_number, 6) AS UNSIGNED)), 0) FROM ppcl_s_records WHERE record_number REGEXP '^PPCL-[0-9]+$'")->fetchColumn();
        $n = max($seq, $high) + 1;
        $record['recordNumber'] = 'PPCL-' . str_pad((string)$n, 5, '0', STR_PAD_LEFT);
        $pdo->prepare("UPDATE app_settings SET setting_value = ? WHERE setting_key = 'ppcl.record_seq'")->execute([(string)$n]);
        /* the registration limit (OP-12, inc/ppcl_overrate.php): counted under the counter's lock, so exact -
           accepted either way, flagged when above the configuration's schedule x allowance */
        $over = ppcl_rate_check($pdo, (string)$proc['id'], $proc['schedule'] ?? null, $proc['rateAllowance'] ?? null, (int)strtotime((string)$record['timestamp']));
        unset($record['overRate']);
        if ($over !== null) { $record['overRate'] = $over; }
        /* a plain INSERT: a number or id that is somehow taken fails here and nothing is written - never an
           IGNORE or an upsert that would leave a different record under the number this person is shown */
        $pdo->prepare('INSERT INTO ppcl_s_records (id, record_number, payload_json, overall_status, production_line_id, production_line_name,
                                                   batch_or_lot, filled_by, started_at, completed_at, created_at, voided)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,0)')
            ->execute([$record['id'], $record['recordNumber'], ppcl_jenc($record), $record['overallStatus'], $record['productionLineId'],
                       $record['productionLineName'], $record['batchOrLotNumber'], $record['filledBy'], $record['startedAt'], $record['timestamp'], $record['createdAt']]);
        $pdo->prepare('UPDATE ppcl_s_processes SET use_count = use_count + 1, last_used_at = ? WHERE id = ?')->execute([$record['timestamp'], $proc['id']]);
        if ($draftUserId !== null) { ppcl_exe_draft_delete($pdo, (string)$proc['id'], $draftUserId); }
        $overrides = 0;
        foreach ($record['parameterResults'] as $pr) { if (!empty($pr['limitOverride']['approved'])) { $overrides++; } }
        $meta = ['overrides' => $overrides, 'process_id' => $proc['id'], 'line_id' => $line['id'], 'sets' => $record['setCount'], 'source' => $source];
        if ($source !== 'execute') { $meta['auth'] = (string)($actor['authType'] ?? ''); }
        if ($over !== null) { $meta['over_rate'] = $over; }
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'], 'username' => $actor['username'], 'displayName' => $actor['displayName'],
            'action' => 'record.register', 'entityType' => 'record', 'entityId' => $record['id'], 'entityLabel' => $record['recordNumber'],
            'pathLabel' => ppcl_exe_path_label($proc), 'newValue' => $record['overallStatus'],
            'summary' => $actor['username'] . ' registered ' . $record['recordNumber'] . ' (' . $record['overallStatus'] . ') · lot ' . $record['batchOrLotNumber']
                       . ' · ' . $proc['name'] . ($record['reactionNote'] !== '' ? ' · reaction noted' : '') . ($over !== null ? ' · over the expected rate' : ''),
            'meta' => $meta,
        ]);
        if ($over !== null) {
            ppcl_audit_log($pdo, [
                'userId' => $actor['id'], 'username' => $actor['username'], 'displayName' => $actor['displayName'],
                'action' => 'record.over_rate', 'entityType' => 'record', 'entityId' => $record['id'], 'entityLabel' => $record['recordNumber'],
                'pathLabel' => ppcl_exe_path_label($proc), 'newValue' => (string)$over['count'], 'oldValue' => ppcl_rate_num($over['limit']),
                'summary' => $record['recordNumber'] . ' is registration ' . $over['count'] . ' of ' . $proc['name'] . ' on ' . $over['day']
                           . ': above the limit of ' . ppcl_rate_num($over['limit']) . ' (' . $over['expected'] . ' expected x ' . ppcl_rate_num($over['allowance'])
                           . ') - accepted and flagged',
                'meta' => $over + ['process_id' => $proc['id'], 'line_id' => $line['id'], 'source' => $source],
            ]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            return ['ok' => false, 'status' => 409, 'error' => __('ppcl.execute.err_number_taken')];
        }
        throw $e;
    }

    ppcl_dispatch_webhooks($pdo, 'record.created', [
        'id' => $record['id'], 'recordNumber' => $record['recordNumber'], 'overallStatus' => $record['overallStatus'], 'productionLineId' => $record['productionLineId'],
    ]);
    return ['ok' => true, 'status' => 200, 'record' => $record];
}

/**
 * The record, in the shape the studio built (registerPPCL) so the records page, analytics, coverage, REST v1 and
 * the webhooks read it unchanged - with every judgement, name and time taken from the server.
 * @return array<string,mixed>
 */
function ppcl_exe_build_record(PDO $pdo, array $actor, array $proc, array $line, array $draft, array $all, array $m, int $startTs, int $doneTs, ?string $signature): array
{
    $years = max(1, min(100, (int)(wcc_module_setting($pdo, 'ppcl', 'retention_years', '15') ?? '15')));
    $completed = date('c', $doneTs);
    $setResults = [];
    $allResults = [];
    $keep = static function (array $r): array { unset($r['required'], $r['display']); return $r; };
    $all['sets'] = ppcl_hist_into_results($pdo, $actor, (string)$proc['id'], (string)$line['id'], $draft, $all['sets'], $startTs);   /* OP-112 */
    foreach ($all['sets'] as $s) {
        $res = $s['eval']['results'];
        /* the set's OWN drawing (OP-12) - never a copy of the record's, as before 0064 - signed by the person filling
           it in at the server time it was drawn; signedAt is the set's completion when it carries no signature */
        $sd = ppcl_exe_set_draft($draft, (string)$s['set']['id']);
        $own = ppcl_exe_sig_read($sd['signature'] ?? null);
        $row = [
            'setId' => $s['set']['id'], 'setName' => $s['set']['name'], 'order' => $s['index'], 'overallStatus' => $s['eval']['status'],
            'filledBy' => $actor['displayName'], 'filledByUsername' => $actor['username'],
            'signedAt' => $own !== null && $own['at'] !== '' ? $own['at'] : ($s['completedAt'] !== '' ? $s['completedAt'] : $completed),
            'requireSignature' => $s['set']['requireSignature'],
            'signature' => $own !== null ? $own['png'] : null,
            'parameterResults' => array_map($keep, $res),
        ];
        /* the engineers who approved a value of this set and signed it, with their name and the server time - only
           approvers of values this record carries; present only when there is one */
        $approvers = ppcl_exe_set_approvers($res);
        $aps = [];
        foreach ((is_array($sd['approverSignatures'] ?? null) ? $sd['approverSignatures'] : []) as $aid => $e) {
            $e = ppcl_exe_sig_read($e);
            if ($e === null || !isset($approvers[(string)$aid])) { continue; }
            $ap = $approvers[(string)$aid];
            $aps[] = ['userId' => (string)$aid, 'username' => $ap['username'], 'displayName' => $ap['displayName'] !== '' ? $ap['displayName'] : $ap['username'],
                      'signedAt' => $e['at'], 'signature' => $e['png'], 'paramIds' => $ap['paramIds']];
        }
        if ($aps !== []) { $row['approverSignatures'] = $aps; }
        $setResults[] = $row;
        foreach ($res as $r) { $allResults[] = $r; }
    }
    $p = $proc['path'];
    return [
        'id' => ppcl_uid('id'),
        'recordNumber' => '',
        'startedAt' => date('c', $startTs),
        'timestamp' => $completed,
        'createdAt' => date('c'),
        'productionLineId' => (string)$line['id'],
        'productionLineName' => (string)$line['name'],
        'productionLineCode' => (string)($line['code'] ?? ''),
        'filledBy' => $actor['displayName'],
        'filledByUserId' => $actor['id'],
        'filledByUsername' => $actor['username'],
        'batchOrLotNumber' => $m['batch'],
        'shift' => $m['shift'],
        'notes' => $m['notes'],
        'reactionNote' => $m['reaction'],
        'correctiveAction' => $m['reaction'],
        'overallStatus' => $all['overall'],
        'locked' => true,
        'voided' => false,
        'voidedAt' => null,
        'voidReason' => null,
        'configRevision' => (int)$proc['revision'],
        'retentionYears' => $years,
        'retentionUntil' => date('c', (int)strtotime('+' . $years . ' years', $doneTs)),
        'complianceFramework' => 'IATF16949/VDA-oriented PPCL archive',
        'hierarchy' => [
            'buildingId' => $p['buildingId'], 'buildingName' => $p['buildingName'],
            'projectId' => $p['projectId'], 'projectName' => $p['projectName'],
            'familyId' => $p['familyId'], 'familyName' => $p['familyName'],
            'productId' => $p['productId'], 'productName' => $p['productName'],
            'processId' => (string)$proc['id'], 'processName' => (string)$proc['name'], 'processDescription' => (string)$proc['description'],
        ],
        'setResults' => $setResults,
        'setCount' => count($setResults),
        'specificationSnapshot' => array_map(static fn(array $r): array => [
            'paramId' => $r['paramId'], 'label' => $r['label'], 'type' => $r['type'], 'unit' => $r['unit'], 'min' => $r['min'], 'max' => $r['max'],
            'required' => $r['required'], 'isSpecialCharacteristic' => $r['isSpecialCharacteristic'], 'controlMethod' => $r['controlMethod'],
            'measurementMethod' => $r['measurementMethod'], 'lineOverrideApplied' => $r['lineOverrideApplied'], 'setId' => $r['setId'], 'setName' => $r['setName'],
        ], $allResults),
        'parameterResults' => array_map($keep, $allResults),
        /* the record's sign-off drawing: signed by filledBy at createdAt (the server time of registration) */
        'signature' => $signature,
        'createdByUsername' => $actor['username'],
        'registeredBy' => $actor['displayName'],
        'registeredByUserId' => $actor['id'],
        'registeredByUsername' => $actor['username'],
        'serverEvaluated' => true,
        'source' => 'execute',
        'runStartedAt' => (string)($draft['startedAt'] ?? ''),
    ];
}

/** Throw the run away (this person's draft of this configuration). @return array<string,mixed> */
function ppcl_exe_action_discard(PDO $pdo, array $actor, string $processId): array
{
    /* X-10 Q14: the run's waiting requests are withdrawn with it, the operator told why */
    $st = $pdo->prepare("SELECT request_id FROM ppcl_s_override_requests WHERE requester_id = ? AND process_id = ? AND status = 'pending'");
    $st->execute([(int)$actor['userId'], $processId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        ppcl_ovq_withdraw($pdo, (int)$rid, (int)$actor['userId'], 'discarded', true);
    }
    $n = ppcl_exe_draft_delete($pdo, $processId, (int)$actor['userId']);
    if ($n > 0) {
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'], 'username' => $actor['username'], 'displayName' => $actor['displayName'],
            'action' => 'draft.discard', 'entityType' => 'execution', 'entityId' => $processId,
            'summary' => $actor['username'] . ' discarded an unfinished checklist of ' . $processId,
            'meta' => ['process_id' => $processId],
        ]);
    }
    return ['ok' => true, 'status' => 200, 'deleted' => $n];
}

/* ============================================================== the device API (lane pda, 2026-10-14) */

/*
 * api/ppcl/records.php POST (and REST v1 POST /api/ppcl/v1/records) registers a COMPLETE checklist from a device or
 * an integration in one call. David (2026-10-14): it decides exactly like the run page - it stored the record as the
 * device sent it (number, PASS/FAIL, overall result, "filled by"), checking only the engineer approvals. The caller
 * now sends what was MEASURED; everything that makes the record a quality record is decided below with the page's
 * own functions (ppcl_exe_effective, ppcl_exe_judge, ppcl_exe_approval_valid, ppcl_exe_evaluate_all,
 * ppcl_exe_signoff_check, ppcl_exe_build_record, ppcl_exe_store_record). The device API answers in English, as every
 * PPCL API answer does.
 */

/** an id a caller may give its submission, so that a retry after a lost answer cannot register it twice */
const PPCL_EXE_SUBMISSION_ID = '/^[A-Za-z0-9_.:-]{1,64}$/';

/**
 * The API caller as the run's actor. A person (CMMS session or module token) is built from their users row - the
 * identity the run page uses; a module API key is a device: the key's own id, "api:<name>" and the key's name. The
 * approvals verifyApprover issues are bound to this id (ppcl_current_user()['id']), so the two must agree.
 * @param array<string,mixed> $u ppcl_current_user()
 * @return array<string,mixed>|null
 */
function ppcl_exe_api_actor(PDO $pdo, array $u): ?array
{
    if (($u['authType'] ?? '') === 'api_key') {
        $id = (string)($u['id'] ?? '');
        if ($id === '') { return null; }
        return ['id' => $id, 'userId' => 0, 'username' => (string)($u['username'] ?? 'api:key'), 'displayName' => (string)($u['displayName'] ?? 'API key'),
                'role' => 'integration', 'active' => true, 'permissions' => array_values(array_map('strval', (array)($u['permissions'] ?? []))), 'authType' => 'api_key'];
    }
    $id = (string)($u['id'] ?? '');
    if (!ctype_digit($id) || (int)$id <= 0) { return null; }
    $a = ppcl_exe_actor($pdo, (int)$id);
    if ($a !== null) { $a['authType'] = (string)($u['authType'] ?? 'cmms_session'); }
    return $a;
}

/**
 * A device's time as the form value the page's reader takes: an ISO 8601 time with an offset or Z (date('c'),
 * toISOString()) becomes the server's local Y-m-dTH:i:s; anything else is returned as given, for
 * ppcl_exe_local_ts() to read or refuse. An impossible date or hour is returned as given, so it is refused.
 */
function ppcl_exe_api_time(mixed $v): string
{
    if (!is_scalar($v)) { return ''; }
    $s = trim((string)$v);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d{1,6})?(Z|[+-]\d{2}:?\d{2})$/', $s, $m) !== 1) { return $s; }
    try {
        $d = new DateTimeImmutable($m[1] . 'T' . $m[2] . ':' . $m[3] . ':' . ($m[4] !== '' ? $m[4] : '00') . ($m[5] === 'Z' ? '+00:00' : $m[5]));
    } catch (Exception $e) {
        return $s;
    }
    if ($d->format('Y-m-d H:i') !== $m[1] . ' ' . $m[2] . ':' . $m[3]) { return $s; }   /* rolled over: 30 Feb, 24:00 */
    return $d->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i:s');
}

/**
 * The parts of a device submission the server reads - in either shape - and nothing else:
 *   {processId, lineId, readings: {<setId>: {<paramId>: {value, samples, comment}}} or {<paramId>: ...} (a bare value
 *    is read as {value}), approvals: {<paramId>: "<approval>" | {token, reason}}, meta: {batch, shift, notes, reaction,
 *    startedAt, completedAt}, signature (the record's sign-off), setSignatures: {<setId>: "<png>"} (the person
 *    filling in), approverSignatures: {<setId>: "<png>" | {<engineer username or id>: "<png>"}} (OP-12), id?,
 *    configRevision?}
 *   or the studio's record ({"record": {...}}; REST v1 also takes it bare): hierarchy.processId, productionLineId,
 *    parameterResults[] (paramId, setId, value, samples, comment, limitOverride.approval and .reason),
 *    batchOrLotNumber, shift, notes, reactionNote or correctiveAction, startedAt, timestamp, signature, id,
 *    configRevision.
 * A status, a record number, an overall result, "filled by", "registered by" or an approver a caller sends is not read.
 * @return array{ok:bool, status?:int, error?:string, sub?:array<string,mixed>}
 */
function ppcl_exe_submission(array $input): array
{
    $bad = static fn(string $e, int $code = 400): array => ['ok' => false, 'status' => $code, 'error' => $e];
    $r = is_array($input['record'] ?? null) ? $input['record'] : $input;
    $str = static fn($v): string => is_string($v) || is_int($v) ? trim((string)$v) : '';
    $h = is_array($r['hierarchy'] ?? null) ? $r['hierarchy'] : [];
    $processId = $str($r['processId'] ?? ($h['processId'] ?? ''));
    $lineId = $str($r['lineId'] ?? ($r['productionLineId'] ?? ''));
    if ($processId === '' || strlen($processId) > 64) { return $bad('Invalid record payload: processId (the configuration) is required.'); }
    if ($lineId === '' || strlen($lineId) > 64) { return $bad('Invalid record payload: lineId (the production line) is required.'); }
    $id = '';
    if (isset($r['id']) && $r['id'] !== '') {
        $id = is_string($r['id']) ? $r['id'] : '';
        if (preg_match(PPCL_EXE_SUBMISSION_ID, $id) !== 1) { return $bad('Invalid record payload: id must be 1-64 letters, digits or . _ : -'); }
    }
    $rev = null;
    if (isset($r['configRevision']) && $r['configRevision'] !== '') {
        if (!is_numeric($r['configRevision'])) { return $bad('Invalid record payload: configRevision must be a number.'); }
        $rev = (int)$r['configRevision'];
    }

    $readings = []; $approvals = []; $legacy = [];
    $isLegacy = array_key_exists('parameterResults', $r) && !array_key_exists('readings', $r);
    if ($isLegacy) {
        /* the Records table counted parameterResults with .length: an object {"length": "<form ...>"} put raw markup in
           front of every reader (2026-10-12). A record's results are a list - anything else is refused, as before. */
        if (!is_array($r['parameterResults']) || !array_is_list($r['parameterResults'])) {
            return $bad('Invalid record payload: parameterResults must be a list', 422);
        }
        foreach ($r['parameterResults'] as $i => $pr) {
            if (!is_array($pr) || $str($pr['paramId'] ?? '') === '') { return $bad('Invalid record payload: parameterResults[' . $i . '] has no paramId.'); }
            $pid = $str($pr['paramId']);
            $legacy[] = ['paramId' => $pid, 'setId' => $str($pr['setId'] ?? ''),
                         'reading' => ['value' => $pr['value'] ?? '', 'samples' => $pr['samples'] ?? null, 'comment' => $pr['comment'] ?? '']];
            $ov = $pr['limitOverride'] ?? null;
            if (is_array($ov) && is_string($ov['approval'] ?? null) && $ov['approval'] !== '') {
                $approvals[$pid] = ['token' => $ov['approval'], 'reason' => $ov['reason'] ?? ''];
            }
        }
    } elseif (array_key_exists('readings', $r)) {
        if (!is_array($r['readings']) || ($r['readings'] !== [] && array_is_list($r['readings']))) {
            return $bad('Invalid record payload: readings must be an object keyed by set id or parameter id.');
        }
        $readings = $r['readings'];
    }
    if (array_key_exists('approvals', $r) && $r['approvals'] !== null) {
        if (!is_array($r['approvals']) || ($r['approvals'] !== [] && array_is_list($r['approvals']))) {
            return $bad('Invalid record payload: approvals must be an object keyed by parameter id.');
        }
        foreach ($r['approvals'] as $pid => $a) {
            if (is_string($a)) { $approvals[(string)$pid] = ['token' => $a, 'reason' => '']; continue; }
            if (!is_array($a)) { return $bad('Invalid record payload: the approval of "' . $pid . '" must be the approval text or {token, reason}.'); }
            $tok = $a['token'] ?? ($a['approval'] ?? '');
            $approvals[(string)$pid] = ['token' => is_string($tok) ? $tok : '', 'reason' => $a['reason'] ?? ''];
        }
    }
    foreach ($approvals as $pid => $a) {
        $reason = is_scalar($a['reason']) ? trim((string)$a['reason']) : '';
        if (mb_strlen($reason) > 200) { return $bad(__('ppcl.execute.err_reason'), 422); }
        $approvals[$pid]['reason'] = $reason;
    }

    /* the sign-off: the explicit meta wins over the studio's record fields */
    $reactionNote = $r['reactionNote'] ?? '';
    $meta = [
        'batch' => $r['batchOrLotNumber'] ?? '', 'shift' => $r['shift'] ?? '', 'notes' => $r['notes'] ?? '',
        'reaction' => $reactionNote !== '' ? $reactionNote : ($r['correctiveAction'] ?? ''),
        'startedAt' => $r['startedAt'] ?? '', 'completedAt' => $r['completedAt'] ?? ($r['timestamp'] ?? ''),
    ];
    if (array_key_exists('meta', $r) && $r['meta'] !== null) {
        if (!is_array($r['meta'])) { return $bad('Invalid record payload: meta must be an object.'); }
        foreach (['batch', 'shift', 'notes', 'reaction', 'startedAt', 'completedAt'] as $k) {
            if (array_key_exists($k, $r['meta'])) { $meta[$k] = $r['meta'][$k]; }
        }
    }
    $meta['startedAt'] = ppcl_exe_api_time($meta['startedAt']);
    $meta['completedAt'] = ppcl_exe_api_time($meta['completedAt']);

    /* the signatures per set (OP-12): setSignatures {<setId>: "<png>"} - the person filling it in; approverSignatures
       {<setId>: "<png>"} (the set's one approving engineer) or {<setId>: {<username or user id>: "<png>"}}. The studio's
       record shape carries them as setResults[].signature by setId: those are read when they are drawings (it also
       carried other things there, which were never read and are not now). Checked against the sets later. */
    $setSigs = []; $apSigs = [];
    $obj = static fn($v): bool => is_array($v) && ($v === [] || !array_is_list($v));
    if (array_key_exists('setSignatures', $r) && $r['setSignatures'] !== null) {
        if (!$obj($r['setSignatures'])) { return $bad('Invalid record payload: setSignatures must be an object keyed by set id.'); }
        foreach ($r['setSignatures'] as $sid => $png) { $setSigs[(string)$sid] = $png; }
    } elseif ($isLegacy && is_array($r['setResults'] ?? null)) {
        foreach ($r['setResults'] as $sr) {
            if (is_array($sr) && $str($sr['setId'] ?? '') !== '' && is_string($sr['signature'] ?? null) && ppcl_exe_signature($sr['signature'])['value'] !== null) {
                $setSigs[$str($sr['setId'])] = $sr['signature'];
            }
        }
    }
    if (array_key_exists('approverSignatures', $r) && $r['approverSignatures'] !== null) {
        if (!$obj($r['approverSignatures'])) { return $bad('Invalid record payload: approverSignatures must be an object keyed by set id.'); }
        foreach ($r['approverSignatures'] as $sid => $v) {
            if (!is_string($v) && !$obj($v)) {
                return $bad('Invalid record payload: approverSignatures of set "' . $sid . '" must be the drawing or {"<engineer username>": "<drawing>"}.');
            }
            $apSigs[(string)$sid] = $v;
        }
    }

    return ['ok' => true, 'sub' => [
        'id' => $id, 'processId' => $processId, 'lineId' => $lineId, 'configRevision' => $rev,
        'readings' => $readings, 'legacy' => $legacy, 'approvals' => $approvals, 'meta' => $meta,
        'signature' => $r['signature'] ?? null, 'setSignatures' => $setSigs, 'approverSignatures' => $apSigs,
    ]];
}

/**
 * The submission's readings set by set, for this configuration: per set when every key names one of its sets (and
 * none names a parameter), otherwise per parameter, each put in the one set that holds it. A parameter the
 * configuration does not have, or one in several sets sent without its set, is named.
 * @param array<string,mixed> $sub ppcl_exe_submission()['sub']
 * @return array{sets:array<string,array<string,mixed>>, unknown:list<string>, ambiguous:list<string>, n:int}
 */
function ppcl_exe_submission_sets(array $proc, array $sub): array
{
    $setParams = []; $where = [];
    foreach ($proc['sets'] as $set) {
        $setParams[$set['id']] = [];
        foreach ($set['parameters'] as $p) { $setParams[$set['id']][$p['id']] = true; $where[$p['id']][] = $set['id']; }
    }
    $asReading = static fn($v): array => is_array($v) ? $v : ['value' => $v];
    $out = array_fill_keys(array_keys($setParams), []);
    $unknown = []; $ambiguous = []; $n = 0;
    $put = static function (string $pid, string $setId, $reading) use (&$out, &$unknown, &$ambiguous, &$n, $setParams, $where, $asReading): void {
        if ($setId !== '' && isset($setParams[$setId][$pid])) { $out[$setId][$pid] = $asReading($reading); $n++; return; }
        $in = $where[$pid] ?? [];
        if ($in === []) { $unknown[] = ($setId !== '' ? $setId . '/' : '') . $pid; return; }
        if (count($in) > 1) { $ambiguous[] = $pid; return; }
        $out[$in[0]][$pid] = $asReading($reading);
        $n++;
    };
    if ($sub['legacy'] !== []) {
        foreach ($sub['legacy'] as $e) { $put($e['paramId'], $e['setId'], $e['reading']); }
    } else {
        $keys = array_map('strval', array_keys($sub['readings']));
        $perSet = $keys !== [] && array_diff($keys, array_keys($setParams)) === [] && array_intersect($keys, array_keys($where)) === [];
        foreach ($sub['readings'] as $k => $v) {
            if ($perSet) {
                if (!is_array($v) || ($v !== [] && array_is_list($v))) { $unknown[] = (string)$k; continue; }
                foreach ($v as $pid => $reading) { $put((string)$pid, (string)$k, $reading); }
            } else {
                $put((string)$k, '', $v);
            }
        }
    }
    return ['sets' => $out, 'unknown' => array_values(array_unique($unknown)), 'ambiguous' => array_values(array_unique($ambiguous)), 'n' => $n];
}

/**
 * Register a complete submission (the device API's entry point). Refusals: 404 an unknown configuration or line,
 * 409 a line that is not active, a configuration not assigned to the line, a submission made against another
 * revision, an id already registered; 422 a rule: no readings, an unknown parameter, a reading the page would refuse,
 * an out-of-limit value without a valid engineer approval (bound to this caller, configuration, parameter and value,
 * from someone else who may still approve), a missing batch / time / reaction note, a bad signature, a REQUIRED
 * signature that is missing (OP-12: a ticked set's - the caller's and every approving engineer's - and the record's
 * when the configuration says "sign off the record"; the message names every set and signer). A configuration that
 * requires no signature registers as before. Otherwise the record is numbered by the page's allocator and stored
 * (flagged "overRate" when above the configuration's daily rate - accepted all the same); 201 with the record.
 * @param array<string,mixed> $actor ppcl_exe_api_actor()
 * @param array<string,mixed> $sub   ppcl_exe_submission()['sub']
 * @return array{ok:bool, status:int, error?:string, errors?:list<string>, needApproval?:list<array<string,mixed>>, record?:array<string,mixed>, recordNumber?:string}
 */
function ppcl_exe_register_submission(PDO $pdo, array $actor, array $sub): array
{
    $no = static fn(int $code, string $e, array $x = []): array => ['ok' => false, 'status' => $code, 'error' => $e] + $x;
    $proc = ppcl_exe_process($pdo, (string)$sub['processId']);
    if ($proc === null) { return $no(404, 'Unknown configuration "' . $sub['processId'] . '".'); }
    $st = $pdo->prepare('SELECT id, name, code, building_id, active FROM ppcl_s_production_lines WHERE id = ?');
    $st->execute([(string)$sub['lineId']]);
    $line = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($line)) { return $no(404, 'Unknown production line "' . $sub['lineId'] . '".'); }
    if ((int)$line['active'] !== 1) { return $no(409, 'Production line "' . ppcl_exe_line_label($line) . '" is not active.'); }
    unset($line['active']);
    if (!in_array((string)$line['id'], $proc['assignedLineIds'], true)) {
        return $no(409, 'Configuration "' . $proc['name'] . '" is not assigned to production line "' . ppcl_exe_line_label($line) . '".');
    }
    if ($sub['configRevision'] !== null && (int)$sub['configRevision'] !== (int)$proc['revision']) {
        return $no(409, 'Configuration "' . $proc['name'] . '" is at revision ' . (int)$proc['revision'] . '; this checklist was filled in against revision '
                       . (int)$sub['configRevision'] . '. Fill it in again against the current revision.');
    }
    if ($sub['id'] !== '') {
        $ex = $pdo->prepare('SELECT record_number FROM ppcl_s_records WHERE id = ?');
        $ex->execute([(string)$sub['id']]);
        $num = $ex->fetchColumn();
        if ($num !== false) { return $no(409, 'Record "' . $sub['id'] . '" is already registered (' . $num . ').', ['recordNumber' => (string)$num]); }
    }

    $dist = ppcl_exe_submission_sets($proc, $sub);
    if ($dist['unknown'] !== []) {
        return $no(422, 'Configuration "' . $proc['name'] . '" has no parameter ' . implode(', ', array_map(static fn($x) => '"' . $x . '"', $dist['unknown'])) . '.');
    }
    if ($dist['ambiguous'] !== []) {
        return $no(422, 'Parameter ' . implode(', ', array_map(static fn($x) => '"' . $x . '"', $dist['ambiguous']))
                       . ' is in more than one set: send the readings per set ({"readings": {"<setId>": {"<paramId>": ...}}}).');
    }
    if ($dist['n'] === 0) { return $no(422, 'No readings were sent.'); }

    /* the signatures per set: of sets this configuration has, each a drawing (checked here, required below) */
    $setById = [];
    foreach ($proc['sets'] as $set) { $setById[(string)$set['id']] = $set; }
    $unknownSets = array_values(array_diff(array_map('strval', array_merge(array_keys($sub['setSignatures'] ?? []), array_keys($sub['approverSignatures'] ?? []))), array_keys($setById)));
    if ($unknownSets !== []) {
        return $no(422, 'Configuration "' . $proc['name'] . '" has no set ' . implode(', ', array_map(static fn($x) => '"' . $x . '"', array_unique($unknownSets))) . ' to sign.');
    }
    $kb = (int)(PPCL_EXE_SIG_MAX_BYTES / 1024);

    /* the run as the page would hold it at the sign-off: the readings sent, the approvals named, every set closed */
    $draft = ['kind' => 'execute', 'v' => 1, 'processId' => (string)$proc['id'], 'lineId' => (string)$line['id'], 'configRevision' => (int)$proc['revision'],
              'startedAt' => '', 'currentSet' => count($proc['sets']), 'sets' => [], 'meta' => []];
    foreach ($proc['sets'] as $set) {
        $sd = ['readings' => ppcl_exe_clean_readings($set['parameters'], $dist['sets'][$set['id']] ?? []), 'approvals' => $sub['approvals']];
        /* a set that is not ticked uses no signature at all (mandate or nothing): one sent for it is not read */
        if ($set['requireSignature'] && array_key_exists((string)$set['id'], $sub['setSignatures'] ?? [])) {
            $sg = ppcl_exe_signature($sub['setSignatures'][(string)$set['id']]);
            if (!$sg['ok']) { return $no(422, 'The signature of set "' . $set['name'] . '" must be a drawing (a PNG data URL) of at most ' . $kb . ' KB.'); }
            /* signed by the caller (the person or the device's key), at the server time of this registration */
            if ($sg['value'] !== null) { $sd['signature'] = ppcl_exe_sig_entry($sg['value'], $actor); }
        }
        $draft['sets'][$set['id']] = $sd;
    }
    ppcl_ovq_withdraw_stale($pdo, $actor, $proc, (string)$line['id'], $draft);   /* X-10: a request for a value no longer read */
    $draft = ppcl_ovq_merge_draft($pdo, $actor, $proc, (string)$line['id'], $draft);   /* X-10: a person's approved requests */
    $all = ppcl_exe_evaluate_all($pdo, $actor, $proc, (string)$line['id'], $draft);
    if ($all['errors'] !== []) { return $no(422, $all['errors'][0], ['errors' => $all['errors']]); }
    if ($all['needApproval'] !== []) {
        $what = array_map(static fn(array $x): string => '"' . $x['label'] . '" ' . $x['value'] . ($x['unit'] !== '' ? ' ' . $x['unit'] : ''), $all['needApproval']);
        return $no(422, __n('ppcl.execute.err_need_approval', count($all['needApproval'])) . ' No valid approval for: ' . implode('; ', $what) . '.',
                   ['needApproval' => $all['needApproval']]);
    }
    /* the engineers' drawings, matched to the approvals the server verified in each set */
    foreach ($all['sets'] as $s) {
        $sid = (string)$s['set']['id'];
        if (!$s['set']['requireSignature'] || !array_key_exists($sid, $sub['approverSignatures'] ?? [])) { continue; }
        $approvers = ppcl_exe_set_approvers($s['eval']['results']);
        $given = $sub['approverSignatures'][$sid];
        if ($approvers === []) { return $no(422, 'Set "' . $s['set']['name'] . '" has no engineer approval to sign.'); }
        $map = [];
        if (is_string($given)) {
            if (count($approvers) !== 1) {
                return $no(422, 'Set "' . $s['set']['name'] . '" was approved by ' . count($approvers) . ' engineers: send approverSignatures {"' . $sid . '": {"<engineer username>": "<drawing>"}}.');
            }
            $map[(string)array_key_first($approvers)] = $given;
        } else {
            foreach ($given as $who => $png) {
                $hit = null;
                foreach ($approvers as $aid => $ap) { if ((string)$who === $ap['username'] || (string)$who === (string)$aid) { $hit = (string)$aid; } }
                if ($hit === null) { return $no(422, 'Set "' . $s['set']['name'] . '" has no approval by "' . $who . '" to sign.'); }
                $map[$hit] = $png;
            }
        }
        foreach ($map as $aid => $png) {
            $ap = $approvers[$aid];
            $sg = ppcl_exe_signature($png);
            if (!$sg['ok'] || $sg['value'] === null) {
                return $no(422, 'The signature of engineer ' . $ap['username'] . ' on set "' . $s['set']['name'] . '" must be a drawing (a PNG data URL) of at most ' . $kb . ' KB.');
            }
            /* the approver named by the verified approval, at the server time of this registration */
            $draft['sets'][$sid]['approverSignatures'][$aid] = ppcl_exe_sig_entry($sg['value'], ['id' => $aid, 'username' => $ap['username'], 'displayName' => $ap['displayName']]);
        }
    }
    $m = ppcl_exe_clean_meta($sub['meta']);
    $so = ppcl_exe_signoff_check($proc, $all, $m, $sub['signature'], $draft);
    if ($so['errors'] !== []) { return $no(422, $so['errors'][0], ['errors' => $so['errors']]); }

    $record = ppcl_exe_build_record($pdo, $actor, $proc, $line, $draft, $all, $m, (int)$so['startTs'], (int)$so['doneTs'], $so['signature']);
    if ($sub['id'] !== '') { $record['id'] = (string)$sub['id']; }
    $record['source'] = 'api';
    $stored = ppcl_exe_store_record($pdo, $actor, $proc, $line, $record, null, 'api');
    if (!$stored['ok']) { return $stored; }
    return ['ok' => true, 'status' => 201, 'record' => $stored['record'], 'recordNumber' => (string)$stored['record']['recordNumber']];
}

/* ============================================================== what the page shows beside an input */

/**
 * The last few readings of each parameter of a configuration (newest first), from records that are not voided.
 * @return array<string,list<array{value:string, status:string, approved:bool, number:string}>>
 */
function ppcl_exe_trend(PDO $pdo, string $processId, int $perParam = 5): array
{
    $st = $pdo->prepare("SELECT payload_json FROM ppcl_s_records
                          WHERE voided = 0 AND process_id = ?   /* the 0062 column and its (process_id, completed_at) index */
                          ORDER BY completed_at DESC, record_number DESC LIMIT 40");
    $st->execute([$processId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $rec = ppcl_jdec((string)$json, []);
        foreach ((array)($rec['parameterResults'] ?? []) as $r) {
            if (!is_array($r) || !isset($r['paramId']) || ($r['type'] ?? '') !== 'number') { continue; }
            $v = $r['value'] ?? '';
            if (!is_scalar($v) || $v === '') { continue; }
            $pid = (string)$r['paramId'];
            if (count($out[$pid] ?? []) >= $perParam) { continue; }
            $out[$pid][] = ['value' => ppcl_approval_value($v), 'status' => (string)($r['status'] ?? 'N/A'),
                            'approved' => !empty($r['limitOverride']['approved']), 'number' => (string)($rec['recordNumber'] ?? '')];
        }
    }
    return $out;
}
