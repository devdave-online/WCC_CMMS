# PPCL module API

Database-backed module endpoints for Process Parameters (PPCL). The REST gateway `/api/ppcl/v1/` forwards to them;
the full contract (every route, permission and status code) is `/api/ppcl/v1/openapi.json`, the guide with
examples is `api/REST.md`. The gateway passes an upload (`POST /api/ppcl/v1/attachments`, multipart) on to
`attachments.php` unchanged. Its `/users` routes are withdrawn (**410 Gone** since 2026-10-14): people are managed
in People & Competence (`/_pcm/`).

## Endpoints

| URL | Methods | Permission | Purpose |
|-----|---------|------------|---------|
| `/api/ppcl/health.php` | GET | no (detail: `ppcl.view`) | Health + ensure schema |
| `/api/ppcl/store.php` | GET | `ppcl.view` | Full hierarchy + shared drafts (+ `?records=1`); `pinned` is always false (pins are personal since 0064) |
| `/api/ppcl/store.php` | POST / PUT | — | **410 Gone** since 2026-10-14, to every caller; the answer's `replacements` names `entities.php` and `records.php` |
| `/api/ppcl/entities.php` | GET / POST / PUT / PATCH / DELETE | `ppcl.view` / `ppcl.config.edit` / `ppcl.config.delete` | One structure item or line at a time, with the Structure page's rules (409 / 422) |
| `/api/ppcl/records.php` | GET | `ppcl.records.view` or `ppcl.execute` | The register |
| `/api/ppcl/records.php` | POST | `ppcl.execute` | Register a complete checklist; the server judges, numbers and stamps it (the device API). Signatures per ticked set (`setSignatures`, `approverSignatures`) and for the record when the configuration asks (`signature`); a registration above the daily limit is flagged (`overRate`) |
| `/api/ppcl/records.php` | PATCH | `ppcl.records.void` | Void (body `{id, reason}`, a reason of 5-500 characters: 422 otherwise); a record already void keeps its void and gets the reason as a void-history note (`noteAdded: true`, audited `record.void_note`) |
| `/api/ppcl/records.php` | DELETE | `ppcl.data` | Delete a voided record for good, with its attachments |
| `/api/ppcl/attachments.php` | GET / POST / DELETE | `ppcl.records.view` / `ppcl.execute` | List, download, upload (multipart, 8 MB, jpg png gif webp pdf txt csv), delete - the uploader only (403), never an attachment of a registered record (409); audited `attachment.delete` |
| `/api/ppcl/drafts.php` | GET / POST / PUT / DELETE | `ppcl.view`; start `ppcl.execute`; change / delete: the starter or `ppcl.records.void` | The shared drafts (404 for a configuration that does not exist; audited `draft.create` / `draft.update` / `draft.delete`) |
| `/api/ppcl/auth.php` | GET / POST | session where needed | Login, logout, password, approvers, verifyApprover |
| `/api/ppcl/users.php` | GET / PUT / PATCH | `manage_users` (CMMS) | Accounts (password: `reset_passwords`); POST / DELETE answer 403 |
| `/api/ppcl/audit.php` | GET / POST | `ppcl.audit.view` / `ppcl.config.edit` | Event history |
| `/api/ppcl/analytics.php` | GET | `ppcl.records.view` | Register figures |
| `/api/ppcl/api_keys.php`, `/api/ppcl/webhooks.php` | CRUD | `ppcl.integrations` | Keys and webhooks (never on a key); a webhook's events and address get the Integrations page's checks (422) |
| `/api/ppcl/flush.php` | POST | `ppcl.data` | Wipe records / hierarchy / all; users kept; audit `data.flush` |
| `/api/ppcl/import_csv.php` | CLI only | server | Hierarchy CSV merge (`php api/ppcl/import_csv.php <file.csv>`) |

\* **RBAC (PPCL-only):** permissions are **CMMS Access & Roles** only (`ppcl.*` keys). The module role table
  (`ppcl_s_roles`) and its editor `roles.php` were removed 2026-09-16 (finding G23).
  Session header: `X-PPCL-Session`; a browser session's writes send `X-CSRF-Token`.
  Set/parameter changes are logged to **Event history** (`audit.php`).
  There is no configurator password and no legacy store write any more.
  **Data flush** (`flush.php`): `ppcl.data`; password + typed confirm phrase; never deletes users/roles.

### Flush scopes

| scope | confirm phrase | Effect |
|-------|----------------|--------|
| `records` | `FLUSH RECORDS` | Delete records + drafts; the record counter is never lowered |
| `hierarchy` | `FLUSH HIERARCHY` | Delete buildings…processes, templates, lines, drafts |
| `all` | `FLUSH ALL` | Full PPCL wipe + clear audit, then log one `data.flush` |

## Database

- Database: `workshop_db`
- Tables: `ppcl_s_buildings`, `ppcl_s_projects`, `ppcl_s_product_families`, `ppcl_s_products`, `ppcl_s_processes`, `ppcl_s_config_templates`, `ppcl_s_production_lines`, `ppcl_s_records`, `ppcl_s_drafts`; shared with PPR (`module = ppcl`): `module_sessions`, `module_api_keys`, `module_webhooks`, `module_webhook_deliveries`, `module_attachments`, `audit_log`; settings are `app_settings` rows.
- Identity: CMMS `users` (SSO via `/login.php`). `ppcl_s_users` is retired.
- Schema auto-creates on first API call.

## Config

Nothing to edit. `ppcl_pdo()` delegates to `inc/db.php`, so the connection honours the
`WCC_DB_*` environment overrides like the rest of the app. There is no
`$PPCL_CONFIG_PASSWORD` any more — config writes need `ppcl.config.edit`.

## Client

The module pages under `/_ppcl/` (the PPCL studio `ppcl-studio/index.php` is a redirect since its retirement).
