<?php
/**
 * WCC CMMS - Migration Runner (Phase 5)
 *
 * Simple, safe, versioned SQL migrations using a tracking table.
 *
 * Usage:
 *   php migrations/migrate.php                 # list status (applied vs pending)
 *   php migrations/migrate.php --dry           # show what would be applied (no changes)
 *   php migrations/migrate.php --apply         # apply all pending migrations
 *   php migrations/migrate.php --adopt         # once, on a site installed before the ledger existed (OP-76)
 *
 * Features:
 * - Uses centralized get_wcc_db_connection() from inc/db.php
 * - Ensures schema_migrations tracking table exists (bootstrap)
 * - Applies .sql files in lexical order (0001_..., 0002_...)
 * - Then runs each pending data step: <name>.php beside <name>.sql (see "DATA STEPS" below)
 * - Records each successful filename + timestamp
 * - Idempotent: skips already-applied files
 * - --dry mode for safety preview
 *
 * Safety notes:
 * - Migrations should be idempotent where possible (IF NOT EXISTS, etc.)
 * - Always backup DB before running on important data.
 * - DDL statements (ALTER/CREATE) in MySQL often auto-commit.
 * - Run with --dry first.
 */

// Defense-in-depth: never run over HTTP even if .htaccess is misconfigured.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: migrations/migrate.php is CLI only.\n");
}

require_once __DIR__ . '/../inc/db.php';

$pdo = get_wcc_db_connection();

$dryRun   = in_array('--dry', $argv ?? [], true);
$renameAt = array_search('--rename', $argv ?? [], true);
$markAt   = array_search('--mark', $argv ?? [], true);
$doApply  = in_array('--apply', $argv ?? [], true);
$doAdopt  = in_array('--adopt', $argv ?? [], true);
$showHelp = in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true);

if ($showHelp) {
    echo "WCC CMMS Migration Runner\n\n";
    echo "Commands:\n";
    echo "  php migrations/migrate.php           List applied / pending\n";
    echo "  php migrations/migrate.php --dry     Preview pending (no execution)\n";
    echo "  php migrations/migrate.php --apply   Apply all pending migrations\n";
    echo "  php migrations/migrate.php --adopt   Once, on a site installed before the ledger existed (the first\n";
    echo "                                       OB1.5.0 package, 2026-09-19): recognise its schema and record\n";
    echo "                                       the migrations it already contains, then run --apply\n";
    echo "  php migrations/migrate.php --mark FILE.sql\n";
    echo "                                       Record a migration as applied WITHOUT running it\n";
    echo "                                       (repair: the database already matches its intent)\n";
    echo "  php migrations/migrate.php --rename OLD.sql NEW.sql\n";
    echo "                                       Rename an APPLIED migration file and its ledger row\n";
    echo "                                       together, so it is not re-run (a 'repair').\n\n";
    echo "Migrations are discovered from *.sql files sorted lexicographically. A <name>.php beside\n";
    echo "<name>.sql is that migration's data step: --apply runs it after every pending .sql.\n";
    exit(0);
}

echo "WCC CMMS Migration Runner\n";
echo "Date: " . date('Y-m-d H:i:s') . "\n";
echo "Mode: " . ($dryRun ? 'DRY RUN (preview only)' : ($doApply ? 'APPLY PENDING' : 'STATUS (list only)')) . "\n\n";

// ------------------------------------------------------------------
// 1. Bootstrap: Ensure tracking table exists (so we can apply 0001)
//    This is the only inline DDL; everything else comes from .sql files.
// ------------------------------------------------------------------
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `id`          INT(11)      NOT NULL AUTO_INCREMENT,
            `filename`    VARCHAR(255) NOT NULL,
            `applied_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unique_filename` (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
} catch (PDOException $e) {
    echo "ERROR: Failed to ensure schema_migrations table: " . $e->getMessage() . "\n";
    exit(1);
}

// ------------------------------------------------------------------
// 2. Discover all .sql migrations (sorted)
// ------------------------------------------------------------------
$migrationsDir = __DIR__;

