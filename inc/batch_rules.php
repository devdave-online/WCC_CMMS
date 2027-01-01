<?php
/**
 * The rules a batch action shares with its single action (OP-60, 2026-10-15).
 *
 * A batch bar is the single action applied to several items. Until OP-60 each batch handler was its own
 * thinner copy and skipped what the single action asked: People's batch delete needed no delete_users and
 * deleted its own author, both batch bars got past the public demo's write block (it read $_POST only, the
 * bars post JSON), and the production-line bar wrote no audit row and left a moved line named after its old
 * workshop. Each rule now lives here once. The single handler and the batch handler call the same function,
 * and a shared batch bar (DR-01) can call them too.
 *
 * Two kinds of check, kept apart on purpose:
 *   - the REQUEST: CSRF, the permission, demo mode. A batch that fails one is refused whole (403), nothing
 *     changes - the same answer the single action gives.
 *   - the ITEM: "not yourself", "not the last administrator", "still owns records", "not found". A batch
 *     skips that item, carries on with the others, and reports each skipped item with the single action's
 *     own message (wcc_batch_skipped_notice).
 * Every item that IS changed writes one audit row through wcc_audit_log (inc/audit.php), the function REST v1
 * uses for the same actions - same action names, so a single change and a batch change read alike.
 *
 *   wcc_batch_ids($raw)                           the ids a batch names: positive integers, each once
 *   wcc_batch_skipped_notice($key, $skipped)      one line naming every skipped item and why
 *
 *   WCC_USER_DELETE_PERM                          the permission deleting an account needs
 *   wcc_user_delete_refusal($pdo, $actor, $uid)   why ONE account may not be deleted, or null
 *   wcc_user_delete($pdo, $uid, $how)             delete one account + its audit row
 *   (a person's role: inc/user_access.php wcc_user_save_access() - DR-07 A8, one writer for every door)
 *
 *   wcc_workshop_line_code($pdo, $wsId)           the code a workshop gives its lines
 *   wcc_line_code_parts($sub)                     a line code split the way the line editor splits it
 *   wcc_line_compose($ws, $pu, $num, $base)       the line editor's naming rule
 *   wcc_line_write($pdo, $before, $ws, $c, ...)   write a line, keep its machines in step, audit it
 *   wcc_line_move($pdo, $lineId, $wsId, $how)     move one line: workshop, code, name, machines, audit
 *   wcc_line_delete($pdo, $lineId, $how)          delete one line + its audit row
 *   wcc_place_in_use($pdo, $kind, $id)            what still uses a line or a workshop (OP-90), or null
 *   wcc_place_delete_refusal($pdo, $kind, $id)    why a line or a workshop may not be deleted, or null
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/../rbac.php';

/* ------------------------------------------------------------------ batch plumbing */

/**
 * The ids a batch names. Only whole positive numbers count (an int, or a string of digits); each id once,
 * in the order given. Anything else - "12abc", -3, a nested array - is not an id and is dropped.
 *
 * @return list<int>
 */
function wcc_batch_ids(mixed $raw): array
{
    if (!is_array($raw)) { return []; }
    $out = [];
    foreach ($raw as $v) {
        if (is_int($v) || (is_string($v) && $v !== '' && ctype_digit($v))) {
            $i = (int)$v;
            if ($i > 0) { $out[$i] = $i; }
        }
    }
    return array_values($out);
}

/**
 * One line for the items a batch left alone: "<head> name: reason; name: reason". Null when none.
 *
 * @param list<array{id:int,name:string,reason:string}> $skipped
 */
function wcc_batch_skipped_notice(string $headKey, array $skipped): ?string
{
    if ($skipped === []) { return null; }
    $parts = [];
    foreach ($skipped as $s) {
        $parts[] = ($s['name'] !== '' ? $s['name'] : ('#' . $s['id'])) . ': ' . $s['reason'];
    }
    return __($headKey, ['n' => count($skipped)]) . ' ' . implode('; ', $parts);
}

