<?php
/**
 * inc/pcm_experience.php - the proficiency ladder: hours of real work, per person and per skill.
 *
 * WHAT COUNTS. migrations/0048_pcm_experience.sql lists the eight defects of the first ladder; each rule
 * here answers one of them.
 *   - A ticket action on a CLOSED ticket - the population every KPI uses, so VOIDED and open tickets earn
 *     nothing - credited to the account that wrote it (ticket_actions.tech_user_id), never to a name.
 *   - A COMPLETED, undeleted work order, credited to completed_by, from started_at to completed_date.
 *   - Each in the KPI engine's labour (wcc_kpi_action_labour): working minutes through the plant calendar
 *     on the KPI interval rule. On-hold gaps and overnight parking earn nothing, and a technician's ladder
 *     minutes are their workload card on the statistics page.
 *   - Stated durations (Quick Resolve, duration_source = 'estimated'; work-order times typed at completion,
 *     time_source = 'entered') are kept apart as "estimated" and never climb the ladder.
 *   - Reversed and unusable intervals are COUNTED AND REPORTED - never clamped, never subtracted.
 *   - No other filter. The companion's old demo marker (fault_type COMPANION_DEMO_SEED) is NOT special-cased:
 *     nothing writes it any more (not even the Docker demo seed), the KPI engine never excluded it, and
 *     excluding it here was measured to make a workload card and the ladder disagree by exactly those rows.
 *
 * WHICH SKILL. An interval earns for every active skill whose context it falls in: the equipment itself,
 * its category, its line, its workshop, or - for a work order raised from a PM plan - a PM action on that
 * plan's checklist. Matched by id; a category is a name on equipment, so it is compared trimmed and
 * case-insensitively. Free-task and PPCL-process skills have no labour source yet and earn nothing
 * automatically. Every interval earns CAREER time (skill_id 0) once; career time that no skill covers is
 * shown as "unmapped" instead of vanishing.
 *
 * WHAT A TIER DOES. Nothing to the validated matrix level - only an assessor sets that (inc/pcm_skills.php).
 * Reaching a tier that suggests a level above the validated one raises "ready for assessment", once, to
 * the skill's assessors.
 *
 * STORAGE. pcm_experience. Refreshed for the people involved when a ticket closes or a work order
 * completes, rebuilt in full by scripts/pcm_rebuild_ladder.php (run by hand, or scheduled nightly by the site: WCC ships
 * no scheduled jobs) and for one person whenever their ladder page is opened. All are pcm_experience_refresh(), so an
 * incremental and a full run cannot disagree - _audit/verify_pcm_experience.php checks that they don't.
 */

require_once __DIR__ . '/kpi.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pcm_skills.php';   /* pcm_audit(), pcm_level_name() */

const PCM_LADDER_TIERS         = ['novice', 'advanced', 'competent', 'proficient', 'expert', 'master'];
const PCM_LADDER_DEFAULT_HOURS = [10, 20, 40, 100, 200];   // hours to reach advanced .. master
const PCM_LADDER_SUGGESTS      = [0, 1, 2, 2, 3, 3];       // the matrix level a tier suggests; never 4 - a trainer is appointed, not earned
const PCM_LADDER_RECENT_DAYS   = 365;
const PCM_LADDER_SETTING       = 'pcm.ladder.thresholds';
const PCM_LADDER_REBUILD_KEY   = 'pcm.ladder.last_rebuild';   // what the last full rebuild found: counts of bad and unattributed rows
const PCM_LADDER_ICONS         = ['🌱', '🥉', '🥈', '🥇', '💎', '👑'];
const PCM_LADDER_COLORS        = ['#94a3b8', '#f97316', '#10b981', '#3b82f6', '#a855f7', '#eab308'];   // the companion app's; pages use the pcm-tier-N classes

/** Five strictly ascending whole hours (1 - 100000), from a JSON string or an array; null when not that. */
function pcm_ladder_parse_hours($raw): ?array
{
    if (is_string($raw)) { $raw = json_decode($raw, true); }
    if (!is_array($raw) || count($raw) !== count(PCM_LADDER_TIERS) - 1) { return null; }
    $out = [];
    $prev = 0;
    foreach (array_values($raw) as $h) {
        if (is_string($h)) {
            $h = trim($h);
            if (!ctype_digit($h)) { return null; }
            $h = (int)$h;
        }
        if (!is_int($h) || $h <= $prev || $h > 100000) { return null; }
        $out[] = $h;
        $prev = $h;
    }
    return $out;
}

