# Security: the code half

This file covers the protections built into the code and the `.htaccess` files: throttling, passwords, the picture
passcode, the installation key, API keys, paired devices, the workstation lock, webroot hardening and uploads.
Sessions, the session gate, CSRF and errors are in [request-lifecycle.md](request-lifecycle.md). The CSP is in
[csp.md](csp.md), and permissions are in [permissions.md](permissions.md).

Everything here is enforced in PHP or in `.htaccess` files, not in `httpd.conf`. A change to `httpd.conf` needs an
Apache restart from an elevated shell, so the application does not rely on one. The single server setting the
application needs is `AllowOverride All`, without which every `.htaccess` is ignored. Check it on every new
deployment: `GET /schema.sql` must answer 403. A download means none of the rules below are in force.

## Throttling: `inc/ratelimit.php`

Failures are counted per client address and bucket in the `rate_limit` table, in a fixed window. Each hit is one
atomic upsert. The throttle fails open: when the database cannot be read, the attempt is allowed. It is a
password-guessing deterrent, not an access control, and a technician locked out of a terminal because a counter was
unreadable would be worse than the attack.

| Bucket | Limit | Counts |
|---|---|---|
| `login` | 10 failures / 15 minutes | every sign-in surface: the login form, the PPR and PPCL logins, the PPCL engineer override, Basic authentication, and wrong device tokens. A success clears it |
| `reauth` | 10 / 15 minutes | "type your current password": password change, lock screen, admin confirmations, and Basic credentials offered for a CSRF exemption |
| `lite2fa` | 10 / 15 minutes | wrong answers to the picture passcode |

The client address is `REMOTE_ADDR`. `X-Forwarded-For` is believed only from a proxy listed in
`WCC_TRUSTED_PROXIES` (comma-separated IPs or CIDRs). `X-WCC-Gateway-Client` is believed only from the loopback
address: the REST gateways set it when they call a module endpoint on behalf of a client.

A **valid** device token passes even while its address is throttled, because phones and PCs on one factory network
share an address. A wrong token is counted, and is refused while the address is throttled.

## Passwords

- Stored with `password_hash()` (bcrypt) and checked with `password_verify()`. Nobody can read a password back.
- A change is forced while `users.must_change_password` is set, and whenever the password typed was the literal
  `password`. The session gate keeps such a session on `/change_password.php`, and Basic, device tokens and REST v1
  API keys are refused for that account.
- New accounts and administrator resets get `wcc_generate_temp_password()`: 12 characters from a CSPRNG, with no
  look-alike characters.
- An administrator's reset revokes all of that person's paired devices. The People page, REST v1 and the PPR and
  PPCL user screens all do this.
- Before storing a username or badge number, ask `wcc_login_name_taken()`. People sign in with either, so a username
  equal to someone's badge would reach the wrong account.

## The picture passcode (second factor)

The passcode is a sequence of symbols the person recognises in the colours they enrolled. The code lives in
`inc/lite2fa.php`, `inc/lite2fa_gate.php`, `lite_2fa.php` and `lite_2fa_setup.php`. It is configured on People &
Competence → Sign-in & security (`_pcm/security.php`, `manage_settings`), stored in `app_settings`:

| Setting | Meaning |
|---|---|
| `mfa_enabled` | on or off for the whole installation |
| `mfa_shift_hours` | how long a correct answer counts. The page accepts 1 to 72; the gate reads 0 to 168, defaults to 10, and treats 0 as "ask every time" |
| `mfa_reprompt_on_new_ip` | a sign-in from a different address than the last answer is always asked (default on) |
| `mfa_reprompt_on_lockout` | a lockout asks again, also within the hours (default off): the idle lockout (`inc/session.php`, `login.php?expired`) and a locked workstation (`lock.php`) call `wcc_mfa_note_lockout()`, which forgets `lite_2fa_last_time`; unlocking also sets `2fa_verified` to false |

- **Decision at sign-in.** `wcc_mfa_decide()` asks for the passcode when it is on and any of these hold:
  - the person has not enrolled (they are sent to enrol, never to a challenge they cannot answer);
  - the address is new;
  - there is no grace period;
  - there is no last answer: never answered, or forgotten at a lockout (`mfa_reprompt_on_lockout`);
  - the last answer is older than the grace period, or lies in the future.

  Ages are measured on the database clock, because `lite_2fa_last_time` is stamped with `NOW()`.
- **The gate.** Question 4 of the session gate keeps an unanswered session on the challenge (`wcc_mfa_redirect_for()`).
  These are exempt: the challenge and enrolment pages, `login.php`, `change_password.php`, and API-key sessions
  (headless clients cannot answer).
- **One answer per session.** A PPR or PPCL sign-in of the same person on a session that already answered keeps it
  answered. Another person is asked again. Unlocking a workstation asks again while `mfa_reprompt_on_lockout` is on.
