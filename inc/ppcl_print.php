<?php
/**
 * PPCL - a finished checklist as PDF, and to a network printer (OP-111, David 2026-12-24).
 *
 * What is printed is the record page itself, made for the person who asks (_ppcl/record_print.php includes it in their own request), so
 * nobody prints what they may not see. inc/html_pdf.php makes the PDF, inc/net_printer.php takes it to the printer.
 * Printers are entered in Process Parameters -> Module settings (ppcl.settings); there is none until then. Printing needs
 * ppcl.records.print beside the right to see the record. Every PDF and every print is audited, a failed one too.
 *
 * Settings (app_settings): ppcl.pdf_program (a path; empty = found by itself), ppcl.print_any_address 0|1.
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ppcl_core.php';
require_once __DIR__ . '/module_settings.php';
require_once __DIR__ . '/html_pdf.php';
require_once __DIR__ . '/net_printer.php';

const PPCL_PRINTERS_MAX = 50;

/** @return array{program:string,any:bool} */
function ppcl_print_settings(PDO $pdo): array
{
    return ['program' => (string)wcc_module_setting($pdo, 'ppcl', 'pdf_program', ''), 'any' => wcc_module_setting($pdo, 'ppcl', 'print_any_address', '0') === '1'];
}

/** What went wrong, as text. */
function ppcl_print_error_text(string $code): string
{
    return match ($code) {
        'program' => __('ppcl.print.err_program'),
        'busy' => __('ppcl.print.err_busy'),
        'time' => __('ppcl.print.err_time'),
        'address' => __('ppcl.print.err_address'),
        'unreachable' => __('ppcl.print.err_unreachable'),
        'refused' => __('ppcl.print.err_refused'),
        'printer' => __('ppcl.print.err_printer'),
        'form' => __('ppcl.print.err_path_form'),
        'name' => __('ppcl.print.err_path_name'),
        'missing' => __('ppcl.print.err_path_missing'),
        'web' => __('ppcl.print.err_path_web'),
        'pname' => __('ppcl.print.err_pname'),
        'taken' => __('ppcl.print.err_taken'),
        'many' => __('ppcl.print.err_many', ['n' => PPCL_PRINTERS_MAX]),
        'choice' => __('ppcl.print.err_choice'),
        default => __('ppcl.print.err_failed'),
    };
}

