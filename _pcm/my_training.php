<?php
/**
 * People & Competence - my training: what is assigned to me to read and sign (or to show a trainer), soonest
 * due first, and the records I have signed. Replaces the DTMS reader list.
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
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$open = pcm_training_open($pdo, $self);
$st = $pdo->prepare("SELECT s.signature_id, s.meaning, s.signed_at, s.voided_at, s.void_reason, s.legacy, v.major, v.minor, d.code, d.title
                       FROM pcm_signatures s JOIN pcm_doc_versions v ON v.version_id = s.version_id JOIN pcm_documents d ON d.document_id = v.document_id
                      WHERE s.user_id = ? ORDER BY s.signed_at DESC LIMIT 100");
$st->execute([$self]);
$signed = $st->fetchAll(PDO::FETCH_ASSOC);
$today = date('Y-m-d');

$page_title = __('pcm.page.my_training');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$fmt = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '—';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.page.my_training') ?></h1>
        <p><?= __e('pcm.doc.my_intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmTrainOpen">
        <h2 id="pcmTrainOpen"><?= __e('pcm.doc.to_do') ?> <span class="pcm-chip<?= $open ? ' is-warn' : '' ?>"><?= count($open) ?></span></h2>
        <?php if ($open === []): ?>
            <p class="pcm-empty"><?= __e('pcm.doc.nothing_open') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('pcm.doc.c_document') ?></th>
                    <th><?= __e('pcm.doc.c_version') ?></th>
                    <th><?= __e('pcm.doc.c_kind') ?></th>
                    <th><?= __e('pcm.doc.c_due') ?></th>
                    <th><?= __e('pcm.cred.c_actions') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($open as $a): $late = $a['due_on'] !== null && (string)$a['due_on'] < $today; ?>
                    <tr>
                        <td data-label="<?= __e('pcm.doc.c_document') ?>"><strong><?= htmlspecialchars((string)$a['title']) ?></strong><br><span class="pcm-empty"><?= htmlspecialchars((string)$a['code']) ?></span></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.doc.c_version') ?>"><?= (int)$a['major'] ?>.<?= (int)$a['minor'] ?></td>
                        <td data-label="<?= __e('pcm.doc.c_kind') ?>"><?= __e('pcm.doc.kind.' . $a['kind']) ?></td>
                        <td data-label="<?= __e('pcm.doc.c_due') ?>"><?= $a['due_on'] ? ($late ? '<span class="pcm-chip is-err">' . __e('pcm.doc.overdue', ['date' => $fmt($a['due_on'])]) . '</span>' : htmlspecialchars($fmt($a['due_on']))) : '—' ?></td>
                        <td data-label="<?= __e('pcm.cred.c_actions') ?>">
                            <?php if ($a['kind'] === 'read'): ?>
                                <a class="pill-btn pill-sm pill-info" href="/_pcm/read.php?a=<?= (int)$a['assignment_id'] ?>"><?= __e('pcm.doc.read_sign') ?></a>
                            <?php else: ?>
                                <a class="pill-btn pill-sm" href="/_pcm/read.php?a=<?= (int)$a['assignment_id'] ?>"><?= __e('pcm.doc.read') ?></a>
                                <br><span class="pcm-empty"><?= __e('pcm.doc.practical_waits') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmTrainSigned">
        <h2 id="pcmTrainSigned"><?= __e('pcm.doc.my_signed') ?></h2>
        <?php if ($signed === []): ?>
            <p class="pcm-empty"><?= __e('pcm.doc.none_signed') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('pcm.doc.c_document') ?></th>
                    <th><?= __e('pcm.doc.c_version') ?></th>
                    <th><?= __e('pcm.doc.c_meaning') ?></th>
                    <th><?= __e('pcm.doc.c_signed') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($signed as $s): ?>
                    <tr<?= $s['voided_at'] ? ' class="is-inactive"' : '' ?>>
                        <td data-label="<?= __e('pcm.doc.c_document') ?>"><strong><?= htmlspecialchars((string)$s['title']) ?></strong><br><span class="pcm-empty"><?= htmlspecialchars((string)$s['code']) ?></span></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.doc.c_version') ?>"><?= (int)$s['major'] ?>.<?= (int)$s['minor'] ?></td>
                        <td data-label="<?= __e('pcm.doc.c_meaning') ?>"><?= __e('pcm.doc.meaning.' . $s['meaning']) ?>
                            <?php if ($s['voided_at']): ?><br><span class="pcm-chip is-err"><?= __e('pcm.doc.voided') ?></span> <span class="pcm-empty"><?= htmlspecialchars((string)$s['void_reason']) ?></span><?php endif; ?></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.doc.c_signed') ?>"><?= htmlspecialchars(wcc_date('j M Y, H:i', (int)strtotime((string)$s['signed_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