/* ------------------------------------------------------------------ people */

/** Deleting an account needs this permission, from one place or the other (the page gate is manage_users). */
const WCC_USER_DELETE_PERM = 'delete_users';

/**
 * Why this ONE account may not be deleted by $actorId - the single delete's own questions and messages,
 * in its order - or null when it may.
 */
function wcc_user_delete_refusal(PDO $pdo, int $actorId, int $uid): ?string
{
    if ($uid <= 0) {
        return __('mgmt.users.err_invalid_user');
    }
    if ($uid === $actorId) {
        return __('mgmt.users.err_delete_self');
    }
    $t = $pdo->prepare('SELECT 1 FROM users WHERE user_id = ?');
    $t->execute([$uid]);
    if (!$t->fetchColumn()) {
        return __('mgmt.users.err_user_not_found');
    }
    /* never the last account that can administer the installation - asked by permission, not by level */
    $lockout = wcc_admin_lockout_reason($pdo, [$uid]);
    if ($lockout !== null) {
        return $lockout;
    }
    /* records that would lose their history: deactivate instead */
    $refs = wcc_user_linked_records($pdo, $uid);
    if ($refs === null) {
        return __('mgmt.users.err_check_failed');
    }
    if ($refs > 0) {
        return __('mgmt.users.err_in_use_history', ['n' => $refs]);
    }
    return null;
}

/**
 * How many records would lose their person if the account went, or null when that could not be counted: purchase orders
 * they raised, work orders assigned to them or completed by them, their training assignments and their signatures.
 * Fails CLOSED (2026-10-21): each count used to sit in an empty catch, so a failed count read as 0 and the guard let the
 * delete through. work_orders.assigned_to has no foreign key, so nothing else would have stopped it.
 *
 * OP-87 (David, 2026-10-21): training assignments are deleted with the account (CASCADE) and each signature on one loses
 * its assignment (SET NULL) - a field the signature's record hash covers - so the signed record then fails its integrity
 * check; pcm_signatures.user_id and work_orders.completed_by have no foreign key at all. A person with any of these is
 * deactivated instead, which keeps the history whole.
 */
function wcc_user_linked_records(PDO $pdo, int $uid): ?int
{
    try {
        $refs = 0;
        foreach (['SELECT COUNT(*) FROM purchase_orders WHERE created_by = ?', 'SELECT COUNT(*) FROM work_orders WHERE assigned_to = ?',
                  'SELECT COUNT(*) FROM work_orders WHERE completed_by = ?', 'SELECT COUNT(*) FROM pcm_assignments WHERE user_id = ?',
                  'SELECT COUNT(*) FROM pcm_signatures WHERE user_id = ?'] as $sql) {
            $s = $pdo->prepare($sql);
            $s->execute([$uid]);
            $refs += (int)$s->fetchColumn();
        }
        return $refs;
    } catch (Throwable $e) {
        error_log('[WCC users] could not count the records linked to user ' . $uid . ', delete refused: ' . $e->getMessage());
        return null;
    }
}

/**
 * Delete one account and write its audit row. Ask wcc_user_delete_refusal() first.
 * Returns the deleted account's username and role, or null when there was nothing to delete.
 * A PDOException means the account is still referenced; nothing was deleted and nothing audited.
 *
 * @return array{username:string,role_level:int}|null
 */
function wcc_user_delete(PDO $pdo, int $uid, string $how = ''): ?array
{
    $t = $pdo->prepare('SELECT username, role_level FROM users WHERE user_id = ?');
    $t->execute([$uid]);
    $row = $t->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $del = $pdo->prepare('DELETE FROM users WHERE user_id = ?');
    $del->execute([$uid]);
    if ($del->rowCount() < 1) {
        return null;
    }
    $before = ['username' => (string)$row['username'], 'role_level' => (int)$row['role_level']];
    wcc_audit_log('user.delete', 'user', (string)$uid, $before, null, 'Deleted user ' . $before['username'] . $how);
    return $before;
}

