<?php
/**
 * Process Parameters (PPCL) - run a checklist and register the record (rebuild of 2026-10-13, replacing the
 * studio's Execute tab). ppcl.execute.
 *
 * SERVER-AUTHORITATIVE (David): the browser sends readings only. The server resolves the configuration's
 * parameters for the chosen line, judges every reading, demands an engineer's approval for every out-of-limit
 * value, numbers the record, stamps who filled it in from the signed-in account and checks the signature - all in
 * inc/ppcl_execute.php. The live in/out-of-limit colouring in js/ppcl-execute.js only mirrors that rule.
 *
 *   GET  ?building=&line=                 1. where: building -> line -> configuration
 *   GET  ?line=L&process=P[&resume=1]     2. checks for the current set / 3. sign-off once every set is complete
 *   GET  ?done=<record id>                the record number and a link to it
 *   POST (JSON) {action: save|complete_set|approve|register|pin, process, line, set, readings, meta, signature,
 *               pinned, ...} -> {ok, error}
 *   POST (form) action=discard            throw this person's unfinished checklist away (PRG)
 *
 * The person's checklist in progress is kept on the server (ppcl_s_drafts, one per configuration and person,
 * migration 0060), autosaved as they type; it is offered back when they return and deleted on registration.
 * The qualification check (People & Competence) runs before the first reading is kept: a block stops the person
 * here, a warning is shown and recorded.
 *
 * Signatures (OP-12): a set ticked "must sign" shows a pad on its own screen and is signed before moving on; an
 * engineer approving a value of such a set draws in the approval dialog; the sign-off shows a pad only when the
 * configuration says "sign off the record". Unticked: no pad. Missing ones are named before submitting and refused
 * by the server. Pins (OP-15): the person's own, toggled beside the configuration's name (JSON action "pin").
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.execute');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppcl.php';
require_once __DIR__ . '/../inc/ppcl_execute.php';

$pdo   = get_wcc_db_connection();
$actor = ppcl_exe_actor($pdo, (int)$_SESSION['user_id']);
if ($actor === null) { http_response_code(403); exit; }
$here = '/_ppcl/execute.php';
$idOk = static fn(string $s): bool => $s !== '' && strlen($s) <= 64;

/* ------------------------------------------------------------------ writes */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        $raw = (string)file_get_contents('php://input', false, null, 0, PPCL_EXE_BODY_MAX + 1);
        if (strlen($raw) > PPCL_EXE_BODY_MAX) {
            http_response_code(413);
            echo json_encode(['ok' => false, 'error' => __('ppcl.execute.err_too_large')], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $body = json_decode($raw, true);
        $body = is_array($body) ? $body : [];
        wcc_csrf_require_json(isset($body['csrf']) && is_string($body['csrf']) ? $body['csrf'] : null);
        try {
            $r = match ((string)($body['action'] ?? '')) {
                'save'         => ppcl_exe_action_save($pdo, $actor, $body),
                'complete_set' => ppcl_exe_action_complete($pdo, $actor, $body),
                'approve'      => ppcl_exe_action_approve($pdo, $actor, $body),
                'request'      => ppcl_exe_action_request($pdo, $actor, $body),   /* X-10: ask an engineer, go on */
                'remeasure'    => ppcl_exe_action_remeasure($pdo, $actor, $body), /* X-10 Q12: a rejected value of a completed set, measured again */
                'withdraw_request' => (static function () use ($pdo, $actor, $body): array {
                    $w = ppcl_ovq_withdraw($pdo, (int)($body['requestId'] ?? 0), (int)$actor['userId'], 'operator');
                    return $w['ok'] ? ['ok' => true, 'status' => 200] : ['ok' => false, 'status' => $w['code'], 'error' => ppcl_ovq_error_text($w['error']), 'reason' => $w['error']];
                })(),
                'register'     => ppcl_exe_action_register($pdo, $actor, $body),
                'pin'          => ppcl_exe_action_pin($pdo, $actor, $body),
                default        => ['ok' => false, 'status' => 422, 'error' => __('ppcl.execute.err_action')],
            };
        } catch (Throwable $e) {
            error_log('[WCC ppcl execute] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            $r = ['ok' => false, 'status' => 500, 'error' => __('ppcl.execute.err_server')];
        }
        http_response_code((int)($r['status'] ?? (!empty($r['ok']) ? 200 : 422)));
        $out = array_intersect_key($r, array_flip(['ok', 'error', 'errors', 'needApproval', 'done', 'savedAt', 'approver',
                                                   'paramId', 'recordId', 'recordNumber', 'overallStatus', 'pinned', 'signatureMissing', 'signatureGaps',
                                                   'request', 'waiting', 'reason', 'history']));   /* X-10, OP-112 */
        $out['ok'] = !empty($r['ok']);
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        exit;
    }
    wcc_csrf_require($_POST['csrf'] ?? null);
    $pid = (string)($_POST['process'] ?? '');
    $lid = (string)($_POST['line'] ?? '');
    if (($_POST['action'] ?? '') === 'discard' && $idOk($pid)) {
        ppcl_exe_action_discard($pdo, $actor, $pid);
        $_SESSION['ppcl_notice'] = ['ok', __('ppcl.execute.discarded')];
    }
    $back = (string)($_POST['back'] ?? '');
    $q = $back === 'here' && $idOk($pid) && $idOk($lid) ? ['line' => $lid, 'process' => $pid] : ($idOk($lid) ? ['line' => $lid] : []);
    header('Location: ' . $here . ($q ? '?' . http_build_query($q) : ''));
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
unset($_SESSION['ppcl_notice']);

/* ------------------------------------------------------------------ what to show */
$g = static fn(string $k): string => is_string($_GET[$k] ?? null) && strlen((string)$_GET[$k]) <= 64 ? trim((string)$_GET[$k]) : '';
$buildingId = $g('building');
$lineId     = $g('line');
$processId  = $g('process');
$doneId     = $g('done');

$state = 'where';       /* where | done | restore | other_line | revision | checks | signoff */
$done = null; $line = null; $proc = null; $draft = null; $gate = null; $all = null;
$err = null;

if ($doneId !== '') {
    $st = $pdo->prepare('SELECT id, record_number, overall_status, production_line_id, payload_json FROM ppcl_s_records WHERE id = ?');
    $st->execute([$doneId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $rec = is_array($row) ? ppcl_jdec((string)$row['payload_json'], []) : [];
    if (is_array($row) && (string)($rec['registeredByUserId'] ?? '') === $actor['id']) {
        $done = ['id' => (string)$row['id'], 'number' => (string)$row['record_number'], 'status' => (string)$row['overall_status'],
                 'line' => (string)$row['production_line_id'], 'years' => (int)($rec['retentionYears'] ?? 15), 'over' => ppcl_rate_of_record($rec)];
        $state = 'done';
    }
}
if ($state !== 'done') {
    $line = ppcl_exe_line($pdo, $lineId);
    if ($lineId !== '' && $line === null) { $err = __('ppcl.execute.err_context'); }
    if ($line !== null && $buildingId === '') { $buildingId = (string)($line['building_id'] ?? ''); }
    if ($line !== null && $processId !== '') {
        $ctx = ppcl_exe_context($pdo, $processId, (string)$line['id']);
        if (!$ctx['ok']) { $err = (string)$ctx['error']; }
        else {
            $proc = $ctx['proc'];
            $draft = ppcl_exe_draft_get($pdo, (string)$proc['id'], $actor['userId']);
            if ($draft !== null) {
                if ((string)($draft['lineId'] ?? '') !== (string)$line['id'])               { $state = 'other_line'; }
                elseif ((int)($draft['configRevision'] ?? 0) !== (int)$proc['revision'])     { $state = 'revision'; }
                elseif (!isset($_GET['resume']))                                             { $state = 'restore'; }
                else {
                    $state = (int)($draft['currentSet'] ?? 0) >= count($proc['sets']) ? 'signoff' : 'checks';
                    $gate = pcm_gate_check($pdo, $actor['userId'], ['process_id' => (string)$proc['id']]);   /* a resumed run warns too; nothing is recorded by looking */
                }
            } else {
                $run = ppcl_exe_run($pdo, $actor, $proc, $line, false);
                $gate = $run['gate'] ?? null;
                $state = 'checks';
            }
        }
    }
}

/* data of each state */
$buildings = $state === 'where' ? ppcl_exe_buildings($pdo) : [];
$lines     = $state === 'where' ? ppcl_exe_lines($pdo, $buildingId) : [];
$configs   = $state === 'where' && $line !== null ? ppcl_exe_configs_for_line($pdo, (string)$line['id'], $actor['userId']) : [];
$recent    = $state === 'where' && $line !== null ? ppcl_exe_recent_configs($pdo, (string)$line['id'], $configs) : [];
$myDrafts  = $state === 'where' ? ppcl_exe_drafts_of($pdo, $actor['userId']) : [];
$lineNames = [];
if ($myDrafts !== []) {
    foreach ($pdo->query('SELECT id, name, code FROM ppcl_s_production_lines')->fetchAll(PDO::FETCH_ASSOC) as $l) { $lineNames[(string)$l['id']] = ppcl_exe_line_label($l); }
}

$setIdx = $draft !== null ? (int)($draft['currentSet'] ?? 0) : 0;
$set = null; $params = []; $setDraft = []; $trend = []; $approvedNow = [];
if ($state === 'checks' && $proc !== null && $line !== null) {
    $set = $proc['sets'][$setIdx];
    $params = ppcl_exe_effective($proc, (string)$line['id'], $set);
    $setDraft = $draft !== null ? ppcl_exe_set_draft($draft, $set['id']) : [];
    $trend = ppcl_exe_trend($pdo, (string)$proc['id']);
    /* approvals the server holds that still cover the reading entered - the page shows "approved by" for them */
    foreach ($params as $p) {
        $ap = $setDraft['approvals'][$p['id']] ?? null;
        $rd = $setDraft['readings'][$p['id']] ?? null;
        if (!is_array($ap) || !is_array($rd)) { continue; }
        $j = ppcl_exe_judge($p, $rd);
        if ($j['approvalValue'] !== null && ppcl_exe_approval_valid($pdo, (string)($ap['token'] ?? ''), $actor['id'], (string)$proc['id'], (string)$p['id'], (string)$j['approvalValue']) !== null) {
            $approvedNow[$p['id']] = ['value' => $j['approvalValue'], 'by' => (string)($ap['byName'] ?? $ap['by'] ?? '')];
        }
    }
}
$sigRows = []; $sigGaps = [];
if ($state === 'signoff' && $proc !== null && $line !== null && $draft !== null) {
    /* judged as registering judges it: with the engineers' approvals from the queue merged in (X-10). On the bare draft an
       approval that arrived after the last set was completed showed as Fail and "needs approval" while the record
       registered fine (found 2026-10-28) */
    $signDraft = ppcl_ovq_merge_draft($pdo, $actor, $proc, (string)$line['id'], $draft);
    $all = ppcl_exe_evaluate_all($pdo, $actor, $proc, (string)$line['id'], $signDraft);
    /* the signatures of the ticked sets, as the record will carry them, and what is still missing (the record's own
       sign-off is checked on the pad before submitting) */
    foreach ($all['sets'] as $s) {
        if (!$s['set']['requireSignature']) { continue; }
        $sdx = ppcl_exe_set_draft($signDraft, (string)$s['set']['id']);
        $have = is_array($sdx['approverSignatures'] ?? null) ? $sdx['approverSignatures'] : [];
        $engs = [];
        foreach (ppcl_exe_set_approvers($s['eval']['results']) as $aid => $ap) {
            $engs[] = ['name' => $ap['displayName'] !== '' ? $ap['displayName'] : $ap['username'], 'sig' => ppcl_exe_sig_read($have[$aid] ?? null)];
        }
        $sigRows[] = ['name' => (string)$s['set']['name'], 'own' => ppcl_exe_sig_read($sdx['signature'] ?? null), 'engineers' => $engs];
    }
    $sigGaps = ppcl_exe_signature_gaps($proc, $all, $signDraft, true);
}
/* X-10: what became of each value sent to an engineer in this run, and - on the checks page - the values of earlier
   sets still to be decided (a rejected one is measured again there, Q12) */
$runReq = []; $earlier = []; $waitingVals = [];
$runHist = $draft !== null && in_array($state, ['checks', 'signoff'], true) ? ppcl_hist_run($pdo, $actor, $draft) : [];   /* OP-112 */
if (in_array($state, ['checks', 'signoff'], true) && $proc !== null && $line !== null && $draft !== null) {
    $runReq = ppcl_ovq_run_state($pdo, (int)$actor['userId'], (string)$proc['id'], (string)$line['id'], (string)($draft['startedAt'] ?? ''));
    foreach ($runReq as $k => $rq) { if ($rq['status'] === 'pending') { $waitingVals[$k] = (string)$rq['value']; } }
    $viewDraft = ppcl_ovq_merge_draft($pdo, $actor, $proc, (string)$line['id'], $draft);
    $doneSets = $state === 'signoff' ? count($proc['sets']) : $setIdx;
    for ($si = 0; $si < $doneSets; $si++) {
        $sx = $proc['sets'][$si];
        $evx = ppcl_exe_evaluate_set($pdo, $actor, $proc, (string)$line['id'], $sx, ppcl_exe_set_draft($viewDraft, (string)$sx['id']));
        $px = [];
        foreach (ppcl_exe_effective($proc, (string)$line['id'], $sx) as $pp) { $px[$pp['id']] = $pp; }
        foreach ($evx['needApproval'] as $na) {
            $pp = $px[$na['paramId']] ?? null;
            if ($pp === null) { continue; }
            $earlier[] = $na + ['set' => $si, 'sampleCount' => (int)$pp['sampleCount'], 'sign' => (bool)$sx['requireSignature'], 'type' => $pp['type']];
        }
    }
    if ($state === 'checks' && $set !== null) {   /* approvals from the queue show as "approved by" like the device's */
        $vsd = ppcl_exe_set_draft($viewDraft, (string)$set['id']);
        foreach ($params as $p) {
            $ap = $vsd['approvals'][$p['id']] ?? null;
            $rd = $vsd['readings'][$p['id']] ?? null;
            if (isset($approvedNow[$p['id']]) || !is_array($ap) || !is_array($rd)) { continue; }
            $j = ppcl_exe_judge($p, $rd);
            if ($j['approvalValue'] !== null && ppcl_exe_approval_valid($pdo, (string)($ap['token'] ?? ''), $actor['id'], (string)$proc['id'], (string)$p['id'], (string)$j['approvalValue']) !== null) {
                $approvedNow[$p['id']] = ['value' => $j['approvalValue'], 'by' => (string)($ap['byName'] ?? $ap['by'] ?? '')];
            }
        }
    }
}
$sigSets = [];
if ($proc !== null) { foreach ($proc['sets'] as $sx) { if ($sx['requireSignature']) { $sigSets[(string)$sx['id']] = true; } } }
$pinned = $proc !== null && !in_array($state, ['where', 'done'], true) && ppcl_exe_is_pinned($pdo, $actor['userId'], (string)$proc['id']);
$engineers = in_array($state, ['checks', 'signoff'], true) ? ppcl_exe_engineers($pdo, $actor['userId']) : [];
$runUrl = $proc !== null && $line !== null ? $here . '?' . http_build_query(['line' => $line['id'], 'process' => $proc['id'], 'resume' => 1]) : $here;

$page_title = __('ppcl.page.execute');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-execute.css'), wcc_asset('/css/ppcl-history.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$e = static fn(mixed $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$csrf = $e(wcc_csrf_token());
$num = static fn(mixed $v): string => $v === null || $v === '' ? '—' : ppcl_approval_value($v);
$when = static fn(string $iso): string => $iso !== '' && ($t = strtotime($iso)) !== false ? wcc_date('j M Y, H:i', $t) : '—';
$local = static fn(int $ts): string => date('Y-m-d\TH:i', $ts);
/* X-10: what became of the request for one value of this run - waiting, approved, rejected (and why), ran out, withdrawn */
$reqLine = static function (string $setId, string $pid) use ($runReq, $e): string {
    $r = $runReq[$setId . '|' . $pid] ?? null;
    if ($r === null) { return ''; }
    $v = trim((string)$r['value_display'] . ' ' . (string)$r['unit']);
    $by = (string)($r['decider_name'] ?? '');
    $endTs = (int)strtotime((string)$r['expires_at']);
    /* the time alone when it is today; with the date when it is not - the 12-hour fallback can end tomorrow (2026-10-28) */
    $until = wcc_date(date('Y-m-d', $endTs) === date('Y-m-d') ? 'H:i' : 'j M, H:i', $endTs);
    $status = (string)$r['status'];
    if ($status === 'approved' && $endTs <= time()) { $status = 'approval_ran_out'; }   /* it stayed green after its shift ended */
    [$cls, $txt] = match ($status) {
        'pending'  => ['is-warn', __('ppcl.ovq.run.pending', ['value' => $v, 'until' => $until])],
        'approved' => ['is-ok', __('ppcl.ovq.run.approved', ['value' => $v, 'name' => $by])],
        'approval_ran_out' => ['is-err', __('ppcl.ovq.run.approval_ran_out', ['value' => $v, 'name' => $by])],
        'rejected' => ['is-err', (int)$r['attempt'] === 2 ? __('ppcl.ovq.run.rejected_twice', ['value' => $v, 'name' => $by, 'reason' => (string)$r['decision_reason']])
                                                         : __('ppcl.ovq.run.rejected', ['value' => $v, 'name' => $by, 'reason' => (string)$r['decision_reason']])],
        'expired'  => ['is-err', __('ppcl.ovq.run.expired', ['value' => $v])],
        default    => ['', __('ppcl.ovq.run.withdrawn', ['value' => $v, 'why' => ppcl_ovq_why_text((string)$r['withdraw_reason'])])],
    };
    $out = '<span class="pcm-chip ppcl-exe-reqstate ' . $cls . '" data-request-state="' . $e($status) . '">' . $e($txt) . '</span>';
    if ($r['status'] === 'pending') {
        $out .= ' <button type="button" class="pill-btn pill-sm" data-request="' . (int)$r['request_id'] . '" data-cn="' . WCC_CN . '" data-on-click="ppclExeWithdrawRequest(this)">'
              . __e('ppcl.ovq.withdraw') . '</button>';
    }
    return '<p class="ppcl-exe-req" data-request-for="' . $e($pid) . '">' . $out . '</p>';
};
/* OP-112: what happened with a value that was not OK; the page script renews it after a save */
$histBox = static function (string $setId, string $pid) use ($runHist, $e): string {
    $list = ppcl_hist_html($runHist[$setId . '|' . $pid] ?? []);
    return '<div class="ppcl-hist-box" data-history-for="' . $e($pid) . '"' . ($list === '' ? ' hidden' : '') . '><span class="ppcl-hist-head">' . __e('ppcl.hist.title') . '</span>' . $list . '</div>';
};
$stChip = static fn(string $s): string => '<span class="pcm-chip ' . ($s === 'PASS' ? 'is-ok' : ($s === 'FAIL' ? 'is-err' : '')) . '">'
    . __e($s === 'PASS' ? 'ppcl.execute.st_pass' : ($s === 'FAIL' ? 'ppcl.execute.st_fail' : 'ppcl.execute.st_na')) . '</span>';
$stepNo = match ($state) { 'checks', 'restore', 'other_line', 'revision' => 2, 'signoff' => 3, 'done' => 4, default => 1 };
$limitsText = static function (array $p) use ($num): string {
    $bits = [];
    if ($p['type'] === 'number' && ($p['min'] !== null || $p['max'] !== null)) { $bits[] = __('ppcl.execute.limits', ['min' => $num($p['min']), 'max' => $num($p['max'])]); }
    if ($p['type'] === 'number' && $p['step'] !== null) { $bits[] = __('ppcl.execute.step', ['step' => $num($p['step'])]); }
    if ($p['type'] === 'number' && (int)$p['sampleCount'] > 1) { $bits[] = __n('ppcl.execute.samples_n', (int)$p['sampleCount']); }
    if ($p['unit'] !== '') { $bits[] = $p['unit']; }
    if ($p['varLength'] !== null && in_array($p['type'], ['text', 'textarea'], true)) { $bits[] = __('ppcl.execute.max_chars', ['n' => (int)$p['varLength']]); }
    return implode(' · ', $bits);
};
?>
<main class="dashboard-container pcm-wrap ppcl-exe">
    <header class="pcm-head">
        <h1><?= __e('ppcl.page.execute') ?></h1>
        <p><?= __e('ppcl.execute.intro') ?></p>
    </header>

    <ol class="ppcl-exe-steps" aria-label="<?= __e('ppcl.execute.steps_label') ?>">
        <?php foreach ([1 => 'ppcl.execute.step_where', 2 => 'ppcl.execute.step_checks', 3 => 'ppcl.execute.step_signoff'] as $n => $k): ?>
            <li class="<?= $n === $stepNo ? 'is-current' : ($n < $stepNo ? 'is-done' : '') ?>"<?= $n === $stepNo ? ' aria-current="step"' : '' ?>><span class="ppcl-exe-step-n"><?= $n ?></span> <?= __e($k) ?></li>
        <?php endforeach; ?>
    </ol>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>
    <?php if ($err !== null): ?>
        <div class="pcm-notice is-err" role="alert"><?= $e($err) ?></div>
    <?php endif; ?>

<?php if ($state === 'done' && $done !== null): ?>
    <section class="pcm-panel ppcl-exe-done" aria-labelledby="ppclExeDone">
        <h2 id="ppclExeDone"><?= __e('ppcl.execute.done_title', ['number' => $done['number']]) ?> <?= $stChip($done['status']) ?></h2>
        <p><?= __e('ppcl.execute.done_body', ['years' => $done['years']]) ?></p>
        <?php if ($done['over'] !== null): $ov = $done['over']; $ovDay = strtotime((string)($ov['day'] ?? '')); ?>
            <p class="pcm-notice is-err ppcl-exe-overrate" role="status"><?= __e('ppcl.execute.done_over_rate', ['day' => $ovDay !== false ? wcc_date('j M Y', $ovDay) : (string)($ov['day'] ?? ''),
                'count' => (int)($ov['count'] ?? 0), 'expected' => (int)($ov['expected'] ?? 0), 'limit' => ppcl_rate_num($ov['limit'] ?? null)]) ?></p>
        <?php endif; ?>
        <div class="pcm-toolbar">
            <a class="pill-btn pill-info" href="/_ppcl/record.php?id=<?= rawurlencode((string)$done['id']) ?>"><?= __e('ppcl.execute.open_record') ?></a>
            <a class="pill-btn" href="<?= $e($here . '?' . http_build_query(['line' => $done['line']])) ?>"><?= __e('ppcl.execute.run_another') ?></a>
        </div>
    </section>

<?php elseif ($state === 'where'): ?>
    <section class="pcm-panel" aria-labelledby="ppclExeWhere">
        <h2 id="ppclExeWhere"><?= __e('ppcl.execute.where_title') ?></h2>
        <?php if ($buildings === [] && $lines === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.execute.nothing_set_up') ?>
                <?php if (can('ppcl.config.edit')): ?> <a href="/_ppcl/structure.php"><?= __e('ppcl.page.structure') ?></a><?php endif; ?></p>
        <?php else: ?>
        <form method="GET" action="<?= $here ?>" class="pcm-form ppcl-exe-where" id="ppclExeWhereForm">
            <label><?= __e('ppcl.execute.f_building') ?>
                <select name="building" data-cn="<?= WCC_CN ?>" data-on-change="ppclExeCascade(this)">
                    <option value=""><?= __e('ppcl.execute.all_buildings') ?></option>
                    <?php foreach ($buildings as $bid => $bn): ?><option value="<?= $e($bid) ?>"<?= $bid === $buildingId ? ' selected' : '' ?>><?= $e($bn) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('ppcl.execute.f_line') ?>
                <select name="line" data-cn="<?= WCC_CN ?>" data-on-change="ppclExeCascade(this)">
                    <option value=""><?= __e($lines === [] ? 'ppcl.execute.no_lines' : 'ppcl.execute.choose_line') ?></option>
                    <?php foreach ($lines as $l): ?><option value="<?= $e($l['id']) ?>"<?= $line !== null && (string)$l['id'] === (string)$line['id'] ? ' selected' : '' ?>><?= $e(ppcl_exe_line_label($l)) ?></option><?php endforeach; ?>
                </select></label>
            <label class="full"><?= __e('ppcl.execute.f_config') ?>
                <select name="process"<?= $line === null || $configs === [] ? ' disabled' : '' ?> aria-describedby="ppclExePinsHint">
                    <option value=""><?= __e($line === null ? 'ppcl.execute.line_first' : ($configs === [] ? 'ppcl.execute.no_configs' : 'ppcl.execute.choose_config')) ?></option>
                    <?php foreach ($configs as $c): ?><option value="<?= $e($c['id']) ?>"<?= $c['id'] === $processId ? ' selected' : '' ?><?= $c['pinned'] ? ' data-pinned="1"' : '' ?>><?= $c['pinned'] ? '📌 ' : '' ?><?= $e($c['name']) ?><?= $c['sc'] > 0 ? ' · ' . $e(__('ppcl.execute.sc_count', ['n' => $c['sc']])) : '' ?></option><?php endforeach; ?>
                </select>
                <span class="hint" id="ppclExePinsHint"><?= __e('ppcl.execute.where_hint') ?> <?= __e('ppcl.execute.pins_hint') ?></span></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e($line !== null && $configs !== [] ? 'ppcl.execute.start' : 'ppcl.execute.continue_btn') ?></button>
            </div>
        </form>
        <?php endif; ?>
    </section>

    <?php if ($recent !== []): ?>
    <section class="pcm-panel" aria-labelledby="ppclExeRecent">
        <h2 id="ppclExeRecent"><?= __e('ppcl.execute.recent_title') ?></h2>
        <ul class="ppcl-exe-quick">
            <?php foreach ($recent as $r): ?>
                <li><a class="pill-btn" href="<?= $e($here . '?' . http_build_query(['line' => $line['id'] ?? '', 'process' => $r['id']])) ?>"><?= $e($r['name']) ?></a>
                    <span class="pcm-empty"><?= __e('ppcl.execute.recent_last', ['date' => $when($r['last'])]) ?></span></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if ($myDrafts !== []): ?>
    <section class="pcm-panel" aria-labelledby="ppclExeMine">
        <h2 id="ppclExeMine"><?= __e('ppcl.execute.drafts_title') ?> <span class="pcm-chip is-info"><?= count($myDrafts) ?></span></h2>
        <ul class="ppcl-exe-quick">
            <?php foreach ($myDrafts as $d): ?>
                <li><a class="pill-btn pill-warning" href="<?= $e($here . '?' . http_build_query(['line' => $d['lineId'], 'process' => $d['processId'], 'resume' => 1])) ?>"><?= $e($d['processName']) ?></a>
                    <span class="pcm-empty"><?= $e($lineNames[$d['lineId']] ?? $d['lineId']) ?> · <?= __e('ppcl.execute.saved_on', ['date' => $when($d['savedAt'])]) ?></span></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

<?php else: /* a configuration on a line */ ?>
    <section class="pcm-panel ppcl-exe-context" aria-labelledby="ppclExeTitle">
        <p class="ppcl-exe-path"><?= $e(ppcl_exe_path_label($proc)) ?></p>
        <div class="ppcl-exe-titlerow">
            <h2 id="ppclExeTitle"><?= $e($proc['name']) ?> <span class="pcm-chip"><?= __e('ppcl.execute.config_rev', ['n' => $proc['revision']]) ?></span></h2>
            <?php /* OP-15: this person's own pin - their pins come first in the list of step 1 */ ?>
            <button type="button" class="pill-btn pill-sm ppcl-exe-pin<?= $pinned ? ' is-pinned' : '' ?>" id="ppclExePin" aria-pressed="<?= $pinned ? 'true' : 'false' ?>"
                    title="<?= __e('ppcl.execute.pin_title') ?>" data-cn="<?= WCC_CN ?>" data-on-click="ppclExePin(this)">📌 <span class="ppcl-exe-pin-text"><?= __e($pinned ? 'ppcl.execute.unpin' : 'ppcl.execute.pin') ?></span></button>
        </div>
        <p class="ppcl-exe-line">🏭 <?= $e(ppcl_exe_line_label($line)) ?> · <span class="ppcl-exe-who"><?= __e('ppcl.execute.filled_by', ['name' => $actor['displayName']]) ?></span>
            · <a href="<?= $e($here . '?' . http_build_query(['line' => $line['id']])) ?>"><?= __e('ppcl.execute.change_where') ?></a></p>
        <?php if ($proc['description'] !== ''): ?><p class="pcm-empty"><?= $e($proc['description']) ?></p><?php endif; ?>
    </section>

    <?php if (in_array($state, ['checks', 'signoff'], true) && $gate !== null && $gate['verdict'] !== 'ok'): ?><?= pcm_gate_notice_html($gate) ?><?php endif; ?>
    <?php if ($state === 'restore' || $state === 'other_line' || $state === 'revision'): ?>
    <section class="pcm-panel ppcl-exe-restore" aria-labelledby="ppclExeRestore">
        <?php if ($state === 'restore'): ?>
            <h2 id="ppclExeRestore"><?= __e('ppcl.execute.restore_title') ?></h2>
            <p><?= __e('ppcl.execute.restore_body', ['date' => $when((string)$draft['savedAt']), 'set' => min((int)$draft['currentSet'] + 1, count($proc['sets'])), 'n' => count($proc['sets'])]) ?></p>
            <div class="pcm-toolbar">
                <a class="pill-btn pill-success" href="<?= $e($runUrl) ?>"><?= __e('ppcl.execute.restore_continue') ?></a>
        <?php elseif ($state === 'other_line'): ?>
            <h2 id="ppclExeRestore"><?= __e('ppcl.execute.other_line_title') ?></h2>
            <?php $otherLine = ppcl_exe_line($pdo, (string)$draft['lineId']); ?>
            <p><?= __e('ppcl.execute.other_line_body', ['line' => $otherLine !== null ? ppcl_exe_line_label($otherLine) : (string)$draft['lineId']]) ?></p>
            <div class="pcm-toolbar">
                <?php if ($otherLine !== null): ?><a class="pill-btn pill-success" href="<?= $e($here . '?' . http_build_query(['line' => $otherLine['id'], 'process' => $proc['id'], 'resume' => 1])) ?>"><?= __e('ppcl.execute.other_line_go', ['line' => ppcl_exe_line_label($otherLine)]) ?></a><?php endif; ?>
        <?php else: ?>
            <h2 id="ppclExeRestore"><?= __e('ppcl.execute.revision_title') ?></h2>
            <p><?= __e('ppcl.execute.err_revision', ['old' => (int)($draft['configRevision'] ?? 0), 'new' => (int)$proc['revision']]) ?></p>
            <div class="pcm-toolbar">
        <?php endif; ?>
                <form method="POST" action="<?= $here ?>" id="ppclExeDiscardForm" class="pcm-inline-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="discard">
                    <input type="hidden" name="process" value="<?= $e($proc['id']) ?>"><input type="hidden" name="line" value="<?= $e($line['id']) ?>"><input type="hidden" name="back" value="here">
                    <button type="button" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('ppclExeDiscardForm', <?= __jsa('ppcl.execute.discard_confirm') ?>, <?= __jsa('ppcl.execute.discard') ?>)"><?= __e('ppcl.execute.discard') ?></button>
                </form>
            </div>
    </section>

    <?php elseif ($state === 'checks' && $set !== null): ?>
    <?php if ($earlier !== []): /* X-10 Q12: values of completed sets still to be decided - ask, or measure again */ ?>
    <section class="pcm-panel ppcl-exe-earlier" aria-labelledby="ppclExeEarlier" id="ppclExeEarlierList">
        <h2 id="ppclExeEarlier"><?= __e('ppcl.ovq.earlier_title') ?></h2>
        <p class="pcm-empty"><?= __e('ppcl.ovq.earlier_intro') ?></p>
        <ul class="ppcl-exe-renew">
        <?php foreach ($earlier as $na): ?>
            <li><strong><?= $e($na['label']) ?></strong> = <?= $e($na['value']) ?><?= (string)$na['unit'] !== '' ? ' ' . $e($na['unit']) : '' ?> · <span class="pcm-empty"><?= $e($na['setName']) ?></span>
                <?= $reqLine((string)$na['setId'], (string)$na['paramId']) ?>
                <?= $histBox((string)$na['setId'], (string)$na['paramId']) ?>
                <span class="pcm-row-actions">
                    <?php if (($waitingVals[$na['setId'] . '|' . $na['paramId']] ?? null) !== (string)$na['approvalValue']): /* already with an engineer: not offered again */ ?>
                    <button type="button" class="pill-btn pill-sm pill-warning" data-p="<?= $e($na['paramId']) ?>" data-earlier="1" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeAskApproval(this)"><?= __e('ppcl.execute.ask_engineer') ?></button>
                    <?php endif; ?>
                    <button type="button" class="pill-btn pill-sm" data-p="<?= $e($na['paramId']) ?>" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeRemeasureOpen(this)"><?= __e('ppcl.ovq.remeasure') ?></button>
                </span></li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
    <section class="pcm-panel ppcl-exe-set" aria-labelledby="ppclExeSet">
        <div class="ppcl-exe-sethead">
            <h2 id="ppclExeSet"><?= $e($set['name']) ?></h2>
            <span class="ppcl-exe-setof"><?= __e('ppcl.execute.set_of', ['i' => $setIdx + 1, 'n' => count($proc['sets'])]) ?></span>
        </div>
        <progress class="ppcl-exe-progress" max="<?= count($proc['sets']) ?>" value="<?= $setIdx ?>" aria-label="<?= __e('ppcl.execute.set_of', ['i' => $setIdx + 1, 'n' => count($proc['sets'])]) ?>"></progress>

        <form id="ppclExeChecks" class="ppcl-exe-checks" novalidate>
        <?php if ($params === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.execute.empty_set') ?></p>
        <?php endif; ?>
        <?php foreach ($params as $i => $p):
            $rd = is_array($setDraft['readings'][$p['id']] ?? null) ? $setDraft['readings'][$p['id']] : [];
            $val = $rd['value'] ?? '';
            $fid = 'ppclExeV' . $i;
            $lim = $limitsText($p);
            $hist = $trend[$p['id']] ?? []; ?>
            <fieldset class="ppcl-exe-param" data-param="<?= $e($p['id']) ?>">
                <legend>
                    <span class="ppcl-exe-label"><?= $e($p['label']) ?></span><?php if ($p['required']): ?> <abbr class="ppcl-exe-must" title="<?= __e('ppcl.execute.required') ?>">*</abbr><?php endif; ?>
                    <?php if ($p['isSpecialCharacteristic']): ?> <span class="pcm-chip is-warn" title="<?= __e('ppcl.execute.sc_title') ?>"><?= __e('ppcl.execute.sc_short') ?></span><?php endif; ?>
                    <?php if ($p['lineOverrideApplied']): ?> <span class="pcm-chip is-info"><?= __e('ppcl.execute.line_limit') ?></span><?php endif; ?>
                </legend>
                <?php if ($lim !== ''): ?><p class="ppcl-exe-limits"><?= $e($lim) ?></p><?php endif; ?>
                <?php if ($p['helpText'] !== ''): ?><p class="pcm-empty"><?= $e($p['helpText']) ?></p><?php endif; ?>
                <?php if ($p['controlMethod'] !== '' || $p['measurementMethod'] !== ''): ?>
                    <p class="ppcl-exe-method"><?= $p['controlMethod'] !== '' ? __e('ppcl.execute.control', ['m' => $p['controlMethod']]) : '' ?><?= $p['controlMethod'] !== '' && $p['measurementMethod'] !== '' ? ' · ' : '' ?><?= $p['measurementMethod'] !== '' ? __e('ppcl.execute.method', ['m' => $p['measurementMethod']]) : '' ?></p>
                <?php endif; ?>
                <div class="ppcl-exe-input">
                <?php if ($p['type'] === 'number' && (int)$p['sampleCount'] > 1):
                    $smp = is_array($rd['samples'] ?? null) ? $rd['samples'] : []; ?>
                    <div class="ppcl-exe-samples">
                        <?php for ($s = 0; $s < (int)$p['sampleCount']; $s++): ?>
                            <label><?= __e('ppcl.execute.sample_n', ['n' => $s + 1]) ?>
                                <input type="number" step="any" inputmode="decimal" enterkeyhint="next" data-p="<?= $e($p['id']) ?>" data-k="sample" data-i="<?= $s ?>" value="<?= $e(is_scalar($smp[$s] ?? null) ? (string)$smp[$s] : '') ?>"></label>
                        <?php endfor; ?>
                    </div>
                    <p class="ppcl-exe-mean"><?= __e('ppcl.execute.mean') ?> <output data-mean-for="<?= $e($p['id']) ?>">—</output></p>
                <?php elseif ($p['type'] === 'number'): ?>
                    <input id="<?= $fid ?>" type="number" step="any" inputmode="decimal" enterkeyhint="next" data-p="<?= $e($p['id']) ?>" data-k="value" value="<?= $e(is_scalar($val) ? (string)$val : '') ?>" aria-label="<?= $e($p['label']) ?>">
                <?php elseif ($p['type'] === 'textarea'): ?>
                    <textarea id="<?= $fid ?>" rows="2" data-p="<?= $e($p['id']) ?>" data-k="value"<?= $p['varLength'] !== null ? ' maxlength="' . (int)$p['varLength'] . '"' : '' ?> aria-label="<?= $e($p['label']) ?>"><?= $e(is_scalar($val) ? (string)$val : '') ?></textarea>
                <?php elseif ($p['type'] === 'select' || $p['type'] === 'yesno'):
                    $opts = $p['type'] === 'yesno' ? ['Yes' => __('ppcl.execute.yes'), 'No' => __('ppcl.execute.no')] : array_combine($p['options'], $p['options']); ?>
                    <select id="<?= $fid ?>" data-p="<?= $e($p['id']) ?>" data-k="value" aria-label="<?= $e($p['label']) ?>">
                        <option value=""><?= __e('ppcl.execute.choose') ?></option>
                        <?php foreach ($opts as $ov => $ol): ?><option value="<?= $e($ov) ?>"<?= is_scalar($val) && (string)$val === (string)$ov ? ' selected' : '' ?>><?= $e($ol) ?></option><?php endforeach; ?>
                    </select>
                <?php elseif ($p['type'] === 'checkbox'): ?>
                    <label class="ppcl-exe-check"><input id="<?= $fid ?>" type="checkbox" data-p="<?= $e($p['id']) ?>" data-k="value"<?= $val === true ? ' checked' : '' ?>> <?= __e('ppcl.execute.checked') ?></label>
                <?php elseif (in_array($p['type'], ['date', 'time', 'datetime-local'], true)): ?>
                    <input id="<?= $fid ?>" type="<?= $e($p['type']) ?>" data-p="<?= $e($p['id']) ?>" data-k="value" value="<?= $e(is_scalar($val) ? (string)$val : '') ?>" aria-label="<?= $e($p['label']) ?>">
                <?php else: ?>
                    <input id="<?= $fid ?>" type="text" enterkeyhint="next" data-p="<?= $e($p['id']) ?>" data-k="value"<?= $p['varLength'] !== null ? ' maxlength="' . (int)$p['varLength'] . '"' : '' ?> value="<?= $e(is_scalar($val) ? (string)$val : '') ?>" aria-label="<?= $e($p['label']) ?>">
                <?php endif; ?>
                    <span class="pcm-chip ppcl-exe-status" data-status-for="<?= $e($p['id']) ?>" aria-live="polite"><?= __e('ppcl.execute.st_na') ?></span>
                </div>
                <?php if ($p['type'] === 'number'): ?>
                    <p class="ppcl-exe-approval" data-approval-for="<?= $e($p['id']) ?>" hidden>
                        <button type="button" class="pill-btn pill-sm pill-warning" data-p="<?= $e($p['id']) ?>" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeAskApproval(this)"><?= __e('ppcl.execute.ask_engineer') ?></button>
                        <span class="ppcl-exe-approved"></span>
                    </p>
                    <?= $reqLine((string)$set['id'], (string)$p['id']) ?>
                    <p class="ppcl-exe-trend"><?= __e('ppcl.execute.trend_last') ?>:
                        <?php if ($hist === []): ?><span class="pcm-empty"><?= __e('ppcl.execute.trend_none') ?></span><?php endif; ?>
                        <?php foreach ($hist as $h): ?><span class="ppcl-exe-tv <?= $h['approved'] ? 'is-approved' : ($h['status'] === 'FAIL' ? 'is-fail' : ($h['status'] === 'PASS' ? 'is-pass' : '')) ?>" title="<?= $e($h['number']) ?>"><?= $e($h['value']) ?><?= $h['approved'] ? '*' : '' ?></span><?php endforeach; ?>
                    </p>
                <?php endif; ?>
                <?= $histBox((string)$set['id'], (string)$p['id']) ?>
                <label class="ppcl-exe-comment"><?= __e('ppcl.execute.comment') ?>
                    <input type="text" maxlength="500" data-p="<?= $e($p['id']) ?>" data-k="comment" placeholder="<?= __e('ppcl.execute.comment_ph') ?>" value="<?= $e((string)($rd['comment'] ?? '')) ?>"></label>
            </fieldset>
        <?php endforeach; ?>
        </form>

        <?php if ($set['requireSignature']): /* OP-12: this set is signed when it is finished, here, before moving on */ ?>
        <div class="ppcl-exe-sigwrap ppcl-exe-setsig" id="ppclExeSetSign">
            <span class="ppcl-exe-siglabel"><?= __e('ppcl.execute.set_sign_title') ?> <abbr class="ppcl-exe-must" title="<?= __e('ppcl.execute.required') ?>">*</abbr></span>
            <span class="hint"><?= __e('ppcl.execute.set_sign_hint', ['name' => $actor['displayName']]) ?></span>
            <canvas class="ppcl-exe-pad" id="ppclExeSetPad" aria-label="<?= __e('ppcl.execute.signature_pad') ?>"></canvas>
            <div class="pcm-toolbar">
                <span class="hint"><?= __e('ppcl.execute.signature_hint') ?></span>
                <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeClearPad('ppclExeSetPad')"><?= __e('ppcl.execute.clear') ?></button>
            </div>
        </div>
        <?php endif; ?>

        <div class="ppcl-exe-errors pcm-notice is-err" id="ppclExeErrors" role="alert" hidden></div>
        <div class="ppcl-exe-actions">
            <span class="ppcl-exe-saved" id="ppclExeSaved" aria-live="polite"><?= $draft !== null ? __e('ppcl.execute.saved_on', ['date' => $when((string)$draft['savedAt'])]) : '' ?></span>
            <button type="button" class="pill-btn pill-success ppcl-exe-primary" id="ppclExeComplete" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeCompleteSet()"><?= __e($setIdx + 1 >= count($proc['sets']) ? 'ppcl.execute.complete_last' : 'ppcl.execute.complete_set') ?></button>
        </div>
    </section>
    <?php if ($draft !== null): ?>
    <form method="POST" action="<?= $here ?>" id="ppclExeDiscardForm" class="ppcl-exe-discard">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="discard">
        <input type="hidden" name="process" value="<?= $e($proc['id']) ?>"><input type="hidden" name="line" value="<?= $e($line['id']) ?>"><input type="hidden" name="back" value="here">
        <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('ppclExeDiscardForm', <?= __jsa('ppcl.execute.discard_confirm') ?>, <?= __jsa('ppcl.execute.discard') ?>)"><?= __e('ppcl.execute.discard') ?></button>
    </form>
    <?php endif; ?>

    <?php elseif ($state === 'signoff' && $all !== null): $m = ppcl_exe_clean_meta($draft['meta'] ?? []);
        $fails = count(array_filter(array_merge(...array_map(static fn(array $s): array => array_column($s['eval']['results'], 'status'), $all['sets'])), static fn(string $s): bool => $s === 'FAIL'));
        $startDefault = $m['startedAt'] !== '' ? $m['startedAt'] : $local((int)(strtotime((string)($draft['startedAt'] ?? '')) ?: time()));
        $doneDefault = $m['completedAt'] !== '' ? $m['completedAt'] : $local(time());
        $shifts = ppcl_exe_shifts($proc); ?>
    <section class="pcm-panel" aria-labelledby="ppclExeResults">
        <h2 id="ppclExeResults"><?= __e('ppcl.execute.summary_title') ?> <?= $stChip($all['overall']) ?></h2>
        <?php foreach ($all['sets'] as $s): ?>
            <h3 class="pcm-sub ppcl-exe-sumset"><?= $e($s['set']['name']) ?> <?= $stChip($s['eval']['status']) ?> <span class="pcm-empty"><?= __e('ppcl.execute.set_completed', ['date' => $when($s['completedAt'])]) ?></span></h3>
            <?php if ($s['eval']['results'] !== []): ?>
            <div class="pcm-table-wrap">
                <table class="data-table pcm-table pcm-stack">
                    <thead><tr><th><?= __e('ppcl.execute.c_param') ?></th><th><?= __e('ppcl.execute.c_value') ?></th><th><?= __e('ppcl.execute.c_limits') ?></th><th><?= __e('ppcl.execute.c_status') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($s['eval']['results'] as $r): $ov = $r['limitOverride']; ?>
                        <tr>
                            <td data-label="<?= __e('ppcl.execute.c_param') ?>"><?= $e($r['label']) ?><?php if ($r['comment'] !== ''): ?><br><span class="pcm-empty"><?= $e($r['comment']) ?></span><?php endif; ?>
                                <?php if (isset($runHist[$r['setId'] . '|' . $r['paramId']])): ?><?= $histBox((string)$r['setId'], (string)$r['paramId']) ?><?php endif; ?></td>
                            <td class="pcm-num" data-label="<?= __e('ppcl.execute.c_value') ?>"><?= $r['type'] === 'checkbox' ? ($r['value'] ? '✓' : '—') : $e(is_array($r['samples']) ? implode('; ', array_map(static fn($x): string => $x === null ? '—' : ppcl_approval_value($x), $r['samples'])) . ' → ' . $num($r['value']) : ($r['value'] === '' ? '—' : (string)$r['value'])) ?><?= $r['unit'] !== null && $r['value'] !== '' ? ' ' . $e($r['unit']) : '' ?></td>
                            <td class="pcm-num" data-label="<?= __e('ppcl.execute.c_limits') ?>"><?= $r['min'] !== null || $r['max'] !== null ? $e($num($r['min']) . ' – ' . $num($r['max'])) : '—' ?></td>
                            <td data-label="<?= __e('ppcl.execute.c_status') ?>"><?= $stChip((string)$r['status']) ?>
                                <?php if (is_array($ov)): ?><br><span class="ppcl-exe-ov"><?= __e('ppcl.execute.approved_by', ['name' => (string)$ov['approvedByDisplayName']]) ?></span><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($all['needApproval'] !== []): ?>
            <div class="pcm-notice is-err" role="alert"><?= __e('ppcl.execute.renew_intro') ?>
                <ul class="ppcl-exe-renew">
                <?php foreach ($all['needApproval'] as $na): ?>
                    <li><?= $e($na['label']) ?> = <?= $e($na['value']) ?>
                        <?php if (($waitingVals[($na['setId'] ?? '') . '|' . $na['paramId']] ?? null) !== (string)($na['approvalValue'] ?? '')): /* not while it waits for an engineer */ ?><button type="button" class="pill-btn pill-sm pill-warning" data-p="<?= $e($na['paramId']) ?>" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeAskApproval(this)"><?= __e('ppcl.execute.ask_engineer') ?></button><?php endif; ?>
                        <button type="button" class="pill-btn pill-sm" data-p="<?= $e($na['paramId']) ?>" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeRemeasureOpen(this)"><?= __e('ppcl.ovq.remeasure') ?></button>
                        <?= $reqLine((string)($na['setId'] ?? ''), (string)$na['paramId']) ?></li>
                <?php endforeach; ?>
                </ul></div>
        <?php endif; ?>
        <?php if ($all['errors'] !== []): ?>
            <div class="pcm-notice is-err" role="alert"><ul><?php foreach ($all['errors'] as $x): ?><li><?= $e($x) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
    </section>

    <?php if ($sigRows !== []): /* OP-12: the sets signed when they were finished, and what is still missing */ ?>
    <section class="pcm-panel ppcl-exe-sigs" aria-labelledby="ppclExeSigs" id="ppclExeSigList">
        <h2 id="ppclExeSigs"><?= __e('ppcl.execute.sigs_title') ?></h2>
        <ul class="ppcl-exe-siglist">
        <?php foreach ($sigRows as $sr): ?>
            <li data-sig-set="<?= $sr['own'] !== null ? 'signed' : 'missing' ?>"><strong><?= $e($sr['name']) ?></strong> ·
                <?php if ($sr['own'] !== null): ?><span class="pcm-chip is-ok"><?= __e('ppcl.execute.sig_signed', ['at' => $when($sr['own']['at']), 'name' => $sr['own']['displayName']]) ?></span>
                <?php else: ?><span class="pcm-chip is-err"><?= __e('ppcl.execute.sig_missing') ?></span><?php endif; ?>
                <?php foreach ($sr['engineers'] as $en): ?>
                    <br><span class="pcm-empty"><?= __e('ppcl.execute.sig_engineer', ['name' => $en['name']]) ?></span>
                    <?php if ($en['sig'] !== null): ?><span class="pcm-chip is-ok"><?= __e('ppcl.execute.sig_signed', ['at' => $when($en['sig']['at']), 'name' => $en['sig']['displayName']]) ?></span>
                    <?php else: ?><span class="pcm-chip is-err"><?= __e('ppcl.execute.sig_missing') ?></span><?php endif; ?>
                <?php endforeach; ?></li>
        <?php endforeach; ?>
        </ul>
        <?php if ($sigGaps !== []): ?>
            <p class="pcm-notice is-err" role="alert" id="ppclExeSigGaps"><?= $e(__('ppcl.execute.err_sig_missing', ['list' => implode('; ', array_column($sigGaps, 'text'))])) ?></p>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclExeSign">
        <h2 id="ppclExeSign"><?= __e('ppcl.execute.signoff_title') ?></h2>
        <?php if ($fails > 0): ?><p class="pcm-notice is-err"><?= $e(__n('ppcl.execute.fails_note', $fails)) ?></p><?php endif; ?>
        <form id="ppclExeSignoff" class="pcm-form ppcl-exe-signoff" novalidate>
            <label><?= __e('ppcl.execute.f_filled_by') ?>
                <input type="text" value="<?= $e($actor['displayName']) ?>" readonly tabindex="-1"></label>
            <label><?= __e('ppcl.execute.f_line') ?>
                <input type="text" value="<?= $e(ppcl_exe_line_label($line)) ?>" readonly tabindex="-1"></label>
            <label><?= __e('ppcl.execute.f_batch') ?> <abbr class="ppcl-exe-must" title="<?= __e('ppcl.execute.required') ?>">*</abbr>
                <input type="text" data-m="batch" maxlength="100" required autocapitalize="characters" enterkeyhint="next" value="<?= $e($m['batch']) ?>"></label>
            <label><?= __e('ppcl.execute.f_shift') ?><?php if ($shifts['scheduled']): ?> <abbr class="ppcl-exe-must" title="<?= __e('ppcl.execute.required') ?>">*</abbr><?php endif; ?>
                <select data-m="shift"<?= $shifts['scheduled'] ? ' required' : '' ?>>
                    <option value=""><?= __e('ppcl.execute.choose') ?></option>
                    <?php foreach ($shifts['list'] as $sh): ?><option value="<?= $e($sh) ?>"<?= $m['shift'] === $sh ? ' selected' : '' ?>><?= !$shifts['scheduled'] && in_array($sh, ['Day', 'Evening', 'Night'], true) ? __e('ppcl.execute.shift_' . strtolower($sh)) : $e($sh) ?></option><?php endforeach; ?>
                </select>
                <?php if ($shifts['scheduled']): ?><span class="hint"><?= __e('ppcl.execute.shift_hint') ?></span><?php endif; ?></label>
            <label><?= __e('ppcl.execute.f_started') ?>
                <input type="datetime-local" data-m="startedAt" required value="<?= $e($startDefault) ?>"></label>
            <label><?= __e('ppcl.execute.f_completed') ?>
                <input type="datetime-local" data-m="completedAt" required value="<?= $e($doneDefault) ?>"></label>
            <label class="full"><?= __e('ppcl.execute.f_notes') ?>
                <textarea data-m="notes" rows="2" maxlength="2000"><?= $e($m['notes']) ?></textarea></label>
            <label class="full"><?= __e('ppcl.execute.f_reaction') ?><?php if ($all['overall'] === 'FAIL'): ?> <abbr class="ppcl-exe-must" title="<?= __e('ppcl.execute.required') ?>">*</abbr><?php endif; ?>
                <textarea data-m="reaction" rows="2" maxlength="500"<?= $all['overall'] === 'FAIL' ? ' required' : '' ?>><?= $e($m['reaction']) ?></textarea>
                <span class="hint"><?= __e('ppcl.execute.reaction_hint') ?></span></label>
            <?php if ($all['recordSignature']): /* OP-12 "sign off the record": mandatory here; unticked, no pad at all */ ?>
            <div class="full ppcl-exe-sigwrap" id="ppclExeRecordSign">
                <span class="ppcl-exe-siglabel"><?= __e('ppcl.execute.signature') ?> <abbr class="ppcl-exe-must" title="<?= __e('ppcl.execute.required') ?>">*</abbr></span>
                <span class="hint"><?= __e('ppcl.execute.record_sign_hint', ['name' => $actor['displayName']]) ?></span>
                <canvas class="ppcl-exe-pad" id="ppclExePad" aria-label="<?= __e('ppcl.execute.signature_pad') ?>"></canvas>
                <div class="pcm-toolbar">
                    <span class="hint"><?= __e('ppcl.execute.signature_hint') ?></span>
                    <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeClearPad('ppclExePad')"><?= __e('ppcl.execute.clear') ?></button>
                </div>
            </div>
            <?php endif; ?>
        </form>
        <div class="ppcl-exe-errors pcm-notice is-err" id="ppclExeErrors" role="alert" hidden></div>
        <div class="ppcl-exe-actions">
            <span class="ppcl-exe-saved" id="ppclExeSaved" aria-live="polite"></span>
            <button type="button" class="pill-btn pill-success ppcl-exe-primary" id="ppclExeRegister" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeRegister()"><?= __e('ppcl.execute.register') ?></button>
        </div>
    </section>
    <form method="POST" action="<?= $here ?>" id="ppclExeDiscardForm" class="ppcl-exe-discard">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="discard">
        <input type="hidden" name="process" value="<?= $e($proc['id']) ?>"><input type="hidden" name="line" value="<?= $e($line['id']) ?>"><input type="hidden" name="back" value="here">
        <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('ppclExeDiscardForm', <?= __jsa('ppcl.execute.discard_confirm') ?>, <?= __jsa('ppcl.execute.discard') ?>)"><?= __e('ppcl.execute.discard') ?></button>
    </form>
    <?php endif; ?>
<?php endif; ?>
</main>

<?php if (in_array($state, ['checks', 'signoff'], true)): ?>
<div class="wcc-modal" id="ppclExeApprove" role="dialog" aria-modal="true" aria-labelledby="ppclExeApproveTitle">
    <div class="wcc-modal-content wcc-modal-md">
        <div class="wcc-modal-header">
            <h3 id="ppclExeApproveTitle"><?= __e('ppcl.execute.approve_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeCloseApproval()" aria-label="<?= __e('btn.close') ?>">✕</button>
        </div>
        <div class="pcm-modal-body">
            <div class="ppcl-exe-apcard" id="ppclExeApCard">
                <strong id="ppclExeApLabel"></strong>
                <span id="ppclExeApValue" class="pcm-num"></span>
                <span id="ppclExeApQueue" class="pcm-empty"></span>
            </div>
            <div class="ppcl-exe-send" id="ppclExeSend">
                <h4><?= __e('ppcl.ovq.send_title') ?></h4>
                <p class="pcm-empty"><?= __e('ppcl.ovq.send_intro') ?></p>
                <label class="ppcl-exe-sendnote"><?= __e('ppcl.ovq.send_note') ?>
                    <textarea id="ppclExeSendNote" rows="2" maxlength="500" placeholder="<?= __e('ppcl.ovq.send_note_ph') ?>"></textarea></label>
                <p id="ppclExeSendError" class="pcm-notice is-err" role="alert" hidden></p>
                <button type="button" class="pill-btn pill-info" id="ppclExeSendBtn" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeSendRequest()"><?= __e('ppcl.ovq.send_btn') ?></button>
            </div>
            <h4 class="ppcl-exe-or"><?= __e('ppcl.ovq.or_here') ?></h4>
            <p class="pcm-empty"><?= __e('ppcl.execute.approve_intro') ?></p>
            <?php if ($engineers === []): ?>
                <p class="pcm-notice is-err"><?= __e('ppcl.execute.no_engineers') ?></p>
            <?php endif; ?>
            <div class="pcm-form ppcl-exe-apform">
                <label class="full"><?= __e('ppcl.execute.f_engineer') ?>
                    <select id="ppclExeApEngineer" autocomplete="off">
                        <option value=""><?= __e('ppcl.execute.choose_engineer') ?></option>
                        <?php foreach ($engineers as $en): ?><option value="<?= $e($en['username']) ?>"><?= $e($en['displayName']) ?> (<?= $e($en['username']) ?>)</option><?php endforeach; ?>
                    </select></label>
                <label class="full"><?= __e('ppcl.execute.f_password') ?>
                    <input type="password" id="ppclExeApPassword" autocomplete="off"></label>
                <label class="full"><?= __e('ppcl.execute.f_reason') ?>
                    <input type="text" id="ppclExeApReason" maxlength="200" placeholder="<?= __e('ppcl.execute.reason_ph') ?>"></label>
                <?php if ($sigSets !== []): /* OP-12: in a set ticked "must sign" the engineer draws too; js shows it for those sets */ ?>
                <div class="full ppcl-exe-sigwrap" id="ppclExeApSign" hidden>
                    <span class="ppcl-exe-siglabel"><?= __e('ppcl.execute.ap_signature') ?> <abbr class="ppcl-exe-must" title="<?= __e('ppcl.execute.required') ?>">*</abbr></span>
                    <span class="hint"><?= __e('ppcl.execute.ap_signature_hint') ?></span>
                    <canvas class="ppcl-exe-pad ppcl-exe-pad-sm" id="ppclExeApPad" aria-label="<?= __e('ppcl.execute.ap_signature') ?>"></canvas>
                    <div class="pcm-toolbar">
                        <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeClearPad('ppclExeApPad')"><?= __e('ppcl.execute.clear') ?></button>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <p id="ppclExeApError" class="pcm-notice is-err" role="alert" hidden></p>
        </div>
        <div class="wcc-modal-footer">
            <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeCloseApproval()"><?= __e('btn.cancel') ?></button>
            <button type="button" class="pill-btn pill-warning" id="ppclExeApSubmit" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeSubmitApproval()"><?= __e('ppcl.execute.approve_btn') ?></button>
        </div>
    </div>
</div>
<div class="wcc-modal" id="ppclExeRemeasure" role="dialog" aria-modal="true" aria-labelledby="ppclExeRmTitle">
    <div class="wcc-modal-content wcc-modal-md">
        <div class="wcc-modal-header">
            <h3 id="ppclExeRmTitle"><?= __e('ppcl.ovq.remeasure_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeCloseRemeasure()" aria-label="<?= __e('btn.close') ?>">✕</button>
        </div>
        <div class="pcm-modal-body">
            <p class="pcm-empty"><?= __e('ppcl.ovq.remeasure_intro') ?></p>
            <div class="ppcl-exe-apcard">
                <strong id="ppclExeRmLabel"></strong>
                <span id="ppclExeRmOld" class="pcm-num"></span>
            </div>
            <div class="ppcl-exe-samples" id="ppclExeRmInputs"></div>
            <div class="ppcl-exe-sigwrap" id="ppclExeRmSign" hidden>
                <span class="ppcl-exe-siglabel"><?= __e('ppcl.execute.set_sign_title') ?> <abbr class="ppcl-exe-must" title="<?= __e('ppcl.execute.required') ?>">*</abbr></span>
                <span class="hint"><?= __e('ppcl.ovq.remeasure_sign') ?></span>
                <canvas class="ppcl-exe-pad ppcl-exe-pad-sm" id="ppclExeRmPad" aria-label="<?= __e('ppcl.execute.signature_pad') ?>"></canvas>
                <div class="pcm-toolbar">
                    <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeClearPad('ppclExeRmPad')"><?= __e('ppcl.execute.clear') ?></button>
                </div>
            </div>
            <p id="ppclExeRmError" class="pcm-notice is-err" role="alert" hidden></p>
        </div>
        <div class="wcc-modal-footer">
            <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeCloseRemeasure()"><?= __e('btn.cancel') ?></button>
            <button type="button" class="pill-btn pill-success" id="ppclExeRmSubmit" data-cn="<?= WCC_CN ?>" data-on-click="ppclExeSubmitRemeasure()"><?= __e('ppcl.ovq.remeasure_btn') ?></button>
        </div>
    </div>
</div>
<?php endif; ?>

<script type="application/json" id="ppclExeData" nonce="<?= WCC_CN ?>"><?= json_encode([
    'state' => $state,
    'url' => $here,
    'runUrl' => $runUrl,
    'process' => $proc['id'] ?? null,
    'line' => $line['id'] ?? null,
    'set' => $setIdx,
    'setId' => $set !== null ? (string)$set['id'] : null,
    'setSig' => $set !== null && $set['requireSignature'],
    'sigSets' => (object)$sigSets,
    'recordSig' => $all !== null && $all['recordSignature'],
    'pinned' => $pinned,
    'params' => array_map(static fn(array $p): array => [
        'id' => $p['id'], 'label' => $p['label'], 'type' => $p['type'], 'min' => $p['min'], 'max' => $p['max'], 'step' => $p['step'],
        'sampleCount' => $p['sampleCount'], 'varLength' => $p['varLength'], 'options' => $p['options'], 'required' => $p['required'], 'unit' => $p['unit'],
    ], $params),
    'approved' => (object)$approvedNow,
    'needApproval' => $all['needApproval'] ?? [],
    'earlier' => $earlier,                 /* X-10: completed sets' values still to be decided */
    'waiting' => (object)$waitingVals,     /* X-10: "setId|paramId" => the value waiting for an engineer */
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script src="<?= $e(wcc_asset('/js/ppcl-execute.js')) ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
