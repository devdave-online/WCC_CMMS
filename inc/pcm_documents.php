<?php
/**
 * inc/pcm_documents.php - People & Competence: training documents, assignments and electronic signatures.
 *
 * CONTENT. A version is a work instruction (inc/pcm_wi.php): purpose, PPE / tools / parts, and sections of numbered
 * steps with key points, reasons, a safety callout and a photo. Photos are pcm_doc_images rows of that version
 * (a revision copies them; the file is shared) in uploads/pcm_docs, served only by _pcm/doc_image.php.
 *
 * VERSIONS. A document has versions: draft -> review -> approved -> superseded (or withdrawn). Only a draft
 * is edited. Sending it for review freezes its content_hash; approving it - by someone who neither wrote nor
 * sent it, with their password - numbers it (the next major, .0), supersedes the previous approved version,
 * and is itself a signature with the meaning "approval". A new revision starts as a draft copy of the
 * approved one (numbered <major>.<n>).
 *
 * ASSIGNMENTS. People are assigned an approved version: to read and sign, or for a practical sign-off by a
 * trainer (when the version has one). When a version is approved, open assignments of the one it replaces
 * move to it; if it "requires retraining", everyone who signed the previous one and everyone holding a level
 * in a skill it trains is assigned again.
 *
 * SIGNATURES (21 CFR 11.50 / 11.200). Each signs with their own password (throttled - inc/ratelimit.php).
 * A record keeps the printed name, the database clock's time, the meaning, the exact statement shown, the
 * hash of the version's content, an optional drawing, and - for a trainer - the evaluation. Every record is
 * chained: record_hash covers its fields and the previous record's hash, under a lock, so a removed or
 * changed row shows up in pcm_sig_chain_verify(). Nothing is deleted; a record that must not count is voided
 * with a reason. Signatures carried over from DTMS are legacy: they keep DTMS's hash and sit outside the chain.
 *
 * A practical sign-off that passes PROPOSES the levels the version trains (a level request, inc/pcm_skills.php);
 * an assessor still validates them.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pcm_skills.php';        /* pcm_audit(), pcm_holders_of(), pcm_request_level() */
require_once __DIR__ . '/pcm_credentials.php';   /* pcm_file_accept(), pcm_dir_protected(), pcm_setting() */
require_once __DIR__ . '/pcm_wi.php';            /* the work-instruction content: pcm_wi_parse(), pcm_wi_render() */

const PCM_DOCS_DIR        = __DIR__ . '/../uploads/pcm_docs';        /* step photos */
const PCM_DOC_IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const PCM_DOC_IMAGE_MAX_MB = 10;
const PCM_DOC_IMAGE_MAX_PER_VERSION = 300;
const PCM_DOC_TYPES       = ['document', 'procedure', 'work_instruction', 'training_session'];
const PCM_SIG_HEAD_KEY    = 'pcm.sig.chain_head';
const PCM_SIG_IMAGE_MAX   = 300 * 1024;

/* ------------------------------------------------------------------ reading */

function pcm_doc_can_author(array $perms): bool
{
    return !empty($perms['pcm.docs.author']) || !empty($perms['pcm.docs.approve']);
}

