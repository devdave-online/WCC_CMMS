# How WCC code is written

The long versions are in `docs/dev/`. This is what you need to write a first correct change.

## A page

```php
<?php
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
include __DIR__ . '/../auth.php';            // signed in, or sent to the sign-in page
require_perm('view_equipment');              // before anything is printed
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') { // a change: token first, then the permission to change
    require_once __DIR__ . '/../inc/csrf.php';
    wcc_csrf_require($_POST['csrf'] ?? null);
    require_perm('manage_equipment');
    // ... call the rule in inc/, then redirect
}

$page_title = __('mypage.title');
include __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main><h1><?= __e('mypage.title') ?></h1></main>
```

Before you write one, open a small page of the same folder and follow it: shell, buttons, tables and messages have
classes and helpers already (`docs/dev/design-system.md`).

## Markup

| Instead of | Write |
|---|---|
| `onclick="save()"` | `data-cn` with `data-on-click`, or a listener in a script with the nonce |
| `style="width:40%"` | a class, or `data-cn` with `data-css` |
| `<script>` | `<script nonce="<?= WCC_CN ?>">` |
| `<?= $name ?>` | `<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>` |
| a PHP value inside a script | `wcc_js($value)` for a string, `__js('key')` for a text |
| `/css/x.css?v=3` | `wcc_asset('/css/x.css')` |
| `el.innerHTML = value` | `el.textContent = value`, or escape the value first |

## Data

- One connection: `get_wcc_db_connection()`. Every value goes in as a bound parameter. A name that cannot be bound
  (a column to sort by) comes from a fixed list.
- **The database does not run in strict mode.** An unknown `ENUM` value is stored as `''` and a text that is too long is
  cut, both without an error. Check values before you write them, and give a new status column a `CHECK`.
- Several writes that belong together are one transaction. Bells and webhooks go out after the commit.
- A change worth asking about later writes one line with `wcc_audit_log()` (`inc/audit.php`).

## Texts

Add the English text to `lang/en.json` and read it with `__('key')` (plain) or `__e('key')` (escaped for HTML). A key
that a language does not have shows in English, so a site can work with its own texts in English or add only the languages
it uses. Placeholders such as `:name` stay as they are in every language. See `docs/dev/i18n.md`.

## The database

A change is a new file `migrations/<number>_<what>.sql`, applied with `php migrations/migrate.php --apply`. It is run
statement by statement and cannot be rolled back, so take a backup first and write it so that it can run twice
(`IF NOT EXISTS`, `INSERT IGNORE`). Never edit a file that has already run anywhere. See
`docs/dev/schema-and-migrations.md`.

## Change WCC so that merging stays easy

A newer package can change the same files as the site. These habits keep the overlap small:

1. **New files instead of edits.** A new page, a new file in `inc/`, a new script. Start their names with `site_`: WCC
   will never ship a file with that name.
2. **Small edits, marked.** Where a shipped file must change, change as few lines as you can and put a comment with
   `SITE:` and the reason beside them.
3. **Number site migrations from 9001**: `9001_site_<what>.sql`. WCC's own numbers never reach that far, and the runner
   refuses two files with the same number.
4. **Name what you add** with `site_`: tables, columns, settings, permission keys. Start text keys with `site.`.
5. **Never reuse** a shipped column, setting or permission for another meaning.
6. **Keep `SITE_CHANGES.md`** in the program folder: for every change the date, what, why, which files, how to check it.
   It is the first thing the next person or agent needs.
7. **Keep the package** the site was installed from, unchanged. The next merge needs it.
