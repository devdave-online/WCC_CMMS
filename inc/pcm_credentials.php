<?php
/**
 * inc/pcm_credentials.php - People & Competence: credentials (certificates, licences, authorisations).
 *
 * A credential is a dated record (migration 0049): issued on a day, valid to a day or for good, backed by
 * evidence, approved when its type says so. A renewal is a NEW record that supersedes the old one; nothing
 * is deleted - a credential that must not count is revoked, with the reason.
 *
 * WHO DOES WHAT - every rule here, every page calls these functions, nothing reads the session:
 *   - anyone with pcm.view submits their OWN credential, with evidence when the type asks for it;
 *   - a holder of pcm.certs.approve records one for someone else (it counts at once: they are the approver)
 *     and approves or rejects what others submitted - never their own (also a CHECK in the table);
 *   - revoking needs pcm.certs.approve and a reason, never on one's own credential;
 *   - types, the expiry warning horizons and the upload limit are pcm.certs.manage (_pcm/credential_types.php).
 *
 * STATES. Stored: pending, active, rejected, revoked, superseded. An active one is SHOWN as valid, expiring
 * (inside the widest warning horizon) or expired - worked out from the date when it is read, so nothing has
 * to run for a credential to stop counting on the day it lapses.
 *
 * EVIDENCE is checked to be the PDF or image it claims (content, not name), stored in uploads/pcm_evidence
 * (deny-all over HTTP) under a random name, and read only through _pcm/evidence.php.
 *
 * EXPIRY NOTICES go to the holder at each warning horizon and on the day it lapses - then to the approvers
 * of the holder's workshop (and the plant-wide ones) as well. pcm_cred_expiry_sweep() never repeats a notice (warned_stage). It runs
 * at most once a day, the first time anyone opens People & Competence that day, and behind a button:
 * WCC ships no scheduled jobs.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pcm_skills.php';   /* pcm_audit(), pcm_holders_of() */

const PCM_EVIDENCE_DIR       = __DIR__ . '/../uploads/pcm_evidence';
const PCM_EVIDENCE_TYPES     = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const PCM_CRED_LEAD_KEY      = 'pcm.certs.lead_days';
const PCM_CRED_MAXMB_KEY     = 'pcm.certs.max_mb';
const PCM_CRED_SWEEP_KEY     = 'pcm.certs.last_sweep';
const PCM_CRED_DEFAULT_LEAD  = [30, 14, 7];
const PCM_CRED_DEFAULT_MAXMB = 10;
const PCM_CRED_VIEWERS       = ['pcm.certs.approve', 'pcm.people.view', 'manage_users'];   /* who sees someone else's */

/* ------------------------------------------------------------------ settings */

function pcm_setting(PDO $pdo, string $key): ?string
{
    $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false || $v === null ? null : (string)$v;
}

function pcm_setting_put(PDO $pdo, string $key, string $value): void
{
    $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'PCM\', ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute([$key, $value]);
}

/** Warning horizons in days: 1 to 6 distinct whole numbers 1 - 365, widest first; null when not that. Accepts "30, 14, 7" or a list. */
function pcm_cred_parse_lead($raw): ?array
{
    if (is_string($raw)) {
        $j = json_decode($raw, true);
        $raw = is_array($j) ? $j : preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
    }
    if (!is_array($raw) || $raw === [] || count($raw) > 6) { return null; }
    $out = [];
    foreach ($raw as $d) {
        $d = is_string($d) ? trim($d) : $d;
        if (is_string($d) && !ctype_digit($d)) { return null; }
        $d = (int)$d;
        if ($d < 1 || $d > 365 || in_array($d, $out, true)) { return null; }
        $out[] = $d;
    }
    rsort($out);
    return $out;
}

function pcm_cred_lead_days(PDO $pdo): array
{
    $v = pcm_setting($pdo, PCM_CRED_LEAD_KEY);
    if ($v !== null) {
        $p = pcm_cred_parse_lead($v);
        if ($p !== null) { return $p; }
        error_log('[WCC pcm credentials] ' . PCM_CRED_LEAD_KEY . ' is not a list of warning days; the defaults are used');
    }
    return PCM_CRED_DEFAULT_LEAD;
}

