<?php
/**
 * inc/pcm_resp.php - People & Competence: the responsibility matrix (RACI).
 *
 * A row says: this person is R (does the work), A (answers for it), C (is consulted) or I (is informed) for
 * one scope - a workshop, a line, a machine, a machine category, a PPCL process or a PM plan - optionally as a
 * backup (for an R or an A), optionally between two dates.
 *
 * RULES
 *  - One primary A per scope on any day. Enforced on save under a lock: a planned hand-over (the next A from
 *    a date) is fine, an overlap is refused. Backups do not count.
 *  - At least one current R per scope - reported, not enforced (a scope can be set up A-first).
 *  - An R who is not qualified today (pcm_coverage: level, recertification, licences) on a CRITICAL skill of
 *    the scope is flagged. The skills of a scope are those whose context is the scope itself or contains it:
 *    a machine's category, line and workshop; a line's workshop; a PM plan's machine and everything above it.
 *
 * USE
 *  - pcm_resp_for_equipment(): who to suggest as the person in charge of a ticket on a machine, most specific
 *    scope first.
 *  - pcm_raci_ticket_raised(): tells the A and the Is of a machine's scopes that a ticket was raised there -
 *    except the reporter and anyone already alerted as able to take tickets over.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pcm_skills.php';   /* pcm_audit(), pcm_context_options(), pcm_coverage() */

const PCM_RESP_SCOPES = ['workshop', 'line', 'equipment', 'equipment_category', 'process', 'pm_plan'];
const PCM_RACI        = ['R', 'A', 'C', 'I'];

