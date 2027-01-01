<?php
/**
 * Spare parts (DR-01 B4, 2026-10-20): the first page that edits a part after it is registered, with its batch bar.
 *
 * Gated by manage_inventory (David, 2026-10-22, DR-01: parts belong to whoever manages inventory - Admin and
 * Storekeeper by default); reached from the Inventory menu and the Admin Panel's Inventory area.
 *
 * Every write goes through inc/parts_rules.php - checked, and audited as part.update / .retire / .restore - the same
 * functions the batch bar calls. Name, price, currency and minimum are edited here (DR-01: "Editable, audited");
 * the code and the stock are shown, not edited (why: inc/parts_rules.php).
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_inventory');

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../inc/batch_bar.php';
require_once __DIR__ . '/../inc/parts_rules.php';
$pdo = get_wcc_db_connection();
$self = '/_logi/setup_vault_parts.php';

/* the batch bar posts JSON {batch: true, ...}; inc/batch_bar.php does the rest (the page permission is checked above) */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && wcc_request_is_json()) {
    $batchIn = wcc_request_json() ?? [];
    if (!empty($batchIn['batch'])) {
        header('Content-Type: application/json; charset=utf-8');
        if (!wcc_csrf_valid(is_string($batchIn['csrf'] ?? null) ? $batchIn['csrf'] : null)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'csrf', 'message' => __('batch.err.csrf')]);
            exit;
        }
        $batchRes = wcc_batch_handle($pdo, wcc_part_batch_config($pdo), $batchIn, (int)$_SESSION['user_id']);
        http_response_code((int)($batchRes['http'] ?? 200));
        unset($batchRes['http']);
        echo json_encode($batchRes, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

/** The list's own query parameters, kept across an edit and a retire (nothing else is carried back). */
function pv_back_query(array $src): string
{
    $keep = [];
    foreach (['q', 'vendor', 'life', 'page', 'per', 'show_obsolete'] as $k) {
        if (isset($src[$k]) && is_scalar($src[$k]) && (string)$src[$k] !== '') { $keep[$k] = mb_substr((string)$src[$k], 0, 200, 'UTF-8'); }
    }
    return http_build_query($keep);
}

$errors = [];
$posted = null;
$regErrors = [];   /* a refused registration: why, per field, and what was typed */
$regPosted = [];
$editId = (int)($_GET['edit'] ?? 0);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require();
    wcc_demo_guard_post(['save_part' => 'Part edit', 'retire_part' => 'Part retire', 'restore_part' => 'Part restore', 'register_part' => 'Part registration']);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $pid = (int)($_POST['part_id'] ?? 0);
    parse_str(is_string($_POST['back'] ?? null) ? $_POST['back'] : '', $backIn);
    $back = pv_back_query($backIn);
    $to = static function (string $msg, array $extra = []) use ($self, $back): void {
        parse_str($back, $qs);
        header('Location: ' . $self . '?' . http_build_query(array_merge($qs, $extra, ['msg' => $msg])));
        exit;
    };
    if ($action === 'save_part' && $pid > 0) {
        $in = [];
        foreach (array_keys(wcc_part_edit_fields()) as $col) {
            if (array_key_exists($col, $_POST)) { $in[$col] = $_POST[$col]; }
        }
        $r = wcc_part_update($pdo, $pid, $in);
        if ($r['gone']) { $to('gone'); }
        if ($r['ok']) { $to($r['changed'] === [] ? 'unchanged' : 'saved'); }
        $errors = $r['errors'];   /* the form again, with what was typed and why it was refused */
        $posted = $in;
        $editId = $pid;
    } elseif ($action === 'register_part') {
        /* DR-01 (David 2026-10-22): registration lives here, behind manage_inventory - one function with REST POST */
        $regIn = [];
        foreach (['internal_code', 'part_name', 'uom', 'cost_per_unit', 'currency', 'minimum_threshold', 'stock_level', 'primary_vendor_id'] as $col) {
            if (array_key_exists($col, $_POST) && is_scalar($_POST[$col])) { $regIn[$col] = (string)$_POST[$col]; }
        }
        $reg = wcc_part_register($pdo, $regIn);
        if ($reg['ok']) {
            header('Location: ' . $self . '?' . http_build_query(['edit' => (int)$reg['part_id'], 'msg' => 'registered']));
            exit;
        }
        $regErrors = $reg['errors'];
        $regPosted = $regIn;
    } elseif ($action === 'retire_part' && $pid > 0) {
        $to(wcc_part_retire($pdo, $pid) === null ? 'retired' : 'gone');
    } elseif ($action === 'restore_part' && $pid > 0) {
        $to(wcc_part_restore($pdo, $pid) === null ? 'restored' : 'gone', ['show_obsolete' => '1']);
    }
}

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$vendors = wcc_part_vendor_names($pdo);
$lifeLabel = static fn(string $l): string => __enum('inv.lifecycle', $l);
$lifeClass = ['Active' => 'pv-life-active', 'Phasing Out' => 'pv-life-phasing', 'Obsolete' => 'pv-life-obsolete'];
$flashKeys = ['saved' => 'parts.msg.saved', 'unchanged' => 'parts.msg.unchanged', 'retired' => 'parts.msg.retired',
              'restored' => 'parts.msg.restored', 'gone' => 'parts.msg.gone', 'registered' => 'parts.msg.registered'];