/*
 * --rename OLD NEW: rename an applied migration without re-running it.
 *
 * The ledger is keyed by FILENAME, so renaming the file alone makes the runner believe it has
 * never run and execute it again. This moves both halves in one step: the ledger row inside a
 * transaction, then the file; if the file cannot be moved the ledger change is rolled back.
 * Added 2026-09-16 to repair the duplicate 0007 (finding E3).
 */
/*
 * --mark FILE: record a migration as applied without executing it.
 *
 * The repair for a half-applied file. MySQL cannot roll back DDL, so when a migration stops
 * partway the database can already match the file's intent while the ledger still calls it
 * pending - and re-running would fail on the half that already happened. Marking it is how
 * you close that gap deliberately, in one visible step that says what it is.
 *
 * It prints the file so the operator confirms they are marking what they think they are.
 */
if ($markAt !== false) {
    $file = basename((string)($argv[$markAt + 1] ?? ''));
    /* a data step (<name>.php beside <name>.sql) can be marked too; any other .php is a tool, not a migration */
    $isStep = str_ends_with($file, '.php') && is_file(__DIR__ . '/' . substr($file, 0, -4) . '.sql');
    if ($file === '' || (!str_ends_with($file, '.sql') && !$isStep)) {
        echo "usage: php migrations/migrate.php --mark FILE.sql   (or a data step, FILE.php beside FILE.sql)\n";
        exit(2);
    }
    if (!is_file(__DIR__ . '/' . $file)) { echo "ERROR: $file does not exist.\n"; exit(1); }
    $st = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE filename = ?');
    $st->execute([$file]);
    if ((int)$st->fetchColumn() > 0) {
        echo "$file is already recorded as applied. Nothing to do.\n";
        exit(0);
    }
    $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (?)')->execute([$file]);
    echo "Marked $file as applied WITHOUT running it.\n";
    echo "The database is now assumed to match that file. If it does not, fix it by hand -\n";
    echo "nothing here verified it.\n";
    exit(0);
}

if ($renameAt !== false) {
    $old = basename((string)($argv[$renameAt + 1] ?? ''));
    $new = basename((string)($argv[$renameAt + 2] ?? ''));
    if ($old === '' || $new === '' || !str_ends_with($old, '.sql') || !str_ends_with($new, '.sql')) {
        echo "usage: php migrations/migrate.php --rename OLD.sql NEW.sql\n";
        exit(2);
    }
    if (!is_file($migrationsDir . '/' . $old)) { echo "ERROR: $old does not exist.\n"; exit(1); }
    if (file_exists($migrationsDir . '/' . $new)) { echo "ERROR: $new already exists.\n"; exit(1); }
    $pdo->beginTransaction();
    $st = $pdo->prepare('UPDATE schema_migrations SET filename = ? WHERE filename = ?');
    $st->execute([$new, $old]);
    $wasApplied = $st->rowCount() === 1;
    if (!rename($migrationsDir . '/' . $old, $migrationsDir . '/' . $new)) {
        $pdo->rollBack();
        echo "ERROR: could not rename the file; ledger left unchanged.\n";
        exit(1);
    }
    $pdo->commit();
    echo "Renamed $old -> $new" . ($wasApplied ? " (ledger row moved with it)" : " (it was not applied yet)") . "\n";
    exit(0);
}

$allFiles = glob($migrationsDir . '/*.sql');
sort($allFiles);

/*
 * Versions must be unique. The version is everything before the first underscore
 * ("0007", "0007b"). Two files sharing one is refused outright, before anything runs:
 * lexicographic order silently decides which executes first, and a later rename of either
 * file would make the runner re-apply it. Found as E3 (two files both numbered 0007);
 * guarded 2026-09-16. Mirrors Flyway's "Found more than one migration with version".
 */
$versions = [];
foreach ($allFiles as $f) {
    $v = strtok(basename($f), '_');
    $versions[$v][] = basename($f);
}
$dupes = array_filter($versions, static fn($names) => count($names) > 1);
if ($dupes) {
    echo "REFUSING TO RUN: migration versions must be unique.\n";
    foreach ($dupes as $v => $names) {
        echo "  version $v is used by: " . implode(', ', $names) . "\n";
    }
    echo "Rename one with --rename (it moves the ledger row too), e.g. 0007_x.sql -> 0007b_x.sql.\n";
    exit(1);
}

