<?php
/**
 * What an order's page says about levels (OP-106): the safety note, the levels it holds, what it replaced or what replaced it.
 * No writes. Text only from the order itself (its snapshot) and pm_overlaps. The list of overlaps with the planner's buttons is
 * here too: the PM calendar shows it.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pm_overlap.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/workorders.php';   /* wcc_wo_can_open() */

/** A stored day as people read it. */
function wcc_pm_day(string $day): string
{
    $t = strtotime($day);
    return $day === '' || $t === false ? '—' : wcc_date('d M Y', $t);
}

/** @param array<string,mixed> $wo a work_orders row */
function wcc_pm_order_box(PDO $pdo, array $wo): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $h = '';
    $id = (int)$wo['wo_id'];
    if (($wo['covered_by_wo_id'] ?? null) !== null) {
        $by = (int)$wo['covered_by_wo_id'];
        $h .= '<div class="wcc-gate-notice is-override" role="note" id="wo_covered_by"><strong><a href="/_maint/wo_takeover.php?wo_id=' . $by . '">' . __e('pm_overlap.covered_title', ['wo' => wcc_wo_label($by)]) . '</a></strong><p>'
            . __e('pm_overlap.covered_note') . '</p></div>';
    } elseif (($wo['status'] ?? '') === 'Cancelled') {   /* OP-105: a planner took it out of the yearly plan */
        $st = $pdo->prepare("SELECT reason FROM pm_plan_jobs WHERE wo_id = ? AND state = 'skipped' AND reason <> ''");
        $st->execute([$id]);
        $why = $st->fetchColumn();
        if ($why !== false) { $h .= '<div class="wcc-gate-notice is-override" role="note" id="wo_skipped"><strong>' . __e('pm_plan.state.skipped') . '</strong><p dir="auto">' . __e('pm_plan.note.reason', ['reason' => (string)$why]) . '</p></div>'; }
    }
    $note = trim((string)($wo['safety_note'] ?? ''));
    if ($note !== '') {
        $h .= '<div class="wcc-gate-notice is-warn" role="note" id="wo_safety"><strong>⚠️ ' . __e('pm_levels.safety_title') . '</strong><p dir="auto">' . nl2br($e($note)) . '</p></div>';
    }
    $levels = wcc_wo_levels($pdo, $id);
    if (count($levels) > 1) {
        $h .= '<p id="wo_levels">' . __e('pm_levels.order_holds') . ' ' . implode(' ', array_map(static fn(array $l): string => '<span class="pm-level-tag' . ($l['own'] ? ' is-own' : '') . '" dir="auto">' . $e($l['name']) . '</span>', $levels)) . '</p>';
    }
    $rows = '';
    foreach (wcc_pm_overlap_list($pdo, null, null, $id) as $o) {
        $other = (int)$o['covering_wo_id'] === $id ? $o['covered_wo_id'] : $o['covering_wo_id'];
        $name = (int)$o['covering_wo_id'] === $id ? $o['lower_title'] : $o['higher_title'];
        $rows .= '<li><span dir="auto">' . $e($name !== '' ? $name : $o['level_name']) . '</span>'
            . ($other !== null ? ' (<a href="/_maint/wo_takeover.php?wo_id=' . (int)$other . '">' . $e(wcc_wo_label($other)) . '</a>)' : '')
            . ', ' . $e(wcc_pm_day((string)$o['due_date'])) . ': ' . $e(wcc_pm_overlap_text($o)) . ' <span class="text-muted">' . $e(wcc_pm_overlap_by($o)) . '</span></li>';
    }
    if ($rows !== '') { $h .= '<details id="wo_overlaps" class="pm-order-overlaps"><summary>' . __e('pm_overlap.title') . '</summary><ul>' . $rows . '</ul></details>'; }
    return $h;
}

/**
 * The overlaps, each with both jobs, what happens and who said so; with buttons for whoever may decide.
 * @param list<array<string,mixed>> $rows from wcc_pm_overlap_list()
 * @param array<string,string|int> $back hidden fields the page needs to come back to where it was
 */
