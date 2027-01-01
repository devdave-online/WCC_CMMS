<?php
/**
 * Who hears what (OP-66, David 2026-10-22: "Yes, in Notifications page").
 *
 * Every bell the product rings is an EVENT here: the module it belongs to, the notification type it writes (verifiers
 * and the bell filter on it), its default audience - what the code did before a site changed anything - the audience
 * groups it may use, and whether it must reach someone (an approval nobody hears is a stuck approval).
 *
 * A site changes an event's audience on the Notifications page (manage_notifications); the choice is stored in
 * app_settings as notify.audience.<event> = {"groups": [...]}. No row = the default. An event that must reach someone
 * refuses an empty choice; any other event may be switched off with one.
 *
 * Groups:
 *   record groups - people named on the record or around it, supplied by the module that rings the bell:
 *     reporter, pic, escalation_target, workshop_technicians, supervisors (tickets); closer (a phone entry that came late:
 *     whoever closed, voided or completed the record); assignee (work orders, PM);
 *     requester (procurement; on a work order, whoever raised it); check_people (inventory checks: whoever may tick or count that kind of check);
 *     subject (the person a notice is about), doc_authors, doc_assignees, skill_trainers, workshop_approvers,
 *     raci_accountable, raci_informed (People & Competence); ppcl_responsible (Process Parameters: the approvers named
 *     on the process, every approver when it names none); assignee, point_author, board_owner (Boards, inc/boards.php:
 *     rung only to people who can read the board)
 *   perm:<key>    - every active account holding that permission (role default + personal exceptions)
 * Fixed rules, never editable: not the person who acted, active accounts only, a stored name that matches no account
 * or several tells nobody (the module's job), one bell per person per event.
 *
 *   wcc_notify_groups($pdo, $event)                     the groups in force (site choice or default)
 *   wcc_notify_groups_save($pdo, $event, $groups, $by)  check, store and audit a site's choice
 *   wcc_notify_audience($pdo, $event, $from, $actor)    resolve the groups to user ids
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/notifications.php';   /* wcc_notif_holders() */

