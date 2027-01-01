# Administration (`_mgmt/`)

Setting WCC up and keeping it safe: the Admin Panel, backup and restore, who is notified about what, shifts, departments, workshops and inventory checks. Accounts and roles are in People & Competence (`_pcm/`).

## Pages

| Page | What it does | Who may open it |
|---|---|---|
| `admin_panel.php` | Admin Panel: the setup tools as tiles | `manage_settings`; others see only the tiles they have the permission for |
| `app_settings.php` | System settings, such as the site's name | `manage_settings` |
| `admin_backup.php` | Back up, restore and reset the database, and the server capacity page | `manage_settings` |
| `notifications.php` | Who hears which event | `manage_notifications` |
| `setup_schedule.php` | Shifts, rotations, holidays and the colours of the schedule | `manage_settings` |
| `setup_workshops_lines.php` | Workshops and production lines | `manage_production_lines` |
| `setup_line_equip_audit.php` | Compares the lines' machine slots with the machine register | `manage_production_lines` |
| `setup_vault_departments.php` | Departments and their budgets | `approve_purchase_orders` |
| `inventory_checks.php` | Inventory checks: machine rounds and blind stock counts | `manage_inventory_checks`; people who tick, count or approve only while a check is open |
| `users_list.php` | Every account, to look up | `manage_users` |

## Good to know

- `users.php`, `setup_access.php`, `agent_access.php` and `user_detail_frag.php` are old addresses. They forward to People & Competence in `_pcm/`.
- A full guide for administrators is in [docs/ADMIN_GUIDE.md](../docs/ADMIN_GUIDE.md), and backup and restore in [docs/BACKUP.md](../docs/BACKUP.md).
- Backup, restore and reset are in `inc/dbadmin.php`, the inventory checks in `inc/inventory_checks.php`, the notifications in `inc/notify_events.php`.
- The names in the last column are permissions. Give them to a role on the Roles page of People & Competence. They are all explained in [docs/dev/permissions.md](../docs/dev/permissions.md).
