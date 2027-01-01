# Production lines (`_prod/`)

The workshops of the plant, the production lines in them and the codes and labels of those lines. Planning and hourly output are in the Production Performance module (`_ppr/`).

## Pages

| Page | What it does | Who may open it |
|---|---|---|
| `setup_vault_lines.php` | Workshops, their lines and the machines on them | `view_production_lines` |
| `lines_matrix.php` | Workshops and lines as a matrix, to look at | `view_production_lines` |
| `setup_vault_line_matrix.php` | Matrix Configurator: change the line codes. Names stay as they are | `manage_production_lines` |
| `line_labels.php` | Labels for production lines | `manage_production_lines` |

## Good to know

- Workshops and lines are added and changed in `_mgmt/setup_workshops_lines.php`.
- Which machine stands in which slot of a line is in `inc/line_slots.php`, label printing in `_eam/label_lib.php`.
- The names in the last column are permissions. Give them to a role on the Roles page of People & Competence. They are all explained in [docs/dev/permissions.md](../docs/dev/permissions.md).