/** event => module, type, default groups, allowed record groups (perm:<key> is always allowed), must_reach */
const WCC_NOTIFY_EVENTS = [
    /* tickets (inc/ticket_notify.php) */
    'ticket.new'       => ['module' => 'tickets', 'type' => 'ticket_new', 'default' => ['pic', 'workshop_technicians', 'supervisors'],
                           'groups' => ['reporter', 'pic', 'workshop_technicians', 'supervisors'], 'must_reach' => false],
    'ticket.finished'  => ['module' => 'tickets', 'type' => 'ticket_finished', 'default' => ['reporter', 'pic'],
                           'groups' => ['reporter', 'pic', 'escalation_target', 'workshop_technicians', 'supervisors'], 'must_reach' => false],
    'ticket.escalated' => ['module' => 'tickets', 'type' => 'ticket_escalated', 'default' => ['escalation_target', 'supervisors'],
                           'groups' => ['reporter', 'pic', 'escalation_target', 'workshop_technicians', 'supervisors'], 'must_reach' => false],
    /* the escalation target too (OP-66 gap, David 2026-10-22) */
    'ticket.hold'      => ['module' => 'tickets', 'type' => 'ticket_hold', 'default' => ['reporter', 'pic', 'escalation_target', 'supervisors'],
                           'groups' => ['reporter', 'pic', 'escalation_target', 'workshop_technicians', 'supervisors'], 'must_reach' => false],
    'ticket.resumed'   => ['module' => 'tickets', 'type' => 'ticket_resumed', 'default' => ['reporter', 'pic', 'supervisors'],
                           'groups' => ['reporter', 'pic', 'escalation_target', 'workshop_technicians', 'supervisors'], 'must_reach' => false],
    'ticket.closed'    => ['module' => 'tickets', 'type' => 'ticket_closed', 'default' => ['reporter', 'pic'],
                           'groups' => ['reporter', 'pic', 'escalation_target', 'workshop_technicians', 'supervisors'], 'must_reach' => false],
    'ticket.voided'    => ['module' => 'tickets', 'type' => 'ticket_voided', 'default' => ['reporter', 'pic'],
                           'groups' => ['reporter', 'pic', 'escalation_target', 'workshop_technicians', 'supervisors'], 'must_reach' => false],
    /* OP-104: the machine was reported again and the report was added to its open ticket */
    'ticket.report_added' => ['module' => 'tickets', 'type' => 'ticket_report_added', 'default' => ['reporter', 'pic', 'escalation_target'],
                           'groups' => ['reporter', 'pic', 'escalation_target', 'workshop_technicians', 'supervisors'], 'must_reach' => false],
    /* X-09 step 13 (David 2026-10-22 Q7, 2026-11-04 C): an entry from a phone that arrived late, one grouped bell per sync (inc/client_action_bell.php) */
    'entry.late'       => ['module' => 'tickets', 'type' => 'entry_late', 'default' => ['supervisors', 'closer'],
                           'groups' => ['supervisors', 'closer'], 'must_reach' => false],
    /* work orders and PM */
    'wo.assigned'      => ['module' => 'work_orders', 'type' => 'wo_assigned', 'default' => ['assignee'], 'groups' => ['assignee'], 'must_reach' => false],
    'wo.completed'     => ['module' => 'work_orders', 'type' => 'wo_completed', 'default' => ['requester', 'perm:supervise_work_orders'],
                           'groups' => ['assignee', 'requester'], 'must_reach' => false],   /* OP-99 D (David 2026-11-04): "only supervisors and whoever asked for it" */
    /* OP-97 G (David 2026-11-04): "missed is closed, and flagged" */
    'wo.missed'        => ['module' => 'work_orders', 'type' => 'wo_missed', 'default' => ['assignee', 'accountable'],
                           'groups' => ['assignee', 'accountable'], 'must_reach' => false],
    /* a measuring period ended (inc/wo_times.php): new times to apply on PM setup, for whoever sets PM times */
    'wo.times_ready'   => ['module' => 'work_orders', 'type' => 'wo_times_ready', 'default' => ['perm:manage_pm'], 'groups' => [], 'must_reach' => false],
    /* the schedule's assignee too (OP-66 gap, David 2026-10-22) */
    'pm.generated'     => ['module' => 'work_orders', 'type' => 'pm_generated', 'default' => ['assignee', 'perm:manage_work_orders'],
                           'groups' => ['assignee'], 'must_reach' => false],
    /* procurement */
    'pr.pending'       => ['module' => 'procurement', 'type' => 'pr_pending', 'default' => ['perm:approve_purchase_orders'],
                           'groups' => ['requester'], 'must_reach' => true],
    'po.awaiting'      => ['module' => 'procurement', 'type' => 'po_awaiting', 'default' => ['perm:fulfill_purchase_orders'],
                           'groups' => ['requester'], 'must_reach' => true],
    /* stock and inventory checks */
    'stock.low'        => ['module' => 'inventory', 'type' => 'low_stock', 'default' => ['perm:manage_inventory'], 'groups' => [], 'must_reach' => false],
    'invc.started'     => ['module' => 'inventory', 'type' => 'invc_started', 'default' => ['check_people'], 'groups' => ['check_people'], 'must_reach' => false],
    'invc.closed'      => ['module' => 'inventory', 'type' => 'invc_closed', 'default' => ['check_people'], 'groups' => ['check_people'], 'must_reach' => false],
    'invc.expired'     => ['module' => 'inventory', 'type' => 'invc_expired', 'default' => ['check_people'], 'groups' => ['check_people'], 'must_reach' => false],
    'invc.aborted'     => ['module' => 'inventory', 'type' => 'invc_aborted', 'default' => ['check_people'], 'groups' => ['check_people'], 'must_reach' => false],
    'invc.approval'    => ['module' => 'inventory', 'type' => 'invc_count_approval', 'default' => ['perm:approve_stock_counts'], 'groups' => [], 'must_reach' => true],
    /* People & Competence */
    'pcm.gate_recorded'=> ['module' => 'pcm', 'type' => 'pcm_gate_recorded_unqualified', 'default' => ['perm:pcm.gate.override'], 'groups' => ['subject'], 'must_reach' => false],
    'pcm.gate_granted' => ['module' => 'pcm', 'type' => 'pcm_gate_granted', 'default' => ['subject'], 'groups' => ['subject'], 'must_reach' => false],
    'pcm.cred_pending' => ['module' => 'pcm', 'type' => 'pcm_cred_pending', 'default' => ['perm:pcm.certs.approve'], 'groups' => ['subject'], 'must_reach' => true],
    'pcm.cred_recorded'=> ['module' => 'pcm', 'type' => 'pcm_cred_recorded', 'default' => ['subject'], 'groups' => ['subject'], 'must_reach' => false],
    'pcm.cred_approved'=> ['module' => 'pcm', 'type' => 'pcm_cred_approved', 'default' => ['subject'], 'groups' => ['subject'], 'must_reach' => false],
    'pcm.cred_rejected'=> ['module' => 'pcm', 'type' => 'pcm_cred_rejected', 'default' => ['subject'], 'groups' => ['subject'], 'must_reach' => false],
    'pcm.cred_revoked' => ['module' => 'pcm', 'type' => 'pcm_cred_revoked', 'default' => ['subject'], 'groups' => ['subject'], 'must_reach' => false],
    'pcm.cred_expiry'  => ['module' => 'pcm', 'type' => 'pcm_cred_expiry', 'default' => ['subject'], 'groups' => ['subject'], 'must_reach' => false],
    /* DR-07 A14 (David 2026-10-28): time-off requests - a new one rings the approvers (never the person), a decision rings the person */
    'pcm.pto_requested' => ['module' => 'pcm', 'type' => 'pcm_pto_requested', 'default' => ['perm:manage_pto'], 'groups' => ['subject'], 'must_reach' => true],
    'pcm.pto_approved'  => ['module' => 'pcm', 'type' => 'pcm_pto_approved', 'default' => ['subject'], 'groups' => ['subject'], 'must_reach' => false],
    'pcm.pto_rejected'  => ['module' => 'pcm', 'type' => 'pcm_pto_rejected', 'default' => ['subject'], 'groups' => ['subject'], 'must_reach' => false],
    'pcm.cred_expiry_mgr' => ['module' => 'pcm', 'type' => 'pcm_cred_expiry_mgr', 'default' => ['workshop_approvers'], 'groups' => ['workshop_approvers'], 'must_reach' => false],
    'pcm.doc_review'   => ['module' => 'pcm', 'type' => 'pcm_doc_review', 'default' => ['perm:pcm.docs.approve'], 'groups' => ['doc_authors'], 'must_reach' => true],
    'pcm.doc_returned' => ['module' => 'pcm', 'type' => 'pcm_doc_returned', 'default' => ['doc_authors'], 'groups' => ['doc_authors'], 'must_reach' => false],
    'pcm.doc_approved' => ['module' => 'pcm', 'type' => 'pcm_doc_approved', 'default' => ['doc_authors'], 'groups' => ['doc_authors'], 'must_reach' => false],
    'pcm.doc_assigned' => ['module' => 'pcm', 'type' => 'pcm_doc_assigned', 'default' => ['doc_assignees'], 'groups' => ['doc_assignees'], 'must_reach' => false],
    'pcm.ready'        => ['module' => 'pcm', 'type' => 'pcm_ready', 'default' => ['perm:pcm.skills.assess', 'skill_trainers'], 'groups' => ['subject', 'skill_trainers'], 'must_reach' => false],
    'pcm.raci_ticket'  => ['module' => 'pcm', 'type' => 'pcm_raci_ticket', 'default' => ['raci_accountable', 'raci_informed'],
                           'groups' => ['raci_accountable', 'raci_informed'], 'must_reach' => false],
    /* X-10 (David 2026-10-22/28): out-of-limit PPCL readings waiting for an engineer - a request rings the approvers named on
       the process (Q9), 30 minutes unanswered rings every approver (Q5), the decision, the expiry at the end of the shift
       (Q2) and a withdrawal by someone else (Q14) ring the operator who asked */
    'ppcl.override_requested' => ['module' => 'ppcl', 'type' => 'ppcl_override_requested', 'default' => ['ppcl_responsible'],
                                  'groups' => ['ppcl_responsible'], 'must_reach' => true],
    'ppcl.override_escalated' => ['module' => 'ppcl', 'type' => 'ppcl_override_escalated', 'default' => ['perm:ppcl.override.approve'],
                                  'groups' => ['ppcl_responsible'], 'must_reach' => true],
    'ppcl.override_decided'   => ['module' => 'ppcl', 'type' => 'ppcl_override_decided', 'default' => ['requester'], 'groups' => ['requester'], 'must_reach' => false],
    'ppcl.override_expired'   => ['module' => 'ppcl', 'type' => 'ppcl_override_expired', 'default' => ['requester'], 'groups' => ['requester'], 'must_reach' => false],
    'ppcl.override_withdrawn' => ['module' => 'ppcl', 'type' => 'ppcl_override_withdrawn', 'default' => ['requester'], 'groups' => ['requester'], 'must_reach' => false],
    /* DR-01 rule 15: one summary per batch on a setup page (machines, toolings, parts). Nobody by default - a batch told
       nobody before; a site that wants it adds people by permission on the Notifications page. */
    'batch.applied'    => ['module' => 'setup', 'type' => 'batch_applied', 'default' => [], 'groups' => [], 'must_reach' => false],
    /* DR-02 Boards (David 2026-10-28): the assignee when a point is locked (assigned and agreed), the point's owner - its
       author - when it is done, the author on a new comment. inc/boards.php boards_ring() rings them, never the actor and
       never anyone who cannot read the board, whatever a site adds here. */
    'boards.point_locked'  => ['module' => 'boards', 'type' => 'board_point_locked', 'default' => ['assignee'],
                               'groups' => ['assignee', 'point_author', 'board_owner'], 'must_reach' => false],
    'boards.point_done'    => ['module' => 'boards', 'type' => 'board_point_done', 'default' => ['point_author'],
                               'groups' => ['point_author', 'board_owner', 'assignee'], 'must_reach' => false],
    'boards.point_comment' => ['module' => 'boards', 'type' => 'board_point_comment', 'default' => ['point_author'],
                               'groups' => ['point_author', 'assignee', 'board_owner'], 'must_reach' => false],
];
const WCC_NOTIFY_SETTING_PREFIX = 'notify.audience.';

