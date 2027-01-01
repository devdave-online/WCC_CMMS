# Request lifecycle

This file follows a request from the browser (or the companion app) to the response. It names what runs at each
step, so you know where to put something new and where to look when something misbehaves.

## 1. Apache picks the file

There is no front controller. `/_maint/work_orders.php` is that file. Before PHP runs, the root `.htaccess`:

- redirects plain HTTP to HTTPS;
- refuses `server-status`, `server-info`, every dot-folder except `.well-known`, the folders `node_modules`, `adb`,
  `docker` and `wcc_companion_app`, and the TRACE method;
- denies files by extension (`.sql .md .ini .log .bak ...`, archives, certificates, keys);
- adds the baseline headers: `nosniff`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, and HSTS on
  HTTPS.

A folder whose own `.htaccess` turns `RewriteEngine` on loses the parent's rewrite rules. That is why `api/`,
`api/v1/`, `dtms/`, `ppr-studio/` and `ppcl-studio/` repeat the HTTPS redirect. Repeat it in any new folder that
needs rewriting.

Three REST surfaces route by path. `api/v1/.htaccess` rewrites `/api/v1/<path>` to `index.php/<path>`. The PPR and
PPCL gateways read `PATH_INFO`, so `/api/ppr/v1/index.php/logs` works even without the rewrite.

## 2. What a page runs, in order

```php
<?php
require_once __DIR__ . '/../inc/i18n.php';   // __() below - loaded here, not assumed
require_once __DIR__ . '/../inc/csp.php';    // WCC_CN - the nonce this file's markup carries
include __DIR__ . '/../auth.php';            // session, sign-in check, per-request gate
require_once __DIR__ . '/../rbac.php';
require_perm('view_vendors');                // the security boundary of this page

require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

try {                                        // all queries before any output
    $st = $pdo->prepare('SELECT ... WHERE vendor_id = ?');
    $st->execute([$id]);
    $rows = $st->fetchAll();
} catch (PDOException $e) {
    wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage());
}

$page_title = __('vendors.title');
require_once __DIR__ . '/../inc/head.php';   // doctype, <head>, opening <body>
include __DIR__ . '/../nav.php';             // the sidebar
?>
... markup ...
</body></html>
```

This is the shape of `_logi/vendors.php`. Every protected page follows it.

1. **`inc/i18n.php` and `inc/csp.php` come first.** A file that calls `__()` loads `inc/i18n.php` itself, as the
   first lines of the skeleton do (see [i18n.md](i18n.md)). `inc/csp.php` mints this response's nonce, `WCC_CN`,
   and sends the Content-Security-Policy header that names it (see [csp.md](csp.md)).
2. **`auth.php`** (section 3) leaves the request either signed in and checked, or redirected.
3. **`require_perm('key')`** stops the request unless the session holds that permission. The refusal is HTTP 403
   with an Access Denied panel. If nothing has been printed yet, `require_perm()` prints the shared head first, and
   it includes the sidebar so the person can navigate away. The sidebar hides links the person cannot use, but that
   is a courtesy: typing the URL reaches the same gate. **A page without `require_perm()` is open to every
   signed-in account.**
4. **Data before output.** Queries run before the head is printed, so a database fault can still answer with the
   error page and the right status.
5. **Render.** `inc/head.php` prints the document head and the opening `<body>`. `nav.php` prints the sidebar.

## 3. `auth.php`

`auth.php` runs on every page:

1. `inc/session.php` (see below), then `inc/error.php` (section 9).
2. Sends no-cache headers and loads `rbac.php`.
3. On every page except `login.php`:
   - **API key on a page request.** A headless agent may send `X-API-Key: WCC-<user id>-<hex>`. The key is checked
     against the encrypted `users.api_key` and the account must be active. Such a session is marked, and the gate
     honours it only on a request whose key was verified on that same request. A browser session that belongs to
     someone else is never switched to the key's account.
   - **No session** sends the browser to `/login.php`. A `?next=` is added only when the request named a page that
     may be returned to (the allow-list in `wcc_login_next_named()` in `inc/session.php`). The bare address `/`
     names no page.
   - **`wcc_session_gate()`** (section 4). On a verdict the page redirects.
   - **The permission set is rebuilt** when the session has none (for example after a deploy), or when
     `PERMISSION_LABELS` has gained a key the session lacks.
   - **The language is booted** from the session, or from `users.locale`.