- **A forgotten passcode.** Whoever holds `manage_users` presses Reset picture passcode on People (`wcc_lite2fa_reset()`,
  audited `user.passcode_reset`). The secret and the last answer are forgotten and the person enrols at the next sign-in;
  their password and paired devices stay as they are.
- The answer is compared in constant time (`wcc_lite2fa_matches()`).
- While the passcode is on, **Basic authentication is refused**: it would be the way around it. The companion app
  signs in as a paired device, and unattended clients use an API key.
- The secret is **encrypted, not hashed**, with the installation key, because the challenge must show each answer in
  its enrolled colour.

## The installation key: `inc/appkey.php`

Each installation mints its own random key. The code looks for it in this order:

1. the environment variable `WCC_APP_KEY`;
2. `<parent of the webroot>/.wcc_config/app_key.php`, outside the document root (preferred). `WCC_CONFIG_DIR`
   overrides the folder;
3. `<webroot>/.wcc_config/app_key.php`, only when the parent is not writable. The dot-folder deny covers it.

The file is PHP that returns a string, so if it is ever served it prints nothing. The key encrypts `users.api_key`
and the passcode secrets (AES-256-GCM, "v2" payloads). Values written before 2026-09-24 with the old literal key
that shipped in the source are still read, and never written again. The release manifest forbids `.wcc_config` and
`app_key.php`, so the key never ships. The first-run backup writes the database and the key into two separate files
on purpose. Keep them apart: a stolen dump without the key cannot decrypt the API keys or passcodes.

## API keys

| | CMMS key | PPR / PPCL keys |
|---|---|---|
| Format and store | `WCC-<user id>-<32 hex>` in `users.api_key`, encrypted | `module_api_keys`, per module, each with a permission list |
| Issued by | `wcc_issue_api_key()` (People page, Agent access, `POST /api/v1/api-keys` with `manage_users`). Shown once and audited | the module's Integrations page / `api_keys.php` (needs `ppr.integrations` / `ppcl.integrations`) |
| Revoked by | `wcc_revoke_api_key()`, audited | the same endpoint, audited |
| Accepted on | REST v1, and pages through `auth.php` (headless agents) | the module APIs and their v1 gateways |

- A CMMS key gives its account's identity for the request that presents it, and only that request. A session that
  a key opened on a page works only while every request presents the key again.
- The account must be active. REST also refuses a key whose account must change its password.
- A key exempts a request from CSRF only when it resolves to an active account. A header that merely looks right
  changes nothing.
- A module key may never hold a `never_on_key` permission (key and webhook management, data deletion, the module
  admin panel).
- Headless accounts use role 99 (System Agent) and are managed on Agent access (see
  [permissions.md](permissions.md)).

## Paired devices: `inc/devices.php`

The companion app keeps no password. A person pairs a phone on My Profile, inside a full sign-in with the passcode
answered:

- The token is `WCD-<device id>-<48 hex>`, shown once as a QR code and as text. Only its SHA-256 is stored, in
  `user_devices`. A person can have up to 10 paired devices that are not revoked, each with a name of 1 to 80
  characters.
- The app sends it on every request as `X-WCC-Device: WCD-...` (or `Authorization: Bearer WCD-...`). A valid token
  gives the owner's identity for that request only: no session and no cookie. It counts as the passcode answered,
  and needs no CSRF token.
- It is refused for an unknown or revoked token (401), an inactive account (403), an account that must change its
  password (403), or a throttled address with a wrong token (429).
- It is accepted by `inc/api_guard.php` (the JSON and companion endpoints), REST v1 and the PPR and PPCL APIs. It
  is not a sign-in to the web pages.
- `last_used_at` and `last_ip` are updated at most once a minute. Pairing and revoking are audited.

## The workstation lock: `lock.php`

- **Lock:** a POST with the CSRF token sets `$_SESSION['locked']`. The session gate then lets only `lock.php`
  through. Pages are redirected there, and JSON and REST answer 423.
- **Unlock:** needs the same person's password, checked with `wcc_signin_reauth()` (the `reauth` bucket), and issues
  a new session id.
- Lock, unlock and refused unlocks are audited. "Sign out" on the lock screen is `/login.php?logout=1`.

## Webroot hardening

The application lives in the document root, so anything not denied can be downloaded. The rules:

- **Deny the directory, not the extension.** Server-side folders carry their own `Require all denied`: `inc/`,
  `migrations/`, `scripts/`, `scratch/`, `docs/`, `_ai_ctxt/`, `_build/`, `archive/`, `backups/`,
  `workshop-backups/`, `reports/`, `dtms/reports/`, `ppr-exports/backups/` and the `uploads/` subfolders. The root
  refuses `node_modules/`, `adb/`, `docker/`, `wcc_companion_app/` and every dot-folder except `.well-known`.
  `FilesMatch` sees only the last path segment, so it cannot protect a folder.
- **Keep stray data out of the webroot.** The root extension denylist (`.sql .md .ini .log .bak .csv .zip .crt .pem
  .key ...`, dot-files, `composer.json`/`package.json`) is a second net only. It has missed files before. The one
  deliberate exception is `cert.crt`, the public CA root that clients download to trust the server.
