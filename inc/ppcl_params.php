<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * Process Parameters (PPCL) - one configuration's checklist (parameter sets, parameters, line assignment, per-line
 * limits, must-check schedule) and the template library, for _ppcl/configuration.php and _ppcl/templates.php
 * (rebuild of 2026-10-13). Pure functions: no output, no exit, no headers.
 *
 * Every write is ONE transaction that locks the row, refuses a form built from an older revision, applies the
 * change, bumps the revision by exactly 1, and writes its audit rows (ppcl_audit_log, module 'ppcl', DB clock) in
 * the same transaction - the change and its trail commit together or not at all. A request that changes nothing
 * writes nothing and keeps the revision. The studio did all of this in the browser and saved the whole store.
 *
 * =====================================================================================================================
 * THE DATA CONTRACT - read by Execute, the records, analytics, coverage, REST v1 and webhooks. Keep it.
 * =====================================================================================================================
 * ppcl_s_processes (a "configuration") and ppcl_s_config_templates share two columns:
 *
 * parameter_sets_json  JSON array of sets, in run order (operators complete each set, then the next):
 *   { "id":               "id_3f9c0a1b2c4d"   string, unique within its configuration / template
 *     "name":             "Setup"             string 1..80
 *     "order":            0                   int, 0-based; always equal to the array index
 *     "requireSignature": false               bool - mandate or nothing (OP-12, David 2026-10-14): true = the person
 *                                             filling in draws a signature when the set is finished, on that set's
 *                                             screen, and every engineer who approves an out-of-limit value in it
 *                                             draws one too; false = no signature pad for this set at all.
 *                                             Every tick stored before migration 0064 was cleared by it.
 *     "parameters":       [ <parameter>, ... ]  in fill order }
 *
 * <parameter>  - every key always present, in this order; null where the type does not use the field:
 *   "id"                       string   unique within the configuration ACROSS ALL ITS SETS; never changes once
 *                                       created (a record keeps it as paramId). Generated "id_" + 12 hex, or a code
 *                                       the engineer gives: ^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$. A configuration made
 *                                       from a template, or copied from another one, keeps the ids - so analytics
 *                                       can follow one characteristic across configurations.
 *   "label"                    string   1..120
 *   "type"                     string   number | text | textarea | select | checkbox | yesno | date | time | datetime-local
 *   "required"                 bool
 *   "helpText"                 string   0..200
 *   "unit"                     string|null   number only, 1..20 characters
 *   "min"                      number|null   number only; min <= max when both are set
 *   "max"                      number|null   number only
 *   "step"                     number|null   number only, > 0; null = any precision
 *   "sampleCount"              int      1..20 readings per check, their mean is judged; always 1 unless number
 *   "varLength"                int|null max characters the operator may type (1..1000), null = no limit
 *   "options"                  string[]|null  select only: 1..50 distinct, non-empty choices of <= 120 characters
 *   "isSpecialCharacteristic"  bool     IATF special characteristic (SC)
 *   "controlMethod"            string   0..120 free text
 *   "measurementMethod"        string   0..120 free text
 *   "order"                    int      0-based position within its set; always equal to the array index
 *   A key this code does not know is kept, after these, exactly as it was found.
 *
 * parameters_json      the flat mirror: every <parameter> of every set - sets in order, then parameters in order
 *                      (the same objects, without a set id). Always written together with parameter_sets_json.
 *                      A row whose parameter_sets_json is NULL or [] is read as ONE set named "Main checks" holding
 *                      parameters_json (the studio's legacy rule); the first save writes that set out.
 *
 * ppcl_s_processes only:
 * assigned_line_ids_json     JSON array of ppcl_s_production_lines.id: the lines that may run this configuration.
 *                            Assignable here: ACTIVE lines of the configuration's own building. [] = not runnable.
 * line_param_overrides_json  JSON OBJECT, never an array ({} when empty):
 *                              { "<lineId>": { "<paramId>": { "min": 2, "max": 4 } } }
 *                            Per-line limits of number parameters on assigned lines. A key that is present
 *                            replaces the base value on that line; an absent key keeps the base value, so
 *                            effective min = override.min ?? param.min (same for max). The studio's
 *                            effectiveParameters() also honours "step", "unit" and "required" when present; this
 *                            editor writes min/max only and keeps any other key it finds. Unassigning the line,
 *                            deleting the parameter or changing it away from "number" removes its overrides.
 *                            The effective min is never above the effective max (checked on every save).
 * schedule_json (0059)       NULL = no must-check schedule. Otherwise:
 *                              { "mode": "daily" | "shift" | "hours",   ("none" is stored as NULL)
 *                                "days":   [1,2,3,4,5],   ISO-8601 weekdays, 1 = Monday .. 7 = Sunday, ascending,
 *                                                         unique, at least one - the days a check is due
 *                                "shifts": ["A","B"],     mode "shift": 1..6 names (<= 40 chars); otherwise []
 *                                "hours":  null }         mode "hours": a check every N hours, 1..168; otherwise null
 *                            HOW COVERAGE READS IT, per configuration and past calendar day D (server date):
 *                            - schedule_json NULL, D not in "days", or D today/in the future: never "missed";
 *                            - "daily": missed when no non-voided record of the configuration completed on D;
 *                            - "shift": every name in "shifts" needs a non-voided record completed on D whose
 *                              payload meta.shift equals it (trimmed, case-insensitive); none at all = missed,
 *                              some but not all = partly missed (the missing shift names can be listed);
 *                            - "hours": ceil(24 / hours) registrations are due on D; at day grain, missed when
 *                              there is none (fewer than due = partly missed, if the board shows it).
 *                            A studio-era value without "days" ({"mode": "daily", "hours": 8}) means every day.
 * require_record_signature (0064)  1 = "sign off the record": the final sign-off signature is mandatory; 0 = no
 *                            signature pad at sign-off at all. Also on ppcl_s_config_templates; a configuration made
 *                            from a template copies it, a copied configuration keeps it.
 * rate_allowance (0064)      1.00 .. 10.00 (default 2): registrations of this configuration on one calendar day
 *                            above (the schedule's expected count per day) x allowance are accepted but flagged
 *                            (inc/ppcl_overrate.php). No schedule = no limit.
 * revision                   +1 on every saved change (one form submission = one change). Every form carries the
 *                            revision it was built from; a stale one is refused, so two editors never overwrite
 *                            each other silently.
 * source_template_id / source_template_revision   set when the configuration was made from a template.
 *
 * ppcl_s_config_templates only: name (1..120), description (0..2000), category (0..80), revision (+1 per change).
 * =====================================================================================================================
 */
require_once __DIR__ . '/ppcl_core.php';

const PPCL_PARAM_TYPES = ['number', 'text', 'textarea', 'select', 'checkbox', 'yesno', 'date', 'time', 'datetime-local'];
const PPCL_PARAM_KEYS = ['id', 'label', 'type', 'required', 'helpText', 'unit', 'min', 'max', 'step', 'sampleCount',
                         'varLength', 'options', 'isSpecialCharacteristic', 'controlMethod', 'measurementMethod', 'order'];
const PPCL_SET_KEYS = ['id', 'name', 'order', 'requireSignature', 'parameters'];
const PPCL_SCHEDULE_MODES = ['none', 'daily', 'shift', 'hours'];
const PPCL_LABEL_MAX = 120;
const PPCL_SET_NAME_MAX = 80;
const PPCL_METHOD_MAX = 120;
const PPCL_HELP_MAX = 200;
const PPCL_UNIT_MAX = 20;
const PPCL_SAMPLES_MAX = 20;
const PPCL_OPTIONS_MAX = 50;
const PPCL_VARLEN_MAX = 1000;
const PPCL_SHIFTS_MAX = 6;
const PPCL_SHIFT_NAME_MAX = 40;
const PPCL_TMPL_NAME_MAX = 120;
const PPCL_TMPL_CATEGORY_MAX = 80;
const PPCL_TMPL_DESC_MAX = 2000;
const PPCL_PARAM_CODE_RE = '/^[A-Za-z0-9][A-Za-z0-9_.\-]{0,63}$/';
const PPCL_RATE_ALLOWANCE_DEFAULT = 2.0;   /* rate_allowance (0064): registrations per day = schedule x allowance */
const PPCL_RATE_ALLOWANCE_MIN = 1.0;
const PPCL_RATE_ALLOWANCE_MAX = 10.0;
const PPCL_PATH_SEP = ' › ';

/* ------------------------------------------------------------------------------------------------ small helpers */

function ppcl_params_new_id(): string
{
    return 'id_' . bin2hex(random_bytes(6));
}

/** An id that is the same on every read: for a legacy row's implicit set, before its first save writes it out. */
function ppcl_params_stable_id(string $owner, string $salt): string
{
    return 'id_' . substr(hash('sha256', $owner . '|' . $salt), 0, 12);
}

/** JSON as the module stores it: unescaped Unicode, never false. */
function ppcl_params_json(mixed $v, bool $forceObject = false): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | ($forceObject ? JSON_FORCE_OBJECT : 0);
    $s = json_encode($v, $flags);
    return is_string($s) ? $s : ($forceObject ? '{}' : 'null');
}

/** @return array<mixed> */
function ppcl_params_jdec(mixed $s): array
{
    if (!is_string($s) || $s === '') { return []; }
    $d = json_decode($s, true);
    return is_array($d) ? $d : [];
}

/**
 * A number from a form field or a stored value: int|float, null when empty, false when it is not a number.
 * A decimal comma is read as a point.
 */
function ppcl_params_num(mixed $v): int|float|null|false
{
    if ($v === null) { return null; }
    if (is_int($v)) { return $v; }
    if (is_float($v)) { return is_finite($v) ? $v : false; }
    if (is_bool($v) || is_array($v) || is_object($v)) { return false; }
    $s = trim(str_replace(',', '.', (string)$v));
    if ($s === '') { return null; }
    if (!is_numeric($s)) { return false; }
    $f = (float)$s;
    if (!is_finite($f)) { return false; }
    if (preg_match('/^-?\d{1,15}$/', $s)) { return (int)$s; }
    return $f;
}

/**
 * Free text from a form: trimmed, valid UTF-8, no control characters (a line break only where $multiline).
 * @return array{0:string, 1:?string} the text and an error
 */
function ppcl_params_text(mixed $v, int $max, string $field, bool $required = false, bool $multiline = false): array
{
    $s = is_scalar($v) ? trim((string)$v) : '';
    if (!mb_check_encoding($s, 'UTF-8')) {
        return ['', __('ppcl.params.err_encoding', ['field' => $field])];
    }
    $s = (string)preg_replace($multiline ? '/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $s);
    if ($required && $s === '') {
        return ['', __('ppcl.params.err_required', ['field' => $field])];
    }
    if (mb_strlen($s) > $max) {
        return [$s, __('ppcl.params.err_too_long', ['field' => $field, 'max' => $max])];
    }
    return [$s, null];
}

/** What a person reads for a parameter type. */
function ppcl_params_type_label(string $type): string
{
    return match ($type) {
        'number' => __('ppcl.params.type.number'),
        'text' => __('ppcl.params.type.text'),
        'textarea' => __('ppcl.params.type.textarea'),
        'select' => __('ppcl.params.type.select'),
        'checkbox' => __('ppcl.params.type.checkbox'),
        'yesno' => __('ppcl.params.type.yesno'),
        'date' => __('ppcl.params.type.date'),
        'time' => __('ppcl.params.type.time'),
        'datetime-local' => __('ppcl.params.type.datetime_local'),
        default => $type,
    };
}

/** Truncate for a varchar column without cutting a character. */
function ppcl_params_cut(string $s, int $max): string
{
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
}

/* -------------------------------------------------------------------------------------------- normalisation */

/**
 * One parameter in the canonical shape (see the contract above), from whatever was stored.
 * @param array<mixed> $p
 * @return array<string, mixed>
 */
function ppcl_params_normalize_param(array $p, int $order, string $fallbackId): array
{
    $rawId = $p['id'] ?? null;
    $id = (is_string($rawId) && $rawId !== '') || is_int($rawId) ? (string)$rawId : $fallbackId;
    $type = is_string($p['type'] ?? null) && $p['type'] !== '' ? (string)$p['type'] : 'text';
    $isNum = $type === 'number';
    $num = static function (string $k) use ($p): int|float|null {
        $n = ppcl_params_num($p[$k] ?? null);
        return $n === false ? null : $n;
    };
    $step = $num('step');
    if ($step !== null && $step <= 0) { $step = null; }
    $vl = $num('varLength');
    $vl = $vl !== null && $vl >= 1 ? (int)floor($vl) : null;
    $sc = $num('sampleCount');
    $sc = $sc === null ? 1 : max(1, min(PPCL_SAMPLES_MAX, (int)floor($sc)));
    $opts = null;
    if ($type === 'select') {
        $opts = [];
        foreach (is_array($p['options'] ?? null) ? $p['options'] : [] as $o) {
            if (is_scalar($o) && trim((string)$o) !== '') { $opts[] = (string)$o; }
        }
    }
    $unit = $p['unit'] ?? null;
    $out = [
        'id' => $id,
        'label' => is_scalar($p['label'] ?? null) ? (string)$p['label'] : '',
        'type' => $type,
        'required' => !empty($p['required']),
        'helpText' => is_scalar($p['helpText'] ?? null) ? (string)$p['helpText'] : '',
        'unit' => $isNum && is_scalar($unit) && trim((string)$unit) !== '' ? (string)$unit : null,
        'min' => $isNum ? $num('min') : null,
        'max' => $isNum ? $num('max') : null,
        'step' => $isNum ? $step : null,
        'sampleCount' => $isNum ? $sc : 1,
        'varLength' => $vl,
        'options' => $opts,
        'isSpecialCharacteristic' => !empty($p['isSpecialCharacteristic']),
        'controlMethod' => is_scalar($p['controlMethod'] ?? null) ? (string)$p['controlMethod'] : '',
        'measurementMethod' => is_scalar($p['measurementMethod'] ?? null) ? (string)$p['measurementMethod'] : '',
        'order' => $order,
    ];
    foreach ($p as $k => $v) {
        if (is_string($k) && !array_key_exists($k, $out) && !str_starts_with($k, '_')) { $out[$k] = $v; }
    }
    return $out;
}

/**
 * Sort by "order" (a missing or broken order keeps the stored position), stable.
 * @param list<array<mixed>> $items
 * @return list<array<mixed>>
 */
function ppcl_params_sorted(array $items): array
{
    $keyed = [];
    foreach ($items as $i => $it) {
        $o = ppcl_params_num($it['order'] ?? null);
        $keyed[] = [is_int($o) || is_float($o) ? (float)$o : (float)$i, $i, $it];
    }
    usort($keyed, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return array_map(static fn(array $k): array => $k[2], $keyed);
}

/**
 * The ordered sets of a configuration or template, canonical (the studio's ensureParameterSets()).
 * @return list<array<string, mixed>>
 */
function ppcl_params_normalize_sets(mixed $setsRaw, mixed $flatRaw, string $owner, string $defaultName): array
{
    $sets = [];
    foreach (is_array($setsRaw) ? $setsRaw : [] as $s) {
        if (is_array($s)) { $sets[] = $s; }
    }
    if ($sets === []) {
        $legacy = [];
        foreach (is_array($flatRaw) ? $flatRaw : [] as $p) {
            if (is_array($p)) { $legacy[] = $p; }
        }
        $sets = [['id' => ppcl_params_stable_id($owner, 'set0'), 'name' => $defaultName, 'order' => 0,
                  'requireSignature' => false, 'parameters' => $legacy]];
    }
    $out = [];
    foreach (ppcl_params_sorted($sets) as $si => $s) {
        $rawId = $s['id'] ?? null;
        $sid = (is_string($rawId) && $rawId !== '') || is_int($rawId) ? (string)$rawId : ppcl_params_stable_id($owner, 'set' . $si);
        $params = [];
        foreach (is_array($s['parameters'] ?? null) ? $s['parameters'] : [] as $p) {
            if (is_array($p)) { $params[] = $p; }
        }
        $np = [];
        foreach (ppcl_params_sorted($params) as $pi => $p) {
            $np[] = ppcl_params_normalize_param($p, $pi, ppcl_params_stable_id($owner, $sid . '/' . $pi));
        }
        $name = is_scalar($s['name'] ?? null) ? trim((string)$s['name']) : '';
        $set = [
            'id' => $sid,
            'name' => $name !== '' ? $name : 'Set ' . ($si + 1),
            'order' => $si,
            'requireSignature' => !empty($s['requireSignature']),
            'parameters' => $np,
        ];
        foreach ($s as $k => $v) {
            if (is_string($k) && !array_key_exists($k, $set) && !str_starts_with($k, '_')) { $set[$k] = $v; }
        }
        $out[] = $set;
    }
    return $out;
}

/** Re-number sets and parameters 0..n-1 in their array order. @param list<array<string,mixed>> $sets @return list<array<string,mixed>> */
function ppcl_params_reindex(array $sets): array
{
    $sets = array_values($sets);
    foreach ($sets as $si => $s) {
        $sets[$si]['order'] = $si;
        $params = array_values(is_array($s['parameters'] ?? null) ? $s['parameters'] : []);
        foreach ($params as $pi => $p) { $params[$pi]['order'] = $pi; }
        $sets[$si]['parameters'] = $params;
    }
    return $sets;
}

/** The flat mirror (parameters_json). @param list<array<string,mixed>> $sets @return list<array<string,mixed>> */
function ppcl_params_flat(array $sets): array
{
    $out = [];
    foreach ($sets as $s) {
        foreach (is_array($s['parameters'] ?? null) ? $s['parameters'] : [] as $p) { $out[] = $p; }
    }
    return $out;
}

/** @param list<array<string,mixed>> $sets @return list<string> */
function ppcl_params_ids(array $sets): array
{
    return array_map(static fn(array $p): string => (string)$p['id'], ppcl_params_flat($sets));
}

/** @param list<array<string,mixed>> $sets @return array{0:int,1:int}|null set index and parameter index */
function ppcl_params_locate(array $sets, string $pid): ?array
{
    foreach ($sets as $si => $s) {
        foreach (is_array($s['parameters'] ?? null) ? $s['parameters'] : [] as $pi => $p) {
            if ((string)($p['id'] ?? '') === $pid) { return [$si, (int)$pi]; }
        }
    }
    return null;
}

/** @param list<array<string,mixed>> $sets */
function ppcl_params_set_index(array $sets, string $sid): ?int
{
    foreach ($sets as $si => $s) {
        if ((string)$s['id'] === $sid) { return $si; }
    }
    return null;
}

/** Parameter ids that appear more than once (legacy data the contract forbids). @param list<array<string,mixed>> $sets @return list<string> */
function ppcl_params_duplicate_ids(array $sets): array
{
    $seen = [];
    $dup = [];
    foreach (ppcl_params_ids($sets) as $id) {
        if (isset($seen[$id])) { $dup[$id] = true; }
        $seen[$id] = true;
    }
    return array_keys($dup);
}

/* --------------------------------------------------------------------------------------------------- schedule */

/** The canonical schedule from a stored value; null = none. @return array{mode:string,days:list<int>,shifts:list<string>,hours:?int}|null */
function ppcl_schedule_from_json(mixed $raw): ?array
{
    $d = is_array($raw) ? $raw : ppcl_params_jdec($raw);
    $mode = is_string($d['mode'] ?? null) ? $d['mode'] : 'none';
    if (!in_array($mode, PPCL_SCHEDULE_MODES, true) || $mode === 'none') { return null; }
    $days = [];
    if (is_array($d['days'] ?? null)) {
        foreach ($d['days'] as $x) {
            $n = ppcl_params_num($x);
            if (is_int($n) && $n >= 1 && $n <= 7) { $days[$n] = $n; }
        }
    } else {
        $days = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7];   /* studio-era: every day */
    }
    ksort($days);
    $shifts = [];
    if ($mode === 'shift') {
        foreach (is_array($d['shifts'] ?? null) ? $d['shifts'] : [] as $s) {
            if (is_scalar($s) && trim((string)$s) !== '') { $shifts[] = trim((string)$s); }
        }
    }
    $h = ppcl_params_num($d['hours'] ?? null);
    return [
        'mode' => $mode,
        'days' => array_values($days),
        'shifts' => $shifts,
        'hours' => $mode === 'hours' ? (is_int($h) && $h >= 1 && $h <= 168 ? $h : 8) : null,
    ];
}

/**
 * The schedule a form asks for. Fields: mode, days[] (1..7), shifts (comma separated), hours.
 * @param array<mixed> $in
 * @return array{0:?array{mode:string,days:list<int>,shifts:list<string>,hours:?int}, 1:list<string>} schedule (null = none) and errors
 */
function ppcl_schedule_from_input(array $in): array
{
    $mode = (string)($in['mode'] ?? 'none');
    if (!in_array($mode, PPCL_SCHEDULE_MODES, true)) {
        return [null, [__('ppcl.params.err_schedule_mode')]];
    }
    if ($mode === 'none') { return [null, []]; }
    $errs = [];
    $days = [];
    foreach (is_array($in['days'] ?? null) ? $in['days'] : [] as $x) {
        $n = ppcl_params_num($x);
        if (!is_int($n) || $n < 1 || $n > 7) { $errs[] = __('ppcl.params.err_schedule_days'); break; }
        $days[$n] = $n;
    }
    ksort($days);
    if ($days === [] && $errs === []) { $errs[] = __('ppcl.params.err_schedule_days'); }
    $shifts = [];
    if ($mode === 'shift') {
        [$raw, $e] = ppcl_params_text($in['shifts'] ?? '', 400, __('ppcl.configuration.sched_shifts'));
        if ($e !== null) { $errs[] = $e; }
        $seen = [];
        foreach (preg_split('/[,;\r\n]+/', $raw) ?: [] as $s) {
            $s = trim($s);
            if ($s === '') { continue; }
            if (mb_strlen($s) > PPCL_SHIFT_NAME_MAX) { $errs[] = __('ppcl.params.err_too_long', ['field' => $s, 'max' => PPCL_SHIFT_NAME_MAX]); continue; }
            $k = mb_strtolower($s);
            if (isset($seen[$k])) { continue; }
            $seen[$k] = true;
            $shifts[] = $s;
        }
        if ($shifts === [] || count($shifts) > PPCL_SHIFTS_MAX) {
            $errs[] = __('ppcl.params.err_schedule_shifts', ['max' => PPCL_SHIFTS_MAX]);
        }
    }
    $hours = null;
    if ($mode === 'hours') {
        $h = ppcl_params_num($in['hours'] ?? null);
        if (!is_int($h) || $h < 1 || $h > 168) { $errs[] = __('ppcl.params.err_schedule_hours'); } else { $hours = $h; }
    }
    if ($errs !== []) { return [null, $errs]; }
    return [['mode' => $mode, 'days' => array_values($days), 'shifts' => $shifts, 'hours' => $hours], []];
}

/* ------------------------------------------------------------------------------------------------- the model */

/**
 * A configuration or template row as the editor works on it.
 * @param array<string,mixed> $row
 * @return array<string,mixed> sets, and for a configuration lines/overrides/schedule, for a template name/description/category
 */
function ppcl_params_model(array $row, string $kind): array
{
    $owner = (string)($row['id'] ?? '');
    $m = ['sets' => ppcl_params_normalize_sets(ppcl_params_jdec($row['parameter_sets_json'] ?? null),
        ppcl_params_jdec($row['parameters_json'] ?? null), $owner, __('ppcl.params.default_set'))];
    /* 0064: "sign off the record" - on configurations and templates (a template's is copied when it is applied) */
    $m['recordSignature'] = (int)($row['require_record_signature'] ?? 0) === 1;
    if ($kind === 'template') {
        $m['name'] = (string)($row['name'] ?? '');
        $m['description'] = (string)($row['description'] ?? '');
        $m['category'] = (string)($row['category'] ?? '');
        return $m;
    }
    $lines = [];
    foreach (ppcl_params_jdec($row['assigned_line_ids_json'] ?? null) as $l) {
        if (is_scalar($l) && (string)$l !== '' && !in_array((string)$l, $lines, true)) { $lines[] = (string)$l; }
    }
    $ovr = [];
    foreach (ppcl_params_jdec($row['line_param_overrides_json'] ?? null) as $lid => $map) {
        if (!is_array($map)) { continue; }
        foreach ($map as $pid => $o) {
            if (is_array($o) && $o !== []) { $ovr[(string)$lid][(string)$pid] = $o; }
        }
    }
    $m['lines'] = $lines;
    $m['overrides'] = $ovr;
    $m['schedule'] = ppcl_schedule_from_json($row['schedule_json'] ?? null);
    $m['rateAllowance'] = ppcl_rate_allowance_of($row['rate_allowance'] ?? null);
    return $m;
}

/** A stored allowance (0064) as the number the limit uses: 1..10, the default when missing or out of range. */
function ppcl_rate_allowance_of(mixed $v): float
{
    $n = is_numeric($v) ? round((float)$v, 2) : PPCL_RATE_ALLOWANCE_DEFAULT;
    return ($n >= PPCL_RATE_ALLOWANCE_MIN && $n <= PPCL_RATE_ALLOWANCE_MAX) ? $n : PPCL_RATE_ALLOWANCE_DEFAULT;
}

/**
 * The columns a model is stored in.
 * @param array<string,mixed> $m
 * @return array<string,?string>
 */
function ppcl_params_encode(array $m, string $kind, bool $withSchedule = true, bool $withSignoff = true): array
{
    $sets = ppcl_params_reindex($m['sets']);
    $cols = [
        'parameters_json' => ppcl_params_json(ppcl_params_flat($sets)),
        'parameter_sets_json' => ppcl_params_json($sets),
    ];
    if ($withSignoff) {   /* 0064 */
        $cols['require_record_signature'] = !empty($m['recordSignature']) ? '1' : '0';
    }
    if ($kind === 'template') {
        $cols['name'] = (string)$m['name'];
        $cols['description'] = (string)$m['description'];
        $cols['category'] = (string)$m['category'];
        return $cols;
    }
    $cols['assigned_line_ids_json'] = ppcl_params_json(array_values($m['lines']));
    $cols['line_param_overrides_json'] = ppcl_params_json($m['overrides'], true);
    if ($withSchedule) {
        $cols['schedule_json'] = $m['schedule'] === null ? null : ppcl_params_json($m['schedule']);
    }
    if ($withSignoff) {
        $cols['rate_allowance'] = sprintf('%.2F', ppcl_rate_allowance_of($m['rateAllowance'] ?? null));
    }
    return $cols;
}

/** Do the configurations and templates have the 0064 columns (require_record_signature, rate_allowance)? */
function ppcl_params_has_signoff(PDO $pdo): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $has = (bool)$pdo->query("SHOW COLUMNS FROM ppcl_s_processes LIKE 'rate_allowance'")->fetch()
                && (bool)$pdo->query("SHOW COLUMNS FROM ppcl_s_config_templates LIKE 'require_record_signature'")->fetch();
        } catch (Throwable $e) {
            $has = false;
        }
    }
    return $has;
}

