<?php

require_once __DIR__ . '/../../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * Companion — signed-in user achievements.
 *
 * Read-only. The proficiency ladder comes from People & Competence (inc/pcm_experience.php) since
 * 2026-10-01, in the response shape the installed Android app already parses. Viewing it re-counts
 * the person first when their figures were last counted before today. manual_skills are the person's
 * active credentials (certificates, licences) from PCM; ones awaiting approval are counted in cert_pending.
 *
 * GET → {
 *   status, data: {
 *     ladder, proficiencies[], manual_skills[], summary
 *   }
 * }
 */
require_once __DIR__ . '/../../inc/session.php';
header('Content-Type: application/json');

require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/techident.php';

$pdo = get_wcc_db_connection();

// Companion may arrive with PHPSESSID (loginForm) OR Basic Auth only (/me path).
// Accept either so Profile achievements work after cold start without a web session.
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
/* The per-request checks auth.php applies to every page - account still active, password change,
   picture passcode (inc/session_gate.php). This endpoint never includes auth.php. */
require_once __DIR__ . '/../../inc/session_gate.php';
if (($wccGate = wcc_session_gate(basename(__FILE__))) !== null) {
    http_response_code($wccGate['status']);
    echo json_encode(['status' => 'error', 'message' => $wccGate['message']]);
    exit;
}

$uid = (int)$_SESSION['user_id'];

