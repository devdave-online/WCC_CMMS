<?php
/**
 * Procurement - currencies and exchange rates (OP-47, register finding P3-46, migration 0067).
 *
 * The plant (base) currency, the currencies the site buys in, the exchange rates with their effective dates, and the
 * auto-approve policy - the owner's choice between ONE limit in the plant currency and a limit PER transaction
 * currency. Gated by manage_currencies (0063, default Admin): settings live with their domain, not behind
 * manage_settings. Every write goes through inc/currency.php, is audited (audit_log, DB clock) and is a POST with a
 * CSRF token followed by a redirect. Rates are only ever added - a correction is a newer rate - so the history of
 * what was in force on any day stays readable here.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('manage_currencies');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/currency.php';

$pdo = get_wcc_db_connection();
wcc_demo_guard_post(['add_rate' => 'Exchange rates', 'add_currency' => 'Currencies', 'toggle' => 'Currencies',
                     'set_plant' => 'Plant currency', 'policy' => 'Auto-approve policy']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = (string)($_POST['action'] ?? '');
    $errs = null;
    $ok = '';
    $pdo->beginTransaction();
    try {
        if ($action === 'add_rate') {
            $errs = wcc_fx_rate_add($pdo, $_POST);
            $ok = __('logi.currencies.rate_added', ['code' => strtoupper(trim((string)($_POST['currency_code'] ?? '')))]);
        } elseif ($action === 'add_currency') {
            $errs = wcc_fx_currency_add($pdo, $_POST);
            $ok = __('logi.currencies.currency_added', ['code' => strtoupper(trim((string)($_POST['currency_code'] ?? '')))]);
        } elseif ($action === 'toggle') {
            $errs = wcc_fx_currency_toggle($pdo, (string)($_POST['currency_code'] ?? ''));
            $ok = __('logi.currencies.currency_toggled', ['code' => strtoupper(trim((string)($_POST['currency_code'] ?? '')))]);
        } elseif ($action === 'set_plant') {
            $errs = wcc_fx_plant_set($pdo, (string)($_POST['plant_currency'] ?? ''), (string)($_POST['confirm'] ?? '') === '1');
            $ok = __('logi.currencies.plant_saved', ['code' => strtoupper(trim((string)($_POST['plant_currency'] ?? '')))]);
        } elseif ($action === 'policy') {
            $errs = wcc_fx_policy_save($pdo, $_POST);
            $ok = __('logi.currencies.policy_saved');
        } else {
            $errs = [__('logi.currencies.unknown_action')];
        }
        if ($errs) { $pdo->rollBack(); } else { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    $_SESSION['fx_notice'] = $errs ? ['err', implode(' ', $errs)] : ['ok', $ok];
    if ($errs && $action === 'add_rate') {
        $_SESSION['fx_form'] = array_intersect_key($_POST, array_flip(['currency_code', 'rate', 'effective_date', 'note']));
    }
    header('Location: /_logi/currencies.php');
    exit;
}
$notice = $_SESSION['fx_notice'] ?? null;
$form   = $_SESSION['fx_form'] ?? [];
unset($_SESSION['fx_notice'], $_SESSION['fx_form']);

$plant    = wcc_plant_currency($pdo);
$master   = wcc_currencies($pdo);
$today    = wcc_fx_today($pdo);
$mode     = wcc_fx_mode($pdo);
$limit    = wcc_fx_plant_limit($pdo);
$inForce  = [];
foreach (array_keys($master) as $code) {
    if ($code === $plant) { continue; }
    $r = wcc_fx_rate_in_force($pdo, (string)$code, $plant, $today);
    if ($r) { $inForce[(string)$code] = $r; }
}
$openOrders = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE fx_state IN ('indicative', 'rate_missing')")->fetchColumn();
$rateCodes = array_values(array_filter(array_keys($master), static fn($c) => $c !== $plant && (int)$master[$c]['is_active'] === 1));
$addable = array_values(array_diff(wcc_iso4217_codes(), array_keys($master)));

/* the history: every rate ever entered, newest first, optionally one currency */
$pg = wcc_page_params(50);
$ccy = strtoupper(trim((string)($_GET['ccy'] ?? '')));
if (!isset($master[$ccy])) { $ccy = ''; }
$where = $ccy !== '' ? ' WHERE r.currency_code = ?' : '';
$bind = $ccy !== '' ? [$ccy] : [];
$c = $pdo->prepare('SELECT COUNT(*) FROM exchange_rates r' . $where);
$c->execute($bind);
$total = (int)$c->fetchColumn();
$st = $pdo->prepare('SELECT r.*, u.username FROM exchange_rates r LEFT JOIN users u ON u.user_id = r.entered_by' . $where
    . ' ORDER BY r.effective_date DESC, r.rate_id DESC' . wcc_limit_clause($pg));
