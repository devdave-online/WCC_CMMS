<?php
/**
 * PPCL attachments (OOS evidence, record photos) - the device API, and the only writer of module_attachments rows
 * for module 'ppcl'.
 *
 *   GET    ?entityType=&entityId=          the list (ppcl.records.view)
 *   GET    ?id=&download=1                  the file (ppcl.records.view; ppcl.execute is enough for an attachment of
 *                                           a record - the rule of the record page /_ppcl/record.php, which links here)
 *   POST   multipart: file, entityType, entityId, note   (ppcl.execute). entityType 'record' must name a record that
 *          exists (404 otherwise).
 *   DELETE {id} or ?id=                     (ppcl.execute, and only the uploader - OP-48 below)
 *
 * Files live in uploads/ppcl/, which is deny-all (uploads/ppcl/.htaccess): they are read only through the download
 * above, and nothing is stored while that file is missing. A permanent record delete and the data page's deletes
 * remove a record's attachments, rows and files (inc/ppcl_records.php, inc/ppcl_data.php).
 *
 * Who may delete (OP-48, David 2026-10-14): "Once a record is registered, its attachments can never be deleted (only
 * together with the record itself, or by a data-page delete). Before registration the uploader may delete, logged."
 * An attachment of a record (entity type 'record' - an upload names a record that exists, so it is registered - or
 * any type naming a record's id, which the data page's records delete treats as the record's) answers 409 here,
 * whoever asks. Any other attachment may be deleted by the account or key that uploaded it (uploaded_by) and nobody
 * else (403; a row with no uploader recorded cannot be deleted here at all); audited as attachment.delete with its
 * name, size and entity. It was: any ppcl.execute holder deleted anything, a registered record's evidence included,
 * and nothing was audited.
 *
 * Download (OP-17, 2026-10-14): the Content-Type comes from the stored file's extension through PPCL_ATT_TYPES, never
 * from sniffing the content - mime_content_type() read a .txt holding <html><script> as text/html, and the file was
 * served as a web page from the app's own origin. Sent with nosniff and a sandbox policy; inline only for images,
 * a download for PDF, text and CSV.
 */
require_once __DIR__ . '/db.php';

/** The types an attachment may be, by extension: what an upload stores and what a download sends. */
const PPCL_ATT_TYPES = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'pdf' => 'application/pdf',
    'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
];
/**
 * shown in the browser; every other type is downloaded. Not PDF: Chromium's viewer renders a grey box for a PDF under
 * the download's "sandbox; default-src 'none'", and loosening that policy for one type is not worth an inline view.
 */
const PPCL_ATT_INLINE = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

/** The storage directory denies HTTP outright (the rule inc/pcm_credentials.php pcm_dir_protected() applies). */
function ppcl_att_dir_protected(string $dir): bool
{
    $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    return is_dir($dir) && is_file($ht) && preg_match('/^\s*Require\s+all\s+denied\s*$/mi', (string)file_get_contents($ht)) === 1;
}

/**
 * Content-Disposition with the original name: a quoted ASCII name of safe characters only, and the full name as an
 * RFC 6266 / 5987 filename* when it holds anything else. The extension is always the stored one.
 */
