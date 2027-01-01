<?php
/**
 * One entry of a ticket's repair history, drawn once for the three pages that show it (OP-107):
 *
 *   _maint/active_tickets.php   'hub'        who, when, what was done, parts, passed on to; a hold as a hold
 *   _maint/closeout.php         'as_stored'  the same with fault type and cause, each value as it was stored: a hold shows
 *                                            its marker text, an entry without an end a dash
 *   _maint/takeover.php         'full'       everything: the hub's form with fault type, cause and how long it took
 *
 * People are shown by name. The styles are in css/ticket-forms.css (.timeline-entry, .hold-entry-head, .backfill-chip).
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/csp.php';              /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/kpi.php';              /* wcc_kpi_is_hold_marker(), wcc_kpi_action_interval() */
require_once __DIR__ . '/techident.php';
require_once __DIR__ . '/ticket_hold.php';
require_once __DIR__ . '/client_actions.php';   /* the marks of an entry from the phone */

/** stored value => its text key, as the take-over and one-pass forms offer them */
const WCC_FAULT_TYPES = [
    'Mechanical' => 'ticket.fault.mechanical', 'Electrical' => 'ticket.fault.electrical',
    'Pneumatic/Hydraulic' => 'ticket.fault.pneumatic', 'Software/Controls' => 'ticket.fault.software',
    'Tooling/Fixture' => 'ticket.fault.tooling', 'Operator Error' => 'ticket.fault.operator', 'Other' => 'ticket.fault.other',
];

/** An entry passed on to someone: a real value, not empty and not the 'None' placeholder the form writes. */
function wcc_ticket_passed_on(mixed $stored): bool
{
    $v = trim((string)$stored);
    return $v !== '' && strcasecmp($v, 'None') !== 0;
}

/** Minutes as a person reads them: "45 min", "2 h 5 min", from two days on "3 d 4 h". */
function wcc_ticket_minutes_label(int $min): string
{
    if ($min >= 2880) {
        return __('ticket.timeline.d_h', ['d' => intdiv($min, 1440), 'h' => intdiv($min % 1440, 60)]);
    }
    return $min < 60 ? __('ticket.timeline.min', ['m' => $min]) : __('ticket.timeline.h_min', ['h' => intdiv($min, 60), 'm' => $min % 60]);
}

/**
 * @param array<string,mixed> $act   a ticket_actions row
 * @param 'hub'|'as_stored'|'full' $mode
 * @param string $held               'full': how long a hold lasted, already in words; '' = not known
 */