/**
 * Give one account a role, clearing its permission exceptions so the role applies cleanly (the reserved
 * slice - module roles, project scope - is kept), and write its audit row. The role must exist and the
 * lockout question must already have been asked for the whole set. Null when the account does not exist.
 *
 * @return array{from:int,to:int}|null
 */

/* ------------------------------------------------------------------ production lines */

/**
 * The code a workshop gives the lines in it: its number, the one the line pages show in front of its name
 * ("7 - Hall A"). The line matrix writes it into a line's code the same way
 * (_prod/setup_vault_line_matrix.php, update_line_codes), and the old batch move did. Null: no such workshop.
 */
function wcc_workshop_line_code(PDO $pdo, int $wsId): ?string
{
    $st = $pdo->prepare('SELECT display_order FROM workshops WHERE workshop_id = ?');
    $st->execute([$wsId]);
    $v = $st->fetchColumn();
    if ($v === false) {
        return null;
    }
    return (string)(int)$v;
}

/**
 * A line code (sub_segment_id) split the way the line editor splits it to pre-fill its form
 * (_mgmt/setup_workshops_lines.php, the line table): workshop code, PU-C-ID, two-digit line number.
 *
 * @return array{ws:string,pu:string,num:string}
 */
function wcc_line_code_parts(string $sub): array
{
    return [
        'ws'  => strlen($sub) >= 1 ? $sub[0] : '',
        'pu'  => strlen($sub) >= 2 ? $sub[1] : '',
        'num' => strlen($sub) >= 4 ? substr($sub, 2, 2) : '',
    ];
}

/**
 * The line editor's naming rule: the code is workshop code + PU-C-ID + line number, the name is the code in
 * front of the base name, and the base name is kept in old_code. A line without a code is named by its base
 * name alone (the editor used to write " - " in front of it; REST v1 already did not).
 *
 * @return array{sub_segment_id:string,pu_c_id:string,name:string,old_code:string}
 */
function wcc_line_compose(string $ws, string $pu, string $num, string $base): array
{
    $sub = $ws . $pu . $num;
    return [
        'sub_segment_id' => $sub,
        'pu_c_id'        => $pu,
        'name'           => $sub === '' ? $base : $sub . ' - ' . $base,
        'old_code'       => $base,
    ];
}

