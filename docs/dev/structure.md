# Code structure

WCC has no framework. A URL maps to a file on disk, and that file includes what it needs and prints HTML or JSON.
Folders are named after business domains, not technical layers. There is no `controllers/` or `models/`: one
screen's PHP, SQL, markup and script are in one place.

## The webroot at a glance

```text
htdocs/
├── index.php            module dial ("Modules"): CMMS, PPR, PPCL, People & Competence
├── hub.php              the Tickets page, the CMMS home
├── login.php            sign-in (also sign-out: /login.php?logout=1)
├── auth.php rbac.php nav.php      the shell every page uses
├── register.php register_s1.php   report a fault (register_s1.php is the one-pass workflow's form)
├── my_profile.php change_password.php lock.php lite_2fa.php lite_2fa_setup.php
├── master_schedule.php  docs.php   (ppr_docs.php ppcl_docs.php tickets_docs.php: redirects into docs.php)
├── _about_modal.php _confirm_modal.php timer.js
├── schema.sql seed.sql  what a fresh install is built from
├── AGENTS.md ai_agent.ini llms.txt  _ai_ctxt/      the briefing for AI agents
│
├── _maint/  _eam/  _logi/  _mgmt/  _rpt/  _prod/  _trck/     CMMS pages
├── _pcm/  _ppr/  _ppcl/  _boards/                             module pages
├── inc/          shared PHP, included only, never requested
├── api/          JSON endpoints and REST
├── lang/         language packs, glossary, the manual's text catalog
├── css/  js/  img/  fonts/
├── migrations/   numbered SQL migrations and their runner
├── install/      first-run setup wizard
├── scripts/      CLI jobs (scheduled tasks)
├── docs/         manual chapters (included by docs.php) and the site guides
├── uploads/  _doc/  ppr-exports/  reports/  backups/          files the application writes
└── _audit/  archive/  scratch/  ...                            development only, never shipped
```

Several small root files only redirect old addresses to where the page lives now. `dashboard.php` goes to
`/hub.php`, and `history.php`, `statistics.php`, `takeover.php`, `closeout.php` and `quick_resolve.php` go to their
pages under `_rpt/` and `_maint/`. The redirect stubs still include `auth.php`. `db.php` in the root is a shim for
older code: it delegates to `inc/db.php`.

## Module folders

The leading underscore groups the domain folders at the top of a listing, and it shows the domain in every URL.

| Folder | Domain | Examples |
|---|---|---|
| `_maint/` | Maintenance work | `active_tickets.php`, `takeover.php`, `closeout.php`, `quick_resolve.php`, `work_orders.php`, `wo_takeover.php`, `pm_calendar.php`, `pm_plan.php` |
| `_eam/` | Assets | `equipment.php`, `plant_map.php`, `toolings.php`, the setup vaults for equipment, toolings and PM actions, labels |
| `_logi/` | Stock and purchasing | `inventory.php`, `purchase_requests.php`, `purchase_orders.php`, `vendors.php`, `currencies.php` |
| `_mgmt/` | Administration and setup | `admin_panel.php`, `admin_backup.php`, `notifications.php`, `inventory_checks.php`, `setup_workshops_lines.php` |
| `_rpt/` | Reports | `statistics.php`, `history.php`, `monthly_report.php`, `reports.php` |
| `_prod/` | Production lines | `setup_vault_lines.php`, `lines_matrix.php`, `line_labels.php` |
| `_trck/` | Purchase-order tracking | `tracking_stepper.php` |
| `_pcm/` | People & Competence | `people.php`, `roles.php`, `security.php`, `agent_access.php`, skills, certifications, documents |
| `_ppr/` | Production performance | `logging.php`, `schedule.php`, `reports.php`, `catalog.php`, `admin.php` |
| `_ppcl/` | Process checklists | `execute.php`, `records.php`, `approvals.php`, `configuration.php`, `admin.php` |

Modules use each other's data, never each other's pages. Shared rules live in `inc/`, so no page includes another
module's page.

A few old addresses forward to their new home. User management moved to `_pcm/people.php`, so `_mgmt/users.php`
answers with a 301. `dtms/` (the old training module) forwards to `_pcm/`. `ppr-studio/` and `ppcl-studio/` were
single-page studios, retired on 2026-10-14. Their `index.php` now only translates an old `?view=` into a permanent
redirect to the rebuilt page.