function wcc_ticket_timeline_entry(array $act, string $mode, string $held = ''): string
{
    $h = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $cn = 'data-cn="' . WCC_CN . '"';
    $passed = wcc_ticket_passed_on($act['escalated_to'] ?? '');
    $hold = $mode !== 'as_stored' && wcc_kpi_is_hold_marker($act) ? wcc_ticket_hold_info([$act]) : null;
    if ($hold !== null && !$hold['parsed']) { $hold = null; }   /* an older marker without the two lines: its text is shown */
    $causes = $mode !== 'hub' && $hold === null;

    /* An entry still being worked has no end, and a bad row can carry a zero date: neither may reach strtotime(). */
    $stamp = static function (mixed $v): ?int {
        $v = trim((string)$v);
        $t = $v === '' || strncmp($v, '0000-00-00', 10) === 0 ? false : strtotime($v);
        return $t === false ? null : $t;
    };
    $from = $stamp($act['action_start'] ?? '');
    $to = $stamp($act['action_end'] ?? '');
    $sameDay = $mode !== 'full' || $from === null || $to === null || date('Y-m-d', $from) === date('Y-m-d', $to);
    $when = ($from === null ? '—' : wcc_date('M d, H:i', $from))
        . ($mode === 'full' && $hold !== null ? '' : ' - ' . ($to === null ? ($mode === 'as_stored' ? '—' : '…') : ($sameDay ? date('H:i', $to) : wcc_date('M d, H:i', $to))));
    $long = '';
    if ($mode === 'full') {
        $iv = $hold === null ? wcc_kpi_action_interval($act) : null;
        $long = $hold !== null ? $held : ($iv === null ? '' : wcc_ticket_minutes_label(intdiv($iv['end'] - $iv['start'], 60)));
    }

    $line = static fn(string $class, string $label, string $html): string => '<div ' . ($class !== '' ? 'class="' . $class . '" ' : '') . $cn . ' data-css="font-size: 0.95em; color: var(--text-secondary); margin-bottom: 5px;">'
        . '<strong ' . $cn . ' data-css="color: var(--text-primary);">' . $label . '</strong> ' . $html . '</div>';
    $strong = static fn(string $label): string => '<strong ' . $cn . ' data-css="color: var(--text-primary);">' . $label . '</strong>';

    $o = '<div class="timeline-entry" ' . $cn . ' data-css="border-left: 3px solid ' . ($passed ? 'var(--status-escalated-text)' : 'var(--success)') . ';">'
        . '<div ' . $cn . ' data-css="display: flex; justify-content: space-between; margin-bottom: 8px; border-bottom: 1px solid var(--panel-border); padding-bottom: 5px; gap: var(--space-2); flex-wrap: wrap;">'
        . '<span ' . $cn . ' data-css="font-weight: bold; color: var(--text-primary);">👨‍🔧 <span class="tf-tech">' . $h(wcc_resolve_badge_to_name((string)($act['tech_name'] ?? ''))) . '</span>';
    if ($mode !== 'as_stored' && !empty($act['backfill'])) {
        $o .= ' <span class="backfill-chip" data-backfill="action" title="' . __e('ticket.backfill.badge_title', ['reason' => (string)($act['backfill_reason'] ?? '')]) . '">' . __e('ticket.backfill.badge') . '</span>';
    }
    $o .= '</span><span class="tl-when" ' . $cn . ' data-css="color: var(--text-secondary); font-size: var(--fs-sm); background: rgba(0,0,0,0.2); padding: 3px 8px; border-radius: 4px;">⏱️ ' . $h($when)
        . ($long !== '' ? ' · <span class="tl-long">' . $h($long) . '</span>' : '') . '</span>'
        . wcc_entry_marks_html($act['made_at'] ?? null, $act['timestamp_logged'] ?? null, $act['after_state'] ?? null) . '</div>';   /* X-09 Q8 */

    if ($hold !== null) {
        /* a hold, told in the reader's language rather than as the English text it was stored with */
        $o .= '<div ' . $cn . ' data-css="font-size: 0.95em; color: var(--text-secondary); margin-bottom: 5px;"><div class="hold-entry-head">⏸️ ' . __e('ticket.active.hold_entry') . '</div>';
        if ($hold['reason'] !== '') { $o .= '<div>' . $strong(__e('ticket.active.hold_reason_label')) . ' ' . $h(wcc_ticket_hold_reason_label($hold['reason'])) . '</div>'; }
        if ($hold['explanation'] !== '') { $o .= '<div>' . $strong(__e('ticket.active.hold_expl_label')) . ' ' . nl2br($h($hold['explanation'])) . '</div>'; }
        $o .= '</div>';
    } else {
        $fault = trim((string)($act['fault_type'] ?? ''));
        if ($causes && $fault !== '') {
            $o .= $line('co-fault', __e('ticket.fault_type'), $h($mode === 'full' && isset(WCC_FAULT_TYPES[$fault]) ? __(WCC_FAULT_TYPES[$fault]) : $fault));
        }
        if ($causes && trim((string)($act['root_cause'] ?? '')) !== '') {
            $o .= $line('co-cause', __e('ticket.root_cause') . ':', nl2br($h($act['root_cause'])));
        }
        $o .= $line('', __e('ticket.action_taken') . ':', nl2br($h($act['action_taken'] ?? '')));
    }

    if (!empty($act['parts_used']) && $act['parts_used'] !== 'None') {
        $o .= '<div class="tl-parts" ' . $cn . ' data-css="font-size: var(--fs-sm); color: var(--text-muted); margin-top: 5px; padding: 5px; background: rgba(0,0,0,0.15); border-radius: 4px; display: inline-block;">'
            . '<strong ' . $cn . ' data-css="color: var(--text-secondary);">📦 ' . __e('ticket.parts_used') . ':</strong> ' . $h($act['parts_used']) . '</div>';
    }
    if ($passed) {
        $o .= '<div class="esc-to" ' . $cn . ' data-css="font-size: var(--fs-sm); color: var(--status-escalated-text); margin-top: 8px; font-weight: bold; padding: 5px; background: var(--status-escalated-bg); border-radius: 4px; display: inline-block; border: 1px solid var(--status-escalated-border);">'
            . '⚠️ ' . __e('ticket.escalated_to_label', ['name' => wcc_resolve_badge_to_name(trim((string)$act['escalated_to']))]) . '</div>';
    }
    return $o . '</div>';
}

