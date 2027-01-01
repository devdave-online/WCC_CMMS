<?php
/**
 * People & Competence - credential approvals: what people submitted and is waiting for someone else to
 * check against the evidence. pcm.certs.approve only, and never one's own - the rule is
 * pcm_cred_decide() (and a CHECK in the table); this page only shows the queue and passes the decision on.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.certs.approve');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_skills.php';
require_once __DIR__ . '/../inc/pcm_credentials.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $decision = (string)($_POST['decision'] ?? '');
    if ($decision === 'approve' || $decision === 'reject') {
        $r = pcm_cred_decide($pdo, $self, pcm_perms_of($pdo, $self), (int)($_POST['credential_id'] ?? 0), $decision === 'approve', (string)($_POST['note'] ?? ''));
        $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', __($decision === 'approve' ? 'pcm.cred.approved' : 'pcm.cred.rejected')] : ['err', (string)$r['error']];
    }
    header('Location: /_pcm/approvals.php');
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$rows = $pdo->query("SELECT c.*, t.name AS type_name, t.validity_months, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS holder,
                            COALESCE(NULLIF(TRIM(s.full_name), ''), s.username) AS submitter,
                            o.issued_on AS old_issued, o.expires_on AS old_expires
                       FROM pcm_credentials c
                       JOIN pcm_credential_types t ON t.type_id = c.type_id
                       JOIN users u ON u.user_id = c.user_id
                  LEFT JOIN users s ON s.user_id = c.submitted_by
                  LEFT JOIN pcm_credentials o ON o.credential_id = c.supersedes_id
                      WHERE c.status = 'pending'
                   ORDER BY c.submitted_at")->fetchAll(PDO::FETCH_ASSOC);

$page_title = __('pcm.page.approvals');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$fmt = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '—';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.page.approvals') ?></h1>
        <p><?= __e('pcm.cred.approvals_intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmApprovals">
        <h2 id="pcmApprovals"><?= __e('pcm.cred.waiting') ?> <span class="pcm-chip<?= $rows ? ' is-warn' : '' ?>"><?= count($rows) ?></span></h2>
        <?php if ($rows === []): ?>
            <p class="pcm-empty"><?= __e('pcm.cred.nothing_waiting') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table">
                <thead><tr>
                    <th><?= __e('pcm.ladder.person') ?></th>
                    <th><?= __e('pcm.cred.c_credential') ?></th>
                    <th><?= __e('pcm.cred.c_issued') ?></th>
                    <th><?= __e('pcm.cred.c_expires') ?></th>
                    <th><?= __e('pcm.cred.c_evidence') ?></th>
                    <th><?= __e('pcm.cred.c_submitted') ?></th>
                    <th><?= __e('pcm.cred.c_decision') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $c): ?>
                    <tr>
                        <td><a href="/_pcm/person.php?id=<?= (int)$c['user_id'] ?>"><?= htmlspecialchars((string)$c['holder']) ?></a></td>
                        <td><strong><?= htmlspecialchars((string)$c['type_name']) ?></strong>
                            <?php if ($c['reference'] || $c['issuer']): ?><br><span class="pcm-empty"><?= htmlspecialchars(trim(($c['reference'] ?? '') . ($c['reference'] && $c['issuer'] ? ' · ' : '') . ($c['issuer'] ?? ''))) ?></span><?php endif; ?>
                            <?php if ($c['supersedes_id']): ?><br><span class="pcm-chip is-info"><?= __e('pcm.cred.renews', ['date' => $fmt($c['old_expires'])]) ?></span><?php endif; ?></td>
                        <td class="pcm-num"><?= htmlspecialchars($fmt($c['issued_on'])) ?></td>
                        <td class="pcm-num"><?= $c['expires_on'] ? htmlspecialchars($fmt($c['expires_on'])) : __e('pcm.cred.no_expiry') ?></td>
                        <td><?= empty($c['evidence_file']) ? '—' : '<a href="/_pcm/evidence.php?id=' . (int)$c['credential_id'] . '" target="_blank" rel="noopener">' . __e('pcm.cred.view_evidence') . '</a>' ?></td>
                        <td><?= htmlspecialchars(wcc_date('j M Y, H:i', (int)strtotime((string)$c['submitted_at']))) ?>
                            <?php if ((int)$c['submitted_by'] !== (int)$c['user_id']): ?><br><span class="pcm-empty"><?= htmlspecialchars((string)$c['submitter']) ?></span><?php endif; ?></td>
                        <td>
                        <?php if ((int)$c['user_id'] === $self): ?>
                            <span class="pcm-empty"><?= __e('pcm.cred.own_waits') ?></span>
                        <?php else: ?>
                            <form method="POST" action="/_pcm/approvals.php" class="pcm-decide">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="credential_id" value="<?= (int)$c['credential_id'] ?>">
                                <input type="text" name="note" maxlength="255" placeholder="<?= __e('pcm.cred.note_ph') ?>" aria-label="<?= __e('pcm.cred.note_ph') ?>">
                                <span class="pcm-row-actions">
                                    <button type="submit" name="decision" value="approve" class="pill-btn pill-sm pill-success"><?= __e('pcm.cred.approve') ?></button>
                                    <button type="submit" name="decision" value="reject" class="pill-btn pill-sm pill-danger"><?= __e('pcm.cred.reject') ?></button>
                                </span>
                            </form>
                        <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="pcm-empty"><?= __e('pcm.cred.reject_needs_note') ?></p>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
