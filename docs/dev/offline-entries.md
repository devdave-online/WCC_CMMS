# Offline entries from the companion app

The companion app queues work while the phone has no connection and sends it later. A queued action can arrive more
than once, when the answer was lost and the phone resends. It can arrive after the record changed, for example a
ticket closed meanwhile. And it must keep the time it was made, not the time it arrived. The server handles all
three in `inc/client_actions.php`. Internally this is the X-09 work. The app-side contract is section 10 of
`docs/COMPANION_APP_CHANGES.md`.

## The rules

- Nothing done on a phone is lost. An entry that arrives late is **kept and marked**, never refused.
- A late entry changes no status and rings none of the record's usual bells. It is recorded, and rings the one late-entry bell below.
- An entry keeps when it was made (`made_at`), next to when the server stored it.
- On a ticket, the newest entry **by made time** sets the status. A queued entry made before the newest one already
  on the ticket is kept and marked `superseded`.
- A live action from the PC carries no action id. It is the present and always counts. A PC action on a closed ticket
  is still refused, as before: it is live, not late.
- The same part, on the same ticket, by the same person, for overlapping work comes off the shelf **once**. The
  second is a `ticket_consume_dup` ledger row with quantity 0 (`inc/parts_consume.php`).

## The headers

| Header | Meaning |
|---|---|
| `X-Client-Action-Id` | One id per queued action, the same on every resend. 8 to 64 characters from `A-Za-z0-9 . _ : -`, starting with a letter or digit. A malformed id gets 422 with `reason: bad_action_id`. Without this header the request is an ordinary one, and nothing in this file happens |
| `X-Client-Made-At` | When the person pressed Save, in ISO 8601, already corrected to server time by the app |
| `X-Client-Action-Replay: 1` | sent **by the server** with a replayed answer |
| `X-Client-Sync-Id` | One id per phone sync, in the format of the action id. Optional: without it the same person and device within 2 minutes count as one sync |
| `X-Client-Left-Unsent: 1` | This row was still unsent when its owner signed out |

## What the server does

`wcc_client_action_start($pdo, $kind, $uid, $floor = null, $floorFlag = 'before_report')`, called right after the
endpoint has authenticated:

1. Returns `null` for an ordinary request. The endpoint carries on as it always did.
2. Records the id in `client_actions` as `pending` **before any work** (`INSERT IGNORE` on the primary key):
   - the same id arriving again while the first request still runs gets **409** `reason: in_progress` and
     `Retry-After: 5`;
   - an id whose action is finished is **replayed**: the stored status and body are sent again, with
     `X-Client-Action-Replay: 1`, and nothing is done twice;
   - an id first sent by another account gets **409** `reason: other_account`;
   - a `pending` row older than 120 seconds is a request that died. The new request takes it over.
3. Decides the made time with `wcc_client_action_made()`. The phone's claim is used, unless:

   | Condition | Flag |
   |---|---|
   | the claim is unreadable | `unreadable` |
   | it is more than 5 minutes ahead of the server | `future` |
   | it lies before the record's floor: the ticket's report time | `before_report` |
   | it lies before the record's floor: the work order's start | `before_start` |

   In those cases the server's time is used, and the claim is kept beside it with the flag. Times are taken on the
   database clock (`SELECT NOW()`).
4. Registers a shutdown function, so the answer is stored with the id however the endpoint ends, including an
   `echo` followed by `exit`. A status of 500 or more, or a fatal, is **not** kept: the pending row is deleted so a
   retry runs. An open transaction is rolled back before anything is recorded. An endpoint that answers with a question
   (`api/submit_ticket.php`, a machine with an open ticket) sets `$GLOBALS['wcc_client_action_park']`: the row is
   `parked`, and the same id sent again with the answer runs.
5. Returns `['id', 'made_at', 'made_claimed', 'made_flag']`.

The other helpers:

| Function | Use |
|---|---|
| `wcc_client_action_after_state($status)` | maps a record's status to the mark of an entry that arrives after it: `CLOSED VOIDED COMPLETED CANCELLED MISSED` become `closed voided completed cancelled missed`, and anything else `null` |
| `wcc_client_action_superseded($pdo, $ca, $ticketId)` | `'superseded'` when a queued entry was made before the newest status-setting entry on the ticket. Call it inside the transaction, with the ticket row locked, before writing |
| `wcc_client_action_link($pdo, $ca, $type, $id, $afterState)` | records what the action touched and its mark |
| `wcc_entry_marks_html($madeAt, $syncedAt, $afterState)` | the marks in a history: "made …, synced …" when more than 5 minutes apart, "synced after close-out / void / …" always, "made before a newer entry" for a superseded one |
| `wcc_ticket_photos()`, `wcc_ticket_photos_html()` | the phone's photos of tickets, in made order, opened through the gated evidence endpoint |

Every refusal from this file carries a machine-readable `reason`. The app decides on the reason, never on the
message text.

## Where it is stored

