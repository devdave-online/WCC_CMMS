# Quality gates

A change is done when the gates say so, not when the page looks right. Everything in this file lives under
`_audit/`, which is development-only and never ships.

## Ground rules

- **Exit codes are the contract.** By convention, 0 means pass, 1 means findings, and 2 means the gate could not run
  (a missing prerequisite). Never parse the text.
- **Never pipe a gate.** `php x.php | tail` reports the exit status of `tail`, not of the gate. A failing gate has
  read as a success that way. To keep the output, redirect it to a file and then read `$?`:

  ```bash
  /c/xampp/php/php.exe _audit/run_regression.php > reg.txt 2>&1; echo "exit $?"
  ```

  Write `reg.txt` somewhere outside the webroot.
- **Bait every gate.** A check that has never been seen to fail proves nothing. Plant the defect it looks for,
  require red, remove the defect, require green. Most gates bait themselves on every run (see the table at the end).
  A new gate must do the same, and it should also fail when it checked nothing at all (a vacuity guard).
- **A gate that gives up exits 1 or 2, never `exit("text")`.** In PHP, `exit("text")` prints and exits with status
  **0**, which is a pass. `run_regression.php` scans every `verify_*.php` for that form and fails the run if it
  finds one.
- **Gates write.** The suites create tagged fixtures in the live database and remove them again. Some verifiers
  plant probe files in webroot folders or bait files in `_audit/`. Do not run two suites at once: they share the
  database, the reports and the fixtures.
- **After a change to a permission or a refusal rule, run the whole regression**, not a filtered part. Older tests
  quietly assume the old rule.

## Before you run anything

| Prerequisite | Why |
|---|---|
| Apache serving `https://localhost` / `https://127.0.0.1`, MariaDB running | most gates drive the real application over HTTPS |
| the development accounts, whose password equals the username (`_audit/seed_dev_data.php`) | the suites sign in as `admin`, `operator001` and so on |
| the X-07 companion test dataset **not** loaded: `php _audit/x07_testdata.php --status`, then `--remove` if needed | while it is loaded, `verify_clean` and every suite that ends with it are red on purpose |
| a fresh `_audit/reports/sweep_admin.json`: `php _audit/http_sweep.php --mode=auth --user=admin --pass=admin --label=admin` (`verify_sweep_list` goes red when it misses a shipped page) | `verify_form_csrf`, `verify_rendered_js`, `run_js_lint` and `run_csp` read the page list from it |
| `C:/xampp/_wcc_private/pii_pattern.txt` | the clean gate's identifier pattern, kept outside the webroot |
| `node` on PATH, `mysql.exe` with root and no password | a few verifiers use them |

## The regression run

```bash
php _audit/run_regression.php                  # every verifier
php _audit/run_regression.php --only=lite      # only files whose name contains "lite" (case-insensitive)
php _audit/run_regression.php --timeout=300    # per-verifier limit in seconds (default 240)
```

- It runs every `_audit/verify_*.php` (about 200 at the start of 2027, and the number grows), each as its own PHP process with
  the webroot as working directory. The list is a glob, so a new verifier is picked up by being named
  `verify_*.php`.
- Only the `--name=value` form is read. `--only lite` with a space is ignored, and everything runs.
- A verifier that exceeds the timeout is killed and counted as FAIL. Exit 2 is reported as "could not run" with the
  first line containing `CANNOT`.
- Output:
  - the console summary;
  - `_audit/reports/regression.json`, with the passed count, the failed names and the blocked names;
  - `_audit/reports/regression_out/<name>.txt`, the full output of every verifier that did not pass.

  The `regression_out/` folder is emptied at the start of every run, `--only` runs included.
- The run exits 1 if anything failed, otherwise 2 if anything could not run, otherwise 0.

It does **not** run PHPStan, Psalm, the functional suite, the browser suite, the CSP and accessibility measurements,
ZAP or the load test. Run those separately, as described below. PHPStan and Psalm belong at the end of every phase
of work.

## The functional suite

```bash
php _audit/functional/run_all.php                  # back up, run everything, tear down, gate
php _audit/functional/run_all.php --tier1-only     # pure logic only: no HTTP, no writes
php _audit/functional/run_all.php --no-backup      # skip the backup (faster, less safe)
php _audit/functional/run_all.php --keep           # no teardown, to debug a failure (also skips the clean gate)
php _audit/functional/run_all.php --teardown-only  # replay the journal and exit
```

The suite drives the real workflows over HTTPS against `workshop_db`. A cloned database cannot isolate it, because
`WCC_DB_NAME` redirects only the CLI and Apache always serves `workshop_db`. Safety is therefore procedural:

1. back up the database (`wcc_db_backup('pre_functional_<run>')`);
2. journal every created row as it is created (`_audit/reports/functional_journal.jsonl`), with fixtures tagged
   `FNTEST`;
