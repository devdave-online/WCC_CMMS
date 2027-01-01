<?php
/**
 * People & Competence - a person's competence record (ISO 9001:2015 7.2 d, "documented information as evidence
 * of competence"), printable or as a spreadsheet. Everything comes from PCM's own records (inc/pcm_record.php).
 *
 *   /_pcm/record.php            your own
 *   /_pcm/record.php?id=N       someone else's - pcm.people.view or manage_users, as their profile page
 *   ...&format=xlsx             the same, as an .xlsx file
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_record.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$id   = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : $self;
if (!pcm_record_may_view($self, $id)) {
    require_perm('pcm.people.view');   /* the standard 403 */
}
wcc_i18n_boot();
$rec = pcm_record($pdo, $id);
if ($rec === null) {
    wcc_user_error(__('pcm.person.not_found'), '', 404);
}
$p = $rec['person'];
pcm_audit($pdo, $self, 'pcm.record.export', 'users', (string)$id, null, ['format' => ($_GET['format'] ?? '') === 'xlsx' ? 'xlsx' : 'print']);

if (($_GET['format'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/../inc/xlsx.php';
    $file = preg_replace('/[^A-Za-z0-9._-]+/', '_', 'competence_record_' . $p['username'] . '_' . date('Y-m-d')) . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo wcc_xlsx_write(pcm_record_rows($rec), __('pcm.record.sheet'));
    exit;
}

$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$d = static fn($v): string => $v ? wcc_date('j M Y', (int)strtotime((string)$v)) : '—';
/* page-margin texts as CSS strings: every character outside [A-Za-z0-9 ] a hex escape (as _pcm/print.php) */
$css = static fn(string $s): string => '"' . preg_replace_callback('/[^A-Za-z0-9 ]/u', static fn($m) => '\\' . dechex(mb_ord($m[0], 'UTF-8')) . ' ', $s) . '"';
$pageOf = explode("\x01", __('pcm.wi.page_of', ['n' => "\x01", 'total' => "\x01"]));
$pageCss = count($pageOf) === 3 ? $css($pageOf[0]) . ' counter(page) ' . $css($pageOf[1]) . ' counter(pages) ' . $css($pageOf[2]) : 'counter(page)';
$back = $id === $self ? '/_pcm/person.php' : '/_pcm/person.php?id=' . $id;
?><!DOCTYPE html>
<html lang="<?= $e(wcc_locale()) ?>" dir="<?= $e(wcc_locale_dir()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $e(__('pcm.record.title') . ' — ' . $p['name']) ?></title>
<link rel="stylesheet" href="<?= $e(wcc_asset('/css/pcm-wi.css')) ?>">
<style nonce="<?= WCC_CN ?>">
@page {
    size: A4; margin: 14mm 14mm 18mm;
    @bottom-left   { content: <?= $css(__('pcm.record.title') . ' · ' . $p['name']) ?>; font: 8pt system-ui, sans-serif; color: #444; }
    @bottom-right  { content: <?= $pageCss ?>; font: 8pt system-ui, sans-serif; color: #444; }
}
</style>
</head>
<body class="pcm-print">
<div class="pcm-print-bar">
    <a href="<?= $e($back) ?>">← <?= __e('pcm.wi.print_back') ?></a>
    <button type="button" id="pcmPrintBtn"><?= __e('pcm.wi.print_btn') ?></button>
    <a href="/_pcm/record.php?id=<?= (int)$id ?>&amp;format=xlsx"><?= __e('pcm.record.xlsx') ?></a>
    <span><?= __e('pcm.wi.print_hint') ?></span>
</div>
<main class="pcm-print-sheet pcm-record">
    <header class="pcm-wi-head">
        <div class="pcm-wi-id"><span><?= __e('pcm.record.title') ?></span><span>ISO 9001 7.2</span></div>
        <h2 class="pcm-wi-title" dir="auto"><?= $e($p['name']) ?></h2>
        <dl class="pcm-wi-meta">
            <div><dt><?= __e('pcm.record.f_username') ?></dt><dd><bdi><?= $e($p['username']) ?></bdi><?= $p['badge_number'] ? ' · ' . $e($p['badge_number']) : '' ?></dd></div>
            <div><dt><?= __e('pcm.record.f_role') ?></dt><dd><?= $e($p['role_name']) ?><?= $p['department'] ? ' · ' . $e($p['department']) : '' ?></dd></div>
            <div><dt><?= __e('pcm.record.f_workshop') ?></dt><dd><?= $e($p['workshop_name'] ?: '—') ?><?= $p['status'] !== 'active' ? ' · ' . __e('pcm.resp.inactive') : '' ?></dd></div>
        </dl>
    </header>

    <section class="pcm-print-block">
        <h3><?= __e('pcm.record.skills') ?></h3>
        <?php if ($rec['skills'] === []): ?><p><?= __e('pcm.record.none') ?></p><?php else: ?>
        <table class="pcm-print-table">
            <thead><tr><th><?= __e('pcm.record.c_skill') ?></th><th><?= __e('pcm.record.c_level') ?></th><th><?= __e('pcm.record.c_validated_by') ?></th><th><?= __e('pcm.record.c_valid_until') ?></th><th><?= __e('pcm.record.c_qualified') ?></th></tr></thead>
            <tbody>
            <?php foreach ($rec['skills'] as $s): ?>
                <tr><td dir="auto"><?= $e($s['name']) ?><?= (int)$s['critical'] === 1 ? ' (' . __e('pcm.gate.critical') . ')' : '' ?></td>
                    <td><?= (int)$s['level'] ?> — <?= $e(pcm_level_name((int)$s['level'])) ?> <span class="pcm-print-hash">/ <?= (int)$s['target_level'] ?></span></td>
                    <td><?= $e($s['assessor'] ?: '—') ?><br><span class="pcm-print-hash"><?= $e($d($s['assessed_at'])) ?></span></td>
                    <td><?= $e($d($s['valid_until'])) ?></td>
                    <td><?= __e($s['qualified'] ? 'pcm.record.yes' : 'pcm.record.no') ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>

    <section class="pcm-print-block">
        <h3><?= __e('pcm.record.certs') ?></h3>
        <?php if ($rec['certs'] === []): ?><p><?= __e('pcm.record.none') ?></p><?php else: ?>
        <table class="pcm-print-table">
            <thead><tr><th><?= __e('pcm.record.c_cert') ?></th><th><?= __e('pcm.record.c_reference') ?></th><th><?= __e('pcm.record.c_issued') ?></th><th><?= __e('pcm.record.c_expires') ?></th><th><?= __e('pcm.record.c_state') ?></th></tr></thead>
            <tbody>
            <?php foreach ($rec['certs'] as $c): ?>
                <tr><td dir="auto"><?= $e($c['type_name']) ?><?= $c['issuer'] ? '<br><span class="pcm-print-hash">' . $e($c['issuer']) . '</span>' : '' ?></td>
                    <td dir="auto"><?= $e($c['reference'] ?: '—') ?></td><td><?= $e($d($c['issued_on'])) ?></td><td><?= $e($d($c['expires_on'])) ?></td>
                    <td><?= __e('pcm.cred.st.' . $c['state']) ?><?= $c['decided_by_name'] ? '<br><span class="pcm-print-hash">' . $e($c['decided_by_name']) . '</span>' : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>

    <section class="pcm-print-block">
        <h3><?= __e('pcm.record.signed') ?></h3>
        <?php if ($rec['signed'] === []): ?><p><?= __e('pcm.record.none') ?></p><?php else: ?>
        <table class="pcm-print-table">
            <thead><tr><th><?= __e('pcm.record.c_document') ?></th><th><?= __e('pcm.record.c_meaning') ?></th><th><?= __e('pcm.record.c_signed_at') ?></th><th><?= __e('pcm.record.c_record') ?></th></tr></thead>
            <tbody>
            <?php foreach ($rec['signed'] as $s): ?>
                <tr<?= $s['voided_at'] ? ' class="is-void"' : '' ?>><td dir="auto"><?= $e($s['code']) ?> <?= $e($s['title']) ?> <span class="pcm-print-hash"><?= __e('pcm.record.rev', ['n' => (int)$s['major'] . '.' . (int)$s['minor']]) ?></span></td>
                    <td><?= __e('pcm.doc.meaning.' . $s['meaning']) ?></td><td><?= $e(wcc_date('j M Y, H:i', (int)strtotime((string)$s['signed_at']))) ?></td>
                    <td><span class="pcm-print-hash"><?= (int)$s['legacy'] === 1 ? 'DTMS' : $e(substr((string)$s['record_hash'], 0, 16)) ?></span>
                        <?= $s['voided_at'] ? '<br>' . __e('pcm.record.voided', ['reason' => (string)$s['void_reason']]) : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <?php if ($rec['open'] !== []): ?>
            <p class="pcm-print-meta"><?= __e('pcm.record.open') ?>: <?= $e(implode('; ', array_map(static fn($o) => $o['code'] . ' ' . $o['title'] . ($o['due_on'] ? ' (' . $d($o['due_on']) . ')' : ''), $rec['open']))) ?></p>
        <?php endif; ?>
    </section>

    <section class="pcm-print-block">
        <h3><?= __e('pcm.record.hours') ?></h3>
        <?php if ($rec['hours']['career'] === null): ?><p><?= __e('pcm.record.none') ?></p><?php else: ?>
        <p><?= __e('pcm.record.hours_line', ['hours' => pcm_ladder_hm((int)$rec['hours']['career']['minutes']), 'recent' => pcm_ladder_hm((int)$rec['hours']['career']['recent_minutes'])]) ?></p>
        <?php if ($rec['hours']['skills'] !== []): ?>
            <p class="pcm-print-meta"><?= $e(implode('; ', array_map(static fn($h) => $h['name'] . ' ' . pcm_ladder_hm((int)$h['minutes']), $rec['hours']['skills']))) ?></p>
        <?php endif; endif; ?>
    </section>

    <?php if ($rec['resp'] !== []): ?>
    <section class="pcm-print-block">
        <h3><?= __e('pcm.record.resp') ?></h3>
        <ul class="pcm-record-list">
            <?php foreach ($rec['resp'] as $r): ?><li dir="auto"><?= __e('pcm.resp.raci.' . strtolower((string)$r['raci'])) ?><?= (int)$r['is_backup'] === 1 ? ' (' . __e('pcm.resp.backup') . ')' : '' ?> — <?= $e($r['scope_label']) ?></li><?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <p class="pcm-print-meta"><?= __e('pcm.record.printed', ['date' => wcc_date('j M Y, H:i'), 'name' => pcm_sig_name_of($pdo, $self)]) ?> <?= __e('pcm.record.source') ?></p>
</main>
<script nonce="<?= WCC_CN ?>">
document.getElementById('pcmPrintBtn').addEventListener('click', function () { window.print(); });
</script>
</body>
</html>
