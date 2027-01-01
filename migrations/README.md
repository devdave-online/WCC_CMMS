# Migrations

    php migrations/migrate.php            # status: applied vs pending
    php migrations/migrate.php --dry      # what would run, changing nothing
    php migrations/migrate.php --apply    # apply everything pending

## The runner keys on FILENAME, not on the number

`schema_migrations` stores the filename of each applied migration, and the runner orders
files by plain byte-wise sort. The version is everything before the first underscore
(`0007`, `0007b`, `0031`).

**1. Versions must be unique — the runner enforces it.** If two files share a version,
`migrate.php` refuses to run anything and names them. This is the Flyway rule ("found more
than one migration with version"), adopted on 2026-09-16 after finding E3: two files were both
numbered `0007`.

**Renaming an applied migration: use `--rename`, never the filesystem.** Because the ledger is
keyed by filename, renaming the file alone makes the runner think it never ran and re-apply it.
`php migrations/migrate.php --rename OLD.sql NEW.sql` moves the file and its ledger row
together (the ledger change rolls back if the file cannot be moved). That is how the duplicate
was repaired: `0007_enhance_users_table.sql` became `0007b_enhance_users_table.sql`, keeping its
original position after `0007_create_skill_automation_config.sql`, and nothing re-ran.
`_audit/verify_migrations.php` asserts all of this and baits the guard with a planted duplicate.

**2. Never edit an applied migration.** It will not re-run, so the edit changes nothing
here and silently diverges from any database built later from the same directory. Write a
new migration instead.

## Data steps: `<name>.php` beside `<name>.sql`

A migration that must change data with the application's own code - encrypting with the install key
(`0044_encrypt_lite_2fa_secret.php`), matching names to accounts (`0048_pcm_experience.php`) - cannot be raw
SQL. It ships as a `.php` with exactly the name of its `.sql`, and takes `--dry` and `--apply`.

`--apply` runs every pending data step **after** all pending `.sql` files, so schema and code are the same version
when it runs, each in its own process with `--apply`. A step that exits 0 is recorded in the ledger under its own
filename; one that fails stops the run with exit 1 and is not recorded, and the next `--apply` runs it again - so
**every data step must be safe to re-run**. `--dry` lists them; `--mark NAME.php` records one by hand.

A `.php` whose name matches no `.sql` (`0076_placeholder_preview.php`) is a tool and is never run.

Until 2026-10-29 `--apply` ran only the `.sql`: a site upgraded from the first package got 0044's and 0048's
columns and never the data they were added for. `_audit/verify_migrations.php` baits the rule with a planted
pair, and `_audit/rc_server/rc_upgrade_check.php` compares the upgraded ledger, steps included, with a fresh
install's.

## Write them idempotent where the syntax allows

MariaDB 10.4 supports `IF NOT EXISTS` on `CREATE TABLE` and on `ADD COLUMN`; use both. It
does not support it on `ADD CONSTRAINT`, so foreign-key migrations such as
`0027_module_foreign_keys.sql` are not re-runnable — which is fine, because the runner will
not re-run them, but it does mean a manual `mysql < ` of that file twice will fail on the
second attempt.

Data seeding should use `INSERT IGNORE` or `ON DUPLICATE KEY UPDATE`, as
`0013_procurement_workflow.sql` does.

## If the ledger is empty but the schema is populated

The first OB1.5.0 package (2026-09-19) shipped its schema with an **empty** `schema_migrations`
table, so on a site installed from it every migration looks pending. **Do not just run them** -
`--apply` refuses there, because re-running DDL against a live schema re-creates objects later
migrations dropped and stops half-way. Back up, then once:

    php migrations/migrate.php --adopt     # recognise the schema, record what it already contains
    php migrations/migrate.php --apply     # then the normal upgrade

`--adopt` compares every table and column with the fingerprints in `migrations/baselines/`
(one per known package, no more and no less) and records exactly that package's migrations.
A schema that matches none is refused with its differences listed - nothing is guessed or
recorded. It was proven against that package in October 2026 (OP-76); the package no longer exists, so its
own check was retired on 2026-12-24. `_audit/rc_server/rc_upgrade_check.php` upgrades each old package that is
still kept to a schema identical to a fresh install.

## Before writing a migration that adds foreign keys

Check the child column for **empty strings**, not just NULLs. MariaDB treats `''` as an
ordinary value that must exist in the parent, and this database has no
`STRICT_TRANS_TABLES`, so an insert that omitted a `NOT NULL` column stored `''` rather
than failing. An orphan check that ignores `''` reports clean and the `ALTER` then fails.
`_audit/fk_candidates.php` counts empties as orphans for exactly this reason.
