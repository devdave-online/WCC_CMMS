<?php
/**
 * Process Parameters (PPCL) - insight (rebuild of 2026-10-13): the Coverage Board (which product or configuration
 * was checked on which day, and which must-check was missed), Analytics (parameter readings over time against
 * their limits) and the landing page's "today" strip. Replaces the studio's Coverage and Analytics tabs, which
 * computed both in the browser from a copy of up to 2,000 records - and checked ppcl.coverage.view only there.
 *
 * Pure functions: PDO and arguments in, arrays out. No echo, no exit, no headers. Pages: _ppcl/coverage.php,
 * _ppcl/analytics.php, _ppcl/index.php.
 *
 * HOW A RECORD IS READ HERE
 * - Its day is the calendar day written in completed_at (the first ten characters of the ISO stamp) - the rule
 *   the register uses (inc/ppcl_records.php: from <= completed_at < to + 1 day). So a coverage cell and the
 *   register filtered to that day list the same records. A record without completed_at has no day and is not
 *   counted.
 * - A voided record (column voided = 1, the state the API and the register set) counts nowhere here.
 * - Its FAIL parameters: the parameterResults whose status is FAIL. A FAIL record that has none such counts as
 *   one (the studio counted none when the record had parameters, so a FAIL record could show as "all OK").
 * - Its place: payload hierarchy {projectId, familyId, productId, processId} and their names as registered. A
 *   product or configuration deleted since still has its records: it appears under the names its records carry.
 *
 * HOW THE MUST-CHECK SCHEDULE IS READ (ppcl_s_processes.schedule_json, migration 0059; the data contract is the
 * header of inc/ppcl_params.php). The column is read only when SHOW COLUMNS finds it; without it no configuration
 * has a schedule and nothing is ever "missed". Per configuration and calendar day D (server date):
 * - NULL / unknown mode, D not in "days" (ISO weekdays 1 = Monday .. 7 = Sunday; a studio-era value without
 *   "days" means every day), or D today or later: nothing is due, so never missed;
 * - "daily": due once - missed when no record of the configuration has D as its day;
 * - "shift": every name in "shifts" needs a record of D whose shift (payload "shift", or "meta.shift") equals it,
 *   trimmed and case-insensitive - none at all = missed, some = "partly missed" with the missing names;
 * - "hours": ceil(24 / hours) records are due on D - none = missed, fewer = partly missed.
 * A product is due on D when one of its configurations is; its cell is missed when the product has no record of D,
 * partly missed when a due configuration of it has none (or is itself partly missed).
 */
require_once __DIR__ . '/ppcl_core.php';

/** the parameter types a record can carry (inc/ppcl_params.php PPCL_PARAM_TYPES) - one type per graph */
const PPCL_INS_TYPES = ['number', 'text', 'textarea', 'select', 'checkbox', 'yesno', 'date', 'time', 'datetime-local'];
const PPCL_INS_MAX_PARAMS = 10;
/** analytics reads at most this many records per request (newest first in the chosen range) */
const PPCL_INS_SCAN_CAP = 5000;
/** the value table on the page shows at most this many readings (the CSV holds all of them) */
const PPCL_INS_TABLE_CAP = 1000;
/** the coverage board reads at most this many records of one month */
const PPCL_INS_MONTH_CAP = 20000;
/** categorical colour slots (css/ppcl-insight.css --ppcl-s1..8); series 9 and 10 reuse 1 and 2 with another marker */
const PPCL_INS_SLOTS = 8;
/** a first visit to analytics shows this many days up to today */
const PPCL_INS_DEFAULT_DAYS = 90;
const PPCL_INS_SCHEDULE_MODES = ['daily', 'shift', 'hours'];
/** the coverage states (the cell's data-state and its CSS class is-<state>) */
const PPCL_INS_STATES = ['ok', 'fail1', 'fail2', 'none', 'missed', 'future'];

/** The hierarchy of a record as columns (names as registered). product_id / process_id are payload
 *  hierarchy.productId / processId, computed and indexed by the database (migration 0062). */
const PPCL_INS_HIER_SQL = "JSON_VALUE(payload_json, '$.hierarchy.projectId') AS pj, JSON_VALUE(payload_json, '$.hierarchy.projectName') AS pjn,
    JSON_VALUE(payload_json, '$.hierarchy.familyId') AS fm, JSON_VALUE(payload_json, '$.hierarchy.familyName') AS fmn,
    product_id AS pd, JSON_VALUE(payload_json, '$.hierarchy.productName') AS pdn,
    process_id AS pc, JSON_VALUE(payload_json, '$.hierarchy.processName') AS pcn";

/* ------------------------------------------------------------------------------------------------ inputs */

/** An id from a query string: printable ASCII, at most 64 characters (the column width), else ''. */
function ppcl_ins_id(mixed $v): string
{
    if (!is_string($v)) { return ''; }
    $v = trim($v);
    return $v !== '' && strlen($v) <= 64 && preg_match('/^[\x21-\x7E]+$/', $v) === 1 ? $v : '';
}

/** A calendar day YYYY-MM-DD that exists, else ''. */
function ppcl_ins_day(mixed $v): string
{
    $v = is_string($v) ? trim($v) : '';
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return '';
    }
    return $v;
}

/**
 * The month a board shows: YYYY-MM from the query (2000..2100), else the month of $today.
 *
 * @return array{ym:string,first:string,next_first:string,days:int,prev:string,next:string,ts:int}
 */
