<?php
/**
 * WCC CMMS — lightweight i18n (JSON language packs).
 *
 *   __('nav.tickets')
 *   __e('nav.tickets')                    // HTML-escaped
 *   __('search.n_of_total', ['visible'=>12,'total'=>148])
 *
 * Context for translators: lang/en.context.json + glossary.json + en.context.md
 * (not loaded at runtime).
 */

if (defined('WCC_I18N_LOADED')) {
    return;
}
define('WCC_I18N_LOADED', 1);

/**
 * Full catalog: code => [label, native, group, rtl, wave]
 * group used for profile <optgroup>.
 */
function wcc_locale_catalog(): array
{
    static $cat = null;
    if ($cat !== null) {
        return $cat;
    }
    // Groups are geographic only — equal weight in the profile picker (no priority tiers).
    $cat = [
        'en' => ['label' => 'English', 'native' => 'English', 'group' => 'English', 'rtl' => false, 'wave' => 0],
        // South & Southeast Asia
        'hi' => ['label' => 'Hindi', 'native' => 'हिन्दी', 'group' => 'South & Southeast Asia', 'rtl' => false, 'wave' => 1],
        'vi' => ['label' => 'Vietnamese', 'native' => 'Tiếng Việt', 'group' => 'South & Southeast Asia', 'rtl' => false, 'wave' => 1],
        'id' => ['label' => 'Bahasa Indonesia', 'native' => 'Bahasa Indonesia', 'group' => 'South & Southeast Asia', 'rtl' => false, 'wave' => 1],
        'bn' => ['label' => 'Bengali', 'native' => 'বাংলা', 'group' => 'South & Southeast Asia', 'rtl' => false, 'wave' => 2],
        'fil' => ['label' => 'Filipino', 'native' => 'Filipino', 'group' => 'South & Southeast Asia', 'rtl' => false, 'wave' => 2],
        'ms' => ['label' => 'Malay', 'native' => 'Bahasa Melayu', 'group' => 'South & Southeast Asia', 'rtl' => false, 'wave' => 3],
        // India
        'ta' => ['label' => 'Tamil', 'native' => 'தமிழ்', 'group' => 'India', 'rtl' => false, 'wave' => 3],
        'te' => ['label' => 'Telugu', 'native' => 'తెలుగు', 'group' => 'India', 'rtl' => false, 'wave' => 3],
        'mr' => ['label' => 'Marathi', 'native' => 'मराठी', 'group' => 'India', 'rtl' => false, 'wave' => 3],
        'gu' => ['label' => 'Gujarati', 'native' => 'ગુજરાતી', 'group' => 'India', 'rtl' => false, 'wave' => 3],
        'kn' => ['label' => 'Kannada', 'native' => 'ಕನ್ನಡ', 'group' => 'India', 'rtl' => false, 'wave' => 3],
        'ml' => ['label' => 'Malayalam', 'native' => 'മലയാളം', 'group' => 'India', 'rtl' => false, 'wave' => 3],
        'pa' => ['label' => 'Punjabi', 'native' => 'ਪੰਜਾਬੀ', 'group' => 'India', 'rtl' => false, 'wave' => 3],
        // Middle East & North Africa (RTL where noted)
        'ar' => ['label' => 'Arabic', 'native' => 'العربية', 'group' => 'Middle East & North Africa', 'rtl' => true, 'wave' => 2],
        'ur' => ['label' => 'Urdu', 'native' => 'اردو', 'group' => 'Middle East & North Africa', 'rtl' => true, 'wave' => 2],
        // Europe & Americas
        'fr' => ['label' => 'French', 'native' => 'Français', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 2],
        'es' => ['label' => 'Spanish', 'native' => 'Español', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 2],
        'de' => ['label' => 'German', 'native' => 'Deutsch', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 3],
        'pt' => ['label' => 'Portuguese', 'native' => 'Português', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 3],
        'pt-BR' => ['label' => 'Portuguese (Brazil)', 'native' => 'Português (Brasil)', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 3],
        'it' => ['label' => 'Italian', 'native' => 'Italiano', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 3],
        'nl' => ['label' => 'Dutch', 'native' => 'Nederlands', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 4],
        'pl' => ['label' => 'Polish', 'native' => 'Polski', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 4],
        'ru' => ['label' => 'Russian', 'native' => 'Русский', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 3],
        'tr' => ['label' => 'Turkish', 'native' => 'Türkçe', 'group' => 'Europe & Americas', 'rtl' => false, 'wave' => 3],
        // East Asia
        'zh-Hans' => ['label' => 'Chinese (Simplified)', 'native' => '简体中文', 'group' => 'East Asia', 'rtl' => false, 'wave' => 3],
        'ja' => ['label' => 'Japanese', 'native' => '日本語', 'group' => 'East Asia', 'rtl' => false, 'wave' => 3],
        'th' => ['label' => 'Thai', 'native' => 'ไทย', 'group' => 'East Asia', 'rtl' => false, 'wave' => 3],
        // Africa
        'sw' => ['label' => 'Swahili', 'native' => 'Kiswahili', 'group' => 'Africa', 'rtl' => false, 'wave' => 3],
        'ha' => ['label' => 'Hausa', 'native' => 'Hausa', 'group' => 'Africa', 'rtl' => false, 'wave' => 4],
        'yo' => ['label' => 'Yoruba', 'native' => 'Yorùbá', 'group' => 'Africa', 'rtl' => false, 'wave' => 4],
        'ig' => ['label' => 'Igbo', 'native' => 'Igbo', 'group' => 'Africa', 'rtl' => false, 'wave' => 4],
        'am' => ['label' => 'Amharic', 'native' => 'አማርኛ', 'group' => 'Africa', 'rtl' => false, 'wave' => 4],
    ];
    return $cat;
}