$st->execute($bind);
$history = $st->fetchAll(PDO::FETCH_ASSOC);

$f = static fn(string $k, string $d = ''): string => htmlspecialchars((string)($form[$k] ?? $d), ENT_QUOTES, 'UTF-8');
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');

$page_title = __('nav.currencies');
$extra_css = [wcc_asset('/css/pcm.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <div>
            <h1><?= __e('nav.currencies') ?></h1>
            <p><?= __e('logi.currencies.intro') ?></p>
        </div>
        <div class="pcm-toolbar">
            <?php if (can('approve_purchase_orders') || can('fulfill_purchase_orders')): ?>
            <a class="pill-btn" href="/_logi/purchase_orders.php">← <?= __e('logi.currencies.back_orders') ?></a>
            <?php endif; ?>
            <?php if (can('view_purchase_requests')): ?>
            <a class="pill-btn" href="/_logi/purchase_requests.php"><?= __e('logi.currencies.back_requests') ?></a>
            <?php endif; ?>
        </div>
    </header>

    <?php if (is_array($notice)): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status" id="fxNotice"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="fxPlantTitle">
        <h2 id="fxPlantTitle"><?= __e('logi.currencies.plant_title') ?> <span class="pcm-chip is-info" id="fxPlantCode"><?= htmlspecialchars($plant) ?></span></h2>
        <p><?= __e('logi.currencies.plant_text', ['code' => $plant]) ?></p>
        <form method="POST" action="/_logi/currencies.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="set_plant">
            <label><?= __e('logi.currencies.plant_new') ?>
                <select name="plant_currency" required>
                    <?php foreach (wcc_iso4217_codes() as $code): ?>
                    <option value="<?= htmlspecialchars($code) ?>"<?= $code === $plant ? ' selected' : '' ?>><?= htmlspecialchars($code . (!empty($master[$code]['label']) ? ' - ' . $master[$code]['label'] : '')) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <span class="hint"><?= __e('logi.currencies.plant_history') ?></span>
            <label class="check full"><input type="checkbox" name="confirm" value="1" required> <?= __e('logi.currencies.plant_confirm', ['n' => (string)$openOrders]) ?></label>
            <div class="full"><button type="submit" class="pill-btn pill-warning"><?= __e('logi.currencies.plant_save') ?></button></div>
        </form>
    </section>

    <section class="pcm-panel" aria-labelledby="fxPolicyTitle">
        <h2 id="fxPolicyTitle"><?= __e('logi.currencies.policy_title') ?> <span class="pcm-chip" id="fxModeChip" data-mode="<?= htmlspecialchars($mode) ?>"><?= __e($mode === 'currency' ? 'logi.currencies.mode_currency' : 'logi.currencies.mode_plant') ?></span></h2>
        <p><?= __e('logi.currencies.policy_text') ?></p>
        <form method="POST" action="/_logi/currencies.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="policy">
            <label class="check full"><input type="radio" name="mode" value="plant"<?= $mode === 'plant' ? ' checked' : '' ?>>
                <span><strong><?= __e('logi.currencies.mode_plant') ?></strong> - <?= __e('logi.currencies.mode_plant_desc', ['code' => $plant]) ?></span></label>
            <label class="check full"><input type="radio" name="mode" value="currency"<?= $mode === 'currency' ? ' checked' : '' ?>>
                <span><strong><?= __e('logi.currencies.mode_currency') ?></strong> - <?= __e('logi.currencies.mode_currency_desc') ?></span></label>
            <label><?= __e('logi.currencies.plant_limit', ['code' => $plant]) ?>
                <input type="text" inputmode="decimal" name="plant_limit" maxlength="16" pattern="[0-9]+([.,][0-9]{1,2})?" value="<?= htmlspecialchars($limit > 0 ? number_format($limit, 2, '.', '') : '0') ?>">
                <span class="hint"><?= __e('logi.currencies.plant_limit_hint') ?></span></label>
            <div class="full">
                <strong><?= __e('logi.currencies.limits_title') ?></strong>
                <span class="hint"><?= __e('logi.currencies.limits_hint') ?></span>
            </div>
            <?php foreach ($master as $code => $row): if ((int)$row['is_active'] !== 1 && $row['approve_limit'] === null) { continue; } ?>
            <label><?= __e('logi.currencies.limit_for', ['code' => (string)$code]) ?>
                <input type="text" inputmode="decimal" name="limit[<?= htmlspecialchars((string)$code) ?>]" maxlength="16" pattern="[0-9]*([.,][0-9]{1,2})?" value="<?= $row['approve_limit'] !== null ? htmlspecialchars(number_format((float)$row['approve_limit'], 2, '.', '')) : '' ?>" placeholder="<?= __e('logi.currencies.no_limit') ?>"></label>
            <?php endforeach; ?>
            <p class="full pcm-empty"><?= __e('logi.currencies.missing_rate_rule') ?></p>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('logi.currencies.policy_save') ?></button></div>
        </form>
    </section>

    <section class="pcm-panel" aria-labelledby="fxCurTitle">
        <h2 id="fxCurTitle"><?= __e('logi.currencies.list_title') ?> <span class="pcm-chip"><?= count($master) ?></span></h2>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack" id="fxCurrencyTable">
            <thead><tr>
                <th><?= __e('logi.currencies.c_code') ?></th>
                <th><?= __e('logi.currencies.c_rate', ['plant' => $plant]) ?></th>
                <th><?= __e('logi.currencies.c_limit') ?></th>
                <th><?= __e('logi.currencies.c_actions') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($master as $code => $row): $code = (string)$code; ?>
                <tr data-code="<?= htmlspecialchars($code) ?>"<?= (int)$row['is_active'] === 1 ? '' : ' class="is-inactive"' ?>>
                    <td data-label="<?= __e('logi.currencies.c_code') ?>"><strong><?= htmlspecialchars($code) ?></strong>
                        <?php if (!empty($row['label'])): ?> <span class="pcm-empty"><?= htmlspecialchars((string)$row['label']) ?></span><?php endif; ?>
                        <?php if ($code === $plant): ?> <span class="pcm-chip is-info"><?= __e('logi.currencies.is_plant') ?></span><?php endif; ?>
                        <?php if ((int)$row['is_active'] !== 1): ?> <span class="pcm-chip"><?= __e('logi.currencies.inactive') ?></span><?php endif; ?></td>
                    <td data-label="<?= __e('logi.currencies.c_rate', ['plant' => $plant]) ?>" class="fx-in-force">
                        <?php if ($code === $plant): ?>—
                        <?php elseif (isset($inForce[$code])): ?>
                            <span data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;"><?= __e('logi.fx.line_rate', ['from' => $code, 'rate' => wcc_fx_rate_label((float)$inForce[$code]['rate']), 'to' => $plant]) ?></span>
                            <br><span class="pcm-empty"><?= __e('logi.currencies.since', ['date' => (string)$inForce[$code]['effective_date']]) ?></span>
                        <?php else: ?>
                            <span class="pcm-chip is-err"><?= __e('logi.currencies.no_rate') ?></span>
                        <?php endif; ?></td>
                    <td data-label="<?= __e('logi.currencies.c_limit') ?>" class="pcm-num"><?= $row['approve_limit'] !== null ? htmlspecialchars(wcc_fx_money((float)$row['approve_limit'], $code)) : '—' ?></td>
                    <td data-label="<?= __e('logi.currencies.c_actions') ?>" class="pcm-row-actions">
                        <?php if ($code !== $plant && $row['created_at'] !== null): ?>
                        <form method="POST" action="/_logi/currencies.php" class="pcm-inline-form">
                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="currency_code" value="<?= htmlspecialchars($code) ?>">
                            <button type="submit" class="pill-btn pill-sm"><?= __e((int)$row['is_active'] === 1 ? 'logi.currencies.deactivate' : 'logi.currencies.activate') ?></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <form method="POST" action="/_logi/currencies.php" class="pcm-toolbar" id="fxAddCurrency">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="add_currency">
            <label><?= __e('logi.currencies.add_code') ?>
                <select name="currency_code" required>
                    <?php foreach ($addable as $code): ?><option value="<?= htmlspecialchars($code) ?>"><?= htmlspecialchars($code) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('logi.currencies.add_label') ?>
                <input type="text" name="label" maxlength="60"></label>
            <button type="submit" class="pill-btn pill-info"><?= __e('logi.currencies.add_currency') ?></button>
        </form>
    </section>

    <section class="pcm-panel" aria-labelledby="fxRateTitle">
        <h2 id="fxRateTitle"><?= __e('logi.currencies.rate_title') ?></h2>
        <?php if ($rateCodes === []): ?>
            <p class="pcm-empty"><?= __e('logi.currencies.rate_none_yet') ?></p>
        <?php else: ?>
        <form method="POST" action="/_logi/currencies.php" class="pcm-form" id="fxAddRate">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="add_rate">
            <label><?= __e('logi.currencies.r_currency') ?>
                <select name="currency_code" required>
                    <?php foreach ($rateCodes as $code): ?><option value="<?= htmlspecialchars($code) ?>"<?= ($form['currency_code'] ?? '') === $code ? ' selected' : '' ?>><?= htmlspecialchars($code) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('logi.currencies.r_rate', ['plant' => $plant]) ?>
                <input type="text" inputmode="decimal" name="rate" required maxlength="24" pattern="[0-9]+([.,][0-9]{1,10})?" value="<?= $f('rate') ?>">
                <span class="hint"><?= __e('logi.currencies.r_rate_hint', ['plant' => $plant]) ?></span></label>
            <label><?= __e('logi.currencies.r_date') ?>
                <input type="date" name="effective_date" required value="<?= $f('effective_date', $today) ?>">
                <span class="hint"><?= __e('logi.currencies.r_date_hint') ?></span></label>
            <label><?= __e('logi.currencies.r_note') ?>
                <input type="text" name="note" maxlength="255" value="<?= $f('note') ?>"></label>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('logi.currencies.r_add') ?></button>
                <span class="hint"><?= __e('logi.currencies.r_never_overwritten') ?></span></div>
        </form>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="fxHistTitle">
        <h2 id="fxHistTitle"><?= __e('logi.currencies.hist_title') ?> <span class="pcm-chip"><?= $total ?></span></h2>
        <form method="GET" action="/_logi/currencies.php" class="pcm-toolbar">
            <label><?= __e('logi.currencies.r_currency') ?>
                <select name="ccy">
                    <option value=""><?= __e('logi.currencies.all') ?></option>
                    <?php foreach (array_keys($master) as $code): ?><option value="<?= htmlspecialchars((string)$code) ?>"<?= $ccy === $code ? ' selected' : '' ?>><?= htmlspecialchars((string)$code) ?></option><?php endforeach; ?>
                </select></label>
            <button type="submit" class="pill-btn pill-sm"><?= __e('logi.currencies.filter') ?></button>
        </form>
        <?php if ($history === []): ?>
            <p class="pcm-empty"><?= __e('logi.currencies.hist_empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack" id="fxRateHistory">
            <thead><tr>
                <th><?= __e('logi.currencies.h_rate') ?></th>
                <th><?= __e('logi.currencies.h_from') ?></th>
                <th><?= __e('logi.currencies.h_entered') ?></th>
                <th><?= __e('logi.currencies.h_note') ?></th>
                <th><?= __e('logi.currencies.h_state') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($history as $h):
                $isNow = isset($inForce[(string)$h['currency_code']]) && (int)$inForce[(string)$h['currency_code']]['rate_id'] === (int)$h['rate_id'];
                $state = (string)$h['plant_currency'] !== $plant ? 'old_plant' : ($isNow ? 'in_force' : ((string)$h['effective_date'] > $today ? 'scheduled' : 'superseded'));
                $chip = ['in_force' => 'is-ok', 'scheduled' => 'is-info', 'superseded' => '', 'old_plant' => 'is-warn'][$state];
                $stateText = ['in_force' => __('logi.currencies.state_in_force'), 'scheduled' => __('logi.currencies.state_scheduled'),
                              'superseded' => __('logi.currencies.state_superseded'), 'old_plant' => __('logi.currencies.state_old_plant')][$state]; ?>
                <tr data-rate-id="<?= (int)$h['rate_id'] ?>" data-state="<?= $state ?>"<?= $isNow ? ' class="is-current"' : '' ?>>
                    <td data-label="<?= __e('logi.currencies.h_rate') ?>"><span data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;"><?= __e('logi.fx.line_rate', ['from' => (string)$h['currency_code'], 'rate' => wcc_fx_rate_label((float)$h['rate']), 'to' => (string)$h['plant_currency']]) ?></span></td>
                    <td data-label="<?= __e('logi.currencies.h_from') ?>"><?= htmlspecialchars((string)$h['effective_date']) ?></td>
                    <td data-label="<?= __e('logi.currencies.h_entered') ?>"><?= htmlspecialchars((string)($h['username'] ?? '—')) ?><br><span class="pcm-empty"><?= htmlspecialchars((string)$h['entered_at']) ?></span></td>
                    <td data-label="<?= __e('logi.currencies.h_note') ?>"><?= htmlspecialchars((string)($h['note'] ?? '')) ?></td>
                    <td data-label="<?= __e('logi.currencies.h_state') ?>"><span class="pcm-chip <?= $chip ?>"><?= htmlspecialchars($stateText) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?= wcc_pager_html($pg, $total, 'rates') ?>
        <?php endif; ?>
    </section>

    <details class="pcm-how">
        <summary><h2><?= __e('logi.currencies.how_title') ?></h2></summary>
        <p><?= __e('logi.currencies.how_txn') ?></p>
        <p><?= __e('logi.currencies.how_rates') ?></p>
        <p><?= __e('logi.currencies.how_fixed') ?></p>
        <p><?= __e('logi.currencies.how_missing') ?></p>
        <p><?= __e('logi.currencies.how_legacy') ?></p>
    </details>
</main>
</body>
</html>