- **A folder that turns on `RewriteEngine` must repeat the HTTPS redirect**, because it loses the parent's rewrite
  rules.
- **Scratch and one-off scripts** in the root are denied by name (`scratch_*`, `temp_*`, `test_*` and a list of old
  migration scripts). Every CLI tool also starts with `inc/cli_only.php`.
- **Verify by request, not by reading the rule:**
  - `_audit/verify_webroot_folders.php` plants a probe file in every non-product top-level folder and requires a
    refusal over HTTPS;
  - `_audit/verify_headers.php` checks the headers;
  - the install wizard's security step probes the server itself (`wcc_install_security()`).

PHP on the server runs with `expose_php=Off`, `display_errors=Off` and `log_errors=On` (`php.ini`, outside the
package). The application never echoes a driver message either way.

## Uploads and evidence

Files people upload are attacker-supplied bytes. The rule for every folder is: deny direct access, and serve through
a PHP endpoint that checks the permission of the record the file belongs to.

| Folder | Holds | Served by | Rule |
|---|---|---|---|
| `uploads/checklists/` | work-order checklist photos | `/_maint/wo_photo.php?f=...` | `view_work_orders`. The name must match the server's pattern and be listed in that work order's checklist data |
| `uploads/invoices/` | supplier invoices of purchase orders | `/_logi/po_invoice.php?po_id=...` | `approve_purchase_orders`, `fulfill_purchase_orders` or `view_purchase_requests`. Only the file the order records; checked as a PDF or image by content |
| `uploads/companion_evidence/` | photos from the phone | `/api/companion/evidence_file.php?type=ticket&id=...` (or `type=wo`) | `view_tickets` / `view_work_orders`. The path is resolved and must lie inside the folder |
| `uploads/pcm_evidence/` | certificates, licences | `/_pcm/evidence.php` | the holder, or `pcm.certs.approve` / `pcm.people.view` / `manage_users`. Stored under a random name as a PDF or image checked by content, and refused if the file no longer matches its recorded SHA-256 |
| `uploads/pcm_docs/` | work-instruction photos | `/_pcm/doc_image.php` | who may read that document version |
| `uploads/ppr/`, `uploads/ppcl/` | module attachments | `api/ppr/attachments.php`, `api/ppcl/attachments.php` (`?id=...&download=1`) | the module's permission checks |
| `_doc/<asset uuid>/`, `_doc/tooling/<code>/` | equipment and tooling documents | served directly | script handlers removed and script extensions denied in `_doc/.htaccess` |

- The deny-all folders also switch the PHP engine off where the module allows it. The PCM, PPR and PPCL writers
  **refuse to store** a file while their folder's `.htaccess` is missing.
- The gated endpoints send a fixed `Content-Type`, `X-Content-Type-Options: nosniff`, and in most cases a
  `sandbox` CSP.
- `uploads/` itself only denies script extensions and listing.
- Equipment and tooling documents are uploaded through `api/upload_document.php`:
  - it needs `manage_equipment` or `manage_toolings` and the CSRF token;
  - files may be up to 20 MB, with the extensions `pdf docx txt png jpg jpeg`;
  - the file is stored as `<time>_<sanitised original name>.<ext>`.

  They are served directly, so treat everything in `_doc/` as readable by anyone who knows or guesses the path.

To add an upload folder:

1. Create its own folder under `uploads/`, with an `.htaccess` that says `Require all denied` and switches the
   engine off - `wcc_private_dir_ready()` in `inc/private_dir.php` makes both when missing.
2. Refuse to store anything while that file is missing (that function returns false), and tell the user.
3. Check the file's type by content, and give it a server-chosen name.
4. Serve it from a gated endpoint that resolves the path with `realpath()` inside the folder and sends nosniff and a
   fixed type.
5. Add the folder to `empty_dirs` in `_audit/release_manifest.php`.

Generated reports follow the same pattern. `reports/` and `dtms/reports/` deny HTTP. Ticket reports are served
through `api/report.php` (`view_history`, document CSP) and monthly reports through `_rpt/reports.php`
(`view_statistics`). PPR shift reports in `ppr-exports/` are served by URL on purpose, `.html` only.

## Other protections

- **CORS:** REST v1 and the module APIs answer only the request's own origin.
- **Demo mode:** with `WCC_DEMO_MODE=1`, `inc/demo_mode.php` blocks destructive actions on the server
  (`wcc_demo_guard_post()`, `wcc_demo_block()`). It is unset on a real installation. A new destructive handler on a
  page the public demo exposes needs a matching guard.
- **Audit trail:** security-relevant changes (sign-in settings, roles and access, keys, devices, locks) are written
  with `wcc_audit_log()`. Logging never breaks the request it records.
- **Gates:** `verify_sql_injection`, `verify_stored_xss`, `verify_sinks`, `verify_no_session_forgers`, Psalm taint,
  gitleaks and ZAP. See [quality-gates.md](quality-gates.md).
