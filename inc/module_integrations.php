<?php
/**
 * PPR and PPCL integrations: API keys and outbound webhooks (module_api_keys, module_webhooks,
 * module_webhook_deliveries, each row keyed by module 'ppr' or 'ppcl'). One library for the two rebuilt pages
 * _ppr/integrations.php and _ppcl/integrations.php (2026-10-13).
 *
 * What changed against the studios' Accounts screens and the old endpoints (api/<m>/api_keys.php, webhooks.php):
 *   - a key gets exactly the permissions its creator ticks, from the module's own list - never a module's
 *     integrations or data permission (a key minting keys, or backing up and deleting data, is refused even
 *     when the form is forged), and never "all" by leaving the list empty;
 *   - for PPR, the creator also chooses the projects the key may work on (all, or a chosen list);
 *   - the key and a webhook's signing secret are shown ONCE; only the key's SHA-256 is stored, exactly as the
 *     key authentication in inc/<m>_core.php (<m>_user_from_api_key) expects it;
 *   - a webhook may only point at a public address: its host must not resolve to loopback, RFC 1918, link-local,
 *     CGNAT, IPv6 ULA or any other reserved range - checked when it is created AND again before every delivery
 *     made from here, with the connection pinned to the address that was checked (no DNS rebinding);
 *   - creating, revoking and deleting a key, and creating, pausing, resuming, testing and deleting a webhook are
 *     all audited (the old endpoints audited only creation).
 *
 * Functions return ['ok' => bool, 'error' => message, ...]; they never echo, exit or send headers.
 */
require_once dirname(__DIR__) . '/rbac.php';
require_once __DIR__ . '/i18n.php';

/** The modules this library serves. */
const WCC_MI_MODULES = ['ppr', 'ppcl'];

/* Permissions an API key may never hold: minting keys and webhooks, backing up or deleting data, and opening a
   module's admin panel stay with people. The rule is recorded once, as 'never_on_key' in the permission list
   (inc/pcm_permissions.php, read with wcc_perm_never_on_key()). Until 2026-10-20 it was copied five times: here, in
   api/ppr|ppcl/api_keys.php and in the at-use filters of inc/ppr_core.php and inc/ppcl_core.php (DR-04 / OP-86). */
require_once __DIR__ . '/pcm_permissions.php';

/** How many deliveries the page lists. */
const WCC_MI_DELIVERY_LIMIT = 30;

/** Load the module's core (PDO, audit, webhook catalog); refuse a module this library does not serve. */
function wcc_mi_core(string $module): void
{
    if (!in_array($module, WCC_MI_MODULES, true)) {
        throw new InvalidArgumentException('module_integrations: unknown module ' . $module);
    }
    require_once __DIR__ . '/' . $module . '_core.php';
}

/** Write the module's audit row (audit_log, module = ppr|ppcl, on the database clock). Never throws. */
function wcc_mi_audit(PDO $pdo, string $module, array $actor, string $action, string $type, string $id, string $label, string $summary, array $meta = []): void
{
    $entry = [
        'action' => $action, 'entityType' => $type, 'entityId' => $id, 'entityLabel' => $label, 'summary' => $summary,
        'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
    ];
    if ($meta !== []) { $entry['meta'] = $meta; }
    try {
        wcc_mi_core($module);
        if ($module === 'ppr') { ppr_audit_log($pdo, $entry); } else { ppcl_audit_log($pdo, $entry); }
    } catch (Throwable $e) {
        error_log('[WCC module_integrations] audit ' . $action . ' failed: ' . $e->getMessage());
    }
}

/** The person's name for a module user array (the audit summary's actor). */
function wcc_mi_actor_name(array $actor): string
{
    return (string)($actor['displayName'] ?? $actor['username'] ?? 'user');
}

/** Display names for user ids (created_by), one query. @return array<string,string> */
function wcc_mi_user_names(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn($v) => ctype_digit($v))));
    if ($ids === []) { return []; }
    $st = $pdo->prepare('SELECT user_id, COALESCE(NULLIF(full_name, \'\'), username) FROM users WHERE user_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $name]) { $out[(string)$id] = (string)$name; }
    return $out;
}

/* ================================================================================================ API keys */

/**
 * The permissions a key of this module may be given, with what a person reads for each - the registry's
 * (inc/pcm_permissions.php PERMISSION_LABELS) entries of the module, without those marked 'never_on_key'.
 *
 * @return array<string,string> permission => label
 */
function wcc_mi_key_permissions(string $module): array
{
    $out = [];
    foreach (PERMISSION_LABELS as $key => $meta) {
        if (($meta['module'] ?? '') !== $module || !empty($meta['never_on_key'])) { continue; }
        $out[$key] = wcc_perm_label($key);
    }
    return $out;
}

/** What a key holds when its stored list is empty (keys made before 2026-10-13): the floor the core grants. */
function wcc_mi_key_floor(string $module): array
{
    return $module === 'ppr' ? ['ppr.view', 'ppr.execute', 'ppr.reports'] : ['ppcl.view', 'ppcl.execute', 'ppcl.records.view'];
}

/** PPR projects a key or a person may be scoped to. @return array<string,string> id => name */
function wcc_mi_ppr_projects(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, name, active FROM ppr_projects ORDER BY active DESC, name')->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $out[(string)$p['id']] = (string)$p['name'] . ((int)$p['active'] === 1 ? '' : ' (' . __('modadmin.integrations.inactive') . ')');
    }
    return $out;
}

/**
 * The module's keys, newest first, decoded for display.
 *
 * @return list<array{id:string,name:string,prefix:string,permissions:?list<string>,projectIds:?list<string>,active:bool,createdAt:string,lastUsedAt:string,createdBy:string}>
 */
