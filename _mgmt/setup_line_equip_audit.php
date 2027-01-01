<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_production_lines');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/line_slots.php';
$pdo = get_wcc_db_connection();

/* DR-06 (Q5/Q6, David 2026-10-22: "Sync once + Sync now button"): the page syncs the line slots with the vault - a
   preview first (what each machine would take, counted), then the sync itself, one transaction, audited. The public demo
   may look, not write. */
wcc_demo_guard_post(['sync_apply' => 'Syncing line slots with the vault']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $in = json_decode((string)file_get_contents('php://input'), true);
    $in = is_array($in) ? $in : [];
    if (!wcc_csrf_valid(is_string($in['csrf'] ?? null) ? $in['csrf'] : null)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => __('batch.err.csrf')]);
        exit;
    }
    $action = (string)($in['action'] ?? '');
    if ($action === 'sync_preview') {
        $p = wcc_slot_sync_preview($pdo, 200);
        $what = ['placeholder' => __('mgmt.setup_line_equip_audit.sync_do_placeholder'), 'type' => __('mgmt.setup_line_equip_audit.sync_do_type'),
                 'empty' => __('mgmt.setup_line_equip_audit.sync_do_empty'), 'new' => __('mgmt.setup_line_equip_audit.sync_do_new'),
                 'free' => __('mgmt.setup_line_equip_audit.sync_do_free')];
        $lines = [];
        if ($p['total'] > 0) {
            $lines[] = __n('mgmt.setup_line_equip_audit.sync_head', $p['total'], ['n' => $p['total']]);
            foreach (['placeholder', 'type', 'empty', 'new'] as $k) {
                if ($p['by_kind'][$k] > 0) { $lines[] = $what[$k] . ': ' . $p['by_kind'][$k]; }
            }
            if ($p['moved'] > 0) { $lines[] = __n('mgmt.setup_line_equip_audit.sync_moved', $p['moved'], ['n' => $p['moved']]); }
        }
        if ($p['retired'] > 0) { $lines[] = __n('mgmt.setup_line_equip_audit.sync_retired', $p['retired'], ['n' => $p['retired']]); }
        $sample = array_map(static fn($s) => ['machine' => (string)$s['equip_name'], 'line' => (string)($s['line_name'] ?? ''),
                                              'slot' => (string)$s['slot_name'], 'what' => $what[$s['do']] ?? (string)$s['do']], $p['sample']);
        echo json_encode(['ok' => true, 'todo' => $p['total'] + $p['retired'], 'lines' => $lines, 'sample' => $sample,
                          'more' => max(0, $p['total'] + $p['retired'] - count($sample)),
                          'nothing' => __('mgmt.setup_line_equip_audit.sync_nothing')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'sync_apply') {
        $r = wcc_slot_sync_apply($pdo, ' (audit page)');
        if (!$r['ok']) {
            http_response_code($r['error'] === 'busy' ? 409 : 500);
            echo json_encode(['ok' => false, 'message' => __($r['error'] === 'busy' ? 'mgmt.setup_line_equip_audit.sync_busy' : 'mgmt.setup_line_equip_audit.sync_failed')]);
            exit;
        }
        echo json_encode(['ok' => true, 'message' => __('mgmt.setup_line_equip_audit.sync_done', ['assigned' => $r['assigned'], 'freed' => $r['freed']])]);
        exit;
    }
    http_response_code(400);
    echo json_encode(['ok' => false]);
    exit;
}

$line_rows = $pdo->query("
    SELECT l.line_id, l.name AS line_name, l.sub_segment_id, l.workshop_id, l.status AS line_status,
           w.display_order, w.name AS workshop_name, w.location
    FROM production_lines l
    LEFT JOIN workshops w ON w.workshop_id = l.workshop_id
    ORDER BY w.display_order ASC, CAST(l.sub_segment_id AS UNSIGNED) ASC, l.line_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$slot_rows = $pdo->query("
    SELECT s.slot_id, s.line_id, s.slot_name, s.equipment_type, s.display_order, s.allocated_equip_id,
           e.equip_id, e.equip_name, e.asset_uuid, e.category, e.equipment_type AS equip_type,
           e.is_active, e.deleted_at, e.is_placeholder
    FROM line_equipment_slots s
    LEFT JOIN equipment e ON e.equip_id = s.allocated_equip_id
    ORDER BY s.display_order ASC, s.slot_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$unalloc_rows = $pdo->query("
    SELECT e.equip_id, e.equip_name, e.asset_uuid, e.equipment_type, e.category, e.criticality,
           e.is_active, e.deleted_at, e.workshop_id, e.line_id, e.oem_brand, e.oem_model,
           w.display_order, w.name AS workshop_name,
           l.name AS stamped_line_name, l.sub_segment_id
    FROM equipment e
    LEFT JOIN line_equipment_slots s ON s.allocated_equip_id = e.equip_id
    LEFT JOIN workshops w ON w.workshop_id = e.workshop_id
    LEFT JOIN production_lines l ON l.line_id = e.line_id
    WHERE s.slot_id IS NULL
      AND e.is_placeholder = 0   /* DR-06 / A18: the flag */
      AND e.deleted_at IS NULL   /* a retired machine holds no slot by rule (A17) - it is not a gap */
    ORDER BY w.display_order ASC, CAST(l.sub_segment_id AS UNSIGNED) ASC, e.equip_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$slots_by_line = [];
foreach ($slot_rows as $s) {
    $slots_by_line[(int)$s['line_id']][] = $s;
}

$lines_missing_real = [];
foreach ($line_rows as $l) {
    $lid = (int)$l['line_id'];
    $slots = $slots_by_line[$lid] ?? [];
    $n_slots = count($slots);
    $n_ph = 0;
    $n_real = 0;
    $n_empty = 0;
    $n_deleted = 0;
    foreach ($slots as $s) {
        if (empty($s['allocated_equip_id'])) {
            $n_empty++;
            continue;
        }
        if ((int)($s['is_placeholder'] ?? 0) === 1) {
            $n_ph++;
            continue;
        }
        if (!empty($s['deleted_at'])) {
            $n_deleted++;
            continue;
        }
        $n_real++;
    }
    if ($n_real > 0) {
        continue;
    }
    $l['slots'] = $slots;
    $l['n_slots'] = $n_slots;
    $l['n_ph'] = $n_ph;
    $l['n_real'] = $n_real;
    $l['n_empty'] = $n_empty;
    $l['n_deleted'] = $n_deleted;
    $wid = (int)($l['workshop_id'] ?? 0);
    if (!isset($lines_missing_real[$wid])) {
        $lines_missing_real[$wid] = [
            'workshop_id' => $wid,
            'display_order' => (int)($l['display_order'] ?? 0),
            'name' => $l['workshop_name'] ?: __('mgmt.setup_line_equip_audit.no_workshop'),
            'location' => $l['location'] ?? '',
            'lines' => [],
        ];
    }
    $lines_missing_real[$wid]['lines'][] = $l;
}

$unalloc_groups = [];
foreach ($unalloc_rows as $e) {
    $wid = (int)($e['workshop_id'] ?? 0);
    $lid = (int)($e['line_id'] ?? 0);
    $gkey = $wid . ':' . $lid;
    if (!isset($unalloc_groups[$gkey])) {
        $unalloc_groups[$gkey] = [
            'workshop_id' => $wid,
            'display_order' => (int)($e['display_order'] ?? 0),
            'workshop_name' => $e['workshop_name'] ?: __('mgmt.setup_line_equip_audit.no_workshop_stamped'),
            'line_id' => $lid,
            'line_code' => $e['sub_segment_id'] ?: '',
            'line_name' => $e['stamped_line_name'] ?: __('mgmt.setup_line_equip_audit.no_line_stamped'),
            'items' => [],
            'n_deleted' => 0,
        ];
    }
    $unalloc_groups[$gkey]['items'][] = $e;
    if (!empty($e['deleted_at'])) {
        $unalloc_groups[$gkey]['n_deleted']++;
    }
}

$n_lines_gap = 0;
foreach ($lines_missing_real as $g) {
    $n_lines_gap += count($g['lines']);
}
$n_unalloc = count($unalloc_rows);
$n_unalloc_deleted = 0;
foreach ($unalloc_rows as $e) {
    if (!empty($e['deleted_at'])) {
        $n_unalloc_deleted++;
    }
}

$page_title = 'Line ↔ Equipment';
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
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
        .audit-section {
            margin-bottom: 36px;
        }
        .audit-section-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 12px;
        }
        .audit-section-head h2 {
            margin: 0;
            font-size: 1.15em;
            color: var(--text-primary);
        }
        .workshop-accordion {
            border: none;
            margin-bottom: 10px;
        }
        .workshop-accordion summary {
            outline: none;
            user-select: none;
            list-style: none;
            cursor: pointer;
            padding: 12px 16px;
            background: var(--panel-bg);
            border: 1px solid var(--panel-border);
            border-radius: 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .workshop-accordion summary::-webkit-details-marker,
        .workshop-accordion summary::marker { display: none; }
        .workshop-accordion[open] summary .row-arrow {
            transform: rotate(90deg);
            color: var(--text-accent);
        }
        .workshop-accordion summary .row-arrow { transition: transform 0.2s ease; }
        .workshop-accordion .data-table { margin: 8px 0 0; }
        .nm-cell {
            max-width: 280px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .muted { color: var(--text-secondary); font-size: 0.85em; }
        .badge-del {
            font-size: 0.68rem;
            color: #f87171;
            background: rgba(239, 68, 68, 0.12);
            border: 1px solid rgba(239, 68, 68, 0.28);
            padding: 1px 7px;
            border-radius: 999px;
        }
        .badge-ph {
            font-size: 0.68rem;
            color: #fbbf24;
            background: rgba(245, 158, 11, 0.12);
            border: 1px solid rgba(245, 158, 11, 0.3);
            padding: 1px 7px;
            border-radius: 999px;
        }
        .child-detail {
            margin: 4px 12px 16px;
            padding: 14px 16px;
            border-radius: 10px;
            border-left: 4px solid var(--text-accent);
            background: linear-gradient(90deg, rgba(56, 189, 248, 0.05), transparent);
        }
        .child-detail table { width: 100%; border-collapse: collapse; font-size: 0.88em; }
        .child-detail th, .child-detail td {
            text-align: left;
            padding: 6px 8px;
            border-bottom: 1px solid rgba(255,255,255,0.06);
        }
        .slot-sync-result { margin-top: 10px; display: grid; gap: 10px; }
        .slot-sync-result[hidden] { display: none; }
        .slot-sync-result ul { margin: 0; padding-left: 18px; color: var(--text-primary); }
        .slot-sync-scroll { max-height: 320px; overflow: auto; }
        .slot-sync-result .pill-btn { justify-self: start; }
        .audit-search {
            width: 100%;
            max-width: 420px;
            padding: 8px 14px;
            border-radius: 8px;
            border: 1px solid var(--panel-border);
            background: rgba(0,0,0,0.2);
            color: var(--text-primary);
        }
    </style>
<?php include __DIR__ . '/../nav.php'; ?>
<main class="dashboard-container">
    <div class="page-header">
        <h1>🔗 <?= __e('mgmt.setup_line_equip_audit.line_equipment') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px; margin-left:auto; flex-wrap:wrap;">
            <input type="text" id="auditSearch" class="audit-search" placeholder="<?= __e('mgmt.setup_line_equip_audit.search') ?>" autocomplete="off" data-cn="<?= WCC_CN ?>" data-on-input="filterAudit(this.value)">
            <button type="button" class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-on-click="exportAuditTable('linesGapTable', 'lines_without_real_equipment.csv')"><?= __e('mgmt.setup_line_equip_audit.export_lines') ?></button>
            <button type="button" class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-on-click="exportAuditTable('unallocTable', 'unallocated_machines.csv')"><?= __e('mgmt.setup_line_equip_audit.export_machines') ?></button>
            <a href="/_mgmt/admin_panel.php" class="nav-btn">← <?= __e('mgmt.setup_line_equip_audit.admin_panel') ?></a>
        </div>
    </div>
    <p class="muted" data-cn="<?= WCC_CN ?>" data-css="margin-top:-8px; margin-bottom:22px;">
        <?= __('mgmt.setup_line_equip_audit.audit_only_map_or_edit') ?>
    </p>

    <section class="audit-section slot-sync" id="slotSync">
        <div class="audit-section-head">
            <h2><?= __e('mgmt.setup_line_equip_audit.sync_title') ?></h2>
            <button type="button" class="pill-btn pill-info" id="slotSyncBtn" data-cn="<?= WCC_CN ?>" data-on-click="slotSyncPreview()"><?= __e('mgmt.setup_line_equip_audit.sync_now') ?></button>
        </div>
        <p class="muted"><?= __e('mgmt.setup_line_equip_audit.sync_lead') ?></p>
        <div id="slotSyncResult" class="slot-sync-result" hidden>
            <ul id="slotSyncLines"></ul>
            <div class="slot-sync-scroll">
                <table class="data-table" id="slotSyncSample">
                    <thead><tr><th><?= __e('mgmt.setup_line_equip_audit.name') ?></th><th><?= __e('mgmt.setup_line_equip_audit.line') ?></th><th><?= __e('mgmt.setup_line_equip_audit.slot') ?></th><th><?= __e('mgmt.setup_line_equip_audit.sync_col_what') ?></th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
            <p class="muted" id="slotSyncMore" hidden></p>
            <button type="button" class="pill-btn pill-success" id="slotSyncApply" data-cn="<?= WCC_CN ?>" data-on-click="slotSyncApply()"><?= __e('mgmt.setup_line_equip_audit.sync_apply') ?></button>
        </div>
    </section>

    <section class="audit-section">
        <div class="audit-section-head">
            <h2><?= __e('mgmt.setup_line_equip_audit.lines_without_real_equipment') ?></h2>
            <span class="line-count-badge"><?= htmlspecialchars(__n('mgmt.setup_line_equip_audit.n_lines', $n_lines_gap)) ?></span>
        </div>
        <?php if (!$lines_missing_real): ?>
            <p class="muted"><?= __e('mgmt.setup_line_equip_audit.every_line_has_at_least') ?></p>
        <?php else: ?>
            <?php foreach ($lines_missing_real as $wg): ?>
            <details class="workshop-accordion" open>
                <summary>
                    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px;">
                        <span class="row-arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><polyline points="9 18 15 12 9 6"></polyline></svg></span>
                        <strong><?= htmlspecialchars(($wg['display_order'] ? $wg['display_order'] . ' - ' : '') . $wg['name']) ?></strong>
                        <?php if ($wg['location']): ?><span class="muted"><?= htmlspecialchars((string)$wg['location']) ?></span><?php endif; ?>
                    </div>
                    <span class="line-count-badge"><?= htmlspecialchars(__n('mgmt.setup_line_equip_audit.n_lines', count($wg['lines']))) ?></span>
                </summary>
                <table class="data-table lines-gap-table">
                    <thead>
                        <tr>
                            <th><?= __e('mgmt.setup_line_equip_audit.code') ?></th>
                            <th><?= __e('mgmt.setup_line_equip_audit.line') ?></th>
                            <th><?= __e('mgmt.setup_line_equip_audit.slots') ?></th>
                            <th><?= __e('mgmt.setup_line_equip_audit.real') ?></th>
                            <th><?= __e('mgmt.setup_line_equip_audit.phantoms') ?></th>
                            <th><?= __e('mgmt.setup_line_equip_audit.empty') ?></th>
                            <th><?= __e('mgmt.setup_line_equip_audit.deleted_on_slot') ?></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($wg['lines'] as $ln): ?>
                        <?php
                        $search = strtolower(($ln['sub_segment_id'] ?? '') . ' ' . ($ln['line_name'] ?? '') . ' ' . ($wg['name'] ?? ''));
                        foreach ($ln['slots'] as $s) {
                            $search .= ' ' . strtolower((string)($s['slot_name'] ?? '') . ' ' . ($s['equip_name'] ?? ''));
                        }
                        ?>
                        <tr class="parent-row audit-row" data-search="<?= htmlspecialchars($search, ENT_QUOTES) ?>">
                            <td data-cn="<?= WCC_CN ?>" data-css="font-family:ui-monospace,Consolas,monospace;"><?= htmlspecialchars($ln['sub_segment_id'] ?: '—') ?></td>
                            <td class="nm-cell" title="<?= htmlspecialchars((string)$ln['line_name']) ?>">
                                <span class="row-arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></span>
                                <?= htmlspecialchars((string)$ln['line_name']) ?>
                            </td>
                            <td><?= (int)$ln['n_slots'] ?></td>
                            <td><?= (int)$ln['n_real'] ?></td>
                            <td><?= (int)$ln['n_ph'] ?></td>
                            <td><?= (int)$ln['n_empty'] ?></td>
                            <td><?= (int)$ln['n_deleted'] ?></td>
                            <td><a class="pill-btn pill-sm" href="/_mgmt/setup_workshops_lines.php"><?= __e('mgmt.setup_line_equip_audit.config') ?></a></td>
                        </tr>
                        <tr class="child-row">
                            <td colspan="8">
                                <div class="child-detail">
                                    <?php if (!$ln['slots']): ?>
                                        <div class="muted"><?= __e('mgmt.setup_line_equip_audit.no_slots_configured_on_this') ?></div>
                                    <?php else: ?>
                                        <table>
                                            <thead><tr><th><?= __e('mgmt.setup_line_equip_audit.slot') ?></th><th><?= __e('mgmt.setup_line_equip_audit.type') ?></th><th><?= __e('mgmt.setup_line_equip_audit.allocated') ?></th><th>UUID</th><th><?= __e('mgmt.setup_line_equip_audit.state') ?></th></tr></thead>
                                            <tbody>
                                            <?php foreach ($ln['slots'] as $s): ?>
                                                <?php
                                                $state = 'Empty';   /* an internal code: what a person reads is below */
                                                if (!empty($s['allocated_equip_id'])) {
                                                    if ((int)($s['is_placeholder'] ?? 0) === 1) $state = 'Phantom';
                                                    elseif (!empty($s['deleted_at'])) $state = 'Deleted';
                                                    else $state = 'Real';
                                                }
                                                ?>
                                                <tr>
                                                    <td><?= htmlspecialchars($s['slot_name'] ?: '—') ?></td>
                                                    <td><?= htmlspecialchars($s['equipment_type'] ?: '—') ?></td>
                                                    <td><?= htmlspecialchars($s['equip_name'] ?: '—') ?></td>
                                                    <td data-cn="<?= WCC_CN ?>" data-css="font-family:ui-monospace,Consolas,monospace; font-size:0.85em;"><?= htmlspecialchars($s['asset_uuid'] ?: '—') ?></td>
                                                    <td>
                                                        <?php if ($state === 'Phantom'): ?><span class="badge-ph"><?= __e('mgmt.setup_line_equip_audit.badge_phantom') ?></span>
                                                        <?php elseif ($state === 'Deleted'): ?><span class="badge-del"><?= __e('mgmt.setup_line_equip_audit.badge_deleted') ?></span>
                                                        <?php else: ?><?= __e($state === 'Real' ? 'mgmt.setup_line_equip_audit.state_real' : 'mgmt.setup_line_equip_audit.state_empty') ?><?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="audit-section">
        <div class="audit-section-head">
            <h2><?= __e('mgmt.setup_line_equip_audit.machines_not_allocated_to_a') ?></h2>
            <span class="line-count-badge"><?= htmlspecialchars(__n('mgmt.setup_line_equip_audit.n_machines', $n_unalloc)) ?></span>
        </div>
        <?php if (!$unalloc_groups): ?>
            <p class="muted"><?= __e('mgmt.setup_line_equip_audit.every_live_non_phantom_machine') ?></p>
        <?php else: ?>
            <table class="data-table" id="unallocVisible">
                <thead>
                    <tr>
                        <th><?= __e('mgmt.setup_line_equip_audit.stamped_workshop') ?></th>
                        <th><?= __e('mgmt.setup_line_equip_audit.stamped_line') ?></th>
                        <th><?= __e('mgmt.setup_line_equip_audit.machines') ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($unalloc_groups as $gkey => $g): ?>
                    <?php
                    $n = count($g['items']);
                    $search = strtolower($g['workshop_name'] . ' ' . $g['line_code'] . ' ' . $g['line_name']);
                    foreach ($g['items'] as $it) {
                        $search .= ' ' . strtolower((string)($it['equip_name'] ?? '') . ' ' . ($it['asset_uuid'] ?? '') . ' ' . ($it['equipment_type'] ?? '') . ' ' . ($it['category'] ?? ''));
                    }
                    $ws_label = ($g['display_order'] ? $g['display_order'] . ' - ' : '') . $g['workshop_name'];
                    $line_label = trim(($g['line_code'] ? $g['line_code'] . ' · ' : '') . $g['line_name']);
                    ?>
                    <tr class="parent-row audit-row" data-search="<?= htmlspecialchars($search, ENT_QUOTES) ?>">
                        <td class="nm-cell">
                            <span class="row-arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></span>
                            <?= htmlspecialchars($ws_label) ?>
                        </td>
                        <td class="nm-cell"><?= htmlspecialchars($line_label) ?></td>
                        <td><span class="line-count-badge"><?= htmlspecialchars((string)($n), ENT_QUOTES, 'UTF-8') ?></span></td>
                    </tr>
                    <tr class="child-row">
                        <td colspan="3">
                            <div class="child-detail">
                                <table>
                                    <thead>
                                        <tr>
                                            <th><?= __e('mgmt.setup_line_equip_audit.name') ?></th>
                                            <th>UUID</th>
                                            <th><?= __e('mgmt.setup_line_equip_audit.type') ?></th>
                                            <th><?= __e('mgmt.setup_line_equip_audit.category') ?></th>
                                            <th><?= __e('mgmt.setup_line_equip_audit.active') ?></th>
                                            <th></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($g['items'] as $it): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($it['equip_name'] ?: '—') ?></td>
                                            <td data-cn="<?= WCC_CN ?>" data-css="font-family:ui-monospace,Consolas,monospace; font-size:0.85em;"><?= htmlspecialchars($it['asset_uuid'] ?: '—') ?></td>
                                            <td><?= htmlspecialchars($it['equipment_type'] ?: '—') ?></td>
                                            <td><?= htmlspecialchars($it['category'] ?: '—') ?></td>
                                            <td><?= !empty($it['is_active']) ? __e('mgmt.setup_line_equip_audit.yes') : __e('mgmt.setup_line_equip_audit.no') ?></td>
                                            <td><?php if (can('manage_equipment')): ?><a class="pill-btn pill-sm" href="/_eam/setup_vault_equipment.php"><?= __e('mgmt.setup_line_equip_audit.vault') ?></a><?php endif; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</main>

<!-- Hidden flat tables for the existing client-side CSV export pattern (users.php) -->
<table id="linesGapTable" hidden>
    <thead><tr><th><?= __e('mgmt.setup_line_equip_audit.workshop') ?></th><th><?= __e('mgmt.setup_line_equip_audit.code') ?></th><th><?= __e('mgmt.setup_line_equip_audit.line') ?></th><th><?= __e('mgmt.setup_line_equip_audit.slots') ?></th><th><?= __e('mgmt.setup_line_equip_audit.real') ?></th><th><?= __e('mgmt.setup_line_equip_audit.phantoms') ?></th><th><?= __e('mgmt.setup_line_equip_audit.empty') ?></th><th><?= __e('mgmt.setup_line_equip_audit.deleted_on_slot') ?></th></tr></thead>
    <tbody>
    <?php foreach ($lines_missing_real as $wg): foreach ($wg['lines'] as $ln): ?>
        <tr>
            <td><?= htmlspecialchars(($wg['display_order'] ? $wg['display_order'] . ' - ' : '') . $wg['name']) ?></td>
            <td><?= htmlspecialchars($ln['sub_segment_id'] ?: '') ?></td>
            <td><?= htmlspecialchars((string)$ln['line_name']) ?></td>
            <td><?= (int)$ln['n_slots'] ?></td>
            <td><?= (int)$ln['n_real'] ?></td>
            <td><?= (int)$ln['n_ph'] ?></td>
            <td><?= (int)$ln['n_empty'] ?></td>
            <td><?= (int)$ln['n_deleted'] ?></td>
        </tr>
    <?php endforeach; endforeach; ?>
    </tbody>
</table>
<table id="unallocTable" hidden>
    <thead><tr><th><?= __e('mgmt.setup_line_equip_audit.workshop') ?></th><th><?= __e('mgmt.setup_line_equip_audit.line_code') ?></th><th><?= __e('mgmt.setup_line_equip_audit.stamped_line') ?></th><th><?= __e('mgmt.setup_line_equip_audit.name') ?></th><th>UUID</th><th><?= __e('mgmt.setup_line_equip_audit.type') ?></th><th><?= __e('mgmt.setup_line_equip_audit.category') ?></th><th><?= __e('mgmt.setup_line_equip_audit.active') ?></th></tr></thead>
    <tbody>
    <?php foreach ($unalloc_groups as $g): foreach ($g['items'] as $it): ?>
        <tr>
            <td><?= htmlspecialchars(($g['display_order'] ? $g['display_order'] . ' - ' : '') . $g['workshop_name']) ?></td>
            <td><?= htmlspecialchars((string)$g['line_code']) ?></td>
            <td><?= htmlspecialchars((string)$g['line_name']) ?></td>
            <td><?= htmlspecialchars($it['equip_name'] ?: '') ?></td>
            <td><?= htmlspecialchars($it['asset_uuid'] ?: '') ?></td>
            <td><?= htmlspecialchars($it['equipment_type'] ?: '') ?></td>
            <td><?= htmlspecialchars($it['category'] ?: '') ?></td>
            <td><?= !empty($it['is_active']) ? __e('mgmt.setup_line_equip_audit.yes') : __e('mgmt.setup_line_equip_audit.no') ?></td>
        </tr>
    <?php endforeach; endforeach; ?>
    </tbody>
</table>

<script nonce="<?= WCC_CN ?>">
/* DR-06: Sync now - the preview (counted, a sample of what each machine takes), then Apply. Every value is text. */
var SLOT_SYNC_CSRF = <?= json_encode(wcc_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function slotSyncPost(action) {
    return fetch('/_mgmt/setup_line_equip_audit.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: action, csrf: SLOT_SYNC_CSRF })
    }).then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
      .catch(function () { return { ok: false }; });
}
function slotSyncPreview() {
    var box = document.getElementById('slotSyncResult');
    var list = document.getElementById('slotSyncLines');
    var body = document.querySelector('#slotSyncSample tbody');
    var more = document.getElementById('slotSyncMore');
    slotSyncPost('sync_preview').then(function (r) {
        list.replaceChildren();
        body.replaceChildren();
        if (!r.ok) { if (typeof showToast === 'function') { showToast(r.message || t('mgmt.setup_line_equip_audit.sync_failed'), 'error'); } return; }
        (r.todo > 0 ? r.lines : [r.nothing]).forEach(function (txt) {
            var li = document.createElement('li');
            li.textContent = txt;
            list.appendChild(li);
        });
        (r.sample || []).forEach(function (s) {
            var tr = document.createElement('tr');
            [s.machine, s.line, s.slot, s.what].forEach(function (v) {
                var td = document.createElement('td');
                td.textContent = v;
                tr.appendChild(td);
            });
            body.appendChild(tr);
        });
        document.getElementById('slotSyncSample').hidden = !(r.sample || []).length;
        more.hidden = !r.more;
        more.textContent = r.more ? t('mgmt.setup_line_equip_audit.sync_more', { n: r.more }) : '';
        document.getElementById('slotSyncApply').hidden = !(r.todo > 0);
        box.hidden = false;
    });
}
function slotSyncApply() {
    var btn = document.getElementById('slotSyncApply');
    btn.disabled = true;
    slotSyncPost('sync_apply').then(function (r) {
        btn.disabled = false;
        if (!r.ok) { if (typeof showToast === 'function') { showToast(r.message || t('mgmt.setup_line_equip_audit.sync_failed'), 'error'); } return; }
        try { sessionStorage.setItem('wccSlotSyncFlash', r.message || ''); } catch (e) { /* storage may be off */ }
        location.reload();
    });
}
document.addEventListener('DOMContentLoaded', function () {
    var flash = '';
    try { flash = sessionStorage.getItem('wccSlotSyncFlash') || ''; sessionStorage.removeItem('wccSlotSyncFlash'); } catch (e) { /* storage may be off */ }
    if (flash && typeof showToast === 'function') { showToast(flash, 'success'); }
});

function filterAudit(q) {
    q = String(q || '').trim().toLowerCase();
    document.querySelectorAll('tr.audit-row').forEach(function (row) {
        var hay = row.getAttribute('data-search') || '';
        var show = !q || hay.indexOf(q) !== -1;
        row.style.display = show ? '' : 'none';
        var child = row.nextElementSibling;
        if (child && child.classList.contains('child-row') && !show) {
            child.style.display = 'none';
            row.classList.remove('is-expanded');
        }
    });
}
function exportAuditTable(tableId, filename) {
    var table = document.getElementById(tableId);
    if (!table) return;
    var csv = [];
    table.querySelectorAll('tr').forEach(function (row) {
        var rowData = [];
        row.querySelectorAll('th, td').forEach(function (col) {
            rowData.push('"' + col.innerText.trim().replace(/"/g, '""') + '"');
        });
        csv.push(rowData.join(','));
    });
    var blob = new Blob([csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
    var link = document.createElement('a');
    var url = URL.createObjectURL(blob);
    link.href = url;
    link.download = filename;
    link.click();
    URL.revokeObjectURL(url);
}
</script>
</body>
</html>
