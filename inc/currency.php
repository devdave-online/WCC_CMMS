<?php
/**
 * WCC CMMS - multi-currency procurement, and how every amount is written: wcc_fx_money(amount, wcc_plant_currency(pdo)), never a typed "$" (OP-47, P3-46, migration 0067).
 *
 * The owner's decision (2026-10-14): a plant (base) currency, exchange rates managed in the app, a transaction
 * currency per request / order, and an auto-approve policy that is a choice between a limit PER CURRENCY and ONE
 * limit in the plant currency. The model:
 *
 *   PLANT CURRENCY  app_settings 'plant_currency' (ISO 4217), set on /_logi/currencies.php by a holder of
 *                   manage_currencies. Department budgets and the plant-mode limit are amounts in it. Changing it
 *                   affects only conversions made afterwards: every order stores the plant currency its plant
 *                   amount is in, and the rates entered against the old plant currency stay in the history unused.
 *   CURRENCIES      table currencies - the codes the site deals in. An active one can be an order's transaction
 *                   currency; approve_limit is its auto-approve limit in per-currency mode (NULL = always a person).
 *   RATES           table exchange_rates - "1 <currency_code> = <rate> <plant_currency>" from an effective date, with
 *                   who entered it and when. Rows are only ever INSERTed: a correction is a newer row, the history
 *                   is never rewritten. The rate in force on a date is the latest effective_date on or before it
 *                   (two on the same date: the later entry). Two foreign currencies convert through the plant one.
 *   ORDERS          purchase_orders.transaction_currency, total_amount (in the transaction currency), total_plant,
 *                   fx_rate_to_plant, fx_rate_date, fx_state, fx_fixed_at, fx_note. Lines keep their own source
 *                   price and currency (po_items.unit_price, currency) and get fx_rate_to_txn + line_total_txn.
 *                   Amounts are computed when the request is raised (fx_state 'indicative') and FIXED when the order
 *                   becomes binding - its approval, automatic at submission or by a person - with the rates in force
 *                   that day (fx_state 'fixed', fx_fixed_at on the DB clock). A fixed order never changes again.
 *   MISSING RATE    a conversion with no rate in force is REFUSED, never assumed to be 1: the request is stored with
 *                   fx_state 'rate_missing' and the unknown amounts NULL, it always goes to a person (even with the
 *                   workflow off or under a limit), and it cannot be approved until the rate is entered.
 *   LEGACY          orders stored before 0067: one line currency -> that is their transaction currency; mixed line
 *                   currencies -> fx_state 'legacy_mixed', total_amount stays the old plain sum, nothing converted.
 *
 * Every function that writes leaves the transaction to its caller, and none of them throws for bad input: they
 * return an error list (translated) so a page and the REST API can show the same sentence.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';

const WCC_FX_DEFAULT_PLANT = 'USD';          /* inventory_parts.currency / po_items.currency default to it as well */
const WCC_FX_MODES = ['plant', 'currency'];
const WCC_FX_STATES = ['fixed', 'indicative', 'rate_missing', 'legacy', 'legacy_mixed'];
const WCC_FX_RATE_MAX = 1000000000;          /* DECIMAL(20,10) */
const WCC_FX_LIMIT_MAX = 999999999999.99;    /* DECIMAL(14,2) */

/**
 * Circulating ISO 4217 currency codes (fund, precious-metal and testing codes left out). A code outside this list
 * is refused as a plant or transaction currency and as a rate; a part priced in one is never converted.
 * @return list<string>
 */
function wcc_iso4217_codes(): array
{
    static $codes = null;
    if ($codes === null) {
        $codes = explode(' ', 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN '
            . 'BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS '
            . 'GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD '
            . 'KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR '
            . 'NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SLL SOS SRD SSP '
            . 'STN SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VED VES VND VUV WST XAF XCD XCG '
            . 'XOF XPF YER ZAR ZMW ZWG');
    }
    return $codes;
}

function wcc_fx_is_code(string $code): bool
{
    return in_array($code, wcc_iso4217_codes(), true);
}

/** A line's currency as stored: trimmed upper case; empty means the column default, USD. */
function wcc_fx_norm(?string $raw): string
{
    $c = strtoupper(trim((string)$raw));
    return $c === '' ? 'USD' : substr($c, 0, 10);
}

