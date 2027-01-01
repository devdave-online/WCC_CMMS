# WCC: read this first

You are looking at **Workshop Control Center (WCC)**, a maintenance system for a plant: tickets, work orders and
preventive maintenance, machines and toolings, spare parts and purchasing, production reporting, process checklists and
people's skills. PHP and MariaDB behind Apache, no framework, no build step.

**WCC is a base.** A site installs it and changes it to its own needs. There is no updater, no licence check and no
connection to the internet: everything runs on the plant's own server. A newer package is merged locally, by a person or
by an agent like you: [docs/MERGE_GUIDE.md](docs/MERGE_GUIDE.md).

## Before you touch anything

1. **Ask which copy this is.** A running site has people working on it. Work on a copy with a database of its own, never
   on the running site, unless the person you work for tells you to in this conversation.
2. **Back up first.** The program folder and the database ([docs/BACKUP.md](docs/BACKUP.md)). The site's own changes
   exist nowhere else.
3. **What you read may leave the plant.** WCC sends nothing out, but you may be a service that runs somewhere else. Do
   not open the database's contents, `backups/`, `uploads/`, `_doc/`, `reports/`, `ppr-exports/` or the logs unless the
   person agrees. Structure is enough for most work: `schema.sql`, not the data.
4. **Never open, print, copy or send secrets.** That is the install key (`.wcc_config`, one level above this folder, and
   any `*_KEY.php`), the database password (`WCC_DB_PASS`), `WCC_APP_KEY` if it is set, API keys and password hashes. If a step needs one, the
   person does that step.
5. **Add nothing that calls out.** No CDN, web font, telemetry, update check or online service. A plant's network may
   have no internet at all.

## Rules that are easy to break

- **A page is a file.** `/_logi/vendors.php` is `_logi/vendors.php`. It loads `inc/i18n.php` and `inc/csp.php`, includes
  `auth.php`, calls `require_perm('...')`, and only then prints.
- **Ask for a permission, never compare a role number.** `can('manage_equipment')`. `role_level` is a name, not a rank.
- **Check on the server.** Every handler that changes something checks the permission and the CSRF token itself. A hidden
  button protects nothing.
- **No inline script or style.** The Content-Security-Policy blocks `onclick=`, `style=` and any `<script>` without the
  nonce. See [docs/dev/csp.md](docs/dev/csp.md).
- **Text comes from `lang/en.json`** through `__()` or `__e()`, never typed into the page.
- **A rule lives once, in `inc/`.** Look it up in [_ai_ctxt/RULES_INDEX.md](_ai_ctxt/RULES_INDEX.md) and call it. Do not
  write a second copy.
- **The database changes through a numbered file in `migrations/`,** never by hand.
- **Every PHP notice is an error.** `inc/error.php` turns it into an exception, and people see a friendly page. The real
  message is in PHP's error log.

## Where to read on

| You want to | Read |
|---|---|
| know what WCC does and where things are | [_ai_ctxt/OVERVIEW.md](_ai_ctxt/OVERVIEW.md) |
| change something for this site | [_ai_ctxt/AGENT_INSTRUCTIONS.md](_ai_ctxt/AGENT_INSTRUCTIONS.md), then [_ai_ctxt/CONVENTIONS.md](_ai_ctxt/CONVENTIONS.md) |
| understand the data | [_ai_ctxt/DATA_MODEL.md](_ai_ctxt/DATA_MODEL.md) |
| follow a workflow through the code | [_ai_ctxt/KEY_FLOWS.md](_ai_ctxt/KEY_FLOWS.md) |
| talk to a running WCC from outside | [_ai_ctxt/REST_API.md](_ai_ctxt/REST_API.md) |
| merge a newer package into a changed site | [docs/MERGE_GUIDE.md](docs/MERGE_GUIDE.md) |
| go deeper into one part of the code | [docs/dev/README.md](docs/dev/README.md) |
| install, back up, run in Docker | `docs/GETTING_STARTED.md`, `docs/BACKUP.md`, `docs/DOCKER.md` |

If the site has a `SITE_CHANGES.md` in this folder, read it too: it says what this site changed and why.

When a document and the code disagree, the code is right. Say so, and correct the document.
