<?php
/* PM setup, step 6: step times. pm_setup_step6_render() is called by _eam/setup_vault_pm_actions.php with what
   wcc_wo_time_page() read (inc/wo_times.php); that page handles the three forms. What is measured, what is proposed from it,
   which long steps wait for a person, and what became of earlier proposals. */
require_once __DIR__ . '/../inc/partial_only.php';
require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/wo_times.php';

/** @param array<string,mixed> $d wcc_wo_time_page() */
function pm_setup_step6_render(array $d): void
{
$__e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$csrf = '<input type="hidden" name="csrf" value="' . $__e(wcc_csrf_token()) . '">';
$target = static fn(int $m): string => $m > 0 ? __('wo_time.mins', ['mins' => (string)$m]) : '—';
$subject = static function (array $r) use ($__e): string {   /* a code, or a code inside one checklist */
    $cl = (string)($r['checklist_label'] ?? $r['checklist'] ?? '');
    return $__e($r['code_label'] ?? $r['code']) . '<br><span class="pm-note">' . ($cl !== '' ? __e('wo_time.in_checklist', ['name' => $cl]) : __e('wo_time.everywhere')) . '</span>';
};
$counted = static fn(int $n, int $out): string => $n . ($out > 0 ? ' <span class="pm-note">' . __e('wo_time.left_out', ['n' => (string)$out]) . '</span>' : '');
$action = 'action="setup_vault_pm_actions.php?step=6"';
?>
        <section class="pm-step-panel" id="pmStep6" aria-label="<?= __e('pm_setup.step.times') ?>">
            <div class="pm-card">
                <h3><?= __e('wo_time.settings_title') ?></h3>
                <p class="pm-note" id="woTimePeriod"><?= __e('wo_time.period_now', ['from' => $d['period']['starts_on'], 'to' => $d['period']['ends_on']]) ?></p>
                <form method="POST" <?= $action ?> class="pm-form">
                    <?= $csrf ?><input type="hidden" name="type" value="wo_time_settings">
                    <div class="pm-times-settings">
                        <label><?= __e('wo_time.months') ?>
                            <select name="months"><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>"<?= $m === $d['settings']['months'] ? ' selected' : '' ?>><?= $m ?></option><?php endfor; ?></select></label>
                        <?php if ($d['first']): ?>
                        <label><?= __e('wo_time.starts_on') ?>
                            <input type="date" name="starts_on" value="<?= $__e($d['period']['starts_on']) ?>" max="<?= $__e($d['today']) ?>" required></label>
                        <?php endif; ?>
                        <label><?= __e('wo_time.limit') ?>
                            <input type="number" name="limit_hours" min="1" max="<?= WCC_WO_TIME_LIMIT_MAX ?>" value="<?= (int)$d['settings']['limit_hours'] ?>" required></label>
                    </div>
                    <p class="pm-note"><?= __e('wo_time.settings_help') ?></p>
                    <div><button type="submit" class="pill-btn pill-primary"><?= __e('mgmt.app_settings.save') ?></button></div>
                </form>
            </div>

            <div class="pm-card" id="woTimePending">
                <h3><?= __e('wo_time.pending_title') ?> <span class="pm-count"><?= count($d['pending']) ?></span></h3>
                <p class="pm-note"><?= __e('wo_time.pending_help') ?></p>
                <?php if ($d['pending'] === []): ?><p class="pm-empty"><?= __e('wo_time.pending_none', ['date' => $d['period']['ends_on']]) ?></p><?php else: ?>
                <div class="pm-table-wrap"><table class="wcc-table pm-schedules">
                    <thead><tr><th><?= __e('wo_time.col.task') ?></th><th><?= __e('wo_time.col.measured') ?></th><th><?= __e('wo_time.col.middle') ?></th><th><?= __e('wo_time.col.range') ?></th>
                        <th><?= __e('wo_time.col.target') ?></th><th><?= __e('wo_time.col.new') ?></th></tr></thead>
                    <tbody><?php foreach ($d['pending'] as $p): ?>
                        <tr data-proposal="<?= (int)$p['proposal_id'] ?>">
                            <td><?= $subject($p) ?></td>
                            <td class="pm-num"><?= $counted((int)$p['steps_counted'], (int)$p['steps_left_out']) ?></td>
                            <td class="pm-num"><?= $__e(wcc_wo_time_text((int)$p['median_secs'])) ?></td>
                            <td class="pm-num"><?= $__e(wcc_wo_time_text((int)$p['min_secs']) . ' – ' . wcc_wo_time_text((int)$p['max_secs'])) ?></td>
                            <td class="pm-num"><?= $__e($target((int)$p['target_mins'])) ?></td>
                            <td><form method="POST" <?= $action ?> class="pm-inline">
                                <?= $csrf ?><input type="hidden" name="type" value="wo_time_decide"><input type="hidden" name="proposal_id" value="<?= (int)$p['proposal_id'] ?>">
                                <input type="number" name="mins" min="1" max="<?= WCC_WO_TIME_MINS_MAX ?>" value="<?= (int)$p['proposed_mins'] ?>" required aria-label="<?= __e('wo_time.mins_for', ['name' => $p['code_label']]) ?>">
                                <span><?= __e('common.mins') ?></span>
                                <button type="submit" name="do" value="apply" class="pill-btn pill-success pill-sm"><?= __e('wo_time.apply') ?></button>
                                <button type="submit" name="do" value="leave" class="pill-btn pill-outline pill-sm"><?= __e('wo_time.leave') ?></button>
                            </form></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div><?php endif; ?>
            </div>

            <?php if ($d['steps'] !== []): ?>
            <div class="pm-card" id="woTimeFlagged">
                <h3><?= __e('wo_time.flagged_title') ?> <span class="pm-count"><?= count($d['steps']) ?></span></h3>
                <p class="pm-note"><?= __e('wo_time.flagged_help', ['hours' => (string)$d['settings']['limit_hours']]) ?></p>
                <div class="pm-table-wrap"><table class="wcc-table pm-schedules">
                    <thead><tr><th><?= __e('wo_time.col.order') ?></th><th><?= __e('wo_time.col.task') ?></th><th><?= __e('wo_time.col.time') ?></th><th><?= __e('wo_time.col.why') ?></th><th></th></tr></thead>
                    <tbody><?php foreach ($d['steps'] as $s): $task = wcc_wo_tasks($s['checklist_data'])[(int)$s['task_idx']] ?? []; ?>
                        <tr data-step="<?= (int)$s['step_id'] ?>">
                            <td><a href="/_maint/wo_takeover.php?wo_id=<?= (int)$s['wo_id'] ?>">WO-<?= (int)$s['wo_id'] ?></a><br><span class="pm-note"><?= $__e($s['title']) ?></span></td>
                            <td><?= $__e($task['task_desc'] ?? '') ?><br><span class="pm-note"><?= $__e(($s['by_name'] ?? '—') . ' · ' . $s['ticked_at']) ?></span></td>
                            <td class="pm-num"><?= $__e(wcc_wo_time_text((int)$s['secs'])) ?></td>
                            <td><?= __e('wo_time.why.' . $s['flag']) ?></td>
                            <td><form method="POST" <?= $action ?> class="pm-inline">
                                <?= $csrf ?><input type="hidden" name="type" value="wo_time_verdict"><input type="hidden" name="step_id" value="<?= (int)$s['step_id'] ?>">
                                <button type="submit" name="do" value="count" class="pill-btn pill-success pill-sm"><?= __e('wo_time.count_it') ?></button>
                                <button type="submit" name="do" value="leave" class="pill-btn pill-outline pill-sm"><?= __e('wo_time.leave_out') ?></button>
                            </form></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            </div>
            <?php endif; ?>

            <div class="pm-two">
                <div class="pm-card" id="woTimeRunning">
                    <h3><?= __e('wo_time.running_title') ?></h3>
                    <?php if ($d['running'] === []): ?><p class="pm-empty"><?= __e('wo_time.running_none') ?></p><?php else: ?>
                    <div class="pm-table-wrap"><table class="wcc-table pm-schedules">
                        <thead><tr><th><?= __e('wo_time.col.task') ?></th><th><?= __e('wo_time.col.measured') ?></th><th><?= __e('wo_time.col.middle') ?></th><th><?= __e('wo_time.col.target') ?></th></tr></thead>
                        <tbody><?php foreach ($d['running'] as $r): ?>
                            <tr><td><?= $subject($r) ?></td><td class="pm-num"><?= $counted((int)$r['steps'], (int)$r['left_out']) ?></td>
                                <td class="pm-num"><?= $r['median'] === null ? '—' : $__e(wcc_wo_time_text((int)$r['median'])) ?></td><td class="pm-num"><?= $__e($target((int)$r['target'])) ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div><?php endif; ?>
                </div>

                <div class="pm-card" id="woTimeHistory">
                    <h3><?= __e('wo_time.history_title') ?></h3>
                    <?php if ($d['history'] === []): ?><p class="pm-empty"><?= __e('wo_time.history_none') ?></p><?php else: ?>
                    <div class="pm-table-wrap"><table class="wcc-table pm-schedules">
                        <thead><tr><th><?= __e('wo_time.col.task') ?></th><th><?= __e('wo_time.col.period') ?></th><th><?= __e('wo_time.col.middle') ?></th><th><?= __e('wo_time.col.against') ?></th><th><?= __e('wo_time.col.decision') ?></th></tr></thead>
                        <tbody><?php foreach ($d['history'] as $h):
                            /* did the period meet the target it ran with: the median, rounded up, against that target */
                            $over = (int)$h['target_mins'] > 0 ? wcc_wo_mins_up((int)$h['median_secs']) - (int)$h['target_mins'] : null; ?>
                            <tr><td><?= $subject($h) ?></td>
                                <td class="pm-num"><?= $__e($h['starts_on']) ?><br><?= $__e($h['ends_on']) ?></td>
                                <td class="pm-num"><?= $__e(wcc_wo_time_text((int)$h['median_secs'])) ?><br><span class="pm-note"><?= $counted((int)$h['steps_counted'], (int)$h['steps_left_out']) ?></span></td>
                                <td><?= $over === null ? __e('wo_time.no_target_then') : $__e($target((int)$h['target_mins'])) . '<br><span class="pm-note">' . ($over <= 0 ? __e('wo_time.met') : __e('wo_time.over_by', ['mins' => (string)$over])) . '</span>' ?></td>
                                <td><?= $h['state'] === 'applied' ? __e('wo_time.state.applied', ['mins' => (string)(int)$h['applied_mins']]) : __e('wo_time.state.' . $h['state']) ?><?php if ($h['by_name'] !== null): ?><br><span class="pm-note"><?= $__e($h['by_name']) ?></span><?php endif; ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div><?php endif; ?>
                </div>
            </div>
        </section>
<?php
}
