<?php
/**
 * PPCL records API
 * GET    — list records (optional filters: q, status, lineId, from, to, includeVoided)
 * POST   — register a COMPLETE checklist, decided by the server (ppcl.execute; inc/ppcl_execute.php
 *          ppcl_exe_submission / ppcl_exe_register_submission). Body:
 *            { processId, lineId, readings: { <setId>: { <paramId>: {value, samples, comment} } } (or keyed by paramId),
 *              approvals: { <paramId>: "<approval from verifyApprover>" | {token, reason} },
 *              meta: { batch, shift, notes, reaction, startedAt, completedAt },
 *              signature: "data:image/png;base64,..." (the record's sign-off),
 *              setSignatures: { <setId>: "<png>" } (the person filling the set in),
 *              approverSignatures: { <setId>: "<png>" | { <engineer username or user id>: "<png>" } } (OP-12),
 *              id?: <your id for this submission - a retry with it answers 409>, configRevision? }
 *          or the studio's record { record: {hierarchy.processId, productionLineId, parameterResults[], batchOrLotNumber,
 *          startedAt, timestamp, reactionNote, signature, setResults[].signature (read when it is a valid PNG), ...} }.
 *          Signatures are mandated per set by its "must sign" tick, and for the record by the configuration's "sign off
 *          the record" tick - or not used at all: a drawing sent for an unticked set is not read. A status, number,
 *          overall result or "filled by" the caller sends is ignored.
 *          201 { record, recordNumber, overallStatus, statuses } - the record's setResults[] carry signature (the set's
 *          own drawing or null), signedAt and approverSignatures[] {userId, username, displayName, signedAt, signature,
 *          paramIds}; overRate {flagged, count, expected, allowance, limit, day, mode} only when the registration is
 *          above the configuration's daily limit (accepted all the same, inc/ppcl_overrate.php).
 *          400 malformed (also setSignatures / approverSignatures not an object), 403 permission, 404 unknown
 *          configuration / line, 409 line not active / not assigned / another revision / already registered,
 *          422 a rule (readings, approvals, reaction note, batch, times; a set id the configuration does not have, a
 *          drawing that is not a PNG of at most 200 KB, an engineer drawing for a set with no approval, one drawing for
 *          a set several engineers approved; every required signature that is missing, in ONE message: "Signatures
 *          missing: set X (the person filling it in); set X (engineer N); the record's sign-off. ...") - the message
 *          names it.
 * PATCH  — void record (body: { id, reason }) - ppcl.records.void. The record page's rules (OP-53, 2026-10-14;
 *          inc/ppcl_records.php ppcl_records_void()): a reason of 5-500 characters, who voided is stored, audited
 *          record.void and announced record.voided once. 200 { record, noteAdded: false, message: "Record voided" }.
 *          A record that is ALREADY void is not voided again: the void (reason, time, who) stays as it was and the
 *          request's reason is added to the record's void history as a note ("added later by <name> at <server
 *          time>", ppcl_records_add_void_note(), audited record.void_note, no webhook) -
 *          200 { record, noteAdded: true, note: {id, note, by, byUsername, byName, byUserId, at}, voidNotes: [...], message }.
 *          400 no id / no reason / unknown action, 401, 403 (no ppcl.records.void, CSRF), 404 no such record,
 *          422 a reason shorter than 5 or longer than 500 characters (nothing stored).
 * DELETE — hard-delete only if already voided (body/query: id) - ppcl.data
 */
