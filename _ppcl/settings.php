<?php
/**
 * Process Parameters (PPCL) - module settings: the record counter (read-only), how long records are kept, and the finished
 * checklists to Excel every night (OP-115, inc/ppcl_nightly.php), the PDF program and the network printers (OP-111, inc/ppcl_print.php).
 * ppcl.settings. Stored in app_settings (ppcl.record_seq, ppcl.retention_years, ppcl.nightly_*, ppcl.pdf_program,
 * ppcl.print_any_address) through inc/module_settings.php, the printers in ppcl_s_printers;
 * a change is audited as settings.update.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.settings');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_data.php';
require_once __DIR__ . '/../inc/ppcl_nightly.php';   /* OP-115 */
require_once __DIR__ . '/../inc/ppcl_print.php';   /* OP-111 */

$pdo = get_wcc_db_connection();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $actor = ppcl_current_user();
    if (!is_array($actor)) {
        $_SESSION['ppcl_notice'] = ['err', __('modadmin.no_actor')];
    } elseif (($_POST['action'] ?? '') === 'save') {
        $r = ppcl_settings_save($pdo, $actor, (string)($_POST['retention_years'] ?? ''));
        if ($r['ok']) {
            $_SESSION['ppcl_notice'] = ['ok', __($r['changed'] ? 'ppcl.settings.saved' : 'ppcl.settings.unchanged')];
        } else {
            $_SESSION['ppcl_notice'] = ['err', $r['error']];
            $_SESSION['ppcl_form'] = ['retention_years' => (string)($_POST['retention_years'] ?? '')];
        }
    } elseif (($_POST['action'] ?? '') === 'nightly_save') {   /* OP-115 */
        $text = static fn(string $k): string => is_string($_POST[$k] ?? null) ? (string)$_POST[$k] : '';
        $in = ['on' => $text('nightly_on') === '1', 'dir' => $text('nightly_dir'), 'per' => $text('nightly_per'), 'voided' => $text('nightly_voided') === '1'];
        $r = ppcl_nightly_save($pdo, $actor, $in);
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __($r['changed'] ? 'ppcl.settings.saved' : 'ppcl.settings.unchanged')] : ['err', $r['error']];
        if (!$r['ok']) { $_SESSION['ppcl_form'] = ['nightly' => $in]; }
        $to = '#ppclNightly';
    } elseif (($_POST['action'] ?? '') === 'nightly_run') {
        @set_time_limit(300);
        $r = ppcl_nightly_run($pdo, date('Y-m-d', (int)strtotime('yesterday')), 'now', $actor);
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', $r['files'] === [] ? __('ppcl.nightly.ran_none') : __n('ppcl.nightly.ran', count($r['files']))] : ['err', ppcl_nightly_error_text($r['error'])];
        $to = '#ppclNightly';
    } elseif (str_starts_with((string)($_POST['action'] ?? ''), 'print')) {   /* OP-111 */
        $text = static fn(string $k): string => is_string($_POST[$k] ?? null) ? (string)$_POST[$k] : '';
        $pid = max(0, (int)$text('printer_id'));
        $to = '#ppclPrint';
        if ($text('action') === 'print_save') {
            $r = ppcl_print_save($pdo, $actor, $text('pdf_program'), $text('print_any_address') === '1');
            $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __($r['changed'] ? 'ppcl.settings.saved' : 'ppcl.settings.unchanged')] : ['err', $r['error']];
            if (!$r['ok']) { $_SESSION['ppcl_form'] = ['program' => $text('pdf_program')]; }
        } elseif ($text('action') === 'printer_save') {
            $in = ['name' => $text('name'), 'host' => $text('host'), 'kind' => $text('kind'), 'paper' => $text('paper'), 'colour' => $text('colour') === '1', 'two_sided' => $text('two_sided') === '1'];
            $r = ppcl_printer_save($pdo, $actor, $pid, $in);
            $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __('ppcl.print.printer_saved')] : ['err', $r['error']];
            if (!$r['ok']) { $_SESSION['ppcl_form'] = ['printer' => $in + ['printer_id' => $pid]]; $to = '#ppclPrinterForm'; }
        } elseif ($text('action') === 'printer_delete') {
            $_SESSION['ppcl_notice'] = ppcl_printer_delete($pdo, $actor, $pid) ? ['ok', __('ppcl.print.printer_removed')] : ['err', ppcl_print_error_text('printer')];
        } elseif ($text('action') === 'printer_test') {
            @set_time_limit(180);
            $pr = ppcl_printer($pdo, $pid);
            session_write_close();
            $state = $pr === null ? 'printer' : ppcl_print_to($pdo, $actor, $pr, ppcl_print_test_page((string)$pr['name'], (string)$pr['paper']), __('ppcl.print.test_title'), false);
            @session_start();
            $_SESSION['ppcl_notice'] = $state === 'sent' ? ['ok', __('ppcl.print.sent', ['name' => (string)($pr['name'] ?? '')])] : ['err', ppcl_print_error_text($state)];
        }
    }
    header('Location: /_ppcl/settings.php' . ($to ?? ''));
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
$form = $_SESSION['ppcl_form'] ?? null;
unset($_SESSION['ppcl_notice'], $_SESSION['ppcl_form']);

