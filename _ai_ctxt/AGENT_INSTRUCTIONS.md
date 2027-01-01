# Working on a site's WCC

Read `AGENTS.md` first. This file says how to carry a change from the request to the running site.

## Whose copy is it?

| You are working on | Then |
|---|---|
| a **running site** | Read only, and only what the person agreed to. Make a working copy (below) and change that. |
| a **working copy** | Change freely. Its database is not the site's database. Check that before the first write. |
| a **newer package to merge** | Follow `docs/MERGE_GUIDE.md`. |

"Which database is this?" has one answer: the five variables `WCC_DB_HOST`, `WCC_DB_PORT`, `WCC_DB_NAME`, `WCC_DB_USER`
and `WCC_DB_PASS`. Apache gets them from `SetEnv` lines, the command line from the environment. **They can differ**: a
command run without them uses `localhost` and `workshop_db`, which may be the running site. Set the first four yourself in
every shell and let the person set the password.

## A working copy

1. Copy the program folder without `backups/`, `uploads/`, `_doc/`, `reports/` and `ppr-exports/`; create those folders
   empty, each with the `.htaccess` it has in the package.
2. Give it a database of its own. An empty one is enough for most work: create it, import `schema.sql` and `seed.sql`,
   then run `php migrations/migrate.php --apply`, which adds the site's own migrations. It holds no plant data.
3. Give it its own key folder: set `WCC_CONFIG_DIR` to an empty folder outside the web folder. WCC makes a new key there.
   Never copy the site's key.
4. Serve it as the root of its own address over HTTPS (another port or another machine), with the `WCC_DB_*` and
   `WCC_CONFIG_DIR` variables of the copy. WCC does not work in a subfolder.
5. Open it. The setup wizard makes the first administrator. The person types the password.

## Making a change

1. Look before you write. Find the page (its address is its file), then the rule it calls in `inc/`
   (`RULES_INDEX.md`). Change the rule where it lives, and every page, the REST API and the phone app follow.
2. See what the site already changed: `php scripts/changed_files.php`. Do not undo a site's change by accident.
3. Keep the change small and easy to find again: `CONVENTIONS.md`, "Change WCC so that merging stays easy".
4. Think of every door to the same action. A ticket can be reported from a page, from the one-pass form, over REST and
   from the phone app. A rule put into one page is not a rule.
5. Do not change what `api/companion/` and the JSON files in `api/` accept or answer, unless the person knows that the
   phone app depends on it. New optional fields are safe; renamed or missing ones are not.

## Checking a change

The maintainer's test suites are not in the package. What every site has:

| Check | How |
|---|---|
| no syntax error | `php -l <file>` for every PHP file you touched |
| the page works | open it signed in, on a wide screen and at phone width, and use what you changed |
| no hidden error | PHP's error log has no new line with `[WCC` in it |
| no blocked script | the browser's console shows no Content-Security-Policy message |
| access holds | try it as someone who must not: the page and the direct request both answer 403 |
| nothing else changed | `php scripts/changed_files.php` lists only what you meant to change |
| the database is current | `php migrations/migrate.php` shows nothing pending |
| the briefing is current | `php _ai_ctxt/generate-context.php --check` |

A check that cannot fail proves nothing. Break the thing on purpose once and see the check notice it.

## Handing it over

Tell the person, in plain words: what changed and why, which files, what you checked and how, what you did **not** check,
and how to go back. Then add the same to `SITE_CHANGES.md`.

Putting it on the running site is the person's decision, every time. It means: a fresh backup, the files, the migrations,
a look at the pages. Say how long people cannot work, and have the way back ready before you start.
