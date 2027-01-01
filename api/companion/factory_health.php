<?php
/**
 * Companion — factory health snapshot (read-only).
 *
 * The engine's count (inc/kpi.php wcc_kpi_available_now), the same as the Factory Health panel on _maint/active_tickets.php:
 *   total_machines = machines in service now: ONLINE, not retired, no placeholder
 *   down_machines  = those with a live ticket, a machine-check ticket not counted
 *   health_pct     = (total - down) / total * 100  (100 if no equipment)
 *   band: healthy ≥90, degraded ≥75, critical <75
 *
 * GET → { status, data: { health_pct, band, total_machines, down_machines,
 *         live_tickets, by_status, updated_at } }
 */
require_once __DIR__ . '/../../inc/session.php';
header('Content-Type: application/json');

require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/api_guard.php';

$pdo = get_wcc_db_connection();

// Companion may arrive with PHPSESSID (loginForm) OR Basic Auth only.
/* Basic: the sign-in throttle every surface shares (none here until 2026-10-12), identity for this
   request only (it used to become a cookie session), refused while the picture passcode is on. */
/* a paired device first (inc/devices.php): the companion's way in while the passcode is on */
require_once __DIR__ . '/../../inc/devices.php';
if (wcc_device_token_from_request() !== '') {
    $dev = wcc_device_auth($pdo);
    if (!$dev['ok']) {
        [$code, $msg] = wcc_device_refusal($dev);
        http_response_code($code);
        echo json_encode(['status' => 'error', 'message' => $msg]);
        exit;
    }
}
if (!isset($_SESSION['user_id']) && isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])) {
    require_once __DIR__ . '/../../inc/signin.php';
    $basic = wcc_signin_basic($pdo);
    if (!$basic['ok']) {
        http_response_code(wcc_signin_basic_status($basic));
        echo json_encode(['status' => 'error', 'message' => wcc_signin_basic_message($basic)]);
        exit;
    }
}

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);  // was echoing an auth failure with HTTP 200. Audit 2026-09-06
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    api_guard_perm('view_tickets');

    // Live tickets — same filter as active_tickets.php dashboard
    $stmt = $pdo->query("
        SELECT equip_id, status
        FROM active_tickets
        WHERE status IN ('OPEN', 'ESCALATED', 'PENDING', 'HOLD')
    ");
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    require_once __DIR__ . '/../../inc/kpi.php';
    $health = wcc_kpi_available_now($pdo);
    $total_machines = $health['total'];

    $by_status = [
        'OPEN' => 0,
        'ESCALATED' => 0,
        'PENDING' => 0,
        'HOLD' => 0,
    ];
    foreach ($tickets as $t) {
        $st = strtoupper(trim((string)($t['status'] ?? '')));
        if (isset($by_status[$st])) {
            $by_status[$st]++;
        }
    }
    $down_machines = $health['down'];
    $live_tickets = count($tickets);

    $health_pct = $health['pct'];

    if ($health_pct >= 90) {
        $band = 'healthy';
    } elseif ($health_pct >= 75) {
        $band = 'degraded';
    } else {
        $band = 'critical';
    }

    echo json_encode([
        'status' => 'success',
        'data' => [
            'health_pct' => $health_pct,
            'band' => $band,
            'total_machines' => $total_machines,
            'down_machines' => $down_machines,
            'live_tickets' => $live_tickets,
            'by_status' => $by_status,
            'updated_at' => date('c'),
        ],
    ]);
} catch (Throwable $e) {
    echo json_encode(['status' => 'error', 'message' => 'Database error']);
}
