<?php
/**
 * Process Parameters (PPCL) - the product structure and the production lines, written one entity at a time
 * (rebuild of 2026-10-13, pages _ppcl/structure.php and _ppcl/lines.php).
 *
 * The studio kept the whole configuration in the browser and saved it through api/ppcl/store.php as one document
 * that replaced what was stored: last writer wins, and nothing was audited. Here every change is one row, checked
 * on the server, audited (ppcl_audit_log: audit_log, module ppcl, DB clock) and announced to the module's webhooks
 * with the event names and payload types api/ppcl/entities.php uses (entity.created / updated / deleted, type
 * buildings|projects|families|products|processes|lines).
 *
 * The rules live here, not in the pages:
 *  - a name is 1..120 characters once trimmed (runs of white space count as one space) and differs from its
 *    siblings' names ignoring case; a parent exists and is of the type one level up;
 *  - deleting a node removes its subtree children-first in one transaction (the foreign keys are RESTRICT);
 *  - nothing is deleted that a register record still names - a configuration in a record's
 *    payload hierarchy.processId, or anything above one - because records are kept for 15 years and must
 *    still resolve. The same for configurations People & Competence refers to (skills, responsibilities and
 *    qualification exceptions scoped to a process) and for a building that production lines belong to;
 *  - a production line that a record or a configuration refers to is deactivated, never deleted.
 *
 * Pure functions: PDO and arguments in, arrays out. No echo, no exit, no headers; messages come back already
 * translated for the reader. Nothing here writes ppcl_s_records, ppcl_s_drafts or app_settings (deleting a
 * configuration lets the foreign key remove its drafts in progress, as the studio did).
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ppcl_core.php';

const PPCL_STRUCT_NAME_MAX = 120;
const PPCL_STRUCT_DESC_MAX = 500;
const PPCL_STRUCT_CODE_MAX = 20;

/**
 * The five levels, top down. `api` is the type name api/ppcl/entities.php and its webhooks use.
 *
 * @return array<string, array{table:string, parent:?string, parent_col:?string, child:?string, api:string, icon:string}>
 */
function ppcl_struct_meta(): array
{
    return [
        'building'      => ['table' => 'ppcl_s_buildings',        'parent' => null,      'parent_col' => null,                'child' => 'project',       'api' => 'buildings', 'icon' => '🏢'],
        'project'       => ['table' => 'ppcl_s_projects',         'parent' => 'building', 'parent_col' => 'building_id',      'child' => 'family',        'api' => 'projects',  'icon' => '📁'],
        'family'        => ['table' => 'ppcl_s_product_families', 'parent' => 'project',  'parent_col' => 'project_id',       'child' => 'product',       'api' => 'families',  'icon' => '📦'],
        'product'       => ['table' => 'ppcl_s_products',         'parent' => 'family',   'parent_col' => 'product_family_id', 'child' => 'configuration', 'api' => 'products',  'icon' => '🔩'],
        'configuration' => ['table' => 'ppcl_s_processes',        'parent' => 'product',  'parent_col' => 'product_id',       'child' => null,            'api' => 'processes', 'icon' => '📋'],
    ];
}

function ppcl_struct_type_label(string $type): string
{
    return __('ppcl.structure.type.' . $type);
}

/** @return array{ok:false, error:string} */
function ppcl_struct_fail(string $error): array
{
    return ['ok' => false, 'error' => $error];
}

/** "type:id" - one key for a node across the five tables. */
function ppcl_struct_key(string $type, string $id): string
{
    return $type . ':' . $id;
}

/** An HTML id for a node that survives any characters an imported id may carry. */
function ppcl_struct_anchor(string $type, string $id): string
{
    return 'n-' . substr(hash('sha256', ppcl_struct_key($type, $id)), 0, 16);
}

/**
 * The audit identity of the signed-in account, from the module user (ppcl_current_user()).
 *
 * @param array<string, mixed>|null $user
 * @return array{id:string, username:string, displayName:string}
 */
function ppcl_struct_actor(?array $user, int $sessionUserId, string $sessionUsername): array
{
    if (is_array($user) && isset($user['id'])) {
        return [
            'id'          => (string)$user['id'],
            'username'    => (string)($user['username'] ?? ''),
            'displayName' => (string)($user['displayName'] ?? ($user['username'] ?? '')),
        ];
    }
    return ['id' => (string)$sessionUserId, 'username' => $sessionUsername, 'displayName' => $sessionUsername];
}

/* ------------------------------------------------------------------------------------------ input */

/** White space runs as one space, compared without case: what "the same name" means among siblings. */
function ppcl_struct_fold(string $s): string
{
    return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $s)), 'UTF-8');
}

/**
 * @return array{0:string, 1:?string} the clean name and an error, if any
 */
function ppcl_struct_clean_name(mixed $raw): array
{
    if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
        return ['', is_string($raw) ? __('ppcl.structure.err_name_invalid') : __('ppcl.structure.err_name_required')];
    }
    $s = trim((string)preg_replace('/\s+/u', ' ', $raw));
    if ($s === '') { return ['', __('ppcl.structure.err_name_required')]; }
    if (preg_match('/[\x00-\x1F\x7F]/', $s)) { return ['', __('ppcl.structure.err_name_invalid')]; }
    if (mb_strlen($s, 'UTF-8') > PPCL_STRUCT_NAME_MAX) { return ['', __('ppcl.structure.err_name_long', ['max' => PPCL_STRUCT_NAME_MAX])]; }
    return [$s, null];
}

/**
 * A description: optional, line breaks kept, other control characters refused.
 *
 * @return array{0:string, 1:?string}
 */
function ppcl_struct_clean_text(mixed $raw): array
{
    if ($raw === null || $raw === '') { return ['', null]; }
    if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) { return ['', __('ppcl.structure.err_text_invalid')]; }
    $s = trim(str_replace(["\r\n", "\r"], "\n", $raw));
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $s)) { return ['', __('ppcl.structure.err_text_invalid')]; }
    if (mb_strlen($s, 'UTF-8') > PPCL_STRUCT_DESC_MAX) { return ['', __('ppcl.structure.err_text_long', ['max' => PPCL_STRUCT_DESC_MAX])]; }
    return [$s, null];
}

/**
 * A line's short code: optional, one line, at most 20 characters.
 *
 * @return array{0:string, 1:?string}
 */
