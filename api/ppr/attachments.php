<?php
/**
 * PPR attachments (photos/evidence for WorkBlocks, scrap, downtime) - the device API, and the only writer of
 * module_attachments rows for module 'ppr'.
 *
 *   GET    ?entityType=&entityId=          the list (ppr.view)
 *   GET    ?id=&download=1                  the file (ppr.view)
 *   POST   multipart: file, entityType, entityId, note   (ppr.execute)
 *   DELETE {id} or ?id=                     (ppr.execute, and only the uploader - OP-48 below)
 *
 * Files live in uploads/ppr/, which is deny-all (uploads/ppr/.htaccess): they are read only through the download
 * above, and nothing is stored while that file is missing. The data page's deletes remove the attachments of the
 * WorkBlocks and set-up they delete, rows and files (inc/ppr_data.php).
 *
 * Who may delete (OP-48, David 2026-10-14): what PPCL calls a registered record is, in PPR, a CLOSED WorkBlock - one
 * that is no longer open (closed, or voided) or that was archived as an exception. An attachment naming such a block
 * (its id is a ppr_production_logs.id, or a ppr_workblock_exceptions.id or .log_id - whatever its entity type, the
 * rule the data page's deletes and the restore use) can never be deleted here: 409, whoever asks; it goes only with
 * the data page's deletes, a restore that does not bring its block back, or the purge of its exception. Any other
 * attachment - of a WorkBlock still open, of set-up, of nothing that exists - may be deleted by the account or key that
 * uploaded it (uploaded_by) and nobody else (403; a row with no uploader recorded cannot be deleted here); audited as
 * attachment.delete with its name, size and entity. It was: any ppr.execute holder deleted anything, unaudited.
 *
 * Download (OP-17, 2026-10-14): the Content-Type comes from the stored file's extension through PPR_ATT_TYPES, never
 * from sniffing the content - mime_content_type() read a .txt holding <html><script> as text/html, and the file was
 * served as a web page from the app's own origin. Sent with nosniff and a sandbox policy; inline only for images,
 * a download for PDF, text and CSV.
 */
require_once __DIR__ . '/db.php';

/** The types an attachment may be, by extension: what an upload stores and what a download sends. */
const PPR_ATT_TYPES = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'pdf' => 'application/pdf',
    'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
];
/**
 * shown in the browser; every other type is downloaded. Not PDF: Chromium's viewer renders a grey box for a PDF under
 * the download's "sandbox; default-src 'none'", and loosening that policy for one type is not worth an inline view.
 */
const PPR_ATT_INLINE = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

/** The storage directory denies HTTP outright (the rule inc/pcm_credentials.php pcm_dir_protected() applies). */
function ppr_att_dir_protected(string $dir): bool
{
    $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    return is_dir($dir) && is_file($ht) && preg_match('/^\s*Require\s+all\s+denied\s*$/mi', (string)file_get_contents($ht)) === 1;
}

/**
 * Content-Disposition with the original name: a quoted ASCII name of safe characters only, and the full name as an
 * RFC 6266 / 5987 filename* when it holds anything else. The extension is always the stored one.
 */
