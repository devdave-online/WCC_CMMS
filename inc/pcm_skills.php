<?php
/**
 * People & Competence - skills: the catalog, validated levels, requests, history and coverage.
 *
 * Every rule about WHO may change a level lives in pcm_assess_rule(), and every write goes through
 * pcm_assess() / pcm_request_level() / pcm_reject_request(), so the matrix page, the person record and
 * the tests cannot disagree. Functions take the acting user explicitly; nothing here reads the session.
 *
 * Levels (TPS / ILUO): 0 not trained · 1 learning · 2 qualified · 3 experienced · 4 trainer.
 */

require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/i18n.php';

const PCM_LEVEL_MAX = 4;

const PCM_CONTEXT_TYPES = ['task', 'workshop', 'line', 'equipment', 'equipment_category', 'process', 'pm_action'];

/** One audit row in the shared audit_log, under module 'pcm' (on the DB clock, as every writer since E10). */
function pcm_audit(PDO $pdo, ?int $actor, string $action, string $entityType, string $entityId, $before = null, $after = null, ?string $notes = null): void
{
    try {
        $pdo->prepare("INSERT INTO audit_log (module, actor_user_id, action, entity_type, entity_id, before_json, after_json, notes)
                       VALUES ('pcm', ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$actor, $action, $entityType, $entityId,
                       $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
                       $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE), $notes]);
    } catch (Throwable $e) {
        error_log('[PCM audit] ' . $action . ': ' . $e->getMessage());
    }
}

/** The level's name in the reader's language. */
function pcm_level_name(int $level): string
{
    return __('pcm.level.' . max(0, min(PCM_LEVEL_MAX, $level)));
}

/* ------------------------------------------------------------------ catalog */

/** @return array<int, array<string,mixed>> active (or all) skills, keyed by skill_id */
function pcm_skills(PDO $pdo, bool $includeInactive = false): array
{
    $sql = 'SELECT * FROM pcm_skills' . ($includeInactive ? '' : ' WHERE active = 1') . ' ORDER BY category IS NULL, category, name';
    $out = [];
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $s) { $out[(int)$s['skill_id']] = $s; }
    return $out;
}

/**
 * What a skill's context can point at, for the catalog form and for labels.
 * @return array<string, array<string,string>> context_type => [ref => label]
 */
function pcm_context_options(PDO $pdo): array
{
    $o = array_fill_keys(PCM_CONTEXT_TYPES, []);
    $q = static function (string $sql) use ($pdo): array {
        try { return $pdo->query($sql)->fetchAll(PDO::FETCH_NUM); } catch (Throwable $e) { return []; }
    };
    foreach ($q("SELECT workshop_id, name FROM workshops ORDER BY display_order, name") as [$id, $n]) { $o['workshop'][(string)$id] = (string)$n; }
    foreach ($q("SELECT l.line_id, l.name, w.name FROM production_lines l LEFT JOIN workshops w ON w.workshop_id = l.workshop_id ORDER BY w.name, l.name") as [$id, $n, $w]) {
        $o['line'][(string)$id] = ($w ? $w . ' › ' : '') . $n;
    }
    foreach ($q("SELECT equip_id, equip_name FROM equipment WHERE is_active = 1 ORDER BY equip_name") as [$id, $n]) { $o['equipment'][(string)$id] = (string)$n; }
    require_once __DIR__ . '/equipment_categories.php';   /* OP-109: the list, a category without a machine included */
    try { $o['equipment_category'] = wcc_eqcat_choices($pdo); } catch (Throwable $e) { error_log('[WCC pcm] categories unavailable: ' . $e->getMessage()); }
    foreach ($q("SELECT id, name FROM ppcl_s_processes ORDER BY name") as [$id, $n]) { $o['process'][(string)$id] = (string)$n; }
    foreach ($q("SELECT action_id, action_code, title FROM pm_action_codes ORDER BY action_code") as [$id, $c, $t]) { $o['pm_action'][(string)$id] = $c . ' — ' . $t; }
    return $o;
}

