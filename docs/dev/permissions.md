# Permissions

WCC decides what someone may do with named permissions. Roles are editable presets of those permissions, and one
person may hold exceptions to their role. Every check in the code asks about a permission, never about a role or a
level.

## The pieces

| Piece | Where | What it is |
|---|---|---|
| Permission keys | `PERMISSION_LABELS` in `inc/pcm_permissions.php` | the complete vocabulary: each key with a label, a group and, for module keys, its module |
| Roles | the `role_definitions` table | `role_level`, `name`, `permissions_json`; edited in People & Competence → Roles & permissions (`_pcm/roles.php`, needs `manage_users`) |
| A person's role | `users.role_level` | one role per account |
| A person's exceptions | `users.permissions_json` | registry keys set to true or false where the person differs from the role, plus the reserved key `ppr_project_ids` (which PPR projects they may log against) |
| The engine | `rbac.php` | resolution, `can()`, `require_perm()`, role names, the last-administrator rule |
| The writer | `inc/user_access.php` | the only code that changes a person's role, exceptions or PPR scope |

People & Competence owns the permission list. `ppr_all_permissions()` and `ppcl_all_permissions()` are views of
it, not copies. `_audit/verify_module_perm_inventories.php` fails if a copy appears again.

## The keys

There are 83 keys today:

| Module | Group | Keys |
|---|---|---|
| CMMS | Tickets (7) | `view_tickets create_tickets takeover_tickets hold_tickets closeout_tickets void_tickets view_history` |
| CMMS | Reports (1) | `view_statistics` |
| CMMS | Assets (13) | `view_equipment manage_equipment manage_equipment_categories view_toolings manage_toolings view_production_lines manage_production_lines view_inventory manage_inventory manage_inventory_checks tick_equipment_checks count_stock_checks approve_stock_counts` |
| CMMS | Procurement (7) | `view_vendors manage_vendors view_purchase_requests create_purchase_requests approve_purchase_orders fulfill_purchase_orders manage_currencies` |
| CMMS | Maintenance (4) | `view_work_orders manage_work_orders supervise_work_orders manage_pm` |
| CMMS | Admin (9) | `manage_users manage_settings manage_notifications manage_api_keys reset_passwords delete_users manage_pto personal_session_timeout batch_sensitive_fields` |
| CMMS | Boards (3) | `boards.view boards.create boards.admin` |
| PPR | 13 | `ppr.view ppr.execute ppr.supervise ppr.blocks.others ppr.reports ppr.config.view ppr.config.edit ppr.audit.view ppr.settings ppr.planning ppr.integrations ppr.data ppr.manage` |
| PPCL | 15 | `ppcl.view ppcl.execute ppcl.records.view ppcl.records.print ppcl.records.void ppcl.coverage.view ppcl.config.view ppcl.config.edit ppcl.config.delete ppcl.settings ppcl.audit.view ppcl.override.approve ppcl.integrations ppcl.data ppcl.manage` |
| PCM | 11 | `pcm.view pcm.people.view pcm.skills.assess pcm.skills.manage pcm.certs.approve pcm.certs.manage pcm.docs.author pcm.docs.approve pcm.resp.manage pcm.gate.override pcm.manage` |

Eight module keys are marked `never_on_key`: `ppr.integrations`, `ppr.data`, `ppr.manage`, `ppcl.integrations`,
`ppcl.data`, `ppcl.manage`, `ppcl.settings` and `ppcl.records.print`. A PPR or PPCL API key may never hold them. `wcc_perm_never_on_key()` returns that
list, and the module API-key endpoints refuse a key that names one.

Names shown to people come from the language pack (`perm.<key>`, read by `wcc_perm_label()`), and group names from
`perm.group.<group>`. The labels in `PERMISSION_LABELS` are the fallback.

## How a permission set is resolved

`wcc_get_permissions($role_level, $permissions_json)` in `rbac.php` builds the set in three layers:

1. **Skeleton.** Every key in `PERMISSION_LABELS` starts as false. A set therefore always has every key.
2. **Role defaults.** `get_role_permissions($level)` reads the role's row and tops it up. A key the row never
   stored inherits from an older key:

   | Missing key | Inherits from |
   |---|---|
   | `view_toolings`, `manage_toolings` | `view_equipment`, `manage_equipment` |
   | `view_production_lines`, `manage_production_lines` | `view_equipment`, `manage_equipment` |
   | `manage_pm` | `manage_equipment` |
   | `hold_tickets` | `takeover_tickets` |
   | `manage_notifications` | `manage_settings` |
   | `ppcl.settings` | `ppcl.config.edit` |
   | `manage_pto`, `personal_session_timeout` | the `ROLE_PERMISSIONS` default for the level |
   | module keys (`ppr.*`, `ppcl.*`, `pcm.*`) | `wcc_module_default_flags()`, for levels 1 to 4 only |

   A key stored explicitly, as true or false, always wins over these defaults. That is how an administrator can
   remove access that would otherwise be inherited.
3. **Personal exceptions.** Each key in `users.permissions_json` that exists in the registry overrides the role.

When the role's row is missing, cannot be decoded or cannot be read, levels 1 to 4 fall back to the `ROLE_PERMISSIONS`
constant in `inc/pcm_permissions.php`, and the fallback is logged. That constant is an emergency copy. It must never
grant more than the database does: `_audit/verify_permission_registries.php` checks that, and also checks the
resolved set of every level against a recorded baseline. Other levels get no fallback.

The resolved set is written into `$_SESSION['permissions']` at sign-in. `auth.php` rebuilds it when it is missing or
when the registry has gained a key the session lacks. A change to someone's own access refreshes their session at
once (`wcc_access_refresh_session_if_self()`). Another person's open session picks it up when it is rebuilt.

## Checking a permission

| Where | Call | Refusal |
|---|---|---|
| Page | `require_perm('key')` before output | HTTP 403 and an Access Denied panel with the sidebar |
| Inside a page or handler | `if (can('key')) { ... }` | yours to write |
| JSON endpoint | `api_guard_perm('key')` | JSON 403 |
| REST v1 resource | `require_api_perm('key')` | JSON 403 |
| PPR / PPCL API | `ppr_require_perm('key')` / `ppcl_require_perm('key')` | JSON 403 |

The sidebar and the hub tiles show only what a person can open. That is a courtesy, never the control. Check the gate
in the handler that changes data too: a form rendered while someone had the right is checked again when it is
submitted.

## Roles

Eight roles ship in `seed.sql`. The counts are the resolved sets on the development box on 2027-01-01. Read the
current numbers on the Roles page, not here.

| Level | Role | Permissions (CMMS / PPR / PPCL / PCM) |
|---|---|---|
| 1 | Operator | 16 (8 / 3 / 4 / 1) |
| 2 | Technician | 22 (14 / 3 / 4 / 1) |
| 3 | Supervisor | 34 (14 / 6 / 8 / 6) |
| 4 | Admin | 83, every key |
| 5 | Custom Role | 0, an empty base for an explicit list |
| 6 | Storekeeper | 13 (12 / 0 / 0 / 1) |
| 7 | Engineer | 24 (15 / 3 / 5 / 1) |
| 99 | System Agent | 0, for headless accounts only |

### `role_level` is an identifier, not a rank

Roles 5, 6, 7 and 99 sit above Admin's 4, and a new custom role takes the number after the highest one. The Roles
page uses `MAX(role_level) + 1`, at least 7, so with role 99 present the next one is 100. A comparison such as
`role_level >= 4` therefore grants administration to a Storekeeper. That has caused real privilege escalation
before. The rules:

- Never decide anything by comparing levels. Ask `can('manage_users')`.
- "Who can still administer this installation?" is `wcc_admin_account_ids()`: active accounts whose resolved set
  holds `manage_users`. `wcc_admin_lockout_reason()` refuses any change that would leave none. The People page and
  its batch bar (`inc/batch_rules.php`), the Roles page, `inc/user_access.php` and REST `/users` and `/roles` all ask
  it. The install wizard and `migrations/create_admin.php` ask the same question by permission.
- Read a role's name with `get_role_name($level)`. Names are data and administrators rename roles.
- Only levels 1 to 4 receive module defaults and the emergency fallback. A custom role holds exactly what is stored
  for it.
- Admin (4) cannot be deleted. A role still assigned to anyone cannot be deleted.

**System Agent (99)** is for headless accounts that authenticate with an API key. They are created and managed on
People & Competence → Agent access (`_pcm/agent_access.php`): the page needs `manage_settings`, creating an agent
needs `manage_users`, and key actions need `manage_api_keys`. A person can never be given role 99, and an agent
account cannot be edited as a person.

### Editing roles

`_pcm/roles.php` edits role definitions only, one module tab at a time (CMMS, PPR, PPCL, PCM). Saving a tab writes
every key of that module explicitly, true or false, and keeps the role's other modules as they resolved. Each card is
therefore ticked from `get_role_permissions()` - what the role holds, the backfills and module defaults included -
never from the stored row: a key a row does not store would show unticked and be saved as false, which is how an
untouched save once removed up to 26 permissions (`_audit/verify_roles_page.php` holds the two equal). A save that
would leave nobody able to manage users is refused. Saves are audited as `access.role_update`.

## A person's access: `inc/user_access.php`

These functions are the only writer of a person's role, exceptions and PPR scope. The People page, the People batch,
REST `PUT /users` and the PPR users API all call them, so every route applies the same rules.

| Function | Does |
|---|---|
| `wcc_user_save_access($pdo, $uid, $role, $overrides)` | Sets the role and exceptions. The role must exist and must not be 99. Only keys that differ from the new role's default are kept as exceptions. A role change clears the old exceptions (unless new ones are sent with it) and keeps the PPR scope. |
| `wcc_user_reset_access($pdo, $uid)` | Back to the role's defaults. The PPR scope stays. |
| `wcc_user_set_ppr_scope($pdo, $uid, $mode, $ids)`, `$mode` = `'all'`, `'none'` or `'chosen'` | Which PPR projects the person may log against (every id must exist). |
| `wcc_access_error_text($result)` | The translated words for a refusal. |

Each function runs in a transaction with the user row locked. The last-administrator question is asked of what the
row **would** be after the change. Each refusal returns `['ok' => false, 'error' => code]` and writes nothing. Each
change is audited as `access.user_override` with the role and exceptions before and after.

## Adding a permission

1. Add one line to `PERMISSION_LABELS` with a label and a group. A module key also needs `'module' => 'ppr'` (or
   `ppcl`, `pcm`) and, when an API key must never hold it, `'never_on_key' => true`.
2. For a module key, add its default to `wcc_module_default_flags()`. For a CMMS key that levels 1 to 4 should hold,
   add it to `ROLE_PERMISSIONS` without granting more than the database will.
3. Write a migration that grants it to the built-in roles that should have it, for example
   `UPDATE role_definitions SET permissions_json = JSON_SET(permissions_json, '$.my_key', true) WHERE role_level = 3 AND name = 'Supervisor';`
   (the pattern of `0071_manage_pm.sql` and `0072_hold_tickets.sql`). If the key splits an existing one, add a
   backfill so roles that never stored it keep what they had.
4. Add `perm.<key>` (dots replaced by underscores) to `lang/en.json`.
5. Check it where it applies: `require_perm()`, `api_guard_perm()` or `require_api_perm()`, and the handler.
6. Regenerate the schema and seed, then run `_audit/verify_permission_registries.php`. If the change is intended,
   record the new baseline with `--rebaseline`. Then run the **whole** regression, not a filtered part: older tests
   quietly assume the old rule.
