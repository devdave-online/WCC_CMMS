<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * Process Parameters (PPCL) - the register of registered checklists (rebuild of 2026-10-13): the filtered list,
 * one record read for display, the server-side exports, and the two writes a register allows - void (with a
 * reason, the record stays) and the permanent removal of a record that is already void.
 *
 * Pure functions: PDO and arguments in, arrays / ok-error results out. No echo, no exit, no headers - the pages
 * _ppcl/records.php and _ppcl/record.php stay thin. api/ppcl/records.php is the contract for API clients; since
 * OP-53 (David, 2026-10-14) its PATCH void calls ppcl_records_void() itself, so the rules are one: ppcl.records.void,
 * a reason of 5-500 characters, who voided stored, and a void record is never voided again (the PATCH used to
 * overwrite the first reason and time, store nobody, and audit and announce the void a second time).
 *
 * The void history (OP-53): a void never changes, but a reason given later - a second void through the API, or the
 * record page's "add a note" - is kept as a NOTE in ppcl_s_record_void_notes (migration 0065), "added later by <name>
 * at <server time>", audited as record.void_note. ppcl_record_void_notes() reads them for the record page and the
 * exports; the notes go with the record (foreign key, ON DELETE CASCADE).
 *
 * Attachments (OP-17, 2026-10-14): a record's attachments (module_attachments, written only by api/ppcl/attachments.php)
 * are listed on the record page and removed with the record - rows in its transaction, files after the commit. The
 * helpers here are shared with inc/ppcl_data.php, whose deletes remove them too.
 */
require_once __DIR__ . '/ppcl_core.php';

/** an export holds at most this many records, newest first */
const PPCL_RECORDS_EXPORT_CAP = 5000;
/** an Excel export is built in memory (inc/xlsx.php): it stops at a record boundary past this many parameter rows */
const PPCL_RECORDS_XLSX_ROW_CAP = 40000;
const PPCL_RECORDS_VOID_MIN = 5;
const PPCL_RECORDS_VOID_MAX = 500;
const PPCL_RECORDS_STATUSES = ['PASS', 'FAIL', 'N/A'];
/**
 * The entity type under which a device attaches a file to a record (api/ppcl/attachments.php stores it in this case
 * and refuses it for a record that does not exist); entity_id is the record's id.
 */
const PPCL_RECORD_ATT_TYPE = 'record';

/** a signature is shown as an image only when it IS one: a base64 PNG or JPEG data URL, nothing else (G12) */
const PPCL_SIGNATURE_SRC = '/^data:image\/(png|jpeg);base64,[A-Za-z0-9+\/=]++$/';

/* ------------------------------------------------------------------ filters and the list */

/**
 * The register's filters from a query string, normalised: unknown values become "no filter".
 *
 * @param array<string,mixed> $get
 * @return array{q:string,status:string,line:string,from:string,to:string,voided:bool,process:string,product:string}
 */
function ppcl_records_filters(array $get, string $q): array
{
    $date = static function ($v): string {
        $v = is_string($v) ? trim($v) : '';
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return '';
        }
        return $v;
    };
    $status = is_string($get['status'] ?? null) ? strtoupper(trim((string)$get['status'])) : '';
    $line = is_string($get['line'] ?? null) ? trim((string)$get['line']) : '';
    /* an exact configuration or product (Coverage links to one cell): ids as the hierarchy stores them */
    $id = static fn($v): string => (is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) === 1) ? $v : '';
    return [
        'q'      => $q,
        'status' => in_array($status, PPCL_RECORDS_STATUSES, true) ? $status : '',
        'line'   => strlen($line) <= 64 ? $line : '',
        'from'   => $date($get['from'] ?? null),
        'to'     => $date($get['to'] ?? null),
        'voided' => !empty($get['voided']),
        'process' => $id($get['process'] ?? null),
        'product' => $id($get['product'] ?? null),
    ];
}

/**
 * WHERE clause for the filters. The dates compare the calendar day written in completed_at (an ISO string, as
 * api/ppcl/records.php compares it): from <= day < to + 1, so a stamp with seconds, milliseconds or an offset on
 * the last day is still inside. The search reads the stored columns and the configuration path inside the payload
 * - never the raw payload, whose base64 signature would match almost any short term.
 *
 * @param array{q:string,status:string,line:string,from:string,to:string,voided:bool,process?:string,product?:string} $f
 * @return array{0:string,1:list<string>}
 */
function ppcl_records_where(array $f): array
{
    $w = [];
    $a = [];
    if (!$f['voided']) { $w[] = 'voided = 0'; }
    if ($f['status'] !== '') { $w[] = 'overall_status = ?'; $a[] = $f['status']; }
    if ($f['line'] !== '') { $w[] = 'production_line_id = ?'; $a[] = $f['line']; }
    /* process_id / product_id: payload hierarchy.processId / productId, computed and indexed by the database (0062) */
    if (($f['process'] ?? '') !== '') { $w[] = 'process_id = ?'; $a[] = $f['process']; }
    if (($f['product'] ?? '') !== '') { $w[] = 'product_id = ?'; $a[] = $f['product']; }
    if ($f['from'] !== '') { $w[] = 'completed_at >= ?'; $a[] = $f['from']; }
    if ($f['to'] !== '') { $w[] = 'completed_at < ?'; $a[] = date('Y-m-d', (int)strtotime($f['to'] . ' +1 day')); }
    if ($f['q'] !== '') {
        $like = '%' . addcslashes($f['q'], '%_\\') . '%';
        $w[] = "(record_number LIKE ? OR batch_or_lot LIKE ? OR production_line_name LIKE ? OR filled_by LIKE ?"
             . " OR JSON_VALUE(payload_json, '$.productionLineCode') LIKE ?"
             . " OR CONCAT_WS(' ', JSON_VALUE(payload_json, '$.hierarchy.buildingName'), JSON_VALUE(payload_json, '$.hierarchy.projectName'),"
             . " JSON_VALUE(payload_json, '$.hierarchy.familyName'), JSON_VALUE(payload_json, '$.hierarchy.productName'),"
             . " JSON_VALUE(payload_json, '$.hierarchy.processName')) LIKE ?)";
        array_push($a, $like, $like, $like, $like, $like, $like);
    }
    return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $a];
}