/** The tier thresholds in hours: the site's setting, else the defaults. A stored value that is not valid is logged. */
function pcm_ladder_hours(PDO $pdo): array
{
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([PCM_LADDER_SETTING]);
        $v = $st->fetchColumn();
        if ($v !== false && $v !== null) {
            $p = pcm_ladder_parse_hours((string)$v);
            if ($p !== null) { return $p; }
            error_log('[WCC pcm_experience] ' . PCM_LADDER_SETTING . ' is not five ascending hours; the defaults are used');
        }
    } catch (Throwable $e) {
        error_log('[WCC pcm_experience] could not read ' . PCM_LADDER_SETTING . ': ' . $e->getMessage());
    }
    return PCM_LADDER_DEFAULT_HOURS;
}

/** Store new thresholds. Returns null on success, else the reason. */
function pcm_ladder_save_hours(PDO $pdo, $raw, int $actor): ?string
{
    $p = pcm_ladder_parse_hours($raw);
    if ($p === null) { return __('pcm.ladder.err_thresholds'); }
    $before = pcm_ladder_hours($pdo);
    $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'PCM\', ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute([PCM_LADDER_SETTING, json_encode($p)]);
    pcm_audit($pdo, $actor, 'pcm.ladder.thresholds', 'app_settings', PCM_LADDER_SETTING, $before, $p);
    return null;
}

/** Tier 0 - 5 for a number of minutes. */
function pcm_ladder_tier(int $minutes, array $hours): int
{
    $t = 0;
    foreach (array_values($hours) as $i => $h) {
        if ($minutes >= $h * 60) { $t = $i + 1; }
    }
    return $t;
}

/**
 * Everything a renderer needs about one figure: the tier, its key, the level it suggests, the minutes
 * needed for the next tier (null at the top) and the progress towards it in whole percent.
 * @return array{tier:int,key:string,suggests:int,minutes:int,next_minutes:?int,pct:int}
 */
function pcm_ladder_standing(int $minutes, array $hours): array
{
    $hours = array_values($hours);
    $tier = pcm_ladder_tier($minutes, $hours);
    $from = $tier > 0 ? $hours[$tier - 1] * 60 : 0;
    $next = isset($hours[$tier]) ? $hours[$tier] * 60 : null;
    $pct  = $next === null ? 100 : (int)floor(($minutes - $from) * 100 / max(1, $next - $from));
    return ['tier' => $tier, 'key' => PCM_LADDER_TIERS[$tier], 'suggests' => PCM_LADDER_SUGGESTS[$tier],
            'minutes' => $minutes, 'next_minutes' => $next, 'pct' => max(0, min(100, $pct))];
}

/** A tier's name and what it means, in the reader's language. */
function pcm_ladder_tier_name(int $tier): string
{
    return __('pcm.ladder.tier.' . PCM_LADDER_TIERS[max(0, min(5, $tier))]);
}

function pcm_ladder_tier_blurb(int $tier): string
{
    return __('pcm.ladder.blurb.' . PCM_LADDER_TIERS[max(0, min(5, $tier))]);
}

/** The tier as a badge: icon and name, coloured by class (pcm.css) - no inline style. */
function pcm_ladder_badge(int $tier): string
{
    $tier = max(0, min(5, $tier));
    return '<span class="pcm-tier pcm-tier-' . $tier . '"><span aria-hidden="true">' . PCM_LADDER_ICONS[$tier] . '</span> '
         . htmlspecialchars(pcm_ladder_tier_name($tier), ENT_QUOTES, 'UTF-8') . '</span>';
}