function ppcl_struct_clean_code(mixed $raw): array
{
    if ($raw === null || $raw === '') { return ['', null]; }
    if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) { return ['', __('ppcl.lines.err_code_invalid')]; }
    $s = trim((string)preg_replace('/\s+/u', ' ', $raw));
    if (preg_match('/[\x00-\x1F\x7F]/', $s)) { return ['', __('ppcl.lines.err_code_invalid')]; }
    if (mb_strlen($s, 'UTF-8') > PPCL_STRUCT_CODE_MAX) { return ['', __('ppcl.lines.err_code_long', ['max' => PPCL_STRUCT_CODE_MAX])]; }
    return [$s, null];
}

/* ------------------------------------------------------------------------------------------ reading */

/**
 * One node, optionally locked for the rest of the transaction.
 *
 * @return array{id:string, name:string, description:string, parent_id:?string, revision?:int}|null
 */
function ppcl_struct_row(PDO $pdo, string $type, string $id, bool $lock = false): ?array
{
    $meta = ppcl_struct_meta();
    if (!isset($meta[$type]) || $id === '') { return null; }
    $m = $meta[$type];
    $cols = 'id, name, description, ' . ($m['parent_col'] !== null ? $m['parent_col'] . ' AS parent_id' : 'NULL AS parent_id')
          . ($type === 'configuration' ? ', revision' : '');
    $st = $pdo->prepare('SELECT ' . $cols . ' FROM ' . $m['table'] . ' WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) { return null; }
    $out = [
        'id'          => (string)$r['id'],
        'name'        => (string)$r['name'],
        'description' => (string)($r['description'] ?? ''),
        'parent_id'   => $r['parent_id'] !== null ? (string)$r['parent_id'] : null,
    ];
    if ($type === 'configuration') { $out['revision'] = (int)$r['revision']; }
    return $out;
}

/** "Building › Project › Family" for a node, walking up from it (at most five reads). */
function ppcl_struct_path_label(PDO $pdo, string $type, string $id): string
{
    $meta = ppcl_struct_meta();
    $names = [];
    $t = $type;
    $cur = $id;
    while ($t !== null && $cur !== null && $cur !== '') {
        $row = ppcl_struct_row($pdo, $t, $cur);
        if ($row === null) { break; }
        array_unshift($names, $row['name']);
        $cur = $row['parent_id'];
        $t = $meta[$t]['parent'];
    }
    return implode(' › ', $names);
}

/**
 * The whole hierarchy in five reads.
 *   nodes[type][id] = {id, name, description, parent_id, updated_at, (configuration:) lines, revision}
 *   kids["" | "type:id"] = list of child keys, natural name order
 *
 * @return array{nodes: array<string, array<string, array<string, mixed>>>, kids: array<string, list<string>>}
 */
function ppcl_struct_load(PDO $pdo): array
{
    $nodes = [];
    $kids = [];
    foreach (ppcl_struct_meta() as $type => $m) {
        $nodes[$type] = [];
        $cols = 'id, name, description, updated_at, ' . ($m['parent_col'] !== null ? $m['parent_col'] . ' AS parent_id' : 'NULL AS parent_id')
              . ($type === 'configuration' ? ', assigned_line_ids_json, revision' : '');
        foreach ($pdo->query('SELECT ' . $cols . ' FROM ' . $m['table'])->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (string)$r['id'];
            $node = [
                'id'          => $id,
                'type'        => $type,
                'name'        => (string)$r['name'],
                'description' => (string)($r['description'] ?? ''),
                'parent_id'   => $r['parent_id'] !== null ? (string)$r['parent_id'] : null,
                'updated_at'  => (string)($r['updated_at'] ?? ''),
            ];
            if ($type === 'configuration') {
                $lines = ppcl_jdec($r['assigned_line_ids_json'] ?? null, []);
                $node['lines'] = is_array($lines) ? count(array_filter($lines, 'is_scalar')) : 0;
                $node['revision'] = (int)$r['revision'];
            }
            $nodes[$type][$id] = $node;
            $pk = $m['parent'] === null ? '' : ppcl_struct_key($m['parent'], (string)$node['parent_id']);
            $kids[$pk][] = ppcl_struct_key($type, $id);
        }
    }
    foreach ($kids as $pk => $list) {
        usort($list, static function (string $a, string $b) use ($nodes): int {
            [$ta, $ia] = explode(':', $a, 2);
            [$tb, $ib] = explode(':', $b, 2);
            return strnatcasecmp((string)$nodes[$ta][$ia]['name'], (string)$nodes[$tb][$ib]['name']) ?: strcmp($a, $b);
        });
        $kids[$pk] = $list;
    }
    return ['nodes' => $nodes, 'kids' => $kids];
}

/**
 * How many register records name each configuration (payload hierarchy.processId), voided ones included -
 * a voided record is still kept.
 *
 * @return array<string, int>
 */
function ppcl_struct_record_counts(PDO $pdo): array
{
    $out = [];
    /* process_id: payload hierarchy.processId, computed and indexed by the database (migration 0062) */
    $sql = 'SELECT process_id AS pid, COUNT(*) FROM ppcl_s_records GROUP BY process_id';
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_NUM) as [$pid, $n]) {
        if ($pid !== null && $pid !== '') { $out[(string)$pid] = (int)$n; }
    }
    return $out;
}

/**
 * People & Competence entries scoped to a PPCL configuration ("process"), per configuration id.
 * A table that is not there (an install without the module) counts nothing.
 *
 * @return array<string, int>
 */
function ppcl_struct_pcm_ref_counts(PDO $pdo): array
{
    $out = [];
    foreach ([['pcm_skills', 'context_type', 'context_ref'], ['pcm_responsibilities', 'scope_type', 'scope_ref'],
              ['pcm_gate_overrides', 'scope_type', 'scope_ref']] as [$table, $typeCol, $refCol]) {
        try {
            $rows = $pdo->query("SELECT $refCol, COUNT(*) FROM $table WHERE $typeCol = 'process' GROUP BY $refCol")->fetchAll(PDO::FETCH_NUM);
        } catch (Throwable $e) {
            continue;
        }
        foreach ($rows as [$ref, $n]) {
            $out[(string)$ref] = ($out[(string)$ref] ?? 0) + (int)$n;
        }
    }
    return $out;
}