| Migration | Adds |
|---|---|
| `0080_client_actions.sql` | the `client_actions` table: id, user, device, kind, state (`pending`/`done`), `made_at`, `made_claimed`, `made_flag`, the entity touched, `after_state`, the stored HTTP status and response. Also `made_at`, `client_action_id` and `after_state` on `ticket_attachments`, `wo_attachments` and `ticket_comments` |
| `0083_ticket_action_made.sql` | the same three columns on `ticket_actions` (`timestamp_logged` remains the time it was stored) |
| `0084_entry_superseded.sql` | the `superseded` mark, enforced by CHECK constraints |
| `0085_ledger_action.sql` | `inventory_ledger.action_id`, so a duplicate part can be recognised by its work entry |
| `0086_wo_entry_marks.sql` | work-order marks: `missed`, and the `before_start` flag |
| `0093_client_action_review.sql` | on `client_actions`: `request`, `sync_id`, `left_unsent`, `late_why`, `dismissed_at`, `dismissed_by`, and the state `parked` |

CHECK constraints allow only the known states, flags and marks.

## Endpoints that take an action once

| Endpoint | Kind |
|---|---|
| `api/submit_ticket.php` | `ticket.create` |
| `api/submit_takeover.php` | `ticket.takeover` |
| `api/submit_hold.php` | `ticket.hold` |
| `api/submit_closeout.php` | `ticket.closeout` |
| `api/companion/ticket_comments.php` | `ticket.comment` |
| `api/companion/evidence_upload.php` | `photo` |
| `api/companion/work_order.php` | `wo.start`, `wo.complete` |
| `api/companion/ppcl_approvals.php` | `ppcl.request`, `ppcl.decide`, `ppcl.withdraw` |
| `api/ppcl/attachments.php` | `ppcl.attachment` (a person only, not an API key) |
| `api/ppr/logs.php` | `ppr.open` and `ppr.<action>` (a person only) |

The REST gateways `api/ppr/v1/` and `api/ppcl/v1/` forward both headers to the module endpoint
(`api/_rest_kit.php`). They do not pass `X-Client-Action-Replay` back, but the body is the same.

The KPI engine follows the same marks. Repair-time metrics cut entries at the ticket's `closed_at`. Labour and the
competence ladder count work after the close too. A hold marker that arrived late never counts
(`inc/kpi.php`).

## Adding it to an endpoint

`api/submit_hold.php` is the reference:

```php
api_guard_perm('hold_tickets');                       // 1. authenticate (a device token is fine)
wcc_csrf_require_json($data['csrf'] ?? null);         // 2. CSRF (header credentials are exempt)
// 3. validate what needs no state; refuse with 4xx
require_once __DIR__ . '/../inc/client_actions.php';
$ca = wcc_client_action_start($pdo, 'ticket.hold', $uid, $reportedAt);   // 4. before the transaction
$pdo->beginTransaction();
$lock = wcc_ticket_hold_lock($pdo, $ticketId);        // 5. lock the record
$late = $ca !== null && $lock['status'] !== null ? wcc_client_action_after_state($lock['status']) : null;
if ($lock['refusal'] !== null && $late === null) {    //    a LIVE action on a closed record is still refused
    $pdo->rollBack(); $fail(...);
}
$mark = $late ?? wcc_client_action_superseded($pdo, $ca, $ticketId);
wcc_ticket_hold_write($pdo, $ticketId, $reason, $text, $ca, $mark);   // 6. made_at, client_action_id, after_state
$pdo->commit();
wcc_client_action_link($pdo, $ca, 'ticket', $ticketId, $mark);       // 7. what it touched
if ($mark !== null) {                                 // 8. kept and marked: 200, no status change, no bell
    echo json_encode(['status' => 'success', 'after_state' => $mark, ...]);
    exit;
}
// 9. the normal path: change the status, notify, answer with 'after_state' => null
```

Write the entry with `made_at = $ca['made_at']` (NULL when `$ca` is null, meaning made where it was stored) and the
action id. A refusal is a 4xx with a `reason`, never a 200. Prove the change with
`php _audit/verify_client_actions.php` (fixtures tagged `ZZCA`).

## The late-entry bell, the review list, the report mark

`inc/client_action_bell.php`, called when the answer is kept: after a close or void, more than 1 hour late, left unsent at sign-out, or a part
taken as a duplicate, it rings the event `entry.late` (the machine's line and workshop Accountable, and whoever closed the record). The phone sends one
request per entry, so the first rings and each next entry of the sync updates that person's bell in place. `_maint/phone_entries.php` lists
`WCC_CLIENT_ACTION_REVIEW_SQL`: whoever holds `closeout_tickets` sees all and may dismiss, anyone else sees their own. A refusal before a door
took the action is parked by `wcc_client_action_watch()` (called from `inc/api_guard.php`): it is listed, and a resend runs again. `wcc_report_late_entries()` compares a saved
monthly report's file time with the entries of its month, for the mark on the Reports Hub.

## Not built yet

These questions were open on 2026-10-28, per `docs/COMPANION_APP_CHANGES.md` section 10:

- tickets reported offline;
- who wins when two people fill the same PPR hour.
