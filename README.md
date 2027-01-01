![WCC_Login](/img/docs/login.png)


# Workshop Control Center (WCC)

**Free. Unlimited seats. Source available.**

A modern CMMS built for real workshops and factories.

Most maintenance software charges per seat.  
That forces teams to share logins — and destroys data quality.

WCC removes the seat meter completely.

Every operator, technician, storekeeper and supervisor gets an account of their own, so you always know who reported,
who repaired and who signed off. And since OB1.5.0 it is more than maintenance: production, process quality and people's
skills live in the same system, behind the same sign-in.

---

<div align="center">

## ⬇️ [**DOWNLOAD WCC**](../../releases/latest) &nbsp;·&nbsp; 🚀 [**LIVE DEMO**](https://141.147.117.183.nip.io)

**[Get the latest release →](../../releases/latest)** &nbsp;|&nbsp;
**[Try it in your browser →](https://141.147.117.183.nip.io)** &nbsp;|&nbsp;
**[Install guide →](INSTALL.md)**

*Demo login: `a.rivera` / `Demo2026!` — no signup, nothing to install.*  
*The demo still shows the previous version, OB1.0.*

<br>

<img src=".github/readme/analytics.webp" alt="Analytics: downtime, response time, repair time and time between failures for the whole plant" width="900">

</div>

---

**On this page:** [Why WCC?](#why-wcc) · [What's new](#whats-new-in-ob150-obsidian-vault) · [The four modules](#the-four-modules) · [Key features](#key-features) ·
[Android companion](#android-companion) · [Quick start](#quick-start) · [Security](#security-and-privacy) ·
[AI agents](#ai-agent-support) · [REST API](#rest-api-and-integrations) · [Languages](#languages) · [License](#license)

---

## Why WCC?

- **Free** for your own use
- **Unlimited seats** — every technician can have their own account
- **34 languages** — the whole app and the whole manual, right-to-left languages included
- **Offline-capable Android companion** — work is kept on the phone and sent when the network is back
- **AI Agent-ready** (`AGENTS.md`, `ai_agent.ini` + complete `_ai_ctxt` documentation)
- Modern, clean interface, dark or light, usable on a phone
- Self-hosted — you own your data
- **100% local** — no cloud, no telemetry, no licence check. It works with no internet connection at all
- Full REST API
- **Made to be changed** — plain PHP and MariaDB, no framework, no build step

Built for the people who actually keep the lines running.

---

## What's new in OB1.5.0 "Obsidian Vault"

WCC grows from a maintenance system into **[four modules](#the-four-modules)** with one sign-in, one list of permissions and one
audit log: Maintenance, Production Performance, Process Parameters and People & Competence.

Also new:

- **Setup wizard** in the browser, and a **Docker** version that needs no internet
- **Boards**, a **plant map**, **inventory checks**, **several currencies** and a **label designer**
- Preventive maintenance that **repeats by itself**, by days or by machine cycles
- **QR pairing** for phones, and a much bigger companion app
- **Much stronger security**, and no default password any more
- A built-in **manual** for every role, in all 34 languages

The complete list is in the manual inside WCC, under **Changes by release**.

---

## The four modules

After signing in, a dial opens the module you need. Each person sees only what their permissions allow, and a site that needs
only maintenance can simply leave the others closed.

### 🛠️ Maintenance (CMMS)

**What it does:** keeps machines running. It follows every breakdown from the first report to the sign-off, plans the
preventive work, and knows which machine, which spare part and which order belongs to it.

**Who uses it:** operators, technicians, supervisors, storekeepers, maintenance managers.

**A typical day:** an operator reports a stop. The technicians of that workshop get a notification, one takes the ticket over,
repairs the machine and books the parts from stock. A supervisor checks the work and closes the ticket. Response time, repair
time and downtime are in the analytics the same moment.

**Answers questions like:** What is down right now? Which machine stops most often? What is due this week? Which part runs out next?

### 🏭 Production Performance (PPR)

**What it does:** shows what each line should make, what it really makes, and where the time goes. Planners set the plan per
line and shift; the floor logs every hour in a work block.

**Who uses it:** line operators, shift leaders, production planners, production managers.

**A typical day:** the planner sets products and quantities for the shift. The line opens its work block and logs good parts,
scrap, rework, changeovers and downtime with a reason, hour by hour. The live board shows at once which line is behind. At the
end, the shift is handed over and its report saved.

**Answers questions like:** Are we on plan? Which line is behind, and why? What did the last shift lose, and to what?

### ✅ Process Parameters (PPCL)

**What it does:** makes sure every product is made within its limits, and proves it. Engineers build a checklist once per
product and line; the floor fills it in, and WCC checks every reading while it is typed.

**Who uses it:** operators, quality staff, process engineers, auditors.

**A typical day:** the operator measures a torque of 13 Nm where 10 is the limit. WCC marks it at once and sends it to an
engineer, who approves or rejects it with a reason. The finished checklist gets its own record number and a PASS or FAIL. A
record entered by mistake is voided with a reason and stays in the register.

**Answers questions like:** Was this batch within limits? Who approved that value, and why? How has this parameter moved over the last months?

### 👥 People & Competence (PCM)

**What it does:** knows who your people are, what they may do and what they can do. It holds the accounts and permissions for
all four modules, and the skills, certificates and training behind them.

**Who uses it:** supervisors, team leaders, HR, administrators, and everyone for their own record.

**A typical day:** a technician asks to be assessed on a new skill. A supervisor validates the level. The skills matrix shows
that now two people can do the job instead of one. A certificate that is about to expire is flagged before it does.

**Answers questions like:** Who can do this job on the night shift? Which skill depends on one single person? Whose certificate runs out soon?

---

## Key Features

### Tickets: from breakdown to sign-off

- Full ticket lifecycle with **measured times** (not estimates): response, repair, waiting and hold times
- You choose how many people a ticket passes through: one, two or three (operator → technician → supervisor)
- **Put on hold** with a reason, **escalate** to a named person, **comment** live while the work goes on
- Fault type, root cause, action taken, photos and **several spare parts** per repair, taken from stock
- **Quick Resolve** for small fixes that are already done, marked as an estimate so it never spoils your figures
- **Backfill** for repairs entered later, marked as such and left out of the response time
- Everything stays searchable in the **Event History**

<img src=".github/readme/tickets.webp" alt="Active tickets with factory health, status, running times and person in charge" width="900">

### Work orders and preventive maintenance

- Preventive Maintenance with **recurring schedules and checklists**, by days or machine cycles, whichever comes first
- A daily task raises the due work orders, each with its level and its own copy of the checklist
- Calendar by month or year, colour-coded from "due in more than 7 days" to "overdue"
- Ad-hoc work orders, planned parts, checklist photos and step times
- Guided PM setup: maintenance levels, action codes, checklists, presets and schedules

<img src=".github/readme/pm-calendar.webp" alt="PM calendar with planned work orders" width="900">

### Machines, toolings and lines

- Asset register with offline **QR / DataMatrix label printing**, and a label designer for Zebra printers
- Each machine holds its documents, parts list, PM schedules, criticality and history
- **Plant map**: workshops, lines and machines in one tree, with open tickets and holds marked
- Separate register for dies, molds, jigs and gauges
- Batch changes with a preview, and export to Excel

<img src=".github/readme/plant-map.webp" alt="Plant map with workshops, lines and open tickets" width="900">

### Spare parts and purchasing

- Real **inventory ledger** linked to the exact job
- Minimum stock, automatic reorder requests and a clear status for every part
- **Inventory checks**: walk-rounds for machines and blind counts for parts, with approval of differences
- End-to-end **procurement with separation of duties**: request, approval, order, receipt
- Department budgets, approval limits, supplier invoices and partly received orders
- **Several currencies**, with dated exchange rates

<img src=".github/readme/inventory.webp" alt="Inventory with stock status" width="900">

### Live reliability figures

- Live KPIs: **MTTA, MTTR, MDT, MTBF, availability and Ghost Time** (the part of a repair in which nobody worked)
- All figures follow your plant's shift calendar and come from one calculation, so every page shows the same number
- Per plant, workshop and machine, with the worst repeat offenders
- Monthly maintenance report, CSV and Excel exports, print and PDF

### Production Performance

- Plan each line per shift, product by product and hour by hour
- **Hour board** to log good parts, scrap, rework, changeovers and downtime with reasons
- **Live board** with output against plan, pace and OEE for every open line
- Shift handover, shift reports and plan-against-actual trends

<img src=".github/readme/hour-board.webp" alt="Hour board with output against plan" width="900">

### Process Parameters

- Quality checklists per product and line; every reading is checked against its limits **as it is typed**
- WCC itself judges each record **PASS** or **FAIL**
- A value out of limits goes to an engineer for approval while the run goes on
- Signatures, photos and record numbers that never repeat
- Export to CSV and Excel, save as PDF, print to a network printer

<img src=".github/readme/checklists.webp" alt="Registered checklists with pass and fail" width="900">

### People & Competence

- Granular **RBAC: 83 permissions, editable roles**, and exceptions for a single person
- **Skills & certification tracking**: levels from 0 (not trained) to 4 (trainer), validated by a supervisor
- Skills matrix and coverage: see at once which skill only one person has
- Training documents with photos, read and signed by each person
- Responsibilities per workshop, line and machine; time-off requests and shift schedule

<img src=".github/readme/skills.webp" alt="Skills matrix" width="900">

### And for everyone

- **Boards**: shared lists of points for a workshop, a line or a project, with owners, due dates and comments
- **Notifications** in each reader's own language. You decide who hears each of 34 events
- **Manual for every role**, one click from the sign-in page
- **Backup and restore** from the browser, or by your server's scheduler

---

## Android Companion

The companion app is built for the shop floor:

- Keeps working offline: tickets, work orders, hours and checklists are saved on the phone
- Fast QR / barcode scanning
- Quick actions after scanning an asset
- Syncs when connection is available, and shows what was sent, what waits and what was refused
- **Four modules**: Maintenance, Production, Process and People
- **My Shift**: your tickets and work orders on one screen
- Photos as evidence, straight from the camera
- **Pair by QR code**: the phone keeps no password, and a lost phone is revoked in seconds
- App lock with fingerprint, face or PIN
- The same 34 languages as the web app

<img src=".github/readme/phone.webp" alt="WCC Companion: my shift, a ticket, a work order, hourly production and a checklist" width="900">

Pairing, starting a production block and asking for an approval need the network; the rest waits for it.

**Android 7.0 or newer.** The ready-to-install app is `WCC_OB1.5_COMP_APP.zip` on the
[release page](../../releases/latest). Its source is in
[`COMPANION_APP_APK+PROJECT`](<COMPANION_APP_APK+PROJECT>) and in `WCC_OB1.5_COMP_APP_PROJECT.zip`.

> **Phones with the OB1.0 app:** send unsent work first, then uninstall it before you install the new one. The new app is
> signed with another key.

---

## Quick Start

Everything is on the [release page](../../releases/latest):

| File | For |
|---|---|
| `WCC_OB1.5.zip` | WCC for your own web server, such as XAMPP |
| `WCC_1.5_DKR_IMG.zip` | WCC for Docker on Linux or Windows, everything included |
| `WCC_OB1.5_COMP_APP.zip` | The Android app, ready to install |
| `WCC_OB1.5_COMP_APP_PROJECT.zip` | The Android app's source, for Android Studio |
| `SHA256SUMS.txt` | Checksums, to check your downloads |

### Option A — your own web server, such as XAMPP

1. Download `WCC_OB1.5.zip` and copy its contents into your web folder (on XAMPP: `C:\xampp\htdocs`)
2. Create an empty database with an account of its own, and tell WCC how to reach it
3. Open `https://<your server>/` — the **setup wizard** checks the server, creates the tables and makes your administrator
4. Add your first workshop, line and people

### Option B — Docker, Linux or Windows

1. Download `WCC_1.5_DKR_IMG.zip` and unpack it into a folder that stays
2. Start it there:

   ```bash
   sudo sh start.sh                                            # Linux
   powershell -ExecutionPolicy Bypass -File .\start.ps1        # Windows
   ```

3. Open one of the addresses it lists — the setup wizard does the rest

There is **no default account and no default password**: you choose your own in the wizard.

**Requirements:**

| | Your own web server | Docker |
|---|---|---|
| Software | Apache 2.4 with `mod_rewrite` and `mod_headers`, PHP 8.4 or 8.2, MariaDB 10.4 or newer (not MySQL) | Docker Engine with compose, or Docker Desktop |
| Computer | Windows or Linux | 64-bit Intel or AMD, 5 GB free disk |
| Network | HTTPS inside the plant; no internet | No internet after the download |

Detailed installation instructions: **[INSTALL.md](INSTALL.md)**, then
[docs/GETTING_STARTED.md](docs/GETTING_STARTED.md) for a web server, [docs/DOCKER.md](docs/DOCKER.md) for Docker,
[docs/LOCAL_HTTPS_SETUP.md](docs/LOCAL_HTTPS_SETUP.md) for a trusted certificate and [docs/BACKUP.md](docs/BACKUP.md) for backups.

**How many people can work at once?** We measured 500: signed in within half a minute, with 30,000 tickets in the database,
every page loaded and 95 of 100 came within 0.15 seconds. The **Server capacity** page works out the right settings for your
number of people.

**Coming from OB1.0?** OB1.5.0 is a new installation. It does not convert an OB1.0 database.

---

## Security and privacy

- Nothing leaves your plant. The only outgoing connections are ones you set up yourself, such as a webhook or a printer
- Every change is checked on the server for the right permission, and logged
- Optional **picture passcode** as a second step at sign-in, idle lockout and limits on wrong passwords
- Each installation makes its **own encryption key**, kept outside the web folder
- Uploaded files are never run or served directly; they open only for people allowed to see them
- Strict content security policy on every page; all scripts, styles and fonts come from your own server

---

## AI Agent Support

WCC is designed so AI agents can understand and work with it.

- `AGENTS.md` — where every agent starts: what WCC is, how it is built, what must never be touched
- `ai_agent.ini` — agent initialization
- `_ai_ctxt/` — full structured documentation of the system: overview, data model, key flows, conventions, REST API
- `docs/dev/` — the developer guide
- [`docs/MERGE_GUIDE.md`](docs/MERGE_GUIDE.md) — how to merge a newer version with your own changes

You can run your own agents using your own API keys. WCC itself contains no AI.

**WCC is a base. Change it to what your plant needs.** An AI agent beside you is strongly recommended, but not required.
There is no updater: a newer version is merged on your own computer, by you or by your agent.

> Most AI agents send what they read to their maker. Give them the program files and an empty database, never your data,
> keys or passwords.

---

## REST API and integrations

- Tickets, work orders, machines, toolings, lines, stock, vendors, purchasing, people and statistics over `/api/v1/`
- Production Performance and Process Parameters have APIs of their own, each described by an `openapi.json`
- **Agent accounts** with their own key and only the permissions you give them
- **Webhooks** for production and process events

Start with [`_ai_ctxt/REST_API.md`](_ai_ctxt/REST_API.md); the full reference is [`api/REST.md`](api/REST.md).

---

## Languages

English, German, French, Spanish, Italian, Portuguese, Brazilian Portuguese, Dutch, Polish, Russian, Turkish, Arabic, Urdu,
Hindi, Bengali, Marathi, Gujarati, Punjabi, Tamil, Telugu, Kannada, Malayalam, Chinese (Simplified), Japanese, Thai,
Vietnamese, Indonesian, Malay, Filipino, Swahili, Hausa, Yoruba, Igbo and Amharic.

Each person picks their own. Native speakers have not read the translations yet, so corrections are welcome.

---

## License

**Apache License 2.0 + Commons Clause**

You may:
- Use it freely
- Modify it
- Run it commercially in your own plant

You may **not**:
- Sell the software
- Offer it as a paid hosted service

See the [LICENSE](LICENSE) file for full details.

---

## Support the Project

WCC is free and will stay free.  

If it helped you out and you want to say thanks, you can buy me a coffee here:


→ [Buy me a coffee on Ko-fi](https://ko-fi.com/cszd)  


→ [Buy me a coffee on Revolut](https://revolut.me/cszd)

---

**Status:** Open Beta (OB1.5.0 "Obsidian Vault"), provided as is — keep backups.  
Made by David Zoltan Csiki

<sub>All names and figures in the pictures are made up.</sub>
