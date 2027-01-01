<?php
/**
 * A request this server makes to ITSELF: the REST v1 gateways proxying a legacy endpoint
 * (api/_rest_kit.php) and the PPR/PPCL manuals' live health line.
 *
 * It mirrors the request being served - same scheme and port, on loopback, with the same
 * X-Forwarded-Proto - so whatever let that request through lets this one through too: TLS on
 * this Apache (the XAMPP install), or a TLS-terminating proxy in front of a plain-HTTP container
 * (the Docker demo: Caddy -> app:80). Until 2026-10-12 it was hardcoded https://127.0.0.1 with a
 * path cut at "/htdocs/" - both true only on the development box.
 *
 * WCC_SELF_BASE_URL (e.g. "http://127.0.0.1:8080") overrides the base for a deployment where the
 * server cannot reach itself the way the client reached it.
 */

if (!function_exists('wcc_self_url')) {

    /** The application's root directory, forward slashes, no trailing slash. */
    function wcc_self_root(): string
    {
        return rtrim(str_replace('\\', '/', (string)realpath(dirname(__DIR__))), '/');
    }

    /** The URL prefix the application is served under: "" at the web root, "/wcc" in a subfolder. */
    function wcc_self_url_prefix(): string
    {
        $root = wcc_self_root();
        $self = str_replace('\\', '/', (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')));
        $name = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        if ($root === '' || $self === '' || $name === '' || stripos($self, $root . '/') !== 0) {
            return '';
        }
        $rel = substr($self, strlen($root));                 /* "/api/ppr/v1/index.php" */
        if (strlen($name) >= strlen($rel) && strcasecmp(substr($name, -strlen($rel)), $rel) === 0) {
            return substr($name, 0, strlen($name) - strlen($rel));
        }
        return '';
    }

    /** "/api/ppr/logs.php" for a file inside the application; throws for anything outside it. */
    function wcc_self_path(string $absPath): string
    {
        $root = wcc_self_root();
        $file = str_replace('\\', '/', (string)(realpath($absPath) ?: $absPath));
        if ($root === '' || stripos($file, $root . '/') !== 0) {
            throw new RuntimeException('Not a file of this application: ' . basename($absPath));
        }
        return wcc_self_url_prefix() . substr($file, strlen($root));
    }

    /** Scheme, loopback host and port of the request being served (https://127.0.0.1 from the CLI). */
    function wcc_self_base(): string
    {
        $override = getenv('WCC_SELF_BASE_URL');
        if (is_string($override) && preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+$#', rtrim($override, '/')) === 1) {
            return rtrim($override, '/');
        }
        if (!isset($_SERVER['SERVER_PORT'])) {
            return 'https://127.0.0.1';                      /* CLI: the development box */
        }
        $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        $port = (int)$_SERVER['SERVER_PORT'];
        $default = $https ? 443 : 80;
        return ($https ? 'https' : 'http') . '://127.0.0.1' . ($port > 0 && $port !== $default ? ':' . $port : '');
    }

    /** Full URL of an application file, as this server can reach it right now. */
    function wcc_self_url(string $absPath, string $query = ''): string
    {
        return wcc_self_base() . wcc_self_path($absPath) . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Headers that make the loopback request look like the one being served: the forwarded scheme,
     * for a proxy-aware HTTPS check behind a TLS-terminating proxy. Validated, so a client cannot
     * smuggle a header line through it. The Host is deliberately NOT forwarded: over TLS the SNI name
     * is 127.0.0.1, and a different Host can be answered 421 Misdirected Request.
     *
     * @return list<string>
     */
    function wcc_self_headers(): array
    {
        $out = [];
        $proto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($proto === 'https' || $proto === 'http') {
            $out[] = 'X-Forwarded-Proto: ' . $proto;
        }
        return $out;
    }
}
