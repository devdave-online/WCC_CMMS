<?php
/**
 * Who may see a DETAILED health response?
 *
 * A35. Both module health endpoints answered anonymously with per-table row counts and the
 * database name - PPR included the user count, which is the seat count of the installation.
 * Neither is catastrophic on its own; both are inventory disclosure to anyone who can reach
 * the server, which is not what a health endpoint is for.
 *
 * The standard shape for this is a two-tier response, and it is what every ops stack
 * expects: a liveness probe returns "am I up" to anyone, and detail is privileged. So:
 *
 *   liveness (always)  status, service, ok, time
 *   detail (privileged) row counts, meta, database name
 *
 * PRIVILEGED means one of two things:
 *
 *   1. the request came from LOOPBACK: the natural home for detailed diagnostics - a
 *      monitoring agent on the box gets them, the network does not. (The module manual
 *      pages that fetched their counts this way were retired into the in-app manual on
 *      2026-10-29.)
 *
 *   2. the caller is AUTHENTICATED and holds the module's view permission, which is how the
 *      PPCL studio's own health call gets the detail it renders.
 *
 * The loopback test asks wcc_client_ip() (inc/ratelimit.php): REMOTE_ADDR, or the left-most
 * X-Forwarded-For ONLY when the direct peer is listed in WCC_TRUSTED_PROXIES. Forwarded headers
 * are otherwise ignored - they are set by the client unless a proxy overwrites them, so trusting
 * one turns a loopback check into "anyone who sends a header". Until 2026-10-12 it read
 * REMOTE_ADDR alone, which a reverse proxy on the SAME machine (nginx/IIS in front of Apache)
 * turned into "every visitor is loopback"; with that proxy listed, visitors are themselves again.
 */

if (!function_exists('wcc_health_is_loopback')) {
    /**
     * Is this request from the machine itself?
     * The client as the rate limiter sees it - see the note above on forwarded headers.
     */
    function wcc_health_is_loopback(): bool
    {
        require_once __DIR__ . '/ratelimit.php';
        $ip = wcc_client_ip();
        return $ip === '127.0.0.1' || $ip === '::1' || $ip === '0:0:0:0:0:0:0:1';
    }

    /**
     * May this request see the detailed payload?
     *
     * @param callable|null $permCheck A closure returning true if the authenticated caller
     *                                 holds the module's view permission. Passed in rather
     *                                 than called directly so this file stays free of
     *                                 module-specific dependencies.
     */
    function wcc_health_may_see_detail(?callable $permCheck = null): bool
    {
        if (wcc_health_is_loopback()) { return true; }
        if ($permCheck === null)      { return false; }
        try { return (bool)$permCheck(); } catch (Throwable $e) { return false; }
    }

    /**
     * Turn an exception into something safe to return.
     *
     * Both endpoints used to answer with 'Server error: ' . $e->getMessage(), unauthenticated.
     * A PDOException message carries SQLSTATE codes, table and column names, and sometimes
     * the DSN - so the error path leaked more than the success path it was guarding. The
     * detail now goes to the error log, where it is actually useful, and the caller gets a
     * generic message unless it is already entitled to detail.
     */
    function wcc_health_safe_error(Throwable $e, string $service, bool $maySeeDetail): string
    {
        error_log(sprintf('[WCC health:%s] %s', $service, $e->getMessage()));
        return $maySeeDetail
            ? $service . ' health check failed: ' . $e->getMessage()
            : $service . ' health check failed. Detail written to the server log.';
    }
}