function wcc_pm_overlap_table(array $rows, bool $decide, string $action, array $back = []): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $open = wcc_wo_can_open();   /* the calendar is for everyone who may see orders; the order's own screen is not */
    $wo = static fn(int $id): string => $open ? ' <a href="/_maint/wo_takeover.php?wo_id=' . $id . '">' . $e(wcc_wo_label($id)) . '</a>' : ' ' . $e(wcc_wo_label($id));
    $h = '<ul class="pm-ov-list">';
    foreach ($rows as $o) {
        $state = (string)$o['state'];
        $h .= '<li class="pm-ov is-' . $e($state === 'foreseen' && ($o['will'] ?? '') === 'ask' ? 'ask' : $state) . '" data-overlap="' . (int)$o['overlap_id'] . '" data-lower="' . (int)$o['schedule_id'] . '">'
            . '<div class="pm-ov-jobs"><strong dir="auto">' . $e($o['machine']) . '</strong>'
            . '<span><span class="pm-level-tag" dir="auto">' . $e($o['level_name']) . '</span> <span dir="auto">' . $e($o['lower_title']) . '</span>, ' . $e(wcc_pm_day((string)$o['due_date']))
            . ($o['covered_wo_id'] !== null ? $wo((int)$o['covered_wo_id']) : '') . '</span>'
            . '<span>' . __e('pm_overlap.meets') . ' <span dir="auto">' . $e($o['higher_title']) . '</span>, ' . $e(wcc_pm_day((string)$o['covering_date']))
            . ($o['covering_wo_id'] !== null ? $wo((int)$o['covering_wo_id']) : '') . '</span></div>'
            . '<div class="pm-ov-state"><strong>' . $e(wcc_pm_overlap_text($o)) . '</strong>'
            . ($state === 'foreseen' || $state === 'ask' ? '' : '<span class="pm-note">' . $e(wcc_pm_overlap_by($o)) . '</span>') . '</div>';
        if ($decide && in_array($state, ['ask', 'covered', 'separate', 'foreseen'], true) && $o['reason'] !== 'started' && $o['reason'] !== 'undecided') {
            $h .= '<form method="post" action="' . $e($action) . '" class="pm-ov-form"><input type="hidden" name="csrf" value="' . $e(wcc_csrf_token()) . '"><input type="hidden" name="action" value="overlap">'
                . '<input type="hidden" name="overlap_id" value="' . (int)$o['overlap_id'] . '"><input type="hidden" name="lower_id" value="' . (int)$o['schedule_id'] . '">'
                . '<input type="hidden" name="higher_wo" value="' . (int)$o['covering_wo_id'] . '"><input type="hidden" name="higher_schedule" value="' . (int)$o['covering_schedule_id'] . '">'
                . '<input type="hidden" name="due" value="' . $e((string)$o['due_date']) . '"><input type="hidden" name="higher_date" value="' . $e((string)$o['covering_date']) . '">';
            foreach ($back as $k => $v) { $h .= '<input type="hidden" name="' . $e($k) . '" value="' . $e((string)$v) . '">'; }
            if ($state !== 'covered') { $h .= '<button type="submit" name="decision" value="replace" class="pill-btn pill-outline pill-sm">' . __e('pm_overlap.do_replace') . '</button>'; }
            if ($state !== 'separate') { $h .= '<button type="submit" name="decision" value="separate" class="pill-btn pill-outline pill-sm">' . __e('pm_overlap.do_separate') . '</button>'; }
            $h .= '</form>';
        }
        $h .= '</li>';
    }
    return $h . '</ul>';
}

/** The planner's button was pressed: one row, or a foreseen case. @return array{0:string, 1:string} ok|err and the text */
function wcc_pm_overlap_post(PDO $pdo, array $post, int $actor): array
{
    $int = static fn(string $k): int => is_string($post[$k] ?? null) && ctype_digit($post[$k]) ? (int)$post[$k] : 0;
    $do = is_string($post['decision'] ?? null) ? $post['decision'] : '';
    $day = static fn(string $k): string => is_string($post[$k] ?? null) ? $post[$k] : '';
    $err = $int('overlap_id') > 0 ? wcc_pm_overlap_decide($pdo, $int('overlap_id'), $do, $actor)
        : wcc_pm_overlap_decide_ahead($pdo, $int('lower_id'), $int('higher_wo'), $int('higher_schedule'), $do, $actor, $day('due'), $day('higher_date'));
    return $err === null ? ['ok', __($do === 'replace' ? 'pm_overlap.saved_replace' : 'pm_overlap.saved_separate')] : ['err', $err];
}