/* Lazily booted by wcc_i18n_boot(): DICT and FALLBACK become array<string,string>,
   LOCALE a string. Not expressible as @var - $GLOBALS entries carry no declared type,
   and claiming one contradicts the native array<mixed>. */
$GLOBALS['WCC_I18N_DICT'] = null;
$GLOBALS['WCC_I18N_FALLBACK'] = null;
$GLOBALS['WCC_I18N_LOCALE'] = null;

function wcc_locale_normalize(?string $code): string
{
    $code = trim((string)$code);
    if ($code === '') {
        return 'en';
    }
    // Preserve case for pt-BR / zh-Hans style tags
    $catalog = wcc_locale_catalog();
    if (isset($catalog[$code])) {
        return $code;
    }
    $lower = strtolower($code);
    foreach (array_keys($catalog) as $k) {
        if (strtolower($k) === $lower) {
            return $k;
        }
    }
    return 'en';
}

function wcc_locale(): string
{
    if (!empty($GLOBALS['WCC_I18N_LOCALE'])) {
        return (string)$GLOBALS['WCC_I18N_LOCALE'];
    }
    $fromSession = (session_status() === PHP_SESSION_ACTIVE) ? ($_SESSION['locale'] ?? null) : null;
    $loc = wcc_locale_normalize(is_string($fromSession) ? $fromSession : 'en');
    $GLOBALS['WCC_I18N_LOCALE'] = $loc;
    return $loc;
}

function wcc_locale_dir(?string $locale = null): string
{
    $loc = wcc_locale_normalize($locale ?? wcc_locale());
    $cat = wcc_locale_catalog();
    return !empty($cat[$loc]['rtl']) ? 'rtl' : 'ltr';
}

/** Whether a dedicated pack file exists and has at least one key */
function wcc_locale_pack_ready(string $locale): bool
{
    $locale = wcc_locale_normalize($locale);
    if ($locale === 'en') {
        return true;
    }
    $path = wcc_i18n_lang_dir() . DIRECTORY_SEPARATOR . $locale . '.json';
    if (!is_readable($path)) {
        return false;
    }
    $data = json_decode((string)file_get_contents($path), true);
    return is_array($data) && count($data) > 0;
}

function wcc_i18n_lang_dir(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lang';
}

