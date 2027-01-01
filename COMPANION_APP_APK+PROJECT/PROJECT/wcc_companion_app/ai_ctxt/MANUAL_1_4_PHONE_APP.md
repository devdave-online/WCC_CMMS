# 1.4 The phone app

WCC Companion is the Android app for the shop floor. It uses your WCC account and has four modules: Maintenance (tickets and work orders), Production (work blocks), Process (production checklists) and People (skills and certificates). Work done without a connection is kept on the phone and sent later.

## 1.4.1 Pairing the phone with your account

1. On a computer, sign in to WCC and open My Profile → Companion app.
2. Type a name for the phone and press "Pair a phone". The page shows a QR code and the same code as text, once.
3. On the phone, tap "Pair this phone" on the sign-in screen, or in Profile → DEVICE SETTINGS.
4. Tap "Scan the pairing code" and scan the QR code, or paste the code into "Pairing code" and tap "Pair with this code".
5. The phone shows "Pairing…" and then the menu.

From then on the phone signs in with its own key and keeps no password. If the phone is removed in My Profile, it says "This phone's pairing was removed on the web. Pair it again."; its unsent work stays on it. If pairing fails, the phone says why.

> **Needs a paired phone:** starting a work block, registering a checklist and asking an engineer to approve a value.

## 1.4.2 Signing in and signing out

A paired phone opens straight on the menu (or on the app lock, 1.4.12). To sign in with a password on a phone that is not paired:

1. Tap "Server settings" and type the server address in "API URL / IP Address" (the box is open the first time).
2. Type your "Username" and "Password" and tap "Connect System". The phone shows "Welcome, <your name>".

The phone stays signed in until you sign out or pair it. Where the web's picture passcode is switched on, a password sign-in is refused: pair the phone instead.

The first time, the app shows the Open Beta notice (tap "I understand — continue"), asks you to "Pick your module" and opens the "How to navigate" guide (tap "Got it").

To sign out on a shared phone:

1. Open Profile, scroll to the bottom and tap "Sign Out".
2. If some of your work is not sent yet, the phone says how many items. Tap "Sync now" to send them first, or "Sign out anyway".

Signing out forgets the phone's key and the lists copied to it. Your unsent work stays on the phone and is sent only when you sign in on it again, never under someone else's account. The next person pairs the phone with their own code or signs in with a password. Language, theme, text style and module stay with the phone.

Signing out does not remove the phone from your account: it stays listed in My Profile → Companion app, and each person can have up to 10 phones there. Remove a phone you no longer use, have lost or have handed on.

## 1.4.3 Getting around

The top bar shows the module chip (for example ● CMMS), the status pill (● Live), "?" for the "How to navigate" guide, the sun or moon (light or dark theme) and your initials (Profile).

The menu is a row of round icons (a column in landscape). Under the middle one the phone says what is waiting, for example "2 open · 1 escalated". Tapping an icon does not open it; you move by swiping:

| To | Portrait | Landscape |
|---|---|---|
| Browse the menu | "Swipe left or right to move between categories." | "Swipe up or down along the rail to move between categories." |
| Open a category | "Swipe up to see its cards. Swipe down to go back to the menu." | "Swipe left to see its cards. Swipe right to go back to the menu." |
| My Shift | "On the first category, keep swiping right." | "On the first category, keep swiping down." |
| Search & Scan | "On the last category, keep swiping left." | "On the last category, keep swiping up." |
| Profile | "From the menu, swipe down, or tap your initials (top right)." | "From the menu, swipe right, or tap your initials (top right)." |

Cards move the same way as the menu. The buttons of the middle card say what they do; in Maintenance, tapping the card itself opens its details. Swiping into the cards once more refreshes them. My Shift and Search & Scan show how to leave them (for example "Swipe left to go back"); Profile closes with a swipe up at the end of the page (left in landscape). "The phone's Back always brings you to the menu."

**Switching module**

1. Hold any menu icon through the 3-2-1 counter. The switcher opens.
2. Swipe up or down through the modules. Swipe away from the circle to enter the one shown ("Let go to enter …"), or towards the circle to close.

"Hold the module chip (top left) to jump to your other module." A module your account cannot open is marked "no access".

