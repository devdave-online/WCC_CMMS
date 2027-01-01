# Content-Security-Policy and markup

WCC runs under a strict Content-Security-Policy. Scripts and styles load only from the site itself or carry this
response's nonce. `'unsafe-inline'` is allowed nowhere in the application. The consequence for anyone writing
markup is simple:

> **No `onclick=` (or any `on*=`), no `style=`, no `<script>` or `<style>` without the nonce, no `javascript:` URL.
> Ever.**

This file explains what to write instead and why it is safe.

## The policy

`inc/csp.php` builds the policy and sends it as the `Content-Security-Policy` header of every PHP response that
loads it. `inc/session.php`, `inc/head.php` and the error page all load it.

```text
default-src 'self'; script-src 'self' 'nonce-<WCC_CN>'; style-src 'self' 'nonce-<WCC_CN>';
img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'self';
object-src 'none'; base-uri 'self'; form-action 'self'
```

- The strict policy has been enforced since 2026-09-28 (`WCC_CSP_STRICT` is true). Before that it ran report-only,
  until the inventory of inline code was zero and no page reported a violation for any role.
- Static files get a policy from the root `.htaccess` with no nonce and nothing inline. A PHP response that sets no
  policy of its own, such as a JSON endpoint or the dictionary script, gets a deny-all policy through
  `Header setifempty`. Every response carries exactly one policy, because two policies intersect and a second one
  without the nonce would block every nonced script.
- A **document**, meaning a report rendered to be read, printed or saved, uses `wcc_csp_document()` instead.
  Inline styles are allowed, scripts run only with the nonce, and no forms are allowed. `api/report.php` uses it.
  The generated PPR shift reports in `ppr-exports/` get a document policy from `ppr-exports/.htaccess`.
- There is no `report-uri`. In development, `api/csp_report.php` collects violations that `js/wcc-csp.js` batches
  and sends as one beacon when the page is left. That collector never ships, and the policy stops naming it when
  the file is absent.

## The nonce

`WCC_CN` is minted once per response: 16 random bytes as 32 hex characters. The hex form is safe unescaped in an
HTML attribute, a PHP string and a JavaScript string. The same value is available as `$GLOBALS['WCC_CN']` for
markup built inside double-quoted strings and heredocs, where a constant cannot be interpolated.

It goes on three kinds of markup:

```php
<script nonce="<?= WCC_CN ?>"> ... </script>
<style nonce="<?= WCC_CN ?>"> ... </style>
<button data-cn="<?= WCC_CN ?>" data-on-click="saveRow(<?= (int)$id ?>, this)">...</button>
<div data-cn="<?= WCC_CN ?>" data-css="max-width: 760px">...</div>
```

`inc/head.php` loads `js/wcc-csp.js` as the first script in `<head>`, synchronously and with the nonce. A page that
prints its own head calls `wcc_csp_script_tag()` for the same tag.

## Writing markup

| Instead of | Write |
|---|---|
| `onclick="openModal(5, this)"` | `data-cn="<?= WCC_CN ?>" data-on-click="openModal(5, this)"` |
| `onchange="..."`, `onsubmit="..."`, `oninput="..."` | `data-on-change`, `data-on-submit`, `data-on-input`, each with `data-cn` |
| `style="width:40%"` | a class in a stylesheet; if it must be inline: `data-cn="<?= WCC_CN ?>" data-css="width:40%"` |
| `<script>...</script>` | `<script nonce="<?= WCC_CN ?>">...</script>`, or better a file in `js/` |
| `<style>...</style>` | `<style nonce="<?= WCC_CN ?>">...</style>`, or a file in `css/` |
| creating a `<style>` element in JavaScript | `el.nonce = WCC.cn` before inserting it |
| `href="javascript:..."` | a button with `data-on-click`. No nonce can allow a `javascript:` URL |

`data-css` is applied with `element.style.cssText`, through the CSSOM, which the policy does not govern. The
element therefore ends up with exactly the inline style it would have had, with the same specificity. Code that
reveals an element by clearing `style.display` still works. A `MutationObserver` applies `data-css` as the parser
inserts each node and whenever a script inserts or changes one.

An element whose `data-cn` does not equal this response's nonce is ignored, and the browser console says so:
`[wcc-csp] data-on-click without this page's nonce ignored`. That is the point of the nonce check. Markup that got
into the page any other way, for example a stored value that escaped its escaper, cannot know a nonce minted for a
response that did not exist yet, so it gets neither styles nor behaviour.

## The handler language

`data-on-*` handlers are not `eval`ed. `js/wcc-csp.js` parses and runs them with a small interpreter for the subset
of JavaScript that inline handlers used:

- **Supported:**
  - calls, member and index access, string, number and boolean literals, `null`, `undefined`, arrays, objects;
  - `this`, `event`, `return`, `;`, `if` / `else`, `&&`, `||`, `!`, `typeof`;
  - `===`, `!==`, `==`, `!=`, `<`, `>`, `+`, `-`, unary `-` and `?:`.
- **Not supported:**
  - `<=`, `>=`, `*`, `/`;
  - `new`, `function`, `var`, `let`, `const`, loops, `try` and `throw`.

  Put real logic in a named function and call it.
- **Names** resolve to functions the page defined, declared with `function` or `var` or assigned to `window`. They
  also resolve to a short allow-list: `confirm alert prompt document window location history console parseInt
  parseFloat Number String Math`. Every other global the browser defines (for example `fetch`, `eval`,
  `setTimeout`, `open`) is refused. So are the properties `innerHTML outerHTML insertAdjacentHTML write eval
  Function setTimeout setInterval fetch open cookie createElement appendChild insertBefore replaceWith srcdoc
  execCommand assign replace call apply bind constructor __proto__ prototype defaultView ownerDocument`.
- **Assignment** works on style properties, on `location` / `location.href` (same-site navigation only), and on
  these element properties: `value checked disabled hidden selectedIndex textContent innerText className title open
  scrollTop scrollLeft`.
- `return false` prevents the default action. `event.stopPropagation()` and `event.stopImmediatePropagation()`
  behave as they did in inline handlers.
- Handlers are dispatched from capture-phase listeners on `window`, so a handler runs before the element's own
  listeners, as a parse-time inline handler did. Bubbling events (`click change input submit keydown ...`) walk from
  the target up. `focus blur load error mouseenter mouseleave scroll toggle invalid` fire on the target only.

`WCC.run(src, el, event)` runs handler source from script, if you ever need it.

## Values inside handler code

A value written into handler code becomes code if it can close its quotes. The nonce cannot stop that, because the
tag is trusted. Encode every value:

| Value | Use |
|---|---|
| a number or id | `(int)$id` |
| a translated string | `__jsa('key', $vars)` |
| any other string | `wcc_jsa($value)`: JSON with every HEX flag, then HTML-escaped |
| several values or a whole record | escaped `data-*` attributes on the element, and pass `this` |

```php
<button data-cn="<?= WCC_CN ?>"
        data-on-click="renameSlot(<?= (int)$slot['id'] ?>, <?= wcc_jsa($slot['name']) ?>)">
```

Do not use `addslashes(htmlspecialchars(...))`. `htmlspecialchars` turns `'` into `&#039;`, `addslashes` then
finds nothing to escape, and the browser decodes the entity back into a quote that ends the string. A button did
nothing for "O'Brien" because of this. In JavaScript that builds handler code, use `Number()`/`parseInt()`, or
better, keep values in `data-*` attributes.

Inside a nonced `<script>`, use `__js('key')` for a translated string literal. Encode data with
`json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)`, so a value containing `</script>`
cannot close the block.

## Fragments

Markup a page fetches and inserts (user details, comments, audit lines) comes from a different response, which
would mint its own nonce. Every handler and style in it would then be ignored, silently. So:

- `js/wcc-csp.js` wraps `fetch` and `XMLHttpRequest`. The page's own same-origin requests carry its nonce in the
  header `X-WCC-CN`.
- `inc/csp.php` adopts that nonce for the response, but only when it is 32 hex characters and the browser reports a
  same-origin, non-navigation request (`Sec-Fetch-Site: same-origin`, `Sec-Fetch-Dest: empty`). A navigation, a
  form post or another site cannot send the header.
- Scripts inside inserted HTML do not run (`innerHTML` inserts them inert). Call `WCC.runFragmentScripts(root)`
  after inserting. It re-creates only the scripts that carry this page's nonce.
- Inserted `data-css` is applied automatically. `WCC.hydrateCss(root)` exists if you need to force it.

## Checking your work

| Check | What it proves |
|---|---|
| `php _audit/csp/inline_inventory.php` | nothing inline is left in shipped files, no `javascript:` URL, no `data-on-*`/`data-css` without `data-cn`, and every handler parses with the browser's own parser (run under node) |
| `php _audit/csp/handler_interpolation.php` | no handler code is assembled from unencoded values |
| `php _audit/verify_headers.php` | exactly one strict, nonce-only policy per response, and a fresh nonce each time |
| `php _audit/run_csp.php --roles` | zero violations on every swept page, as each role, in a real browser |

When something does nothing in the browser, open the console first. Every refusal of the runtime is logged with the
prefix `[wcc-csp]`.
