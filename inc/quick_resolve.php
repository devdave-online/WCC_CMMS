<?php
/**
 * Quick Resolve - configuration, validation and the estimate contract.
 *
 * The feature used to be hardcoded twice over: the page was always on, and every quick fix
 * fabricated a fixed 10-minute repair window that flowed into plant MTTR as if somebody had
 * timed it. Both are settings now, and this file is the only place that reads them, so the
 * hub tile, the page, the API and the admin modal cannot drift apart.
 *
 * Two rules this file exists to hold:
 *
 *   1. THE SERVER DECIDES. Hiding the tile disables nothing - api/submit_instant_resolve.php
 *      is still reachable by anyone who knows the URL. Every surface asks wcc_quick_resolve_*
 *      and the endpoint refuses on its own account.
 *   2. MINUTES ARE RE-CHECKED. The browser sends whatever it likes. One request posting
 *      100000 minutes would quietly rewrite the plant's repair average, so the value is
 *      validated against the configured ceiling and REFUSED when it fails - never silently
 *      replaced by the default, which would make a bad request look like a good one.
 */

/** Shipped defaults. Migration 0030 writes the same values into app_settings. */
const WCC_QR_DEFAULTS = [
    'quick_resolve_enabled'         => '1',
    'quick_resolve_default_minutes' => '10',
    'quick_resolve_presets'         => '5,10,15,30,45,60',
    'quick_resolve_max_minutes'     => '120',
];

const WCC_QR_CEILING     = 480;   // 8h - past this it is not a quick fix, it is a work order
const WCC_QR_MAX_PRESETS = 8;     // more chips than this and the row stops being one tap

/**
 * @return array{enabled:bool,presets:int[],default_minutes:int,max_minutes:int}
 */
function wcc_quick_resolve_settings(PDO $pdo): array
{
    static $cache = null;
    if ($cache !== null) { return $cache; }

    $raw = WCC_QR_DEFAULTS;
    try {
        $st = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key LIKE 'quick_resolve\_%'");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $k = (string)$row['setting_key'];
            if (array_key_exists($k, $raw) && $row['setting_value'] !== null && $row['setting_value'] !== '') {
                $raw[$k] = (string)$row['setting_value'];
            }
        }
    } catch (PDOException $e) {
        /* the settings table is not a reason to take down ticket logging */
        error_log('[WCC quick_resolve] settings read failed: ' . $e->getMessage());
    }

    $max     = wcc_qr_int($raw['quick_resolve_max_minutes'], 1, WCC_QR_CEILING, (int)WCC_QR_DEFAULTS['quick_resolve_max_minutes'], 'max_minutes');
    $default = wcc_qr_int($raw['quick_resolve_default_minutes'], 1, $max, (int)WCC_QR_DEFAULTS['quick_resolve_default_minutes'], 'default_minutes');
    $presets = wcc_quick_resolve_parse_presets($raw['quick_resolve_presets'], $max);

    /* The default is the preselected chip, so it has to BE a chip. */
    if (!in_array($default, $presets, true)) {
        $presets[] = $default;
        sort($presets);
        $presets = array_slice($presets, 0, WCC_QR_MAX_PRESETS);
        if (!in_array($default, $presets, true)) { $presets[count($presets) - 1] = $default; sort($presets); }
    }

    $cache = [
        'enabled'         => ($raw['quick_resolve_enabled'] === '1'),
        'presets'         => $presets,
        'default_minutes' => $default,
        'max_minutes'     => $max,
    ];
    return $cache;
}

/** Convenience for the surfaces that only care whether the feature is on. */
function wcc_quick_resolve_enabled(PDO $pdo): bool
{
    return wcc_quick_resolve_settings($pdo)['enabled'];
}

/**
 * Parse the admin's comma-separated chip list: integers only, in range, deduped, sorted.
 * Junk is dropped rather than guessed at, and an empty result falls back to the shipped list.
 *
 * @return int[]
 */
function wcc_quick_resolve_parse_presets(string $csv, int $max): array
{
    $out = [];
    foreach (explode(',', $csv) as $piece) {
        $piece = trim($piece);
        if ($piece === '' || !ctype_digit($piece)) { continue; }
        $n = (int)$piece;
        if ($n >= 1 && $n <= $max) { $out[$n] = $n; }
    }
    ksort($out);
    $out = array_values($out);
    if ($out === []) {
        $out = wcc_quick_resolve_parse_presets(WCC_QR_DEFAULTS['quick_resolve_presets'], $max);
        if ($out === []) { $out = [min($max, 10)]; }
    }
    return array_slice($out, 0, WCC_QR_MAX_PRESETS);
}

/**
 * Validate a client-submitted duration.
 *
 * Returns null for REFUSE. Callers must not substitute the default on null: a refusal that
 * silently becomes a successful write is the bug this function exists to prevent.
 * Any whole number of minutes within the ceiling is accepted - the presets are the one-tap
 * shortcuts, not the permitted set, because "Other..." exists for the honest 25-minute fix.
 */
function wcc_quick_resolve_valid_minutes($raw, array $settings): ?int
{
    if (is_string($raw)) { $raw = trim($raw); }
    if ($raw === null || $raw === '' || is_bool($raw) || is_array($raw)) { return null; }
    if (is_float($raw) && $raw != (int)$raw) { return null; }
    if (is_string($raw) && !ctype_digit($raw)) { return null; }
    $n = (int)$raw;
    if ($n < 1 || $n > (int)$settings['max_minutes']) { return null; }
    return $n;
}

/**
 * An out-of-range configured value is replaced by the shipped default and logged - NOT
 * clamped into range. Clamping would hide the bad setting and leave the admin looking at a
 * number the app is not using (see the clamps-destroy-evidence lesson).
 */
function wcc_qr_int(string $value, int $lo, int $hi, int $fallback, string $label): int
{
    $value = trim($value);
    if ($value !== '' && ctype_digit($value)) {
        $n = (int)$value;
        if ($n >= $lo && $n <= $hi) { return $n; }
    }
    error_log('[WCC quick_resolve] ' . $label . ' out of range (' . $value . '), using ' . $fallback);
    return $fallback;
}