/** @return array<string, int> production lines per building id */
function ppcl_struct_lines_per_building(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT building_id, COUNT(*) FROM ppcl_s_production_lines WHERE building_id IS NOT NULL GROUP BY building_id')->fetchAll(PDO::FETCH_NUM) as [$b, $n]) {
        $out[(string)$b] = (int)$n;
    }
    return $out;
}

/**
 * The subtree of a node, children before parents, the node itself last.
 *
 * @param array{nodes: array<string, array<string, array<string, mixed>>>, kids: array<string, list<string>>} $tree
 * @return list<array{type:string, id:string, name:string}>
 */
function ppcl_struct_subtree(array $tree, string $type, string $id): array
{
    $out = [];
    $walk = static function (string $t, string $i) use (&$walk, &$out, $tree): void {
        foreach ($tree['kids'][ppcl_struct_key($t, $i)] ?? [] as $k) {
            [$ct, $cid] = explode(':', $k, 2);
            $walk($ct, $cid);
        }
        $out[] = ['type' => $t, 'id' => $i, 'name' => (string)($tree['nodes'][$t][$i]['name'] ?? '')];
    };
    $walk($type, $id);
    return $out;
}

/**
 * Per node: what lies below it and what keeps it. One pass over the tree.
 *   below   - how many nodes are under it
 *   configs - configurations under it (itself included when it is one)
 *   records - register records naming any of those configurations
 *   pcm     - People & Competence entries scoped to any of them
 *   lines   - production lines of the building (buildings only)
 *
 * @param array{nodes: array<string, array<string, array<string, mixed>>>, kids: array<string, list<string>>} $tree
 * @param array<string, int> $records
 * @param array<string, int> $pcm
 * @param array<string, int> $linesPerBuilding
 * @return array<string, array{below:int, configs:int, records:int, pcm:int, lines:int}>
 */
function ppcl_struct_stats(array $tree, array $records, array $pcm, array $linesPerBuilding): array
{
    $stats = [];
    $walk = static function (string $t, string $i) use (&$walk, &$stats, $tree, $records, $pcm, $linesPerBuilding): array {
        $s = ['below' => 0, 'configs' => 0, 'records' => 0, 'pcm' => 0, 'lines' => 0];
        if ($t === 'configuration') {
            $s['configs'] = 1;
            $s['records'] = $records[$i] ?? 0;
            $s['pcm'] = $pcm[$i] ?? 0;
        }
        if ($t === 'building') { $s['lines'] = $linesPerBuilding[$i] ?? 0; }
        foreach ($tree['kids'][ppcl_struct_key($t, $i)] ?? [] as $k) {
            [$ct, $cid] = explode(':', $k, 2);
            $c = $walk($ct, $cid);
            $s['below'] += 1 + $c['below'];
            $s['configs'] += $c['configs'];
            $s['records'] += $c['records'];
            $s['pcm'] += $c['pcm'];
        }
        $stats[ppcl_struct_key($t, $i)] = $s;
        return $s;
    };
    foreach ($tree['kids'][''] ?? [] as $k) {
        [$t, $i] = explode(':', $k, 2);
        $walk($t, $i);
    }
    return $stats;
}

/** Why a node cannot be deleted, or null when it can. */
function ppcl_struct_block_reason(int $records, int $pcm, int $lines): ?string
{
    $why = [];
    if ($records > 0) { $why[] = __n('ppcl.structure.blocked_records', $records); }
    if ($pcm > 0)     { $why[] = __n('ppcl.structure.blocked_pcm', $pcm); }
    if ($lines > 0)   { $why[] = __n('ppcl.structure.blocked_lines', $lines); }
    return $why === [] ? null : implode(' ', $why);
}

/**
 * The search: nodes whose name contains $q (ignoring case), the nodes above them (to show where they are) and
 * the nodes below them (a product found shows its configurations).
 *
 * @param array{nodes: array<string, array<string, array<string, mixed>>>, kids: array<string, list<string>>} $tree
 * @return array{visible: array<string, true>, matches: array<string, true>}
 */
function ppcl_struct_filter(array $tree, string $q): array
{
    $meta = ppcl_struct_meta();
    $needle = ppcl_struct_fold($q);
    $visible = [];
    $matches = [];
    foreach ($tree['nodes'] as $type => $rows) {
        foreach ($rows as $id => $n) {
            if ($needle === '' || !str_contains(ppcl_struct_fold((string)$n['name']), $needle)) { continue; }
            $key = ppcl_struct_key($type, (string)$id);
            $matches[$key] = true;
            foreach (ppcl_struct_subtree($tree, $type, (string)$id) as $d) { $visible[ppcl_struct_key($d['type'], $d['id'])] = true; }
            $t = $meta[$type]['parent'];
            $p = $n['parent_id'];
            while ($t !== null && $p !== null && isset($tree['nodes'][$t][$p])) {
                $visible[ppcl_struct_key($t, (string)$p)] = true;
                $p = $tree['nodes'][$t][$p]['parent_id'];
                $t = $meta[$t]['parent'];
            }
        }
    }
    return ['visible' => $visible, 'matches' => $matches];
}

/**
 * Keys of a node and every node above it - the path to open in the tree.
 *
 * @param array{nodes: array<string, array<string, array<string, mixed>>>, kids: array<string, list<string>>} $tree
 * @return array<string, true>
 */
function ppcl_struct_ancestry(array $tree, string $type, string $id): array
{
    $meta = ppcl_struct_meta();
    $out = [];
    $t = $type;
    $i = $id;
    while ($t !== null && $i !== null && isset($tree['nodes'][$t][$i])) {
        $out[ppcl_struct_key($t, $i)] = true;
        $i = $tree['nodes'][$t][$i]['parent_id'];
        $t = $meta[$t]['parent'];
    }
    return $out;
}

/**
 * Where a node may be moved: every node of its parent's type, labelled with its path.
 *
 * @param array{nodes: array<string, array<string, array<string, mixed>>>, kids: array<string, list<string>>} $tree
 * @return array<string, string> id => "Building › Project"
 */