if (empty($allFiles)) {
    echo "No .sql migration files found in migrations/.\n";
    exit(0);
}

/*
 * DATA STEPS. A migration that must change data with the application's own code - encrypting with the install
 * key (0044), matching names to accounts (0048) - cannot be raw SQL, so it ships as <name>.php beside <name>.sql.
 * --apply used to run only the .sql: an upgraded site got the new columns and never the data they were added for,
 * and nothing told the operator to run the .php (found 2026-10-29, writing the manual's upgrade steps).
 *
 * A data step runs once every pending .sql has applied - schema and code are then the same version, which is what
 * the step was written against - in its own process with --apply, and is recorded in the ledger under its own
 * filename when it exits 0. A .php with no .sql of the same name (0076_placeholder_preview.php) is a tool and is
 * never run. Every data step must be safe to re-run: one that failed is simply run again by the next --apply.
 */
$dataSteps = [];
foreach ($allFiles as $f) {
    $step = substr($f, 0, -4) . '.php';
    if (is_file($step)) { $dataSteps[] = $step; }
}

// ------------------------------------------------------------------
// 3. Load already-applied filenames
// ------------------------------------------------------------------
$applied = [];
try {
    $stmt = $pdo->query("SELECT filename FROM schema_migrations ORDER BY filename");
    $applied = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    echo "ERROR: Could not read schema_migrations: " . $e->getMessage() . "\n";
    exit(1);
}

$appliedSet = array_flip($applied);

/*
 * OP-76 (David 2026-10-22): an install from before the ledger. The first OB1.5.0 package (2026-09-19) shipped its
 * schema with an EMPTY schema_migrations table, so on such a site every file looks pending - and --apply would re-run
 * 0001-0010 against a live schema (0007/0007b re-create objects later migrations dropped, 0013 resets a role) and stop
 * at 0011. --adopt recognises the schema against a known package's fingerprint (migrations/baselines/*.json: every
 * table and every column, no more, no less) and records exactly that package's migrations, nothing else; a schema that
 * matches no fingerprint is refused with its differences, never guessed. Until then --apply refuses to run there.
 */
$hasData = (bool)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'")->fetchColumn();
if ($doAdopt) {
    if ($applied !== []) {
        echo "Nothing to adopt: the ledger already records " . count($applied) . " migration(s).\n";
        exit(0);
    }
    $live = [];
    $q = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> 'schema_migrations'");
    foreach ($q->fetchAll(PDO::FETCH_NUM) as [$t, $c]) { $live[$t . '.' . $c] = true; }
    $best = null;
    foreach (glob(__DIR__ . '/baselines/*.json') ?: [] as $bf) {
        $b = json_decode((string)file_get_contents($bf), true);
        if (!is_array($b) || !is_array($b['tables'] ?? null) || !is_array($b['files'] ?? null)) { continue; }
        $want = [];
        foreach ($b['tables'] as $t => $cols) { foreach ((array)$cols as $c) { $want[$t . '.' . $c] = true; } }
        $missing = array_keys(array_diff_key($want, $live));
        $extra = array_keys(array_diff_key($live, $want));
        if ($missing === [] && $extra === []) {
            $absentFiles = array_values(array_diff($b['files'], array_map('basename', $allFiles)));
            if ($absentFiles !== []) {
                echo "REFUSING: the schema matches " . $b['package'] . ", but these of its migrations are not in this package: "
                    . implode(', ', $absentFiles) . "\n";
                exit(1);
            }
            $ins = $pdo->prepare('INSERT IGNORE INTO schema_migrations (filename) VALUES (?)');
            foreach ($b['files'] as $file) { $ins->execute([$file]); }
            echo "Adopted: the schema is " . $b['package'] . " (" . count($want) . " columns in " . count($b['tables']) . " tables match).\n";
            echo "Recorded its " . count($b['files']) . " migrations as applied. Now run:  php migrations/migrate.php --apply\n";
            exit(0);
        }
        $score = count($missing) + count($extra);
        if ($best === null || $score < $best['score']) {
            $best = ['score' => $score, 'package' => (string)$b['package'], 'missing' => $missing, 'extra' => $extra];
        }
    }
    echo "REFUSING: this schema matches no known package, so nothing is recorded.\n";
    if ($best !== null) {
        echo "Closest: " . $best['package'] . " - missing " . count($best['missing']) . ", extra " . count($best['extra']) . "\n";
        foreach (array_slice($best['missing'], 0, 10) as $m) { echo "  missing: $m\n"; }
        foreach (array_slice($best['extra'], 0, 10) as $x) { echo "  extra:   $x\n"; }
    }
    exit(1);
}
if ($applied === [] && $hasData && ($doApply || $dryRun)) {
    echo "REFUSING TO RUN: this database has tables but an empty migration ledger - an install from before the ledger\n";
    echo "(the first OB1.5.0 package). Running every migration against it would re-create dropped objects and stop\n";
    echo "half-way. Back up, then run once:  php migrations/migrate.php --adopt   and then --apply.\n";
    exit(1);
}

