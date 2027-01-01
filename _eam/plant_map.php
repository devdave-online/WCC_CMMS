<?php
/**
 * Plant map (OP-113): the whole plant as one tree - workshop, line, machine - with a mark on every machine that has an
 * open ticket, a ticket on hold, or is out of use. Read only; a machine is moved on its own record. The tree comes from
 * api/plant_map.php and is drawn by js/plant-map.js, a branch when it is opened.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_equipment');

$marks = can('view_tickets') ? ['open', 'hold', 'off'] : ['off'];
$page_title = __('plant_map.title');
$extra_css = [wcc_asset('/css/plant-map.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pmap" id="pmap">
    <header class="pmap-top">
        <div>
            <h1><?= __e('plant_map.title') ?></h1>
            <p><?= __e('plant_map.intro') ?></p>
        </div>
        <nav class="pmap-links" aria-label="<?= __e('plant_map.related') ?>">
            <a class="pill-btn" href="/_eam/equipment.php"><?= __e('nav.equipment') ?></a>
            <?php if (can('view_production_lines')): ?>
            <a class="pill-btn" href="/_prod/setup_vault_lines.php"><?= __e('lines.title') ?></a>
            <?php endif; ?>
            <?php if (can('manage_production_lines')): ?>
            <a class="pill-btn" href="/_mgmt/setup_line_equip_audit.php"><?= __e('admin.tile.line_equip_audit') ?></a>
            <?php endif; ?>
        </nav>
    </header>

    <div class="pmap-bar" role="search">
        <label class="sr-only" for="pmapSearch"><?= __e('plant_map.search') ?></label>
        <input type="search" id="pmapSearch" autocomplete="off" placeholder="<?= __e('plant_map.search') ?>">
        <button type="button" class="pill-btn" id="pmapOpenAll"><?= __e('plant_map.open_all') ?></button>
        <button type="button" class="pill-btn" id="pmapCloseAll"><?= __e('plant_map.close_all') ?></button>
        <button type="button" class="pill-btn" id="pmapPrint"><?= __e('common.print') ?></button>
    </div>
    <div class="pmap-marks" role="group" aria-label="<?= __e('plant_map.show_only') ?>">
        <span aria-hidden="true"><?= __e('plant_map.show_only') ?></span>
        <?php foreach ($marks as $m): ?>
        <button type="button" class="pmap-mark is-<?= $m ?>" data-mark="<?= $m ?>" aria-pressed="false"><?= __e('plant_map.state.' . $m) ?> <b>0</b></button>
        <?php endforeach; ?>
    </div>

    <p class="pmap-status"><span id="pmapCount" role="status"><?= __e('common.loading') ?></span> <span id="pmapAt"></span></p>
    <p class="pmap-keys" id="pmapKeys"><?= __e('plant_map.keys') ?></p>
    <ul class="pmap-tree" id="pmapTree" aria-label="<?= __e('plant_map.title') ?>" aria-describedby="pmapKeys"></ul>
</main>
<script src="<?= wcc_asset('/js/plant-map.js') ?>" defer></script>
</body>
</html>
