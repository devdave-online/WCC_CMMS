# Machines and toolings (`_eam/`)

The register of everything that is maintained: machines with their parts lists, documents and maintenance schedules, and the toolings that go with them (dies, molds, jigs and gauges).

## Pages

| Page | What it does | Who may open it |
|---|---|---|
| `equipment.php` | Machine register: every machine and its record. `equipment_list.php` is its address in the menu | `view_equipment` |
| `plant_map.php` | Plant map: workshops, lines and machines as a tree | `view_equipment` |
| `equipment_export.php` | The machine list as an Excel file | `view_equipment` |
| `setup_vault_equipment.php` | Register and edit machines | `manage_equipment` |
| `equipment_categories.php` | Add, rename, merge and retire machine categories | `manage_equipment_categories` |
| `equipment_labels.php` | Labels for machines, with a designer for Zebra printers | `manage_equipment` |
| `setup_vault_pm_actions.php` | Preventive maintenance setup: levels, actions, checklists and schedules | `manage_pm` |
| `toolings.php` | Tooling register. `toolings_list.php` is an old address that forwards to it | `view_toolings` |
| `setup_vault_toolings.php` | Register and edit toolings, and tie them to a machine | `manage_toolings` |

## Good to know

- `label_lib.php`, `inc_zpl_designer.php` and the `pm_setup_*.php` files are parts of these pages and are not opened on their own.
- The rules for changing a machine or a tooling are in `inc/equipment_rules.php` and `inc/tooling_rules.php`, the plant map in `inc/plant_map.php`, the maintenance levels in `inc/pm_levels.php`.
- The names in the last column are permissions. Give them to a role on the Roles page of People & Competence. They are all explained in [docs/dev/permissions.md](../docs/dev/permissions.md).
