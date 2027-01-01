# The main workflows

For each one: the steps, the states in the database, and the files that hold the rules. Read the comment at the top of a
rule file before you change it: it says what the rule is for.

## A ticket

1. **Report.** `register.php`, or `register_s1.php` when the site uses the one-pass form; REST `POST /api/v1/tickets`.
   The id is `TK-` and the time of the report, `TK-YYMMDD-HHMMSS` (`inc/ticketid.php`). A machine with an open ticket does not get a second one: the report is
   added to it, or it is voided with a reason (`inc/ticket_guard.php`).
2. **Repair.** `_maint/takeover.php` writes actions with their start and end (`ticket_actions`). It can finish, escalate
   or hold (`inc/ticket_hold.php`). Parts used leave the stock (`inc/parts_consume.php`).
3. **Sign-off.** `_maint/closeout.php`. Closing is one function for every way a ticket can close (`inc/ticket_close.php`).

`active_tickets.status`: `OPEN`, `PENDING` (repaired, waits for the sign-off), `ESCALATED`, `HOLD`, `CLOSED`, `VOIDED`. A
closed ticket stays in the same table. A voided one counts in no figure (`inc/ticket_void.php`).

How many steps a ticket has is the site's choice (`inc/ticket_workflow.php`, setting `ticket_workflow_mode`): 1 = reported
and finished on one form, 2 = finishing closes it, 3 = finishing sends it to the sign-off (the default). Quick Resolve
(`inc/quick_resolve.php`) records small fixes that are already done, with estimated minutes.

## A work order

1. **Made** by a person, or from a PM schedule by `scripts/pm_run.php` once a day (`inc/pm_engine.php`): when the date has
   come, or when the machine has run enough cycles. A yearly plan can make them ahead (`inc/pm_plan.php`).
2. **Done** in `_maint/wo_takeover.php`: task by task, with photos; the time of each task is measured (`inc/wo_times.php`).
3. **Finished**: the schedule moves to its next date. A higher maintenance level can replace a lower one that is due around
   the same day (`inc/pm_levels.php`, `inc/pm_overlap.php`).

`work_orders.status`: `Scheduled`, `In Progress`, `Completed`, `Cancelled`, `Missed`.

Cycles come from production: a closed WorkBlock adds its quantity to the machines in that line's slots
(`inc/pm_cycles.php`, `inc/line_slots.php`).

## Stock and purchasing

- Every change of a stock level writes a row in `inventory_ledger`. Never change the quantity alone.
- A part that falls to its minimum can order itself (`inc/reorder.php`).
- A request becomes an order by its status; whether it needs a person is decided in `inc/procurement.php`, with the limit
  per currency or in the plant's currency (`inc/currency.php`). The exchange rate is fixed when it is approved.
- `purchase_orders.status`: `Draft`, `Pending Approval`, `Issued`, `Shipped`, `In Transit`, `Partially Received`,
  `Fully Received`, `Closed`, `Cancelled`.
- Checks: a walk-round for machines and a blind count for parts (`inc/inventory_checks.php`).

## Production (PPR)

A shift plan says what a line should make (`inc/ppr_schedule.php`). A WorkBlock records what it made, hour by hour, with
downtime and scrap reasons (`inc/ppr_logs.php`); one line has one open WorkBlock per shift. Closing it feeds the shift
report (`inc/ppr_reports.php`) and the machines' cycle counters.

## Process checklists (PPCL)

The browser sends readings only. The server decides which parameters apply, pass or fail, and the result
(`inc/ppcl_execute.php`). A value outside its limits needs an engineer's approval, there and then
(`inc/ppcl_override.php`) or from a queue (`inc/ppcl_override_queue.php`). A registered record is never edited; it can
only be voided, with a reason (`inc/ppcl_records.php`).

## People & Competence (PCM)

- A person's role and exceptions change only through `inc/user_access.php`. The last person who can manage users cannot
  lose that right.
- Skills have levels, and someone validates them (`inc/pcm_skills.php`). Certificates expire (`inc/pcm_credentials.php`).
  Training documents have versions and are signed with a password (`inc/pcm_documents.php`).
- The qualification check warns and records; it never stops work (`inc/pcm_gate.php`).

## Every flow uses these

| Need | File |
|---|---|
| signed in, still active, passcode answered | `inc/session_gate.php`, `inc/signin.php` |
| who may do it | `rbac.php`, `inc/pcm_permissions.php` |
| tell people | `inc/notify_events.php`, `inc/notifications.php` |
| write it down | `inc/audit.php` |
| figures such as MTTR and MTBF | `inc/kpi.php`, the only place that calculates them |
| an entry the phone sent late, taken once | `inc/client_actions.php` |