function ppcl_ins_month(mixed $raw, string $today): array
{
    $ym = substr($today, 0, 7);
    if (is_string($raw) && preg_match('/^(\d{4})-(\d{2})$/', trim($raw), $m) === 1) {
        $y = (int)$m[1];
        $mo = (int)$m[2];
        if ($y >= 2000 && $y <= 2100 && $mo >= 1 && $mo <= 12) { $ym = trim($raw); }
    }
    $ts = (int)strtotime($ym . '-01 12:00:00');
    return [
        'ym' => $ym, 'first' => $ym . '-01', 'ts' => $ts, 'days' => (int)date('t', $ts),
        'next_first' => date('Y-m-d', (int)strtotime('first day of next month', $ts)),
        'prev' => date('Y-m', (int)strtotime('first day of previous month', $ts)),
        'next' => date('Y-m', (int)strtotime('first day of next month', $ts)),
    ];
}

/** A payload value as text: scalars as written, anything else as nothing. */
function ppcl_ins_str(mixed $v): string
{
    if (is_string($v)) { return $v; }
    if (is_int($v) || is_float($v)) { return (string)$v; }
    if (is_bool($v)) { return $v ? 'true' : 'false'; }
    return '';
}

/** A limit or reading as a number, or null when it is not one. */
function ppcl_ins_num(mixed $v): ?float
{
    if (is_int($v) || is_float($v)) { return is_finite((float)$v) ? (float)$v : null; }
    if (is_string($v) && is_numeric(trim($v))) { return (float)trim($v); }
    return null;
}

/** A number for display: up to 3 decimals, no trailing zeros. */
function ppcl_ins_fmt(float $v): string
{
    $s = number_format($v, 3, '.', '');
    $s = rtrim(rtrim($s, '0'), '.');
    return $s === '-0' ? '0' : $s;
}

/* ------------------------------------------------------------------------------------------------ schedule */

/** Does ppcl_s_processes have schedule_json (migration 0059)? Asked once per request. */
function ppcl_ins_has_schedule(PDO $pdo): bool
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

/**
 * The stored schedule, canonical, or null (none). See the header for the rules.
 *
 * @return array{mode:string,days:list<int>,shifts:list<string>,hours:int}|null
 */
function ppcl_ins_schedule(mixed $raw): ?array
{
    $d = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? json_decode($raw, true) : null);
    if (!is_array($d)) { return null; }
    $mode = is_string($d['mode'] ?? null) ? $d['mode'] : '';
    if (!in_array($mode, PPCL_INS_SCHEDULE_MODES, true)) { return null; }
    $days = [];
    if (is_array($d['days'] ?? null)) {
        foreach ($d['days'] as $x) {
            $n = is_int($x) ? $x : (is_string($x) && ctype_digit($x) ? (int)$x : (is_float($x) && floor($x) === $x ? (int)$x : 0));
            if ($n >= 1 && $n <= 7) { $days[$n] = $n; }
        }
    } else {
        $days = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7];   /* studio-era value: every day */
    }
    if ($days === []) { return null; }
    ksort($days);
    $shifts = [];
    if ($mode === 'shift' && is_array($d['shifts'] ?? null)) {
        foreach ($d['shifts'] as $s) {
            if (is_scalar($s) && trim((string)$s) !== '') { $shifts[mb_strtolower(trim((string)$s))] = trim((string)$s); }
        }
    }
    if ($mode === 'shift' && $shifts === []) { $mode = 'daily'; }   /* a shift schedule naming no shift: once a day */
    $hours = 8;
    if ($mode === 'hours') {
        $h = $d['hours'] ?? null;
        $hours = is_numeric($h) && (int)$h >= 1 && (int)$h <= 168 ? (int)$h : 8;
    }
    return ['mode' => $mode, 'days' => array_values($days), 'shifts' => array_values($shifts), 'hours' => $hours];
}

/** Is a check due on this day by this schedule (weekday only - the caller decides past/today/future)? */
function ppcl_ins_due_on(?array $sched, string $day): bool
{
    if ($sched === null) { return false; }
    $ts = strtotime($day . ' 12:00:00');
    return $ts !== false && in_array((int)date('N', $ts), $sched['days'], true);
}

/**
 * What a due day still lacks, given the shifts of its records: [] = nothing (covered), or the missing shift
 * names, or ['n' => short] for an hours schedule. Called only for a past due day with at least one record.
 *
 * @param array{mode:string,days:list<int>,shifts:list<string>,hours:int} $sched
 * @param list<string> $shifts the shifts written on the day's records
 * @return array{shifts:list<string>,short:int}
 */
function ppcl_ins_lacks(array $sched, array $shifts): array
{
    if ($sched['mode'] === 'shift') {
        $have = [];
        foreach ($shifts as $s) { $have[mb_strtolower(trim($s))] = true; }
        $miss = [];
        foreach ($sched['shifts'] as $name) {
            if (!isset($have[mb_strtolower($name)])) { $miss[] = $name; }
        }
        return ['shifts' => $miss, 'short' => 0];
    }
    if ($sched['mode'] === 'hours') {
        $due = (int)ceil(24 / max(1, $sched['hours']));
        return ['shifts' => [], 'short' => max(0, $due - count($shifts))];
    }
    return ['shifts' => [], 'short' => 0];
}

/** How many FAIL parameters a record holds; a FAIL record with none such counts 1. */
function ppcl_ins_fail_count(mixed $statusesJson, string $overall): int
{
    $n = 0;
    $list = is_string($statusesJson) && $statusesJson !== '' ? json_decode($statusesJson, true) : null;
    if (is_array($list)) {
        foreach ($list as $s) {
            if (is_string($s) && strtoupper(trim($s)) === 'FAIL') { $n++; }
        }
    }
    if ($n === 0 && strtoupper(trim($overall)) === 'FAIL') { $n = 1; }
    return $n;
}

/* ------------------------------------------------------------------------------------------- the structure */

