<?php
/**
 * PPCL - the registration limit (OP-12 decision 6, David 2026-10-14; migration 0064).
 *
 *   "The configuration's check schedule (migration 0059, used by Coverage) times an allowance the owner sets per
 *    configuration. A registration over that rate is ACCEPTED BUT FLAGGED ... Applies to people and devices alike.
 *    If a configuration has no schedule, no limit applies."
 *
 * The rate is read the way Coverage reads the schedule (header of inc/ppcl_params.php): per configuration and
 * calendar day, over all its lines -
 *   daily  1 registration a day;   shift  one per named shift;   hours  ceil(24 / hours).
 * The limit of a day is expected x rate_allowance (ppcl_s_processes, 1..10, default 2). The day is the day the
 * record is completed (as Coverage counts it), the count is the configuration's records of that day that are not
 * voided, this one included. The schedule's "days" say when a check is DUE, not when one is allowed: on any day the
 * same daily rate is the limit (a Saturday overtime check is not flagged just for being on a Saturday).
 *
 * A flagged record carries payload "overRate" {flagged: true, count, expected, allowance, limit, day, mode}; the
 * database copies the flag into ppcl_s_records.over_rate (0064, indexed) for the register's filter. A record within
 * the limit carries no "overRate" at all. ppcl_rate_check() runs inside the registering transaction after the record
 * counter row is locked, so registrations are serialised and the count is exact.
 *
 * The register's list with the "over the expected rate" filter (_ppcl/records.php): ppcl_records_where() of
 * inc/ppcl_records.php plus "over_rate = 1" - see ppcl_rate_records_*.
 *
 * Pure functions: PDO and arguments in, arrays out.
 */
require_once __DIR__ . '/ppcl_core.php';
require_once __DIR__ . '/ppcl_params.php';
require_once __DIR__ . '/ppcl_records.php';

/** Registrations a schedule expects per day, or null when it expects none (no schedule). */
function ppcl_rate_expected(?array $sched): ?int
{
    if ($sched === null) { return null; }
    return match ((string)$sched['mode']) {
        'daily' => 1,
        'shift' => count($sched['shifts']) > 0 ? count(array_unique(array_map('mb_strtolower', $sched['shifts']))) : 1,
        'hours' => (int)ceil(24 / max(1, (int)($sched['hours'] ?? 8))),
        default => null,
    };
}

/**
 * The check of one registration. Null when the configuration has no schedule or the registration is within its
 * limit; otherwise the record's "overRate".
 * @param mixed $scheduleRaw ppcl_s_processes.schedule_json (raw or decoded)
 * @return array{flagged:bool, count:int, expected:int, allowance:float, limit:float, day:string, mode:string}|null
 */
function ppcl_rate_check(PDO $pdo, string $processId, mixed $scheduleRaw, mixed $allowanceRaw, int $completedTs): ?array
{
    $sched = ppcl_schedule_from_json($scheduleRaw);
    $expected = ppcl_rate_expected($sched);
    if ($sched === null || $expected === null || $expected < 1) { return null; }
    $allowance = ppcl_rate_allowance_of($allowanceRaw);
    $day = date('Y-m-d', $completedTs);
    $next = date('Y-m-d', (int)strtotime($day . ' +1 day'));
    $st = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_records WHERE process_id = ? AND voided = 0 AND completed_at >= ? AND completed_at < ?');
    $st->execute([$processId, $day, $next]);
    $count = (int)$st->fetchColumn() + 1;   /* this registration */
    $limit = round($expected * $allowance, 2);
    if ($count <= $limit + 1e-9) { return null; }
    return ['flagged' => true, 'count' => $count, 'expected' => $expected, 'allowance' => $allowance, 'limit' => $limit,
            'day' => $day, 'mode' => (string)$sched['mode']];
}

/** A record's flag, or null - for the pages (a payload written by hand may hold anything). @return array<string,mixed>|null */
function ppcl_rate_of_record(array $rec): ?array
{
    $o = $rec['overRate'] ?? null;
    return is_array($o) && ($o['flagged'] ?? null) === true ? $o : null;
}