### Module page registries

The PCM, PPR and PPCL sidebars and landing tiles are not hand-written. Each module has one list of pages:
`pcm_pages()` in `inc/pcm.php`, `ppr_pages()` in `inc/ppr.php` and `ppcl_pages()` in `inc/ppcl.php`. Each entry
has a section, a key, an `href`, an icon and `any_of`, the permissions that show it. `wcc_module_visible_pages()` in
`inc/module_pages.php` (and `pcm_visible_pages()` for PCM) filters the list by permission. It drops an entry whose
file is not on disk, unless the entry names a `fallback` page that is. A page is therefore linked from the sidebar
and from the tiles together, or from neither.

A module page tells `nav.php` which sidebar to draw by setting `$wcc_nav_module = 'pcm'`, `'ppr'` or `'ppcl'`
before it includes `nav.php`. Without it, the page gets the CMMS sidebar. See
[design-system.md](design-system.md#the-page-shell).

## `inc/`: shared PHP

Everything in `inc/` is included, never requested: `inc/.htaccess` denies all HTTP access. Each file owns one
concept. When a rule already exists here, call it. Do not write a second copy. Copies drift, and several of the
guards in `_audit/` exist because they did.

| Group | Files |
|---|---|
| Request pipeline | `session.php`, `session_gate.php`, `signin.php`, `csrf.php`, `csp.php`, `api_guard.php`, `ratelimit.php`, `landing.php`, `error.php`, `api_fatal.php`, `partial_only.php`, `cli_only.php` |
| Data access | `db.php` (the single PDO connection), `sql_split.php`, `dbadmin.php` (backup, restore, flush) |
| Text | `i18n.php`, `manual.php` |
| Page parts | `head.php`, `drawer.php`, `batch_bar.php`, `hold_modal.php`, `timer_widget.php`, `icons.php` |
| Forms and lists | `local_datetime.php` (the one reader of typed dates and times), `pagination.php`, `people.php` (who appears in a people picker, by permission) |
| Identity and secrets | `appkey.php`, `crypto.php`, `devices.php`, `lite2fa.php`, `lite2fa_gate.php`, `user_access.php`, `demo_mode.php` |
| Maintenance rules | `ticket_*.php`, `ticketid.php`, `techident.php`, `workorders.php`, `pm_*.php`, `parts_*.php`, `partslist.php`, `quick_resolve.php` |
| Stock and money | `procurement.php`, `currency.php`, `reorder.php`, `stock_status.php`, `inventory_checks.php` |
| Assets and lines | `equipment_rules.php`, `tooling_rules.php`, `vendor_rules.php`, `line_slots.php` |
| Operations | `install.php` (first-run setup), `capacity.php` (what the server must be told to carry N users), `self_request.php` (loopback calls) |
| Reporting | `kpi.php` (the one KPI engine), `shift_calendar.php`, `html_report_builder.php`, `xlsx.php` |
| Events and history | `audit.php`, `notifications.php`, `notify_events.php`, `client_actions.php` |
| Module cores | `pcm*.php`, `ppr*.php`, `ppcl*.php`, `module_*.php` |

The table names examples by group. `_ai_ctxt/RULES_INDEX.md` names every file; read a file's header comment before you add a rule
next to it.

Most of `inc/` is logic with no output, but not all of it. `head.php`, `drawer.php`, `batch_bar.php`,
`hold_modal.php`, `timer_widget.php` and the error page in `error.php` print markup. A file that must never be
requested directly, even outside `inc/`, starts with `require_once __DIR__ . '/inc/partial_only.php'`. `nav.php`
does this: requested on its own, it answers 404 "Not a page". A file that must only run from the command line
starts with `inc/cli_only.php`, which answers 403 over HTTP.

## `api/`: endpoints

| Path | What it is | Authentication |
|---|---|---|
| `api/*.php` | JSON endpoints called by pages and by the companion app (`submit_ticket.php`, `submit_takeover.php`, `submit_closeout.php`, `submit_hold.php`, `notifications.php`, `autosave.php` ...) | `inc/api_guard.php`: session cookie or paired-device token |
| `api/companion/` | Endpoints written for the companion app (work orders, evidence photos, scan lookup, PPCL approvals ...) | the same guard |
| `api/v1/` | CMMS REST v1: `index.php` routes `/api/v1/<resource>/<id>` to `resources/*.php`; `bootstrap.php` authenticates | device token, `X-API-Key`, Basic, or the cookie with CSRF |
| `api/ppr/`, `api/ppcl/` | The module endpoints, each with its own bootstrap (`api/ppr/db.php` loads `inc/ppr_core.php`) | module session token, module API key, device token or the CMMS session |
| `api/ppr/v1/`, `api/ppcl/v1/` | REST gateways (`index.php` + `openapi.json`). They forward each route to a module endpoint over loopback (`api/_rest_kit.php`) | as the module endpoints |

Some files in `api/` are development tools and never ship: `_export_verify.php`, `_rest_smoke.php`,
`_identity_gate.php`, `ppr/_full_test.php`, `ppcl/_full_test.php`, the two `_mock_seed.php` files, and
`csp_report.php`, the CSP violation collector. See [rest-api.md](rest-api.md) for the REST code and its
documentation.

## Pages, endpoints and helpers

- A **page** prints HTML. It loads `inc/head.php` and `nav.php` and is gated with `require_perm()`. A refusal is
  an Access Denied panel with HTTP 403.
- An **endpoint** prints JSON. It is gated with `api_guard_login()` or `api_guard_perm()` (or the REST
  authentication) and refuses with a JSON body and a 4xx status.
- A **helper** is a file in `inc/`. It is included and never requested.

[request-lifecycle.md](request-lifecycle.md) shows the skeleton of each.

## Other folders

| Folder | Purpose | Served over HTTP |
|---|---|---|
| `lang/` | `en.json` (the master), 33 translation packs, `glossary.json`, `manual/en.json`, merge and check tools | `.json` files yes (no folder deny); `.md` denied; the `_*.php` tools are CLI-only |
| `css/`, `js/`, `img/`, `fonts/` | static assets | yes |
| `migrations/` | `NNNN_*.sql`, `migrate.php`, `create_admin.php`, `baselines/` | denied |
| `install/` | the first-run wizard, open only while no active account holds `manage_users` | yes |
| `scripts/` | CLI jobs: `pm_run.php` (daily PM work orders), `inventory_checks_expire.php`, `ppcl_override_queue_tick.php`, `ppcl_nightly_export.php` (finished checklists to Excel), `pcm_rebuild_ladder.php`, `pto_monthly.php` (monthly leave days, when switched on), `backup_run.php` (the rotating snapshot), `backup_cmms_json.php` ... | denied |
| `docs/` | manual chapters (`docs/chapters/`, included by `docs.php`) and the site guides (`*.md`) | denied |
| `uploads/` | attachments; most subfolders deny everything and are read through gated endpoints | see [security.md](security.md) |
| `_doc/` | equipment and tooling documents | yes, with script handlers removed |
| `ppr-exports/` | generated PPR shift reports (`.html` only); `backups/` below it is denied | `.html` only |
| `reports/`, `backups/`, `workshop-backups/`, `archive/`, `scratch/`, `_build/` | generated files, dumps, retired code, notes | denied |
| `_ai_ctxt/` | the briefing for AI agents (see [ai-handoff.md](ai-handoff.md)) | denied |
| `node_modules/`, `adb/`, `docker/`, `wcc_companion_app/`, any dot-folder | tools, demo deploy files, old app source | refused by the root `.htaccess` |
| `_audit/` | gates, test suites, reports | never shipped (see [quality-gates.md](quality-gates.md)) |

## What ships

The release package is an allow-list. `wcc_release_manifest()` in `_audit/release_manifest.php` names:

- the folders that ship whole (`api css docs dtms fonts img inc install js lang migrations ppcl-studio ppr-studio
  scripts _doc _ai_ctxt` and the module folders);
- the folders that ship empty (`uploads/...`, `ppr-exports`, `backups`, `reports`);
- the root files that ship;
- a forbidden list, checked again after the copy: `_audit`, a site's `SITE_CHANGES.md`, smoke tests, any `.py`,
  `.ps1` or `.sh` file, `.wcc_config`, and more.

Data files are allow-listed too. Any shipped file ending in `.txt .json .md .csv .log .ini .xml .yml .tsv .dat .out`
must match an entry in `data_allow`, or `_audit/build_release.php` fails and names the file. A new data file in a
shipped folder therefore needs a manifest entry: a language pack, an OpenAPI file, a guide, or this guide itself.