/** @param array<string,mixed> $actor @param array<string,mixed> $more */
function ppcl_print_audit(PDO $pdo, array $actor, string $action, string $type, string $id, string $label, string $summary, array $more = []): void
{
    ppcl_audit_log($pdo, ['action' => $action, 'entityType' => $type, 'entityId' => $id, 'entityLabel' => $label, 'summary' => ($actor['username'] ?? 'user') . ' ' . $summary,
        'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null] + $more);
}

/**
 * Save the program's path and whether other addresses are allowed.
 * @param array<string,mixed> $actor
 * @return array{ok:bool,changed:bool,error:string}
 */
function ppcl_print_save(PDO $pdo, array $actor, string $program, bool $any): array
{
    $cur = ppcl_print_settings($pdo);
    $program = trim($program);
    if ($program !== '' && $program !== $cur['program']) {
        $err = wcc_pdf_program_error($program);
        if ($err !== '') { return ['ok' => false, 'changed' => false, 'error' => ppcl_print_error_text($err)]; }
    }
    $new = ['pdf_program' => $program, 'print_any_address' => $any ? '1' : '0'];
    $old = ['pdf_program' => $cur['program'], 'print_any_address' => $cur['any'] ? '1' : '0'];
    $changed = array_filter($new, static fn(string $v, string $k): bool => $v !== $old[$k], ARRAY_FILTER_USE_BOTH);
    if ($changed === []) { return ['ok' => true, 'changed' => false, 'error' => '']; }
    $pdo->beginTransaction();
    try {
        foreach ($changed as $k => $v) {
            wcc_module_setting_set($pdo, 'ppcl', $k, $v);
            ppcl_print_audit($pdo, $actor, 'settings.update', 'settings', 'meta', 'PPCL settings', 'changed the print settings (' . $k . ')', ['fieldName' => $k, 'oldValue' => $old[$k], 'newValue' => $v]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'changed' => true, 'error' => ''];
}

/** @return list<array<string,mixed>> */
function ppcl_printers(PDO $pdo): array
{
    return $pdo->query('SELECT printer_id, name, host, kind, paper, colour, two_sided FROM ppcl_s_printers ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string,mixed>|null */
function ppcl_printer(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT printer_id, name, host, kind, paper, colour, two_sided FROM ppcl_s_printers WHERE printer_id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
}

/**
 * Add a printer ($id 0) or change one.
 * @param array<string,mixed> $actor
 * @param array{name:string,host:string,kind:string,paper:string,colour:bool,two_sided:bool} $in
 * @return array{ok:bool,error:string,id:int}
 */
function ppcl_printer_save(PDO $pdo, array $actor, int $id, array $in): array
{
    $bad = static fn(string $code): array => ['ok' => false, 'error' => ppcl_print_error_text($code), 'id' => $id];
    $name = trim((string)preg_replace('/\s+/u', ' ', (string)$in['name']));
    $host = wcc_printer_host((string)$in['host']);
    if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) { return $bad('pname'); }
    if (!isset(WCC_PRINTER_PORTS[$in['kind']]) || !isset(WCC_PDF_PAPERS[$in['paper']])) { return $bad('choice'); }
    if (wcc_printer_addresses($host, ppcl_print_settings($pdo)['any']) === []) { return $bad('address'); }
    $new = ['name' => $name, 'host' => $host, 'kind' => $in['kind'], 'paper' => $in['paper'], 'colour' => $in['colour'] ? 1 : 0, 'two_sided' => $in['two_sided'] ? 1 : 0];
    $old = $id > 0 ? ppcl_printer($pdo, $id) : null;
    if ($id > 0 && $old === null) { return $bad('printer'); }
    if ($id === 0 && (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_printers')->fetchColumn() >= PPCL_PRINTERS_MAX) { return $bad('many'); }
    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $pdo->prepare('UPDATE ppcl_s_printers SET name = ?, host = ?, kind = ?, paper = ?, colour = ?, two_sided = ? WHERE printer_id = ?')->execute([...array_values($new), $id]);
            unset($old['printer_id']);
        } else {
            $pdo->prepare('INSERT INTO ppcl_s_printers (name, host, kind, paper, colour, two_sided, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([...array_values($new), ctype_digit((string)($actor['id'] ?? '')) ? (int)$actor['id'] : null]);
            $id = (int)$pdo->lastInsertId();
        }
        ppcl_print_audit($pdo, $actor, $old !== null ? 'entity.update' : 'entity.create', 'printer', (string)$id, $name, ($old !== null ? 'changed' : 'added') . ' printer ' . $name, ['oldValue' => $old, 'newValue' => $new]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if ((string)$e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_ppcl_s_printers_name')) { return $bad('taken'); }
        throw $e;
    }
    return ['ok' => true, 'error' => '', 'id' => $id];
}

/** @param array<string,mixed> $actor */
function ppcl_printer_delete(PDO $pdo, array $actor, int $id): bool
{
    $old = ppcl_printer($pdo, $id);
    if ($old === null) { return false; }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM ppcl_s_printers WHERE printer_id = ?')->execute([$id]);
        ppcl_print_audit($pdo, $actor, 'entity.delete', 'printer', (string)$id, (string)$old['name'], 'removed printer ' . $old['name'], ['oldValue' => $old]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return true;
}

/**
 * The record page as it was made for this person, turned into a document that stands alone: its main part without forms, scripts and
 * links, with its own style sheets inside. null when the page is not a record page.
 */
function ppcl_print_document(string $page, string $title, string $paper, bool $landscape): ?string
{
    $from = strpos($page, '<main ');
    $to = strrpos($page, '</main>');
    if ($from === false || $to === false || !str_contains(substr($page, $from, 200), 'ppcl-rec-doc')) { return null; }
    $body = substr($page, $from, $to + 7 - $from);
    foreach (['script', 'form'] as $tag) {   /* a form carries the page's token */
        while (($a = stripos($body, '<' . $tag)) !== false) {
            $b = stripos($body, '</' . $tag . '>', $a);
            if ($b === false) { return null; }
            $body = substr($body, 0, $a) . substr($body, $b + strlen($tag) + 3);
        }
    }
    $body = preg_replace('/ (?:href|target|data-cn|data-on-[a-z]+)="[^"]*"/', '', $body);
    if (!is_string($body)) { return null; }
    $css = '';
    preg_match_all('~<link rel="stylesheet" href="(/css/[a-z0-9_-]+\.css)[?"]~', substr($page, 0, $from), $m);
    foreach (array_unique($m[1]) as $f) { $css .= (string)@file_get_contents(dirname(__DIR__) . $f) . "\n"; }
    $rtl = preg_match('/<html[^>]* dir="rtl"/', substr($page, 0, 2000)) === 1;
    return wcc_pdf_document($body, $css, $title, wcc_locale(), $rtl ? 'rtl' : 'ltr', $paper, $landscape);
}

/**
 * Make the PDF and send it. $recordId '' = the test page.
 * @param array<string,mixed> $actor
 * @param array<string,mixed> $printer
 * @return string 'sent' or an error code for ppcl_print_error_text()
 */
function ppcl_print_to(PDO $pdo, array $actor, array $printer, string $html, string $title, bool $landscape, string $recordId = ''): string
{
    $set = ppcl_print_settings($pdo);
    /* first the address: no work for a printer that may not be used */
    if (wcc_printer_addresses((string)$printer['host'], $set['any']) === []) {
        $state = 'address';
    } else {
        $pdf = wcc_pdf_make($pdo, $html, wcc_pdf_program($set['program']));
        $state = !$pdf['ok'] ? $pdf['error'] : wcc_printer_send((string)$printer['kind'], (string)$printer['host'], $pdf['bytes'],
            ['title' => $title, 'paper' => $printer['paper'], 'colour' => (int)$printer['colour'] === 1, 'two_sided' => (int)$printer['two_sided'] === 1, 'landscape' => $landscape], $set['any']);
    }
    $what = $recordId !== '' ? 'record ' . $title : 'a test page';
    ppcl_print_audit($pdo, $actor, $recordId !== '' ? 'record.print' : 'printer.test', $recordId !== '' ? 'record' : 'printer', $recordId !== '' ? $recordId : (string)$printer['printer_id'],
        $recordId !== '' ? $title : (string)$printer['name'], ($state === 'sent' ? 'sent ' . $what . ' to' : 'could not send ' . $what . ' to') . ' printer ' . $printer['name'],
        ['meta' => ['printerId' => (int)$printer['printer_id'], 'printer' => $printer['name'], 'result' => $state, 'landscape' => $landscape]]);
    return $state;
}

/** The page the test button prints. */
function ppcl_print_test_page(string $printerName, string $paper): string
{
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return wcc_pdf_document('<h1>' . __e('ppcl.print.test_title') . '</h1><p>' . $e($printerName) . '</p><p>' . $e(wcc_date('j M Y H:i')) . '</p>',
        'body { font-family: sans-serif; }', __('ppcl.print.test_title'), wcc_locale(), 'ltr', $paper, false);
}