function ppcl_struct_parent_options(array $tree, string $parentType): array
{
    $meta = ppcl_struct_meta();
    $out = [];
    foreach ($tree['nodes'][$parentType] ?? [] as $id => $n) {
        $names = [(string)$n['name']];
        $t = $meta[$parentType]['parent'];
        $p = $n['parent_id'];
        while ($t !== null && $p !== null && isset($tree['nodes'][$t][$p])) {
            array_unshift($names, (string)$tree['nodes'][$t][$p]['name']);
            $p = $tree['nodes'][$t][$p]['parent_id'];
            $t = $meta[$t]['parent'];
        }
        $out[(string)$id] = implode(' › ', $names);
    }
    uasort($out, 'strnatcasecmp');
    return $out;
}

/* ------------------------------------------------------------------------------------------ writing */

/** Is $name (folded) already used by another child of the same parent? */
function ppcl_struct_sibling_taken(PDO $pdo, string $type, ?string $parentId, string $name, string $exceptId = ''): bool
{
    $m = ppcl_struct_meta()[$type];
    if ($m['parent_col'] === null) {
        $st = $pdo->query('SELECT id, name FROM ' . $m['table']);
    } else {
        $st = $pdo->prepare('SELECT id, name FROM ' . $m['table'] . ' WHERE ' . $m['parent_col'] . ' = ?');
        $st->execute([(string)$parentId]);
    }
    $want = ppcl_struct_fold($name);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $n]) {
        if ((string)$id !== $exceptId && ppcl_struct_fold((string)$n) === $want) { return true; }
    }
    return false;
}

/**
 * @param array{id:string, username:string, displayName:string} $actor
 * @param array<string, mixed> $extra
 */
function ppcl_struct_audit(PDO $pdo, array $actor, string $action, string $entityType, string $id, string $label, string $summary, array $extra = []): void
{
    ppcl_audit_log($pdo, array_merge([
        'action'      => $action,
        'entityType'  => $entityType,
        'entityId'    => $id,
        'entityLabel' => $label,
        'summary'     => $summary,
        'userId'      => $actor['id'],
        'username'    => $actor['username'],
        'displayName' => $actor['displayName'],
    ], $extra));
}

/**
 * A failed write: roll back, log the cause for the operator of the server, tell the reader something useful.
 *
 * @return array{ok:false, error:string}
 */
function ppcl_struct_abort(PDO $pdo, Throwable $e, string $where): array
{
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log('ppcl_structure ' . $where . ': ' . $e->getMessage());
    $fk = $e instanceof PDOException && (string)$e->getCode() === '23000';
    return ppcl_struct_fail(__($fk ? 'ppcl.structure.err_changed' : 'ppcl.structure.err_save'));
}

/**
 * Add a node under a parent (none for a building). A configuration starts with one empty parameter set and no
 * lines; its parameters and lines are set on its own page.
 *
 * $id: '' (the pages) = the server makes the id. api/ppcl/entities.php passes the id an API client chose (its
 * contract since the studio era), after checking its form and that no row of the type has it.
 *
 * @param array{id:string, username:string, displayName:string} $actor
 * @return array{ok:bool, error:string, id?:string, name?:string}
 */
function ppcl_struct_create(PDO $pdo, array $actor, string $type, string $parentId, mixed $name, mixed $description, string $id = ''): array
{
    $meta = ppcl_struct_meta();
    if (!isset($meta[$type])) { return ppcl_struct_fail(__('ppcl.structure.err_type')); }
    $m = $meta[$type];
    [$name, $err] = ppcl_struct_clean_name($name);
    if ($err !== null) { return ppcl_struct_fail($err); }
    [$desc, $err] = ppcl_struct_clean_text($description);
    if ($err !== null) { return ppcl_struct_fail($err); }

    try {
        $pdo->beginTransaction();
        $parentPath = '';
        if ($m['parent'] !== null) {
            $parent = ppcl_struct_row($pdo, $m['parent'], $parentId, true);   /* also serialises sibling checks */
            if ($parent === null) {
                $pdo->rollBack();
                return ppcl_struct_fail(__('ppcl.structure.err_parent_missing', ['type' => ppcl_struct_type_label($m['parent'])]));
            }
            $parentPath = ppcl_struct_path_label($pdo, $m['parent'], $parentId);
        } else {
            $parentId = '';
        }
        if (ppcl_struct_sibling_taken($pdo, $type, $m['parent'] !== null ? $parentId : null, $name)) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.structure.err_duplicate', ['name' => $name]));
        }
        if ($id === '') { $id = ppcl_uid('id'); }
        $now = date('c');
        if ($type === 'configuration') {
            $sets = [['id' => ppcl_uid('id'), 'name' => __('ppcl.structure.first_set'), 'order' => 0, 'requireSignature' => false, 'parameters' => []]];
            $pdo->prepare('INSERT INTO ppcl_s_processes
                    (id, product_id, name, description, parameters_json, parameter_sets_json, assigned_line_ids_json, line_param_overrides_json,
                     pinned, use_count, last_used_at, revision, created_at, updated_at)
                    VALUES (?, ?, ?, ?, \'[]\', ?, \'[]\', \'{}\', 0, 0, NULL, 1, ?, ?)')
                ->execute([$id, $parentId, $name, $desc, ppcl_jenc($sets), $now, $now]);
        } elseif ($m['parent_col'] === null) {
            $pdo->prepare('INSERT INTO ' . $m['table'] . ' (id, name, description, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$id, $name, $desc, $now, $now]);
        } else {
            $pdo->prepare('INSERT INTO ' . $m['table'] . ' (id, ' . $m['parent_col'] . ', name, description, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$id, $parentId, $name, $desc, $now, $now]);
        }
        ppcl_struct_audit($pdo, $actor, 'entity.create', $type, $id, $name,
            $actor['username'] . ' created ' . $type . ' "' . $name . '"' . ($parentPath !== '' ? ' under ' . $parentPath : ''),
            ['pathLabel' => $parentPath !== '' ? $parentPath . ' › ' . $name : $name,
             'newValue' => ['name' => $name, 'description' => $desc, 'parentId' => $parentId !== '' ? $parentId : null]]);
        $pdo->commit();
    } catch (Throwable $e) {
        return ppcl_struct_abort($pdo, $e, 'create');
    }
    ppcl_dispatch_webhooks($pdo, 'entity.created', ['type' => $m['api'], 'id' => $id, 'name' => $name]);
    return ['ok' => true, 'error' => '', 'id' => $id, 'name' => $name];
}

/**
 * Rename a node or change its description. A configuration's revision goes up, as the studio did: its name and
 * description are what the operator reads.
 *
 * @param array{id:string, username:string, displayName:string} $actor
 * @return array{ok:bool, error:string, unchanged?:bool, name?:string}
 */
function ppcl_struct_update(PDO $pdo, array $actor, string $type, string $id, mixed $name, mixed $description): array
{
    $meta = ppcl_struct_meta();
    if (!isset($meta[$type])) { return ppcl_struct_fail(__('ppcl.structure.err_type')); }
    $m = $meta[$type];
    [$name, $err] = ppcl_struct_clean_name($name);
    if ($err !== null) { return ppcl_struct_fail($err); }
    [$desc, $err] = ppcl_struct_clean_text($description);
    if ($err !== null) { return ppcl_struct_fail($err); }

    try {
        $pdo->beginTransaction();
        if ($m['parent'] !== null) {
            $peek = ppcl_struct_row($pdo, $type, $id);
            if ($peek !== null && $peek['parent_id'] !== null) { ppcl_struct_row($pdo, $m['parent'], $peek['parent_id'], true); }
        }
        $row = ppcl_struct_row($pdo, $type, $id, true);
        if ($row === null) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.structure.err_missing'));
        }
        if ($row['name'] === $name && $row['description'] === $desc) {
            $pdo->rollBack();
            return ['ok' => true, 'error' => '', 'unchanged' => true, 'name' => $name];
        }
        if (ppcl_struct_sibling_taken($pdo, $type, $row['parent_id'], $name, $id)) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.structure.err_duplicate', ['name' => $name]));
        }
        $pdo->prepare('UPDATE ' . $m['table'] . ' SET name = ?, description = ?, updated_at = ?'
                    . ($type === 'configuration' ? ', revision = revision + 1' : '') . ' WHERE id = ?')
            ->execute([$name, $desc, date('c'), $id]);
        ppcl_struct_audit($pdo, $actor, 'entity.update', $type, $id, $name,
            $actor['username'] . ' updated ' . $type . ' "' . $row['name'] . '"' . ($row['name'] !== $name ? ' (now "' . $name . '")' : ''),
            ['pathLabel' => ppcl_struct_path_label($pdo, $type, $id),
             'oldValue' => ['name' => $row['name'], 'description' => $row['description']],
             'newValue' => ['name' => $name, 'description' => $desc]]);
        $pdo->commit();
    } catch (Throwable $e) {
        return ppcl_struct_abort($pdo, $e, 'update');
    }
    ppcl_dispatch_webhooks($pdo, 'entity.updated', ['type' => $m['api'], 'id' => $id, 'name' => $name]);
    return ['ok' => true, 'error' => '', 'name' => $name];
}