/** @return array<string, string> */
function wcc_i18n_load_file(string $locale): array
{
    $path = wcc_i18n_lang_dir() . DIRECTORY_SEPARATOR . $locale . '.json';
    if (!is_readable($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        error_log('[WCC i18n] Invalid JSON: ' . $path);
        return [];
    }
    $out = [];
    foreach ($data as $k => $v) {
        if (is_string($k) && (is_string($v) || is_numeric($v))) {
            $out[$k] = (string)$v;
        }
    }
    return $out;
}

function wcc_i18n_boot(?string $locale = null): void
{
    $loc = wcc_locale_normalize($locale ?? wcc_locale());
    $GLOBALS['WCC_I18N_LOCALE'] = $loc;
    if ($GLOBALS['WCC_I18N_FALLBACK'] === null) {
        $GLOBALS['WCC_I18N_FALLBACK'] = wcc_i18n_load_file('en');
    }
    if ($loc === 'en') {
        $GLOBALS['WCC_I18N_DICT'] = $GLOBALS['WCC_I18N_FALLBACK'];
    } else {
        $dict = wcc_i18n_load_file($loc);
        $GLOBALS['WCC_I18N_DICT'] = array_merge($GLOBALS['WCC_I18N_FALLBACK'] ?? [], $dict);
    }
}

/**
 * @param array<string, string|int|float> $vars
 *
 * Taint is tracked per call site: a call's result carries the taint of THAT call's $vars only.
 * Unspecialized, one caller passing request data made all ~4,000 __() results tainted to the
 * taint gate (2026-10-03: 500 findings from one vendor error). The wrappers below are specialized
 * too, and the ones that call __() also declare @psalm-flow: Psalm 5 drops a parameter's taint
 * through a specialized call nested in another function.
 * Gate trap: Psalm follows a call into these helpers only when the calling file reaches this file
 * through require/include. A bait file without that include reported no flow through them either
 * way, and on 2026-10-03 that was misread as "specialization loses flows" (_audit/run_taint.php).
 * The flow is declared, not left to Psalm to find in the body: a run on 8 threads (2026-10-15) lost
 * the body's $vars -> strtr -> return path and missed the gate's __() bait, while every helper
 * declaring @psalm-flow was still reported.
 * @psalm-taint-specialize
 * @psalm-flow ($key, $vars) -> return
 */
function __(string $key, array $vars = []): string
{
    if ($GLOBALS['WCC_I18N_DICT'] === null) {
        wcc_i18n_boot();
    }
    $dict = $GLOBALS['WCC_I18N_DICT'] ?? [];
    $fb   = $GLOBALS['WCC_I18N_FALLBACK'] ?? [];
    $str  = $dict[$key] ?? $fb[$key] ?? $key;
    if ($vars !== []) {
        // One pass, longest name first: ':page' never eats the start of ':pages', and a
        // substituted value is never rescanned for another placeholder.
        $map = [];
        $rtl = (bool)(wcc_locale_catalog()[(string)$GLOBALS['WCC_I18N_LOCALE']]['rtl'] ?? false);
        foreach ($vars as $name => $value) {
            $map[':' . $name] = $rtl ? wcc_rtl_date((string)$value) : (string)$value;
        }
        $str = strtr($str, $map);
    }
    return $str;
}

/**
 * A date inside a right-to-left sentence keeps its order: after an Arabic letter the browser shows 2026-12-24 as
 * 24-12-2026, so the date travels between U+2066 and U+2069 (an invisible left-to-right island). The twin is in
 * js/wcc-i18n.js; _audit/verify_i18n_rtl.php keeps the two alike.
 */
function wcc_rtl_date(string $v): string
{
    return preg_match('/^\d{4}-\d{2}(-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?)?$/D', $v) === 1 ? "\u{2066}" . $v . "\u{2069}" : $v;
}

/**
 * @psalm-taint-specialize
 * @psalm-flow ($key, $vars) -> return
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 */
function __e(string $key, array $vars = []): string
{
    return htmlspecialchars(__($key, $vars), ENT_QUOTES, 'UTF-8');
}

/**
 * What a person reads for a stored English enum value: __enum('tooling.status', 'In Use') looks up
 * tooling.status.in_use and falls back to the value itself - a value outside the list (a legacy or
 * site-specific one) shows as stored rather than as a raw key. Unescaped, like __().
 * @psalm-taint-specialize
 * @psalm-flow ($value) -> return
 */
function __enum(string $prefix, ?string $value): string
{
    $v = (string)$value;
    if ($v === '') {
        return '';
    }
    $key = $prefix . '.' . trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower($v)), '_');
    $s = __($key);
    return $s === $key ? $v : $s;
}

/**
 * A count in a sentence: key.one for exactly 1, key.other for every other number, :n filled in.
 * Two forms only - a pack whose language has more (ru, pl, ar ...) phrases .other so it reads for
 * any count ("Days: :n") rather than picking a wrong ending.
 * @psalm-taint-specialize
 * @psalm-flow ($key, $vars) -> return
 */
function __n(string $key, int|float $n, array $vars = []): string
{
    return __($key . ((float)$n === 1.0 ? '.one' : '.other'), ['n' => $n] + $vars);
}