/** A progress bar towards the next tier, drawn with a <meter> so it needs no inline width. */
function pcm_ladder_meter(array $standing): string
{
    if ($standing['next_minutes'] === null) { return '<span class="pcm-tier-top">' . __e('pcm.ladder.top') . '</span>'; }
    $left = $standing['next_minutes'] - $standing['minutes'];
    $label = __('pcm.ladder.to_next', ['hours' => pcm_ladder_hm($left), 'tier' => pcm_ladder_tier_name($standing['tier'] + 1)]);
    return '<meter class="pcm-meter" min="0" max="100" value="' . (int)$standing['pct'] . '" title="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '">'
         . (int)$standing['pct'] . '%</meter> <span class="pcm-meter-label">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

/** "12 h 05 min" - minutes as hours, for the ladder, in the reader's language (pcm.ladder.hm). */
function pcm_ladder_hm(int $minutes): string
{
    $minutes = max(0, $minutes);
    return __('pcm.ladder.hm', ['h' => intdiv($minutes, 60), 'mm' => sprintf('%02d', $minutes % 60)]);
}

/** One placeholder list for an id list, or '' for "everyone". */
function pcm_experience_scope(?array $userIds): array
{
    if ($userIds === null) { return [null, []]; }
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($v) => $v > 0)));
    return [$ids === [] ? '' : implode(',', array_fill(0, count($ids), '?')), $ids];
}

/**
 * Every countable interval for the given people (null = everyone), with what it was spent on.
 *
 * @return array{items:list<array>, reversed:int, unusable:int, unattributed:int}
 *   reversed     - intervals whose end is before their start (bad data: reported, earns nothing)
 *   unusable     - empty, zero-date or unparseable intervals, and completed work orders with no start
 *   unattributed - actions on closed tickets that carry no account (pre-0048 rows the backfill could not
 *                  match): they count toward nobody until their name is fixed
 */