/** A line's row, or null. @return array<string,mixed>|null */
function wcc_line_row(PDO $pdo, int $lineId): ?array
{
    $st = $pdo->prepare('SELECT * FROM production_lines WHERE line_id = ?');
    $st->execute([$lineId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * A line's machines carry copies of where they stand: equipment.workshop_id, and the workshop's and the
 * line's NAME as text (workshop_name, line_name - the import columns, and since OP-59 refilled from the
 * workshop and line tables by id on every equipment save: inc/vault_saves.php wcc_equipment_location, which
 * also refuses a line that sits in another workshop than the machine). Bring them in step with the line by
 * the same rule. Returns how many machines changed.
 */
function wcc_line_sync_machines(PDO $pdo, int $lineId): int
{
    $st = $pdo->prepare(
        'UPDATE equipment e
           JOIN production_lines l ON l.line_id = e.line_id
           JOIN workshops w ON w.workshop_id = l.workshop_id
            SET e.workshop_id   = l.workshop_id,
                e.workshop_name = LEFT(w.name, 100),
                e.line_name     = LEFT(l.name, 100)
          WHERE e.line_id = ?'
    );
    $st->execute([$lineId]);
    return $st->rowCount();
}

/**
 * A workshop's machines carry its name too (equipment.workshop_name): bring them in step after a rename - the rename
 * left every machine of the workshop on the old name (2026-10-15). Machines on a line keep their line name.
 *
 * @return int machines updated
 */
function wcc_workshop_sync_machines(PDO $pdo, int $wsId): int
{
    $st = $pdo->prepare('UPDATE equipment e JOIN workshops w ON w.workshop_id = e.workshop_id
                            SET e.workshop_name = LEFT(w.name, 100)
                          WHERE e.workshop_id = ?');
    $st->execute([$wsId]);
    return $st->rowCount();
}

/**
 * Write a line's editor columns, bring its machines in step, and write its audit row. The one writer behind
 * the line editor's save (edit_line) and the batch move.
 *
 * @param array<string,mixed> $before the line's row before the change
 * @param array{sub_segment_id:string,pu_c_id:string,name:string,old_code:string} $c from wcc_line_compose()
 * @return array<string,mixed> the columns written
 */
function wcc_line_write(PDO $pdo, array $before, int $wsId, array $c, string $products, string $note): array
{
    $lineId = (int)$before['line_id'];
    $pdo->prepare('UPDATE production_lines SET workshop_id = ?, name = ?, products_built = ?, pu_c_id = ?, sub_segment_id = ?, old_code = ? WHERE line_id = ?')
        ->execute([$wsId, $c['name'], $products, $c['pu_c_id'], $c['sub_segment_id'], $c['old_code'], $lineId]);
    $machines = wcc_line_sync_machines($pdo, $lineId);
    $after = ['workshop_id' => $wsId, 'name' => $c['name'], 'products_built' => $products,
              'pu_c_id' => $c['pu_c_id'], 'sub_segment_id' => $c['sub_segment_id'], 'old_code' => $c['old_code']];
    wcc_audit_log('production_line.update', 'production_lines', (string)$lineId,
        array_intersect_key($before, $after), $after + ['machines_updated' => $machines], $note);
    return $after;
}

/**
 * Move one line to another workshop the way the line editor would: the form pre-filled from the line, the
 * workshop changed, and the workshop code set to the new workshop's code. The PU-C-ID, the line number, the
 * base name and the products stay; the code and the name are rebuilt (wcc_line_compose); the machines follow
 * (wcc_line_sync_machines); one audit row. A line with no code keeps having none.
 *
 * @return array{ok:bool,reason:?string,name:string}
 */
function wcc_line_move(PDO $pdo, int $lineId, int $wsId, string $how = ''): array
{
    $cur = wcc_line_row($pdo, $lineId);
    if ($cur === null) {
        return ['ok' => false, 'reason' => __('mgmt.setup_workshops_lines.err_line_not_found'), 'name' => ''];
    }
    $name = (string)$cur['name'];
    $code = wcc_workshop_line_code($pdo, $wsId);
    if ($code === null) {
        return ['ok' => false, 'reason' => __('mgmt.setup_workshops_lines.batch_no_workshop'), 'name' => $name];
    }
    $p = wcc_line_code_parts((string)($cur['sub_segment_id'] ?? ''));
    $coded = ($p['ws'] . $p['pu'] . $p['num']) !== '';
    /* the editor holds a one-character workshop code (maxlength 1, and it keeps the first character); a
       workshop numbered 10 or more cannot be written into it, so this line is left for the editor */
    if ($coded && strlen($code) !== 1) {
        return ['ok' => false, 'reason' => __('mgmt.setup_workshops_lines.err_code_too_long', ['code' => $code]), 'name' => $name];
    }
    $base = (string)($cur['old_code'] ?? '') !== '' ? (string)$cur['old_code'] : $name;
    $c = wcc_line_compose($coded ? $code : '', $p['pu'], $p['num'], $base);
    wcc_line_write($pdo, $cur, $wsId, $c, (string)($cur['products_built'] ?? ''), 'Moved to workshop ' . $wsId . $how);
    return ['ok' => true, 'reason' => null, 'name' => $c['name']];
}

/**
 * Delete one line and write its audit row (its machine slots go with it: fk_les_line CASCADE).
 * Returns the deleted line's name, or null when there was nothing to delete.
 */
function wcc_line_delete(PDO $pdo, int $lineId, string $how = ''): ?string
{
    $before = wcc_line_row($pdo, $lineId);
    if ($before === null) {
        return null;
    }
    $del = $pdo->prepare('DELETE FROM production_lines WHERE line_id = ?');
    $del->execute([$lineId]);
    if ($del->rowCount() < 1) {
        return null;
    }
    wcc_audit_log('production_line.delete', 'production_lines', (string)$lineId, $before, null,
        'Deleted line ' . (string)$before['name'] . $how);
    return (string)$before['name'];
}

/**
 * What still uses a production line or a workshop (OP-90, David 2026-10-21): live machines and toolings on it, and for a
 * workshop also the people assigned to it. None of these is a foreign key, so a delete used to leave them pointing at a
 * line or workshop that no longer exists. A workshop counts the machines and toolings on its lines too - its lines go
 * with it (production_lines CASCADE). Retired machines and toolings are not counted: nothing lists them, so nothing
 * could move them. Null when the count could not be made - the caller refuses then, as wcc_user_linked_records does.
 *
 * @param 'line'|'workshop' $kind
 * @return array{machines:int, toolings:int, people:int, lines:int}|null
 */
function wcc_place_in_use(PDO $pdo, string $kind, int $id): ?array
{
    try {
        $count = static function (string $sql, array $args) use ($pdo): int {
            $s = $pdo->prepare($sql);
            $s->execute($args);
            return (int)$s->fetchColumn();
        };
        if ($kind === 'line') {
            return ['machines' => $count('SELECT COUNT(*) FROM equipment WHERE line_id = ? AND deleted_at IS NULL', [$id]),
                    'toolings' => $count('SELECT COUNT(*) FROM toolings WHERE line_id = ? AND deleted_at IS NULL', [$id]),
                    'people'   => 0,
                    'lines'    => 0];
        }
        $onIt = '(workshop_id = ? OR line_id IN (SELECT line_id FROM production_lines WHERE workshop_id = ?))';
        /* OP-88 (David 2026-10-22, 'Refuse while it has lines'): its lines too - even empty ones went with it (CASCADE)
           with no audit row each. Delete or move them first; each line deletion is audited. */
        return ['machines' => $count("SELECT COUNT(*) FROM equipment WHERE deleted_at IS NULL AND $onIt", [$id, $id]),
                'toolings' => $count("SELECT COUNT(*) FROM toolings WHERE deleted_at IS NULL AND $onIt", [$id, $id]),
                'people'   => $count('SELECT COUNT(*) FROM users WHERE workshop_id = ?', [$id]),
                'lines'    => $count('SELECT COUNT(*) FROM production_lines WHERE workshop_id = ?', [$id])];
    } catch (Throwable $e) {
        error_log('[WCC places] could not count what uses ' . $kind . ' ' . $id . ', delete refused: ' . $e->getMessage());
        return null;
    }
}

/**
 * Why a production line or a workshop may not be deleted, or null when it may: still in use (naming how many of each), or
 * the count could not be made. The setup page's single and batch delete and REST v1 ask this before deleting.
 *
 * @param 'line'|'workshop' $kind
 */
function wcc_place_delete_refusal(PDO $pdo, string $kind, int $id): ?string
{
    $use = wcc_place_in_use($pdo, $kind, $id);
    if ($use === null) {
        return __('mgmt.setup_workshops_lines.err_in_use_unchecked');
    }
    if (array_sum($use) === 0) {
        return null;
    }
    return $kind === 'line'
        ? __('mgmt.setup_workshops_lines.line_in_use', ['machines' => $use['machines'], 'toolings' => $use['toolings']])
        : __('mgmt.setup_workshops_lines.workshop_in_use', $use);
}