/** Does ppcl_s_processes have schedule_json yet (migration 0059)? */
function ppcl_params_has_schedule(PDO $pdo): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $has = (bool)$pdo->query("SHOW COLUMNS FROM ppcl_s_processes LIKE 'schedule_json'")->fetch();
        } catch (Throwable $e) {
            $has = false;
        }
    }
    return $has;
}

/* ------------------------------------------------------------------------------------- one parameter from a form */

/**
 * The parameter a form describes, validated. Fields: label, code (create only), type, required, sc, unit, min, max,
 * step, samples, varlen, options (one per line), control, measure, help.
 * @param array<mixed> $in
 * @param array<string,mixed>|null $existing the parameter being edited (its id and unknown keys are kept)
 * @param list<array<string,mixed>> $sets the owner's sets (for unique ids)
 * @return array{0:?array<string,mixed>, 1:list<string>}
 */
function ppcl_params_from_input(array $in, ?array $existing, array $sets): array
{
    $errs = [];
    [$label, $e] = ppcl_params_text($in['label'] ?? '', PPCL_LABEL_MAX, __('ppcl.params.f_label'), true);
    if ($e !== null) { $errs[] = $e; }
    $type = (string)($in['type'] ?? '');
    if (!in_array($type, PPCL_PARAM_TYPES, true)) { $errs[] = __('ppcl.params.err_type'); $type = 'text'; }
    $isNum = $type === 'number';

    $ids = ppcl_params_ids($sets);
    if ($existing !== null) {
        $id = (string)$existing['id'];
    } else {
        $code = is_scalar($in['code'] ?? null) ? trim((string)$in['code']) : '';
        if ($code === '') {
            do { $id = ppcl_params_new_id(); } while (in_array($id, $ids, true));
        } elseif (!preg_match(PPCL_PARAM_CODE_RE, $code)) {
            $errs[] = __('ppcl.params.err_code');
            $id = $code;
        } elseif (in_array($code, $ids, true)) {
            $errs[] = __('ppcl.params.err_code_taken', ['code' => $code]);
            $id = $code;
        } else {
            $id = $code;
        }
    }

    [$help, $e] = ppcl_params_text($in['help'] ?? '', PPCL_HELP_MAX, __('ppcl.params.f_help'));
    if ($e !== null) { $errs[] = $e; }
    [$control, $e] = ppcl_params_text($in['control'] ?? '', PPCL_METHOD_MAX, __('ppcl.params.f_control'));
    if ($e !== null) { $errs[] = $e; }
    [$measure, $e] = ppcl_params_text($in['measure'] ?? '', PPCL_METHOD_MAX, __('ppcl.params.f_measure'));
    if ($e !== null) { $errs[] = $e; }

    $unit = null; $min = null; $max = null; $step = null; $samples = 1;
    if ($isNum) {
        [$u, $e] = ppcl_params_text($in['unit'] ?? '', PPCL_UNIT_MAX, __('ppcl.params.f_unit'));
        if ($e !== null) { $errs[] = $e; }
        $unit = $u !== '' ? $u : null;
        $min = ppcl_params_num($in['min'] ?? null);
        $max = ppcl_params_num($in['max'] ?? null);
        $step = ppcl_params_num($in['step'] ?? null);
        $sc = ppcl_params_num($in['samples'] ?? null);
        if ($min === false) { $errs[] = __('ppcl.params.err_number', ['field' => __('ppcl.params.f_min')]); $min = null; }
        if ($max === false) { $errs[] = __('ppcl.params.err_number', ['field' => __('ppcl.params.f_max')]); $max = null; }
        if ($min !== null && $max !== null && $min > $max) { $errs[] = __('ppcl.params.err_min_max'); }
        if ($step === false || ($step !== null && $step <= 0)) { $errs[] = __('ppcl.params.err_step'); $step = null; }
        if ($sc === null) {
            $samples = 1;
        } elseif (!is_int($sc) || $sc < 1 || $sc > PPCL_SAMPLES_MAX) {
            $errs[] = __('ppcl.params.err_samples', ['max' => PPCL_SAMPLES_MAX]);
        } else {
            $samples = $sc;
        }
    }
    $vl = ppcl_params_num($in['varlen'] ?? null);
    if ($vl !== null && (!is_int($vl) || $vl < 1 || $vl > PPCL_VARLEN_MAX)) {
        $errs[] = __('ppcl.params.err_varlen', ['max' => PPCL_VARLEN_MAX]);
        $vl = null;
    }
    $options = null;
    if ($type === 'select') {
        [$raw, $e] = ppcl_params_text($in['options'] ?? '', 20000, __('ppcl.params.f_options'), false, true);
        if ($e !== null) { $errs[] = $e; }
        $options = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $o) {
            $o = trim($o);
            if ($o === '' || in_array($o, $options, true)) { continue; }
            if (mb_strlen($o) > PPCL_LABEL_MAX) { $errs[] = __('ppcl.params.err_too_long', ['field' => $o, 'max' => PPCL_LABEL_MAX]); continue; }
            $options[] = $o;
        }
        if ($options === [] || count($options) > PPCL_OPTIONS_MAX) {
            $errs[] = __('ppcl.params.err_options', ['max' => PPCL_OPTIONS_MAX]);
        }
    }
    if ($errs !== []) { return [null, $errs]; }

    $p = $existing ?? [];
    $p['id'] = $id;
    $p['label'] = $label;
    $p['type'] = $type;
    $p['required'] = !empty($in['required']);
    $p['helpText'] = $help;
    $p['unit'] = $unit;
    $p['min'] = $min;
    $p['max'] = $max;
    $p['step'] = $step;
    $p['sampleCount'] = $samples;
    $p['varLength'] = $vl;
    $p['options'] = $options;
    $p['isSpecialCharacteristic'] = !empty($in['sc']);
    $p['controlMethod'] = $control;
    $p['measurementMethod'] = $measure;
    return [ppcl_params_normalize_param($p, (int)($existing['order'] ?? 0), $id), []];
}