/**
 * The configured hierarchy: projects, families, products, configurations with their schedule and (on request)
 * their parameter definitions. Each level knows the project it sits in.
 *
 * @return array{projects:array<string,array{id:string,name:string,building:string}>,
 *               families:array<string,array{id:string,name:string,project:string}>,
 *               products:array<string,array{id:string,name:string,family:string,project:string}>,
 *               processes:array<string,array{id:string,name:string,product:string,family:string,project:string,schedule:?array,sets:array<string,string>,params:list<array<string,mixed>>}>}
 */
function ppcl_ins_tree(PDO $pdo, bool $withParams = false): array
{
    $buildings = $pdo->query('SELECT id, name FROM ppcl_s_buildings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $tree = ['projects' => [], 'families' => [], 'products' => [], 'processes' => []];
    foreach ($pdo->query('SELECT id, building_id, name FROM ppcl_s_projects')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $tree['projects'][(string)$r['id']] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'building' => (string)($buildings[(string)$r['building_id']] ?? '')];
    }
    foreach ($pdo->query('SELECT id, project_id, name FROM ppcl_s_product_families')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $tree['families'][(string)$r['id']] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'project' => (string)$r['project_id']];
    }
    foreach ($pdo->query('SELECT id, product_family_id, name FROM ppcl_s_products')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $fam = (string)$r['product_family_id'];
        $tree['products'][(string)$r['id']] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'family' => $fam,
                                               'project' => (string)($tree['families'][$fam]['project'] ?? '')];
    }
    $cols = 'id, product_id, name' . (ppcl_ins_has_schedule($pdo) ? ', schedule_json' : '') . ($withParams ? ', parameter_sets_json, parameters_json' : '');
    foreach ($pdo->query('SELECT ' . $cols . ' FROM ppcl_s_processes')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $prod = (string)$r['product_id'];
        $sets = [];
        $params = [];
        if ($withParams) {
            foreach (ppcl_ins_defs((string)($r['parameter_sets_json'] ?? ''), (string)($r['parameters_json'] ?? '')) as $p) {
                $params[] = $p;
                if ($p['setId'] !== '') { $sets[$p['setId']] = $p['setName'] !== '' ? $p['setName'] : $p['setId']; }
            }
            $decoded = json_decode((string)($r['parameter_sets_json'] ?? ''), true);
            foreach (is_array($decoded) ? $decoded : [] as $s) {   /* a set with no parameter yet is still a set */
                if (is_array($s) && ppcl_ins_str($s['id'] ?? null) !== '' && !isset($sets[ppcl_ins_str($s['id'])])) {
                    $sets[ppcl_ins_str($s['id'])] = ppcl_ins_str($s['name'] ?? null) !== '' ? ppcl_ins_str($s['name']) : ppcl_ins_str($s['id']);
                }
            }
        }
        $tree['processes'][(string)$r['id']] = [
            'id' => (string)$r['id'], 'name' => (string)$r['name'], 'product' => $prod,
            'family' => (string)($tree['products'][$prod]['family'] ?? ''), 'project' => (string)($tree['products'][$prod]['project'] ?? ''),
            'schedule' => ppcl_ins_schedule($r['schedule_json'] ?? null), 'sets' => $sets, 'params' => $params,
        ];
    }
    return $tree;
}

/**
 * The parameter definitions of a configuration: its sets' parameters, and the flat legacy list (no set).
 *
 * @return list<array{id:string,label:string,type:string,unit:string,setId:string,setName:string}>
 */
function ppcl_ins_defs(string $setsJson, string $flatJson): array
{
    $out = [];
    $seen = [];
    $sets = json_decode($setsJson, true);
    foreach (is_array($sets) ? $sets : [] as $s) {
        if (!is_array($s) || !is_array($s['parameters'] ?? null)) { continue; }
        foreach ($s['parameters'] as $p) {
            $id = is_array($p) ? ppcl_ins_str($p['id'] ?? null) : '';
            if ($id === '' || isset($seen[$id])) { continue; }
            $seen[$id] = true;
            $out[] = ['id' => $id, 'label' => ppcl_ins_str($p['label'] ?? null) !== '' ? ppcl_ins_str($p['label']) : $id,
                      'type' => ppcl_ins_str($p['type'] ?? null) !== '' ? ppcl_ins_str($p['type']) : 'text', 'unit' => ppcl_ins_str($p['unit'] ?? null),
                      'setId' => ppcl_ins_str($s['id'] ?? null), 'setName' => ppcl_ins_str($s['name'] ?? null)];
        }
    }
    $flat = json_decode($flatJson, true);
    foreach (is_array($flat) ? $flat : [] as $p) {
        $id = is_array($p) ? ppcl_ins_str($p['id'] ?? null) : '';
        if ($id === '' || isset($seen[$id])) { continue; }
        $seen[$id] = true;
        $out[] = ['id' => $id, 'label' => ppcl_ins_str($p['label'] ?? null) !== '' ? ppcl_ins_str($p['label']) : $id,
                  'type' => ppcl_ins_str($p['type'] ?? null) !== '' ? ppcl_ins_str($p['type']) : 'text', 'unit' => ppcl_ins_str($p['unit'] ?? null),
                  'setId' => '', 'setName' => ''];
    }
    return $out;
}

/**
 * Adds to the tree what a record names and the configuration no longer holds (a deleted product or
 * configuration keeps its records). Never changes what is configured.
 *
 * @param array<string,mixed> $tree
 * @param array<string,mixed> $h a row with pj, pjn, fm, fmn, pd, pdn, pc, pcn
 */
