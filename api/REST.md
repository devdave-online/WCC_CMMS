# Workshop REST APIs (PPR + PPCL v1)

Both modules expose a **versioned REST gateway** for integrations, devices and scripts. The gateway forwards to
the module endpoints, which take the same requests and apply the same rules as the module pages.

| Module | Base URL | OpenAPI | Module endpoints |
|--------|----------|---------|------------------|
| **PPR** | `/api/ppr/v1/` | `/api/ppr/v1/openapi.json` | `/api/ppr/*.php` |
| **PPCL** | `/api/ppcl/v1/` | `/api/ppcl/v1/openapi.json` | `/api/ppcl/*.php` |

The two OpenAPI files list every route the gateways answer, with the permission each one needs
(`x-permission`) and its status codes. `_audit/verify_api_docs.php` keeps them, this file and the module
documentation pages equal to the code.

The CMMS's own REST API (`/api/v1/`) is a different API; its procurement resources, with the currencies of
migration 0067, are described in "CMMS /api/v1: purchase requests and purchase orders" near the end.

Discovery (public):

```http
GET /api/ppr/v1/
GET /api/ppcl/v1/
GET /api/ppr/v1/health
GET /api/ppcl/v1/health
```

PATH_INFO fallback (always works, even if rewrite is off):

```text
/api/ppr/v1/index.php/logs
/api/ppcl/v1/index.php/records
```

---

## Authentication

One plant account system (CMMS users); the permissions are the account's `ppr.*` / `ppcl.*` keys from
Roles & permissions in People & Competence. PPR and PPCL issue separate session tokens and API keys.

### 1. Session token (a person)

```http
POST /api/ppr/v1/auth/login
Content-Type: application/json

{"username":"<plant user>","password":"<password>"}
```

The answer carries `token` (valid 12 hours). Send either:

- `Authorization: Bearer <token>`
- `X-PPR-Session: <token>` (PPR) or `X-PPCL-Session: <token>` (PPCL)

Wrong passwords are throttled (**429**). An account that must change its password or answer its picture
passcode first gets **403** with `redirect` and no token. `POST /auth/logout` ends the token.

### 2. API key (a device or integration)

A person holding `ppr.integrations` / `ppcl.integrations` creates the key on the module's Integrations page
(`/_ppr/integrations.php`, `/_ppcl/integrations.php`) or through the API:

```http
POST /api/ppr/v1/api-keys
Authorization: Bearer <token>
Content-Type: application/json

{"name":"ERP bridge","permissions":["ppr.view","ppr.reports"],"allProjects":true}
```

The answer carries `apiKey.key` **once**; only its hash is stored. Then send:

- `X-API-Key: <key>`
- or `Authorization: ApiKey <key>`

| Field | Module | Meaning |
|-------|--------|---------|
| `permissions` | both | List of permission names. Omitted or empty: PPR `ppr.view`, `ppr.execute`, `ppr.reports`; PPCL `ppcl.view`, `ppcl.execute`, `ppcl.records.view` |
| `allProjects` | PPR | `true` = no project restriction |
| `projectIds` | PPR | Limit the key to these projects |

A key can never hold `ppr.integrations`, `ppr.data`, `ppr.manage`, `ppcl.integrations`, `ppcl.data` or
`ppcl.manage`: a list naming one is refused with **400**, and a list stored before that rule is filtered at use.
Keys, webhooks, backups, flushes and permanent deletes are therefore always done with a person's token, and a
module's admin panel is a page a key never opens. (The rule is one attribute in the permission list,
`inc/pcm_permissions.php`.)

Account administration is not part of the API: `/users` and `/users/{id}` answer **410 Gone** on both gateways,
to every method and every caller, since 2026-10-14. People — accounts, roles, permissions and passwords — are
managed in People & Competence (`/_pcm/`); the answer names it (`use`, `replacements`).

### 3. Browser session

The module endpoints `/api/ppr/*.php` and `/api/ppcl/*.php` also take the WCC session cookie of a signed-in
browser; every write then sends the `X-CSRF-Token` header. **The gateway does not take the cookie**: use a token
or a key there.

### 4. PPCL config token — REMOVED

`X-PPCL-Config-Token` no longer exists. It was a shared password (default `1`) that
briefly stood in for a session on config writes; the header is ignored and the constant is
gone from `api/ppcl/db.php`. Removed 2026-09-10.

---

## Answers and status codes

Success: `{"status":"success", ...}`. Failure: `{"status":"error","message":"..."}` with the HTTP status below.
Every gateway answer carries `"apiVersion":"v1"`, and every refusal also `"error":{"code","message"}` — the
gateway's own (unknown route, a method it does not route, a withdrawn route, an upload too large to pass on,
database down) and the module endpoint's, which the gateway passes on with the endpoint's status, message and
other fields (`ref`, `redirect`, `errors`, `needApproval`, `field`, `event`, `reason`). Every gateway answer has an
`X-Request-Id` header.

| Status | Meaning |
|--------|---------|
| 400 | The request is malformed: a field missing, of the wrong type, or an unknown action |
| 401 | Not signed in: no valid token, key or session |
| 403 | Signed in, but the permission (or, in PPR, the project or line) is missing |
| 404 | No such item, or no such route |
| 405 | The route does not take this method |
| 409 | The request conflicts with what is stored: a taken id or name, a row still in use, an open WorkBlock already on the line, a record already registered, an attachment that belongs to a registered record or a closed WorkBlock |
| 410 | Withdrawn on purpose; the answer names what replaced it |
| 413 | The body is too large (PPCL record registration: 1 MB; an upload larger than the server accepts) |
| 422 | The input breaks a rule the page applies too; the message is the page's |
| 429 | Too many failed sign-ins or password checks from this address |
| 500 | A server fault: the answer says only `Server error (reference xxxxxxxx)` and carries `ref`; the details are in the server log under that reference |
| 503 | The database is unavailable (`Database unavailable`), or attachment storage is not protected |

A database constraint is not a server fault: a duplicate (database error 1062) or a row other rows still use (1451)
answers **409**, a reference to a row that does not exist (1452, 4025) answers **422** — never a 500 with the
SQL text.

---

## Permissions

Defaults are what a standard role gets when nobody has tuned it (Operator, Technician, Supervisor, Admin).
Roles are retuned, and exceptions granted per person, in People & Competence → Roles & permissions.

