<?php
/**
 * Roles / Presets Resource Handler
 * Based on role_definitions table
 *
 * PUT follows the Access & Roles page (_pcm/roles.php save_role_presets, :71-117), audited 2026-10-12.
 * 'permissions' is an object of permission keys -> true/false, merged over the role's current set, so
 * an edit changes only the keys it names. The page does the same: it rewrites one module and keeps the
 * others. This route used to store 'permissions_json' verbatim. A CMMS-only blob wiped every
 * PPR/PPCL/PCM key; a typo silently put levels 1-4 on the hardcoded fallback and left custom levels with
 * no permissions at all; an unknown level answered 200; and nothing was audited.
 */

function handle_roles($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            require_api_perm('manage_users');
            if ($id) {
                $stmt = $pdo->prepare("SELECT * FROM role_definitions WHERE role_level = ?");
                $stmt->execute([$id]);
                $role = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$role) api_error('Role not found', 404);
                api_response(true, $role);
            } else {
                $stmt = $pdo->query("SELECT * FROM role_definitions ORDER BY role_level ASC");
                $roles = $stmt->fetchAll(PDO::FETCH_ASSOC);
                api_response(true, $roles);
            }
            break;

        case 'PUT':
        case 'PATCH':
            require_api_perm('manage_users');
            if (!$id) api_error('Role level required');
            // the public demo blocks this on the page (roles.php:14-22); same switch, same function
            require_once __DIR__ . '/../../../inc/demo_mode.php';
            if (wcc_demo_mode()) wcc_demo_block('Changing role presets');
            $input = is_array($input) ? $input : [];

            $lvl = ctype_digit((string)$id) ? (int)$id : 0;
            $cur = $pdo->prepare('SELECT role_level, name, permissions_json, description FROM role_definitions WHERE role_level = ?');
            $cur->execute([$lvl]);
            $row = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$row) api_error('Role not found. New roles are added on the Access & Roles page', 404);

            /* The page edits neither of these. A value that matches the stored one is ignored, so a
               GET-edit-PUT round trip still works; a different value is refused with the way that works. */
            $refused = [
                'permissions_json' => "send 'permissions' as an object of permission keys to true/false; keys left out keep their current value",
                'description'      => 'the Roles & permissions page has no description field',
            ];
            foreach ($refused as $f => $why) {
                if (array_key_exists($f, $input) && $input[$f] !== $row[$f]) {
                    api_error("'$f' is not editable here: $why", 422);
                }
            }

            $set = [];
            if (array_key_exists('name', $input) && $input['name'] !== $row['name']) {
                // roles.php:369 renders the Admin role's name read-only; role 4 is named here as an identity, not a rank
                if ($lvl === 4) api_error("The Admin role's name is fixed (read-only on the Access & Roles page)", 422);
                $name = is_string($input['name']) ? trim((string)$input['name']) : '';
                if ($name === '') api_error('name must be a non-empty string', 422);
                if (mb_strlen($name) > 50) api_error('name is at most 50 characters', 422);   // varchar(50); no strict mode, so it would be cut silently
                $set['name'] = $name;
            }

            $keep = get_role_permissions($lvl);   // what the page shows for this role and keeps for the modules it does not edit
            $merged = null;
            if (array_key_exists('permissions', $input)) {
                $p = $input['permissions'];
                if (!is_array($p) || ($p !== [] && array_is_list($p))) {
                    api_error('permissions must be an object of permission keys to true/false', 422);
                }
                $unknown = array_diff(array_keys($p), array_keys(PERMISSION_LABELS));
                if ($unknown) {
                    api_error('Unknown permission key(s): ' . implode(', ', $unknown), 422);
                }
                foreach ($p as $k => $v) {
                    /* booleans only: a cast would read the string "false" as true and grant what was meant to be revoked */
                    if (!is_bool($v)) api_error("permissions.$k must be true or false", 422);
                }
                // roles.php:81-89 - every registry key stored as a boolean, untouched ones carried over from get_role_permissions()
                $merged = [];
                foreach (array_keys(PERMISSION_LABELS) as $pkey) {
                    $merged[$pkey] = array_key_exists($pkey, $p) ? $p[$pkey] : !empty($keep[$pkey]);
                }
                $set['permissions_json'] = json_encode($merged);
            }
            if (!$set) api_error('No fields to update (editable: name, permissions)');

            /* NOT on the page (audit 2026-10-12, sibling 8): removing manage_users from a role can leave nobody
               able to administer the installation. Asked with the same function people.php uses for one
               person: the accounts of this role that hold manage_users only through the role are the ones
               it would remove. Stricter than the page, on purpose. */
            if ($merged !== null && !empty($keep['manage_users']) && empty($merged['manage_users'])) {
                $removing = [];
                $st = $pdo->prepare('SELECT user_id, permissions_json FROM users WHERE role_level = ?');
                $st->execute([$lvl]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
                    if (empty(wcc_access_decode_json($u['permissions_json'])['manage_users'])) {
                        $removing[] = (int)$u['user_id'];
                    }
                }
                $lockout = $removing ? wcc_admin_lockout_reason($pdo, $removing) : null;
                if ($lockout !== null) api_error($lockout, 409);
            }

            $sql = 'UPDATE role_definitions SET ' . implode(', ', array_map(static fn($k) => "$k = ?", array_keys($set))) . ' WHERE role_level = ?';
            $pdo->prepare($sql)->execute([...array_values($set), $lvl]);

            // the page writes 'access.role_update' once per save; per role here, with what actually changed
            $before = [];
            $after = [];
            if (isset($set['name'])) {
                $before['name'] = $row['name'];
                $after['name'] = $set['name'];
            }
            foreach ((array)$merged as $pkey => $val) {
                if ($val !== !empty($keep[$pkey])) {
                    $before['permissions'][$pkey] = !$val;
                    $after['permissions'][$pkey] = $val;
                }
            }
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('access.role_update', 'role', (string)$lvl, $before ?: null, $after ?: null, 'Role preset saved via REST v1');
            api_response(true, null, 'Role updated');
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