function ppcl_ins_tree_add(array &$tree, array $h): void
{
    $pj = (string)($h['pj'] ?? '');
    $fm = (string)($h['fm'] ?? '');
    $pd = (string)($h['pd'] ?? '');
    $pc = (string)($h['pc'] ?? '');
    $name = static fn(string $k, string $id): string => trim((string)($h[$k] ?? '')) !== '' ? trim((string)$h[$k]) : $id;
    if ($pj !== '' && !isset($tree['projects'][$pj])) {
        $tree['projects'][$pj] = ['id' => $pj, 'name' => $name('pjn', $pj), 'building' => ''];
    }
    if ($fm !== '' && !isset($tree['families'][$fm])) {
        $tree['families'][$fm] = ['id' => $fm, 'name' => $name('fmn', $fm), 'project' => $pj];
    }
    if ($pd !== '' && !isset($tree['products'][$pd])) {
        $tree['products'][$pd] = ['id' => $pd, 'name' => $name('pdn', $pd), 'family' => $fm, 'project' => $pj];
    }
    if ($pc !== '' && !isset($tree['processes'][$pc])) {
        $tree['processes'][$pc] = ['id' => $pc, 'name' => $name('pcn', $pc), 'product' => $pd, 'family' => $fm, 'project' => $pj,
                                   'schedule' => null, 'sets' => [], 'params' => []];
    }
}

/** "name (building)" for a project option */
function ppcl_ins_project_label(array $p): string
{
    return $p['building'] !== '' ? $p['name'] . ' (' . $p['building'] . ')' : $p['name'];
}

/** natural, case-insensitive sort of an id => label map */
function ppcl_ins_sorted(array $labels): array
{
    uasort($labels, static fn($a, $b): int => strnatcasecmp((string)$a, (string)$b));
    return $labels;
}

/* ------------------------------------------------------------------------------------------- coverage */

/**
 * The Coverage Board of one month.
 *
 * @param string $projectId '' = every project
 * @param array{ym:string,first:string,next_first:string,days:int,prev:string,next:string,ts:int} $month
 * @param string $mode 'product' | 'config'
 * @return array{days:list<array{day:string,dom:int,dow:int,weekend:bool,today:bool,future:bool}>,
 *               rows:list<array<string,mixed>>, hidden:int, projects:array<string,string>,
 *               stats:array{records:int,days_checked:int,days_fail:int,missed:int,partial:int,unplaced:int,capped:bool}}
 */