require_once __DIR__ . '/db.php';

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        // Login required. This was previously an "optional login" check written as
        // if ($u && !perm) - which meant an anonymous caller ($u === null) skipped the
        // permission test entirely and received every record. Audit 2026-09-06.
        $u = ppcl_require_login();
        if (!ppcl_user_has_perm($u, 'ppcl.records.view') && !ppcl_user_has_perm($u, 'ppcl.execute')) {
            ppcl_err('Permission denied', 403);
        }
        $q = trim($_GET['q'] ?? '');
        $status = trim($_GET['status'] ?? '');
        $lineId = trim($_GET['lineId'] ?? '');
        $from = trim($_GET['from'] ?? '');
        $to = trim($_GET['to'] ?? '');
        $includeVoided = isset($_GET['includeVoided']) && $_GET['includeVoided'] !== '0';
        $limit = min(5000, max(1, (int)($_GET['limit'] ?? 1000)));

        $sql = 'SELECT payload_json FROM ppcl_s_records WHERE 1=1';
        $params = [];
        if (!$includeVoided) {
            $sql .= ' AND voided = 0';
        }
        if ($status !== '') {
            $sql .= ' AND overall_status = ?';
            $params[] = $status;
        }
        if ($lineId !== '') {
            $sql .= ' AND production_line_id = ?';
            $params[] = $lineId;
        }
        if ($from !== '') {
            $sql .= ' AND completed_at >= ?';
            $params[] = $from . (strlen($from) <= 10 ? 'T00:00:00' : '');
        }
        if ($to !== '') {
            $sql .= ' AND completed_at <= ?';
            $params[] = $to . (strlen($to) <= 10 ? 'T23:59:59' : '');
        }
        $sql .= ' ORDER BY completed_at DESC, record_number DESC LIMIT ' . (int)$limit;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $records = [];
        foreach ($stmt->fetchAll() as $row) {
            $rec = ppcl_jdec($row['payload_json'], null);
            if (!is_array($rec)) continue;
            if ($q !== '') {
                $blob = strtolower(json_encode($rec, JSON_UNESCAPED_UNICODE));
                if (strpos($blob, strtolower($q)) === false) continue;
            }
            $records[] = $rec;
        }
        ppcl_ok(['records' => $records, 'count' => count($records)]);
    }

    if ($method === 'POST') {
        /* A34: a PPCL record is a production quality record with a 15-year retention, so it
           must have an identified author. This branch used to accept anonymous writes for
           unattended shop-floor devices - the permission test ran only `if ($u)`, so a
           caller with no session skipped it entirely, and because it never reached
           ppcl_require_login() it was also the one PPCL write outside A18's CSRF check.

           Unattributable records fail ISO 9001 7.5.3 and 21 CFR 11.10(e) alike, so the
           anonymous path is closed. Devices are NOT expected to log in: PPCL already
           supports API keys (X-API-Key, or Authorization: ApiKey), resolved against
           ppcl_s_api_keys with per-key permissions and a last_used_at stamp. A key gives
           the device its own identity in the trail, and authType 'api_key' is exempt from
           CSRF for the right reason rather than by accident. Closed 2026-09-10. */
        $u = ppcl_current_user();
        if (!$u) {
            /* the keys are issued on the PPCL Integrations page since the rebuild (2026-10-13); this named the old
               studio's Accounts tab (decision 6, 2026-10-14) */
            ppcl_err('Authentication required to register a record. Unattended devices should '
                . 'send an API key as "X-API-Key: <token>" or "Authorization: ApiKey <token>"; '
                . 'keys are issued on the PPCL Integrations page (/_ppcl/integrations.php) and need the '
                . 'ppcl.execute permission.', 401);
        }
        if (!ppcl_user_has_perm($u, 'ppcl.execute')) {
            ppcl_err('Permission denied: this account or key lacks ppcl.execute, which is '
                . 'required to register a record.', 403);
        }
        ppcl_require_csrf_if_cookie_auth($u);

        /* SERVER-AUTHORITATIVE (David, 2026-10-14). This stored the record as the device sent it - its number,
           PASS/FAIL per parameter, overall result and "filled by" - and checked only the engineer approvals (the
           A34 author stamp and the 2026-10-13 approval check were the first two steps). It now registers exactly
           like the run page (_ppcl/execute.php): the caller sends what was measured, the server checks the
           configuration and its line, judges every reading with the page's functions, demands a valid approval for
           every out-of-limit value, numbers the record with the page's allocator under the lock and stamps
           filled-by / registered-by from the authenticated caller (a person, or the device's API key). Whatever
           status, number, result or name the caller sends is not read. inc/ppcl_execute.php, "the device API". */
        require_once dirname(__DIR__, 2) . '/inc/ppcl_execute.php';
        wcc_i18n_boot('en');   /* the device API answers in English, as every PPCL API answer does */
        $raw = (string)file_get_contents('php://input', false, null, 0, PPCL_EXE_BODY_MAX + 1);
        if (strlen($raw) > PPCL_EXE_BODY_MAX) {
            ppcl_err('The request is too large: at most ' . (int)(PPCL_EXE_BODY_MAX / 1048576) . ' MB.', 413);
        }
        $input = json_decode($raw, true);
        if (!is_array($input)) {
            ppcl_err('Invalid record payload: the body must be a JSON object.');
        }
        $sub = ppcl_exe_submission($input);
        if (!$sub['ok']) {
            ppcl_err((string)$sub['error'], (int)$sub['status']);
        }
        $actor = ppcl_exe_api_actor($pdo, $u);
        if ($actor === null) {
            ppcl_err('Permission denied: this account cannot register a record.', 403);
        }
        $res = ppcl_exe_register_submission($pdo, $actor, $sub['sub']);
        if (!$res['ok']) {
            ppcl_err((string)$res['error'], (int)$res['status'], array_intersect_key($res, array_flip(['errors', 'needApproval', 'recordNumber'])));
        }
        $rec = $res['record'];

        /* recorded after the fact: never refused, but what the qualification check finds is logged (People &
           Competence) - for a person (a CMMS session or a module token); a device key is not a person and has no
           qualifications. The configuration, as the run page records it (a PPCL line id is not a CMMS line). */
        if ((int)$actor['userId'] > 0) {
            require_once dirname(__DIR__, 2) . '/inc/pcm_gate.php';
            pcm_gate_recorded($pdo, (int)$actor['userId'], ['process_id' => (string)($rec['hierarchy']['processId'] ?? '')],
                              'ppcl.record', (string)$rec['recordNumber']);
        }
        $statuses = [];
        foreach ($rec['parameterResults'] as $pr) { $statuses[(string)$pr['paramId']] = (string)$pr['status']; }
        ppcl_ok(['record' => $rec, 'recordNumber' => $rec['recordNumber'], 'overallStatus' => $rec['overallStatus'], 'statuses' => $statuses,
                 'message' => 'Record archived to MySQL'], 201);
    }

    if ($method === 'PATCH') {
        // Voiding a record rewrites its payload and can turn a PASS into a FAIL. It ran
        // with no authentication at all until 2026-09-08: an anonymous PATCH reached the
        // SELECT and answered "Record not found", which is the database talking. The GET
        // branch above was fixed for the sibling defect on 09-06; this one was missed.
        $u = ppcl_require_login();
        /* ppcl.records.void (David, 2026-10-14; Supervisor and Admin by default, granted per account in People &
           Competence). It was ppcl.execute or ppcl.override.approve, so every operator could void any record. */
        if (!ppcl_user_has_perm($u, 'ppcl.records.void')) {
            ppcl_err('Permission denied: voiding a record needs the ppcl.records.void permission', 403);
        }
        $input = ppcl_json_input();
        $action = $input['action'] ?? 'void';
        $id = $input['id'] ?? '';
        if (!is_string($id) || $id === '') ppcl_err('Record id required');

        if ($action === 'void') {
            $reason = $input['reason'] ?? '';
            if (!is_string($reason) || trim($reason) === '') ppcl_err('Void reason required');
            /* OP-53 (David, 2026-10-14): the record page's void, not a copy of it. This branch rewrote the payload
               itself: a void record was voided again with the new reason and time over the first, any reason of one
               character was taken, who voided was not stored, and each repeat was audited and announced as a new
               void. A second void now leaves the void alone and keeps its reason as a note in the void history. */
            require_once dirname(__DIR__, 2) . '/inc/i18n.php';
            require_once dirname(__DIR__, 2) . '/inc/ppcl_records.php';
            wcc_i18n_boot('en');   /* the API answers in English, as every PPCL API answer does */
            $r = ppcl_records_void($pdo, $u, $id, $reason);
            if ($r['ok']) {
                ppcl_ok(['record' => ppcl_record_get($pdo, $id)['rec'] ?? null, 'noteAdded' => false, 'message' => 'Record voided']);
            }
            if ($r['code'] === 'already_void') {
                $n = ppcl_records_add_void_note($pdo, $u, $id, $reason);
                if ($n['ok']) {
                    ppcl_ok(['record' => ppcl_record_get($pdo, $id)['rec'] ?? null, 'noteAdded' => true, 'note' => $n['note'],
                             'voidNotes' => ppcl_record_void_notes($pdo, $id),
                             'message' => 'The record was already void: the void is unchanged, and the reason was added to its void history as a note']);
                }
                $r = ['code' => $n['code'], 'error' => $n['error']];
            }
            /* not_void: the record was voided and then un-voided between the two calls - nothing does that today */
            $status = ['perm' => 403, 'reason' => 422, 'not_found' => 404, 'not_void' => 409][$r['code']] ?? 400;
            ppcl_err($r['code'] === 'not_found' ? 'Record not found' : $r['error'], $status);
        }

        ppcl_err('Unknown action');
    }

    if ($method === 'DELETE') {
        // Permanent removal of an archived quality record, in a module whose own health
        // endpoint reports retention_years: 15. It was reachable anonymously.
        //
        // Deliberately NOT ppcl.execute: resolved through rbac.php, ppcl.execute is held by
        // every level from Operator upward, so gating on it would let an Operator destroy a
        // compliance record. A deletion that cannot be undone is data administration.
        // Voiding - which retains the record - needs ppcl.records.void since 2026-10-14.
        $u = ppcl_require_login();
        /* ppcl.data since 0058: deleting a quality record is data administration, not configuration */
        if (!ppcl_user_has_perm($u, 'ppcl.data')) {
            ppcl_err('Permission denied: cannot delete records', 403);
        }
        $input = ppcl_json_input();
        $id = $input['id'] ?? ($_GET['id'] ?? '');
        if (!is_string($id) || $id === '') ppcl_err('Record id required');
        $stmt = $pdo->prepare('SELECT voided FROM ppcl_s_records WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) ppcl_err('Record not found', 404);
        if (!(int)$row['voided']) ppcl_err('Only voided records can be hard-deleted', 400);
        /* the record page's delete (OP-17): the record and its attachments, rows and files, audited and announced.
           It re-checks under a row lock, so a record un-found or un-voided since the checks above answers 409. */
        require_once dirname(__DIR__, 2) . '/inc/i18n.php';
        require_once dirname(__DIR__, 2) . '/inc/ppcl_records.php';
        $r = ppcl_records_delete($pdo, $u, $id);
        if (!$r['ok']) ppcl_err($r['error'], 409);
        ppcl_ok(['message' => 'Record deleted']);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
