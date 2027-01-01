<?php
/**
 * A local date and time typed into a form, read the one way every page reads it.
 *
 * js/wcc-ui.js turns every datetime-local input into a picker that SHOWS m/d/Y H:i and keeps the ISO value in
 * data-iso; a form posts the ISO value (the picker's formdata hook, 2026-10-14), but a script that reads the field's
 * text sends what it shows. So a server reading such a field accepts:
 *   Y-m-dTH:i, Y-m-dTH:i:s   - the datetime-local value
 *   Y-m-d H:i, Y-m-d H:i:s   - the same with a space
 *   m/d/Y H:i                - what the picker shows (month first, as it is displayed)
 * and nothing else. Impossible values (2026-02-30, 25:00) are refused, never rolled over into the next day or month.
 *
 * Until 2026-10-14 three copies of this lived in inc/ppcl_execute.php, inc/ppr_logs.php and inc/pcm_gate.php, each
 * accepting a slightly different subset. Nothing here has a side effect when the file is included.
 */
function wcc_local_datetime(string $s): ?DateTimeImmutable
{
    $s = trim($s);
    if (preg_match('#^(\d{2})/(\d{2})/(\d{4}) (\d{2}):(\d{2})$#', $s, $mdY) === 1) {
        $s = $mdY[3] . '-' . $mdY[1] . '-' . $mdY[2] . ' ' . $mdY[4] . ':' . $mdY[5];
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $s) !== 1) { return null; }
    $s = str_replace('T', ' ', $s);
    $d = DateTimeImmutable::createFromFormat(strlen($s) === 16 ? '!Y-m-d H:i' : '!Y-m-d H:i:s', $s);
    $e = DateTimeImmutable::getLastErrors();
    if ($d === false || (is_array($e) && ($e['warning_count'] > 0 || $e['error_count'] > 0))) { return null; }
    return $d;
}
