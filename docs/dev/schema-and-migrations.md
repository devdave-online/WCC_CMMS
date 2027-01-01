# Schema and migrations

The schema changes only through numbered SQL migrations. Every migration comes with a regenerated `schema.sql` and
`seed.sql`, because a fresh install is built from those two files and not from the migrations.

## The database today

On the development box (2027-01-01):

| Fact | Value |
|---|---|
| Server | MariaDB 10.11.19 |
| Database | `workshop_db` (override with `WCC_DB_NAME`) |
| Tables | 116, all InnoDB, all `utf8mb4` |
| Foreign keys | 137 |
| CHECK constraints | 120, among them the `json_valid()` checks MariaDB adds to JSON columns |
| Migrations applied | 104 SQL files, `0001` to `0103` (plus `0007b`), and two data steps |

| Group | Tables |
|---|---|
| Tickets and work | `active_tickets ticket_actions ticket_comments ticket_attachments work_orders wo_attachments work_order_levels pm_schedules pm_overlaps pm_plan_jobs pm_plan_groups pm_plan_group_members pm_plan_closures pm_checklists pm_checklist_items pm_checklist_includes pm_checklist_standards pm_action_codes maintenance_levels` |
| Assets and plant | `equipment equipment_categories equipment_status_history equipment_bom equipment_documents toolings tooling_bom tooling_documents workshops production_lines line_equipment_slots uuid_rules` |
| Stock and purchasing | `inventory_parts inventory_ledger inventory_checks inventory_check_items purchase_orders po_items po_status_logs po_documents currencies exchange_rates departments department_budget_logs vendors_suppliers` |
| Accounts and system | `users role_definitions app_settings audit_log notifications rate_limit schema_migrations client_actions user_devices user_drafts batch_runs analytics_logs donation_prompt_prefs user_registration_config` |
| Time off | `pto_logs pto_requests user_pto_balances user_schedules` |
| People & Competence | 16 tables `pcm_*` |
| PPR | 11 tables `ppr_*` |
| PPCL | 12 tables `ppcl_s_*` |
| Shared module plumbing | `module_api_keys module_sessions module_webhooks module_webhook_deliveries module_attachments` |

`audit_log` is the one audit trail for every module (its `module` column says which). Write to it with
`wcc_audit_log()` from `inc/audit.php`.

When you need a table's exact shape, ask the database (`DESCRIBE table` or `information_schema`), or read
`schema.sql`, which is exact as long as it was regenerated with the last migration.

## No strict mode, so constraints matter

`inc/db.php` pins every connection to `NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION`, the mode WCC is tested
in. Without `STRICT_TRANS_TABLES`:

- a value outside an `ENUM` is stored as `''`, without an error;
- an `INSERT` that leaves out a `NOT NULL` column without a default stores `''` or `0`;
- a value too long for its column is cut to fit, and the statement still reports success.

CHECK constraints close the holes that matter. Examples:

- non-empty states (`chk_users_status`, `chk_work_orders_status`);
- the allowed values of state columns (`chk_client_actions_after`, `chk_ticket_actions_after`, `chk_po_fx_state`);
- arithmetic (`chk_po_items_qty`, `chk_fx_rate`, `chk_currencies_code`);
- no grant to oneself (`chk_pcm_gate_not_self`). Nobody approving their own credential, request or override stays in code, in the one writer of each `decided_by`: a newer MariaDB refuses a CHECK on a column a foreign key's `ON DELETE SET NULL` can change. `_audit/verify_schema_portable.php` reads `schema.sql` and every migration for that.

