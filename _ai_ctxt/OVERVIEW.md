# What WCC is

Workshop Control Center (WCC) runs a plant's maintenance and the work around it. One installation serves one site: one
Apache, one database, the plant's own network. People use it in the browser; technicians can also pair a phone with the
separate Android companion app.

## What it stands for

- **A base, not a finished box.** Sites are encouraged to change the code to their needs. A newer package is merged
  locally. There is no updater.
- **100% local.** Nothing calls out: no licence check, telemetry, CDN or online font. The only outgoing connections are
  ones a site sets up itself, such as webhooks or a network printer.
- **No AI inside.** WCC does not contain a chat or a model. An agent works on the code from outside, or uses the REST API
  with an account of its own.
- **For the shop floor first.** Few clicks, readable at arm's length, dark by default, usable on a phone.
- **All languages are equal.** English is the master text; every other language is complete.

## The modules

| Module | What people do there | Folders |
|---|---|---|
| Maintenance (CMMS) | report and repair faults, work orders, preventive maintenance, machines, toolings, stock, purchasing, reports, administration | `_maint/` `_eam/` `_logi/` `_prod/` `_rpt/` `_trck/` `_mgmt/` and pages in the root |
| Production Performance (PPR) | plan shifts, log the hours of a line, downtime and scrap, shift reports | `_ppr/` |
| Process Parameters (PPCL) | run checklists against limits, sign, get an out-of-limit value approved, keep the records | `_ppcl/` |
| People & Competence (PCM) | accounts, roles, permissions, skills, certificates, training documents, time off | `_pcm/` |
| Boards | shared to-do boards with owners, points and comments | `_boards/` |

All of them share one sign-in, one permission list, one database and one audit log.

## Roles

A role is an editable set of permissions; a person may have exceptions. These ship, and a site renames, changes and adds
roles as it likes, so never rely on a name or a number.

| `role_level` | Role | Typical work |
|---|---|---|
| 1 | Operator | reports faults, runs checklists, logs production |
| 2 | Technician | takes tickets over, does work orders |
| 3 | Supervisor | signs off, plans, watches the figures |
| 4 | Admin | everything |
| 5 | Custom Role | empty, to be filled |
| 6 | Storekeeper | stock, vendors, receiving orders |
| 7 | Engineer | process configurations, approvals |
| 99 | System Agent | an account for a program with an API key; no person can have it |

The permissions are listed in `context.json` and explained in `docs/dev/permissions.md`.

## Where the code is

| Folder | Holds |
|---|---|
| `inc/` | the rules, one file per subject, and the shared page parts. Never requested directly. See `RULES_INDEX.md` |
| `api/*.php` | JSON endpoints for the pages and the phone app; `api/companion/` only for the phone app |
| `api/v1/`, `api/ppr/v1/`, `api/ppcl/v1/` | the REST APIs |
| `lang/` | the texts: `en.json` is the master; `lang/manual/` is the text of the manual |
| `docs/` | the manual's chapters (shown by `docs.php`), the guides for a site, and `docs/dev/` for developers |
| `migrations/` | the numbered database changes and `migrate.php`, which applies them |
| `scripts/` | commands and scheduled jobs |
| `install/` | the setup wizard, open only while there is no administrator |
| `css/` `js/` `img/` `fonts/` | static files, all local |
| `dtms/` `ppr-studio/` `ppcl-studio/` | redirects from old addresses |
| `uploads/` `_doc/` `backups/` `reports/` `ppr-exports/` | the site's own files, not program code |

`docs/dev/structure.md` goes through it folder by folder. It also names `_audit/`, `archive/`, `scratch/` and
`docs/COMPANION_APP_CHANGES.md`: those belong to the maintainer and are not in the package.

## Words

| Word | Means |
|---|---|
| Ticket | a reported fault on one machine, from the report to the sign-off (`active_tickets`) |
| Action | one piece of work on a ticket (`ticket_actions`); repair times come from these |
| Work order | planned work, by hand or from a PM schedule (`work_orders`) |
| PM schedule | "do this checklist on this machine every so many days or cycles" |
| Equipment / tooling | two separate registers with separate permissions: machines, and dies, molds, jigs and gauges |
| Slot | a place on a production line that a machine stands in |
| WorkBlock | a line's production in one shift, hour by hour (PPR) |
| Configuration | the parameters and limits a process checklist is run against (PPCL) |
| PR / PO | a purchase request, and the order it becomes: one row in `purchase_orders` with a status |
| Vault | a setup page where a register is edited |
| Bell | a notification inside WCC |
