# Figures and reports (`_rpt/`)

What the recorded work adds up to: response time, repair time, downtime and availability, the history of every ticket, and the monthly maintenance report.

## Pages

| Page | What it does | Who may open it |
|---|---|---|
| `statistics.php` | Analytics: the maintenance figures for the dates you choose | `view_statistics` |
| `history.php` | Event History: every closed and voided ticket, with a search | `view_history` |
| `reports.php` | Reports hub: make, keep and open the monthly reports | `view_statistics`; deleting a report needs `manage_settings` |
| `monthly_report.php` | The monthly maintenance report | `view_statistics` |
| `setup_vault_analytics.php` | The key figures of all machines, worked out again on demand | `view_statistics` |

## Good to know

- Every figure is worked out in one place, `inc/kpi.php`. Pages and reports call it, they do not calculate on their own.
- How the monthly report gets its figures is written down in [dtms/report_methodology.md](../dtms/report_methodology.md).
- The names in the last column are permissions. Give them to a role on the Roles page of People & Competence. They are all explained in [docs/dev/permissions.md](../docs/dev/permissions.md).
