<?php
/**
 * WCC CMMS — brute-force throttle.
 *
 * Uses the `rate_limit` table that already shipped in the schema but was never
 * wired to anything. Fixed-window counter keyed on (ip_address, endpoint).
 *
 * Fail-open by design: a DB hiccup must never lock a technician out of the
 * shop-floor terminal. It stops password-guessing, it is not an access gate.
 */

require_once __DIR__ . '/db.php';

/**
 * Is $ip inside $cidr ("10.0.0.0/8", or a bare address)? IPv4 only — enough for
 * naming a container network or a loopback proxy.
 */
function wcc_ip_in_cidr(string $ip, string $cidr): bool
{
    $cidr = trim($cidr);
    if ($cidr === '') return false;
    if (!str_contains($cidr, '/')) return $ip === $cidr;

    [$net, $bits] = explode('/', $cidr, 2);
    $ipL  = ip2long($ip);
    $netL = ip2long($net);
    $bits = (int)$bits;
    if ($ipL === false || $netL === false || $bits < 0 || $bits > 32) return false;

    $mask = $bits === 0 ? 0 : (-1 << (32 - $bits)) & 0xFFFFFFFF;
    return (($ipL & $mask) === ($netL & $mask));
}

/**
 * Best-effort client IP.
 *
 * X-Forwarded-For is trivially spoofed, so it is honoured ONLY when the request
 * actually arrives from a proxy we operate — listed in WCC_TRUSTED_PROXIES
 * (comma-separated IPs/CIDRs; docker-compose sets it when Caddy fronts the app).
 * With the variable unset — the normal LAN install — behaviour is unchanged and
 * the header is ignored completely.
 *
 * This matters: behind a reverse proxy every visitor shares the proxy's address,
 * so without it one person failing a login would throttle everybody.
 */
function wcc_client_ip(): string
{
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

    /* The REST v1 gateways (api/_rest_kit.php rest_legacy_call) serve a route by calling the legacy endpoint over
       loopback, so every v1 caller arrived as 127.0.0.1: anonymous LAN callers of /api/ppr/v1/health and
       /api/ppcl/v1/health got the loopback-only detail (user count, database name, record counter - A35's
       protected payload), and every device login through v1 shared one failed-login throttle (2026-10-14). The
       gateway now names the client it is serving in X-WCC-Gateway-Client, set by the gateway itself (it forwards
       no other client header). It is believed ONLY when the direct peer is this machine - a remote caller who
       sends the header is judged by its own address as before. */
    if (in_array($remote, ['127.0.0.1', '::1', '0:0:0:0:0:0:0:1'], true)) {
        $gw = trim((string)($_SERVER['HTTP_X_WCC_GATEWAY_CLIENT'] ?? ''));
        if ($gw !== '' && filter_var($gw, FILTER_VALIDATE_IP)) { return substr($gw, 0, 45); }
    }

    $trusted = getenv('WCC_TRUSTED_PROXIES');
    if ($trusted !== false && $trusted !== '') {
        foreach (explode(',', $trusted) as $range) {
            if (!wcc_ip_in_cidr($remote, $range)) continue;
            $fwd = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
            if ($fwd === '') break;
            $client = trim(explode(',', $fwd)[0]);          // left-most = original client
            if (filter_var($client, FILTER_VALIDATE_IP)) return substr($client, 0, 45);
            break;
        }
    }
    return substr($remote, 0, 45);
}

/**
 * Current strike count for this IP+endpoint, or 0 once the window has rolled over.
 * Returns [count, seconds_until_window_resets].
 */
function wcc_rate_status(string $endpoint, int $windowSeconds = 900): array
{
    try {
        $pdo = get_wcc_db_connection();
        $st = $pdo->prepare("SELECT request_count, window_start FROM rate_limit WHERE ip_address = ? AND endpoint = ?");
        $st->execute([wcc_client_ip(), $endpoint]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [0, 0];

        $age = time() - (int)$row['window_start'];
        if ($age >= $windowSeconds) return [0, 0];           // stale window = clean slate
        return [(int)$row['request_count'], $windowSeconds - $age];
    } catch (Throwable $e) {
        return [0, 0];                                        // fail open
    }
}

/** True when this IP has burned through its allowance. */
function wcc_rate_blocked(string $endpoint, int $max = 10, int $windowSeconds = 900): bool
{
    [$count] = wcc_rate_status($endpoint, $windowSeconds);
    return $count >= $max;
}

/** Record one failure; starts a fresh window if the previous one expired. */
function wcc_rate_hit(string $endpoint, int $windowSeconds = 900): void
{
    try {
        $pdo = get_wcc_db_connection();
        $now = time();
        // ON DUPLICATE KEY rides the existing unique(ip_address, endpoint) index, so
        // this is a single atomic statement — no read-then-write race between attempts.
        $pdo->prepare(
            "INSERT INTO rate_limit (ip_address, endpoint, window_start, request_count)
             VALUES (?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE
                request_count = IF(? - window_start >= ?, 1, request_count + 1),
                window_start  = IF(? - window_start >= ?, ?, window_start)"
        )->execute([wcc_client_ip(), $endpoint, $now, $now, $windowSeconds, $now, $windowSeconds, $now]);
    } catch (Throwable $e) {
        // fail open
    }
}

/** Wipe the counter — called after a successful login so honest users never accumulate. */
function wcc_rate_clear(string $endpoint): void
{
    try {
        get_wcc_db_connection()
            ->prepare("DELETE FROM rate_limit WHERE ip_address = ? AND endpoint = ?")
            ->execute([wcc_client_ip(), $endpoint]);
    } catch (Throwable $e) {
        // fail open
    }
}