/** The building a node belongs to (itself, for a building), or null when the chain is broken. */
function ppcl_struct_building_of(PDO $pdo, string $type, string $id): ?string
{
    $meta = ppcl_struct_meta();
    $t = $type;
    $i = $id;
    while ($t !== null && $i !== null) {
        $row = ppcl_struct_row($pdo, $t, $i);
        if ($row === null) { return null; }
        if ($t === 'building') { return $row['id']; }
        $i = $row['parent_id'];
        $t = $meta[$t]['parent'];
    }
    return null;
}

/**
 * How many configurations in a subtree run on a production line tied to a building other than $buildingId (a line
 * for all buildings fits anywhere).
 */
function ppcl_struct_foreign_line_configs(PDO $pdo, string $type, string $id, string $buildingId): int
{
    $configIds = [];
    foreach (ppcl_struct_subtree(ppcl_struct_load($pdo), $type, $id) as $n) {
        if ($n['type'] === 'configuration') { $configIds[] = $n['id']; }
    }
    if ($configIds === []) { return 0; }
    $lineBuilding = [];
    foreach ($pdo->query('SELECT id, building_id FROM ppcl_s_production_lines')->fetchAll(PDO::FETCH_NUM) as [$lid, $bid]) {
        $lineBuilding[(string)$lid] = $bid !== null ? (string)$bid : null;
    }
    $st = $pdo->prepare('SELECT assigned_line_ids_json FROM ppcl_s_processes WHERE id IN (' . implode(',', array_fill(0, count($configIds), '?')) . ')');
    $st->execute($configIds);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $ids = ppcl_jdec($json, []);
        foreach (is_array($ids) ? $ids : [] as $lid) {
            $b = is_scalar($lid) ? ($lineBuilding[(string)$lid] ?? null) : null;
            if ($b !== null && $b !== $buildingId) { $n++; break; }
        }
    }
    return $n;
}

/**
 * Move a node under another parent of the type one level up. Records keep the path they were filled under; a
 * moved configuration's revision goes up. A move into another building is refused while a configuration in the
 * subtree still runs on a line of the building it leaves.
 *
 * @param array{id:string, username:string, displayName:string} $actor
 * @return array{ok:bool, error:string, name?:string, parent?:string}
 */