try {
    $st = $pdo->prepare(
        "SELECT user_id, username, full_name, badge_number, role_level
         FROM users WHERE user_id = ?"
    );
    $st->execute([$uid]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        echo json_encode(['status' => 'error', 'message' => 'User not found']);
        exit;
    }

    /* The proficiency ladder, rebuilt in People & Competence (inc/pcm_experience.php): hours of real work
       on the KPI engine's labour rule, per skill and in total. The field names are the ones the installed
       app parses (they predate the rebuild); tier/tier_icon/tier_color keep their meaning, and each row
       adds the validated level and whether the hours suggest an assessment. */
    require_once __DIR__ . '/../../inc/pcm_experience.php';
    $rows = pcm_experience_of($pdo, $uid);
    $counted = $rows === [] ? '' : min(array_map(static fn($r) => (string)$r['computed_at'], $rows));
    if ($counted === '' || $counted < date('Y-m-d 00:00:00')) {
        try { pcm_experience_refresh($pdo, [$uid]); $rows = pcm_experience_of($pdo, $uid); }
        catch (Throwable $e) { error_log('[WCC companion achievements] ladder refresh failed: ' . $e->getMessage()); }
    }
    $hours = pcm_ladder_hours($pdo);
    $tierMinH = static fn(int $t): int => $t === 0 ? 0 : $hours[$t - 1];
    $tierOut = static fn(int $t): array => [
        'tier' => ucfirst(PCM_LADDER_TIERS[$t]), 'tier_key' => PCM_LADDER_TIERS[$t], 'tier_label' => pcm_ladder_tier_name($t),
        'tier_icon' => PCM_LADDER_ICONS[$t], 'tier_color' => PCM_LADDER_COLORS[$t],
    ];

    $ladderOut = [];
    for ($t = count(PCM_LADDER_TIERS) - 1; $t >= 0; $t--) {
        $o = $tierOut($t);
        $ladderOut[] = ['min' => $tierMinH($t), 'tier' => $o['tier'], 'tier_key' => $o['tier_key'], 'label' => $o['tier_label'],
                        'icon' => $o['tier_icon'], 'color' => $o['tier_color'], 'blurb' => pcm_ladder_tier_blurb($t)];
    }

    $skills = pcm_skills($pdo);
    $levels = [];
    $ps = $pdo->prepare('SELECT skill_id, level, valid_until, requested_level FROM pcm_person_skills WHERE user_id = ?');
    $ps->execute([$uid]);
    foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $r) { $levels[(int)$r['skill_id']] = $r; }

    $proficiencies = [];
    $masterCount = 0;
    $expertCount = 0;
    $readyCount = 0;
    foreach ($rows as $sid => $r) {
        if ($sid === 0 || !isset($skills[$sid]) || (int)$r['minutes'] <= 0) { continue; }
        $sk  = $skills[$sid];
        $std = pcm_ladder_standing((int)$r['minutes'], $hours);
        $t   = $std['tier'];
        $status = pcm_ladder_status((int)$r['minutes'], $levels[$sid] ?? null, $hours);
        $next = null;
        if ($std['next_minutes'] !== null) {
            $n = $tierOut($t + 1);
            $next = ['tier' => $n['tier'], 'tier_key' => $n['tier_key'], 'tier_label' => $n['tier_label'], 'tier_icon' => $n['tier_icon'],
                     'tier_color' => $n['tier_color'], 'min' => $tierMinH($t + 1),
                     'remaining_hours' => round(($std['next_minutes'] - (int)$r['minutes']) / 60, 1)];
        }
        $lvl = isset($levels[$sid]) ? (int)$levels[$sid]['level'] : 0;
        $proficiencies[] = $tierOut($t) + [
            'skill_id' => $sid, 'code' => (string)$sk['code'],
            'category' => (string)($sk['category'] ?: $sk['code']), 'skill_name' => (string)$sk['name'], 'category_icon' => '',
            'hours' => round((int)$r['minutes'] / 60, 1), 'minutes' => (int)$r['minutes'],
            'recent_minutes' => (int)$r['recent_minutes'], 'estimated_minutes' => (int)$r['estimated_minutes'],
            'tier_blurb' => pcm_ladder_tier_blurb($t), 'tier_min' => $tierMinH($t),
            'next' => $next, 'progress_01' => round($std['pct'] / 100, 3),
            'level' => $lvl, 'level_name' => pcm_level_name($lvl), 'status' => $status,
        ];
        if ($t === 5) { $masterCount++; }
        if ($t === 4) { $expertCount++; }
        if ($status === 'ready') { $readyCount++; }
    }
    usort($proficiencies, static fn($a, $b) => [array_search($b['tier_key'], PCM_LADDER_TIERS, true), $b['minutes']]
                                            <=> [array_search($a['tier_key'], PCM_LADDER_TIERS, true), $a['minutes']]);
    /* certificates: the person's ACTIVE credentials, in the shape the app's ManualSkillDto parses
       (name, expiry_date, state none|valid|expiring|expired, label, color, icon, days). Ones waiting for
       approval are counted apart - the installed app has no state for them. */
    require_once __DIR__ . '/../../inc/pcm_credentials.php';
    $manual = [];
    $certExpiring = 0;
    $certExpired = 0;
    $credLead = pcm_cred_lead_days($pdo);
    $cq = $pdo->prepare("SELECT c.status, c.expires_on, t.name, t.code FROM pcm_credentials c JOIN pcm_credential_types t ON t.type_id = c.type_id
                          WHERE c.user_id = ? AND c.status IN ('active', 'pending') ORDER BY t.name");
    $cq->execute([$uid]);
    $credPending = 0;
    foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if ($c['status'] === 'pending') { $credPending++; continue; }
        $s = pcm_cred_state($c, $credLead);
        $state = $c['expires_on'] === null ? 'none' : $s['state'];
        if ($state === 'expiring') { $certExpiring++; }
        if ($state === 'expired') { $certExpired++; }
        $label = match ($state) {
            'none'     => __('pcm.cred.no_expiry'),
            'expired'  => __n('pcm.cred.st_expired_ago', abs((int)$s['days'])),
            'expiring' => (int)$s['days'] === 0 ? __('pcm.cred.st_expires_today') : __n('pcm.cred.st_expiring_in', (int)$s['days']),
            default    => __('pcm.cred.st_valid_until', ['date' => wcc_date('j M Y', (int)strtotime((string)$c['expires_on']))]),
        };
        $manual[] = [
            'name' => (string)$c['name'], 'code' => (string)$c['code'], 'expiry_date' => $c['expires_on'], 'state' => $state, 'label' => $label,
            'color' => ['none' => '#94a3b8', 'valid' => '#10b981', 'expiring' => '#f97316', 'expired' => '#ef4444'][$state],
            'icon' => ['none' => '', 'valid' => '', 'expiring' => '⚠️', 'expired' => '⛔'][$state], 'days' => $s['days'],
        ];
    }

    /* lifetime figures: the ladder's career row (measured minutes, the KPI rule) and the person's own
       account - never a name match. tickets_closed still reads closed_by, the only record of who closed. */
    $career = $rows[0] ?? null;
    $lifeWrenchMins = $career === null ? 0 : (int)$career['minutes'];
    $tw = $pdo->prepare("SELECT COUNT(DISTINCT a.ticket_id) FROM ticket_actions a JOIN active_tickets t ON t.ticket_id = a.ticket_id
                          WHERE a.tech_user_id = ? AND t.status = 'CLOSED'");
    $tw->execute([$uid]);
    $lifeTicketsWorked = (int)$tw->fetchColumn();

    $aliases = wcc_tech_aliases($user);
    $lifeClosed = 0;
    if ($aliases) {
        $lc = $pdo->prepare('SELECT COUNT(*) FROM active_tickets WHERE closed_by IN (' . wcc_tech_alias_placeholders($aliases) . ") AND status = 'CLOSED'");
        $lc->execute($aliases);
        $lifeClosed = (int)$lc->fetchColumn();
    }
    $lw = $pdo->prepare("SELECT COUNT(*) FROM work_orders WHERE completed_by = ? AND status = 'Completed' AND deleted_at IS NULL");
    $lw->execute([$uid]);
    $lifeWoDone = (int)$lw->fetchColumn();

    $h = intdiv($lifeWrenchMins, 60);
    $m = $lifeWrenchMins % 60;
    if ($lifeWrenchMins <= 0) {
        $lifeWrenchLabel = '0m';
    } elseif ($h > 0) {
        $lifeWrenchLabel = $m > 0 ? "{$h}h {$m}m" : "{$h}h";
    } else {
        $lifeWrenchLabel = "{$m}m";
    }
    echo json_encode([
        'status' => 'success',
        'data' => [
            'ladder' => $ladderOut,
            'proficiencies' => $proficiencies,
            'manual_skills' => $manual,
            'summary' => [
                'proficiency_count' => count($proficiencies),
                'master_count' => $masterCount,
                'expert_count' => $expertCount,
                'cert_count' => count($manual),
                'certs_expiring' => $certExpiring,
                'certs_expired' => $certExpired,
                'ready_count' => $readyCount,
                'cert_pending' => $credPending,
            ],
            'lifetime' => [
                'tickets_worked' => $lifeTicketsWorked,
                'total_wrench_minutes' => $lifeWrenchMins,
                'total_wrench_label' => $lifeWrenchLabel,
                'tickets_closed' => $lifeClosed,
                'work_orders_completed' => $lifeWoDone,
            ],
        ],
    ]);
} catch (Throwable $e) {
    /* logged and answered as a failure - it was swallowed with HTTP 200, the first ladder's catch {} habit */
    error_log('[WCC companion achievements] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error']);
}
