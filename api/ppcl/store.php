<?php
/**
 * PPCL store API - the whole configuration as ONE document, for reading.
 * GET  - full hierarchy + lines + meta + shared drafts (+ ?records=1 the register); ppcl.view. Backups, inspection
 *        and integrations read it (REST v1 GET /api/ppcl/v1/store); unchanged.
 * POST / PUT - 410 Gone since 2026-10-14 (board point OP-22), to everyone, before anything is read or written.
 *
 * The save replaced the WHOLE hierarchy (and settings, shared drafts, and imported browser-held records) with
 * nothing more than ppcl.config.edit: it bypassed ppcl.config.delete, the structure rules of inc/ppcl_structure.php
 * (names, parent types, nothing deleted that a record still names) and the server's judgement of a record. Its only
 * client, the PPCL studio, is retired (ppcl-studio/index.php is a 301 stub). Every write now has its own path,
 * named in the 410 answer: the structure and the lines through api/ppcl/entities.php, records through
 * api/ppcl/records.php, drafts through api/ppcl/drafts.php, parameters / line assignment / templates / settings
 * on the _ppcl/ pages. The writer (ppcl_save_store, ppcl_import_record) is removed, not just unreachable:
 * snapshot C:/xampp/_wcc_snapshots/release_20260927/files/api/ppcl/store.php.before_pst.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../../inc/ppcl_execute.php';   /* ppcl_exe_device_rules(): what registration will require */

if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['POST', 'PUT'], true)) {
    ppcl_store_write_gone();
}

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        // Was unauthenticated: returned the whole hierarchy to any caller. Audit 2026-09-06.
        ppcl_require_perm('ppcl.view');
        $includeRecords = isset($_GET['records']) && $_GET['records'] !== '0';
        $store = ppcl_load_store($pdo, $includeRecords);
        ppcl_ok([
            'store' => $store,
            'serverTime' => date('c'),
            'source' => 'mysql',
        ]);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}