function wcc_fx_setting(PDO $pdo, string $key): ?string
{
    $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

function wcc_fx_setting_put(PDO $pdo, string $key, string $value): void
{
    $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Procurement', ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$key, $value]);
}

/** The plant currency; USD on an install where nobody has set one yet (a fresh install seeds no setting). */
function wcc_plant_currency(PDO $pdo): string
{
    try {
        $v = strtoupper(trim((string)wcc_fx_setting($pdo, 'plant_currency')));
    } catch (Throwable $e) {
        $v = '';
    }
    return wcc_fx_is_code($v) ? $v : WCC_FX_DEFAULT_PLANT;
}

/** 'plant' (one limit in the plant currency, the default) or 'currency' (a limit per transaction currency). */
function wcc_fx_mode(PDO $pdo): string
{
    try {
        $v = (string)wcc_fx_setting($pdo, 'po_auto_approve_mode');
    } catch (Throwable $e) {
        $v = '';
    }
    return $v === 'currency' ? 'currency' : 'plant';
}

/** The plant-mode limit, in the plant currency. 0 = auto-approval off (every request needs a person). */
function wcc_fx_plant_limit(PDO $pdo): float
{
    try {
        return max(0.0, (float)wcc_fx_setting($pdo, 'po_auto_approve_limit'));
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Today on the DB clock - rates and fixing timestamps are judged on the clock that stamps them. */
function wcc_fx_today(PDO $pdo): string
{
    return (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
}

/** Make sure a valid code has its master row (a fresh install has none, not even the plant currency's). */
function wcc_currency_ensure(PDO $pdo, string $code): void
{
    if (wcc_fx_is_code($code)) {
        $pdo->prepare('INSERT IGNORE INTO currencies (currency_code, is_active) VALUES (?, 1)')->execute([$code]);
    }
}

/**
 * The currency master, code => row, with the plant currency always present (first) even before it has a row.
 * @return array<string, array<string, mixed>>
 */
function wcc_currencies(PDO $pdo): array
{
    $plant = wcc_plant_currency($pdo);
    $rows = [];
    foreach ($pdo->query('SELECT currency_code, label, is_active, approve_limit, created_at FROM currencies ORDER BY currency_code')
                 ->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[(string)$r['currency_code']] = $r;
    }
    if (!isset($rows[$plant])) {
        $rows[$plant] = ['currency_code' => $plant, 'label' => null, 'is_active' => 1, 'approve_limit' => null, 'created_at' => null];
    }
    $plantRow = [$plant => $rows[$plant]];
    unset($rows[$plant]);
    return $plantRow + $rows;
}

/** The codes an order can be raised in: the plant currency first, then every active currency. @return list<string> */
function wcc_fx_txn_choices(PDO $pdo): array
{
    $out = [];
    foreach (wcc_currencies($pdo) as $code => $r) {
        if ((int)$r['is_active'] === 1 || $code === wcc_plant_currency($pdo)) {
            $out[] = (string)$code;
        }
    }
    return $out;
}

/** The rate row in force for $code against $plant on $date, or null. */
function wcc_fx_rate_in_force(PDO $pdo, string $code, string $plant, string $date): ?array
{
    $st = $pdo->prepare('SELECT rate_id, currency_code, plant_currency, rate, effective_date, note, entered_by, entered_at
                           FROM exchange_rates
                          WHERE currency_code = ? AND plant_currency = ? AND effective_date <= ?
                          ORDER BY effective_date DESC, rate_id DESC LIMIT 1');
    $st->execute([$code, $plant, $date]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * The factor that turns 1 unit of $from into $to on $date, through the plant currency. Never 1 by assumption:
 * a currency with no rate in force (or not a currency at all) is named in 'missing' / 'invalid' and 'ok' is false.
 * @param array<string, ?float> $cache rate per code for this computation
 * @return array{ok: bool, factor: ?float, missing: list<string>, invalid: list<string>}
 */
function wcc_fx_factor(PDO $pdo, string $from, string $to, string $date, string $plant, array &$cache = []): array
{
    if ($from === $to) {
        return ['ok' => wcc_fx_is_code($from), 'factor' => wcc_fx_is_code($from) ? 1.0 : null,
                'missing' => [], 'invalid' => wcc_fx_is_code($from) ? [] : [$from]];
    }
    $missing = []; $invalid = []; $r = [];
    foreach (['from' => $from, 'to' => $to] as $k => $code) {
        if (!wcc_fx_is_code($code)) { $invalid[] = $code; continue; }
        if ($code === $plant) { $r[$k] = 1.0; continue; }
        if (!array_key_exists($code, $cache)) {
            $row = wcc_fx_rate_in_force($pdo, $code, $plant, $date);
            $cache[$code] = $row ? (float)$row['rate'] : null;
        }
        if ($cache[$code] === null || $cache[$code] <= 0) { $missing[] = $code; continue; }
        $r[$k] = $cache[$code];
    }
    if ($missing || $invalid) {
        return ['ok' => false, 'factor' => null, 'missing' => $missing, 'invalid' => $invalid];
    }
    return ['ok' => true, 'factor' => round($r['from'] / $r['to'], 10), 'missing' => [], 'invalid' => []];
}

/**
 * Price a set of lines in a transaction currency and that total in the plant currency, with the rates in force on
 * $date (today on the DB clock when null). Each line amount is rounded to cents in its own currency, converted with
 * the factor rounded to 10 places and rounded again, so anyone can recompute it from the stored values; the order
 * total is the sum of its lines; the plant amount is the order total times the transaction currency's rate.
 *
 * @param list<array{qty: int|float|string, unit_price: int|float|string, currency: ?string}> $lines
 * @return array{ok: bool, date: string, transaction_currency: string, plant_currency: string,
 *               lines: list<array{currency: string, amount_src: float, fx_rate_to_txn: ?float, line_total_txn: ?float}>,
 *               total_txn: ?float, fx_rate_to_plant: ?float, total_plant: ?float, missing: list<string>,
 *               invalid: list<string>, message: ?string, note: string}
 */
function wcc_fx_quote(PDO $pdo, array $lines, string $txn, ?string $date = null): array
{
    $plant = wcc_plant_currency($pdo);
    $date = $date ?? wcc_fx_today($pdo);
    $cache = [];
    $missing = []; $invalid = [];
    $out = ['ok' => true, 'date' => $date, 'transaction_currency' => $txn, 'plant_currency' => $plant, 'lines' => [],
            'total_txn' => null, 'fx_rate_to_plant' => null, 'total_plant' => null, 'missing' => [], 'invalid' => [],
            'message' => null, 'note' => ''];
    $sum = 0.0; $complete = true;
    foreach ($lines as $l) {
        $cur = wcc_fx_norm(isset($l['currency']) ? (string)$l['currency'] : null);
        $src = round((float)$l['qty'] * (float)$l['unit_price'], 2);
        $f = wcc_fx_factor($pdo, $cur, $txn, $date, $plant, $cache);
        $missing = array_merge($missing, $f['missing']);
        $invalid = array_merge($invalid, $f['invalid']);
        $lt = $f['ok'] ? round($src * (float)$f['factor'], 2) : null;
        if ($lt === null) { $complete = false; } else { $sum += $lt; }
        $out['lines'][] = ['currency' => $cur, 'amount_src' => $src, 'fx_rate_to_txn' => $f['factor'], 'line_total_txn' => $lt];
    }
    $out['total_txn'] = $complete ? round($sum, 2) : null;
    $p = wcc_fx_factor($pdo, $txn, $plant, $date, $plant, $cache);
    $missing = array_merge($missing, $p['missing']);
    $invalid = array_merge($invalid, $p['invalid']);
    if ($p['ok']) {
        $out['fx_rate_to_plant'] = $p['factor'];
        if ($out['total_txn'] !== null) {
            $out['total_plant'] = round($out['total_txn'] * (float)$p['factor'], 2);
        }
    }
    $out['missing'] = array_values(array_unique($missing));
    $out['invalid'] = array_values(array_unique($invalid));
    $out['ok'] = ($out['missing'] === [] && $out['invalid'] === []);
    if (!$out['ok']) {
        $parts = [];
        if ($out['missing']) {
            $parts[] = __('logi.fx.err_rate_missing', ['codes' => implode(', ', $out['missing']), 'plant' => $plant, 'date' => $date]);
        }
        if ($out['invalid']) {
            $parts[] = __('logi.fx.err_not_a_currency', ['codes' => implode(', ', $out['invalid'])]);
        }
        $out['message'] = implode(' ', $parts);
        $out['note'] = 'Conversion refused on ' . $date . ':'
            . ($out['missing'] ? ' no exchange rate to ' . $plant . ' in force for ' . implode(', ', $out['missing']) . '.' : '')
            . ($out['invalid'] ? ' not an ISO 4217 currency: ' . implode(', ', $out['invalid']) . '.' : '');
    } else {
        $out['note'] = 'Rates of ' . $date . ': total ' . wcc_fx_money($out['total_txn'], $txn)
            . ($txn !== $plant ? ' = ' . wcc_fx_money($out['total_plant'], $plant) . ' (1 ' . $txn . ' = '
                . wcc_fx_rate_label((float)$out['fx_rate_to_plant']) . ' ' . $plant . ')' : '');
        $foreign = array_values(array_unique(array_filter(array_map(static fn($l) => $l['currency'], $out['lines']), static fn($c) => $c !== $txn)));
        if ($foreign) {
            $note = [];
            foreach ($out['lines'] as $l) {
                if ($l['currency'] !== $txn && !isset($note[$l['currency']])) {
                    $note[$l['currency']] = '1 ' . $l['currency'] . ' = ' . wcc_fx_rate_label((float)$l['fx_rate_to_txn']) . ' ' . $txn;
                }
            }
            $out['note'] .= '; lines: ' . implode(', ', $note);
        }
        $out['note'] .= '.';
    }
    $out['note'] = substr((string)$out['note'], 0, 255);
    return $out;
}

/** "1,234.50 EUR" - an amount with its currency, unescaped; '—' for an amount nobody can state. */
function wcc_fx_money(?float $amount, ?string $code): string
{
    if ($amount === null) {
        return '—';
    }
    return number_format($amount, 2) . ($code !== null && $code !== '' ? ' ' . $code : '');
}

/** A rate without trailing zeros: 1.0850000000 -> "1.085". */
function wcc_fx_rate_label(float $rate): string
{
    $s = rtrim(rtrim(number_format($rate, 10, '.', ''), '0'), '.');
    return $s === '' ? '0' : $s;
}

/**
 * Store a new request: header, number, lines - with the amounts of $q and the state the routing gives them
 * (auto-approved = binding now = 'fixed'). Caller holds the transaction and writes the status log.
 * @param array{vendor_id: int, dept_id: ?int, created_by: int} $h
 * @param list<array{part_id: int, qty: int, unit_price: float, currency: string}> $lines
 * @return array{po_id: int, po_number: string, fx_state: string}
 */
function wcc_po_store_new(PDO $pdo, array $h, array $lines, array $q, array $route, string $prefix): array
{
    require_once __DIR__ . '/procurement.php';
    $state = !empty($route['auto_approved']) ? 'fixed' : ($q['ok'] ? 'indicative' : 'rate_missing');
    wcc_currency_ensure($pdo, (string)$q['transaction_currency']);
    wcc_currency_ensure($pdo, (string)$q['plant_currency']);
    $pdo->prepare("INSERT INTO purchase_orders (po_number, vendor_id, dept_id, created_by, total_amount, transaction_currency,
                          plant_currency, total_plant, fx_rate_to_plant, fx_rate_date, fx_state, fx_fixed_at, fx_note,
                          status, approval_level)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? = 'fixed', NOW(), NULL), ?, ?, ?)")
        ->execute([wcc_po_placeholder_number(), $h['vendor_id'], $h['dept_id'], $h['created_by'], $q['total_txn'],
                   $q['transaction_currency'], $q['plant_currency'], $q['total_plant'], $q['fx_rate_to_plant'], $q['date'],
                   $state, $state, $q['note'], $route['status'], $route['approval_level']]);
    $poId = (int)$pdo->lastInsertId();
    $number = wcc_po_finalise_number($pdo, $poId, $prefix);
    /* DR-01 (0075): the line keeps the name its part has now - a later rename does not rewrite it */
    $ins = $pdo->prepare('INSERT INTO po_items (po_id, part_id, part_name, ordered_qty, unit_price, currency, fx_rate_to_txn, line_total_txn)
                          VALUES (?, ?, (SELECT p.part_name FROM inventory_parts p WHERE p.part_id = ?), ?, ?, ?, ?, ?)');
    foreach (array_values($lines) as $i => $l) {
        $ql = $q['lines'][$i] ?? ['fx_rate_to_txn' => null, 'line_total_txn' => null];
        $ins->execute([$poId, $l['part_id'], $l['part_id'], $l['qty'], $l['unit_price'], wcc_fx_norm($l['currency']),
                       $ql['fx_rate_to_txn'], $ql['line_total_txn']]);
    }
    return ['po_id' => $poId, 'po_number' => $number, 'fx_state' => $state];
}

/** An order's lines as wcc_fx_quote() reads them, keyed by po_item_id. @return array<int, array<string, mixed>> */
function wcc_po_lines(PDO $pdo, int $poId): array
{
    $st = $pdo->prepare('SELECT po_item_id, ordered_qty AS qty, unit_price, currency FROM po_items WHERE po_id = ? ORDER BY po_item_id');
    $st->execute([$poId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['po_item_id']] = $r;
    }
    return $out;
}

/** Write a quote onto an existing order (header + lines). Caller holds the transaction. */
function wcc_po_write_quote(PDO $pdo, int $poId, array $lines, array $q, string $state): void
{
    $pdo->prepare("UPDATE purchase_orders SET total_amount = ?, transaction_currency = ?, plant_currency = ?, total_plant = ?,
                          fx_rate_to_plant = ?, fx_rate_date = ?, fx_state = ?, fx_fixed_at = IF(? = 'fixed', NOW(), NULL), fx_note = ?
                    WHERE po_id = ?")
        ->execute([$q['total_txn'], $q['transaction_currency'], $q['plant_currency'], $q['total_plant'], $q['fx_rate_to_plant'],
                   $q['date'], $state, $state, $q['note'], $poId]);
    $upd = $pdo->prepare('UPDATE po_items SET fx_rate_to_txn = ?, line_total_txn = ? WHERE po_item_id = ?');
    foreach (array_keys($lines) as $i => $itemId) {
        $ql = $q['lines'][$i];
        $upd->execute([$ql['fx_rate_to_txn'], $ql['line_total_txn'], $itemId]);
    }
}

/**
 * The transaction currency an order WOULD have: its own, or for an order stored before 0067 without one, the single
 * currency all its lines share. Null for a legacy order whose lines are in several currencies.
 */
function wcc_po_effective_txn(array $po, array $lines): ?string
{
    $txn = (string)($po['transaction_currency'] ?? '');
    if ($txn !== '') {
        return $txn;
    }
    $curs = array_values(array_unique(array_map(static fn($l) => wcc_fx_norm($l['currency'] ?? null), $lines)));
    return count($curs) === 1 && wcc_fx_is_code($curs[0]) ? $curs[0] : null;
}

/**
 * Approval makes the amounts binding: convert with the rates in force TODAY and fix them. A fixed order is left as
 * it is. Refused - nothing written - while a needed rate is missing or a legacy mixed-currency order has no
 * transaction currency yet. Caller holds the transaction and refuses the approval when 'ok' is false.
 * @return array{ok: bool, error: ?string, note: ?string, changed: bool}
 */
function wcc_po_fix_amounts(PDO $pdo, int $poId): array
{
    $st = $pdo->prepare('SELECT * FROM purchase_orders WHERE po_id = ? FOR UPDATE');
    $st->execute([$poId]);
    $po = $st->fetch(PDO::FETCH_ASSOC);
    if (!$po) {
        return ['ok' => false, 'error' => __('logi.fx.err_no_order'), 'note' => null, 'changed' => false];
    }
    if ((string)$po['fx_state'] === 'fixed') {
        return ['ok' => true, 'error' => null, 'note' => null, 'changed' => false];
    }
    $lines = wcc_po_lines($pdo, $poId);
    $txn = wcc_po_effective_txn($po, $lines);
    if ($txn === null) {
        return ['ok' => false, 'error' => __('logi.fx.err_legacy_mixed', ['po' => (string)$po['po_number']]), 'note' => null, 'changed' => false];
    }
    $q = wcc_fx_quote($pdo, array_values($lines), $txn);
    if (!$q['ok']) {
        return ['ok' => false, 'error' => __('logi.fx.err_cannot_approve', ['po' => (string)$po['po_number'], 'why' => (string)$q['message']]),
                'note' => null, 'changed' => false];
    }
    wcc_currency_ensure($pdo, $txn);
    wcc_currency_ensure($pdo, (string)$q['plant_currency']);
    wcc_po_write_quote($pdo, $poId, $lines, $q, 'fixed');
    $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, note, changed_by)
                   VALUES (?, 'Amounts Fixed', ?, ?, ?, ?)")
        ->execute([$poId, $po['status'], $po['status'], 'Amounts fixed at approval. ' . $q['note'], $_SESSION['user_id'] ?? null]);
    return ['ok' => true, 'error' => null, 'note' => $q['note'], 'changed' => true];
}

/**
 * Set the transaction currency of an order that is not binding yet (Draft / Pending Approval) and re-price it with
 * today's rates. It stays where it is in the workflow: a person still approves it. Caller holds the transaction.
 * @return list<string> errors (empty = done)
 */
function wcc_po_change_currency(PDO $pdo, int $poId, string $code): array
{
    $code = strtoupper(trim($code));
    if (!in_array($code, wcc_fx_txn_choices($pdo), true)) {
        return [__('logi.fx.err_txn_currency', ['code' => $code])];
    }
    $st = $pdo->prepare('SELECT * FROM purchase_orders WHERE po_id = ? FOR UPDATE');
    $st->execute([$poId]);
    $po = $st->fetch(PDO::FETCH_ASSOC);
    if (!$po) {
        return [__('logi.fx.err_no_order')];
    }
    if (!in_array((string)$po['status'], ['Draft', 'Pending Approval'], true) || (string)$po['fx_state'] === 'fixed') {
        return [__('logi.fx.err_currency_locked', ['po' => (string)$po['po_number']])];
    }
    $lines = wcc_po_lines($pdo, $poId);
    $q = wcc_fx_quote($pdo, array_values($lines), $code);
    wcc_currency_ensure($pdo, $code);
    wcc_currency_ensure($pdo, (string)$q['plant_currency']);
    $before = ['transaction_currency' => $po['transaction_currency'], 'total_amount' => $po['total_amount'],
               'total_plant' => $po['total_plant'], 'fx_state' => $po['fx_state']];
    wcc_po_write_quote($pdo, $poId, $lines, $q, $q['ok'] ? 'indicative' : 'rate_missing');
    $note = 'Transaction currency ' . ((string)$po['transaction_currency'] !== '' ? (string)$po['transaction_currency'] : 'none (legacy)')
        . ' -> ' . $code . '. ' . $q['note'];
    $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, note, changed_by)
                   VALUES (?, 'Currency Changed', ?, ?, ?, ?)")
        ->execute([$poId, $po['status'], $po['status'], substr($note, 0, 1000), $_SESSION['user_id'] ?? null]);
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('po.currency.change', 'purchase_orders', (string)$poId, $before,
        ['transaction_currency' => $code, 'total_amount' => $q['total_txn'], 'total_plant' => $q['total_plant'],
         'fx_state' => $q['ok'] ? 'indicative' : 'rate_missing'], $q['note']);
    return [];
}

/**
 * How an order's money reads on every page that shows it. Unescaped strings; the caller escapes.
 * @param list<array<string, mixed>> $items the order's lines (used only for an order stored without a currency)
 * @return array{total: string, plant: ?string, state: string, chip: string, chip_class: string, txn: ?string, rates: ?string}
 */
function wcc_po_money_view(array $po, array $items = []): array
{
    $state = in_array((string)($po['fx_state'] ?? ''), WCC_FX_STATES, true) ? (string)$po['fx_state'] : 'legacy';
    $txn = (string)($po['transaction_currency'] ?? '');
    $plant = (string)($po['plant_currency'] ?? '');
    $total = isset($po['total_amount']) ? (float)$po['total_amount'] : null;   /* isset: absent or NULL = unknown */
    $tp = isset($po['total_plant']) ? (float)$po['total_plant'] : null;
    $chips = [
        'fixed'        => ['logi.fx.state_fixed', 'is-ok'],
        'indicative'   => ['logi.fx.state_indicative', 'is-info'],
        'rate_missing' => ['logi.fx.state_rate_missing', 'is-err'],
        'legacy'       => ['logi.fx.state_legacy', 'is-warn'],
        'legacy_mixed' => ['logi.fx.state_legacy_mixed', 'is-warn'],
    ];
    if ($txn === '') {
        /* stored before 0067: the lines name the currency when they agree, nothing was ever converted */
        $curs = array_values(array_unique(array_map(static fn($r) => wcc_fx_norm($r['currency'] ?? null), $items)));
        $label = count($curs) === 1 ? $curs[0] : ($curs ? __('logi.pr_document.mixed_currencies') : '');
        return ['total' => number_format((float)$total, 2) . ($label !== '' ? ' ' . $label : ''), 'plant' => null,
                'state' => $state, 'chip' => __($chips[$state][0]), 'chip_class' => $chips[$state][1], 'txn' => null, 'rates' => null];
    }
    $plantText = null;
    if ($tp !== null && $plant !== '' && $plant !== $txn) {
        $plantText = ($state === 'fixed' ? '= ' : '≈ ') . wcc_fx_money($tp, $plant);
    } elseif ($tp === null && $state === 'rate_missing') {
        $plantText = __('logi.fx.plant_unknown');
    } elseif ($tp === null && $state === 'legacy') {
        $plantText = __('logi.fx.plant_not_converted');
    }
    $rates = !empty($po['fx_rate_date']) && in_array($state, ['fixed', 'indicative'], true)
        ? __($state === 'fixed' ? 'logi.fx.rates_fixed_of' : 'logi.fx.rates_indicative_of', ['date' => (string)$po['fx_rate_date']])
        : null;
    return ['total' => $total !== null ? wcc_fx_money($total, $txn) : __('logi.fx.amount_unknown', ['code' => $txn]),
            'plant' => $plantText, 'state' => $state, 'chip' => __($chips[$state][0]), 'chip_class' => $chips[$state][1],
            'txn' => $txn, 'rates' => $rates];
}

/* =====================================================================================================
 *  Settings and master data - /_logi/currencies.php (manage_currencies). Each returns an error list.
 * ===================================================================================================== */

/** "1.0850" / "1,085" -> "1.0850", or null when it is not a positive decimal with at most 10 places. */
function wcc_fx_parse_decimal(string $raw, int $places): ?string
{
    $s = str_replace([' ', "\u{00A0}"], '', trim($raw));
    if (substr_count($s, ',') === 1 && !str_contains($s, '.')) {
        $s = str_replace(',', '.', $s);
    }
    if (!preg_match('/^\d{1,13}(\.\d{1,' . $places . '})?$/', $s)) {
        return null;
    }
    return $s;
}

/** @return list<string> */
function wcc_fx_rate_add(PDO $pdo, array $in): array
{
    require_once __DIR__ . '/audit.php';
    $plant = wcc_plant_currency($pdo);
    $code = strtoupper(trim((string)($in['currency_code'] ?? '')));
    $errs = [];
    $cur = wcc_currencies($pdo)[$code] ?? null;
    if ($cur === null || (int)$cur['is_active'] !== 1) {
        $errs[] = __('logi.fx.err_rate_currency', ['code' => $code]);
    } elseif ($code === $plant) {
        $errs[] = __('logi.fx.err_rate_plant', ['code' => $code]);
    }
    $rate = wcc_fx_parse_decimal((string)($in['rate'] ?? ''), 10);
    if ($rate === null || (float)$rate <= 0 || (float)$rate >= WCC_FX_RATE_MAX) {
        $errs[] = __('logi.fx.err_rate_value');
    }
    $date = (string)($in['effective_date'] ?? '');
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    $today = wcc_fx_today($pdo);
    if (!$d || $d->format('Y-m-d') !== $date || $date < '1990-01-01' || $date > date('Y-m-d', (int)strtotime($today . ' +1 year'))) {
        $errs[] = __('logi.fx.err_rate_date');
    }
    $note = trim((string)($in['note'] ?? ''));
    if (mb_strlen($note) > 255) {
        $errs[] = __('logi.fx.err_note_long');
    }
    if ($errs) {
        return $errs;
    }
    wcc_currency_ensure($pdo, $plant);   /* a fresh install has no master row for the plant currency yet (FK) */
    $pdo->prepare('INSERT INTO exchange_rates (currency_code, plant_currency, rate, effective_date, note, entered_by)
                   VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$code, $plant, $rate, $date, $note !== '' ? $note : null, $_SESSION['user_id'] ?? null]);
    $id = (string)$pdo->lastInsertId();
    wcc_audit_log('fx.rate.add', 'exchange_rates', $id, null,
        ['currency_code' => $code, 'plant_currency' => $plant, 'rate' => $rate, 'effective_date' => $date, 'note' => $note], null);
    return [];
}

/** @return list<string> */
function wcc_fx_currency_add(PDO $pdo, array $in): array
{
    require_once __DIR__ . '/audit.php';
    $code = strtoupper(trim((string)($in['currency_code'] ?? '')));
    $label = trim((string)($in['label'] ?? ''));
    if (!wcc_fx_is_code($code)) {
        return [__('logi.fx.err_not_a_currency', ['codes' => $code !== '' ? $code : '—'])];
    }
    if (mb_strlen($label) > 60) {
        return [__('logi.fx.err_label_long')];
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM currencies WHERE currency_code = ?');
    $st->execute([$code]);
    if ((int)$st->fetchColumn() > 0) {
        return [__('logi.fx.err_currency_exists', ['code' => $code])];
    }
    $pdo->prepare('INSERT INTO currencies (currency_code, label, is_active, created_by) VALUES (?, ?, 1, ?)')
        ->execute([$code, $label !== '' ? $label : null, $_SESSION['user_id'] ?? null]);
    wcc_audit_log('fx.currency.add', 'currencies', $code, null, ['label' => $label, 'is_active' => 1], null);
    return [];
}

/** @return list<string> */
function wcc_fx_currency_toggle(PDO $pdo, string $code): array
{
    require_once __DIR__ . '/audit.php';
    $code = strtoupper(trim($code));
    if ($code === wcc_plant_currency($pdo)) {
        return [__('logi.fx.err_plant_inactive', ['code' => $code])];
    }
    $st = $pdo->prepare('SELECT is_active FROM currencies WHERE currency_code = ?');
    $st->execute([$code]);
    $cur = $st->fetchColumn();
    if ($cur === false) {
        return [__('logi.fx.err_not_a_currency', ['codes' => $code])];
    }
    $to = (int)$cur === 1 ? 0 : 1;
    $pdo->prepare('UPDATE currencies SET is_active = ? WHERE currency_code = ?')->execute([$to, $code]);
    wcc_audit_log($to ? 'fx.currency.activate' : 'fx.currency.deactivate', 'currencies', $code, ['is_active' => (int)$cur], ['is_active' => $to], null);
    return [];
}

/**
 * Set the plant currency. Only conversions made afterwards use it: fixed orders keep their plant currency and plant
 * amount, rates entered against the old one stay in the history. The plant-mode limit was an amount in the old
 * currency, so it is switched off (0) and has to be set again in the new one.
 * @return list<string>
 */
function wcc_fx_plant_set(PDO $pdo, string $code, bool $confirmed): array
{
    require_once __DIR__ . '/audit.php';
    $code = strtoupper(trim($code));
    $old = wcc_plant_currency($pdo);
    if (!wcc_fx_is_code($code)) {
        return [__('logi.fx.err_not_a_currency', ['codes' => $code !== '' ? $code : '—'])];
    }
    if ($code === $old) {
        return [__('logi.fx.err_plant_same', ['code' => $code])];
    }
    if (!$confirmed) {
        return [__('logi.fx.err_plant_confirm')];
    }
    wcc_currency_ensure($pdo, $code);
    $pdo->prepare('UPDATE currencies SET is_active = 1 WHERE currency_code = ?')->execute([$code]);
    $oldLimit = wcc_fx_plant_limit($pdo);
    wcc_fx_setting_put($pdo, 'plant_currency', $code);
    wcc_fx_setting_put($pdo, 'po_auto_approve_limit', '0');
    wcc_audit_log('fx.plant_currency.change', 'app_settings', 'plant_currency',
        ['plant_currency' => $old, 'po_auto_approve_limit' => $oldLimit],
        ['plant_currency' => $code, 'po_auto_approve_limit' => 0], 'The plant-currency limit was in ' . $old . ' and is switched off.');
    return [];
}

/**
 * The auto-approve policy: the mode, the plant-currency limit and a limit per currency ('' or 0 = none: an order in
 * that currency always goes to a person in per-currency mode).
 * @return list<string>
 */
function wcc_fx_policy_save(PDO $pdo, array $in): array
{
    require_once __DIR__ . '/audit.php';
    $errs = [];
    $mode = (string)($in['mode'] ?? '');
    if (!in_array($mode, WCC_FX_MODES, true)) {
        $errs[] = __('logi.fx.err_mode');
    }
    $plantRaw = trim((string)($in['plant_limit'] ?? '0'));
    $plantLimit = $plantRaw === '' ? '0' : wcc_fx_parse_decimal($plantRaw, 2);
    if ($plantLimit === null || (float)$plantLimit > WCC_FX_LIMIT_MAX) {
        $errs[] = __('logi.fx.err_limit', ['code' => wcc_plant_currency($pdo)]);
    }
    $limits = [];
    $posted = is_array($in['limit'] ?? null) ? $in['limit'] : [];
    $master = wcc_currencies($pdo);
    foreach ($posted as $code => $raw) {
        $code = strtoupper((string)$code);
        if (!isset($master[$code]) || !is_scalar($raw)) {
            $errs[] = __('logi.fx.err_not_a_currency', ['codes' => $code]);
            continue;
        }
        $raw = trim((string)$raw);
        if ($raw === '') { $limits[$code] = null; continue; }
        $v = wcc_fx_parse_decimal($raw, 2);
        if ($v === null || (float)$v > WCC_FX_LIMIT_MAX) {
            $errs[] = __('logi.fx.err_limit', ['code' => $code]);
            continue;
        }
        $limits[$code] = (float)$v > 0 ? $v : null;
    }
    if ($errs) {
        return $errs;
    }
    $before = ['mode' => wcc_fx_mode($pdo), 'plant_limit' => wcc_fx_plant_limit($pdo),
               'limits' => array_map(static fn($r) => $r['approve_limit'], $master)];
    wcc_fx_setting_put($pdo, 'po_auto_approve_mode', $mode);
    wcc_fx_setting_put($pdo, 'po_auto_approve_limit', (string)(float)$plantLimit);
    $upd = $pdo->prepare('UPDATE currencies SET approve_limit = ? WHERE currency_code = ?');
    foreach ($limits as $code => $v) {
        wcc_currency_ensure($pdo, $code);
        $upd->execute([$v, $code]);
    }
    wcc_audit_log('fx.policy.save', 'app_settings', 'po_auto_approve_mode', $before,
        ['mode' => $mode, 'plant_limit' => (float)$plantLimit, 'limits' => $limits], null);
    return [];
}