function ppcl_struct_move(PDO $pdo, array $actor, string $type, string $id, string $newParentId): array
{
    $meta = ppcl_struct_meta();
    if (!isset($meta[$type])) { return ppcl_struct_fail(__('ppcl.structure.err_type')); }
    $m = $meta[$type];
    if ($m['parent'] === null || $m['parent_col'] === null) { return ppcl_struct_fail(__('ppcl.structure.err_cannot_move')); }

    try {
        $pdo->beginTransaction();
        $parent = ppcl_struct_row($pdo, $m['parent'], $newParentId, true);
        if ($parent === null) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.structure.err_parent_missing', ['type' => ppcl_struct_type_label($m['parent'])]));
        }
        $row = ppcl_struct_row($pdo, $type, $id, true);
        if ($row === null) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.structure.err_missing'));
        }
        if ($row['parent_id'] === $newParentId) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.structure.err_same_parent'));
        }
        if (ppcl_struct_sibling_taken($pdo, $type, $newParentId, $row['name'], $id)) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.structure.err_duplicate', ['name' => $row['name']]));
        }
        /* into another building: a configuration runs only on lines of its own building (inc/ppcl_params.php),
           so a subtree whose configurations still run on this building's lines would arrive unrunnable */
        $newBuilding = ppcl_struct_building_of($pdo, $m['parent'], $newParentId);
        if ($newBuilding !== null && $newBuilding !== ppcl_struct_building_of($pdo, $type, $id)) {
            $foreign = ppcl_struct_foreign_line_configs($pdo, $type, $id, $newBuilding);
            if ($foreign > 0) {
                $pdo->rollBack();
                return ppcl_struct_fail(__n('ppcl.structure.err_move_lines', $foreign));
            }
        }
        $from = $row['parent_id'] !== null ? ppcl_struct_path_label($pdo, $m['parent'], $row['parent_id']) : '';
        $to = ppcl_struct_path_label($pdo, $m['parent'], $newParentId);
        $pdo->prepare('UPDATE ' . $m['table'] . ' SET ' . $m['parent_col'] . ' = ?, updated_at = ?'
                    . ($type === 'configuration' ? ', revision = revision + 1' : '') . ' WHERE id = ?')
            ->execute([$newParentId, date('c'), $id]);
        ppcl_struct_audit($pdo, $actor, 'entity.move', $type, $id, $row['name'],
            $actor['username'] . ' moved ' . $type . ' "' . $row['name'] . '" from ' . $from . ' to ' . $to,
            ['pathLabel' => $to . ' › ' . $row['name'], 'fieldName' => $m['parent_col'],
             'oldValue' => ['parentId' => $row['parent_id'], 'path' => $from],
             'newValue' => ['parentId' => $newParentId, 'path' => $to]]);
        $pdo->commit();
    } catch (Throwable $e) {
        return ppcl_struct_abort($pdo, $e, 'move');
    }
    ppcl_dispatch_webhooks($pdo, 'entity.updated', ['type' => $m['api'], 'id' => $id, 'name' => $row['name'], 'moved' => true, 'parentId' => $newParentId]);
    return ['ok' => true, 'error' => '', 'name' => $row['name'], 'parent' => $parent['name']];
}

/**
 * Delete a node and everything under it, children first, in one transaction - unless a register record, a People
 * & Competence entry or (for a building) a production line still refers to something in it. The check is made
 * again inside the transaction, with the rows locked, so a record registered meanwhile is not orphaned.
 *
 * @param array{id:string, username:string, displayName:string} $actor
 * @return array{ok:bool, error:string, name?:string, deleted?:int}
 */
function ppcl_struct_delete(PDO $pdo, array $actor, string $type, string $id): array
{
    $meta = ppcl_struct_meta();
    if (!isset($meta[$type])) { return ppcl_struct_fail(__('ppcl.structure.err_type')); }
    if (ppcl_struct_row($pdo, $type, $id) === null) { return ppcl_struct_fail(__('ppcl.structure.err_missing')); }
    $tree = ppcl_struct_load($pdo);
    $sub = ppcl_struct_subtree($tree, $type, $id);
    $configIds = [];
    $buildingIds = [];
    foreach ($sub as $n) {
        if ($n['type'] === 'configuration') { $configIds[] = $n['id']; }
        if ($n['type'] === 'building') { $buildingIds[] = $n['id']; }
    }
    $rootName = $sub[count($sub) - 1]['name'];
    $paths = [];
    foreach ($sub as $n) { $paths[ppcl_struct_key($n['type'], $n['id'])] = ppcl_struct_path_label($pdo, $n['type'], $n['id']); }

    try {
        $pdo->beginTransaction();
        foreach ($sub as $n) {
            $pdo->prepare('SELECT id FROM ' . $meta[$n['type']]['table'] . ' WHERE id = ? FOR UPDATE')->execute([$n['id']]);
        }
        $records = 0;
        $pcm = 0;
        if ($configIds !== []) {
            $ph = implode(',', array_fill(0, count($configIds), '?'));
            /* a locking read sees records committed after this transaction began, and holds them until it ends;
               through idx_ppcl_rec_process (0062) it locks the index range of these configurations, where a
               record naming one of them would be inserted - not, as the JSON_VALUE scan did, the whole table */
            $st = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_records WHERE process_id IN (' . $ph . ') LOCK IN SHARE MODE');
            $st->execute($configIds);
            $records = (int)$st->fetchColumn();
            $refs = ppcl_struct_pcm_ref_counts($pdo);
            foreach ($configIds as $cid) { $pcm += $refs[$cid] ?? 0; }
        }
        $lines = 0;
        foreach ($buildingIds as $bid) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_production_lines WHERE building_id = ?');
            $st->execute([$bid]);
            $lines += (int)$st->fetchColumn();
        }
        $why = ppcl_struct_block_reason($records, $pcm, $lines);
        if ($why !== null) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.structure.err_kept', ['name' => $rootName, 'why' => $why]));
        }
        foreach ($sub as $n) {
            $pdo->prepare('DELETE FROM ' . $meta[$n['type']]['table'] . ' WHERE id = ?')->execute([$n['id']]);
            $isRoot = $n['type'] === $type && $n['id'] === $id;
            ppcl_struct_audit($pdo, $actor, 'entity.delete', $n['type'], $n['id'], $n['name'],
                $actor['username'] . ' deleted ' . $n['type'] . ' "' . $n['name'] . '"' . ($isRoot ? '' : ' (with ' . $type . ' "' . $rootName . '")'),
                ['pathLabel' => $paths[ppcl_struct_key($n['type'], $n['id'])] ?? $n['name'],
                 'oldValue' => ['name' => $n['name'], 'description' => (string)($tree['nodes'][$n['type']][$n['id']]['description'] ?? ''),
                                'parentId' => $tree['nodes'][$n['type']][$n['id']]['parent_id'] ?? null],
                 'meta' => $isRoot ? ['subtree' => count($sub) - 1] : ['deletedWith' => ['type' => $type, 'id' => $id]]]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        return ppcl_struct_abort($pdo, $e, 'delete');
    }
    /* one event for the node deleted, naming what went with it - not one blocking delivery per row */
    $cascade = [];
    foreach ($sub as $n) {
        if ($n['type'] !== $type || $n['id'] !== $id) { $cascade[] = ['type' => $meta[$n['type']]['api'], 'id' => $n['id']]; }
    }
    ppcl_dispatch_webhooks($pdo, 'entity.deleted', ['type' => $meta[$type]['api'], 'id' => $id, 'cascade' => $cascade]);
    return ['ok' => true, 'error' => '', 'name' => $rootName, 'deleted' => count($sub)];
}