function ppcl_load_store(PDO $pdo, bool $includeRecords): array {
    require_once dirname(__DIR__, 2) . '/inc/module_settings.php';
    $metaRow = wcc_module_settings($pdo, 'ppcl');
    $meta = [
        'currentUser' => $metaRow['app_user'] ?? 'Operator',
        'theme' => $metaRow['theme'] ?? 'light',
        'recordSeq' => (int)($metaRow['record_seq'] ?? 0),
        'retentionYears' => (int)($metaRow['retention_years'] ?? 15),
    ];

    $buildings = array_map(function ($r) {
        return [
            'id' => $r['id'],
            'name' => $r['name'],
            'description' => $r['description'] ?? '',
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }, $pdo->query('SELECT * FROM ppcl_s_buildings ORDER BY name')->fetchAll());

    $projects = array_map(function ($r) {
        return [
            'id' => $r['id'],
            'buildingId' => $r['building_id'],
            'name' => $r['name'],
            'description' => $r['description'] ?? '',
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }, $pdo->query('SELECT * FROM ppcl_s_projects ORDER BY name')->fetchAll());

    $families = array_map(function ($r) {
        return [
            'id' => $r['id'],
            'projectId' => $r['project_id'],
            'name' => $r['name'],
            'description' => $r['description'] ?? '',
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }, $pdo->query('SELECT * FROM ppcl_s_product_families ORDER BY name')->fetchAll());

    $products = array_map(function ($r) {
        return [
            'id' => $r['id'],
            'productFamilyId' => $r['product_family_id'],
            'name' => $r['name'],
            'description' => $r['description'] ?? '',
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }, $pdo->query('SELECT * FROM ppcl_s_products ORDER BY name')->fetchAll());

    $processes = array_map(function ($r) {
        $params = ppcl_jdec($r['parameters_json'], []);
        $sets = ppcl_jdec($r['parameter_sets_json'] ?? null, null);
        return [
            'id' => $r['id'],
            'productId' => $r['product_id'],
            'name' => $r['name'],
            'description' => $r['description'] ?? '',
            'parameters' => $params,
            'parameterSets' => is_array($sets) ? $sets : null,
            'assignedLineIds' => ppcl_jdec($r['assigned_line_ids_json'], []),
            'lineParamOverrides' => ppcl_jdec($r['line_param_overrides_json'], new stdClass()),
            'pinned' => (bool)$r['pinned'],
            'useCount' => (int)$r['use_count'],
            'lastUsedAt' => $r['last_used_at'],
            'revision' => (int)$r['revision'],
            'sourceTemplateId' => $r['source_template_id'] ?? null,
            'sourceTemplateRevision' => isset($r['source_template_revision']) ? (int)$r['source_template_revision'] : null,
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        /* companion CA-65 / CA-66: "shifts" {list, scheduled} and "recordSignature" - added keys, an older phone ignores them */
        ] + ppcl_exe_device_rules($r);
    }, $pdo->query('SELECT * FROM ppcl_s_processes ORDER BY name')->fetchAll());

    // Fix empty object decode for lineParamOverrides
    foreach ($processes as &$p) {
        if (!is_array($p['lineParamOverrides'])) $p['lineParamOverrides'] = [];
    }
    unset($p);

    $templates = [];
    try {
        $templates = array_map(function ($r) {
            $params = ppcl_jdec($r['parameters_json'], []);
            $sets = ppcl_jdec($r['parameter_sets_json'] ?? null, null);
            return [
                'id' => $r['id'],
                'name' => $r['name'],
                'description' => $r['description'] ?? '',
                'category' => $r['category'] ?? '',
                'parameters' => $params,
                'parameterSets' => is_array($sets) ? $sets : null,
                'revision' => max(1, (int)$r['revision']),
                'createdAt' => $r['created_at'],
                'updatedAt' => $r['updated_at'],
            ];
        }, $pdo->query('SELECT * FROM ppcl_s_config_templates ORDER BY name')->fetchAll());
    } catch (Throwable $e) {
        $templates = [];
    }

    $lines = array_map(function ($r) {
        return [
            'id' => $r['id'],
            'name' => $r['name'],
            'code' => $r['code'] ?? '',
            'buildingId' => $r['building_id'],
            'active' => (bool)$r['active'],
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
        ];
    }, $pdo->query('SELECT * FROM ppcl_s_production_lines ORDER BY name')->fetchAll());

    $drafts = [];
    /* shared (studio) drafts only - personal drafts of the rebuilt Execute page (0060) are their owner's */
    foreach ($pdo->query('SELECT * FROM ppcl_s_drafts WHERE user_id IS NULL')->fetchAll() as $r) {
        $drafts[$r['process_id']] = ppcl_jdec($r['payload_json'], []);
    }

    $records = [];
    if ($includeRecords) {
        $stmt = $pdo->query('SELECT payload_json FROM ppcl_s_records ORDER BY created_at DESC, record_number DESC LIMIT 5000');
        foreach ($stmt->fetchAll() as $r) {
            $rec = ppcl_jdec($r['payload_json'], null);
            if (is_array($rec)) $records[] = $rec;
        }
    }

    return [
        'version' => 2,
        'meta' => $meta,
        'buildings' => $buildings,
        'projects' => $projects,
        'productFamilies' => $families,
        'products' => $products,
        'processes' => $processes,
        'configTemplates' => $templates,
        'productionLines' => $lines,
        'records' => $records,
        'drafts' => $drafts,
    ];
}

/**
 * The answer to a whole-configuration write: 410 Gone, naming what replaced it. Nothing is read or written - no
 * database connection, no session - so the answer is the same for every caller and a refused write cannot change
 * anything. The server log gets one line, so a forgotten client still posting here can be found.
 */
function ppcl_store_write_gone(): never {
    /* no inc/ratelimit.php here: it opens the database on include, so with the database down the 410 became a 500 (OP-54).
       REMOTE_ADDR is enough for a log line; a v1 call arrives from loopback and names its client in a header. */
    $from = (string)($_SERVER['REMOTE_ADDR'] ?? '?') . (isset($_SERVER['HTTP_X_WCC_GATEWAY_CLIENT']) ? ' via the v1 gateway for ' . substr((string)$_SERVER['HTTP_X_WCC_GATEWAY_CLIENT'], 0, 45) : '');
    error_log('[WCC ppcl] retired store write refused (410): ' . ($_SERVER['REQUEST_METHOD'] ?? '') . ' from ' . $from);
    ppcl_err('Gone: the whole-configuration save (POST/PUT /api/ppcl/store.php, PUT/POST/PATCH /api/ppcl/v1/store) was retired on 2026-10-14 and nothing was changed. '
        . 'Write one item at a time: buildings, projects, families, products, configurations and production lines through /api/ppcl/entities.php '
        . '(REST v1: /api/ppcl/v1/entities or /buildings, /projects, /families, /products, /processes, /lines); records through /api/ppcl/records.php '
        . '(REST v1: /api/ppcl/v1/records). GET still returns the whole configuration.', 410, [
        'replacements' => [
            'structure'  => ['/api/ppcl/entities.php', '/api/ppcl/v1/entities', '/api/ppcl/v1/{buildings|projects|families|products|processes|lines}'],
            'records'    => ['/api/ppcl/records.php', '/api/ppcl/v1/records'],
            'drafts'     => ['/api/ppcl/drafts.php', '/api/ppcl/v1/drafts'],
            'parameters' => ['/_ppcl/configuration.php'],
            'templates'  => ['/_ppcl/templates.php'],
            'settings'   => ['/_ppcl/settings.php'],
        ],
        'read' => ['/api/ppcl/store.php', '/api/ppcl/v1/store'],
    ]);
}
