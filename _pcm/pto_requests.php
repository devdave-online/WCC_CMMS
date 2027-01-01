<?php
/**
 * People & Competence - time-off requests (DR-07 A14, David 2026-10-28): what people asked for on My Profile and is
 * waiting for an approver. manage_pto only, and never one's own request - the rule is wcc_pto_request_decide()
 * (and a CHECK in the table); this page shows the queue, what accepting would take from each balance, and passes the
 * decision on. Balances themselves are set on the People page, through the same rules file.
 * Below it the settings of the monthly leave days (OP-110, inc/pto_monthly.php), under the same permission.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('manage_pto');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pto_requests.php';
require_once __DIR__ . '/../inc/pto_monthly.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $decision = (string)($_POST['decision'] ?? '');
    if ($decision === 'approve' || $decision === 'reject') {
        $r = wcc_pto_request_decide($pdo, (int)($_POST['request_id'] ?? 0), $self, $decision === 'approve', (string)($_POST['reason'] ?? ''));
        $_SESSION['pcm_notice'] = !$r['ok'] ? ['err', wcc_pto_error_text($r['error'])]
            : ($decision === 'approve'
                ? ['ok', ($r['days'] > 0 ? __n('pto.page.accepted', $r['days'], ['days' => wcc_pto_days_text($r['days'])]) : __('pto.page.accepted_none'))
                         . ' ' . __((int)($r['told'] ?? 0) > 0 ? 'pto.page.person_told' : 'pto.page.person_not_told')]
                : ['ok', __('pto.page.rejected') . ' ' . __((int)($r['told'] ?? 0) > 0 ? 'pto.page.person_told' : 'pto.page.person_not_told')]);
    }
    if ((string)($_POST['action'] ?? '') === 'monthly') {
        $r = wcc_pto_monthly_save($pdo, $_POST, $self);
        if (!$r['ok']) {
            $_SESSION['pcm_notice'] = ['err', wcc_pto_monthly_error_text($r['error'])];
            foreach (['on', 'first', 'day', 'max', 'new_year', 'carry_max'] as $k) {   /* what was typed comes back with the message */
                $_SESSION['pto_monthly_form'][$k] = is_string($_POST[$k] ?? null) ? mb_substr((string)$_POST[$k], 0, 20) : '';
            }
        } else {
            $msg = [__($r['on'] ? 'pto.monthly.saved_on' : 'pto.monthly.saved_off')];
            if ($r['run'] !== null && ($r['run']['done'] ?? []) !== [] && $r['run']['people'] > 0) {
                $msg[] = __n('pto.monthly.saved_added', $r['run']['people'], ['month' => wcc_pto_month_name((string)end($r['run']['done']))]);
            }
            $_SESSION['pcm_notice'] = ['ok', implode(' ', $msg)];
        }
        header('Location: /_pcm/pto_requests.php#ptoMonthly', true, 303);
        exit;
    }
    header('Location: /_pcm/pto_requests.php', true, 303);
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
$typed = is_array($_SESSION['pto_monthly_form'] ?? null) ? $_SESSION['pto_monthly_form'] : null;
unset($_SESSION['pcm_notice'], $_SESSION['pto_monthly_form']);

$today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
$mon = wcc_pto_monthly_settings($pdo);
$monYear = (int)substr($today, 0, 4);
$monPeople = wcc_pto_monthly_people($pdo, $monYear);
$monForm = $typed ?? [
    'on' => $mon['on'] ? '1' : '', 'first' => $mon['on'] ? $mon['from'] : substr($today, 0, 7), 'day' => (string)$mon['day'],
    'max' => $mon['max'] === null ? '' : wcc_pto_days_text($mon['max']), 'new_year' => $mon['new_year'], 'carry_max' => wcc_pto_days_text($mon['carry_max']),
];
$monFirstOpen = !$mon['on'] || wcc_pto_monthly_first_open($mon, $today);

