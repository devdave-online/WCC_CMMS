Workshop Control Center (WCC) OB1.5.0
==============================================================================

WCC is a maintenance system for a plant: tickets, work orders and preventive
maintenance, machines and tooling, spare parts and purchasing, production
reporting, process checklists and people's skills.
It runs on your own server, one installation per site, 100% local: nothing goes
online, and nothing is fetched from the internet. In 34 languages.

WCC is a base. Change it to what your plant needs.

Start here
----------
1. Read docs/GETTING_STARTED.md. It lists what the server needs and covers the
   database, the install key, HTTPS, the first backup and the one daily task.
2. Copy this folder into the web folder, create the database, then open
   https://<your server>/ in a browser. The setup wizard does the rest.

No account ships with WCC, and there is no default password.

Changing it
-----------
An AI agent beside you is strongly recommended, but not required. Point it at
AGENTS.md, which tells it how WCC is built and what it must never touch. An
agent is not part of WCC: most send what they read to their maker, so give it
the program files and an empty database, never your data, keys or passwords.

There is no updater. A newer version is merged with your own changes, on your
own computer: docs/MERGE_GUIDE.md. Keep this package; the merge needs it.
This version is a new installation. It does not convert an OB1.0 site.

Before a plant uses it
----------------------
  - Serve it over HTTPS. Passwords cross the network in clear text otherwise.
  - Give the database its own account with a password, not root.
  - Check that /schema.sql answers 403 in a browser. If it downloads, Apache is
    ignoring .htaccess, and every security rule in this package with it.

Also in docs/
-------------
  BACKUP.md              backup and restore, and what a backup does not hold
  MERGE_GUIDE.md         merging a newer version with your own changes
  dev/README.md          the developer guide
  LOCAL_HTTPS_SETUP.md   a trusted certificate for every PC and phone
  USER_GUIDE.md          where to find the manual inside WCC
  ADMIN_GUIDE.md         the same, for administrators

The full manual is inside WCC. The sign-in page links to it.

Licence
-------
Apache License 2.0 with the Commons Clause: see LICENSE.txt.
Open beta, provided as is. Keep backups, and secure your own server.

Files: 887   Size: 64 MB
Built: 2027-01-02 03:45