/* ------------------------------------------------------------------------------------- the editor's operations */

/**
 * Apply one set/parameter operation of the shared editor to a model's sets.
 *   set.create   name, require_sig
 *   set.update   set_id, name, require_sig
 *   set.move     set_id, dir (up|down)
 *   set.delete   set_id                     (never the last set)
 *   param.save   set_id, param_id ('' = new) + ppcl_params_from_input() fields
 *   param.move   param_id, dir
 *   param.delete param_id
 * Audit entries come back for the caller to write: action, entityType (set|parameter), entityId, entityLabel,
 * sub (path below the owner), field, old, new, verb.
 *
 * @param array<string,mixed> $m
 * @param array<mixed> $in
 * @return array{model:array<string,mixed>, audit:list<array<string,mixed>>, error:?string, anchor:string}
 */
function ppcl_params_edit(array $m, string $action, array $in): array
{
    $sets = $m['sets'];
    $fail = static fn(string $err, string $anchor = ''): array => ['model' => $m, 'audit' => [], 'error' => $err, 'anchor' => $anchor];
    $sid = is_scalar($in['set_id'] ?? null) ? (string)$in['set_id'] : '';
    $pid = is_scalar($in['param_id'] ?? null) ? (string)$in['param_id'] : '';
    $dir = ($in['dir'] ?? '') === 'up' ? -1 : 1;
    $audit = [];
    $anchor = '';
    $setView = static fn(array $s): array => ['id' => $s['id'], 'name' => $s['name'], 'order' => $s['order'],
                                               'requireSignature' => $s['requireSignature'], 'parameters' => count($s['parameters'])];

    switch ($action) {
        case 'set.create':
        case 'set.update':
            [$name, $e] = ppcl_params_text($in['name'] ?? '', PPCL_SET_NAME_MAX, __('ppcl.params.f_set_name'), true);
            if ($e !== null) { return $fail($e); }
            $sig = !empty($in['require_sig']);
            if ($action === 'set.create') {
                $ids = array_map(static fn(array $s): string => (string)$s['id'], $sets);
                do { $nid = ppcl_params_new_id(); } while (in_array($nid, $ids, true));
                $set = ['id' => $nid, 'name' => $name, 'order' => count($sets), 'requireSignature' => $sig, 'parameters' => []];
                $sets[] = $set;
                $audit[] = ['action' => 'set.create', 'entityType' => 'set', 'entityId' => $nid, 'entityLabel' => $name,
                            'sub' => $name, 'new' => $setView($set), 'verb' => 'added set “' . $name . '”'];
                $anchor = 'set-' . $nid;
                break;
            }
            $si = ppcl_params_set_index($sets, $sid);
            if ($si === null) { return $fail(__('ppcl.params.err_set_missing')); }
            $old = $sets[$si];
            $sets[$si]['name'] = $name;
            $sets[$si]['requireSignature'] = $sig;
            $changed = [];
            if ($old['name'] !== $name) { $changed[] = 'name'; }
            if ($old['requireSignature'] !== $sig) { $changed[] = 'requireSignature'; }
            if ($changed !== []) {
                $audit[] = ['action' => 'set.update', 'entityType' => 'set', 'entityId' => $sid, 'entityLabel' => $name, 'sub' => $name,
                            'field' => implode(',', $changed), 'old' => $setView($old), 'new' => $setView($sets[$si]),
                            'verb' => 'changed set “' . $name . '” (' . implode(', ', $changed) . ')'];
            }
            $anchor = 'set-' . $sid;
            break;

        case 'set.move':
            $si = ppcl_params_set_index($sets, $sid);
            if ($si === null) { return $fail(__('ppcl.params.err_set_missing')); }
            $to = $si + $dir;
            $anchor = 'set-' . $sid;
            if ($to < 0 || $to >= count($sets)) { break; }   /* already first / last: nothing to save */
            [$sets[$si], $sets[$to]] = [$sets[$to], $sets[$si]];
            $audit[] = ['action' => 'set.update', 'entityType' => 'set', 'entityId' => $sid, 'entityLabel' => (string)$sets[$to]['name'],
                        'sub' => (string)$sets[$to]['name'], 'field' => 'order', 'old' => $si, 'new' => $to,
                        'verb' => 'moved set “' . $sets[$to]['name'] . '” from position ' . ($si + 1) . ' to ' . ($to + 1)];
            break;

        case 'set.delete':
            $si = ppcl_params_set_index($sets, $sid);
            if ($si === null) { return $fail(__('ppcl.params.err_set_missing')); }
            if (count($sets) <= 1) { return $fail(__('ppcl.params.err_last_set'), 'set-' . $sid); }
            $old = $sets[$si];
            array_splice($sets, $si, 1);
            $audit[] = ['action' => 'set.delete', 'entityType' => 'set', 'entityId' => $sid, 'entityLabel' => (string)$old['name'],
                        'sub' => (string)$old['name'], 'old' => $old,
                        'verb' => 'deleted set “' . $old['name'] . '” with ' . count($old['parameters']) . ' parameter(s)'];
            $anchor = 'ppclSets';
            break;

        case 'param.save':
            if ($pid !== '') {
                $loc = ppcl_params_locate($sets, $pid);
                if ($loc === null) { return $fail(__('ppcl.params.err_param_missing')); }
                [$si, $pi] = $loc;
                $old = $sets[$si]['parameters'][$pi];
                [$p, $errs] = ppcl_params_from_input($in, $old, $sets);
                if ($p === null) { return $fail(implode(' ', $errs)); }
                $sets[$si]['parameters'][$pi] = $p;
                $changed = [];
                foreach ($p as $k => $v) {
                    if (!array_key_exists($k, $old) || $old[$k] !== $v) { $changed[] = (string)$k; }
                }
                if ($changed !== []) {
                    $audit[] = ['action' => 'param.update', 'entityType' => 'parameter', 'entityId' => $pid, 'entityLabel' => (string)$p['label'],
                                'sub' => $sets[$si]['name'] . PPCL_PATH_SEP . $p['label'], 'field' => implode(',', $changed),
                                'old' => $old, 'new' => $p,
                                'verb' => 'changed parameter “' . $p['label'] . '” (' . implode(', ', $changed) . ')'];
                }
                $anchor = 'param-' . $pid;
                break;
            }
            $si = ppcl_params_set_index($sets, $sid);
            if ($si === null) { return $fail(__('ppcl.params.err_set_missing')); }
            [$p, $errs] = ppcl_params_from_input($in, null, $sets);
            if ($p === null) { return $fail(implode(' ', $errs)); }
            $p['order'] = count($sets[$si]['parameters']);
            $sets[$si]['parameters'][] = $p;
            $audit[] = ['action' => 'param.create', 'entityType' => 'parameter', 'entityId' => (string)$p['id'], 'entityLabel' => (string)$p['label'],
                        'sub' => $sets[$si]['name'] . PPCL_PATH_SEP . $p['label'], 'new' => $p,
                        'verb' => 'added parameter “' . $p['label'] . '” (' . $p['type'] . ')'];
            $anchor = 'param-' . $p['id'];
            break;

        case 'param.move':
            $loc = ppcl_params_locate($sets, $pid);
            if ($loc === null) { return $fail(__('ppcl.params.err_param_missing')); }
            [$si, $pi] = $loc;
            $to = $pi + $dir;
            $anchor = 'param-' . $pid;
            if ($to < 0 || $to >= count($sets[$si]['parameters'])) { break; }
            $list = $sets[$si]['parameters'];
            [$list[$pi], $list[$to]] = [$list[$to], $list[$pi]];
            $sets[$si]['parameters'] = $list;
            $label = (string)$list[$to]['label'];
            $audit[] = ['action' => 'param.update', 'entityType' => 'parameter', 'entityId' => $pid, 'entityLabel' => $label,
                        'sub' => $sets[$si]['name'] . PPCL_PATH_SEP . $label, 'field' => 'order', 'old' => $pi, 'new' => $to,
                        'verb' => 'moved parameter “' . $label . '” from position ' . ($pi + 1) . ' to ' . ($to + 1)];
            break;

        case 'param.delete':
            $loc = ppcl_params_locate($sets, $pid);
            if ($loc === null) { return $fail(__('ppcl.params.err_param_missing')); }
            [$si, $pi] = $loc;
            $old = $sets[$si]['parameters'][$pi];
            $list = $sets[$si]['parameters'];
            array_splice($list, $pi, 1);
            $sets[$si]['parameters'] = $list;
            $audit[] = ['action' => 'param.delete', 'entityType' => 'parameter', 'entityId' => $pid, 'entityLabel' => (string)$old['label'],
                        'sub' => $sets[$si]['name'] . PPCL_PATH_SEP . $old['label'], 'old' => $old,
                        'verb' => 'deleted parameter “' . $old['label'] . '”'];
            $anchor = 'set-' . $sets[$si]['id'];
            break;

        default:
            return $fail(__('ppcl.params.err_action'));
    }
    $m['sets'] = ppcl_params_reindex($sets);
    return ['model' => $m, 'audit' => $audit, 'error' => null, 'anchor' => $anchor];
}

