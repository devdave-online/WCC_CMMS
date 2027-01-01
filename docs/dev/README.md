# WCC developer guide

This guide is for developers who take over the WCC code, and for the AI agents that help them (those start with
`AGENTS.md`). The in-app manual (`docs.php`) is for the people who use
WCC; it describes screens and tasks, not code. This guide describes how the code is built, the rules it follows and
how to prove a change. It is not linked from the application menu.

Everything here describes the code as it is in release OB1.5.0. When this guide and the code disagree, the code is
right and this guide needs fixing.

## WCC in one page

- **Stack.** PHP 8.4 or 8.2 and MariaDB 10.11 or 10.4, served by Apache with `.htaccess` files; the whole suite runs on
  both, with deprecations reported on the newer one (`_audit/rc_server/next_stack_setup.php`). The development box is XAMPP on
  Windows, served at `https://localhost`. There is no framework, router, autoloader, ORM or build step.
- **A URL is a file.** `/_logi/vendors.php` is the file `_logi/vendors.php`. It includes what it needs and prints
  HTML. Only three REST surfaces route by path: `api/v1/` and the PPR and PPCL gateways under `api/ppr/v1/` and
  `api/ppcl/v1/`.
- **One installation per site.** Each site has one database, `workshop_db` by default. Connection settings come
  from the environment variables `WCC_DB_HOST`, `WCC_DB_PORT`, `WCC_DB_NAME`, `WCC_DB_USER` and `WCC_DB_PASS` (see
  `inc/db.php`).
- **Four modules in one shell.** They share one account system, one permission list and one database:

  | Module | What it covers | Pages |
  |---|---|---|
  | CMMS | Maintenance: tickets, work orders, preventive maintenance, assets, inventory, procurement, reports | `_maint _eam _logi _mgmt _rpt _prod _trck` and root pages |
  | PPR | Production performance reporting | `_ppr/` |
  | PPCL | Process parameter checklists | `_ppcl/` |
  | PCM | People & Competence: accounts, roles, skills, certifications, training documents | `_pcm/` |

- **The companion app is separate.** It is an Android app with its own repository. It calls this server through
  `api/companion/*`, the JSON endpoints in `api/` and REST. The `wcc_companion_app/` folder in the webroot is an old
  copy of its source; the server refuses to serve it.

## Files in this guide

| File | Read it when you need to know |
|---|---|
| [structure.md](structure.md) | where things live: folders, modules, `inc/`, `api/`, and what ships |
| [request-lifecycle.md](request-lifecycle.md) | what runs between a request and its response: session, sign-in, gates, errors |
| [csp.md](csp.md) | how to write markup under the strict Content-Security-Policy (no inline handlers, no `style=`) |
| [permissions.md](permissions.md) | the permission list, roles, per-user exceptions, and how to add a permission |
| [i18n.md](i18n.md) | translation helpers, language packs, the glossary and the manual's catalog |
| [design-system.md](design-system.md) | CSS tokens, the page shell, buttons, notices, modals, themes |
| [schema-and-migrations.md](schema-and-migrations.md) | how the schema changes, and how to prove a migration |
| [security.md](security.md) | throttling, the picture passcode, API keys, paired devices, uploads, webroot hardening |
| [quality-gates.md](quality-gates.md) | the regression run, the functional and browser suites, static and taint analysis, bait |
| [offline-entries.md](offline-entries.md) | how actions queued offline by the companion app are taken once |
| [rest-api.md](rest-api.md) | where the REST code lives, and where its integrator documentation is |
| [ai-handoff.md](ai-handoff.md) | the briefing for AI agents (`AGENTS.md`, `_ai_ctxt/`) and how it is kept true |

To read the guide from start to finish, use this order: structure, request-lifecycle, csp, permissions, i18n,
design-system, schema-and-migrations, security, quality-gates. Read the other files when you need them.

## The paths in the examples

The examples in this guide use XAMPP on Windows, started from its default folder. Yours may differ.

| What | Where |
|---|---|
| Webroot | `C:\xampp\htdocs`, served at `https://localhost` (the root `.htaccess` redirects plain HTTP) |
| PHP CLI | `C:\xampp\php\php.exe` (in Git Bash: `/c/xampp/php/php.exe`) |
| Database | `/c/xampp/mysql/bin/mysql.exe -u root workshop_db` |
| PHP error log | `C:\xampp\php\logs\php_error_log` (set in `php.ini`, with `display_errors=Off`) |
| HTTPS setup | `docs/LOCAL_HTTPS_SETUP.md` |
| Fresh install | `schema.sql` + `seed.sql`, then `/install/` (see [schema-and-migrations.md](schema-and-migrations.md)) |

Users never see an error message from PHP. `inc/error.php` turns every notice and warning into an exception and
shows a friendly page. When a page misbehaves, read the PHP error log first. Lines tagged
`[WCC Uncaught Exception]` hold the real message and stack trace.

The tests in `_audit/` are not in the package: they belong to the maintainer of WCC. They sign in with development accounts
that no installation has.

## Rules that are easy to break

1. **A page loads its own dependencies and is gated.** Start the file with `require_once inc/i18n.php` and
   `inc/csp.php`, then `include auth.php`. Call `require_perm('...')` before anything is printed.
2. **No inline JavaScript or CSS.** No `onclick=`, no `style=`, and no `<script>` or `<style>` without the nonce.
   Use `data-cn` with `data-on-*` or `data-css`. See [csp.md](csp.md).
3. **Every change of state is checked on the server.** That means a CSRF token on forms and on fetches that use
   the session cookie, and the permission checked again in the handler. A hidden button is not a control.
4. **Text the user reads comes from a key in `lang/en.json`.** Read it through `__()` or `__e()`. Never hard-code
   English.
5. **A schema change comes with a full set of files.** Write the migration, regenerate `schema.sql` and `seed.sql`,
   and prove both with `verify_migrations` and `verify_fresh_install`.
6. **Ask about permissions, never about levels.** Use `can('key')`. `role_level` is an identifier, not a rank:
   Custom Role (5), Storekeeper (6), Engineer (7) and System Agent (99) all sit above Admin's 4.
7. **Judge a gate by its exit code.** Never pipe a gate's output. `| tail` reports the status of `tail`.
