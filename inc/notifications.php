<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * WCC CMMS — Notification helper.
 *
 * Per-user. The page renders the list; nav.php polls api/notifications.php every 30 s for new ones.
 * OP-72 (David 2026-10-22): a notification is stored as a text key and its values (msg_key, msg_vars) and shown in
 * the READER's language - wcc_notify_key(). message keeps the English text: the fallback for a retired key and an
 * older row, and what anything reading the column directly sees.
 * Mirrors inc/audit.php: self-includes db.php, reads $_SESSION for actor,
 * and NEVER lets a notification failure break the calling flow.
 *
 * Usage:
 *   require_once __DIR__ . '/notifications.php';
 *   wcc_notify_key($user_id, 'wo_assigned', 'wo.assigned', ['title' => $t, 'due' => ['date' => $due]], '/_maint/work_orders.php');
 *   wcc_notify($user_id, 'wo_assigned', 'WO #42 assigned to you', '/_maint/work_orders.php', 'info');   (text only, older senders)
 *   wcc_notify_perm('approve_purchase_orders', 'pr_pending', 'PR-… needs approval', '/_logi/purchase_orders.php', 'warning', $exclude_uid);
 *   wcc_notify_perms(['view_history','view_statistics'], 'ticket_closed', '…', '/_rpt/history.php', 'success', $exclude_uid);
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../rbac.php';

/** Insert one notification for one user. Silent on failure. */
function wcc_notify(int $user_id, string $type, string $message, ?string $link = null, string $severity = 'info'): void
{
    if ($user_id <= 0) return;
    try {
        $pdo = get_wcc_db_connection();
        $pdo->prepare("INSERT INTO notifications (user_id, type, message, link, severity) VALUES (?, ?, ?, ?, ?)")
            ->execute([$user_id, $type, $message, $link, $severity]);
    } catch (Throwable $e) {
        error_log('[WCC NOTIFY] ' . $type . ': ' . $e->getMessage());
    }
}

/**
 * Run $fn with $locale's dictionary loaded, then put the request's own language back - also when $fn throws.
 * @template T
 * @param callable():T $fn
 * @return T
 */
function wcc_notif_in_locale(string $locale, callable $fn): mixed
{
    $was = [$GLOBALS['WCC_I18N_LOCALE'] ?? null, $GLOBALS['WCC_I18N_DICT'] ?? null];
    try {
        wcc_i18n_boot(wcc_locale_normalize($locale));
        return $fn();
    } finally {
        [$GLOBALS['WCC_I18N_LOCALE'], $GLOBALS['WCC_I18N_DICT']] = $was;
    }
}

/**
 * A notification's text in the CURRENT language, or null when the key is not known (retired) - the caller then shows
 * the stored English. A value that needs translating itself is given typed:
 *   ['t' => 'text.key', 'v' => [...]]   another text key (its own values optional)
 *   ['enum' => [prefix, value]]           a stored English value shown through __enum()
 *   ['date' => 'Y-m-d H:i:s', 'f' => fmt]  a date and time, shown as wcc_date(fmt), default 'Y-m-d H:i'
 *   ['parts' => [part, ...]]                 joined; each part plain text or ['t' => key] ("Workshop: Press shop")
 * A plural is chosen when sending: key.one / key.other with n among the values (what __n() does).
 * Anything else is shown as given (names, numbers, ids).
 * @param array<string,mixed> $vars
 */
function wcc_notif_render(string $key, array $vars): ?string
{
    $out = [];
    foreach ($vars as $name => $v) {
        $s = wcc_notif_value($v);
        if ($s !== null) {
            $out[(string)$name] = $s;
        }
    }
    $s = __($key, $out);
    return $s === $key ? null : $s;
}

/** One typed value (see wcc_notif_render()) as text in the current language, or null for one that cannot be shown. */
function wcc_notif_value(mixed $v): ?string
{
    if (is_scalar($v) || $v === null) {
        return (string)$v;
    }
    if (!is_array($v)) {
        return null;
    }
    if (isset($v['t']) && is_string($v['t'])) {
        $sub = is_array($v['v'] ?? null) ? array_map('strval', array_filter($v['v'], 'is_scalar')) : [];
        return __($v['t'], $sub);
    }
    if (isset($v['enum']) && is_array($v['enum']) && count($v['enum']) === 2) {
        return __enum((string)$v['enum'][0], (string)$v['enum'][1]);
    }
    if (isset($v['date']) && is_string($v['date'])) {
        $ts = strtotime((string)$v['date']);
        return $ts ? wcc_date(is_string($v['f'] ?? null) ? $v['f'] : 'Y-m-d H:i', $ts) : $v['date'];
    }
    if (isset($v['parts']) && is_array($v['parts'])) {
        $txt = '';
        foreach ($v['parts'] as $p) {
            $txt .= is_array($p) && isset($p['t']) && is_string($p['t']) ? __($p['t']) : (is_scalar($p) ? (string)$p : '');
        }
        return $txt;
    }
    return null;
}

/** What a stored notification row says in the current language: its key rendered, else the stored English text. */
function wcc_notif_text(array $row): string
{
    $key = (string)($row['msg_key'] ?? '');
    if ($key !== '') {
        $vars = json_decode((string)($row['msg_vars'] ?? ''), true);
        $s = wcc_notif_render($key, is_array($vars) ? $vars : []);
        if ($s !== null) {
            return $s;
        }
    }
    return (string)($row['message'] ?? '');
}

