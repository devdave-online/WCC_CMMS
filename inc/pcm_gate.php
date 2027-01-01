<?php
/**
 * inc/pcm_gate.php - People & Competence: qualification checks (plan phase P7).
 *
 * THE SWITCHES. A master switch, app_settings 'pcm.gate.mode': off (the default after install - nothing is
 * checked until a site has set its skills up), warn (every check only warns), enforce (each skill as it is
 * set). Each skill says off / warn / block; block is allowed only on a critical skill (pcm_skill_save).
 *
 * WHAT IS CHECKED. The skills whose context covers the work - the machine, its category, line and workshop,
 * the PM actions of the plan a work order came from (the rule the proficiency ladder uses:
 * pcm_experience_matches), or a PPCL process - and whether the person is qualified on each today
 * (pcm_skill_unmet: level, recertification, licences - the rule coverage and the RACI flag use).
 *
 * WHERE IT BITES (David, 2026-11-04, OP-101 D: "warn and record"). Nobody is stopped anywhere. Where work starts or is entered - a ticket
 * take-over, a work order, a PPCL checklist, the hold form, Quick Resolve, the one-pass register, the phone, REST - the person sees the warning
 * and goes on: refusing would lose the record of work that was done. Work by someone a critical Block skill would have stopped is logged as
 * 'recorded_unqualified' and the supervisors are told. 'enforce' and 'block' keep their stored names; on screen they read "Warn and tell
 * supervisors" and "Tell supervisors".
 *
 * THE WAY THROUGH. A supervisor's grant (pcm_gate_overrides): someone holding pcm.gate.override allows a named
 * person on a machine, line, workshop or process until a time, with a reason - never their own. Every warning,
 * block, grant and use of a grant is in the audit trail.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pcm_skills.php';        /* pcm_audit(), pcm_skill_unmet(), pcm_holders_of() */
require_once __DIR__ . '/pcm_credentials.php';   /* pcm_setting(), pcm_setting_put(), pcm_skill_prereqs() */
require_once __DIR__ . '/pcm_experience.php';    /* pcm_experience_matches() */
require_once __DIR__ . '/pcm_resp.php';          /* pcm_resp_scope_options(), pcm_resp_scope_label() */

const PCM_GATE_MODE_KEY  = 'pcm.gate.mode';
const PCM_GATE_MODES     = ['off', 'warn', 'enforce'];
const PCM_GATE_SCOPES    = ['equipment', 'line', 'workshop', 'process'];
const PCM_GATE_MAX_DAYS  = 31;   /* a grant is for a job or a supervised period, never open-ended */

function pcm_gate_mode(PDO $pdo): string
{
    $m = (string)pcm_setting($pdo, PCM_GATE_MODE_KEY);
    return in_array($m, PCM_GATE_MODES, true) ? $m : 'off';
}

/** @return array{ok:bool, error?:string} */
function pcm_gate_mode_save(PDO $pdo, int $actor, array $perms, string $mode): array
{
    if (empty($perms['pcm.manage'])) { return ['ok' => false, 'error' => __('pcm.gate.err_not_manager')]; }
    if (!in_array($mode, PCM_GATE_MODES, true)) { return ['ok' => false, 'error' => __('pcm.gate.err_mode')]; }
    $before = pcm_gate_mode($pdo);
    pcm_setting_put($pdo, PCM_GATE_MODE_KEY, $mode);
    pcm_audit($pdo, $actor, 'pcm.gate.mode', 'app_settings', PCM_GATE_MODE_KEY, ['mode' => $before], ['mode' => $mode]);
    return ['ok' => true];
}

/**
 * What a piece of work touches. $ctx: equip_id, or wo_id (its machine and its PM plan's actions), or line_id,
 * process_id. Returns the item pcm_experience_matches() reads plus the process and the scopes a grant may name.
 * process_id is a PPCL process id - a string (ppcl_s_processes.id is varchar), never cast.
 * @return array{equip_id:?int, category:string, line_id:?int, workshop_id:?int, pm_actions:list<int>, process_id:?string, scopes:list<array{0:string,1:string}>, label:string}
 */
