<?php
/**
 * Process Parameters (PPCL) - one registered checklist, as registered: the header, every parameter set with its
 * readings against their limits, the engineers' approvals (and whether the server verified them), notes, the
 * signatures (OP-12: each set's own and its engineers', the record's sign-off - each with who and when; a set that
 * carries none says when it was completed), the "over the expected rate" flag, and the void manifestation. Printable from the page itself (@media print in css/ppcl-records.css).
 * The files a device attached to the record (api/ppcl/attachments.php, entity type 'record') are listed with a link
 * to that endpoint's download, which applies this page's own rule (ppcl.records.view or ppcl.execute) - OP-17.
 *
 *   /_ppcl/record.php?id=<record id>[&back=/_ppcl/records.php?...]
 *
 * Writes (POST + CSRF, PRG):
 *   action=void    ppcl.records.void (2026-10-14; the API's rule too), a reason of 5+ characters, a record not void yet -
 *                  the void panel is shown only to holders
 *   action=void_note  ppcl.records.void, a record that is already void (OP-53): a later reason, 5-500 characters, is added
 *                  to its void history - the void itself never changes
 *   action=delete  ppcl.data, a record that is already void - permanent
 * Logic and rules: inc/ppcl_records.php.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppcl.records.view') && !can('ppcl.execute')) { require_perm('ppcl.records.view'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_records.php';
require_once __DIR__ . '/../inc/ppcl_overrate.php';
require_once __DIR__ . '/../inc/ppcl_history.php';   /* OP-112 */
require_once __DIR__ . '/../inc/ppcl_print.php';   /* OP-111 */

$pdo   = get_wcc_db_connection();
$actor = ppcl_current_user();
$mayVoid   = ppcl_records_may_void($actor);
$mayDelete = ppcl_records_may_delete($actor);
$backOf = static function ($v): string {
    $v = is_string($v) ? $v : '';
    /* the register, Coverage or Analytics - the pages that link to a record */
    return preg_match('#^/_ppcl/(records|coverage|analytics)\.php(\?[A-Za-z0-9_=&%.+\-]*)?$#', $v) ? $v : '/_ppcl/records.php';
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $id = is_string($_POST['id'] ?? null) ? (string)$_POST['id'] : '';
    $back = $backOf($_POST['back'] ?? '');
    $action = (string)($_POST['action'] ?? '');
    $self = '/_ppcl/record.php?id=' . rawurlencode($id) . '&back=' . rawurlencode($back);
    if ($action === 'void') {
        if (!$mayVoid) { require_perm('ppcl.records.void'); }   /* the standard 403; the domain function refuses as well */
        $r = ppcl_records_void($pdo, $actor, $id, is_string($_POST['reason'] ?? null) ? (string)$_POST['reason'] : '');
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __('ppcl.records.voided_ok', ['no' => $r['number']])] : ['err', $r['error']];
        header('Location: ' . $self);
        exit;
    }
    if ($action === 'void_note') {
        /* OP-53: a void record is never voided again; a later reason goes into its void history */
        if (!$mayVoid) { require_perm('ppcl.records.void'); }
        $r = ppcl_records_add_void_note($pdo, $actor, $id, is_string($_POST['reason'] ?? null) ? (string)$_POST['reason'] : '');
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __('ppcl.records.void_note_ok', ['no' => $r['number']])] : ['err', $r['error']];
        header('Location: ' . $self);
        exit;
    }
    if ($action === 'delete') {
        if (!$mayDelete) { require_perm('ppcl.data'); }
        $r = ppcl_records_delete($pdo, $actor, $id);
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __('ppcl.records.deleted_ok', ['no' => $r['number']])] : ['err', $r['error']];
        header('Location: ' . ($r['ok'] ? $back : $self));
        exit;
    }
    $_SESSION['ppcl_notice'] = ['err', __('ppcl.records.err_action')];
    header('Location: ' . $self);
    exit;
}

$id = is_string($_GET['id'] ?? null) ? (string)$_GET['id'] : '';
$back = $backOf($_GET['back'] ?? '');
$got = ppcl_record_get($pdo, $id);
if ($got === null) {
    wcc_user_error(__('ppcl.records.err_not_found'), '', 404);
}
$notice = $_SESSION['ppcl_notice'] ?? null;
unset($_SESSION['ppcl_notice']);

