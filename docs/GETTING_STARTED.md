# Installing WCC on a new site

WCC (Workshop Control Center) runs on one server in your plant. You copy the files, give WCC a database, and a
setup wizard in the browser does the rest. Each site has its own installation and its own database. Nothing needs
the internet.

There is a second way: with Docker, the web server, PHP and the database come ready to run, on Linux or Windows. See
[DOCKER.md](DOCKER.md). This guide is for a server you set up yourself, such as XAMPP.

This guide covers the server. Everything you do inside WCC is in the in-app manual: open it from the sign-in page,
or from **About WCC** (click the WCC name at the top of the menu). Its **Administrator** chapter continues where this
guide ends.

## 1. What the server needs

| Part | What WCC needs |
|---|---|
| Web server | Apache 2.4 with `mod_rewrite` and `mod_headers`, and `AllowOverride All` for WCC's folder. WCC's security rules are `.htaccess` files: without `AllowOverride All`, none of them apply. Nginx does not read them. |
| Site address | WCC must be the root of its own site (`https://<server>/`), not a subfolder: its pages link to addresses that start with `/`. |
| PHP | PHP 8.4 or 8.2, the two versions WCC is tested on. It needs at least 8.1. Extensions: `pdo_mysql`, `json`, `mbstring`, `openssl`, `fileinfo` and `curl`. In `php.ini`: `display_errors=Off` and `log_errors=On`. |
| Database | MariaDB 10.4 or newer. WCC is tested on MariaDB 10.11 and 10.4, and its upgrade steps use MariaDB's SQL. MySQL is not supported. |
| Database tools | MariaDB's `mysqldump` and `mysql` on the server, for backups and restores; newer MariaDB may name them only `mariadb-dump` and `mariadb`. WCC finds them through the database server. If it cannot, set `WCC_MYSQL_BIN` to the folder that holds them. |
| HTTPS | WCC sends every `http://` address to `https://`, so the web server must answer on HTTPS before you open the site. See `LOCAL_HTTPS_SETUP.md`. |
| Time zone | WCC writes some times from PHP and some from the database. Set `date.timezone` in `php.ini` to the time zone the database server uses. The wizard's first step checks that the two clocks agree. |
| Chrome, Edge or Chromium | Optional. The server uses it to save finished checklists as PDF and to send them to network printers; it is found by itself. Without it, people print with their browser. On Linux the web server's account must be able to start it. |

XAMPP on Windows provides Apache, PHP, MariaDB and the database tools.

## 2. Put the files in place

1. Copy the contents of the package folder into the web folder of the site (on XAMPP: `C:\xampp\htdocs`).
2. Let the web server's account write to these folders: `uploads` and every folder inside it, `_doc`, `backups`,
   `reports` and `ppr-exports`.
3. Let it also create a folder one level above the web folder (on XAMPP: `C:\xampp`), or create `.wcc_config` there
   yourself, writable by the web server. WCC keeps its install key in it (section 5).

## 3. Create the database and its account

WCC connects with an account of its own, with a password, that owns WCC's database and nothing else. Never use
`root`. As a database administrator, for example:

```sql
CREATE DATABASE workshop_db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'wcc'@'localhost' IDENTIFIED BY '<password>';
GRANT ALL PRIVILEGES ON workshop_db.* TO 'wcc'@'localhost';
```

Any names will do. Then tell WCC how to connect, with five environment variables:

| Variable | Used when it is not set |
|---|---|
| `WCC_DB_HOST` | `localhost` (on Windows `127.0.0.1`) |
| `WCC_DB_PORT` | `3306` |
| `WCC_DB_NAME` | `workshop_db` |
| `WCC_DB_USER` | `root` |
| `WCC_DB_PASS` | no password |

Set them in two places:

- **For the web server:** in Apache's own configuration (`httpd.conf`, or the site's virtual host), one line each,
  for example `SetEnv WCC_DB_USER wcc`. Then restart Apache. Do not put them in WCC's `.htaccess`, and do not edit
  `inc/db.php`: a newer version brings its own copy of both files.