/* ------------------------------------------------------------------------------------------ production lines */

/**
 * Every line with its building, the configurations assigned to it and the records filled on it.
 *
 * @return list<array{id:string, name:string, code:string, building_id:?string, building_name:?string, active:bool,
 *                    configs:list<array{id:string, name:string}>, records:int}>
 */
function ppcl_struct_lines(PDO $pdo): array
{
    $assigned = [];
    foreach ($pdo->query('SELECT id, name, assigned_line_ids_json FROM ppcl_s_processes ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $ids = ppcl_jdec($p['assigned_line_ids_json'] ?? null, []);
        foreach (is_array($ids) ? $ids : [] as $lid) {
            if (is_scalar($lid)) { $assigned[(string)$lid][(string)$p['id']] = ['id' => (string)$p['id'], 'name' => (string)$p['name']]; }
        }
    }
    $records = [];
    foreach ($pdo->query('SELECT production_line_id, COUNT(*) FROM ppcl_s_records WHERE production_line_id IS NOT NULL GROUP BY production_line_id')->fetchAll(PDO::FETCH_NUM) as [$lid, $n]) {
        $records[(string)$lid] = (int)$n;
    }
    $out = [];
    $rows = $pdo->query('SELECT l.id, l.name, l.code, l.building_id, l.active, b.name AS building_name
                           FROM ppcl_s_production_lines l LEFT JOIN ppcl_s_buildings b ON b.id = l.building_id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $id = (string)$r['id'];
        $out[] = [
            'id'            => $id,
            'name'          => (string)$r['name'],
            'code'          => (string)($r['code'] ?? ''),
            'building_id'   => $r['building_id'] !== null ? (string)$r['building_id'] : null,
            'building_name' => $r['building_name'] !== null ? (string)$r['building_name'] : null,
            'active'        => (int)$r['active'] === 1,
            'configs'       => array_values($assigned[$id] ?? []),
            'records'       => $records[$id] ?? 0,
        ];
    }
    usort($out, static fn(array $a, array $b): int
        => strnatcasecmp((string)$a['building_name'], (string)$b['building_name']) ?: strnatcasecmp($a['name'], $b['name']));
    return $out;
}

/** @return array{configs:int, records:int} what refers to one line */
function ppcl_struct_line_usage(PDO $pdo, string $id, bool $lock = false): array
{
    $configs = 0;
    foreach ($pdo->query('SELECT assigned_line_ids_json FROM ppcl_s_processes' . ($lock ? ' LOCK IN SHARE MODE' : ''))->fetchAll(PDO::FETCH_NUM) as [$json]) {
        $ids = ppcl_jdec($json, []);
        if (is_array($ids) && in_array($id, array_map('strval', array_filter($ids, 'is_scalar')), true)) { $configs++; }
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM ppcl_s_records WHERE production_line_id = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''));
    $st->execute([$id]);
    return ['configs' => $configs, 'records' => (int)$st->fetchColumn()];
}

/**
 * @return array{id:string, name:string, code:string, building_id:?string, active:bool}|null
 */
function ppcl_struct_line_row(PDO $pdo, string $id, bool $lock = false): ?array
{
    if ($id === '') { return null; }
    $st = $pdo->prepare('SELECT id, name, code, building_id, active FROM ppcl_s_production_lines WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) { return null; }
    return ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'code' => (string)($r['code'] ?? ''),
            'building_id' => $r['building_id'] !== null ? (string)$r['building_id'] : null, 'active' => (int)$r['active'] === 1];
}

/**
 * Create (id '') or edit a line. Operators pick a line from those of the chosen building plus the lines for all
 * buildings, so a name or a code must differ from every line offered together with it: a line for all buildings
 * from every other line, a building's line from that building's lines and the lines for all buildings.
 *
 * $newId: for a new line only - '' (the pages) = the server makes the id; api/ppcl/entities.php passes the id an
 * API client chose, after checking its form and that no line has it.
 *
 * @param array{id:string, username:string, displayName:string} $actor
 * @param array<string, mixed> $in name, code, building_id ('' = all buildings), active ('1' or absent)
 * @return array{ok:bool, error:string, id?:string, name?:string, unchanged?:bool}
 */