/** @return array{module:string,type:string,default:list<string>,groups:list<string>,must_reach:bool} */
function wcc_notify_event(string $event): array
{
    if (!isset(WCC_NOTIFY_EVENTS[$event])) {
        throw new InvalidArgumentException('unknown notification event: ' . $event);
    }
    return WCC_NOTIFY_EVENTS[$event];
}

/** Is $group one $event may use: one of its record groups, or perm:<a permission that exists>? */
function wcc_notify_group_allowed(string $event, string $group): bool
{
    $e = wcc_notify_event($event);
    if (str_starts_with($group, 'perm:')) {
        require_once __DIR__ . '/../rbac.php';
        return array_key_exists(substr($group, 5), PERMISSION_LABELS);
    }
    return in_array($group, $e['groups'], true);
}

/**
 * The groups in force for $event: the site's choice when one is stored and valid, else the default. A stored group
 * that is no longer allowed (a permission removed from the registry) is dropped, never guessed.
 * @return list<string>
 */
function wcc_notify_groups(PDO $pdo, string $event): array
{
    $e = wcc_notify_event($event);
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_NOTIFY_SETTING_PREFIX . $event]);
        $raw = $st->fetchColumn();
    } catch (Throwable $ex) {
        error_log('[WCC notify_events] ' . $event . ': ' . $ex->getMessage());
        return $e['default'];
    }
    if (!is_string($raw) || $raw === '') {
        return $e['default'];
    }
    $d = json_decode($raw, true);
    if (!is_array($d) || !isset($d['groups']) || !is_array($d['groups'])) {
        return $e['default'];
    }
    $out = [];
    foreach ($d['groups'] as $g) {
        if (is_string($g) && wcc_notify_group_allowed($event, $g) && !in_array($g, $out, true)) {
            $out[] = $g;
        }
    }
    return ($out === [] && $e['must_reach']) ? $e['default'] : $out;
}

