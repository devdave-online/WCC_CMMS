<?php
/**
 * People & Competence - one training document: its draft, review, current version, assignments and history.
 *
 *   /_pcm/document.php?id=N          the document
 *   /_pcm/document.php?id=N&v=M      one of its versions, read-only (history)
 *
 * Authors (pcm.docs.author) edit drafts, send them for review, start revisions and assign; approvers
 * (pcm.docs.approve) also approve - never their own work, with their password - return, and withdraw.
 * Every rule is in inc/pcm_documents.php; this page decides what to offer.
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
$isApprover = !empty($perms['pcm.docs.approve']);
$docId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$doc   = pcm_doc_get($pdo, $docId);
if ($doc === null) {
    wcc_user_error(__('pcm.doc.err_not_found'), '', 404);
}
$here = '/_pcm/document.php?id=' . $docId;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if ($_POST === [] && $_FILES === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $_SESSION['pcm_notice'] = ['err', __('pcm.wi.err_invalid')];
        header('Location: ' . $here);
        exit;
    }
    wcc_csrf_require($_POST['csrf'] ?? null);
    $vid = (int)($_POST['version_id'] ?? 0);
    $r = ['ok' => false, 'error' => __('pcm.ladder.err_action')];
    $okMsg = '';
    switch ((string)($_POST['action'] ?? '')) {
        case 'save':
        case 'save_submit':
            $skills = [];
            foreach ((array)($_POST['skill_level'] ?? []) as $sid => $lvl) { if ((int)$lvl > 0) { $skills[(int)$sid] = (int)$lvl; } }
            $r = pcm_doc_save_draft($pdo, $self, $perms, $vid, [
                'title' => (string)($_POST['title'] ?? ''), 'wi_json' => (string)($_POST['wi_json'] ?? ''), 'change_note' => (string)($_POST['change_note'] ?? ''),
                'requires_retraining' => !empty($_POST['requires_retraining']), 'has_evaluation' => !empty($_POST['has_evaluation']), 'skills' => $skills,
            ]);
            $okMsg = __('pcm.doc.saved');
            if ($r['ok'] && $_POST['action'] === 'save_submit') {
                $r = pcm_doc_submit($pdo, $self, $perms, $vid);
                $okMsg = __('pcm.doc.submitted');
            }
            break;
        case 'approve':
            $r = pcm_doc_approve($pdo, $self, $perms, $vid, (string)($_POST['password'] ?? ''));
            $okMsg = $r['ok'] ? __n('pcm.doc.approved_assigned', (int)$r['assigned']) : '';
            break;
        case 'return':
            $r = pcm_doc_return($pdo, $self, $perms, $vid, (string)($_POST['note'] ?? ''));
            $okMsg = __('pcm.doc.returned');
            break;
        case 'revise':
            $r = pcm_doc_new_revision($pdo, $self, $perms, $docId);
            $okMsg = __('pcm.doc.revision_started');
            break;
        case 'assign':
            $who = pcm_doc_resolve_people($pdo, (string)($_POST['names'] ?? ''), (int)($_POST['skill_id'] ?? 0), (int)($_POST['role_level'] ?? 0));
            $r = pcm_doc_assign($pdo, $self, $perms, $vid, $who['ids'], (string)($_POST['kind'] ?? 'read'), (string)($_POST['due_on'] ?? ''));
            $okMsg = $r['ok'] ? __n('pcm.doc.assigned_n', (int)$r['assigned']) . ($who['unknown'] ? ' ' . __('pcm.doc.unknown_names', ['names' => implode(', ', $who['unknown'])]) : '') : '';
            break;
        case 'comment':
            $r = pcm_doc_comment($pdo, $self, $perms, $vid, (string)($_POST['body'] ?? ''));
            $okMsg = __('pcm.doc.commented');
            break;
        case 'withdraw':
            $r = pcm_doc_withdraw($pdo, $self, $perms, $docId, (string)($_POST['reason'] ?? ''));
            $okMsg = __('pcm.doc.withdrawn');
            break;
    }
    $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', $okMsg] : ['err', (string)($r['error'] ?? '')];
    header('Location: ' . $here);
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$versions = pcm_doc_versions($pdo, $docId);
$current  = pcm_doc_current($pdo, $docId);
$draft    = pcm_doc_open_draft($pdo, $docId);
$viewId   = isset($_GET['v']) && ctype_digit((string)$_GET['v']) ? (int)$_GET['v'] : 0;
$view     = $viewId > 0 ? pcm_doc_version($pdo, $viewId) : null;
if ($view !== null && (int)$view['document_id'] !== $docId) { $view = null; }
$skills   = pcm_skills($pdo);
$names = [];
foreach ($pdo->query("SELECT user_id, COALESCE(NULLIF(TRIM(full_name), ''), username) FROM users")->fetchAll(PDO::FETCH_KEY_PAIR) as $u => $n) { $names[(int)$u] = (string)$n; }
$who = static fn($u): string => $u ? htmlspecialchars($names[(int)$u] ?? ('#' . (int)$u)) : '—';
$fmt = static fn(?string $d): string => $d ? wcc_date('j M Y, H:i', (int)strtotime($d)) : '—';

$assignments = [];
if ($current) {
    $st = $pdo->prepare("SELECT a.*, (SELECT MAX(s.signed_at) FROM pcm_signatures s WHERE s.assignment_id = a.assignment_id AND s.voided_at IS NULL) AS signed_at
                           FROM pcm_assignments a WHERE a.version_id = ? AND a.status <> 'voided' ORDER BY a.status, a.assigned_at DESC");
    $st->execute([(int)$current['version_id']]);
    $assignments = $st->fetchAll(PDO::FETCH_ASSOC);
}
$comments = [];
if ($draft) {
    $st = $pdo->prepare('SELECT * FROM pcm_doc_comments WHERE version_id = ? ORDER BY created_at');
    $st->execute([(int)$draft['version_id']]);
    $comments = $st->fetchAll(PDO::FETCH_ASSOC);
}
$draftSkills = $draft ? pcm_doc_skills($pdo, (int)$draft['version_id']) : [];
$roles = function_exists('get_all_roles') ? get_all_roles() : [];

$page_title = (string)$doc['title'];
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/pcm-wi.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= htmlspecialchars((string)$doc['title']) ?></h1>
            <p><?= htmlspecialchars((string)$doc['code']) ?> · <?= __e('pcm.doc.type.' . $doc['doc_type']) ?>
               <?php if ((int)$doc['active'] !== 1): ?> · <span class="pcm-chip"><?= __e('pcm.doc.st.withdrawn') ?></span><?php endif; ?>
               · <a href="/_pcm/documents.php"><?= __e('pcm.doc.back_library') ?></a></p>
        </div>
        <?php if ($current): ?><a class="pill-btn pill-info" href="/_pcm/session.php?v=<?= (int)$current['version_id'] ?>"><?= __e('pcm.doc.run_session') ?></a><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

<?php if ($view !== null): /* a version from the history, read-only */ ?>
    <section class="pcm-panel pcm-doc" aria-labelledby="pcmDocView">
        <h2 id="pcmDocView"><?= __e('pcm.doc.version_n', ['n' => pcm_doc_number($view)]) ?> <span class="pcm-chip"><?= __e('pcm.doc.st.' . $view['status']) ?></span>
            <a class="pill-btn pill-sm" href="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>"><?= __e('pcm.doc.back_document') ?></a></h2>
        <?php if ($view['change_note']): ?><p class="pcm-empty"><?= __e('pcm.doc.what_changed') ?> <?= htmlspecialchars((string)$view['change_note']) ?></p><?php endif; ?>
        <p class="pcm-toolbar"><a class="pill-btn pill-sm" href="/_pcm/print.php?v=<?= (int)$view['version_id'] ?>" target="_blank" rel="noopener">🖨 <?= __e('pcm.wi.print') ?></a></p>
        <?= pcm_doc_render($pdo, $view) ?>
    </section>
