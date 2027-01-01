<?php
/**
 * Is an address in this plant's own network? (OP-115 the folder of the nightly export, OP-111 network printers.)
 * The opposite question of wcc_mi_url_check() in inc/module_integrations.php, which wants public addresses only.
 *
 * Private: 10/8, 172.16/12, 192.168/16, fc00::/7. Link-local: 169.254/16, fe80::/10. Loopback is neither: it is this server.
 */

/** 'private' (link-local included), 'loopback', 'other', or 'bad' when it is no address one can reach. */
function wcc_net_ip_kind(string $ip): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) { return 'bad'; }
    $b = (string)inet_pton($ip);
    if (strlen($b) === 16 && (str_starts_with($b, str_repeat("\0", 10) . "\xff\xff"))) { $b = substr($b, 12); }   /* ::ffff:a.b.c.d */
    if (strlen($b) === 4) {
        [$o1, $o2, $o3, $o4] = array_values((array)unpack('C4', $b));
        if ($o1 === 127) { return 'loopback'; }
        if ($o1 === 0 || $o1 >= 224) { return 'bad'; }   /* this host, multicast, reserved, broadcast */
        if ($o1 === 169 && $o2 === 254 && $o3 === 169 && $o4 === 254) { return 'bad'; }   /* a cloud machine's own data service, never a device */
        return $o1 === 10 || ($o1 === 172 && $o2 >= 16 && $o2 <= 31) || ($o1 === 192 && $o2 === 168) || ($o1 === 169 && $o2 === 254) ? 'private' : 'other';
    }
    if ($b === str_repeat("\0", 15) . "\x01") { return 'loopback'; }
    if (str_starts_with($b, str_repeat("\0", 12)) || ord($b[0]) === 0xff) { return 'bad'; }   /* ::, the old ::a.b.c.d, multicast */
    $first = (ord($b[0]) << 8) | ord($b[1]);
    return ($first & 0xFE00) === 0xFC00 || ($first & 0xFFC0) === 0xFE80 ? 'private' : 'other';
}

/** A name as it may be written: labels of letters, digits and hyphens. Not a number a resolver would read as an address (127.1, 0x7f.1). */
function wcc_net_name_ok(string $host): bool
{
    if (strlen($host) > 253 || preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/iD', $host) !== 1) { return false; }
    foreach (explode('.', strtolower($host)) as $l) { if (preg_match('/^(0x[0-9a-f]*|[0-9]+)$/D', $l) !== 1) { return true; } }
    return false;
}

/**
 * The addresses of a host: itself when it is one, else what the name resolves to now. [] = not a proper host, or not known.
 * @return list<string>
 */
function wcc_net_addresses(string $host): array
{
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) { return [$host]; }
    if (!wcc_net_name_ok($host)) { return []; }
    $ips = [];
    foreach ((array)@gethostbynamel($host) as $a) { if (is_string($a)) { $ips[] = $a; } }
    if ($ips === []) {   /* IPv6 only when there is no IPv4: a second question that can take seconds */
        foreach ((array)@dns_get_record($host, DNS_AAAA) as $rec) { if (is_array($rec) && !empty($rec['ipv6'])) { $ips[] = (string)$rec['ipv6']; } }
    }
    return array_values(array_unique($ips));
}

/** Does this host name or address mean the server itself? */
function wcc_net_is_self(string $host): bool
{
    $me = (string)gethostname();
    if (strcasecmp($host, 'localhost') === 0 || ($me !== '' && strcasecmp(explode('.', $host)[0], explode('.', $me)[0]) === 0 && filter_var($host, FILTER_VALIDATE_IP) === false)) { return true; }
    $mine = $me !== '' ? array_filter((array)@gethostbynamel($me), 'is_string') : [];
    foreach (wcc_net_addresses($host) as $ip) { if (wcc_net_ip_kind($ip) === 'loopback' || in_array($ip, $mine, true)) { return true; } }
    return false;
}