/* ------------------------------------------------------------------------- configuration: lines, limits, schedule */

/**
 * Overrides of lines that are no longer assigned, of parameters that no longer exist or are no longer numbers.
 * @param array<string,array<string,array<mixed>>> $ovr
 * @param list<array<string,mixed>> $sets
 * @param list<string> $lines
 * @return array{0:array<string,array<string,array<mixed>>>, 1:list<string>} kept overrides, removed "lineId/paramId"
 */
function ppcl_cfg_prune_overrides(array $ovr, array $sets, array $lines): array
{
    $num = [];
    foreach (ppcl_params_flat($sets) as $p) {
        if ($p['type'] === 'number') { $num[(string)$p['id']] = true; }
    }
    $out = [];
    $removed = [];
    foreach ($ovr as $lid => $map) {
        foreach ($map as $pid => $o) {
            if (in_array((string)$lid, $lines, true) && isset($num[(string)$pid])) {
                $out[(string)$lid][(string)$pid] = $o;
            } else {
                $removed[] = $lid . '/' . $pid;
            }
        }
    }
    return [$out, $removed];
}

/**
 * Line/parameter pairs whose effective min is above the effective max.
 * @param list<array<string,mixed>> $sets
 * @param array<string,array<string,array<mixed>>> $ovr
 * @return list<string> "lineId/paramId"
 */
function ppcl_cfg_override_conflicts(array $sets, array $ovr): array
{
    $byId = [];
    foreach (ppcl_params_flat($sets) as $p) { $byId[(string)$p['id']] = $p; }
    $bad = [];
    foreach ($ovr as $lid => $map) {
        foreach ($map as $pid => $o) {
            $p = $byId[(string)$pid] ?? null;
            if ($p === null) { continue; }
            $omin = array_key_exists('min', $o) ? ppcl_params_num($o['min']) : null;
            $omax = array_key_exists('max', $o) ? ppcl_params_num($o['max']) : null;
            $min = is_int($omin) || is_float($omin) ? $omin : $p['min'];
            $max = is_int($omax) || is_float($omax) ? $omax : $p['max'];
            if ($min !== null && $max !== null && $min > $max) { $bad[] = $lid . '/' . $pid; }
        }
    }
    return $bad;
}

/**
 * The lines this configuration may be assigned to (active lines of its building) plus every line it already has.
 * @param list<string> $assigned
 * @return list<array{id:string,name:string,code:string,active:bool,building_id:?string,building_name:string,allowed:bool,assigned:bool}>
 */
function ppcl_cfg_line_choices(PDO $pdo, ?string $buildingId, array $assigned): array
{
    $args = [(string)$buildingId];
    $in = '';
    if ($assigned !== []) {
        $in = ' OR l.id IN (' . implode(',', array_fill(0, count($assigned), '?')) . ')';
        $args = array_merge($args, $assigned);
    }
    $st = $pdo->prepare('SELECT l.id, l.name, l.code, l.active, l.building_id, b.name AS building_name
                           FROM ppcl_s_production_lines l LEFT JOIN ppcl_s_buildings b ON b.id = l.building_id
                          WHERE ((l.building_id = ? OR l.building_id IS NULL OR CHAR_LENGTH(l.building_id) = 0) AND l.active = 1)' . $in . ' ORDER BY l.name, l.id');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        /* the configuration's own building, or a line for all buildings (building_id empty - the Lines page offers it) */
        $allowed = (int)$r['active'] === 1 && $buildingId !== null
                 && ($r['building_id'] === null || (string)$r['building_id'] === '' || (string)$r['building_id'] === $buildingId);
        $out[] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'code' => (string)($r['code'] ?? ''),
                  'active' => (int)$r['active'] === 1, 'building_id' => $r['building_id'] !== null ? (string)$r['building_id'] : null,
                  'building_name' => (string)($r['building_name'] ?? ''), 'allowed' => $allowed,
                  'assigned' => in_array((string)$r['id'], $assigned, true)];
    }
    return $out;
}

