<?php
/**
 * Phone entries: what the server finally refused from a phone (X-09 step 12; David 2026-10-22 Q11/Q12, 2026-11-04 E).
 *
 * "Finally refused": the answer kept with the entry's action id is a refusal, so the same id sent again gets the same answer, or the
 * door refused it before taking it (inc/client_actions.php, WCC_CLIENT_ACTION_REVIEW_SQL). Work-order entries kept after the order
 * closed are here too: no other page shows what they said.
 *
 * Whoever can sign off tickets (closeout_tickets) sees every entry and may dismiss one; anyone else sees their own, read only. No new
 * permission. Dismissing changes nothing else: it is audited, the row stays, and nothing here applies an entry. The phone keeps its
 * own copy until its owner sends it again or presses Got it.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/client_actions.php';

$pdo = get_wcc_db_connection();
$self = '/_maint/phone_entries.php';
$uid = (int)$_SESSION['user_id'];
$canAll = can('closeout_tickets');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    if (!$canAll) {
        require_perm('closeout_tickets');
    }
    $id = is_string($_POST['id'] ?? null) ? (string)$_POST['id'] : '';
    $st = $pdo->prepare('UPDATE client_actions SET dismissed_at = NOW(), dismissed_by = ? WHERE client_action_id = ? AND dismissed_at IS NULL AND ' . WCC_CLIENT_ACTION_REVIEW_SQL);
    $st->execute([$uid, $id]);
    if ($st->rowCount() > 0) {
        wcc_audit_log('client_action.dismiss', 'client_actions', $id, ['dismissed_at' => null], ['dismissed_by' => $uid], 'Phone entry reviewed and dismissed');
        $_SESSION['wcc_entry_notice'] = ['ok', __('entry.review.dismissed')];
    } else {
        $_SESSION['wcc_entry_notice'] = ['err', __('entry.review.err_missing')];
    }
    header('Location: ' . $self);
    exit;
}
$notice = $_SESSION['wcc_entry_notice'] ?? null;
unset($_SESSION['wcc_entry_notice']);

$pg = wcc_page_params(50);
[$searchSql, $searchBind] = wcc_search_clause($pg['q'], ['c.entity_id', 'c.response', 'c.request', 'u.full_name', 'u.username']);
$base = ' FROM client_actions c LEFT JOIN users u ON u.user_id = c.user_id WHERE dismissed_at IS NULL AND ' . WCC_CLIENT_ACTION_REVIEW_SQL
      . ($canAll ? '' : ' AND c.user_id = ?') . ($searchSql !== '' ? ' AND ' . $searchSql : '');
$args = array_merge($canAll ? [] : [$uid], $searchBind);
$cnt = $pdo->prepare('SELECT COUNT(*)' . $base);
$cnt->execute($args);
$total = (int)$cnt->fetchColumn();
$st = $pdo->prepare("SELECT c.client_action_id, c.kind, c.made_at, c.received_at, c.entity_id, c.after_state, c.http_code, c.response, c.request,
                            COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS person" . $base . ' ORDER BY c.received_at DESC, c.client_action_id' . wcc_limit_clause($pg));
$st->execute($args);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$kinds = ['ticket.create' => 'entry.review.kind.create', 'ticket.takeover' => 'entry.review.kind.takeover', 'ticket.hold' => 'entry.review.kind.hold', 'ticket.closeout' => 'entry.review.kind.closeout',
          'ticket.comment' => 'entry.review.kind.comment', 'photo' => 'entry.review.kind.photo', 'wo.start' => 'entry.review.kind.wo_start',
          'wo.complete' => 'entry.review.kind.wo_complete', 'wo.action' => 'entry.review.kind.wo_action'];
$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$when = static fn(?string $d): string => $d ? wcc_date('j M Y, H:i', (int)strtotime($d)) : '—';
$csrf = $e(wcc_csrf_token());

$page_title = __('nav.phone_entries');
$extra_css = [wcc_asset('/css/pcm.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('nav.phone_entries') ?></h1>
        <p><?= __e($canAll ? 'entry.review.intro_all' : 'entry.review.intro_own') ?></p>
    </header>

    <?php if (is_array($notice)): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="entryReviewList">
        <h2 id="entryReviewList"><?= __e('entry.review.list_title') ?> <span class="pcm-chip"><?= $total ?></span></h2>
        <?= wcc_pager_html($pg, $total, 'rows') ?>
        <?php if ($rows === []): ?>
            <p class="pcm-empty"><?= __e('entry.review.empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('entry.review.c_made') ?></th><th><?= __e('entry.review.c_arrived') ?></th><th><?= __e('entry.review.c_who') ?></th>
                    <th><?= __e('entry.review.c_what') ?></th><th><?= __e('entry.review.c_why') ?></th>
                    <?php if ($canAll): ?><th><span class="sr-only"><?= __e('entry.review.c_actions') ?></span></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $answer = json_decode((string)$r['response'], true);
                    $sent = json_decode((string)$r['request'], true);
                    $record = (string)($r['entity_id'] ?: ($sent['ticket_id'] ?? $sent['wo_id'] ?? $sent['parent_id'] ?? ''));
                    $kept = (int)$r['http_code'] < 400 && (string)$r['after_state'] !== 'refused'; ?>
                    <tr data-entry-id="<?= $e($r['client_action_id']) ?>">
                        <td class="pcm-num" data-label="<?= __e('entry.review.c_made') ?>"><?= $e($when($r['made_at'])) ?></td>
                        <td class="pcm-num" data-label="<?= __e('entry.review.c_arrived') ?>"><?= $e($when($r['received_at'])) ?></td>
                        <td data-label="<?= __e('entry.review.c_who') ?>"><?= $e($r['person']) ?></td>
                        <td data-label="<?= __e('entry.review.c_what') ?>"><?= __e($kinds[(string)$r['kind']] ?? 'entry.review.kind.other') ?> <span dir="auto"><?= $e($record) ?></span>
                            <details><summary><?= __e('entry.review.sent') ?></summary>
                            <?php if (is_array($sent)): ?><pre dir="auto"><?= $e(json_encode($sent, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                            <?php else: ?><p class="pcm-empty"><?= __e('entry.review.sent_none') ?></p><?php endif; ?>
                            </details></td>
                        <td data-label="<?= __e('entry.review.c_why') ?>"><span class="pcm-chip <?= $kept ? 'is-info' : 'is-err' ?>"><?= __e($kept ? 'entry.review.state_kept' : 'entry.review.state_refused') ?></span>
                            <span dir="auto"><?= $e(is_array($answer) ? ($answer['message'] ?? __('entry.review.why_none')) : __('entry.review.why_none')) ?></span></td>
                        <?php if ($canAll): ?>
                        <td><form method="POST" action="<?= $self ?>" class="pcm-inline-form">
                            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= $e($r['client_action_id']) ?>">
                            <button type="submit" class="pill-btn pill-sm"><?= __e('entry.review.dismiss') ?></button></form></td>
                        <?php endif; ?>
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
