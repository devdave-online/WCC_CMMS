<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_production_lines');

// Enterprise centralized DB connection (Phase 1 fix)
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

try {
    
    // Group Lines by Workshop
    $stmt = $pdo->query("SELECT w.workshop_id, w.name as workshop_name, w.location, w.status as w_status, w.display_order,
                        l.line_id, l.name as line_name, l.products_built, l.status as l_status, l.sub_segment_id,
                        (SELECT COUNT(*) FROM equipment e WHERE e.line_id = l.line_id) as machine_count
                        FROM workshops w
                        LEFT JOIN production_lines l ON w.workshop_id = l.workshop_id
                        ORDER BY w.display_order ASC, CAST(l.sub_segment_id AS UNSIGNED) ASC, l.line_id ASC");
    $raw_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $workshops = [];
    foreach($raw_data as $row) {
        $wid = $row['workshop_id'];
        if(!isset($workshops[$wid])) {
            $workshops[$wid] = [
                'name' => $row['workshop_name'],
                'location' => $row['location'],
                'status' => $row['w_status'],
                'display_order' => $row['display_order'],
                'lines' => [],
                '_seen' => []
            ];
        }
        if($row['line_id'] && !isset($workshops[$wid]['_seen'][(int)$row['line_id']])) {
            $workshops[$wid]['_seen'][(int)$row['line_id']] = true;
            $workshops[$wid]['lines'][] = [
                'id' => $row['line_id'],
                'name' => $row['line_name'],
                'products' => $row['products_built'],
                'status' => $row['l_status'],
                'machines' => $row['machine_count'],
                'sub' => $row['sub_segment_id']
            ];
        }
    }

    // Fetch detailed equipment list per line (for expandable line accordions)
    $equipmentByLine = [];
    try {
        $eqStmt = $pdo->query("SELECT equip_id, equip_name, category, is_active, oem_brand, line_id 
                               FROM equipment 
                               WHERE line_id IS NOT NULL 
                               ORDER BY equip_name");
        foreach ($eqStmt->fetchAll(PDO::FETCH_ASSOC) as $eq) {
            $lid = $eq['line_id'];
            if (!isset($equipmentByLine[$lid])) $equipmentByLine[$lid] = [];
            $equipmentByLine[$lid][] = $eq;
        }
    } catch (Exception $e) { /* optional */ }

    // Attach equipment lists to lines (no foreach-by-ref — leftover $w/$line
    // references would duplicate the last workshop/line in the view loop below).
    foreach ($workshops as $wid => $wshop) {
        foreach ($wshop['lines'] as $i => $line) {
            $workshops[$wid]['lines'][$i]['equipment'] = $equipmentByLine[$line['id']] ?? [];
        }
    }

    $total_lines = 0;
    foreach ($workshops as $wshop) {
        $total_lines += count($wshop['lines']);
    }

} catch (PDOException $e) { wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */ }
?>
<?php
$page_title = __('lines.title');
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        /* Workshop accordion styling */
        .workshop-accordion {
            border: none;
        }
        .workshop-accordion summary {
            outline: none;
            user-select: none;
        }
        .workshop-accordion summary::-webkit-details-marker,
        .workshop-accordion summary::marker {
            display: none;
        }
        .workshop-accordion[open] summary .row-arrow {
            transform: rotate(90deg);
            color: var(--text-accent);
        }
        .workshop-accordion summary:hover {
            background: var(--input-bg) !important;
        }
        .workshop-accordion summary .row-arrow {
            transition: transform 0.2s ease;
        }

        /* Make sure inner tables and child content look good */
        .workshop-accordion .data-table {
            margin: 0;
            border-top: 1px solid var(--panel-border);
        }
        .line-count-badge {
            font-size: 0.68rem;
            font-weight: 500;
            line-height: 1.2;
            color: #94a3b8;
            background: rgba(148, 163, 184, 0.12);
            border: 1px solid rgba(148, 163, 184, 0.28);
            padding: 2px 8px;
            border-radius: 999px;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .data-table td.line-name-cell {
            max-width: 280px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
    </style>
<?php include __DIR__ . '/../nav.php'; ?>
<?php 
require_once __DIR__ . '/../rbac.php'; 
require_once __DIR__ . '/../inc/demo_mode.php';
wcc_demo_guard_destructive_get();   // public demo: block ?delete_*=… style handlers
?>
    <main class="dashboard-container">
        <div class="page-header">
            <h2>🏭 <?= __e('lines.title') ?></h2>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px; margin-left:auto;">
                <span class="line-count-badge"><?= (int)$total_lines === 1 ? __e('lines.count_one', ['n' => '1']) : __e('lines.count_many', ['n' => (string)(int)$total_lines]) ?></span>
                <?php if (can('view_equipment')): ?><a href="/_eam/plant_map.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="font-weight:600;">🗺️ <?= __e('plant_map.title') ?></a><?php endif; ?>
                <a href="/_prod/lines_matrix.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="font-weight:600;">📊 <?= __e('lines.view_matrix') ?></a>
            </div>
        </div>
        
        <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 20px; color: var(--text-secondary); font-size: 0.9em;">
            <p><?= __e('lines.intro') ?></p>
        </div>

        <!-- Workshop + Line Accordions -->
        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; flex-direction: column; gap: 16px;">
            <?php foreach($workshops as $wid => $w): ?>
                <!-- Workshop header as collapsible (solution for #2) -->
                <details class="workshop-accordion">
                    <summary data-cn="<?= WCC_CN ?>" data-css="list-style: none; cursor: pointer; padding: 16px 20px; background: var(--panel-bg); border: 1px solid var(--panel-border); border-radius: 12px; display: flex; justify-content: space-between; align-items: center;">
                        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px;">
                            <span class="row-arrow" data-cn="<?= WCC_CN ?>" data-css="margin-right: 6px;">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" width="18" height="18"><polyline points="9 18 15 12 9 6"></polyline></svg>
                            </span>
                            <h3 data-cn="<?= WCC_CN ?>" data-css="margin: 0; color: var(--text-accent); font-size: 1.35em; display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                                🏢 <?= htmlspecialchars($w['display_order'] . ' - ' . $w['name']) ?>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.65em; font-weight:500; color:var(--text-secondary);">
                                    <?= htmlspecialchars($w['location'] ?: __('lines.not_specified')) ?>
                                </span>
                            </h3>
                        </div>
                        <span class="line-count-badge">
                            <?= count($w['lines']) == 1 ? __e('lines.count_one', ['n' => (string)count($w['lines'])]) : __e('lines.count_many', ['n' => (string)count($w['lines'])]) ?>
                        </span>
                    </summary>

                    <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 8px; padding: 0 4px;">
                        <?php if(empty($w['lines'])): ?>
                            <div data-cn="<?= WCC_CN ?>" data-css="padding: 12px 16px; color: #94a3b8; font-style: italic; background: rgba(255,255,255,0.02); border-radius: 8px;">
                                <?= __e('lines.no_lines') ?>
                            </div>
                        <?php else: ?>
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th><?= __e('th.line_name') ?></th>
                                        <th><?= __e('th.products_built') ?></th>
                                        <th><?= __e('th.status') ?></th>
                                        <th><?= __e('th.machine_count') ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($w['lines'] as $l): ?>
                                    <!-- Line row as parent (solution for #3) -->
                                    <tr class="parent-row" data-id="line-<?= htmlspecialchars((string)($l['id']), ENT_QUOTES, 'UTF-8') ?>">
                                        <td class="line-name-cell" title="<?= htmlspecialchars((string)$l['name']) ?>" data-cn="<?= WCC_CN ?>" data-css="font-weight: bold; color: var(--text-accent);">
                                            <span class="row-arrow">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                                            </span>
                                            <?= htmlspecialchars((string)$l['name']) ?>
                                        </td>
                                        <td><?= htmlspecialchars($l['products'] ?: __('common.na')) ?></td>
                                        <td>
                                            <span data-cn="<?= WCC_CN ?>" data-css="background: rgba(16, 185, 129, 0.2); color: #10b981; padding: 3px 8px; border-radius: 12px; font-size: 0.8em; font-weight: bold;">
                                                <?= htmlspecialchars(__enum('lines.status', (string)$l['status'])) ?>
                                            </span>
                                        </td>
                                        <td data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; font-size: 1.1em; color: var(--text-accent);">
                                            <?= (int)$l['machines'] ?> <?= __e('lines.units') ?>
                                        </td>
                                    </tr>

                                    <!-- Line details / machines (child) -->
                                    <tr class="child-row" id="line-<?= htmlspecialchars((string)($l['id']), ENT_QUOTES, 'UTF-8') ?>">
                                        <td colspan="4">
                                            <div class="child-content" data-cn="<?= WCC_CN ?>" data-css="margin: 4px 12px 16px; padding: 16px; border-radius: 10px;">
                                                <div data-cn="<?= WCC_CN ?>" data-css="font-weight: 600; margin-bottom: 8px; color: var(--text-accent);">
                                                    <?= __e('lines.machines_on_line', ['n' => (string)count($l['equipment'])]) ?>
                                                </div>
                                                <?php if (!empty($l['equipment'])): ?>
                                                    <div data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 6px 12px; font-size: 0.9em;">
                                                        <?php foreach ($l['equipment'] as $eq): ?>
                                                            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 6px; padding: 4px 8px; background: rgba(255,255,255,0.03); border-radius: 6px;">
                                                                <span data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent);">•</span>
                                                                <strong><?= htmlspecialchars((string)$eq['equip_name']) ?></strong>
                                                                <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; color: var(--text-secondary);">
                                                                    (<?= htmlspecialchars($eq['category'] ?? __('common.na')) ?>)
                                                                </span>
                                                                <span data-cn="<?= WCC_CN ?>" data-css="margin-left: auto; font-size: 0.75em; padding: 1px 6px; border-radius: 8px; background: <?= $eq['is_active'] ? 'rgba(16,185,129,0.15)' : 'rgba(239,68,68,0.15)' ?>; color: <?= $eq['is_active'] ? '#10b981' : '#ef4444' ?>;">
                                                                    <?= $eq['is_active'] ? __e('common.online') : __e('common.offline') ?>
                                                                </span>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <div data-cn="<?= WCC_CN ?>" data-css="color: #94a3b8; font-style: italic; font-size: 0.9em;"><?= __e('lines.no_equipment') ?></div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </details>
            <?php endforeach; ?>
        </div>
    </main>
</body>
</html>