function ppcl_struct_line_save(PDO $pdo, array $actor, string $id, array $in, string $newId = ''): array
{
    [$name, $err] = ppcl_struct_clean_name($in['name'] ?? null);
    if ($err !== null) { return ppcl_struct_fail($err); }
    [$code, $err] = ppcl_struct_clean_code($in['code'] ?? null);
    if ($err !== null) { return ppcl_struct_fail($err); }
    $building = is_string($in['building_id'] ?? null) ? trim((string)$in['building_id']) : '';
    $active = !empty($in['active']);

    try {
        $pdo->beginTransaction();
        $bname = '';
        if ($building !== '') {
            $b = ppcl_struct_row($pdo, 'building', $building, true);
            if ($b === null) {
                $pdo->rollBack();
                return ppcl_struct_fail(__('ppcl.lines.err_building'));
            }
            $bname = $b['name'];
        }
        $old = null;
        if ($id !== '') {
            $old = ppcl_struct_line_row($pdo, $id, true);
            if ($old === null) {
                $pdo->rollBack();
                return ppcl_struct_fail(__('ppcl.lines.err_missing'));
            }
            if ($old['name'] === $name && $old['code'] === $code && $old['building_id'] === ($building !== '' ? $building : null) && $old['active'] === $active) {
                $pdo->rollBack();
                return ['ok' => true, 'error' => '', 'id' => $id, 'name' => $name, 'unchanged' => true];
            }
        }
        /* the lines offered together with this one */
        $sql = 'SELECT id, name, code FROM ppcl_s_production_lines' . ($building === '' ? '' : ' WHERE building_id = ? OR building_id IS NULL') . ' FOR UPDATE';
        $st = $pdo->prepare($sql);
        $st->execute($building === '' ? [] : [$building]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            if ((string)$o['id'] === $id) { continue; }
            if (ppcl_struct_fold((string)$o['name']) === ppcl_struct_fold($name)) {
                $pdo->rollBack();
                return ppcl_struct_fail(__('ppcl.lines.err_dup_name', ['name' => $name]));
            }
            if ($code !== '' && ppcl_struct_fold((string)($o['code'] ?? '')) === ppcl_struct_fold($code)) {
                $pdo->rollBack();
                return ppcl_struct_fail(__('ppcl.lines.err_dup_code', ['code' => $code]));
            }
        }
        $now = date('c');
        $new = ['name' => $name, 'code' => $code, 'buildingId' => $building !== '' ? $building : null, 'active' => $active];
        if ($old === null) {
            $id = $newId !== '' ? $newId : ppcl_uid('id');
            $pdo->prepare('INSERT INTO ppcl_s_production_lines (id, name, code, building_id, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $name, $code, $building !== '' ? $building : null, $active ? 1 : 0, $now, $now]);
            ppcl_struct_audit($pdo, $actor, 'line.create', 'line', $id, $name,
                $actor['username'] . ' created production line "' . $name . '"' . ($bname !== '' ? ' in ' . $bname : ' for all buildings'),
                ['pathLabel' => $bname !== '' ? $bname . ' › ' . $name : $name, 'newValue' => $new]);
        } else {
            $pdo->prepare('UPDATE ppcl_s_production_lines SET name = ?, code = ?, building_id = ?, active = ?, updated_at = ? WHERE id = ?')
                ->execute([$name, $code, $building !== '' ? $building : null, $active ? 1 : 0, $now, $id]);
            ppcl_struct_audit($pdo, $actor, 'line.update', 'line', $id, $name,
                $actor['username'] . ' updated production line "' . $old['name'] . '"' . ($old['name'] !== $name ? ' (now "' . $name . '")' : ''),
                ['pathLabel' => $bname !== '' ? $bname . ' › ' . $name : $name,
                 'oldValue' => ['name' => $old['name'], 'code' => $old['code'], 'buildingId' => $old['building_id'], 'active' => $old['active']],
                 'newValue' => $new]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        return ppcl_struct_abort($pdo, $e, 'line save');
    }
    ppcl_dispatch_webhooks($pdo, $old === null ? 'entity.created' : 'entity.updated', ['type' => 'lines', 'id' => $id, 'name' => $name]);
    if ($old !== null && $old['active'] && !$active) { ppcl_struct_line_off_requests($pdo, $id, $actor); }
    return ['ok' => true, 'error' => '', 'id' => $id, 'name' => $name];
}

/** X-10 Q14: a line switched off or deleted withdraws the approval requests still waiting on it, the operators told. */
function ppcl_struct_line_off_requests(PDO $pdo, string $lineId, array $actor): void
{
    require_once __DIR__ . '/ppcl_override_queue.php';
    ppcl_ovq_withdraw_scope($pdo, 'line', $lineId, (int)($actor['id'] ?? 0));
}

/**
 * Take a line out of use (or back): an inactive line is no longer offered for new checks; what was recorded on
 * it stays as it is.
 *
 * @param array{id:string, username:string, displayName:string} $actor
 * @return array{ok:bool, error:string, name?:string}
 */
function ppcl_struct_line_set_active(PDO $pdo, array $actor, string $id, bool $active): array
{
    try {
        $pdo->beginTransaction();
        $row = ppcl_struct_line_row($pdo, $id, true);
        if ($row === null) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.lines.err_missing'));
        }
        if ($row['active'] === $active) {
            $pdo->rollBack();
            return ['ok' => true, 'error' => '', 'name' => $row['name']];
        }
        $pdo->prepare('UPDATE ppcl_s_production_lines SET active = ?, updated_at = ? WHERE id = ?')->execute([$active ? 1 : 0, date('c'), $id]);
        ppcl_struct_audit($pdo, $actor, $active ? 'line.reactivate' : 'line.deactivate', 'line', $id, $row['name'],
            $actor['username'] . ($active ? ' reactivated' : ' deactivated') . ' production line "' . $row['name'] . '"',
            ['fieldName' => 'active', 'oldValue' => $row['active'] ? '1' : '0', 'newValue' => $active ? '1' : '0']);
        $pdo->commit();
    } catch (Throwable $e) {
        return ppcl_struct_abort($pdo, $e, 'line active');
    }
    ppcl_dispatch_webhooks($pdo, 'entity.updated', ['type' => 'lines', 'id' => $id, 'name' => $row['name'], 'active' => $active]);
    if (!$active) { ppcl_struct_line_off_requests($pdo, $id, $actor); }
    return ['ok' => true, 'error' => '', 'name' => $row['name']];
}

/**
 * Delete a line nobody refers to. A line a record was filled on, or a configuration is assigned to, is kept:
 * deactivate it instead.
 *
 * @param array{id:string, username:string, displayName:string} $actor
 * @return array{ok:bool, error:string, name?:string}
 */
function ppcl_struct_line_delete(PDO $pdo, array $actor, string $id): array
{
    try {
        $pdo->beginTransaction();
        $row = ppcl_struct_line_row($pdo, $id, true);
        if ($row === null) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.lines.err_missing'));
        }
        $use = ppcl_struct_line_usage($pdo, $id, true);
        if ($use['configs'] > 0 || $use['records'] > 0) {
            $pdo->rollBack();
            return ppcl_struct_fail(__('ppcl.lines.err_in_use', ['name' => $row['name'],
                'records' => __n('ppcl.lines.n_records', $use['records']), 'configs' => __n('ppcl.lines.n_configs', $use['configs'])]));
        }
        $pdo->prepare('DELETE FROM ppcl_s_production_lines WHERE id = ?')->execute([$id]);
        ppcl_struct_audit($pdo, $actor, 'line.delete', 'line', $id, $row['name'],
            $actor['username'] . ' deleted production line "' . $row['name'] . '"',
            ['oldValue' => ['name' => $row['name'], 'code' => $row['code'], 'buildingId' => $row['building_id'], 'active' => $row['active']]]);
        $pdo->commit();
    } catch (Throwable $e) {
        return ppcl_struct_abort($pdo, $e, 'line delete');
    }
    ppcl_dispatch_webhooks($pdo, 'entity.deleted', ['type' => 'lines', 'id' => $id]);
    ppcl_struct_line_off_requests($pdo, $id, $actor);
    return ['ok' => true, 'error' => '', 'name' => $row['name']];
}