function pcm_cred_max_mb(PDO $pdo): int
{
    $v = pcm_setting($pdo, PCM_CRED_MAXMB_KEY);
    return $v !== null && ctype_digit($v) && (int)$v >= 1 && (int)$v <= 50 ? (int)$v : PCM_CRED_DEFAULT_MAXMB;
}

/** Save the horizons and the upload limit (pcm.certs.manage - the page checks it). Returns the errors. */
function pcm_cred_settings_save(PDO $pdo, string $lead, string $maxMb, int $actor): array
{
    $err = [];
    $p = pcm_cred_parse_lead($lead);
    if ($p === null) { $err[] = __('pcm.cred.err_lead'); }
    if (!ctype_digit(trim($maxMb)) || (int)$maxMb < 1 || (int)$maxMb > 50) { $err[] = __('pcm.cred.err_maxmb'); }
    if ($err !== []) { return $err; }
    $before = ['lead' => pcm_cred_lead_days($pdo), 'max_mb' => pcm_cred_max_mb($pdo)];
    pcm_setting_put($pdo, PCM_CRED_LEAD_KEY, json_encode($p));
    pcm_setting_put($pdo, PCM_CRED_MAXMB_KEY, (string)(int)$maxMb);
    pcm_audit($pdo, $actor, 'pcm.cred.settings', 'app_settings', 'pcm.certs', $before, ['lead' => $p, 'max_mb' => (int)$maxMb]);
    return [];
}

/* ------------------------------------------------------------------ types */

/** @return array<int, array> keyed by type_id, by name */
function pcm_cred_types(PDO $pdo, bool $includeInactive = false): array
{
    $out = [];
    $sql = 'SELECT * FROM pcm_credential_types' . ($includeInactive ? '' : ' WHERE active = 1') . ' ORDER BY name';
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $t) { $out[(int)$t['type_id']] = $t; }
    return $out;
}

