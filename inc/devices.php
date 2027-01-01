<?php
/**
 * Paired devices (migration 0057): how the companion app signs in when the picture passcode is on.
 *
 * Pairing happens on the web, inside a full sign-in (password and passcode): My Profile issues a device
 * token, shown once as a QR code. The phone presents it on every request in the header
 *     X-WCC-Device: WCD-<device_id>-<48 hex>
 * (or "Authorization: Bearer WCD-..."). A valid token gives the request its owner's identity for that
 * request only - no session, no cookie - and counts as having answered the second factor, because the
 * pairing required it. A password is never sent again.
 *
 * Only the token's SHA-256 is stored; a token that was never issued, belongs to a revoked device or to an
 * account that is no longer active, or whose owner must change their password, is refused. A wrong token
 * counts against the shared sign-in throttle like a wrong password. Every pairing and revocation is
 * audited; use is recorded as last_used_at (at most once a minute) on the device row.
 */
require_once __DIR__ . '/db.php';

const WCC_DEVICE_TOKEN_RE = '/^WCD-(\d{1,10})-([0-9a-f]{48})$/';
const WCC_DEVICE_MAX_PER_USER = 10;

/** The device token this request presents, or '' when it presents none. */
function wcc_device_token_from_request(): string
{
    $h = trim((string)($_SERVER['HTTP_X_WCC_DEVICE'] ?? ''));
    if ($h === '') {
        $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if (stripos($auth, 'Bearer ') === 0) { $h = trim(substr($auth, 7)); }
    }
    return str_starts_with($h, 'WCD-') ? $h : '';
}

/**
 * Pair a new device for $userId (the signed-in person, on My Profile). Returns the token, to be shown ONCE.
 *
 * @return array{ok:bool, token:?string, device_id:?int, error:?string}  error: label | limit | db
 */
function wcc_device_pair(PDO $pdo, int $userId, string $label): array
{
    $label = trim(preg_replace('/\s+/', ' ', $label) ?? '');
    if ($label === '' || mb_strlen($label) > 80) {
        return ['ok' => false, 'token' => null, 'device_id' => null, 'error' => 'label'];
    }
    $n = $pdo->prepare('SELECT COUNT(*) FROM user_devices WHERE user_id = ? AND revoked_at IS NULL');
    $n->execute([$userId]);
    if ((int)$n->fetchColumn() >= WCC_DEVICE_MAX_PER_USER) {
        return ['ok' => false, 'token' => null, 'device_id' => null, 'error' => 'limit'];
    }
    try {
        $secret = bin2hex(random_bytes(24));
        /* the id is part of the token, so the row goes in first with a placeholder hash that matches nothing */
        $pdo->prepare('INSERT INTO user_devices (user_id, label, token_hash) VALUES (?, ?, ?)')
            ->execute([$userId, $label, hash('sha256', 'unissued:' . $secret)]);
        $id = (int)$pdo->lastInsertId();
        $token = 'WCD-' . $id . '-' . $secret;
        $pdo->prepare('UPDATE user_devices SET token_hash = ? WHERE device_id = ?')->execute([hash('sha256', $token), $id]);
    } catch (PDOException $e) {
        error_log('[WCC devices] pairing failed: ' . $e->getMessage());
        return ['ok' => false, 'token' => null, 'device_id' => null, 'error' => 'db'];
    }
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('device.pair', 'user_devices', (string)$id, null, ['user_id' => $userId, 'label' => $label], 'Companion device paired');
    return ['ok' => true, 'token' => $token, 'device_id' => $id, 'error' => null];
}