function ppr_att_disposition(string $kind, string $name, string $ext): string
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
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET' && !empty($_GET['id']) && isset($_GET['download'])) {
        ppr_require_perm('ppr.view');
        if (!is_string($_GET['id'])) ppr_err('Not found', 404);
        $stmt = $pdo->prepare('SELECT * FROM module_attachments WHERE module = \'ppr\' AND id = ?');
        $stmt->execute([(string)$_GET['id']]);
        $row = $stmt->fetch();
        if (!$row) ppr_err('Not found', 404);
        $stored = (string)$row['filename'];
        /* the name is the server's own (<id>.<ext>); anything else is not read from disk */
        if (!preg_match('/^[A-Za-z0-9_-]+\.[a-z0-9]{1,5}$/', $stored)) ppr_err('Not found', 404);
        $path = ppr_upload_dir() . DIRECTORY_SEPARATOR . $stored;
        if (!is_file($path)) ppr_err('File missing on disk', 404);
        $ext = strtolower((string)pathinfo($stored, PATHINFO_EXTENSION));
        $type = PPR_ATT_TYPES[$ext] ?? 'application/octet-stream';
        $inline = in_array($ext, PPR_ATT_INLINE, true);
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'");
        header('Content-Disposition: ' . ppr_att_disposition($inline ? 'inline' : 'attachment', (string)($row['original_name'] ?: $stored), $ext));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    if ($method === 'GET') {
        ppr_require_perm('ppr.view');
        $etype = trim((string)($_GET['entityType'] ?? ''));
        $eid = trim((string)($_GET['entityId'] ?? ''));
        if ($etype === '' || $eid === '') ppr_err('entityType and entityId required');
        $stmt = $pdo->prepare('SELECT * FROM module_attachments WHERE module = \'ppr\' AND entity_type=? AND entity_id=? ORDER BY created_at DESC');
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
        ppr_ok(['attachments' => $list, 'count' => count($list)]);
    }

    if ($method === 'POST') {
        $actor = ppr_require_perm('ppr.execute');
        $etype = trim((string)($_POST['entityType'] ?? ''));
        $eid = trim((string)($_POST['entityId'] ?? ''));
        $note = trim((string)($_POST['note'] ?? ''));
        if ($etype === '' || $eid === '') ppr_err('entityType and entityId required');
        /* the columns hold 64 / 64 / 500 characters, and the database cuts silently (no strict mode) */
        if (mb_strlen($etype) > 64 || mb_strlen($eid) > 64) ppr_err('entityType and entityId are at most 64 characters');
        if (mb_strlen($note) > 500) ppr_err('note is at most 500 characters');
        if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            ppr_err('file required (multipart field name: file)');
        }
        $f = $_FILES['file'];
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) ppr_err('Upload failed');
        if (($f['size'] ?? 0) > 8 * 1024 * 1024) ppr_err('Max file size 8MB');
        $orig = basename(str_replace('\\', '/', (string)($f['name'] ?? 'file')));
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if ($ext === '' || !isset(PPR_ATT_TYPES[$ext])) ppr_err('File type not allowed');
        if (mb_strlen($orig) > 200) $orig = mb_substr($orig, 0, 190) . '.' . $ext;
        $dir = ppr_upload_dir();
        if (!ppr_att_dir_protected($dir)) {
            ppr_err('Attachment storage is not protected (uploads/ppr/.htaccess is missing): nothing was stored', 503);
        }
        $id = ppr_uid('att');
        $stored = $id . '.' . $ext;
        $dest = $dir . DIRECTORY_SEPARATOR . $stored;
        if (!move_uploaded_file($f['tmp_name'], $dest)) ppr_err('Could not store file', 500);
        /* the type the download will send - from the extension, never sniffed from the content */
        $mime = PPR_ATT_TYPES[$ext];
        $pdo->prepare('INSERT INTO module_attachments (module, id, entity_type, entity_id, filename, original_name, mime, size_bytes, note, uploaded_by, uploaded_by_name, created_at)
            VALUES (\'ppr\', ?,?,?,?,?,?,?,?,?,?,?)')->execute([
            $id, $etype, $eid, $stored, $orig, $mime, (int)filesize($dest), $note !== '' ? $note : null,
            $actor['id'] ?? null, $actor['displayName'] ?? $actor['username'] ?? null, date('c'),
        ]);
        ppr_dispatch_webhooks($pdo, 'attachment.created', [
            'id' => $id, 'entityType' => $etype, 'entityId' => $eid, 'originalName' => $orig,
        ]);
        ppr_ok([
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
        $actor = ppr_require_perm('ppr.execute');
        $in = ppr_json_input();
        $id = $in['id'] ?? $_GET['id'] ?? '';
        if (!is_string($id) || $id === '') ppr_err('id required');
        require_once dirname(__DIR__, 2) . '/inc/ppr_data.php';   /* ppr_attachment_files_remove() */
        /* checked and deleted under the attachment's lock and the WorkBlock's (a close running at the same time waits,
           so an attachment is never deleted from a block that closed after the check); the file after the commit */
        $refusal = null;
        $taken = null;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM module_attachments WHERE module = \'ppr\' AND id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $refusal = ['Not found', 404];
            } else {
                $etype = (string)$row['entity_type'];
                $eid = (string)$row['entity_id'];
                $closed = null;
                $blk = $pdo->prepare('SELECT status, voided FROM ppr_production_logs WHERE id = ? FOR UPDATE');
                $blk->execute([$eid]);
                if ($b = $blk->fetch(PDO::FETCH_ASSOC)) {
                    if ((int)$b['voided'] === 1 || strtolower((string)$b['status']) !== 'open') { $closed = 'a closed WorkBlock'; }
                }
                if ($closed === null) {
                    $exc = $pdo->prepare('SELECT 1 FROM ppr_workblock_exceptions WHERE id = ? OR log_id = ? LIMIT 1');
                    $exc->execute([$eid, $eid]);
                    if ($exc->fetchColumn()) { $closed = 'a WorkBlock archived as an exception'; }
                }
                $uploader = (string)($row['uploaded_by'] ?? '');
                if ($closed !== null) {
                    $refusal = ['This attachment belongs to ' . $closed . ' and can never be deleted on its own: it is removed only by a delete '
                        . 'on the PPR data page, a restore that does not bring its WorkBlock back, or the purge of its exception', 409];
                } elseif ($uploader === '' || $uploader !== (string)($actor['id'] ?? '')) {
                    $refusal = ['Permission denied: only the person who uploaded this attachment may delete it', 403];
                } else {
                    $pdo->prepare('DELETE FROM module_attachments WHERE module = \'ppr\' AND id = ?')->execute([$id]);
                    $taken = ['id' => $id, 'filename' => (string)$row['filename'], 'original_name' => (string)($row['original_name'] ?? '')];
                    $name = $taken['original_name'] !== '' ? $taken['original_name'] : $taken['filename'];
                    ppr_audit_log($pdo, [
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
        if ($refusal !== null || $taken === null) ppr_err($refusal[0] ?? 'Not found', $refusal[1] ?? 404);
        ppr_attachment_files_remove($pdo, [$taken], $actor, 'attachment ' . $id);
        ppr_ok(['message' => 'Attachment deleted', 'by' => $actor['username'] ?? null]);
    }

    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
