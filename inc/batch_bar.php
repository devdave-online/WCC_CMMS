<?php
/**
 * Batch bars on setup pages (DR-01, David's decisions of 2026-10-17). A page declares what may change; this file
 * previews, applies, reports and undoes - the same way on every page. The bar itself: js/wcc-batch-bar.js +
 * css/wcc-batch-bar.css, drawn by wcc_batch_bar_html().
 *
 * What David decided, and where it is enforced here:
 *   - selection: the ticked rows, or every item the page's filters match (scope.matching, re-run on the server);
 *   - before applying: the count and an old -> new preview (action 'preview');
 *   - failures: no size limit; an item a rule refuses is skipped and named, the rest apply (action 'apply');
 *   - undo: the person's last batch on the page, for 24 hours; an item changed since is left as it is ('undo');
 *   - delete = retire (soft), through the page's single retire;
 *   - permissions: the page's own (checked by the page before it calls), plus batch_sensitive_fields for a field
 *     marked sensitive;
 *   - two people at once: last write wins (each item is re-read at apply time and written as one statement);
 *   - a change that needs a warning acknowledged (a machine leaving its line slot) is refused until acknowledged,
 *     and the acknowledgement is written to the audit log;
 *   - the public demo: refused.
 * Every item a batch changes is written by the page's own single-item writer, which audits it - so a batch change and
 * a single change read alike in the log, and a page's rules are written once.
 *
 * A page's config:
 *   page      'equipment'                           batch_runs.page, and the audit "how"
 *   label     fn(array $row): string                an item's name in previews and reports
 *   load      fn(PDO, list<int>): array<int,array>  the live items among these ids, by id (a retired one is absent)
 *   matching  fn(PDO, array $filter): list<int>     every live item the page's filters match
 *   fields    [col => ['label' => string, 'kind' => text|choice|choice_new|bool|int|decimal, 'options' => list<string>|null,
 *               'labels' => [value => text]|null, 'sensitive' => bool, 'min' => int, 'max' => int, 'max_len' => int,
 *               'quick_label' => string (the one-click button's name, when it is not the field's),
 *               'search' => bool (a choice with a search box over it, js/wcc-combo.js),
 *               'ack' => fn(PDO, list<int> $ids, string $value): ?string]]
 *   write     fn(PDO, int $id, string $field, ?string $value, string $how, array $memo): ?string   null = written,
 *             else why skipped; $memo is what memo() kept when the item was changed (an undo passes it back)
 *   retire    fn(PDO, int $id, string $how, ?string $ack): ?string                     null = retired
 *   restore   fn(PDO, int $id, array $old, string $how): ?string                        undo of a retire
 *   retire_ack fn(PDO, list<int> $ids): ?string    optional: a warning a retire needs acknowledged (DR-06: a slot freed)
 *   memo      fn(PDO, int $id, string $field): array   optional: kept with each changed item for an exact undo
 *
 *   wcc_batch_handle($pdo, $cfg, $input, $actorId)  -> response array for the bar (JSON)
 *   wcc_batch_last_run($pdo, $page, $actorId)       -> the run the bar may offer to undo, or null
 *   wcc_batch_bar_html($page, $fields, $quick)      -> the bar's markup
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/batch_rules.php';
require_once __DIR__ . '/demo_mode.php';

const WCC_BATCH_UNDO_HOURS = 24;
const WCC_BATCH_PREVIEW_ROWS = 50;
const WCC_BATCH_SENSITIVE_PERM = 'batch_sensitive_fields';

/**
 * The new value of one field for one item, or why it cannot be computed.
 * @param array<string,mixed> $f   the field's config
 * @return array{ok:bool, value:?string, error:string}
 */