/** @param array{q:string,status:string,line:string,from:string,to:string,voided:bool} $f */
function ppcl_records_count(PDO $pdo, array $f): int
{
    [$w, $a] = ppcl_records_where($f);
    $st = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_records' . $w);
    $st->execute($a);
    return (int)$st->fetchColumn();
}

/**
 * One page of the register, newest first. The payload is not fetched (it carries the signature images): the few
 * values the list shows are read out of it by the database.
 *
 * @param array{q:string,status:string,line:string,from:string,to:string,voided:bool,process?:string,product?:string} $f
 * @return list<array<string,mixed>>
 */
function ppcl_records_list(PDO $pdo, array $f, string $limitClause): array
{
    [$w, $a] = ppcl_records_where($f);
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

/** Number of parameter sets a list row reports: the sets stored, else the count the record states, else 1. */
function ppcl_records_row_sets(array $row): int
{
    if (is_numeric($row['set_len'] ?? null) && (int)$row['set_len'] > 0) { return (int)$row['set_len']; }
    if (is_numeric($row['set_count'] ?? null) && (int)$row['set_count'] > 0) { return (int)$row['set_count']; }
    return 1;
}

/**
 * The lines the filter offers: every line that has a record (a line deleted since still has its records), named
 * by the configured line when it still exists.
 *
 * @return array<string,string> line id => label
 */
function ppcl_records_lines(PDO $pdo): array
{
    $out = [];
    $st = $pdo->query("SELECT r.production_line_id AS id, MAX(r.production_line_name) AS rec_name, MAX(l.name) AS line_name, MAX(l.code) AS code
                         FROM ppcl_s_records r LEFT JOIN ppcl_s_production_lines l ON l.id = r.production_line_id
                        WHERE r.production_line_id IS NOT NULL AND r.production_line_id <> ''
                        GROUP BY r.production_line_id");
    foreach ($st ? $st->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
        $name = (string)($r['line_name'] ?? '') !== '' ? (string)$r['line_name'] : (string)($r['rec_name'] ?? '');
        $label = $name !== '' ? $name : (string)$r['id'];
        if ((string)($r['code'] ?? '') !== '') { $label .= ' (' . (string)$r['code'] . ')'; }
        $out[(string)$r['id']] = $label;
    }
    asort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
}

/* ------------------------------------------------------------------ one record */

/**
 * A record with its decoded payload, or null. The column `voided` is the state (the API sets both); the payload
 * is what was registered.
 *
 * @return array{row:array<string,mixed>,rec:array<string,mixed>,voided:bool}|null
 */
function ppcl_record_get(PDO $pdo, string $id): ?array
{
    if ($id === '' || strlen($id) > 64) { return null; }
    $st = $pdo->prepare('SELECT * FROM ppcl_s_records WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { return null; }
    $rec = ppcl_jdec($row['payload_json'] ?? null, []);
    unset($row['payload_json']);
    return ['row' => $row, 'rec' => is_array($rec) ? $rec : [], 'voided' => (int)$row['voided'] === 1 || !empty($rec['voided'])];
}

/** A payload value as display text: scalars as written, anything else (a hand-built list or object) as nothing. */
function ppcl_rec_str(mixed $v): string
{
    if (is_string($v)) { return $v; }
    if (is_int($v) || is_float($v)) { return (string)$v; }
    if (is_bool($v)) { return $v ? 'true' : 'false'; }
    return '';
}

/** building › project › family › product › configuration, from the record's hierarchy */
function ppcl_record_path(array $h, string $sep = ' › '): string
{
    $parts = [];
    foreach (['buildingName', 'projectName', 'familyName', 'productName', 'processName'] as $k) {
        $s = trim(ppcl_rec_str($h[$k] ?? null));
        if ($s !== '') { $parts[] = $s; }
    }
    return implode($sep, $parts);
}

/** the list row's path, from the columns ppcl_records_list() extracted */
function ppcl_records_row_path(array $row): string
{
    return ppcl_record_path(['buildingName' => $row['building_name'] ?? '', 'projectName' => $row['project_name'] ?? '',
        'familyName' => $row['family_name'] ?? '', 'productName' => $row['product_name'] ?? '', 'processName' => $row['process_name'] ?? '']);
}

/**
 * A parameter's value as text: a check as yes/no (the caller translates), a list of samples joined, a number or
 * text as written.
 *
 * @return array{text:string,bool:?bool,samples:string}
 */
function ppcl_record_value(array $p): array
{
    $v = $p['value'] ?? null;
    $samples = '';
    if (isset($p['samples']) && is_array($p['samples'])) {
        $s = array_filter(array_map('ppcl_rec_str', $p['samples']), static fn($x) => $x !== '');
        $samples = implode(' | ', $s);
    }
    if (($p['type'] ?? '') === 'checkbox') {
        $on = $v === true || $v === 1 || $v === '1' || (is_string($v) && in_array(strtolower($v), ['true', 'yes', 'on', 'checked'], true));
        return ['text' => '', 'bool' => $on, 'samples' => $samples];
    }
    return ['text' => ppcl_rec_str($v), 'bool' => null, 'samples' => $samples];
}

/** "min – max", "≥ min", "≤ max" or "" */
function ppcl_record_limits(array $p): string
{
    $min = ppcl_rec_str($p['min'] ?? null);
    $max = ppcl_rec_str($p['max'] ?? null);
    if ($min !== '' && $max !== '') { return $min . ' – ' . $max; }
    if ($min !== '') { return '≥ ' . $min; }
    if ($max !== '') { return '≤ ' . $max; }
    return '';
}

/** @return list<array<string,mixed>> the record's parameter results (the server-verified list), arrays only */
function ppcl_record_params(array $rec): array
{
    $out = [];
    foreach ((isset($rec['parameterResults']) && is_array($rec['parameterResults']) ? $rec['parameterResults'] : []) as $p) {
        if (is_array($p)) { $out[] = $p; }
    }
    return $out;
}

/**
 * The record's parameters grouped by parameter set, in the order the sets were signed.
 *
 * The parameters shown are the record's top-level parameterResults - the list api/ppcl/records.php checked and
 * stamped (verifiedByServer); the copies inside setResults were never checked, so they give only each set's
 * name, status, time, signer and signature. A parameter belongs to the set whose setId it carries when every set
 * has its own id; otherwise the list is cut in the order it was built (the studio concatenated the sets'
 * parameters), and whatever is left over is shown last.
 *
 * @return list<array{set:?array<string,mixed>,params:list<array<string,mixed>>}>
 */
function ppcl_record_groups(array $rec): array
{
    $params = ppcl_record_params($rec);
    $sets = [];
    foreach ((isset($rec['setResults']) && is_array($rec['setResults']) ? $rec['setResults'] : []) as $s) {
        if (is_array($s)) { $sets[] = $s; }
    }
    if ($sets === []) { return [['set' => null, 'params' => $params]]; }

    $ids = array_map(static fn(array $s): string => ppcl_rec_str($s['setId'] ?? null), $sets);
    $byId = !in_array('', $ids, true) && count(array_unique($ids)) === count($ids);
    if ($byId) {
        foreach ($params as $p) {
            if (!in_array(ppcl_rec_str($p['setId'] ?? null), $ids, true)) { $byId = false; break; }
        }
    }
    $groups = [];
    if ($byId) {
        foreach ($sets as $i => $s) {
            $groups[] = ['set' => $s, 'params' => array_values(array_filter($params, static fn(array $p): bool => ppcl_rec_str($p['setId'] ?? null) === $ids[$i]))];
        }
        return $groups;
    }
    $at = 0;
    foreach ($sets as $s) {
        $n = isset($s['parameterResults']) && is_array($s['parameterResults']) ? count($s['parameterResults']) : 0;
        $groups[] = ['set' => $s, 'params' => array_slice($params, $at, $n)];
        $at += $n;
    }
    if ($at < count($params)) { $groups[] = ['set' => null, 'params' => array_slice($params, $at)]; }
    return $groups;
}

/** @return list<array<string,mixed>> the parameters an engineer approved outside their limits */
function ppcl_record_overrides(array $rec): array
{
    return array_values(array_filter(ppcl_record_params($rec), static fn(array $p): bool => ppcl_record_override($p) !== null));
}

/** the parameter's approved limit override, or null */
function ppcl_record_override(array $p): ?array
{
    $ov = $p['limitOverride'] ?? null;
    return is_array($ov) && !empty($ov['approved']) ? $ov : null;
}

/**
 * X-10 Q13: the earlier rejections of an approved value as one line - "Engineer 002 (engineer002), 2026-10-28T13:36:00+02:00: reason",
 * several joined by " | " - for the export; '' when there was none.
 */
function ppcl_record_rejections_text(array $ov): string
{
    $out = [];
    foreach ((array)($ov['earlierRejections'] ?? []) as $r) {
        if (!is_array($r)) { continue; }
        $name = trim((string)($r['byName'] ?? ''));
        $user = trim((string)($r['byUsername'] ?? ''));
        $out[] = ($name !== '' ? $name : $user) . ($user !== '' && $user !== $name ? ' (' . $user . ')' : '')
               . ', ' . (string)($r['at'] ?? '') . ': ' . (string)($r['reason'] ?? '');
    }
    return implode(' | ', $out);
}

/** an override stands only with the server's check of the engineer's approval (api/ppcl/records.php, 2026-10-13) */
function ppcl_record_override_verified(array $ov): bool
{
    return ($ov['verifiedByServer'] ?? null) === true;
}

/** "Display Name (username)" or what of it exists */
function ppcl_record_person(string $display, string $username): string
{
    $display = trim($display);
    $username = trim($username);
    if ($display !== '' && $username !== '' && $display !== $username) { return $display . ' (' . $username . ')'; }
    return $display !== '' ? $display : $username;
}

/** The account that registered the record, named from People & Competence when it still exists. */
function ppcl_record_registered_by(PDO $pdo, array $rec): string
{
    $uname = ppcl_rec_str($rec['registeredByUsername'] ?? null);
    $uid = ppcl_rec_str($rec['registeredByUserId'] ?? null);
    if ($uid !== '' && ctype_digit($uid)) {
        $st = $pdo->prepare('SELECT username, full_name FROM users WHERE user_id = ?');
        $st->execute([(int)$uid]);
        if ($u = $st->fetch(PDO::FETCH_ASSOC)) {
            return ppcl_record_person((string)($u['full_name'] ?? ''), (string)$u['username']);
        }
    }
    return $uname;
}

/**
 * When, by whom and why a record was voided. The payload carries the time and reason; who voided it is in the
 * payload for voids made here (and through the API since OP-53, 2026-10-14), and in the module's audit trail for
 * voids the API made before.
 *
 * @return array{at:string,by:string,reason:string}
 */
function ppcl_record_void_info(PDO $pdo, string $id, array $rec): array
{
    $by = ppcl_record_person(ppcl_rec_str($rec['voidedByDisplayName'] ?? null), ppcl_rec_str($rec['voidedByUsername'] ?? null));
    $at = ppcl_rec_str($rec['voidedAt'] ?? null);
    if ($by === '' || $at === '') {
        $st = $pdo->prepare("SELECT username, display_name, created_at FROM audit_log
                              WHERE module = 'ppcl' AND action = 'record.void' AND entity_id = ? ORDER BY log_id DESC LIMIT 1");
        $st->execute([$id]);
        if ($a = $st->fetch(PDO::FETCH_ASSOC)) {
            if ($by === '') { $by = ppcl_record_person((string)($a['display_name'] ?? ''), (string)($a['username'] ?? '')); }
            if ($at === '') { $at = (string)$a['created_at']; }
        }
    }
    return ['at' => $at, 'by' => $by, 'reason' => ppcl_rec_str($rec['voidReason'] ?? null)];
}

/**
 * The signature as an image source, or null when it is not a base64 PNG/JPEG data URL. It reaches the page from
 * payload_json, stored as the client sent it - so the src is CHECKED, not merely escaped.
 */
function ppcl_signature_src(mixed $sig): ?string
{
    if (!is_string($sig)) { return null; }
    $s = trim($sig);
    return preg_match(PPCL_SIGNATURE_SRC, $s) === 1 ? $s : null;
}

/* ------------------------------------------------------------------ void and delete */

/**
 * Voiding needs ppcl.records.void (David, 2026-10-14; Supervisor and Admin by default, granted or removed per account
 * in People & Competence) - here, on the record page and in api/ppcl/records.php PATCH alike. It was ppcl.execute or
 * ppcl.override.approve, so every operator could void any record.
 */
function ppcl_records_may_void(?array $actor): bool
{
    return ppcl_user_has_perm($actor, 'ppcl.records.void');
}

/** a permanent removal is data administration (api/ppcl/records.php DELETE, 0058): ppcl.data */
function ppcl_records_may_delete(?array $actor): bool
{
    return ppcl_user_has_perm($actor, 'ppcl.data');
}

/**
 * A void reason (or a void note) as stored: white space folded to single spaces, 5-500 characters.
 *
 * @return array{ok:bool,reason:string,error:string}
 */
function ppcl_records_void_reason(string $reason): array
{
    $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
    if (mb_strlen($reason) < PPCL_RECORDS_VOID_MIN) {
        return ['ok' => false, 'reason' => '', 'error' => __('ppcl.records.err_reason_short', ['n' => PPCL_RECORDS_VOID_MIN])];
    }
    if (mb_strlen($reason) > PPCL_RECORDS_VOID_MAX) {
        return ['ok' => false, 'reason' => '', 'error' => __('ppcl.records.err_reason_long', ['n' => PPCL_RECORDS_VOID_MAX])];
    }
    return ['ok' => true, 'reason' => $reason, 'error' => ''];
}

/**
 * Void a record: it stays in the register, marked void with the reason, who and when; a PASS becomes a FAIL.
 * Audited (record.void) and announced (record.voided) - by the record page and api/ppcl/records.php PATCH alike.
 *
 * `code` says why a void was refused, for a caller that answers differently per reason (the API): perm, reason,
 * not_found, already_void. A record already void is not changed - the API then keeps the reason as a void note
 * (ppcl_records_add_void_note()); the page says so.
 *
 * @return array{ok:bool,error:string,number:string,code:string}
 */
function ppcl_records_void(PDO $pdo, ?array $actor, string $id, string $reason): array
{
    $fail = static fn(string $code, string $e): array => ['ok' => false, 'error' => $e, 'number' => '', 'code' => $code];
    if ($actor === null || !ppcl_records_may_void($actor)) { return $fail('perm', __('ppcl.records.err_void_perm')); }
    $v = ppcl_records_void_reason($reason);
    if (!$v['ok']) { return $fail('reason', $v['error']); }
    $reason = $v['reason'];

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT record_number, payload_json, voided FROM ppcl_s_records WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $pdo->rollBack(); return $fail('not_found', __('ppcl.records.err_not_found')); }
        $rec = ppcl_jdec($row['payload_json'] ?? null, []);
        if (!is_array($rec)) { $rec = []; }
        if ((int)$row['voided'] === 1 || !empty($rec['voided'])) { $pdo->rollBack(); return $fail('already_void', __('ppcl.records.err_already_void')); }
        $rec['voided'] = true;
        $rec['voidedAt'] = date('c');
        $rec['voidReason'] = $reason;
        $rec['voidedByUserId'] = (string)($actor['id'] ?? '');
        $rec['voidedByUsername'] = (string)($actor['username'] ?? '');
        $rec['voidedByDisplayName'] = (string)($actor['displayName'] ?? '');
        if (($rec['overallStatus'] ?? '') === 'PASS') { $rec['overallStatus'] = 'FAIL'; }
        $status = ppcl_rec_str($rec['overallStatus'] ?? null);
        $upd = $pdo->prepare('UPDATE ppcl_s_records SET payload_json = ?, overall_status = ?, voided = 1 WHERE id = ? AND voided = 0');
        $upd->execute([ppcl_jenc($rec), $status !== '' ? $status : 'FAIL', $id]);
        if ($upd->rowCount() !== 1) { $pdo->rollBack(); return $fail('already_void', __('ppcl.records.err_already_void')); }
        $number = (string)($row['record_number'] ?? $id);
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
            'action' => 'record.void', 'entityType' => 'record', 'entityId' => $id, 'entityLabel' => $number,
            'summary' => ($actor['username'] ?? 'user') . ' voided ' . $number . ': ' . $reason,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    /* after the commit: a webhook is a network call, and its bookkeeping must not be inside the record's transaction */
    ppcl_dispatch_webhooks($pdo, 'record.voided', ['id' => $id, 'reason' => $reason, 'recordNumber' => $number]);
    return ['ok' => true, 'error' => '', 'number' => $number, 'code' => ''];
}

/* ------------------------------------------------------------------ the void history (OP-53) */

/**
 * One void note as the callers use it: the text, who added it ("Display Name (username)", and the parts) and when
 * (the database clock, Y-m-d H:i:s).
 *
 * @param array<string,mixed> $r a ppcl_s_record_void_notes row
 * @return array{id:int,note:string,by:string,byUsername:string,byName:string,byUserId:string,at:string}
 */
function ppcl_void_note_row(array $r): array
{
    $name = (string)($r['added_by_name'] ?? '');
    $uname = (string)($r['added_by_username'] ?? '');
    return [
        'id' => (int)$r['id'], 'note' => (string)$r['note'],
        'by' => ppcl_record_person($name, $uname), 'byUsername' => $uname, 'byName' => $name, 'byUserId' => (string)($r['added_by'] ?? ''),
        'at' => (string)$r['created_at'],
    ];
}

/** true when $e says the void-notes table does not exist (a database migration 0065 never ran on) */
function ppcl_void_notes_missing(PDOException $e): bool
{
    return $e->getCode() === '42S02' && str_contains($e->getMessage(), 'ppcl_s_record_void_notes');
}

/**
 * The record's void history after the void itself: the notes added later, oldest first. Empty for a record that has
 * none (and on a database without the table, so a page or an export never fails on it).
 *
 * @return list<array{id:int,note:string,by:string,byUsername:string,byName:string,byUserId:string,at:string}>
 */
function ppcl_record_void_notes(PDO $pdo, string $recordId): array
{
    if ($recordId === '' || strlen($recordId) > 64) { return []; }
    try {
        $st = $pdo->prepare('SELECT id, note, added_by, added_by_username, added_by_name, created_at
                               FROM ppcl_s_record_void_notes WHERE record_id = ? ORDER BY id');
        $st->execute([$recordId]);
    } catch (PDOException $e) {
        if (ppcl_void_notes_missing($e)) { return []; }
        throw $e;
    }
    return array_map('ppcl_void_note_row', $st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Add a note to a void record's void history - a reason given after the void (a second void through the API, the
 * record page's "add a note"). The void itself does not change: its reason, time and who stay as they were. Same
 * rules as the void: ppcl.records.void, a reason of 5-500 characters; the record must exist and be void. Stored with
 * who added it and the database's time, audited as record.void_note. No webhook: the catalog has no event for it
 * (record.voided would tell a subscriber the record was voided again, which is what this replaces).
 *
 * `code` on a refusal: perm, reason, not_found, not_void.
 *
 * @return array{ok:bool,error:string,code:string,number:string,note:?array{id:int,note:string,by:string,byUsername:string,byName:string,byUserId:string,at:string}}
 */
function ppcl_records_add_void_note(PDO $pdo, ?array $actor, string $recordId, string $reason): array
{
    $fail = static fn(string $code, string $e): array => ['ok' => false, 'error' => $e, 'code' => $code, 'number' => '', 'note' => null];
    if ($actor === null || !ppcl_records_may_void($actor)) { return $fail('perm', __('ppcl.records.err_void_perm')); }
    $v = ppcl_records_void_reason($reason);
    if (!$v['ok']) { return $fail('reason', $v['error']); }
    $reason = $v['reason'];

    $pdo->beginTransaction();
    try {
        /* the record's row lock: a permanent delete running at the same time waits, then takes the note with it */
        $st = $pdo->prepare('SELECT record_number, payload_json, voided FROM ppcl_s_records WHERE id = ? FOR UPDATE');
        $st->execute([$recordId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $pdo->rollBack(); return $fail('not_found', __('ppcl.records.err_not_found')); }
        $rec = ppcl_jdec($row['payload_json'] ?? null, []);
        if ((int)$row['voided'] !== 1 && !(is_array($rec) && !empty($rec['voided']))) {
            $pdo->rollBack();
            return $fail('not_void', __('ppcl.records.err_note_not_void'));
        }
        unset($rec, $row['payload_json']);
        $number = (string)($row['record_number'] ?? $recordId);
        $pdo->prepare('INSERT INTO ppcl_s_record_void_notes (record_id, note, added_by, added_by_username, added_by_name) VALUES (?, ?, ?, ?, ?)')
            ->execute([$recordId, $reason, (string)($actor['id'] ?? ''), (string)($actor['username'] ?? ''), (string)($actor['displayName'] ?? '')]);
        $noteId = (int)$pdo->lastInsertId();
        $st = $pdo->prepare('SELECT id, note, added_by, added_by_username, added_by_name, created_at FROM ppcl_s_record_void_notes WHERE id = ?');
        $st->execute([$noteId]);
        $note = ppcl_void_note_row((array)$st->fetch(PDO::FETCH_ASSOC));
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
            'action' => 'record.void_note', 'entityType' => 'record', 'entityId' => $recordId, 'entityLabel' => $number,
            'summary' => ($actor['username'] ?? 'user') . ' added a note to the void history of ' . $number . ': ' . $reason,
            'meta' => ['noteId' => $noteId, 'note' => $reason],
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'error' => '', 'code' => '', 'number' => $number, 'note' => $note];
}

/**
 * A void note as one line of text for the exports, in English like the rest of the export (its keys and codes do not
 * change with the reader's language): "added later by <name> at <time>: <note>". The record page shows the same with
 * the reader's translation (ppcl.records.void_note_by).
 */
function ppcl_void_note_text(array $n): string
{
    return 'added later by ' . ((string)($n['by'] ?? '') !== '' ? (string)$n['by'] : '?') . ' at ' . (string)($n['at'] ?? '') . ': ' . (string)($n['note'] ?? '');
}

/**
 * Remove a voided record for good, with its attachments (rows and files). Only a void record, only ppcl.data.
 * Audited (record.delete, naming the attachments removed), announced (record.deleted) as the API does.
 *
 * The attachment rows go in the record's transaction; their files are removed after the commit, so a delete that
 * rolls back has lost nothing. A file that cannot be removed is audited (attachment.file_left).
 *
 * @return array{ok:bool,error:string,number:string}
 */
function ppcl_records_delete(PDO $pdo, ?array $actor, string $id): array
{
    $fail = static fn(string $e): array => ['ok' => false, 'error' => $e, 'number' => ''];
    if ($actor === null || !ppcl_records_may_delete($actor)) { return $fail(__('ppcl.records.err_delete_perm')); }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT record_number, voided FROM ppcl_s_records WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $pdo->rollBack(); return $fail(__('ppcl.records.err_not_found')); }
        if ((int)$row['voided'] !== 1) { $pdo->rollBack(); return $fail(__('ppcl.records.err_not_void')); }
        $number = (string)($row['record_number'] ?? $id);
        $del = $pdo->prepare('DELETE FROM ppcl_s_records WHERE id = ? AND voided = 1');
        $del->execute([$id]);
        if ($del->rowCount() !== 1) { $pdo->rollBack(); return $fail(__('ppcl.records.err_not_void')); }
        $att = ppcl_attachments_take($pdo, 'entity_type = ? AND entity_id = ?', [PPCL_RECORD_ATT_TYPE, $id]);
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
            'action' => 'record.delete', 'entityType' => 'record', 'entityId' => $id, 'entityLabel' => $number,
            'summary' => ($actor['username'] ?? 'user') . ' permanently deleted the voided record ' . $number
                       . ($att !== [] ? ' and its ' . count($att) . ' attachment(s)' : ''),
            'meta' => $att !== [] ? ['attachments' => ppcl_attachments_meta($att)] : null,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    ppcl_attachment_files_remove($pdo, $att, $actor, 'record ' . $number);
    ppcl_dispatch_webhooks($pdo, 'record.deleted', ['id' => $id]);
    return ['ok' => true, 'error' => '', 'number' => $number];
}

/* ------------------------------------------------------------------ attachments (OP-17, 2026-10-14) */

/**
 * A record's attachments, oldest first, for the record page.
 *
 * @return list<array{id:string,filename:string,original_name:?string,mime:?string,size_bytes:int|string,note:?string,uploaded_by:?string,uploaded_by_name:?string,created_at:?string}>
 */
function ppcl_record_attachments(PDO $pdo, string $recordId): array
{
    $st = $pdo->prepare("SELECT id, filename, original_name, mime, size_bytes, note, uploaded_by, uploaded_by_name, created_at
                           FROM module_attachments WHERE module = 'ppcl' AND entity_type = ? AND entity_id = ?
                          ORDER BY created_at, id");
    $st->execute([PPCL_RECORD_ATT_TYPE, $recordId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Where a record page links to an attachment: the API's download, which checks who is asking. */
function ppcl_attachment_url(string $attId): string
{
    return '/api/ppcl/attachments.php?id=' . rawurlencode($attId) . '&download=1';
}

/** A byte count for the record page: [translation key, number]. */
function ppcl_attachment_size(int $bytes): array
{
    if ($bytes >= 1048576) { return ['ppcl.records.att_size_mb', round($bytes / 1048576, 1)]; }
    if ($bytes >= 1024) { return ['ppcl.records.att_size_kb', (int)ceil($bytes / 1024)]; }
    return ['ppcl.records.att_size_b', max(0, $bytes)];
}

/**
 * Delete the PPCL attachment rows matching $cond (an SQL condition of this file's callers, never request data) inside
 * the caller's transaction, and return them - id, stored file name, original name - for the caller to audit and to
 * pass to ppcl_attachment_files_remove() AFTER its commit. Rows are deleted by the ids read, so a row written
 * meanwhile is never deleted without its file being known.
 *
 * @param list<string|int> $args
 * @return list<array{id:string,filename:string,original_name:string}>
 */
function ppcl_attachments_take(PDO $pdo, string $cond, array $args = []): array
{
    try {
        $st = $pdo->prepare("SELECT id, filename, original_name FROM module_attachments WHERE module = 'ppcl' AND (" . $cond . ') FOR UPDATE');
        $st->execute($args);
    } catch (PDOException $e) {
        /* no attachments table at all (a database the module's schema never ran on, a scratch copy of the record
           tables): there is nothing to take. Any other failure - a missing record table included - is the caller's. */
        if ($e->getCode() === '42S02' && str_contains($e->getMessage(), '.module_attachments')) { return []; }
        throw $e;
    }
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = ['id' => (string)$r['id'], 'filename' => (string)$r['filename'], 'original_name' => (string)($r['original_name'] ?? '')];
    }
    foreach (array_chunk(array_column($rows, 'id'), 200) as $chunk) {
        $pdo->prepare("DELETE FROM module_attachments WHERE module = 'ppcl' AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')')
            ->execute($chunk);
    }
    return $rows;
}

/**
 * What an audit row says about removed attachments: their ids and names (at most 50 listed).
 *
 * @param list<array{id:string,filename:string,original_name:string}> $rows
 * @return array{count:int,items:list<array{id:string,name:string}>}
 */
function ppcl_attachments_meta(array $rows): array
{
    $items = [];
    foreach (array_slice($rows, 0, 50) as $r) { $items[] = ['id' => $r['id'], 'name' => $r['original_name'] !== '' ? $r['original_name'] : $r['filename']]; }
    return ['count' => count($rows), 'items' => $items];
}

/**
 * Remove the files of attachment rows already deleted and committed. Only a file name the API itself writes
 * (<id>.<ext>) inside uploads/ppcl/ is touched - never .htaccess, never a path. A file that is there and cannot be
 * removed is audited as attachment.file_left, so it is not lost track of.
 *
 * @param list<array{id:string,filename:string,original_name:string}> $rows
 * @return array{removed:int,left:list<string>}
 */
function ppcl_attachment_files_remove(PDO $pdo, array $rows, ?array $actor, string $context): array
{
    $removed = 0;
    $left = [];
    if ($rows === []) { return ['removed' => 0, 'left' => []]; }
    $dir = ppcl_upload_dir();
    foreach ($rows as $r) {
        $fn = $r['filename'];
        if (preg_match('/^[A-Za-z0-9_-]+\.[a-z0-9]{1,5}$/', $fn) !== 1) { $left[] = $fn; continue; }
        $path = $dir . DIRECTORY_SEPARATOR . $fn;
        if (!is_file($path)) { continue; }
        if (@unlink($path)) { $removed++; } else { $left[] = $fn; }
    }
    if ($left !== []) {
        try {
            ppcl_audit_log($pdo, [
                'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
                'action' => 'attachment.file_left', 'entityType' => 'attachment', 'entityId' => '', 'entityLabel' => $context,
                'summary' => count($left) . ' attachment file(s) of ' . $context . ' could not be removed from uploads/ppcl/',
                'meta' => ['files' => array_slice($left, 0, 50)],
            ]);
        } catch (Throwable $e) {
            error_log('[WCC ppcl] attachment files left after ' . $context . ': ' . implode(', ', $left));
        }
    }
    return ['removed' => $removed, 'left' => $left];
}

/* ------------------------------------------------------------------ exports */

/**
 * The export's columns: one row per parameter result. The studio's 33 columns, plus what a reader of a quality
 * record needs and the studio left out - the void time, who voided it, the reason and the notes added to its void
 * history later (OP-53: one cell, a line per note, "added later by <name> at <time>: <note>"), who registered the
 * record, the special characteristic marker, and whether the server verified an engineer's override. Stable English
 * keys, so a spreadsheet or a script reading the file does not change with the reader's language.
 *
 * @return list<string>
 */
function ppcl_records_export_header(): array
{
    return [
        'recordNumber', 'completedAt', 'startedAt', 'overallStatus', 'voided', 'voidedAt', 'voidedBy', 'voidReason', 'voidNotes',
        'building', 'project', 'family', 'product', 'configuration',
        'productionLine', 'lineCode', 'batchOrLot', 'shift', 'filledBy', 'registeredBy',
        'setName', 'parameter', 'paramType', 'specialCharacteristic', 'value', 'unit', 'min', 'max', 'samples', 'status', 'comment',
        'overrideApproved', 'overrideVerified', 'overrideDirection', 'overrideBy', 'overrideByUsername', 'overrideAt', 'overrideReason',
        'overrideEarlierRejection',
        'reactionNote', 'notes',
    ];
}

/**
 * The ids an export covers: the filtered register, newest first, at most $cap.
 *
 * @param array{q:string,status:string,line:string,from:string,to:string,voided:bool,process?:string,product?:string} $f
 * @return list<string>
 */
function ppcl_records_export_ids(PDO $pdo, array $f, int $cap): array
{
    [$w, $a] = ppcl_records_where($f);
    $st = $pdo->prepare('SELECT id FROM ppcl_s_records' . $w . ' ORDER BY completed_at DESC, record_number DESC LIMIT ' . max(1, $cap));
    $st->execute($a);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The export rows, record by record, in the order of $ids. Payloads are read 100 at a time and their signature
 * images dropped at once, so 5,000 records never sit in memory together. Each yielded item is the list of rows of
 * ONE record (so a caller can stop at a record boundary).
 *
 * @param list<string> $ids
 * @return Generator<int, list<list<string>>>
 */
function ppcl_records_export_records(PDO $pdo, array $ids): Generator
{
    foreach (array_chunk($ids, 100) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare('SELECT id, voided, payload_json FROM ppcl_s_records WHERE id IN (' . $in . ')');
        $st->execute($chunk);
        $byId = [];
        $voidIds = [];
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $rec = ppcl_jdec($r['payload_json'] ?? null, []);
            if (!is_array($rec)) { $rec = []; }
            unset($rec['signature'], $rec['setResults'], $rec['specificationSnapshot']);
            $rec['voided'] = (int)$r['voided'] === 1 || !empty($rec['voided']);
            $byId[(string)$r['id']] = $rec;
            if ($rec['voided']) { $voidIds[] = (string)$r['id']; }
        }
        unset($st);
        $void = ppcl_records_export_void($pdo, $voidIds, $byId);
        foreach ($chunk as $id) {
            if (isset($byId[$id])) { yield ppcl_records_export_rows($byId[$id], $void[$id] ?? []); }
            unset($byId[$id]);
        }
    }
}

/**
 * For the void records of one export chunk: who voided each and when, and its later notes as one cell (a line per
 * note). Who and when come from the payload; a void the API made before OP-53 stored nobody, so the record.void audit
 * row names them (the record page's rule, ppcl_record_void_info()). Two queries per chunk, never one per record.
 *
 * @param list<string> $voidIds
 * @param array<string,array<string,mixed>> $byId the chunk's payloads
 * @return array<string,array{by:string,at:string,notes:string}>
 */
function ppcl_records_export_void(PDO $pdo, array $voidIds, array $byId): array
{
    if ($voidIds === []) { return []; }
    $out = [];
    $needAudit = [];
    foreach ($voidIds as $id) {
        $rec = $byId[$id] ?? [];
        $by = ppcl_record_person(ppcl_rec_str($rec['voidedByDisplayName'] ?? null), ppcl_rec_str($rec['voidedByUsername'] ?? null));
        $out[$id] = ['by' => $by, 'at' => ppcl_rec_str($rec['voidedAt'] ?? null), 'notes' => ''];
        if ($out[$id]['by'] === '' || $out[$id]['at'] === '') { $needAudit[] = $id; }
    }
    if ($needAudit !== []) {
        $st = $pdo->prepare("SELECT entity_id, username, display_name, created_at FROM audit_log
                              WHERE module = 'ppcl' AND action = 'record.void' AND entity_id IN (" . implode(',', array_fill(0, count($needAudit), '?')) . ')
                              ORDER BY log_id');
        $st->execute($needAudit);
        $last = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) { $last[(string)$a['entity_id']] = $a; }   /* the latest void row wins */
        foreach ($last as $id => $a) {
            if ($out[$id]['by'] === '') { $out[$id]['by'] = ppcl_record_person((string)($a['display_name'] ?? ''), (string)($a['username'] ?? '')); }
            if ($out[$id]['at'] === '') { $out[$id]['at'] = (string)$a['created_at']; }
        }
    }
    try {
        $st = $pdo->prepare('SELECT id, record_id, note, added_by, added_by_username, added_by_name, created_at FROM ppcl_s_record_void_notes
                              WHERE record_id IN (' . implode(',', array_fill(0, count($voidIds), '?')) . ') ORDER BY record_id, id');
        $st->execute($voidIds);
        $notes = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n) { $notes[(string)$n['record_id']][] = ppcl_void_note_text(ppcl_void_note_row($n)); }
        foreach ($notes as $id => $lines) { $out[$id]['notes'] = implode("\n", $lines); }
    } catch (PDOException $e) {
        if (!ppcl_void_notes_missing($e)) { throw $e; }
    }
    return $out;
}

/**
 * The rows of one record (one per parameter result; a record with none still gets one row). $void is what
 * ppcl_records_export_void() found for a void record (who, when, the notes); without it the payload's own values
 * are written and the notes cell is empty.
 *
 * @param array{by?:string,at?:string,notes?:string} $void
 * @return list<list<string>>
 */
function ppcl_records_export_rows(array $rec, array $void = []): array
{
    $h = isset($rec['hierarchy']) && is_array($rec['hierarchy']) ? $rec['hierarchy'] : [];
    $s = static fn($v): string => ppcl_rec_str($v);
    $isVoid = !empty($rec['voided']);
    $voidBy = $isVoid ? (string)($void['by'] ?? ppcl_record_person($s($rec['voidedByDisplayName'] ?? null), $s($rec['voidedByUsername'] ?? null))) : '';
    $voidAt = (string)($void['at'] ?? $s($rec['voidedAt'] ?? null));
    $base = [
        $s($rec['recordNumber'] ?? null), $s($rec['timestamp'] ?? null), $s($rec['startedAt'] ?? null), $s($rec['overallStatus'] ?? null),
        $isVoid ? '1' : '0', $voidAt, $voidBy, $s($rec['voidReason'] ?? null), $isVoid ? (string)($void['notes'] ?? '') : '',
        $s($h['buildingName'] ?? null), $s($h['projectName'] ?? null), $s($h['familyName'] ?? null), $s($h['productName'] ?? null), $s($h['processName'] ?? null),
        $s($rec['productionLineName'] ?? null), $s($rec['productionLineCode'] ?? null), $s($rec['batchOrLotNumber'] ?? null), $s($rec['shift'] ?? null),
        $s($rec['filledBy'] ?? null), $s($rec['registeredByUsername'] ?? null),
    ];
    $tail = [$s(($rec['reactionNote'] ?? '') !== '' ? $rec['reactionNote'] : ($rec['correctiveAction'] ?? null)), $s($rec['notes'] ?? null)];
    $params = ppcl_record_params($rec);
    if ($params === []) {
        return [array_merge($base, array_fill(0, 18, ''), $tail)];
    }
    $rows = [];
    foreach ($params as $p) {
        $ov = ppcl_record_override($p);
        $val = ppcl_record_value($p);
        $rows[] = array_merge($base, [
            $s($p['setName'] ?? null), $s($p['label'] ?? null), $s($p['type'] ?? null), !empty($p['isSpecialCharacteristic']) ? '1' : '0',
            $val['bool'] === null ? $val['text'] : ($val['bool'] ? '1' : '0'),
            $s($p['unit'] ?? null), $s($p['min'] ?? null), $s($p['max'] ?? null), $val['samples'], $s($p['status'] ?? null), $s($p['comment'] ?? null),
            $ov ? '1' : '0', $ov && ppcl_record_override_verified($ov) ? '1' : '0', $s($ov['direction'] ?? null),
            $s($ov['approvedByDisplayName'] ?? null), $s($ov['approvedByUsername'] ?? null), $s($ov['approvedAt'] ?? null), $s($ov['reason'] ?? null),
            $ov ? ppcl_record_rejections_text($ov) : '',
        ], $tail);
    }
    return $rows;
}

/**
 * One CSV cell. A cell a spreadsheet would read as a formula (= + - @, a tab or a carriage return first) is
 * prefixed with a single quote - except a plain number such as -5, which no spreadsheet runs. Quoted when it
 * holds a separator, a quote or a line break (RFC 4180).
 */
function ppcl_csv_cell(string $v): string
{
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !preg_match('/^[-+]?\d+(\.\d+)?([eE][-+]?\d+)?$/', $v)) {
        $v = "'" . $v;
    }
    if (strpbrk($v, ",\"\r\n") !== false) {
        $v = '"' . str_replace('"', '""', $v) . '"';
    }
    return $v;
}

/** @param list<string> $cells */
function ppcl_csv_line(array $cells): string
{
    return implode(',', array_map('ppcl_csv_cell', $cells)) . "\r\n";
}

/**
 * One export row for the .xlsx writer: the value, limits of a number parameter as numbers, the rest as text
 * (an .xlsx cell written as inline text is never evaluated as a formula).
 *
 * @param list<string> $row
 * @return list<string|int|float>
 */
function ppcl_records_xlsx_row(array $row): array
{
    static $numCols = null;
    if ($numCols === null) {
        $hdr = ppcl_records_export_header();
        $numCols = [array_search('value', $hdr, true), array_search('min', $hdr, true), array_search('max', $hdr, true)];
        $numCols[] = array_search('paramType', $hdr, true);
    }
    [$cValue, $cMin, $cMax, $cType] = $numCols;
    if (($row[$cType] ?? '') === 'number') {
        foreach ([$cValue, $cMin, $cMax] as $c) {
            $v = $row[$c] ?? '';
            if ($v !== '' && preg_match('/^-?\d{1,15}(\.\d{1,15})?$/', $v) && !preg_match('/^-?0\d/', $v)) {
                $row[$c] = str_contains($v, '.') ? (float)$v : (int)$v;
            }
        }
    }
    return $row;
}
