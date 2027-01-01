<?php

require_once __DIR__ . '/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * WCC CMMS - inline SVG icon set (Tabler Icons, outline + filled).
 *
 * VERBATIM Tabler path data, generated from the upstream .svg files - not redrawn. That
 * distinction is the whole point of this docblock. An earlier copy of this file described itself
 * as being "in the Tabler Icons visual language", and under that licence 39 of the 40 visual-
 * passcode glyphs had been reconstructed freehand: `feather` was three strokes with no vanes
 * around an unclosed quadrilateral, `bug` was missing four legs, `cookie-man` five of its six
 * parts, `anchor` had straight flukes. Users could not name their own passcode symbol, and in a
 * challenge with a ten-attempts-per-quarter-hour lockout that is an authentication defect rather
 * than a cosmetic one.
 *
 * DO NOT hand-edit an entry. Regenerate with `php _audit/gen_icons.php`, which extracts from the
 * upstream files and refuses to emit anything it cannot parse, and commit inc/icons.tabler.json
 * with it. _audit/verify_icons.php fails if the two drift apart.
 *
 * Bundled locally rather than pulled from a CDN, because the shop-floor intranet has no internet:
 * an external icon font would simply fail to load there.
 *
 * Because they draw with `stroke="currentColor"` / `fill="currentColor"`, they inherit the
 * surrounding text colour and adapt to light and dark automatically - something emoji cannot do.
 * Colour a status by wrapping in a span or passing a class that sets `color`.
 *
 * Tabler Icons are MIT licensed (https://tabler.io/icons).
 */

/** name => inner SVG markup (no <svg> wrapper; that is added by wcc_icon()). */
const WCC_TABLER_ICONS = [

    // stroke icons ----------------------------------------------------------
    'circle-check' =>
        '<path d="M3 12a9 9 0 1 0 18 0a9 9 0 1 0 -18 0"/><path d="M9 12l2 2l4 -4"/>',
    'alert-triangle' =>
        '<path d="M12 9v4"/>'
        . '<path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636 -2.87l-8.106 -13.536a1.914 1.914 0 0 0 -3.274 0"/>'
        . '<path d="M12 16h.01"/>',
    'alert-octagon' =>
        '<path d="M12.802 2.165l5.575 2.389c.48 .206 .863 .589 1.07 1.07l2.388 5.574c.22 .512 .22 1.092 0 1.604l-2.389 5.575c-.206 .48 -.589 .863 -1.07 1.07l-5.574 2.388c-.512 .22 -1.092 .22 -1.604 0l-5.575 -2.389a2.036 2.036 0 0 1 -1.07 -1.07l-2.388 -5.574a2.036 2.036 0 0 1 0 -1.604l2.389 -5.575c.206 -.48 .589 -.863 1.07 -1.07l5.574 -2.388a2.036 2.036 0 0 1 1.604 0"/>'
        . '<path d="M12 8v4"/><path d="M12 16h.01"/>',
    'circle-x' =>
        '<path d="M3 12a9 9 0 1 0 18 0a9 9 0 1 0 -18 0"/><path d="M10 10l4 4m0 -4l-4 4"/>',
    'ban' =>
        '<path d="M3 12a9 9 0 1 0 18 0a9 9 0 1 0 -18 0"/><path d="M5.7 5.7l12.6 12.6"/>',
    'truck-delivery' =>
        '<path d="M5 17a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/><path d="M15 17a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/>'
        . '<path d="M5 17h-2v-4m-1 -8h11v12m-4 0h6m4 0h2v-6h-8m0 -5h5l3 5"/><path d="M3 9l4 0"/>',
    'package' =>
        '<path d="M12 3l8 4.5l0 9l-8 4.5l-8 -4.5l0 -9l8 -4.5"/><path d="M12 12l8 -4.5"/>'
        . '<path d="M12 12l0 9"/><path d="M12 12l-8 -4.5"/><path d="M16 5.25l-8 4.5"/>',

    // fill icons (need fill="currentColor" stroke="none") -------------------
    'star-filled' =>
        '<path fill="currentColor" stroke="none" d="M8.243 7.34l-6.38 .925l-.113 .023a1 1 0 0 0 -.44 1.684l4.622 4.499l-1.09 6.355l-.013 .11a1 1 0 0 0 1.464 .944l5.706 -3l5.693 3l.1 .046a1 1 0 0 0 1.352 -1.1l-1.091 -6.355l4.624 -4.5l.078 -.085a1 1 0 0 0 -.633 -1.62l-6.38 -.926l-2.852 -5.78a1 1 0 0 0 -1.794 0l-2.853 5.78z"/>',

    // Lite 2FA visual passcode icons (Tabler, 24x24, MIT) -------------------
    'flame' =>
        '<path d="M12 10.941c2.333 -3.308 .167 -7.823 -1 -8.941c0 3.395 -2.235 5.299 -3.667 6.706c-1.43 1.408 -2.333 3.294 -2.333 5.588c0 3.704 3.134 6.706 7 6.706c3.866 0 7 -3.002 7 -6.706c0 -1.712 -1.232 -4.403 -2.333 -5.588c-2.084 3.353 -3.257 3.353 -4.667 2.235"/>',
    'pentagon' =>
        '<path d="M13.163 2.168l8.021 5.828c.694 .504 .984 1.397 .719 2.212l-3.064 9.43a1.978 1.978 0 0 1 -1.881 1.367h-9.916a1.978 1.978 0 0 1 -1.881 -1.367l-3.064 -9.43a1.978 1.978 0 0 1 .719 -2.212l8.021 -5.828a1.978 1.978 0 0 1 2.326 0"/>',
    'home-2' =>
        '<path d="M5 12l-2 0l9 -9l9 9l-2 0"/><path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2 -2v-7"/>'
        . '<path d="M10 12h4v4h-4l0 -4"/>',
    'circle-key' =>
        '<path d="M12 10a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/><path d="M21 12a9 9 0 1 1 -18 0a9 9 0 0 1 18 0"/>'
        . '<path d="M12.5 11.5l-4 4l1.5 1.5"/><path d="M12 15l-1.5 -1.5"/>',
    'triangle-inverted' =>
        '<path d="M10.363 20.405l-8.106 -13.534a1.914 1.914 0 0 1 1.636 -2.871h16.214a1.914 1.914 0 0 1 1.636 2.871l-8.106 13.534a1.914 1.914 0 0 1 -3.274 0"/>',
    'seedling' =>
        '<path d="M12 10a6 6 0 0 0 -6 -6h-3v2a6 6 0 0 0 6 6h3"/>'
        . '<path d="M12 14a6 6 0 0 1 6 -6h3v1a6 6 0 0 1 -6 6h-3"/><path d="M12 20l0 -10"/>',
    'cookie-man' =>
        '<path d="M12 2a5 5 0 0 1 2.845 9.112l.147 .369l1.755 -.803c.969 -.443 2.12 -.032 2.571 .918a1.88 1.88 0 0 1 -.787 2.447l-.148 .076l-2.383 1.089v2.02l1.426 1.425l.114 .125a1.96 1.96 0 0 1 -2.762 2.762l-.125 -.114l-2.079 -2.08l-.114 -.124a2 2 0 0 1 -.161 -.22h-.599q -.071 .114 -.16 .22l-.115 .125l-2.08 2.079a1.96 1.96 0 0 1 -2.886 -2.648l.114 -.125l1.427 -1.426v-2.019l-2.383 -1.09l-.148 -.075a1.88 1.88 0 0 1 -.787 -2.447c.429 -.902 1.489 -1.318 2.424 -.978l.147 .06l1.755 .803l.147 -.369a5 5 0 0 1 -2.15 -3.895v-.217a5 5 0 0 1 5 -5l-.005 0"/>'
        . '<path d="M12 16h.01"/><path d="M12 13h.01"/><path d="M10 7h.01"/><path d="M14 7h.01"/>'
        . '<path d="M12 9h.01"/>',
    'magnet' =>
        '<path d="M4 13v-8a2 2 0 0 1 2 -2h1a2 2 0 0 1 2 2v8a2 2 0 0 0 6 0v-8a2 2 0 0 1 2 -2h1a2 2 0 0 1 2 2v8a8 8 0 0 1 -16 0"/>'
        . '<path d="M4 8l5 0"/><path d="M15 8l4 0"/>',
    'spade' =>
        '<path d="M12 3l4.919 4.5c.61 .587 1.177 1.177 1.703 1.771a5.527 5.527 0 0 1 .264 6.979c-1.18 1.56 -3.338 1.92 -4.886 .75v1l1 3h-6l1 -3v-1c-1.54 1.07 -3.735 .772 -4.886 -.75a5.527 5.527 0 0 1 .264 -6.979a30.883 30.883 0 0 1 1.703 -1.771a1541.72 1541.72 0 0 1 4.919 -4.5"/>',
    'clover' =>
        '<path d="M12 10l-3.397 -3.44a2.104 2.104 0 0 1 0 -2.95a2.04 2.04 0 0 1 2.912 0l.485 .39l.485 -.39a2.04 2.04 0 0 1 2.912 0a2.104 2.104 0 0 1 0 2.95l-3.397 3.44"/>'
        . '<path d="M12 14l-3.397 3.44a2.104 2.104 0 0 0 0 2.95a2.04 2.04 0 0 0 2.912 0l.485 -.39l.485 .39a2.04 2.04 0 0 0 2.912 0a2.104 2.104 0 0 0 0 -2.95l-3.397 -3.44"/>'
        . '<path d="M14 12l3.44 -3.397a2.104 2.104 0 0 1 2.95 0a2.04 2.04 0 0 1 0 2.912l-.39 .485l.39 .485a2.04 2.04 0 0 1 0 2.912a2.104 2.104 0 0 1 -2.95 0l-3.44 -3.397"/>'
        . '<path d="M10 12l-3.44 -3.397a2.104 2.104 0 0 0 -2.95 0a2.04 2.04 0 0 0 0 2.912l.39 .485l-.39 .485a2.04 2.04 0 0 0 0 2.912a2.104 2.104 0 0 0 2.95 0l3.44 -3.397"/>',
    'triangle' =>
        '<path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636 -2.87l-8.106 -13.536a1.914 1.914 0 0 0 -3.274 0"/>',
    'hexagon' =>
        '<path d="M19.875 6.27a2.225 2.225 0 0 1 1.125 1.948v7.284c0 .809 -.443 1.555 -1.158 1.948l-6.75 4.27a2.269 2.269 0 0 1 -2.184 0l-6.75 -4.27a2.225 2.225 0 0 1 -1.158 -1.948v-7.285c0 -.809 .443 -1.554 1.158 -1.947l6.75 -3.98a2.33 2.33 0 0 1 2.25 0l6.75 3.98h-.033"/>',
    'sun-high' =>
        '<path d="M14.828 14.828a4 4 0 1 0 -5.656 -5.656a4 4 0 0 0 5.656 5.656"/>'
        . '<path d="M6.343 17.657l-1.414 1.414"/><path d="M6.343 6.343l-1.414 -1.414"/>'
        . '<path d="M17.657 6.343l1.414 -1.414"/><path d="M17.657 17.657l1.414 1.414"/><path d="M4 12h-2"/>'
        . '<path d="M12 4v-2"/><path d="M20 12h2"/><path d="M12 20v2"/>',
    'heart' =>
        '<path d="M19.5 12.572l-7.5 7.428l-7.5 -7.428a5 5 0 1 1 7.5 -6.566a5 5 0 1 1 7.5 6.572"/>',
    'leaf' =>
        '<path d="M5 21c.5 -4.5 2.5 -8 7 -10"/>'
        . '<path d="M9 18c6.218 0 10.5 -3.288 11 -12v-2h-4.014c-9 0 -11.986 4 -12 9c0 1 0 3 2 5h3l.014 0"/>',
    'spider' =>
        '<path d="M5 4v2l5 5"/><path d="M2.5 9.5l1.5 1.5h6"/><path d="M4 19v-2l6 -6"/>'
        . '<path d="M19 4v2l-5 5"/><path d="M21.5 9.5l-1.5 1.5h-6"/><path d="M20 19v-2l-6 -6"/>'
        . '<path d="M8 15a4 4 0 1 0 8 0a4 4 0 1 0 -8 0"/><path d="M10 9a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/>',
    'meteor' =>
        '<path d="M21 3l-5 9h5l-6.891 7.086a6.5 6.5 0 1 1 -8.855 -9.506l7.746 -6.58l-1 5l9 -5"/>'
        . '<path d="M7 14.5a2.5 2.5 0 1 0 5 0a2.5 2.5 0 1 0 -5 0"/>',
    'circles' =>
        '<path d="M8 7a4 4 0 1 0 8 0a4 4 0 1 0 -8 0"/><path d="M2.5 17a4 4 0 1 0 8 0a4 4 0 1 0 -8 0"/>'
        . '<path d="M13.5 17a4 4 0 1 0 8 0a4 4 0 1 0 -8 0"/>',
    'square' =>
        '<path d="M3 5a2 2 0 0 1 2 -2h14a2 2 0 0 1 2 2v14a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2v-14"/>',
    'feather' =>
        '<path d="M4 20l10 -10m0 -5v5h5m-9 -1v5h5m-9 -1v5h5m-5 -5l4 -4l4 -4"/>'
        . '<path d="M19 10c.638 -.636 1 -1.515 1 -2.486a3.515 3.515 0 0 0 -3.517 -3.514c-.97 0 -1.847 .367 -2.483 1m-3 13l4 -4l4 -4"/>',
    'air-balloon' =>
        '<path d="M9 21v-3h6v3a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1"/>'
        . '<path d="M9 18c-2.347 -2.169 -5 -5.226 -5 -8a8 8 0 1 1 16 0c0 2.774 -2.653 5.831 -5 8"/>'
        . '<path d="M5.5 14h13"/><path d="M10 14c-1.69 -4.712 -.924 -8.197 0 -11.602"/>'
        . '<path d="M14 14c1.469 -3.867 1.19 -7.735 0 -11.602"/>',
    'circle' =>
        '<path d="M3 12a9 9 0 1 0 18 0a9 9 0 1 0 -18 0"/>',
    'square-dot' =>
        '<path d="M3 5a2 2 0 0 1 2 -2h14a2 2 0 0 1 2 2v14a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2v-14"/>'
        . '<path d="M11 12a1 1 0 1 0 2 0a1 1 0 1 0 -2 0"/>',
    'square-rotated' =>
        '<path d="M13.446 2.6l7.955 7.954a2.045 2.045 0 0 1 0 2.892l-7.955 7.955a2.045 2.045 0 0 1 -2.892 0l-7.955 -7.955a2.045 2.045 0 0 1 0 -2.892l7.955 -7.955a2.045 2.045 0 0 1 2.892 0"/>',
    'rectangle-vertical' =>
        '<path d="M5 5a2 2 0 0 1 2 -2h10a2 2 0 0 1 2 2v14a2 2 0 0 1 -2 2h-10a2 2 0 0 1 -2 -2l0 -14"/>',
    'square-asterisk' =>
        '<path d="M3 5a2 2 0 0 1 2 -2h14a2 2 0 0 1 2 2v14a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2v-14"/>'
        . '<path d="M12 8.5v7"/><path d="M9 10l6 4"/><path d="M9 14l6 -4"/>',
    'pinned' =>
        '<path d="M9 4v6l-2 4v2h10v-2l-2 -4v-6"/><path d="M12 16l0 5"/><path d="M8 4l8 0"/>',
    'cone' =>
        '<path d="M21 17.998v-.5l-8.13 -14.99a1 1 0 0 0 -1.74 0l-8.13 14.989v.5c0 1.659 4.03 3.003 9 3.003s9 -1.344 9 -3.002"/>',
    'bolt' =>
        '<path d="M13 3l0 7l6 0l-8 11l0 -7l-6 0l8 -11"/>',
    'jewish-star' =>
        '<path d="M12 2l3 5h6l-3 5l3 5h-6l-3 5l-3 -5h-6l3 -5l-3 -5h6l3 -5"/>',
    'paw' =>
        '<path d="M14.7 13.5c-1.1 -2 -1.441 -2.5 -2.7 -2.5c-1.259 0 -1.736 .755 -2.836 2.747c-.942 1.703 -2.846 1.845 -3.321 3.291c-.097 .265 -.145 .677 -.143 .962c0 1.176 .787 2 1.8 2c1.259 0 3 -1 4.5 -1s3.241 1 4.5 1c1.013 0 1.8 -.823 1.8 -2c0 -.285 -.049 -.697 -.146 -.962c-.475 -1.451 -2.512 -1.835 -3.454 -3.538"/>'
        . '<path d="M20.188 8.082a1.039 1.039 0 0 0 -.406 -.082h-.015c-.735 .012 -1.56 .75 -1.993 1.866c-.519 1.335 -.28 2.7 .538 3.052c.129 .055 .267 .082 .406 .082c.739 0 1.575 -.742 2.011 -1.866c.516 -1.335 .273 -2.7 -.54 -3.052l-.001 0"/>'
        . '<path d="M9.474 9c.055 0 .109 0 .163 -.011c.944 -.128 1.533 -1.346 1.32 -2.722c-.203 -1.297 -1.047 -2.267 -1.932 -2.267c-.055 0 -.109 0 -.163 .011c-.944 .128 -1.533 1.346 -1.32 2.722c.204 1.293 1.048 2.267 1.933 2.267"/>'
        . '<path d="M16.456 6.733c.214 -1.376 -.375 -2.594 -1.32 -2.722a1.164 1.164 0 0 0 -.162 -.011c-.885 0 -1.728 .97 -1.93 2.267c-.214 1.376 .375 2.594 1.32 2.722c.054 .007 .108 .011 .162 .011c.885 0 1.73 -.974 1.93 -2.267"/>'
        . '<path d="M5.69 12.918c.816 -.352 1.054 -1.719 .536 -3.052c-.436 -1.124 -1.271 -1.866 -2.009 -1.866c-.14 0 -.277 .027 -.407 .082c-.816 .352 -1.054 1.719 -.536 3.052c.436 1.124 1.271 1.866 2.009 1.866c.14 0 .277 -.027 .407 -.082"/>',
    'cactus' =>
        '<path d="M6 9v1a3 3 0 0 0 3 3h1"/><path d="M18 8v5a3 3 0 0 1 -3 3h-1"/>'
        . '<path d="M10 21v-16a2 2 0 1 1 4 0v16"/><path d="M7 21h10"/>',
    'sun-low' =>
        '<path d="M8 12a4 4 0 1 0 8 0a4 4 0 1 0 -8 0"/><path d="M4 12h.01"/><path d="M12 4v.01"/>'
        . '<path d="M20 12h.01"/><path d="M12 20v.01"/><path d="M6.31 6.31l-.01 -.01"/>'
        . '<path d="M17.71 6.31l-.01 -.01"/><path d="M17.7 17.7l.01 .01"/><path d="M6.3 17.7l.01 .01"/>',
    'circle-letter-y' =>
        '<path d="M3 12a9 9 0 1 0 18 0a9 9 0 1 0 -18 0"/><path d="M10 8l2 5l2 -5"/><path d="M12 16v-3"/>',
    'bug' =>
        '<path d="M9 9v-1a3 3 0 0 1 6 0v1"/>'
        . '<path d="M8 9h8a6 6 0 0 1 1 3v3a5 5 0 0 1 -10 0v-3a6 6 0 0 1 1 -3"/><path d="M3 13l4 0"/>'
        . '<path d="M17 13l4 0"/><path d="M12 20l0 -6"/><path d="M4 19l3.35 -2"/>'
        . '<path d="M20 19l-3.35 -2"/><path d="M4 7l3.75 2.4"/><path d="M20 7l-3.75 2.4"/>',
    'truck' =>
        '<path d="M5 17a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/><path d="M15 17a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/>'
        . '<path d="M5 17h-2v-11a1 1 0 0 1 1 -1h9v12m-4 0h6m4 0h2v-6h-8m0 -5h5l3 5"/>',
    'car' =>
        '<path d="M5 17a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/><path d="M15 17a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/>'
        . '<path d="M5 17h-2v-6l2 -5h9l4 5h1a2 2 0 0 1 2 2v4h-2m-4 0h-6m-6 -6h15m-6 0v-5"/>',
    'anchor' =>
        '<path d="M12 9v12m-8 -8a8 8 0 0 0 16 0m1 0h-2m-14 0h-2"/>'
        . '<path d="M9 6a3 3 0 1 0 6 0a3 3 0 1 0 -6 0"/>',
    'crown' =>
        '<path d="M12 6l4 6l5 -4l-2 10h-14l-2 -10l5 4l4 -6"/>',
    'diamond' =>
        '<path d="M6 5h12l3 5l-8.5 9.5a.7 .7 0 0 1 -1 0l-8.5 -9.5l3 -5"/><path d="M10 12l-2 -2.2l.6 -1"/>',
];

/**
 * Render an icon as inline SVG.
 *
 * @param string $name  key in WCC_TABLER_ICONS
 * @param array  $opts  class, title (tooltip + aria-label), size (px), color (CSS)
 */
function wcc_icon(string $name, array $opts = []): string
{
    $inner = WCC_TABLER_ICONS[$name] ?? null;
    if ($inner === null) return '';

    $size  = (int)($opts['size'] ?? 20);
    $class = trim('wcc-icon ' . ($opts['class'] ?? ''));
    $title = $opts['title'] ?? '';
    $color = $opts['color'] ?? '';

    // A titled icon is meaningful to assistive tech; an untitled one is decoration.
    $a11y  = $title !== ''
        ? 'role="img" aria-label="' . htmlspecialchars($title) . '"'
        : 'aria-hidden="true" focusable="false"';
    $style = 'vertical-align:middle;' . ($color !== '' ? 'color:' . htmlspecialchars($color) . ';' : '');

    $svg = '<svg class="' . htmlspecialchars($class) . '" ' . $a11y
         . ' width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24"'
         . ' fill="none" stroke="currentColor" stroke-width="2"'
         . ' stroke-linecap="round" stroke-linejoin="round" data-cn="' . WCC_CN . '" data-css="' . $style . '">';
    if ($title !== '') $svg .= '<title>' . htmlspecialchars($title) . '</title>';
    $svg .= $inner . '</svg>';

    return $svg;
}