| Permission | Allows (API) | Default |
|------------|--------------|---------|
| `ppr.view` | Read logs, setup lists, analytics, line states, attachments | Everyone |
| `ppr.execute` | Open, log, close and void your own open WorkBlocks; switch lines on; upload attachments, and delete the ones you uploaded while their WorkBlock is open | Everyone |
| `ppr.supervise` | Change anybody's WorkBlocks, fill hours that have not started, void a closed block, set aside and purge exceptions | Supervisor, Admin |
| `ppr.blocks.others` | Log on and close other people's open WorkBlocks in your projects (shift handover) | Admin |
| `ppr.reports` | Generate, list and export reports | Everyone |
| `ppr.config.view` | Preview the PPCL and CMMS syncs | Supervisor, Admin |
| `ppr.config.edit` | Lines, projects, products, shifts, breaks, downtime and scrap reasons; run the syncs | Admin |
| `ppr.audit.view` | Event history | Supervisor, Admin |
| `ppr.settings` | Module settings (`/config` writes) | Admin |
| `ppr.planning` | Scheduling and plans (`schedule.php`, `plans.php`); switch lines on or off | Admin |
| `ppr.integrations` | API keys and webhooks (never on a key) | Admin |
| `ppr.data` | Backup, restore, flush, delete archived reports (never on a key) | Admin |
| `ppr.manage` | Open the module's admin panel, `/_ppr/admin.php` (page only; never on a key) | Admin |
| `ppcl.view` | Read the structure, the store and the shared drafts | Everyone |
| `ppcl.execute` | Register records (the device API); upload attachments, and delete the ones you uploaded that are not a registered record's; start a shared draft and change your own | Everyone |
| `ppcl.records.view` | The register, analytics, attachments | Everyone |
| `ppcl.records.print` | Save a record as PDF and send it to a network printer (pages only; never on a key) | Everyone who has `ppcl.records.view` |
| `ppcl.records.void` | Void a record, and add a note to a void record's void history; change or delete any shared draft | Supervisor, Admin |
| `ppcl.coverage.view` | Coverage (page only) | Supervisor, Admin |
| `ppcl.config.view` | Read the event history | Supervisor, Admin |
| `ppcl.config.edit` | Create, change and move structure items and lines; append events | Admin |
| `ppcl.config.delete` | Delete structure items and lines | Admin |
| `ppcl.settings` | The module's settings page, `/_ppcl/settings.php` (page only; never on a key) | Admin |
| `ppcl.audit.view` | Event history | Supervisor, Admin |
| `ppcl.override.approve` | Approve an out-of-limit value (`/auth/verify-approver`, as the engineer named) | Admin |
| `ppcl.integrations` | API keys and webhooks (never on a key) | Admin |
| `ppcl.data` | Delete a voided record for good, flush (never on a key) | Admin |
| `ppcl.manage` | Open the module's admin panel, `/_ppcl/admin.php` (page only; never on a key) | Admin |

---

## PPR resources