function ppcl_att_disposition(string $kind, string $name, string $ext): string
{
    $name = (string)preg_replace('/[\x00-\x1F\x7F]+/', '', $name);
    $ascii = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $name), '._-');
    if (strtolower((string)pathinfo($ascii, PATHINFO_EXTENSION)) !== $ext) {
        $ascii = ($ascii === '' ? 'attachment' : $ascii) . '.' . $ext;
    }
    if (strlen($ascii) > 150) {
        $ascii = substr($ascii, 0, 140) . '.' . $ext;
    }
    $h = $kind . '; filename="' . $ascii . '"';
    if ($name !== '' && $name !== $ascii) {
        $h .= "; filename*=UTF-8''" . rawurlencode($name);
    }
    return $h;
}

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET' && !empty($_GET['id']) && isset($_GET['download'])) {
        $u = ppcl_require_login();
        if (!is_string($_GET['id'])) ppcl_err('Not found', 404);
        $mayAll = ppcl_user_has_perm($u, 'ppcl.records.view');
        if (!$mayAll && !ppcl_user_has_perm($u, 'ppcl.execute')) ppcl_err('Permission denied: ppcl.records.view', 403);
        $stmt = $pdo->prepare('SELECT * FROM module_attachments WHERE module = \'ppcl\' AND id = ?');
        $stmt->execute([(string)$_GET['id']]);
        $row = $stmt->fetch();
        if (!$row) ppcl_err('Not found', 404);
        /* without ppcl.records.view, only what the record page shows: the attachments of a record */
        if (!$mayAll && strcasecmp((string)$row['entity_type'], 'record') !== 0) ppcl_err('Permission denied: ppcl.records.view', 403);
        $stored = (string)$row['filename'];
        /* the name is the server's own (<id>.<ext>); anything else is not read from disk */
        if (!preg_match('/^[A-Za-z0-9_-]+\.[a-z0-9]{1,5}$/', $stored)) ppcl_err('Not found', 404);
        $path = ppcl_upload_dir() . DIRECTORY_SEPARATOR . $stored;
        if (!is_file($path)) ppcl_err('File missing on disk', 404);
        $ext = strtolower((string)pathinfo($stored, PATHINFO_EXTENSION));
        $type = PPCL_ATT_TYPES[$ext] ?? 'application/octet-stream';
        $inline = in_array($ext, PPCL_ATT_INLINE, true);
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'");
        header('Content-Disposition: ' . ppcl_att_disposition($inline ? 'inline' : 'attachment', (string)($row['original_name'] ?: $stored), $ext));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    if ($method === 'GET') {
        ppcl_require_perm('ppcl.records.view');
        $etype = trim((string)($_GET['entityType'] ?? ''));
        $eid = trim((string)($_GET['entityId'] ?? ''));
        if ($etype === '' || $eid === '') ppcl_err('entityType and entityId required');
        $stmt = $pdo->prepare('SELECT * FROM module_attachments WHERE module = \'ppcl\' AND entity_type=? AND entity_id=? ORDER BY created_at DESC');
        $stmt->execute([$etype, $eid]);
        $list = array_map(function ($r) {
            return [
                'id' => $r['id'],
                'entityType' => $r['entity_type'],
                'entityId' => $r['entity_id'],
                'originalName' => $r['original_name'],
                'mime' => $r['mime'],
                'sizeBytes' => (int)$r['size_bytes'],
                'note' => $r['note'],
                'uploadedBy' => $r['uploaded_by'],
                'uploadedByName' => $r['uploaded_by_name'],
                'createdAt' => $r['created_at'],
                'url' => 'attachments.php?id=' . rawurlencode((string)$r['id']) . '&download=1',
            ];
        }, $stmt->fetchAll());
        ppcl_ok(['attachments' => $list, 'count' => count($list)]);
    }

    if ($method === 'POST') {
        $actor = ppcl_require_perm('ppcl.execute');
        /* X-09 (companion heads-up 2026-10-28): a photo the phone queued is taken once - a resend with the same
           X-Client-Action-Id gets the first answer back and stores nothing again (inc/client_actions.php). A person only:
           an API key's id is the key's, not an account's, so a key's request stays an ordinary one. */
        $ca = null;
        if (($actor['authType'] ?? '') !== 'api_key' && ctype_digit((string)($actor['id'] ?? ''))) {
            require_once dirname(__DIR__, 2) . '/inc/client_actions.php';
            $ca = wcc_client_action_start($pdo, 'ppcl.attachment', (int)$actor['id']);
        }
        $etype = trim((string)($_POST['entityType'] ?? ''));
        $eid = trim((string)($_POST['entityId'] ?? ''));
        $note = trim((string)($_POST['note'] ?? ''));
        if ($etype === '' || $eid === '') ppcl_err('entityType and entityId required');
        /* the columns hold 64 / 64 / 500 characters, and the database cuts silently (no strict mode) */
        if (mb_strlen($etype) > 64 || mb_strlen($eid) > 64) ppcl_err('entityType and entityId are at most 64 characters');
        if (mb_strlen($note) > 500) ppcl_err('note is at most 500 characters');
        if (strcasecmp($etype, 'record') === 0) {
            /* a record's attachment is shown on the record page and removed with the record: the record must exist */
            $etype = 'record';
            $chk = $pdo->prepare('SELECT 1 FROM ppcl_s_records WHERE id = ?');
            $chk->execute([$eid]);
            if (!$chk->fetchColumn()) ppcl_err('Record not found', 404);
        }
        if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            ppcl_err('file required (multipart field name: file)');
        }
        $f = $_FILES['file'];
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) ppcl_err('Upload failed');
        if (($f['size'] ?? 0) > 8 * 1024 * 1024) ppcl_err('Max file size 8MB');
        $orig = basename(str_replace('\\', '/', (string)($f['name'] ?? 'file')));
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if ($ext === '' || !isset(PPCL_ATT_TYPES[$ext])) ppcl_err('File type not allowed');
        if (mb_strlen($orig) > 200) $orig = mb_substr($orig, 0, 190) . '.' . $ext;
        $dir = ppcl_upload_dir();
        if (!ppcl_att_dir_protected($dir)) {
            ppcl_err('Attachment storage is not protected (uploads/ppcl/.htaccess is missing): nothing was stored', 503);
        }
        $id = ppcl_uid('att');
        $stored = $id . '.' . $ext;
        $dest = $dir . DIRECTORY_SEPARATOR . $stored;
        if (!move_uploaded_file($f['tmp_name'], $dest)) ppcl_err('Could not store file', 500);
        /* the type the download will send - from the extension, never sniffed from the content */
        $mime = PPCL_ATT_TYPES[$ext];
        $pdo->prepare('INSERT INTO module_attachments (module, id, entity_type, entity_id, filename, original_name, mime, size_bytes, note, uploaded_by, uploaded_by_name, created_at)
            VALUES (\'ppcl\', ?,?,?,?,?,?,?,?,?,?,?)')->execute([
            $id, $etype, $eid, $stored, $orig, $mime, (int)filesize($dest), $note !== '' ? $note : null,
            $actor['id'] ?? null, $actor['displayName'] ?? $actor['username'] ?? null, date('c'),
        ]);
        if ($ca !== null) { wcc_client_action_link($pdo, $ca, 'ppcl_' . $etype, $eid); }
        ppcl_dispatch_webhooks($pdo, 'attachment.created', [
            'id' => $id, 'entityType' => $etype, 'entityId' => $eid, 'originalName' => $orig,
        ]);
        ppcl_ok([
            'attachment' => [
                'id' => $id,
                'entityType' => $etype,
                'entityId' => $eid,
                'originalName' => $orig,
                'mime' => $mime,
                'sizeBytes' => (int)filesize($dest),
                'note' => $note !== '' ? $note : null,
                'url' => 'attachments.php?id=' . rawurlencode($id) . '&download=1',
            ],
        ], 201);
    }

    if ($method === 'DELETE') {
        $actor = ppcl_require_perm('ppcl.execute');
        $in = ppcl_json_input();
        $id = $in['id'] ?? $_GET['id'] ?? '';
        if (!is_string($id) || $id === '') ppcl_err('id required');
        require_once dirname(__DIR__, 2) . '/inc/ppcl_records.php';   /* PPCL_RECORD_ATT_TYPE, the file removal */
        /* the rule is checked and the row deleted under the row's lock, so two deletes of one attachment cannot both
           pass the check; the file goes after the commit (a rollback has lost nothing) */
        $refusal = null;
        $taken = null;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM module_attachments WHERE module = \'ppcl\' AND id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $refusal = ['Not found', 404];
            } else {
                $etype = (string)$row['entity_type'];
                $eid = (string)$row['entity_id'];
                $ofRecord = strcasecmp(trim($etype), PPCL_RECORD_ATT_TYPE) === 0;
                if (!$ofRecord) {
                    $chk = $pdo->prepare('SELECT 1 FROM ppcl_s_records WHERE id = ?');
                    $chk->execute([$eid]);
                    $ofRecord = (bool)$chk->fetchColumn();
                }
                $uploader = (string)($row['uploaded_by'] ?? '');
                if ($ofRecord) {
                    $refusal = ['This attachment belongs to a registered record and can never be deleted on its own: it is removed only '
                        . 'together with the record (the permanent delete of the voided record) or by a delete on the PPCL data page', 409];
                } elseif ($uploader === '' || $uploader !== (string)($actor['id'] ?? '')) {
                    $refusal = ['Permission denied: only the person who uploaded this attachment may delete it', 403];
                } else {
                    $pdo->prepare('DELETE FROM module_attachments WHERE module = \'ppcl\' AND id = ?')->execute([$id]);
                    $taken = ['id' => $id, 'filename' => (string)$row['filename'], 'original_name' => (string)($row['original_name'] ?? '')];
                    $name = $taken['original_name'] !== '' ? $taken['original_name'] : $taken['filename'];
                    ppcl_audit_log($pdo, [
                        'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
                        'action' => 'attachment.delete', 'entityType' => 'attachment', 'entityId' => $id, 'entityLabel' => $name,
                        'summary' => ($actor['username'] ?? 'user') . ' deleted the attachment ' . $name . ' (' . (int)$row['size_bytes'] . ' bytes) of '
                                   . $etype . ' ' . $eid . ', which they had uploaded',
                        'meta' => ['name' => $name, 'sizeBytes' => (int)$row['size_bytes'], 'mime' => $row['mime'] ?? null,
                                   'entityType' => $etype, 'entityId' => $eid, 'uploadedAt' => $row['created_at'] ?? null],
                    ]);
                }
            }
            if ($refusal !== null) { $pdo->rollBack(); } else { $pdo->commit(); }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        if ($refusal !== null || $taken === null) ppcl_err($refusal[0] ?? 'Not found', $refusal[1] ?? 404);
        ppcl_attachment_files_remove($pdo, [$taken], $actor, 'attachment ' . $id);
        ppcl_ok(['message' => 'Attachment deleted', 'by' => $actor['username'] ?? null]);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