- **For WCC's commands and the scheduled task** (sections 8 to 10): they do not read Apache's configuration. On
  Windows, set the variables as system environment variables and restart the computer. On Linux, set them in the
  crontab entry or in the shell that runs the command. Without them, a command uses the defaults above.

## 4. Open the site and run the setup wizard

Open `https://<server>/` in a browser. A site that is not set up yet opens the setup wizard at `/install/`.

If you get an error page instead, the usual cause is that WCC cannot reach the database. Check the five variables,
that the database exists and that the account can sign in to it. The PHP error log gives the reason on a line that
starts with `[WCC DB] Connection failed`.

The wizard has eight steps. Every step except the administrator can be skipped and done later.

1. **Environment** checks the server: PHP and its extensions, the database, that PHP and the database keep the same
   time, that `.htaccess` is obeyed, HTTPS, the
   writable folders, the database account, phpMyAdmin and PHP's error output. Fix every line marked **fix** or
   **risk** before the plant uses the site. On XAMPP, phpMyAdmin normally answers only on the server itself; the
   wizard still reports it, because it checks from the server. Make sure no other machine can reach it.
2. **Database** creates the tables (`schema.sql`) and loads the starting configuration (`seed.sql`): role presets,
   numbering rules, departments and maintenance levels. Neither file holds an account or any data.
3. **Administrator** creates your own account. Nothing ships with a default password. The username takes 3 to 50
   letters, digits, `_`, `.` or `-`; the password needs at least 8 characters. Write it down somewhere safe.
4. **Your site** names the plant and adds the first workshop and production line. **System Settings** can change the
   name later.
5. **How you work** sets how many people a ticket passes through before it is history, and whether signing in asks
   for a picture passcode as well as a password. Both can be changed later.
6. **Equipment** and 7. **Toolings** import your lists from a spreadsheet (a template is offered), or you add them
   later in WCC.
8. **Done** shows where the install key and its copy are, the first backup, and how the server should be sized: a script for
   an administrator to read and run. **Backup & Data → Server capacity** works it out again later, for any number
   of people.

   The numbers are measured: 500 people who signed in within half a minute, then worked, with 30,000 tickets in the
   database. With the script's settings nobody was turned away and 95 of 100 pages came within 0.2 seconds. Apache
   needs up to 3 GB of memory for that. With the settings XAMPP comes with, most of them could not get in. If more
   people than that arrive at the very same moment, some see "connection refused" for a few seconds and get in on the next try.

   One more setting helps, and is yours to make: PHP's OPcache, which XAMPP leaves off. In `php.ini`, remove the `;`
   in front of `zend_extension=opcache` and `opcache.enable=1`, then restart Apache. Pages took a third less processor time.

As soon as the administrator exists, the wizard closes: `/install/` answers 403 while the site has an
administrator. The browser that created the administrator may finish the remaining steps for 30 minutes.

## 5. The install key

WCC encrypts picture passcodes and API keys with a key that belongs to this installation only. WCC makes it during
setup, or at the latest the first time it needs it. It keeps the key in a folder named `.wcc_config` one level
above the web folder (on XAMPP: `C:\xampp\.wcc_config`). If WCC cannot create that folder, it uses `.wcc_config`
inside the web folder instead. The web server refuses to serve it there, but outside is safer: move it one level up
when you can. `WCC_CONFIG_DIR` names another folder for it.

- The key is never part of a package, and copying a new version over the old one does not touch it.
- **Back it up on its own**, where your database backups are not: another machine, or a safe. A stolen database
  backup is unreadable without the key; with the key beside it, that protection is gone.
- The setup wizard leaves a copy of the key for you to take away (section 7).
- If the key is lost, the rest of the data is fine, but every picture passcode must be set up again and every API
  key issued again.
- Never print, paste or e-mail the key. **Admin Panel → Backup & Data → Installation key** shows where it is.

## 6. HTTPS

