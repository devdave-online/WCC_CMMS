<?php
/**
 * Process Parameters (PPCL) - approvals (X-10, David's grill answers 2026-10-22 and 2026-10-28): out-of-limit readings
 * that operators sent for an engineer's decision instead of handing their device over. Engineers and Admins
 * (ppcl.override.approve) approve or reject here or from their phone; supervisors (ppcl.audit.view) see the queue and
 * may withdraw a request (Q8, Q15). Every rule is inc/ppcl_override_queue.php's - this page shows the queue and passes
 * the decision on: nobody decides their own request, the engineer who rejected a value does not decide its second ask,
 * a decision needs its reason, a set that must be signed needs the engineer's drawing.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppcl.override.approve') && !can('ppcl.audit.view')) { require_perm('ppcl.override.approve'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppcl_override_queue.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$mayDecide   = can('ppcl.override.approve');
$maySupervise = can('ppcl.audit.view');
$here = '/_ppcl/approvals.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $id = (int)($_POST['request_id'] ?? 0);
    $act = (string)($_POST['decision'] ?? '');
    $before = ppcl_ovq_get($pdo, $id);
    $vars = ['param' => (string)($before['param_label'] ?? ''), 'value' => trim((string)($before['value_display'] ?? '') . ' ' . (string)($before['unit'] ?? ''))];
    if ($act === 'approve' || $act === 'reject') {
        $r = ppcl_ovq_decide($pdo, $id, $self, $act === 'approve', (string)($_POST['reason'] ?? ''), $_POST['signature'] ?? null);
        $_SESSION['ppcl_notice'] = !$r['ok'] ? ['err', ppcl_ovq_error_text($r['error'])]
            : ['ok', $act === 'approve' ? __('ppcl.ovq.done_approved', $vars) : __('ppcl.ovq.done_rejected', $vars)];
    } elseif ($act === 'withdraw') {
        $w = ppcl_ovq_withdraw($pdo, $id, $self, $before !== null && (int)$before['requester_id'] === $self ? 'operator' : 'supervisor');
        $_SESSION['ppcl_notice'] = $w['ok'] ? ['ok', __('ppcl.ovq.done_withdrawn', $vars)] : ['err', ppcl_ovq_error_text($w['error'])];
    }
    header('Location: ' . $here, true, 303);
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
unset($_SESSION['ppcl_notice']);

$waiting = ppcl_ovq_list($pdo, 'waiting', ['per' => 0, 'offset' => 0, 'all' => true])['rows'];
$recent  = ppcl_ovq_list($pdo, 'decided', ['per' => 30, 'offset' => 0, 'all' => false])['rows'];
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');

$page_title = __('ppcl.page.approvals');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-approvals.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$when = static fn(?string $t): string => $t !== null && $t !== '' ? wcc_date('j M, H:i', (int)strtotime($t)) : '—';
$value = static fn(array $r): string => (str_contains((string)$r['value'], ';') ? str_replace(';', '; ', (string)$r['value'])
                                         : ((string)$r['value_display'] !== '' ? (string)$r['value_display'] : (string)$r['value'])) . ((string)$r['unit'] !== '' ? ' ' . $r['unit'] : '');
$limits = static function (array $r): string {
    $u = (string)$r['unit'] !== '' ? ' ' . $r['unit'] : '';
    return match (true) {
        $r['limit_min'] !== null && $r['limit_max'] !== null => __('ppcl.ovq.limits', ['min' => (string)$r['limit_min'], 'max' => (string)$r['limit_max'] . $u]),
        $r['limit_min'] !== null => __('ppcl.ovq.limit_min', ['min' => (string)$r['limit_min'] . $u]),
        $r['limit_max'] !== null => __('ppcl.ovq.limit_max', ['max' => (string)$r['limit_max'] . $u]),
        default => '',
    };
};
$where = static function (array $r) use ($e): string {
    $line = (string)($r['line_name'] ?? '') !== '' ? (string)$r['line_name'] . ((string)($r['line_code'] ?? '') !== '' ? ' (' . $r['line_code'] . ')' : '') : (string)$r['line_id'];
    return '<strong>' . $e($line) . '</strong><span class="ppcl-ovq-sub">' . $e((string)($r['process_name'] ?? $r['process_id'])) . ' · ' . $e($r['set_name']) . '</span>';
};
$reading = static function (array $r) use ($e, $value, $limits): string {
    $dir = match ((string)$r['direction']) { 'above' => __('ppcl.ovq.dir_above'), 'below' => __('ppcl.ovq.dir_below'), default => '' };
    return $e($r['param_label']) . '<span class="ppcl-ovq-value">' . $e($value($r)) . '</span>'
         . '<span class="ppcl-ovq-sub">' . $e($limits($r)) . ($dir !== '' ? ' · ' . $e($dir) : '') . '</span>';
};
?>
<main class="dashboard-container pcm-wrap pcm-wide">
    <header class="pcm-head">
        <h1><?= __e('ppcl.page.approvals') ?></h1>
        <p><?= __e('ppcl.ovq.intro') ?></p>
        <?php if (!$mayDecide): ?><p class="pcm-empty"><?= __e('ppcl.ovq.intro_readonly') ?></p><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="<?= $notice[0] === 'ok' ? 'status' : 'alert' ?>"><?= $e($notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclOvqWaiting">
        <h2 id="ppclOvqWaiting"><?= __e('ppcl.ovq.waiting') ?> <span class="pcm-chip<?= $waiting ? ' is-warn' : '' ?>" id="ppclOvqCount"><?= count($waiting) ?></span></h2>
        <?php if ($waiting === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.ovq.none_waiting') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack ppcl-ovq-table" id="ppclOvqQueue">
                <thead><tr>
                    <th><?= __e('ppcl.ovq.c_asked') ?></th>
                    <th><?= __e('ppcl.ovq.c_where') ?></th>
                    <th><?= __e('ppcl.ovq.c_reading') ?></th>
                    <th><?= __e('ppcl.ovq.c_note') ?></th>
                    <th><?= __e('ppcl.ovq.c_ends') ?></th>
                    <th><?= __e('ppcl.ovq.c_action') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($waiting as $r):
                    $id = (int)$r['request_id'];
                    $own = (int)$r['requester_id'] === $self;
                    $iRejected = $r['previous_request_id'] !== null && (int)($r['prev_decided_by'] ?? 0) === $self;
                    $mustSign = (int)$r['must_sign'] === 1; ?>
                    <tr data-request="<?= $id ?>">
                        <td data-label="<?= __e('ppcl.ovq.c_asked') ?>"><strong><?= $e($r['requester_name'] ?? '—') ?></strong>
                            <span class="ppcl-ovq-sub"><?= $e($when((string)$r['requested_at'])) ?></span>
                            <?php if ((int)$r['waited_min'] * 60 >= PPCL_OVQ_ESCALATE_AFTER): ?><span class="pcm-chip is-warn"><?= __e('ppcl.ovq.overdue') ?></span><?php endif; ?>
                            <?php if ((int)$r['attempt'] === 2): ?><span class="pcm-chip is-info"><?= __e('ppcl.ovq.second_ask') ?></span><?php endif; ?></td>
                        <td data-label="<?= __e('ppcl.ovq.c_where') ?>"><div class="ppcl-ovq-cell"><?= $where($r) ?>
                            <?php if ($mustSign): ?><span class="pcm-chip"><?= __e('ppcl.ovq.must_sign') ?></span><?php endif; ?></div></td>
                        <td data-label="<?= __e('ppcl.ovq.c_reading') ?>"><div class="ppcl-ovq-cell"><?= $reading($r) ?></div></td>
                        <td data-label="<?= __e('ppcl.ovq.c_note') ?>"><div class="ppcl-ovq-cell">
                            <?= (string)($r['note'] ?? '') !== '' ? $e($r['note']) : '<span class="pcm-empty">—</span>' ?>
                            <?php if ($r['previous_request_id'] !== null): ?>
                                <span class="ppcl-ovq-prev"><?= __e('ppcl.ovq.prev_rejected', ['name' => (string)($r['prev_decider_name'] ?? '—'), 'reason' => (string)($r['prev_reason'] ?? '')]) ?></span>
                            <?php endif; ?></div></td>
                        <td data-label="<?= __e('ppcl.ovq.c_ends') ?>"><div class="ppcl-ovq-cell"><span class="pcm-num"><?= $e($when((string)$r['expires_at'])) ?></span></div></td>
                        <td data-label="<?= __e('ppcl.ovq.c_action') ?>" class="ppcl-ovq-act"><div class="ppcl-ovq-cell">
                        <?php if ($mayDecide && $own): ?>
                            <span class="pcm-empty"><?= __e('ppcl.ovq.yours') ?></span>
                        <?php elseif ($mayDecide && $iRejected): ?>
                            <span class="pcm-empty"><?= __e('ppcl.ovq.you_rejected') ?></span>
                        <?php elseif ($mayDecide): ?>
                            <details class="ppcl-ovq-decide">
                                <summary class="pill-btn pill-sm pill-info"><?= __e('ppcl.ovq.decide') ?></summary>
                                <form method="POST" action="<?= $here ?>" class="ppcl-ovq-form" id="ppclOvqForm<?= $id ?>">
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    <input type="hidden" name="request_id" value="<?= $id ?>">
                                    <label><?= __e('ppcl.ovq.f_reason') ?>
                                        <textarea name="reason" rows="2" maxlength="<?= PPCL_OVQ_REASON_MAX ?>" required></textarea>
                                        <span class="ppcl-ovq-sub"><?= __e('ppcl.ovq.f_reason_hint') ?></span></label>
                                    <?php if ($mustSign): ?>
                                    <div class="ppcl-ovq-sig">
                                        <span class="ppcl-ovq-sub"><?= __e('ppcl.ovq.sign_hint') ?></span>
                                        <canvas class="ppcl-ovq-pad" aria-label="<?= __e('ppcl.ovq.f_signature') ?>"></canvas>
                                        <input type="hidden" name="signature" value="">
                                        <p class="pcm-notice is-err ppcl-ovq-sigerr" role="alert" hidden><?= __e('ppcl.ovq.js_sign') ?></p>
                                        <button type="button" class="pill-btn pill-sm ppcl-ovq-clear"><?= __e('ppcl.ovq.clear') ?></button>
                                    </div>
                                    <?php endif; ?>
                                    <span class="pcm-row-actions">
                                        <button type="submit" name="decision" value="approve" class="pill-btn pill-sm pill-success"><?= __e('ppcl.ovq.approve') ?></button>
                                        <button type="submit" name="decision" value="reject" class="pill-btn pill-sm pill-danger"><?= __e('ppcl.ovq.reject') ?></button>
                                    </span>
                                </form>
                            </details>
                        <?php endif; ?>
                        <?php if ($maySupervise || $own): ?>
                            <form method="POST" action="<?= $here ?>" id="ppclOvqWithdraw<?= $id ?>" class="ppcl-ovq-withdraw">
                                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                <input type="hidden" name="request_id" value="<?= $id ?>">
                                <input type="hidden" name="decision" value="withdraw">
                                <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('ppclOvqWithdraw<?= $id ?>', <?= __jsa('ppcl.ovq.withdraw_confirm') ?>, <?= __jsa('ppcl.ovq.withdraw') ?>)"><?= __e('ppcl.ovq.withdraw') ?></button>
                            </form>
                        <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="ppclOvqRecent">
        <h2 id="ppclOvqRecent"><?= __e('ppcl.ovq.recent') ?></h2>
        <?php if ($recent === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.ovq.none_recent') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack ppcl-ovq-table" id="ppclOvqRecentList">
                <thead><tr>
                    <th><?= __e('ppcl.ovq.c_asked') ?></th>
                    <th><?= __e('ppcl.ovq.c_where') ?></th>
                    <th><?= __e('ppcl.ovq.c_reading') ?></th>
                    <th><?= __e('ppcl.ovq.c_decision') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($recent as $r):
                    $st = (string)$r['status'];
                    [$chip, $label] = match ($st) {
                        'approved'  => ['is-ok', __('ppcl.ovq.st.approved')],
                        'rejected'  => ['is-err', __('ppcl.ovq.st.rejected')],
                        'expired'   => ['is-warn', __('ppcl.ovq.st.expired')],
                        default     => ['', __('ppcl.ovq.st.withdrawn')],
                    };
                    $by = match ($st) {
                        'approved', 'rejected' => __('ppcl.ovq.by_at', ['name' => (string)($r['decider_name'] ?? '—'), 'at' => $when((string)$r['decided_at'])]),
                        'expired'   => __('ppcl.ovq.expired_at', ['at' => $when((string)$r['expires_at'])]),
                        default     => __('ppcl.ovq.by_at', ['name' => (string)($r['withdrawer_name'] ?? '—'), 'at' => $when((string)$r['withdrawn_at'])])
                                       . ((string)($r['withdraw_reason'] ?? '') !== '' ? ' · ' . ppcl_ovq_why_text((string)$r['withdraw_reason']) : ''),
                    }; ?>
                    <tr data-request="<?= (int)$r['request_id'] ?>">
                        <td data-label="<?= __e('ppcl.ovq.c_asked') ?>"><strong><?= $e($r['requester_name'] ?? '—') ?></strong>
                            <span class="ppcl-ovq-sub"><?= $e($when((string)$r['requested_at'])) ?></span>
                            <?php if ((int)$r['attempt'] === 2): ?><span class="pcm-chip is-info"><?= __e('ppcl.ovq.second_ask') ?></span><?php endif; ?></td>
                        <td data-label="<?= __e('ppcl.ovq.c_where') ?>"><div class="ppcl-ovq-cell"><?= $where($r) ?></div></td>
                        <td data-label="<?= __e('ppcl.ovq.c_reading') ?>"><div class="ppcl-ovq-cell"><?= $reading($r) ?></div></td>
                        <td data-label="<?= __e('ppcl.ovq.c_decision') ?>"><div class="ppcl-ovq-cell"><span class="pcm-chip <?= $chip ?>"><?= $e($label) ?></span>
                            <span class="ppcl-ovq-sub"><?= $e($by) ?></span>
                            <?php if ((string)($r['decision_reason'] ?? '') !== ''): ?><span class="ppcl-ovq-reason"><?= $e($r['decision_reason']) ?></span><?php endif; ?>
                            <?php if ($st === 'approved' && (string)($r['signature'] ?? '') !== ''): ?><span class="ppcl-ovq-sub"><?= __e('ppcl.ovq.signed') ?></span><?php endif; ?></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</main>
<script src="<?= $e(wcc_asset('/js/ppcl-approvals.js')) ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
