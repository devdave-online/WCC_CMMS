<?php
/**
 * WCC UI asset version — single source of truth for cache-busting.
 * Bump on every CSS/JS deploy (replaces the old ?v=time() anti-pattern
 * that re-downloaded global.css on every request).
 */
if (!defined('WCC_UI_VERSION')) {
    define('WCC_UI_VERSION', 'OB1.5.5');
    // 2026-09-08 (OB1.5.4): js/wcc-ui.min.js and the about-modal assets were edited AFTER
    //   OB1.5.3 was set, so any client that fetched during that window held a stale copy
    //   under a current cache key.
    // 2026-09-23 (OB1.5.5): js/lite2fa-core.js and js/wcc-equip-picker.js are new. Use
    //   wcc_asset() below for anything under active development - see why.
}

/**
 * A cache key for a static asset that cannot go stale.
 *
 * WCC_UI_VERSION alone relies on somebody bumping it AFTER the last edit, and on 2026-09-23 that
 * caught me twice in one session: bump, edit, serve — and every browser that had already fetched
 * the file under the new version kept the old copy. It is the worst kind of symptom, because the
 * server is demonstrably serving the right bytes and only the client is wrong, so the hunt starts
 * in the wrong place. (It cost an hour of believing an animation was broken when it was not.)
 *
 * Appending the file's own modification time removes the discipline entirely. In production the
 * mtime is fixed at deploy, so the URL is stable and caching behaves exactly as it does now; in
 * development every save is automatically a new URL.
 *
 * @param string $webPath web-absolute path, e.g. '/js/lite2fa-core.js'
 */
function wcc_asset(string $webPath): string
{
    $file = dirname(__DIR__) . $webPath;
    $stamp = is_file($file) ? (string)filemtime($file) : '0';
    return $webPath . '?v=' . WCC_UI_VERSION . '-' . $stamp;
}
