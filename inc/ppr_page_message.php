<?php
/**
 * The words of a page for an answer of PPR's shared functions (inc/ppr_logs.php, inc/ppr_schedule.php, inc/ppr_reports.php).
 *
 * Those functions serve the REST API as well, and the API speaks English to its clients, so they keep their English; a
 * person on the floor reads their own language. _audit/verify_i18n_answers.php fails on a text of theirs that is in
 * neither list below.
 */
require_once __DIR__ . '/i18n.php';

/** This answer carries its values apart from its text: ppr_logs_page_message() builds its words from them. */
const PPR_PAGE_MESSAGE_SHIFT_WINDOW = 'Start from must lie within the shift';

/** Answer => its key. */
const PPR_PAGE_MESSAGES = [
    'Permission denied: ppr.execute' => 'ppr.logging.err_perm',
    'You are not allowed to modify this project' => 'ppr.logging.err_project_scope',
    'You are not allowed to log this line' => 'ppr.logging.err_line_scope',
    'You cannot change a WorkBlock that is not in your project' => 'ppr.logging.err_not_yours',
    'You cannot change a WorkBlock someone else opened' => 'ppr.logging.err_others_block',
    'This line is locked to another project' => 'ppr.logging.err_line_locked',
    'This line already has an open WorkBlock — use another line' => 'ppr.logging.err_line_busy',
    'Closed WorkBlocks cannot be edited' => 'ppr.logging.err_closed',
    'Cannot modify voided WorkBlock' => 'ppr.logging.err_closed',
    'Only admins can archive WorkBlocks as exceptions' => 'ppr.logging.err_exceptions',
    'Each scrap unit needs its own category and issue — not one code for the whole qty' => 'ppr.logging.err_scrap_reasons',
    'Finished at must be after Start from' => 'ppr.logging.err_start_end',
    'Product is not in this project' => 'ppr.logging.err_product_project',
    'Product not found' => 'ppr.logging.err_product',
    'Line not found' => 'ppr.logging.err_line',
    'Log not found' => 'ppr.logging.err_block',
    'Shift not found' => 'ppr.logging.err_shift',
    'Start from is not a date and time' => 'ppr.logging.err_start_unreadable',
    'Only a supervisor can void a closed WorkBlock' => 'ppr.logging.err_void_closed',
    'WorkBlock is already voided' => 'ppr.logging.err_already_void',
    'You cannot fill in an hour that has not started yet (needs ppr.supervise)' => 'ppr.logging.err_hour_future',
    'quantity cannot be negative' => 'ppr.logging.err_negative_qty',
    'Exception not found' => 'ppr.logging.err_exception_missing',
    'You are not allowed to schedule this product’s project' => 'ppr.schedule.err_project_scope',
    'Product is not in this line’s allocated project' => 'ppr.schedule.err_product_line',
    'Close/sign-off all open blocks before generating a full-shift report, or select closed WorkBlocks only' => 'ppr.reports.err_open_blocks',
    'No closed WorkBlocks match the selection. Tick closed blocks in Reports, then generate.' => 'ppr.reports.err_none_closed',
    'Report not found' => 'ppr.reports.err_missing',
    'Could not delete report' => 'ppr.reports.err_delete',
    'Deleting archived reports needs the ppr.data permission' => 'ppr.reports.err_delete_perm',
    'Failed to write export file' => 'ppr.reports.err_write',
    'Selected WorkBlocks cannot be included in HTML report: ' => 'ppr.reports.err_not_includable',
];

/**
 * Answers no page can produce: a page always sends these fields well formed, so only a program calling the API reads them.
 *
 * @var list<string>
 */
const PPR_API_ONLY_MESSAGES = [
    'Forbidden',
    'Invalid businessDate',
    'Invalid from/to',
    'Invalid report file',
    'Invalid year/month',
    'Unknown action',
    'action is required: update, addOvertime, close, void, archiveException, delete, archiveExceptionMany or purgeException',
    'businessDate and shiftId required',
    'format must be csv or xlsx',
    'hours[',
    'hours must be a list of hours',
    'id required',
    'lineId and shiftId required',
    'lineId or lineIds required',
    'lineId, projectId, productId, shiftId required',
    'logIds required',
    'rows or lineIds required',
    'shiftId required',
];

/**
 * What a person reads for one of those answers. An answer with a value after the text ("Line not found: abc") reads as the
 * text alone, or with the value where the words have a place for it. Anything else comes back unchanged: it is already
 * in the person's words.
 */
function ppr_page_message(string $answer): string
{
    if (isset(PPR_PAGE_MESSAGES[$answer])) {
        return __(PPR_PAGE_MESSAGES[$answer]);
    }
    foreach ([': ', ' ('] as $cut) {
        $at = strpos($answer, $cut);
        if ($at === false) { continue; }
        $head = substr($answer, 0, $at);
        if (isset(PPR_PAGE_MESSAGES[$head])) {
            return __(PPR_PAGE_MESSAGES[$head]);
        }
        if ($cut === ': ' && isset(PPR_PAGE_MESSAGES[$head . ': '])) {
            return __(PPR_PAGE_MESSAGES[$head . ': '], ['detail' => substr($answer, $at + 2)]);
        }
    }
    return $answer;
}
