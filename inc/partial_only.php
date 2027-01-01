<?php
/**
 * WCC — "this file is a fragment, not a page" guard.
 *
 * These partials are meant to be include()d by a page that has already loaded the
 * shell (i18n helpers, session, CSS tokens). Fetched directly they either fatal on
 * an undefined helper such as __e(), or emit orphan markup — the audit on
 * 2026-09-06 found _about_modal.php returning HTTP 200 with 16 KB of markup while
 * throwing "Call to undefined function __e()", which no status-code smoke test can see.
 *
 * Usage, as the very first thing in the partial:
 *   <?php require_once __DIR__ . '/inc/partial_only.php'; ?>
 */

if (!function_exists('wcc_partial_only')) {
    function wcc_partial_only(string $file): void
    {
        $self = $_SERVER['SCRIPT_FILENAME'] ?? '';
        if ($self === '') {
            return; // CLI or an odd SAPI — nothing to protect against
        }
        $a = realpath($file);
        $b = realpath($self);
        if ($a !== false && $b !== false && $a === $b) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Not a page.\n";
            exit;
        }
    }
}

wcc_partial_only(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'] ?? __FILE__);