/**
 * Assign lines: the posted ids must be lines this configuration may have - an allowed line, or one it already had.
 * @param array<string,mixed> $m
 * @param array<mixed> $posted
 * @param list<array<string,mixed>> $choices from ppcl_cfg_line_choices()
 * @return array{model:array<string,mixed>, audit:list<array<string,mixed>>, error:?string, anchor:string}
 */
function ppcl_cfg_assign_lines(array $m, array $posted, array $choices): array
{
    $ok = [];
    $names = [];
    foreach ($choices as $c) {
        $names[$c['id']] = $c['name'];
        if ($c['allowed'] || $c['assigned']) { $ok[$c['id']] = true; }
    }
    $want = [];
    foreach ($posted as $lid) {
        if (!is_scalar($lid)) { continue; }
        $lid = (string)$lid;
        if (!isset($ok[$lid])) {
            return ['model' => $m, 'audit' => [], 'error' => __('ppcl.params.err_line'), 'anchor' => 'ppclLines'];
        }
        $want[$lid] = true;
    }
    /* keep the order of the choices (by line name) */
    $new = [];
    foreach ($choices as $c) {
        if (isset($want[$c['id']])) { $new[] = $c['id']; }
    }
    $old = $m['lines'];
    $audit = [];
    $a = $old; sort($a);
    $b = $new; sort($b);
    if ($a !== $b) {
        $label = static fn(array $ids): string => implode(', ', array_map(static fn(string $id): string => $names[$id] ?? $id, $ids)) ?: '—';
        $audit[] = ['action' => 'line.assign', 'entityType' => 'configuration', 'entityId' => '', 'entityLabel' => '',
                    'field' => 'assignedLineIds', 'old' => $old, 'new' => $new,
                    'verb' => 'assigned lines ' . $label($new) . ' (were ' . $label($old) . ')'];
    }
    $m['lines'] = $new;
    return ['model' => $m, 'audit' => $audit, 'error' => null, 'anchor' => 'ppclLines'];
}

/**
 * Per-line limits for one line: ovr[<paramId>][min|max], '' = use the base limit.
 * @param array<string,mixed> $m
 * @param array<mixed> $posted
 * @return array{model:array<string,mixed>, audit:list<array<string,mixed>>, error:?string, anchor:string}
 */
function ppcl_cfg_set_overrides(array $m, string $lineId, string $lineName, array $posted): array
{
    $fail = static fn(string $e): array => ['model' => $m, 'audit' => [], 'error' => $e, 'anchor' => 'ppclLimits'];
    if (!in_array($lineId, $m['lines'], true)) { return $fail(__('ppcl.params.err_line_not_assigned')); }
    $byId = [];
    foreach (ppcl_params_flat($m['sets']) as $p) { $byId[(string)$p['id']] = $p; }
    $cur = $m['overrides'][$lineId] ?? [];
    $next = $cur;
    $audit = [];
    foreach ($posted as $pid => $vals) {
        $pid = (string)$pid;
        $p = $byId[$pid] ?? null;
        if ($p === null || $p['type'] !== 'number' || !is_array($vals)) { return $fail(__('ppcl.params.err_override_param')); }
        $o = $cur[$pid] ?? [];
        foreach (['min', 'max'] as $k) {
            $n = ppcl_params_num($vals[$k] ?? null);
            if ($n === false) { return $fail(__('ppcl.params.err_number', ['field' => $p['label'] . ' ' . ($k === 'min' ? __('ppcl.params.f_min') : __('ppcl.params.f_max'))])); }
            if ($n === null) { unset($o[$k]); } else { $o[$k] = $n; }
        }
        $omin = $o['min'] ?? $p['min'];
        $omax = $o['max'] ?? $p['max'];
        if ($omin !== null && $omax !== null && $omin > $omax) {
            return $fail(__('ppcl.params.err_override_min_max', ['label' => (string)$p['label']]));
        }
        $before = $cur[$pid] ?? [];
        if ($o === []) { unset($next[$pid]); } else { $next[$pid] = $o; }
        if ($before != $o) {
            $audit[] = ['action' => 'override.update', 'entityType' => 'parameter', 'entityId' => $pid, 'entityLabel' => (string)$p['label'],
                        'sub' => $lineName . PPCL_PATH_SEP . $p['label'], 'field' => $lineId,
                        'old' => $before === [] ? null : $before, 'new' => $o === [] ? null : $o,
                        'verb' => ($o === [] ? 'cleared the limits of “' . $p['label'] . '”' : 'set the limits of “' . $p['label'] . '”')
                                  . ' on line ' . $lineName, 'meta' => ['lineId' => $lineId]];
        }
    }
    if ($next === []) { unset($m['overrides'][$lineId]); } else { $m['overrides'][$lineId] = $next; }
    return ['model' => $m, 'audit' => $audit, 'error' => null, 'anchor' => 'limits-' . $lineId];
}

/**
 * @param array<string,mixed> $m
 * @param array<mixed> $in
 * @return array{model:array<string,mixed>, audit:list<array<string,mixed>>, error:?string, anchor:string}
 */
function ppcl_cfg_set_schedule(array $m, array $in): array
{
    [$sched, $errs] = ppcl_schedule_from_input($in);
    if ($errs !== []) { return ['model' => $m, 'audit' => [], 'error' => implode(' ', $errs), 'anchor' => 'ppclSchedule']; }
    $audit = [];
    if ($sched !== $m['schedule']) {
        $audit[] = ['action' => 'schedule.update', 'entityType' => 'configuration', 'entityId' => '', 'entityLabel' => '',
                    'field' => 'schedule', 'old' => $m['schedule'], 'new' => $sched,
                    'verb' => 'set the must-check schedule to ' . ($sched === null ? 'none' : ppcl_params_json($sched))];
    }
    $m['schedule'] = $sched;
    return ['model' => $m, 'audit' => $audit, 'error' => null, 'anchor' => 'ppclSchedule'];
}

/**
 * "Sign off the record" and the registration allowance (OP-12, 0064). Fields: record_sig (checkbox), allowance
 * (1..10, at most two decimals; a decimal comma is read as a point). Templates take record_sig only.
 * @param array<string,mixed> $m
 * @param array<mixed> $in
 * @return array{model:array<string,mixed>, audit:list<array<string,mixed>>, error:?string, anchor:string}
 */
function ppcl_cfg_set_signoff(array $m, array $in, string $kind = 'process'): array
{
    $anchor = $kind === 'template' ? 'ppclTmplSignoff' : 'ppclSignoff';
    $sig = !empty($in['record_sig']);
    $audit = [];
    if ($sig !== !empty($m['recordSignature'])) {
        $audit[] = ['action' => 'signoff.update', 'entityType' => $kind === 'template' ? 'template' : 'configuration', 'entityId' => '', 'entityLabel' => '',
                    'field' => 'requireRecordSignature', 'old' => !empty($m['recordSignature']), 'new' => $sig,
                    'verb' => $sig ? 'made the record sign-off signature mandatory' : 'removed the record sign-off signature'];
    }
    $m['recordSignature'] = $sig;
    if ($kind !== 'template') {
        $raw = is_scalar($in['allowance'] ?? null) ? str_replace(',', '.', trim((string)$in['allowance'])) : '';
        if ($raw === '' || preg_match('/^\d{1,2}(\.\d{1,2})?$/', $raw) !== 1
            || (float)$raw < PPCL_RATE_ALLOWANCE_MIN || (float)$raw > PPCL_RATE_ALLOWANCE_MAX) {
            return ['model' => $m, 'audit' => [], 'error' => __('ppcl.params.err_allowance', ['min' => '1', 'max' => '10']), 'anchor' => $anchor];
        }
        $new = round((float)$raw, 2);
        $old = ppcl_rate_allowance_of($m['rateAllowance'] ?? null);
        if (abs($new - $old) > 0.001) {
            $audit[] = ['action' => 'rate.update', 'entityType' => 'configuration', 'entityId' => '', 'entityLabel' => '',
                        'field' => 'rateAllowance', 'old' => $old, 'new' => $new,
                        'verb' => 'set the registration allowance to ' . rtrim(rtrim(sprintf('%.2F', $new), '0'), '.') . ' x the schedule'];
        }
        $m['rateAllowance'] = $new;
    }
    return ['model' => $m, 'audit' => $audit, 'error' => null, 'anchor' => $anchor];
}

/* ------------------------------------------------------------------------------------- reading what is stored */

/**
 * A configuration with its place in the hierarchy; null when there is none.
 * @return array{row:array<string,mixed>, model:array<string,mixed>, path:array<string,?string>, pathLabel:string}|null
 */
function ppcl_cfg_get(PDO $pdo, string $id): ?array
{
    if ($id === '' || strlen($id) > 64) { return null; }
    $st = $pdo->prepare('SELECT p.*, pr.name AS product_name, f.id AS family_id, f.name AS family_name,
                                pj.id AS project_id, pj.name AS project_name, b.id AS building_id, b.name AS building_name,
                                t.name AS template_name, t.revision AS template_revision
                           FROM ppcl_s_processes p
                      LEFT JOIN ppcl_s_products pr ON pr.id = p.product_id
                      LEFT JOIN ppcl_s_product_families f ON f.id = pr.product_family_id
                      LEFT JOIN ppcl_s_projects pj ON pj.id = f.project_id
                      LEFT JOIN ppcl_s_buildings b ON b.id = pj.building_id
                      LEFT JOIN ppcl_s_config_templates t ON t.id = p.source_template_id
                          WHERE p.id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) { return null; }
    $path = [
        'building' => $row['building_name'] !== null ? (string)$row['building_name'] : null,
        'project' => $row['project_name'] !== null ? (string)$row['project_name'] : null,
        'family' => $row['family_name'] !== null ? (string)$row['family_name'] : null,
        'product' => $row['product_name'] !== null ? (string)$row['product_name'] : null,
        'configuration' => (string)$row['name'],
    ];
    return ['row' => $row, 'model' => ppcl_params_model($row, 'process'), 'path' => $path,
            'pathLabel' => implode(PPCL_PATH_SEP, array_filter($path, static fn(?string $s): bool => $s !== null && $s !== ''))];
}

/**
 * A template and how many configurations were made from it; null when there is none.
 * @return array{row:array<string,mixed>, model:array<string,mixed>, usedBy:int}|null
 */
function ppcl_tmpl_get(PDO $pdo, string $id): ?array
{
    if ($id === '' || strlen($id) > 64) { return null; }
    $st = $pdo->prepare('SELECT t.*, (SELECT COUNT(*) FROM ppcl_s_processes p WHERE p.source_template_id = t.id) AS used_by
                           FROM ppcl_s_config_templates t WHERE t.id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) { return null; }
    return ['row' => $row, 'model' => ppcl_params_model($row, 'template'), 'usedBy' => (int)$row['used_by']];
}

/**
 * Templates for the list: search over name, category and description.
 * @param array{page:int,per:int,offset:int,q:string,all:bool} $pg
 * @return array{rows:list<array<string,mixed>>, total:int}
 */
