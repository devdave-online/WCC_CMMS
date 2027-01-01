<?php

require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/inc/session.php';
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/inc/ratelimit.php';
require_once __DIR__ . '/inc/lite2fa.php';
require_once __DIR__ . '/inc/i18n.php';   /* __js() below - loaded here, not assumed */

/* This page carries a live authentication challenge and must never come from a cache: a stale
   copy serves a rail built from a previous session's shuffle, and references whatever asset
   version was current when it was stored. auth.php sends these on every other page; this one
   does not include auth.php, so it sends them itself. */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (!isset($_SESSION['user_id'])) {
    header("Location: /login.php");
    exit;
}

/* a locked workstation reaches nothing but the lock screen (inc/session_gate.php 2b), and this page does not pass the gate */
if (!empty($_SESSION['locked'])) {
    header('Location: /lock.php');
    exit;
}

$pdo = get_wcc_db_connection();
$stmt = $pdo->prepare("SELECT lite_2fa_secret, lite_2fa_last_time, lite_2fa_last_ip FROM users WHERE user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

/* A secret that will not decode into three {icon,color} pairs is not a passcode, whatever is
   in the column. Rendering a challenge from it produces a grid built from nothing - six decoys
   and none of the answers - which is unanswerable and looks exactly like the user having
   forgotten their own sequence. Send them to enrol instead. (2026-09-22: this is how a
   VARCHAR(64) column holding a 105-character secret presented itself.) */
$secret = wcc_lite2fa_decode($user['lite_2fa_secret'] ?? null);
if ($secret === null) {
    if (!empty($user['lite_2fa_secret'])) {
        error_log('[WCC lite2fa] stored passcode for user ' . (int)$_SESSION['user_id']
                . ' is not three icon/colour pairs (' . strlen((string)$user['lite_2fa_secret'])
                . ' bytes) - sending them to enrol again');
    }
    header("Location: /lite_2fa_setup.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['attempt'])) {
    // Check rate limit
    [$tries, $resetIn] = wcc_rate_status('lite2fa', 900); // 15 mins
    if ($tries >= 10) {
        /* retry_after lets the page count down and re-arm itself. Without it the challenge just
           stops responding - the reshuffle does not run, nothing moves, and it reads as broken
           rather than as locked. That is what both David and I mistook for the animation
           failing on 2026-09-23. */
        echo json_encode([
            'status'      => 'throttled',
            'message'     => __('lite2fa.too_many_attempts', ['min' => max(1, (int)ceil($resetIn / 60))]),
            'retry_after' => (int)$resetIn,
        ]);
        exit;
    }

    $attempt = json_decode((string)$_POST['attempt'], true);

    /* One comparison, shape-safe and constant-time per symbol (inc/lite2fa.php). The loop this
       replaces indexed $attempt[$i] without checking it had those keys, and broke out early on
       the first mismatch - so a wrong sequence answered faster than a right one. */
    if (is_array($attempt)) {
        $isMatch = wcc_lite2fa_matches($attempt, $secret);

        if ($isMatch) {
            wcc_rate_clear('lite2fa');

            $current_ip = $_SERVER['REMOTE_ADDR'];
            $last_time = $user['lite_2fa_last_time'];
            $hours_passed = $last_time ? (time() - strtotime($last_time)) / 3600 : 999;

            $shift_stmt = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'mfa_shift_hours'");
            $shift_hours = 10;
            if ($shift_stmt->rowCount() > 0) {
                $shift_hours = (int)$shift_stmt->fetchColumn();
            }
            if ($hours_passed > $shift_hours) {
                $u_stmt = $pdo->prepare("UPDATE users SET lite_2fa_last_ip = ?, lite_2fa_last_time = NOW() WHERE user_id = ?");
                $u_stmt->execute([$current_ip, $_SESSION['user_id']]);
            } else {
                // Same shift, IP mismatch -> update only IP
                $u_stmt = $pdo->prepare("UPDATE users SET lite_2fa_last_ip = ? WHERE user_id = ?");
                $u_stmt->execute([$current_ip, $_SESSION['user_id']]);
            }

            $_SESSION['2fa_verified'] = true;
            unset($_SESSION['lite_2fa_challenge_set']); // Clear the challenge set on success
            /* OP-58: where this sign-in was going was handed to the page when it was drawn (WCC_PASSCODE_NEXT
               below) and is followed now. Forgotten here, so it is used once - a later visit to this page must not
               send anybody back to it. */
            unset($_SESSION['login_next']);

            echo json_encode(['status' => 'success']);
            exit;
        }
    }

    wcc_rate_hit('lite2fa', 900);
    echo json_encode(['status' => 'error', 'message' => __('lite2fa.incorrect_sequence')]);
    exit;
}

$page_title = "Visual Passcode";
require_once __DIR__ . '/inc/head.php';

/* Where a correct answer goes (OP-58, 2026-10-15). login_next is the address of THIS sign-in - the one its link named,
   or the page remembered at a session timeout that the sign-in form carried (login.php), or the page auth.php was asked
   for while the challenge was owed - and this page is its only reader. It counts only while the challenge is still
   owed: a session that has already answered, or was never asked (an administrator previewing a style, a bookmark), is
   past that sign-in, and the leftover would send it back to an old page. Re-checked with wcc_safe_login_next(), and
   forgotten on the correct answer above, so it is used once. */
$wcc_login_next = empty($_SESSION['2fa_verified'])
    ? wcc_safe_login_next(is_string($_SESSION['login_next'] ?? null) ? $_SESSION['login_next'] : '')
    : wcc_landing_page();   /* OP-68 */

/* The icon pool and the palette live in inc/lite2fa.php. They used to be a second copy of the
   same two arrays here; a symbol present at enrolment and absent from the challenge is
   unanswerable, and this feature has already failed that way once. */

// Check if we already have an active challenge set in session
if (isset($_SESSION['lite_2fa_challenge_set'])) {
    $display_set = $_SESSION['lite_2fa_challenge_set'];
} else {
    $display_set = wcc_lite2fa_build_rail($secret);
    $_SESSION['lite_2fa_challenge_set'] = $display_set;
}

/* A rail that is short means the three answers were not in it - exactly the shape of the
   VARCHAR(64) truncation, and what David saw as "9 elements, not 6". The secret is validated
   above, so this cannot happen now; if it ever does, say so rather than serve a rail nobody
   can answer. */
if (count($display_set) !== WCC_LITE2FA_RAIL) {
    error_log('[WCC lite2fa] rail came out at ' . count($display_set) . ', expected '
            . WCC_LITE2FA_RAIL . ' - refusing to render an unanswerable challenge');
    unset($_SESSION['lite_2fa_challenge_set']);
    header('Location: /lite_2fa_setup.php');
    exit;
}
?>
<?php
/*
 * Which way it is drawn. The backend above is the whole of the security; below is presentation,
 * chosen per site in Admin panel -> Security & MFA.
 *
 * ?style= lets an administrator compare them without changing what everyone else sees. It is
 * checked against the registry, never used to build a path, and gated on manage_settings -
 * an operator cannot flip their own challenge into a style the site did not choose.
 */
require_once __DIR__ . '/inc/lite2fa_style.php';

$pc_style = wcc_passcode_style($pdo);
if (isset($_GET['style'])) {
    require_once __DIR__ . '/rbac.php';
    $wanted = wcc_passcode_style_valid($_GET['style']);
    if ($wanted !== null && function_exists('can') && can('manage_settings')) {
        $pc_style = $wanted;
    }
}
?>
<script nonce="<?= WCC_CN ?>">
    window.WCC_PASSCODE_ENDPOINT = 'lite_2fa.php';
    window.WCC_PASSCODE_NEXT = <?= json_encode($wcc_login_next, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<style nonce="<?= WCC_CN ?>">
    body {
        background: #0f172a; min-height: 100vh; display: flex; flex-direction: column;
        align-items: center; justify-content: center; overflow: hidden;
        margin: 0 !important; font-family: monospace;
    }

    /* Shared by every style: what a lockout looks like. Ten wrong answers in fifteen minutes
       and the challenge stops accepting them - which has to LOOK like a decision rather than a
       failure, or the next person to hit it files a bug about the animation. */
    .pc-locknote {
        margin: -14px 0 22px; color: #f59e0b; font-size: .78em; letter-spacing: .12em;
        text-transform: uppercase; text-shadow: 0 0 10px rgba(245,158,11,.4);
        min-height: 1em;
    }
    .pc-wrap.locked { pointer-events: none; }
    .pc-wrap.locked .pc-node,
    .pc-wrap.locked .pc-star {
        opacity: .3 !important;
        filter: grayscale(.7);
        animation: none !important;
        transition: opacity .5s ease, filter .5s ease;
    }

/* The challenge needs no colour chooser: each cell already wears the colour it was enrolled in,
   so signing in is three taps and the colour is recognised rather than recalled. The swatch row
   lives only on lite_2fa_setup.php, where a colour actually has to be picked. */
</style>

<?php require wcc_passcode_style_file($pc_style); ?>

<script src="<?= htmlspecialchars(wcc_asset("/js/lite2fa-core.js"), ENT_QUOTES, "UTF-8") ?>"></script>
<script nonce="<?= WCC_CN ?>">
    function forgotVisualPasscode() {
        alert(<?= __js('lite2fa.ask_admin_reset') ?>);
    }
</script>
</body>
</html>
