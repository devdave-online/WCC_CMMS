<?php
/**
 * What a PPR / PPCL API answers for a server fault.
 *
 * Most module endpoints end in
 *     catch (Throwable $e) { ppr_err('Server error: ' . $e->getMessage(), 500); }
 * which put the SQL error - table, column and constraint names - in front of any caller: 23 PPR and 11 PPCL
 * endpoints on 2026-10-14. ppr_err() and ppcl_err() pass every 5xx through here:
 *  - a message that carries an exception's text ("Server error: ...", "Import failed: ...") is written to the
 *    server log with a short reference, and the caller gets the reference instead of the text;
 *  - a constraint the database enforced is not a server fault: 1062 and 1451 answer 409, 1452 and 4025 answer 422
 *    (the rule of wcc_user_error() for pages; SQLSTATE 23000 alone says nothing, the driver code decides);
 *  - a message an endpoint chose on purpose (the health detail, "Could not store file") passes unchanged.
 * Nothing here has a side effect when the file is included.
 */

/** The prefixes under which endpoints append an exception's text. */
const WCC_MODULE_ERR_LEAKY = '/^(Server error|Import failed): /';

/**
 * @return array{0:int, 1:string, 2:?string} the status, the message to send, and the log reference (null when
 *         the message was passed through unchanged)
 */
function wcc_module_error_safe(string $module, string $message, int $code): array
{
    if ($code < 500 || preg_match(WCC_MODULE_ERR_LEAKY, $message) !== 1) { return [$code, $message, null]; }
    $ref = bin2hex(random_bytes(4));
    error_log('[WCC ' . $module . ' ' . $ref . '] ' . ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' '
        . ($_SERVER['REQUEST_URI'] ?? '') . ' - ' . $message);
    $tr = static function (string $key, string $en, array $vars = []): string {
        $s = function_exists('__') ? (string)__($key, $vars) : $en;
        if ($s === '' || $s === $key) { $s = $en; }
        foreach ($vars as $k => $v) { $s = str_replace(':' . $k, (string)$v, $s); }
        return $s;
    };
    if (preg_match('/SQLSTATE\[23000\].*?\b(1062|1451|1452|4025)\b/s', $message, $m) === 1) {
        return match ($m[1]) {
            '1062' => [409, $tr('module.err.duplicate', 'A record with that code or name already exists.'), $ref],
            '1451' => [409, $tr('module.err.in_use', 'Other records still use this one, so it cannot be deleted or changed that way.'), $ref],
            '1452' => [422, $tr('module.err.missing_ref', 'Something this refers to no longer exists - reload and choose again.'), $ref],
            default => [422, $tr('module.err.not_allowed', 'One of the values is not allowed.'), $ref],
        };
    }
    return [$code, $tr('module.err.server', 'Server error (reference :ref). The details are in the server log.', ['ref' => $ref]), $ref];
}