function ppcl_tmpl_list(PDO $pdo, array $pg): array
{
    $where = '';
    $args = [];
    if ($pg['q'] !== '') {
        $like = '%' . addcslashes($pg['q'], '%_\\') . '%';
        $where = ' WHERE (t.name LIKE ? OR t.category LIKE ? OR t.description LIKE ?)';
        $args = [$like, $like, $like];
    }
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_config_templates t' . $where);
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();
    $limit = $pg['all'] ? '' : ' LIMIT ' . max(1, (int)$pg['per']) . ' OFFSET ' . max(0, (int)$pg['offset']);
    $st = $pdo->prepare('SELECT t.*, (SELECT COUNT(*) FROM ppcl_s_processes p WHERE p.source_template_id = t.id) AS used_by
                           FROM ppcl_s_config_templates t' . $where . ' ORDER BY t.name, t.id' . $limit);
    $st->execute($args);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = ppcl_params_model($r, 'template');
        $r['sets_count'] = count($m['sets']);
        $r['params_count'] = count(ppcl_params_flat($m['sets']));
        $rows[] = $r;
    }
    return ['rows' => $rows, 'total' => $total];
}

/**
 * Every product with its place in the hierarchy (the pickers of "apply" and "copy"), optionally filtered by name.
 * @return list<array{id:string,name:string,family:string,project:string,building:string,building_id:string,configs:int}>
 */
function ppcl_products_catalog(PDO $pdo, string $q = ''): array
{
    $where = '';
    $args = [];
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where = ' WHERE (pr.name LIKE ? OR f.name LIKE ? OR pj.name LIKE ? OR b.name LIKE ?)';
        $args = [$like, $like, $like, $like];
    }
    $st = $pdo->prepare('SELECT pr.id, pr.name, f.name AS family, pj.name AS project, b.name AS building, b.id AS building_id,
                                (SELECT COUNT(*) FROM ppcl_s_processes p WHERE p.product_id = pr.id) AS configs
                           FROM ppcl_s_products pr
                           JOIN ppcl_s_product_families f ON f.id = pr.product_family_id
                           JOIN ppcl_s_projects pj ON pj.id = f.project_id
                           JOIN ppcl_s_buildings b ON b.id = pj.building_id' . $where . '
                          ORDER BY b.name, pj.name, f.name, pr.name, pr.id LIMIT 2000');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'family' => (string)$r['family'],
                  'project' => (string)$r['project'], 'building' => (string)$r['building'],
                  'building_id' => (string)$r['building_id'], 'configs' => (int)$r['configs']];
    }
    return $out;
}

/* --------------------------------------------------------------------------------------------------- writing */

/**
 * The account behind this page request, as the module's audit names it.
 * @return array{id:string, username:string, displayName:string}
 */
function ppcl_params_actor(PDO $pdo, int $userId): array
{
    $row = ppcl_cmms_find_by_id($pdo, $userId);
    if (is_array($row)) {
        $u = ppcl_user_from_cmms_row($row);
        return ['id' => (string)$u['id'], 'username' => (string)$u['username'], 'displayName' => (string)$u['displayName']];
    }
    return ['id' => (string)$userId, 'username' => 'user#' . $userId, 'displayName' => ''];
}

/** An old/new value for the audit row's TEXT column. */
function ppcl_params_audit_value(mixed $v): ?string
{
    if ($v === null) { return null; }
    $s = is_string($v) ? $v : ppcl_params_json($v);
    return strlen($s) > 60000 ? mb_strcut($s, 0, 60000) . '…' : $s;
}

/**
 * Write one audit row of this module's editor.
 * @param array{id:string, username:string, displayName:string} $actor
 * @param array<string,mixed> $e an entry from ppcl_params_edit() and friends
 * @param array<string,mixed> $meta
 */
function ppcl_params_audit_write(PDO $pdo, array $actor, array $e, string $pathLabel, string $ownerId, string $ownerLabel, array $meta): void
{
    $path = $pathLabel . (isset($e['sub']) && $e['sub'] !== '' ? PPCL_PATH_SEP . $e['sub'] : '');
    $entityId = (string)($e['entityId'] ?? '') !== '' ? (string)$e['entityId'] : $ownerId;
    $entityLabel = (string)($e['entityLabel'] ?? '') !== '' ? (string)$e['entityLabel'] : $ownerLabel;
    ppcl_audit_log($pdo, [
        'action' => (string)$e['action'],
        'entityType' => (string)$e['entityType'],
        'entityId' => ppcl_params_cut($entityId, 100),
        'entityLabel' => ppcl_params_cut($entityLabel, 255),
        'pathLabel' => ppcl_params_cut($path, 512),
        'fieldName' => isset($e['field']) ? ppcl_params_cut((string)$e['field'], 120) : null,
        'oldValue' => ppcl_params_audit_value($e['old'] ?? null),
        'newValue' => ppcl_params_audit_value($e['new'] ?? null),
        'summary' => ($actor['username'] !== '' ? $actor['username'] : 'user') . ' ' . (string)($e['verb'] ?? $e['action']) . ' on ' . $pathLabel,
        'userId' => $actor['id'],
        'username' => $actor['username'],
        'displayName' => $actor['displayName'],
        'meta' => $meta + (is_array($e['meta'] ?? null) ? $e['meta'] : []),
    ]);
}

/**
 * Change one configuration ('process') or template ('template') in a single transaction.
 *
 * $fn receives the stored model and returns ['model' => ..., 'audit' => [...], 'error' => ?string, 'anchor' => ..]
 * (the shape ppcl_params_edit() returns). Refused when the row is gone, when $expectRev is not the stored revision
 * (a stale form), or when $fn reports an error. When the model is unchanged nothing is written. Otherwise every
 * column is written, the revision goes up by exactly 1, overrides that lost their line or parameter go, and the audit
 * rows are written - all in the same transaction.
 *
 * @param array{id:string, username:string, displayName:string} $actor
 * @param callable(array<string,mixed>): array{model:array<string,mixed>, audit:list<array<string,mixed>>, error:?string, anchor:string} $fn
 * @return array{ok:bool, error:?string, changed:bool, revision:int, anchor:string}
 */
function ppcl_params_mutate(PDO $pdo, string $kind, string $id, int $expectRev, array $actor, callable $fn): array
{
    $table = $kind === 'template' ? 'ppcl_s_config_templates' : 'ppcl_s_processes';
    $withSchedule = $kind === 'process' && ppcl_params_has_schedule($pdo);
    $withSignoff = ppcl_params_has_signoff($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM ' . $table . ' WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => __('ppcl.params.err_gone'), 'changed' => false, 'revision' => 0, 'anchor' => ''];
        }
        $rev = (int)$row['revision'];
        if ($expectRev !== $rev) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => __('ppcl.params.err_stale', ['rev' => $rev]), 'changed' => false, 'revision' => $rev, 'anchor' => ''];
        }
        $before = ppcl_params_model($row, $kind);
        $res = $fn($before);
        if ($res['error'] !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => $res['error'], 'changed' => false, 'revision' => $rev, 'anchor' => $res['anchor']];
        }
        $after = $res['model'];
        $audit = $res['audit'];
        $pruned = [];
        if ($kind === 'process') {
            [$after['overrides'], $pruned] = ppcl_cfg_prune_overrides($after['overrides'], $after['sets'], $after['lines']);
            $newBad = array_diff(ppcl_cfg_override_conflicts($after['sets'], $after['overrides']),
                                 ppcl_cfg_override_conflicts($before['sets'], $before['overrides']));
            if ($newBad !== []) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => __('ppcl.params.err_override_conflict'), 'changed' => false, 'revision' => $rev, 'anchor' => $res['anchor']];
            }
        }
        $old = ppcl_params_encode($before, $kind, $withSchedule, $withSignoff);
        $new = ppcl_params_encode($after, $kind, $withSchedule, $withSignoff);
        if ($old === $new) {
            $pdo->rollBack();
            return ['ok' => true, 'error' => null, 'changed' => false, 'revision' => $rev, 'anchor' => $res['anchor']];
        }
        $sets = [];
        $vals = [];
        foreach ($new as $col => $val) { $sets[] = $col . ' = ?'; $vals[] = $val; }
        $vals[] = date('c');
        $vals[] = $id;
        $pdo->prepare('UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ', revision = revision + 1, updated_at = ? WHERE id = ?')->execute($vals);
        $newRev = $rev + 1;

        if ($kind === 'template') {
            $pathLabel = ppcl_tmpl_path_label((string)$after['name']);
            $ownerLabel = (string)$after['name'];
            $meta = ['templateId' => $id, 'revision' => $newRev];
        } else {
            $cfg = ppcl_cfg_get($pdo, $id);
            $pathLabel = $cfg !== null ? $cfg['pathLabel'] : (string)$row['name'];
            $ownerLabel = (string)$row['name'];
            $meta = ['processId' => $id, 'revision' => $newRev];
        }
        if ($audit === []) {   /* a change with no entry of its own (should not happen): still on the record */
            $audit[] = ['action' => $kind === 'template' ? 'template.update' : 'configuration.update',
                        'entityType' => $kind === 'template' ? 'template' : 'configuration', 'verb' => 'changed'];
        }
        if ($pruned !== []) { $audit[0]['meta'] = (is_array($audit[0]['meta'] ?? null) ? $audit[0]['meta'] : []) + ['overridesRemoved' => $pruned]; }
        foreach ($audit as $e) {
            ppcl_params_audit_write($pdo, $actor, $e, $pathLabel, $id, $ownerLabel, $meta);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    if ($kind === 'process') {
        ppcl_params_webhook($pdo, 'entity.updated', ['type' => 'processes', 'id' => $id, 'revision' => $newRev]);
        /* X-10 Q14: a changed configuration withdraws the approval requests still waiting on it, the operators told */
        require_once __DIR__ . '/ppcl_override_queue.php';
        ppcl_ovq_withdraw_scope($pdo, 'process', $id, (int)($actor['id'] ?? 0));
    }
    return ['ok' => true, 'error' => null, 'changed' => true, 'revision' => $newRev, 'anchor' => $res['anchor']];
}

/**
 * Announce a change to the module's webhooks (entity.created / entity.updated, as api/ppcl/entities.php does) - only when
 * one is registered: ppcl_dispatch_webhooks() runs the core's schema check (DDL) on every call, which a page save
 * should not pay for nothing. Best effort; never throws.
 * @param array<string,mixed> $data
 */
function ppcl_params_webhook(PDO $pdo, string $event, array $data): void
{
    try {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM module_webhooks WHERE module = 'ppcl' AND active = 1")->fetchColumn();
        if ($n > 0) { ppcl_dispatch_webhooks($pdo, $event, $data); }
    } catch (Throwable $e) {
        error_log('[PPCL] webhook ' . $event . ' not sent: ' . $e->getMessage());
    }
}

/* ------------------------------------------------------------------------------------------------- templates */

/** Where a template change sits in the audit trail (stored data, like every summary: not translated). */
function ppcl_tmpl_path_label(string $name): string
{
    return 'Template “' . $name . '”';
}

/**
 * Name, category and description of a template from a form.
 * @param array<mixed> $in
 * @return array{0:?array{name:string,category:string,description:string}, 1:list<string>}
 */
function ppcl_tmpl_meta_from_input(array $in): array
{
    $errs = [];
    [$name, $e] = ppcl_params_text($in['name'] ?? '', PPCL_TMPL_NAME_MAX, __('ppcl.templates.f_name'), true);
    if ($e !== null) { $errs[] = $e; }
    [$cat, $e] = ppcl_params_text($in['category'] ?? '', PPCL_TMPL_CATEGORY_MAX, __('ppcl.templates.f_category'));
    if ($e !== null) { $errs[] = $e; }
    [$desc, $e] = ppcl_params_text($in['description'] ?? '', PPCL_TMPL_DESC_MAX, __('ppcl.templates.f_description'), false, true);
    if ($e !== null) { $errs[] = $e; }
    return $errs !== [] ? [null, $errs] : [['name' => $name, 'category' => $cat, 'description' => $desc], []];
}

/**
 * A new template with one empty set.
 * @param array{id:string, username:string, displayName:string} $actor
 * @param array<mixed> $in
 * @return array{ok:bool, error:?string, id:string}
 */
function ppcl_tmpl_create(PDO $pdo, array $actor, array $in): array
{
    [$meta, $errs] = ppcl_tmpl_meta_from_input($in);
    if ($meta === null) { return ['ok' => false, 'error' => implode(' ', $errs), 'id' => '']; }
    $id = ppcl_uid('id');
    $sets = [['id' => ppcl_params_new_id(), 'name' => __('ppcl.params.default_set'), 'order' => 0, 'requireSignature' => false, 'parameters' => []]];
    $sig = !empty($in['record_sig']);
    $m = ['sets' => $sets, 'recordSignature' => $sig] + $meta;
    $cols = ppcl_params_encode($m, 'template');
    $now = date('c');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO ppcl_s_config_templates (id, name, description, category, parameters_json, parameter_sets_json, revision, created_at, updated_at)
                       VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)')
            ->execute([$id, $cols['name'], $cols['description'], $cols['category'], $cols['parameters_json'], $cols['parameter_sets_json'], $now, $now]);
        if (ppcl_params_has_signoff($pdo)) {   /* 0064 */
            $pdo->prepare('UPDATE ppcl_s_config_templates SET require_record_signature = ? WHERE id = ?')->execute([$sig ? 1 : 0, $id]);
        }
        ppcl_params_audit_write($pdo, $actor, ['action' => 'template.create', 'entityType' => 'template', 'entityId' => $id,
            'entityLabel' => $meta['name'], 'new' => $meta + ['requireRecordSignature' => $sig], 'verb' => 'created template “' . $meta['name'] . '”'],
            ppcl_tmpl_path_label($meta['name']), $id, $meta['name'], ['templateId' => $id, 'revision' => 1]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'error' => null, 'id' => $id];
}