function pcm_doc_get(PDO $pdo, int $docId): ?array
{
    $st = $pdo->prepare('SELECT * FROM pcm_documents WHERE document_id = ?');
    $st->execute([$docId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** A version with its document's code, title and type. */
function pcm_doc_version(PDO $pdo, int $versionId): ?array
{
    $st = $pdo->prepare('SELECT v.*, d.code, d.title, d.doc_type, d.owner_id, d.active
                           FROM pcm_doc_versions v JOIN pcm_documents d ON d.document_id = v.document_id WHERE v.version_id = ?');
    $st->execute([$versionId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** @return list<array> newest first */
function pcm_doc_versions(PDO $pdo, int $docId): array
{
    $st = $pdo->prepare('SELECT * FROM pcm_doc_versions WHERE document_id = ? ORDER BY version_id DESC');
    $st->execute([$docId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function pcm_doc_current(PDO $pdo, int $docId): ?array
{
    $st = $pdo->prepare("SELECT * FROM pcm_doc_versions WHERE document_id = ? AND status = 'approved' ORDER BY version_id DESC LIMIT 1");
    $st->execute([$docId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The draft or the version in review, if there is one - there is never more than one. */
function pcm_doc_open_draft(PDO $pdo, int $docId): ?array
{
    $st = $pdo->prepare("SELECT * FROM pcm_doc_versions WHERE document_id = ? AND status IN ('draft', 'review') ORDER BY version_id DESC LIMIT 1");
    $st->execute([$docId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** "2.0", or "1.2" for a draft. */
function pcm_doc_number(array $v): string
{
    return (int)$v['major'] . '.' . (int)$v['minor'];
}

/** The skills a version trains: [skill_id => level]. */
function pcm_doc_skills(PDO $pdo, int $versionId): array
{
    $st = $pdo->prepare('SELECT skill_id, level FROM pcm_doc_skills WHERE version_id = ?');
    $st->execute([$versionId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$s, $l]) { $out[(int)$s] = (int)$l; }
    return $out;
}

/** A version's work instruction; content that cannot be read is shown as an empty one, never as raw text. */
function pcm_doc_wi(array $v): array
{
    $wi = pcm_wi_parse($v['content'] ?? null);
    return $wi ?? ['wi' => 1, 'purpose' => '', 'ppe' => [], 'tools' => [], 'parts' => [], 'sections' => []];
}

/**
 * What a signature on this version names: its title and its work instruction, each photo by the sha256 of its
 * file (not by row id - a revision's copied rows get new ids but show the same pictures).
 */
function pcm_doc_hash(PDO $pdo, array $v): string
{
    $wi = pcm_doc_wi($v);
    $imgs = pcm_doc_images($pdo, (int)$v['version_id']);
    foreach ($wi['sections'] as &$sec) {
        foreach ($sec['steps'] as &$st) {
            if ($st['image'] !== null) { $st['image'] = ['sha256' => (string)($imgs[$st['image']['id']]['sha256'] ?? 'missing'), 'alt' => $st['image']['alt']]; }
        }
        unset($st);
    }
    unset($sec);
    return hash('sha256', json_encode(['kind' => 'wi1', 'title' => (string)$v['title'], 'body' => $wi], JSON_UNESCAPED_UNICODE));
}

/** A version's photos: [image_id => row]. */
function pcm_doc_images(PDO $pdo, int $versionId): array
{
    $st = $pdo->prepare('SELECT * FROM pcm_doc_images WHERE version_id = ? ORDER BY image_id');
    $st->execute([$versionId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[(int)$r['image_id']] = $r; }
    return $out;
}

/** One photo with the version it belongs to (for the gated proxy). */
function pcm_doc_image_get(PDO $pdo, int $imageId): ?array
{
    $st = $pdo->prepare('SELECT i.*, v.status, v.document_id, v.version_id FROM pcm_doc_images i JOIN pcm_doc_versions v ON v.version_id = i.version_id WHERE i.image_id = ?');
    $st->execute([$imageId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Add a photo to a draft (authors): a JPEG, PNG or WebP by its content, into uploads/pcm_docs. The editor
 * uploads it as soon as it is picked; a photo no step shows is removed when the draft is saved.
 * @return array{ok:bool, image_id?:int, error?:string}
 */
function pcm_doc_image_add(PDO $pdo, int $actor, array $perms, int $versionId, ?array $file): array
{
    if (!pcm_doc_can_author($perms)) { return ['ok' => false, 'error' => __('pcm.doc.err_not_author')]; }
    $v = pcm_doc_version($pdo, $versionId);
    if (!$v || $v['status'] !== 'draft') { return ['ok' => false, 'error' => __('pcm.doc.err_not_draft')]; }
    if (count(pcm_doc_images($pdo, $versionId)) >= PCM_DOC_IMAGE_MAX_PER_VERSION) {
        return ['ok' => false, 'error' => __('pcm.wi.err_photo_count', ['n' => PCM_DOC_IMAGE_MAX_PER_VERSION])];
    }
    $up = pcm_file_accept($file, PCM_DOCS_DIR, PCM_DOC_IMAGE_TYPES, PCM_DOC_IMAGE_MAX_MB, 'pcm.wi.err_photo_type');
    if (!$up['ok']) { return ['ok' => false, 'error' => (string)$up['error']]; }
    if ($up['meta'] === null) { return ['ok' => false, 'error' => __('pcm.cred.err_upload')]; }
    $m = $up['meta'];
    $pdo->prepare('INSERT INTO pcm_doc_images (version_id, file, sha256, mime, bytes, created_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$versionId, $m['file'], $m['sha256'], $m['mime'], $m['size'], $actor]);
    $id = (int)$pdo->lastInsertId();
    pcm_audit($pdo, $actor, 'pcm.doc.photo', 'pcm_doc_images', (string)$id, null, ['version_id' => $versionId, 'sha256' => $m['sha256'], 'bytes' => $m['size']]);
    return ['ok' => true, 'image_id' => $id];
}

/** Remove photo rows of a version that its content does not show; a file goes too when no other row uses it. */
function pcm_doc_images_prune(PDO $pdo, int $versionId, array $keepIds): int
{
    $gone = 0;
    $other = $pdo->prepare('SELECT 1 FROM pcm_doc_images WHERE file = ? AND image_id <> ? LIMIT 1');
    foreach (pcm_doc_images($pdo, $versionId) as $id => $r) {
        if (in_array($id, $keepIds, true)) { continue; }
        $pdo->prepare('DELETE FROM pcm_doc_images WHERE image_id = ?')->execute([$id]);
        $other->execute([$r['file'], $id]);
        if (!$other->fetchColumn() && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', (string)$r['file'])) { @unlink(PCM_DOCS_DIR . '/' . $r['file']); }
        $gone++;
    }
    return $gone;
}

/**
 * May $viewer read this version? Authors and approvers: any version. pcm.people.view: approved and superseded
 * ones. Anyone else: only a version assigned to them.
 */
function pcm_doc_can_read(PDO $pdo, int $viewer, array $perms, array $v): bool
{
    if (pcm_doc_can_author($perms)) { return true; }
    if (!empty($perms['pcm.people.view']) && in_array($v['status'], ['approved', 'superseded', 'withdrawn'], true)) { return true; }
    $st = $pdo->prepare('SELECT 1 FROM pcm_assignments WHERE version_id = ? AND user_id = ? LIMIT 1');
    $st->execute([(int)$v['version_id'], $viewer]);
    return (bool)$st->fetchColumn();
}

/* ------------------------------------------------------------------ writing documents */

/**
 * A new document: its code, title and kind, and an empty draft 0.1.
 * @return array{ok:bool, document_id?:int, version_id?:int, error?:string}
 */
function pcm_doc_create(PDO $pdo, int $actor, array $perms, string $code, string $title, string $type): array
{
    if (!pcm_doc_can_author($perms)) { return ['ok' => false, 'error' => __('pcm.doc.err_not_author')]; }
    $code = strtoupper(trim($code));
    $title = trim($title);
    if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,39}$/', $code)) { return ['ok' => false, 'error' => __('pcm.doc.err_code')]; }
    if ($title === '' || mb_strlen($title) > 200) { return ['ok' => false, 'error' => __('pcm.doc.err_title')]; }
    if (!in_array($type, PCM_DOC_TYPES, true)) { return ['ok' => false, 'error' => __('pcm.doc.err_type')]; }
    $dup = $pdo->prepare('SELECT 1 FROM pcm_documents WHERE code = ?');
    $dup->execute([$code]);
    if ($dup->fetchColumn()) { return ['ok' => false, 'error' => __('pcm.doc.err_code_taken', ['code' => $code])]; }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO pcm_documents (code, title, doc_type, owner_id) VALUES (?, ?, ?, ?)')->execute([$code, $title, $type, $actor]);
        $docId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO pcm_doc_versions (document_id, major, minor, status, content, has_evaluation, created_by)
                       VALUES (?, 0, 1, 'draft', ?, ?, ?)")->execute([$docId, json_encode(pcm_wi_empty()), $type === 'training_session' ? 1 : 0, $actor]);
        $verId = (int)$pdo->lastInsertId();
        pcm_audit($pdo, $actor, 'pcm.doc.create', 'pcm_documents', (string)$docId, null, ['code' => $code, 'title' => $title, 'type' => $type]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'document_id' => $docId, 'version_id' => $verId];
}

/**
 * Save a draft: the title, the work instruction (wi_json, as the editor sends it - pcm_wi_parse() is the gate),
 * the change note, the flags and the skills it trains ([skill_id => level 1-3]). Drafts only. A photo may be
 * shown only if it was uploaded to this draft; photos no step shows any more are removed.
 * @return array{ok:bool, error?:string}
 */
function pcm_doc_save_draft(PDO $pdo, int $actor, array $perms, int $versionId, array $in): array
{
    if (!pcm_doc_can_author($perms)) { return ['ok' => false, 'error' => __('pcm.doc.err_not_author')]; }
    $v = pcm_doc_version($pdo, $versionId);
    if (!$v || $v['status'] !== 'draft') { return ['ok' => false, 'error' => __('pcm.doc.err_not_draft')]; }
    $title = trim((string)($in['title'] ?? $v['title']));
    if ($title === '' || mb_strlen($title) > 200) { return ['ok' => false, 'error' => __('pcm.doc.err_title')]; }
    $note = trim((string)($in['change_note'] ?? ''));
    if (mb_strlen($note) > 500) { return ['ok' => false, 'error' => __('pcm.doc.err_note')]; }
    $raw = (string)($in['wi_json'] ?? '');
    $wi = strlen($raw) <= 4 * 1024 * 1024 ? pcm_wi_parse($raw) : null;
    if ($wi === null) { return ['ok' => false, 'error' => __('pcm.wi.err_invalid')]; }
    $mine = array_keys(pcm_doc_images($pdo, $versionId));
    $shown = pcm_wi_image_ids($wi);
    if (array_diff($shown, $mine) !== []) { return ['ok' => false, 'error' => __('pcm.wi.err_photo_foreign')]; }
    $content = json_encode($wi, JSON_UNESCAPED_UNICODE);
    $skills = [];
    foreach ((array)($in['skills'] ?? []) as $sid => $lvl) {
        $lvl = (int)$lvl;
        if ((int)$sid > 0 && $lvl >= 1 && $lvl <= 3) { $skills[(int)$sid] = $lvl; }
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE pcm_documents SET title = ? WHERE document_id = ?')->execute([$title, (int)$v['document_id']]);
        $pdo->prepare('UPDATE pcm_doc_versions SET content = ?, change_note = ?, requires_retraining = ?, has_evaluation = ?
                        WHERE version_id = ? AND status = \'draft\'')
            ->execute([$content, $note === '' ? null : $note, !empty($in['requires_retraining']) ? 1 : 0, !empty($in['has_evaluation']) ? 1 : 0, $versionId]);
        $pdo->prepare('DELETE FROM pcm_doc_skills WHERE version_id = ?')->execute([$versionId]);
        $ins = $pdo->prepare('INSERT INTO pcm_doc_skills (version_id, skill_id, level) SELECT ?, skill_id, ? FROM pcm_skills WHERE skill_id = ?');
        foreach ($skills as $sid => $lvl) { $ins->execute([$versionId, $lvl, $sid]); }
        $pruned = pcm_doc_images_prune($pdo, $versionId, $shown);
        pcm_audit($pdo, $actor, 'pcm.doc.save', 'pcm_doc_versions', (string)$versionId, null,
                  ['sections' => count($wi['sections']), 'steps' => pcm_wi_step_count($wi), 'photos' => count($shown), 'photos_removed' => $pruned]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true];
}

/** Send a draft for review: it must have a body; its content hash is frozen here. */
function pcm_doc_submit(PDO $pdo, int $actor, array $perms, int $versionId): array
{
    if (!pcm_doc_can_author($perms)) { return ['ok' => false, 'error' => __('pcm.doc.err_not_author')]; }
    $v = pcm_doc_version($pdo, $versionId);
    if (!$v || $v['status'] !== 'draft') { return ['ok' => false, 'error' => __('pcm.doc.err_not_draft')]; }
    if (pcm_wi_step_count(pcm_doc_wi($v)) === 0) { return ['ok' => false, 'error' => __('pcm.doc.err_empty')]; }
    $pdo->prepare("UPDATE pcm_doc_versions SET status = 'review', content_hash = ?, submitted_by = ?, submitted_at = NOW(), review_note = NULL
                   WHERE version_id = ? AND status = 'draft'")->execute([pcm_doc_hash($pdo, $v), $actor, $versionId]);
    pcm_audit($pdo, $actor, 'pcm.doc.submit', 'pcm_doc_versions', (string)$versionId);
    $label = $v['code'] . ' ' . $v['title'];
    require_once __DIR__ . '/notify_events.php';   /* OP-66/72: the site's choice; the reader's language */
    wcc_notify_event_send($pdo, 'pcm.doc_review', ['doc_authors' => [(int)$v['created_by'], $actor]], $actor, 'pcm.doc.n_review',
        ['doc' => $label], '/_pcm/document.php?id=' . (int)$v['document_id'], 'info');
    return ['ok' => true];
}

/** Send a version in review back to draft, with the reason. */
function pcm_doc_return(PDO $pdo, int $actor, array $perms, int $versionId, string $note): array
{
    if (empty($perms['pcm.docs.approve'])) { return ['ok' => false, 'error' => __('pcm.doc.err_not_approver')]; }
    $v = pcm_doc_version($pdo, $versionId);
    if (!$v || $v['status'] !== 'review') { return ['ok' => false, 'error' => __('pcm.doc.err_not_review')]; }
    $note = trim($note);
    if ($note === '' || mb_strlen($note) > 500) { return ['ok' => false, 'error' => __('pcm.doc.err_return_note')]; }
    $pdo->prepare("UPDATE pcm_doc_versions SET status = 'draft', content_hash = NULL, review_note = ? WHERE version_id = ? AND status = 'review'")
        ->execute([$note, $versionId]);
    pcm_audit($pdo, $actor, 'pcm.doc.return', 'pcm_doc_versions', (string)$versionId, null, null, $note);
    $label = $v['code'] . ' ' . $v['title'];
    require_once __DIR__ . '/notify_events.php';   /* OP-66/72 */
    wcc_notify_event_send($pdo, 'pcm.doc_returned', ['doc_authors' => [(int)$v['submitted_by'], (int)$v['created_by']]], $actor, 'pcm.doc.n_returned',
        ['doc' => $label, 'note' => $note], '/_pcm/document.php?id=' . (int)$v['document_id'], 'warning');
    return ['ok' => true];
}

/**
 * A new draft from the approved version: same work instruction, flags and skills; numbered <major>.<next>.
 * Its photos are copied as rows of the new draft (same files), so removing one from the draft never touches
 * the approved version.
 */
function pcm_doc_new_revision(PDO $pdo, int $actor, array $perms, int $docId): array
{
    if (!pcm_doc_can_author($perms)) { return ['ok' => false, 'error' => __('pcm.doc.err_not_author')]; }
    $cur = pcm_doc_current($pdo, $docId);
    if (!$cur) { return ['ok' => false, 'error' => __('pcm.doc.err_no_current')]; }
    if (pcm_doc_open_draft($pdo, $docId)) { return ['ok' => false, 'error' => __('pcm.doc.err_draft_exists')]; }
    $st = $pdo->prepare('SELECT COALESCE(MAX(minor), 0) + 1 FROM pcm_doc_versions WHERE document_id = ? AND major = ?');
    $st->execute([$docId, (int)$cur['major']]);
    $minor = (int)$st->fetchColumn();
    $wi = pcm_doc_wi($cur);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO pcm_doc_versions (document_id, major, minor, status, content, has_evaluation, created_by)
                       VALUES (?, ?, ?, 'draft', ?, ?, ?)")
            ->execute([$docId, (int)$cur['major'], $minor, json_encode($wi, JSON_UNESCAPED_UNICODE), (int)$cur['has_evaluation'], $actor]);
        $id = (int)$pdo->lastInsertId();
        $map = [];
        $copy = $pdo->prepare('INSERT INTO pcm_doc_images (version_id, file, sha256, mime, bytes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach (pcm_doc_images($pdo, (int)$cur['version_id']) as $old => $r) {
            $copy->execute([$id, $r['file'], $r['sha256'], $r['mime'], (int)$r['bytes'], $r['created_by'], $r['created_at']]);
            $map[$old] = (int)$pdo->lastInsertId();
        }
        foreach ($wi['sections'] as &$sec) {
            foreach ($sec['steps'] as &$step) {
                if ($step['image'] !== null) { $step['image'] = isset($map[$step['image']['id']]) ? ['id' => $map[$step['image']['id']], 'alt' => $step['image']['alt']] : null; }
            }
            unset($step);
        }
        unset($sec);
        $pdo->prepare('UPDATE pcm_doc_versions SET content = ? WHERE version_id = ?')->execute([json_encode($wi, JSON_UNESCAPED_UNICODE), $id]);
        $pdo->prepare('INSERT INTO pcm_doc_skills (version_id, skill_id, level) SELECT ?, skill_id, level FROM pcm_doc_skills WHERE version_id = ?')->execute([$id, (int)$cur['version_id']]);
        pcm_audit($pdo, $actor, 'pcm.doc.revise', 'pcm_doc_versions', (string)$id, null, ['from' => (int)$cur['version_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'version_id' => $id];
}

/* ------------------------------------------------------------------ signatures */

/** The exact statement a signer sees and signs, per meaning. */
function pcm_sig_intent(string $meaning): string
{
    return __('pcm.doc.intent.' . $meaning);
}

/**
 * The signer's own password, throttled: 10 wrong in 15 minutes from one address locks signing there, and
 * 5 wrong for one account from one address locks that account there - so a shared kiosk cannot be used to
 * guess one person's password, and one mistyping person does not lock the whole room.
 * @return string|null null when right, else the message to show
 */
function pcm_sig_password_problem(PDO $pdo, int $userId, string $password): ?string
{
    require_once __DIR__ . '/ratelimit.php';
    [$tries, $resetIn] = wcc_rate_status('pcm_sign', 900);
    [$mine, $resetMine] = wcc_rate_status('pcm_sign_u' . $userId, 900);
    if ($tries >= 10 || $mine >= 5) {
        return __('pcm.doc.err_locked', ['minutes' => max(1, (int)ceil(max($resetIn, $resetMine) / 60))]);
    }
    $st = $pdo->prepare("SELECT password_hash FROM users WHERE user_id = ? AND status = 'active'");
    $st->execute([$userId]);
    $hash = $st->fetchColumn();
    if (!$hash || !password_verify($password, (string)$hash)) {
        wcc_rate_hit('pcm_sign', 900);
        wcc_rate_hit('pcm_sign_u' . $userId, 900);
        return __('pcm.doc.err_password');
    }
    /* honest typos do not pile up: the right password clears this person's count here. The address-wide
       count stays - otherwise anyone could reset it with their own password between guesses. */
    wcc_rate_clear('pcm_sign_u' . $userId);
    return null;
}

/** A drawn signature: a PNG data URL, small, that decodes to a PNG - or nothing. */
function pcm_sig_image(?string $dataUrl): ?string
{
    $dataUrl = trim((string)$dataUrl);
    if ($dataUrl === '' || strlen($dataUrl) > PCM_SIG_IMAGE_MAX || !str_starts_with($dataUrl, 'data:image/png;base64,')) { return null; }
    $bin = base64_decode(substr($dataUrl, 22), true);
    return $bin !== false && strncmp($bin, "\x89PNG\r\n\x1a\n", 8) === 0 ? $dataUrl : null;
}

/** The fields a record_hash covers, in a fixed order. */
function pcm_sig_fields(array $r): array
{
    return [
        'version_id' => (int)$r['version_id'], 'assignment_id' => $r['assignment_id'] === null ? null : (int)$r['assignment_id'],
        'user_id' => (int)$r['user_id'], 'meaning' => (string)$r['meaning'], 'intent' => (string)$r['intent'],
        'printed_name' => (string)$r['printed_name'], 'signed_at' => (string)$r['signed_at'], 'content_hash' => (string)($r['content_hash'] ?? ''),
        'image_sha256' => ($r['signature_image'] ?? null) === null ? null : hash('sha256', (string)$r['signature_image']),
        'evaluation' => $r['evaluation'] === null ? null : (string)$r['evaluation'], 'ip_address' => (string)($r['ip_address'] ?? ''),
    ];
}

function pcm_sig_record_hash(?string $prev, array $fields): string
{
    return hash('sha256', (string)$prev . '|' . json_encode($fields, JSON_UNESCAPED_UNICODE));
}

/**
 * Append one signature to the chain. The chain head is a row locked for the length of the transaction, so
 * two signatures at once queue rather than both claiming the same predecessor. The time is the database's.
 * @return int signature_id
 */
function pcm_sig_append(PDO $pdo, array $f): int
{
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $pdo->prepare('INSERT IGNORE INTO app_settings (category, setting_key, setting_value) VALUES (\'PCM\', ?, \'\')')->execute([PCM_SIG_HEAD_KEY]);
        $h = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ? FOR UPDATE');
        $h->execute([PCM_SIG_HEAD_KEY]);
        $prev = (string)$h->fetchColumn();
        $prev = $prev === '' ? null : $prev;
        $f['signed_at'] = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        $hash = pcm_sig_record_hash($prev, pcm_sig_fields($f));
        $pdo->prepare('INSERT INTO pcm_signatures (version_id, assignment_id, user_id, meaning, intent, printed_name, signed_at, content_hash,
                              signature_image, evaluation, ip_address, prev_hash, record_hash)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int)$f['version_id'], $f['assignment_id'], (int)$f['user_id'], $f['meaning'], $f['intent'], $f['printed_name'], $f['signed_at'],
                       $f['content_hash'], $f['signature_image'], $f['evaluation'], $f['ip_address'], $prev, $hash]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE app_settings SET setting_value = ? WHERE setting_key = ?')->execute([$hash, PCM_SIG_HEAD_KEY]);
        if ($own) { $pdo->commit(); }
        return $id;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/**
 * Walk the chain: every record's hash must be what its fields and its predecessor give, each must name the
 * previous record's hash, and the head must be the last one. A deleted, inserted or edited row breaks it there.
 * @return array{ok:bool, checked:int, broken:list<int>, head_ok:bool}
 */
function pcm_sig_chain_verify(PDO $pdo): array
{
    $prev = null;
    $broken = [];
    $n = 0;
    foreach ($pdo->query('SELECT * FROM pcm_signatures WHERE legacy = 0 ORDER BY signature_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $n++;
        if ((string)$r['prev_hash'] !== (string)$prev || pcm_sig_record_hash($r['prev_hash'], pcm_sig_fields($r)) !== $r['record_hash']) {
            $broken[] = (int)$r['signature_id'];
        }
        $prev = $r['record_hash'];
    }
    $head = (string)pcm_setting($pdo, PCM_SIG_HEAD_KEY);
    $headOk = $head === (string)$prev;
    return ['ok' => $broken === [] && $headOk, 'checked' => $n, 'broken' => $broken, 'head_ok' => $headOk];
}

/** Printed name: the account's full name, else its username - a snapshot, kept with the record. */
function pcm_sig_printed_name(PDO $pdo, int $userId): string
{
    $st = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(full_name), ''), username) FROM users WHERE user_id = ?");
    $st->execute([$userId]);
    return mb_substr((string)$st->fetchColumn(), 0, 150);
}

/**
 * Approve a version in review: pcm.docs.approve, never one's own (neither the author of the draft nor the
 * one who sent it), with one's password. It becomes <next major>.0, the previous approved version is
 * superseded, its open assignments move here, and - when it requires retraining - those who signed the
 * previous version or hold a level in what it trains are assigned again.
 * @return array{ok:bool, error?:string, signature_id?:int, assigned?:int}
 */
function pcm_doc_approve(PDO $pdo, int $actor, array $perms, int $versionId, string $password): array
{
    if (empty($perms['pcm.docs.approve'])) { return ['ok' => false, 'error' => __('pcm.doc.err_not_approver')]; }
    $v = pcm_doc_version($pdo, $versionId);
    if (!$v || $v['status'] !== 'review') { return ['ok' => false, 'error' => __('pcm.doc.err_not_review')]; }
    if ($actor === (int)$v['created_by'] || $actor === (int)$v['submitted_by']) { return ['ok' => false, 'error' => __('pcm.doc.err_own_approval')]; }
    if ((string)$v['content_hash'] === '') { return ['ok' => false, 'error' => __('pcm.doc.err_unfrozen')]; }   /* in review since DTMS: never fingerprinted */
    if (pcm_doc_hash($pdo, $v) !== (string)$v['content_hash']) { return ['ok' => false, 'error' => __('pcm.doc.err_changed')]; }
    $problem = pcm_sig_password_problem($pdo, $actor, $password);
    if ($problem !== null) { return ['ok' => false, 'error' => $problem]; }

    $docId = (int)$v['document_id'];
    $prev = pcm_doc_current($pdo, $docId);
    $assigned = [];
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT COALESCE(MAX(major), 0) + 1 FROM pcm_doc_versions WHERE document_id = ? AND status IN ('approved', 'superseded', 'withdrawn')");
        $st->execute([$docId]);
        $major = (int)$st->fetchColumn();
        if ($prev) {
            $pdo->prepare("UPDATE pcm_doc_versions SET status = 'superseded' WHERE version_id = ? AND status = 'approved'")->execute([(int)$prev['version_id']]);
        }
        $pdo->prepare("UPDATE pcm_doc_versions SET status = 'approved', major = ?, minor = 0, approved_by = ?, approved_at = NOW() WHERE version_id = ? AND status = 'review'")
            ->execute([$major, $actor, $versionId]);
        $sig = pcm_sig_append($pdo, ['version_id' => $versionId, 'assignment_id' => null, 'user_id' => $actor, 'meaning' => 'approval',
                                     'intent' => pcm_sig_intent('approval'), 'printed_name' => pcm_sig_printed_name($pdo, $actor),
                                     'content_hash' => $v['content_hash'], 'signature_image' => null, 'evaluation' => null,
                                     'ip_address' => (string)($_SERVER['REMOTE_ADDR'] ?? 'cli')]);
        if ($prev) {
            /* open assignments of the replaced version move here: nobody signs what is no longer current */
            $open = $pdo->prepare("SELECT assignment_id, user_id, kind, due_on FROM pcm_assignments WHERE version_id = ? AND status = 'open'");
            $open->execute([(int)$prev['version_id']]);
            $carry = $pdo->prepare("INSERT IGNORE INTO pcm_assignments (version_id, user_id, kind, source, due_on, assigned_by) VALUES (?, ?, ?, 'carried', ?, ?)");
            $void = $pdo->prepare("UPDATE pcm_assignments SET status = 'voided' WHERE assignment_id = ?");
            foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $void->execute([(int)$a['assignment_id']]);
                $carry->execute([$versionId, (int)$a['user_id'], $a['kind'], $a['due_on'], $actor]);
                if ($carry->rowCount() > 0) { $assigned[(int)$a['user_id']] = true; }
            }
            if ((int)$v['requires_retraining'] === 1) {
                $who = $pdo->prepare("SELECT DISTINCT s.user_id FROM pcm_signatures s JOIN users u ON u.user_id = s.user_id AND u.status = 'active'
                                       WHERE s.version_id = ? AND s.meaning = 'read' AND s.voided_at IS NULL
                                      UNION
                                      SELECT DISTINCT ps.user_id FROM pcm_doc_skills ds JOIN pcm_person_skills ps ON ps.skill_id = ds.skill_id AND ps.level >= 1
                                        JOIN users u ON u.user_id = ps.user_id AND u.status = 'active' WHERE ds.version_id = ?");
                $who->execute([(int)$prev['version_id'], $versionId]);
                $re = $pdo->prepare("INSERT IGNORE INTO pcm_assignments (version_id, user_id, kind, source, assigned_by) VALUES (?, ?, 'read', 'retraining', ?)");
                foreach ($who->fetchAll(PDO::FETCH_COLUMN) as $u) {
                    $re->execute([$versionId, (int)$u, $actor]);
                    if ($re->rowCount() > 0) { $assigned[(int)$u] = true; }
                }
            }
        }
        pcm_audit($pdo, $actor, 'pcm.doc.approve', 'pcm_doc_versions', (string)$versionId, ['status' => 'review'],
                  ['status' => 'approved', 'number' => $major . '.0', 'signature' => $sig, 'assigned' => count($assigned)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    $label = $v['code'] . ' ' . $v['title'] . ' ' . $major . '.0';
    require_once __DIR__ . '/notify_events.php';   /* OP-66/72 */
    wcc_notify_event_send($pdo, 'pcm.doc_approved', ['doc_authors' => [(int)$v['created_by'], (int)$v['submitted_by']]], $actor, 'pcm.doc.n_approved',
        ['doc' => $label], '/_pcm/document.php?id=' . $docId, 'success');
    wcc_notify_event_send($pdo, 'pcm.doc_assigned', ['doc_assignees' => array_map('intval', array_keys($assigned))], $actor, 'pcm.doc.n_assigned',
        ['doc' => $label], '/_pcm/my_training.php', 'info');
    return ['ok' => true, 'signature_id' => $sig, 'assigned' => count($assigned)];
}

/** Withdraw a document: its approved version stops being current, open assignments are voided. Kept on record. */
function pcm_doc_withdraw(PDO $pdo, int $actor, array $perms, int $docId, string $reason): array
{
    if (empty($perms['pcm.docs.approve'])) { return ['ok' => false, 'error' => __('pcm.doc.err_not_approver')]; }
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason) > 255) { return ['ok' => false, 'error' => __('pcm.cred.err_reason')]; }
    $cur = pcm_doc_current($pdo, $docId);
    if (!$cur) { return ['ok' => false, 'error' => __('pcm.doc.err_no_current')]; }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE pcm_doc_versions SET status = 'withdrawn' WHERE version_id = ?")->execute([(int)$cur['version_id']]);
        $pdo->prepare("UPDATE pcm_assignments SET status = 'voided' WHERE version_id = ? AND status = 'open'")->execute([(int)$cur['version_id']]);
        $pdo->prepare('UPDATE pcm_documents SET active = 0 WHERE document_id = ?')->execute([$docId]);
        pcm_audit($pdo, $actor, 'pcm.doc.withdraw', 'pcm_documents', (string)$docId, null, null, $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true];
}

/**
 * Assign the approved version to people: to read and sign, or for a practical sign-off (only when the
 * version has one). Someone who already has it is skipped. Returns how many were assigned.
 * @return array{ok:bool, assigned?:int, error?:string}
 */
function pcm_doc_assign(PDO $pdo, int $actor, array $perms, int $versionId, array $userIds, string $kind, ?string $due): array
{
    if (!pcm_doc_can_author($perms)) { return ['ok' => false, 'error' => __('pcm.doc.err_not_author')]; }
    $v = pcm_doc_version($pdo, $versionId);
    if (!$v || $v['status'] !== 'approved') { return ['ok' => false, 'error' => __('pcm.doc.err_not_current')]; }
    if (!in_array($kind, ['read', 'practical'], true) || ($kind === 'practical' && (int)$v['has_evaluation'] !== 1)) { return ['ok' => false, 'error' => __('pcm.doc.err_kind')]; }
    $due = trim((string)$due);
    if ($due !== '') {
        $d = DateTime::createFromFormat('!Y-m-d', $due);
        if (!$d || $d->format('Y-m-d') !== $due || $due < date('Y-m-d')) { return ['ok' => false, 'error' => __('pcm.doc.err_due')]; }
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($u) => $u > 0)));
    if ($ids === []) { return ['ok' => false, 'error' => __('pcm.doc.err_nobody')]; }
    $ins = $pdo->prepare("INSERT IGNORE INTO pcm_assignments (version_id, user_id, kind, source, due_on, assigned_by)
                          SELECT ?, user_id, ?, 'manual', ?, ? FROM users WHERE user_id = ? AND status = 'active'");
    $got = [];
    foreach ($ids as $u) {
        $ins->execute([$versionId, $kind, $due === '' ? null : $due, $actor, $u]);
        if ($ins->rowCount() > 0) { $got[] = $u; }
    }
    if ($got !== []) {
        pcm_audit($pdo, $actor, 'pcm.doc.assign', 'pcm_doc_versions', (string)$versionId, null, ['kind' => $kind, 'users' => $got, 'due' => $due ?: null]);
        $label = $v['code'] . ' ' . $v['title'] . ' ' . pcm_doc_number($v);
        $dueTxt = $due;
        require_once __DIR__ . '/notify_events.php';   /* OP-66/72 */
        wcc_notify_event_send($pdo, 'pcm.doc_assigned', ['doc_assignees' => $got], $actor, $dueTxt === '' ? 'pcm.doc.n_assigned' : 'pcm.doc.n_assigned_due',
            $dueTxt === '' ? ['doc' => $label] : ['doc' => $label, 'date' => ['date' => $dueTxt, 'f' => 'j M Y']], '/_pcm/my_training.php', 'info');
    }
    return ['ok' => true, 'assigned' => count($got)];
}

/**
 * Sign an assignment to read: the signer is the person it is assigned to, with their own password. On
 * one's own record ($kiosk false) the session user must be that person; at a kiosk the session belongs to
 * whoever runs it (pcm.docs.author) and each participant types their own password.
 * @return array{ok:bool, error?:string, signature_id?:int}
 */
function pcm_sign_read(PDO $pdo, int $sessionUser, array $sessionPerms, int $assignmentId, string $password, ?string $image, bool $kiosk): array
{
    $st = $pdo->prepare('SELECT a.*, v.status AS vstatus, v.content_hash FROM pcm_assignments a JOIN pcm_doc_versions v ON v.version_id = a.version_id WHERE a.assignment_id = ?');
    $st->execute([$assignmentId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a || $a['kind'] !== 'read' || $a['status'] !== 'open') { return ['ok' => false, 'error' => __('pcm.doc.err_not_open')]; }
    if ($a['vstatus'] !== 'approved') { return ['ok' => false, 'error' => __('pcm.doc.err_not_current')]; }
    if ($kiosk ? !pcm_doc_can_author($sessionPerms) : (int)$a['user_id'] !== $sessionUser) { return ['ok' => false, 'error' => __('pcm.doc.err_not_yours')]; }
    $problem = pcm_sig_password_problem($pdo, (int)$a['user_id'], $password);
    if ($problem !== null) { return ['ok' => false, 'error' => $problem]; }
    $pdo->beginTransaction();
    try {
        $sig = pcm_sig_append($pdo, ['version_id' => (int)$a['version_id'], 'assignment_id' => $assignmentId, 'user_id' => (int)$a['user_id'],
                                     'meaning' => 'read', 'intent' => pcm_sig_intent('read'), 'printed_name' => pcm_sig_printed_name($pdo, (int)$a['user_id']),
                                     'content_hash' => $a['content_hash'], 'signature_image' => pcm_sig_image($image), 'evaluation' => null,
                                     'ip_address' => (string)($_SERVER['REMOTE_ADDR'] ?? 'cli')]);
        $pdo->prepare("UPDATE pcm_assignments SET status = 'signed', completed_at = NOW() WHERE assignment_id = ? AND status = 'open'")->execute([$assignmentId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    pcm_audit($pdo, (int)$a['user_id'], 'pcm.doc.sign', 'pcm_signatures', (string)$sig, null, ['assignment' => $assignmentId, 'kiosk' => $kiosk]);
    return ['ok' => true, 'signature_id' => $sig];
}

/**
 * A trainer's practical sign-off (TWI: the trainee did the job in front of them). The trainer signs with
 * their own password; they must hold pcm.skills.assess or be a trainer (level 4, valid) on every skill the
 * version trains - and not be the trainee. "pass" closes the assignment and proposes the version's levels
 * (a level request each, validated later by an assessor); "practice" is recorded and leaves it open.
 * @return array{ok:bool, error?:string, signature_id?:int, proposed?:int}
 */
function pcm_sign_practical(PDO $pdo, int $trainer, array $trainerPerms, int $assignmentId, string $password, string $result, string $notes, ?string $image): array
{
    $st = $pdo->prepare('SELECT a.*, v.status AS vstatus, v.content_hash, d.code, d.title FROM pcm_assignments a
                           JOIN pcm_doc_versions v ON v.version_id = a.version_id JOIN pcm_documents d ON d.document_id = v.document_id
                          WHERE a.assignment_id = ?');
    $st->execute([$assignmentId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a || $a['kind'] !== 'practical' || $a['status'] !== 'open') { return ['ok' => false, 'error' => __('pcm.doc.err_not_open')]; }
    if ($a['vstatus'] !== 'approved') { return ['ok' => false, 'error' => __('pcm.doc.err_not_current')]; }
    if ((int)$a['user_id'] === $trainer) { return ['ok' => false, 'error' => __('pcm.doc.err_self_evaluate')]; }
    if (!in_array($result, ['pass', 'practice'], true)) { return ['ok' => false, 'error' => __('pcm.doc.err_result')]; }
    $notes = trim($notes);
    if (mb_strlen($notes) > 1000) { return ['ok' => false, 'error' => __('pcm.doc.err_note')]; }
    $skills = pcm_doc_skills($pdo, (int)$a['version_id']);
    if (empty($trainerPerms['pcm.skills.assess'])) {
        $today = date('Y-m-d');
        $ok = $skills !== [];
        foreach (array_keys($skills) as $sid) {
            $own = pcm_person_skill($pdo, $trainer, $sid);
            if ((int)$own['level'] !== PCM_LEVEL_MAX || ($own['valid_until'] !== null && (string)$own['valid_until'] < $today)) { $ok = false; break; }
        }
        if (!$ok) { return ['ok' => false, 'error' => __('pcm.doc.err_not_trainer')]; }
    }
    $problem = pcm_sig_password_problem($pdo, $trainer, $password);
    if ($problem !== null) { return ['ok' => false, 'error' => $problem]; }
    $eval = json_encode(['result' => $result, 'notes' => $notes, 'trainee' => (int)$a['user_id']], JSON_UNESCAPED_UNICODE);
    $pdo->beginTransaction();
    try {
        $sig = pcm_sig_append($pdo, ['version_id' => (int)$a['version_id'], 'assignment_id' => $assignmentId, 'user_id' => $trainer,
                                     'meaning' => 'trainer', 'intent' => pcm_sig_intent('trainer'), 'printed_name' => pcm_sig_printed_name($pdo, $trainer),
                                     'content_hash' => $a['content_hash'], 'signature_image' => pcm_sig_image($image), 'evaluation' => $eval,
                                     'ip_address' => (string)($_SERVER['REMOTE_ADDR'] ?? 'cli')]);
        if ($result === 'pass') {
            $pdo->prepare("UPDATE pcm_assignments SET status = 'signed', completed_at = NOW() WHERE assignment_id = ? AND status = 'open'")->execute([$assignmentId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    pcm_audit($pdo, $trainer, 'pcm.doc.evaluate', 'pcm_signatures', (string)$sig, null, ['assignment' => $assignmentId, 'result' => $result]);
    $proposed = 0;
    if ($result === 'pass') {
        $note = __('pcm.doc.proposed_by', ['doc' => $a['code'] . ' ' . $a['title'], 'trainer' => pcm_sig_printed_name($pdo, $trainer)]);
        foreach ($skills as $sid => $lvl) {
            if ((int)pcm_person_skill($pdo, (int)$a['user_id'], $sid)['level'] >= $lvl) { continue; }
            if (pcm_request_level($pdo, (int)$a['user_id'], $sid, $lvl, mb_substr($note, 0, 255))['ok']) { $proposed++; }
        }
    }
    return ['ok' => true, 'signature_id' => $sig, 'proposed' => $proposed];
}

/**
 * Void a signature: it stays, marked, with the reason. pcm.docs.approve, never one's own, never an approval
 * (withdraw the document instead). A read or passed practical sign-off that was the assignment's only one
 * reopens the assignment.
 */
function pcm_sig_void(PDO $pdo, int $actor, array $perms, int $sigId, string $reason): array
{
    if (empty($perms['pcm.docs.approve'])) { return ['ok' => false, 'error' => __('pcm.doc.err_not_approver')]; }
    $st = $pdo->prepare('SELECT * FROM pcm_signatures WHERE signature_id = ?');
    $st->execute([$sigId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s || $s['voided_at'] !== null) { return ['ok' => false, 'error' => __('pcm.doc.err_not_found')]; }
    if ((int)$s['user_id'] === $actor) { return ['ok' => false, 'error' => __('pcm.doc.err_own_void')]; }
    if ($s['meaning'] === 'approval') { return ['ok' => false, 'error' => __('pcm.doc.err_void_approval')]; }
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason) > 255) { return ['ok' => false, 'error' => __('pcm.cred.err_reason')]; }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE pcm_signatures SET voided_at = NOW(), voided_by = ?, void_reason = ? WHERE signature_id = ? AND voided_at IS NULL')->execute([$actor, $reason, $sigId]);
        if ($s['assignment_id'] !== null) {
            $left = $pdo->prepare("SELECT COUNT(*) FROM pcm_signatures WHERE assignment_id = ? AND voided_at IS NULL
                                     AND (meaning = 'read' OR (meaning = 'trainer' AND JSON_VALUE(evaluation, '$.result') = 'pass'))");
            $left->execute([(int)$s['assignment_id']]);
            if ((int)$left->fetchColumn() === 0) {
                $pdo->prepare("UPDATE pcm_assignments SET status = 'open', completed_at = NULL WHERE assignment_id = ? AND status = 'signed'")->execute([(int)$s['assignment_id']]);
            }
        }
        pcm_audit($pdo, $actor, 'pcm.sig.void', 'pcm_signatures', (string)$sigId, null, null, $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true];
}

/** A person's open training: [assignment rows with the document], soonest due first. */
function pcm_training_open(PDO $pdo, int $userId): array
{
    $st = $pdo->prepare("SELECT a.*, v.major, v.minor, d.code, d.title, d.doc_type, d.document_id
                           FROM pcm_assignments a JOIN pcm_doc_versions v ON v.version_id = a.version_id JOIN pcm_documents d ON d.document_id = v.document_id
                          WHERE a.user_id = ? AND a.status = 'open' AND v.status = 'approved'
                          ORDER BY (a.due_on IS NULL), a.due_on, a.assigned_at");
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* ------------------------------------------------------------------ rendering */

/** The title block's facts for a version: owner, approver, what it trains. Names are snapshots of today's accounts. */
function pcm_doc_meta(PDO $pdo, array $v): array
{
    $name = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(full_name), ''), username) FROM users WHERE user_id = ?");
    $who = static function (?int $id) use ($name): string {
        if (!$id) { return ''; }
        $name->execute([$id]);
        return (string)$name->fetchColumn();
    };
    $st = $pdo->prepare('SELECT s.name, ds.level FROM pcm_doc_skills ds JOIN pcm_skills s ON s.skill_id = ds.skill_id WHERE ds.version_id = ? ORDER BY s.name');
    $st->execute([(int)$v['version_id']]);
    $trains = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $trains[] = __('pcm.wi.trains_level', ['skill' => $r['name'], 'n' => (int)$r['level']]); }
    return ['code' => (string)$v['code'], 'title' => (string)$v['title'], 'doc_type' => (string)$v['doc_type'], 'number' => pcm_doc_number($v),
            'status' => (string)$v['status'], 'owner' => $who(isset($v['owner_id']) ? (int)$v['owner_id'] : null),
            'approved_by' => $who(isset($v['approved_by']) ? (int)$v['approved_by'] : null), 'approved_at' => $v['approved_at'] ?? null, 'trains' => $trains];
}

/**
 * A version as HTML in the controlled-document layout (inc/pcm_wi.php): every character escaped, each text
 * block's direction taken from its own text (a document is written in the plant's language, not the
 * reader's: English steps inside an Arabic page must still read left to right). $v is a pcm_doc_version() row.
 */
function pcm_doc_render(PDO $pdo, array $v, string $mode = 'page'): string
{
    if (!isset($v['code'])) { $v = pcm_doc_version($pdo, (int)$v['version_id']) ?? $v; }   /* a bare pcm_doc_versions row */
    return pcm_wi_render(pcm_doc_wi($v), pcm_doc_images($pdo, (int)$v['version_id']), pcm_doc_meta($pdo, $v), $mode);
}

/**
 * Who to assign, from the three ways the document page offers: usernames or badge numbers (comma, space or
 * line separated), everyone holding a skill (any level), everyone with a role. Active accounts only.
 * @return array{ids:list<int>, unknown:list<string>}
 */
function pcm_doc_resolve_people(PDO $pdo, string $names, int $skillId, int $roleLevel): array
{
    $ids = [];
    $unknown = [];
    /* the exact username first: a name that is one person's username and another's badge assigns the username's owner (P3-268) */
    $find = $pdo->prepare("SELECT user_id FROM users WHERE status = 'active' AND (username = ? OR badge_number = ?) ORDER BY (username = ?) DESC, user_id LIMIT 1");
    foreach (preg_split('/[\s,;]+/', trim($names), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $n) {
        $find->execute([$n, $n, $n]);
        $u = (int)$find->fetchColumn();
        if ($u > 0) { $ids[$u] = true; } else { $unknown[] = $n; }
    }
    if ($skillId > 0) {
        $st = $pdo->prepare("SELECT ps.user_id FROM pcm_person_skills ps JOIN users u ON u.user_id = ps.user_id AND u.status = 'active' WHERE ps.skill_id = ? AND ps.level >= 1");
        $st->execute([$skillId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) { $ids[(int)$u] = true; }
    }
    if ($roleLevel > 0) {
        $st = $pdo->prepare("SELECT user_id FROM users WHERE status = 'active' AND role_level = ?");
        $st->execute([$roleLevel]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) { $ids[(int)$u] = true; }
    }
    return ['ids' => array_keys($ids), 'unknown' => $unknown];
}

/** Add a comment to a draft or a version in review (authors and approvers). */
function pcm_doc_comment(PDO $pdo, int $actor, array $perms, int $versionId, string $body): array
{
    if (!pcm_doc_can_author($perms)) { return ['ok' => false, 'error' => __('pcm.doc.err_not_author')]; }
    $v = pcm_doc_version($pdo, $versionId);
    if (!$v || !in_array($v['status'], ['draft', 'review'], true)) { return ['ok' => false, 'error' => __('pcm.doc.err_not_draft')]; }
    $body = trim($body);
    if ($body === '' || mb_strlen($body) > 2000) { return ['ok' => false, 'error' => __('pcm.doc.err_comment')]; }
    $pdo->prepare('INSERT INTO pcm_doc_comments (version_id, user_id, body) VALUES (?, ?, ?)')->execute([$versionId, $actor, $body]);
    return ['ok' => true];
}