$cur = ppcl_settings_current($pdo);
$years = is_array($form) && isset($form['retention_years']) ? (string)$form['retention_years'] : (string)$cur['retention_years'];
$nightly = ppcl_nightly_settings($pdo);
$nf = is_array($form) && isset($form['nightly']) ? (array)$form['nightly'] : $nightly;   /* what was typed, after an error */
$last = $nightly['last'];
$e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
/* OP-111 */
$printSet = ppcl_print_settings($pdo);
$programUsed = wcc_pdf_program($printSet['program']);
$printers = ppcl_printers($pdo);
$editId = is_string($_GET['printer'] ?? null) ? (int)$_GET['printer'] : 0;
$pf = is_array($form) && isset($form['printer']) ? (array)$form['printer'] : ($editId > 0 ? ppcl_printer($pdo, $editId) : null);
$pf ??= ['printer_id' => 0, 'name' => '', 'host' => '', 'kind' => 'ipp', 'paper' => 'A4', 'colour' => 0, 'two_sided' => 0];
$dt = static fn(string $f, mixed $v): string => is_string($v) && strtotime($v) !== false ? wcc_date($f, (int)strtotime($v)) : '—';

$page_title = __('ppcl.page.settings');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/module-admin.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('ppcl.page.settings') ?></h1>
        <p><?= __e('ppcl.settings.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclSeq">
        <h2 id="ppclSeq"><?= __e('ppcl.settings.counter') ?></h2>
        <dl class="pcm-facts">
            <dt><?= __e('ppcl.settings.counter_last') ?></dt>
            <dd><strong class="pcm-num" id="ppclRecordSeq"><?= (int)$cur['record_seq'] ?></strong></dd>
            <dt><?= __e('ppcl.settings.counter_next') ?></dt>
            <dd><span class="pcm-num"><?= (int)$cur['record_seq'] + 1 ?></span></dd>
        </dl>
        <p class="pcm-empty mad-gap"><?= __e('ppcl.settings.counter_hint') ?></p>
    </section>

    <section class="pcm-panel" aria-labelledby="ppclRetention">
        <h2 id="ppclRetention"><?= __e('ppcl.settings.retention') ?></h2>
        <form method="POST" action="/_ppcl/settings.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save">
            <label><?= __e('ppcl.settings.retention_years') ?>
                <input type="number" name="retention_years" min="1" max="30" step="1" required value="<?= htmlspecialchars($years, ENT_QUOTES, 'UTF-8') ?>">
                <span class="hint"><?= __e('ppcl.settings.retention_hint') ?></span></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('ppcl.settings.save') ?></button>
            </div>
        </form>
    </section>

    <section class="pcm-panel" id="ppclNightly" aria-labelledby="ppclNightlyH">
        <h2 id="ppclNightlyH"><?= __e('ppcl.nightly.title') ?> <span class="pcm-chip <?= $nightly['on'] ? 'is-ok' : '' ?>"><?= __e($nightly['on'] ? 'ppcl.nightly.is_on' : 'ppcl.nightly.is_off') ?></span></h2>
        <p class="pcm-empty"><?= __e('ppcl.nightly.intro') ?></p>
        <form method="POST" action="/_ppcl/settings.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $e(wcc_csrf_token()) ?>">
            <input type="hidden" name="action" value="nightly_save">
            <label class="check full"><input type="checkbox" name="nightly_on" value="1" <?= !empty($nf['on']) ? 'checked' : '' ?>> <?= __e('ppcl.nightly.on') ?></label>
            <label class="full"><?= __e('ppcl.nightly.dir') ?>
                <input type="text" name="nightly_dir" maxlength="<?= PPCL_NIGHTLY_DIR_MAX ?>" value="<?= $e($nf['dir'] ?? '') ?>" dir="ltr" autocomplete="off" spellcheck="false">
                <span class="hint"><?= __e('ppcl.nightly.dir_hint') ?></span></label>
            <label><?= __e('ppcl.nightly.per') ?>
                <select name="nightly_per">
                    <option value="day" <?= ($nf['per'] ?? '') !== 'checklist' ? 'selected' : '' ?>><?= __e('ppcl.nightly.per_day') ?></option>
                    <option value="checklist" <?= ($nf['per'] ?? '') === 'checklist' ? 'selected' : '' ?>><?= __e('ppcl.nightly.per_checklist') ?></option>
                </select></label>
            <label class="check full"><input type="checkbox" name="nightly_voided" value="1" <?= !empty($nf['voided']) ? 'checked' : '' ?>> <?= __e('ppcl.nightly.voided') ?></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('ppcl.settings.save') ?></button>
            </div>
        </form>
        <h3 class="pcm-sub mad-gap"><?= __e('ppcl.nightly.last') ?></h3>
        <?php if ($last === null): ?>
        <p class="pcm-empty"><?= __e('ppcl.nightly.never') ?></p>
        <?php else: ?>
        <dl class="pcm-facts" id="ppclNightlyLast">
            <dt><?= __e('ppcl.nightly.last_at') ?></dt><dd><?= $e($dt('j M Y H:i', $last['at'] ?? null)) ?> <span class="pcm-empty"><?= __e(($last['mode'] ?? '') === 'now' ? 'ppcl.nightly.by_button' : 'ppcl.nightly.by_task') ?></span></dd>
            <dt><?= __e('ppcl.nightly.last_day') ?></dt><dd><?= $e($dt('j M Y', $last['day'] ?? null)) ?></dd>
            <dt><?= __e('ppcl.nightly.last_result') ?></dt><dd><span class="pcm-chip <?= !empty($last['ok']) ? 'is-ok' : 'is-err' ?>"><?= __e(!empty($last['ok']) ? 'ppcl.nightly.worked' : 'ppcl.nightly.failed') ?></span><?php if (empty($last['ok'])): ?> <?= $e(ppcl_nightly_error_text((string)($last['error'] ?? ''))) ?><?php endif; ?></dd>
            <dt><?= __e('ppcl.nightly.last_files') ?></dt><dd class="pcm-num"><?= (int)($last['files'] ?? 0) ?></dd>
            <dt><?= __e('ppcl.nightly.last_records') ?></dt><dd class="pcm-num"><?= (int)($last['records'] ?? 0) ?></dd>
        </dl>
        <?php endif; ?>
        <?php if ($nightly['on']): ?>
        <form method="POST" action="/_ppcl/settings.php" class="pcm-toolbar mad-gap">
            <input type="hidden" name="csrf" value="<?= $e(wcc_csrf_token()) ?>">
            <input type="hidden" name="action" value="nightly_run">
            <button type="submit" class="pill-btn pill-info"><?= __e('ppcl.nightly.run_now') ?></button>
        </form>
        <?php endif; ?>
        <h3 class="pcm-sub mad-gap"><?= __e('ppcl.nightly.command') ?></h3>
        <p class="pcm-empty"><?= __e('ppcl.nightly.command_hint') ?></p>
        <p dir="ltr"><code class="mad-code" id="ppclNightlyCommand"><?= $e(ppcl_nightly_command()) ?></code></p>
    </section>

    <section class="pcm-panel" id="ppclPrint" aria-labelledby="ppclPrintH">
        <h2 id="ppclPrintH"><?= __e('ppcl.print.title') ?></h2>
        <p class="pcm-empty"><?= __e('ppcl.print.intro') ?></p>
        <form method="POST" action="/_ppcl/settings.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $e(wcc_csrf_token()) ?>">
            <input type="hidden" name="action" value="print_save">
            <label class="full"><?= __e('ppcl.print.program') ?>
                <input type="text" name="pdf_program" maxlength="255" value="<?= $e(is_array($form) && isset($form['program']) ? $form['program'] : $printSet['program']) ?>" dir="ltr" autocomplete="off" spellcheck="false">
                <span class="hint"><?= __e('ppcl.print.program_hint') ?></span></label>
            <p class="full pcm-empty" id="ppclPdfProgram"><?php if ($programUsed !== ''): ?><span class="pcm-chip is-ok"><?= __e('ppcl.print.program_found') ?></span> <code class="mad-code" dir="ltr"><?= $e($programUsed) ?></code>
                <?php else: ?><span class="pcm-chip is-err"><?= __e('ppcl.print.program_none') ?></span> <?= __e('ppcl.print.err_program') ?><?php endif; ?></p>
            <label class="check full"><input type="checkbox" name="print_any_address" value="1" <?= $printSet['any'] ? 'checked' : '' ?>> <?= __e('ppcl.print.any') ?></label>
            <p class="full hint"><?= __e('ppcl.print.any_hint') ?></p>
            <div class="full pcm-toolbar"><button type="submit" class="pill-btn pill-success"><?= __e('ppcl.settings.save') ?></button></div>
        </form>

        <h3 class="pcm-sub mad-gap"><?= __e('ppcl.print.printers') ?></h3>
        <?php if ($printers === []): ?>
        <p class="pcm-empty"><?= __e('ppcl.print.none') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack" id="ppclPrinters">
                <thead><tr><th><?= __e('ppcl.print.name') ?></th><th><?= __e('ppcl.print.host') ?></th><th><?= __e('ppcl.print.kind') ?></th><th><?= __e('ppcl.print.paper') ?></th><th><?= __e('ppcl.print.actions') ?></th></tr></thead>
                <tbody>
                <?php foreach ($printers as $pr): ?>
                    <tr>
                        <td data-label="<?= __e('ppcl.print.name') ?>"><strong><?= $e($pr['name']) ?></strong></td>
                        <td data-label="<?= __e('ppcl.print.host') ?>"><span dir="ltr"><?= $e($pr['host']) ?></span></td>
                        <td data-label="<?= __e('ppcl.print.kind') ?>"><?= __e($pr['kind'] === 'raw' ? 'ppcl.print.kind_raw' : 'ppcl.print.kind_ipp') ?></td>
                        <td data-label="<?= __e('ppcl.print.paper') ?>"><?= $e($pr['paper']) ?><br><span class="pcm-empty"><?= __e((int)$pr['colour'] === 1 ? 'ppcl.print.colour' : 'ppcl.print.black') ?>, <?= __e((int)$pr['two_sided'] === 1 ? 'ppcl.print.two_sided' : 'ppcl.print.one_sided') ?></span></td>
                        <td data-label="<?= __e('ppcl.print.actions') ?>">
                            <div class="pcm-row-actions">
                                <form method="POST" action="/_ppcl/settings.php">
                                    <input type="hidden" name="csrf" value="<?= $e(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="printer_test"><input type="hidden" name="printer_id" value="<?= (int)$pr['printer_id'] ?>">
                                    <button type="submit" class="pill-btn pill-sm pill-info"><?= __e('ppcl.print.test') ?></button>
                                </form>
                                <a class="pill-btn pill-sm" href="/_ppcl/settings.php?printer=<?= (int)$pr['printer_id'] ?>#ppclPrinterForm"><?= __e('ppcl.print.change') ?></a>
                                <form method="POST" action="/_ppcl/settings.php">
                                    <input type="hidden" name="csrf" value="<?= $e(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="printer_delete"><input type="hidden" name="printer_id" value="<?= (int)$pr['printer_id'] ?>">
                                    <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppcl.print.remove_confirm', ['name' => $pr['name']]) ?>, <?= __jsa('ppcl.print.remove') ?>)"><?= __e('ppcl.print.remove') ?></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <h3 class="pcm-sub mad-gap" id="ppclPrinterForm"><?= __e((int)$pf['printer_id'] > 0 ? 'ppcl.print.change_title' : 'ppcl.print.add_title') ?></h3>
        <form method="POST" action="/_ppcl/settings.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $e(wcc_csrf_token()) ?>">
            <input type="hidden" name="action" value="printer_save">
            <input type="hidden" name="printer_id" value="<?= (int)$pf['printer_id'] ?>">
            <label><?= __e('ppcl.print.name') ?>
                <input type="text" name="name" maxlength="80" required value="<?= $e($pf['name']) ?>"></label>
            <label><?= __e('ppcl.print.host') ?>
                <input type="text" name="host" maxlength="253" required value="<?= $e($pf['host']) ?>" dir="ltr" autocomplete="off" spellcheck="false">
                <span class="hint"><?= __e('ppcl.print.host_hint') ?></span></label>
            <label><?= __e('ppcl.print.kind') ?>
                <select name="kind">
                    <option value="ipp" <?= $pf['kind'] !== 'raw' ? 'selected' : '' ?>><?= __e('ppcl.print.kind_ipp') ?></option>
                    <option value="raw" <?= $pf['kind'] === 'raw' ? 'selected' : '' ?>><?= __e('ppcl.print.kind_raw') ?></option>
                </select>
                <span class="hint"><?= __e('ppcl.print.kind_hint') ?></span></label>
            <label><?= __e('ppcl.print.paper') ?>
                <select name="paper"><?php foreach (array_keys(WCC_PDF_PAPERS) as $o): ?><option value="<?= $o ?>" <?= $pf['paper'] === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></label>
            <label class="check"><input type="checkbox" name="colour" value="1" <?= !empty($pf['colour']) ? 'checked' : '' ?>> <?= __e('ppcl.print.colour') ?></label>
            <label class="check"><input type="checkbox" name="two_sided" value="1" <?= !empty($pf['two_sided']) ? 'checked' : '' ?>> <?= __e('ppcl.print.two_sided') ?></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e((int)$pf['printer_id'] > 0 ? 'ppcl.settings.save' : 'ppcl.print.add') ?></button>
                <?php if ((int)$pf['printer_id'] > 0): ?><a class="pill-btn" href="/_ppcl/settings.php#ppclPrint"><?= __e('btn.cancel') ?></a><?php endif; ?>
            </div>
        </form>
    </section>
</main>
</body>
</html>