Passwords and the sign-in cookie must travel encrypted. Browsers warn about XAMPP's own certificate: it names only
`localhost` and it expired years ago. Before the plant uses the site, follow `LOCAL_HTTPS_SETUP.md`. It issues a
certificate for every address of the server and makes every PC and phone trust it.

Apache refuses some addresses before it reads WCC's rules, one with a colon in it for example, and sends its own short
403 page. WCC's `.htaccess` files cannot add security headers to that page. It holds no script and no data, so the risk
is very low, but a security scan reports it. To close it, add these three lines to Apache's own configuration
(`httpd.conf`) and restart Apache:

```apache
Header always set X-Content-Type-Options "nosniff"
Header always set Strict-Transport-Security "max-age=15552000" "expr=%{HTTPS} == 'on'"
Header always set Content-Security-Policy "default-src 'none'; frame-ancestors 'none'; form-action 'none'; base-uri 'none'" "expr=%{REQUEST_FILENAME} !~ /\.php$/"
```

Keep the last condition as it is: WCC's pages send their own policy, and a second one would stop them working.

## 7. The first backup

When the administrator is created, WCC takes a first backup by itself, in the `backups` folder:
`wcc_install_baseline_<date>_<time>.sql`, with a README beside it. It also leaves a copy of the install key,
`wcc_install_baseline_<date>_<time>_KEY.php`, beside the `.wcc_config` folder (on XAMPP: in `C:\xampp`): outside the
web folder and outside `backups`. If the web server cannot write to the folder that holds `.wcc_config`, the copy is
inside `.wcc_config`. If `.wcc_config` itself is inside the web folder, no copy is made. The **Done** page says which.

1. Copy the `_KEY.php` file off the server, to another machine or a safe, not with the database backups. If no copy
   was made, copy `app_key.php` from `.wcc_config` instead.
2. Copy the `.sql` file off the server.
3. If the **Done** page says the backup could not be taken, open **Admin Panel → Backup & Data** and take one
   there. If that fails too, it says why: usually that `mysqldump` was not found (set `WCC_MYSQL_BIN`).

From then on, follow `BACKUP.md`.

## 8. The daily PM task

This is the only task a site must schedule. A preventive maintenance schedule makes its first work order when it
is saved. Every later one comes from this task: without it, no more PM work orders appear.

Run it once a day, away from midnight (it decides what "today" is when it starts). Use full paths.

Windows (Task Scheduler), on XAMPP:

```
schtasks /Create /SC DAILY /ST 05:30 /TN "WCC PM work orders" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\scripts\pm_run.php"
```

Linux (cron):

```
30 5 * * *  php /path/to/wcc/scripts/pm_run.php
```

- The task needs the `WCC_DB_*` variables (section 3).
- It is safe to run more often, or by hand: only one run works at a time, and a schedule that still has open work
  is skipped. With `--dry-run` it only reports what it would make.
- The **PM Calendar** shows when it last ran, and warns when it has not run for a day and a half. Its
  **Generate due PM work orders** button does the same work by hand.

Five more scripts may be scheduled. Nothing depends on them; they make things happen on time when nobody has the
page open. Each is safe to run again and again.

| Script | Suggested | What it does |
|---|---|---|
| `scripts/inventory_checks_expire.php` | every 15 minutes | Marks inventory checks whose time is up as expired, and tells the people who should have finished them. Otherwise this happens when someone next opens the checks. |
| `scripts/ppcl_override_queue_tick.php` | every 5 minutes | Expires requests to approve an out-of-limit checklist value when their shift ends, and escalates those nobody answered for 30 minutes. Otherwise this happens when someone next opens the approvals. |
| `scripts/pcm_rebuild_ladder.php` | nightly | Re-counts everyone's proficiency ladder, so its "last 12 months" figures stay current. The same as **Rebuild now** on the ladder page. |
| `scripts/pto_monthly.php` | daily, after midnight | Adds the monthly leave days that are due, when a site switched that on (**Time-off requests**, **Monthly leave days**). Otherwise this happens at the first signed-in request of the day. |
| `scripts/ppcl_nightly_export.php` | nightly | Writes the checklists finished the day before as Excel files into a folder. It does nothing until it is switched on in Process Parameters, **Module settings**, which also shows the exact command. |
| `scripts/backup_run.php` | daily | Takes a rotating snapshot, the same as **Take a rotating snapshot now**. See `BACKUP.md`, **Daily backups**. |