$queue = wcc_pto_queue($pdo);
$recent = $pdo->query("SELECT r.*, COALESCE(NULLIF(u.full_name, ''), u.username) AS person,
                              COALESCE(NULLIF(d.full_name, ''), d.username) AS decided_by_name
                         FROM pto_requests r
                         JOIN users u ON u.user_id = r.user_id
                    LEFT JOIN users d ON d.user_id = r.decided_by
                        WHERE r.status <> 'pending'
                     ORDER BY COALESCE(r.decided_at, r.withdrawn_at, r.submitted_at) DESC, r.request_id DESC
                        LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
$canPeople = can('manage_users');          /* the People page, where balances are set */
$canProfile = can('pcm.people.view');      /* a person's PCM profile */

$page_title = __('pcm.page.pto_requests');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$fmt = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '—';
$range = static fn(array $r): string => $fmt((string)$r['start_date']) . ($r['end_date'] !== $r['start_date'] ? ' – ' . $fmt((string)$r['end_date']) : '');
$who = static function (array $r) use ($canProfile): string {
    $name = htmlspecialchars((string)$r['person'], ENT_QUOTES, 'UTF-8');
    return $canProfile ? '<a href="/_pcm/person.php?id=' . (int)$r['user_id'] . '">' . $name . '</a>' : $name;
};
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.page.pto_requests') ?></h1>
        <p><?= __e('pto.page.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="<?= $notice[0] === 'ok' ? 'status' : 'alert' ?>"><?= htmlspecialchars((string)$notice[1], ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ptoWaiting">
        <h2 id="ptoWaiting"><?= __e('pto.page.waiting') ?> <span class="pcm-chip<?= $queue ? ' is-warn' : '' ?>"><?= count($queue) ?></span></h2>
        <?php if ($queue === []): ?>
            <p class="pcm-empty"><?= __e('pto.page.nothing_waiting') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pto-queue">
                <thead><tr>
                    <th><?= __e('pto.page.c_person') ?></th>
                    <th><?= __e('pto.page.c_dates') ?></th>
                    <th><?= __e('pto.page.c_counted') ?></th>
                    <th><?= __e('pto.page.c_balance') ?></th>
                    <th><?= __e('pto.page.c_submitted') ?></th>
                    <th><?= __e('pto.page.c_decision') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($queue as $r):
                    $count = $r['count_now']; ?>
                    <tr>
                        <td><?= $who($r) ?><?php if ((string)($r['badge_number'] ?? '') !== ''): ?><br><span class="pcm-empty"><?= htmlspecialchars((string)$r['badge_number'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></td>
                        <td><?= htmlspecialchars($range($r), ENT_QUOTES, 'UTF-8') ?>
                            <?php if ($r['day_part'] === 'half'): ?><br><span class="pcm-chip is-info"><?= __e('profile.pto.half_days') ?></span><?php endif; ?>
                            <?php if ((string)($r['note'] ?? '') !== ''): ?><br><span class="pcm-empty"><?= htmlspecialchars((string)$r['note'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></td>
                        <td class="pcm-num">
                            <?php if ($count['dates'] === []): ?>
                                <span class="pcm-empty"><?= __e('pto.page.none_counted') ?></span>
                            <?php else: ?>
                                <strong><?= htmlspecialchars(wcc_pto_days_text((float)$count['days']), ENT_QUOTES, 'UTF-8') ?></strong>
                                <br><span class="pcm-empty"><?= htmlspecialchars(implode(', ', array_map(static fn(array $d): string => wcc_date('j M', (int)strtotime((string)$d['date'])), $count['dates'])), ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="pcm-num">
                            <?php foreach ($r['years'] as $y): ?>
                                <div><?= __e('pto.page.balance_line', ['year' => (string)$y['year'], 'now' => wcc_pto_days_text($y['now']), 'after' => wcc_pto_days_text($y['after'])]) ?>
                                    <?php if ($y['after'] < 0): ?> <span class="pcm-chip is-err"><?= __e('pto.page.goes_negative') ?></span><?php endif; ?></div>
                            <?php endforeach; ?>
                        </td>
                        <td><?= htmlspecialchars(wcc_date('j M Y, H:i', (int)strtotime((string)$r['submitted_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                        <?php if ((int)$r['user_id'] === $self): ?>
                            <span class="pcm-empty"><?= __e('pto.page.own_waits') ?></span>
                        <?php else: ?>
                            <form method="POST" action="/_pcm/pto_requests.php" class="pcm-decide">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>">
                                <input type="text" name="reason" maxlength="255" placeholder="<?= __e('pto.page.reason_ph') ?>" aria-label="<?= __e('pto.page.reason_ph') ?>">
                                <span class="pcm-row-actions">
                                    <button type="submit" name="decision" value="approve" class="pill-btn pill-sm pill-success"><?= __e('pto.page.accept') ?></button>
                                    <button type="submit" name="decision" value="reject" class="pill-btn pill-sm pill-danger"><?= __e('pto.page.reject') ?></button>
                                </span>
                            </form>
                        <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="pcm-empty"><?= __e('pto.page.reject_needs_reason') ?></p>
        <?php endif; ?>
        <p class="pcm-empty"><?= __e('pto.page.balances_on_people') ?><?php if ($canPeople): ?> <a href="/_pcm/people.php"><?= __e('pcm.page.people') ?></a><?php endif; ?></p>
    </section>

    <section class="pcm-panel" aria-labelledby="ptoRecent">
        <h2 id="ptoRecent"><?= __e('pto.page.recent') ?></h2>
        <?php if ($recent === []): ?>
            <p class="pcm-empty"><?= __e('pto.page.nothing_recent') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table">
                <thead><tr>
                    <th><?= __e('pto.page.c_person') ?></th>
                    <th><?= __e('pto.page.c_dates') ?></th>
                    <th><?= __e('profile.pto.col_days') ?></th>
                    <th><?= __e('profile.pto.col_status') ?></th>
                    <th><?= __e('pto.page.c_when') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($recent as $r):
                    $st = (string)$r['status'];
                    $stText = match ($st) {
                        'approved' => __('profile.pto.st_approved', ['name' => (string)($r['decided_by_name'] ?? '')]),
                        'rejected' => __('profile.pto.st_rejected', ['reason' => (string)($r['decision_note'] ?? '')]),
                        default    => __('profile.pto.st_withdrawn'),
                    };
                    $when = (string)($r['withdrawn_at'] ?? '') !== '' ? (string)$r['withdrawn_at'] : (string)($r['decided_at'] ?? $r['submitted_at']); ?>
                    <tr>
                        <td><?= $who($r) ?></td>
                        <td><?= htmlspecialchars($range($r), ENT_QUOTES, 'UTF-8') ?><?= $r['day_part'] === 'half' ? ' · ' . __e('profile.pto.half_days') : '' ?></td>
                        <td class="pcm-num"><?= htmlspecialchars(wcc_pto_days_text((float)$r['days']), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="pcm-chip <?= $st === 'approved' ? 'is-ok' : ($st === 'rejected' ? 'is-err' : '') ?>"><?= htmlspecialchars($stText, ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td><?= htmlspecialchars(wcc_date('j M Y, H:i', (int)strtotime($when)), ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" id="ptoMonthly" aria-labelledby="ptoMonthlyTitle">
        <h2 id="ptoMonthlyTitle"><?= __e('pto.monthly.title') ?> <span class="pcm-chip <?= $mon['on'] ? 'is-ok' : 'is-warn' ?>" id="ptoMonthlyState"><?= __e($mon['on'] ? 'pto.monthly.on' : 'pto.monthly.off') ?></span></h2>
        <?php if (!$mon['on']): ?>
            <p><?= __e('pto.monthly.off_line') ?></p>
        <?php else: ?>
            <p><?= __e('pto.monthly.on_line', ['date' => wcc_date('j M Y', (int)strtotime($mon['next'] . sprintf('-%02d', $mon['day'])))]) ?>
                <?php if ($mon['last'] !== null): ?><?= __e('pto.monthly.last_line', ['month' => wcc_pto_month_name($mon['last']['month']), 'people' => (string)$mon['last']['people'], 'days' => wcc_pto_days_text($mon['last']['days'])]) ?><?php endif; ?></p>
        <?php endif; ?>
        <p class="pcm-empty"><?= $monPeople > 0 ? htmlspecialchars(__n('pto.monthly.people', $monPeople, ['year' => (string)$monYear]), ENT_QUOTES, 'UTF-8') : __e('pto.monthly.people_none', ['year' => (string)$monYear]) ?></p>
        <form method="POST" action="/_pcm/pto_requests.php" class="pcm-form" id="ptoMonthlyForm">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="monthly">
            <label class="check full"><input type="checkbox" name="on" value="1"<?= $monForm['on'] === '1' ? ' checked' : '' ?>> <?= __e('pto.monthly.f_on') ?></label>
            <?php if ($monFirstOpen): ?>
            <label><?= __e('pto.monthly.f_first') ?>
                <select name="first">
                <?php for ($i = 0; $i <= WCC_PTO_MONTHLY_AHEAD; $i++): $m = wcc_pto_month_add(substr($today, 0, 7), $i); ?>
                    <option value="<?= $m ?>"<?= $monForm['first'] === $m ? ' selected' : '' ?>><?= htmlspecialchars(wcc_pto_month_name($m), ENT_QUOTES, 'UTF-8') ?></option>
                <?php endfor; ?>
                </select>
                <span class="hint"><?= __e('pto.monthly.f_first_hint') ?></span></label>
            <?php endif; ?>
            <label><?= __e('pto.monthly.f_day') ?>
                <input type="number" name="day" required min="1" max="<?= WCC_PTO_MONTHLY_LAST_DAY ?>" value="<?= htmlspecialchars((string)$monForm['day'], ENT_QUOTES, 'UTF-8') ?>">
                <span class="hint"><?= __e('pto.monthly.f_day_hint', ['max' => WCC_PTO_MONTHLY_LAST_DAY]) ?></span></label>
            <label><?= __e('pto.monthly.f_max') ?>
                <input type="number" name="max" min="0" max="9999" step="any" value="<?= htmlspecialchars((string)$monForm['max'], ENT_QUOTES, 'UTF-8') ?>">
                <span class="hint"><?= __e('pto.monthly.f_max_hint') ?></span></label>
            <label><?= __e('pto.monthly.f_rule') ?>
                <select name="new_year" id="ptoNewYear">
                    <option value="all"<?= $monForm['new_year'] === 'all' ? ' selected' : '' ?>><?= __e('pto.monthly.rule_all') ?></option>
                    <option value="limit"<?= $monForm['new_year'] === 'limit' ? ' selected' : '' ?>><?= __e('pto.monthly.rule_limit') ?></option>
                    <option value="zero"<?= $monForm['new_year'] === 'zero' ? ' selected' : '' ?>><?= __e('pto.monthly.rule_zero') ?></option>
                </select>
                <span class="hint"><?= __e('pto.monthly.f_rule_hint') ?></span></label>
            <label id="ptoCarry"><?= __e('pto.monthly.f_carry') ?>
                <input type="number" name="carry_max" min="0" max="9999" step="any" value="<?= htmlspecialchars((string)$monForm['carry_max'], ENT_QUOTES, 'UTF-8') ?>"></label>
            <div class="full"><button type="submit" class="pill-btn pill-info"><?= __e('pto.monthly.save') ?></button></div>
        </form>
    </section>
</main>
<script nonce="<?= WCC_CN ?>">
(function () {
    /* the number of days matters for one of the three rules only */
    var rule = document.getElementById('ptoNewYear'), carry = document.getElementById('ptoCarry');
    function show() { carry.hidden = rule.value !== 'limit'; }
    rule.addEventListener('change', show);
    show();
})();
</script>
</body>
</html>
