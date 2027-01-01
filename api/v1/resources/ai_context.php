<?php
/**
 * The agent briefing (_ai_ctxt/) over REST, for a program that has an account but not the files.
 *
 * Endpoints:
 *   GET /api/v1/ai-context                  -> the list of sections and context.json
 *   GET /api/v1/ai-context?section=OVERVIEW -> one section (markdown)
 *   GET /api/v1/ai-context?live=1           -> also a few counts and sample rows from the database
 */

function handle_ai_context($method, $id, $input) {
    global $pdo;

    if ($method !== 'GET') {
        api_error('Only GET supported for AI context', 405);
    }

    /* OB1.5.0: was deliberately ungated ("public-ish for agents"), which handed any
       authenticated account - including roles holding no permissions at all - the
       installation inventory, table counts and live equipment/ticket samples.
       Every account adheres to its permission settings, no exceptions. */
    require_api_perm('manage_settings');

    $section = $_GET['section'] ?? null;
    $includeLive = isset($_GET['live']) && $_GET['live'] !== '0';

    $root = dirname(dirname(dirname(__DIR__)));
    $ctxtDir = $root . '/_ai_ctxt';

    $jsonFile = $ctxtDir . '/context.json';
    $context = is_file($jsonFile) ? (json_decode((string)file_get_contents($jsonFile), true) ?: []) : [];

    if ($section) {
        /* OB1.5.0: $_GET['section'] was concatenated straight into a path, so
           ?section=../../../Users/.../notes read any .md file the Apache user could
           reach, anywhere on disk. Restrict to a bare name, then confirm the resolved
           path really sits inside _ai_ctxt before opening it. */
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)$section)) {
            api_error('Section not found', 404);
        }
        $base = realpath($ctxtDir);
        $file = $ctxtDir . '/' . $section . '.md';
        if (!file_exists($file)) {
            // Try common names
            $file = $ctxtDir . '/' . strtoupper($section) . '.md';
        }
        $real = realpath($file);
        if ($base === false || $real === false || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
            api_error('Section not found', 404);
        }
        if (!file_exists($file)) {
            api_error('Section not found', 404);
        }
        $content = file_get_contents($file);
        api_response(true, [
            'section' => $section,
            'content' => $content
        ]);
    }

    // The whole briefing: what there is to read, and the facts for a program
    $response = [
        'project' => 'WCC',
        'version' => $context['version'] ?? 'unknown',
        'instructions' => 'Read the section AGENT_INSTRUCTIONS first, then OVERVIEW. For code work, start with AGENTS.md in the program folder.',
        'sections' => []
    ];
    foreach (glob($ctxtDir . '/*.md') ?: [] as $file) {
        $name = basename($file, '.md');
        $response['sections'][$name] = ['path' => '_ai_ctxt/' . $name . '.md', 'size' => filesize($file)];
    }
    if ($context !== []) {
        $response['context_json'] = ['path' => '_ai_ctxt/context.json', 'content' => $context];
    }

    if ($includeLive) {
        $response['live_data'] = get_safe_live_context($pdo);
    }

    api_response(true, $response);
}

function get_safe_live_context($pdo) {
    $live = [];

    // Safe row counts (no sensitive data)
    $tables = [
        'users' => 'SELECT COUNT(*) FROM users',
        'equipment' => 'SELECT COUNT(*) FROM equipment WHERE deleted_at IS NULL',
        'toolings' => 'SELECT COUNT(*) FROM toolings WHERE deleted_at IS NULL',
        'production_lines' => 'SELECT COUNT(*) FROM production_lines',
        'boards' => 'SELECT COUNT(*) FROM boards',
        'active_tickets' => 'SELECT COUNT(*) FROM active_tickets WHERE status IN ("OPEN","PENDING","ESCALATED","HOLD")',
        'work_orders' => 'SELECT COUNT(*) FROM work_orders',
        'inventory_parts' => 'SELECT COUNT(*) FROM inventory_parts',
        'purchase_orders' => 'SELECT COUNT(*) FROM purchase_orders',
    ];

    foreach ($tables as $name => $sql) {
        try {
            $stmt = $pdo->query($sql);
            $live['counts'][$name] = (int)$stmt->fetchColumn();
        } catch (Exception $e) {
            $live['counts'][$name] = 'error';
        }
    }

    // Very safe sample data (limited rows, no passwords, emails masked if needed)
    try {
        $stmt = $pdo->query("SELECT equip_id, equip_name, category, is_active FROM equipment WHERE deleted_at IS NULL ORDER BY equip_id DESC LIMIT 3");
        $live['sample_equipment'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    try {
        $stmt = $pdo->query("SELECT tooling_id, tooling_code, tooling_name, status, category FROM toolings WHERE deleted_at IS NULL ORDER BY tooling_id DESC LIMIT 3");
        $live['sample_toolings'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    try {
        $stmt = $pdo->query("SELECT status, COUNT(*) as count FROM active_tickets GROUP BY status");
        $live['ticket_status_breakdown'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    $live['note'] = 'A few counts and three sample rows; use the resources for more.';

    return $live;
}