/**
 * Name, category, description of a template (a revision like any other change).
 * @param array{id:string, username:string, displayName:string} $actor
 * @param array<mixed> $in
 * @return array{ok:bool, error:?string, changed:bool, revision:int, anchor:string}
 */
function ppcl_tmpl_update_meta(PDO $pdo, array $actor, string $id, int $expectRev, array $in): array
{
    return ppcl_params_mutate($pdo, 'template', $id, $expectRev, $actor, static function (array $m) use ($in): array {
        [$meta, $errs] = ppcl_tmpl_meta_from_input($in);
        if ($meta === null) { return ['model' => $m, 'audit' => [], 'error' => implode(' ', $errs), 'anchor' => 'ppclTmplMeta']; }
        $old = ['name' => $m['name'], 'category' => $m['category'], 'description' => $m['description']];
        $changed = array_keys(array_diff_assoc($meta, $old));
        $audit = [];
        if ($changed !== []) {
            $audit[] = ['action' => 'template.update', 'entityType' => 'template', 'field' => implode(',', $changed),
                        'old' => $old, 'new' => $meta, 'verb' => 'changed the template details (' . implode(', ', $changed) . ')'];
        }
        /* "sign off the record" sits in the same form (0064) */
        $sig = ppcl_cfg_set_signoff(array_merge($m, $meta), $in, 'template');
        return ['model' => $sig['model'], 'audit' => array_merge($audit, $sig['audit']), 'error' => null, 'anchor' => 'ppclTmplMeta'];
    });
}

/**
 * Delete a template - refused while any configuration says it was made from it.
 * @param array{id:string, username:string, displayName:string} $actor
 * @return array{ok:bool, error:?string}
 */
function ppcl_tmpl_delete(PDO $pdo, array $actor, string $id): array
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM ppcl_s_config_templates WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) { $pdo->rollBack(); return ['ok' => false, 'error' => __('ppcl.params.err_gone')]; }
        $u = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_processes WHERE source_template_id = ?');
        $u->execute([$id]);
        $used = (int)$u->fetchColumn();
        if ($used > 0) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => __n('ppcl.templates.err_in_use', $used, ['name' => (string)$row['name']])];
        }
        $pdo->prepare('DELETE FROM ppcl_s_config_templates WHERE id = ?')->execute([$id]);
        $m = ppcl_params_model($row, 'template');
        ppcl_params_audit_write($pdo, $actor, ['action' => 'template.delete', 'entityType' => 'template', 'entityId' => $id,
            'entityLabel' => (string)$row['name'], 'old' => ['name' => $m['name'], 'category' => $m['category'],
            'description' => $m['description'], 'revision' => (int)$row['revision'], 'parameterSets' => $m['sets']],
            'verb' => 'deleted template “' . $row['name'] . '”'],
            ppcl_tmpl_path_label((string)$row['name']), $id, (string)$row['name'], ['templateId' => $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'error' => null];
}

/**
 * Insert one new configuration (template apply / copy). Ids of sets and parameters are kept, by design.
 * @param array<string,mixed> $m model with sets, lines, overrides, schedule
 */
function ppcl_cfg_insert(PDO $pdo, string $id, string $productId, string $name, string $description, array $m, ?string $tmplId, ?int $tmplRev): void
{
    $cols = ppcl_params_encode($m, 'process', false);
    $now = date('c');
    $pdo->prepare('INSERT INTO ppcl_s_processes (id, product_id, name, description, parameters_json, parameter_sets_json, assigned_line_ids_json,
                       line_param_overrides_json, pinned, use_count, last_used_at, revision, source_template_id, source_template_revision, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, NULL, 1, ?, ?, ?, ?)')
        ->execute([$id, $productId, ppcl_params_cut($name, 255), $description, $cols['parameters_json'], $cols['parameter_sets_json'],
                   $cols['assigned_line_ids_json'], $cols['line_param_overrides_json'], $tmplId, $tmplRev, $now, $now]);
    if (ppcl_params_has_schedule($pdo) && $m['schedule'] !== null) {
        $pdo->prepare('UPDATE ppcl_s_processes SET schedule_json = ? WHERE id = ?')->execute([ppcl_params_json($m['schedule']), $id]);
    }
    if (ppcl_params_has_signoff($pdo)) {   /* 0064: the template's / source's "sign off the record" and allowance */
        $pdo->prepare('UPDATE ppcl_s_processes SET require_record_signature = ?, rate_allowance = ? WHERE id = ?')
            ->execute([!empty($m['recordSignature']) ? 1 : 0, sprintf('%.2F', ppcl_rate_allowance_of($m['rateAllowance'] ?? null)), $id]);
    }
}

/**
 * Active lines by building: [building_id => [line_id => true]]; lines for all buildings under '*'.
 * @return array<string,array<string,bool>>
 */
function ppcl_params_active_lines(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, building_id FROM ppcl_s_production_lines WHERE active = 1')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $b = ($r['building_id'] === null || (string)$r['building_id'] === '') ? '*' : (string)$r['building_id'];
        $out[$b][(string)$r['id']] = true;
    }
    return $out;
}

/**
 * "Apply to products": a new configuration from the template under each chosen product (named like the template,
 * source_template_id/revision set, lines = the chosen lines of that product's building).
 * @param array{id:string, username:string, displayName:string} $actor
 * @param array<mixed> $productIds
 * @param array<mixed> $lineIds
 * @return array{ok:bool, error:?string, created:list<string>}
 */
function ppcl_tmpl_apply(PDO $pdo, array $actor, string $tid, int $expectRev, array $productIds, array $lineIds): array
{
    $pids = array_values(array_unique(array_filter(array_map(static fn($v): string => is_scalar($v) ? (string)$v : '', $productIds), static fn(string $s): bool => $s !== '')));
    if ($pids === []) { return ['ok' => false, 'error' => __('ppcl.templates.err_no_products'), 'created' => []]; }
    if (count($pids) > 200) { return ['ok' => false, 'error' => __('ppcl.templates.err_too_many'), 'created' => []]; }
    $lids = array_values(array_unique(array_filter(array_map(static fn($v): string => is_scalar($v) ? (string)$v : '', $lineIds), static fn(string $s): bool => $s !== '')));
    $created = [];
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM ppcl_s_config_templates WHERE id = ? LOCK IN SHARE MODE');
        $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($t)) { $pdo->rollBack(); return ['ok' => false, 'error' => __('ppcl.params.err_gone'), 'created' => []]; }
        if ((int)$t['revision'] !== $expectRev) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => __('ppcl.params.err_stale', ['rev' => (int)$t['revision']]), 'created' => []];
        }
        $tm = ppcl_params_model($t, 'template');
        $catalog = [];
        foreach (ppcl_products_catalog($pdo) as $p) { $catalog[$p['id']] = $p; }
        $active = ppcl_params_active_lines($pdo);
        foreach ($lids as $lid) {
            $known = false;
            foreach ($active as $set) { if (isset($set[$lid])) { $known = true; break; } }
            if (!$known) { $pdo->rollBack(); return ['ok' => false, 'error' => __('ppcl.params.err_line'), 'created' => []]; }
        }
        foreach ($pids as $pid) {
            if (!isset($catalog[$pid])) { $pdo->rollBack(); return ['ok' => false, 'error' => __('ppcl.templates.err_product'), 'created' => []]; }
        }
        foreach ($pids as $pid) {
            $prod = $catalog[$pid];
            $lines = array_values(array_filter($lids, static fn(string $l): bool => (isset($active[$prod['building_id']][$l]) || isset($active['*'][$l]))));
            $nid = ppcl_uid('id');
            /* the template's "sign off the record" is copied (OP-12); the allowance starts at the default */
            $m = ['sets' => $tm['sets'], 'lines' => $lines, 'overrides' => [], 'schedule' => null,
                  'recordSignature' => !empty($tm['recordSignature']), 'rateAllowance' => PPCL_RATE_ALLOWANCE_DEFAULT];
            ppcl_cfg_insert($pdo, $nid, $pid, (string)$t['name'], (string)($t['description'] ?? ''), $m, $tid, (int)$t['revision']);
            $path = implode(PPCL_PATH_SEP, [$prod['building'], $prod['project'], $prod['family'], $prod['name'], (string)$t['name']]);
            ppcl_params_audit_write($pdo, $actor, ['action' => 'template.apply', 'entityType' => 'configuration', 'entityId' => $nid,
                'entityLabel' => (string)$t['name'], 'new' => ['productId' => $pid, 'templateId' => $tid, 'templateRevision' => (int)$t['revision'],
                'assignedLineIds' => $lines, 'parameterSets' => count($tm['sets']), 'parameters' => count(ppcl_params_flat($tm['sets'])),
                'requireRecordSignature' => !empty($tm['recordSignature'])],
                'verb' => 'created the configuration from template “' . $t['name'] . '” (rev ' . (int)$t['revision'] . ')'],
                $path, $nid, (string)$t['name'], ['processId' => $nid, 'templateId' => $tid, 'templateRevision' => (int)$t['revision'], 'revision' => 1]);
            $created[] = $nid;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    foreach ($created as $nid) {
        ppcl_params_webhook($pdo, 'entity.created', ['type' => 'processes', 'id' => $nid, 'templateId' => $tid]);
    }
    return ['ok' => true, 'error' => null, 'created' => $created];
}

