<?php


require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * WCC Error Handling Helpers
 *
 * Provides consistent, user-friendly error messages while logging real details.
 * 
 * Usage:
 *   require_once __DIR__ . '/error.php';
 *   wcc_user_error("Could not save the ticket. Please try again.");
 *
 * For development you can set WCC_DEBUG=true in your environment to show more details.
 */

if (!defined('WCC_DEBUG')) {
    define('WCC_DEBUG', false); // Set to true in development only
}

/**
 * Show a friendly error to the user and log the real issue.
 *
 * @param string $userMessage   Message shown to the end user
 * @param string $logDetails    Technical details (will be logged, never shown unless debug)
 * @param int    $statusCode    HTTP status (default 500)
 */
function wcc_user_error(string $userMessage, string $logDetails = '', int $statusCode = 500): never
{
    if ($logDetails) {
        error_log("[WCC Error] " . $logDetails);
    }

    /*
     * A constraint the database enforces is not a server fault. Duplicate codes, deleting a
     * vendor that purchase orders still point at, a value the CHECK constraints refuse - each
     * of these is the database doing its job, and each used to reach the user as HTTP 500
     * "Something went wrong" with no hint of what to change. Found 2026-09-16 when the ZAP
     * spider submitted real forms: five admin pages crashed on 1062 / 1451 / 4025.
     *
     * Only the default 500 is reinterpreted - a caller that chose a status keeps it - and only
     * for SQLSTATE 23000 with a driver code we can explain. Everything else is unchanged.
     */
    if ($statusCode === 500 && preg_match('/SQLSTATE\[23000\].*?\b(1062|1451|1452|4025)\b/s', $logDetails, $m)) {
        $explain = [
            '1062' => [409, __('error.db.1062')],
            '1451' => [409, __('error.db.1451')],
            '1452' => [422, __('error.db.1452')],
            '4025' => [422, __('error.db.4025')],
        ][$m[1]];
        $statusCode  = $explain[0];
        /* the caller's message may end in any script's full stop (。 । ۔), and a byte-wise rtrim
           with multibyte characters in its list would cut into other characters */
        $userMessage = __('error.with_reason', ['message' => (string)preg_replace('/[\s.:。．।۔]+$/u', '', $userMessage), 'reason' => $explain[1]]);
    }

    /* No database: say that, as 503, and leave out the menu, which is built from it - it failed inside this page and left people a blank one
       (2027-01-01). The API answers stay as they were: clients read their status. */
    $dbDown = class_exists('WccDatabase', false) && WccDatabase::$unreachable && strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') === false;
    if ($dbDown && $statusCode === 500) {
        $statusCode = 503;
        $userMessage = __('api.msg.database_unavailable');
    }

    if (!headers_sent()) { http_response_code($statusCode); }   /* a page that fails after its first byte has already sent one */

    // For API calls, return JSON
    if (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false || 
        (isset($_SERVER['HTTP_ACCEPT']) && strpos((string)$_SERVER['HTTP_ACCEPT'], 'application/json') !== false)) {
        
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'message' => $userMessage,
            'error_code' => $statusCode
        ]);
        exit;
    }

    // For regular pages.
    // NOTE: deliberately self-contained (no inc/head.php) — this can fire
    // mid-render on a broken page, so it must not depend on page state.
    require_once __DIR__ . '/version.php';
    ?>
    <!DOCTYPE html>
    <html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= wcc_locale_dir() ?>">
    <head>
    <?= wcc_csp_script_tag() ?>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= __e('inc.error.error_wcc') ?></title>
        <link rel="stylesheet" href="/css/global.css?v=<?= WCC_UI_VERSION ?>">
        <style nonce="<?= WCC_CN ?>">
            .error-container {
                max-width: 600px;
                margin: 80px auto;
                padding: 30px;
                background: var(--panel-bg);
                border: 1px solid var(--panel-border);
                border-radius: var(--radius-md);
                text-align: center;
            }
            .error-icon { font-size: 3em; margin-bottom: 15px; }
            .error-title { color: var(--danger); margin-bottom: 10px; }
        </style>
    </head>
    <body>
        <?php 
        // Try to include nav if possible
        if (!$dbDown && file_exists(__DIR__ . '/../nav.php')) {
            include __DIR__ . '/../nav.php'; 
        }
        ?>
        <div class="dashboard-container">
            <div class="error-container">
                <div class="error-icon">⚠️</div>
                <?php /* "Something went wrong" is reserved for real faults - the HTTP sweeps treat
                         that phrase as a crash signature. A refused input is not one. */ ?>
                <?php /* data-wcc-fault is what the sweeps match: the heading is translated, the marker is not */ ?>
                <h2 class="error-title" data-wcc-fault="<?= $statusCode >= 500 ? 'server' : 'refused' ?>"><?= $statusCode >= 500 ? __e('error.fault_title') : __e('error.refused_title') ?></h2>
                <p><?= htmlspecialchars($userMessage) ?></p>
                
                <?php if (WCC_DEBUG && $logDetails): ?>
                    <details data-cn="<?= WCC_CN ?>" data-css="margin-top: 20px; text-align: left; font-size: var(--fs-sm);">
                        <summary><?= __e('inc.error.technical_details_debug_mode') ?></summary>
                        <pre data-cn="<?= WCC_CN ?>" data-css="background: var(--surface-1); padding: 10px; border-radius: var(--radius-sm); overflow: auto;"><?= htmlspecialchars($logDetails) ?></pre>
                    </details>
                <?php endif; ?>
                
                <?php if ($statusCode >= 500): ?>
                <p data-cn="<?= WCC_CN ?>" data-css="margin-top: 25px; font-size: 0.9em; color: var(--text-secondary);">
                    <?= __e('inc.error.if_this_keeps_happening_please') ?>
                </p>
                <?php endif; ?>
                
                <?php if ($statusCode >= 500): ?>
                <a href="/index.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;"><?= __e('error.back_to_hub') ?></a>
                <?php else: ?>
                <a href="#" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;" data-on-click="history.back(); return false"><?= __e('error.go_back_correct') ?></a>
                <?php endif; ?>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

/**
 * Global exception handler
 */
set_exception_handler(function (Throwable $e) {
    $message = __('error.unexpected');
    $details = $e->getMessage() . "\n" . $e->getTraceAsString();
    
    // Log to PHP error log
    error_log("[WCC Uncaught Exception] " . $details);
    
    wcc_user_error($message, $details);
});

/**
 * True fatals (E_ERROR, out of memory, max_execution_time) never reach either
 * handler above — PHP just stops, and with display_errors Off the response is a
 * blank page. Without this the only trace was an empty body. Audit 2026-09-06.
 */
register_shutdown_function(function (): void {
    $e = error_get_last();
    if ($e === null) {
        return;
    }
    if (!in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    error_log('[WCC Shutdown Fatal] ' . $e['message'] . ' in ' . $e['file'] . ':' . $e['line']);
});

/**
 * Convert PHP errors to exceptions (so they go through the handler)
 */
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