/**
 * OP-72: one notification as a text key and its values (see wcc_notif_render() for typed values), shown in the
 * reader's language; the English text is stored with it. Silent on failure, like wcc_notify().
 * @param array<string,mixed> $vars
 */
function wcc_notify_key(int $user_id, string $type, string $key, array $vars = [], ?string $link = null, string $severity = 'info'): void
{
    if ($user_id <= 0) return;
    try {
        $en = wcc_notif_in_locale('en', static fn(): string => wcc_notif_render($key, $vars) ?? $key);
        $json = json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $pdo = get_wcc_db_connection();
        $pdo->prepare('INSERT INTO notifications (user_id, type, message, msg_key, msg_vars, link, severity) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$user_id, $type, $en, $key, $json === false ? null : $json, $link, $severity]);
    } catch (Throwable $e) {
        error_log('[WCC NOTIFY] ' . $type . ': ' . $e->getMessage());
    }
}

/**
 * Notify every active user who holds a given permission (role default + per-user
 * overrides), optionally excluding one user (e.g. the actor). Returns count sent.
 */
function wcc_notify_perm(string $permission, string $type, string $message, ?string $link = null, string $severity = 'info', ?int $exclude_uid = null): int
{
    return wcc_notify_perms([$permission], $type, $message, $link, $severity, $exclude_uid);
}

/**
 * Notify every active user who holds ANY of the given permissions — one row per user
 * (union / dedupe). Use when an event is relevant to multiple capabilities (e.g.
 * view_history + view_statistics) without double-bell spam.
 *
 * @param string[] $permissions
 */
function wcc_notify_perms(array $permissions, string $type, string $message, ?string $link = null, string $severity = 'info', ?int $exclude_uid = null): int
{
    $to = wcc_notif_holders($permissions, $exclude_uid);
    foreach ($to as $uid) {
        wcc_notify($uid, $type, $message, $link, $severity);
    }
    return count($to);
}

/**
 * OP-72: wcc_notify_perms() as a text key and values (wcc_notify_key()).
 * @param string[] $permissions
 * @param array<string,mixed> $vars
 */
function wcc_notify_perms_key(array $permissions, string $type, string $key, array $vars = [], ?string $link = null, string $severity = 'info', ?int $exclude_uid = null): int
{
    $to = wcc_notif_holders($permissions, $exclude_uid);
    foreach ($to as $uid) {
        wcc_notify_key($uid, $type, $key, $vars, $link, $severity);
    }
    return count($to);
}

/**
 * The active users who hold ANY of $permissions (role default + per-user overrides), one each, without $exclude_uid.
 * @param string[] $permissions
 * @return list<int>
 */
function wcc_notif_holders(array $permissions, ?int $exclude_uid = null): array
{
    $out = [];
    $permissions = array_values(array_filter(array_map('strval', $permissions), static function ($p) {
        return $p !== '';
    }));
    if ($permissions === []) {
        return [];
    }
    try {
        $pdo = get_wcc_db_connection();
        $rows = $pdo->query("SELECT user_id, role_level, permissions_json FROM users WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
        $known = [];
        foreach ($rows as $u) {
            $uid = (int)$u['user_id'];
            if ($exclude_uid !== null && $uid === $exclude_uid) {
                continue;
            }
            /* once per role and personal rights: most accounts share theirs (500 accounts took 0.1 s per event) */
            $perms = $known[$u['role_level'] . '|' . $u['permissions_json']] ??= wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] ?? null);
            $match = false;
            foreach ($permissions as $permission) {
                if (!empty($perms[$permission])) {
                    $match = true;
                    break;
                }
            }
            if ($match) {
                $out[] = $uid;
            }
        }
    } catch (Throwable $e) {
        error_log('[WCC NOTIFY_PERMS] ' . implode(',', $permissions) . ': ' . $e->getMessage());
    }
    return $out;
}

/** Unread count for the nav bell. */
function wcc_unread_count(int $user_id): int
{
    if ($user_id <= 0) return 0;
    try {
        $pdo = get_wcc_db_connection();
        $st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $st->execute([$user_id]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Most recent notifications for the overlay (newest first). */
function wcc_recent_notifications(int $user_id, int $limit = 30): array
{
    if ($user_id <= 0) return [];
    try {
        $pdo = get_wcc_db_connection();
        $limit = max(1, min(100, $limit));
        $st = $pdo->prepare("SELECT id, type, message, msg_key, msg_vars, link, severity, is_read, created_at
                               FROM notifications WHERE user_id = ?
                              ORDER BY id DESC LIMIT $limit");
        $st->execute([$user_id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/** Map a severity to an emoji glyph for the overlay. */
function wcc_notif_icon(string $severity): string
{
    switch ($severity) {
        case 'success': return '✅';
        case 'warning': return '⚠️';
        case 'danger':  return '⛔';
        default:        return 'ℹ️';
    }
}

/** Compact relative time ("3m", "2h", "5d") for a timestamp string. */
function wcc_notif_ago(string $ts): string
{
    $t = strtotime($ts);
    if (!$t) return '';
    $d = time() - $t;
    if ($d < 60)     return __('notif.just_now');   /* OP-72: in the reader's language */
    if ($d < 3600)   return __('notif.ago_m', ['n' => (int)floor($d / 60)]);
    if ($d < 86400)  return __('notif.ago_h', ['n' => (int)floor($d / 3600)]);
    if ($d < 604800) return __('notif.ago_d', ['n' => (int)floor($d / 86400)]);
    return wcc_date('M j', $t);
}