/**
 * date() with the month and weekday NAMES in the reader's language: M F D l come from
 * cal.month_short.N / cal.month_long.N / cal.dow_short.W / cal.dow_long.W (W: 0 = Sunday), every
 * other format character is date()'s own, and a backslash escapes as it does in date(). English
 * packs carry exactly what date() prints, so English output is unchanged. Unescaped.
 */
function wcc_date(string $format, ?int $ts = null): string
{
    $ts ??= time();
    $names = [
        'M' => ['cal.month_short.', 'n'], 'F' => ['cal.month_long.', 'n'],
        'D' => ['cal.dow_short.', 'w'],   'l' => ['cal.dow_long.', 'w'],
    ];
    $out = '';
    $run = '';
    $len = strlen($format);
    for ($i = 0; $i < $len; $i++) {
        $c = $format[$i];
        if ($c === '\\' && $i + 1 < $len) {            /* keep the escape for date() to honour */
            $run .= $c . $format[++$i];
            continue;
        }
        if (!isset($names[$c])) {
            $run .= $c;
            continue;
        }
        if ($run !== '') { $out .= date($run, $ts); $run = ''; }
        [$prefix, $idx] = $names[$c];
        $key = $prefix . date($idx, $ts);
        $s = __($key);
        $out .= $s === $key ? date($c, $ts) : $s;
    }
    return $run === '' ? $out : $out . date($run, $ts);
}

/**
 * A translation as a JS string literal for an inline <script>: the HEX flags leave no < > & ' " inside it.
 * @psalm-taint-specialize
 * @psalm-flow ($key, $vars) -> return
 */
function __js(string $key, array $vars = []): string
{
    return (string)json_encode(__($key, $vars), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/**
 * The same literal for handler code inside an HTML attribute: a data-on-* value calling f() with __jsa('k') as its argument.
 * @psalm-taint-specialize
 * @psalm-flow ($key, $vars) -> return
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 */
function __jsa(string $key, array $vars = []): string
{
    return htmlspecialchars(__js($key, $vars), ENT_QUOTES, 'UTF-8');
}

function wcc_set_locale(string $locale, bool $persist = false, ?int $userId = null): string
{
    $loc = wcc_locale_normalize($locale);
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['locale'] = $loc;
    }
    $GLOBALS['WCC_I18N_LOCALE'] = $loc;
    $GLOBALS['WCC_I18N_DICT'] = null;
    wcc_i18n_boot($loc);

    if ($persist && $userId !== null && $userId > 0) {
        try {
            require_once __DIR__ . '/db.php';
            $pdo = get_wcc_db_connection();
            $pdo->prepare('UPDATE users SET locale = ? WHERE user_id = ?')->execute([$loc, $userId]);
        } catch (Throwable $e) {
            error_log('[WCC i18n] persist locale: ' . $e->getMessage());
        }
    }
    return $loc;
}

function wcc_i18n_sync_from_user(array $userRow): void
{
    if (!empty($userRow['locale'])) {
        wcc_set_locale((string)$userRow['locale'], false);
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['locale'])) {
        wcc_set_locale('en', false);
    } else {
        wcc_i18n_boot();
    }
}

/** Runtime dict for JS inject */
function wcc_i18n_js_dict(): array
{
    if ($GLOBALS['WCC_I18N_DICT'] === null) {
        wcc_i18n_boot();
    }
    return $GLOBALS['WCC_I18N_DICT'] ?? [];
}

/**
 * The URL of the browser dictionary for a locale. It is served with a one-day public cache, so the URL
 * has to change whenever its CONTENT can: the locale pack AND en.json, because the response carries the
 * English fallback too. Versioning by the locale pack alone meant a key added to en.json reached a German
 * reader's t() only a day later - showing the raw key ("pcm.matrix.saved") until then.
 */
function wcc_i18n_js_url(string $locale): string
{
    $dir = wcc_i18n_lang_dir();
    $m = max((int)@filemtime($dir . '/' . basename($locale) . '.json'), (int)@filemtime($dir . '/en.json'));
    return '/api/v1/i18n.js.php?l=' . rawurlencode($locale) . '&v=' . (defined('WCC_UI_VERSION') ? WCC_UI_VERSION : '0') . '-' . $m;
}

function wcc_i18n_js_fallback(): array
{
    if ($GLOBALS['WCC_I18N_FALLBACK'] === null) {
        wcc_i18n_boot();
    }
    return $GLOBALS['WCC_I18N_FALLBACK'] ?? [];
}

if (session_status() === PHP_SESSION_ACTIVE) {
    wcc_i18n_boot();
}