| Method | Path | Permission | Notes |
|--------|------|------------|-------|
| GET | `/` `/health` `/openapi.json` | public | Discovery, liveness (counts need `ppr.view`), this description |
| POST | `/auth/login` | public | → `token` (12 h) |
| GET | `/auth/me` `/auth` | signed in | Current user |
| POST | `/auth/logout` | token | Invalidate session |
| POST/PUT/PATCH | `/auth/password` | signed in | Change your own password |
| GET/POST | `/api-keys` | `ppr.integrations` | List / create |
| PATCH/PUT/DELETE | `/api-keys/{id}` | `ppr.integrations` | Update / delete |
| GET/POST | `/webhooks` | `ppr.integrations` | List (+ event catalog, deliveries) / create (the Integrations page's checks, see Webhooks) or `{"action":"test"}` |
| PATCH/PUT/DELETE | `/webhooks/{id}` | `ppr.integrations` | Update (checked the same) / delete |
| GET/POST/DELETE | `/attachments` `/attachments/{id}` | `ppr.view` / `ppr.execute` | List, download / upload (multipart, see Attachments) / delete (the uploader, while the WorkBlock is open) |
| GET | `/lines` `/projects` `/products` `/shifts` `/downtime-codes` (+ `/{id}`) | `ppr.view` | Setup lists |
| POST/PUT/PATCH/DELETE | `/lines` `/projects` `/products` `/shifts` `/breaks` `/downtime-codes` (+ `/{id}`) | `ppr.config.edit` | Setup writes; id in the path or the body |
| GET/POST | `/logs` | `ppr.view` / `ppr.execute` | List / open a WorkBlock |
| GET/PATCH/PUT/DELETE | `/logs/{id}` | `ppr.view` / `ppr.execute` | Get / change (`action`, default `update`) / void |
| POST | `/logs/{id}/actions/{action}` | `ppr.execute` | `update` \| `close` \| `void` \| `overtime` \| `delete` (set aside as exception) |
| POST | `/reports` `/reports/generate` | `ppr.reports` | HTML shift report |
| POST | `/reports/export` | `ppr.reports` | CSV / Excel download |
| GET | `/analytics` `/analytics/{view}` | `ppr.view` | `dashboard` \| `trends` \| `compare` \| `handoff`. `dashboard` (the Live board) follows PPR Settings → *Live board* (OP-61): `projects` = the caller's own projects (`ppr.supervise` sees all), `floor` = every open WorkBlock; not chosen yet = every open WorkBlock, as before |
| GET/POST/PUT/PATCH | `/shift-lines` | `ppr.view` / `ppr.execute`, `ppr.planning` or `ppr.supervise` | Lines on or off for a date and shift |
| GET/POST | `/ppcl-sync` `/cmms-line-sync` | `ppr.config.view` / `ppr.config.edit` | Preview / copy the PPCL catalog or the CMMS lines |
| GET/POST | `/backup` `/backup/export` | `ppr.data` | Full backup JSON (a copy stays on the server) |
| POST | `/backup/restore` | `ppr.data` | Restore (phrase + password) |
| POST | `/flush` | `ppr.data` | Delete data (scope + phrase + password) |
| any | `/users` `/users/{id}` | — | **410 Gone**: people are managed in People & Competence (`/_pcm/`) |
| GET | `/audit` `/audit/{id}` | `ppr.audit.view` | Event history (writes answer 405) |
| GET | `/config` `/config/{id}` | `ppr.view` | Settings (`/config/{id}`: as `{"config":{...}}`, the settings only) |
| PUT/POST/PATCH | `/config` `/config/{id}` | `ppr.settings` | Change settings (`basePublicUrl` that is not http(s): 422) |

### Breaks

`/breaks` and `/breaks/{id}` take **writes only**: `POST` (`shiftId`, `startTime`, `endTime`, `name`),
`PUT` / `PATCH` (id in the path or the body) and `DELETE`, each with `ppr.config.edit`. `GET` answers **405**:
read the breaks from `GET /shifts`, where every shift carries its `breaks[]`. Times are `HH:MM`, a break lies
inside its shift and does not overlap another (**422** with the shifts page's message); `DELETE` of a break that
is not there answers 200.

### WorkBlocks

- **Open** (`POST /logs`, `ppr.execute`): `lineId`, `projectId`, `productId`, `shiftId`, `businessDate`
  (default today), optional `startAt`, `endAt`, `planQuantity`, `overtimeHours`, `remarks`. One open WorkBlock per
  line and shift — a second answers **409** with `logId`, `openedByName`, `projectId`, also when the open block is
  the caller's own. A project, line or product the caller may not use answers **403**. A refused start changes
  nothing; a successful one switches the line on for the shift.
- **Change** (`PATCH /logs/{id}`, `ppr.execute`): `action` = `update` (the gateway's default) | `addOvertime` |
  `close` | `void` | `archiveException` | `delete` (= `archiveException`) | `archiveExceptionMany` (`logIds`) |
  `purgeException` (`exceptionId`). Another person's open block needs `ppr.blocks.others` (or `ppr.supervise`) and
  a project the caller works in — otherwise **403** naming the permission. On `api/ppr/logs.php` the `action` is
  required: without one the answer is **400** (it used to close the block). Every entry of `hours` needs `hourStart`
  and `hourEnd`, else **422** naming the entry (`hours[i]`), nothing written (an incomplete hour used to be dropped
  with a 200). The Hour board's value rules apply to the API too (2026-10-22), each a **422** with the page's
  message, nothing written: quantities are numbers from 0 (a negative one is refused, it used to become 0), scrap is
  whole parts, a stop or changeover is 0–60 minutes, a stop needs a reason code that exists, scrap reason codes exist,
  an hour note is at most 500 characters and a stop or scrap note at most 200.
- **Hours that have not begun**: values for them answer **422** (`hourStart`, `hourEnd`) without `ppr.supervise`;
  nothing is written. An hour sent back unchanged or empty is fine.
- **A running block's figures** (`uph`, `band`, `netSeconds`, `grossSeconds`, `breakSeconds`, `cycleSeconds`, and its
  OEE): only the hours that have begun and are filled in count, the hour in progress up to now (or to its
  Finished-at). Hours filled in ahead do not move the pace; `uph` is null while no hour counts. Output totals
  (`totalQty`, downtime, changeover) still add up every hour, and a closed block keeps what closing stored.
- **Void** (`action: void`, `DELETE /logs/{id}`): an open block by its team; a **closed** block needs
  `ppr.supervise` (**403** otherwise). Voiding a voided block answers **409**. A voided or closed block cannot be
  edited (**400**).
- **Exceptions** (`ppr.supervise`): `archiveException` sets a block aside (it leaves the boards and reports, the
  snapshot stays); `purgeException` deletes the snapshot for good **with the attachments that belonged only to it**
  (rows and files, audited) and answers `{"message":"Exception deleted","attachmentsRemoved":n}`.

### Setup (catalog) writes

Lines, projects, products, shifts, downtime codes and breaks follow the setup pages' rules: a write the page
refuses answers **422** with the page's message; deleting a row a production record, schedule row, plan, line
state or line lock still uses answers **409** naming the use (deactivate it with `"active": false` instead). An
edit changes only the fields sent; a line keeps its CMMS link.

### Module endpoints not on the gateway

| Endpoint | Permission | Notes |
|----------|------------|-------|
| `GET /api/ppr/schedule.php?action=day\|history\|calendar\|dayStatus` | `ppr.view` | The plan |
| `POST /api/ppr/schedule.php` | `ppr.planning` | Save: what the planner page refuses (a value below zero, a split longer than the shift or not adding up, a changeover outside the shift, a quantity without a product, a product twice, a product the line does not take ...) answers **422** with the page's message and stores nothing; `{"action":"retrofill"}` needs `ppr.planning`, `ppr.execute` or `ppr.supervise` |
| `GET/POST /api/ppr/plans.php` | `ppr.view` / `ppr.planning` | Plan quantity per line for a date and shift |
| `GET /api/ppr/scrap.php`, `POST/PUT/PATCH/DELETE` | `ppr.view` / `ppr.config.edit` | Scrap categories (the downtime-code rules) |

Line on/off switching has one rule set, shared by `/shift-lines` and the planner: `ppr.execute`, `ppr.planning`
or `ppr.supervise`, a valid date and an existing shift, only lines the caller may use, and a line that has a
WorkBlock on that date and shift (open or closed) is not switched off — it is listed in `skippedLineIds`.

---

## PPCL resources

| Method | Path | Permission | Notes |
|--------|------|------------|-------|
| GET | `/` `/health` `/openapi.json` | public | Discovery, liveness (detail needs `ppcl.view`), this description |
| POST | `/auth/login` | public | → `token` (12 h) |
| GET | `/auth/me` `/auth` | signed in | Current user |
| POST | `/auth/logout` | token | Invalidate session |
| POST/PUT/PATCH | `/auth/password` | signed in | Change your own password |
| GET | `/auth/approvers` | signed in | Who may approve out-of-limit values |
| POST | `/auth/verify-approver` | signed in | An engineer's approval for one value (see Records) |
| GET/POST | `/api-keys` | `ppcl.integrations` | List / create |
| PATCH/PUT/DELETE | `/api-keys/{id}` | `ppcl.integrations` | Update / delete |
| GET/POST | `/webhooks` | `ppcl.integrations` | List (+ event catalog, deliveries) / create (the Integrations page's checks, see Webhooks) or `{"action":"test"}` |
| PATCH/PUT/DELETE | `/webhooks/{id}` | `ppcl.integrations` | Update (checked the same) / delete |
| GET/POST/DELETE | `/attachments` `/attachments/{id}` | `ppcl.records.view` / `ppcl.execute` | List, download / upload (multipart, see Attachments) / delete (the uploader; never a registered record's) |
| GET | `/store` | `ppcl.view` | The whole configuration in one document (`?records=1` adds the register); `processes[].pinned` is always false — pins are personal (the run page) |
| PUT/POST/PATCH | `/store` | — | **410 Gone** (see below) |
| GET | `/buildings` `/projects` `/families` `/products` `/processes` `/lines` (+ `/{id}`) | `ppcl.view` | The structure and the lines |
| POST/PUT/PATCH | same | `ppcl.config.edit` | Create / change / move one item |
| DELETE | same | `ppcl.config.delete` | Delete one item |
| GET/POST/PUT/PATCH/DELETE | `/entities` | as above | The same, with `type` in the query or body |
| GET | `/analytics` `/analytics/{view}` | `ppcl.records.view` | `dashboard` \| `oos` \| `trends` \| `by-line` \| `by-process` |
| GET/POST | `/records` | `ppcl.records.view` or `ppcl.execute` / `ppcl.execute` | List / register (the device API) |
| GET | `/records/{id}` | `ppcl.records.view` or `ppcl.execute` | By id or record number |
| PATCH/PUT, POST `.../void` | `/records/{id}`, `/records/{id}/void` | `ppcl.records.void` | Void, with a reason of 5–500 characters; a record already void gets it as a note in its void history (see Records) |
| DELETE | `/records/{id}` | `ppcl.data` | Delete a voided record for good |
| GET/POST/PUT/DELETE | `/drafts` `/drafts/{processId}` | `ppcl.view`; start: `ppcl.execute`; change or delete: the starter or `ppcl.records.void` | The shared drafts only (see Shared drafts) |
| any | `/users` `/users/{id}` | — | **410 Gone**: people are managed in People & Competence (`/_pcm/`) |
| GET | `/audit` | `ppcl.audit.view`, `ppcl.config.edit` or `ppcl.config.view` | Event history |
| POST | `/audit` | `ppcl.config.edit` | Append events (id and time are the server's) |
| POST | `/flush` | `ppcl.data` | Delete data (scope + phrase + password; no full reset) |
| any | `/import` `/import/csv` | — | **410 Gone**: `php api/ppcl/import_csv.php <file.csv>` on the server |

### Store: the whole-configuration save is retired (410)

`GET /api/ppcl/store.php` and `GET /api/ppcl/v1/store` still return the whole configuration. **Writing it
answers 410 Gone** since 2026-10-14 — `POST`/`PUT /api/ppcl/store.php` and `PUT`/`POST`/`PATCH
/api/ppcl/v1/store`, to every caller, signed in or not, before anything is read or written:

```json
{"status":"error","message":"Gone: the whole-configuration save ... was retired on 2026-10-14 and nothing was changed. ...",
 "replacements":{"structure":["/api/ppcl/entities.php","/api/ppcl/v1/entities","/api/ppcl/v1/{buildings|projects|families|products|processes|lines}"],
                 "records":["/api/ppcl/records.php","/api/ppcl/v1/records"],
                 "drafts":["/api/ppcl/drafts.php","/api/ppcl/v1/drafts"],
                 "parameters":["/_ppcl/configuration.php"],"templates":["/_ppcl/templates.php"],"settings":["/_ppcl/settings.php"]},
 "read":["/api/ppcl/store.php","/api/ppcl/v1/store"]}
```

Write one item at a time instead: the structure and the lines through `/entities` or the structure routes,
records through `/records`. Parameters, line assignment, templates and settings are set on the `/_ppcl/` pages.

### Shared drafts

`/drafts` and `/drafts/{processId}` hold the **shared** drafts (one per configuration); the run page's personal
drafts are their owner's and not reachable through the API. Reading needs `ppcl.view`. Starting the shared draft of
a configuration needs `ppcl.execute` (the caller becomes its starter; a configuration that does not exist is
**404**); changing or deleting one needs to be its starter (still holding `ppcl.execute`) or to hold
`ppcl.records.void` (**403** otherwise). A shared draft made before 2026-10-14 has no known starter: only a
`ppcl.records.void` holder may change it. Deleting where there is none answers **200** "Nothing to delete: there
is no shared draft for this configuration". A `processId` query that is not a string is **400**. Audited
(`draft.create`, `draft.update`, `draft.delete`).

### Structure writes

One item per request, with the rules of the Structure and Production lines pages: a name is 1..120 characters
and differs from its siblings' (ignoring case); the parent (`buildingId`, `projectId`, `familyId`, `productId`)
must exist and be of the type one level up (**422** otherwise); a taken `id` or sibling name, a move the line
rule forbids, items under the one being deleted, records or lines that still refer to it answer **409**. Every
change is audited and announced (`entity.created`, `entity.updated`, `entity.deleted`).

### Records: the device API (server decides)

`POST /api/ppcl/v1/records` (or `/api/ppcl/records.php`) registers a **complete** checklist in one call,
`ppcl.execute`. Without a token or key it answers **401** telling the device to send an API key; a key gives the
device its own identity in the event history. The caller sends what was **measured**; the server decides the rest
exactly like the run page `/_ppcl/execute.php`.

```json
{
  "processId": "<configuration id>",
  "lineId": "<production line id>",
  "readings": { "<setId>": { "<paramId>": { "value": 12.4, "samples": [12.3, 12.5], "comment": "" } } },
  "approvals": { "<paramId>": "<approval from /auth/verify-approver>" },
  "meta": { "batch": "LOT-0815", "shift": "Day", "notes": "", "reaction": "",
            "startedAt": "2026-10-14T06:05:00+03:00", "completedAt": "2026-10-14T06:40:00+03:00" },
  "setSignatures": { "<setId>": "data:image/png;base64,..." },
  "approverSignatures": { "<setId>": "data:image/png;base64,..." },
  "signature": "data:image/png;base64,...",
  "id": "device-7-run-0001",
  "configRevision": 7
}
```

| Field | Rule |
|-------|------|
| `processId`, `lineId` | Required. The line must be active and the configuration assigned to it (**409**); unknown ones are **404** |
| `readings` | Keyed by set id, or flat by parameter id (`{"<paramId>": reading}`); a bare value means `{"value": ...}`. A parameter in more than one set must be sent per set (**422**). Text at most 2000 characters, comment 500, at most 20 samples |
| `approvals` | Per parameter id: the approval text, or `{"token","reason"}` (reason at most 200 characters). Every out-of-limit value needs one (**422** with `needApproval[]`) |
| `meta.batch` | Required, at most 100 characters |
| `meta.shift` | One of the configuration's shifts (Day, Evening, Night, A, B, C when it names none); required when it is checked per shift |
| `meta.reaction` | Required when any reading FAILs (an approved out-of-limit value stays FAIL), at most 500 characters |
| `meta.startedAt`, `meta.completedAt` | Required; ISO 8601 with offset or `Z`, or the server's local `Y-m-dTH:i`; in order; completion at most 5 minutes ahead of the server clock |
| `setSignatures` | Per set id: the drawing of the person filling the set in (the caller). Required for every set whose "must sign" tick is set; one for an unticked set is not read. Not an object: **400**; a set id the configuration does not have: **422** |
| `approverSignatures` | Per set id: the drawing of the engineer who approved an out-of-limit value in it, or `{"<engineer username or user id>": "<drawing>"}` when several did. Required for every approving engineer of a ticked set. Not an object: **400**; a set with no approval, an engineer who did not approve in it, or one drawing for several engineers: **422** |
| `signature` | The record's sign-off drawing; required when the configuration's "sign off the record" tick is set |
| drawings | Each a PNG data URL (`data:image/png;base64,...`) of at most 200 KB decoded that really is a PNG (**422** otherwise). Every required one that is missing is named in ONE **422**: "Signatures missing: set “X” (the person filling it in); set “X” (engineer N); the record's sign-off. ..." |
| `id` | Optional, 1-64 of `A-Z a-z 0-9 . _ : -`: becomes the record id. A retry with an id already registered answers **409** with its `recordNumber` — safe to resend after a lost answer |
| `configRevision` | Optional; another revision than the configuration's current one answers **409** |

The retired studio's shape — `{"record": {...}}` with `hierarchy.processId`, `productionLineId`,
`parameterResults[]` (`paramId`, `setId`, `value`, `samples`, `comment`, `limitOverride.approval`,
`limitOverride.reason`), `batchOrLotNumber`, `reactionNote`, `startedAt`, `timestamp`, `signature`, `setResults[].signature` (read when it is a valid PNG drawing) — is still
read; the gateway also takes it without the `record` wrapper.

**Signatures** are mandated or not used at all: each set has its own "must sign" tick, and the configuration a
"sign off the record" tick (both on the configuration page). A ticked set is signed by the caller and by every
engineer who approved an out-of-limit value in it; a drawing sent for an unticked set is not read. Each drawing is
kept with the signer's name and the server's time of the registration.

**Ignored:** a status, record number, overall result, "filled by", "registered by" or approver the caller sends.
The server judges every reading (PASS / FAIL / N/A, the configuration's per-line limits applied), checks every
approval, numbers the record (`PPCL-#####`, under a lock, never reused) and stamps `filledBy` / `registeredBy`
from the authenticated caller (a person, or the key: username `api:<key name>`).

**201** answers `{"record": {...}, "recordNumber": "PPCL-00042", "overallStatus": "PASS", "statuses":
{"<paramId>": "PASS"}, "message": "Record archived to MySQL"}`; the record carries `serverEvaluated: true` and
`source: "api"`, is audited (`record.register`) and announced (`record.created`). Each `setResults[]` entry carries
`signature` (the set's own drawing, or null), `signedAt` and, when an approving engineer signed,
`approverSignatures[]` `{userId, username, displayName, signedAt, signature, paramIds}`. A `parameterResults[]` entry whose
value was ever out of its limits carries `history[]` (OP-112; absent otherwise): what happened, in order, each `{event, at, value, unit}`
with `event` `reading` (`status`, `direction`, `min`, `max`, `again`), `request` (`byUserId`, `byName`, `note`, `requestId`), `approve` / `reject`
(`byUserId`, `byName`, `reason`, `via` `device` or `queue`), `expire` or `withdraw`; `historyMore` counts readings beyond the 40 kept.
The server writes it from the approval queue and what it judged; a `history` in the request is ignored. A registration above the
configuration's daily limit — its must-check schedule's expected count × its allowance (1–10, default 2; no
schedule, no limit) — is accepted and flagged: the record carries `overRate {flagged, count, expected, allowance,
limit, day, mode}` (absent otherwise), audited `record.over_rate`. Refusals: **400** malformed,
**401**, **403** no `ppcl.execute`, **404** unknown configuration or line, **409** (above), **413** body over
1 MB, **422** a rule — the message names it, with `errors[]` or `needApproval[]`.

**Approvals.** `POST /auth/verify-approver` with the engineer's `username`, `password` and `processId`,
`paramId`, `value`, sent by the signed-in caller (person or key). The engineer needs `ppcl.override.approve` and
cannot be the caller (**422**); wrong credentials **401** (audited). The answer's `approval` is signed by the
server for that caller, configuration, parameter and value, valid 12 hours, and honoured only while the engineer
is active and may still approve.

**Void** (`PATCH /records/{id}`, `PUT`, or `POST /records/{id}/void`) needs `ppcl.records.void` — Supervisor and
Admin by default — and the record page's rules. The body is `{"reason": "..."}`, 5–500 characters once white
space is folded (**422** otherwise, nothing stored); none at all is **400** "Void reason required" — `POST
.../void` has no default reason any more. The record stays, marked void with the reason, the time and who voided
it (`voidedAt`, `voidReason`, `voidedByUserId`, `voidedByUsername`, `voidedByDisplayName`); a PASS becomes a FAIL;
audited (`record.void`) and announced (`record.voided`) once: **200** `{"record": {...}, "noteAdded": false,
"message": "Record voided"}`. A record that is **already void** is never voided again: the void stays as it was
and the reason is added to its void history as a note — **200** `{"record", "noteAdded": true, "note": {id, note,
by, byUsername, byName, byUserId, at}, "voidNotes": [...], "message"}`, audited `record.void_note`, no webhook.
The record page shows the void history and adds notes the same way; the exports carry `voidedAt`, `voidedBy`,
`voidReason` and `voidNotes`.

**Permanent delete** (`DELETE /records/{id}`) needs `ppcl.data` (a person's token), and only for a **voided**
record (**400** otherwise). It removes the record **and its attachments** (rows and files), audited
(`record.delete`, naming the attachments) and announced (`record.deleted`). **409** if the record was removed or
un-voided meanwhile.

### Records export columns

The records export (Records → **Export CSV** / **Export Excel** on the module's pages) follows the page's filter,
newest first, one row per reading, up to 5,000 records (Excel stops at 40,000 rows, at a record boundary). CSV is
UTF-8 with a BOM, and cells a spreadsheet would read as formulas are neutralised. `voidNotes` holds the void history.
Every export is audited (`record.export`). The columns, in this order:

```text
recordNumber, completedAt, startedAt, overallStatus, voided, voidedAt, voidedBy, voidReason, voidNotes,
building, project, family, product, configuration,
productionLine, lineCode, batchOrLot, shift, filledBy, registeredBy,
setName, parameter, paramType, specialCharacteristic, value, unit, min, max, samples,
status, comment,
overrideApproved, overrideVerified, overrideDirection, overrideBy, overrideByUsername, overrideAt, overrideReason,
overrideEarlierRejection, reactionNote, notes
```

---

## Attachments

| | PPR (`/api/ppr/attachments.php`, `/api/ppr/v1/attachments`) | PPCL (`/api/ppcl/attachments.php`, `/api/ppcl/v1/attachments`) |
|--|--|--|
| List `GET ?entityType=&entityId=` | `ppr.view` | `ppcl.records.view` |
| Download `GET ?id=&download=1`, `GET /v1/attachments/{id}` | `ppr.view` | `ppcl.records.view`; `ppcl.execute` is enough for an attachment of a record |
| Upload `POST` multipart | `ppr.execute` | `ppcl.execute`; `entityType=record` must name a record that exists (**404**) |
| Delete `DELETE {id}` or `?id=`, `DELETE /v1/attachments/{id}` | `ppr.execute`, the uploader only (**403**); never one of a WorkBlock that is closed or voided, or of an exception (**409**) | `ppcl.execute`, the uploader only (**403**); never one of a registered record — entity type `record`, or any type whose `entityId` is a record id (**409**) |

```http
POST /api/ppcl/v1/attachments
Content-Type: multipart/form-data
X-API-Key: ...

file=<binary>&entityType=record&entityId=<record id>&note=optional
```

```bash
curl -s -X POST https://SERVER/api/ppcl/v1/attachments \
  -H "X-API-Key: ppcl_...." \
  -F "file=@photo.jpg" -F "entityType=record" -F "entityId=<record id>" -F "note=optional"
```

- Allowed types, by extension: `jpg`, `jpeg`, `png`, `gif`, `webp`, `pdf`, `txt`, `csv`; at most **8 MB**.
  `entityType` / `entityId` at most 64 characters, `note` 500.
- Uploads answer **503** and store nothing while the storage folder's deny-all file
  (`uploads/ppr/.htaccess`, `uploads/ppcl/.htaccess`) is missing.
- A download sends the `Content-Type` of the stored extension (never sniffed), `X-Content-Type-Options:
  nosniff` and `Content-Security-Policy: sandbox; default-src 'none'`. Images are shown inline; PDF, text and CSV
  come as a download (`Content-Disposition: attachment`).
- **The gateway and the module endpoint take the same requests.** `POST /v1/attachments` passes the multipart
  body on unchanged — the file under the name the client gave it, and every form field — and the module endpoint's
  checks above decide (permission, type, size, record). The gateway refuses only what it cannot pass on: a body or
  file larger than the server accepts (**413**, nothing passed on) and a field carrying several files (**400**). A
  JSON body carries no file and is answered by the module endpoint (**400**). `GET /v1/attachments/{id}` passes
  every file on as the endpoint sends it, images included, with the same headers.
- A delete is checked under a lock, audited (`attachment.delete`, with the file's name, size and entity) and
  removes the row and the file. An attachment with no uploader recorded cannot be deleted through the API at all.
- A PPCL record's attachments go with its permanent delete; a PPR exception's go with `purgeException`; both
  modules' data-page deletes take theirs.

---

## Webhooks

```http
POST /api/ppr/v1/webhooks
{"name":"MES","url":"https://mes.example.com/hook","secret":"optional","events":["workblock.closed"]}

POST /api/ppr/v1/webhooks
{"action":"test"}
```

Each delivery is one `POST` of `{"module":"ppr","event":"...","apiVersion":"v1","occurredAt":"...","data":{...}}`
with `X-PPR-Event` / `X-PPCL-Event`, and — when the webhook has a secret — `X-PPR-Signature` /
`X-PPCL-Signature: sha256=<hex HMAC-SHA256 of the raw body>`. One attempt, 8 seconds at most, no retries, no
redirects followed; only a 2xx counts as delivered (`GET /webhooks?deliveries=1` lists them). The address is
checked again before every delivery, and a refused delivery is logged. `GET /webhooks` answers the catalog as
`eventCatalog`.

**The API applies the Integrations page's checks** (the same functions, `inc/module_integrations.php`), on
`POST /webhooks` and on `PATCH` / `PUT /webhooks/{id}` for what is sent:

| Sent | Answer |
|------|--------|
| `events` left out | every event (`["*"]`) |
| `events` with `"*"` among other names | stored as `["*"]`: every event |
| an event the module does not send | **422**, the page's message, `"field":"events"`, `"event":"<the name>"` |
| `"events": []` | **422** (`"field":"events"`) |
| `events` that is not a list, no `url` | **400** |
| an address that is not a full http(s) address, carries a user name, has a host written as a bare number, does not resolve, or resolves to a loopback, private (10.x, 172.16–31.x, 192.168.x), link-local, CGNAT, multicast or reserved address | **422**, the page's message, `"field":"url"`, `"reason"`: `url`, `url_credentials`, `url_host`, `url_resolve` or `url_private` |
| `"active": true` on a paused webhook | its address is checked again, as the page does when it resumes one (**422**) |

Nothing is stored when a check refuses. `"active": false` on `POST` creates a webhook paused. Webhooks stored
before these checks are left as they are: a change that sends neither an address, events nor `active` does not
judge them. Creating, changing and deleting a webhook through the API is audited (`webhook.create`,
`webhook.update`, `webhook.delete`).

### PPR webhook events

| Event | Sent when | `data` |
|-------|-----------|--------|
| `workblock.opened` | A WorkBlock is opened (page or API) | `id`, `lineId`, `projectId`, `productId`, `shiftId`, `businessDate`, `startAt`, `planQuantity` |
| `workblock.updated` | An update changed what a person entered (hours, plan, remarks, line, product ...) | `id`, `totalQty`, `uph`, `netSeconds`, `changed` (the fields); for a running block `uph` and `netSeconds` cover only the hours begun and filled in |
| `workblock.closed` | A WorkBlock is closed | `id`, `totalQty`, `uph`, `netSeconds` |
| `workblock.voided` | A WorkBlock is voided, or set aside as an exception (`exceptionId` then) | `id`, `reason`, `projectId`, `lineId` |
| `api_key.created` | An API key is created | `id`, `name` |
| `attachment.created` | An attachment is uploaded | `id`, `entityType`, `entityId`, `originalName` |
| `test.ping` | `{"action":"test"}` or the Test button | `message`, `testedBy` |

### PPCL webhook events

| Event | Sent when | `data` |
|-------|-----------|--------|
| `record.created` | A record is registered (run page or device API) | `id`, `recordNumber`, `overallStatus`, `productionLineId` |
| `record.voided` | A record is voided | `id`, `reason`, `recordNumber` |
| `record.deleted` | A voided record is deleted for good | `id` |
| `entity.created` | A structure item or a line is created | `type`, `id`, `name` |
| `entity.updated` | A structure item or a line is changed, moved, (de)activated, linked to a template, or its parameters change | `type`, `id`, ... |
| `entity.deleted` | A structure item or a line is deleted | `type`, `id` |
| `api_key.created` | An API key is created | `id`, `name` |
| `attachment.created` | An attachment is uploaded | `id`, `entityType`, `entityId`, `originalName` |
| `test.ping` | `{"action":"test"}` or the Test button | `message`, `testedBy` |

There is no `store.saved`: the whole-configuration save it announced is retired (410).

---

## Examples

### PPR — list open WorkBlocks

```bash
TOKEN=$(curl -s -X POST https://SERVER/api/ppr/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"username":"<user>","password":"<password>"}' | jq -r .token)

curl -s "https://SERVER/api/ppr/v1/logs?open=1&businessDate=2026-10-14" \
  -H "Authorization: Bearer $TOKEN"
```

### PPR — update hour segment

```bash
curl -s -X PATCH "https://SERVER/api/ppr/v1/logs/$LOG_ID" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"action":"update","hours":[...]}'
```

### PPR — create API key

```bash
curl -s -X POST https://SERVER/api/ppr/v1/api-keys \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"name":"ERP bridge","permissions":["ppr.view","ppr.reports"],"allProjects":true}'
```

### PPCL — list records with API key

```bash
curl -s "https://SERVER/api/ppcl/v1/records?limit=50" \
  -H "X-API-Key: ppcl_...."
```

### PPCL — register a record from a device

```bash
curl -s -X POST https://SERVER/api/ppcl/v1/records \
  -H "X-API-Key: ppcl_...." \
  -H "Content-Type: application/json" \
  -d '{"processId":"...","lineId":"...","readings":{"p1":{"value":7.5}},
       "meta":{"batch":"LOT-0815","startedAt":"2026-10-14T06:05:00Z","completedAt":"2026-10-14T06:40:00Z"},
       "id":"device-7-run-0001"}'
```

### PPCL — structure item

```http
GET   /api/ppcl/v1/processes
POST  /api/ppcl/v1/processes        {"name":"...","productId":"..."}
GET   /api/ppcl/v1/processes/{id}
PATCH /api/ppcl/v1/processes/{id}   {"name":"..."}
```

### PPCL — analytics

```http
GET /api/ppcl/v1/analytics/dashboard?from=2026-10-01&to=2026-10-14&limit=200
```

---

## CMMS /api/v1: purchase requests and purchase orders

The CMMS has its own REST API, separate from the module gateways: base `/api/v1/`, authenticated with
`X-API-Key`, HTTP Basic, or a signed-in browser session (whose writes send `X-CSRF-Token`). Its answers are
`{"success": true|false, "data": ..., "message": "...", "timestamp": "..."}` (lists add `meta`), and field names
are snake_case. A purchase request and its purchase order are **the same row** of `purchase_orders`
(`po_number` `PR-YYYYMMDD-#####`); `/purchase-requests` and `/purchase-orders` are two doors onto it.

### Currencies (OP-47, migration 0067)

- **Plant currency** — `app_settings` `plant_currency` (ISO 4217; USD while none is set). Department budgets and the
  plant-mode auto-approve limit are amounts in it. Changing it (on `/_logi/currencies.php`) affects only conversions
  made afterwards: an approved order keeps the plant currency and plant amount it was fixed in, and the plant-mode
  limit is switched off (it was an amount in the old currency).
- **Currencies** — table `currencies` (`currency_code`, `label`, `is_active`, `approve_limit`): the codes the site
  buys in. A request can be raised in the plant currency or any active currency.
- **Exchange rates** — table `exchange_rates`: "1 `currency_code` = `rate` `plant_currency`" from `effective_date`,
  with `entered_by` / `entered_at`. Rows are only ever added (a correction is a newer rate). The rate in force on a
  day is the latest `effective_date` on or before it; two foreign currencies convert through the plant currency.
- **Transaction currency** — every request / order has one; each line keeps its part's own `unit_price` and
  `currency` and gets the rate into the transaction currency and its converted amount. The amounts are
  **indicative** until the order is approved — automatically at submission, or by a person — and are then **fixed**
  with the rates in force that day; a fixed order never changes again.
- **A missing rate** is never assumed to be 1: the conversion is refused, the unknown amounts stay `null`, the request
  always goes to a person (also with the workflow off or under a limit), and it cannot be approved (**409**) until the
  rate is entered. A part priced in a code that is not an ISO 4217 currency cannot be converted at all.
- **Auto-approve** — `app_settings` `po_auto_approve_mode`: `plant` (one limit, `po_auto_approve_limit`, in the plant
  currency, compared with the plant amount; `0` = off) or `currency` (`currencies.approve_limit` per transaction
  currency, compared with the total in it; a currency without a limit always needs a person). The mode and the limits
  are set on `/_logi/currencies.php` and need `manage_currencies` (default Admin); the workflow toggle itself stays on
  the Purchase Orders page (`approve_purchase_orders`).
- **Orders stored before 0067** — one line currency: it became the transaction currency (`fx_state` `legacy` when it
  is not the plant currency and was never converted); lines in several currencies: `legacy_mixed`, the old plain sum
  kept in `total_amount`, nothing converted, no `transaction_currency` until an approver sets one (possible while it awaits approval).

### Routes

| Method | Path | Permission | Notes |
|--------|------|------------|-------|
| GET | `/purchase-requests` `/purchase-requests/{id}` | `view_purchase_requests` | List (`?status=`, `?page=`, `?per_page=` 1-100, default 20) / one with `items[]` (+ `part_name`, `internal_code`) |
| GET | `/purchase-orders` `/purchase-orders/{id}` | `view_purchase_requests`, `approve_purchase_orders` or `fulfill_purchase_orders` | List (`?status=`, `?vendor_id=`, newest 50) / one with `items[]` |
| POST | `/purchase-requests` | `create_purchase_requests` | Raise a request (below) |
| POST | `/purchase-orders` | — | **405**: an order is raised as a purchase request |
| PUT/PATCH | `/purchase-requests/{id}` | `approve_purchase_orders` or `fulfill_purchase_orders` | `{"status": "Issued" \| "Cancelled", "note"?}`, or `{"transaction_currency"}` alone |
| PUT/PATCH | `/purchase-orders/{id}` | `approve_purchase_orders` or `fulfill_purchase_orders` | `{"status", "note"?}` along the workflow, or `{"transaction_currency"}` alone |
| DELETE | `/purchase-requests/{id}` `/purchase-orders/{id}` | — | **405**: cancel instead (`{"status": "Cancelled"}`) |

### The money of an order

GET returns every column of the order, these among them:

| Field | Meaning |
|-------|---------|
| `total_amount` | The total **in `transaction_currency`** (the sum of the lines' `line_total_txn`); `null` while a needed rate is missing; for `legacy_mixed` the old plain sum |
| `transaction_currency` | The request's currency; `null` only for `legacy_mixed` |
| `plant_currency` | The plant currency `total_plant` is in (kept as it was when the order was fixed) |
| `total_plant` | `total_amount` in the plant currency; `null` while a rate is missing, and for a `legacy` order in another currency |
| `fx_rate_to_plant` | 1 `transaction_currency` = this many `plant_currency` |
| `fx_rate_date` | The day whose rates were used |
| `fx_state` | `fixed` (binding, set at approval) · `indicative` (not approved yet: recomputed and fixed at approval) · `rate_missing` (not approved yet, a conversion was refused) · `legacy` (stored before 0067 in one currency, never converted) · `legacy_mixed` (stored before 0067 with lines in several currencies) |
| `fx_fixed_at` | When the amounts became binding (the approval; database clock) |
| `fx_note` | What was converted at which rates, or what is missing |

Each of `items[]` carries `unit_price` and `currency` (the part's own, from the parts master when the request was
raised), `fx_rate_to_txn` (1 line currency = this many transaction currency) and `line_total_txn` (`ordered_qty` ×
`unit_price` converted, rounded to cents; `null` while a rate is missing). On **Fully Received** the department budget
consumes `total_plant`, the plant amount fixed at approval (an order stored before 0067 without one: its old total).

### Raising a request

```http
POST /api/v1/purchase-requests
Content-Type: application/json

{"vendor_id": 3, "dept_id": 2, "items": [{"part_id": 17, "qty": 4}], "transaction_currency": "EUR"}
```

- `items[]` (alias `lines`) of `part_id` + `qty` (alias `quantity`): each line is priced from the parts master at the
  part's cost and in the part's currency; only Active parts (**422** otherwise).
- `transaction_currency` (alias `currency`) is optional: the plant currency when left out. A code that is not the plant
  currency or an active currency, or a value that is not a string, is **422** (the message lists the codes allowed).
- **201** `data`: `po_id`, `po_number`, `status` (`Issued` when auto-approved, else `Pending Approval`),
  `approval_level`, `auto_approved`, `total_amount` (in the transaction currency, `null` while a rate is missing),
  `transaction_currency`, `plant_currency`, `total_plant`, `fx_rate_to_plant`, `fx_rate_date`, `fx_state` (`fixed`
  when auto-approved, else `indicative` or `rate_missing`), `fx_note` and `fx_missing` (the codes with no rate in
  force, or that are no currency). An auto-approved request's amounts are fixed at once.
- `dept_id` is required: a request is charged to that department's budget, the same rule as the web form.
- Refusals: **400** no `vendor_id` / no `dept_id` / no `items[]` / no valid line; **403** permission, or the public
  demo; **422** an unknown vendor or department, a part that is not Active, a bad `transaction_currency`.

### Changing an order

- **`{"transaction_currency": "<code>"}` alone** re-prices a request that is not approved yet (`Draft` or `Pending
  Approval`) with today's rates; it still needs its approval. Approvers only (**403** for a fulfiller), **404** no such
  order, **409** once it is approved (its currency and amounts are fixed), **422** not an active currency, and **422**
  when sent together with `status` or `note` (two steps: change the currency, then approve). Logged in the order's
  status log and audited (`po.currency.change`). This is also how a `legacy_mixed` order gets a currency.
- **`{"status": "Issued"}`** (approval) fixes the amounts with the rates in force that day (`fx_state` `fixed`,
  `fx_fixed_at`); **409** while a needed rate is missing or a `legacy_mixed` order has no transaction currency yet —
  nothing changes.
- `total_amount`, `total_plant` and `dept_id` cannot be set (**422**), nor any other field; `Partially Received` /
  `Fully Received` are set by Process Receipt on the Purchase Orders page (**422** here). A status the order cannot
  move to is **409**, one that needs a permission the caller lacks **403**.

---

## Design notes

- **v1 is a REST gateway** over the same domain logic, database and permissions as the module pages
  (`/_ppr/`, `/_ppcl/`); the retired studios redirect there.
- **Envelope:** `{ "status": "success"|"error", "apiVersion": "v1", ... }`.
- **Files** stream through both ways: downloads (CSV / Excel / backup, attachments, images inline) with the
  endpoint's `Content-Type`, `Content-Disposition` and safety headers; uploads as the multipart body they came in.
- **CORS** same-origin only; `X-Request-Id` echoed on every response.
- **Method override:** `X-HTTP-Method-Override` on POST if a client cannot send PUT/PATCH/DELETE.
- **For AI agents:** `AGENTS.md` and `_ai_ctxt/` in the program folder.

---

## Checking it works

`GET /api/ppr/v1/health` and `GET /api/ppcl/v1/health` answer `"ok": true` when the gateway
and its database are up; **503** when it is not (`Database unavailable` from the gateway, `ppr health check
failed` / `ppcl health check failed` from the module's own check). (The developer smoke suites are not part
of the installed package.)