// ------------------------------------------------------------------
// 4. Compute pending
// ------------------------------------------------------------------
$pending = [];
foreach ($allFiles as $file) {
    $basename = basename($file);
    if (!isset($appliedSet[$basename])) {
        $pending[] = ['path' => $file, 'name' => $basename];
    }
}
$pendingSteps = [];
foreach ($dataSteps as $file) {
    if (!isset($appliedSet[basename($file)])) {
        $pendingSteps[] = ['path' => $file, 'name' => basename($file)];
    }
}

// ------------------------------------------------------------------
// 5. Report status
// ------------------------------------------------------------------
echo "Total migrations found: " . count($allFiles) . " (+ " . count($dataSteps) . " data step" . (count($dataSteps) === 1 ? '' : 's') . ")\n";
echo "Already applied:        " . count($applied) . "\n";
echo "Pending:                " . (count($pending) + count($pendingSteps)) . "\n\n";

echo "=== APPLIED ===\n";
if (empty($applied)) {
    echo "  (none)\n";
} else {
    foreach ($applied as $f) {
        echo "  ✓ $f\n";
    }
}
echo "\n";

echo "=== PENDING ===\n";
if (empty($pending) && empty($pendingSteps)) {
    echo "  (none - schema is up to date)\n\n";
} else {
    foreach ($pending as $p) {
        echo "  → " . $p['name'] . "\n";
    }
    foreach ($pendingSteps as $s) {
        echo "  → " . $s['name'] . "  (data step, runs after the SQL)\n";
    }
    echo "\n";
}

if (!$doApply && !$dryRun) {
    echo "Tip: Use --dry to preview or --apply to execute pending migrations.\n";
    echo "     Always review the .sql files first.\n\n";
    exit(0);
}

require_once dirname(__DIR__) . '/inc/sql_split.php';   /* wcc_split_sql_statements() */

// ------------------------------------------------------------------
// 6. Apply (or dry-run) pending migrations
// ------------------------------------------------------------------
if (empty($pending) && empty($pendingSteps)) {
    echo "Nothing to apply.\n";
    exit(0);
}

if ($dryRun) {
    echo "DRY RUN: The following would be executed:\n\n";
    foreach ($pending as $p) {
        echo "  [DRY] Would apply: " . $p['name'] . "\n";
    }
    foreach ($pendingSteps as $s) {
        echo "  [DRY] Would run data step: " . $s['name'] . " --apply   (its own preview: php migrations/" . $s['name'] . " --dry)\n";
    }
    echo "\nNo changes were made.\n";
    exit(0);
}

// Real apply mode
echo "APPLYING PENDING MIGRATIONS...\n\n";

$successCount = 0;
$failCount = 0;

