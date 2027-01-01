<?php
/**
 * People & Competence - signed records: every signature on every document version, as signed - the printed
 * name, the time, the meaning and the exact statement, the hash of what was signed - with the chain check
 * that shows whether any record was removed or changed. Approvers (pcm.docs.approve) void a record here,
 * with the reason; nothing is ever deleted.
 *
 *   /_pcm/records.php?doc=N&q=..&meaning=..&voided=1
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.docs.approve');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_documents.php';
require_once __DIR__ . '/../inc/pagination.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$here = '/_pcm/records.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $back = (string)($_POST['back'] ?? '');
    if (!preg_match('#^/_pcm/records\.php(\?[A-Za-z0-9_=&%.\-]*)?$#', $back)) { $back = '/_pcm/records.php'; }
    $r = pcm_sig_void($pdo, $self, pcm_perms_of($pdo, $self), (int)($_POST['signature_id'] ?? 0), (string)($_POST['reason'] ?? ''));
    $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', __('pcm.doc.void_done')] : ['err', (string)$r['error']];
    header('Location: ' . $back);
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$chain = pcm_sig_chain_verify($pdo);
$pg = wcc_page_params(50);
$docF = (int)($_GET['doc'] ?? 0);
$meaning = (string)($_GET['meaning'] ?? '');
$withVoided = !empty($_GET['voided']);
$where = []; $args = [];
if ($docF > 0) { $where[] = 'v.document_id = ?'; $args[] = $docF; }
if (in_array($meaning, ['read', 'trainer', 'review', 'approval'], true)) { $where[] = 's.meaning = ?'; $args[] = $meaning; }
if (!$withVoided) { $where[] = 's.voided_at IS NULL'; }
if ($pg['q'] !== '') { $where[] = '(s.printed_name LIKE ? OR d.code LIKE ? OR d.title LIKE ?)'; $like = '%' . addcslashes($pg['q'], '%_\\') . '%'; array_push($args, $like, $like, $like); }
$w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$from = ' FROM pcm_signatures s JOIN pcm_doc_versions v ON v.version_id = s.version_id JOIN pcm_documents d ON d.document_id = v.document_id';
$cnt = $pdo->prepare('SELECT COUNT(*)' . $from . $w);
$cnt->execute($args);
$total = (int)$cnt->fetchColumn();
$st = $pdo->prepare('SELECT s.*, v.major, v.minor, v.document_id, d.code, d.title' . $from . $w . ' ORDER BY s.signed_at DESC, s.signature_id DESC' . wcc_limit_clause($pg));
$st->execute($args);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
$docs = $pdo->query('SELECT document_id, code, title FROM pcm_documents ORDER BY code')->fetchAll(PDO::FETCH_ASSOC);

$page_title = __('pcm.page.records');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.page.records') ?></h1>
        <p><?= __e('pcm.doc.records_intro') ?></p>
        <p><a class="pill-btn" href="/_pcm/export.php?what=signatures">⬇ <?= __e('pcm.export.download') ?></a></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <div class="pcm-notice <?= $chain['ok'] ? 'is-ok' : 'is-err' ?>" role="status">
        <?= $chain['ok'] ? __e('pcm.doc.chain_ok', ['n' => $chain['checked']])
                         : __e('pcm.doc.chain_broken', ['n' => $chain['checked'], 'ids' => implode(', ', $chain['broken']) ?: '—']) . ($chain['head_ok'] ? '' : ' ' . __e('pcm.doc.chain_head')) ?>
    </div>

    <form method="GET" action="/_pcm/records.php" class="pcm-toolbar">
        <input type="search" name="q" value="<?= htmlspecialchars((string)$pg['q'], ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= __e('pcm.doc.search_records') ?>" aria-label="<?= __e('pcm.doc.search_records') ?>">
        <select name="doc" aria-label="<?= __e('pcm.doc.c_document') ?>"><option value="0"><?= __e('pcm.doc.all_documents') ?></option>
            <?php foreach ($docs as $d): ?><option value="<?= (int)$d['document_id'] ?>"<?= $docF === (int)$d['document_id'] ? ' selected' : '' ?>><?= htmlspecialchars($d['code'] . ' · ' . $d['title']) ?></option><?php endforeach; ?></select>
        <select name="meaning" aria-label="<?= __e('pcm.doc.c_meaning') ?>"><option value=""><?= __e('pcm.doc.all_meanings') ?></option>
            <?php foreach (['read', 'trainer', 'approval'] as $m): ?><option value="<?= $m ?>"<?= $meaning === $m ? ' selected' : '' ?>><?= __e('pcm.doc.meaning.' . $m) ?></option><?php endforeach; ?></select>
        <label class="check"><input type="checkbox" name="voided" value="1"<?= $withVoided ? ' checked' : '' ?>> <?= __e('pcm.doc.show_voided') ?></label>
        <button type="submit" class="pill-btn pill-info"><?= __e('pcm.matrix.apply') ?></button>
    </form>

    <section class="pcm-panel" aria-labelledby="pcmRecList">
        <h2 id="pcmRecList"><?= __e('pcm.doc.records') ?> <span class="pcm-chip"><?= $total ?></span></h2>
        <?php if ($rows === []): ?>
            <p class="pcm-empty"><?= __e('pcm.doc.no_records') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack pcm-records">
                <thead><tr>
                    <th><?= __e('pcm.doc.m_name') ?></th>
                    <th><?= __e('pcm.doc.c_document') ?></th>
                    <th><?= __e('pcm.doc.m_meaning') ?></th>
                    <th><?= __e('pcm.doc.m_time') ?></th>
                    <th><?= __e('pcm.doc.m_hash') ?></th>
                    <th><?= __e('pcm.cred.c_actions') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $s): $ev = $s['evaluation'] ? json_decode((string)$s['evaluation'], true) : null; ?>
                    <tr<?= $s['voided_at'] ? ' class="is-inactive"' : '' ?>>
                        <td data-label="<?= __e('pcm.doc.m_name') ?>"><strong><?= htmlspecialchars((string)$s['printed_name']) ?></strong>
                            <?php if ($s['signature_image']): ?><br><img class="pcm-sig-img" src="<?= htmlspecialchars((string)$s['signature_image'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= __e('pcm.doc.drawn_alt', ['name' => (string)$s['printed_name']]) ?>"><?php endif; ?></td>
                        <td data-label="<?= __e('pcm.doc.c_document') ?>"><a href="/_pcm/document.php?id=<?= (int)$s['document_id'] ?>"><?= htmlspecialchars((string)$s['title']) ?></a>
                            <br><span class="pcm-empty"><?= htmlspecialchars((string)$s['code']) ?> · <?= (int)$s['major'] ?>.<?= (int)$s['minor'] ?></span></td>
                        <td data-label="<?= __e('pcm.doc.m_meaning') ?>"><?= __e('pcm.doc.meaning.' . $s['meaning']) ?>
                            <br><span class="pcm-empty">“<?= htmlspecialchars((string)$s['intent']) ?>”</span>
                            <?php if (is_array($ev)): ?><br><?= __e('pcm.doc.trainee_is', ['name' => pcm_sig_printed_name($pdo, (int)($ev['trainee'] ?? 0))]) ?>
                                <br><span class="pcm-chip <?= ($ev['result'] ?? '') === 'pass' ? 'is-ok' : 'is-warn' ?>"><?= __e('pcm.doc.result.' . (($ev['result'] ?? '') === 'pass' ? 'pass' : 'practice')) ?></span>
                                <?php if (!empty($ev['notes'])): ?> <span class="pcm-empty"><?= htmlspecialchars((string)$ev['notes']) ?></span><?php endif; ?><?php endif; ?></td>
                        <td data-label="<?= __e('pcm.doc.m_time') ?>"><span class="pcm-num"><?= htmlspecialchars(wcc_date('j M Y', (int)strtotime((string)$s['signed_at']))) ?></span><br><span class="pcm-num pcm-empty"><?= htmlspecialchars(wcc_date('H:i:s', (int)strtotime((string)$s['signed_at']))) ?></span></td>
                        <td data-label="<?= __e('pcm.doc.m_hash') ?>"><?php if ((int)$s['legacy'] === 1): ?><span class="pcm-chip"><?= __e('pcm.doc.legacy') ?></span><br><code class="pcm-hash"><?= htmlspecialchars(substr((string)$s['legacy_hash'], 0, 16)) ?>…</code>
                            <?php else: ?><code class="pcm-hash" title="<?= htmlspecialchars((string)$s['content_hash'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(substr((string)$s['content_hash'], 0, 16)) ?>…</code><?php endif; ?></td>
                        <td data-label="<?= __e('pcm.cred.c_actions') ?>">
                        <?php if ($s['voided_at']): ?>
                            <span class="pcm-chip is-err"><?= __e('pcm.doc.voided') ?></span><br><span class="pcm-empty"><?= htmlspecialchars((string)$s['void_reason']) ?></span>
                        <?php elseif ($s['meaning'] !== 'approval' && (int)$s['user_id'] !== $self): ?>
                            <form method="POST" action="/_pcm/records.php" class="pcm-revoke">
                                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                <input type="hidden" name="back" value="<?= htmlspecialchars($here, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="signature_id" value="<?= (int)$s['signature_id'] ?>">
                                <input type="text" name="reason" required maxlength="255" placeholder="<?= __e('pcm.cred.reason_ph') ?>" aria-label="<?= __e('pcm.cred.reason_ph') ?>">
                                <button type="submit" class="pill-btn pill-sm pill-danger"><?= __e('pcm.doc.void') ?></button>
                            </form>
                        <?php else: ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= wcc_pager_html($pg, $total, 'records') ?>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