function wcc_batch_new_value(array $f, ?string $old, string $mode, string $value, string $find): array
{
    $kind = (string)($f['kind'] ?? 'text');
    $v = trim($value);
    switch ($kind) {
        case 'bool':
            if (!in_array($v, ['0', '1'], true)) { return ['ok' => false, 'value' => null, 'error' => 'bad_value']; }
            return ['ok' => true, 'value' => $v, 'error' => ''];
        case 'int':
            if ($v === '' || !preg_match('/^-?\d+$/', $v)) { return ['ok' => false, 'value' => null, 'error' => 'bad_value']; }
            $n = (int)$v;
            if ($n < (int)($f['min'] ?? PHP_INT_MIN) || $n > (int)($f['max'] ?? PHP_INT_MAX)) { return ['ok' => false, 'value' => null, 'error' => 'bad_value']; }
            return ['ok' => true, 'value' => (string)$n, 'error' => ''];
        case 'decimal':
            /* a price: 0 or more, two decimals (decimal(10,2)); a comma reads as the decimal point (DR-01) */
            $v = str_replace(',', '.', $v);
            if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $v)) { return ['ok' => false, 'value' => null, 'error' => 'bad_value']; }
            return ['ok' => true, 'value' => number_format((float)$v, 2, '.', ''), 'error' => ''];
        case 'choice':
            if (!in_array($v, (array)($f['options'] ?? []), true)) { return ['ok' => false, 'value' => null, 'error' => 'bad_value']; }
            return ['ok' => true, 'value' => $v, 'error' => ''];
        case 'choice_new':
            /* David: pick a value in use, or type a new one */
            if ($v === '' || mb_strlen($v, 'UTF-8') > (int)($f['max_len'] ?? 100)) { return ['ok' => false, 'value' => null, 'error' => 'bad_value']; }
            return ['ok' => true, 'value' => $v, 'error' => ''];
        default:   /* text: replace, append, find + replace (David) */
            $max = (int)($f['max_len'] ?? 255);
            $old = (string)($old ?? '');
            if ($mode === 'append') {
                if ($v === '') { return ['ok' => false, 'value' => null, 'error' => 'bad_value']; }
                $new = $old === '' ? $v : $old . ' ' . $v;
            } elseif ($mode === 'find_replace') {
                if ($find === '') { return ['ok' => false, 'value' => null, 'error' => 'no_find']; }
                $new = str_replace($find, $value, $old);
            } else {
                $new = $v;
            }
            if (mb_strlen($new, 'UTF-8') > $max) { return ['ok' => false, 'value' => null, 'error' => 'too_long']; }
            return ['ok' => true, 'value' => $new, 'error' => ''];
    }
}

/** A value as a person reads it: the choice's label, yes/no, or "—" for empty. */
function wcc_batch_show(array $f, ?string $v): string
{
    if ($v === null || $v === '') { return '—'; }
    if (($f['kind'] ?? '') === 'bool') { return $v === '1' ? __('common.yes') : __('common.no'); }
    return (string)(($f['labels'] ?? [])[$v] ?? $v);
}