## 9. Installing from a terminal instead

On a server without a browser, with the `WCC_DB_*` variables set:

```
mysql -u <user> -p <database> < schema.sql
mysql -u <user> -p <database> < seed.sql
php migrations/create_admin.php <username>
```

`create_admin.php` asks for the password twice and does not show it. It refuses if the database already has an
administrator. Like the wizard, it marks the site as set up and takes the first backup. Then sign in at
`https://<server>/login.php`, and add workshops, lines and equipment in the **Admin Panel**. A site set up this way
is named "Workshop Control Center" until **System Settings** changes it.

Do not run the migrations on a fresh install: `schema.sql` already contains them.

Run WCC's commands as the account the web server runs as, or as an administrator: they must find the same install
key as the web server.

## 10. Changing WCC, and taking a newer version

**WCC is a base.** Change its pages, rules and texts to what your plant needs. An AI agent beside you is strongly recommended,
but not required: `AGENTS.md` in the program folder is written for it, and for a developer. `php scripts/changed_files.php`
lists what your site has changed.

An agent is not part of WCC, and WCC never contacts one. But most agents send what they read to their maker. Give it a copy of
the program files and an empty database; never your data, a backup, the install key or a password.

Two habits make later work easy: write down each change and its reason in a file `SITE_CHANGES.md` in the program folder, and
keep the package you installed from.

**There is no updater.** Somebody brings the newer package to the server, and you decide whether and when to take it.

- **OB1.5.0 is a new installation.** It does not convert a site that runs OB1.0. Install it as described above, and carry over
  what you need.
- **Your site changed WCC:** copying a package over it would destroy your changes. They are merged on a copy first. Follow
  `MERGE_GUIDE.md`; it is written for the agent or developer who does it, and says what you decide.
- **Your site changed nothing** (`changed_files.php` lists no file):
  1. In **Admin Panel → Backup & Data**, take a full backup. Copy it off the server, with the `uploads` and `_doc` folders and
     the install key.
  2. Copy the new package over the old folder. Do not delete the old folder first: `uploads`, `_doc`, `backups`, `reports` and
     `ppr-exports` hold your plant's own files, and the install key may be in there too.
  3. On the server, `php migrations/migrate.php --dry` lists what will change in the database, and
     `php migrations/migrate.php --apply` does it. If a step fails, the run stops and prints what failed and what was already
     applied. Keep that output and get help before you go on: the backup from step 1 and the previous package take you back.
  4. Sign in and check the version in **About WCC**.

The database connection and the install key are outside WCC's files, so new files touch neither.

**A site installed from the first package of this version** may see every change listed as pending. Then `--dry`
and `--apply` refuse, and say why. After a backup, run once:

```
php migrations/migrate.php --adopt
php migrations/migrate.php --apply
```

`--adopt` recognises what the database already holds and records it. It refuses a database it does not recognise
exactly, and lists the differences.

**Moving to a newer database server as well?** Bring WCC up to date first, on the server you have, and move the database
afterwards. A dump from a package of October 2026 or older holds three rules that a newer MariaDB refuses, and it will
not load there; the upgrade removes them.

## 11. Next

In the in-app manual, Part 2, chapter 2.6 **Administrator** (`/docs.php#role-admin`):

- **The first run** (`/docs.php#adm-first`)
- **Backups and data** (`/docs.php#adm-data`)
- **Changing WCC, and newer versions** (`/docs.php#adm-upgrade`)
- **Security checklist** (`/docs.php#adm-checklist`): check it again after every change to the server.
