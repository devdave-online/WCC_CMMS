<?php
/**
 * PPCL drafts API - the SHARED drafts (ppcl_s_drafts rows with user_id NULL, one per configuration). A person's own
 * checklist in progress is a personal draft (user_id set, since 0060), written by the Execute page only and never
 * read or touched here.
 *
 * GET    — all shared drafts, or ?processId=                                        (ppcl.view)
 * POST   — save the shared draft { processId, draft }; PUT is the same
 *          a new one: ppcl.execute - its starter is the caller (started_by, 0065)
 *          an existing one: its starter (still holding ppcl.execute), or ppcl.records.void (Supervisor and up)
 *          200 { message }; 400 no processId / draft; 403 the rule; 404 no such configuration
 * DELETE — ?processId= or body { processId }: the same rule as changing one          200 { message }; 403
 *
 * Who may (OP-55, David 2026-10-14): "Only the person who started a shared draft, or Supervisor and up, may change or
 * delete it." It was ppcl.view alone, so every role - a viewer included - could overwrite or delete anybody's shared
 * draft. A draft that existed before 0065 has no known starter: only a ppcl.records.void holder may change it.
 * Creating, changing and deleting are audited (draft.create / draft.update / draft.delete, the configuration's id).
 */
require_once __DIR__ . '/db.php';

/** Whether $u may change or delete the shared draft $d: its starter (with ppcl.execute), or a ppcl.records.void holder. */
function ppcl_shared_draft_may_change(array $u, array $d): bool
{
    if (ppcl_user_has_perm($u, 'ppcl.records.void')) return true;
    $starter = (string)($d['started_by'] ?? '');
    return $starter !== '' && $starter === (string)($u['id'] ?? '') && ppcl_user_has_perm($u, 'ppcl.execute');
}

/** The processId of a request (body, then query): a configuration id as the hierarchy stores them, or '' */
function ppcl_shared_draft_pid(array $input, bool $queryToo): string
{
    $pid = $input['processId'] ?? ($queryToo ? ($_GET['processId'] ?? '') : '');
    return is_string($pid) && strlen($pid) <= 64 ? trim($pid) : '';
}

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    // This file had no permission call of any kind: read, write and delete on
    // ppcl_s_drafts were all open to anonymous callers. Audit 2026-09-06.
    $u = ppcl_require_perm('ppcl.view');
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $pid = $_GET['processId'] ?? '';
        if (!is_string($pid)) ppcl_err('processId must be a string');
        if ($pid !== '') {
            /* the shared (studio) draft only: since 0060 personal drafts (user_id set) belong to their owner */
            $stmt = $pdo->prepare('SELECT payload_json FROM ppcl_s_drafts WHERE process_id = ? AND user_id IS NULL');
            $stmt->execute([$pid]);
            $row = $stmt->fetch();
            ppcl_ok(['draft' => $row ? ppcl_jdec($row['payload_json'], null) : null]);
        }
        $drafts = [];
        foreach ($pdo->query('SELECT process_id, payload_json FROM ppcl_s_drafts WHERE user_id IS NULL')->fetchAll() as $r) {
            $drafts[$r['process_id']] = ppcl_jdec($r['payload_json'], []);
        }
        ppcl_ok(['drafts' => $drafts]);
    }

    if ($method === 'POST' || $method === 'PUT' || $method === 'DELETE') {
        $input = ppcl_json_input();
        $del = $method === 'DELETE';
        $pid = ppcl_shared_draft_pid($input, $del);
        $draft = $input['draft'] ?? null;
        if ($del && $pid === '') ppcl_err('processId required');
        if (!$del && ($pid === '' || !is_array($draft))) ppcl_err('processId and draft required');
        $who = (string)($u['username'] ?? 'user');

        $refusal = null;
        $message = $del ? 'Draft deleted' : 'Draft saved';
        $pdo->beginTransaction();
        try {
            /* the shared row of this configuration, locked (or the gap where it would go, so two first saves cannot
               both insert) - the rule is decided on what is stored now */
            $st = $pdo->prepare('SELECT draft_id, started_by, started_by_name FROM ppcl_s_drafts WHERE process_id = ? AND user_id IS NULL FOR UPDATE');
            $st->execute([$pid]);
            $cur = $st->fetch(PDO::FETCH_ASSOC);
            $cfg = $pdo->prepare('SELECT name FROM ppcl_s_processes WHERE id = ?');
            $cfg->execute([$pid]);
            $cfgName = $cfg->fetchColumn();
            $label = is_string($cfgName) && $cfgName !== '' ? $cfgName : $pid;
            $starterMeta = $cur ? ['startedBy' => $cur['started_by'], 'startedByName' => $cur['started_by_name']] : [];
            $audit = static function (string $action, string $summary, array $meta = []) use ($pdo, $u, $pid, $label): void {
                ppcl_audit_log($pdo, [
                    'userId' => $u['id'] ?? null, 'username' => $u['username'] ?? null, 'displayName' => $u['displayName'] ?? null,
                    'action' => $action, 'entityType' => 'draft', 'entityId' => $pid, 'entityLabel' => $label,
                    'summary' => $summary, 'meta' => $meta !== [] ? $meta : null,
                ]);
            };

            if ($del && !$cur) {
                $message = 'Nothing to delete: there is no shared draft for this configuration';
            } elseif (!$del && !$cur) {
                if (!ppcl_user_has_perm($u, 'ppcl.execute')) {
                    $refusal = ['Permission denied: starting a shared draft needs ppcl.execute', 403];
                } elseif ($cfgName === false) {
                    $refusal = ['Configuration not found', 404];
                } else {
                    $pdo->prepare('INSERT INTO ppcl_s_drafts (process_id, payload_json, updated_at, started_by, started_by_name) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$pid, ppcl_jenc($draft), date('c'), (string)($u['id'] ?? ''), (string)($u['displayName'] ?? $u['username'] ?? '')]);
                    $audit('draft.create', $who . ' started the shared draft of ' . $label);
                }
            } elseif (!ppcl_shared_draft_may_change($u, $cur)) {
                $refusal = [(string)($cur['started_by'] ?? '') === ''
                    ? 'Permission denied: the starter of this shared draft is not known, so only a Supervisor (ppcl.records.void) may ' . ($del ? 'delete' : 'change') . ' it'
                    : 'Permission denied: only the person who started this shared draft, or a Supervisor (ppcl.records.void), may ' . ($del ? 'delete' : 'change') . ' it', 403];
            } else {
                $asStarter = (string)($cur['started_by'] ?? '') !== '' && (string)$cur['started_by'] === (string)($u['id'] ?? '');
                $how = $asStarter ? ' (its starter)' : ' (ppcl.records.void)';
                if ($del) {
                    $pdo->prepare('DELETE FROM ppcl_s_drafts WHERE draft_id = ?')->execute([(int)$cur['draft_id']]);
                    $audit('draft.delete', $who . ' deleted the shared draft of ' . $label . $how, $starterMeta);
                } else {
                    $pdo->prepare('UPDATE ppcl_s_drafts SET payload_json = ?, updated_at = ? WHERE draft_id = ?')
                        ->execute([ppcl_jenc($draft), date('c'), (int)$cur['draft_id']]);
                    $audit('draft.update', $who . ' changed the shared draft of ' . $label . $how, $starterMeta);
                }
            }
            if ($refusal !== null) { $pdo->rollBack(); } else { $pdo->commit(); }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        if ($refusal !== null) ppcl_err($refusal[0], $refusal[1]);
        ppcl_ok(['message' => $message]);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
