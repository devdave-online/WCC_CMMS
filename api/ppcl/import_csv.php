<?php
/**
 * CLI / browser one-shot import:
 *   php import_csv.php "C:\GROK\RAW_DATA.csv"
 * Columns: BUILDING, PROJECT, PRODUCT FAMILY, PRODUCT, DESCRIPTION
 * Merges into ppcl_s_* hierarchy (does not wipe lines/records/processes).
 */
// CLI only. Over HTTP this was unauthenticated and took the file path from
// $_GET['file'], so any caller could have it read and import any server-readable
// file. The tool is a CLI one-shot per the docblock above. Audit 2026-09-06.
require_once __DIR__ . '/../../inc/cli_only.php';
require_once __DIR__ . '/db.php';

$path = $argv[1] ?? '';
if ($path === '' || !is_readable($path)) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Usage: php import_csv.php <path-to.csv>\n");
        exit(1);
    }
    ppcl_err('File not readable: ' . $path, 400);
}

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);

    $fh = fopen($path, 'r');
    if (!$fh) {
        throw new RuntimeException('Cannot open CSV');
    }

    // Detect BOM
    $bom = fread($fh, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($fh);
    }

    $header = fgetcsv($fh, null, ',', '"', '');
    if (!$header) {
        throw new RuntimeException('Empty CSV');
    }
    $header = array_map(function ($h) {
        return strtoupper(trim(preg_replace('/\s+/', ' ', $h ?? '')));
    }, $header);

    $col = function (array $map, array $row, array $aliases) {
        foreach ($aliases as $a) {
            if (isset($map[$a]) && isset($row[$map[$a]])) {
                return trim((string)$row[$map[$a]]);
            }
        }
        return '';
    };

    $map = [];
    foreach ($header as $i => $h) {
        $map[$h] = $i;
    }

    $now = date('c');
    $stats = [
        'rows' => 0,
        'skipped' => 0,
        'buildings' => 0,
        'projects' => 0,
        'families' => 0,
        'products' => 0,
        'updated_products' => 0,
    ];

    $seenB = [];
    $seenP = [];
    $seenF = [];
    $seenProd = [];

    $insB = $pdo->prepare('INSERT INTO ppcl_s_buildings (id, name, description, created_at, updated_at)
        VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name), updated_at=VALUES(updated_at)');
    $insProj = $pdo->prepare('INSERT INTO ppcl_s_projects (id, building_id, name, description, created_at, updated_at)
        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name), building_id=VALUES(building_id), updated_at=VALUES(updated_at)');
    $insFam = $pdo->prepare('INSERT INTO ppcl_s_product_families (id, project_id, name, description, created_at, updated_at)
        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name), project_id=VALUES(project_id), updated_at=VALUES(updated_at)');
    $insProd = $pdo->prepare('INSERT INTO ppcl_s_products (id, product_family_id, name, description, created_at, updated_at)
        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name), product_family_id=VALUES(product_family_id), description=VALUES(description), updated_at=VALUES(updated_at)');

    $pdo->beginTransaction();

    while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
        if (count(array_filter($row, fn($v) => trim((string)$v) !== '')) === 0) {
            continue;
        }
        $stats['rows']++;

        $building = $col($map, $row, ['BUILDING']);
        $project = $col($map, $row, ['PROJECT']);
        $family = $col($map, $row, ['PRODUCT FAMILY', 'PRODUCT_FAMILY', 'FAMILY']);
        $product = $col($map, $row, ['PRODUCT']);
        $description = $col($map, $row, ['DESCRIPTION', 'DESC']);

        if ($building === '' || $project === '' || $family === '') {
            $stats['skipped']++;
            continue;
        }

        // Product code may be blank in source rows that only name a family;
        // still create family, and if description exists create a product from it.
        if ($product === '' && $description !== '') {
            $product = $description;
        }
        if ($product === '') {
            // Hierarchy only (building/project/family) — no product code or description
            $product = null;
        }

        $bId = 'b_' . substr(sha1(mb_strtolower($building)), 0, 16);
        $pId = 'p_' . substr(sha1(mb_strtolower($building) . '|' . mb_strtolower($project)), 0, 16);
        $fId = 'f_' . substr(sha1(mb_strtolower($building) . '|' . mb_strtolower($project) . '|' . mb_strtolower($family)), 0, 16);

        if (!isset($seenB[$bId])) {
            $insB->execute([$bId, $building, '', $now, $now]);
            $seenB[$bId] = true;
            $stats['buildings']++;
        }
        if (!isset($seenP[$pId])) {
            $insProj->execute([$pId, $bId, $project, '', $now, $now]);
            $seenP[$pId] = true;
            $stats['projects']++;
        }
        if (!isset($seenF[$fId])) {
            // Store description on family when no distinct product row
            $famDesc = ($product === null && $description !== '') ? $description : '';
            $insFam->execute([$fId, $pId, $family, $famDesc, $now, $now]);
            $seenF[$fId] = true;
            $stats['families']++;
        }

        if ($product !== null) {
            $prId = 'pr_' . substr(sha1(mb_strtolower($building) . '|' . mb_strtolower($project) . '|' . mb_strtolower($family) . '|' . mb_strtolower($product)), 0, 16);
            // Product name = product code (or description fallback); description stored on product
            $existed = isset($seenProd[$prId]);
            $insProd->execute([$prId, $fId, $product, $description, $now, $now]);
            if ($existed) {
                $stats['updated_products']++;
            } else {
                $seenProd[$prId] = true;
                $stats['products']++;
            }
        }
    }

    fclose($fh);
    $pdo->commit();

    $out = [
        'status' => 'success',
        'message' => 'CSV imported into ppcl_s_* hierarchy',
        'file' => $path,
        'stats' => $stats,
        'counts' => [
            'buildings' => (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_buildings')->fetchColumn(),
            'projects' => (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_projects')->fetchColumn(),
            'families' => (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_product_families')->fetchColumn(),
            'products' => (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_products')->fetchColumn(),
        ],
    ];

    if (PHP_SAPI === 'cli') {
        echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    } else {
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    ppcl_err('Import failed: ' . $e->getMessage(), 500);
}
