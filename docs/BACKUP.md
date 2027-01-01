# Backup and restore

All of WCC lives in one database: maintenance, Production Performance, Process Parameters and People & Competence.
One backup holds all of it. Two things are not in it and need their own copy: the files people upload, and the
install key.

Backups are made on **Admin Panel → Backup & Data** (in the **System** group). It needs the permission
**Admin Panel & System Settings**. Every backup, restore and flush is written to the audit log.

## Taking a backup

| Button | What it does |
|---|---|
| **Download full backup** | Saves a full backup on your computer. A copy also stays in the server's `backups` folder. |
| **Save snapshot to server** | Saves a full backup in the server's `backups` folder. |
| **Take a rotating snapshot now** | Saves a full backup that WCC rotates. After each one, only the newest are kept: set how many in **Keep last N rotating snapshots** (1 to 365, normally 30) and press **Save retention**. Other backups are never deleted. |

Each backup is a complete copy of the database in one file: tables, data, procedures and events. It is named
`wcc_backup_<date>_<time>.sql`; rotating snapshots end in `_auto.sql`. The `backups` folder cannot be downloaded
from the web. A backup holds every account's password hash: keep a downloaded file as safe as the server itself.

Nothing takes a backup on a schedule until you set one up: see **Daily backups**. Take one before any big change, such
as new program files, a flush or a large import.

## What a backup does not hold

| What | Where it is | What to do |
|---|---|---|
| Photos from phones and work orders, certificate evidence, work-instruction photos, invoices, checklist and production attachments | the `uploads` folder | Copy the whole folder with every backup. The database holds only their names. |
| Equipment and tooling documents | the `_doc` folder | Copy it too. |
| Saved reports | the `reports` and `ppr-exports` folders | Copy them if you want to keep the saved files. |
| The install key | `.wcc_config`, one level above the web folder | Keep a copy, **apart** from the backups. |

## The install key

The key encrypts picture passcodes and API keys. Keep a copy of it where your database backups are not: another
machine, or a safe. Kept together, the key unlocks what it protects. **Installation key**, on the same page, shows
where the key is. Never print, paste or e-mail it.

A backup restored without its key loses only what the key encrypted: every picture passcode must be set up again,
and every API key issued again. All other data is fine.

The setup wizard leaves a copy of the key beside the `.wcc_config` folder, outside the web folder and outside `backups`
(`wcc_install_baseline_..._KEY.php`). Its last page says where. Copy that file off the server. A site installed from an
earlier package may have the file in `backups`: move it out, so that a copy of the backups does not carry the key with
it.

## Copy backups off the server

A backup that stays on the server is lost with the server. Copy regularly to another machine:

- the newest `.sql` files from `backups`, without any `_KEY.php` file;
- the `uploads` and `_doc` folders;
- and, on its own, the install key.

## Daily backups

`scripts/backup_run.php` takes a rotating snapshot: the same file, the same rotation, the same record on **Backup & Data**
and the same line in the audit log as **Take a rotating snapshot now**. If your plant needs a backup every day, have the
server's scheduler run it. Use full paths.

Windows (Task Scheduler), on XAMPP:

```
schtasks /Create /SC DAILY /ST 04:30 /TN "WCC rotating snapshot" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\scripts\backup_run.php"
```

Linux (cron):

```
30 4 * * *  php /path/to/wcc/scripts/backup_run.php
```

- The task needs the `WCC_DB_*` variables (`GETTING_STARTED.md`, section 3). Run it as the account the web server runs
  as, or as an administrator.
- It keeps as many snapshots as **Keep last N rotating snapshots** says. Other backups are never deleted.
- If it fails, it says why and ends with exit code 1, and **Backup & Data** shows the error under **Rotating snapshots**.
- Copy the result off the server, as above.

## Restore

**Restore** replaces all current data with the data in a backup.

1. Under **Restore**, upload a `.sql` backup, or choose one that is saved on the server. A large backup may be
   bigger than the server lets a browser upload: put it in the `backups` folder and choose it from the list.
2. Type `RESTORE`, press **Restore now** and confirm.

Before it restores, WCC saves a safety snapshot of the current data (`..._pre_restore.sql`). The message after the
restore names it. If the snapshot cannot be saved, nothing is restored and the page says why.

A backup belongs to the WCC version that made it. If you restore a backup taken before an upgrade, run
`php migrations/migrate.php --apply` on the server afterwards, or put the old version's files back as well.

Try a restore on another machine before you need one. It is the only proof that a backup is complete.

## Restoring onto a new server

1. Install WCC on the new server: `GETTING_STARTED.md`, sections 1 to 3 and 6. Do not open the site yet.
2. Put the install key back: the key file becomes `app_key.php` in `.wcc_config`, one level above the web folder.
3. Load the backup with the database client: `mysql -u <user> -p <database> < <backup>.sql`.
4. Copy back the `uploads` and `_doc` folders.
5. Open the site and sign in with your usual account. Schedule the daily PM task again
   (`GETTING_STARTED.md`, section 8).

Do steps 2 and 3 before anyone opens the site. On an empty database the site opens the setup wizard, which makes a
new key.

## Flush: emptying tables

**Flush tables**, on the same page, empties the tables you tick. Type `FLUSH` and press **Flush selected**. A safety
snapshot (`..._pre_flush.sql`) is saved first, the same way as for a restore.

**Factory Reset**, on the same page, empties whole groups instead, after the same snapshot. Tick the groups, type
`FLUSH` and press **Factory Reset**.

| Group | When the page opens |
|---|---|
| Tickets and work orders, with their actions, comments, attachment records and drafts | ticked |
| Purchase orders and the stock ledger, with order lines, documents, status history and the budget ledger | ticked |
| Time off and shift schedules | ticked |
| Boards | ticked |
| Notifications and counters | ticked |
| PM schedules | not ticked |
| Departments and their budgets | not ticked |
| The audit log | not ticked |

- Ticking departments also empties the purchase orders, which point at them. That tick then cannot be taken off.
- When departments are kept, what they consumed goes back to 0. Their budgets stay.
- The audit log is one log for all four modules. A reset always writes its own line in it afterwards, even when the
  log itself was emptied. The old log is then only in the safety snapshot.
- A reset never touches machines, toolings, parts, lines, vendors, accounts, roles, settings or People & Competence
  data. Stock levels and time-off balances stay, and uploaded files stay in `uploads`.

Production Performance and Process Parameters data are emptied on each module's own data page instead. If a flush
removes every administrator, the setup wizard opens again so that a new one can be made.

More in the in-app manual: Part 2, **Administrator → Backups and data** (`/docs.php#adm-data`), and Part 3,
**Troubleshooting → Backups and restore** (`/docs.php#tr-backup`).
