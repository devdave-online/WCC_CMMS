<?php
/**
 * WCC CMMS — CSRF token helper.
 *
 * State-changing actions that arrive over GET links (?delete_…, ?run_cron) or
 * session-cookie POSTs are vulnerable to cross-site request forgery: a malicious
 * page can make an authenticated browser fire the request. Gating each such
 * action on a per-session token that only our own pages know defeats that.
 *
 * Usage:
 *   require_once __DIR__ . '/csrf.php';
 *   // in a link:   ...&csrf=<?= wcc_csrf_token() ?>
 *   // in a form:   <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
 *   // in a handler: wcc_csrf_require();
 *   // JSON APIs:    wcc_csrf_require_json($body['csrf'] ?? null);  // also checks X-CSRF-Token
 */

if (!function_exists('wcc_csrf_token')) {

    function wcc_csrf_token(): string {
        if (session_status() === PHP_SESSION_NONE) {
            require_once __DIR__ . '/session.php'; // hardened session bootstrap
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /** True if the supplied token matches the session token. */
    function wcc_csrf_valid(?string $token): bool {
        if (session_status() === PHP_SESSION_NONE) {
            require_once __DIR__ . '/session.php';
        }
        return !empty($_SESSION['csrf_token'])
            && is_string($token)
            && $token !== ''
            && hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Resolve token from explicit arg, query/body field, or X-CSRF-Token header.
     */
    function wcc_csrf_from_request(?string $token = null): string {
        if (is_string($token) && $token !== '') {
            return $token;
        }
        if (!empty($_GET['csrf']) && is_string($_GET['csrf'])) {
            return $_GET['csrf'];
        }
        if (!empty($_POST['csrf']) && is_string($_POST['csrf'])) {
            return $_POST['csrf'];
        }
        $hdr = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        return is_string($hdr) ? $hdr : '';
    }

    /**
     * True when the caller is an API client (companion app / integrators), not a
     * browser form/fetch that relies only on the session cookie.
     *
     * Every exemption needs a credential that AUTHENTICATED this request: a header that merely
     * looks right switches nothing off. Browser pages keep using CSRF tokens.
     */
    function wcc_csrf_is_api_client_request(): bool {
        /* Basic and Bearer used to exempt a request by their mere presence: "Authorization: Bearer junk",
           or a wrong Basic password, next to a signed-in cookie switched CSRF off (found 2026-10-13; not
           reachable from a browser - a cross-site page cannot add the header without a preflight - but the
           same shape as G62 below). Now Basic counts only as the companion app sends it: the session's own
           account and password, the app having signed in with the form. That check runs under the
           re-authentication throttle, so it is no password oracle for somebody holding a stolen cookie.
           Bearer counts only as a paired device token that authenticated (below). */
        if (wcc_csrf_basic_matches_session()) {
            return true;
        }
        /* An X-API-Key exempts a request only if it AUTHENTICATES (G62).
           This used to be `strlen($apiKey) >= 32` - a length test, never checked against
           users.api_key - so thirty-two arbitrary characters switched CSRF enforcement off for
           that request. It was not reachable from a browser, because a cross-site request cannot
           add a custom header without a CORS preflight and every endpoint here answers a foreign
           Origin with no Access-Control-Allow-Origin; but that is one permissive header away from
           an application-wide bypass, and this tree has already made exactly that mistake once
           (api/ppr/db.php reflected HTTP_ORIGIN with Allow-Credentials until 2026-09-06).
           Now the key is resolved to a user. Anything unexpected - a malformed key, no matching
           row, a database fault - falls through to `false`, which REQUIRES the token: the safe
           direction is to ask for CSRF, not to skip it. */
        $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
        if (is_string($apiKey) && strlen($apiKey) >= 32 && wcc_csrf_api_key_resolves($apiKey)) {
            return true;
        }
        /* a paired device's X-WCC-Device token, only once it has AUTHENTICATED this request (inc/devices.php) -
           the same rule as the API key: a header that merely looks right switches nothing off */
        if (!empty($GLOBALS['wcc_device_verified_now'])) {
            return true;
        }
        return false;
    }

    /**
     * Do this request's Basic credentials belong to the account its session is signed in as?
     * False when no Basic credentials were sent, no session is signed in, the login names somebody
     * else, or the password is wrong (counted against the 'reauth' throttle of this address, and
     * refused outright once it is exhausted). Asked once per request.
     */
    function wcc_csrf_basic_matches_session(): bool
    {
        static $memo = null;
        if ($memo !== null) { return $memo; }
        $user = $_SERVER['PHP_AUTH_USER'] ?? null;
        $pass = $_SERVER['PHP_AUTH_PW'] ?? null;
        if (!is_string($user) || $user === '') {
            $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
            if (preg_match('/^\s*Basic\s+(\S+)/i', $auth, $m) === 1) {
                $dec = base64_decode($m[1], true);
                if (is_string($dec) && str_contains($dec, ':')) { [$user, $pass] = explode(':', $dec, 2); }
            }
        }
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if (!is_string($user) || $user === '' || !is_string($pass) || $pass === '' || $uid <= 0) {
            return $memo = false;
        }
        try {
            require_once __DIR__ . '/db.php';
            require_once __DIR__ . '/signin.php';
            $pdo = get_wcc_db_connection();
            $st = $pdo->prepare('SELECT username, badge_number FROM users WHERE user_id = ?');
            $st->execute([$uid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)
                || ($user !== (string)$row['username'] && ($row['badge_number'] === null || $user !== (string)$row['badge_number']))) {
                return $memo = false;
            }
            return $memo = wcc_signin_reauth($pdo, $uid, $pass);
        } catch (Throwable $e) {
            error_log('[WCC csrf] could not check Basic credentials: ' . $e->getMessage());
            return $memo = false;      /* fail CLOSED: require the token */
        }
    }

    /**
     * Does this X-API-Key belong to an active account?
     *
     * Deliberately cheap and deliberately quiet: it is asked on every state-changing request that
     * presents the header, and it must never be the reason a page 500s. The key format is
     * WCC-<user_id>-<hex>, so the row is found by primary key and the stored value is decrypted
     * and compared - the same check auth.php's headless-agent branch performs.
     */
    function wcc_csrf_api_key_resolves(string $apiKey): bool
    {
        if (!preg_match('/^WCC-(\d+)-[a-f0-9]+$/i', $apiKey, $m)) { return false; }
        try {
            require_once __DIR__ . '/db.php';
            require_once __DIR__ . '/crypto.php';
            $pdo = get_wcc_db_connection();
            $st = $pdo->prepare('SELECT api_key, status FROM users WHERE user_id = ? AND api_key IS NOT NULL');
            $st->execute([(int)$m[1]]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) { return false; }
            if (strtolower(trim((string)$row['status'])) !== 'active') { return false; }
            $plain = wcc_decrypt_api_key((string)$row['api_key']);
            return is_string($plain) && $plain !== '' && hash_equals($plain, $apiKey);
        } catch (Throwable $e) {
            error_log('[WCC csrf] could not resolve an X-API-Key: ' . $e->getMessage());
            return false;      /* fail CLOSED: require the token */
        }
    }

    /**
     * Enforce a valid token or stop (plain text — HTML pages / form POSTs).
     */
    function wcc_csrf_require(?string $token = null): void {
        if (wcc_csrf_is_api_client_request()) {
            return;
        }
        if (!wcc_csrf_valid(wcc_csrf_from_request($token))) {
            require_once __DIR__ . '/i18n.php';   /* the refusal in the reader's language */
            http_response_code(403);
            die(__e('csrf.failed_back'));
        }
    }

    /**
     * Enforce a valid token or stop with JSON (legacy /api/* endpoints).
     * Pass $body['csrf'] when the client embeds the token in the JSON body;
     * X-CSRF-Token header is always accepted as well.
     *
     * Skipped for Basic/Bearer API clients (WCC Companion app).
     */
    function wcc_csrf_require_json(?string $token = null): void {
        if (wcc_csrf_is_api_client_request()) {
            return;
        }
        if (!wcc_csrf_valid(wcc_csrf_from_request($token))) {
            require_once __DIR__ . '/i18n.php';   /* the refusal in the reader's language */
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'status'  => 'error',
                'success' => false,
                'message' => __('csrf.failed_reload'),
            ]);
            exit;
        }
    }
}