function ppcl_ins_coverage(PDO $pdo, string $projectId, array $month, string $mode, bool $showAll, string $today): array
{
    $tree = ppcl_ins_tree($pdo);
    $args = [$month['first'], $month['next_first']];
    $where = ' WHERE voided = 0 AND completed_at >= ? AND completed_at < ?';
    if ($projectId !== '') {
        $where .= " AND JSON_VALUE(payload_json, '$.hierarchy.projectId') = ?";
        $args[] = $projectId;
    }
    $st = $pdo->prepare('SELECT id, completed_at, overall_status, ' . PPCL_INS_HIER_SQL . ",
                                JSON_EXTRACT(payload_json, '$.parameterResults[*].status') AS sts,
                                COALESCE(JSON_VALUE(payload_json, '$.shift'), JSON_VALUE(payload_json, '$.meta.shift')) AS shift
                           FROM ppcl_s_records" . $where . ' ORDER BY completed_at, record_number LIMIT ' . (PPCL_INS_MONTH_CAP + 1));
    $st->execute($args);
    $recs = $st->fetchAll(PDO::FETCH_ASSOC);
    $capped = count($recs) > PPCL_INS_MONTH_CAP;
    if ($capped) { array_pop($recs); }

    /* the day's records per product and per configuration */
    $byProd = [];
    $byProc = [];
    $daysChecked = [];
    $daysFail = [];
    $unplaced = 0;
    $counted = 0;
    foreach ($recs as $r) {
        $day = substr((string)$r['completed_at'], 0, 10);
        if (ppcl_ins_day($day) === '' || strncmp($day, $month['ym'], 7) !== 0) { continue; }
        $counted++;
        ppcl_ins_tree_add($tree, $r);
        $one = ['fails' => ppcl_ins_fail_count($r['sts'] ?? null, (string)($r['overall_status'] ?? '')),
                'shift' => trim((string)($r['shift'] ?? '')), 'pdn' => trim((string)($r['pdn'] ?? '')), 'pcn' => trim((string)($r['pcn'] ?? ''))];
        $daysChecked[$day] = true;
        if ($one['fails'] > 0) { $daysFail[$day] = true; }
        $pd = (string)($r['pd'] ?? '');
        $pc = (string)($r['pc'] ?? '');
        if ($pd === '') { $unplaced++; continue; }
        $byProd[$pd][$day][] = $one;
        if ($pc !== '') { $byProc[$pc][$day][] = $one; }
    }

    $days = [];
    for ($d = 1; $d <= $month['days']; $d++) {
        $day = sprintf('%s-%02d', $month['ym'], $d);
        $ts = (int)strtotime($day . ' 12:00:00');
        $dow = (int)date('w', $ts);
        $days[] = ['day' => $day, 'dom' => $d, 'dow' => $dow, 'weekend' => $dow === 0 || $dow === 6, 'today' => $day === $today, 'future' => $day > $today];
    }

    /* the products in scope, and their configurations */
    $products = array_filter($tree['products'], static fn(array $p): bool => $projectId === '' || $p['project'] === $projectId);
    uasort($products, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));
    $procsOf = [];
    foreach ($tree['processes'] as $pc) {
        if (isset($products[$pc['product']])) { $procsOf[$pc['product']][$pc['id']] = $pc; }
    }

    /* one configuration's cell */
    $procCell = static function (array $pc, array $day) use ($byProc, $today): array {
        $list = $byProc[$pc['id']][$day['day']] ?? [];
        $n = count($list);
        $fails = array_sum(array_column($list, 'fails'));
        $past = $day['day'] < $today;
        $due = $past && ppcl_ins_due_on($pc['schedule'], $day['day']);
        $missing = [];
        $short = 0;
        if ($due && $n > 0 && $pc['schedule'] !== null) {
            $lack = ppcl_ins_lacks($pc['schedule'], array_column($list, 'shift'));
            $missing = $lack['shifts'];
            $short = $lack['short'];
        }
        return ['n' => $n, 'fails' => $fails, 'due' => $due, 'missing' => $missing, 'short' => $short,
                'q' => $list !== [] && $list[0]['pcn'] !== '' ? $list[0]['pcn'] : $pc['name']];
    };
    $state = static function (int $n, int $fails, bool $future, bool $missed): string {
        if ($n === 0) { return $future ? 'future' : ($missed ? 'missed' : 'none'); }
        return $fails === 0 ? 'ok' : ($fails === 1 ? 'fail1' : 'fail2');
    };

    $rows = [];
    $hidden = 0;
    $missedCells = 0;
    $partialCells = 0;
    foreach ($products as $prod) {
        $family = (string)($tree['families'][$prod['family']]['name'] ?? '');
        $project = (string)($tree['projects'][$prod['project']]['name'] ?? '');
        $procs = $procsOf[$prod['id']] ?? [];
        uasort($procs, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));
        $targets = $mode === 'config'
            ? array_map(static fn(array $pc): array => ['kind' => 'config', 'pc' => $pc], array_values($procs))
            : [['kind' => 'product', 'pc' => null]];
        foreach ($targets as $t) {
            $cells = [];
            $active = false;
            foreach ($days as $day) {
                if ($t['kind'] === 'config') {
                    $c = $procCell($t['pc'], $day);
                    $n = $c['n'];
                    $fails = $c['fails'];
                    $missed = $c['due'] && $n === 0;
                    $partial = $n > 0 && ($c['missing'] !== [] || $c['short'] > 0);
                    $what = $c['missing'];
                    $short = $c['short'];
                    $q = $c['q'];
                } else {
                    $list = $byProd[$prod['id']][$day['day']] ?? [];
                    $n = count($list);
                    $fails = array_sum(array_column($list, 'fails'));
                    $anyDue = false;
                    $what = [];
                    $short = 0;
                    foreach ($procs as $pc) {
                        $c = $procCell($pc, $day);
                        if (!$c['due']) { continue; }
                        $anyDue = true;
                        if ($c['n'] === 0 || $c['missing'] !== [] || $c['short'] > 0) { $what[] = $pc['name']; }
                    }
                    $missed = $anyDue && $n === 0;
                    $partial = $n > 0 && $what !== [];
                    $q = $list !== [] && $list[0]['pdn'] !== '' ? $list[0]['pdn'] : $prod['name'];
                }
                $s = $state($n, $fails, $day['future'], $missed);
                if ($n > 0 || $s === 'missed') { $active = true; }
                if ($s === 'missed') { $missedCells++; }
                if ($partial) { $partialCells++; }
                $cells[] = ['day' => $day['day'], 'state' => $s, 'n' => $n, 'fails' => $fails, 'partial' => $partial,
                            'missing' => $s === 'missed' && $t['kind'] === 'config' ? [] : $what, 'short' => $short, 'q' => $q];
            }
            if (!$active && !$showAll) {
                $hidden++;
                continue;
            }
            $pc = $t['pc'];
            $rows[] = [
                'key' => $pc !== null ? $pc['id'] : $prod['id'], 'kind' => $t['kind'], 'product' => $prod['id'], 'process' => $pc !== null ? $pc['id'] : '',
                'label' => $prod['name'], 'sub' => $pc !== null ? $pc['name'] : ($family !== '' && $project !== '' && $projectId === '' ? $family . ' · ' . $project : $family),
                'schedule' => $pc !== null ? $pc['schedule'] : null,
                'scheduled' => $pc !== null ? $pc['schedule'] !== null : count(array_filter($procs, static fn(array $x): bool => $x['schedule'] !== null)) > 0,
                'active' => $active, 'cells' => $cells,
            ];
        }
    }

    $projects = [];
    foreach ($tree['projects'] as $p) { $projects[$p['id']] = ppcl_ins_project_label($p); }
    return [
        'days' => $days, 'rows' => $rows, 'hidden' => $hidden, 'projects' => ppcl_ins_sorted($projects),
        'stats' => ['records' => $counted, 'days_checked' => count($daysChecked), 'days_fail' => count($daysFail),
                    'missed' => $missedCells, 'partial' => $partialCells, 'unplaced' => $unplaced, 'capped' => $capped],
    ];
}

/* ------------------------------------------------------------------------------------------- analytics */

/**
 * The analytics filters from a query string, normalised. A first visit (neither "from" nor "to" in the query)
 * shows the last PPCL_INS_DEFAULT_DAYS days; an empty "from" or "to" sent by the form means no bound.
 *
 * @param array<string,mixed> $get
 * @return array{project:string,family:string,product:string,process:string,set:string,from:string,to:string,type:string,params:list<string>,fresh:bool}
 */