/** Validate and store a type. Returns [type_id, []] or [0, errors]. */
function pcm_cred_type_save(PDO $pdo, array $in, int $actor): array
{
    $err  = [];
    $id   = (int)($in['type_id'] ?? 0);
    $code = strtoupper(trim((string)($in['code'] ?? '')));
    $name = trim((string)($in['name'] ?? ''));
    $cat  = trim((string)($in['category'] ?? ''));
    $desc = trim((string)($in['description'] ?? ''));
    $val  = trim((string)($in['validity_months'] ?? ''));
    $evi  = !empty($in['evidence_required']) ? 1 : 0;
    $apr  = !empty($in['approval_required']) ? 1 : 0;
    if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,39}$/', $code)) { $err[] = __('pcm.cred.err_code'); }
    if ($name === '' || mb_strlen($name) > 150) { $err[] = __('pcm.cred.err_name'); }
    if (mb_strlen($cat) > 80) { $err[] = __('pcm.cred.err_category'); }
    if ($val !== '' && (!ctype_digit($val) || (int)$val < 1 || (int)$val > 240)) { $err[] = __('pcm.cred.err_validity'); }
    $dup = $pdo->prepare('SELECT type_id FROM pcm_credential_types WHERE code = ? AND type_id <> ?');
    $dup->execute([$code, $id]);
    if ($dup->fetchColumn() !== false) { $err[] = __('pcm.cred.err_code_taken', ['code' => $code]); }
    if ($err !== []) { return [0, $err]; }

    $row = [$code, $name, $cat === '' ? null : $cat, $desc === '' ? null : $desc, $val === '' ? null : (int)$val, $evi, $apr];
    if ($id > 0) {
        $old = $pdo->prepare('SELECT * FROM pcm_credential_types WHERE type_id = ?');
        $old->execute([$id]);
        $before = $old->fetch(PDO::FETCH_ASSOC);
        if (!$before) { return [0, [__('pcm.cred.err_not_found')]]; }
        $pdo->prepare('UPDATE pcm_credential_types SET code = ?, name = ?, category = ?, description = ?, validity_months = ?,
                              evidence_required = ?, approval_required = ? WHERE type_id = ?')->execute(array_merge($row, [$id]));
        pcm_audit($pdo, $actor, 'pcm.cred_type.update', 'pcm_credential_types', (string)$id, $before, $row);
    } else {
        $pdo->prepare('INSERT INTO pcm_credential_types (code, name, category, description, validity_months, evidence_required, approval_required)
                       VALUES (?, ?, ?, ?, ?, ?, ?)')->execute($row);
        $id = (int)$pdo->lastInsertId();
        pcm_audit($pdo, $actor, 'pcm.cred_type.create', 'pcm_credential_types', (string)$id, null, $row);
    }
    return [$id, []];
}

/* ------------------------------------------------------------------ state */

/**
 * What a credential is today. Stored statuses pass through; an active one is valid, expiring (inside the
 * widest warning horizon) or expired. days = whole days to expiry (negative once lapsed), null without one.
 * @return array{state:string, days:?int}
 */
function pcm_cred_state(array $c, array $lead, ?string $today = null): array
{
    if ((string)$c['status'] !== 'active') { return ['state' => (string)$c['status'], 'days' => null]; }
    if (empty($c['expires_on'])) { return ['state' => 'valid', 'days' => null]; }
    $today ??= date('Y-m-d');
    $days = (int)round((strtotime((string)$c['expires_on']) - strtotime($today)) / 86400);
    if ($days < 0) { return ['state' => 'expired', 'days' => $days]; }
    return ['state' => $days <= (int)max($lead) ? 'expiring' : 'valid', 'days' => $days];
}

/**
 * A date plus whole months, held to the end of a shorter month: 31 Aug + 6 months is 28 Feb (29 in a leap
 * year), not 3 March - DateTime::modify('+6 months') overflows into the next month and would make the
 * credential last three days longer than it does.
 */
function pcm_cred_add_months(string $date, int $months): string
{
    [$y, $m, $day] = array_map('intval', explode('-', $date));
    $total = $y * 12 + ($m - 1) + $months;
    $ty = intdiv($total, 12);
    $tm = $total % 12 + 1;
    return sprintf('%04d-%02d-%02d', $ty, $tm, min($day, (int)date('t', mktime(0, 0, 0, $tm, 1, $ty))));
}

/** Does it count today? Active and not past its expiry date. */
function pcm_cred_counts(array $c, ?string $today = null): bool
{
    return (string)$c['status'] === 'active' && (empty($c['expires_on']) || (string)$c['expires_on'] >= ($today ?? date('Y-m-d')));
}

/** A state as a chip: words and a class - never colour alone. */
function pcm_cred_chip(array $state): string
{
    $cls = ['valid' => 'is-ok', 'expiring' => 'is-warn', 'expired' => 'is-err', 'pending' => 'is-info',
            'rejected' => 'is-err', 'revoked' => 'is-err', 'superseded' => ''][$state['state']] ?? '';
    $label = $state['state'] === 'expiring' ? ((int)$state['days'] === 0 ? __('pcm.cred.st_expires_today') : __n('pcm.cred.st_expiring_in', (int)$state['days']))
           : ($state['state'] === 'expired' ? __n('pcm.cred.st_expired_ago', abs((int)$state['days'])) : __('pcm.cred.st.' . $state['state']));
    return '<span class="pcm-chip ' . $cls . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

/** May $viewer see this credential (and its evidence)? The holder, or a holder of one of PCM_CRED_VIEWERS. */
function pcm_cred_can_view(int $viewer, array $viewerPerms, array $c): bool
{
    if ((int)$c['user_id'] === $viewer) { return true; }
    foreach (PCM_CRED_VIEWERS as $p) { if (!empty($viewerPerms[$p])) { return true; } }
    return false;
}

function pcm_cred_get(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT c.*, t.name AS type_name, t.code AS type_code, t.validity_months, t.evidence_required, t.approval_required,
                                COALESCE(NULLIF(TRIM(u.full_name), \'\'), u.username) AS holder
                           FROM pcm_credentials c JOIN pcm_credential_types t ON t.type_id = c.type_id JOIN users u ON u.user_id = c.user_id
                          WHERE c.credential_id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** Which credential types each person holds valid today: [user_id => [type_id => true]]. */
function pcm_cred_valid_types(PDO $pdo, ?array $userIds = null, ?string $today = null): array
{
    $today ??= date('Y-m-d');
    $sql = "SELECT DISTINCT user_id, type_id FROM pcm_credentials WHERE status = 'active' AND (expires_on IS NULL OR expires_on >= ?)";
    $args = [$today];
    if ($userIds !== null) {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) { return []; }
        $sql .= ' AND user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')';
        $args = array_merge($args, $userIds);
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$u, $t]) { $out[(int)$u][(int)$t] = true; }
    return $out;
}

/* ------------------------------------------------------------------ evidence */

/** A storage directory must deny HTTP outright before anything is stored in it. */
function pcm_dir_protected(string $dir): bool
{
    $ht = $dir . '/.htaccess';
    return is_dir($dir) && is_file($ht) && preg_match('/^\s*Require\s+all\s+denied\s*$/mi', (string)file_get_contents($ht)) === 1;
}

function pcm_evidence_dir_protected(): bool
{
    return pcm_dir_protected(PCM_EVIDENCE_DIR);
}

/** The type a file's first bytes say it is - independent of its name and of the browser's claim. */
function pcm_evidence_sniff(string $path): ?string
{
    $h = @fopen($path, 'rb');
    if ($h === false) { return null; }
    $b = (string)fread($h, 16);
    fclose($h);
    if (strncmp($b, '%PDF-', 5) === 0) { return 'application/pdf'; }
    if (strncmp($b, "\x89PNG\r\n\x1a\n", 8) === 0) { return 'image/png'; }
    if (strncmp($b, "\xFF\xD8\xFF", 3) === 0) { return 'image/jpeg'; }
    if (strncmp($b, 'RIFF', 4) === 0 && substr($b, 8, 4) === 'WEBP') { return 'image/webp'; }
    return null;
}

/**
 * Accept one uploaded file ($_FILES entry): present and complete, under $maxMb, one of $types by its CONTENT
 * (finfo and the magic bytes must agree), into $dir - which must deny HTTP. Stored under a random name;
 * nothing of the upload's name reaches the path. Evidence and training documents both come through here.
 * @param array<string,string> $types mime => stored extension
 * @return array{ok:bool, meta:?array, error:?string} meta null when no file was sent
 */
function pcm_file_accept(?array $file, string $dir, array $types, int $maxMb, string $typeErrorKey): array
{
    if ($file === null || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { return ['ok' => true, 'meta' => null, 'error' => null]; }
    $e = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE || (int)($file['size'] ?? 0) > $maxMb * 1024 * 1024) {
        return ['ok' => false, 'meta' => null, 'error' => __('pcm.cred.err_too_big', ['mb' => $maxMb])];
    }
    if ($e !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        return ['ok' => false, 'meta' => null, 'error' => __('pcm.cred.err_upload')];
    }
    $tmp = (string)$file['tmp_name'];
    $fi = (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $magic = pcm_evidence_sniff($tmp);
    if (!isset($types[$fi]) || $magic !== $fi) {
        return ['ok' => false, 'meta' => null, 'error' => __($typeErrorKey)];
    }
    if (!pcm_dir_protected($dir)) {
        error_log('[WCC pcm] ' . $dir . ' is missing or not deny-all; upload refused');
        return ['ok' => false, 'meta' => null, 'error' => __('pcm.cred.err_store')];
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $types[$fi];
    if (!move_uploaded_file($tmp, $dir . '/' . $stored)) {
        return ['ok' => false, 'meta' => null, 'error' => __('pcm.cred.err_store')];
    }
    $shown = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', basename((string)($file['name'] ?? 'file'))) ?? 'file';
    return ['ok' => true, 'error' => null, 'meta' => [
        'file' => $stored, 'name' => mb_substr($shown, 0, 200), 'mime' => $fi,
        'size' => (int)filesize($dir . '/' . $stored), 'sha256' => hash_file('sha256', $dir . '/' . $stored),
    ]];
}

/** Certification evidence: a PDF or a photo, up to the configured size, into uploads/pcm_evidence. */
function pcm_evidence_accept(PDO $pdo, ?array $file): array
{
    return pcm_file_accept($file, PCM_EVIDENCE_DIR, PCM_EVIDENCE_TYPES, pcm_cred_max_mb($pdo), 'pcm.cred.err_type');
}

/* ------------------------------------------------------------------ writes */

/**
 * Submit (own) or record (for someone else, approvers only) a credential.
 * $in: user_id (default: the actor), type_id, issued_on, expires_on (optional - from the type's validity
 * when empty), reference, issuer, renew_of (the credential this one renews).
 * @return array{ok:bool, id?:int, status?:string, error?:string}
 */
function pcm_cred_submit(PDO $pdo, int $actor, array $actorPerms, array $in, ?array $evidence): array
{
    $fail = static fn(string $k, array $v = []): array => ['ok' => false, 'error' => __($k, $v)];
    $userId  = (int)($in['user_id'] ?? 0) ?: $actor;
    $forOther = $userId !== $actor;
    $approver = !empty($actorPerms['pcm.certs.approve']);
    if ($forOther && !$approver) { return $fail('pcm.cred.err_not_yours'); }

    $st = $pdo->prepare("SELECT user_id, COALESCE(NULLIF(TRIM(full_name), ''), username) AS name FROM users WHERE user_id = ? AND status = 'active'");
    $st->execute([$userId]);
    $holder = $st->fetch(PDO::FETCH_ASSOC);
    if (!$holder) { return $fail('pcm.cred.err_person'); }

    $types = pcm_cred_types($pdo);
    $typeId = (int)($in['type_id'] ?? 0);
    if (!isset($types[$typeId])) { return $fail('pcm.cred.err_type_pick'); }
    $type = $types[$typeId];

    $today  = date('Y-m-d');
    $issued = trim((string)($in['issued_on'] ?? ''));
    $d = DateTime::createFromFormat('!Y-m-d', $issued);
    if (!$d || $d->format('Y-m-d') !== $issued || $issued > $today) { return $fail('pcm.cred.err_issued'); }
    $expires = trim((string)($in['expires_on'] ?? ''));
    if ($expires === '') {
        $expires = $type['validity_months'] === null ? null : pcm_cred_add_months($issued, (int)$type['validity_months']);
    } else {
        $x = DateTime::createFromFormat('!Y-m-d', $expires);
        if (!$x || $x->format('Y-m-d') !== $expires || $expires < $issued) { return $fail('pcm.cred.err_expires'); }
    }
    $ref    = trim((string)($in['reference'] ?? ''));
    $issuer = trim((string)($in['issuer'] ?? ''));
    if (mb_strlen($ref) > 100 || mb_strlen($issuer) > 150) { return $fail('pcm.cred.err_text'); }
    if ((int)$type['evidence_required'] === 1 && $evidence === null) { return $fail('pcm.cred.err_evidence'); }

    $renewOf = (int)($in['renew_of'] ?? 0);
    if ($renewOf > 0) {
        $old = pcm_cred_get($pdo, $renewOf);
        if (!$old || (int)$old['user_id'] !== $userId || (int)$old['type_id'] !== $typeId || $old['status'] !== 'active') { return $fail('pcm.cred.err_renew'); }
    }
    $dup = $pdo->prepare("SELECT 1 FROM pcm_credentials WHERE user_id = ? AND type_id = ? AND status = 'pending'");
    $dup->execute([$userId, $typeId]);
    if ($dup->fetchColumn()) { return $fail('pcm.cred.err_pending'); }

    /* it counts at once when no approval is needed, or when an approver records it for someone else */
    $status  = ((int)$type['approval_required'] === 1 && !$forOther) ? 'pending' : 'active';
    $decider = $status === 'active' && $forOther ? $actor : null;
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $pdo->prepare('INSERT INTO pcm_credentials (user_id, type_id, status, issued_on, expires_on, reference, issuer,
                              evidence_file, evidence_name, evidence_mime, evidence_size, evidence_sha256,
                              submitted_by, decided_by, decided_at, supersedes_id)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $typeId, $status, $issued, $expires, $ref === '' ? null : $ref, $issuer === '' ? null : $issuer,
                       $evidence['file'] ?? null, $evidence['name'] ?? null, $evidence['mime'] ?? null, $evidence['size'] ?? null, $evidence['sha256'] ?? null,
                       $actor, $decider, $decider === null ? null : date('Y-m-d H:i:s'), $renewOf > 0 ? $renewOf : null]);
        $id = (int)$pdo->lastInsertId();
        if ($status === 'active' && $renewOf > 0) {
            $pdo->prepare("UPDATE pcm_credentials SET status = 'superseded' WHERE credential_id = ? AND status = 'active'")->execute([$renewOf]);
        }
        pcm_audit($pdo, $actor, $forOther ? 'pcm.cred.record' : 'pcm.cred.submit', 'pcm_credentials', (string)$id, null,
                  ['user_id' => $userId, 'type' => $type['code'], 'status' => $status, 'issued_on' => $issued, 'expires_on' => $expires,
                   'renews' => $renewOf ?: null, 'evidence_sha256' => $evidence['sha256'] ?? null]);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    $typeName = (string)$type['name'];
    $person = (string)$holder['name'];
    if ($status === 'pending') {
        /* OP-66/72: through the event registry, in each reader's language; never the actor, never the holder */
        require_once __DIR__ . '/notify_events.php';
        wcc_notify_event_send($pdo, 'pcm.cred_pending', ['subject' => [$userId]], $actor, 'pcm.cred.n_pending',
            ['person' => $person, 'type' => $typeName], '/_pcm/approvals.php', 'info', [$userId]);
    } elseif ($forOther) {
        require_once __DIR__ . '/notify_events.php';
        wcc_notify_event_send($pdo, 'pcm.cred_recorded', ['subject' => [$userId]], $actor, 'pcm.cred.n_recorded',
            ['type' => $typeName], '/_pcm/credentials.php', 'success');
    }
    return ['ok' => true, 'id' => $id, 'status' => $status];
}

/**
 * Approve or reject a pending credential: pcm.certs.approve, never one's own; a rejection says why.
 * @return array{ok:bool, error?:string}
 */
function pcm_cred_decide(PDO $pdo, int $actor, array $actorPerms, int $credId, bool $approve, string $note = ''): array
{
    if (empty($actorPerms['pcm.certs.approve'])) { return ['ok' => false, 'error' => __('pcm.cred.err_not_approver')]; }
    $c = pcm_cred_get($pdo, $credId);
    if (!$c || $c['status'] !== 'pending') { return ['ok' => false, 'error' => __('pcm.cred.err_not_pending')]; }
    if ((int)$c['user_id'] === $actor) { return ['ok' => false, 'error' => __('pcm.cred.err_self_approve')]; }
    $note = trim($note);
    if (!$approve && $note === '') { return ['ok' => false, 'error' => __('pcm.cred.err_reason')]; }
    if (mb_strlen($note) > 255) { return ['ok' => false, 'error' => __('pcm.cred.err_text')]; }

    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $upd = $pdo->prepare("UPDATE pcm_credentials SET status = ?, decided_by = ?, decided_at = ?, decision_note = ? WHERE credential_id = ? AND status = 'pending'");
        $upd->execute([$approve ? 'active' : 'rejected', $actor, date('Y-m-d H:i:s'), $note === '' ? null : $note, $credId]);
        if ($upd->rowCount() !== 1) { throw new RuntimeException('pending credential changed under the decision'); }
        if ($approve && !empty($c['supersedes_id'])) {
            $pdo->prepare("UPDATE pcm_credentials SET status = 'superseded' WHERE credential_id = ? AND status = 'active'")->execute([(int)$c['supersedes_id']]);
        }
        pcm_audit($pdo, $actor, $approve ? 'pcm.cred.approve' : 'pcm.cred.reject', 'pcm_credentials', (string)$credId,
                  ['status' => 'pending'], ['status' => $approve ? 'active' : 'rejected'], $note === '' ? null : $note);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    $typeName = (string)$c['type_name'];
    require_once __DIR__ . '/notify_events.php';   /* OP-66/72 */
    wcc_notify_event_send($pdo, $approve ? 'pcm.cred_approved' : 'pcm.cred_rejected', ['subject' => [(int)$c['user_id']]], $actor,
        $approve ? 'pcm.cred.n_approved' : 'pcm.cred.n_rejected', $approve ? ['type' => $typeName] : ['type' => $typeName, 'reason' => $note],
        '/_pcm/credentials.php', $approve ? 'success' : 'warning');
    return ['ok' => true];
}

/**
 * Revoke an active credential: pcm.certs.approve, never one's own, always with a reason. It stays on record.
 * @return array{ok:bool, error?:string}
 */
function pcm_cred_revoke(PDO $pdo, int $actor, array $actorPerms, int $credId, string $reason): array
{
    if (empty($actorPerms['pcm.certs.approve'])) { return ['ok' => false, 'error' => __('pcm.cred.err_not_approver')]; }
    $c = pcm_cred_get($pdo, $credId);
    if (!$c || $c['status'] !== 'active') { return ['ok' => false, 'error' => __('pcm.cred.err_not_active')]; }
    if ((int)$c['user_id'] === $actor) { return ['ok' => false, 'error' => __('pcm.cred.err_self_revoke')]; }
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason) > 255) { return ['ok' => false, 'error' => __('pcm.cred.err_reason')]; }
    $pdo->prepare("UPDATE pcm_credentials SET status = 'revoked', revoked_by = ?, revoked_at = ?, revoke_reason = ? WHERE credential_id = ? AND status = 'active'")
        ->execute([$actor, date('Y-m-d H:i:s'), $reason, $credId]);
    pcm_audit($pdo, $actor, 'pcm.cred.revoke', 'pcm_credentials', (string)$credId, ['status' => 'active'], ['status' => 'revoked'], $reason);
    $typeName = (string)$c['type_name'];
    require_once __DIR__ . '/notify_events.php';   /* OP-66/72 */
    wcc_notify_event_send($pdo, 'pcm.cred_revoked', ['subject' => [(int)$c['user_id']]], $actor, 'pcm.cred.n_revoked',
        ['type' => $typeName, 'reason' => $reason], '/_pcm/credentials.php', 'warning');
    return ['ok' => true];
}