### `inc/session.php`

Every entry point starts its session here, never with a bare `session_start()`. It:

- sends the CSP header first (`wcc_csp_send()`), because this file is the first include of nearly every request;
- sets `use_strict_mode` and `use_only_cookies`, and sets the cookie to `HttpOnly`, `SameSite=Lax`, path `/`,
  lifetime 0, and `Secure` only when the request arrived over TLS;
- enforces the idle timeout on the server. When `session_minutes` has passed since `last_activity`, the session is
  emptied and destroyed. The timer in the sidebar is only the visible half.

The hardening is set in code, not in `php.ini`, so it ships with the application.

## 4. The session gate

`wcc_session_gate()` in `inc/session_gate.php` asks the questions every request on an existing session must pass.
It is the same function for pages (`auth.php`, which redirects), JSON endpoints (`inc/api_guard.php`, which answers
JSON), REST v1 on the cookie (`api/v1/bootstrap.php`) and the PPR and PPCL APIs (`inc/ppr_core.php`,
`inc/ppcl_core.php`).

| Question, in order | Answer when it fails | Page redirect |
|---|---|---|
| An API-key session: was the key verified on this request? | 401, session ended | `/login.php?disabled=1` |
| Does the account still exist, and is it active? | 401, session ended | `/login.php?disabled=1` |
| Is the workstation locked? (only `lock.php` stays reachable) | 423 | `/lock.php` |
| Must the password be changed? | 403 | `/change_password.php` |
| Must the picture passcode still be answered? | 403 | `/lite_2fa.php` or `/lite_2fa_setup.php` |

A database fault fails open: the password already authenticated this person, and a hiccup must not sign the whole
plant out. A missing account row is not a fault. It ends the session.

## 5. JSON endpoints (`api/*.php`)

The JSON endpoints never include `auth.php`, because it redirects. They use `inc/api_guard.php`:

- `api_guard_login()` starts the session if needed and accepts a paired device token (`X-WCC-Device`, see
  [security.md](security.md)). It answers 401 when nobody is signed in, and runs the session gate, so the gate's
  status and message become the JSON error.
- `api_guard_perm('key')` does the same, plus a 403 without the permission.

`api/submit_hold.php` is a good template:

```php
<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/i18n.php';

try {
    require_once __DIR__ . '/../inc/api_guard.php';
    api_guard_perm('hold_tickets');              // sign-in (or device token) first, then permission
    require_once __DIR__ . '/../inc/csrf.php';
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    wcc_csrf_require_json($data['csrf'] ?? null); // after authentication: a device token is exempt
    // validate -> 422, refuse -> 4xx, never a 200 with an error inside
    // ... work inside a transaction ...
    echo json_encode(['status' => 'success', 'message' => __('ticket.put_on_hold')]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log('[WCC submit_hold] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('api.database_error')]);
}
```

Check authentication before CSRF. A paired phone authenticates with a header and is exempt from CSRF, so a CSRF
check that runs first refuses the phone. A refusal carries a 4xx status and `{"status":"error","message":...}`.

Most legacy endpoints install no global exception handler. Catch what you throw, as the skeleton does. The PPR and
PPCL APIs load `inc/api_fatal.php`, which turns an uncaught exception into a logged JSON 500.

## 6. REST v1 and the module APIs

`api/v1/index.php` loads `bootstrap.php` and calls `api_authenticate()`. It tries these, in order:

1. a paired device token (`X-WCC-Device` or `Authorization: Bearer WCD-...`);
2. `X-API-Key`. The account must be active and must not be due a password change;
3. HTTP Basic, through the shared sign-in throttle. Basic is refused while the picture passcode is switched on;
4. the browser session cookie. The session gate runs, and every method other than GET, HEAD and OPTIONS needs a
   CSRF token.

The first three give the request an identity for that request only (`wcc_signin_request_only()`): no session is
written and no cookie is sent. Without that, one Basic request would leave a cookie that works on every page.
Resources check permissions with `require_api_perm('key')`. CORS answers only the request's own origin.

The PPR and PPCL endpoints (`api/ppr/*.php`, `api/ppcl/*.php`) authenticate in their module core. They accept the
module's session token (`X-PPR-Session` or `X-PPCL-Session`), a module API key (`X-API-Key`), a device token, or
the CMMS session, which goes through the same session gate. See [rest-api.md](rest-api.md).

## 7. Signing in: `inc/signin.php`

Every surface that turns a password into an identity calls this file. That covers `login.php`, the PPR and PPCL
logins (`api/ppr/auth.php`, `api/ppcl/auth.php`), Basic authentication on REST v1 and the companion endpoints,
and every "type your current password" check.

| Function | What it does |
|---|---|
| `wcc_signin_check($pdo, $login, $password)` | Checks the throttle first, before the password is looked at. Then it looks up the account: a username match wins over a badge-number match. It verifies the password and requires an active account. A failure counts against the address and a success clears it. |
| `wcc_signin_establish($pdo, $row, $password, $next)` | Issues a new session id, then sets the identity, language, `last_login`, the forced password change, the permissions, the landing page, the session timeout and the passcode decision. Returns where the browser goes next. |
| `wcc_signin_basic($pdo)` | Basic authentication for headless callers. Refused while the passcode is on, and for an account that must change its password. Gives an identity for this request only. |
| `wcc_signin_reauth($pdo, $uid, $password)` | "Type your current password" (password change, lock screen, admin confirmations). Uses its own throttle bucket. |
| `wcc_login_name_taken($pdo, $name, $exceptUserId)` | Asks whether a username or badge number is already someone's sign-in name. Ask it before you store either. |

One throttle counter, `login`, is shared by every sign-in surface. It allows 10 failures per address in 15 minutes,
so a guessing script gets ten tries in total, not ten per surface. `reauth` and `lite2fa` have their own counters.
See [security.md](security.md).

A password change is forced when `users.must_change_password` is set, or when the password typed was the literal
`password`.

**Landing.** A sign-in that named a page goes there. One that named none goes to the person's first useful page,
chosen by permission in `wcc_landing_page()` (`inc/landing.php`). The order is: Tickets, work orders, inventory,
purchasing, the asset registers, vendors, statistics, Admin Panel, users, then the PPR, PPCL and PCM start pages,
and finally My profile.

**`login.php`** also:

- sends a site with `app_settings.installed = 0` to `/install/`;
- requires the form's CSRF token only when the browser marks the post as cross-site (`Sec-Fetch-Site`, or a foreign
  `Origin`). This is login CSRF protection;
- answers "invalid username or password" whether the account is unknown or the password is wrong. An inactive
  account gets its own message, but only after a correct password;
- signs out with `/login.php?logout=1`.

## 8. CSRF: `inc/csrf.php`

- One token per session, 32 random bytes as hex: `wcc_csrf_token()`. `inc/head.php` writes it into
  `<meta name="csrf-token">` and `window.WCC_CSRF`.
- It is accepted from an explicit argument, `?csrf=`, a POST field `csrf`, or the `X-CSRF-Token` header. It is
  compared with `hash_equals`.
- `wcc_csrf_require()` stops a form handler with a plain 403. `wcc_csrf_require_json($body['csrf'] ?? null)`
  stops a JSON endpoint with a JSON 403.