/**
 * Store a site's choice for $event, audited. Refuses an unknown event, a group the event cannot use, and an empty
 * choice for an event that must reach someone. The same groups as the default remove the stored row (back to default).
 * @param list<string> $groups
 * @return array{ok:bool, error:?string, changed:bool}  error: event | group | empty
 */
function wcc_notify_groups_save(PDO $pdo, string $event, array $groups, int $actorUid): array
{
    if (!isset(WCC_NOTIFY_EVENTS[$event])) {
        return ['ok' => false, 'error' => 'event', 'changed' => false];
    }
    $e = WCC_NOTIFY_EVENTS[$event];
    $clean = [];
    foreach ($groups as $g) {
        if (!is_string($g) || !wcc_notify_group_allowed($event, $g)) {
            return ['ok' => false, 'error' => 'group', 'changed' => false];
        }
        if (!in_array($g, $clean, true)) {
            $clean[] = $g;
        }
    }
    if ($clean === [] && $e['must_reach']) {
        return ['ok' => false, 'error' => 'empty', 'changed' => false];
    }
    $before = wcc_notify_groups($pdo, $event);
    $sorted = static function (array $a): array { sort($a); return $a; };
    if ($sorted($before) === $sorted($clean)) {
        return ['ok' => true, 'error' => null, 'changed' => false];
    }
    $key = WCC_NOTIFY_SETTING_PREFIX . $event;
    if ($sorted($clean) === $sorted($e['default'])) {
        $pdo->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute([$key]);
    } else {
        $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Notifications', ?, ?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
            ->execute([$key, json_encode(['groups' => $clean], JSON_UNESCAPED_SLASHES)]);
    }
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('notify.audience.save', 'app_settings', $key, ['groups' => $before], ['groups' => $clean], 'Notification audience (actor ' . $actorUid . ')');
    return ['ok' => true, 'error' => null, 'changed' => true];
}