/** @return list<array<string,mixed>> the person's devices, newest first, revoked ones included */
function wcc_device_list(PDO $pdo, int $userId): array
{
    $st = $pdo->prepare('SELECT device_id, label, created_at, last_used_at, last_ip, revoked_at, revoke_reason
                           FROM user_devices WHERE user_id = ? ORDER BY revoked_at IS NULL DESC, device_id DESC');
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Revoke one device of $userId. False when it is not theirs or already revoked. */
function wcc_device_revoke(PDO $pdo, int $userId, int $deviceId, int $actorId, string $reason): bool
{
    $st = $pdo->prepare('UPDATE user_devices SET revoked_at = NOW(), revoked_by = ?, revoke_reason = ?
                          WHERE device_id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([$actorId, mb_substr($reason, 0, 120), $deviceId, $userId]);
    if ($st->rowCount() < 1) { return false; }
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('device.revoke', 'user_devices', (string)$deviceId, null, ['user_id' => $userId, 'reason' => $reason], 'Companion device revoked');
    return true;
}

/** Revoke every live device of $userId (a password reset implies the old trust is gone). Returns the count. */
function wcc_device_revoke_all(PDO $pdo, int $userId, int $actorId, string $reason): int
{
    $st = $pdo->prepare('UPDATE user_devices SET revoked_at = NOW(), revoked_by = ?, revoke_reason = ?
                          WHERE user_id = ? AND revoked_at IS NULL');
    $st->execute([$actorId, mb_substr($reason, 0, 120), $userId]);
    $n = $st->rowCount();
    if ($n > 0) {
        require_once __DIR__ . '/audit.php';
        wcc_audit_log('device.revoke_all', 'user', (string)$userId, null, ['devices' => $n, 'reason' => $reason], 'Companion devices revoked');
    }
    return $n;
}

/**
 * Authenticate this request by its device token, if it presents one.
 *
 * reason: none (no token presented - the caller tries its other credentials) | ok | invalid | throttled |
 *         inactive | password_change
 * On ok the request carries its owner's identity for this request only (wcc_signin_request_only) with the
 * second factor counted as answered.
 *
 * @return array{ok:bool, reason:string}
 */
function wcc_device_auth(PDO $pdo): array
{
    $token = wcc_device_token_from_request();
    if ($token === '') { return ['ok' => false, 'reason' => 'none']; }
    require_once __DIR__ . '/signin.php';
    /* David 2026-10-22: a VALID key passes on a throttled address - phones and PCs on one factory Wi-Fi share an
       address, and one person's mistyped passwords used to lock every paired phone out. A wrong key is still refused
       while the address is throttled, and still counts, so guessing is no faster than before. */
    [$tries] = wcc_rate_status('login', WCC_SIGNIN_WINDOW);
    $throttled = $tries >= WCC_SIGNIN_MAX_TRIES;

    $row = false;
    if (preg_match(WCC_DEVICE_TOKEN_RE, $token, $m)) {
        $st = $pdo->prepare('SELECT d.device_id, d.token_hash, d.revoked_at, d.last_used_at, u.*
                               FROM user_devices d JOIN users u ON u.user_id = d.user_id
                              WHERE d.device_id = ?');
        $st->execute([(int)$m[1]]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row || $row['revoked_at'] !== null || !hash_equals((string)$row['token_hash'], hash('sha256', $token))) {
        wcc_rate_hit('login', WCC_SIGNIN_WINDOW);
        return ['ok' => false, 'reason' => $throttled ? 'throttled' : 'invalid'];
    }
    $status = strtolower(trim((string)($row['status'] ?? 'active')));
    if ($status !== '' && $status !== 'active') { return ['ok' => false, 'reason' => 'inactive']; }
    if (!empty($row['must_change_password'])) { return ['ok' => false, 'reason' => 'password_change']; }

    /* last use, at most once a minute - a phone polling every few seconds must not write on every call.
       Judged on the DB clock, the clock that stamped it. */
    try {
        require_once __DIR__ . '/ratelimit.php';
        $pdo->prepare('UPDATE user_devices SET last_used_at = NOW(), last_ip = ?
                         WHERE device_id = ? AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 1 MINUTE)')
            ->execute([substr(wcc_client_ip(), 0, 45), (int)$row['device_id']]);
    } catch (PDOException $e) { /* bookkeeping only */ }
    wcc_signin_request_only($row);
    $_SESSION['2fa_verified'] = true;          /* the pairing required the passcode */
    $_SESSION['wcc_device_id'] = (int)$row['device_id'];
    $GLOBALS['wcc_device_verified_now'] = true;   /* inc/csrf.php: a header-borne credential that authenticated */
    return ['ok' => true, 'reason' => 'ok'];
}

/**
 * X-17: the phone that holds a device token ends its own pairing (the companion's Sign Out). Only the device the
 * token names is revoked - never another of its owner's - by its owner, with the reason 'Signed out on the phone',
 * audited as device.revoke under the owner's name. Holding a valid key is enough: an inactive account or one that must
 * change its password may still give its key up, since that only takes access away. A token that is wrong, unknown or
 * already revoked is refused like any other (reason invalid, counted against the sign-in throttle), so a second
 * Sign Out of the same key answers as a revoked key does; a valid key still passes on a throttled address.
 *
 * @return array{ok:bool, reason:string, device_id?:int}  reason: ok | none | invalid | throttled
 */
function wcc_device_unpair_self(PDO $pdo): array
{
    $token = wcc_device_token_from_request();
    if ($token === '') { return ['ok' => false, 'reason' => 'none']; }
    require_once __DIR__ . '/signin.php';
    [$tries] = wcc_rate_status('login', WCC_SIGNIN_WINDOW);
    $throttled = $tries >= WCC_SIGNIN_MAX_TRIES;

    $row = false;
    if (preg_match(WCC_DEVICE_TOKEN_RE, $token, $m)) {
        $st = $pdo->prepare('SELECT d.device_id, d.token_hash, d.revoked_at, u.*
                               FROM user_devices d JOIN users u ON u.user_id = d.user_id
                              WHERE d.device_id = ?');
        $st->execute([(int)$m[1]]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row || $row['revoked_at'] !== null || !hash_equals((string)$row['token_hash'], hash('sha256', $token))) {
        wcc_rate_hit('login', WCC_SIGNIN_WINDOW);
        return ['ok' => false, 'reason' => $throttled ? 'throttled' : 'invalid'];
    }
    wcc_signin_request_only($row);   /* the audit row names the owner; nothing is written back to a session */
    $uid = (int)$row['user_id'];
    $id = (int)$row['device_id'];
    if (!wcc_device_revoke($pdo, $uid, $id, $uid, 'Signed out on the phone')) {
        return ['ok' => false, 'reason' => 'invalid'];   /* revoked in between, by its owner or an administrator */
    }
    return ['ok' => true, 'reason' => 'ok', 'device_id' => $id];
}

/** HTTP status and message for a refused device token. */
function wcc_device_refusal(array $r): array
{
    return match ($r['reason']) {
        'throttled'       => [429, 'Too many failed sign-ins from this address. Try again later.'],
        'inactive'        => [403, 'Forbidden: account is inactive or pending.'],
        'password_change' => [403, 'This account must change its password first: sign in on the web.'],
        default           => [401, 'This device is not paired, or its pairing was revoked. Pair it again from My Profile.'],
    };
}