function ppcl_ins_an_filters(array $get, string $today): array
{
    $fresh = !array_key_exists('from', $get) && !array_key_exists('to', $get);
    $from = $fresh ? date('Y-m-d', (int)strtotime($today . ' -' . (PPCL_INS_DEFAULT_DAYS - 1) . ' days')) : ppcl_ins_day($get['from'] ?? null);
    $to = $fresh ? $today : ppcl_ins_day($get['to'] ?? null);
    if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }
    $type = is_string($get['type'] ?? null) && in_array($get['type'], PPCL_INS_TYPES, true) ? (string)$get['type'] : 'number';
    $params = [];
    $raw = $get['p'] ?? [];
    foreach (is_array($raw) ? $raw : [$raw] as $p) {
        $id = ppcl_ins_id($p);
        if ($id !== '' && !in_array($id, $params, true)) { $params[] = $id; }
        if (count($params) >= PPCL_INS_MAX_PARAMS) { break; }
    }
    return [
        'project' => ppcl_ins_id($get['project'] ?? null), 'family' => ppcl_ins_id($get['family'] ?? null),
        'product' => ppcl_ins_id($get['product'] ?? null), 'process' => ppcl_ins_id($get['process'] ?? null),
        'set' => ppcl_ins_id($get['set'] ?? null), 'from' => $from, 'to' => $to, 'type' => $type, 'params' => $params, 'fresh' => $fresh,
    ];
}

/** WHERE fragment of a day range on completed_at (the register's rule). @return array{0:string,1:list<string>} */
function ppcl_ins_range_sql(string $from, string $to): array
{
    $w = '';
    $a = [];
    if ($from !== '') { $w .= ' AND completed_at >= ?'; $a[] = $from; }
    if ($to !== '') { $w .= ' AND completed_at < ?'; $a[] = date('Y-m-d', (int)strtotime($to . ' 12:00:00 +1 day')); }
    return [$w, $a];
}

/**
 * Does a stored parameter result belong on a graph of this type? An explicit type must match; a result without
 * one (studio-era) counts as a number when its value is numeric.
 */
function ppcl_ins_type_match(array $pr, string $type): bool
{
    $t = ppcl_ins_str($pr['type'] ?? null);
    if ($t !== '') { return $t === $type; }
    return $type === 'number' && ppcl_ins_num($pr['value'] ?? null) !== null;
}

/**
 * Everything the analytics page shows: the cascade's options (validated top-down: a family outside the chosen
 * project is dropped with everything below it), the parameters available in the scope, and one series per chosen
 * parameter with its readings oldest first.
 *
 * @param array{project:string,family:string,product:string,process:string,set:string,from:string,to:string,type:string,params:list<string>,fresh:bool} $f
 * @return array{f:array<string,mixed>, options:array<string,array<string,string>>, available:list<array<string,mixed>>,
 *               series:list<array<string,mixed>>, scanned:int, capped:bool}
 */