/* ------------------------------------------------------------------ prerequisites */

/** [skill_id => [type_id, ...]] - only active credential types count as a prerequisite. */
function pcm_skill_prereqs(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT p.skill_id, p.type_id FROM pcm_skill_prereqs p JOIN pcm_credential_types t ON t.type_id = p.type_id AND t.active = 1')->fetchAll(PDO::FETCH_NUM) as [$s, $t]) {
        $out[(int)$s][] = (int)$t;
    }
    return $out;
}

function pcm_skill_prereqs_save(PDO $pdo, int $skillId, array $typeIds, int $actor): void
{
    $typeIds = array_values(array_unique(array_filter(array_map('intval', $typeIds), static fn($v) => $v > 0)));
    $cur = $pdo->prepare('SELECT type_id FROM pcm_skill_prereqs WHERE skill_id = ? ORDER BY type_id');
    $cur->execute([$skillId]);
    $before = array_map('intval', $cur->fetchAll(PDO::FETCH_COLUMN));
    sort($typeIds);
    if ($before === $typeIds) { return; }
    $pdo->prepare('DELETE FROM pcm_skill_prereqs WHERE skill_id = ?')->execute([$skillId]);
    $ins = $pdo->prepare('INSERT INTO pcm_skill_prereqs (skill_id, type_id) SELECT ?, type_id FROM pcm_credential_types WHERE type_id = ?');
    foreach ($typeIds as $t) { $ins->execute([$skillId, $t]); }
    pcm_audit($pdo, $actor, 'pcm.skill.prereqs', 'pcm_skills', (string)$skillId, $before, $typeIds);
}

