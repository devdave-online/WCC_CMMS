<?php
/**
 * Vendors / Suppliers Resource Handler
 * Table: vendors_suppliers
 */

function handle_vendors($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            if ($id) {
                require_api_perm('view_vendors');
                $stmt = $pdo->prepare("SELECT * FROM vendors_suppliers WHERE vendor_id = ?");
                $stmt->execute([$id]);
                $item = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$item) api_error('Vendor not found', 404);
                api_response(true, $item);
            } else {
                require_api_perm('view_vendors');
                list($page, $per_page, $offset) = get_pagination();
                $search = $_GET['search'] ?? '';
                $sql = "SELECT * FROM vendors_suppliers WHERE 1=1";
                $params = [];
                if ($search) {
                    $sql .= " AND (vendor_name LIKE ? OR primary_contact_name LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                $sql .= " ORDER BY vendor_name ASC LIMIT ? OFFSET ?";
                $params[] = $per_page;
                $params[] = $offset;
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $meta = ['page' => $page, 'per_page' => $per_page, 'returned' => count($items)];
                api_response(true, $items, '', 200, $meta);
            }
            break;

        case 'POST':
            require_api_perm('manage_vendors');
            if (empty($input['vendor_name'])) api_error('vendor_name is required', 422);
            // Column is vendor_address (not address)
            $stmt = $pdo->prepare("INSERT INTO vendors_suppliers (vendor_name, primary_contact_name, contact_email, contact_phone, vendor_address) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([
                $input['vendor_name'],
                $input['primary_contact_name'] ?? null,
                $input['contact_email'] ?? null,
                $input['contact_phone'] ?? null,
                $input['vendor_address'] ?? $input['address'] ?? null
            ]);
            api_response(true, ['vendor_id' => $pdo->lastInsertId()], 'Vendor created', 201);
            break;

        case 'PUT':
        case 'PATCH':
            require_api_perm('manage_vendors');
            if (!$id) api_error('Vendor ID required');
            /* OP-84: an unknown vendor is a 404, not 'Vendor updated' */
            $known = $pdo->prepare('SELECT 1 FROM vendors_suppliers WHERE vendor_id = ?');
            $known->execute([(int)$id]);
            if (!$known->fetchColumn()) api_error('Vendor not found', 404);
            $fields = [];
            $params = [];
            $allowed = ['vendor_name', 'primary_contact_name', 'contact_email', 'contact_phone', 'vendor_address', 'vendor_remarks', 'payment_terms', 'vendor_type', 'rating'];
            // Accept legacy "address" / "notes" aliases from clients
            if (isset($input['address']) && !isset($input['vendor_address'])) {
                $input['vendor_address'] = $input['address'];
            }
            if (isset($input['notes']) && !isset($input['vendor_remarks'])) {
                $input['vendor_remarks'] = $input['notes'];
            }
            foreach ($allowed as $f) {
                if (isset($input[$f])) {
                    $fields[] = "$f = ?";
                    $params[] = $input[$f];
                }
            }
            if (empty($fields)) api_error('No fields to update');
            $params[] = $id;
            $stmt = $pdo->prepare("UPDATE vendors_suppliers SET " . implode(', ', $fields) . " WHERE vendor_id = ?");
            $stmt->execute($params);
            api_response(true, null, 'Vendor updated');
            break;

        case 'DELETE':
            require_api_perm('manage_vendors');
            if (!$id) api_error('Vendor ID required');
            /* the vendors page's delete (inc/vendor_rules.php): audited; 404 for no such vendor (it used to answer
               "deleted"), 409 while it has purchase orders (as before, now with the reason) */
            require_once __DIR__ . '/../../../inc/vendor_rules.php';
            $del = wcc_vendor_delete($pdo, (int)$id, 'REST v1 DELETE');
            if (!$del['ok']) api_error($del['message'], $del['code']);
            api_response(true, null, 'Vendor deleted');
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
