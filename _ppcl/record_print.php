<?php
/**
 * A finished checklist as PDF, or to a network printer (OP-111, inc/ppcl_print.php). POST only, from the dialogs of the record page:
 *   id, landscape 0|1, csrf, action = pdf (paper A4|A3|Letter) -> the file, or = print (printer: its number) -> back to the record
 * Needs the right to see records and ppcl.records.print. The record page is made here, in this person's own request, and handed to the
 * PDF program as a file: no address, no sign-in leaves this request.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppcl.records.view') && !can('ppcl.execute')) { require_perm('ppcl.records.view'); }
require_perm('ppcl.records.print');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppcl_print.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /_ppcl/records.php');
    exit;
}
wcc_csrf_require($_POST['csrf'] ?? null);
$prText = static fn(string $k): string => is_string($_POST[$k] ?? null) ? (string)$_POST[$k] : '';
$prDb = get_wcc_db_connection();
$prJob = ['action' => $prText('action'), 'id' => $prText('id'), 'landscape' => $prText('landscape') === '1', 'paper' => $prText('paper'), 'printer' => null, 'error' => '', 'actor' => (array)ppcl_current_user()];
if ($prJob['action'] === 'print') {
    $prJob['printer'] = ppcl_printer($prDb, (int)$prText('printer'));
    if ($prJob['printer'] === null) { $prJob['error'] = 'printer'; } else { $prJob['paper'] = (string)$prJob['printer']['paper']; }
} elseif ($prJob['action'] !== 'pdf' || !isset(WCC_PDF_PAPERS[$prJob['paper']])) {
    $prJob['error'] = 'choice';
}
if ($prJob['error'] === '' && wcc_pdf_program(ppcl_print_settings($prDb)['program']) === '') { $prJob['error'] = 'program'; }

if ($prJob['error'] === '') {
    @set_time_limit(180);
    /* the record page as this person sees it; a record that does not exist answers its own "not found" and ends here */
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['id' => $prJob['id']];
    ob_start();
    require __DIR__ . '/record.php';
    $prPage = (string)ob_get_clean();
    $prRow = (array)($row ?? []);   /* the record that page has read */
    $prTitle = (string)($prRow['record_number'] ?? '');
    $prHtml = ppcl_print_document($prPage, $prTitle, $prJob['paper'], $prJob['landscape']);
    unset($prPage);
    session_write_close();   /* the person's other pages do not wait for the PDF */
    if ($prHtml === null || $prRow === []) {
        $prJob['error'] = 'failed';
    } elseif ($prJob['action'] === 'pdf') {
        $prPdf = wcc_pdf_make($prDb, $prHtml, wcc_pdf_program(ppcl_print_settings($prDb)['program']));
        ppcl_print_audit($prDb, $prJob['actor'], 'record.pdf', 'record', (string)($prRow['id'] ?? ''), $prTitle, ($prPdf['ok'] ? 'saved record ' : 'could not save record ') . $prTitle . ' as PDF',
            ['meta' => ['paper' => $prJob['paper'], 'landscape' => $prJob['landscape'], 'result' => $prPdf['ok'] ? 'made' : $prPdf['error']]]);
        if ($prPdf['ok']) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . (trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $prTitle), '-.') ?: 'record') . '.pdf"');
            header('Content-Length: ' . strlen((string)$prPdf['bytes']));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            echo $prPdf['bytes'];
            exit;
        }
        $prJob['error'] = $prPdf['error'];
    } else {
        $prState = ppcl_print_to($prDb, $prJob['actor'], (array)$prJob['printer'], $prHtml, $prTitle, $prJob['landscape'], (string)($prRow['id'] ?? ''));
        $prJob['error'] = $prState === 'sent' ? '' : $prState;
    }
    @session_start();
}
$_SESSION['ppcl_notice'] = $prJob['error'] === '' ? ['ok', __('ppcl.print.sent', ['name' => (string)($prJob['printer']['name'] ?? '')])] : ['err', ppcl_print_error_text($prJob['error'])];
header('Location: /_ppcl/record.php?id=' . rawurlencode((string)$prJob['id']));
exit;