/** "Line: Hall A › Line 3" - what a skill is about, for any page that shows it. */
function pcm_context_label(array $skill, array $options): string
{
    $type = (string)$skill['context_type'];
    if ($type === 'task') { return __('pcm.context.task'); }
    $ref = (string)($skill['context_ref'] ?? '');
    $what = $options[$type][$ref] ?? null;
    if ($what === null && $type === 'equipment_category') {
        /* a category is matched by its name; the ladder ignores letter case, so the label does too */
        foreach ($options[$type] as $k => $v) { if (mb_strtolower(trim((string)$k)) === mb_strtolower(trim($ref))) { $what = $v; break; } }
    }
    $what ??= '#' . $ref . ' ' . __('pcm.context.missing');
    return __('pcm.context.' . $type) . ': ' . $what;
}

/**
 * Validate and store a catalog entry. $in comes from a form. Returns [skill_id, []] or [0, errors].
 * @return array{0:int,1:list<string>}
 */
function pcm_skill_save(PDO $pdo, array $in, int $actor): array
{
    $err = [];
    $id   = (int)($in['skill_id'] ?? 0);
    $code = strtoupper(trim((string)($in['code'] ?? '')));
    $name = trim((string)($in['name'] ?? ''));
    $cat  = trim((string)($in['category'] ?? ''));
    $type = (string)($in['context_type'] ?? 'task');
    $ref  = trim((string)($in['context_ref'] ?? ''));
    $crit = !empty($in['critical']) ? 1 : 0;
    $tgt  = (int)($in['target_level'] ?? 2);
    $minq = (int)($in['min_qualified'] ?? 2);
    $rec  = trim((string)($in['recert_months'] ?? ''));
    $enf  = (string)($in['enforcement'] ?? 'off');

    if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,39}$/', $code)) { $err[] = __('pcm.skills.err_code'); }
    if ($name === '' || mb_strlen($name) > 150) { $err[] = __('pcm.skills.err_name'); }
    if (!in_array($type, PCM_CONTEXT_TYPES, true)) { $err[] = __('pcm.skills.err_context'); }
    if ($type !== 'task') {
        $opts = pcm_context_options($pdo);
        if ($ref === '' || !isset($opts[$type][$ref])) { $err[] = __('pcm.skills.err_context_ref'); }
    } else {
        $ref = '';
    }
    if ($tgt < 1 || $tgt > PCM_LEVEL_MAX) { $err[] = __('pcm.skills.err_target'); }
    if ($minq < 0 || $minq > 999) { $err[] = __('pcm.skills.err_min'); }
    if ($rec !== '' && (!ctype_digit($rec) || (int)$rec < 1 || (int)$rec > 240)) { $err[] = __('pcm.skills.err_recert'); }
    if (!in_array($enf, ['off', 'warn', 'block'], true)) { $err[] = __('pcm.skills.err_enforcement'); }
    if ($enf === 'block' && !$crit) { $err[] = __('pcm.skills.err_block_needs_critical'); }
    if ($err === []) {
        $dup = $pdo->prepare('SELECT skill_id FROM pcm_skills WHERE code = ? AND skill_id <> ?');
        $dup->execute([$code, $id]);
        if ($dup->fetchColumn()) { $err[] = __('pcm.skills.err_code_taken', ['code' => $code]); }
    }
    if ($err !== []) { return [0, $err]; }

    $row = [$code, $name, $cat !== '' ? $cat : null, trim((string)($in['description'] ?? '')) ?: null, $type, $ref !== '' ? $ref : null,
            $crit, $tgt, $minq, $rec !== '' ? (int)$rec : null, $enf];
    if ($id > 0) {
        $before = $pdo->prepare('SELECT * FROM pcm_skills WHERE skill_id = ?');
        $before->execute([$id]);
        $old = $before->fetch(PDO::FETCH_ASSOC);
        if (!$old) { return [0, [__('pcm.skills.err_missing')]]; }
        $pdo->prepare('UPDATE pcm_skills SET code=?, name=?, category=?, description=?, context_type=?, context_ref=?, critical=?,
                              target_level=?, min_qualified=?, recert_months=?, enforcement=? WHERE skill_id=?')
            ->execute(array_merge($row, [$id]));
        pcm_audit($pdo, $actor, 'pcm.skill.update', 'pcm_skills', (string)$id, $old, ['code' => $code, 'name' => $name, 'enforcement' => $enf, 'critical' => $crit]);
        return [$id, []];
    }
    $pdo->prepare('INSERT INTO pcm_skills (code, name, category, description, context_type, context_ref, critical, target_level,
                          min_qualified, recert_months, enforcement, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute(array_merge($row, [$actor]));
    $newId = (int)$pdo->lastInsertId();
    pcm_audit($pdo, $actor, 'pcm.skill.create', 'pcm_skills', (string)$newId, null, ['code' => $code, 'name' => $name]);
    return [$newId, []];
}

/* ------------------------------------------------------------------ levels */

/** The person's current row for a skill, or a level-0 shape when there is none. */
function pcm_person_skill(PDO $pdo, int $userId, int $skillId): array
{
    $st = $pdo->prepare('SELECT * FROM pcm_person_skills WHERE user_id = ? AND skill_id = ?');
    $st->execute([$userId, $skillId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: ['user_id' => $userId, 'skill_id' => $skillId, 'level' => 0, 'requested_level' => null];
}

/**
 * May $actor set $userId's level on $skill to $to? Returns null when allowed, or the reason it is not.
 *
 *  - nobody validates their own level (a request is the way for oneself);
 *  - pcm.skills.assess may set any level 0-4;
 *  - a trainer on THAT skill (level 4) may set 0-3: they qualify people, they do not appoint trainers;
 *  - anyone else may not.
 * $actorPerms: the actor's resolved permissions (wcc_get_permissions), so this does not read a session.
 */
function pcm_assess_rule(PDO $pdo, int $actor, array $actorPerms, int $userId, int $skillId, int $to): ?string
{
    if ($to < 0 || $to > PCM_LEVEL_MAX) { return __('pcm.assess.err_level'); }
    if ($actor === $userId) { return __('pcm.assess.err_self'); }
    if (!empty($actorPerms['pcm.skills.assess'])) { return null; }
    $own = pcm_person_skill($pdo, $actor, $skillId);
    if ((int)$own['level'] === PCM_LEVEL_MAX) {
        return $to <= PCM_LEVEL_MAX - 1 ? null : __('pcm.assess.err_trainer_cap');
    }
    return __('pcm.assess.err_not_assessor');
}

/** Resolved permissions of any user, for rules that are asked about someone other than the session. */
function pcm_perms_of(PDO $pdo, int $userId): array
{
    $st = $pdo->prepare('SELECT role_level, permissions_json FROM users WHERE user_id = ?');
    $st->execute([$userId]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ? wcc_get_permissions((int)$u['role_level'], $u['permissions_json']) : [];
}

/**
 * Active people holding a permission, with what a notice to them needs: [user_id => ['locale', 'workshop_id']].
 * Resolved through wcc_get_permissions() - role defaults plus overrides - like every other permission check.
 * @return array<int, array{locale:string, workshop_id:?int}>
 */
function pcm_holders_of(PDO $pdo, string $permission): array
{
    $out = [];
    foreach ($pdo->query("SELECT user_id, role_level, permissions_json, locale, workshop_id FROM users WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        if (!empty(wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] ?? null)[$permission])) {
            $out[(int)$u['user_id']] = ['locale' => (string)($u['locale'] ?? ''), 'workshop_id' => $u['workshop_id'] === null ? null : (int)$u['workshop_id']];
        }
    }
    return $out;
}

/* pcm_notify_each() is gone (OP-66/72, 2026-10-23): People & Competence bells go through inc/notify_events.php,
   stored as a text key and shown in each reader's language. */

/**
 * Validate a level. Clears any pending request; sets valid_until from the skill's recert_months.
 * @return array{ok:bool, error?:string, from?:int, to?:int}
 */
function pcm_assess(PDO $pdo, int $actor, int $userId, int $skillId, int $to, ?string $note = null): array
{
    $skill = $pdo->prepare('SELECT * FROM pcm_skills WHERE skill_id = ? AND active = 1');
    $skill->execute([$skillId]);
    $s = $skill->fetch(PDO::FETCH_ASSOC);
    if (!$s) { return ['ok' => false, 'error' => __('pcm.skills.err_missing')]; }
    $who = $pdo->prepare("SELECT status FROM users WHERE user_id = ?");
    $who->execute([$userId]);
    if ($who->fetchColumn() !== 'active') { return ['ok' => false, 'error' => __('pcm.assess.err_person')]; }
    $why = pcm_assess_rule($pdo, $actor, pcm_perms_of($pdo, $actor), $userId, $skillId, $to);
    if ($why !== null) { return ['ok' => false, 'error' => $why]; }

    $note = $note !== null ? mb_substr(trim($note), 0, 255) : null;
    $pdo->beginTransaction();
    try {
        $cur = $pdo->prepare('SELECT level, requested_level FROM pcm_person_skills WHERE user_id = ? AND skill_id = ? FOR UPDATE');
        $cur->execute([$userId, $skillId]);
        $row = $cur->fetch(PDO::FETCH_ASSOC);
        $from = $row ? (int)$row['level'] : 0;
        $validUntil = ($to > 0 && $s['recert_months'] !== null)
            ? date('Y-m-d', strtotime('+' . (int)$s['recert_months'] . ' months')) : null;
        $pdo->prepare('INSERT INTO pcm_person_skills (user_id, skill_id, level, requested_level, requested_at, assessed_by, assessed_at, valid_until, note)
                       VALUES (?, ?, ?, NULL, NULL, ?, NOW(), ?, ?)
                       ON DUPLICATE KEY UPDATE level = VALUES(level), requested_level = NULL, requested_at = NULL,
                                               assessed_by = VALUES(assessed_by), assessed_at = NOW(),
                                               valid_until = VALUES(valid_until), note = VALUES(note)')
            ->execute([$userId, $skillId, $to, $actor, $validUntil, $note]);
        $kind = ($row && $row['requested_level'] !== null) ? 'approve' : 'assess';
        $pdo->prepare('INSERT INTO pcm_skill_events (user_id, skill_id, kind, from_level, to_level, actor_user_id, reason) VALUES (?,?,?,?,?,?,?)')
            ->execute([$userId, $skillId, $kind, $from, $to, $actor, $note]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[PCM] assess: ' . $e->getMessage());
        return ['ok' => false, 'error' => __('pcm.assess.err_save')];
    }
    pcm_audit($pdo, $actor, 'pcm.skill.assess', 'pcm_person_skills', $userId . ':' . $skillId, ['level' => $from], ['level' => $to], $note);
    return ['ok' => true, 'from' => $from, 'to' => $to];
}

/** A person asks to be assessed at $level on a skill (their own record only). */
function pcm_request_level(PDO $pdo, int $userId, int $skillId, int $level, ?string $note = null): array
{
    if ($level < 1 || $level > PCM_LEVEL_MAX) { return ['ok' => false, 'error' => __('pcm.assess.err_level')]; }
    $skill = $pdo->prepare('SELECT 1 FROM pcm_skills WHERE skill_id = ? AND active = 1');
    $skill->execute([$skillId]);
    if (!$skill->fetchColumn()) { return ['ok' => false, 'error' => __('pcm.skills.err_missing')]; }
    $cur = pcm_person_skill($pdo, $userId, $skillId);
    if ($level <= (int)$cur['level']) { return ['ok' => false, 'error' => __('pcm.assess.err_not_higher')]; }
    $note = $note !== null ? mb_substr(trim($note), 0, 255) : null;
    $pdo->prepare('INSERT INTO pcm_person_skills (user_id, skill_id, level, requested_level, requested_at, note) VALUES (?, ?, 0, ?, NOW(), ?)
                   ON DUPLICATE KEY UPDATE requested_level = VALUES(requested_level), requested_at = NOW(), note = VALUES(note)')
        ->execute([$userId, $skillId, $level, $note]);
    $pdo->prepare("INSERT INTO pcm_skill_events (user_id, skill_id, kind, from_level, to_level, actor_user_id, reason) VALUES (?,?, 'request', ?, ?, ?, ?)")
        ->execute([$userId, $skillId, (int)$cur['level'], $level, $userId, $note]);
    return ['ok' => true];
}

/** An assessor turns a request down (the level stays as it was). */
function pcm_reject_request(PDO $pdo, int $actor, int $userId, int $skillId, ?string $reason = null): array
{
    $cur = pcm_person_skill($pdo, $userId, $skillId);
    if ($cur['requested_level'] === null) { return ['ok' => false, 'error' => __('pcm.assess.err_no_request')]; }
    $why = pcm_assess_rule($pdo, $actor, pcm_perms_of($pdo, $actor), $userId, $skillId, (int)$cur['requested_level']);
    if ($why !== null) { return ['ok' => false, 'error' => $why]; }
    $pdo->prepare('UPDATE pcm_person_skills SET requested_level = NULL, requested_at = NULL WHERE user_id = ? AND skill_id = ?')
        ->execute([$userId, $skillId]);
    $pdo->prepare("INSERT INTO pcm_skill_events (user_id, skill_id, kind, from_level, to_level, actor_user_id, reason) VALUES (?,?, 'reject', ?, ?, ?, ?)")
        ->execute([$userId, $skillId, (int)$cur['level'], (int)$cur['requested_level'], $actor, $reason !== null ? mb_substr(trim($reason), 0, 255) : null]);
    return ['ok' => true];
}

/* ------------------------------------------------------------------ coverage */

/**
 * Why a person is not qualified on a skill today: ['level' => [have, need]], ['lapsed' => date], ['creds' => [type ids]]
 * - [] when they are. THE rule: coverage, the responsibility matrix and the qualification checks (inc/pcm_gate.php)
 * all ask it, so they cannot disagree. $heldTypes: [type_id => true] of credentials active and valid today.
 */
function pcm_skill_unmet(array $skill, int $level, ?string $validUntil, array $prereqTypes, array $heldTypes, string $today): array
{
    $why = [];
    if ($level < (int)$skill['target_level']) { $why['level'] = [$level, (int)$skill['target_level']]; }
    if ($validUntil !== null && $validUntil < $today) { $why['lapsed'] = $validUntil; }
    $lacks = array_values(array_filter($prereqTypes, static fn($t) => !isset($heldTypes[(int)$t])));
    if ($lacks !== []) { $why['creds'] = $lacks; }
    return $why;
}

/**
 * Per active skill: who is qualified (level >= target, not lapsed, every prerequisite credential held and
 * valid), and whether that is enough. missing: people at the level who lack a credential, with the type ids.
 * $onShift: optional user_id list (people scheduled on a shift) - coverage then counts only them.
 * @return array<int, array{skill:array, qualified:list<int>, trainers:list<int>, missing:array<int,list<int>>, count:int, gap:int, spof:bool}>
 */
function pcm_coverage(PDO $pdo, ?array $onShift = null): array
{
    $skills = pcm_skills($pdo);
    $out = [];
    foreach ($skills as $id => $s) {
        $out[$id] = ['skill' => $s, 'qualified' => [], 'trainers' => [], 'count' => 0, 'gap' => 0, 'spof' => false];
    }
    if ($skills === []) { return $out; }
    $rows = $pdo->query("SELECT ps.user_id, ps.skill_id, ps.level, ps.valid_until
                           FROM pcm_person_skills ps JOIN users u ON u.user_id = ps.user_id AND u.status = 'active'
                          WHERE ps.level > 0")->fetchAll(PDO::FETCH_ASSOC);
    $today = date('Y-m-d');
    $shiftSet = $onShift === null ? null : array_flip(array_map('intval', $onShift));
    /* a skill that needs a credential (pcm_skill_prereqs) counts only for people holding every one of them,
       valid today - a level without the licence is not someone who may do the work */
    $prereq = [];
    foreach ($pdo->query('SELECT p.skill_id, p.type_id FROM pcm_skill_prereqs p JOIN pcm_credential_types t ON t.type_id = p.type_id AND t.active = 1')->fetchAll(PDO::FETCH_NUM) as [$ps, $pt]) {
        $prereq[(int)$ps][] = (int)$pt;
    }
    $holds = [];
    if ($prereq !== []) {
        $hc = $pdo->prepare("SELECT DISTINCT user_id, type_id FROM pcm_credentials WHERE status = 'active' AND (expires_on IS NULL OR expires_on >= ?)");
        $hc->execute([$today]);
        foreach ($hc->fetchAll(PDO::FETCH_NUM) as [$hu, $ht]) { $holds[(int)$hu][(int)$ht] = true; }
    }
    foreach ($out as $sid => &$c0) { $c0['missing'] = []; }
    unset($c0);
    foreach ($rows as $r) {
        $sid = (int)$r['skill_id'];
        if (!isset($out[$sid])) { continue; }
        if ($shiftSet !== null && !isset($shiftSet[(int)$r['user_id']])) { continue; }
        $why = pcm_skill_unmet($out[$sid]['skill'], (int)$r['level'], $r['valid_until'], $prereq[$sid] ?? [], $holds[(int)$r['user_id']] ?? [], $today);
        if (isset($why['lapsed'])) { continue; }   /* lapsed: not qualified today */
        if (isset($why['creds'])) {
            if (!isset($why['level'])) { $out[$sid]['missing'][(int)$r['user_id']] = $why['creds']; }
            continue;
        }
        if (!isset($why['level'])) { $out[$sid]['qualified'][] = (int)$r['user_id']; }
        if ((int)$r['level'] === PCM_LEVEL_MAX) { $out[$sid]['trainers'][] = (int)$r['user_id']; }
    }
    foreach ($out as $sid => &$c) {
        $c['count'] = count($c['qualified']);
        $c['gap']   = max(0, (int)$c['skill']['min_qualified'] - $c['count']);
        $c['spof']  = $c['count'] === 1;
    }
    unset($c);
    return $out;
}

/* ------------------------------------------------------------------ rendering */

/**
 * The level as the shop-floor matrix draws it: a circle filled a quarter per level (ILUO), with the
 * number beside it so it reads without colour. $requested adds a dot (a request is waiting); $lapsed
 * strikes it (the recertification date has passed - not qualified today).
 */
function pcm_level_glyph(int $level, bool $requested = false, bool $lapsed = false): string
{
    $level = max(0, min(PCM_LEVEL_MAX, $level));
    $fill = [
        1 => '<path d="M8 8 L8 1 A7 7 0 0 1 15 8 Z"/>',
        2 => '<path d="M8 8 L8 1 A7 7 0 0 1 8 15 Z"/>',
        3 => '<path d="M8 8 L8 1 A7 7 0 1 1 1 8 Z"/>',
        4 => '<circle cx="8" cy="8" r="7"/>',
    ][$level] ?? '';
    $label = pcm_level_name($level) . ($lapsed ? ' — ' . __('pcm.matrix.lapsed') : '') . ($requested ? ' — ' . __('pcm.matrix.requested') : '');
    return '<span class="pcm-lvl pcm-lvl-' . $level . ($lapsed ? ' is-lapsed' : '') . ($requested ? ' is-requested' : '') . '" title="'
         . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"><svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true">'
         . '<circle cx="8" cy="8" r="7" class="pcm-lvl-ring"/><g class="pcm-lvl-fill">' . $fill . '</g></svg>'
         . '<span class="pcm-lvl-n">' . $level . '</span><span class="sr-only">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span></span>';
}
