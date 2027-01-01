<?php
/**
 * People & Competence - read an assigned document and sign it.
 *
 *   /_pcm/read.php?a=N     assignment N - only the person it is assigned to
 *
 * The statement signed is shown verbatim above the password field, with the name it will be signed in;
 * both are what the record keeps (21 CFR 11.50). The password is the person's own (pcm_sign_read); a drawn
 * mark is optional. A practical assignment is read here and signed off by a trainer (kiosk session).
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_documents.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$aid  = isset($_GET['a']) && ctype_digit((string)$_GET['a']) ? (int)$_GET['a'] : 0;
$st = $pdo->prepare('SELECT * FROM pcm_assignments WHERE assignment_id = ?');
$st->execute([$aid]);
$a = $st->fetch(PDO::FETCH_ASSOC);
if (!$a) {
    wcc_user_error(__('pcm.doc.err_not_found'), '', 404);
}
if ((int)$a['user_id'] !== $self) {
    require_perm('pcm.docs.author');   /* someone else's assignment: the standard 403 (authors use the kiosk session) */
}
$v = pcm_doc_version($pdo, (int)$a['version_id']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $r = pcm_sign_read($pdo, $self, pcm_perms_of($pdo, $self), $aid, (string)($_POST['password'] ?? ''), (string)($_POST['signature_image'] ?? ''), false);
    if ($r['ok']) {
        $_SESSION['pcm_notice'] = ['ok', __('pcm.doc.signed_ok', ['doc' => (string)$v['title']])];
        header('Location: /_pcm/my_training.php');
    } else {
        $_SESSION['pcm_notice'] = ['err', (string)$r['error']];
        header('Location: /_pcm/read.php?a=' . $aid);
    }
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$mySig = null;
if ($a['status'] === 'signed') {
    $s = $pdo->prepare('SELECT * FROM pcm_signatures WHERE assignment_id = ? AND voided_at IS NULL ORDER BY signature_id DESC LIMIT 1');
    $s->execute([$aid]);
    $mySig = $s->fetch(PDO::FETCH_ASSOC) ?: null;
}
$canSign = $a['status'] === 'open' && $a['kind'] === 'read' && $v['status'] === 'approved' && (int)$a['user_id'] === $self;

$page_title = (string)$v['title'];
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/pcm-wi.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= htmlspecialchars((string)$v['title']) ?></h1>
        <p><?= htmlspecialchars((string)$v['code']) ?> · <?= __e('pcm.doc.version_n', ['n' => pcm_doc_number($v)]) ?> · <?= __e('pcm.doc.type.' . $v['doc_type']) ?>
           · <a href="/_pcm/my_training.php"><?= __e('pcm.doc.back_training') ?></a></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>
    <?php if ($v['status'] !== 'approved'): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('pcm.doc.not_current_any_more') ?></div>
    <?php endif; ?>

    <section class="pcm-panel pcm-doc" aria-labelledby="pcmReadBody">
        <h2 id="pcmReadBody" class="sr-only"><?= __e('pcm.doc.c_document') ?></h2>
        <?php if (!empty($v['change_note'])): ?><p class="pcm-notice is-ok"><?= __e('pcm.doc.what_changed') ?> <?= htmlspecialchars((string)$v['change_note']) ?></p><?php endif; ?>
        <?= pcm_doc_render($pdo, $v) ?>
        <p class="pcm-toolbar"><a class="pill-btn pill-sm" href="/_pcm/print.php?v=<?= (int)$v['version_id'] ?>" target="_blank" rel="noopener">🖨 <?= __e('pcm.wi.print') ?></a></p>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmReadSign">
        <h2 id="pcmReadSign"><?= __e('pcm.doc.signature') ?></h2>
        <?php if ($mySig): ?>
            <dl class="pcm-facts pcm-manifest">
                <dt><?= __e('pcm.doc.m_name') ?></dt><dd><?= htmlspecialchars((string)$mySig['printed_name']) ?></dd>
                <dt><?= __e('pcm.doc.m_meaning') ?></dt><dd>“<?= htmlspecialchars((string)$mySig['intent']) ?>”</dd>
                <dt><?= __e('pcm.doc.m_time') ?></dt><dd class="pcm-num"><?= htmlspecialchars(wcc_date('j M Y, H:i:s', (int)strtotime((string)$mySig['signed_at']))) ?></dd>
                <dt><?= __e('pcm.doc.m_hash') ?></dt><dd><code class="pcm-hash"><?= htmlspecialchars((string)$mySig['content_hash']) ?></code></dd>
            </dl>
        <?php elseif ($a['kind'] === 'practical'): ?>
            <p class="pcm-empty"><?= __e('pcm.doc.practical_hint') ?></p>
        <?php elseif ($canSign): ?>
            <form method="POST" action="/_pcm/read.php?a=<?= $aid ?>" class="pcm-form pcm-sign" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <blockquote class="full pcm-intent" dir="auto">“<?= htmlspecialchars(pcm_sig_intent('read')) ?>”</blockquote>
                <p class="full pcm-empty"><?= __e('pcm.doc.signing_as', ['name' => pcm_sig_printed_name($pdo, $self)]) ?> · <?= __e('pcm.doc.sign_hint') ?></p>
                <label><?= __e('pcm.doc.f_password') ?>
                    <input type="password" name="password" required autocomplete="current-password"></label>
                <div class="full pcm-pad-wrap">
                    <span class="hint"><?= __e('pcm.doc.f_draw') ?></span>
                    <canvas class="pcm-pad" data-target="pcmSigImg" aria-label="<?= __e('pcm.doc.f_draw') ?>"></canvas>
                    <input type="hidden" id="pcmSigImg" name="signature_image">
                    <button type="button" class="pill-btn pill-sm" data-pad-clear="pcmSigImg"><?= __e('pcm.doc.clear_pad') ?></button>
                </div>
                <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('pcm.doc.sign_now') ?></button></div>
            </form>
        <?php else: ?>
            <p class="pcm-empty"><?= __e('pcm.doc.cannot_sign') ?></p>
        <?php endif; ?>
    </section>
</main>
<script src="<?= htmlspecialchars(wcc_asset('/js/pcm-signpad.js'), ENT_QUOTES, 'UTF-8') ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
