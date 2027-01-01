<?php
/**
 * PPCL API keys management (Master).
 * GET list | POST create | PATCH/PUT update | DELETE revoke
 *
 * 2026-10-14 (the second line behind _ppcl/integrations.php and inc/module_integrations.php):
 *  - a key whose permission list holds ppcl.integrations or ppcl.data is refused (400) on create and on update -
 *    a key must not mint keys and webhooks, nor back up or delete data. inc/ppcl_core.php also drops those two from
 *    any key at use, so a list stored before this check grants neither;
 *  - update and delete are audited as well as create (audit_log, module ppcl);
 *  - a fault answers a generic "Server error" and is logged, never echoed.
 */
require_once __DIR__ . '/db.php';

require_once __DIR__ . '/../../inc/pcm_permissions.php';
/* Permissions an API key may never hold: read from the one permission list (wcc_perm_never_on_key()), never copied. */

/**
 * The permission list of a request: null (none given), or a list of permission names. Refuses (400) anything else,
 * and a list naming a forbidden permission (compared trimmed and without case).
 */
function ppcl_apikey_perms(mixed $perms): ?array {
    if ($perms === null) return null;
    if (!is_array($perms)) ppcl_err('permissions must be a list of permission names');
    foreach ($perms as $p) {
        if (!is_string($p)) ppcl_err('permissions must be a list of permission names');
        if (in_array(strtolower(trim($p)), wcc_perm_never_on_key('ppcl'), true)) {
            ppcl_err('An API key cannot hold ' . implode(' or ', wcc_perm_never_on_key('ppcl')) . ' (refused: ' . trim($p) . ').');
        }
    }
    return array_values($perms);
}

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $actor = ppcl_require_perm('ppcl.integrations');
    $in = ppcl_json_input();

    if ($method === 'GET') {
        $rows = $pdo->query('SELECT id, name, key_prefix, permissions_json, active, created_at, last_used_at, created_by FROM module_api_keys WHERE module = \'ppcl\' ORDER BY created_at DESC')->fetchAll();
        $keys = array_map(function ($r) {
            return [
                'id' => $r['id'],
                'name' => $r['name'],
                'keyPrefix' => $r['key_prefix'],
                'permissions' => ppcl_jdec($r['permissions_json'], null),
                'active' => !empty($r['active']),
                'createdAt' => $r['created_at'],
                'lastUsedAt' => $r['last_used_at'],
                'createdBy' => $r['created_by'],
            ];
        }, $rows);
        ppcl_ok(['apiKeys' => $keys, 'count' => count($keys)]);
    }

    if ($method === 'POST') {
        $rawName = $in['name'] ?? 'Integration key';
        $name = is_scalar($rawName) ? trim((string)$rawName) : '';
        if ($name === '') ppcl_err('name required');
        $perms = ppcl_apikey_perms($in['permissions'] ?? null);
        $rawKey = 'ppcl_' . bin2hex(random_bytes(24));
        $id = ppcl_uid('apk');
        $prefix = substr($rawKey, 0, 12);
        $hash = hash('sha256', $rawKey);
        $permJson = is_array($perms) && $perms ? ppcl_jenc(array_values($perms)) : null;
        $pdo->prepare('INSERT INTO module_api_keys (module, id, name, key_prefix, key_hash, permissions_json, active, created_at, created_by)
            VALUES (\'ppcl\', ?,?,?,?,?,1,?,?)')->execute([
            $id, $name, $prefix, $hash, $permJson, date('c'), $actor['id'] ?? null,
        ]);
        ppcl_audit_log($pdo, [
            'action' => 'api_key.create',
            'entityType' => 'api_key',
            'entityId' => $id,
            'entityLabel' => $name,
            'summary' => ($actor['username'] ?? 'user') . " created API key {$name}",
            'userId' => $actor['id'] ?? null,
            'username' => $actor['username'] ?? null,
            'displayName' => $actor['displayName'] ?? null,
        ]);
        ppcl_dispatch_webhooks($pdo, 'api_key.created', ['id' => $id, 'name' => $name]);
        ppcl_ok([
            'apiKey' => [
                'id' => $id,
                'name' => $name,
                'keyPrefix' => $prefix,
                'key' => $rawKey,
                'permissions' => $perms,
            ],
            'message' => 'Store the key securely; it will not be shown again.',
        ], 201);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $id = is_scalar($in['id'] ?? null) ? (string)$in['id'] : (is_string($_GET['id'] ?? null) ? $_GET['id'] : '');
        if ($id === '') ppcl_err('id required');
        $stmt = $pdo->prepare('SELECT * FROM module_api_keys WHERE module = \'ppcl\' AND id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        if (!$r) ppcl_err('API key not found', 404);
        $name = $r['name'];
        if (array_key_exists('name', $in)) {
            $name = is_scalar($in['name']) ? trim((string)$in['name']) : '';
            if ($name === '') ppcl_err('name required');
        }
        $active = array_key_exists('active', $in) ? (!empty($in['active']) ? 1 : 0) : (int)$r['active'];
        $permJson = $r['permissions_json'];
        if (array_key_exists('permissions', $in)) {
            $perms = ppcl_apikey_perms($in['permissions']);
            $permJson = is_array($perms) && $perms ? ppcl_jenc($perms) : null;
        }
        $pdo->prepare('UPDATE module_api_keys SET name=?, active=?, permissions_json=? WHERE module = \'ppcl\' AND id=?')
            ->execute([$name, $active, $permJson, $id]);
        $old = ['name' => (string)$r['name'], 'active' => (int)$r['active'], 'permissions' => ppcl_jdec($r['permissions_json'], null)];
        $new = ['name' => (string)$name, 'active' => $active, 'permissions' => ppcl_jdec($permJson, null)];
        if ($old !== $new) {
            ppcl_audit_log($pdo, [
                'action' => 'api_key.update',
                'entityType' => 'api_key',
                'entityId' => $id,
                'entityLabel' => (string)$name,
                'summary' => ($actor['username'] ?? 'user') . ' updated API key ' . $name
                    . ($old['name'] !== $new['name'] ? ' (was ' . $old['name'] . ')' : ''),
                'oldValue' => $old,
                'newValue' => $new,
                'meta' => ['keyPrefix' => (string)$r['key_prefix']],
                'userId' => $actor['id'] ?? null,
                'username' => $actor['username'] ?? null,
                'displayName' => $actor['displayName'] ?? null,
            ]);
        }
        ppcl_ok(['message' => 'API key updated']);
    }

    if ($method === 'DELETE') {
        $id = is_scalar($in['id'] ?? null) ? (string)$in['id'] : (is_string($_GET['id'] ?? null) ? $_GET['id'] : '');
        if ($id === '') ppcl_err('id required');
        $stmt = $pdo->prepare('SELECT name, key_prefix, permissions_json, active FROM module_api_keys WHERE module = \'ppcl\' AND id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        $del = $pdo->prepare('DELETE FROM module_api_keys WHERE module = \'ppcl\' AND id = ?');
        $del->execute([$id]);
        if ($r && $del->rowCount() > 0) {
            ppcl_audit_log($pdo, [
                'action' => 'api_key.delete',
                'entityType' => 'api_key',
                'entityId' => $id,
                'entityLabel' => (string)$r['name'],
                'summary' => ($actor['username'] ?? 'user') . ' deleted API key ' . $r['name'],
                'oldValue' => ['name' => (string)$r['name'], 'active' => (int)$r['active'], 'permissions' => ppcl_jdec($r['permissions_json'], null)],
                'meta' => ['keyPrefix' => (string)$r['key_prefix']],
                'userId' => $actor['id'] ?? null,
                'username' => $actor['username'] ?? null,
                'displayName' => $actor['displayName'] ?? null,
            ]);
        }
        ppcl_ok(['message' => 'API key deleted']);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    error_log('api/ppcl/api_keys.php: ' . get_class($e) . ': ' . $e->getMessage());
    ppcl_err('Server error', 500);
}
