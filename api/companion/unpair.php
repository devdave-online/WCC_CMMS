<?php
/**
 * Companion - a phone ends its own pairing (X-17; David 2026-12-11). The app calls it from Sign Out, before it drops
 * its key; offline, it drops the key anyway and tells the person to remove the phone in My Profile.
 *
 * POST, with the phone's device token in X-WCC-Device (or "Authorization: Bearer WCD-..."). No body, no session.
 *   200 {"status":"success","data":{"device_id":N,"unpaired":true}}   that device is revoked; no other is touched
 *   401 {"status":"error","reason":"none"|"invalid","message":...}     no token; or a wrong, unknown or revoked one
 *                                                                      (a second Sign Out of the same key lands here)
 *   429 {"status":"error","reason":"throttled","message":...}          a wrong token from a throttled address
 *   405                                                                not a POST
 * The rule is inc/devices.php wcc_device_unpair_self(); _audit/verify_device_unpair.php proves it.
 */
require_once __DIR__ . '/../../inc/session.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['status' => 'error', 'reason' => 'method', 'message' => 'Use POST.']);
    exit;
}

require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/devices.php';

$r = wcc_device_unpair_self(get_wcc_db_connection());
if ($r['ok']) {
    echo json_encode(['status' => 'success', 'data' => ['device_id' => $r['device_id'], 'unpaired' => true]]);
    exit;
}
[$code, $msg] = match ($r['reason']) {
    'throttled' => [429, 'Too many failed sign-ins from this address. Try again later.'],
    'none'      => [401, 'No device key was sent.'],
    default     => [401, 'This device is not paired, or its pairing was already removed.'],
};
http_response_code($code);
echo json_encode(['status' => 'error', 'reason' => $r['reason'], 'message' => $msg]);