/**
 * "Copy a configuration to other products" (the studio's clone manager): every chosen configuration of the source
 * product, new under each target product - sets, parameters, schedule, record sign-off tick and allowance as they are; with $copyLines, the lines
 * (and their limits) that belong to the target's building.
 * @param array{id:string, username:string, displayName:string} $actor
 * @param array<mixed> $configIds
 * @param array<mixed> $targetIds
 * @return array{ok:bool, error:?string, created:list<string>}
 */
function ppcl_cfg_copy(PDO $pdo, array $actor, string $sourceProductId, array $configIds, array $targetIds, bool $copyLines): array
{
    $clean = static fn(array $a): array => array_values(array_unique(array_filter(array_map(static fn($v): string => is_scalar($v) ? (string)$v : '', $a), static fn(string $s): bool => $s !== '')));
    $cids = $clean($configIds);
    $tids = array_values(array_filter($clean($targetIds), static fn(string $t): bool => $t !== $sourceProductId));
    if ($cids === []) { return ['ok' => false, 'error' => __('ppcl.templates.err_no_configs'), 'created' => []]; }
    if ($tids === []) { return ['ok' => false, 'error' => __('ppcl.templates.err_no_products'), 'created' => []]; }
    if (count($cids) * count($tids) > 500) { return ['ok' => false, 'error' => __('ppcl.templates.err_too_many'), 'created' => []]; }
    $created = [];
    $pdo->beginTransaction();
    try {
        $catalog = [];
        foreach (ppcl_products_catalog($pdo) as $p) { $catalog[$p['id']] = $p; }
        if (!isset($catalog[$sourceProductId])) { $pdo->rollBack(); return ['ok' => false, 'error' => __('ppcl.templates.err_product'), 'created' => []]; }
        foreach ($tids as $t) {
            if (!isset($catalog[$t])) { $pdo->rollBack(); return ['ok' => false, 'error' => __('ppcl.templates.err_product'), 'created' => []]; }
        }
        $in = implode(',', array_fill(0, count($cids), '?'));
        $st = $pdo->prepare('SELECT * FROM ppcl_s_processes WHERE product_id = ? AND id IN (' . $in . ') ORDER BY name, id LOCK IN SHARE MODE');
        $st->execute(array_merge([$sourceProductId], $cids));
        $sources = $st->fetchAll(PDO::FETCH_ASSOC);
        if (count($sources) !== count($cids)) { $pdo->rollBack(); return ['ok' => false, 'error' => __('ppcl.templates.err_config_source'), 'created' => []]; }
        $active = ppcl_params_active_lines($pdo);
        foreach ($tids as $t) {
            $prod = $catalog[$t];
            foreach ($sources as $src) {
                $m = ppcl_params_model($src, 'process');
                $lines = $copyLines ? array_values(array_filter($m['lines'], static fn(string $l): bool => (isset($active[$prod['building_id']][$l]) || isset($active['*'][$l])))) : [];
                $ovr = [];
                foreach ($m['overrides'] as $lid => $map) {
                    if (in_array((string)$lid, $lines, true)) { $ovr[(string)$lid] = $map; }
                }
                $m['lines'] = $lines;
                $m['overrides'] = $ovr;
                $nid = ppcl_uid('id');
                $tmplRev = $src['source_template_revision'] !== null ? (int)$src['source_template_revision'] : null;
                ppcl_cfg_insert($pdo, $nid, $t, (string)$src['name'], (string)($src['description'] ?? ''), $m,
                    $src['source_template_id'] !== null ? (string)$src['source_template_id'] : null, $tmplRev);
                $path = implode(PPCL_PATH_SEP, [$prod['building'], $prod['project'], $prod['family'], $prod['name'], (string)$src['name']]);
                ppcl_params_audit_write($pdo, $actor, ['action' => 'configuration.clone', 'entityType' => 'configuration', 'entityId' => $nid,
                    'entityLabel' => (string)$src['name'], 'new' => ['productId' => $t, 'sourceProcessId' => (string)$src['id'],
                    'sourceRevision' => (int)$src['revision'], 'assignedLineIds' => $lines, 'copyLines' => $copyLines],
                    'verb' => 'copied the configuration from product “' . $catalog[$sourceProductId]['name'] . '” (rev ' . (int)$src['revision'] . ')'],
                    $path, $nid, (string)$src['name'], ['processId' => $nid, 'sourceProcessId' => (string)$src['id'], 'revision' => 1]);
                $created[] = $nid;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    foreach ($created as $nid) {
        ppcl_params_webhook($pdo, 'entity.created', ['type' => 'processes', 'id' => $nid]);
    }
    return ['ok' => true, 'error' => null, 'created' => $created];
}

/**
 * A name for a copy that is free under the product: "<name> (copy)", then "(copy 2)" and so on (OP-112). The base is
 * shortened so the whole name fits. '' when nothing is free, which leaves the field to the person.
 */
function ppcl_cfg_copy_name(PDO $pdo, string $productId, string $name): string
{
    require_once __DIR__ . '/ppcl_structure.php';
    $st = $pdo->prepare('SELECT name FROM ppcl_s_processes WHERE product_id = ?');
    $st->execute([$productId]);
    $taken = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) { $taken[ppcl_struct_fold((string)$n)] = true; }
    for ($i = 1; $i <= count($taken) + 1; $i++) {
        $make = static fn(string $base): string => $i === 1
            ? __('ppcl.configuration.copy_name', ['name' => $base]) : __('ppcl.configuration.copy_name_n', ['name' => $base, 'n' => $i]);
        $room = PPCL_STRUCT_NAME_MAX - mb_strlen($make(''), 'UTF-8');
        [$try, $err] = ppcl_struct_clean_name($make(trim(mb_substr($name, 0, max(1, $room), 'UTF-8'))));
        if ($err === null && !isset($taken[ppcl_struct_fold($try)])) { return $try; }
    }
    return '';
}

/**
 * "Make a copy" (OP-112): one configuration again under its own product, with a name of its own. Sets, parameters (their
 * ids too, as in every copy), schedule, sign-off tick and allowance as they are. The lines, and then their limits, are a
 * choice; a line that is inactive or belongs to another building could not be assigned to a new configuration either and
 * is left out ('skipped'). Audited as entity.create, like a configuration made on the Structure page.
 * @param array{id:string, username:string, displayName:string} $actor
 * @return array{ok:bool, error:?string, id:string, name:string, skipped:int}
 */
function ppcl_cfg_duplicate(PDO $pdo, array $actor, string $sourceId, int $expectRev, mixed $name, bool $copyLines, bool $copyLimits): array
{
    require_once __DIR__ . '/ppcl_structure.php';
    $no = static fn(string $e): array => ['ok' => false, 'error' => $e, 'id' => '', 'name' => '', 'skipped' => 0];
    [$name, $err] = ppcl_struct_clean_name($name);
    if ($err !== null) { return $no($err); }
    /* read before the transaction: its first read must be the locked product row, or the one who waited there would still
       see the names from before the other person's copy */
    $find = $pdo->prepare('SELECT product_id FROM ppcl_s_processes WHERE id = ?');
    $find->execute([$sourceId]);
    $productId = (string)$find->fetchColumn();
    $pdo->beginTransaction();
    try {
        /* the product first, as ppcl_struct_create() does: two people adding under it wait for each other here */
        $product = $productId !== '' ? ppcl_struct_row($pdo, 'product', $productId, true) : null;
        $st = $pdo->prepare('SELECT * FROM ppcl_s_processes WHERE id = ? AND product_id = ? LOCK IN SHARE MODE');
        $st->execute([$sourceId, $productId]);
        $src = $st->fetch(PDO::FETCH_ASSOC);
        if ($product === null || !is_array($src)) { $pdo->rollBack(); return $no(__('ppcl.params.err_gone')); }
        if ((int)$src['revision'] !== $expectRev) {
            $pdo->rollBack();
            return $no(__('ppcl.params.err_stale', ['rev' => (int)$src['revision']]));
        }
        if (ppcl_struct_sibling_taken($pdo, 'configuration', $productId, $name)) {
            $pdo->rollBack();
            return $no(__('ppcl.structure.err_duplicate', ['name' => $name]));
        }
        $m = ppcl_params_model($src, 'process');
        $had = $copyLines ? $m['lines'] : [];
        $allowed = [];
        foreach (ppcl_cfg_line_choices($pdo, ppcl_struct_building_of($pdo, 'product', $productId), $had) as $c) {
            if ($c['allowed']) { $allowed[$c['id']] = true; }
        }
        $lines = array_values(array_filter($had, static fn(string $l): bool => isset($allowed[$l])));
        $m['overrides'] = $copyLimits ? array_filter($m['overrides'], static fn($l): bool => in_array((string)$l, $lines, true), ARRAY_FILTER_USE_KEY) : [];
        $m['lines'] = $lines;
        $nid = ppcl_uid('id');
        ppcl_cfg_insert($pdo, $nid, $productId, $name, (string)($src['description'] ?? ''), $m,
            $src['source_template_id'] !== null ? (string)$src['source_template_id'] : null,
            $src['source_template_revision'] !== null ? (int)$src['source_template_revision'] : null);
        $under = ppcl_struct_path_label($pdo, 'product', $productId);
        ppcl_params_audit_write($pdo, $actor, ['action' => 'entity.create', 'entityType' => 'configuration', 'entityId' => $nid, 'entityLabel' => $name,
            'new' => ['name' => $name, 'description' => (string)($src['description'] ?? ''), 'parentId' => $productId, 'sourceProcessId' => $sourceId,
                      'sourceRevision' => (int)$src['revision'], 'assignedLineIds' => $lines, 'lineLimits' => count($m['overrides'])],
            'verb' => 'created the configuration as a copy of “' . $src['name'] . '” (rev ' . (int)$src['revision'] . ')'],
            $under . PPCL_PATH_SEP . $name, $nid, $name, ['processId' => $nid, 'sourceProcessId' => $sourceId, 'revision' => 1]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    ppcl_params_webhook($pdo, 'entity.created', ['type' => 'processes', 'id' => $nid]);
    return ['ok' => true, 'error' => null, 'id' => $nid, 'name' => $name, 'skipped' => count($had) - count($lines)];
}

/**
 * Configurations of one product (the copy manager's source list).
 * @return list<array{id:string,name:string,revision:int,sets:int,params:int}>
 */
function ppcl_product_configs(PDO $pdo, string $productId): array
{
    $st = $pdo->prepare('SELECT * FROM ppcl_s_processes WHERE product_id = ? ORDER BY name, id');
    $st->execute([$productId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = ppcl_params_model($r, 'process');
        $out[] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'revision' => (int)$r['revision'],
                  'sets' => count($m['sets']), 'params' => count(ppcl_params_flat($m['sets']))];
    }
    return $out;
}

/**
 * Shift names worth suggesting for a schedule: what operators have recorded, and the production shifts PPR knows.
 * @return list<string>
 */
function ppcl_params_shift_suggestions(PDO $pdo): array
{
    $out = [];
    try {
        foreach ($pdo->query("SELECT DISTINCT JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.meta.shift')) FROM ppcl_s_records LIMIT 50")->fetchAll(PDO::FETCH_COLUMN) as $s) {
            if (is_string($s) && trim($s) !== '' && $s !== 'null') { $out[trim($s)] = true; }
        }
    } catch (Throwable $e) { /* optional */ }
    try {
        foreach ($pdo->query('SELECT code FROM ppr_shifts WHERE active = 1 ORDER BY start_time')->fetchAll(PDO::FETCH_COLUMN) as $s) {
            if (is_string($s) && trim($s) !== '') { $out[trim($s)] = true; }
        }
    } catch (Throwable $e) { /* PPR may not be installed */ }
    return array_map('strval', array_keys($out));
}
