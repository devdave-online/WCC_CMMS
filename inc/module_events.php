<?php
/**
 * PPR and PPCL event history: the module's slice of the shared audit_log (module = 'ppr' | 'ppcl', created_at on
 * the database clock), newest first, filtered by person, date range, action and text, paginated. One query and
 * one renderer for the two rebuilt pages _ppr/events.php and _ppcl/events.php (2026-10-13), replacing the
 * studios' "Events" / "Event history" views (the PPR one showed the last 100 rows, the PPCL one only under a
 * module login, never under single sign-on).
 *
 * Who did it is shown by name: the row's display_name, else the account's full name (actor_ref is the user id
 * for a person, the key id for an API key), else the stored username. Details (meta_json, old/new values) are
 * shown as escaped, indented text inside a disclosure - never as markup.
 *
 * Pure functions: the query returns rows, the renderer returns HTML; nothing here echoes or exits.
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pagination.php';

/**
 * The filters from the query string, validated.
 *
 * @return array{user:string,from:string,to:string,action:string}
 */
function wcc_module_events_filters(): array
{
    $date = static function (string $k): string {
        $v = trim((string)($_GET[$k] ?? ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false ? $v : '';
    };
    $user = trim((string)($_GET['user'] ?? ''));
    $action = trim((string)($_GET['action'] ?? ''));
    return [
        'user' => mb_substr($user, 0, 80),
        'from' => $date('from'),
        'to' => $date('to'),
        'action' => preg_match('/^[A-Za-z0-9_.:\-]{1,100}$/', $action) ? $action : '',
    ];
}

/**
 * One page of events and the total that match.
 *
 * @param array{user:string,from:string,to:string,action:string} $f
 * @param array{page:int,per:int,offset:int,q:string,all:bool} $pg
 * @return array{0:list<array<string,mixed>>,1:int}
 */
function wcc_module_events_query(PDO $pdo, string $module, array $f, array $pg): array
{
    $where = ['a.module = ?'];
    $args = [$module];
    if ($f['user'] !== '') { $where[] = 'a.username = ?'; $args[] = $f['user']; }
    if ($f['action'] !== '') { $where[] = 'a.action = ?'; $args[] = $f['action']; }
    if ($f['from'] !== '') { $where[] = 'a.created_at >= ?'; $args[] = $f['from'] . ' 00:00:00'; }
    if ($f['to'] !== '') { $where[] = 'a.created_at < ?'; $args[] = date('Y-m-d', (int)strtotime($f['to'] . ' +1 day')) . ' 00:00:00'; }
    if ($pg['q'] !== '') {
        $like = '%' . addcslashes($pg['q'], '%_\\') . '%';
        $where[] = '(a.summary LIKE ? OR a.entity_label LIKE ? OR a.entity_id LIKE ? OR a.action LIKE ? OR a.display_name LIKE ?)';
        array_push($args, $like, $like, $like, $like, $like);
    }
    $w = ' WHERE ' . implode(' AND ', $where);
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM audit_log a' . $w);
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();
    $st = $pdo->prepare('SELECT a.log_id, a.created_at, a.actor_ref, a.username, a.display_name, a.action, a.entity_type, a.entity_id,
                                a.entity_label, a.path_label, a.field_name, a.old_value, a.new_value, a.summary, a.meta_json
                           FROM audit_log a' . $w . ' ORDER BY a.created_at DESC, a.log_id DESC' . wcc_limit_clause($pg));
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    /* names for rows that carry only a user id */
    $ids = [];
    foreach ($rows as $r) {
        if (trim((string)($r['display_name'] ?? '')) === '' && ctype_digit((string)($r['actor_ref'] ?? ''))) { $ids[] = (string)$r['actor_ref']; }
    }
    $names = [];
    if ($ids !== []) {
        $ids = array_values(array_unique($ids));
        $ns = $pdo->prepare('SELECT user_id, COALESCE(NULLIF(full_name, \'\'), username) FROM users WHERE user_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $ns->execute($ids);
        foreach ($ns->fetchAll(PDO::FETCH_NUM) as [$id, $n]) { $names[(string)$id] = (string)$n; }
    }
    foreach ($rows as &$r) {
        $dn = trim((string)($r['display_name'] ?? ''));
        $r['actor_name'] = $dn !== '' ? $dn : ($names[(string)($r['actor_ref'] ?? '')] ?? (string)($r['username'] ?? ''));
    }
    unset($r);
    return [$rows, $total];
}

/**
 * The people and actions that occur in the module's trail, for the filter selects.
 *
 * @return array{users:array<string,string>,actions:list<string>}
 */
function wcc_module_events_options(PDO $pdo, string $module): array
{
    $users = [];
    $st = $pdo->prepare("SELECT username, MAX(display_name) FROM audit_log WHERE module = ? AND username IS NOT NULL AND username <> ''
                          GROUP BY username ORDER BY username LIMIT 500");
    $st->execute([$module]);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$u, $dn]) {
        $users[(string)$u] = trim((string)$dn) !== '' ? (string)$dn . ' (' . $u . ')' : (string)$u;
    }
    asort($users, SORT_NATURAL | SORT_FLAG_CASE);
    $st = $pdo->prepare('SELECT DISTINCT action FROM audit_log WHERE module = ? ORDER BY action LIMIT 300');
    $st->execute([$module]);
    return ['users' => $users, 'actions' => array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN))];
}

/** A stored JSON value as indented text (still to be escaped by the caller); other text as it is. */
function wcc_module_events_pretty(?string $raw): string
{
    $raw = (string)$raw;
    if ($raw === '') { return ''; }
    $d = json_decode($raw, true);
    if (!is_array($d)) { return $raw; }
    return (string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * The filter bar, the table and the pager for one page of events.
 *
 * @param list<array<string,mixed>> $rows
 * @param array{user:string,from:string,to:string,action:string} $f
 * @param array{page:int,per:int,offset:int,q:string,all:bool} $pg
 * @param array{users:array<string,string>,actions:list<string>} $opts
 */
function wcc_module_events_html(string $module, string $self, array $rows, int $total, array $pg, array $f, array $opts): string
{
    $h = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $o = '<form method="GET" action="' . $h($self) . '" class="pcm-toolbar mev-filters">';
    $o .= '<input type="search" name="q" value="' . $h($pg['q']) . '" placeholder="' . __e('modadmin.events.search') . '" aria-label="' . __e('modadmin.events.search') . '">';
    $o .= '<select name="user" aria-label="' . __e('modadmin.events.person') . '"><option value="">' . __e('modadmin.events.all_people') . '</option>';
    foreach ($opts['users'] as $u => $label) {
        $o .= '<option value="' . $h($u) . '"' . ($f['user'] === $u ? ' selected' : '') . '>' . $h($label) . '</option>';
    }
    $o .= '</select>';
    $o .= '<select name="action" aria-label="' . __e('modadmin.events.action') . '"><option value="">' . __e('modadmin.events.all_actions') . '</option>';
    foreach ($opts['actions'] as $a) {
        $o .= '<option value="' . $h($a) . '"' . ($f['action'] === $a ? ' selected' : '') . '>' . $h($a) . '</option>';
    }
    $o .= '</select>';
    $o .= '<label class="mev-date">' . __e('modadmin.events.from') . ' <input type="date" name="from" value="' . $h($f['from']) . '"></label>';
    $o .= '<label class="mev-date">' . __e('modadmin.events.to') . ' <input type="date" name="to" value="' . $h($f['to']) . '"></label>';
    $o .= '<button type="submit" class="pill-btn pill-info">' . __e('modadmin.events.apply') . '</button>';
    if ($pg['q'] !== '' || $f['user'] !== '' || $f['action'] !== '' || $f['from'] !== '' || $f['to'] !== '') {
        $o .= '<a class="pill-btn" href="' . $h($self) . '">' . __e('modadmin.events.clear') . '</a>';
    }
    $o .= '</form>';

    $o .= '<section class="pcm-panel" aria-labelledby="mevList"><h2 id="mevList">' . __e('modadmin.events.list') . ' <span class="pcm-chip">' . $total . '</span></h2>';
    if ($rows === []) {
        $o .= '<p class="pcm-empty">' . __e('modadmin.events.empty') . '</p></section>';
        return $o;
    }
    $o .= '<div class="pcm-table-wrap"><table class="data-table pcm-table pcm-stack mev-table"><thead><tr>'
        . '<th>' . __e('modadmin.events.c_time') . '</th><th>' . __e('modadmin.events.c_who') . '</th>'
        . '<th>' . __e('modadmin.events.c_action') . '</th><th>' . __e('modadmin.events.c_subject') . '</th>'
        . '<th>' . __e('modadmin.events.c_summary') . '</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $ts = strtotime((string)$r['created_at']);
        $who = (string)$r['actor_name'];
        $uname = (string)($r['username'] ?? '');
        $subject = trim((string)($r['entity_label'] ?? '')) !== '' ? (string)$r['entity_label'] : (string)$r['entity_id'];
        $details = [];
        if ((string)($r['path_label'] ?? '') !== '') { $details[] = __('modadmin.events.d_where') . ': ' . $r['path_label']; }
        if ((string)($r['field_name'] ?? '') !== '') { $details[] = __('modadmin.events.d_field') . ': ' . $r['field_name']; }
        if ((string)($r['old_value'] ?? '') !== '') { $details[] = __('modadmin.events.d_before') . ":\n" . wcc_module_events_pretty((string)$r['old_value']); }
        if ((string)($r['new_value'] ?? '') !== '') { $details[] = __('modadmin.events.d_after') . ":\n" . wcc_module_events_pretty((string)$r['new_value']); }
        if ((string)($r['meta_json'] ?? '') !== '') { $details[] = wcc_module_events_pretty((string)$r['meta_json']); }

        $o .= '<tr data-log="' . (int)$r['log_id'] . '">';
        $o .= '<td data-label="' . __e('modadmin.events.c_time') . '"><span class="pcm-num">' . $h($ts !== false ? wcc_date('j M Y', $ts) : (string)$r['created_at'])
            . '</span><br><span class="pcm-num pcm-empty">' . $h($ts !== false ? wcc_date('H:i:s', $ts) : '') . '</span></td>';
        $o .= '<td data-label="' . __e('modadmin.events.c_who') . '"><strong>' . $h($who !== '' ? $who : '—') . '</strong>'
            . ($uname !== '' && $uname !== $who ? '<br><span class="pcm-empty">' . $h($uname) . '</span>' : '') . '</td>';
        $o .= '<td data-label="' . __e('modadmin.events.c_action') . '"><code class="mev-action">' . $h($r['action']) . '</code></td>';
        $o .= '<td data-label="' . __e('modadmin.events.c_subject') . '">' . $h($subject !== '' ? $subject : '—')
            . ((string)$r['entity_type'] !== '' ? '<br><span class="pcm-empty">' . $h($r['entity_type']) . '</span>' : '') . '</td>';
        $o .= '<td data-label="' . __e('modadmin.events.c_summary') . '">' . $h($r['summary'] ?? '');
        if ($details !== []) {
            $o .= '<details class="mev-details"><summary>' . __e('modadmin.events.details') . '</summary><pre>' . $h(implode("\n\n", $details)) . '</pre></details>';
        }
        $o .= '</td></tr>';
    }
    $o .= '</tbody></table></div>' . wcc_pager_html($pg, $total, 'events') . '</section>';
    return $o;
}