function pcm_experience_items(PDO $pdo, ShiftCalendar $cal, ?array $userIds = null): array
{
    [$in, $ids] = pcm_experience_scope($userIds);
    $out = ['items' => [], 'reversed' => 0, 'unusable' => 0, 'unattributed' => 0];
    if ($in === '') { return $out; }
    $only = $in === null ? '' : " AND %s IN ($in)";

    $st = $pdo->prepare("SELECT a.tech_user_id AS user_id, a.ticket_id, a.action_start, a.action_end, a.duration_source,
                                a.root_cause, a.action_taken, e.equip_id, e.category, e.line_id, e.workshop_id
                           FROM ticket_actions a
                           JOIN active_tickets t ON t.ticket_id = a.ticket_id
                      LEFT JOIN equipment e ON e.equip_id = t.equip_id
                          WHERE a.tech_user_id IS NOT NULL AND t.status = 'CLOSED'" . sprintf($only, 'a.tech_user_id'));
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $min = wcc_kpi_action_labour($a, $cal);
        if ($min === null) {
            if (wcc_kpi_action_is_reversed($a)) { $out['reversed']++; } else { $out['unusable']++; }
            continue;
        }
        $out['items'][] = [
            'user_id'   => (int)$a['user_id'],
            'source'    => 'ticket',
            'ref'       => (string)$a['ticket_id'],
            'minutes'   => $min,
            'estimated' => ($a['duration_source'] ?? 'measured') === 'estimated',
            'marker'    => wcc_kpi_is_hold_marker($a),
            'end'       => (int)strtotime((string)$a['action_end']),
            'equip_id'  => $a['equip_id'] === null ? null : (int)$a['equip_id'],
            'category'  => (string)($a['category'] ?? ''),
            'line_id'   => $a['line_id'] === null ? null : (int)$a['line_id'],
            'workshop_id' => $a['workshop_id'] === null ? null : (int)$a['workshop_id'],
            'pm_actions'  => [],
        ];
    }

    if ($in === null) {
        $out['unattributed'] = (int)$pdo->query("SELECT COUNT(*) FROM ticket_actions a JOIN active_tickets t ON t.ticket_id = a.ticket_id
                                                  WHERE a.tech_user_id IS NULL AND t.status = 'CLOSED'")->fetchColumn();
    }

    /* PM actions on each plan's checklist, for work orders raised from a plan */
    $planActions = [];
    $orderActions = [];
    try {
        /* OP-106: the lower levels an order also does */
        foreach ($pdo->query('SELECT l.wo_id, i.action_id FROM work_order_levels l
                                JOIN pm_checklist_items i ON i.checklist_id = l.checklist_id
                               WHERE l.is_own = 0 AND i.action_id IS NOT NULL')->fetchAll(PDO::FETCH_NUM) as [$wid, $aid]) {
            $orderActions[(int)$wid][(int)$aid] = true;
        }
        foreach ($pdo->query('SELECT s.schedule_id, i.action_id FROM pm_schedules s
                                JOIN pm_checklist_items i ON i.checklist_id = s.checklist_id
                               WHERE i.action_id IS NOT NULL')->fetchAll(PDO::FETCH_NUM) as [$sid, $aid]) {
            $planActions[(int)$sid][(int)$aid] = true;
        }
    } catch (Throwable $e) {
        error_log('[WCC pcm_experience] PM checklist lookup failed: ' . $e->getMessage());
    }

    $st = $pdo->prepare("SELECT w.completed_by AS user_id, w.wo_id, w.started_at, w.completed_date, w.pm_schedule_id, w.time_source,
                                e.equip_id, e.category, e.line_id, e.workshop_id
                           FROM work_orders w
                      LEFT JOIN equipment e ON e.equip_id = w.equipment_id
                          WHERE w.status = 'Completed' AND w.deleted_at IS NULL AND w.completed_by IS NOT NULL
                            /* OP-97 F (David 2026-11-04): a supervisor closing someone else's order earns nobody hours */
                            AND (w.assigned_to IS NULL OR w.assigned_to = w.completed_by)"
                        . sprintf($only, 'w.completed_by'));
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
        $iv = ['action_start' => $w['started_at'], 'action_end' => $w['completed_date']];
        $min = wcc_kpi_action_labour($iv, $cal);
        if ($min === null) {
            if (wcc_kpi_action_is_reversed($iv)) { $out['reversed']++; } else { $out['unusable']++; }
            continue;
        }
        $out['items'][] = [
            'user_id'   => (int)$w['user_id'],
            'source'    => 'wo',
            'ref'       => (string)$w['wo_id'],
            'minutes'   => $min,
            /* times a technician TYPED at completion (work_orders.time_source = 'entered', F022) are stated, not
               measured: kept apart as estimated, like Quick Resolve durations, and never climb the ladder */
            'estimated' => ($w['time_source'] ?? 'measured') === 'entered',
            'marker'    => false,
            'end'       => (int)strtotime((string)$w['completed_date']),
            'equip_id'  => $w['equip_id'] === null ? null : (int)$w['equip_id'],
            'category'  => (string)($w['category'] ?? ''),
            'line_id'   => $w['line_id'] === null ? null : (int)$w['line_id'],
            'workshop_id' => $w['workshop_id'] === null ? null : (int)$w['workshop_id'],
            'pm_actions'  => array_keys(($planActions[(int)($w['pm_schedule_id'] ?? 0)] ?? []) + ($orderActions[(int)$w['wo_id']] ?? [])),
        ];
    }
    return $out;
}

/** Does an interval fall in a skill's context? */
function pcm_experience_matches(array $skill, array $item): bool
{
    $ref = trim((string)($skill['context_ref'] ?? ''));
    if ($ref === '') { return false; }
    switch ((string)$skill['context_type']) {
        case 'equipment':          return $item['equip_id'] !== null && (string)$item['equip_id'] === $ref;
        case 'line':               return $item['line_id'] !== null && (string)$item['line_id'] === $ref;
        case 'workshop':           return $item['workshop_id'] !== null && (string)$item['workshop_id'] === $ref;
        case 'equipment_category': return $item['category'] !== '' && mb_strtolower(trim((string)$item['category'])) === mb_strtolower($ref);
        case 'pm_action':          return ctype_digit($ref) && in_array((int)$ref, $item['pm_actions'], true);
        default:                   return false;   // task, process: no labour source yet
    }
}

/**
 * The ladder rows for the given people (null = everyone): [user_id => [skill_id => row]], skill_id 0 = career.
 * @return array{rows:array<int,array<int,array>>, reversed:int, unusable:int, unattributed:int}
 */
function pcm_experience_compute(PDO $pdo, ?array $userIds = null, ?int $now = null): array
{
    $cal    = wcc_kpi_plant_calendar($pdo)['cal'];
    $got    = pcm_experience_items($pdo, $cal, $userIds);
    $recent = ($now ?? time()) - PCM_LADDER_RECENT_DAYS * 86400;
    $skills = $pdo->query("SELECT skill_id, context_type, context_ref FROM pcm_skills WHERE active = 1")->fetchAll(PDO::FETCH_ASSOC);

    $blank = ['minutes' => 0, 'estimated_minutes' => 0, 'recent_minutes' => 0, 'unmapped_minutes' => 0, 'actions' => 0, 'last_activity' => 0];
    $rows = [];
    $add = static function (array &$r, array $it) use ($recent): void {
        if ($it['estimated']) { $r['estimated_minutes'] += $it['minutes']; }
        else {
            $r['minutes'] += $it['minutes'];
            if ($it['end'] >= $recent) { $r['recent_minutes'] += $it['minutes']; }
        }
        if (!$it['marker']) { $r['actions']++; }          // a hold marker is a note that work paused, not work
        $r['last_activity'] = max($r['last_activity'], $it['end']);
    };
    foreach ($got['items'] as $it) {
        $u = $it['user_id'];
        $rows[$u][0] ??= $blank;
        $add($rows[$u][0], $it);
        $mapped = false;
        foreach ($skills as $s) {
            if (!pcm_experience_matches($s, $it)) { continue; }
            $sid = (int)$s['skill_id'];
            $rows[$u][$sid] ??= $blank;
            $add($rows[$u][$sid], $it);
            $mapped = true;
        }
        if (!$mapped && !$it['estimated']) { $rows[$u][0]['unmapped_minutes'] += $it['minutes']; }
    }
    return ['rows' => $rows, 'reversed' => $got['reversed'], 'unusable' => $got['unusable'], 'unattributed' => $got['unattributed']];
}

/**
 * Write computed rows for the people in scope (null = everyone). notified_level is kept. A stored row the
 * computation no longer produces (a skill switched off, a work order deleted) is zeroed if it remembers a
 * notification - so the same suggestion is not raised twice - and deleted otherwise.
 */
function pcm_experience_store(PDO $pdo, array $rows, ?array $userIds): void
{
    [$in, $ids] = pcm_experience_scope($userIds);
    if ($in === '') { return; }
    $own = $pdo->inTransaction();
    if (!$own) { $pdo->beginTransaction(); }
    try {
        $up = $pdo->prepare('INSERT INTO pcm_experience (user_id, skill_id, minutes, estimated_minutes, recent_minutes, unmapped_minutes, actions, last_activity, computed_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
                             ON DUPLICATE KEY UPDATE minutes = VALUES(minutes), estimated_minutes = VALUES(estimated_minutes),
                                 recent_minutes = VALUES(recent_minutes), unmapped_minutes = VALUES(unmapped_minutes),
                                 actions = VALUES(actions), last_activity = VALUES(last_activity), computed_at = CURRENT_TIMESTAMP');
        $keep = [];
        foreach ($rows as $uid => $bySkill) {
            foreach ($bySkill as $sid => $r) {
                $up->execute([(int)$uid, (int)$sid, $r['minutes'], $r['estimated_minutes'], $r['recent_minutes'], $r['unmapped_minutes'],
                              $r['actions'], $r['last_activity'] > 0 ? date('Y-m-d H:i:s', $r['last_activity']) : null]);
                $keep[(int)$uid . ':' . (int)$sid] = true;
            }
        }
        $sql = 'SELECT user_id, skill_id, notified_level FROM pcm_experience' . ($in === null ? '' : " WHERE user_id IN ($in)");
        $st = $pdo->prepare($sql);
        $st->execute($ids);
        $zero = $pdo->prepare('UPDATE pcm_experience SET minutes = 0, estimated_minutes = 0, recent_minutes = 0, unmapped_minutes = 0, actions = 0,
                                      last_activity = NULL, computed_at = CURRENT_TIMESTAMP WHERE user_id = ? AND skill_id = ?');
        $del  = $pdo->prepare('DELETE FROM pcm_experience WHERE user_id = ? AND skill_id = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($keep[$r['user_id'] . ':' . $r['skill_id']])) { continue; }
            ($r['notified_level'] === null ? $del : $zero)->execute([(int)$r['user_id'], (int)$r['skill_id']]);
        }
        if (!$own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if (!$own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/**
 * Raise "ready for assessment" where real work suggests a level above the validated one: to every holder
 * of pcm.skills.assess and to the skill's trainers (level 4), never to the person themselves, once per
 * suggested level (pcm_experience.notified_level), and not while the person has a request waiting -
 * that request is already in front of the assessors. A lapsed level counts as 0.
 *
 * @return list<array{user_id:int,skill_id:int,suggests:int}> what was raised
 */
function pcm_experience_ready(PDO $pdo, ?array $userIds = null, bool $send = true): array
{
    [$in, $ids] = pcm_experience_scope($userIds);
    if ($in === '') { return []; }
    $hours = pcm_ladder_hours($pdo);
    $st = $pdo->prepare("SELECT e.user_id, e.skill_id, e.minutes, e.notified_level, s.name AS skill_name, s.code,
                                COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS person,
                                ps.level, ps.valid_until, ps.requested_level
                           FROM pcm_experience e
                           JOIN pcm_skills s ON s.skill_id = e.skill_id AND s.active = 1
                           JOIN users u ON u.user_id = e.user_id AND u.status = 'active'
                      LEFT JOIN pcm_person_skills ps ON ps.user_id = e.user_id AND ps.skill_id = e.skill_id
                          WHERE e.skill_id > 0" . ($in === null ? '' : " AND e.user_id IN ($in)"));
    $st->execute($ids);
    $today = date('Y-m-d');
    $raised = [];
    $assessors = null;   // holders of pcm.skills.assess, looked up once and only if something is raised
    $mark = $pdo->prepare('UPDATE pcm_experience SET notified_level = ? WHERE user_id = ? AND skill_id = ?');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $suggests = PCM_LADDER_SUGGESTS[pcm_ladder_tier((int)$r['minutes'], $hours)];
        if (pcm_ladder_status((int)$r['minutes'], $r, $hours, $today) !== 'ready' || $suggests <= (int)($r['notified_level'] ?? 0)) { continue; }
        $uid = (int)$r['user_id'];
        $sid = (int)$r['skill_id'];
        if ($send) {
            /* to every assessor and the skill's trainers (level 4, not lapsed), never the person themselves - the default of
               the registry's pcm.ready event (OP-66), each in their own language (OP-72) */
            $tr = $pdo->prepare('SELECT user_id FROM pcm_person_skills WHERE skill_id = ? AND level = 4 AND (valid_until IS NULL OR valid_until >= ?)');
            $tr->execute([$sid, $today]);
            $trainers = array_map('intval', $tr->fetchAll(PDO::FETCH_COLUMN));
            $min = max(0, (int)$r['minutes']);
            require_once __DIR__ . '/notify_events.php';
            wcc_notify_event_send($pdo, 'pcm.ready', ['subject' => [$uid], 'skill_trainers' => $trainers], 0, 'pcm.ladder.ready_notice',
                ['person' => (string)$r['person'], 'skill' => (string)$r['skill_name'],
                 'level' => ['t' => 'pcm.level.' . max(0, min(PCM_LEVEL_MAX, $suggests))],
                 'hours' => ['t' => 'pcm.ladder.hm', 'v' => ['h' => intdiv($min, 60), 'mm' => sprintf('%02d', $min % 60)]]],
                '/_pcm/matrix.php?q=' . rawurlencode((string)$r['person']), 'info', [$uid]);
        }
        $mark->execute([$suggests, $uid, $sid]);
        $raised[] = ['user_id' => $uid, 'skill_id' => $sid, 'suggests' => $suggests];
    }
    return $raised;
}

/**
 * Where real work stands against the validated level, for one person and skill - the one rule the notices,
 * the ladder page and the matrix share:
 *   'request' - the person has asked to be assessed; that request is already in front of the assessors
 *   'ready'   - the hours suggest a level above the validated one (a lapsed level counts as 0)
 *   ''        - nothing to do
 * $ps: the pcm_person_skills row (level, valid_until, requested_level), or null / a row of nulls when none.
 */
function pcm_ladder_status(int $minutes, ?array $ps, array $hours, ?string $today = null): string
{
    if ($ps !== null && ($ps['requested_level'] ?? null) !== null) { return 'request'; }
    $today ??= date('Y-m-d');
    $lapsed = $ps !== null && ($ps['valid_until'] ?? null) !== null && (string)$ps['valid_until'] < $today;
    $validated = ($ps === null || ($ps['level'] ?? null) === null || $lapsed) ? 0 : (int)$ps['level'];
    return PCM_LADDER_SUGGESTS[pcm_ladder_tier($minutes, $hours)] > $validated ? 'ready' : '';
}

/** The level name a notification quotes - pcm_level_name() when inc/pcm_skills.php is loaded. */
function pcm_ladder_level_label(int $level): string
{
    return pcm_level_name($level);
}

/**
 * Recompute, store and check readiness for the given people (null = everyone).
 * @return array{people:int, rows:int, reversed:int, unusable:int, unattributed:int, raised:int}
 */
function pcm_experience_refresh(PDO $pdo, ?array $userIds = null, bool $notify = true, ?int $now = null): array
{
    $c = pcm_experience_compute($pdo, $userIds, $now);
    pcm_experience_store($pdo, $c['rows'], $userIds);
    $raised = $notify ? pcm_experience_ready($pdo, $userIds) : [];
    $n = 0;
    foreach ($c['rows'] as $bySkill) { $n += count($bySkill); }
    $sum = ['people' => count($c['rows']), 'rows' => $n, 'reversed' => $c['reversed'], 'unusable' => $c['unusable'],
            'unattributed' => $c['unattributed'], 'raised' => count($raised)];
    if ($userIds === null) {   /* a full rebuild is the only run that sees every bad row: the ladder page shows its counts */
        $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'PCM\', ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([PCM_LADDER_REBUILD_KEY, json_encode($sum + ['at' => date('Y-m-d H:i:s')])]);
    }
    return $sum;
}

/** What the last full rebuild found, or null when none has run. */
function pcm_experience_last_rebuild(PDO $pdo): ?array
{
    $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
    $st->execute([PCM_LADDER_REBUILD_KEY]);
    $v = json_decode((string)$st->fetchColumn(), true);
    return is_array($v) ? $v : null;
}

/**
 * Hook: a ticket was closed. Refreshes everyone who logged an action on it. Never throws - the ticket is
 * closed and stays closed whatever happens here; a failure is logged, and the next refresh of that person (their ladder
 * page, or scripts/pcm_rebuild_ladder.php) repairs it.
 */
function pcm_experience_after_ticket(PDO $pdo, string $ticketId): void
{
    try {
        $st = $pdo->prepare('SELECT DISTINCT tech_user_id FROM ticket_actions WHERE ticket_id = ? AND tech_user_id IS NOT NULL');
        $st->execute([$ticketId]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) { pcm_experience_refresh($pdo, $ids); }
    } catch (Throwable $e) {
        error_log('[WCC pcm_experience] refresh after ticket ' . $ticketId . ' failed: ' . $e->getMessage());
    }
}

/** Hook: a work order was completed. Same contract as pcm_experience_after_ticket(). */
function pcm_experience_after_work_order(PDO $pdo, int $woId): void
{
    try {
        $st = $pdo->prepare('SELECT completed_by FROM work_orders WHERE wo_id = ?');
        $st->execute([$woId]);
        $uid = (int)$st->fetchColumn();
        if ($uid > 0) { pcm_experience_refresh($pdo, [$uid]); }
    } catch (Throwable $e) {
        error_log('[WCC pcm_experience] refresh after work order ' . $woId . ' failed: ' . $e->getMessage());
    }
}

/** A person's stored rows, keyed by skill_id (0 = career). */
function pcm_experience_of(PDO $pdo, int $userId): array
{
    $st = $pdo->prepare('SELECT * FROM pcm_experience WHERE user_id = ?');
    $st->execute([$userId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[(int)$r['skill_id']] = $r; }
    return $out;
}