/** "2", "1.5" - an allowance or a limit as a person reads it. */
function ppcl_rate_num(mixed $v): string
{
    if (!is_numeric($v)) { return '—'; }
    $s = rtrim(rtrim(sprintf('%.2F', (float)$v), '0'), '.');
    return $s === '' ? '0' : $s;
}

/* ------------------------------------------------------------------ the register's filter (_ppcl/records.php) */

/** Does ppcl_s_records have over_rate (0064)? */
function ppcl_rate_has_column(PDO $pdo): bool
{
    static $has = null;
    if ($has === null) {
        try { $has = (bool)$pdo->query("SHOW COLUMNS FROM ppcl_s_records LIKE 'over_rate'")->fetch(); }
        catch (Throwable $e) { $has = false; }
    }
    return $has;
}

/**
 * The register's WHERE with "over the expected rate only".
 * @param array{q:string,status:string,line:string,from:string,to:string,voided:bool,process?:string,product?:string} $f
 * @return array{0:string,1:list<string>}
 */
function ppcl_rate_where(array $f): array
{
    [$w, $a] = ppcl_records_where($f);
    return [($w === '' ? ' WHERE ' : $w . ' AND ') . 'over_rate = 1', $a];
}

/** @param array{q:string,status:string,line:string,from:string,to:string,voided:bool,process?:string,product?:string} $f */
function ppcl_rate_records_count(PDO $pdo, array $f): int
{
    [$w, $a] = ppcl_rate_where($f);
    $st = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_records' . $w);
    $st->execute($a);
    return (int)$st->fetchColumn();
}

/**
 * One page of the flagged records, in the shape ppcl_records_list() returns (the same columns, newest first).
 * @param array{q:string,status:string,line:string,from:string,to:string,voided:bool,process?:string,product?:string} $f
 * @return list<array<string,mixed>>
 */
function ppcl_rate_records_list(PDO $pdo, array $f, string $limitClause): array
{
    [$w, $a] = ppcl_rate_where($f);
    $st = $pdo->prepare("SELECT id, record_number, overall_status, production_line_id, production_line_name, batch_or_lot, filled_by,
                                completed_at, voided,
                                JSON_VALUE(payload_json, '$.productionLineCode') AS line_code,
                                JSON_VALUE(payload_json, '$.hierarchy.buildingName') AS building_name,
                                JSON_VALUE(payload_json, '$.hierarchy.projectName') AS project_name,
                                JSON_VALUE(payload_json, '$.hierarchy.familyName') AS family_name,
                                JSON_VALUE(payload_json, '$.hierarchy.productName') AS product_name,
                                JSON_VALUE(payload_json, '$.hierarchy.processName') AS process_name,
                                JSON_LENGTH(payload_json, '$.setResults') AS set_len,
                                JSON_VALUE(payload_json, '$.setCount') AS set_count,
                                JSON_LENGTH(payload_json, '$.parameterResults') AS param_count
                           FROM ppcl_s_records" . $w . ' ORDER BY completed_at DESC, record_number DESC' . $limitClause);
    $st->execute($a);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The ids an export of the flagged records covers, newest first, at most $cap.
 * @param array{q:string,status:string,line:string,from:string,to:string,voided:bool,process?:string,product?:string} $f
 * @return list<string>
 */
function ppcl_rate_export_ids(PDO $pdo, array $f, int $cap): array
{
    [$w, $a] = ppcl_rate_where($f);
    $st = $pdo->prepare('SELECT id FROM ppcl_s_records' . $w . ' ORDER BY completed_at DESC, record_number DESC LIMIT ' . max(1, $cap));
    $st->execute($a);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Which of these records are flagged (a page of the register).
 * @param list<string> $ids
 * @return array<string,true>
 */
function ppcl_rate_flagged_ids(PDO $pdo, array $ids): array
{
    if ($ids === [] || !ppcl_rate_has_column($pdo)) { return []; }
    $st = $pdo->prepare('SELECT id FROM ppcl_s_records WHERE over_rate = 1 AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute(array_values($ids));
    return array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
}
