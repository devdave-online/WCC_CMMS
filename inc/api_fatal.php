<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * WCC — last-resort fatal reporting for the JSON API trees.
 *
 * Why this exists: inc/error.php is required from only two live entry points
 * (auth.php and api/v1/bootstrap.php). Everything under api/ppr/, api/ppcl/ and the
 * legacy api/*.php files ran with no exception handler at all, so an uncaught
 * PDOException produced HTTP 500 with a completely empty body — nothing for the
 * caller to act on and nothing in the response for an operator to read. The audit
 * on 2026-09-06 observed 11 such empty 500s in a single sweep.
 *
 * What this deliberately does NOT do: it does not install set_error_handler().
 * inc/error.php promotes every notice to an ErrorException, and the PPR/PPCL code
 * is full of `catch (Throwable) { /* ignore *\/ }` blocks — promoting notices there
 * would let those blocks swallow a much larger class of problem silently. This file
 * only reports things that were already fatal.
 */

if (!defined('WCC_API_FATAL_INSTALLED')) {
    define('WCC_API_FATAL_INSTALLED', 1);

    // 1. Uncaught exceptions -> a JSON envelope the callers already understand,
    //    plus the real detail in the log.
    set_exception_handler(function (Throwable $e): void {
        error_log('[WCC API Uncaught] ' . get_class($e) . ': ' . $e->getMessage()
                  . ' in ' . $e->getFile() . ':' . $e->getLine());
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'Uncaught ' . get_class($e) . ': ' . $e->getMessage() . "\n");
            exit(1);
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=UTF-8');
        }
        /* the English when even the language layer cannot run: this is the last thing the request does */
        $message = 'Server error. The detail has been logged.';
        try {
            if (function_exists('__')) { $message = __('api.msg.server_error_logged'); }
        } catch (Throwable $e) {
            error_log('[WCC api_fatal] the message could not be translated: ' . $e->getMessage());
        }
        echo json_encode([
            'status'  => 'error',
            'success' => false,
            'message' => $message,
        ]);
        exit;
    });

    // 2. True fatals (E_ERROR, OOM, timeout) never reach an exception handler.
    //    Log them so an empty 500 is at least explainable after the fact.
    register_shutdown_function(function (): void {
        $e = error_get_last();
        if ($e === null) {
            return;
        }
        $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (!in_array($e['type'], $fatal, true)) {
            return;
        }
        error_log('[WCC API Shutdown Fatal] ' . $e['message']
                  . ' in ' . $e['file'] . ':' . $e['line']);
    });
}