A refused write is SQLSTATE 23000 with driver code 4025, and `wcc_user_error()` answers it as 422 "Not saved" (see
[request-lifecycle.md](request-lifecycle.md#9-errors-incerrorphp)).

When you add a status or type column, add its CHECK constraint in the same migration, named
`chk_<table>_<what>`. When you write a long value, check that it fits: read it back if it matters.
`_audit/verify_strict_mode.php` keeps the install files importable on a server that does run strict.

## Running migrations

```bash
php migrations/migrate.php            # status: applied and pending
php migrations/migrate.php --dry      # what --apply would run, changing nothing
php migrations/migrate.php --apply    # apply everything pending, in order
php migrations/migrate.php --help
```

- The runner is CLI-only. It reads `migrations/*.sql` sorted by file name and skips every file already recorded in
  `schema_migrations`, which is keyed by **file name**. After the SQL it runs the pending **data steps** (below).
- The version is the part before the first underscore (`0086`, `0007b`). Two files with one version make the runner
  refuse to run anything and name them.
- Each file runs **statement by statement** (`wcc_split_sql_statements()` in `inc/sql_split.php`). The first
  failure stops the batch and prints the statement number and the SQL. MariaDB cannot roll back DDL, so it also says
  how many statements of that file have already been applied.
- The runner records a file only after all its statements have run.

Repair commands:

| Command | When |
|---|---|
| `--mark FILE.sql` | a file stopped half-way and the database already matches its intent. It records the file without running it. Nothing verifies that the database really matches |
| `--rename OLD.sql NEW.sql` | renaming an applied migration. It moves the file and its ledger row together. Renaming the file by hand makes the runner run it again |
| `--adopt` | once, on a site installed from the first OB1.5.0 package (2026-09-19), whose ledger shipped empty. It compares every table and column with the fingerprints in `migrations/baselines/` and records exactly the migrations of the package that matches. A schema that matches none is refused and its differences are listed. Until then `--apply` refuses to run on a database that has tables but an empty ledger |

Take a backup before `--apply`: Admin Panel → Data Administration (`_mgmt/admin_backup.php`), or `mysqldump`.

## Writing a migration

1. **Name it** `NNNN_short_description.sql`, using the next free number. WCC's own numbers stay below 9000; a site's own
   start at `9001_site_...`, so that the two never collide.
2. **Start with a comment** that says what changes and why, as every recent migration does.
3. **Make it re-runnable where the syntax allows.** Use `CREATE TABLE IF NOT EXISTS` and
   `ADD COLUMN IF NOT EXISTS`. MariaDB 10.4 has no `IF NOT EXISTS` for `ADD CONSTRAINT`, so write
   `DROP CONSTRAINT IF EXISTS x` before `ADD CONSTRAINT x` (as `0084_entry_superseded.sql` does). Seed data with
   `INSERT IGNORE` or `ON DUPLICATE KEY UPDATE`.
4. **Grant a new permission to built-in roles** with `JSON_SET` on `role_definitions`, matching the built-in rows
   by level and name (see [permissions.md](permissions.md#adding-a-permission)).
5. **Before adding a foreign key**, look for orphans, and count empty strings as orphans, not only NULLs. Without
   strict mode, `''` was stored wherever a value was left out.
6. **Never edit a migration that has run anywhere.** It will not run again, so the edit changes nothing on existing
   sites and silently diverges from new ones. Write a new migration.
7. **Write MariaDB's SQL.** WCC runs on MariaDB 10.4 or newer only, and MySQL is not supported (for example, MariaDB
   has no `CAST(... AS JSON)`).

A data step that needs PHP, such as the installation key or name matching, is a script with the same number next to
its `.sql` file: `0044_encrypt_lite_2fa_secret.php` and `0048_pcm_experience.php` (each with `--dry` and
`--apply`). `migrate.php --apply` runs every pending data step **after** all pending `.sql` files - schema and code
are then the same version, which is what the step was written against - in its own process with `--apply`, and
records it in the ledger under its own file name when it exits 0. A step that fails stops the run with exit 1 and is
not recorded; the next `--apply` runs it again, so **every data step must be safe to re-run**. `--dry` lists them and
`--mark NAME.php` records one by hand. `regen_schema.php` puts them in `seed.sql`'s ledger, so a fresh install and an
upgrade end with the same ledger. A `.php` with no `.sql` of the same name is never run: `0076_placeholder_preview.php`
is a read-only report. `create_admin.php`, `fix_dept_constraints.php` and `schedule_tables.php` in the same folder are
one-off CLI tools, not migrations.

## `schema.sql` and `seed.sql`

A fresh install is not built by running the migrations. It imports a snapshot:

```bash
php _audit/regen_schema.php     # in the same change as the migration
```

`_audit/regen_schema.php` writes both files from the database on the machine that runs it:

- **`schema.sql`** is `mysqldump --no-data` of `workshop_db`, with the `AUTO_INCREMENT=N` counters stripped (they
  would start a new site's first account at this box's row count).
- **`seed.sql`** holds the configuration a site needs and nothing else:
  - the rows of `role_definitions`, `uuid_rules` (serials reset to 1), `departments` and `maintenance_levels`;
  - `app_settings.installed = 0`, which sends the first visitor to the setup wizard;
  - `ticket_workflow_mode = 3`;
  - **the whole migration ledger**. `schema.sql` already contains the effect of every migration, so a fresh
    install records all of them as done.

Two things to know:

- Whatever those four configuration tables hold on your box becomes the shipped configuration. Check them before
  you regenerate.
- The script refuses to write when the dump fails or has fewer than 50 tables. It refuses with `exit("...")`, which
  exits with status **0**. Read its output: success prints a `schema.sql : N tables ...` line and a `seed.sql : ...`
  line.

## A fresh install

1. Create the database (`utf8mb4`). Import `schema.sql`, then `seed.sql`.
2. Open the site. While `app_settings.installed` is 0, `index.php` and `login.php` send the browser to `/install/`
   (every other page goes to `login.php` first, because nobody is signed in). The wizard creates the first administrator, marks the install done and writes a baseline backup.
   The wizard is open only while no active account holds `manage_users`. The check is a question asked of the
   database on every request, not a flag or a file.
3. On a server without a browser, `php migrations/create_admin.php <username>` creates the first administrator
   instead. It asks for the password on the terminal and refuses if an administrator already exists.
4. A newer version later: back up, then `docs/MERGE_GUIDE.md` when the site changed WCC, or the short way in
   `docs/GETTING_STARTED.md` when it did not. Both end with `php migrations/migrate.php --apply`.

## Proving a migration

Run these after every migration. Read each result by its exit code (0 pass, 1 findings, 2 could not run):

```bash
php migrations/migrate.php                  # nothing pending
php _audit/regen_schema.php                 # read the two summary lines
php _audit/verify_migrations.php            # unique versions, ledger = files, nothing pending; baited with a planted duplicate
php _audit/verify_fresh_install.php         # schema + seed + create_admin into a scratch DB: same tables as live, roles resolve
php _audit/verify_strict_mode.php           # the install files import on a strict server
```

`verify_fresh_install.php` imports the two files into a scratch database (`wcc_fresh_probe`) and requires:

- the same table set as the live database, in both directions;
- seeded roles that resolve to real permission sets;
- a working first administrator;
- readers that work with an empty `app_settings`;
- no operational rows.

It drops the scratch database at the end. Then run the full regression ([quality-gates.md](quality-gates.md)).
For a release, `_audit/rc_server/rc_upgrade_check.php` also upgrades each old package with `migrate.php` and
requires the result to equal a fresh install.