function wcc_mi_keys(PDO $pdo, string $module): array
{
    $st = $pdo->prepare('SELECT id, name, key_prefix, permissions_json, project_ids_json, active, created_at, last_used_at, created_by
                           FROM module_api_keys WHERE module = ? ORDER BY active DESC, created_at DESC');
    $st->execute([$module]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $names = wcc_mi_user_names($pdo, array_column($rows, 'created_by'));
    $out = [];
    foreach ($rows as $r) {
        $perms = json_decode((string)($r['permissions_json'] ?? ''), true);
        $proj = json_decode((string)($r['project_ids_json'] ?? ''), true);
        $out[] = [
            'id' => (string)$r['id'],
            'name' => (string)$r['name'],
            'prefix' => (string)$r['key_prefix'],
            'permissions' => is_array($perms) && $perms !== [] ? array_values(array_map('strval', $perms)) : null,
            'projectIds' => is_array($proj) ? array_values(array_map('strval', $proj)) : null,
            'active' => (int)$r['active'] === 1,
            'createdAt' => (string)($r['created_at'] ?? ''),
            'lastUsedAt' => (string)($r['last_used_at'] ?? ''),
            'createdBy' => $names[(string)$r['created_by']] ?? (string)($r['created_by'] ?? ''),
        ];
    }
    return $out;
}

/**
 * Create a key. $perms: the ticked permissions (at least one, each from wcc_mi_key_permissions()); $projectIds:
 * PPR only - null for all projects, else a non-empty list of existing ppr_projects ids. The raw key is returned
 * here and nowhere else; the table keeps its first 12 characters and its SHA-256.
 *
 * @return array{ok:true,id:string,key:string,name:string}|array{ok:false,error:string}
 */
function wcc_mi_key_create(PDO $pdo, string $module, array $actor, string $name, array $perms, ?array $projectIds = null): array
{
    wcc_mi_core($module);
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 120) {
        return ['ok' => false, 'error' => __('modadmin.integrations.err_key_name')];
    }
    $allowed = wcc_mi_key_permissions($module);
    $clean = [];
    foreach ($perms as $p) {
        $p = (string)$p;
        if (!isset($allowed[$p])) {
            /* a forbidden permission (integrations, data), another module's, or an unknown one: refuse the key */
            return ['ok' => false, 'error' => __('modadmin.integrations.err_key_perm', ['perm' => $p])];
        }
        $clean[$p] = true;
    }
    if ($clean === []) {
        return ['ok' => false, 'error' => __('modadmin.integrations.err_key_no_perm')];
    }
    $clean = array_keys($clean);

    $projJson = null;
    if ($module === 'ppr') {
        if ($projectIds !== null) {
            $known = wcc_mi_ppr_projects($pdo);
            $ids = [];
            foreach ($projectIds as $pid) {
                $pid = (string)$pid;
                if (!isset($known[$pid])) {
                    return ['ok' => false, 'error' => __('modadmin.integrations.err_key_project')];
                }
                $ids[$pid] = true;
            }
            if ($ids === []) {
                return ['ok' => false, 'error' => __('modadmin.integrations.err_key_no_project')];
            }
            $projJson = json_encode(array_keys($ids), JSON_UNESCAPED_UNICODE);
        }
    } elseif ($projectIds !== null) {
        return ['ok' => false, 'error' => __('modadmin.integrations.err_key_project')];
    }

    $raw = $module . '_' . bin2hex(random_bytes(24));
    $id = 'apk_' . bin2hex(random_bytes(6));
    $pdo->prepare('INSERT INTO module_api_keys (module, id, name, key_prefix, key_hash, permissions_json, project_ids_json, active, created_at, created_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)')
        ->execute([$module, $id, $name, substr($raw, 0, 12), hash('sha256', $raw), json_encode($clean), $projJson, date('c'), isset($actor['id']) ? (string)$actor['id'] : null]);

    $projList = $projJson === null ? null : json_decode($projJson, true);
    wcc_mi_audit($pdo, $module, $actor, 'api_key.create', 'api_key', $id, $name,
        wcc_mi_actor_name($actor) . " created API key {$name}",
        ['permissions' => $clean, 'projectIds' => $module === 'ppr' ? $projList : null, 'keyPrefix' => substr($raw, 0, 12)]);
    wcc_mi_dispatch($pdo, $module, 'api_key.created', ['id' => $id, 'name' => $name]);
    return ['ok' => true, 'id' => $id, 'key' => $raw, 'name' => $name];
}

/** One key row of this module, or null. */
function wcc_mi_key_row(PDO $pdo, string $module, string $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM module_api_keys WHERE module = ? AND id = ?');
    $st->execute([$module, $id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** Revoke a key: it stops authenticating at once and stays listed (and audited) until deleted. */
function wcc_mi_key_revoke(PDO $pdo, string $module, array $actor, string $id): array
{
    $r = wcc_mi_key_row($pdo, $module, $id);
    if ($r === null) { return ['ok' => false, 'error' => __('modadmin.integrations.err_key_missing')]; }
    if ((int)$r['active'] !== 1) { return ['ok' => false, 'error' => __('modadmin.integrations.err_key_revoked')]; }
    $pdo->prepare('UPDATE module_api_keys SET active = 0 WHERE module = ? AND id = ?')->execute([$module, $id]);
    wcc_mi_audit($pdo, $module, $actor, 'api_key.revoke', 'api_key', $id, (string)$r['name'],
        wcc_mi_actor_name($actor) . " revoked API key {$r['name']}", ['keyPrefix' => (string)$r['key_prefix']]);
    return ['ok' => true, 'name' => (string)$r['name']];
}

/** Delete a key - only one that is already revoked, so a working key is never removed in one click. */
function wcc_mi_key_delete(PDO $pdo, string $module, array $actor, string $id): array
{
    $r = wcc_mi_key_row($pdo, $module, $id);
    if ($r === null) { return ['ok' => false, 'error' => __('modadmin.integrations.err_key_missing')]; }
    if ((int)$r['active'] === 1) { return ['ok' => false, 'error' => __('modadmin.integrations.err_key_active')]; }
    $pdo->prepare('DELETE FROM module_api_keys WHERE module = ? AND id = ? AND active = 0')->execute([$module, $id]);
    wcc_mi_audit($pdo, $module, $actor, 'api_key.delete', 'api_key', $id, (string)$r['name'],
        wcc_mi_actor_name($actor) . " deleted API key {$r['name']}", ['keyPrefix' => (string)$r['key_prefix']]);
    return ['ok' => true, 'name' => (string)$r['name']];
}

/* ================================================================================================ webhooks */

/** The events a webhook of this module may subscribe to ('*' = every event). @return list<string> */
function wcc_mi_webhook_events(string $module): array
{
    wcc_mi_core($module);
    return $module === 'ppr' ? ppr_webhook_event_catalog() : ppcl_webhook_event_catalog();
}

/**
 * Is this address one a webhook must never reach? Loopback, unspecified, RFC 1918, CGNAT, link-local, multicast,
 * reserved and documentation ranges; IPv6 loopback, ULA, link-local, site-local, multicast - and any IPv6 form that
 * carries an IPv4 address (mapped, compatible, NAT64, 6to4) is judged by that IPv4 address. Not an IP: blocked.
 */
function wcc_mi_ip_blocked(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $n = ip2long($ip);
        if ($n === false) { return true; }
        $nets = [
            ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
            ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
            ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
        ];
        foreach ($nets as [$net, $bits]) {
            $mask = (~0 << (32 - $bits)) & 0xFFFFFFFF;   /* every prefix listed is /4../24 */
            if (($n & $mask) === ((int)ip2long($net) & $mask)) { return true; }
        }
        return false;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) { return true; }
    $b = inet_pton($ip);
    if ($b === false || strlen($b) !== 16) { return true; }
    $hex = bin2hex($b);
    $embedded4 = static fn(string $h8): string => (string)long2ip((int)hexdec($h8));
    if ($hex === str_repeat('0', 32) || $hex === str_repeat('0', 31) . '1') { return true; }   /* :: and ::1 */
    if (str_starts_with($hex, str_repeat('0', 20) . 'ffff')) { return wcc_mi_ip_blocked($embedded4(substr($hex, 24, 8))); } /* ::ffff:a.b.c.d */
    if (str_starts_with($hex, str_repeat('0', 24))) { return wcc_mi_ip_blocked($embedded4(substr($hex, 24, 8))); }          /* ::a.b.c.d */
    if (str_starts_with($hex, '0064ff9b' . str_repeat('0', 16))) { return wcc_mi_ip_blocked($embedded4(substr($hex, 24, 8))); } /* NAT64 */
    if (str_starts_with($hex, '2002')) { return wcc_mi_ip_blocked($embedded4(substr($hex, 4, 8))); }                          /* 6to4 */
    $first = hexdec(substr($hex, 0, 4));
    if (($first & 0xFE00) === 0xFC00) { return true; }   /* fc00::/7 ULA */
    if (($first & 0xFFC0) === 0xFE80) { return true; }   /* fe80::/10 link-local */
    if (($first & 0xFFC0) === 0xFEC0) { return true; }   /* fec0::/10 site-local (deprecated) */
    if (($first & 0xFF00) === 0xFF00) { return true; }   /* ff00::/8 multicast */
    if (str_starts_with($hex, '20010db8')) { return true; } /* documentation */
    return false;
}

/**
 * May a webhook point here? http(s) only, no credentials in the URL, a host that is a canonical IP address or a
 * name that resolves - and every address it resolves to must be public. The Integrations page and the webhooks API
 * (api/ppr/webhooks.php, api/ppcl/webhooks.php - OP-50, 2026-10-14) both ask this. A refusal names its reason for a
 * program too: url, url_credentials, url_host, url_resolve or url_private.
 *
 * @return array{ok:true,host:string,port:int,ips:list<string>}|array{ok:false,error:string,reason:string}
 */
function wcc_mi_url_check(string $url): array
{
    $url = trim($url);
    $bad = static fn(string $k, array $v = []): array => ['ok' => false, 'error' => __('modadmin.integrations.' . $k, $v), 'reason' => substr($k, 4)];
    if ($url === '' || strlen($url) > 2000 || preg_match('/[\s\x00-\x1F\x7F]/', $url)) { return $bad('err_url'); }
    $p = parse_url($url);
    if (!is_array($p) || !isset($p['scheme'], $p['host'])) { return $bad('err_url'); }
    $scheme = strtolower((string)$p['scheme']);
    if ($scheme !== 'https' && $scheme !== 'http') { return $bad('err_url'); }
    if (isset($p['user']) || isset($p['pass'])) { return $bad('err_url_credentials'); }
    $port = isset($p['port']) ? (int)$p['port'] : ($scheme === 'https' ? 443 : 80);
    if ($port < 1 || $port > 65535) { return $bad('err_url'); }
    $host = strtolower(trim((string)$p['host'], '[]'));
    if ($host === '') { return $bad('err_url'); }

    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $ips = [$host];
    } else {
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\.?$/', $host)) { return $bad('err_url_host'); }
        /* 2130706433, 0x7f.1, 127.1, 0177.0.0.1: numbers a resolver or curl may read as an address - write it in full */
        $labels = explode('.', rtrim($host, '.'));
        $numeric = true;
        foreach ($labels as $l) { if (!preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', $l)) { $numeric = false; break; } }
        if ($numeric) { return $bad('err_url_host'); }
        $ips = [];
        try {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) { foreach ($v4 as $a) { $ips[] = (string)$a; } }
            $v6 = @dns_get_record($host, DNS_AAAA);
            if (is_array($v6)) { foreach ($v6 as $rec) { if (!empty($rec['ipv6'])) { $ips[] = (string)$rec['ipv6']; } } }
        } catch (Throwable $e) {
            $ips = [];
        }
        $ips = array_values(array_unique($ips));
        if ($ips === []) { return $bad('err_url_resolve', ['host' => $host]); }
    }
    foreach ($ips as $ip) {
        if (wcc_mi_ip_blocked($ip)) { return $bad('err_url_private', ['host' => $host, 'ip' => $ip]); }
    }
    return ['ok' => true, 'host' => $host, 'port' => $port, 'ips' => $ips];
}

/**
 * The module's webhooks, newest first, decoded for display (the secret is never returned, only whether one is set).
 *
 * @return list<array{id:string,name:string,url:string,events:list<string>,active:bool,hasSecret:bool,createdAt:string,lastFiredAt:string,lastStatus:?int,lastError:string,createdBy:string}>
 */
function wcc_mi_webhooks(PDO $pdo, string $module): array
{
    $st = $pdo->prepare('SELECT * FROM module_webhooks WHERE module = ? ORDER BY active DESC, created_at DESC');
    $st->execute([$module]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $names = wcc_mi_user_names($pdo, array_column($rows, 'created_by'));
    $out = [];
    foreach ($rows as $r) {
        $ev = json_decode((string)($r['events_json'] ?? ''), true);
        $out[] = [
            'id' => (string)$r['id'],
            'name' => (string)$r['name'],
            'url' => (string)$r['url'],
            'events' => is_array($ev) && $ev !== [] ? array_values(array_map('strval', $ev)) : ['*'],
            'active' => (int)$r['active'] === 1,
            'hasSecret' => trim((string)($r['secret'] ?? '')) !== '',
            'createdAt' => (string)($r['created_at'] ?? ''),
            'lastFiredAt' => (string)($r['last_fired_at'] ?? ''),
            'lastStatus' => $r['last_status_code'] !== null ? (int)$r['last_status_code'] : null,
            'lastError' => (string)($r['last_error'] ?? ''),
            'createdBy' => $names[(string)$r['created_by']] ?? (string)($r['created_by'] ?? ''),
        ];
    }
    return $out;
}

/**
 * May a webhook of this module subscribe to these events? Every name must be in the module's catalog or be '*', and
 * there must be at least one; '*' among others means every event and is kept alone. The Integrations page and the
 * webhooks API (api/ppr/webhooks.php, api/ppcl/webhooks.php - OP-50, 2026-10-14) both ask this. A refusal of a name
 * names it in 'event' too.
 *
 * @param array<mixed> $events the names as sent
 * @return array{ok:true,events:list<string>}|array{ok:false,error:string,event?:string}
 */
function wcc_mi_webhook_events_check(string $module, array $events): array
{
    $catalog = wcc_mi_webhook_events($module);
    $clean = [];
    foreach ($events as $e) {
        $e = is_scalar($e) || $e === null ? (string)$e : (string)json_encode($e);
        if ($e !== '*' && !in_array($e, $catalog, true)) {
            return ['ok' => false, 'error' => __('modadmin.integrations.err_hook_event', ['event' => $e]), 'event' => $e];
        }
        $clean[$e] = true;
    }
    if ($clean === []) {
        return ['ok' => false, 'error' => __('modadmin.integrations.err_hook_no_event')];
    }
    return ['ok' => true, 'events' => isset($clean['*']) ? ['*'] : array_map('strval', array_keys($clean))];
}

/**
 * Create a webhook. A signing secret is generated (the receiver verifies X-<M>-Signature: sha256=HMAC(body)) and
 * returned here once.
 *
 * @return array{ok:true,id:string,name:string,secret:string}|array{ok:false,error:string}
 */
function wcc_mi_webhook_create(PDO $pdo, string $module, array $actor, string $name, string $url, array $events): array
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 120) {
        return ['ok' => false, 'error' => __('modadmin.integrations.err_hook_name')];
    }
    $check = wcc_mi_url_check($url);
    if (!$check['ok']) { return ['ok' => false, 'error' => $check['error']]; }
    $ev = wcc_mi_webhook_events_check($module, $events);
    if (!$ev['ok']) { return ['ok' => false, 'error' => $ev['error']]; }
    $clean = $ev['events'];
    $id = 'wh_' . bin2hex(random_bytes(6));
    $secret = bin2hex(random_bytes(20));
    $url = trim($url);
    $pdo->prepare('INSERT INTO module_webhooks (module, id, name, url, secret, events_json, active, created_at, created_by)
                   VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)')
        ->execute([$module, $id, $name, $url, $secret, json_encode($clean), date('c'), isset($actor['id']) ? (string)$actor['id'] : null]);
    wcc_mi_audit($pdo, $module, $actor, 'webhook.create', 'webhook', $id, $name,
        wcc_mi_actor_name($actor) . " created webhook {$name}", ['url' => $url, 'events' => $clean]);
    return ['ok' => true, 'id' => $id, 'name' => $name, 'secret' => $secret];
}

/** One webhook row of this module, or null. */
function wcc_mi_webhook_row(PDO $pdo, string $module, string $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM module_webhooks WHERE module = ? AND id = ?');
    $st->execute([$module, $id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** Pause (no deliveries) or resume a webhook. */
function wcc_mi_webhook_set_active(PDO $pdo, string $module, array $actor, string $id, bool $active): array
{
    $r = wcc_mi_webhook_row($pdo, $module, $id);
    if ($r === null) { return ['ok' => false, 'error' => __('modadmin.integrations.err_hook_missing')]; }
    if ($active) {
        /* resuming re-checks the address: a row made through the old endpoint may point anywhere */
        $check = wcc_mi_url_check((string)$r['url']);
        if (!$check['ok']) { return $check; }
    }
    $pdo->prepare('UPDATE module_webhooks SET active = ? WHERE module = ? AND id = ?')->execute([$active ? 1 : 0, $module, $id]);
    wcc_mi_audit($pdo, $module, $actor, 'webhook.update', 'webhook', $id, (string)$r['name'],
        wcc_mi_actor_name($actor) . ($active ? ' resumed' : ' paused') . " webhook {$r['name']}",
        ['active' => ['from' => (int)$r['active'] === 1, 'to' => $active]]);
    return ['ok' => true, 'name' => (string)$r['name']];
}

/** Delete a webhook and its delivery log. */
function wcc_mi_webhook_delete(PDO $pdo, string $module, array $actor, string $id): array
{
    $r = wcc_mi_webhook_row($pdo, $module, $id);
    if ($r === null) { return ['ok' => false, 'error' => __('modadmin.integrations.err_hook_missing')]; }
    $pdo->prepare('DELETE FROM module_webhook_deliveries WHERE module = ? AND webhook_id = ?')->execute([$module, $id]);
    $pdo->prepare('DELETE FROM module_webhooks WHERE module = ? AND id = ?')->execute([$module, $id]);
    wcc_mi_audit($pdo, $module, $actor, 'webhook.delete', 'webhook', $id, (string)$r['name'],
        wcc_mi_actor_name($actor) . " deleted webhook {$r['name']}", ['url' => (string)$r['url']]);
    return ['ok' => true, 'name' => (string)$r['name']];
}

/**
 * Deliver one event to one webhook, the way the module's own dispatcher shapes it (same body and headers), but
 * only after the address passes wcc_mi_url_check() now, with the connection pinned to the address checked and
 * redirects not followed. The delivery is logged either way (a refused one with the reason).
 *
 * @return array{ok:bool,status:?int,snippet:string}
 */
function wcc_mi_send(PDO $pdo, string $module, array $hook, string $event, array $data): array
{
    $M = strtoupper($module);
    $body = (string)json_encode(['module' => $module, 'event' => $event, 'apiVersion' => 'v1', 'occurredAt' => date('c'), 'data' => $data], JSON_UNESCAPED_UNICODE);
    $url = trim((string)($hook['url'] ?? ''));
    $status = null;
    $ok = false;
    $check = wcc_mi_url_check($url);
    if (!$check['ok']) {
        $snippet = 'Refused: ' . $check['error'];
    } else {
        $headers = ['Content-Type: application/json', "User-Agent: {$M}-Webhook/1.0", "X-{$M}-Event: " . $event];
        $secret = (string)($hook['secret'] ?? '');
        if ($secret !== '') {
            $headers[] = "X-{$M}-Signature: sha256=" . hash_hmac('sha256', $body, $secret);
        }
        $opts = [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if (filter_var($check['host'], FILTER_VALIDATE_IP) === false) {
            $ip = $check['ips'][0];
            $opts[CURLOPT_RESOLVE] = [$check['host'] . ':' . $check['port'] . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)];
        }
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, $opts);
            $resp = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            $ok = $status >= 200 && $status < 300;
            $snippet = substr((string)($resp !== false ? $resp : $err), 0, 400);
        } catch (Throwable $e) {
            $snippet = substr($e->getMessage(), 0, 400);
        }
    }
    try {
        $pdo->prepare('INSERT INTO module_webhook_deliveries (module, id, webhook_id, event, payload_json, success, status_code, response_snippet, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$module, 'whd_' . bin2hex(random_bytes(6)), (string)$hook['id'], $event, $body, $ok ? 1 : 0, $status, $snippet, date('c')]);
        $pdo->prepare('UPDATE module_webhooks SET last_fired_at = ?, last_status_code = ?, last_error = ? WHERE module = ? AND id = ?')
            ->execute([date('c'), $status, $ok ? null : $snippet, $module, (string)$hook['id']]);
    } catch (Throwable $e) {
        error_log('[WCC module_integrations] delivery log failed: ' . $e->getMessage());
    }
    return ['ok' => $ok, 'status' => $status, 'snippet' => $snippet];
}

/** An event to every active webhook of the module subscribed to it, each through wcc_mi_send(). */
function wcc_mi_dispatch(PDO $pdo, string $module, string $event, array $data): array
{
    $delivered = 0; $failed = 0;
    try {
        $st = $pdo->prepare('SELECT * FROM module_webhooks WHERE module = ? AND active = 1');
        $st->execute([$module]);
        $hooks = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['delivered' => 0, 'failed' => 0];
    }
    foreach ($hooks as $h) {
        $events = json_decode((string)($h['events_json'] ?? ''), true);
        if (is_array($events) && $events !== [] && !in_array($event, $events, true) && !in_array('*', $events, true)) { continue; }
        $r = wcc_mi_send($pdo, $module, $h, $event, $data);
        if ($r['ok']) { $delivered++; } else { $failed++; }
    }
    return ['delivered' => $delivered, 'failed' => $failed];
}

/** Send a test.ping to one webhook (active or paused) and audit it. */
function wcc_mi_webhook_test(PDO $pdo, string $module, array $actor, string $id): array
{
    $r = wcc_mi_webhook_row($pdo, $module, $id);
    if ($r === null) { return ['ok' => false, 'error' => __('modadmin.integrations.err_hook_missing')]; }
    $res = wcc_mi_send($pdo, $module, $r, 'test.ping', [
        'message' => strtoupper($module) . ' webhook test from ' . ($actor['username'] ?? 'user'),
        'testedBy' => $actor['username'] ?? null,
    ]);
    wcc_mi_audit($pdo, $module, $actor, 'webhook.test', 'webhook', $id, (string)$r['name'],
        wcc_mi_actor_name($actor) . " sent a test to webhook {$r['name']}", ['ok' => $res['ok'], 'status' => $res['status']]);
    return ['ok' => true, 'name' => (string)$r['name'], 'delivered' => $res['ok'], 'status' => $res['status'], 'snippet' => $res['snippet']];
}

/**
 * The latest deliveries of the module, with the webhook's name.
 *
 * @return list<array{event:string,webhook:string,success:bool,status:?int,snippet:string,createdAt:string}>
 */
function wcc_mi_deliveries(PDO $pdo, string $module, int $limit = WCC_MI_DELIVERY_LIMIT): array
{
    $limit = max(1, min(100, $limit));
    $st = $pdo->prepare('SELECT d.event, d.success, d.status_code, d.response_snippet, d.created_at, COALESCE(w.name, d.webhook_id) AS hook
                           FROM module_webhook_deliveries d
                           LEFT JOIN module_webhooks w ON w.module = d.module AND w.id = d.webhook_id
                          WHERE d.module = ? ORDER BY d.created_at DESC LIMIT ' . $limit);
    $st->execute([$module]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $out[] = [
            'event' => (string)$d['event'], 'webhook' => (string)$d['hook'], 'success' => (int)$d['success'] === 1,
            'status' => $d['status_code'] !== null ? (int)$d['status_code'] : null,
            'snippet' => (string)($d['response_snippet'] ?? ''), 'createdAt' => (string)($d['created_at'] ?? ''),
        ];
    }
    return $out;
}

/** An ISO/stored timestamp for display ('—' when empty). */
function wcc_mi_when(string $stamp): string
{
    if ($stamp === '') { return '—'; }
    $ts = strtotime($stamp);
    return $ts === false ? $stamp : wcc_date('j M Y H:i', $ts);
}

/* ================================================================================================ the page */

/**
 * One POST of the integrations page, already CSRF-checked and permission-gated by the page. Returns what the page
 * keeps in the session for the redirect: the notice, a secret to show once, the form to refill after an error.
 *
 * @return array{notice:array{0:string,1:string},flash?:array{kind:string,name:string,secret:string},form?:array<string,mixed>}
 */
function wcc_mi_handle_post(PDO $pdo, string $module, array $actor, array $post): array
{
    $action = (string)($post['action'] ?? '');
    $id = (string)($post['id'] ?? '');
    $err = static fn(array $r): array => ['notice' => ['err', (string)($r['error'] ?? __('modadmin.integrations.err_generic'))]];
    switch ($action) {
        case 'key_create':
            $perms = is_array($post['perms'] ?? null) ? array_values($post['perms']) : [];
            $scopeAll = ($post['scope'] ?? 'all') !== 'chosen';
            $projects = is_array($post['projects'] ?? null) ? array_values($post['projects']) : [];
            $r = wcc_mi_key_create($pdo, $module, $actor, (string)($post['name'] ?? ''), $perms,
                $module === 'ppr' && !$scopeAll ? $projects : null);
            if (!$r['ok']) {
                return $err($r) + ['form' => ['kind' => 'key', 'name' => (string)($post['name'] ?? ''), 'perms' => array_map('strval', $perms),
                                              'scope' => $scopeAll ? 'all' : 'chosen', 'projects' => array_map('strval', $projects)]];
            }
            return ['notice' => ['ok', __('modadmin.integrations.key_created', ['name' => $r['name']])],
                    'flash' => ['kind' => 'key', 'name' => $r['name'], 'secret' => $r['key']]];
        case 'key_revoke':
            $r = wcc_mi_key_revoke($pdo, $module, $actor, $id);
            return $r['ok'] ? ['notice' => ['ok', __('modadmin.integrations.key_revoked', ['name' => $r['name']])]] : $err($r);
        case 'key_delete':
            $r = wcc_mi_key_delete($pdo, $module, $actor, $id);
            return $r['ok'] ? ['notice' => ['ok', __('modadmin.integrations.key_deleted', ['name' => $r['name']])]] : $err($r);
        case 'hook_create':
            $events = is_array($post['events'] ?? null) ? array_values($post['events']) : [];
            $r = wcc_mi_webhook_create($pdo, $module, $actor, (string)($post['name'] ?? ''), (string)($post['url'] ?? ''), $events);
            if (!$r['ok']) {
                return $err($r) + ['form' => ['kind' => 'hook', 'name' => (string)($post['name'] ?? ''), 'url' => (string)($post['url'] ?? ''),
                                              'events' => array_map('strval', $events)]];
            }
            return ['notice' => ['ok', __('modadmin.integrations.hook_created', ['name' => $r['name']])],
                    'flash' => ['kind' => 'hook', 'name' => $r['name'], 'secret' => $r['secret']]];
        case 'hook_toggle':
            $to = (string)($post['to'] ?? '') === '1';
            $r = wcc_mi_webhook_set_active($pdo, $module, $actor, $id, $to);
            return $r['ok'] ? ['notice' => ['ok', __($to ? 'modadmin.integrations.hook_resumed' : 'modadmin.integrations.hook_paused', ['name' => $r['name']])]] : $err($r);
        case 'hook_delete':
            $r = wcc_mi_webhook_delete($pdo, $module, $actor, $id);
            return $r['ok'] ? ['notice' => ['ok', __('modadmin.integrations.hook_deleted', ['name' => $r['name']])]] : $err($r);
        case 'hook_test':
            $r = wcc_mi_webhook_test($pdo, $module, $actor, $id);
            if (!$r['ok']) { return $err($r); }
            $detail = $r['status'] !== null && $r['status'] > 0 ? 'HTTP ' . $r['status'] : mb_substr((string)$r['snippet'], 0, 160);
            return ['notice' => $r['delivered']
                ? ['ok', __('modadmin.integrations.hook_test_ok', ['name' => $r['name'], 'detail' => $detail])]
                : ['err', __('modadmin.integrations.hook_test_failed', ['name' => $r['name'], 'detail' => $detail])]];
    }
    return ['notice' => ['err', __('modadmin.integrations.err_generic')]];
}

/**
 * The page body below the header: the secret shown once, the keys, the webhooks, the latest deliveries.
 *
 * @param array{keys:list<array<string,mixed>>,hooks:list<array<string,mixed>>,deliveries:list<array<string,mixed>>,flash:?array<string,string>,form:?array<string,mixed>} $d
 */
function wcc_mi_page_html(PDO $pdo, string $module, string $self, array $d): string
{
    $h = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $csrf = $h(wcc_csrf_token());
    $permChoices = wcc_mi_key_permissions($module);
    $projects = $module === 'ppr' ? wcc_mi_ppr_projects($pdo) : [];
    $events = wcc_mi_webhook_events($module);
    $form = is_array($d['form'] ?? null) ? $d['form'] : [];
    $kf = ($form['kind'] ?? '') === 'key' ? $form : [];
    $hf = ($form['kind'] ?? '') === 'hook' ? $form : [];
    $hidden = static fn(string $action, string $id = ''): string => '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="' . $action . '">'
        . ($id !== '' ? '<input type="hidden" name="id" value="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '">' : '');
    $confirmBtn = static fn(string $class, string $msgKey, array $vars, string $btnKey): string =>
        '<button type="button" class="pill-btn pill-sm ' . $class . '" data-cn="' . WCC_CN . '" data-on-click="wccConfirmSubmit(this.form, '
        . __jsa($msgKey, $vars) . ', ' . __jsa($btnKey) . ')">' . __e($btnKey) . '</button>';
    $o = '';

    /* ---- the secret, once */
    $fl = $d['flash'] ?? null;
    if (is_array($fl) && ($fl['secret'] ?? '') !== '') {
        $isKey = ($fl['kind'] ?? '') === 'key';
        $o .= '<section class="pcm-panel mad-secret" aria-labelledby="madSecretTitle" role="status">'
            . '<h2 id="madSecretTitle">' . __e($isKey ? 'modadmin.integrations.secret_key_title' : 'modadmin.integrations.secret_hook_title', ['name' => (string)$fl['name']]) . '</h2>'
            . '<p>' . __e($isKey ? 'modadmin.integrations.secret_key_once' : 'modadmin.integrations.secret_hook_once') . '</p>'
            . '<div class="mad-secret-row"><code id="madSecret" class="mad-code mad-secret-value">' . $h($fl['secret']) . '</code>'
            . '<button type="button" class="pill-btn pill-info pill-sm" data-cn="' . WCC_CN . '" data-on-click="wccCopyFrom(this, &#039;madSecret&#039;)">' . __e('modadmin.integrations.copy') . '</button></div>'
            . '<p class="pcm-empty">' . ($isKey
                ? __e('modadmin.integrations.secret_key_use', ['header' => 'X-API-Key', 'base' => '/api/' . $module . '/v1/'])
                : __e('modadmin.integrations.secret_hook_use', ['header' => 'X-' . strtoupper($module) . '-Signature'])) . '</p>'
            . '</section>';
    }

    /* ---- API keys */
    $o .= '<section class="pcm-panel" aria-labelledby="madKeys"><h2 id="madKeys">' . __e('modadmin.integrations.keys') . ' <span class="pcm-chip">' . count($d['keys']) . '</span></h2>';
    if ($d['keys'] === []) {
        $o .= '<p class="pcm-empty">' . __e('modadmin.integrations.keys_empty') . '</p>';
    } else {
        $o .= '<div class="pcm-table-wrap"><table class="data-table pcm-table pcm-stack"><thead><tr>'
            . '<th>' . __e('modadmin.integrations.c_name') . '</th><th>' . __e('modadmin.integrations.c_perms') . '</th>'
            . ($module === 'ppr' ? '<th>' . __e('modadmin.integrations.c_projects') . '</th>' : '')
            . '<th>' . __e('modadmin.integrations.c_status') . '</th><th>' . __e('modadmin.integrations.c_created') . '</th>'
            . '<th>' . __e('modadmin.integrations.c_last_used') . '</th><th>' . __e('modadmin.integrations.c_actions') . '</th></tr></thead><tbody>';
        foreach ($d['keys'] as $k) {
            $perms = $k['permissions'];
            if ($perms === null) {
                $permHtml = '<span class="pcm-chip is-warn">' . __e('modadmin.integrations.perms_floor') . '</span> '
                          . $h(implode(', ', array_map('wcc_perm_label', wcc_mi_key_floor($module))));
            } else {
                $permHtml = '';
                foreach ($perms as $p) {
                    $permHtml .= '<span class="pcm-chip' . (in_array($p, wcc_perm_never_on_key(), true) ? ' is-err' : '') . '">' . $h(wcc_perm_label($p)) . '</span> ';
                }
            }
            $o .= '<tr' . ($k['active'] ? '' : ' class="is-inactive"') . ' data-key="' . $h($k['id']) . '">'
                . '<td data-label="' . __e('modadmin.integrations.c_name') . '"><strong>' . $h($k['name']) . '</strong><br><code class="pcm-hash">' . $h($k['prefix']) . '…</code></td>'
                . '<td data-label="' . __e('modadmin.integrations.c_perms') . '"><div class="mad-chips">' . $permHtml . '</div></td>';
            if ($module === 'ppr') {
                $pids = $k['projectIds'];
                $o .= '<td data-label="' . __e('modadmin.integrations.c_projects') . '">' . ($pids === null ? __e('modadmin.integrations.all_projects')
                    : ($pids === [] ? __e('modadmin.integrations.no_projects') : $h(implode(', ', array_map(static fn($i) => $projects[$i] ?? $i, $pids))))) . '</td>';
            }
            $o .= '<td data-label="' . __e('modadmin.integrations.c_status') . '">'
                . ($k['active'] ? '<span class="pcm-chip is-ok">' . __e('modadmin.integrations.active') . '</span>' : '<span class="pcm-chip is-err">' . __e('modadmin.integrations.revoked') . '</span>') . '</td>'
                . '<td data-label="' . __e('modadmin.integrations.c_created') . '"><span class="pcm-num">' . $h(wcc_mi_when($k['createdAt'])) . '</span>'
                . ($k['createdBy'] !== '' ? '<br><span class="pcm-empty">' . $h($k['createdBy']) . '</span>' : '') . '</td>'
                . '<td data-label="' . __e('modadmin.integrations.c_last_used') . '"><span class="pcm-num">' . $h(wcc_mi_when($k['lastUsedAt'])) . '</span></td>'
                . '<td data-label="' . __e('modadmin.integrations.c_actions') . '" class="pcm-row-actions"><form method="POST" action="' . $h($self) . '" class="pcm-inline-form">'
                . ($k['active']
                    ? $hidden('key_revoke', $k['id']) . $confirmBtn('pill-warning', 'modadmin.integrations.confirm_revoke', ['name' => $k['name']], 'modadmin.integrations.revoke')
                    : $hidden('key_delete', $k['id']) . $confirmBtn('pill-danger', 'modadmin.integrations.confirm_key_delete', ['name' => $k['name']], 'modadmin.integrations.delete'))
                . '</form></td></tr>';
        }
        $o .= '</tbody></table></div>';
    }

    /* new key */
    $kperms = $kf['perms'] ?? [];
    $o .= '<h3 class="pcm-sub">' . __e('modadmin.integrations.key_new') . '</h3>'
        . '<form method="POST" action="' . $h($self) . '" class="pcm-form" id="madKeyForm">' . $hidden('key_create')
        . '<label class="full">' . __e('modadmin.integrations.key_name') . '<input type="text" name="name" maxlength="120" required value="' . $h($kf['name'] ?? '') . '">'
        . '<span class="hint">' . __e('modadmin.integrations.key_name_hint') . '</span></label>'
        . '<fieldset class="pcm-prereqs full"><legend>' . __e('modadmin.integrations.key_perms') . '</legend>';
    foreach ($permChoices as $p => $label) {
        $o .= '<label class="check"><input type="checkbox" name="perms[]" value="' . $h($p) . '"' . (in_array($p, $kperms, true) ? ' checked' : '') . '> ' . $h($label) . '</label>';
    }
    $o .= '<span class="hint">' . __e('modadmin.integrations.key_perms_hint') . '</span></fieldset>';
    if ($module === 'ppr') {
        $chosen = ($kf['scope'] ?? 'all') === 'chosen';
        $kproj = $kf['projects'] ?? [];
        $o .= '<fieldset class="pcm-prereqs full mad-scope"><legend>' . __e('modadmin.integrations.key_projects') . '</legend>'
            . '<label class="check"><input type="radio" name="scope" value="all"' . ($chosen ? '' : ' checked') . '> ' . __e('modadmin.integrations.all_projects') . '</label>'
            . '<label class="check"><input type="radio" name="scope" value="chosen"' . ($chosen ? ' checked' : '') . '> ' . __e('modadmin.integrations.chosen_projects') . '</label>'
            . '<div class="mad-projects">';
        if ($projects === []) {
            $o .= '<span class="hint">' . __e('modadmin.integrations.no_project_defined') . '</span>';
        }
        foreach ($projects as $pid => $pname) {
            $o .= '<label class="check"><input type="checkbox" name="projects[]" value="' . $h($pid) . '"' . (in_array((string)$pid, $kproj, true) ? ' checked' : '') . '> ' . $h($pname) . '</label>';
        }
        $o .= '</div><span class="hint">' . __e('modadmin.integrations.key_projects_hint') . '</span></fieldset>';
    }
    $o .= '<div class="full pcm-toolbar"><button type="submit" class="pill-btn pill-success">' . __e('modadmin.integrations.key_create') . '</button></div></form></section>';

    /* ---- webhooks */
    $o .= '<section class="pcm-panel" aria-labelledby="madHooks"><h2 id="madHooks">' . __e('modadmin.integrations.hooks') . ' <span class="pcm-chip">' . count($d['hooks']) . '</span></h2>';
    if ($d['hooks'] === []) {
        $o .= '<p class="pcm-empty">' . __e('modadmin.integrations.hooks_empty') . '</p>';
    } else {
        $o .= '<div class="pcm-table-wrap"><table class="data-table pcm-table pcm-stack"><thead><tr>'
            . '<th>' . __e('modadmin.integrations.c_name') . '</th><th>' . __e('modadmin.integrations.c_events') . '</th>'
            . '<th>' . __e('modadmin.integrations.c_status') . '</th><th>' . __e('modadmin.integrations.c_last') . '</th>'
            . '<th>' . __e('modadmin.integrations.c_actions') . '</th></tr></thead><tbody>';
        foreach ($d['hooks'] as $w) {
            $ev = $w['events'] === ['*'] ? __e('modadmin.integrations.all_events') : $h(implode(', ', $w['events']));
            $last = $w['lastFiredAt'] === '' ? __e('modadmin.integrations.never')
                : $h(wcc_mi_when($w['lastFiredAt'])) . ' <span class="pcm-chip ' . ($w['lastError'] === '' ? 'is-ok' : 'is-err') . '">'
                  . ($w['lastStatus'] !== null && $w['lastStatus'] > 0 ? 'HTTP ' . (int)$w['lastStatus'] : __e('modadmin.integrations.failed')) . '</span>';
            $o .= '<tr' . ($w['active'] ? '' : ' class="is-inactive"') . ' data-hook="' . $h($w['id']) . '">'
                . '<td data-label="' . __e('modadmin.integrations.c_name') . '"><strong>' . $h($w['name']) . '</strong><br><code class="pcm-hash">' . $h($w['url']) . '</code></td>'
                . '<td data-label="' . __e('modadmin.integrations.c_events') . '">' . $ev . '</td>'
                . '<td data-label="' . __e('modadmin.integrations.c_status') . '">'
                . ($w['active'] ? '<span class="pcm-chip is-ok">' . __e('modadmin.integrations.active') . '</span>' : '<span class="pcm-chip is-warn">' . __e('modadmin.integrations.paused') . '</span>')
                . ($w['hasSecret'] ? '' : '<br><span class="pcm-chip is-warn">' . __e('modadmin.integrations.unsigned') . '</span>') . '</td>'
                . '<td data-label="' . __e('modadmin.integrations.c_last') . '">' . $last . '</td>'
                . '<td data-label="' . __e('modadmin.integrations.c_actions') . '" class="pcm-row-actions">'
                . '<form method="POST" action="' . $h($self) . '" class="pcm-inline-form">' . $hidden('hook_test', $w['id'])
                . '<button type="submit" class="pill-btn pill-sm pill-info">' . __e('modadmin.integrations.test') . '</button></form>'
                . '<form method="POST" action="' . $h($self) . '" class="pcm-inline-form">' . $hidden('hook_toggle', $w['id'])
                . '<input type="hidden" name="to" value="' . ($w['active'] ? '0' : '1') . '">'
                . '<button type="submit" class="pill-btn pill-sm">' . __e($w['active'] ? 'modadmin.integrations.pause' : 'modadmin.integrations.resume') . '</button></form>'
                . '<form method="POST" action="' . $h($self) . '" class="pcm-inline-form">' . $hidden('hook_delete', $w['id'])
                . $confirmBtn('pill-danger', 'modadmin.integrations.confirm_hook_delete', ['name' => $w['name']], 'modadmin.integrations.delete') . '</form>'
                . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
    }

    /* new webhook */
    $hev = $hf['events'] ?? [];
    $o .= '<h3 class="pcm-sub">' . __e('modadmin.integrations.hook_new') . '</h3>'
        . '<form method="POST" action="' . $h($self) . '" class="pcm-form" id="madHookForm">' . $hidden('hook_create')
        . '<label>' . __e('modadmin.integrations.hook_name') . '<input type="text" name="name" maxlength="120" required value="' . $h($hf['name'] ?? '') . '"></label>'
        . '<label>' . __e('modadmin.integrations.hook_url') . '<input type="url" name="url" maxlength="2000" required placeholder="https://hooks.example.com/wcc" value="' . $h($hf['url'] ?? '') . '">'
        . '<span class="hint">' . __e('modadmin.integrations.hook_url_hint') . '</span></label>'
        . '<fieldset class="pcm-prereqs full"><legend>' . __e('modadmin.integrations.hook_events') . '</legend>'
        . '<label class="check"><input type="checkbox" name="events[]" value="*"' . (in_array('*', $hev, true) ? ' checked' : '') . '> <strong>' . __e('modadmin.integrations.all_events') . '</strong></label>';
    foreach ($events as $e) {
        $o .= '<label class="check"><input type="checkbox" name="events[]" value="' . $h($e) . '"' . (in_array($e, $hev, true) ? ' checked' : '') . '> <code>' . $h($e) . '</code></label>';
    }
    $o .= '<span class="hint">' . __e('modadmin.integrations.hook_events_hint') . '</span></fieldset>'
        . '<div class="full pcm-toolbar"><button type="submit" class="pill-btn pill-success">' . __e('modadmin.integrations.hook_create') . '</button></div></form></section>';

    /* ---- deliveries */
    $o .= '<section class="pcm-panel" aria-labelledby="madDeliveries"><h2 id="madDeliveries">' . __e('modadmin.integrations.deliveries') . ' <span class="pcm-chip">' . count($d['deliveries']) . '</span></h2>';
    if ($d['deliveries'] === []) {
        $o .= '<p class="pcm-empty">' . __e('modadmin.integrations.deliveries_empty') . '</p>';
    } else {
        $o .= '<div class="pcm-table-wrap"><table class="data-table pcm-table pcm-stack"><thead><tr>'
            . '<th>' . __e('modadmin.integrations.c_time') . '</th><th>' . __e('modadmin.integrations.c_hook') . '</th><th>' . __e('modadmin.integrations.c_event') . '</th>'
            . '<th>' . __e('modadmin.integrations.c_result') . '</th><th>' . __e('modadmin.integrations.c_response') . '</th></tr></thead><tbody>';
        foreach ($d['deliveries'] as $x) {
            $o .= '<tr><td data-label="' . __e('modadmin.integrations.c_time') . '"><span class="pcm-num">' . $h(wcc_mi_when($x['createdAt'])) . '</span></td>'
                . '<td data-label="' . __e('modadmin.integrations.c_hook') . '">' . $h($x['webhook']) . '</td>'
                . '<td data-label="' . __e('modadmin.integrations.c_event') . '"><code>' . $h($x['event']) . '</code></td>'
                . '<td data-label="' . __e('modadmin.integrations.c_result') . '"><span class="pcm-chip ' . ($x['success'] ? 'is-ok' : 'is-err') . '">'
                . ($x['status'] !== null && $x['status'] > 0 ? 'HTTP ' . (int)$x['status'] : __e('modadmin.integrations.failed')) . '</span></td>'
                . '<td data-label="' . __e('modadmin.integrations.c_response') . '"><span class="mad-snippet">' . $h(mb_substr((string)$x['snippet'], 0, 200)) . '</span></td></tr>';
        }
        $o .= '</tbody></table></div>';
    }
    return $o . '</section>';
}