foreach ($pending as $p) {
    $name = $p['name'];
    $path = $p['path'];
    $sql = file_get_contents($path);

    if ($sql === false) {
        echo "  ✗ ERROR reading $name\n";
        $failCount++;
        continue;
    }

    echo "  → Applying $name ... ";

    /*
     * Run the file STATEMENT BY STATEMENT.
     *
     * It used to be one $pdo->exec($sql) for the whole file, which looks equivalent and is
     * not: MySQL runs every statement in the string, but PDO surfaces only the first error,
     * so a file that failed halfway reported a bare "FAILED" while its earlier statements
     * had already been applied. That happened for real on 2026-09-16 with 0037 - the tables
     * were created and the old ones dropped, the ledger recorded nothing, and re-running
     * failed on a source table the first run had already removed.
     *
     * MySQL cannot roll back DDL, so a partial application cannot be undone here. What CAN be
     * done is to say exactly where it stopped and what has already run, which is what turns an
     * hour of confused archaeology into a two-line repair.
     */
    $statements = wcc_split_sql_statements($sql);
    $ran = 0;
    try {
        foreach ($statements as $stmt) {
            /* query() + closeCursor(), not exec(): a statement that returns rows (a SELECT) left its result open
               under exec(), and the next statement - or the ledger INSERT, reported as "statement 2 of 1" - failed
               with "unbuffered queries are active" (found 2026-10-29 by the data-step bait) */
            $res = $pdo->query($stmt);
            if ($res instanceof PDOStatement) { $res->closeCursor(); }
            $ran++;
        }

        // Record as applied (idempotent via UNIQUE)
        $ins = $pdo->prepare("INSERT IGNORE INTO schema_migrations (filename) VALUES (?)");
        $ins->execute([$name]);

        echo "OK (" . count($statements) . " statement" . (count($statements) === 1 ? '' : 's') . ")\n";
        $successCount++;
    } catch (PDOException $e) {
        echo "FAILED at statement " . ($ran + 1) . " of " . count($statements) . "\n";
        echo "    Error: " . $e->getMessage() . "\n";
        /* show the SQL, not the file's comment header - the header is attached to the first
           statement and would otherwise be the only thing an operator sees */
        $shown = preg_replace('#(--|\#)[^\n]*\n|/\*.*?\*/#s', '', $statements[$ran] ?? '');
        echo "    Statement: " . preg_replace('/\s+/', ' ', trim(substr((string)$shown, 0, 200))) . "\n";
        if ($ran > 0) {
            echo "    NOTE: the first $ran statement(s) in this file HAVE been applied and cannot\n";
            echo "          be rolled back (MySQL DDL). Fix the file so the remainder is safe to\n";
            echo "          re-run, or, if the database already matches the file's intent, record\n";
            echo "          it with:  php migrations/migrate.php --mark $name\n";
        }
        $failCount++;
        // Stop the batch: later migrations may depend on this one.
        break;
    }
}

/* the data steps, once all the SQL is in (see DATA STEPS above); never after a failed .sql */
if ($failCount === 0) {
    foreach ($pendingSteps as $s) {
        echo "  → Running data step " . $s['name'] . " ...\n";
        /* ['redirect', 1] sends the step's errors into the same pipe as its output (PHP 7.4+); PHPStan's stub predates it */
        // @phpstan-ignore-next-line
        $proc = proc_open([PHP_BINARY, $s['path'], '--apply'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($proc)) {
            echo "    ✗ FAILED: could not start it.\n";
            $failCount++;
            break;
        }
        fclose($pipes[0]);
        while (($line = fgets($pipes[1])) !== false) {
            echo '      ' . rtrim($line, "\r\n") . "\n";
        }
        fclose($pipes[1]);
        $code = proc_close($proc);
        if ($code !== 0) {
            echo "    ✗ FAILED (exit $code). The SQL migrations above ARE applied; this step is not recorded.\n";
            echo "      Fix what it reports, then run --apply again - a data step is safe to re-run.\n";
            $failCount++;
            break;
        }
        $pdo->prepare("INSERT IGNORE INTO schema_migrations (filename) VALUES (?)")->execute([$s['name']]);
        echo "    ✓ " . $s['name'] . " OK\n";
        $successCount++;
    }
}

echo "\n";
echo "Summary: $successCount succeeded, $failCount failed.\n";

if ($failCount > 0) {
    echo "Some migrations failed. Review errors above and the .sql files.\n";
    exit(1);
}

echo "All pending migrations applied successfully.\n";
echo "Run again to confirm status.\n";
