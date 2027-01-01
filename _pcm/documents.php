<?php
/**
 * People & Competence - the document library: every training document, its current version, the draft in
 * progress, and how far its readers have got. Authors (pcm.docs.author) and approvers (pcm.docs.approve).
 * A document's own page is _pcm/document.php; the rules are in inc/pcm_documents.php.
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

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $r = pcm_doc_create($pdo, $self, pcm_perms_of($pdo, $self), (string)($_POST['code'] ?? ''), (string)($_POST['title'] ?? ''), (string)($_POST['doc_type'] ?? ''));
    if ($r['ok']) {
        header('Location: /_pcm/document.php?id=' . (int)$r['document_id']);
    } else {
        $_SESSION['pcm_notice'] = ['err', (string)$r['error']];
        $_SESSION['pcm_form'] = array_intersect_key($_POST, array_flip(['code', 'title', 'doc_type']));
        header('Location: /_pcm/documents.php?new=1');
    }
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
$form   = $_SESSION['pcm_form'] ?? [];
unset($_SESSION['pcm_notice'], $_SESSION['pcm_form']);

$q = trim((string)($_GET['q'] ?? ''));
$withdrawn = !empty($_GET['all']);
$sql = "SELECT d.*,
               (SELECT CONCAT(v.major, '.', v.minor, '|', v.version_id, '|', COALESCE(v.approved_at, '')) FROM pcm_doc_versions v
                 WHERE v.document_id = d.document_id AND v.status = 'approved' ORDER BY v.version_id DESC LIMIT 1) AS current_v,
               (SELECT v.status FROM pcm_doc_versions v WHERE v.document_id = d.document_id AND v.status IN ('draft','review') ORDER BY v.version_id DESC LIMIT 1) AS draft_status
          FROM pcm_documents d WHERE 1 = 1";
$args = [];
if (!$withdrawn) { $sql .= ' AND d.active = 1'; }
if ($q !== '') { $sql .= ' AND (d.code LIKE ? OR d.title LIKE ?)'; $like = '%' . addcslashes($q, '%_\\') . '%'; $args = [$like, $like]; }
$st = $pdo->prepare($sql . ' ORDER BY d.code');
$st->execute($args);
$docs = $st->fetchAll(PDO::FETCH_ASSOC);
$progress = [];
foreach ($pdo->query("SELECT a.version_id, SUM(a.status = 'signed') AS signed, SUM(a.status = 'open') AS open FROM pcm_assignments a
                        JOIN pcm_doc_versions v ON v.version_id = a.version_id AND v.status = 'approved' GROUP BY a.version_id")->fetchAll(PDO::FETCH_ASSOC) as $p) {
    $progress[(int)$p['version_id']] = $p;
}

$page_title = __('pcm.page.documents');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$fv = static fn(string $k): string => htmlspecialchars((string)($form[$k] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('pcm.page.documents') ?></h1>
            <p><?= __e('pcm.doc.library_intro') ?></p>
        </div>
        <?php if (!isset($_GET['new'])): ?><a class="pill-btn pill-success" href="/_pcm/documents.php?new=1">+ <?= __e('pcm.doc.new') ?></a><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <?php if (isset($_GET['new'])): ?>
    <section class="pcm-panel" aria-labelledby="pcmDocNew">
        <h2 id="pcmDocNew"><?= __e('pcm.doc.new') ?></h2>
        <form method="POST" action="/_pcm/documents.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <label><?= __e('pcm.doc.f_code') ?>
                <input type="text" name="code" required maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9._\-]{0,39}" value="<?= $fv('code') ?>">
                <span class="hint"><?= __e('pcm.doc.f_code_hint') ?></span></label>
            <label><?= __e('pcm.doc.f_type') ?>
                <select name="doc_type">
                    <?php foreach (PCM_DOC_TYPES as $t): ?><option value="<?= $t ?>"<?= ($form['doc_type'] ?? '') === $t ? ' selected' : '' ?>><?= __e('pcm.doc.type.' . $t) ?></option><?php endforeach; ?>
                </select></label>
            <label class="full"><?= __e('pcm.doc.f_title') ?>
                <input type="text" name="title" required maxlength="200" value="<?= $fv('title') ?>"></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('pcm.doc.create') ?></button>
                <a class="pill-btn" href="/_pcm/documents.php"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <form method="GET" action="/_pcm/documents.php" class="pcm-toolbar">
        <input type="search" name="q" value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= __e('pcm.doc.search') ?>" aria-label="<?= __e('pcm.doc.search') ?>">
        <label class="check"><input type="checkbox" name="all" value="1"<?= $withdrawn ? ' checked' : '' ?>> <?= __e('pcm.doc.show_withdrawn') ?></label>
        <button type="submit" class="pill-btn pill-info"><?= __e('pcm.matrix.apply') ?></button>
    </form>

    <section class="pcm-panel" aria-labelledby="pcmDocList">
        <h2 id="pcmDocList"><?= __e('pcm.doc.library') ?> <span class="pcm-chip"><?= count($docs) ?></span></h2>
        <?php if ($docs === []): ?>
            <p class="pcm-empty"><?= __e('pcm.doc.library_empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('pcm.doc.c_document') ?></th>
                    <th><?= __e('pcm.doc.f_type') ?></th>
                    <th><?= __e('pcm.doc.c_current') ?></th>
                    <th><?= __e('pcm.doc.c_draft') ?></th>
                    <th><?= __e('pcm.doc.c_progress') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($docs as $d):
                    $cur = $d['current_v'] ? explode('|', (string)$d['current_v']) : null;
                    $p = $cur ? ($progress[(int)$cur[1]] ?? null) : null; ?>
                    <tr<?= (int)$d['active'] === 1 ? '' : ' class="is-inactive"' ?>>
                        <td data-label="<?= __e('pcm.doc.c_document') ?>"><a href="/_pcm/document.php?id=<?= (int)$d['document_id'] ?>"><strong><?= htmlspecialchars((string)$d['title']) ?></strong></a>
                            <br><span class="pcm-empty"><?= htmlspecialchars((string)$d['code']) ?></span>
                            <?php if ((int)$d['active'] !== 1): ?> <span class="pcm-chip"><?= __e('pcm.doc.st.withdrawn') ?></span><?php endif; ?></td>
                        <td data-label="<?= __e('pcm.doc.f_type') ?>"><?= __e('pcm.doc.type.' . $d['doc_type']) ?></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.doc.c_current') ?>"><?= $cur ? htmlspecialchars((string)$cur[0]) . ($cur[2] !== '' ? '<br><span class="pcm-empty">' . htmlspecialchars(wcc_date('j M Y', (int)strtotime((string)$cur[2]))) . '</span>' : '') : '—' ?></td>
                        <td data-label="<?= __e('pcm.doc.c_draft') ?>"><?= $d['draft_status'] ? '<span class="pcm-chip ' . ($d['draft_status'] === 'review' ? 'is-warn' : 'is-info') . '">' . __e('pcm.doc.st.' . $d['draft_status']) . '</span>' : '—' ?></td>
                        <td data-label="<?= __e('pcm.doc.c_progress') ?>"><?= $p ? htmlspecialchars(__('pcm.doc.progress', ['signed' => (int)$p['signed'], 'open' => (int)$p['open']])) : '—' ?></td>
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