/**
 * Who $event reaches: each group in force, resolved - perm:<key> through the permissions, a record group through
 * $from[group] (a list of ids, or a callable returning one; a group the caller does not supply reaches nobody) - then
 * never $actor, active accounts only, each once, in id order.
 * @param array<string, list<int|null>|callable():list<int|null>> $from
 * @return list<int>
 */
function wcc_notify_audience(PDO $pdo, string $event, array $from, int $actor): array
{
    $who = [];
    foreach (wcc_notify_groups($pdo, $event) as $g) {
        if (str_starts_with($g, 'perm:')) {
            $ids = wcc_notif_holders([substr($g, 5)]);
        } elseif (array_key_exists($g, $from)) {
            $ids = is_callable($from[$g]) ? ($from[$g])() : $from[$g];
        } else {
            continue;
        }
        foreach ((array)$ids as $u) {
            if ((int)$u > 0) {
                $who[(int)$u] = true;
            }
        }
    }
    unset($who[$actor]);
    if ($who === []) {
        return [];
    }
    $ids = array_keys($who);
    $st = $pdo->prepare("SELECT user_id FROM users WHERE status = 'active' AND user_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY user_id');
    $st->execute($ids);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Ring $event: its audience (wcc_notify_audience()) gets one bell each, as a text key and values shown in the reader's
 * language (wcc_notify_key()). $actor is never told; pass 0 when nobody acted (a scheduled run). Returns who was told.
 * Never throws - telling people is not the business operation.
 * @param array<string, list<int|null>|callable():list<int|null>> $from
 * @param array<string,mixed> $vars
 * @return list<int>
 */
function wcc_notify_event_send(PDO $pdo, string $event, array $from, int $actor, string $key, array $vars, ?string $link, string $severity = 'info', array $skip = []): array
{
    try {
        $type = wcc_notify_event($event)['type'];
        /* $skip: people this bell must not reach besides the actor (the person a notice is about, someone already told) */
        $to = array_values(array_diff(wcc_notify_audience($pdo, $event, $from, $actor), array_map('intval', $skip)));
    } catch (Throwable $e) {
        error_log('[WCC notify_event] ' . $event . ': ' . $e->getMessage());
        return [];
    }
    foreach ($to as $u) {
        wcc_notify_key($u, $type, $key, $vars, $link, $severity);
    }
    return $to;
}