$row = $got['row'];
$rec = $got['rec'];
$voided = $got['voided'];
$h = isset($rec['hierarchy']) && is_array($rec['hierarchy']) ? $rec['hierarchy'] : [];
$s = static fn($v): string => ppcl_rec_str($v);
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$when = static fn(string $iso): string => $iso !== '' && strtotime($iso) !== false ? wcc_date('j M Y H:i', (int)strtotime($iso)) : ($iso !== '' ? $iso : '—');
$dash = static fn(string $v): string => $v !== '' ? htmlspecialchars($v, ENT_QUOTES, 'UTF-8') : '—';
$number = (string)$row['record_number'];
$status = (string)($row['overall_status'] ?? '');
$statusChip = static function (string $st) use ($e): string {
    if ($st === 'PASS') { return '<span class="pcm-chip is-ok">' . __e('ppcl.records.st.pass') . '</span>'; }
    if ($st === 'FAIL') { return '<span class="pcm-chip is-err">' . __e('ppcl.records.st.fail') . '</span>'; }
    if ($st === 'N/A') { return '<span class="pcm-chip">' . __e('ppcl.records.st.na') . '</span>'; }
    return '<span class="pcm-chip">' . ($st !== '' ? $e($st) : '—') . '</span>';
};
$sigHtml = static function ($sig, string $alt) use ($e, $s, $when): string {
    if (is_array($sig)) {   /* an older studio shape: who signed and when, no image */
        $by = $s($sig['signedBy'] ?? null);
        $at = $s($sig['signedAt'] ?? null);
        return '<p class="ppcl-rec-sig-text">' . ($by !== '' ? $e($by) : '—') . ($at !== '' ? ' · <span class="pcm-num">' . $e($when($at)) . '</span>' : '') . '</p>';
    }
    if ($sig === null || $sig === '' || $sig === false) { return '<p class="pcm-empty">' . __e('ppcl.records.no_signature') . '</p>'; }
    $src = ppcl_signature_src($sig);
    if ($src === null) { return '<p class="pcm-chip is-err ppcl-rec-sig-bad">' . __e('ppcl.records.sig_rejected') . '</p>'; }
    return '<img class="ppcl-rec-sig" src="' . $e($src) . '" alt="' . $e($alt) . '">';
};

$path = ppcl_record_path($h);
$lineLabel = $s($rec['productionLineName'] ?? null) !== '' ? $s($rec['productionLineName'] ?? null) : (string)($row['production_line_name'] ?? '');
if ($s($rec['productionLineCode'] ?? null) !== '') { $lineLabel .= ($lineLabel !== '' ? ' ' : '') . '(' . $s($rec['productionLineCode']) . ')'; }
$groups = ppcl_record_groups($rec);
$overrides = ppcl_record_overrides($rec);
/* signatures (OP-12): a drawing is a non-empty string (an image, or refused when it is not one) or the studio's {signedBy, signedAt} */
$hasSig = static fn($v): bool => (is_string($v) && trim($v) !== '') || (is_array($v) && $v !== []);
$recSig = $rec['signature'] ?? null;
$overRate = ppcl_rate_of_record($rec);
$voidInfo = $voided ? ppcl_record_void_info($pdo, (string)$row['id'], $rec) : null;
$voidNotes = $voided ? ppcl_record_void_notes($pdo, (string)$row['id']) : [];   /* OP-53: reasons added after the void */
$registeredBy = ppcl_record_registered_by($pdo, $rec);
$reaction = $s($rec['reactionNote'] ?? null) !== '' ? $s($rec['reactionNote'] ?? null) : $s($rec['correctiveAction'] ?? null);
$notes = $s($rec['notes'] ?? null);
/* files a device attached to this record (api/ppcl/attachments.php), read through that endpoint's download */
$attachments = ppcl_record_attachments($pdo, (string)$row['id']);
$printedBy = ppcl_record_person((string)($actor['displayName'] ?? ''), (string)($actor['username'] ?? ''));

/* OP-111: Save as PDF, and the printers when there are any */
$mayPrint = can('ppcl.records.print');
$pdfReady = $mayPrint && wcc_pdf_program(ppcl_print_settings($pdo)['program']) !== '';
$printers = $mayPrint ? ppcl_printers($pdo) : [];

$page_title = $number !== '' ? $number : __('ppcl.page.records');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-records.css'), wcc_asset('/css/ppcl-history.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$csrf = $e(wcc_csrf_token());

