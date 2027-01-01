<?php
/**
 * People & Competence - a training session on one device (the kiosk): the people assigned the current
 * version sign one after the other, each with THEIR OWN password, and the trainer records practical
 * sign-offs with theirs.
 *
 *   /_pcm/session.php?v=N     version N, approved - run by an author (pcm.docs.author / pcm.docs.approve)
 *
 * The session belongs to whoever runs it; nobody signs as anyone else - pcm_sign_read() checks the password
 * of the person the assignment belongs to, pcm_sign_practical() the trainer's, and both are throttled per
 * person, so a shared screen cannot be used to guess one person's password.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('pcm.docs.author') && !can('pcm.docs.approve')) { require_perm('pcm.docs.author'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_documents.php';

$pdo   = get_wcc_db_connection();
$self  = (int)$_SESSION['user_id'];
$perms = pcm_perms_of($pdo, $self);
$vid   = isset($_GET['v']) && ctype_digit((string)$_GET['v']) ? (int)$_GET['v'] : 0;
$v     = $vid > 0 ? pcm_doc_version($pdo, $vid) : null;
if ($v === null) {
    wcc_user_error(__('pcm.doc.err_not_found'), '', 404);
}
$here = '/_pcm/session.php?v=' . $vid;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $aid = (int)($_POST['assignment_id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    $r = ['ok' => false, 'error' => __('pcm.ladder.err_action')];
    $okMsg = '';
    if ($action === 'sign') {
        $r = pcm_sign_read($pdo, $self, $perms, $aid, (string)($_POST['password'] ?? ''), (string)($_POST['signature_image'] ?? ''), true);
        $okMsg = __('pcm.doc.kiosk_signed', ['name' => (string)($_POST['who'] ?? '')]);
    } elseif ($action === 'evaluate') {
        $r = pcm_sign_practical($pdo, $self, $perms, $aid, (string)($_POST['password'] ?? ''), (string)($_POST['result'] ?? ''), (string)($_POST['notes'] ?? ''), (string)($_POST['signature_image'] ?? ''));
        $okMsg = $r['ok'] ? __n('pcm.doc.evaluated', (int)$r['proposed']) : '';
    } elseif ($action === 'add') {
        $who = pcm_doc_resolve_people($pdo, (string)($_POST['names'] ?? ''), 0, 0);
        $r = pcm_doc_assign($pdo, $self, $perms, $vid, $who['ids'], (string)($_POST['kind'] ?? 'read'), '');
        $okMsg = $r['ok'] ? __n('pcm.doc.assigned_n', (int)$r['assigned']) . ($who['unknown'] ? ' ' . __('pcm.doc.unknown_names', ['names' => implode(', ', $who['unknown'])]) : '') : '';
    }
    $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', $okMsg] : ['err', (string)($r['error'] ?? '')];
    header('Location: ' . $here);
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$st = $pdo->prepare("SELECT a.*, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS name FROM pcm_assignments a JOIN users u ON u.user_id = a.user_id
                      WHERE a.version_id = ? AND a.status = 'open' ORDER BY a.kind, name");
$st->execute([$vid]);
$open = $st->fetchAll(PDO::FETCH_ASSOC);
$st = $pdo->prepare("SELECT s.printed_name, s.meaning, s.signed_at, s.evaluation FROM pcm_signatures s
                      WHERE s.version_id = ? AND s.voided_at IS NULL AND s.meaning IN ('read', 'trainer') AND DATE(s.signed_at) = CURDATE() ORDER BY s.signed_at DESC");
$st->execute([$vid]);
$today = $st->fetchAll(PDO::FETCH_ASSOC);

$page_title = __('pcm.doc.session_title', ['doc' => (string)$v['title']]);
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/pcm-wi.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= htmlspecialchars((string)$v['title']) ?></h1>
        <p><?= __e('pcm.doc.session_intro') ?> <?= htmlspecialchars((string)$v['code']) ?> · <?= __e('pcm.doc.version_n', ['n' => pcm_doc_number($v)]) ?>
           · <a href="/_pcm/document.php?id=<?= (int)$v['document_id'] ?>"><?= __e('pcm.doc.back_document') ?></a></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>
    <?php if ($v['status'] !== 'approved'): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('pcm.doc.not_current_any_more') ?></div>
    <?php else: ?>

    <section class="pcm-panel pcm-doc" aria-labelledby="pcmSessDoc">
        <details>
            <summary><h2 id="pcmSessDoc"><?= __e('pcm.doc.show_document') ?></h2></summary>
            <?= pcm_doc_render($pdo, $v) ?>
        </details>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmSessPeople">
        <h2 id="pcmSessPeople"><?= __e('pcm.doc.participants') ?> <span class="pcm-chip"><?= count($open) ?></span></h2>
        <?php if ($open === []): ?><p class="pcm-empty"><?= __e('pcm.doc.nobody_open') ?></p><?php endif; ?>
        <?php foreach ($open as $i => $a): ?>
            <details class="pcm-kiosk">
                <summary><strong><?= htmlspecialchars((string)$a['name']) ?></strong> <span class="pcm-empty">· <?= __e('pcm.doc.kind.' . $a['kind']) ?></span></summary>
                <form method="POST" action="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>" class="pcm-form pcm-sign" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="assignment_id" value="<?= (int)$a['assignment_id'] ?>">
                    <input type="hidden" name="who" value="<?= htmlspecialchars((string)$a['name'], ENT_QUOTES, 'UTF-8') ?>">
                    <?php if ($a['kind'] === 'read'): ?>
                        <input type="hidden" name="action" value="sign">
                        <blockquote class="full pcm-intent" dir="auto">“<?= htmlspecialchars(pcm_sig_intent('read')) ?>”</blockquote>
                        <p class="full pcm-empty"><?= __e('pcm.doc.signing_as', ['name' => (string)$a['name']]) ?></p>
                        <label><?= __e('pcm.doc.f_their_password', ['name' => (string)$a['name']]) ?>
                            <input type="password" name="password" required autocomplete="off"></label>
                    <?php else: ?>
                        <input type="hidden" name="action" value="evaluate">
                        <blockquote class="full pcm-intent" dir="auto">“<?= htmlspecialchars(pcm_sig_intent('trainer')) ?>”</blockquote>
                        <p class="full pcm-empty"><?= __e('pcm.doc.trainer_signs', ['name' => pcm_sig_printed_name($pdo, $self), 'trainee' => (string)$a['name']]) ?></p>
                        <fieldset class="full pcm-kind">
                            <legend><?= __e('pcm.doc.f_result') ?></legend>
                            <label class="check"><input type="radio" name="result" value="pass" required> <?= __e('pcm.doc.result.pass') ?></label>
                            <label class="check"><input type="radio" name="result" value="practice"> <?= __e('pcm.doc.result.practice') ?></label>
                        </fieldset>
                        <label class="full"><?= __e('pcm.doc.f_eval_notes') ?><textarea name="notes" rows="2" maxlength="1000"></textarea></label>
                        <label><?= __e('pcm.doc.f_password') ?><input type="password" name="password" required autocomplete="off"></label>
                    <?php endif; ?>
                    <div class="full pcm-pad-wrap">
                        <span class="hint"><?= __e('pcm.doc.f_draw') ?></span>
                        <canvas class="pcm-pad" data-target="pcmSig<?= $i ?>" aria-label="<?= __e('pcm.doc.f_draw') ?>"></canvas>
                        <input type="hidden" id="pcmSig<?= $i ?>" name="signature_image">
                        <button type="button" class="pill-btn pill-sm" data-pad-clear="pcmSig<?= $i ?>"><?= __e('pcm.doc.clear_pad') ?></button>
                    </div>
                    <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e($a['kind'] === 'read' ? 'pcm.doc.sign_now' : 'pcm.doc.record_evaluation') ?></button></div>
                </form>
            </details>
        <?php endforeach; ?>
        <form method="POST" action="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>" class="pcm-toolbar pcm-sweep">
            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="add">
            <input type="text" name="names" maxlength="500" placeholder="<?= __e('pcm.doc.f_names_ph') ?>" aria-label="<?= __e('pcm.doc.f_names') ?>" class="grow">
            <select name="kind" aria-label="<?= __e('pcm.doc.c_kind') ?>"><option value="read"><?= __e('pcm.doc.kind.read') ?></option><?php if ((int)$v['has_evaluation'] === 1): ?><option value="practical"><?= __e('pcm.doc.kind.practical') ?></option><?php endif; ?></select>
            <button type="submit" class="pill-btn pill-info"><?= __e('pcm.doc.add_participants') ?></button>
        </form>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmSessToday">
        <h2 id="pcmSessToday"><?= __e('pcm.doc.signed_today') ?> <span class="pcm-chip is-ok"><?= count($today) ?></span></h2>
        <?php if ($today === []): ?><p class="pcm-empty">—</p><?php else: ?>
        <ul class="pcm-rules">
            <?php foreach ($today as $s): $ev = $s['evaluation'] ? json_decode((string)$s['evaluation'], true) : null; ?>
                <li><?= htmlspecialchars(wcc_date('H:i', (int)strtotime((string)$s['signed_at']))) ?> — <?= htmlspecialchars((string)$s['printed_name']) ?>
                    · <?= __e('pcm.doc.meaning.' . $s['meaning']) ?><?= is_array($ev) ? ' · ' . __e('pcm.doc.trainee_is', ['name' => pcm_sig_printed_name($pdo, (int)($ev['trainee'] ?? 0))]) . ' · ' . __e('pcm.doc.result.' . ($ev['result'] ?? 'practice')) : '' ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<script src="<?= htmlspecialchars(wcc_asset('/js/pcm-signpad.js'), ENT_QUOTES, 'UTF-8') ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