<?php else: ?>

    <?php if ($draft && $draft['status'] === 'draft'): $d = $draft;
        $photoUrls = [];
        foreach (array_keys(pcm_doc_images($pdo, (int)$d['version_id'])) as $iid) { $photoUrls[(string)$iid] = '/_pcm/doc_image.php?id=' . (int)$iid; }
        $editorData = ['wi' => pcm_doc_wi($d), 'photos' => (object)$photoUrls]; ?>
    <section class="pcm-panel" aria-labelledby="pcmDocDraft">
        <h2 id="pcmDocDraft"><?= __e('pcm.doc.draft_n', ['n' => pcm_doc_number($d)]) ?> <span class="pcm-chip is-info"><?= __e('pcm.doc.st.draft') ?></span></h2>
        <?php if ($d['review_note']): ?><div class="pcm-notice is-err"><?= __e('pcm.doc.returned_because') ?> <?= htmlspecialchars((string)$d['review_note']) ?></div><?php endif; ?>
        <form method="POST" action="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>" class="pcm-form pcm-doc-edit" id="pcmWiForm">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="version_id" value="<?= (int)$d['version_id'] ?>">
            <input type="hidden" name="wi_json" id="pcmWiJson" value="">
            <label class="full"><?= __e('pcm.doc.f_title') ?>
                <input type="text" name="title" required maxlength="200" dir="auto" value="<?= htmlspecialchars((string)$doc['title'], ENT_QUOTES, 'UTF-8') ?>"></label>
            <div class="full pcm-wi-tabs">
                <div role="tablist" aria-label="<?= __e('pcm.wi.editor') ?>">
                    <button type="button" role="tab" id="pcmWiTabEdit" aria-controls="pcmWiEditor" data-wi-tab="edit" aria-selected="true"><?= __e('pcm.wi.tab_edit') ?></button>
                    <button type="button" role="tab" id="pcmWiTabPreview" aria-controls="pcmWiPreview" data-wi-tab="preview" aria-selected="false"><?= __e('pcm.wi.tab_preview') ?></button>
                </div>
                <a class="pill-btn pill-sm" href="/_pcm/print.php?v=<?= (int)$d['version_id'] ?>" target="_blank" rel="noopener">🖨 <?= __e('pcm.wi.print') ?></a>
                <span class="hint"><?= __e('pcm.wi.print_saved_hint') ?></span>
            </div>
            <div class="full pcm-wie" id="pcmWiEditor" role="tabpanel" aria-labelledby="pcmWiTabEdit" data-version="<?= (int)$d['version_id'] ?>">
                <noscript><p class="pcm-notice is-err"><?= __e('pcm.wi.noscript') ?></p></noscript>
            </div>
            <div class="full pcm-wie-preview" id="pcmWiPreview" role="tabpanel" aria-labelledby="pcmWiTabPreview" hidden>
                <iframe name="pcmWiPreviewFrame" id="pcmWiPreviewFrame" class="pcm-wie-frame" sandbox="allow-same-origin" title="<?= __e('pcm.wi.tab_preview') ?>"></iframe>
            </div>
            <label class="full"><?= __e('pcm.doc.f_change_note') ?>
                <input type="text" name="change_note" maxlength="500" dir="auto" value="<?= htmlspecialchars((string)$d['change_note'], ENT_QUOTES, 'UTF-8') ?>"></label>
            <label class="check"><input type="checkbox" name="requires_retraining" value="1"<?= (int)$d['requires_retraining'] === 1 ? ' checked' : '' ?>> <?= __e('pcm.doc.f_retraining') ?></label>
            <label class="check"><input type="checkbox" name="has_evaluation" value="1"<?= (int)$d['has_evaluation'] === 1 ? ' checked' : '' ?>> <?= __e('pcm.doc.f_evaluation') ?></label>
            <fieldset class="full pcm-prereqs">
                <legend><?= __e('pcm.doc.f_skills') ?></legend>
                <?php if ($skills === []): ?><span class="hint"><?= __e('pcm.doc.f_skills_none') ?></span><?php endif; ?>
                <?php foreach ($skills as $sid => $s): ?>
                    <label><?= htmlspecialchars((string)$s['name']) ?>
                        <select name="skill_level[<?= (int)$sid ?>]">
                            <option value="0">—</option>
                            <?php for ($l = 1; $l <= 3; $l++): ?><option value="<?= $l ?>"<?= ($draftSkills[$sid] ?? 0) === $l ? ' selected' : '' ?>><?= $l ?> — <?= htmlspecialchars(pcm_level_name($l)) ?></option><?php endfor; ?>
                        </select></label>
                <?php endforeach; ?>
                <span class="hint"><?= __e('pcm.doc.f_skills_hint') ?></span>
            </fieldset>
            <div class="full pcm-toolbar">
                <button type="submit" name="action" value="save" class="pill-btn pill-info"><?= __e('pcm.doc.save') ?></button>
                <button type="submit" name="action" value="save_submit" class="pill-btn pill-success"><?= __e('pcm.doc.save_submit') ?></button>
            </div>
        </form>
        <script type="application/json" id="pcmWiData" nonce="<?= WCC_CN ?>"><?= json_encode($editorData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
        <script src="<?= htmlspecialchars(wcc_asset('/js/pcm-wi-editor.js'), ENT_QUOTES, 'UTF-8') ?>" nonce="<?= WCC_CN ?>" defer></script>
    </section>
    <?php elseif ($draft && $draft['status'] === 'review'): $d = $draft; $mine = $self === (int)$d['created_by'] || $self === (int)$d['submitted_by']; ?>
    <section class="pcm-panel pcm-doc" aria-labelledby="pcmDocReview">
        <h2 id="pcmDocReview"><?= __e('pcm.doc.review_n', ['n' => pcm_doc_number($d)]) ?> <span class="pcm-chip is-warn"><?= __e('pcm.doc.st.review') ?></span></h2>
        <p class="pcm-empty"><?= __e('pcm.doc.sent_by', ['name' => $names[(int)$d['submitted_by']] ?? '—', 'date' => $fmt($d['submitted_at'])]) ?>
            <?php if ($d['change_note']): ?> · <?= __e('pcm.doc.what_changed') ?> <?= htmlspecialchars((string)$d['change_note']) ?><?php endif; ?></p>
        <?= pcm_doc_render($pdo, $d) ?>
        <p class="pcm-empty"><?= __e((int)$d['requires_retraining'] === 1 ? 'pcm.doc.retrains' : 'pcm.doc.no_retrain') ?></p>
        <?php if ($isApprover && !$mine): ?>
            <form method="POST" action="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>" class="pcm-form pcm-sign" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="version_id" value="<?= (int)$d['version_id'] ?>">
                <blockquote class="full pcm-intent" dir="auto">“<?= htmlspecialchars(pcm_sig_intent('approval')) ?>”</blockquote>
                <p class="full pcm-empty"><?= __e('pcm.doc.signing_as', ['name' => pcm_sig_printed_name($pdo, $self)]) ?> · <code class="pcm-hash"><?= htmlspecialchars((string)$d['content_hash']) ?></code></p>
                <label><?= __e('pcm.doc.f_password') ?><input type="password" name="password" autocomplete="current-password"></label>
                <label><?= __e('pcm.doc.f_return_note') ?><input type="text" name="note" maxlength="500"></label>
                <div class="full pcm-toolbar">
                    <button type="submit" name="action" value="approve" class="pill-btn pill-success"><?= __e('pcm.doc.approve') ?></button>
                    <button type="submit" name="action" value="return" class="pill-btn pill-danger"><?= __e('pcm.doc.return') ?></button>
                </div>
            </form>
        <?php elseif ($isApprover): ?>
            <p class="pcm-notice is-err"><?= __e('pcm.doc.own_needs_other') ?></p>
        <?php else: ?>
            <p class="pcm-empty"><?= __e('pcm.doc.waits_approver') ?></p>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($draft): ?>
    <section class="pcm-panel" aria-labelledby="pcmDocComments">
        <h2 id="pcmDocComments"><?= __e('pcm.doc.comments') ?> <span class="pcm-chip"><?= count($comments) ?></span></h2>
        <?php foreach ($comments as $c): ?>
            <div class="pcm-comment"><strong><?= $who($c['user_id']) ?></strong> <span class="pcm-empty"><?= htmlspecialchars($fmt($c['created_at'])) ?></span>
                <p><?= nl2br(htmlspecialchars((string)$c['body'], ENT_QUOTES, 'UTF-8'), false) ?></p></div>
        <?php endforeach; ?>
        <form method="POST" action="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="comment">
            <input type="hidden" name="version_id" value="<?= (int)$draft['version_id'] ?>">
            <label class="full"><?= __e('pcm.doc.add_comment') ?><textarea name="body" rows="2" maxlength="2000" required></textarea></label>
            <div class="full"><button type="submit" class="pill-btn pill-sm"><?= __e('pcm.doc.post_comment') ?></button></div>
        </form>
    </section>
    <?php endif; ?>

    <section class="pcm-panel pcm-doc" aria-labelledby="pcmDocCurrent">
        <h2 id="pcmDocCurrent"><?= __e('pcm.doc.current') ?>
            <?php if ($current): ?><span class="pcm-chip is-ok"><?= __e('pcm.doc.version_n', ['n' => pcm_doc_number($current)]) ?></span><?php endif; ?>
            <?php if ($current && !$draft): ?>
                <form method="POST" action="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>" class="pcm-inline-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="revise">
                    <button type="submit" class="pill-btn pill-sm"><?= __e('pcm.doc.new_revision') ?></button>
                </form>
            <?php endif; ?></h2>
        <?php if (!$current): ?>
            <p class="pcm-empty"><?= __e('pcm.doc.no_current') ?></p>
        <?php else: ?>
            <p class="pcm-toolbar"><a class="pill-btn pill-sm" href="/_pcm/print.php?v=<?= (int)$current['version_id'] ?>" target="_blank" rel="noopener">🖨 <?= __e('pcm.wi.print') ?></a></p>
            <?= pcm_doc_render($pdo, $current) ?>

            <h3 class="pcm-sub"><?= __e('pcm.doc.assign') ?></h3>
            <form method="POST" action="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>" class="pcm-form">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="assign">
                <input type="hidden" name="version_id" value="<?= (int)$current['version_id'] ?>">
                <label class="full"><?= __e('pcm.doc.f_names') ?>
                    <textarea name="names" rows="2" placeholder="<?= __e('pcm.doc.f_names_ph') ?>"></textarea></label>
                <label><?= __e('pcm.doc.f_by_skill') ?>
                    <select name="skill_id"><option value="0">—</option><?php foreach ($skills as $sid => $s): ?><option value="<?= (int)$sid ?>"><?= htmlspecialchars((string)$s['name']) ?></option><?php endforeach; ?></select></label>
                <label><?= __e('pcm.doc.f_by_role') ?>
                    <select name="role_level"><option value="0">—</option><?php foreach ($roles as $lvl => $rn): ?><option value="<?= (int)$lvl ?>"><?= htmlspecialchars(is_array($rn) ? (string)($rn['name'] ?? $lvl) : (string)$rn) ?></option><?php endforeach; ?></select></label>
                <label><?= __e('pcm.doc.c_kind') ?>
                    <select name="kind"><option value="read"><?= __e('pcm.doc.kind.read') ?></option><?php if ((int)$current['has_evaluation'] === 1): ?><option value="practical"><?= __e('pcm.doc.kind.practical') ?></option><?php endif; ?></select></label>
                <label><?= __e('pcm.doc.c_due') ?><input type="date" name="due_on" min="<?= date('Y-m-d') ?>"></label>
                <div class="full"><button type="submit" class="pill-btn pill-info"><?= __e('pcm.doc.assign_now') ?></button></div>
            </form>

            <h3 class="pcm-sub"><?= __e('pcm.doc.assigned') ?> <span class="pcm-chip"><?= count($assignments) ?></span></h3>
            <?php if ($assignments === []): ?>
                <p class="pcm-empty"><?= __e('pcm.doc.nobody_assigned') ?></p>
            <?php else: ?>
            <div class="pcm-table-wrap">
                <table class="data-table pcm-table pcm-stack">
                    <thead><tr><th><?= __e('pcm.ladder.person') ?></th><th><?= __e('pcm.doc.c_kind') ?></th><th><?= __e('pcm.doc.c_due') ?></th><th><?= __e('pcm.cred.c_state') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($assignments as $a): ?>
                        <tr>
                            <td data-label="<?= __e('pcm.ladder.person') ?>"><a href="/_pcm/person.php?id=<?= (int)$a['user_id'] ?>"><?= $who($a['user_id']) ?></a></td>
                            <td data-label="<?= __e('pcm.doc.c_kind') ?>"><?= __e('pcm.doc.kind.' . $a['kind']) ?><?= $a['source'] !== 'manual' ? ' <span class="pcm-empty">· ' . __e('pcm.doc.source.' . $a['source']) . '</span>' : '' ?></td>
                            <td class="pcm-num" data-label="<?= __e('pcm.doc.c_due') ?>"><?= $a['due_on'] ? htmlspecialchars(wcc_date('j M Y', (int)strtotime((string)$a['due_on']))) : '—' ?></td>
                            <td data-label="<?= __e('pcm.cred.c_state') ?>"><?= $a['status'] === 'signed' ? '<span class="pcm-chip is-ok">' . __e('pcm.doc.signed_on', ['date' => $fmt($a['signed_at'])]) . '</span>' : '<span class="pcm-chip is-warn">' . __e('pcm.doc.st_open') . '</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <?php if ($isApprover): ?>
            <form method="POST" action="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>" class="pcm-toolbar pcm-sweep">
                <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="withdraw">
                <input type="text" name="reason" required maxlength="255" placeholder="<?= __e('pcm.cred.reason_ph') ?>" aria-label="<?= __e('pcm.cred.reason_ph') ?>">
                <button type="submit" class="pill-btn pill-danger"><?= __e('pcm.doc.withdraw') ?></button>
                <span class="pcm-empty grow"><?= __e('pcm.doc.withdraw_hint') ?></span>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmDocHistory">
        <h2 id="pcmDocHistory"><?= __e('pcm.doc.history') ?></h2>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr><th><?= __e('pcm.doc.c_version') ?></th><th><?= __e('pcm.cred.c_state') ?></th><th><?= __e('pcm.doc.c_note') ?></th><th><?= __e('pcm.doc.c_approved') ?></th></tr></thead>
                <tbody>
                <?php foreach ($versions as $hv): ?>
                    <tr>
                        <td class="pcm-num" data-label="<?= __e('pcm.doc.c_version') ?>"><a href="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>&amp;v=<?= (int)$hv['version_id'] ?>"><?= htmlspecialchars(pcm_doc_number($hv)) ?></a></td>
                        <td data-label="<?= __e('pcm.cred.c_state') ?>"><?= __e('pcm.doc.st.' . $hv['status']) ?><?= $hv['legacy_dtms_id'] ? ' <span class="pcm-empty">· DTMS</span>' : '' ?></td>
                        <td data-label="<?= __e('pcm.doc.c_note') ?>"><?= htmlspecialchars((string)($hv['change_note'] ?? '')) ?: '—' ?></td>
                        <td data-label="<?= __e('pcm.doc.c_approved') ?>"><?= $hv['approved_at'] ? $who($hv['approved_by']) . '<br><span class="pcm-empty">' . htmlspecialchars($fmt($hv['approved_at'])) . '</span>' : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($isApprover): ?><p><a href="/_pcm/records.php?doc=<?= $docId ?>"><?= __e('pcm.doc.see_records') ?></a></p><?php endif; ?>
    </section>
</main>
</body>
</html>