/** the parameter table of one group */
$paramTable = static function (array $params) use ($e, $s, $statusChip): string {
    if ($params === []) { return '<p class="pcm-empty">' . __e('ppcl.records.no_params') . '</p>'; }
    $o = '<div class="pcm-table-wrap"><table class="data-table pcm-table pcm-stack ppcl-rec-params"><thead><tr>'
       . '<th>' . __e('ppcl.records.p_param') . '</th><th>' . __e('ppcl.records.p_value') . '</th><th>' . __e('ppcl.records.p_limits') . '</th>'
       . '<th>' . __e('ppcl.records.p_unit') . '</th><th>' . __e('ppcl.records.p_status') . '</th><th>' . __e('ppcl.records.p_comment') . '</th>'
       . '</tr></thead><tbody>';
    foreach ($params as $p) {
        $ov = ppcl_record_override($p);
        $st = $s($p['status'] ?? null);
        $val = ppcl_record_value($p);
        $limits = ppcl_record_limits($p);
        $method = trim($s($p['controlMethod'] ?? null) . ($s($p['measurementMethod'] ?? null) !== '' ? ' · ' . $s($p['measurementMethod'] ?? null) : ''), ' ·');
        $cls = $ov ? ' class="is-override"' : ($st === 'FAIL' ? ' class="is-fail"' : '');
        $o .= '<tr' . $cls . '>';
        $o .= '<td data-label="' . __e('ppcl.records.p_param') . '"><strong>' . ($s($p['label'] ?? null) !== '' ? $e($s($p['label'] ?? null)) : '—') . '</strong>'
            . (!empty($p['isSpecialCharacteristic']) ? ' <abbr class="pcm-chip is-info ppcl-rec-sc" title="' . __e('ppcl.records.sc_title') . '">' . __e('ppcl.records.sc') . '</abbr>' : '')
            . ($method !== '' ? '<br><span class="pcm-empty">' . $e($method) . '</span>' : '') . '</td>';
        $valText = $val['bool'] !== null ? __e($val['bool'] ? 'ppcl.records.checked_yes' : 'ppcl.records.checked_no') : ($val['text'] !== '' ? $e($val['text']) : '—');
        $o .= '<td data-label="' . __e('ppcl.records.p_value') . '"><span class="pcm-num">' . $valText . '</span>'
            . ($val['samples'] !== '' ? '<br><span class="pcm-empty">' . __e('ppcl.records.samples', ['list' => $val['samples']]) . '</span>' : '') . '</td>';
        $o .= '<td data-label="' . __e('ppcl.records.p_limits') . '"><span class="pcm-num">' . ($limits !== '' ? $e($limits) : '—') . '</span></td>';
        $o .= '<td data-label="' . __e('ppcl.records.p_unit') . '">' . ($s($p['unit'] ?? null) !== '' ? $e($s($p['unit'] ?? null)) : '—') . '</td>';
        $o .= '<td data-label="' . __e('ppcl.records.p_status') . '">' . $statusChip($st);
        if ($ov) {
            $o .= '<br><span class="pcm-chip is-warn">' . __e('ppcl.records.ov_approved') . '</span> '
                . (ppcl_record_override_verified($ov) ? '<span class="pcm-chip is-ok">' . __e('ppcl.records.ov_verified') . '</span>'
                                                      : '<span class="pcm-chip is-err">' . __e('ppcl.records.ov_unverified') . '</span>');
        }
        $o .= '</td>';
        $o .= '<td data-label="' . __e('ppcl.records.p_comment') . '">' . ($s($p['comment'] ?? null) !== '' ? $e($s($p['comment'] ?? null)) : '—');
        if ($ov) {
            $who = ppcl_record_person($s($ov['approvedByDisplayName'] ?? null), $s($ov['approvedByUsername'] ?? null));
            $o .= '<br><span class="pcm-empty">' . __e('ppcl.records.ov_by', ['name' => $who !== '' ? $who : '—']) . '</span>';
        }
        $o .= '</td></tr>';
    }
    return $o . '</tbody></table></div>';
};
?>
<main class="dashboard-container pcm-wrap ppcl-rec ppcl-rec-doc">
    <header class="pcm-head pcm-person-head">
        <div>
            <p class="ppcl-rec-kicker"><?= __e('ppcl.records.kicker') ?></p>
            <h1 class="ppcl-rec-title"><?= $e($number) ?> <?= $voided ? '<span class="pcm-chip is-warn">' . __e('ppcl.records.voided') . '</span>' : $statusChip($status) ?><?= $overRate !== null ? ' <span class="pcm-chip is-warn ppcl-rec-overchip">' . __e('ppcl.records.over_rate') . '</span>' : '' ?></h1>
            <p><?= $path !== '' ? $e($path) : '—' ?></p>
        </div>
        <div class="pcm-row-actions ppcl-no-print">
            <a class="pill-btn" href="<?= $e($back) ?>">← <?= __e('ppcl.records.back') ?></a>
            <button type="button" class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-on-click="ppclRecPrint()">🖨 <?= __e('ppcl.records.print') ?></button>
            <?php if ($mayPrint): /* OP-111 */ ?>
            <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="<?= $pdfReady ? "openWccModal('ppclRecPdf')" : 'openWccAlert(' . __jsa('ppcl.print.pdf') . ', ' . __jsa('ppcl.print.err_program') . ')' ?>"><?= __e('ppcl.print.pdf') ?></button>
            <?php if ($printers !== []): ?>
            <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="openWccModal('ppclRecSend')"><?= __e('ppcl.print.send') ?></button>
            <?php endif; endif; ?>
        </div>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?> ppcl-no-print" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>

    <?php if ($voidInfo !== null): ?>
        <div class="pcm-notice is-err ppcl-rec-void" role="note">
            <strong><?= __e('ppcl.records.void_banner') ?></strong>
            <?= __e('ppcl.records.void_detail', ['at' => $voidInfo['at'] !== '' ? $when($voidInfo['at']) : '—', 'by' => $voidInfo['by'] !== '' ? $voidInfo['by'] : '—']) ?><br>
            <?= __e('ppcl.records.void_reason_is', ['reason' => $voidInfo['reason'] !== '' ? $voidInfo['reason'] : '—']) ?>
            <?php if ($voidNotes !== []): ?>
            <ul class="ppcl-rec-voidnotes" aria-label="<?= __e('ppcl.records.void_history') ?>">
                <?php foreach ($voidNotes as $vn): $vnBy = (string)(($vn['byName'] ?? '') !== '' ? $vn['byName'] : ($vn['byUsername'] ?? '')); ?>
                <li><span class="ppcl-rec-voidnote-meta"><?= __e('ppcl.records.void_note_by', ['by' => $vnBy !== '' ? $vnBy : '—', 'at' => $when((string)($vn['at'] ?? ''))]) ?></span>
                    <?= $e((string)($vn['note'] ?? '')) ?></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($overRate !== null): $orDay = strtotime($s($overRate['day'] ?? null)); ?>
        <div class="pcm-notice is-err ppcl-rec-overrate" role="note" id="ppclRecOverRate">
            <strong><?= __e('ppcl.records.over_rate') ?></strong>
            <?= __e('ppcl.records.over_rate_detail', ['count' => (int)($overRate['count'] ?? 0), 'day' => $orDay !== false ? wcc_date('j M Y', $orDay) : $s($overRate['day'] ?? null),
                'expected' => (int)($overRate['expected'] ?? 0), 'limit' => ppcl_rate_num($overRate['limit'] ?? null), 'allowance' => ppcl_rate_num($overRate['allowance'] ?? null)]) ?>
        </div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclRecHead">
        <h2 id="ppclRecHead"><?= __e('ppcl.records.h_record') ?></h2>
        <dl class="pcm-facts ppcl-rec-facts">
            <dt><?= __e('ppcl.records.c_status') ?></dt><dd><?= $statusChip($status) ?><?= $voided ? ' <span class="pcm-chip is-warn">' . __e('ppcl.records.voided') . '</span>' : '' ?></dd>
            <dt><?= __e('ppcl.records.c_config') ?></dt><dd><?= $dash($s($h['processName'] ?? null)) ?><?= $s($rec['configRevision'] ?? null) !== '' ? ' <span class="pcm-empty">' . __e('ppcl.records.revision', ['n' => $s($rec['configRevision'] ?? null)]) . '</span>' : '' ?></dd>
            <dt><?= __e('ppcl.records.f_product') ?></dt><dd><?= $dash(ppcl_record_path(['buildingName' => $h['buildingName'] ?? '', 'projectName' => $h['projectName'] ?? '', 'familyName' => $h['familyName'] ?? '', 'productName' => $h['productName'] ?? ''])) ?></dd>
            <dt><?= __e('ppcl.records.c_line') ?></dt><dd><?= $dash($lineLabel) ?></dd>
            <dt><?= __e('ppcl.records.c_batch') ?></dt><dd><?= $dash($s($rec['batchOrLotNumber'] ?? null) !== '' ? $s($rec['batchOrLotNumber'] ?? null) : (string)($row['batch_or_lot'] ?? '')) ?></dd>
            <dt><?= __e('ppcl.records.f_shift') ?></dt><dd><?= $dash($s($rec['shift'] ?? null)) ?></dd>
            <dt><?= __e('ppcl.records.f_started') ?></dt><dd class="pcm-num"><?= $e($when($s($rec['startedAt'] ?? null) !== '' ? $s($rec['startedAt'] ?? null) : (string)($row['started_at'] ?? ''))) ?></dd>
            <dt><?= __e('ppcl.records.c_completed') ?></dt><dd class="pcm-num"><?= $e($when($s($rec['timestamp'] ?? null) !== '' ? $s($rec['timestamp'] ?? null) : (string)($row['completed_at'] ?? ''))) ?></dd>
            <dt><?= __e('ppcl.records.c_filled_by') ?></dt><dd><?= $dash($s($rec['filledBy'] ?? null) !== '' ? $s($rec['filledBy'] ?? null) : (string)($row['filled_by'] ?? '')) ?></dd>
            <dt><?= __e('ppcl.records.f_registered_by') ?></dt><dd><?= $dash($registeredBy) ?></dd>
            <dt><?= __e('ppcl.records.c_sets') ?></dt><dd class="pcm-num"><?= (int)max(1, count(array_filter($groups, static fn($g) => $g['set'] !== null))) ?> · <?= $e(__n('ppcl.records.n_params', count(ppcl_record_params($rec)))) ?></dd>
            <?php if ($s($rec['retentionUntil'] ?? null) !== ''): ?>
            <dt><?= __e('ppcl.records.f_retain') ?></dt><dd class="pcm-num"><?= $e(strtotime($s($rec['retentionUntil'])) !== false ? wcc_date('j M Y', (int)strtotime($s($rec['retentionUntil']))) : $s($rec['retentionUntil'])) ?></dd>
            <?php endif; ?>
        </dl>
    </section>

    <?php if ($notes !== '' || $reaction !== ''): ?>
    <section class="pcm-panel" aria-labelledby="ppclRecNotes">
        <h2 id="ppclRecNotes"><?= __e('ppcl.records.h_notes') ?></h2>
        <dl class="pcm-facts">
            <?php if ($notes !== ''): ?><dt><?= __e('ppcl.records.f_notes') ?></dt><dd class="ppcl-rec-text"><?= $e($notes) ?></dd><?php endif; ?>
            <?php if ($reaction !== ''): ?><dt><?= __e('ppcl.records.f_reaction') ?></dt><dd class="ppcl-rec-text"><?= $e($reaction) ?></dd><?php endif; ?>
        </dl>
    </section>
    <?php endif; ?>

    <?php if ($overrides !== []): ?>
    <section class="pcm-panel ppcl-rec-overrides" aria-labelledby="ppclRecOv">
        <h2 id="ppclRecOv"><?= __e('ppcl.records.h_overrides') ?> <span class="pcm-chip is-warn"><?= count($overrides) ?></span></h2>
        <p class="pcm-empty"><?= __e('ppcl.records.overrides_intro') ?></p>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('ppcl.records.p_param') ?></th>
                    <th><?= __e('ppcl.records.p_value') ?></th>
                    <th><?= __e('ppcl.records.p_limits') ?></th>
                    <th><?= __e('ppcl.records.ov_direction') ?></th>
                    <th><?= __e('ppcl.records.ov_engineer') ?></th>
                    <th><?= __e('ppcl.records.ov_when') ?></th>
                    <th><?= __e('ppcl.records.ov_reason') ?></th>
                    <th><?= __e('ppcl.records.ov_check') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($overrides as $p): $ov = (array)ppcl_record_override($p); $val = ppcl_record_value($p);
                    $who = ppcl_record_person($s($ov['approvedByDisplayName'] ?? null), $s($ov['approvedByUsername'] ?? null));
                    $unit = $s($p['unit'] ?? null) !== '' ? $s($p['unit'] ?? null) : $s($ov['unit'] ?? null);
                    $dir = strtolower($s($ov['direction'] ?? null)); ?>
                    <tr>
                        <td data-label="<?= __e('ppcl.records.p_param') ?>"><strong><?= $dash($s($p['label'] ?? null) !== '' ? $s($p['label'] ?? null) : $s($ov['paramLabel'] ?? null)) ?></strong></td>
                        <td data-label="<?= __e('ppcl.records.p_value') ?>"><span class="pcm-num"><?= $dash($val['text'] !== '' ? $val['text'] : $s($ov['value'] ?? null)) ?><?= $unit !== '' ? ' ' . $e($unit) : '' ?></span></td>
                        <td data-label="<?= __e('ppcl.records.p_limits') ?>"><span class="pcm-num"><?= $dash(ppcl_record_limits($p)) ?></span></td>
                        <td data-label="<?= __e('ppcl.records.ov_direction') ?>"><?= in_array($dir, ['above', 'below'], true) ? __e('ppcl.records.dir.' . $dir) : $dash($s($ov['direction'] ?? null)) ?></td>
                        <td data-label="<?= __e('ppcl.records.ov_engineer') ?>"><?= $dash($who) ?></td>
                        <td data-label="<?= __e('ppcl.records.ov_when') ?>"><span class="pcm-num"><?= $e($when($s($ov['approvedAt'] ?? null))) ?></span></td>
                        <td data-label="<?= __e('ppcl.records.ov_reason') ?>"><?= $dash($s($ov['reason'] ?? null)) ?>
                            <?php foreach ((array)($ov['earlierRejections'] ?? []) as $rj): if (!is_array($rj)) { continue; } /* X-10 Q13 */ ?>
                                <span class="ppcl-rec-rejected" data-rejected-before="1"><?= __e('ppcl.records.ov_rejected_before', [
                                    'name' => ppcl_record_person($s($rj['byName'] ?? null), $s($rj['byUsername'] ?? null)) ?: '—',
                                    'at' => $when($s($rj['at'] ?? null)), 'reason' => $s($rj['reason'] ?? null)]) ?></span>
                            <?php endforeach; ?></td>
                        <td data-label="<?= __e('ppcl.records.ov_check') ?>"><?= ppcl_record_override_verified($ov)
                            ? '<span class="pcm-chip is-ok">' . __e('ppcl.records.ov_verified') . '</span>'
                            : '<span class="pcm-chip is-err" title="' . __e('ppcl.records.ov_unverified_hint') . '">' . __e('ppcl.records.ov_unverified') . '</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <?php $histories = [];   /* OP-112: every value that was not OK, and what happened with it; it prints with the record */
    foreach (ppcl_record_params($rec) as $p) {
        $hs = ppcl_hist_html(ppcl_hist_of_result($p, ppcl_record_override($p)), (int)($p['historyMore'] ?? 0));
        if ($hs !== '') { $histories[] = ['label' => $s($p['label'] ?? null), 'set' => $s($p['setName'] ?? null), 'id' => $s($p['paramId'] ?? null), 'html' => $hs]; }
    }
    if ($histories !== []): ?>
    <section class="pcm-panel ppcl-rec-history" aria-labelledby="ppclRecHist">
        <h2 id="ppclRecHist"><?= __e('ppcl.hist.h_record') ?> <span class="pcm-chip"><?= count($histories) ?></span></h2>
        <?php foreach ($histories as $hv): ?>
        <div class="ppcl-hist-value" data-history-for="<?= $e($hv['id']) ?>">
            <h3 class="pcm-sub"><?= $dash($hv['label']) ?><?= $hv['set'] !== '' ? ' <span class="pcm-empty">' . $e($hv['set']) . '</span>' : '' ?></h3>
            <?= $hv['html'] ?>
        </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php $nSets = count(array_filter($groups, static fn($g) => $g['set'] !== null)); $i = 0;
    foreach ($groups as $g): $set = $g['set'];
        /* OP-12: a set shows its OWN drawing with who signed it and when; a set that carries none says when it was
           completed and by whom - no empty "no signature" box. Before 0064 the run page copied the record's one
           drawing into the last set and the ticked ones: such a copy is shown once, as the record's signature. */
        $setSig = $set !== null ? ($set['signature'] ?? null) : null;
        $setHas = $set !== null && $hasSig($setSig);
        $setCopy = $setHas && is_string($setSig) && is_string($recSig) && $setSig === $recSig;
        $apSigs = $set !== null && is_array($set['approverSignatures'] ?? null) ? array_values(array_filter($set['approverSignatures'], 'is_array')) : []; ?>
    <section class="pcm-panel ppcl-rec-set">
        <h2>
            <?php if ($set !== null): $i++; ?>
                <?= $nSets > 1 ? __e('ppcl.records.set_n_of', ['n' => $i, 'total' => $nSets]) . ': ' : '' ?><?= $e($s($set['setName'] ?? null) !== '' ? $s($set['setName'] ?? null) : __('ppcl.records.set_n', ['n' => $i])) ?>
                <?= $s($set['overallStatus'] ?? null) !== '' ? $statusChip($s($set['overallStatus'] ?? null)) : '' ?>
            <?php else: ?>
                <?= __e($nSets > 0 ? 'ppcl.records.other_params' : 'ppcl.records.h_params') ?>
            <?php endif; ?>
        </h2>
        <?php if ($set !== null && ($s($set['signedAt'] ?? null) !== '' || $s($set['filledBy'] ?? null) !== '')): ?>
            <p class="pcm-empty ppcl-rec-setline"><?= __e($setHas ? 'ppcl.records.set_signed' : 'ppcl.records.set_completed', ['at' => $when($s($set['signedAt'] ?? null)), 'by' => $s($set['filledBy'] ?? null) !== '' ? $s($set['filledBy'] ?? null) : '—']) ?></p>
        <?php endif; ?>
        <?= $paramTable($g['params']) ?>
        <?php if ($setHas && !$setCopy): ?>
            <div class="ppcl-rec-sigbox" data-sig="set"><span class="pcm-empty"><?= __e('ppcl.records.set_signature') ?></span><?= $sigHtml($setSig, __('ppcl.records.sig_alt_set', ['set' => $s($set['setName'] ?? null)])) ?></div>
        <?php elseif ($setCopy): ?>
            <p class="pcm-empty ppcl-rec-sigcopy"><?= __e('ppcl.records.sig_same_as_record') ?></p>
        <?php endif; ?>
        <?php foreach ($apSigs as $ap): $apWho = ppcl_record_person($s($ap['displayName'] ?? null), $s($ap['username'] ?? null)); ?>
            <div class="ppcl-rec-sigbox ppcl-rec-apsig" data-sig="approver"><span class="pcm-empty"><?= __e('ppcl.records.ap_signed', ['at' => $when($s($ap['signedAt'] ?? null)), 'by' => $apWho !== '' ? $apWho : '—']) ?></span><?= $sigHtml($ap['signature'] ?? null, __('ppcl.records.sig_alt_approver', ['name' => $apWho, 'set' => $s($set['setName'] ?? null)])) ?></div>
        <?php endforeach; ?>
    </section>
    <?php endforeach; ?>

    <?php if ($hasSig($recSig)): /* the record's sign-off: drawn by the person who registered it, at the server time of registration */ ?>
    <section class="pcm-panel" aria-labelledby="ppclRecSig">
        <h2 id="ppclRecSig"><?= __e('ppcl.records.h_signature') ?></h2>
        <?php if (is_string($recSig)): ?>
            <p class="pcm-empty ppcl-rec-setline"><?= __e('ppcl.records.set_signed', ['at' => $when($s($rec['createdAt'] ?? null) !== '' ? $s($rec['createdAt'] ?? null) : $s($rec['timestamp'] ?? null)),
                'by' => $s($rec['filledBy'] ?? null) !== '' ? $s($rec['filledBy'] ?? null) : ($registeredBy !== '' ? $registeredBy : '—')]) ?></p>
        <?php endif; ?>
        <div class="ppcl-rec-sigbox" data-sig="record"><?= $sigHtml($recSig, __('ppcl.records.sig_alt', ['no' => $number])) ?></div>
    </section>
    <?php endif; ?>

    <section class="pcm-panel<?= $attachments === [] ? ' ppcl-no-print' : '' ?>" aria-labelledby="ppclRecAtt">
        <h2 id="ppclRecAtt"><?= __e('ppcl.records.h_attachments') ?> <span class="pcm-chip<?= $attachments !== [] ? ' is-info' : '' ?>"><?= count($attachments) ?></span></h2>
        <?php if ($attachments === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.records.att_none') ?></p>
        <?php else: ?>
            <p class="pcm-empty ppcl-no-print"><?= __e('ppcl.records.att_intro') ?></p>
            <div class="pcm-table-wrap">
                <table class="data-table pcm-table pcm-stack ppcl-rec-att">
                    <thead><tr>
                        <th><?= __e('ppcl.records.att_file') ?></th>
                        <th><?= __e('ppcl.records.att_size') ?></th>
                        <th><?= __e('ppcl.records.att_by') ?></th>
                        <th><?= __e('ppcl.records.att_when') ?></th>
                        <th><?= __e('ppcl.records.att_note') ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($attachments as $a):
                        $aName = (string)($a['original_name'] ?? '') !== '' ? (string)$a['original_name'] : (string)$a['filename'];
                        [$sizeKey, $sizeN] = ppcl_attachment_size((int)$a['size_bytes']); ?>
                        <tr data-att="<?= $e($a['id']) ?>">
                            <td data-label="<?= __e('ppcl.records.att_file') ?>"><a href="<?= $e(ppcl_attachment_url((string)$a['id'])) ?>" target="_blank" rel="noopener noreferrer"><?= $e($aName) ?></a></td>
                            <td data-label="<?= __e('ppcl.records.att_size') ?>"><span class="pcm-num"><?= __e($sizeKey, ['n' => $sizeN]) ?></span></td>
                            <td data-label="<?= __e('ppcl.records.att_by') ?>"><?= $dash((string)($a['uploaded_by_name'] ?? '')) ?></td>
                            <td data-label="<?= __e('ppcl.records.att_when') ?>"><span class="pcm-num"><?= $e($when((string)($a['created_at'] ?? ''))) ?></span></td>
                            <td data-label="<?= __e('ppcl.records.att_note') ?>"><?= $dash((string)($a['note'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <p class="ppcl-print-only ppcl-rec-printed"><?= __e('ppcl.records.printed', ['at' => wcc_date('j M Y H:i'), 'by' => $printedBy !== '' ? $printedBy : '—', 'no' => $number]) ?></p>

    <?php if (!$voided && $mayVoid): ?>
    <section class="pcm-panel ppcl-no-print" aria-labelledby="ppclRecVoid">
        <h2 id="ppclRecVoid"><?= __e('ppcl.records.h_void') ?></h2>
        <p class="pcm-empty"><?= __e('ppcl.records.void_intro') ?></p>
        <form method="POST" action="/_ppcl/record.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="void">
            <input type="hidden" name="id" value="<?= $e($row['id']) ?>">
            <input type="hidden" name="back" value="<?= $e($back) ?>">
            <label class="full"><?= __e('ppcl.records.void_reason') ?>
                <textarea name="reason" rows="2" required minlength="<?= PPCL_RECORDS_VOID_MIN ?>" maxlength="<?= PPCL_RECORDS_VOID_MAX ?>"></textarea>
                <span class="hint"><?= __e('ppcl.records.void_reason_hint', ['n' => PPCL_RECORDS_VOID_MIN]) ?></span></label>
            <div class="full"><button type="submit" class="pill-btn pill-warning"><?= __e('ppcl.records.void') ?></button></div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($voided && $mayVoid): ?>
    <section class="pcm-panel ppcl-no-print" aria-labelledby="ppclRecVoidNote">
        <h2 id="ppclRecVoidNote"><?= __e('ppcl.records.void_history') ?></h2>
        <form method="POST" action="/_ppcl/record.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="void_note">
            <input type="hidden" name="id" value="<?= $e($row['id']) ?>">
            <input type="hidden" name="back" value="<?= $e($back) ?>">
            <label class="full"><?= __e('ppcl.records.void_reason') ?>
                <textarea name="reason" rows="2" required minlength="<?= PPCL_RECORDS_VOID_MIN ?>" maxlength="<?= PPCL_RECORDS_VOID_MAX ?>"></textarea>
                <span class="hint"><?= __e('ppcl.records.void_note_hint', ['min' => PPCL_RECORDS_VOID_MIN, 'max' => PPCL_RECORDS_VOID_MAX]) ?></span></label>
            <div class="full"><button type="submit" class="pill-btn"><?= __e('ppcl.records.void_note_add') ?></button></div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($voided && $mayDelete): ?>
    <section class="pcm-panel ppcl-no-print" aria-labelledby="ppclRecDel">
        <h2 id="ppclRecDel"><?= __e('ppcl.records.h_delete') ?></h2>
        <p class="pcm-empty"><?= __e('ppcl.records.delete_intro') ?><?= $attachments !== [] ? ' ' . $e(__n('ppcl.records.delete_att', count($attachments))) : '' ?></p>
        <form method="POST" action="/_ppcl/record.php" id="ppclDelForm" class="pcm-toolbar">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= $e($row['id']) ?>">
            <input type="hidden" name="back" value="<?= $e($back) ?>">
            <button type="button" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>"
                    data-on-click="wccConfirmSubmit('ppclDelForm', <?= __jsa('ppcl.records.delete_confirm', ['no' => $number]) ?>, <?= __jsa('ppcl.records.delete') ?>)"><?= __e('ppcl.records.delete') ?></button>
        </form>
    </section>
    <?php endif; ?>
</main>
<?php if ($mayPrint):
    $printForm = static function (string $dialog, string $title, string $intro, string $action, string $fields, string $button) use ($e, $csrf, $row): void { ?>
<div class="wcc-modal ppcl-no-print" id="<?= $dialog ?>" role="dialog" aria-modal="true" aria-labelledby="<?= $dialog ?>Title">
    <div class="wcc-modal-content wcc-modal-md">
        <div class="wcc-modal-header">
            <h3 id="<?= $dialog ?>Title"><?= __e($title) ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('<?= $dialog ?>')" aria-label="<?= __e('btn.close') ?>">✕</button>
        </div>
        <form method="POST" action="/_ppcl/record_print.php" data-print="<?= $action ?>">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="<?= $action ?>">
            <input type="hidden" name="id" value="<?= $e($row['id']) ?>">
            <div class="pcm-modal-body">
                <p class="pcm-empty"><?= __e($intro) ?></p>
                <div class="pcm-form">
                    <?= $fields ?>
                    <label><?= __e('ppcl.print.direction') ?>
                        <select name="landscape"><option value="0"><?= __e('ppcl.print.portrait') ?></option><option value="1"><?= __e('ppcl.print.landscape') ?></option></select></label>
                </div>
            </div>
            <div class="wcc-modal-footer">
                <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('<?= $dialog ?>')"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="pill-btn pill-success"><?= __e($button) ?></button>
            </div>
        </form>
    </div>
</div>
<?php };
    if ($pdfReady) {
        $printForm('ppclRecPdf', 'ppcl.print.pdf', 'ppcl.print.pdf_intro', 'pdf', '<label>' . __e('ppcl.print.paper') . '<select name="paper">'
            . implode('', array_map(static fn(string $o): string => '<option value="' . $o . '">' . $o . '</option>', array_keys(WCC_PDF_PAPERS))) . '</select></label>', 'ppcl.print.pdf_make');
    }
    if ($printers !== []) {
        $printForm('ppclRecSend', 'ppcl.print.send', 'ppcl.print.send_intro', 'print', '<label class="full">' . __e('ppcl.print.printer') . '<select name="printer">'
            . implode('', array_map(static fn(array $o): string => '<option value="' . (int)$o['printer_id'] . '">' . $e($o['name']) . ' (' . $e($o['paper']) . ')</option>', $printers)) . '</select></label>', 'ppcl.print.send_now');
    }
endif; ?>
<script nonce="<?= WCC_CN ?>">
/* the record prints from this page: css/ppcl-records.css hides the shell under @media print */
function ppclRecPrint() { window.print(); return false; }
/* OP-111: a file comes back without a new page, so the dialog closes here and says that it takes a moment */
document.querySelectorAll('form[data-print]').forEach(function (f) {
    f.addEventListener('submit', function () {
        closeWccModal(f.closest('.wcc-modal').id);
        if (typeof showToast === 'function') { showToast(<?= json_encode(__('ppcl.print.wait'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, 'info'); }
    });
});
</script>
</body>
</html>