function pcm_gate_context(PDO $pdo, array $ctx): array
{
    $it = ['equip_id' => null, 'category' => '', 'line_id' => null, 'workshop_id' => null, 'pm_actions' => [], 'process_id' => null, 'scopes' => [], 'label' => ''];
    $equipId = (int)($ctx['equip_id'] ?? 0);
    if (!empty($ctx['wo_id'])) {
        $st = $pdo->prepare('SELECT equipment_id, pm_schedule_id FROM work_orders WHERE wo_id = ?');
        $st->execute([(int)$ctx['wo_id']]);
        if ($w = $st->fetch(PDO::FETCH_ASSOC)) {
            $equipId = (int)$w['equipment_id'];
            if ($w['pm_schedule_id']) {
                $a = $pdo->prepare('SELECT DISTINCT i.action_id FROM pm_schedules s JOIN pm_checklist_items i ON i.checklist_id = s.checklist_id
                                     WHERE s.schedule_id = ? AND i.action_id IS NOT NULL');
                $a->execute([(int)$w['pm_schedule_id']]);
                $it['pm_actions'] = array_map('intval', $a->fetchAll(PDO::FETCH_COLUMN));
            }
            /* OP-106: the lower levels this order also does */
            $a = $pdo->prepare('SELECT DISTINCT i.action_id FROM work_order_levels l JOIN pm_checklist_items i ON i.checklist_id = l.checklist_id
                                 WHERE l.wo_id = ? AND l.is_own = 0 AND i.action_id IS NOT NULL');
            $a->execute([(int)$ctx['wo_id']]);
            $it['pm_actions'] = array_values(array_unique(array_merge($it['pm_actions'], array_map('intval', $a->fetchAll(PDO::FETCH_COLUMN)))));
        }
    }
    if ($equipId > 0) {
        $st = $pdo->prepare('SELECT equip_id, equip_name, category, line_id, workshop_id FROM equipment WHERE equip_id = ?');
        $st->execute([$equipId]);
        if ($e = $st->fetch(PDO::FETCH_ASSOC)) {
            $it['equip_id'] = (int)$e['equip_id'];
            $it['category'] = (string)($e['category'] ?? '');
            $it['line_id'] = $e['line_id'] === null ? null : (int)$e['line_id'];
            $it['workshop_id'] = $e['workshop_id'] === null ? null : (int)$e['workshop_id'];
            $it['label'] = (string)$e['equip_name'];
            $it['scopes'][] = ['equipment', (string)$e['equip_id']];
        }
    } elseif (!empty($ctx['line_id'])) {
        $st = $pdo->prepare('SELECT line_id, name, workshop_id FROM production_lines WHERE line_id = ?');
        $st->execute([(int)$ctx['line_id']]);
        if ($l = $st->fetch(PDO::FETCH_ASSOC)) {
            $it['line_id'] = (int)$l['line_id'];
            $it['workshop_id'] = $l['workshop_id'] === null ? null : (int)$l['workshop_id'];
            $it['label'] = (string)$l['name'];
        }
    }
    if ($it['line_id'] !== null) { $it['scopes'][] = ['line', (string)$it['line_id']]; }
    if ($it['workshop_id'] !== null) { $it['scopes'][] = ['workshop', (string)$it['workshop_id']]; }
    if (isset($ctx['process_id']) && trim((string)$ctx['process_id']) !== '') {
        $it['process_id'] = trim((string)$ctx['process_id']);
        array_unshift($it['scopes'], ['process', (string)$it['process_id']]);
        if ($it['label'] === '') {
            try {
                $st = $pdo->prepare('SELECT name FROM ppcl_s_processes WHERE id = ?');
                $st->execute([$it['process_id']]);
                $it['label'] = (string)($st->fetchColumn() ?: '#' . $it['process_id']);
            } catch (Throwable $e) {
                $it['label'] = '#' . $it['process_id'];
            }
        }
    }
    return $it;
}

/** The active skills with a check (warn or block) that cover this work. */
function pcm_gate_skills(PDO $pdo, array $item): array
{
    $out = [];
    foreach (pcm_skills($pdo) as $id => $s) {
        if (!in_array((string)$s['enforcement'], ['warn', 'block'], true)) { continue; }
        $hit = (string)$s['context_type'] === 'process'
            ? $item['process_id'] !== null && (string)$s['context_ref'] === (string)$item['process_id']
            : pcm_experience_matches($s, $item);
        if ($hit) { $out[$id] = $s; }
    }
    return $out;
}

/** A grant in force now for this person on any of these scopes, or null. */
function pcm_gate_override_for(PDO $pdo, int $userId, array $scopes): ?array
{
    if ($scopes === []) { return null; }
    $w = [];
    $a = [$userId];
    foreach ($scopes as [$t, $r]) { $w[] = '(o.scope_type = ? AND o.scope_ref = ?)'; $a[] = $t; $a[] = $r; }
    $st = $pdo->prepare("SELECT o.*, COALESCE(NULLIF(TRIM(g.full_name), ''), g.username) AS granted_by_name
                           FROM pcm_gate_overrides o LEFT JOIN users g ON g.user_id = o.granted_by
                          WHERE o.user_id = ? AND o.revoked_at IS NULL AND o.valid_from <= NOW() AND o.valid_until > NOW()
                            AND (" . implode(' OR ', $w) . ') ORDER BY o.valid_until DESC LIMIT 1');
    $st->execute($a);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Check a person against the work. Nothing is written.
 * @return array{mode:string, verdict:string, missing:array<int,array{skill:array, why:array, blocks:bool}>, override:?array, item:array}
 *   verdict: ok | warn | block | override (would have blocked; a grant lets it through)
 */
function pcm_gate_check(PDO $pdo, int $userId, array $ctx): array
{
    $mode = pcm_gate_mode($pdo);
    $res = ['mode' => $mode, 'verdict' => 'ok', 'missing' => [], 'override' => null, 'item' => []];
    if ($mode === 'off') { return $res; }
    $item = pcm_gate_context($pdo, $ctx);
    $res['item'] = $item;
    $skills = pcm_gate_skills($pdo, $item);
    if ($skills === []) { return $res; }
    $today = date('Y-m-d');
    $in = implode(',', array_map('intval', array_keys($skills)));
    $st = $pdo->prepare("SELECT skill_id, level, valid_until FROM pcm_person_skills WHERE user_id = ? AND skill_id IN ($in)");
    $st->execute([$userId]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $rows[(int)$r['skill_id']] = $r; }
    $prereq = pcm_skill_prereqs($pdo);
    $hc = $pdo->prepare("SELECT DISTINCT type_id FROM pcm_credentials WHERE user_id = ? AND status = 'active' AND (expires_on IS NULL OR expires_on >= ?)");
    $hc->execute([$userId, $today]);
    $held = array_fill_keys(array_map('intval', $hc->fetchAll(PDO::FETCH_COLUMN)), true);
    $blocks = false;
    foreach ($skills as $sid => $s) {
        $why = pcm_skill_unmet($s, (int)($rows[$sid]['level'] ?? 0), $rows[$sid]['valid_until'] ?? null, $prereq[$sid] ?? [], $held, $today);
        if ($why === []) { continue; }
        $b = $mode === 'enforce' && (string)$s['enforcement'] === 'block' && (int)$s['critical'] === 1;
        $res['missing'][$sid] = ['skill' => $s, 'why' => $why, 'blocks' => $b];
        $blocks = $blocks || $b;
    }
    if ($res['missing'] === []) { return $res; }
    if (!$blocks) { $res['verdict'] = 'warn'; return $res; }
    $res['override'] = pcm_gate_override_for($pdo, $userId, $item['scopes']);
    $res['verdict'] = $res['override'] !== null ? 'override' : 'block';
    return $res;
}

/** The skills a check found missing, for a person to read: "Lock-out / tag-out (level 2 needed, you have 1)". */
function pcm_gate_reasons(array $check): array
{
    $out = [];
    $types = null;
    foreach ($check['missing'] as $m) {
        $bits = [];
        if (isset($m['why']['level'])) { $bits[] = __('pcm.gate.why_level', ['need' => $m['why']['level'][1], 'have' => $m['why']['level'][0]]); }
        if (isset($m['why']['lapsed'])) { $bits[] = __('pcm.gate.why_lapsed', ['date' => wcc_date('j M Y', (int)strtotime((string)$m['why']['lapsed']))]); }
        if (isset($m['why']['creds'])) { $bits[] = __('pcm.gate.why_creds', ['n' => count($m['why']['creds'])]); }
        $out[] = (string)$m['skill']['name'] . ((int)$m['skill']['critical'] === 1 ? ' (' . __('pcm.gate.critical') . ')' : '') . ' — ' . implode('; ', $bits);
    }
    return $out;
}

/**
 * Record what a check found where work started or was entered, and tell supervisors when it matters.
 * $where: a short code of the door ('ticket.takeover', 'wo.start', ...). A would-be block is logged as
 * 'recorded_unqualified'. Supervisors (every pcm.gate.override holder but the person) are told about it - at most
 * once an hour per person and door, so a refreshed page does not flood them. Never throws.
 */
function pcm_gate_note(PDO $pdo, int $userId, array $check, string $where, string $ref): void
{
    if ($check['verdict'] === 'ok') { return; }
    try {
        $event = match ($check['verdict']) {
            'block'    => 'recorded_unqualified',
            'override' => 'override_used',
            default    => 'warn',
        };
        $skills = array_map(static fn($m) => (int)$m['skill']['skill_id'], $check['missing']);
        $place = (string)($check['item']['label'] ?? '');
        pcm_audit($pdo, $userId, 'pcm.gate.' . $event, $where, $ref, null,
                  ['skills' => array_values($skills), 'place' => $place, 'scopes' => $check['item']['scopes'] ?? [],
                   'override' => $check['override']['override_id'] ?? null, 'mode' => $check['mode']]);
        if ($event !== 'recorded_unqualified') { return; }
        $recent = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE module = 'pcm' AND action = ? AND entity_type = ? AND actor_user_id = ?
                                   AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
        $recent->execute(['pcm.gate.' . $event, $where, $userId]);
        if ((int)$recent->fetchColumn() > 1) { return; }   /* this one is already in; another in the hour means they were told */
        $name = pcm_sig_name_of($pdo, $userId);
        $scope = $check['item']['scopes'][0] ?? null;
        $link = '/_pcm/gate.php?user=' . $userId . ($scope ? '&scope=' . rawurlencode($scope[0] . ':' . $scope[1]) : '') . '#pcmGateGrant';
        /* OP-66/72: to whoever may grant an override (the site's choice), never the person, in each reader's language */
        require_once __DIR__ . '/notify_events.php';
        wcc_notify_event_send($pdo, 'pcm.gate_recorded', ['subject' => [$userId]], $userId,
            'pcm.gate.n.' . $event, ['name' => $name, 'place' => $place], $link, 'warning', [$userId]);
    } catch (Throwable $e) {
        error_log('[WCC pcm_gate] note failed (' . $where . ' ' . $ref . '): ' . $e->getMessage());
    }
}

/**
 * The override's end time from the form: Y-m-d\TH:i, Y-m-d H:i, or what the page-wide picker of js/wcc-ui.js shows
 * (m/d/Y H:i - the picker hands the form its ISO value, but a script reading the field's text would not). Null when
 * it is none of these or not a real date (2026-02-30 is refused, not rolled into March).
 */
function pcm_gate_until(string $s): ?DateTimeImmutable
{
    require_once __DIR__ . '/local_datetime.php';   /* the one shared reader, since 2026-10-14 */
    return wcc_local_datetime($s);
}

/**
 * Allow a person through on a scope until a time (pcm.gate.override). Never one's own; at most PCM_GATE_MAX_DAYS.
 * $in: user_id, scope ("type:ref"), valid_until (Y-m-d\TH:i, Y-m-d H:i or the picker's m/d/Y H:i), reason.
 * @return array{ok:bool, override_id?:int, error?:string}
 */
function pcm_gate_grant(PDO $pdo, int $actor, array $perms, array $in): array
{
    if (empty($perms['pcm.gate.override'])) { return ['ok' => false, 'error' => __('pcm.gate.err_not_supervisor')]; }
    $uid = (int)($in['user_id'] ?? 0);
    if ($uid === $actor) { return ['ok' => false, 'error' => __('pcm.gate.err_self')]; }
    $u = $pdo->prepare("SELECT 1 FROM users WHERE user_id = ? AND status = 'active'");
    $u->execute([$uid]);
    if (!$u->fetchColumn()) { return ['ok' => false, 'error' => __('pcm.resp.err_person')]; }
    [$type, $ref] = array_pad(explode(':', (string)($in['scope'] ?? ''), 2), 2, '');
    $opts = pcm_resp_scope_options($pdo);
    if (!in_array($type, PCM_GATE_SCOPES, true) || !isset($opts[$type][$ref])) { return ['ok' => false, 'error' => __('pcm.gate.err_scope')]; }
    $until = pcm_gate_until((string)($in['valid_until'] ?? ''));
    /* the DB clock: pcm_gate_override_for() compares valid_until with NOW(), so the window is judged on the same clock */
    $now = new DateTime((string)$pdo->query('SELECT NOW()')->fetchColumn());
    $max = (clone $now)->modify('+' . PCM_GATE_MAX_DAYS . ' days');
    if (!$until || $until <= $now || $until > $max) { return ['ok' => false, 'error' => __('pcm.gate.err_until', ['days' => PCM_GATE_MAX_DAYS])]; }
    $reason = trim((string)($in['reason'] ?? ''));
    if ($reason === '' || mb_strlen($reason) > 255) { return ['ok' => false, 'error' => __('pcm.gate.err_reason')]; }
    $pdo->prepare('INSERT INTO pcm_gate_overrides (user_id, scope_type, scope_ref, valid_until, reason, granted_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$uid, $type, $ref, $until->format('Y-m-d H:i:00'), $reason, $actor]);
    $id = (int)$pdo->lastInsertId();
    pcm_audit($pdo, $actor, 'pcm.gate.grant', 'pcm_gate_overrides', (string)$id, null, ['user_id' => $uid, 'scope' => $type . ':' . $ref, 'until' => $until->format('Y-m-d H:i'), 'reason' => $reason]);
    $by = pcm_sig_name_of($pdo, $actor);
    $untilTxt = $until->format('Y-m-d H:i');
    /* OP-66/72: the place in the READER's language ("Workshop: Press shop"); it was built in the granter's */
    require_once __DIR__ . '/notify_events.php';
    wcc_notify_event_send($pdo, 'pcm.gate_granted', ['subject' => [$uid]], $actor, 'pcm.gate.n.granted',
        ['place' => ['parts' => pcm_resp_scope_label_parts($type, $ref, $opts)], 'until' => $untilTxt, 'name' => $by], '/_pcm/person.php', 'info');
    return ['ok' => true, 'override_id' => $id];
}

/** Withdraw a grant (pcm.gate.override); it stays on record. */
function pcm_gate_revoke(PDO $pdo, int $actor, array $perms, int $overrideId): array
{
    if (empty($perms['pcm.gate.override'])) { return ['ok' => false, 'error' => __('pcm.gate.err_not_supervisor')]; }
    $st = $pdo->prepare('UPDATE pcm_gate_overrides SET revoked_at = NOW(), revoked_by = ? WHERE override_id = ? AND revoked_at IS NULL');
    $st->execute([$actor, $overrideId]);
    if ($st->rowCount() === 0) { return ['ok' => false, 'error' => __('pcm.gate.err_missing')]; }
    pcm_audit($pdo, $actor, 'pcm.gate.revoke', 'pcm_gate_overrides', (string)$overrideId);
    return ['ok' => true];
}

/** Grants with names; in force (and future) only, unless $all. */
function pcm_gate_overrides(PDO $pdo, bool $all = false): array
{
    $st = $pdo->query("SELECT o.*, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS person, COALESCE(NULLIF(TRIM(g.full_name), ''), g.username) AS granted_by_name
                         FROM pcm_gate_overrides o JOIN users u ON u.user_id = o.user_id LEFT JOIN users g ON g.user_id = o.granted_by
                        " . ($all ? '' : 'WHERE o.revoked_at IS NULL AND o.valid_until > NOW()') . "
                        ORDER BY o.revoked_at IS NOT NULL, o.valid_until DESC LIMIT 200");
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * For every door where work starts or is entered: never refuse; record what the check found. Returns what to tell the person, for a door that
 * answers a phone: the missing skills and what happens next, in their language. Null: nothing to say (qualified, or allowed by a grant).
 */
function pcm_gate_recorded(PDO $pdo, int $userId, array $ctx, string $where, string $ref): ?string
{
    try {
        $c = pcm_gate_check($pdo, $userId, $ctx);
        if ($c['verdict'] === 'ok') { return null; }
        pcm_gate_note($pdo, $userId, $c, $where, $ref);
        if ($c['verdict'] === 'override') { return null; }
        return __('pcm.gate.needs', ['place' => (string)($c['item']['label'] ?? '')]) . ' ' . implode('; ', pcm_gate_reasons($c)) . '. '
             . __($c['verdict'] === 'block' ? 'pcm.gate.record_next' : 'pcm.gate.warn_next');
    } catch (Throwable $e) {
        error_log('[WCC pcm_gate] check failed (' . $where . ' ' . $ref . '): ' . $e->getMessage());
        return null;
    }
}

/**
 * The notice a person sees where a check found something: not qualified (they may go on; it is recorded and supervisors
 * are told), a warning (they may go on; it is recorded), or allowed by a supervisor's grant. Plain markup with CMMS
 * classes (css/global.css .wcc-gate-notice), every value escaped.
 */
function pcm_gate_notice_html(array $check): string
{
    if ($check['verdict'] === 'ok') { return ''; }
    $e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $kind = ['block' => 'is-block', 'warn' => 'is-warn', 'override' => 'is-override'][$check['verdict']] ?? 'is-warn';
    $h = '<div class="wcc-gate-notice ' . $kind . '" role="' . ($check['verdict'] === 'block' ? 'alert' : 'status') . '">'
       . '<strong>' . __e('pcm.gate.title.' . $check['verdict']) . '</strong>'
       . '<p>' . __e('pcm.gate.needs', ['place' => (string)($check['item']['label'] ?? '')]) . '</p><ul>';
    foreach (pcm_gate_reasons($check) as $r) { $h .= '<li dir="auto">' . $e($r) . '</li>'; }
    $h .= '</ul>';
    if ($check['verdict'] === 'block') {
        $h .= '<p>' . __e('pcm.gate.record_next') . '</p>';
    } elseif ($check['verdict'] === 'override') {
        $o = $check['override'];
        $h .= '<p>' . __e('pcm.gate.allowed_by', ['name' => (string)($o['granted_by_name'] ?? ''), 'until' => wcc_date('j M Y, H:i', (int)strtotime((string)$o['valid_until']))])
            . ' <span dir="auto">' . $e($o['reason']) . '</span></p>';
    } else {
        $h .= '<p>' . __e('pcm.gate.warn_next') . '</p>';
    }
    return $h . '<p class="wcc-gate-more"><a href="/_pcm/person.php">' . __e('pcm.gate.see_record') . '</a></p></div>';
}

/** The machine a ticket is about (0 when unknown). */
function pcm_gate_ticket_equip(PDO $pdo, string $ticketId): int
{
    $st = $pdo->prepare('SELECT equip_id FROM active_tickets WHERE ticket_id = ?');
    $st->execute([$ticketId]);
    return (int)$st->fetchColumn();
}

/**
 * For a people picker: what the check would say for each of these people on this work - [user_id => 'block'|'warn']
 * (absent = fine). One pass for the list (two queries), the same rule as pcm_gate_check(); a grant turns a block
 * into nothing to show. Nobody is filtered out - the picker marks, the person choosing decides.
 */
function pcm_gate_marks(PDO $pdo, array $userIds, array $ctx): array
{
    if (pcm_gate_mode($pdo) === 'off' || $userIds === []) { return []; }
    $mode = pcm_gate_mode($pdo);
    $item = pcm_gate_context($pdo, $ctx);
    $skills = pcm_gate_skills($pdo, $item);
    if ($skills === []) { return []; }
    $today = date('Y-m-d');
    $uids = array_values(array_unique(array_map('intval', $userIds)));
    $inS = implode(',', array_map('intval', array_keys($skills)));
    $inU = implode(',', $uids);
    $levels = [];
    foreach ($pdo->query("SELECT user_id, skill_id, level, valid_until FROM pcm_person_skills WHERE skill_id IN ($inS) AND user_id IN ($inU)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $levels[(int)$r['user_id']][(int)$r['skill_id']] = $r;
    }
    $held = [];
    $hc = $pdo->prepare("SELECT DISTINCT user_id, type_id FROM pcm_credentials WHERE user_id IN ($inU) AND status = 'active' AND (expires_on IS NULL OR expires_on >= ?)");
    $hc->execute([$today]);
    foreach ($hc->fetchAll(PDO::FETCH_NUM) as [$u, $t]) { $held[(int)$u][(int)$t] = true; }
    $prereq = pcm_skill_prereqs($pdo);
    $out = [];
    foreach ($uids as $u) {
        $mark = null;
        foreach ($skills as $sid => $s) {
            $r = $levels[$u][$sid] ?? null;
            if (pcm_skill_unmet($s, (int)($r['level'] ?? 0), $r['valid_until'] ?? null, $prereq[$sid] ?? [], $held[$u] ?? [], $today) === []) { continue; }
            $mark = $mode === 'enforce' && (string)$s['enforcement'] === 'block' && (int)$s['critical'] === 1 ? 'block' : ($mark ?? 'warn');
            if ($mark === 'block') { break; }
        }
        if ($mark === 'block' && pcm_gate_override_for($pdo, $u, $item['scopes']) !== null) { $mark = null; }
        if ($mark !== null) { $out[$u] = $mark; }
    }
    return $out;
}