**My Shift** shows what is yours now, such as your tickets and work orders. **Search & Scan** finds tickets, work orders, machines, parts and toolings (type at least two characters), or, in the other modules, lines and products, checklist records and who is responsible for a machine. **Profile** holds your figures, APPEARANCE, DEVICE SETTINGS and "Sign Out".

## 1.4.4 Scanning a label

The phone reads QR and DataMatrix codes and needs the server to look them up.

**A machine**

1. In Search & Scan tap the round scan button (or "Scan" on an Equipment card) and point the camera at the label.
2. If there is exactly one thing to act on (the machine's open ticket or work order, or else the machine), the phone opens it. Otherwise "Scan result" lists the matches, "OPEN TICKETS (OT)" and "OPEN WORK ORDERS": tap one, "Scan again" or "Done".

With two or more characters typed in the search box, the button looks up the typed code instead. In Production the scan shows the machine's line and what is open on it this shift; in People, who is responsible for it.

**A ticket.** Tickets have no labels (WCC prints labels for machines only): type the ticket's number in Search & Scan. A ticket opened from a search or a scan opens at its next step: the take-over, resume or close-out form, or its details.

**A lot.** In Process, open Search & Scan and tap the scan button ("Scan a lot label"). The lot number goes into the search and the matching records are listed ("Searches the 100 most recent checklists.").

## 1.4.5 Tickets

Each ticket card offers "Take over" (open or escalated), "Resume" (on hold) or "Close out" (waiting for close-out), plus "Hold". "Hold" and "Close out" show only if your role may use them. "Mine · n" shows only the tickets where you are PIC.

**Take over**

1. Tap "Take over" ("Resume" on a held ticket). The phone opens "Log Intervention" ("Resume Job").
2. Set "Start time" and "End time", or use "Quick set start". If the start is before the ticket was reported, choose how to record it and give a "Reason (required)".
3. Choose the "Fault type *", fill in "Root cause *" and "Action taken *", and add the parts used (PARTS CONSUMED) and photos (EVIDENCE PHOTOS).
4. Tap "Finish Job". The ticket now waits for close-out.

To hand the ticket on, pick a person in "Escalate to" and tap "Escalate". To pause, tap "Save and put on hold…", give the reason and explanation and tap "Save and hold".

**Hold**

1. Tap "Hold". The phone opens "Put Ticket on Hold".
2. Choose the "Reason for Hold" and write the "Explanation / Comments" (required, up to 1000 characters).
3. Tap "Confirm HOLD Status". On a held ticket the same form changes the reason.

**Close out**

1. Tap "Close out". "Final Review & Close" shows the intervention timeline.
2. Tap "Confirm & Archive Ticket". The ticket moves to History.

**Comments.** Tap the ticket card ("TICKET INSPECTION"), type in "Type a comment…" and tap the send button. A closed ticket takes comments too: open it in History, tap its card's "Details" and use the same box; the comment is kept on the ticket, marked "after close-out". Offline the earlier comments are not shown, but yours is kept and sent.

## 1.4.6 Work orders

1. Tap "Open" on a work order card, then "START WORK" if it has not started.
2. Write the "Technician notes / action taken" (required), set the parts used under PARTS USED and add photos.
3. Tap "COMPLETE WORK ORDER". The phone says "WO-<number> completed".

## 1.4.7 Production work blocks

> **Needs a paired phone.** Starting a block needs the network; hours can be logged offline.

**Start**

1. Open Production → Work blocks and tap "Start work block" on the first card.
2. Pick the "Line", "Project" and "Product" (or a chip under "Scheduled for this shift:"), check "Plan quantity" and "Start", and tap "Start work block". After a product change, type the changeover minutes and tap "Save".

**Log hours**

1. On your block tap "Log hours", then an hour that has started ("Now" or earlier).
2. Fill in the good, scrapped and reworked parts, the changeover and downtime minutes (downtime needs a "Downtime reason") and a "Note". Give each scrapped part a "Category" and an "Issue".
3. Tap "Save". The phone says "Saved on this phone - sent when online."; the hour shows "Not sent yet" until it is sent.

**Close**

1. Tap "Close work block" and confirm. Hours cannot be changed afterwards.
2. The phone says "Close saved for <time> - sent when online."

On a phone signed in with a password, saved hours and the close wait in the Sync queue as refused: the server takes work blocks only from a paired phone. Pair the phone, then tap "Send again" on each. A start or an extra hour tried again after the connection dropped never counts twice.

## 1.4.8 Production checklists

**Start and fill in**

1. Open Process → Checklists and tap "Start checklist". Pick the "Line" and "Configuration" and tap "Start checklist".
2. Type the "Batch / lot" (required) and fill in each value; each shows "PASS", "FAIL" or "N/A".
3. In a set that must be signed, sign with your finger in "Sign here" and tap "Keep signature".
4. If a result failed, write what was done under "Reaction / corrective action". Add photos.

The checklist is kept on the phone as you type; "Continue" on its card reopens it.

**A value out of limits**

1. The value shows "Out of limits: needs an engineer". Tap "Ask an engineer to approve", add a note if you wish and tap "Send request".
2. The value shows "Waiting for an engineer (until <time>)". Tap "Check approvals" for the answer, "Approved by …" or "Rejected by …" with the reason. A request runs out at the end of its shift.

Asking needs a paired phone and the network. The app sends no notification.

**The engineer, on their own phone**

1. Opens Process → Approvals and taps "Decide" on the request.
2. Writes the "Reason" (required, up to 200 characters).
3. If the set must be signed, draws a signature under "Your signature"; approving needs it.
4. Taps "Approve" or "Reject".

An engineer cannot decide their own request. Deciding works on a paired phone and on one signed in with a password.

**Register.** Tap "Register checklist". "Before registering" lists anything missing; otherwise the checklist goes to the Sync queue ("Registered - waiting in the sync queue"). This needs a paired phone, not the network. "Discard" deletes the checklist and its photos from the phone.

## 1.4.9 Photos

You add photos in "Log Intervention", in a started work order and in a checklist.

1. Tap "Camera" or "Gallery".
2. The photo shows "Queued" in the strip; its × removes it.
3. Once sent it leaves the strip; you see it on the web.

A photo is kept as soon as you take it, even if you leave the form. A checklist's photos are sent after the checklist is registered.

## 1.4.10 Working offline

The phone is online only when it reaches the plant server; on mobile data alone the pill says "Off-plant".

The phone keeps the tickets, work orders, machines, parts and toolings from the last sync, your shift's work blocks, the checklist configurations, your checklists and requests, and all unsent work. Offline you can still work on tickets, work orders, work-block hours, checklists and photos. Pairing, signing in, starting a block, asking for or deciding an approval, scanning and searching machines or parts need the server.

Queued work is sent by itself when the server is back. When work waits or needs you, the pill shows "Syncing", "Offline · 2 unsynced", "Conflict · 1" or "Kept · 1"; tap it to open the Sync queue. Each row there shows what it is and when it was done ("Done <time>"):

- TO SEND: waiting. "Retry now" sends at once.
- NEEDS YOUR ATTENTION: refused, with the server's reason. Tap "Send again", or "Got it" to keep it under KEPT ON THIS PHONE. Nothing is deleted.
- ARRIVED AFTER A CHANGE (marked "KEPT"): the server has it, but the record had changed, for example "The ticket was already closed when this arrived. It is kept in the ticket's history; the ticket stays closed." The same holds for a work order already completed, cancelled or marked missed, and for work made before a newer entry on the ticket. A second sign-off on a ticket someone already closed is added to it as "also signed off by". Tap "Got it" when you have read it.
- PHOTOS: a refused photo offers "Send again" and "Remove from phone".

Work blocks and checklists show as "Work block hours", "Close work block" and "Register checklist".

**What is marked**

- Ticket and work-order work is sent with the time it was done. A comment that reached the server more than five minutes late shows "made <time> · synced <time>".
- Work that arrives after the ticket was closed is kept in its history, marked ("synced after close-out"), and does not reopen the ticket.
- A work-block hour sent more than 20 minutes after it ended shows "Filled in later".

## 1.4.11 Language and text style

1. Open Profile → APPEARANCE → "Language" and tap one of the 34 languages (the same as the web). The app redraws; "OK" closes the list.
2. Under "Text style", tap "Inter" (the default), "Roboto" or "Roboto Black".

Both stay with the phone. Some forms, such as the ticket forms and the Sync queue, are still in English.

## 1.4.12 The app lock

1. Open Profile → DEVICE SETTINGS, switch on "Biometric app lock" and confirm with your fingerprint, face or device PIN.
2. Each time you come back to the app, it shows "App locked on this device". Unlock the same way; "Unlock" asks again.

The lock stays on this phone. On a phone signed in with a password, "Use password instead" signs you out. Taking a photo does not lock the app: the form you were filling in stays open with what you typed (unless you stay away from it for more than five minutes).

## Screenshots

Phone size, dark theme, synthetic data only; portrait unless noted.

- `1-4-01-pair-web.png` - web My Profile → Companion app after "Pair a phone": phone name, QR and text code.
- `1-4-02-pair-screen.png` - phone "Pair this phone" screen with the three steps and "Scan the pairing code".
- `1-4-03-pair-scan.png` - the camera on "Scan the pairing code", a QR inside the frame.
- `1-4-04-sign-in.png` - sign-in screen, "Server settings" open with a made-up address, "Connect System".
- `1-4-05-pick-module.png` - "Pick your module" switcher after the first sign-in.
- `1-4-06-menu.png` - Maintenance menu on Tickets with its live line; full top bar.
- `1-4-07-guide.png` - "How to navigate" guide, portrait.
- `1-4-08-guide-landscape.png` - the same guide in landscape (two columns).
- `1-4-09-switcher.png` - switcher on Production showing "Let go to enter Production".
- `1-4-10-my-shift.png` - Maintenance My Shift with two tickets and one work order.
- `1-4-11-search.png` - Search & Scan with a ticket number typed, results under TICKETS.
- `1-4-12-scan-result.png` - "Scan result" for a machine with two open tickets and one open work order.
- `1-4-13-ticket-card.png` - an open ticket card in the middle with "Take over" and "Hold".
- `1-4-14-log-intervention.png` - "Log Intervention" with times, fault type, root cause and action filled.
- `1-4-15-hold.png` - "Put Ticket on Hold" with "Waiting for Parts" and an explanation.
- `1-4-16-closeout.png` - "Final Review & Close" with two timeline entries.
- `1-4-17-comments.png` - "TICKET INSPECTION" comments, one showing "made … · synced …".
- `1-4-18-work-order.png` - "WORK ORDER" after "START WORK": the safety note, the time on this order, the first task ticked (retaken 25 Dec 2026).
- `1-4-18b-work-order-parts.png` - The same order further down: the tasks ticked, a planned part, the notes, a queued photo.
- `1-4-19-wb-start.png` - "Start a work block" with line, project, product, a schedule chip and plan.
- `1-4-20-wb-hours.png` - a work block's hours showing "Logged", "Now", "Not sent yet" and "Later".
- `1-4-21-wb-hour.png` - the hour editor with good parts, one scrapped part and its category and issue.
- `1-4-22-ppcl-oos.png` - a checklist value "FAIL", "Out of limits: needs an engineer", "Ask an engineer to approve".
- `1-4-23-ppcl-waiting.png` - the same value showing "Waiting for an engineer (until …)".
- `1-4-24-ppcl-approvals.png` - engineer's phone: Approvals with a request card and "Decide".
- `1-4-25-ppcl-decide.png` - the decision sheet with reason typed, "Your signature" drawn, "Approve" and "Reject".
- `1-4-26-ppcl-missing.png` - "Before registering" listing a missing batch / lot and a signature.
- `1-4-27-photos.png` - photo strip with "Camera", "Gallery" and two "Queued" photos.
- `1-4-28-pill-offline.png` - top bar with "Offline · 2 unsynced".
- `1-4-29-sync-queue.png` - Sync queue with a refused item and its reason, a "KEPT" late arrival, two to send.
- `1-4-30-language.png` - the Language list with the current language ticked.
- `1-4-31-text-style.png` - Profile APPEARANCE with the three text styles, "Inter" selected.
- `1-4-32-sign-out.png` - "Sign Out of WCC Companion?" with "2 items are not sent yet." and "Sync now".
- `1-4-33-app-lock.png` - "App locked on this device" with "Unlock".