/** The run this person may undo on this page: their latest, not undone, inside 24 hours (DB clock). */
function wcc_batch_last_run(PDO $pdo, string $page, int $actorId): ?array
{
    $st = $pdo->prepare('SELECT run_id, action, field, item_count, created_at, undo_until
                           FROM batch_runs
                          WHERE page = ? AND actor_user_id = ? AND undone_at IS NULL AND undo_until > NOW()
                          ORDER BY run_id DESC LIMIT 1');
    $st->execute([$page, $actorId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    /* only the LATEST batch may be undone (David: "the last batch") - an older one under a newer one, even a newer
       one already undone, is not offered: undo is one step, not a history */
    if ($row) {
        $newer = $pdo->prepare('SELECT COUNT(*) FROM batch_runs WHERE page = ? AND actor_user_id = ? AND run_id > ?');
        $newer->execute([$page, $actorId, (int)$row['run_id']]);
        if ((int)$newer->fetchColumn() > 0) { return null; }
    }
    return $row ?: null;
}

/**
 * Handle one request from the bar. The page has already checked its own permission and the CSRF token.
 * @param array<string,mixed> $cfg
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function wcc_batch_handle(PDO $pdo, array $cfg, array $in, int $actorId): array
{
    $page = (string)$cfg['page'];
    $action = (string)($in['action'] ?? '');
    $fail = static fn(string $code, int $http = 422, array $extra = []): array => ['ok' => false, 'http' => $http, 'error' => $code, 'message' => __('batch.err.' . $code)] + $extra;

    if (wcc_demo_mode() && in_array($action, ['apply', 'undo'], true)) {
        return $fail('demo', 403);
    }

    if ($action === 'last') {
        $run = wcc_batch_last_run($pdo, $page, $actorId);
        return ['ok' => true, 'run' => $run];
    }

    if ($action === 'undo') {
        return wcc_batch_undo($pdo, $cfg, $actorId);
    }

    /* how many items the page's filters match - the bar's "all N matching" */
    if ($action === 'count') {
        $filter = is_array($in['scope']['matching'] ?? null) ? $in['scope']['matching'] : [];
        return ['ok' => true, 'count' => count(($cfg['matching'])($pdo, $filter))];
    }

    if (!in_array($action, ['preview', 'apply'], true)) {
        return $fail('bad_action');
    }

    /* the items */
    $scope = $in['scope'] ?? null;
    if (is_array($scope) && isset($scope['matching']) && is_array($scope['matching'])) {
        $ids = ($cfg['matching'])($pdo, $scope['matching']);
    } else {
        $ids = wcc_batch_ids(is_array($scope) ? ($scope['ids'] ?? null) : null);
    }
    if ($ids === []) {
        return $fail('none');
    }
    $rows = ($cfg['load'])($pdo, $ids);

    $op = (string)($in['op'] ?? 'edit');
    $skipped = [];
    foreach ($ids as $id) {
        if (!isset($rows[$id])) { $skipped[] = ['id' => $id, 'label' => '#' . $id, 'why' => __('batch.why.gone')]; }
    }

    if ($op === 'retire') {
        $items = [];
        foreach ($rows as $id => $row) { $items[] = ['id' => $id, 'label' => ($cfg['label'])($row)]; }
        /* a retire the person must acknowledge (DR-06 / A17: a machine leaving its line slot), logged when acknowledged */
        $warning = isset($cfg['retire_ack']) && $rows !== [] ? ($cfg['retire_ack'])($pdo, array_keys($rows)) : null;
        if ($action === 'preview') {
            return ['ok' => true, 'op' => 'retire', 'count' => count($items), 'changed' => count($items), 'unchanged' => 0,
                    'sample' => array_slice($items, 0, WCC_BATCH_PREVIEW_ROWS), 'skipped' => $skipped, 'warning' => $warning];
        }
        if ($warning !== null && ($in['ack'] ?? false) !== true) {
            return $fail('need_ack', 409, ['warning' => $warning]);
        }
        if ($warning !== null) {
            wcc_audit_log('batch.acknowledged', $page, 'retire', null, ['items' => array_keys($rows)], $warning);
        }
        $done = [];
        foreach ($rows as $id => $row) {
            $why = ($cfg['retire'])($pdo, $id, ' (batch)', $warning);
            if ($why !== null) { $skipped[] = ['id' => $id, 'label' => ($cfg['label'])($row), 'why' => $why]; continue; }
            $done[] = ['id' => $id, 'field' => null, 'old' => $row, 'new' => null];
        }
        return wcc_batch_record($pdo, $page, 'retire', null, $actorId, $done, $skipped);
    }

    /* an edit: one field */
    $field = (string)($in['field'] ?? '');
    $f = $cfg['fields'][$field] ?? null;
    if ($f === null) {
        return $fail('bad_field');
    }
    if (!empty($f['sensitive']) && !can(WCC_BATCH_SENSITIVE_PERM)) {
        return $fail('sensitive', 403);
    }
    $mode = (string)($in['mode'] ?? 'replace');
    if (!in_array($mode, ['replace', 'append', 'find_replace'], true)) { $mode = 'replace'; }
    $value = is_scalar($in['value'] ?? null) ? (string)$in['value'] : '';
    $find = is_scalar($in['find'] ?? null) ? (string)$in['find'] : '';

    $plan = [];
    $unchanged = 0;
    foreach ($rows as $id => $row) {
        $old = $row[$field] === null ? null : (string)$row[$field];
        $nv = wcc_batch_new_value($f, $old, $mode, $value, $find);
        if (!$nv['ok']) {
            /* a value no item can take is a request error; one that is too long for THIS item skips it */
            if ($nv['error'] !== 'too_long') { return $fail($nv['error']); }
            $skipped[] = ['id' => $id, 'label' => ($cfg['label'])($row), 'why' => __('batch.why.too_long')];
            continue;
        }
        if ($nv['value'] === $old) { $unchanged++; continue; }
        $plan[$id] = ['old' => $old, 'new' => $nv['value'], 'label' => ($cfg['label'])($row)];
    }

    /* a warning the person must acknowledge (David: a machine leaving its line slot), logged when acknowledged */
    $warning = isset($f['ack']) && $plan !== [] ? ($f['ack'])($pdo, array_keys($plan), $value) : null;

    if ($action === 'preview') {
        $sample = [];
        foreach (array_slice($plan, 0, WCC_BATCH_PREVIEW_ROWS, true) as $id => $p) {
            $sample[] = ['id' => $id, 'label' => $p['label'], 'old' => wcc_batch_show($f, $p['old']), 'new' => wcc_batch_show($f, $p['new'])];
        }
        return ['ok' => true, 'op' => 'edit', 'field' => $field, 'count' => count($ids), 'changed' => count($plan),
                'unchanged' => $unchanged, 'sample' => $sample, 'skipped' => $skipped, 'warning' => $warning];
    }

    if ($warning !== null && ($in['ack'] ?? false) !== true) {
        return $fail('need_ack', 409, ['warning' => $warning]);
    }
    if ($warning !== null) {
        wcc_audit_log('batch.acknowledged', $page, $field, null, ['items' => array_keys($plan), 'value' => $value], $warning);
    }
    $done = [];
    foreach ($plan as $id => $p) {
        /* what the page keeps to undo this item exactly (DR-06: the slot a machine left), taken before the change */
        $memo = isset($cfg['memo']) ? ($cfg['memo'])($pdo, $id, $field) : [];
        $why = ($cfg['write'])($pdo, $id, $field, $p['new'], ' (batch)');
        if ($why !== null) { $skipped[] = ['id' => $id, 'label' => $p['label'], 'why' => $why]; continue; }
        $done[] = ['id' => $id, 'field' => $field, 'old' => $p['old'], 'new' => $p['new']] + ($memo !== [] ? ['memo' => $memo] : []);
    }
    $res = wcc_batch_record($pdo, $page, 'edit', $field, $actorId, $done, $skipped);
    $res['unchanged'] = $unchanged;
    return $res;
}

/**
 * Write the run (when something changed) and the response.
 * @param list<array<string,mixed>> $done
 * @param list<array<string,mixed>> $skipped
 * @return array<string,mixed>
 */
function wcc_batch_record(PDO $pdo, string $page, string $action, ?string $field, int $actorId, array $done, array $skipped): array
{
    $runId = 0;
    if ($done !== []) {
        $pdo->prepare('INSERT INTO batch_runs (page, action, field, actor_user_id, undo_until, item_count, items_json)
                       VALUES (?, ?, ?, ?, NOW() + INTERVAL ' . WCC_BATCH_UNDO_HOURS . ' HOUR, ?, ?)')
            ->execute([$page, $action, $field, $actorId, count($done), json_encode($done, JSON_UNESCAPED_UNICODE)]);
        $runId = (int)$pdo->lastInsertId();
        /* DR-01 rule 15: one summary bell for the whole batch, to whoever the site chose (inc/notify_events.php) */
        require_once __DIR__ . '/notify_events.php';
        require_once __DIR__ . '/techident.php';
        wcc_notify_event_send($pdo, 'batch.applied', [], $actorId, $action === 'retire' ? 'notify.batch.retired' : 'notify.batch.edited',
            ['n' => count($done), 'page' => ['t' => 'notify.batch.page.' . $page], 'by' => wcc_resolve_badge_to_name(wcc_tech_name())],
            null, 'info');
    }
    $notice = wcc_batch_skipped_notice('batch.skipped_head', wcc_batch_notice_rows($skipped));
    return ['ok' => true, 'op' => $action, 'changed' => count($done), 'skipped' => $skipped, 'run_id' => $runId,
            'message' => __n('batch.applied', count($done), ['n' => count($done)]), 'notice' => $notice];
}

/** Undo the person's last batch on the page (24 h). An item changed since is left as it is and named. */
function wcc_batch_undo(PDO $pdo, array $cfg, int $actorId): array
{
    $page = (string)$cfg['page'];
    $run = wcc_batch_last_run($pdo, $page, $actorId);
    if ($run === null) {
        return ['ok' => false, 'http' => 409, 'error' => 'no_undo', 'message' => __('batch.err.no_undo')];
    }
    $st = $pdo->prepare('SELECT items_json FROM batch_runs WHERE run_id = ?');
    $st->execute([(int)$run['run_id']]);
    $items = json_decode((string)$st->fetchColumn(), true) ?: [];
    $restored = 0;
    $skipped = [];
    if ($run['action'] === 'retire') {
        foreach ($items as $it) {
            $why = ($cfg['restore'])($pdo, (int)$it['id'], (array)$it['old'], ' (undo)');
            if ($why === null) { $restored++; } else { $skipped[] = ['label' => ($cfg['label'])((array)$it['old']), 'why' => $why]; }
        }
    } else {
        $field = (string)$run['field'];
        $ids = array_map(static fn($it) => (int)$it['id'], $items);
        $rows = ($cfg['load'])($pdo, $ids);
        foreach ($items as $it) {
            $id = (int)$it['id'];
            $row = $rows[$id] ?? null;
            if ($row === null) { $skipped[] = ['label' => '#' . $id, 'why' => __('batch.why.gone')]; continue; }
            $cur = $row[$field] === null ? null : (string)$row[$field];
            if ($cur !== $it['new']) { $skipped[] = ['label' => ($cfg['label'])($row), 'why' => __('batch.why.changed_since')]; continue; }
            $why = ($cfg['write'])($pdo, $id, $field, $it['old'] === null ? null : (string)$it['old'], ' (undo)', (array)($it['memo'] ?? []));
            if ($why === null) { $restored++; } else { $skipped[] = ['label' => ($cfg['label'])($row), 'why' => $why]; }
        }
    }
    $pdo->prepare('UPDATE batch_runs SET undone_at = NOW() WHERE run_id = ?')->execute([(int)$run['run_id']]);
    wcc_audit_log('batch.undo', $page, (string)$run['run_id'], null, ['restored' => $restored, 'skipped' => count($skipped)], 'Undo of a batch');
    return ['ok' => true, 'op' => 'undo', 'changed' => $restored, 'skipped' => $skipped,
            'message' => __n('batch.undone', $restored, ['n' => $restored]),
            'notice' => wcc_batch_skipped_notice('batch.undo_skipped_head', wcc_batch_notice_rows($skipped))];
}

/**
 * The skipped items in the shape inc/batch_rules.php's notice takes.
 * @param list<array<string,mixed>> $skipped
 * @return list<array{id:int,name:string,reason:string}>
 */
function wcc_batch_notice_rows(array $skipped): array
{
    return array_map(static fn(array $s): array => ['id' => (int)($s['id'] ?? 0), 'name' => (string)($s['label'] ?? ''), 'reason' => (string)($s['why'] ?? '')], $skipped);
}

/**
 * The bar. $fields: the page's field config (only kind/label/options/labels/sensitive are drawn); $quick: the fields
 * offered as one-click actions, in order. The script finds everything else through data attributes.
 * @param array<string,array<string,mixed>> $fields
 * @param list<string> $quick
 */
function wcc_batch_bar_html(string $page, array $fields, array $quick, bool $canRetire, bool $canSensitive, string $checkboxSelector): string
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $json = static fn($v): string => $e(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    /* the sentences the script composes, as templates with :n / :count ... (it fills them with textContent) */
    $text = [];
    foreach (['selected', 'all_matching_link', 'all_matching_n', 'summary', 'skipped_head', 'retire_title', 'retire_summary',
              'confirm_undo', 'undo_text', 'error', 'nothing_to_apply', 'yes', 'no', 'col_item', 'col_old', 'col_new', 'value_required'] as $k) {
        $text[$k] = __('batch.js.' . $k);
    }
    $offer = [];
    foreach ($fields as $col => $f) {
        if (!empty($f['sensitive']) && !$canSensitive) { continue; }
        $offer[$col] = ['label' => $f['label'], 'kind' => $f['kind'] ?? 'text', 'options' => $f['options'] ?? null,
                        'labels' => $f['labels'] ?? null, 'sensitive' => !empty($f['sensitive']), 'quick' => in_array($col, $quick, true)]
                        + (!empty($f['search']) ? ['search' => true] : []);
    }
    $o  = '<div class="wcc-batch-bar" id="wccBatchBar" data-batch-page="' . $e($page) . '" data-batch-fields="' . $json($offer) . '"'
        . ' data-batch-text="' . $json($text) . '" data-batch-checkbox="' . $e($checkboxSelector) . '"'
        . ' data-batch-retire="' . ($canRetire ? '1' : '0') . '" role="region" aria-label="' . __e('batch.bar_label') . '" hidden>' . "\n";
    $o .= '  <div class="wcc-batch-count"><span class="wcc-batch-n">0</span> <span class="wcc-batch-n-label">' . __e('batch.selected') . '</span>'
        . ' <button type="button" class="wcc-batch-link wcc-batch-all" hidden></button></div>' . "\n";
    $o .= '  <div class="wcc-batch-actions">' . "\n";
    foreach ($quick as $col) {
        if (!isset($offer[$col])) { continue; }
        /* quick_label: a one-click action named for what it does (the parts bar's "Describe…"), not for its field */
        $o .= '    <button type="button" class="pill-btn pill-sm wcc-batch-quick" data-batch-field="' . $e($col) . '">' . $e($fields[$col]['quick_label'] ?? $offer[$col]['label']) . '…</button>' . "\n";
    }
    $o .= '    <button type="button" class="pill-btn pill-sm pill-primary wcc-batch-edit">' . __e('batch.edit_fields') . '</button>' . "\n";
    if ($canRetire) {
        $o .= '    <button type="button" class="pill-btn pill-sm pill-danger wcc-batch-retire">' . __e('batch.retire') . '</button>' . "\n";
    }
    $o .= '    <button type="button" class="pill-btn pill-sm wcc-batch-checkall">' . __e('batch.check_all') . '</button>' . "\n";
    $o .= '    <button type="button" class="pill-btn pill-sm wcc-batch-clear">' . __e('batch.uncheck_all') . '</button>' . "\n";
    $o .= '  </div>' . "\n";
    $o .= '</div>' . "\n";
    $o .= '<div class="wcc-batch-undo" id="wccBatchUndo" hidden><span class="wcc-batch-undo-text"></span> <button type="button" class="pill-btn pill-sm wcc-batch-undo-btn">' . __e('batch.undo') . '</button></div>' . "\n";
    /* the dialog: field, mode, value, preview, apply */
    $o .= '<div class="wcc-batch-dialog" id="wccBatchDialog" role="dialog" aria-modal="true" aria-labelledby="wccBatchTitle" hidden>' . "\n";
    $o .= '  <div class="wcc-batch-dialog-box">' . "\n";
    $o .= '    <h3 id="wccBatchTitle">' . __e('batch.edit_fields') . '</h3>' . "\n";
    $o .= '    <div class="wcc-batch-form">' . "\n";
    $o .= '      <label>' . __e('batch.field') . ' <select class="wcc-batch-field"></select></label>' . "\n";
    $o .= '      <label class="wcc-batch-mode-wrap">' . __e('batch.mode') . ' <select class="wcc-batch-mode">'
        . '<option value="replace">' . __e('batch.mode.replace') . '</option><option value="append">' . __e('batch.mode.append') . '</option>'
        . '<option value="find_replace">' . __e('batch.mode.find_replace') . '</option></select></label>' . "\n";
    $o .= '      <label class="wcc-batch-find-wrap" hidden>' . __e('batch.find') . ' <input type="text" class="wcc-batch-find"></label>' . "\n";
    $o .= '      <label class="wcc-batch-value-wrap">' . __e('batch.value') . ' <span class="wcc-batch-value-slot"></span></label>' . "\n";
    $o .= '      <p class="wcc-batch-sensitive-note" hidden>' . __e('batch.sensitive_note') . '</p>' . "\n";
    $o .= '    </div>' . "\n";
    $o .= '    <div class="wcc-batch-preview" aria-live="polite"></div>' . "\n";
    $o .= '    <label class="wcc-batch-ack-wrap" hidden><input type="checkbox" class="wcc-batch-ack"> <span class="wcc-batch-ack-text"></span></label>' . "\n";
    $o .= '    <div class="wcc-batch-dialog-actions">' . "\n";
    $o .= '      <button type="button" class="pill-btn wcc-batch-cancel">' . __e('btn.cancel') . '</button>' . "\n";
    $o .= '      <button type="button" class="pill-btn pill-info wcc-batch-preview-btn">' . __e('batch.preview') . '</button>' . "\n";
    $o .= '      <button type="button" class="pill-btn pill-success wcc-batch-apply" disabled>' . __e('batch.apply') . '</button>' . "\n";
    $o .= '    </div>' . "\n";
    $o .= '  </div>' . "\n";
    $o .= '</div>' . "\n";
    return $o;
}