function ppcl_ins_analytics(PDO $pdo, array $f): array
{
    $tree = ppcl_ins_tree($pdo, true);
    [$dw, $da] = ppcl_ins_range_sql($f['from'], $f['to']);
    $st = $pdo->prepare("SELECT JSON_VALUE(payload_json, '$.hierarchy.projectId') AS pj, MAX(JSON_VALUE(payload_json, '$.hierarchy.projectName')) AS pjn,
                                JSON_VALUE(payload_json, '$.hierarchy.familyId') AS fm, MAX(JSON_VALUE(payload_json, '$.hierarchy.familyName')) AS fmn,
                                product_id AS pd, MAX(JSON_VALUE(payload_json, '$.hierarchy.productName')) AS pdn,
                                process_id AS pc, MAX(JSON_VALUE(payload_json, '$.hierarchy.processName')) AS pcn
                           FROM ppcl_s_records WHERE voided = 0" . $dw . ' GROUP BY pj, fm, pd, pc LIMIT 5000');
    $st->execute($da);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { ppcl_ins_tree_add($tree, $r); }

    /* the cascade, top-down */
    $opt = ['projects' => [], 'families' => [], 'products' => [], 'processes' => [], 'sets' => []];
    foreach ($tree['projects'] as $p) { $opt['projects'][$p['id']] = ppcl_ins_project_label($p); }
    if (!isset($opt['projects'][$f['project']])) { $f['project'] = ''; }
    foreach ($tree['families'] as $fa) {
        if ($f['project'] !== '' && $fa['project'] !== $f['project']) { continue; }
        $pn = (string)($tree['projects'][$fa['project']]['name'] ?? '');
        $opt['families'][$fa['id']] = $f['project'] === '' && $pn !== '' ? $fa['name'] . ' · ' . $pn : $fa['name'];
    }
    if (!isset($opt['families'][$f['family']])) { $f['family'] = ''; }
    foreach ($tree['products'] as $pr) {
        if ($f['family'] !== '' ? $pr['family'] !== $f['family'] : ($f['project'] !== '' && $pr['project'] !== $f['project'])) { continue; }
        $fn = (string)($tree['families'][$pr['family']]['name'] ?? '');
        $opt['products'][$pr['id']] = $f['family'] === '' && $fn !== '' ? $pr['name'] . ' · ' . $fn : $pr['name'];
    }
    if (!isset($opt['products'][$f['product']])) { $f['product'] = ''; }
    foreach ($tree['processes'] as $pc) {
        if ($f['product'] !== '' ? $pc['product'] !== $f['product']
            : ($f['family'] !== '' ? $pc['family'] !== $f['family'] : ($f['project'] !== '' && $pc['project'] !== $f['project']))) { continue; }
        $pn = (string)($tree['products'][$pc['product']]['name'] ?? '');
        $opt['processes'][$pc['id']] = $f['product'] === '' && $pn !== '' ? $pc['name'] . ' · ' . $pn : $pc['name'];
    }
    if (!isset($opt['processes'][$f['process']])) { $f['process'] = ''; }
    foreach ($opt as $k => $list) { $opt[$k] = ppcl_ins_sorted($list); }

    /* the records of the scope, newest first, at most the cap; then oldest first */
    $where = ' WHERE voided = 0' . $dw;
    $args = $da;
    /* product and configuration through their indexed columns (0062); project and family are read from the payload */
    foreach (['project' => "JSON_VALUE(payload_json, '$.hierarchy.projectId')", 'family' => "JSON_VALUE(payload_json, '$.hierarchy.familyId')",
              'product' => 'product_id', 'process' => 'process_id'] as $k => $expr) {
        if ($f[$k] !== '') { $where .= ' AND ' . $expr . ' = ?'; $args[] = $f[$k]; }
    }
    $st = $pdo->prepare("SELECT id, record_number, completed_at, batch_or_lot, production_line_name,
                                JSON_VALUE(payload_json, '$.hierarchy.processName') AS pcn, JSON_EXTRACT(payload_json, '$.parameterResults') AS pr
                           FROM ppcl_s_records" . $where . ' ORDER BY completed_at DESC, record_number DESC LIMIT ' . (PPCL_INS_SCAN_CAP + 1));
    $st->execute($args);
    $recs = $st->fetchAll(PDO::FETCH_ASSOC);
    $capped = count($recs) > PPCL_INS_SCAN_CAP;
    if ($capped) { array_pop($recs); }
    $recs = array_reverse($recs);
    foreach ($recs as $i => $r) {
        $list = json_decode((string)($r['pr'] ?? ''), true);
        $recs[$i]['pr'] = array_values(array_filter(is_array($list) ? $list : [], 'is_array'));
    }

    /* the sets: only within one configuration (a set id is unique only inside its configuration) */
    if ($f['process'] !== '') {
        $sets = $tree['processes'][$f['process']]['sets'] ?? [];
        foreach ($recs as $r) {
            foreach ($r['pr'] as $p) {
                $sid = ppcl_ins_str($p['setId'] ?? null);
                if ($sid !== '' && !isset($sets[$sid])) { $sets[$sid] = ppcl_ins_str($p['setName'] ?? null) !== '' ? ppcl_ins_str($p['setName']) : $sid; }
            }
        }
        $opt['sets'] = ppcl_ins_sorted($sets);
    }
    if (!isset($opt['sets'][$f['set']])) { $f['set'] = ''; }
    $inSet = static fn(array $p): bool => $f['set'] === '' || ppcl_ins_str($p['setId'] ?? null) === '' || ppcl_ins_str($p['setId']) === $f['set'];

    /* the parameters available: configured in the scope, then whatever the records carry */
    $avail = [];
    foreach ($f['process'] !== '' ? [$f['process']] : array_keys($opt['processes']) as $pcId) {
        $pc = $tree['processes'][$pcId] ?? null;
        if ($pc === null) { continue; }
        foreach ($pc['params'] as $p) {
            if ($p['type'] !== $f['type'] || isset($avail[$p['id']]) || ($f['set'] !== '' && $p['setId'] !== $f['set'])) { continue; }
            $avail[$p['id']] = ['id' => $p['id'], 'label' => $p['label'], 'unit' => $p['unit'], 'set' => $p['setName'], 'config' => $pc['name']];
        }
    }
    foreach ($recs as $r) {
        foreach ($r['pr'] as $p) {
            $id = ppcl_ins_str($p['paramId'] ?? null);
            if ($id === '' || isset($avail[$id]) || !ppcl_ins_type_match($p, $f['type']) || !$inSet($p)) { continue; }
            $avail[$id] = ['id' => $id, 'label' => ppcl_ins_str($p['label'] ?? null) !== '' ? ppcl_ins_str($p['label']) : $id,
                           'unit' => ppcl_ins_str($p['unit'] ?? null), 'set' => ppcl_ins_str($p['setName'] ?? null), 'config' => (string)($r['pcn'] ?? '')];
        }
    }
    uasort($avail, static fn(array $a, array $b): int => strnatcasecmp($a['set'] . ' ' . $a['label'], $b['set'] . ' ' . $b['label']) ?: strcmp($a['id'], $b['id']));

    /* the series: the chosen parameters that exist in the scope, in the order chosen */
    $f['params'] = array_values(array_filter($f['params'], static fn(string $id): bool => isset($avail[$id])));
    $numeric = $f['type'] === 'number';
    $series = [];
    foreach ($f['params'] as $i => $pid) {
        $meta = $avail[$pid];
        $points = [];
        foreach ($recs as $r) {
            $ts = strtotime((string)$r['completed_at']);
            if ($ts === false) { continue; }
            foreach ($r['pr'] as $p) {
                if (ppcl_ins_str($p['paramId'] ?? null) !== $pid || !$inSet($p) || !ppcl_ins_type_match($p, $f['type'])) { continue; }
                $value = $p['value'] ?? null;
                $num = ppcl_ins_num($value);
                $status = strtoupper(ppcl_ins_str($p['status'] ?? null));
                $bool = null;
                if ($numeric) {
                    if ($num === null) { break; }
                } elseif ($f['type'] === 'checkbox') {
                    $bool = $value === true || $value === 1 || $value === '1' || (is_string($value) && in_array(strtolower($value), ['true', 'yes', 'on', 'checked'], true));
                } elseif (ppcl_ins_str($value) === '' && !in_array($status, ['PASS', 'FAIL'], true)) {
                    break;   /* an empty optional answer is not a reading */
                }
                $ov = $p['limitOverride'] ?? null;
                $points[] = [
                    'ts' => $ts, 'at' => (string)$r['completed_at'], 'id' => (string)$r['id'], 'no' => (string)$r['record_number'],
                    'batch' => (string)($r['batch_or_lot'] ?? ''), 'line' => (string)($r['production_line_name'] ?? ''), 'config' => (string)($r['pcn'] ?? ''),
                    'value' => $numeric ? $num : null, 'display' => ppcl_ins_str($value), 'bool' => $bool, 'unit' => ppcl_ins_str($p['unit'] ?? null),
                    'min' => ppcl_ins_num($p['min'] ?? null), 'max' => ppcl_ins_num($p['max'] ?? null),
                    'status' => in_array($status, ['PASS', 'FAIL', 'N/A'], true) ? $status : ($status === '' ? 'N/A' : $status),
                    'set' => ppcl_ins_str($p['setName'] ?? null), 'override' => is_array($ov) && !empty($ov['approved']),
                ];
                break;   /* a parameter id is unique within a configuration: one reading per record */
            }
        }
        $vals = array_values(array_filter(array_column($points, 'value'), static fn($v): bool => $v !== null));
        $series[] = [
            'id' => $pid, 'label' => $meta['label'], 'unit' => $meta['unit'], 'set' => $meta['set'],
            'slot' => ($i % PPCL_INS_SLOTS) + 1, 'marker' => $i < PPCL_INS_SLOTS ? 'circle' : 'rectRot',
            'points' => $points,
            'stats' => [
                'n' => count($points),
                'pass' => count(array_filter($points, static fn(array $p): bool => $p['status'] === 'PASS')),
                'fail' => count(array_filter($points, static fn(array $p): bool => $p['status'] === 'FAIL')),
                'override' => count(array_filter($points, static fn(array $p): bool => $p['override'])),
                'min' => $vals !== [] ? min($vals) : null, 'max' => $vals !== [] ? max($vals) : null,
                'mean' => $vals !== [] ? array_sum($vals) / count($vals) : null,
            ],
        ];
    }
    return ['f' => $f, 'options' => $opt, 'available' => array_values($avail), 'series' => $series, 'scanned' => count($recs), 'capped' => $capped];
}

/**
 * The readings of every series in one list, newest first (the value table and the CSV).
 *
 * @param list<array<string,mixed>> $series
 * @return list<array<string,mixed>> each point with 'series' (index), 'label' and 'slot'
 */
function ppcl_ins_flat(array $series): array
{
    $out = [];
    foreach ($series as $i => $s) {
        foreach ($s['points'] as $p) {
            $out[] = $p + ['series' => $i, 'label' => $s['label'], 'slot' => $s['slot'], 'paramId' => $s['id']];
        }
    }
    usort($out, static fn(array $a, array $b): int => [$b['ts'], $b['no'], $a['series']] <=> [$a['ts'], $a['no'], $b['series']]);
    return $out;
}

/* ------------------------------------------------------------------------------------------- CSV */

/** stable English column keys, so a spreadsheet or a script does not change with the reader's language */
function ppcl_ins_csv_header(): array
{
    return ['completedAt', 'recordNumber', 'parameter', 'paramId', 'setName', 'value', 'unit', 'min', 'max', 'status',
            'engineerApproved', 'batchOrLot', 'productionLine', 'configuration'];
}

/**
 * @param array<string,mixed> $p a point of ppcl_ins_flat()
 * @return list<string>
 */
function ppcl_ins_csv_row(array $p): array
{
    $value = $p['bool'] !== null ? ($p['bool'] ? '1' : '0') : (string)$p['display'];
    return [(string)$p['at'], (string)$p['no'], (string)$p['label'], (string)$p['paramId'], (string)$p['set'], $value, (string)$p['unit'],
            $p['min'] !== null ? ppcl_ins_fmt((float)$p['min']) : '', $p['max'] !== null ? ppcl_ins_fmt((float)$p['max']) : '',
            (string)$p['status'], $p['override'] ? '1' : '0', (string)$p['batch'], (string)$p['line'], (string)$p['config']];
}

/**
 * One CSV cell. A cell a spreadsheet would read as a formula (= + - @, a tab or a carriage return first) is
 * prefixed with a single quote - except a plain number such as -5 or +1.5e3, which no spreadsheet runs. Quoted
 * when it holds a separator, a quote or a line break (RFC 4180).
 */
function ppcl_ins_csv_cell(string $v): string
{
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && preg_match('/^[-+]?\d+(\.\d+)?([eE][-+]?\d+)?$/', $v) !== 1) {
        $v = "'" . $v;
    }
    if (strpbrk($v, ",\"\r\n") !== false) {
        $v = '"' . str_replace('"', '""', $v) . '"';
    }
    return $v;
}

/** @param list<string> $cells */
function ppcl_ins_csv_line(array $cells): string
{
    return implode(',', array_map('ppcl_ins_csv_cell', $cells)) . "\r\n";
}

/* ------------------------------------------------------------------------------------------- the landing */

/** Records registered on a day (the register's day rule, voided left out), or null when it cannot be counted. */
function ppcl_ins_count_day(PDO $pdo, string $day, bool $failOnly): ?int
{
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_records WHERE voided = 0 AND completed_at >= ? AND completed_at < ?'
                          . ($failOnly ? " AND overall_status = 'FAIL'" : ''));
        $st->execute([$day, date('Y-m-d', (int)strtotime($day . ' 12:00:00 +1 day'))]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('ppcl landing: count of ' . ($failOnly ? 'FAILs' : 'records') . ' of ' . $day . ': ' . $e->getMessage());
        return null;
    }
}

/** This person's unfinished checklists (ppcl_s_drafts.user_id), or null when there is no such column or it fails. */
function ppcl_ins_count_drafts(PDO $pdo, int $userId): ?int
{
    try {
        if (!$pdo->query("SHOW COLUMNS FROM ppcl_s_drafts LIKE 'user_id'")->fetch()) { return null; }
        $st = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_drafts WHERE user_id = ?');
        $st->execute([$userId]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('ppcl landing: drafts: ' . $e->getMessage());
        return null;
    }
}
