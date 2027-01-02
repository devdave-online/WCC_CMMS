# Maintenance (`_maint/`)

The daily work of the maintenance team: breakdown tickets from the report to the sign-off, work orders with their checklists, and the plan for preventive maintenance.

## Pages

| Page | What it does | Who may open it |
|---|---|---|
| `active_tickets.php` | Every open ticket, with the buttons your role may use | `view_tickets` |
| `takeover.php` | Take a ticket over and log the work | `takeover_tickets` |
| `closeout.php` | Sign off a finished repair | `closeout_tickets` |
| `quick_resolve.php` | Log a small fix that is already done | `create_tickets` |
| `void_or_fill.php` | Tickets that cannot move on: complete them or void them | `view_tickets` to look, `takeover_tickets` to complete, `void_tickets` to void |
| `work_orders.php` | All work orders, overdue ones first | `view_work_orders` |
| `wo_takeover.php` | Carry out a work order: checklist, parts and photos | `manage_work_orders` or `supervise_work_orders` |
| `pm_calendar.php` | Calendar of planned maintenance | `view_work_orders` |
| `pm_plan.php` | The yearly maintenance plan, by machine and month | `view_work_orders` to look, `manage_pm` to change |
| `phone_entries.php` | Entries the server refused from a phone, and why | `closeout_tickets` for all entries; everyone else sees their own |

## Good to know

- New tickets are registered from the home page. Closed and voided tickets are in the Event History in `_rpt/`.
- `wo_photo.php` opens a checklist photo for people who may see the work order.
- How many people a ticket passes through is a setting of the site, read in `inc/ticket_workflow.php`. Closing, holding and voiding are in `inc/ticket_close.php`, `inc/ticket_hold.php` and `inc/ticket_void.php`. When the next maintenance is due is worked out in `inc/pm_engine.php`.
- The names in the last column are permissions. Give them to a role on the Roles page of People & Competence. They are all explained in [docs/dev/permissions.md](../docs/dev/permissions.md).
