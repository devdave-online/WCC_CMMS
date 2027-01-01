# Design system

WCC has one shared stylesheet, a handful of shared scripts and no CSS framework or build step. Pages style themselves
with design tokens, so a theme is a set of variable values, not a search-and-replace across a hundred files.

## Files

| File | Holds |
|---|---|
| `css/global.css` | tokens, base, layout, components, utilities, responsive rules, print, and a LEGACY COMPAT section that shrinks as pages migrate. Do not extend that section |
| `css/<module>-*.css`, `css/pcm.css`, `css/schedule.css` ... | styles of one module or page, loaded by that page through `$extra_css` |
| `js/wcc-csp.js` | the CSP runtime, always first (see [csp.md](csp.md)) |
| `js/wcc-i18n.js` | `t()` and the date helpers (see [i18n.md](i18n.md)) |
| `js/wcc-ui.js` | theme, sidebar, accordion rows, `wcc-modal`, toasts, CSRF helpers, `escapeHtml`, table-search helpers |
| `js/modals.js` | the confirm and alert dialogs (with `_confirm_modal.php`) |
| `js/xmb-wave.js` | the animated background |
| `js/chart.js`, `js/flatpickr.min.js`, `js/qrcode.min.js`, `js/bwip-js-min.js` | vendored libraries |

## Tokens

Every colour, spacing step, radius, font size and shadow is a custom property on `:root`. `.light-theme` defines the
same names again with light values. The rules at the top of `global.css` are:

- pages use `var(--name)` and never a literal colour;
- semantic token names are a stable API and are not renamed;
- nothing renders below 12px (`--fs-xs`).

| Family | Tokens |
|---|---|
| Text | `--text-primary --text-secondary --text-muted --text-accent --accent --accent-hover` |
| Surfaces | `--bg-gradient --panel-bg --panel-border --panel-border-top --surface-1 --surface-2 --border-strong --modal-bg --modal-text` |
| Controls | `--btn-bg --btn-hover-bg --btn-border --btn-hover-border --input-bg --input-border --input-text --focus-ring` |
| Tables | `--table-header-bg --table-row-border --table-row-hover --child-bg --child-content-bg --child-content-text` |
| Intent | `--danger --warning --success --info`, each with `-bg` and `-border` |
| Ticket status | `--status-open-* --status-escalated-* --status-pending-* --status-closed-*` (`-text`, `-bg`, `-border`) |
| Geometry | `--radius-sm/md/lg/xl/full`, `--space-1` … `--space-8` (4px to 40px) |
| Type | `--fs-xs` (12px) `--fs-sm --fs-base --fs-lg --fs-xl --fs-2xl` (28px) |
| Depth, motion | `--shadow-1/2/3`, `--transition-fast`, `--transition-base` |
| Shell | `--sidebar-w`, `--sidebar-w-open`, `--sidebar-bg`, `--sidebar-border` |

The primitives (`--slate-900`, `--sky-400` ...) are internal. Use a semantic token. A panel written as
`background: var(--panel-bg)` follows the theme. The same panel written as `background: #1e293b` becomes a dark slab
on a light page.

## Light and dark

The default is dark. Light is the class `light-theme` on `<html>`, mirrored on `<body>`, and it is remembered per
browser in `localStorage['wcc-theme']`. A small nonced script in `inc/head.php` applies the class before
`global.css` loads, so a page never flashes the wrong theme. `toggleTheme()` in `js/wcc-ui.js` flips it, saves it
and dispatches `wcc:themechange` on `window` with `detail.theme`. A component that draws its own colours (charts,
canvases) listens for that event.

## The page shell

```php
$page_title = __('vendors.title');            // required: the <title> becomes "<title> — WCC"
$page_description = '...';                    // optional
$body_class = 'some-page';                    // optional
$extra_css = [wcc_asset('/css/pcm.css')];     // optional, module stylesheets
$wcc_nav_module = 'pcm';                      // optional: 'pcm', 'ppr' or 'ppcl'; omitted = CMMS
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<div class="dashboard-container"> ... </div>
</body></html>
```