$msg = is_string($_GET['msg'] ?? null) ? $_GET['msg'] : '';

$part = null;
if ($editId > 0) {
    $st = $pdo->prepare('SELECT * FROM inventory_parts WHERE part_id = ?');
    $st->execute([$editId]);
    $part = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($part === null) { $editId = 0; $msg = 'gone'; }
}

/* the list's state: set for both views, filled below for the list (the template reads it only there) */
$showObsolete = isset($_GET['show_obsolete']);
$pg = wcc_page_params(50);
$filter = ['q' => $pg['q'], 'vendor' => is_scalar($_GET['vendor'] ?? null) ? (string)$_GET['vendor'] : '',
           'life' => is_scalar($_GET['life'] ?? null) ? (string)$_GET['life'] : ''];
$rows = [];
$totalItems = 0;
$backQs = pv_back_query($_GET);
if ($part === null) {
    if ($showObsolete) {
        [$searchSql, $bind] = wcc_search_clause($pg['q'], WCC_PART_SEARCH_COLUMNS);
        $where = "p.lifecycle_status = 'Obsolete'" . ($searchSql !== '' ? ' AND ' . $searchSql : '');
    } else {
        [$where, $bind] = wcc_part_filter_sql($filter);
    }
    $from = " FROM inventory_parts p LEFT JOIN vendors_suppliers v ON v.vendor_id = p.primary_vendor_id WHERE $where";
    $c = $pdo->prepare('SELECT COUNT(*)' . $from);
    $c->execute($bind);
    $totalItems = (int)$c->fetchColumn();
    $st = $pdo->prepare('SELECT p.part_id, p.internal_code, p.part_name, p.standardized_desc, p.uom, p.stock_level, p.minimum_threshold,
                                p.lifecycle_status, v.vendor_name' . $from . ' ORDER BY p.internal_code, p.part_id' . wcc_limit_clause($pg));
    $st->execute($bind);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
}

$page_title = $part !== null ? __('parts.edit_title') : __('parts.title');
$extra_css = array_merge($extra_css ?? [], [wcc_asset('/css/parts-vault.css'), wcc_asset('/css/wcc-batch-bar.css')]);
if ($part === null && !$showObsolete) {
    $extra_head = ($extra_head ?? '') . '<script src="' . $h(wcc_asset('/js/wcc-batch-bar.js')) . '" defer></script>' . "\n";
}
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container parts-vault">
<?php if ($part !== null):
    $isObsolete = (string)$part['lifecycle_status'] === 'Obsolete';
    $backSrc = $_GET;   /* after a refused save the list's filters come back in the form's own 'back' field */
    if (is_string($_POST['back'] ?? null)) { parse_str($_POST['back'], $postedBack); $backSrc += $postedBack; }
    $backQs = pv_back_query($backSrc);
    $listHref = $self . ($backQs !== '' ? '?' . $backQs : '');
    $val = static function (string $col) use ($posted, $part): string {
        if (is_array($posted) && array_key_exists($col, $posted)) { return is_scalar($posted[$col]) ? (string)$posted[$col] : ''; }
        return (string)($part[$col] ?? '');
    };
    /* one labelled control, with its error when the save refused it */
    $field = static function (string $col, string $type, array $attr = []) use ($val, $errors, $h): string {
        $id = 'pf_' . $col;
        $err = $errors[$col] ?? '';
        $a = '';
        foreach ($attr as $k => $v) { $a .= ' ' . $h($k) . '="' . $h($v) . '"'; }
        if ($err !== '') { $a .= ' aria-invalid="true" aria-describedby="' . $id . '_err"'; }
        $o = '<label class="pv-field' . ($type === 'textarea' ? ' is-wide' : '') . '" for="' . $id . '">' . __e('parts.f.' . $col);
        if ($type === 'textarea') {
            $o .= '<textarea id="' . $id . '" name="' . $h($col) . '"' . $a . '>' . $h($val($col)) . '</textarea>';
        } else {
            $o .= '<input type="' . $h($type) . '" id="' . $id . '" name="' . $h($col) . '" value="' . $h($val($col)) . '"' . $a . '>';
        }
        if ($err !== '') { $o .= '<span class="pv-field-error" id="' . $id . '_err">' . __e('parts.err.' . $err) . '</span>'; }
        return $o . '</label>';
    };
    $select = static function (string $col, array $options, string $emptyLabel = '') use ($val, $errors, $h): string {
        $id = 'pf_' . $col;
        $err = $errors[$col] ?? '';
        $cur = $val($col);
        $o = '<label class="pv-field" for="' . $id . '">' . __e('parts.f.' . $col)
           . '<select id="' . $id . '" name="' . $h($col) . '"' . ($err !== '' ? ' aria-invalid="true" aria-describedby="' . $id . '_err"' : '') . '>';
        if ($emptyLabel !== '') { $o .= '<option value="">' . $h($emptyLabel) . '</option>'; }
        foreach ($options as $value => $label) {
            $o .= '<option value="' . $h($value) . '"' . ((string)$value === $cur ? ' selected' : '') . '>' . $h($label) . '</option>';
        }
        $o .= '</select>';
        if ($err !== '') { $o .= '<span class="pv-field-error" id="' . $id . '_err">' . __e('parts.err.' . $err) . '</span>'; }
        return $o . '</label>';
    };
    $cond = [];
    foreach (WCC_PART_CONDITIONS as $cv) { $cond[$cv] = __enum('inv.condition', $cv); }
    $life = [];
    foreach (WCC_PART_LIVE_LIFECYCLES as $lv) { $life[$lv] = $lifeLabel($lv); }
    require_once __DIR__ . '/../inc/currency.php';
    $currencyChoices = [];
    foreach (wcc_fx_txn_choices($pdo) as $cc) { $currencyChoices[$cc] = $cc; }
    $curNow = strtoupper((string)($part['currency'] ?? ''));
    if ($curNow !== '' && !isset($currencyChoices[$curNow])) { $currencyChoices[$curNow] = $curNow; }   /* a since-deactivated one stays visible */
?>
    <div class="page-header">
        <h1>📦 <?= __e('parts.edit_title') ?></h1>
        <div class="pv-head-actions">
            <a href="<?= $h($listHref) ?>" class="nav-btn">← <?= __e('parts.title') ?></a>
        </div>
    </div>

    <section class="pv-fixed" aria-labelledby="pvFixedTitle">
        <h2 id="pvFixedTitle"><?= $h($part['internal_code']) ?> · <?= $h($part['part_name']) ?></h2>
        <dl>
            <div><dt><?= __e('parts.fixed.code') ?></dt><dd><?= $h($part['internal_code']) ?></dd></div>
            <div><dt><?= __e('parts.fixed.stock') ?></dt><dd><?= (int)$part['stock_level'] ?> <?= $h($part['uom'] ?? '') ?></dd></div>
            <div><dt><?= __e('parts.f.lifecycle_status') ?></dt><dd><span class="pv-life <?= $h($lifeClass[(string)$part['lifecycle_status']] ?? '') ?>"><?= $h($lifeLabel((string)$part['lifecycle_status'])) ?></span></dd></div>
        </dl>
        <p><?= __e('parts.fixed.note') ?></p>
    </section>

<?php if ($isObsolete): ?>
    <div class="pv-flash is-warn" role="status"><?= __e('parts.obsolete_note') ?></div>
    <form method="post" action="<?= $h($self) ?>">
        <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>">
        <input type="hidden" name="action" value="restore_part">
        <input type="hidden" name="part_id" value="<?= (int)$part['part_id'] ?>">
        <input type="hidden" name="back" value="<?= $h($backQs) ?>">
        <button type="submit" class="pill-btn pill-success"><?= __e('parts.restore') ?></button>
    </form>
<?php else: ?>
<?php if ($errors !== []): ?>
    <div class="pv-errors" role="alert">
        <?= __e('parts.err.head') ?>
        <ul>
<?php foreach ($errors as $col => $code): ?>
            <li><?= $col === '_' ? '' : __e('parts.f.' . $col) . ': ' ?><?= __e('parts.err.' . $code) ?></li>
<?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
    <form method="post" action="<?= $h($self) ?>" class="pv-form">
        <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>">
        <input type="hidden" name="action" value="save_part">
        <input type="hidden" name="part_id" value="<?= (int)$part['part_id'] ?>">
        <input type="hidden" name="back" value="<?= $h($backQs) ?>">

        <fieldset>
            <legend><?= __e('parts.sec.identity') ?></legend>
            <p class="pv-note"><?= __e('parts.identity_note') ?></p>
            <div class="pv-grid">
                <?= $field('part_name', 'text', ['maxlength' => '100', 'required' => 'required']) ?>
                <?= $field('cost_per_unit', 'text', ['inputmode' => 'decimal', 'maxlength' => '12', 'pattern' => '[0-9]{1,8}([.,][0-9]{1,2})?', 'required' => 'required']) ?>
                <?= $select('currency', $currencyChoices) ?>
                <?= $field('minimum_threshold', 'number', ['min' => '0', 'step' => '1', 'required' => 'required']) ?>
            </div>
        </fieldset>

        <fieldset>
            <legend><?= __e('parts.sec.describe') ?></legend>
            <div class="pv-grid">
                <?= $field('standardized_desc', 'textarea', ['maxlength' => '255', 'rows' => '2']) ?>
                <?= $field('material_spec', 'textarea', ['maxlength' => '255', 'rows' => '2']) ?>
                <?= $field('compliance_docs', 'textarea', ['maxlength' => (string)WCC_PART_COMPLIANCE_MAX, 'rows' => '3']) ?>
            </div>
        </fieldset>

        <fieldset>
            <legend><?= __e('parts.sec.sourcing') ?></legend>
            <div class="pv-grid">
                <?= $select('primary_vendor_id', $vendors, __('parts.vendor_none')) ?>
                <?= $field('vendor_sku', 'text', ['maxlength' => '100']) ?>
                <?= $field('oem_name', 'text', ['maxlength' => '100']) ?>
                <?= $field('oem_part_number', 'text', ['maxlength' => '100']) ?>
                <?= $field('supersession_sku', 'text', ['maxlength' => '100']) ?>
                <?= $field('uom', 'text', ['maxlength' => '50', 'required' => 'required']) ?>
                <?= $field('moq', 'number', ['min' => '1', 'step' => '1', 'required' => 'required']) ?>
                <?= $field('standard_lead_time', 'number', ['min' => '0', 'max' => '3650', 'step' => '1']) ?>
                <?= $field('expedited_lead_time', 'number', ['min' => '0', 'max' => '3650', 'step' => '1']) ?>
                <?= $field('price_expiration', 'date') ?>
            </div>
        </fieldset>

        <fieldset>
            <legend><?= __e('parts.sec.planning') ?></legend>
            <div class="pv-grid">
                <?= $field('maximum_stock', 'number', ['min' => '0', 'step' => '1']) ?>
                <?= $field('shelf_life_months', 'number', ['min' => '0', 'max' => '1200', 'step' => '1']) ?>
                <?= $field('eol_date', 'date') ?>
                <label class="pv-field pv-check-field" for="pf_auto_reorder">
                    <input type="hidden" name="auto_reorder" value="0">
                    <input type="checkbox" id="pf_auto_reorder" name="auto_reorder" value="1"<?= $val('auto_reorder') === '1' ? ' checked' : '' ?>>
                    <?= __e('parts.f.auto_reorder') ?>
                </label>
            </div>
        </fieldset>

        <fieldset>
            <legend><?= __e('parts.sec.location') ?></legend>
            <div class="pv-grid">
                <?= $field('warehouse_id', 'number', ['min' => '1', 'step' => '1']) ?>
                <?= $field('aisle', 'text', ['maxlength' => '50']) ?>
                <?= $field('rack', 'text', ['maxlength' => '50']) ?>
                <?= $field('shelf', 'text', ['maxlength' => '50']) ?>
                <?= $field('bin_code', 'text', ['maxlength' => '50']) ?>
            </div>
        </fieldset>

        <fieldset>
            <legend><?= __e('parts.sec.tracking') ?></legend>
            <div class="pv-grid">
                <?= $field('serial_number', 'text', ['maxlength' => '100']) ?>
                <?= $field('batch_lot', 'text', ['maxlength' => '100']) ?>
                <?= $select('part_condition', $cond) ?>
                <?= $select('lifecycle_status', $life) ?>
            </div>
        </fieldset>

        <div class="pv-form-actions">
            <a href="<?= $h($listHref) ?>" class="pill-btn"><?= __e('btn.cancel') ?></a>
            <button type="submit" class="pill-btn pill-success"><?= __e('parts.save') ?></button>
        </div>
    </form>
<?php endif; ?>

<?php else: ?>
    <div class="page-header">
        <h1>📦 <?= __e('parts.title') ?></h1>
        <div class="pv-head-actions">
            <?php if (wcc_admin_panel_opens()): ?>
            <a href="/_mgmt/admin_panel.php?group=inventory" class="nav-btn">← <?= __e('settings.return_admin') ?></a>
            <?php else: /* a Storekeeper has no Admin Panel */ ?>
            <a href="/_logi/inventory.php" class="nav-btn">← <?= __e('nav.inventory') ?></a>
            <?php endif; ?>
            <input type="search" id="ledgerSearch" class="pv-search" aria-label="<?= __e('parts.search') ?>">
            <?php if ($showObsolete): ?>
            <a href="<?= $h($self) ?>" class="pill-btn"><?= __e('parts.show_live') ?></a>
            <?php else: ?>
            <a href="<?= $h($self) ?>?show_obsolete=1" class="pill-btn"><?= __e('parts.show_obsolete') ?></a>
            <?php endif; ?>
        </div>
    </div>
    <p class="pv-lead"><?= __e('parts.lead') ?></p>

<?php if ($msg !== '' && isset($flashKeys[$msg])): ?>
    <div class="pv-flash<?= $msg === 'gone' ? ' is-warn' : '' ?>" role="status"><?= __e($flashKeys[$msg]) ?></div>
<?php endif; ?>

<?php if (!$showObsolete):
    require_once __DIR__ . '/../inc/currency.php';
    $regVal = static fn(string $col, string $default = ''): string => $h($regPosted[$col] ?? $default);
    $regErr = static fn(string $col): string => isset($regErrors[$col])
        ? '<span class="pv-field-error" id="pr_' . $col . '_err">' . __e('parts.err.' . $regErrors[$col]) . '</span>' : '';
    $regInv = static fn(string $col): string => isset($regErrors[$col]) ? ' aria-invalid="true" aria-describedby="pr_' . $col . '_err"' : '';
    $regCur = (string)($regPosted['currency'] ?? wcc_plant_currency($pdo));
?>
    <details class="pv-register" id="pvRegister"<?= $regErrors !== [] ? ' open' : '' ?>>
        <summary><?= __e('parts.register.title') ?></summary>
        <?php if ($regErrors !== []): ?>
        <div class="pv-errors" role="alert"><?= __e('parts.err.head') ?></div>
        <?php endif; ?>
        <form method="post" action="<?= $h($self) ?>" class="pv-form">
            <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>">
            <input type="hidden" name="action" value="register_part">
            <div class="pv-grid">
                <label class="pv-field" for="pr_internal_code"><?= __e('parts.fixed.code') ?>
                    <input type="text" id="pr_internal_code" name="internal_code" maxlength="50" required value="<?= $regVal('internal_code') ?>"<?= $regInv('internal_code') ?>><?= $regErr('internal_code') ?></label>
                <label class="pv-field" for="pr_part_name"><?= __e('parts.f.part_name') ?>
                    <input type="text" id="pr_part_name" name="part_name" maxlength="100" required value="<?= $regVal('part_name') ?>"<?= $regInv('part_name') ?>><?= $regErr('part_name') ?></label>
                <label class="pv-field" for="pr_uom"><?= __e('parts.f.uom') ?>
                    <input type="text" id="pr_uom" name="uom" maxlength="50" required value="<?= $regVal('uom', 'Each') ?>"<?= $regInv('uom') ?>><?= $regErr('uom') ?></label>
                <label class="pv-field" for="pr_cost_per_unit"><?= __e('parts.f.cost_per_unit') ?>
                    <input type="text" id="pr_cost_per_unit" name="cost_per_unit" inputmode="decimal" maxlength="12" pattern="[0-9]{1,8}([.,][0-9]{1,2})?" required value="<?= $regVal('cost_per_unit', '0.00') ?>"<?= $regInv('cost_per_unit') ?>><?= $regErr('cost_per_unit') ?></label>
                <label class="pv-field" for="pr_currency"><?= __e('parts.f.currency') ?>
                    <select id="pr_currency" name="currency"<?= $regInv('currency') ?>>
                        <?php foreach (wcc_fx_txn_choices($pdo) as $cc): ?>
                        <option value="<?= $h($cc) ?>"<?= $cc === $regCur ? ' selected' : '' ?>><?= $h($cc) ?></option>
                        <?php endforeach; ?>
                    </select><?= $regErr('currency') ?></label>
                <label class="pv-field" for="pr_minimum_threshold"><?= __e('parts.f.minimum_threshold') ?>
                    <input type="number" id="pr_minimum_threshold" name="minimum_threshold" min="0" step="1" required value="<?= $regVal('minimum_threshold', '5') ?>"<?= $regInv('minimum_threshold') ?>><?= $regErr('minimum_threshold') ?></label>
                <label class="pv-field" for="pr_stock_level"><?= __e('parts.register.opening_stock') ?>
                    <input type="number" id="pr_stock_level" name="stock_level" min="0" step="1" value="<?= $regVal('stock_level', '0') ?>"<?= $regInv('stock_level') ?>><?= $regErr('stock_level') ?></label>
                <label class="pv-field" for="pr_primary_vendor_id"><?= __e('parts.f.primary_vendor_id') ?>
                    <select id="pr_primary_vendor_id" name="primary_vendor_id"<?= $regInv('primary_vendor_id') ?>>
                        <option value=""><?= __e('parts.vendor_none') ?></option>
                        <?php foreach ($vendors as $vid => $vname): ?>
                        <option value="<?= $h($vid) ?>"<?= (string)($regPosted['primary_vendor_id'] ?? '') === (string)$vid ? ' selected' : '' ?>><?= $h($vname) ?></option>
                        <?php endforeach; ?>
                    </select><?= $regErr('primary_vendor_id') ?></label>
            </div>
            <p class="pv-note"><?= __e('parts.register.note') ?></p>
            <div class="pv-form-actions"><button type="submit" class="pill-btn pill-success"><?= __e('parts.register.submit') ?></button></div>
        </form>
    </details>
    <form method="get" action="<?= $h($self) ?>" class="pv-filters">
        <?php if ($pg['q'] !== ''): ?><input type="hidden" name="q" value="<?= $h($pg['q']) ?>"><?php endif; ?>
        <label for="pvVendor"><?= __e('parts.filter.vendor') ?>
            <select id="pvVendor" name="vendor" data-cn="<?= WCC_CN ?>" data-on-change="this.form.requestSubmit()">
                <option value=""><?= __e('parts.filter.vendor_any') ?></option>
                <option value="none"<?= $filter['vendor'] === 'none' ? ' selected' : '' ?>><?= __e('parts.vendor_none') ?></option>
<?php foreach ($vendors as $vid => $vname): ?>
                <option value="<?= $h($vid) ?>"<?= $filter['vendor'] === (string)$vid ? ' selected' : '' ?>><?= $h($vname) ?></option>
<?php endforeach; ?>
            </select>
        </label>
        <label for="pvLife"><?= __e('parts.filter.life') ?>
            <select id="pvLife" name="life" data-cn="<?= WCC_CN ?>" data-on-change="this.form.requestSubmit()">
                <option value=""><?= __e('parts.filter.life_any') ?></option>
<?php foreach (WCC_PART_LIVE_LIFECYCLES as $lv): ?>
                <option value="<?= $h($lv) ?>"<?= $filter['life'] === $lv ? ' selected' : '' ?>><?= $h($lifeLabel($lv)) ?></option>
<?php endforeach; ?>
            </select>
        </label>
        <button type="submit" class="pill-btn pill-sm"><?= __e('parts.filter.apply') ?></button>
    </form>
<?php endif; ?>

    <div class="table-container">
        <?= wcc_pager_html($pg, $totalItems, 'parts') ?>
        <table class="data-table pv-table" id="partsTable">
            <thead>
                <tr>
                    <th class="pv-check"><span class="visually-hidden"><?= __e('parts.col.select') ?></span></th>
                    <th><?= __e('parts.col.code') ?></th>
                    <th><?= __e('parts.col.name') ?></th>
                    <th><?= __e('parts.col.desc') ?></th>
                    <th><?= __e('parts.col.vendor') ?></th>
                    <th><?= __e('parts.col.uom') ?></th>
                    <th><?= __e('parts.col.stock') ?></th>
                    <th><?= __e('parts.col.life') ?></th>
                    <th><?= __e('parts.col.actions') ?></th>
                </tr>
            </thead>
            <tbody>
<?php if ($rows === []): ?>
                <tr><td colspan="9" class="pv-empty"><?= __e('parts.empty') ?></td></tr>
<?php endif; ?>
<?php foreach ($rows as $r):
    $pid = (int)$r['part_id'];
    $life = (string)$r['lifecycle_status'];
?>
                <tr>
                    <td class="pv-check"><?php if (!$showObsolete): ?><input type="checkbox" class="batch-select" value="<?= $pid ?>" aria-label="<?= __e('batch.select_row', ['name' => (string)$r['part_name']]) ?>"><?php endif; ?></td>
                    <td class="pv-code"><?= $h($r['internal_code']) ?></td>
                    <td class="pv-name"><?= $h($r['part_name']) ?></td>
                    <td class="pv-desc"><?= $h((string)($r['standardized_desc'] ?? '') !== '' ? $r['standardized_desc'] : '—') ?></td>
                    <td><?= $h($r['vendor_name'] ?? '—') ?></td>
                    <td><?= $h($r['uom'] ?? '') ?></td>
                    <td class="pv-num"><?= (int)$r['stock_level'] ?> / <?= (int)$r['minimum_threshold'] ?></td>
                    <td><span class="pv-life <?= $h($lifeClass[$life] ?? '') ?>"><?= $h($lifeLabel($life)) ?></span></td>
                    <td><div class="pv-row-actions">
<?php if ($showObsolete): ?>
                        <form method="post" action="<?= $h($self) ?>">
                            <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>">
                            <input type="hidden" name="action" value="restore_part">
                            <input type="hidden" name="part_id" value="<?= $pid ?>">
                            <input type="hidden" name="back" value="<?= $h($backQs) ?>">
                            <button type="submit" class="pill-btn pill-sm pill-success"><?= __e('parts.restore') ?></button>
                        </form>
<?php else: ?>
                        <a class="pill-btn pill-sm pill-warning" href="<?= $h($self . '?' . http_build_query(['edit' => $pid]) . ($backQs !== '' ? '&' . $backQs : '')) ?>"><?= __e('parts.edit') ?></a>
                        <form method="post" action="<?= $h($self) ?>">
                            <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>">
                            <input type="hidden" name="action" value="retire_part">
                            <input type="hidden" name="part_id" value="<?= $pid ?>">
                            <input type="hidden" name="back" value="<?= $h($backQs) ?>">
                            <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa('parts.confirm_retire') ?>, <?= __jsa('parts.confirm_retire_title') ?>)"><?= __e('parts.retire') ?></button>
                        </form>
<?php endif; ?>
                    </div></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</main>
<?php if ($part === null): ?>
<?= wcc_pager_script($pg, $totalItems) ?>
<?php if (!$showObsolete):
    /* DR-01: the batch bar over the rows' boxes; lifecycle and automatic reorder only with batch_sensitive_fields */
    echo wcc_batch_bar_html('parts', wcc_part_batch_fields($pdo), ['standardized_desc', 'primary_vendor_id', 'lifecycle_status', 'uom'],
        true, can(WCC_BATCH_SENSITIVE_PERM), '#partsTable .batch-select'); ?>
<script nonce="<?= WCC_CN ?>">
/* the page's filters, as the batch bar's "all N matching" sends them (the server re-runs them) */
window.wccBatchFilter = function () {
    var p = new URL(window.location.href).searchParams;
    return { q: p.get('q') || '', vendor: p.get('vendor') || '', life: p.get('life') || '' };
};
</script>
<?php endif; ?>
<?php endif; ?>
</body>
</html>
