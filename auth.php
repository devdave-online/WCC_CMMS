<?php
// auth.php - Global Authentication Gateway
require_once __DIR__ . '/inc/session.php'; // hardened session bootstrap

// Load centralized error handling (friendly messages + logging)
require_once __DIR__ . '/inc/error.php';

// Prevent browser caching of PHP pages
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// Load RBAC engine (always — safe to include multiple times)
require_once __DIR__ . '/rbac.php';

// Exclude login.php from the check to prevent redirect loops
$current_page = basename((string)$_SERVER['PHP_SELF']);
if ($current_page !== 'login.php') {
    // API Key Support for Headless Agents browsing the UI
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? null;
    /* Verified on EVERY request that presents it, not once: inc/session_gate.php honours an API-key
       session only on a request whose key verified just now (it used to mint a cookie that worked
       without the key, past revocation and deactivation). A browser session of another person is
       never switched to the key's account. */
    if ($apiKey && (!isset($_SESSION['user_id']) || !empty($_SESSION['wcc_api_key_session']))
        && preg_match('/^WCC-(\d+)-[a-f0-9]+$/i', $apiKey, $matches)) {
        require_once __DIR__ . '/inc/crypto.php';
        require_once __DIR__ . '/inc/db.php';
        $__api_pdo = get_wcc_db_connection();
        $__userId = (int)$matches[1];
        
        $__stmt = $__api_pdo->prepare("SELECT * FROM users WHERE user_id = ? AND api_key IS NOT NULL");
        $__stmt->execute([$__userId]);
        $__user = $__stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($__user) {
            $__decrypted = wcc_decrypt_api_key($__user['api_key']);
            if ($__decrypted === $apiKey && $__user['status'] === 'active') {
                /* Marked so the picture-passcode gate lets it through: a headless client presents
                   its key on every request and has no browser to show a symbol grid to. */
                $_SESSION['wcc_api_key_session'] = true;
                $GLOBALS['wcc_api_key_verified_now'] = true;
                $_SESSION['user_id'] = $__user['user_id'];
                $_SESSION['username'] = $__user['username'];
                $_SESSION['badge_number'] = $__user['badge_number'] ?? null;
                $_SESSION['role_level'] = $__user['role_level'];
                $_SESSION['permissions'] = wcc_get_permissions($__user['role_level'], $__user['permissions_json']);
            }
        }
    }

    if (!isset($_SESSION['user_id'])) {
        /* OP-68: only a page the request named is carried; the bare address "/" names none, so that sign-in lands on
           the person's own landing page (inc/landing.php), not on the Tickets page as a named "next" */
        $next = wcc_login_next_named($_SERVER['REQUEST_URI'] ?? null);
        header('Location: /login.php' . ($next !== null ? '?next=' . rawurlencode($next) : ''));
        exit;
    }

    /* THE PER-REQUEST CHECKS: the account still exists and is active (G48), an API-key session
       presented its key on this request, the password needs no change, the picture passcode was
       answered (G52). They live in inc/session_gate.php since 2026-10-12, because the JSON
       endpoints (inc/api_guard.php) and REST v1 never pass through this file - and a deactivated
       account's cookie kept working there while every page sent it to the login screen. Here a
       verdict becomes a redirect; there it becomes a JSON error. */
    require_once __DIR__ . '/inc/session_gate.php';
    $__gate = wcc_session_gate($current_page);
    if ($__gate !== null) {
        if ($__gate['reason'] === 'second_factor_required') {
            $_SESSION['login_next'] = wcc_safe_login_next($_SERVER['REQUEST_URI'] ?? '');
        }
        header('Location: ' . $__gate['redirect']);
        exit;
    }

    // Rebuild permissions cache if missing (e.g. after a code deploy mid-session)
    if (!isset($_SESSION['permissions']) && isset($_SESSION['role_level'])) {
        try {
            // Use the central connection — a second hardcoded root/empty-password
            // copy here would silently fall back to role-only permissions the moment
            // real DB credentials are set for a deployment.
            require_once __DIR__ . '/inc/db.php';
            $__pdo = get_wcc_db_connection();
            $__stmt = $__pdo->prepare("SELECT permissions_json, badge_number, full_name, locale FROM users WHERE user_id = ?");
            $__stmt->execute([$_SESSION['user_id']]);
            $__row = $__stmt->fetch(PDO::FETCH_ASSOC);
            $_SESSION['permissions'] = wcc_get_permissions(
                (int)$_SESSION['role_level'],
                $__row['permissions_json'] ?? null
            );
            $_SESSION['badge_number'] = $__row['badge_number'] ?? null;
            // Sessions started before full_name was stored still get it here.
            $_SESSION['full_name'] = $__row['full_name'] ?? null;
            if (!empty($__row['locale'])) {
                require_once __DIR__ . '/inc/i18n.php';
                wcc_set_locale((string)$__row['locale'], false);
            }
        } catch (Exception $e) {
            // Fallback: derive from role_level only if DB is unavailable
            $_SESSION['permissions'] = wcc_get_permissions((int)($_SESSION['role_level'] ?? 1), null);
        }
    }

    // If registry grew (e.g. new tooling perms), rebuild session permissions once
    if (isset($_SESSION['permissions'], $_SESSION['role_level'], $_SESSION['user_id'])) {
        $__needRebuild = false;
        foreach (array_keys(PERMISSION_LABELS) as $__pk) {
            if (!array_key_exists($__pk, $_SESSION['permissions'])) {
                $__needRebuild = true;
                break;
            }
        }
        if ($__needRebuild) {
            try {
                require_once __DIR__ . '/inc/db.php';
                $__pdoR = get_wcc_db_connection();
                $__stR = $__pdoR->prepare('SELECT permissions_json FROM users WHERE user_id = ?');
                $__stR->execute([(int)$_SESSION['user_id']]);
                $__pj = $__stR->fetchColumn();
                $_SESSION['permissions'] = wcc_get_permissions(
                    (int)$_SESSION['role_level'],
                    $__pj !== false ? (string)$__pj : null
                );
            } catch (Exception $e) {
                $_SESSION['permissions'] = wcc_get_permissions((int)$_SESSION['role_level'], null);
            }
        }
    }

    // Locale for sessions that already have permissions but no language yet
    if (empty($_SESSION['locale']) && !empty($_SESSION['user_id'])) {
        try {
            require_once __DIR__ . '/inc/db.php';
            require_once __DIR__ . '/inc/i18n.php';
            $__pdoLoc = get_wcc_db_connection();
            $__stLoc = $__pdoLoc->prepare('SELECT locale FROM users WHERE user_id = ?');
            $__stLoc->execute([(int)$_SESSION['user_id']]);
            $__loc = $__stLoc->fetchColumn();
            wcc_set_locale($__loc ? (string)$__loc : 'en', false);
        } catch (Exception $e) {
            require_once __DIR__ . '/inc/i18n.php';
            wcc_set_locale('en', false);
        }
    } elseif (!empty($_SESSION['locale'])) {
        require_once __DIR__ . '/inc/i18n.php';
        wcc_i18n_boot((string)$_SESSION['locale']);
    }
}
?>