/* ------------------------------------------------------------------ expiry */

/**
 * Warn about expiring and expired credentials. Each active credential with an expiry date is in exactly one
 * stage per run: the closest horizon its days-left fall inside, or -1 once it has lapsed. A stage is sent
 * once (warned_stage), so running twice, or catching up after the server was off for a week, sends what one
 * run would. The holder is told at every stage; on the day it lapses the approvers are told too - those of
 * the holder's workshop and the plant-wide ones (no workshop of their own), or all of them when the holder
 * has no workshop, so a workshop without an approver of its own still reaches someone.
 * @return array{scanned:int, sent:int, details:list<string>}
 */
function pcm_cred_expiry_sweep(PDO $pdo, bool $send = true, ?string $today = null): array
{
    $today ??= date('Y-m-d');
    $lead = pcm_cred_lead_days($pdo);
    $rows = $pdo->prepare("SELECT c.credential_id, c.user_id, c.expires_on, c.warned_stage, t.name AS type_name, u.workshop_id,
                                  COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS holder
                             FROM pcm_credentials c
                             JOIN pcm_credential_types t ON t.type_id = c.type_id
                             JOIN users u ON u.user_id = c.user_id AND u.status = 'active'
                            WHERE c.status = 'active' AND c.expires_on IS NOT NULL AND c.expires_on <= ?");
    $rows->execute([(new DateTime($today))->modify('+' . max($lead) . ' days')->format('Y-m-d')]);
    $out = ['scanned' => 0, 'sent' => 0, 'details' => []];
    $mark = $pdo->prepare('UPDATE pcm_credentials SET warned_stage = ? WHERE credential_id = ?');
    $approvers = null;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out['scanned']++;
        $days = (int)round((strtotime((string)$r['expires_on']) - strtotime($today)) / 86400);
        $stage = null;
        if ($days < 0) { $stage = -1; }
        else { foreach ($lead as $h) { if ($days <= $h) { $stage = $h; } } }   /* widest first: keeps narrowing */
        if ($stage === null || ($r['warned_stage'] !== null && (int)$r['warned_stage'] <= $stage)) { continue; }
        $out['details'][] = sprintf('%s / %s: %d day(s) -> stage %d', $r['holder'], $r['type_name'], $days, $stage);
        if ($send) {
            $typeName = (string)$r['type_name'];
            $when = (string)$r['expires_on'];
            /* OP-66/72: through the registry, in the reader's language; the plural is chosen here, as __n() does */
            require_once __DIR__ . '/notify_events.php';
            $date = ['date' => $when, 'f' => 'j M Y'];
            $out['sent'] += count(wcc_notify_event_send($pdo, 'pcm.cred_expiry', ['subject' => [(int)$r['user_id']]], 0,
                $stage === -1 ? 'pcm.cred.n_expired' : 'pcm.cred.n_expiring' . ($days === 1 ? '.one' : '.other'),
                $stage === -1 ? ['type' => $typeName, 'date' => $date] : ['n' => $days, 'type' => $typeName, 'date' => $date],
                '/_pcm/credentials.php', $stage === -1 || $days <= 7 ? 'danger' : 'warning'));
            if ($stage === -1) {
                $approvers ??= pcm_holders_of($pdo, 'pcm.certs.approve');
                $ws = $r['workshop_id'] === null ? null : (int)$r['workshop_id'];
                /* the holder's workshop's approvers and the plant-wide ones (no workshop); everyone for a holder with none */
                $mgr = array_keys(array_filter($approvers, static fn($a) => $ws === null || $a['workshop_id'] === null || $a['workshop_id'] === $ws));
                $mgr = array_values(array_diff($mgr, [(int)$r['user_id']]));
                $holder = (string)$r['holder'];
                $out['sent'] += count(wcc_notify_event_send($pdo, 'pcm.cred_expiry_mgr', ['workshop_approvers' => $mgr], 0, 'pcm.cred.n_expired_mgr',
                    ['person' => $holder, 'type' => $typeName, 'date' => $date], '/_pcm/credentials.php?state=expired', 'danger', [(int)$r['user_id']]));
            }
        }
        $mark->execute([$stage, (int)$r['credential_id']]);
    }
    return $out;
}

/** The first People & Competence page of the day runs the sweep (WCC ships no scheduled jobs). Never throws. */
function pcm_cred_sweep_if_due(PDO $pdo): void
{
    try {
        $today = date('Y-m-d');
        if (pcm_setting($pdo, PCM_CRED_SWEEP_KEY) === $today) { return; }
        pcm_setting_put($pdo, PCM_CRED_SWEEP_KEY, $today);   /* first: a concurrent page view does not sweep twice */
        pcm_cred_expiry_sweep($pdo);
    } catch (Throwable $e) {
        error_log('[WCC pcm credentials] expiry sweep failed: ' . $e->getMessage());
    }
}