3. run the workflows;
4. tear down by the journal and per-table high-water marks;
5. run `verify_clean.php`, which must print `VERIFIED CLEAN`.

- **Tier 1** checks pure logic: the purchase-order transition matrix, the KPI model in `inc/kpi.php`, and the shift
  calendar.
- **Tier 2** runs eleven workflows: ticket creation, the ticket lifecycle with stock movement, work orders,
  procurement from request to receipt, auto-reorder, PM recurrence, the workstation lock, display names, inventory
  checks, work-order execution and device pairing.

Each workflow plants baits with `Check::bait`. A run with zero baits, or with a bait that was not caught, fails. The
suite exits 0 or 1, and 2 when the backup, the driver account or the sign-in fails.

**Fixture tags must not prefix each other.** A cleanup that deletes `LIKE 'FNTEST-ATT%'` also deletes another
run's `FNTEST-ATTPDF` rows. Newer verifiers use unique tags (`ZZCA` and so on) that no other tag prefixes.

## The browser suite

```bash
cd _audit/e2e && npx playwright test
```

Use `npx playwright test`; `npm test` is the npm stub and fails. This is Playwright Test on Node, with Chromium only:

- It runs serially (one worker), because the tests write to the live database.
- Its base URL is `https://localhost`, with certificate errors ignored (Playwright's Chromium does not trust the
  local CA).
- `global-setup.js` cleans up earlier runs, records high-water marks and signs in as `admin` through the real form.
  `global-teardown.js` tears down and runs `verify_clean`. Fixtures are tagged `E2EPROBE`.
- Results go to `_audit/reports/e2e_results.json`, and failure traces to `_audit/e2e/.artifacts/`.

Its scope is what only a browser can see: rendering, state filled in by JavaScript, client-side gating. Anything
that can be asserted over HTTP belongs in the functional suite.

## Static analysis (PHPStan)

```bash
php _audit/run_static.php
```

It takes about a minute and runs in three steps:

1. **Bait:** `inc/kpi.php` analysed at level 9 must report errors. Otherwise the analyser itself is broken.
2. **Level 3, no baseline, must be clean** over the whole tree, `_audit` included. This level finds undefined
   variables, wrong argument counts and unknown functions. In WCC every notice becomes a fatal behind the friendly
   error page, so an "only sometimes defined" variable is a live 500.
3. **Level 5 against `_audit/phpstan-baseline.neon`** (234 recorded findings): nothing new.

Reports go to `_audit/reports/phpstan_l3.json` and `phpstan_l5.json`. The phar is `_audit/bin/phpstan.phar`; when
it is missing the gate exits 2. Configuration: `_audit/phpstan-common.neon` (scope and excludes),
`phpstan-l3.neon` and `phpstan.neon`.

One trap: PHPStan's directory scanner reads a call to `__enum(` as the `enum` keyword. Constants declared after such a
call are then filed as class constants. That is why `rbac.php` declares its constants above the function that calls
`__enum()`.

## Taint analysis (Psalm)

```bash
php _audit/run_taint.php --docker --bait --parts=<folder>   # Docker, about half an hour (what the release check runs)
php _audit/run_taint.php --scope-only        # only the scope check, in seconds
php _audit/run_taint.php --docker --bait     # the same without save points: more than a day
```

Psalm follows untrusted input across every include and reports where it reaches HTML, SQL, headers or the shell.

- **Configuration:** `_audit/psalm.xml` (Psalm 5.26.1, pinned for PHP 8.2). The baseline,
  `_audit/psalm-taint-baseline.xml`, holds the accepted findings, each triaged in `_audit/psalm-taint-triage.md`. New findings
  are written to `_audit/reports/psalm_taint_new.json`.
- **Save points (`--parts`):** `_audit/taint_parts.php` saves the result of every file in the folder, so an interrupted run
  goes on where it stopped. It also walks an included file once instead of on every include path when the file only holds
  constants and functions. That is what makes it fast; the proof that it finds the same is in the triage file
  (2027-01-01). The folder must exist and must not be in the webroot.
- **Scope guard:** every shipped `.php` file must lie inside `projectFiles` and outside `ignoreFiles`. It is baited
  by removing `_pcm` from the scope in memory, and it runs on every invocation.
- **Bait (`--bait`):** the run writes `_audit/taint_bait/_taint_gate_bait.php`. Seven flows in it must be reported:
  a raw `$_GET` echo, and `$_GET` passed through `__()`, `__n()`, `__js()` and `__enum()` or used as the key of
  `__n()` and `__js()`. Four must not be: `__e()`, `__jsa()`, and clean `__()` and `__n()`. The file is removed in a
  `finally` block, and at the next start if a run was interrupted.
- **Docker:** Docker Desktop must be running, or the gate exits 2. Do not run it natively: one thread,
  4 GB of memory, and it has crashed.