- State-changing GET links carry `&csrf=<?= wcc_csrf_token() ?>` too. Prefer POST.
- In the browser, `js/wcc-ui.js` provides `wccCsrfToken()`, `wccJsonHeaders()` (which adds `X-CSRF-Token`) and
  `wccWithCsrf(payload)`.

A request is exempt only when a header credential authenticated that same request. That means Basic credentials
that match the session's own account (checked under the `reauth` throttle), an `X-API-Key` that resolves to an
active account, or a paired device token that verified. A header that merely looks right switches nothing off.
Any doubt fails closed: the token is required.

## 9. Errors: `inc/error.php`

`auth.php` and `api/v1/bootstrap.php` load it. It installs:

- an **error handler** that turns every notice and warning into an `ErrorException`. An "only sometimes defined"
  variable is a fatal, not a quiet blank;
- an **exception handler** that logs the message and trace (`[WCC Uncaught Exception]`) and calls
  `wcc_user_error()` with a generic message and status 500;
- a **shutdown function** that logs true fatals (`[WCC Shutdown Fatal]`).

`wcc_user_error($userMessage, $logDetails, $status = 500)` logs the details and never shows them, unless the
constant `WCC_DEBUG` is true. It answers JSON when the URI contains `/api/` or the client accepts JSON, and a
self-contained error page otherwise. With the default status, a database constraint is explained instead of shown
as a fault:

| Driver code (SQLSTATE 23000) | Status | Meaning |
|---|---|---|
| 1062 | 409 | duplicate value |
| 1451 | 409 | still referenced by other rows |
| 1452 | 422 | refers to a row that does not exist |
| 4025 | 422 | a CHECK constraint refused the value |

The page's heading is "Something went wrong" for 5xx and "Not saved" for a refusal. The headings are translated.
Tests and sweeps must look for the attribute `data-wcc-fault="server"` or `"refused"`, never for the English text.

Never echo a driver message: it leaks table names, SQL and paths. Log it, then answer with a translated message.

## 10. The database connection: `inc/db.php`

- One PDO connection per request (`get_wcc_db_connection()`). Nothing else constructs one. Requiring the file
  connects and sets `$pdo`, because older code expects it.
- Exceptions on error, `FETCH_ASSOC` by default, `utf8mb4`.
- `ATTR_EMULATE_PREPARES` is false, so the server parses every prepared statement, and a broken query fails at
  `prepare()`.
- The SQL mode is pinned on every connection to `NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION`, the mode
  WCC is tested in. It has no `STRICT_TRANS_TABLES`, so an invalid value is stored as `''`, not refused. CHECK
  constraints close that gap for the columns that matter (see
  [schema-and-migrations.md](schema-and-migrations.md)).
- Persistent connections are off unless `WCC_DB_PERSISTENT=1`.
- Use prepared statements with bound values. An identifier cannot be bound: check it against a fixed list, as
  `wcc_db_flush()` does with `information_schema`. Build `IN (...)` lists from placeholders, for example with
  `wcc_tech_alias_placeholders()`.

A column stamped with SQL `NOW()` is compared on the database clock (`TIMESTAMPDIFF(..., NOW())`), not against
PHP's `time()`. `inc/lite2fa_gate.php` and `inc/devices.php` show the pattern.

## 11. What the head adds

`inc/head.php` prints, in this order:

1. the CSP runtime script, first and synchronous;
2. the CSRF meta tag and `window.WCC_CSRF`;
3. `window.WCC_LOCALE` and the language dictionary script;
4. the theme anti-flash script;
5. `css/global.css`, then any `$extra_css` and `$extra_head`;
6. the deferred shared scripts: `wcc-ui.js`, `modals.js`, `xmb-wave.js`.

It then opens `<body>` (with `$body_class`). It also defines `WCC_HEAD`, so `nav.php` skips its fallback shell.

A request with `?format=markdown` or `Accept: text/markdown` gets the rendered page converted to Markdown, for
headless agents. That is an output buffer in `inc/head.php`. See [design-system.md](design-system.md).