/** What a scope can point at: [scope_type => [ref => label]]. */
function pcm_resp_scope_options(PDO $pdo): array
{
    $ctx = pcm_context_options($pdo);
    $o = [];
    foreach (PCM_RESP_SCOPES as $t) { $o[$t] = $ctx[$t] ?? []; }
    try {
        foreach ($pdo->query("SELECT s.schedule_id, s.title, e.equip_name FROM pm_schedules s LEFT JOIN equipment e ON e.equip_id = s.equipment_id
                               WHERE s.active = 1 ORDER BY s.title")->fetchAll(PDO::FETCH_NUM) as [$id, $title, $eq]) {
            $o['pm_plan'][(string)$id] = trim((string)$title) !== '' ? (string)$title . ($eq ? ' — ' . $eq : '') : '#' . $id;
        }
    } catch (Throwable $e) {
        error_log('[WCC pcm_resp] PM plans unavailable: ' . $e->getMessage());
    }
    return $o;
}

/** "Line: Hall A › Line 3". */
function pcm_resp_scope_label(string $type, string $ref, array $options): string
{
    $out = '';
    foreach (pcm_resp_scope_label_parts($type, $ref, $options) as $p) { $out .= is_array($p) ? __($p['t']) : $p; }
    return $out;
}

/**
 * The same label as parts a stored notification renders in its reader's language (OP-72): the scope's name is a text
 * key, the place's name is data.
 * @return list<string|array{t:string}>
 */
function pcm_resp_scope_label_parts(string $type, string $ref, array $options): array
{
    $what = $options[$type][$ref] ?? null;
    if ($what === null && $type === 'equipment_category') {
        foreach ($options[$type] as $k => $v) { if (mb_strtolower(trim((string)$k)) === mb_strtolower(trim($ref))) { $what = $v; break; } }
    }
    return $what !== null
        ? [['t' => 'pcm.resp.scope.' . $type], ': ' . (string)$what]
        : [['t' => 'pcm.resp.scope.' . $type], ': #' . $ref . ' ', ['t' => 'pcm.context.missing']];
}

/** Is a row in force on $day (Y-m-d)? */
function pcm_resp_current(array $r, ?string $day = null): bool
{
    $day ??= date('Y-m-d');
    return ($r['valid_from'] === null || (string)$r['valid_from'] <= $day) && ($r['valid_to'] === null || (string)$r['valid_to'] >= $day);
}

/**
 * Rows with the person's name, filtered by scope or person. Ended rows are included (history) unless
 * $currentOnly.
 * @return list<array>
 */
function pcm_resp_rows(PDO $pdo, ?string $type = null, ?string $ref = null, ?int $userId = null, bool $currentOnly = false): array
{
    $w = ['1 = 1'];
    $a = [];
    if ($type !== null) { $w[] = 'r.scope_type = ?'; $a[] = $type; }
    if ($ref !== null)  { $w[] = 'r.scope_ref = ?';  $a[] = $ref; }
    if ($userId !== null) { $w[] = 'r.user_id = ?'; $a[] = $userId; }
    $st = $pdo->prepare("SELECT r.*, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS person, u.status AS user_status
                           FROM pcm_responsibilities r JOIN users u ON u.user_id = r.user_id
                          WHERE " . implode(' AND ', $w) . "
                          ORDER BY r.scope_type, r.scope_ref, FIELD(r.raci, 'A', 'R', 'C', 'I'), r.is_backup, person");
    $st->execute($a);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return $currentOnly ? array_values(array_filter($rows, static fn($r) => pcm_resp_current($r) && $r['user_status'] === 'active')) : $rows;
}

/** Do two date ranges (null = open) share a day? */
function pcm_resp_overlap(?string $f1, ?string $t1, ?string $f2, ?string $t2): bool
{
    return ($t2 === null || $f1 === null || $f1 <= $t2) && ($t1 === null || $f2 === null || $f2 <= $t1);
}

/**
 * Add or change an assignment (pcm.resp.manage). $in: resp_id (0 = new), scope ("type:ref" or scope_type +
 * scope_ref), user_id, raci, is_backup, valid_from, valid_to, note.
 * @return array{ok:bool, resp_id?:int, error?:string}
 */
function pcm_resp_save(PDO $pdo, int $actor, array $perms, array $in): array
{
    if (empty($perms['pcm.resp.manage'])) { return ['ok' => false, 'error' => __('pcm.resp.err_not_manager')]; }
    $id = (int)($in['resp_id'] ?? 0);
    $type = (string)($in['scope_type'] ?? '');
    $ref  = trim((string)($in['scope_ref'] ?? ''));
    if (isset($in['scope']) && str_contains((string)$in['scope'], ':')) { [$type, $ref] = explode(':', (string)$in['scope'], 2); }
    $opts = pcm_resp_scope_options($pdo);
    if (!in_array($type, PCM_RESP_SCOPES, true) || !isset($opts[$type][$ref])) { return ['ok' => false, 'error' => __('pcm.resp.err_scope')]; }
    $raci = strtoupper(trim((string)($in['raci'] ?? '')));
    if (!in_array($raci, PCM_RACI, true)) { return ['ok' => false, 'error' => __('pcm.resp.err_raci')]; }
    $backup = !empty($in['is_backup']) ? 1 : 0;
    if ($backup && !in_array($raci, ['R', 'A'], true)) { return ['ok' => false, 'error' => __('pcm.resp.err_backup')]; }
    $uid = (int)($in['user_id'] ?? 0);
    $u = $pdo->prepare("SELECT 1 FROM users WHERE user_id = ? AND status = 'active'");
    $u->execute([$uid]);
    if (!$u->fetchColumn()) { return ['ok' => false, 'error' => __('pcm.resp.err_person')]; }
    $date = static function ($v): ?string {
        $v = trim((string)$v);
        if ($v === '') { return null; }
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        return $d && $d->format('Y-m-d') === $v ? $v : 'bad';
    };
    $from = $date($in['valid_from'] ?? '');
    $to   = $date($in['valid_to'] ?? '');
    if ($from === 'bad' || $to === 'bad' || ($from !== null && $to !== null && $to < $from)) { return ['ok' => false, 'error' => __('pcm.resp.err_dates')]; }
    $note = trim((string)($in['note'] ?? ''));
    if (mb_strlen($note) > 255) { return ['ok' => false, 'error' => __('pcm.resp.err_note')]; }

    $pdo->beginTransaction();
    try {
        /* the scope's rows, locked: two managers saving an A at the same moment cannot both pass the check */
        $lock = $pdo->prepare('SELECT * FROM pcm_responsibilities WHERE scope_type = ? AND scope_ref = ? FOR UPDATE');
        $lock->execute([$type, $ref]);
        $rows = $lock->fetchAll(PDO::FETCH_ASSOC);
        $before = null;
        if ($id > 0) {
            foreach ($rows as $r) { if ((int)$r['resp_id'] === $id) { $before = $r; } }
            if ($before === null) {
                $chk = $pdo->prepare('SELECT 1 FROM pcm_responsibilities WHERE resp_id = ?');
                $chk->execute([$id]);
                $pdo->rollBack();
                return ['ok' => false, 'error' => __($chk->fetchColumn() ? 'pcm.resp.err_scope_change' : 'pcm.resp.err_missing')];
            }
        }
        foreach ($rows as $r) {
            if ((int)$r['resp_id'] === $id) { continue; }
            if ((int)$r['user_id'] === $uid && $r['raci'] === $raci) { $pdo->rollBack(); return ['ok' => false, 'error' => __('pcm.resp.err_duplicate')]; }
            if ($raci === 'A' && !$backup && $r['raci'] === 'A' && (int)$r['is_backup'] === 0
                && pcm_resp_overlap($from, $to, $r['valid_from'], $r['valid_to'])) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => __('pcm.resp.err_two_a', ['name' => pcm_sig_name_of($pdo, (int)$r['user_id'])])];
            }
        }
        $vals = [$uid, $raci, $backup, $from, $to, $note === '' ? null : $note];
        if ($id > 0) {
            $pdo->prepare('UPDATE pcm_responsibilities SET user_id = ?, raci = ?, is_backup = ?, valid_from = ?, valid_to = ?, note = ? WHERE resp_id = ?')
                ->execute(array_merge($vals, [$id]));
            pcm_audit($pdo, $actor, 'pcm.resp.update', 'pcm_responsibilities', (string)$id, $before, ['user_id' => $uid, 'raci' => $raci, 'backup' => $backup, 'from' => $from, 'to' => $to]);
        } else {
            $pdo->prepare('INSERT INTO pcm_responsibilities (scope_type, scope_ref, user_id, raci, is_backup, valid_from, valid_to, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(array_merge([$type, $ref], $vals, [$actor]));
            $id = (int)$pdo->lastInsertId();
            pcm_audit($pdo, $actor, 'pcm.resp.create', 'pcm_responsibilities', (string)$id, null, ['scope' => $type . ':' . $ref, 'user_id' => $uid, 'raci' => $raci, 'backup' => $backup, 'from' => $from, 'to' => $to]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'resp_id' => $id];
}

/** A name for messages: full name, else username. */
function pcm_sig_name_of(PDO $pdo, int $userId): string
{
    $st = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(full_name), ''), username) FROM users WHERE user_id = ?");
    $st->execute([$userId]);
    return (string)($st->fetchColumn() ?: '#' . $userId);
}

/**
 * End an assignment today (it stays on record, valid until today) or remove it (a mistake) - pcm.resp.manage.
 * @return array{ok:bool, error?:string}
 */
function pcm_resp_end(PDO $pdo, int $actor, array $perms, int $respId, bool $remove): array
{
    if (empty($perms['pcm.resp.manage'])) { return ['ok' => false, 'error' => __('pcm.resp.err_not_manager')]; }
    $st = $pdo->prepare('SELECT * FROM pcm_responsibilities WHERE resp_id = ?');
    $st->execute([$respId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) { return ['ok' => false, 'error' => __('pcm.resp.err_missing')]; }
    if ($remove) {
        $pdo->prepare('DELETE FROM pcm_responsibilities WHERE resp_id = ?')->execute([$respId]);
        pcm_audit($pdo, $actor, 'pcm.resp.remove', 'pcm_responsibilities', (string)$respId, $r, null);
        return ['ok' => true];
    }
    $today = date('Y-m-d');
    if ($r['valid_from'] !== null && (string)$r['valid_from'] > $today) {   /* not begun yet: ending it today would invert its dates */
        return ['ok' => false, 'error' => __('pcm.resp.err_end_future')];
    }
    $pdo->prepare('UPDATE pcm_responsibilities SET valid_to = ? WHERE resp_id = ?')->execute([$today, $respId]);
    pcm_audit($pdo, $actor, 'pcm.resp.end', 'pcm_responsibilities', (string)$respId, ['valid_to' => $r['valid_to']], ['valid_to' => $today]);
    return ['ok' => true];
}

/**
 * The scopes a machine sits in, most specific first: [[type, ref], ...].
 * @return list<array{0:string,1:string}>
 */
function pcm_resp_equipment_chain(PDO $pdo, int $equipId): array
{
    $st = $pdo->prepare('SELECT equip_id, category, line_id, workshop_id FROM equipment WHERE equip_id = ?');
    $st->execute([$equipId]);
    $e = $st->fetch(PDO::FETCH_ASSOC);
    if (!$e) { return []; }
    $chain = [['equipment', (string)$e['equip_id']]];
    if (trim((string)$e['category']) !== '') { $chain[] = ['equipment_category', trim((string)$e['category'])]; }
    if ($e['line_id'] !== null) { $chain[] = ['line', (string)$e['line_id']]; }
    if ($e['workshop_id'] !== null) { $chain[] = ['workshop', (string)$e['workshop_id']]; }
    return $chain;
}

/** The scopes that contain a scope, itself first (a machine's category, line and workshop; a line's workshop). */
function pcm_resp_scope_chain(PDO $pdo, string $type, string $ref): array
{
    switch ($type) {
        case 'equipment':
            return ctype_digit($ref) ? pcm_resp_equipment_chain($pdo, (int)$ref) : [[$type, $ref]];
        case 'line':
            $st = $pdo->prepare('SELECT workshop_id FROM production_lines WHERE line_id = ?');
            $st->execute([(int)$ref]);
            $w = $st->fetchColumn();
            return $w ? [[$type, $ref], ['workshop', (string)$w]] : [[$type, $ref]];
        case 'pm_plan':
            $st = $pdo->prepare('SELECT equipment_id FROM pm_schedules WHERE schedule_id = ?');
            $st->execute([(int)$ref]);
            $eq = $st->fetchColumn();
            return array_merge([[$type, $ref]], $eq ? pcm_resp_equipment_chain($pdo, (int)$eq) : []);
        default:
            return [[$type, $ref]];
    }
}

/** The active CRITICAL skills that apply to a scope: [skill_id => skill row]. */
function pcm_resp_scope_skills(array $skills, array $chain): array
{
    $out = [];
    foreach ($skills as $id => $s) {
        if ((int)$s['critical'] !== 1) { continue; }
        foreach ($chain as [$t, $r]) {
            $same = $t === 'equipment_category'
                ? $s['context_type'] === $t && mb_strtolower(trim((string)$s['context_ref'])) === mb_strtolower($r)
                : $s['context_type'] === $t && (string)$s['context_ref'] === $r;
            if ($same) { $out[$id] = $s; break; }
        }
    }
    return $out;
}

/**
 * Every scope that has assignments, with what is wrong with it today.
 * @return array<string, array{type:string, ref:string, rows:list<array>, a:int, r:int, unqualified:array<int,list<int>>}>
 *   key "type:ref"; a / r: current primary A and current R count; unqualified: [user_id => [skill_id...]] for current Rs
 */
function pcm_resp_matrix(PDO $pdo, ?string $type = null): array
{
    $rows = pcm_resp_rows($pdo, $type);
    $skills = pcm_skills($pdo);
    $coverage = pcm_coverage($pdo);
    $qualified = [];
    foreach ($coverage as $sid => $c) { $qualified[$sid] = array_flip($c['qualified']); }
    $out = [];
    foreach ($rows as $r) {
        $k = $r['scope_type'] . ':' . $r['scope_ref'];
        $out[$k] ??= ['type' => $r['scope_type'], 'ref' => $r['scope_ref'], 'rows' => [], 'a' => 0, 'r' => 0, 'unqualified' => []];
        $out[$k]['rows'][] = $r;
        if (!pcm_resp_current($r) || $r['user_status'] !== 'active') { continue; }
        if ($r['raci'] === 'A' && (int)$r['is_backup'] === 0) { $out[$k]['a']++; }
        if ($r['raci'] === 'R') { $out[$k]['r']++; }
    }
    foreach ($out as $k => &$m) {
        $crit = pcm_resp_scope_skills($skills, pcm_resp_scope_chain($pdo, $m['type'], $m['ref']));
        if ($crit === []) { continue; }
        foreach ($m['rows'] as $r) {
            if ($r['raci'] !== 'R' || !pcm_resp_current($r) || $r['user_status'] !== 'active') { continue; }
            $lacks = array_values(array_filter(array_keys($crit), static fn($sid) => !isset($qualified[$sid][(int)$r['user_id']])));
            if ($lacks !== []) { $m['unqualified'][(int)$r['user_id']] = $lacks; }
        }
    }
    unset($m);
    return $out;
}

/**
 * Who is responsible for a machine: [user_id => ['raci' => 'R'|'A', 'scope' => type, 'backup' => bool, 'rank' => int]]
 * - current, active people; an A counts too (they answer for it and can be put in charge). rank orders the
 * suggestion: the machine's own R first, then its A, then the category's, the line's, the workshop's; a backup
 * after the main one. Each person appears once, at their most specific role.
 */
function pcm_resp_for_equipment(PDO $pdo, int $equipId): array
{
    $out = [];
    foreach (pcm_resp_equipment_chain($pdo, $equipId) as $depth => [$t, $ref]) {
        $rows = $t === 'equipment_category'
            ? array_values(array_filter(pcm_resp_rows($pdo, $t, null, null, true), static fn($r) => mb_strtolower(trim((string)$r['scope_ref'])) === mb_strtolower($ref)))
            : pcm_resp_rows($pdo, $t, $ref, null, true);
        foreach ($rows as $r) {
            if (!in_array($r['raci'], ['R', 'A'], true) || isset($out[(int)$r['user_id']])) { continue; }
            $out[(int)$r['user_id']] = ['raci' => $r['raci'], 'scope' => $t, 'backup' => (int)$r['is_backup'] === 1,
                                        'rank' => $depth * 4 + ($r['raci'] === 'R' ? 0 : 2) + (int)$r['is_backup']];
        }
    }
    return $out;
}

/**
 * A ticket was raised on a machine: tell the A and the Is of its scopes. Not the reporter, and not anyone the ticket
 * notice already reached: $alreadyTold, the ids inc/ticket_notify.php returned (OP-66) - when it is not given, anyone
 * who can take tickets over, who the old notice reached. Returns how many were told.
 * @param list<int>|null $alreadyTold
 */
function pcm_raci_ticket_raised(PDO $pdo, string $ticketId, int $equipId, int $actor, bool $resolved = false, ?array $alreadyTold = null): int
{
    try {
        $chain = pcm_resp_equipment_chain($pdo, $equipId);
        if ($chain === []) { return 0; }
        $tell = [];
        foreach ($chain as [$t, $ref]) {
            $rows = $t === 'equipment_category'
                ? array_values(array_filter(pcm_resp_rows($pdo, $t, null, null, true), static fn($r) => mb_strtolower(trim((string)$r['scope_ref'])) === mb_strtolower($ref)))
                : pcm_resp_rows($pdo, $t, $ref, null, true);
            foreach ($rows as $r) {
                if (($r['raci'] === 'A' && (int)$r['is_backup'] === 0) || $r['raci'] === 'I') { $tell[(int)$r['user_id']] ??= $r['raci']; }
            }
        }
        unset($tell[$actor]);
        if ($tell === []) { return 0; }
        $alerted = $alreadyTold === null ? pcm_holders_of($pdo, 'takeover_tickets') : array_fill_keys($alreadyTold, true);
        foreach (array_keys($tell) as $u) { if (isset($alerted[$u])) { unset($tell[$u]); } }
        if ($tell === []) { return 0; }
        $st = $pdo->prepare('SELECT equip_name FROM equipment WHERE equip_id = ?');
        $st->execute([$equipId]);
        $equip = (string)($st->fetchColumn() ?: '#' . $equipId);
        /* OP-66: who of them hears it is the site's choice (registry event pcm.raci_ticket); OP-72: each reads it in their
           own language, their role included. Someone a site adds by permission reads it as Informed. */
        require_once __DIR__ . '/notify_events.php';
        $ids = static fn(string $role): array => array_keys(array_filter($tell, static fn($x) => $x === $role));
        $to = wcc_notify_audience($pdo, 'pcm.raci_ticket', ['raci_accountable' => $ids('A'), 'raci_informed' => $ids('I')], $actor);
        $type = wcc_notify_event('pcm.raci_ticket')['type'];
        foreach ($to as $u) {
            if (isset($alerted[$u])) { continue; }   /* the ticket notice already alerted them */
            wcc_notify_key($u, $type, $resolved ? 'pcm.resp.n_ticket_resolved' : 'pcm.resp.n_ticket',
                ['ticket' => $ticketId, 'equip' => $equip, 'role' => ['t' => 'pcm.resp.raci.' . (($tell[$u] ?? 'I') === 'A' ? 'a' : 'i')]],
                '/_maint/active_tickets.php', 'info');
        }
        return count(array_filter($to, static fn($u) => !isset($alerted[$u])));
    } catch (Throwable $e) {
        /* telling people is not the ticket: a failure here is logged, never lost silently, never fatal to the ticket */
        error_log('[WCC pcm_resp] ticket ' . $ticketId . ': RACI notice failed - ' . $e->getMessage());
        return 0;
    }
}