/** More entries than this and the older ones are folded away ... */
const WCC_EARLIER_FOLD_ABOVE = 3;
/** ... after this many. */
const WCC_EARLIER_SHOWN = 2;

/**
 * The earlier entries of a ticket, newest first, for the person who takes it over; '' when there is none. More than
 * WCC_EARLIER_FOLD_ABOVE: the newest WCC_EARLIER_SHOWN are shown and the rest opens on a click.
 * @param list<array<string,mixed>> $actions  every ticket_actions row of the ticket, in any order
 */
function wcc_ticket_earlier_html(array $actions, string $ticketStatus, ?int $now = null): string
{
    if ($actions === []) {
        return '';
    }
    $now ??= time();
    usort($actions, static fn(array $a, array $b): int => [(string)$a['action_start'], (int)$a['action_id']] <=> [(string)$b['action_start'], (int)$b['action_id']]);
    $html = [];
    foreach ($actions as $i => $a) {
        $held = '';
        $since = strtotime((string)$a['action_start']);
        if (wcc_kpi_is_hold_marker($a) && !wcc_kpi_entry_is_late($a) && $since) {
            /* the hold lasts until the next entry begins, or it is still on */
            $next = isset($actions[$i + 1]) ? strtotime((string)$actions[$i + 1]['action_start']) : false;
            if ($next) {
                $held = __('ticket.timeline.held', ['time' => wcc_ticket_minutes_label(intdiv(max(0, $next - $since), 60))]);
            } elseif (!isset($actions[$i + 1]) && strtoupper(trim($ticketStatus)) === 'HOLD') {
                $held = __('ticket.timeline.held_now', ['time' => wcc_ticket_minutes_label(intdiv(max(0, $now - $since), 60))]);
            }
        }
        $html[] = wcc_ticket_timeline_entry($a, 'full', $held);
    }
    $html = array_reverse($html);
    $shown = count($html) > WCC_EARLIER_FOLD_ABOVE ? WCC_EARLIER_SHOWN : count($html);
    $o = '<section class="tf-earlier" id="earlierWork" aria-labelledby="earlierWorkTitle"><h2 id="earlierWorkTitle">' . __e('ticket.takeover.earlier_title') . '</h2>'
        . '<div class="tf-earlier-list">' . implode('', array_slice($html, 0, $shown)) . '</div>';
    if (count($html) > $shown) {
        $o .= '<details><summary>' . htmlspecialchars(__n('ticket.takeover.earlier_more', count($html) - $shown), ENT_QUOTES, 'UTF-8') . '</summary>'
            . '<div class="tf-earlier-list">' . implode('', array_slice($html, $shown)) . '</div></details>';
    }
    return $o . '</section>';
}
