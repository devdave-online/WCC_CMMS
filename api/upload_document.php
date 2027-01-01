<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * Document upload for Equipment (legacy) and Tooling.
 *
 * POST multipart:
 *   csrf, doc_title, doc_type, doc_file
 *   entity = equipment | tooling  (default: equipment when equip_id present)
 *   equip_id   — required for equipment
 *   tooling_id — required for tooling
 *
 * DR-07 A16 (David, 2026-10-21: "owner: each vault"): equipment needs manage_equipment, tooling manage_toolings - the
 * permission of the vault that owns the record. It used to be manage_settings for equipment (the Admin Panel's dialog,
 * now gone) and any of three for tooling. The upload is audited; api/delete_document.php deletes one.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/session.php';

try {
    /* OP-80: sign-in first - the guard answers 401 itself and takes a paired phone's token - then CSRF,
       which a header-authenticated app is exempt from. CSRF used to run first and refused the phone. */
    require_once __DIR__ . '/../inc/api_guard.php';
    api_guard_login();
    require_once __DIR__ . '/../rbac.php';
    require_once __DIR__ . '/../inc/csrf.php';
    wcc_csrf_require_json($_POST['csrf'] ?? null);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.invalid_method')]);
        exit;
    }

    $entity = strtolower(trim((string)($_POST['entity'] ?? '')));
    $equip_id = isset($_POST['equip_id']) ? (int)$_POST['equip_id'] : 0;
    $tooling_id = isset($_POST['tooling_id']) ? (int)$_POST['tooling_id'] : 0;

    // Backward compatible: no entity + equip_id → equipment
    if ($entity === '' || $entity === 'equipment') {
        if ($equip_id > 0) {
            $entity = 'equipment';
        } elseif ($tooling_id > 0) {
            $entity = 'tooling';
        } else {
            $entity = 'equipment';
        }
    }
    if (!in_array($entity, ['equipment', 'tooling'], true)) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.invalid_entity_use_equipment_or_tooling')]);
        exit;
    }

    if ($entity === 'equipment') {
        api_guard_perm('manage_equipment');
    } else {
        api_guard_perm('manage_toolings');
    }

    $doc_title = trim((string)($_POST['doc_title'] ?? ''));
    $doc_type = trim((string)($_POST['doc_type'] ?? 'Other'));
    $allowed_types = ['SOP', 'Manual', 'Diagram', 'Drawing', 'Calibration', 'Other'];
    if (!in_array($doc_type, $allowed_types, true)) {
        $doc_type = 'Other';
    }

    if ($doc_title === '' || !isset($_FILES['doc_file'])) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.missing_required_fields_or_file')]);
        exit;
    }
    if ($entity === 'equipment' && $equip_id <= 0) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.missing_equip_id')]);
        exit;
    }
    if ($entity === 'tooling' && $tooling_id <= 0) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.missing_tooling_id')]);
        exit;
    }

    $file = $_FILES['doc_file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.upload_error_code', ['code' => $file['error']])]);
        exit;
    }
    if ($file['size'] > 20 * 1024 * 1024) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.file_too_large_max_20mb')]);
        exit;
    }

    $allowed_exts = ['pdf', 'docx', 'txt', 'png', 'jpg', 'jpeg'];
    $file_info = pathinfo($file['name']);
    $ext = strtolower($file_info['extension'] ?? '');
    if (!in_array($ext, $allowed_exts, true)) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.upload_bad_type', ['allowed' => implode(', ', $allowed_exts)])]);
        exit;
    }

    $pdo = get_wcc_db_connection();
    $base_doc_dir = __DIR__ . '/../_doc';

    if ($entity === 'equipment') {
        $stmt = $pdo->prepare("SELECT asset_uuid FROM equipment WHERE equip_id = ?");
        $stmt->execute([$equip_id]);
        $equipment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$equipment) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.equipment_not_found')]);
            exit;
        }
        $folder = !empty($equipment['asset_uuid'])
            ? preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string)$equipment['asset_uuid'])
            : ('eq_' . $equip_id);
        // Keep equipment layout: _doc/{uuid}/file  (unchanged)
        $rel_dir = $folder;
        $target_table = 'equipment_documents';
        $fk_col = 'equip_id';
        $fk_val = $equip_id;
    } else {
        $stmt = $pdo->prepare("SELECT tooling_id, tooling_code FROM toolings WHERE tooling_id = ? AND deleted_at IS NULL");
        $stmt->execute([$tooling_id]);
        $tooling = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$tooling) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.tooling_not_found')]);
            exit;
        }
        $code = preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string)($tooling['tooling_code'] ?? ''));
        if ($code === '') {
            $code = 'tl_' . $tooling_id;
        }
        // Namespace under tooling/ so we never collide with equipment UUID folders
        $rel_dir = 'tooling/' . $code;
        $target_table = 'tooling_documents';
        $fk_col = 'tooling_id';
        $fk_val = $tooling_id;
    }

    $abs_dir = $base_doc_dir . '/' . $rel_dir;
    if (!is_dir($abs_dir)) {
        if (!mkdir($abs_dir, 0777, true) && !is_dir($abs_dir)) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.could_not_create_document_folder')]);
            exit;
        }
    }

    $safe_filename = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $file_info['filename'] ?? 'doc') . '.' . $ext;
    $final_filename = time() . '_' . $safe_filename;
    $destination = $abs_dir . '/' . $final_filename;
    $relative_path = $rel_dir . '/' . $final_filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.failed_to_move_uploaded_file')]);
        exit;
    }

    // Only the two known tables (no user input in SQL identifiers)
    $uploadedBy = (string)($_SESSION['username'] ?? ('user#' . (int)($_SESSION['user_id'] ?? 0)));
    if ($target_table === 'equipment_documents') {
        $pdo->prepare("INSERT INTO equipment_documents (equip_id, doc_title, doc_type, file_path, uploaded_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([$fk_val, $doc_title, $doc_type, $relative_path, $uploadedBy]);
    } else {
        $pdo->prepare("INSERT INTO tooling_documents (tooling_id, doc_title, doc_type, file_path, uploaded_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([$fk_val, $doc_title, $doc_type, $relative_path, $uploadedBy]);
    }

    require_once __DIR__ . '/../inc/audit.php';
    wcc_audit_log($entity . '_document.create', $target_table, (string)$pdo->lastInsertId(), null,
        [$fk_col => $fk_val, 'doc_title' => $doc_title, 'doc_type' => $doc_type, 'file_path' => $relative_path], 'Document uploaded');
    echo json_encode(['status' => 'success', 'message' => __('api.msg.document_uploaded_and_linked_successfully')]);
} catch (Exception $e) {
    error_log('[WCC upload_document] ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => __('api.msg.server_error')]);
}