`inc/head.php` prints the doctype, `<html lang dir>`, the head (see
[request-lifecycle.md](request-lifecycle.md#11-what-the-head-adds)) and the opening `<body>`. `$extra_head` is
printed as raw HTML, so anything in it must carry the nonce.

`nav.php` is the shell around every page:

- the sidebar for the module context in `$wcc_nav_module`. PCM, PPR and PPCL draw their sections from
  `_pcm/nav_sections.php`, `_ppr/nav_sections.php` and `_ppcl/nav_sections.php`, which read the module page
  registries. Everything else gets the CMMS sections, each link shown only with `can()`;
- the brand and About dialog, the notification bell (it polls `/api/notifications.php` and leaves for `/lock.php`
  on a 423), the session timer widget, the theme switch and the confirm dialog.

`nav.php` is a fragment: requested on its own it answers 404. A page that prints its own head without
`inc/head.php` still works, because `nav.php` then prints a fallback shell with the CSP runtime, theme script,
dictionary, `global.css` and the shared scripts.

## Components

| Class or function | Use |
|---|---|
| `.dashboard-container` | the main page panel |
| `.table-wrap` > `table.data-table` | tables. The wrapper scrolls horizontally, so a wide table never widens the page |
| `.parent-row` / `.child-row` (`.active`) | expandable master and detail rows |
| `.pill-btn` with `.pill-success`, `.pill-warning`, `.pill-danger`, `.pill-info`, `.pill-sm`, `.pill-block` | the standard button: pill-shaped, tinted background, coloured text |
| `.status-open`, `.status-escalated`, `.status-pending`, `.status-closed` | ticket status pills |
| `.wcc-modal` > `.wcc-modal-content` (`.wcc-modal-sm`, `-md`, `-lg`), `.wcc-modal-header`, `.wcc-modal-footer` | dialogs. Open with `openWccModal(id)`, which adds `.open` and focuses the first control. Close with `closeWccModal(id)` |
| `.modal` / `.modal-content` | the legacy dialog, still on older pages. Its width is `94vw` capped at 460px. Widen it with a class, or with `data-css="max-width:760px"` (never `style=`). New code uses `.wcc-modal` |
| `showToast(message, type, timeoutMs, icon)` | a toast; `type` is `success`, `error`, `warning` or `info` |
| `openWccConfirm(message, urlOrCallback, buttonText)`, `wccConfirmSubmit(form, message, buttonText)`, `wccConfirmThen(message, buttonText, fn)`, `openWccAlert(title, message, redirectUrl)` | confirmations before destructive actions, and alerts (`js/modals.js`) |
| `.wcc-empty` | an explicit empty state instead of a blank region |
| `.pcm-notice.is-ok` / `.pcm-notice.is-err` (`css/pcm.css`) | the result of a form post, shown at the top of the page |
| `.wcc-gate-notice.is-block` / `.is-warn` / `.is-override` | competence-check messages (People & Competence gate) |
| `wcc_pager_html()` and friends (`inc/pagination.php`) | server-side paging and search for long lists |

### Notices after a post

The usual pattern: the POST handler does its work and sets `$notice = ['ok', __('...')]` or `['err', ...]`.
The page then prints the notice above its content:

```php
<?php if ($notice): ?>
  <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
<?php endif; ?>
```

`.pcm-notice` lives in `css/pcm.css`, so a CMMS page that uses it loads that file through `$extra_css`
(`_logi/currencies.php` does). For a fault or a refused input with no page to return to, use `wcc_user_error()` (see
[request-lifecycle.md](request-lifecycle.md#9-errors-incerrorphp)). Its heading is reserved for real faults and
refusals, so do not reuse its wording in ordinary notices.

## Escaping in JavaScript

The server-rendered HTML is escaped, and the usual hole is a client-side renderer that writes data with
`innerHTML`. Build nodes with `createElement` and `textContent`, or pass every value through `escapeHtml()` from
`js/wcc-ui.js`. Accept a link only if it is an in-app path (`/^\/(?!\/)/`), as the notification poller in `nav.php`
does. `_audit/run_js_lint.php` counts DOM sinks per page against a baseline and fails on new ones.

## Cache busting

Static assets are cached for a year (root `.htaccess`), so the query string is what makes a browser fetch a new
copy.

- Reference every asset with `wcc_asset('/js/file.js')`. It returns
  `/js/file.js?v=<WCC_UI_VERSION>-<file modification time>`, so every deploy of a changed file gets a new URL, and
  no one has to remember a bump.
- `WCC_UI_VERSION` (`OB1.5.5`, in `inc/version.php`) is still used on its own by a few references: the fallback
  shell in `nav.php` (`global.css`, `xmb-wave.js`) and the error page's `global.css`. Bump it when those must change.
- `version.json` (`OB1.5.0`, "Obsidian Vault") is the product version shown in the About dialog. It is not a cache
  key.

## The animated background

`js/xmb-wave.js` draws slow ribbons on a WebGL canvas behind the content. It is presentation only:

- it renders at 60% resolution, capped at about 24 frames per second;
- it pauses when the tab is hidden, draws one still frame under `prefers-reduced-motion`, and does nothing without
  WebGL;
- a person can switch it off per browser (`localStorage['wccWaveBg'] = 'off'`);
- the elapsed time is carried in `sessionStorage`, so the ribbon continues across page loads instead of restarting.

## Markdown for agents

`inc/head.php` turns its own page into Markdown when the request has `?format=markdown` or `Accept: text/markdown`.
It strips scripts, styles and navigation, converts headings, lists and bold text, and sends `text/markdown`. This
serves headless agents that read the UI. It changes nothing for browsers.
