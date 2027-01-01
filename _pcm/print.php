<?php
/**
 * People & Competence - a training document as a controlled printout (Print, or Save as PDF in the browser's
 * print dialog): the work instruction in its controlled-document layout, the approval signature as recorded
 * (21 CFR 11.50: printed name, time, meaning, the fingerprint signed), the revision history, and on every
 * page the code, revision, "uncontrolled when printed" and the page number.
 *
 *   /_pcm/print.php?v=N        version N, to whoever may read it (pcm_doc_can_read)
 *
 * A standalone page - no navigation - so the printout is the document and nothing else.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_documents.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$vid  = isset($_GET['v']) && ctype_digit((string)$_GET['v']) ? (int)$_GET['v'] : 0;
$v    = $vid > 0 ? pcm_doc_version($pdo, $vid) : null;
if ($v === null) {
    wcc_user_error(__('pcm.doc.err_not_found'), '', 404);
}
$perms = pcm_perms_of($pdo, $self);
if (!pcm_doc_can_read($pdo, $self, $perms, $v)) {
    require_perm('pcm.docs.author');   /* the standard 403 for someone this version is not assigned to */
}
wcc_csp_send();
wcc_i18n_boot();

$sig = $pdo->prepare("SELECT printed_name, signed_at, intent, content_hash FROM pcm_signatures
                       WHERE version_id = ? AND meaning = 'approval' AND voided_at IS NULL ORDER BY signed_at");
$sig->execute([$vid]);
$approvals = $sig->fetchAll(PDO::FETCH_ASSOC);
$hist = $pdo->prepare("SELECT v.major, v.minor, v.status, v.change_note, v.approved_at,
                              COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS approver
                         FROM pcm_doc_versions v LEFT JOIN users u ON u.user_id = v.approved_by
                        WHERE v.document_id = ? AND v.status IN ('approved', 'superseded', 'withdrawn') ORDER BY v.major, v.minor");
$hist->execute([(int)$v['document_id']]);
$history = $hist->fetchAll(PDO::FETCH_ASSOC);
$printer = pcm_sig_printed_name($pdo, $self);
$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$fmt = static fn(?string $d): string => $d ? wcc_date('j M Y, H:i', (int)strtotime($d)) : '—';

/* the page-margin texts: CSS strings, every character outside [A-Za-z0-9 ] written as a hex escape - nothing
   from the document can close the string or the rule */
$css = static function (string $s): string {
    return '"' . preg_replace_callback('/[^A-Za-z0-9 ]/u', static fn($m) => '\\' . dechex(mb_ord($m[0], 'UTF-8')) . ' ', $s) . '"';
};
$pageOf = explode("\x01", __('pcm.wi.page_of', ['n' => "\x01", 'total' => "\x01"]));
$pageCss = count($pageOf) === 3
    ? $css($pageOf[0]) . ' counter(page) ' . $css($pageOf[1]) . ' counter(pages) ' . $css($pageOf[2])
    : 'counter(page) " / " counter(pages)';
$lang = wcc_locale();
?><!DOCTYPE html>
<html lang="<?= $e($lang) ?>" dir="<?= $e(wcc_locale_dir()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $e($v['code'] . ' ' . $v['title'] . ' — ' . __('pcm.wi.rev', ['n' => pcm_doc_number($v)])) ?></title>
<link rel="stylesheet" href="<?= $e(wcc_asset('/css/pcm-wi.css')) ?>">
<style nonce="<?= WCC_CN ?>">
@page {
    size: A4; margin: 14mm 14mm 18mm;
    @bottom-left   { content: <?= $css($v['code'] . ' · ' . __('pcm.wi.rev', ['n' => pcm_doc_number($v)])) ?>; font: 8pt system-ui, sans-serif; color: #444; }
    @bottom-center { content: <?= $css(__('pcm.wi.uncontrolled_short')) ?>; font: 8pt system-ui, sans-serif; color: #444; }
    @bottom-right  { content: <?= $pageCss ?>; font: 8pt system-ui, sans-serif; color: #444; }
}
</style>
</head>
<body class="pcm-print">
<div class="pcm-print-bar">
    <a href="/_pcm/<?= pcm_doc_can_author($perms) ? 'document.php?id=' . (int)$v['document_id'] : 'my_training.php' ?>">← <?= __e('pcm.wi.print_back') ?></a>
    <button type="button" id="pcmPrintBtn"><?= __e('pcm.wi.print_btn') ?></button>
    <span><?= __e('pcm.wi.print_hint') ?></span>
</div>
<main class="pcm-print-sheet">
    <?= pcm_doc_render($pdo, $v, 'print') ?>

    <section class="pcm-print-block">
        <h3><?= __e('pcm.wi.approval') ?></h3>
        <?php if ($approvals === []): ?>
            <p><?= __e('pcm.wi.not_approved') ?></p>
        <?php else: foreach ($approvals as $a): ?>
            <p class="pcm-print-sig"><strong><?= $e($a['printed_name']) ?></strong> · <?= $e($fmt($a['signed_at'])) ?> · <?= __e('pcm.doc.meaning.approval') ?><br>
               <span dir="auto">“<?= $e($a['intent']) ?>”</span><br>
               <span class="pcm-print-hash"><?= __e('pcm.wi.fingerprint') ?> <?= $e($a['content_hash']) ?></span></p>
        <?php endforeach; endif; ?>
    </section>

    <section class="pcm-print-block">
        <h3><?= __e('pcm.wi.revisions') ?></h3>
        <table class="pcm-print-table">
            <thead><tr><th><?= __e('pcm.wi.c_rev') ?></th><th><?= __e('pcm.wi.c_change') ?></th><th><?= __e('pcm.wi.c_approved_by') ?></th><th><?= __e('pcm.wi.c_date') ?></th></tr></thead>
            <tbody>
            <?php if ($history === []): ?><tr><td colspan="4">—</td></tr><?php endif; ?>
            <?php foreach ($history as $h): ?>
                <tr><td><?= $e(pcm_doc_number($h)) ?><?= $h['status'] !== 'approved' ? ' · ' . __e('pcm.doc.st.' . $h['status']) : '' ?></td>
                    <td dir="auto"><?= $e($h['change_note'] ?: '—') ?></td><td><?= $e($h['approver'] ?: '—') ?></td><td><?= $e($fmt($h['approved_at'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <p class="pcm-print-meta"><?= __e('pcm.wi.printed_by', ['name' => $printer, 'date' => wcc_date('j M Y, H:i')]) ?></p>
</main>
<script nonce="<?= WCC_CN ?>">
document.getElementById('pcmPrintBtn').addEventListener('click', function () { window.print(); });
</script>
</body>
</html>