- **Psalm sees a flow through the i18n helpers only when the calling file `require`s `inc/i18n.php`.** A test file
  without the include reports no flow either way. Do not read that as proof that a sanitiser works.

## The release check

```bash
php _audit/run_release_check.php --list            # the gates, without running them
php _audit/run_release_check.php                   # everything, in order
php _audit/run_release_check.php --only=static,regression
php _audit/run_release_check.php --skip=zap_active,load
```

It runs 24 gates in a fixed order against one identified build. It starts with `build_release.php --zip`, and the
zip's SHA-256 names the package the result belongs to. The order is:

1. the build;
2. the page sweep, so every later gate reads a fresh list of the served pages;
3. PHPStan and Psalm (Docker, baited);
4. JS lint;
5. the CSP inventory, converter and interpolation checks;
6. the i18n include and extractor checks;
7. the runtime escape test;
8. the headers;
9. handler names;
10. the regression;
11. the functional suite;
12. the browser suite;
13. the English and German harvests and the i18n coverage;
14. the CSP runtime for every role;
15. accessibility;
16. ZAP passive and active;
17. load.

Each gate's log goes to `_audit/reports/release_check/<gate>.log` and the summary to
`_audit/reports/release_check.json`. It exits 0 only when every gate passed. `run_gitleaks.php` (run it after every
build) and `run_lint_assets.php` are **not** part of it.

## Other runners

| Command | What it does |
|---|---|
| `php _audit/http_sweep.php --mode=auth --user=U --pass=P --label=L` (or `--mode=anon`) | requests every page by GET and writes `reports/sweep_<label>.json`. Exits 3 when it cannot write the report |
| `php _audit/run_csp.php [--quick] [--user=U] [--roles]` | loads the swept pages in Playwright and counts CSP violations |
| `php _audit/run_a11y.php [--all]` | axe-core: fails on any critical or serious finding |
| `php _audit/run_js_lint.php` | ESLint with the security plugin on the JavaScript as rendered. New DOM sinks are compared per page with `js-sink-baseline.json` |
| `php _audit/run_lint_assets.php` | stylelint on the app's CSS and htmlhint on harvested pages, each judged by its bait |
| `php _audit/run_load.php [--vus=N]` | k6 load test, GET only. Refuses to judge when under 99% of responses were authenticated |
| `php _audit/run_gitleaks.php [staging-dir]` | secret scan of the newest release build, with `gitleaks-wcc.toml` |
| `php _audit/build_release.php [--zip]` | builds the allow-listed package in `C:/xampp/_wcc_release/` |
| `php _audit/verify_clean.php` | no operational rows, no unclassified tables, no real identifiers anywhere: the clean-slate gate |
| `php _audit/zap_passive.php`, `php _audit/zap_active.php` | OWASP ZAP, authenticated; the active scan runs against a clone |

Two of these report a failure with `exit("...")`, which exits **0**: `build_release.php` (when it cannot create the
zip) and `regen_schema.php`. Read their output.

## How the gates bait themselves

| Gate | Its bait |
|---|---|
| `run_regression.php` | a synthetic source for its `exit("text")` scanner, which must be found at the right lines |
| `run_static.php` | `inc/kpi.php` at level 9 must report errors |
| `run_taint.php` | a planted bait file with seven flows to report and four to ignore, plus the scope bait |
| `functional/run_all.php` | `Check::bait` in every workflow. Zero baits fails the run |
| `verify_migrations.php` | a planted duplicate migration must be refused (removed in `finally`) |
| `verify_permission_registries.php` | an inflated fallback must be caught |
| `verify_webroot_folders.php` | a planted probe file in each folder, with a shipped folder as the control |
| `verify_clean.php` | planted identifiers in UTF-8 and UTF-16 files |
| `verify_php84_ready.php` | a planted sample of each thing PHP 8.1 to 8.4 deprecated, and a clean sample of each that must pass |
| `verify_schema_portable.php` | a CHECK on an `ON DELETE SET NULL` and on an `ON UPDATE CASCADE` column in a synthetic table; a planted second writer of `decided_by` |
| `verify_i18n.php`, `verify_i18n_language.php`, `verify_i18n_include.php`, `verify_manual.php` | a synthetic defect of each kind |
| `verify_i18n_answers.php` | a snippet of each kind of hard-coded answer, markup and script, and clean snippets of each that must pass |
| `run_gitleaks.php` | `_audit/gitleaks_bait/`: every WCC rule must fire |
| `run_csp.php`, `run_a11y.php` | a page that must violate, plus a signed-in check |
| `csp/inline_inventory.php`, `csp/handler_interpolation.php` | a fixture with one defect of each kind |

To bait a gate by hand:

1. Plant the defect it claims to catch.
2. Run the gate and require a non-zero exit that names the defect.
3. Remove the defect, and run again to require exit 0.
4. Sweep for leftovers.

Never pipe a baited run. A pipe can kill the process before its `finally` restores the planted file, which leaves
the defect in the tree.
