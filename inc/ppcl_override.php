<?php
/**
 * PPCL engineer override approvals, bound on the server (2026-10-13).
 *
 * An out-of-limit value is registered only with an engineer's approval: the engineer types their own password
 * on the operator's device (api/ppcl/auth.php action verifyApprover). Until 2026-10-13 that check returned the
 * engineer's name to the browser, the browser wrote "approved by <engineer>" into the record, and records.php
 * stored whatever it was sent - a hand-built request could name any approver. Under single sign-on the studio
 * could not even ask (it required a module token it never has), so no override was possible at all.
 *
 * Now verifyApprover issues an approval signed with the installation's key (inc/appkey.php) for exactly one
 * caller, configuration, parameter and value. records.php accepts an override only with a valid approval,
 * re-checks that the engineer may still approve, and takes the engineer's identity from the approval - never
 * from the record.
 */
require_once __DIR__ . '/appkey.php';

const PPCL_APPROVAL_TTL = 43200;   /* 12 h: a checklist is filled within one shift */

/** The value an approval is bound to, compared as text: 12.5, "12.50" and "12.5" are the same reading. */
function ppcl_approval_value(mixed $v): string
{
    if (is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
        $s = rtrim(rtrim(sprintf('%.10F', (float)$v), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }
    return is_scalar($v) ? trim((string)$v) : '';
}

function ppcl_approval_key(): string
{
    return hash_hmac('sha256', 'wcc.ppcl.override-approval.v1', wcc_app_key(), true);
}

/**
 * $expiresAt (X-10, David 2026-10-22/28): the end of the shift the approval was given in - an approval, from the queue
 * or the password window alike, is valid until then; null keeps the 12-hour limit alone. Both limits apply.
 * @param array{id:mixed, username:string, displayName?:string} $approver
 */
function ppcl_approval_issue(array $approver, string $callerId, string $processId, string $paramId, mixed $value, ?int $expiresAt = null): string
{
    $claims = [
        'a' => (string)$approver['id'], 'n' => (string)$approver['username'], 'd' => (string)($approver['displayName'] ?? ''),
        'c' => $callerId, 'p' => $processId, 'q' => $paramId, 'v' => ppcl_approval_value($value), 't' => time(),
    ];
    if ($expiresAt !== null) { $claims['x'] = $expiresAt; }
    $b64 = rtrim(strtr(base64_encode((string)json_encode($claims, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    return $b64 . '.' . hash_hmac('sha256', $b64, ppcl_approval_key());
}

/**
 * The approval's claims when it is genuine and matches this configuration, parameter and value - and, unless
 * $callerId is null, this caller within the time limit. Null otherwise.
 *
 * @return array{a:string, n:string, d:string, c:string, p:string, q:string, v:string, t:int}|null
 */
function ppcl_approval_check(string $token, ?string $callerId, string $processId, string $paramId, mixed $value): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 2 || $parts[0] === '' || !hash_equals(hash_hmac('sha256', $parts[0], ppcl_approval_key()), $parts[1])) {
        return null;
    }
    $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
    $c = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($c)) { return null; }
    if (($c['p'] ?? null) !== $processId || ($c['q'] ?? null) !== $paramId || ($c['v'] ?? null) !== ppcl_approval_value($value)) {
        return null;
    }
    if ($callerId !== null) {
        $t = (int)($c['t'] ?? 0);
        if (($c['c'] ?? null) !== $callerId || $t > time() + 60 || $t < time() - PPCL_APPROVAL_TTL) { return null; }
        if (isset($c['x']) && time() > (int)$c['x']) { return null; }   /* past the end of its shift (X-10) */
    }
    return $c;
}
