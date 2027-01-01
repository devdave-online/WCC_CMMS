<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * First-run setup wizard.
 *
 *   /install/
 *
 * Available ONLY while the database has no active account holding manage_users. Step 3 creates
 * that account, which closes this page for good - see inc/install.php for why the gate is a
 * question asked of the database rather than a flag or a file to delete.
 *
 * Every step is a POST with a CSRF token. Nothing here takes a file path, a table name or a
 * redirect target from the request.
 *
 * Look and feel (David, 2026-09-19: "no sync in style", "make it snappy, not silent"):
 *   - the theme is the application's own - class `light-theme` on <html>, remembered as
 *     localStorage['wcc-theme'], set before first paint so the page never flashes the wrong one;
 *   - every action shows what it is doing while it does it, with the hub's spring easing
 *     (cubic-bezier(.34,1.56,.64,1)), because an import takes seconds and a frozen page reads
 *     as a broken page;
 *   - every step can be skipped, for an operator who wants to do that part their own way;
 *   - and the last thing it does is hand over to the sign-in page with WCC 2.1's module-change
 *     transition (David, 2026-09-19: "the top drawer has the module change animation ... make it
 *     a 3-5 second random animation"). The overlay, its class names and its keyframes are that
 *     animation - C:/WCC2.1 nav.php #wccModTransition, css/global.css .wcc-mod-*, driven by
 *     js/wcc-ui.js - so the two stay one thing in two places. There it covers a real iframe load;
 *     here nothing is left to fetch, so the log IS the moment, and every line in it is read out
 *     of this database rather than invented.
 */

require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/install.php';

$pdo = null;
$dbError = null;
try {
    $pdo = get_wcc_db_connection();
} catch (Throwable $e) {
    $dbError = __('install.index.db_unreachable');
}

/* ------------------------------------------------------------------ the gate
   Setup is open while no administrator exists. Step 3 creates one, which closes the gate - and
   the next request would then be refused before the site details could be saved. So the session
   that created the account carries a 30-minute grace to finish steps 4 and 5, and nothing else:
   creating an account and importing SQL both re-ask the database, not the session. */
const WCC_INSTALL_GRACE = 1800;
/* How many steps the wizard has. Declared here because $step is clamped before $STEPS is
   built; the two are checked against each other further down. */
const WCC_INSTALL_STEPS = 8;
$graceOpen = !empty($_SESSION['wcc_install_admin'])
    && (time() - (int)($_SESSION['wcc_install_admin_at'] ?? 0)) < WCC_INSTALL_GRACE;

/* PREVIEW: an administrator exists, but somebody deliberately set app_settings.installed to 0
   (Admin panel -> Backup & data -> "Preview first-run setup"). Show the real wizard against the
   real environment, and refuse every write - the account, the import and the site details all
   ask the database, not this flag. Nothing here can change data in preview. */
$previewMode = $pdo instanceof PDO && !wcc_install_needed($pdo) && wcc_install_flag($pdo) === '0';

if ($pdo instanceof PDO && !wcc_install_needed($pdo) && !$graceOpen && !$previewMode) {
    http_response_code(403);
    $siteName = wcc_site_name($pdo);
    ?>
    <!DOCTYPE html><html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= wcc_locale_dir() ?>"><head><meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= __e('install.index.setup_already_done') ?></title>
    <link href="/fonts/inter/inter.css" rel="stylesheet">
    <script nonce="<?= WCC_CN ?>">!function(){try{if("light"===localStorage.getItem("wcc-theme"))document.documentElement.classList.add("light-theme")}catch(e){}}();</script>
    <style nonce="<?= WCC_CN ?>">
        html{color-scheme:dark}
        html.light-theme{color-scheme:light}
        body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0c1525;color:#e2e8f0;
             font:15px/1.6 Inter,system-ui,sans-serif;padding:24px}
        html.light-theme body{background:#eef2f7;color:#0f172a}
        .card{max-width:34rem;background:#111c30;border:1px solid #1e2d47;border-radius:16px;padding:28px}
        html.light-theme .card{background:#fff;border-color:#dbe3ee}
        h1{margin:0 0 8px;font-size:1.3rem}
        a{color:#60a5fa}
        html.light-theme a{color:#1d4ed8}
    </style></head><body>
    <div class="card">
        <h1><?= __e('install.index.this_installation_is_already_set') ?></h1>
        <p><?= __e('install.index.site_has_admin', ['site' => (string)$siteName]) ?></p>
        <p><?= __('install.index.accounts_and_permissions_are_managed') ?></p>
        <p><a href="/login.php"><?= __e('install.index.go_to_sign_in_page') ?></a></p>
    </div></body></html>
    <?php
    exit;
}

/* ------------------------------------------------------------------ state */
$step   = (int)($_GET['step'] ?? 1);
$step   = ($step >= 1 && $step <= WCC_INSTALL_STEPS) ? $step : 1;
$notice = null;
$error  = null;
$importReport = null;

/* The capacity script is a GET for the same reason the templates are: it downloads a file and
   changes nothing. It is TEXT the administrator reads and runs themselves, elevated - nothing
   here applies a server setting, and a web request that could rewrite Apache's own configuration
   would be a worse problem than the one it solved. The only thing taken from the request is a
   clamped user count. */
if (($_GET['download'] ?? '') === 'capacity') {
    require_once dirname(__DIR__) . '/inc/capacity.php';
    $users = (int)($_GET['users'] ?? 500);
    $body  = wcc_capacity_script(wcc_capacity_plan($users, $pdo instanceof PDO ? $pdo : null));
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="wcc-capacity-setup.ps1"');
    header('Content-Length: ' . strlen($body));
    header('X-Content-Type-Options: nosniff');
    echo $body;
    exit;
}

/* The template is a GET: a download, no state change, nothing from the request but the kind. */
if (isset($_GET['template'])) {
    $kind = $_GET['template'] === 'toolings' ? 'toolings' : 'equipment';
    if (($_GET['format'] ?? 'xlsx') === 'csv') {
        $body = wcc_install_template_csv($kind);
        $type = 'text/csv; charset=utf-8';
        $ext  = 'csv';
    } else {
        $body = wcc_install_template_xlsx($kind);
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $ext  = 'xlsx';
    }
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="wcc-' . $kind . '-template.' . $ext . '"');
    header('Content-Length: ' . strlen($body));
    header('X-Content-Type-Options: nosniff');
    echo $body;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    wcc_csrf_require();
    $action = (string)($_POST['action'] ?? '');

    if ($previewMode && $action === 'close_preview' && $pdo instanceof PDO) {
        wcc_install_mark_done($pdo);
        header('Location: /login.php');
        exit;
    }
    if ($previewMode) {
        $error = __('install.index.preview_no_writes');
        $action = '';
    }

    if ($action === 'import' && $pdo instanceof PDO && !wcc_install_needed($pdo)) {
        /* a grace session may finish the site details, never re-import the database */
        $error = __('install.index.db_already_set_up');
        $step  = 6;
    } elseif ($action === 'import' && $pdo instanceof PDO) {
        $which = ($_POST['which'] ?? '') === 'seed' ? 'seed' : 'schema';
        $r = wcc_install_import($pdo, $which);
        if ($r['ok']) {
            $notice = $which === 'schema'
                ? __('install.index.schema_imported', ['n' => $r['statements']])
                : __('install.index.seed_imported', ['n' => $r['statements']]);
            $step = 2;
        } else {
            $error = __('install.index.import_failed', ['n' => $r['statements'], 'error' => $r['error']]);
            $step = 2;
        }
    } elseif ($action === 'create_admin' && $pdo instanceof PDO) {
        $pass = (string)($_POST['password'] ?? '');
        if ($pass !== (string)($_POST['password2'] ?? '')) {
            $error = __('install.index.passwords_differ');
            $step  = 3;
        } else {
            $r = wcc_install_create_admin($pdo, (string)($_POST['username'] ?? ''), $pass, (string)($_POST['full_name'] ?? ''));
            if ($r['ok']) {
                /* The gate has just closed behind us: this request is the last one that may
                   continue, so the remaining step is carried in the session, not re-checked. */
                $_SESSION['wcc_install_admin']    = (string)($_POST['username'] ?? '');
                $_SESSION['wcc_install_admin_at'] = time();
                $notice = __('install.index.admin_created');
                $step   = 4;
            } else {
                $error = $r['error'];
                $step  = 3;
            }
        }
    } elseif ($action === 'import_csv' && $pdo instanceof PDO) {
        $kind = ($_POST['kind'] ?? '') === 'toolings' ? 'toolings' : 'equipment';
        $step = $kind === 'toolings' ? 7 : 6;
        $file = $_FILES['sheet'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            $error = __('install.index.choose_file_first');
        } else {
            $r = wcc_install_import_csv($pdo, $kind, (string)$file['tmp_name'], (string)$file['name']);
            $importReport = $r;
            if ($r['ok']) {
                $kindText = $kind === 'toolings' ? __('install.index.kind_toolings') : __('install.index.kind_equipment');
                $notice = $r['skipped']
                    ? __('install.index.rows_imported_skipped', ['n' => $r['inserted'], 'kind' => $kindText, 'skipped' => $r['skipped']])
                    : __('install.index.rows_imported', ['n' => $r['inserted'], 'kind' => $kindText]);
            } else {
                $error = __('install.index.nothing_imported');
            }
        }
    } elseif ($action === 'workflow' && $pdo instanceof PDO) {
        $r = wcc_install_workflow($pdo, $_POST);
        if ($r['ok']) {
            $notice = __('install.index.saved_mode', ['mode' => __(WCC_TICKET_MODES[$r['mode']]['name_key'])]);
            $step   = 6;   /* on to equipment */
        } else {
            $error = (string)$r['error'];
            $step  = 5;
        }
    } elseif ($action === 'site' && $pdo instanceof PDO) {
        $made = wcc_install_site($pdo,
            (string)($_POST['site_name'] ?? ''), (string)($_POST['workshop'] ?? ''),
            (string)($_POST['location'] ?? ''), (string)($_POST['line'] ?? ''));
        if (!empty($made['error'])) {
            $error = (string)$made['error'];
            $step  = 4;
        } else {
            /* a line is only made together with its workshop (inc/install.php wcc_install_site) */
            if ($made['workshop'] && $made['line']) {
                $notice = __('install.index.saved_workshop_line');
            } elseif ($made['workshop']) {
                $notice = __('install.index.saved_workshop');
            } else {
                $notice = __('install.index.saved');
            }
            $step = 5;   /* on to how this plant works */
        }
    }
}

$env        = $pdo instanceof PDO ? wcc_install_environment($pdo) : [];
$sec        = $pdo instanceof PDO ? wcc_install_security($pdo) : [];
$secFails   = count(array_filter($sec, static fn($c) => $c['state'] === 'fail'));
$secWarns   = count(array_filter($sec, static fn($c) => $c['state'] === 'warn'));
$schemaOk   = $pdo instanceof PDO && wcc_install_schema_present($pdo);
$seedOk     = $schemaOk && wcc_install_seed_present($pdo);
$envFails   = count(array_filter($env, static fn($c) => $c['state'] === 'fail'));
$envWarns   = count(array_filter($env, static fn($c) => $c['state'] === 'warn'));
$adminName  = (string)($_SESSION['wcc_install_admin'] ?? '');
$token      = wcc_csrf_token();
$STEPS      = [1 => __('install.index.step_environment'), 2 => __('install.index.database'), 3 => __('install.index.step_administrator'),
               4 => __('install.index.step_your_site'), 5 => __('install.index.step_how_you_work'), 6 => __('common.equipment'),
               7 => __('install.index.step_toolings'), 8 => __('install.index.step_done')];
$rowCounts  = $pdo instanceof PDO && $schemaOk ? wcc_install_counts($pdo) : ['equipment' => 0, 'toolings' => 0];
$migrations = $pdo instanceof PDO && $schemaOk ? wcc_install_migration_state($pdo) : null;

/* What the hand-over to the sign-in page reads out while it plays. Every line is a fact about
   THIS installation, read a moment ago - a progress log that invents its lines is a spinner with
   extra words. Handed to the browser as data below. */
$handoverName  = $pdo instanceof PDO ? wcc_site_name($pdo) : __('app.name');
$handoverSteps = [
    __('install.index.handover_setup'),
    __('install.index.handover_schema', [
        'tables'  => $pdo instanceof PDO && $schemaOk ? wcc_install_table_count($pdo) : 0,
        'applied' => (int)($migrations['applied'] ?? 0),
        'files'   => (int)($migrations['files'] ?? 0)]),
    __('install.index.handover_configuration'),
    __('install.index.handover_catalogue', [
        'equipment' => (int)($rowCounts['equipment'] ?? 0),
        'toolings'  => (int)($rowCounts['toolings'] ?? 0)]),
    __('install.index.handover_account', ['name' => $adminName !== '' ? $adminName : __('install.index.handover_administrator')]),
    __('install.index.handover_styles'),
    __('install.index.handover_scripts'),
    __('install.index.handover_page'),
];
?>
<?php
/* The application's own head: global.css (every colour variable, the body gradient, the theme
   rules), the pre-paint theme script, wcc-ui.js (the real toggleTheme) and the same
   js/xmb-wave.js the rest of WCC loads. It opens <head> and <body> and needs no session. */
$page_title = __('install.index.first_run_setup');
require_once __DIR__ . '/../inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    /* Only what the wizard adds. Everything else is the application's. */
    body{margin-left:0;padding:28px 16px 48px}          /* no sidebar on this page */
    .wrap{max-width:54rem;margin:0 auto}

    .top{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin-bottom:6px}
    .top h1{font-size:1.55rem;margin:0;color:var(--text-primary)}
    .sub{color:var(--text-secondary);margin:2px 0 22px}
    .themebtn{flex:0 0 auto;display:inline-flex;align-items:center;gap:8px;background:var(--btn-bg);
        border:1px solid var(--btn-border);color:var(--text-primary);border-radius:999px;padding:8px 14px;
        font:inherit;font-size:.85rem;font-weight:700;cursor:pointer;
        transition:transform .25s cubic-bezier(.34,1.56,.64,1),background .3s ease}
    .themebtn:hover{transform:translateY(-1px);background:var(--btn-hover-bg)}

    /* How far into the wizard - the lockout timer's segmented bar, one segment per step. */
    .prog{margin:0 0 22px}
    .prog-head{display:flex;justify-content:space-between;align-items:baseline;gap:12px;
        font-size:.82rem;color:var(--text-secondary);margin-bottom:7px}
    .prog-head b{color:var(--text-primary);font-size:.9rem}
    .prog-track{display:flex;gap:2px;width:100%}
    .seg{flex:1;height:10px;border-radius:3px;background:var(--panel-border);position:relative;overflow:hidden}
    .seg i{position:absolute;inset:0;display:block;transform:scaleX(0);transform-origin:left;
        background:linear-gradient(90deg,var(--accent),#22d3ee);border-radius:3px;
        animation:segFill .9s cubic-bezier(.34,1.56,.64,1) forwards}
    .seg.done i{animation-delay:calc(var(--i) * .12s)}
    .seg.now i{background:linear-gradient(90deg,var(--accent),#818cf8);
        box-shadow:0 0 12px rgba(59,130,246,.55);animation-delay:calc(var(--i) * .12s)}
    @keyframes segFill{to{transform:scaleX(1)}}

    .steps{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 22px;padding:0;list-style:none}
    .steps li{padding:6px 13px;border:1px solid var(--panel-border);border-radius:999px;
        color:var(--text-secondary);font-size:.85rem;background:var(--panel-bg);
        transition:all .35s cubic-bezier(.34,1.56,.64,1)}
    .steps li.on{border-color:var(--accent);color:var(--text-primary);font-weight:700;
        transform:translateY(-2px);box-shadow:0 6px 18px rgba(59,130,246,.25)}
    .steps li.done{border-color:var(--success);color:var(--success)}

    /* Panels use the application's panel colours, with a touch of transparency so the ribbon
       stays visible behind them exactly as it does on the hub. */
    /* The application's panel, at the application's opacity. An earlier version made these
       translucent so the ribbon showed through - which is not how any other page here looks, and
       made the text sit on a moving background. */
    /* --panel-bg is a gradient with 0.7-0.9 alpha, so a panel is translucent by design. Over a
       moving ribbon that costs readability, so the app's solid --modal-bg is layered UNDER the
       same gradient: identical colours, no show-through. */
    .card{background:var(--panel-bg),var(--modal-bg);border:1px solid var(--panel-border);
        border-top:1px solid var(--panel-border-top);border-radius:var(--radius-lg);
        padding:var(--space-7);margin-bottom:16px;box-shadow:var(--shadow-2);
        animation:cardIn .5s cubic-bezier(.34,1.56,.64,1) both}
    @keyframes cardIn{from{opacity:0;transform:translateY(14px) scale(.985)}to{opacity:1;transform:none}}
    .card.delay1{animation-delay:.06s}
    .card h2{font-size:1.12rem;margin:0 0 6px;color:var(--text-primary)}
    .lede{color:var(--text-secondary);margin:0 0 16px}

    .card table{width:100%;border-collapse:collapse}
    .card td{padding:8px 0;border-top:1px solid var(--table-row-border);vertical-align:top}
    .card td:first-child{width:14rem;color:var(--text-secondary)}
    .tag{display:inline-block;min-width:3.6rem;text-align:center;border-radius:7px;padding:1px 9px;
        font-size:.76rem;font-weight:800;letter-spacing:.02em}
    .ok .tag{background:var(--success-bg);color:var(--success)}
    .warn .tag{background:var(--warning-bg);color:var(--warning)}
    .fail .tag{background:var(--danger-bg);color:var(--danger)}
    .fix{color:var(--text-secondary);font-size:.86rem}
    .fail-tag{background:var(--danger-bg);color:var(--danger);font-size:.68rem;margin-left:6px}

    .card label{display:block;margin:14px 0 4px;font-size:.85rem;color:var(--text-secondary);font-weight:600}
    .card input[type=text],.card input[type=password]{width:100%;padding:11px 13px;border-radius:11px;
        border:1px solid var(--input-border);background:var(--input-bg);color:var(--input-text);font:inherit}
    .card input:focus{outline:none;border-color:var(--accent);box-shadow:var(--focus-ring)}

    .row{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:20px}
    .card button,.btn{padding:11px 20px;border-radius:11px;border:0;background:var(--accent);color:#fff;
        font:inherit;font-weight:700;cursor:pointer;text-decoration:none;display:inline-flex;
        align-items:center;gap:9px;transition:transform .25s cubic-bezier(.34,1.56,.64,1)}
    .card button:hover:not(:disabled),.btn:hover{transform:translateY(-2px)}
    .card button:disabled{opacity:.6;cursor:progress;transform:none}
    .ghost{background:var(--btn-bg)!important;border:1px solid var(--btn-border)!important;color:var(--text-primary)!important}
    .link{background:none!important;border:0!important;color:var(--text-secondary)!important;
        text-decoration:underline;padding:11px 4px;font-weight:600}
    .link:hover{color:var(--text-primary)!important}

    .msg{padding:11px 15px;border-radius:12px;margin-bottom:16px;
        animation:cardIn .4s cubic-bezier(.34,1.56,.64,1) both}
    .msg.ok{background:var(--success-bg);color:var(--success)}
    .msg.bad{background:var(--danger-bg);color:var(--danger)}
    .msg.warn{background:var(--warning-bg);color:var(--warning)}

    /* the busy state: an action must never look like nothing happened */
    /* #busy uses the application's own .wcc-modal / .wcc-modal-content (global.css): same
       backdrop, same solid --modal-bg panel, same shadow and entry animation as every other
       modal in WCC. Only the centring differs, because this one has no header or buttons. */
    #busy{align-items:center}
    #busy .wcc-modal-content{text-align:center;min-width:17rem}
    .ringwrap{width:76px;height:76px;margin:0 auto 16px;position:relative}
    .ringwrap svg{width:76px;height:76px;transform:rotate(-90deg)}
    .ringwrap circle{fill:none;stroke-width:6;stroke-linecap:round}
    .ring-bg{stroke:var(--panel-border)}
    /* No CSS animation here on purpose: this element exists from page load, so a keyframe would
       run once at load and be finished before anyone presses anything - which is exactly how the
       ring came to appear already full. The sweep is started by JS each time the overlay opens. */
    .ring-fg{stroke:url(#ringGrad);stroke-dasharray:201;stroke-dashoffset:201;transition:none}
    .ringwrap .glyph{position:absolute;inset:0;display:grid;place-items:center;font-size:1.3rem}
    #busyText{font-weight:700;color:var(--text-primary)}
    #busySub{color:var(--text-secondary);font-size:.86rem;margin-top:4px}
    .dots::after{content:'';animation:dots 1.4s steps(4,end) infinite}
    @keyframes dots{0%{content:''}25%{content:'.'}50%{content:'..'}75%{content:'...'}}
    /* ---------------------------------------------------------------------------------
       The hand-over to the sign-in page: WCC 2.1's module-change transition, the one its top
       drawer plays when you switch suite. Markup, class names and keyframes are that animation
       (nav.php #wccModTransition + css/global.css .wcc-mod-*), so the two remain the same thing
       in two places rather than two lookalikes. Only the veil is theme-aware here, because this
       wizard has a theme switch on it and a dark cut into a light sign-in page is a flash. */
    .wcc-mod-transition{--mod-tx-accent:var(--accent,#38bdf8);
        --mod-tx-v1:rgba(2,6,23,.55);--mod-tx-v2:rgba(2,6,23,.88);--mod-tx-v3:rgba(2,6,23,.96);
        --mod-tx-log:#e2e8f0;--mod-tx-log-done:#94a3b8;--mod-tx-log-final:#fff;
        /* what the silk mixes toward: the ground's opposite, so a ribbon is visible on it */
        --mod-tx-ink:#ffffff;--mod-tx-ribbon:rgba(255,255,255,.65);--mod-tx-silk-op:1;
        position:fixed;inset:0;z-index:120000;display:flex;align-items:center;justify-content:center;
        pointer-events:none;opacity:0;visibility:hidden;
        transition:opacity .55s ease,visibility .55s ease}
    html.light-theme .wcc-mod-transition{
        --mod-tx-v1:rgba(226,232,240,.78);--mod-tx-v2:rgba(226,232,240,.94);--mod-tx-v3:rgba(241,245,249,.985);
        --mod-tx-log:#0f172a;--mod-tx-log-done:#475569;--mod-tx-log-final:#0b1220;
        --mod-tx-ink:#0b1220;--mod-tx-ribbon:rgba(15,23,42,.5);--mod-tx-silk-op:1.25}
    html.light-theme .wcc-mod-log-line.is-done{opacity:.66!important}
    .wcc-mod-transition[hidden]{display:flex!important}   /* hidden is the switch, flex is the layout */
    .wcc-mod-transition.is-visible{pointer-events:all;opacity:1;visibility:visible}
    .wcc-mod-transition.is-leaving{opacity:0;visibility:visible;pointer-events:none}
    .wcc-mod-transition-veil{position:absolute;inset:0;
        background:radial-gradient(ellipse 70% 55% at 50% 45%,
            color-mix(in srgb,var(--mod-tx-accent) 22%,var(--mod-tx-v1)) 0%,
            var(--mod-tx-v2) 55%,var(--mod-tx-v3) 100%);
        backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px)}
    .wcc-mod-transition-stage{position:relative;z-index:1;display:flex;flex-direction:column;
        align-items:center;gap:1.35rem;padding:2rem;text-align:center}
    .wcc-mod-transition-orb-wrap{position:relative;width:168px;height:168px;display:flex;
        align-items:center;justify-content:center;animation:wcc-mod-orb-spin 7.5s linear infinite}
    .wcc-mod-orb{position:relative;width:88px;height:88px;border-radius:50%;z-index:2;
        animation:wcc-mod-orb-counter 7.5s linear infinite}   /* keeps the mark upright */
    .wcc-mod-orb img{width:100%;height:100%;object-fit:contain;display:block;border-radius:50%;
        filter:drop-shadow(0 0 18px color-mix(in srgb,var(--mod-tx-accent) 55%,transparent))
               drop-shadow(0 8px 24px rgba(0,0,0,.45))}
    .wcc-mod-orb-glow{position:absolute;inset:-18%;border-radius:50%;z-index:-1;
        background:radial-gradient(circle,color-mix(in srgb,var(--mod-tx-accent) 45%,transparent) 0%,transparent 70%);
        animation:wcc-mod-glow-breathe 2.4s ease-in-out infinite}
    /* silk threads - translucent ribbons orbiting the orb */
    .wcc-mod-silk{position:absolute;inset:8%;border-radius:50%;border:1.5px solid transparent;
        pointer-events:none;opacity:calc(.85 * var(--mod-tx-silk-op))}
    .wcc-mod-silk--a{inset:4%;
        border-top-color:color-mix(in srgb,var(--mod-tx-accent) 75%,var(--mod-tx-ink));
        border-right-color:color-mix(in srgb,var(--mod-tx-accent) 25%,transparent);
        border-bottom-color:transparent;
        border-left-color:color-mix(in srgb,var(--mod-tx-ink) 40%,transparent);
        filter:blur(.3px);
        box-shadow:0 0 12px color-mix(in srgb,var(--mod-tx-accent) 35%,transparent),
                   inset 0 0 18px color-mix(in srgb,var(--mod-tx-accent) 15%,transparent);
        animation:wcc-mod-silk-a 3.2s ease-in-out infinite}
    .wcc-mod-silk--b{inset:14%;border-top-color:transparent;
        border-right-color:color-mix(in srgb,var(--mod-tx-ink) 70%,var(--mod-tx-accent));
        border-bottom-color:color-mix(in srgb,var(--mod-tx-accent) 55%,transparent);
        border-left-color:transparent;transform:rotate(40deg);filter:blur(.4px);
        opacity:calc(.7 * var(--mod-tx-silk-op));
        animation:wcc-mod-silk-b 4.1s ease-in-out infinite reverse}
    .wcc-mod-silk--c{inset:-2%;border-width:1px;
        border-top-color:color-mix(in srgb,var(--mod-tx-ink) 55%,var(--mod-tx-accent));
        border-right-color:transparent;
        border-bottom-color:color-mix(in srgb,var(--mod-tx-accent) 40%,transparent);
        border-left-color:color-mix(in srgb,var(--mod-tx-accent) 30%,transparent);
        opacity:calc(.55 * var(--mod-tx-silk-op));filter:blur(.6px);
        animation:wcc-mod-silk-c 5.2s ease-in-out infinite}
    .wcc-mod-silk--a::before,.wcc-mod-silk--b::before,.wcc-mod-silk--c::before{content:'';
        position:absolute;width:42%;height:18%;border-radius:50%;filter:blur(1.2px);opacity:.85;
        background:linear-gradient(90deg,transparent,
            color-mix(in srgb,var(--mod-tx-accent) 55%,var(--mod-tx-ribbon)),transparent)}
    .wcc-mod-silk--a::before{top:6%;left:28%;transform:rotate(-12deg)}
    .wcc-mod-silk--b::before{bottom:12%;right:10%;width:48%;transform:rotate(28deg)}
    .wcc-mod-silk--c::before{top:40%;left:-4%;width:36%;height:22%;transform:rotate(72deg)}
    .wcc-mod-transition-label{margin:0;font-size:var(--fs-lg,1.125rem);font-weight:700;
        letter-spacing:.04em;color:var(--mod-tx-log-final);text-shadow:0 2px 16px rgba(0,0,0,.45)}
    html.light-theme .wcc-mod-transition-label{text-shadow:none}
    /* the load log: what is being handed over, one line at a time */
    .wcc-mod-transition-log{margin:.15rem 0 0;min-width:min(24rem,86vw);max-width:min(30rem,92vw);
        max-height:13rem;overflow:hidden;display:flex;flex-direction:column;align-items:stretch;
        gap:.28rem;text-align:left;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
        font-size:.72rem;line-height:1.35;letter-spacing:.02em;
        color:color-mix(in srgb,var(--mod-tx-log) 88%,var(--mod-tx-accent))}
    .wcc-mod-log-line{display:flex;align-items:baseline;gap:.5rem;opacity:1;transform:translateY(4px);
        animation:wcc-mod-log-in .28s ease forwards;transition:opacity .25s ease,color .25s ease}
    .wcc-mod-log-line.is-done{opacity:.52!important;
        color:color-mix(in srgb,var(--mod-tx-log-done) 80%,var(--mod-tx-accent))}
    .wcc-mod-log-line.is-final{margin-top:.35rem;font-weight:700;font-size:.82rem;letter-spacing:.04em;
        color:color-mix(in srgb,var(--mod-tx-log-final) 55%,var(--mod-tx-accent));opacity:1!important}
    .wcc-mod-log-mark{flex:0 0 .9em;text-align:center;opacity:.9;
        color:color-mix(in srgb,var(--mod-tx-accent) 85%,var(--mod-tx-log-final))}
    .wcc-mod-log-line.is-final .wcc-mod-log-mark{color:var(--success,#4ade80)}
    .wcc-mod-log-text{flex:1 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    html.wcc-mod-transitioning,body.wcc-mod-transitioning{overflow:hidden}
    @keyframes wcc-mod-log-in{from{opacity:.15;transform:translateY(5px)}to{opacity:1;transform:translateY(0)}}
    @keyframes wcc-mod-orb-spin{from{transform:rotate(0)}to{transform:rotate(360deg)}}
    @keyframes wcc-mod-orb-counter{from{transform:rotate(0)}to{transform:rotate(-360deg)}}
    @keyframes wcc-mod-glow-breathe{0%,100%{opacity:.65;transform:scale(1)}50%{opacity:1;transform:scale(1.08)}}
    @keyframes wcc-mod-silk-a{0%,100%{transform:rotate(0) scale(1);opacity:calc(.85 * var(--mod-tx-silk-op))}
        50%{transform:rotate(18deg) scale(1.04);opacity:calc(1 * var(--mod-tx-silk-op))}}
    @keyframes wcc-mod-silk-b{0%,100%{transform:rotate(40deg) scale(1)}50%{transform:rotate(58deg) scale(1.06)}}
    @keyframes wcc-mod-silk-c{0%,100%{transform:rotate(0);opacity:calc(.5 * var(--mod-tx-silk-op))}
        50%{transform:rotate(-14deg);opacity:calc(.75 * var(--mod-tx-silk-op))}}

    /* a choice you read before you pick it, rather than a row of bare radio buttons */
    .wfopt{display:flex;gap:11px;align-items:flex-start;padding:12px 14px;margin:0 0 10px;
        border:1px solid var(--panel-border);border-radius:11px;cursor:pointer;
        transition:border-color .25s ease,background .25s ease}
    .wfopt:hover{border-color:var(--accent);background:var(--btn-hover-bg)}
    .wfopt:has(input:checked){border-color:var(--accent);background:var(--btn-hover-bg)}
    .wfopt input{margin-top:3px;width:17px;height:17px;accent-color:var(--accent);flex:0 0 auto}
    .wfopt b{color:var(--text-primary);font-size:.92rem}
    .wfdef{margin-left:8px;font-style:normal;font-size:.72rem;font-weight:700;letter-spacing:.04em;
        color:var(--success)}
    .wfdetail{display:block;margin-top:4px;color:var(--text-secondary);font-size:.84rem;line-height:1.5}

    @media (prefers-reduced-motion:reduce){
        *{animation-duration:.01ms!important;transition-duration:.01ms!important}
        .ring-fg{stroke-dashoffset:0!important}
        .wcc-mod-log-line{opacity:1;transform:none}
    }
</style>
<div class="wrap">
    <div class="top">
        <div>
            <h1><?= __e('install.index.set_up_workshop_control_center') ?></h1>
            <p class="sub"><?= $previewMode
                ? __e('install.index.preview_sub')
                : __e('install.index.open_sub') ?></p>
        </div>
        <button type="button" class="themebtn" id="themeBtn" data-cn="<?= WCC_CN ?>" data-on-click="wccToggleTheme()" aria-pressed="false">
            <span id="themeIcon">🌙</span><span id="themeLabel"><?= __e('install.index.theme_dark') ?></span>
        </button>
    </div>

    <div class="prog">
        <div class="prog-head">
            <span><b><?= __e('install.index.step_n_of', ['n' => (int)$step, 'total' => count($STEPS)]) ?></b> &middot; <?= htmlspecialchars((string)$STEPS[$step]) ?></span>
            <span><?= __e('install.index.pct_through_setup', ['pct' => (int)round(($step - 1) / (count($STEPS) - 1) * 100)]) ?></span>
        </div>
        <div class="prog-track" role="progressbar" aria-valuemin="1" aria-valuemax="<?= count($STEPS) ?>"
             aria-valuenow="<?= (int)$step ?>" aria-label="<?= __e('install.index.setup_progress') ?>">
            <?php foreach (array_keys($STEPS) as $i => $n): ?>
                <span class="seg <?= $n < $step ? 'done' : ($n === $step ? 'now' : '') ?>" data-cn="<?= WCC_CN ?>" data-css="--i:<?= (int)$i ?>">
                    <?php if ($n <= $step): ?><i></i><?php endif; ?>
                </span>
            <?php endforeach; ?>
        </div>
    </div>

    <ul class="steps">
        <?php foreach ($STEPS as $n => $nm): ?>
            <li class="<?= $n === $step ? 'on' : ($n < $step ? 'done' : '') ?>"><?= $n ?>. <?= htmlspecialchars($nm) ?></li>
        <?php endforeach; ?>
    </ul>

    <?php if ($previewMode): ?>
        <div class="msg warn">
            <?= __('install.index.preview_text') ?>
            <form method="POST" data-cn="<?= WCC_CN ?>" data-css="display:inline" data-handover="1">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="close_preview">
                <button type="submit" class="ghost" data-cn="<?= WCC_CN ?>" data-css="margin-top:10px"><?= __e('install.index.close_preview') ?></button>
            </form>
        </div>
    <?php endif; ?>
    <?php if ($notice !== null): ?><div class="msg ok"><?= htmlspecialchars($notice) ?></div><?php endif; ?>
    <?php if ($error !== null): ?><div class="msg bad"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($dbError !== null): ?><div class="msg bad"><?= htmlspecialchars($dbError) ?>
        <?= __('install.index.set_db_env') ?></div><?php endif; ?>

    <?php if ($step === 1): ?>
        <div class="card">
            <h2><?= __e('install.index.welcome') ?></h2>
            <p class="lede">
                <?= __e('install.index.fresh_copy_intro') ?>
            </p>
            <table>
                <tr><td><?= __e('install.index.1_environment') ?></td><td><?= __e('install.index.what_this_server_can_do') ?></td></tr>
                <tr><td><?= __e('install.index.2_database') ?></td><td><?= __e('install.index.create_the_tables_and_load') ?></td></tr>
                <tr><td><?= __e('install.index.3_administrator') ?></td><td><?= __('install.index.your_account_nothing_ships_with') ?></td></tr>
                <tr><td><?= __e('install.index.4_your_site') ?></td><td><?= __e('install.index.name_the_plant_and_add') ?></td></tr>
                <tr><td><?= __e('install.index.5_how_you_work') ?></td><td><?= __e('install.index.how_many_people_a_ticket') ?></td></tr>
            </table>
            <p class="fix" data-cn="<?= WCC_CN ?>" data-css="margin-top:14px">
                <?= __e('install.index.nothing_here_sends_anything_anywhere') ?>
            </p>
        </div>

        <div class="card delay1">
            <h2><?= __e('install.index.what_this_server_looks_like') ?></h2>
            <p class="lede">
                <?= $envFails ? __('install.index.env_fails', ['n' => (int)$envFails]) . ' '
                              : __e('install.index.env_ok') . ' ' ?>
                <?= $envWarns ? __e('install.index.env_warns', ['n' => (int)$envWarns]) : '' ?>
            </p>
            <table>
                <?php foreach ($env as $c): ?>
                <tr class="<?= htmlspecialchars((string)$c['state']) ?>">
                    <td><?= htmlspecialchars((string)$c['label']) ?></td>
                    <td>
                        <span class="tag"><?= $c['state'] === 'ok' ? __e('install.index.tag_ok') : ($c['state'] === 'warn' ? __e('install.index.tag_check') : __e('install.index.tag_fix')) ?></span>
                        <?= htmlspecialchars((string)$c['detail']) ?>
                        <?php if ($c['state'] !== 'ok' && $c['fix'] !== ''): ?>
                            <div class="fix"><?= htmlspecialchars((string)$c['fix']) ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>

        <div class="card delay1">
            <h2><?= __e('install.index.security') ?></h2>
            <p class="lede">
                <?php if ($secFails): ?>
                    <strong><?= __e('install.index.sec_fails', ['n' => (int)$secFails]) ?></strong>
                    <?= __e('install.index.sec_fails_text') ?>
                <?php else: ?>
                    <?= __e('install.index.nothing_alarming_from_here') ?>
                <?php endif; ?>
                <?= $secWarns ? __e('install.index.sec_warns', ['n' => (int)$secWarns]) : '' ?>
            </p>
            <table>
                <?php foreach ($sec as $c): ?>
                <tr class="<?= htmlspecialchars((string)$c['state']) ?>">
                    <td><?= htmlspecialchars((string)$c['label']) ?></td>
                    <td>
                        <span class="tag"><?= $c['state'] === 'ok' ? __e('install.index.tag_ok') : ($c['state'] === 'warn' ? __e('install.index.tag_check') : __e('install.index.tag_risk')) ?></span>
                        <?= htmlspecialchars((string)$c['detail']) ?>
                        <?php if ($c['state'] !== 'ok' && $c['fix'] !== ''): ?>
                            <div class="fix"><?= htmlspecialchars((string)$c['fix']) ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <div class="row">
                <a class="btn" href="?step=2" data-busy="<?= __e('install.index.busy_opening_db_step') ?>"><?= ($envFails || $secFails) ? __e('install.index.continue_anyway') : __e('install.index.continue') ?></a>
                <a class="btn ghost" href="?step=1" data-busy="<?= __e('install.index.busy_rechecking_server') ?>"><?= __e('install.index.recheck') ?></a>
                <a class="link" href="?step=3"><?= __e('install.index.skip_to_admin') ?></a>
            </div>
        </div>

    <?php elseif ($step === 2): ?>
        <div class="card">
            <h2><?= __e('install.index.database') ?></h2>
            <p class="lede">
                <?= __('install.index.package_ships_files') ?>
            </p>
            <table>
                <tr class="<?= $schemaOk ? 'ok' : 'fail' ?>"><td><?= __e('install.index.application_tables') ?></td>
                    <td><span class="tag"><?= $schemaOk ? __e('install.index.tag_ok') : __e('install.index.tag_fix') ?></span><?= $schemaOk ? __e('install.index.present') : __e('install.index.missing') ?></td></tr>
                <tr class="<?= $seedOk ? 'ok' : 'fail' ?>"><td><?= __e('install.index.configuration_seed') ?></td>
                    <td><span class="tag"><?= $seedOk ? __e('install.index.tag_ok') : __e('install.index.tag_fix') ?></span><?= $seedOk ? __e('install.index.loaded') : __e('install.index.not_loaded') ?></td></tr>
                <?php if ($migrations !== null): ?>
                <tr class="<?= $migrations['pending'] ? 'warn' : 'ok' ?>"><td><?= __e('install.index.schema_version') ?></td>
                    <td><span class="tag"><?= $migrations['pending'] ? __e('install.index.tag_check') : __e('install.index.tag_ok') ?></span>
                        <?= __e('install.index.migrations_recorded', ['applied' => (int)$migrations['applied'], 'files' => (int)$migrations['files']]) ?>
                        <?php if ($migrations['pending']): ?>
                            <div class="fix"><?= count($migrations['pending']) > 3
                                ? __e('install.index.pending_more', ['list' => implode(', ', array_slice($migrations['pending'], 0, 3)), 'n' => count($migrations['pending']) - 3])
                                : __e('install.index.pending', ['list' => implode(', ', array_slice($migrations['pending'], 0, 3))]) ?>
                                <?= __('install.index.run_migrations_hint') ?></div>
                        <?php endif; ?>
                    </td></tr>
                <?php endif; ?>
                <?php if ($schemaOk && (($rowCounts['equipment'] ?? 0) + ($rowCounts['toolings'] ?? 0)) > 0): ?>
                <tr class="warn"><td><?= __e('install.index.existing_data') ?></td>
                    <td><span class="tag"><?= __e('install.index.tag_check') ?></span>
                        <?= __e('install.index.rows_already_here', ['equipment' => (int)$rowCounts['equipment'], 'toolings' => (int)$rowCounts['toolings']]) ?>
                        <div class="fix"><?= __e('install.index.this_database_is_not_empty') ?></div>
                    </td></tr>
                <?php endif; ?>
            </table>
            <div class="row">
                <?php if (!$schemaOk): ?>
                    <form method="POST" data-busy="<?= __e('install.index.busy_creating_structure') ?>" data-busy-sub="<?= __e('install.index.busy_schema_sub') ?>">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($token) ?>">
                        <input type="hidden" name="action" value="import">
                        <!-- Which file this is must NOT ride on the button: the busy-state handler
                             disables submit buttons, and a disabled control is left out of the form
                             data the browser builds AFTER that handler runs. The value silently
                             vanished and the server fell back to "schema", so pressing "Import
                             seed.sql" re-imported the schema instead (David hit this three times). -->
                        <input type="hidden" name="which" value="schema">
                        <button type="submit" <?= $previewMode ? 'disabled' : '' ?>><?= __e('install.index.import_schema') ?></button>
                    </form>
                <?php elseif (!$seedOk): ?>
                    <form method="POST" data-busy="<?= __e('install.index.busy_loading_config') ?>" data-busy-sub="<?= __e('install.index.busy_loading_config_sub') ?>">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($token) ?>">
                        <input type="hidden" name="action" value="import">
                        <input type="hidden" name="which" value="seed">
                        <button type="submit" <?= $previewMode ? 'disabled' : '' ?>><?= __e('install.index.import_seed') ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($schemaOk && $seedOk): ?>
                    <a class="btn" href="?step=3" data-busy="<?= __e('install.index.busy_opening_admin_step') ?>"><?= __e('install.index.continue') ?></a>
                <?php else: ?>
                    <a class="btn ghost" href="?step=2" data-busy="<?= __e('install.index.busy_rechecking_db') ?>"><?= __e('install.index.recheck') ?></a>
                    <a class="link" href="?step=3"><?= __e('install.index.skip_load_db_myself') ?></a>
                <?php endif; ?>
            </div>
            <?php if (!$schemaOk || !$seedOk): ?>
                <p class="fix"><?= __('install.index.skipping_is_fine_if_you') ?></p>
            <?php endif; ?>
        </div>

    <?php elseif ($step === 3): ?>
        <?php if (!$schemaOk || !$seedOk): ?>
            <div class="msg warn">
                <strong><?= __e('install.index.the_database_is_not_ready') ?></strong>
                <?= !$schemaOk ? __e('install.index.tables_not_created') : __e('install.index.presets_not_loaded') ?>
                <?= __e('install.index.step2_first') ?>
                <div data-cn="<?= WCC_CN ?>" data-css="margin-top:10px"><a class="btn" href="?step=2" data-busy="<?= __e('install.index.back_to_the_database_step') ?>"><?= __e('install.index.go_to_db_step') ?></a></div>
            </div>
        <?php endif; ?>
        <div class="card">
            <h2><?= __e('install.index.create_the_administrator') ?></h2>
            <p class="lede">
                <?= __e('install.index.this_is_the_only_account') ?>
            </p>
            <form method="POST" autocomplete="off" data-busy="<?= __e('install.index.busy_creating_admin') ?>">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="create_admin">
                <label for="u"><?= __e('install.index.username') ?></label>
                <input id="u" type="text" name="username" required minlength="3" maxlength="50" pattern="[A-Za-z0-9_.\-]+"
                       placeholder="<?= __e('install.index.e_g_maintenance_lead') ?>" autofocus>
                <label for="fn"><?= __e('install.index.full_name_optional') ?></label>
                <input id="fn" type="text" name="full_name" maxlength="100" placeholder="<?= __e('install.index.shown_on_tickets_and_work') ?>">
                <label for="p"><?= __e('install.index.password_at_least_8_characters') ?></label>
                <input id="p" type="password" name="password" required minlength="8" autocomplete="new-password">
                <label for="p2"><?= __e('install.index.repeat_the_password') ?></label>
                <input id="p2" type="password" name="password2" required minlength="8" autocomplete="new-password">
                <div class="row">
                    <button type="submit" <?= $previewMode ? 'disabled' : '' ?>><?= __e('install.index.create_administrator') ?></button>
                    <a class="link" href="?step=2"><?= __e('install.index.back_to_the_database_step') ?></a>
                </div>
            </form>
        </div>

    <?php elseif ($step === 4): ?>
        <div class="card">
            <h2><?= __e('install.index.name_your_site') ?></h2>
            <p class="lede">
                <?= __e('install.index.only_so_the_application_has') ?>
            </p>
            <form method="POST" data-busy="<?= __e('install.index.busy_saving_site') ?>">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="site">
                <label for="sn"><?= __e('install.index.site_name') ?></label>
                <input id="sn" type="text" name="site_name" maxlength="120" placeholder="<?= __e('install.index.e_g_plant_2_maintenance') ?>">
                <label for="ws"><?= __e('install.index.first_workshop_hall') ?></label>
                <input id="ws" type="text" name="workshop" maxlength="100" placeholder="<?= __e('install.index.e_g_hall_a_machining') ?>">
                <label for="loc"><?= __e('install.index.where_it_is_optional') ?></label>
                <input id="loc" type="text" name="location" maxlength="120" placeholder="<?= __e('install.index.e_g_building_4_north') ?>">
                <label for="ln"><?= __e('install.index.first_production_line_optional') ?></label>
                <input id="ln" type="text" name="line" maxlength="100" placeholder="<?= __e('install.index.e_g_line_a1') ?>">
                <div class="row">
                    <button type="submit" <?= $previewMode ? 'disabled' : '' ?>><?= __e('install.index.save_and_continue') ?></button>
                    <a class="link" href="?step=5"><?= __e('install.index.skip_start_with_a_clean') ?></a>
                </div>
            </form>
        </div>

    <?php elseif ($step === 5): ?>
        <div class="card">
            <h2><?= __e('install.index.how_your_plant_works') ?></h2>
            <p class="lede">
                <?= __e('install.index.two_choices_that_shape_the') ?>
            </p>

            <h3 data-cn="<?= WCC_CN ?>" data-css="font-size:.98rem;margin:18px 0 6px;color:var(--text-primary)"><?= __e('install.index.when_fault_reported') ?></h3>
            <p class="fix" data-cn="<?= WCC_CN ?>" data-css="margin:0 0 12px">
                <?= __e('install.index.how_many_people_it_passes') ?>
            </p>
            <form method="POST" data-busy="<?= __e('install.index.busy_saving_workflow') ?>" data-busy-sub="<?= __e('install.index.busy_saving_workflow_sub') ?>">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="workflow">

                <?php require_once __DIR__ . '/../inc/ticket_workflow.php'; ?>
                <?php foreach (WCC_TICKET_MODES as $mk => $mv): ?>
                    <label class="wfopt">
                        <input type="radio" name="ticket_workflow_mode" value="<?= (int)$mk ?>"
                               <?= $mk === WCC_TICKET_MODE_DEFAULT ? 'checked' : '' ?>>
                        <span>
                            <b><?= (int)$mk ?> &middot; <?= __e($mv['name_key']) ?></b>
                            <?php if ($mk === WCC_TICKET_MODE_DEFAULT): ?>
                                <em class="wfdef"><?= __e('install.index.the_usual_answer') ?></em>
                            <?php endif; ?>
                            <span class="wfdetail"><?= __e($mv['detail_key']) ?></span>
                        </span>
                    </label>
                <?php endforeach; ?>

                <h3 data-cn="<?= WCC_CN ?>" data-css="font-size:.98rem;margin:24px 0 6px;color:var(--text-primary)"><?= __e('install.index.signing_in') ?></h3>
                <p class="fix" data-cn="<?= WCC_CN ?>" data-css="margin:0 0 12px">
                    <?= __('install.index.on_top_of_a_password') ?>
                </p>
                <label class="wfopt">
                    <input type="checkbox" name="mfa_enabled" value="1">
                    <span>
                        <?= __('install.index.ask_for_a_picture_passcode') ?></span>
                </label>

                <div data-cn="<?= WCC_CN ?>" data-css="margin:10px 0 0 28px">
                    <label for="mfah" data-cn="<?= WCC_CN ?>" data-css="margin-top:8px"><?= __e('install.index.ask_again_hours') ?></label>
                    <input id="mfah" type="text" name="mfa_shift_hours" value="10" maxlength="2"
                           data-cn="<?= WCC_CN ?>" data-css="max-width:8rem" inputmode="numeric">
                    <label class="wfopt" data-cn="<?= WCC_CN ?>" data-css="margin-top:10px">
                        <input type="checkbox" name="mfa_reprompt_on_new_ip" value="1" checked>
                        <span><b><?= __e('install.index.ask_again_when_someone_signs') ?></b></span>
                    </label>
                    <label class="wfopt">
                        <input type="checkbox" name="mfa_reprompt_on_lockout" value="1">
                        <span><b><?= __e('install.index.ask_again_whenever_the_session') ?></b></span>
                    </label>
                    <p class="fix" data-cn="<?= WCC_CN ?>" data-css="margin:10px 0 0">
                        <?= __('install.index.mfa_rules_status') ?>
                    </p>
                </div>

                <div class="row">
                    <button type="submit" <?= $previewMode ? 'disabled' : '' ?>><?= __e('install.index.save_and_continue') ?></button>
                    <a class="link" href="?step=6"><?= __e('install.index.skip_use_the_usual_answers') ?></a>
                </div>
            </form>
        </div>

    <?php elseif ($step === 6 || $step === 7): ?>
        <?php
            $kind  = $step === 7 ? 'toolings' : 'equipment';
            $label = $step === 7 ? 'toolings' : 'equipment';
            $have  = (int)($rowCounts[$kind === 'toolings' ? 'toolings' : 'equipment'] ?? 0);
            $next  = $step === 6 ? 7 : 8;
        ?>
        <div class="card">
            <h2><?= $step === 7 ? __e('install.index.step_toolings') : __e('common.equipment') ?></h2>
            <p class="lede">
                <?= $step === 7 ? __('install.index.bring_toolings') : __('install.index.bring_equipment') ?>
                <?php if ($have): ?>
                    <br><?= $step === 7 ? __('install.index.have_toolings', ['n' => $have]) : __('install.index.have_equipment', ['n' => $have]) ?>
                <?php endif; ?>
            </p>

            <table>
                <?php foreach (wcc_install_import_columns($kind) as $col => $meta): ?>
                <tr>
                    <td><?= htmlspecialchars($col) ?><?= $meta[0] ? ' <span class="tag fail-tag">' . __e('install.index.tag_required') . '</span>' : '' ?></td>
                    <td class="fix"><?= $meta[1] !== '' ? __e('common.example', ['value' => (string)$meta[1]]) : __e('install.index.optional') ?></td>
                </tr>
                <?php endforeach; ?>
            </table>

            <?php if ($importReport !== null): ?>
                <div class="msg <?= $importReport['ok'] ? 'ok' : 'bad' ?>" data-cn="<?= WCC_CN ?>" data-css="margin-top:16px">
                    <?= $importReport['ok']
                        ? ($importReport['skipped']
                            ? __e('install.index.report_imported_skipped', ['n' => (int)$importReport['inserted'], 'skipped' => (int)$importReport['skipped']])
                            : __e('install.index.report_imported', ['n' => (int)$importReport['inserted']]))
                        : __e('install.index.report_nothing_imported') ?>
                    <?php if (!empty($importReport['errors'])): ?>
                        <ul data-cn="<?= WCC_CN ?>" data-css="margin:8px 0 0 18px">
                            <?php foreach ($importReport['errors'] as $e): ?>
                                <li><?= htmlspecialchars($e) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!empty($importReport['unknown'])): ?>
                        <div class="fix" data-cn="<?= WCC_CN ?>" data-css="margin-top:6px"><?= __e('install.index.ignored_columns', ['list' => implode(', ', array_slice($importReport['unknown'], 0, 8))]) ?></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="row">
                <a class="btn" href="?template=<?= htmlspecialchars($kind) ?>&amp;format=xlsx" download><?= __e('install.index.download_xlsx_template') ?></a>
                <a class="btn ghost" href="?template=<?= htmlspecialchars($kind) ?>&amp;format=csv" download><?= __e('install.index.or_csv') ?></a>
            </div>

            <form method="POST" enctype="multipart/form-data" data-busy="<?= __e('install.index.busy_reading_sheet') ?>"
                  data-busy-sub="<?= __e('install.index.busy_reading_sheet_sub') ?>" data-cn="<?= WCC_CN ?>" data-css="margin-top:6px">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($token) ?>">
                <input type="hidden" name="action" value="import_csv">
                <input type="hidden" name="kind" value="<?= htmlspecialchars($kind) ?>">
                <label for="sheet"><?= __e('install.index.your_filled_in_sheet_xlsx') ?></label>
                <input id="sheet" type="file" name="sheet" required
                       accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                       data-cn="<?= WCC_CN ?>" data-css="width:100%;padding:11px 13px;border-radius:11px;border:1px dashed var(--input-border);
                              background:var(--input-bg);color:var(--input-text)">
                <div class="row">
                    <button type="submit" <?= $previewMode ? 'disabled' : '' ?>><?= $step === 7 ? __e('install.index.import_toolings') : __e('install.index.import_equipment') ?></button>
                    <a class="btn ghost" href="?step=<?= (int)$next ?>" data-busy="<?= __e('install.index.busy_continuing') ?>"><?= __e('install.index.continue') ?></a>
                    <a class="link" href="?step=<?= (int)$next ?>"><?= $step === 7 ? __e('install.index.skip_add_toolings_later') : __e('install.index.skip_add_equipment_later') ?></a>
                </div>
            </form>

            <p class="fix" data-cn="<?= WCC_CN ?>" data-css="margin-top:14px">
                <?= __('install.index.every_row_is_checked_before') ?>
            </p>
        </div>

    <?php else: ?>
        <div class="card">
            <h2><?= __e('install.index.ready') ?></h2>
            <p class="lede"><?= __('install.index.sign_in_as', ['name' => htmlspecialchars($adminName !== '' ? $adminName : __('install.index.your_new_administrator'), ENT_QUOTES, 'UTF-8')]) ?></p>
            <table>
                <tr><td><?= __e('install.index.in_the_database_now') ?></td><td><?= __e('install.index.in_db_counts', ['equipment' => (int)($rowCounts['equipment'] ?? 0), 'toolings' => (int)($rowCounts['toolings'] ?? 0)]) ?></td></tr>
                <tr><td><?= __e('install.index.people') ?></td><td><?= __e('install.index.create_the_accounts_in_pcm') ?></td></tr>
                <tr><td><?= __e('install.index.equipment_vault') ?></td><td><?= __e('install.index.add_more_equipment_by_hand') ?></td></tr>
                <tr><td><?= __e('install.index.pm_configurator') ?></td><td><?= __e('install.index.preventive_maintenance_schedules_by_days') ?></td></tr>
                <tr><td><?= __e('install.index.docs') ?></td><td><?= __e('install.index.the_whole_manual_is_inside') ?></td></tr>
            </table>
            <?php
            /* ---- two things that outlive this page ---- */
            require_once dirname(__DIR__) . '/inc/appkey.php';
            require_once dirname(__DIR__) . '/inc/capacity.php';

            /* the baseline backup mints the key; this covers an install whose baseline could not be taken. Only a key
               that really exists is reported - "could not be created" now means exactly that. */
            try { wcc_app_key(); } catch (Throwable $e) { error_log('install: the installation key could not be created: ' . $e->getMessage()); }
            $keyDir     = wcc_config_dir(false);
            $keyPath    = ($keyDir !== null && is_file($keyDir . '/app_key.php')) ? $keyDir . '/app_key.php' : null;
            $keyInRoot  = wcc_config_dir_in_webroot();
            $baseline   = glob(dirname(__DIR__) . '/backups/wcc_install_baseline_*.sql') ?: [];
            $keyCopy    = $baseline !== [] ? wcc_install_key_copy_path($baseline[0]) : null;
            $keyCopied  = $keyCopy !== null && is_file($keyCopy);

            $targetUsers = 500;
            $plan   = $pdo instanceof PDO && wcc_capacity_applies() ? wcc_capacity_plan($targetUsers, $pdo) : null;
            $todo   = $plan ? array_values(array_filter($plan['items'], fn($i) => !$i['ok'])) : [];
            ?>

            <h2 data-cn="<?= WCC_CN ?>" data-css="margin-top:26px"><?= __e('install.index.back_up_key') ?></h2>
            <p class="lede">
                <?= __('install.index.visual_passcodes_and_api_keys') ?>
            </p>
            <table>
                <tr><td><?= __e('install.index.the_key') ?></td><td><code><?= htmlspecialchars((string)($keyPath ?? __('install.index.key_not_created'))) ?></code></td></tr>
                <tr><td><?= __e('install.index.keep_it') ?></td><td><?= __('install.index.somewhere_your_database_backups_are') ?></td></tr>
                <tr><td><?= __e('install.index.if_you_lose_it') ?></td><td><?= __e('install.index.every_visual_passcode_must_be') ?></td></tr>
                <?php if ($baseline !== []): ?>
                <tr><td><?= __e('install.index.baseline_backup') ?></td><td><?= __e('install.index.taken_just_now') ?> <code><?= htmlspecialchars(basename((string)$baseline[0])) ?></code><?= __e('install.index.with_a_readme') ?></td></tr>
                <tr><td><?= __e('install.index.key_copy') ?></td><td><?php if ($keyCopied): ?><code><?= htmlspecialchars((string)$keyCopy) ?></code> <?= __e('install.index.key_copy_made') ?><?php else: ?><?= __e('install.index.key_copy_none') ?><?php endif; ?></td></tr>
                <?php else: ?>
                <?php /* The baseline is mandatory, so its absence is said out loud. It used to be
                         a row that simply did not appear, and the only record of the failure was
                         one line in the PHP error log that the person installing never sees. */ ?>
                <tr><td><?= __e('install.index.baseline_backup') ?></td><td><?= __('install.index.baseline_failed') ?></td></tr>
                <?php endif; ?>
            </table>
            <?php if ($keyInRoot): ?>
            <p class="fix" data-cn="<?= WCC_CN ?>" data-css="margin-top:10px">
                <?= __('install.index.the_key_sits_inside_the') ?>
            </p>
            <?php endif; ?>

            <?php if ($plan !== null): ?>
            <h2 data-cn="<?= WCC_CN ?>" data-css="margin-top:26px"><?= __e('install.index.sizing_the_server') ?></h2>
            <p class="lede">
                <?= __('install.index.sizing_intro', ['target' => (int)$plan['target'], 'peak' => (int)$plan['peak']]) ?>
            </p>
            <table>
                <?php foreach ($plan['items'] as $i): ?>
                <tr>
                    <td><?= htmlspecialchars((string)$i['label']) ?></td>
                    <td>
                        <?php if ($i['ok']): ?>
                            <strong><?= __e('install.index.already_fine') ?></strong> (<?= htmlspecialchars((string)$i['now']) ?>)
                        <?php else: ?>
                            <?= $i['now'] === null ? __e('install.index.not_set') : htmlspecialchars((string)$i['now']) ?>
                            &rarr; <strong><?= (int)$i['want'] ?></strong>
                            <span class="fix" data-cn="<?= WCC_CN ?>" data-css="display:block"><?= htmlspecialchars((string)$i['why']) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php if ($todo !== []): ?>
            <p data-cn="<?= WCC_CN ?>" data-css="margin-top:12px">
                <?= __n('install.index.settings_need_changing', count($todo)) ?>
            </p>
            <div class="row">
                <a class="btn" href="?download=capacity&amp;users=<?= (int)$targetUsers ?>"><?= __e('install.index.download_setup_script') ?></a>
            </div>
            <?php else: ?>
            <p class="fix" data-cn="<?= WCC_CN ?>" data-css="margin-top:12px"><?= __e('install.index.nothing_to_change') ?></p>
            <?php endif; ?>
            <?php endif; ?>

            <p class="fix" data-cn="<?= WCC_CN ?>" data-css="margin-top:14px">
                <?= __('install.index.this_setup_page_is_now') ?>
            </p>
            <div class="row"><a class="btn" href="/login.php" data-handover="1"><?= __e('install.index.go_to_sign_in') ?></a></div>
        </div>
    <?php endif; ?>

    <p class="fix"><?= __('install.index.workshop_control_center_first_run') ?></p>
</div>

<!-- The hand-over to the sign-in page. Same structure as WCC 2.1's nav.php: a veil, a spinning
     wrap holding three silk rings and a counter-spinning orb, a label, and the load log. -->
<div class="wcc-mod-transition" id="wccModTransition" hidden aria-hidden="true" role="status" aria-live="polite">
    <div class="wcc-mod-transition-veil"></div>
    <div class="wcc-mod-transition-stage">
        <div class="wcc-mod-transition-orb-wrap" aria-hidden="true">
            <div class="wcc-mod-silk wcc-mod-silk--a"></div>
            <div class="wcc-mod-silk wcc-mod-silk--b"></div>
            <div class="wcc-mod-silk wcc-mod-silk--c"></div>
            <div class="wcc-mod-orb">
                <img src="/img/wcc-orb.png" alt="" width="96" height="96" decoding="async">
                <span class="wcc-mod-orb-glow"></span>
            </div>
        </div>
        <p class="wcc-mod-transition-label"><?= __e('install.index.entering', ['name' => (string)$handoverName]) ?></p>
        <div class="wcc-mod-transition-log" id="wccModTransitionLog" aria-live="polite"></div>
    </div>
</div>
<script nonce="<?= WCC_CN ?>">
window.WCC_HANDOVER = <?= json_encode(['name' => $handoverName, 'steps' => $handoverSteps],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
</script>

<div id="busy" class="wcc-modal" role="status" aria-live="polite">
    <div class="wcc-modal-content wcc-modal-sm">
        <div class="ringwrap">
            <svg viewBox="0 0 76 76" aria-hidden="true">
                <defs><linearGradient id="ringGrad" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0%" stop-color="#3b82f6"/><stop offset="100%" stop-color="#22d3ee"/>
                </linearGradient></defs>
                <circle class="ring-bg" cx="38" cy="38" r="32"/>
                <circle class="ring-fg" cx="38" cy="38" r="32"/>
            </svg>
            <span class="glyph" id="busyGlyph">⚙️</span>
        </div>
        <div id="busyText" class="dots"><?= __e('install.index.working') ?></div>
        <div id="busySub"></div>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
/* The application's theme, same key and same class as the rest of WCC, so a choice made here
   is the one the user sees after signing in. */
function wccApplyThemeUI() {
    var light = document.documentElement.classList.contains('light-theme');
    var icon = document.getElementById('themeIcon');
    var label = document.getElementById('themeLabel');
    var btn = document.getElementById('themeBtn');
    if (icon) { icon.textContent = light ? '☀️' : '🌙'; }
    if (label) { label.textContent = light ? <?= __js('install.index.theme_light') ?> : <?= __js('install.index.theme_dark') ?>; }
    if (btn) { btn.setAttribute('aria-pressed', light ? 'true' : 'false'); }
}
function wccToggleTheme() {
    /* The application's own toggle (js/wcc-ui.js): it flips the class, stores wcc-theme and
       fires wcc:themechange, which is what re-skins the silk ribbon. Only fall back if that file
       somehow did not load. */
    if (typeof toggleTheme === 'function') {
        toggleTheme();
    } else {
        var light = document.documentElement.classList.toggle('light-theme');
        if (document.body) { document.body.classList.toggle('light-theme', light); }
        try { localStorage.setItem('wcc-theme', light ? 'light' : 'dark'); } catch (e) {}
        window.dispatchEvent(new CustomEvent('wcc:themechange', { detail: { theme: light ? 'light' : 'dark' } }));
    }
    wccApplyThemeUI();
}
wccApplyThemeUI();

/* Snappy, not silent: every action that leaves this page says what it is doing while it happens.
   An import runs 73 CREATE TABLEs - without this the page just sits there looking broken. */
(function () {
    var busy = document.getElementById('busy');
    var text = document.getElementById('busyText');
    var sub  = document.getElementById('busySub');

    var reduce = false;
    try { reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) {}

    function show(msg, detail) {
        if (text) { text.textContent = msg || <?= __js('install.index.working') ?>; }
        if (sub)  { sub.textContent = detail || ''; }
        if (!busy) { return; }
        busy.classList.add('open');       /* the application's modal class */

        var fg = busy.querySelector('.ring-fg');
        if (!fg) { return; }
        if (reduce || typeof fg.animate !== 'function') {
            /* no motion: a full, still ring - never a part-filled one, which reads as frozen */
            fg.style.strokeDashoffset = '0';
            return;
        }
        /* cancel whatever a previous action left running, then sweep from empty every time */
        if (fg.getAnimations) { fg.getAnimations().forEach(function (a) { a.cancel(); }); }
        fg.style.strokeDashoffset = '201';
        var sweep = fg.animate(
            [{ strokeDashoffset: 201 }, { strokeDashoffset: 22 }],
            { duration: 2200, easing: 'cubic-bezier(.22,1,.36,1)', fill: 'forwards' });
        sweep.onfinish = function () {
            /* it has not finished the work, only the sweep - so it breathes rather than sits full */
            fg.animate([{ opacity: 1 }, { opacity: .5 }, { opacity: 1 }],
                { duration: 1600, iterations: Infinity, easing: 'ease-in-out' });
        };
    }

    document.querySelectorAll('form[data-busy]').forEach(function (f) {
        f.addEventListener('submit', function () {
            if (!f.checkValidity || f.checkValidity()) {
                show(f.getAttribute('data-busy'), f.getAttribute('data-busy-sub'));
                /* AFTER this tick: disabling a submit button inside the submit handler drops it -
                   and any name/value it carries - from the form data the browser is about to build. */
                setTimeout(function () {
                    f.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; });
                }, 0);
            }
        });
    });

    document.querySelectorAll('a[data-busy]').forEach(function (a) {
        a.addEventListener('click', function () { show(a.getAttribute('data-busy')); });
    });

    /* A page restored from the back/forward cache must not come back wearing the overlay. */
    window.addEventListener('pageshow', function () {
        if (busy) { busy.classList.remove('open'); }
        document.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = false; });
    });
})();

/* ================================================================================================
   THE HAND-OVER - the last thing this page does.

   This is WCC 2.1's module-change transition, the one its top drawer plays when you switch suite:
   js/wcc-ui.js drives the same overlay there (wccModTxRunLoadLog), and the write-out timing below
   is that function's, weights and all. There, the destination is loading in an iframe underneath
   and the log covers a real wait. Here the wizard is finished and nothing is left to fetch, so the
   log IS the moment: a random 3-5 seconds (David asked for 3-5), every line a fact read out of
   this database at render time, ending on "Loaded completely!" - and then it leaves.

   It fails open. If the overlay is missing, if anything throws, if the write-out never finishes
   because the tab was backgrounded and its timers were throttled, the navigation still happens -
   an animation must never be the reason somebody cannot reach the sign-in page.
   ============================================================================================== */
(function () {
    var ov  = document.getElementById('wccModTransition');
    var log = document.getElementById('wccModTransitionLog');
    var timers = [];
    var running = false;

    function reduced() {
        try { return window.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; }
    }
    /* 3-5s, different every time. Reduced motion gets the same lines, in well under a second. */
    function writeMs() { return reduced() ? 600 : 3000 + Math.floor(Math.random() * 2001); }

    function at(fn, ms) { timers.push(window.setTimeout(fn, ms)); }
    function clearLog() {
        timers.forEach(window.clearTimeout);
        timers = [];
        if (log) { log.innerHTML = ''; }
    }

    function appendLine(text, isFinal) {
        var row = document.createElement('div');
        row.className = 'wcc-mod-log-line' + (isFinal ? ' is-final' : '');
        var mark = document.createElement('span');
        mark.className = 'wcc-mod-log-mark';
        mark.textContent = isFinal ? '\u2713' : '\u00B7';
        mark.setAttribute('aria-hidden', 'true');
        var body = document.createElement('span');
        body.className = 'wcc-mod-log-text';
        body.textContent = text;           /* textContent, never innerHTML: these lines carry a
                                              site name and an account name out of the database */
        row.appendChild(mark);
        row.appendChild(body);
        log.appendChild(row);
        try { log.scrollTop = log.scrollHeight; } catch (e) {}
        var prev = row.previousElementSibling;
        if (prev && !prev.classList.contains('is-final')) { prev.classList.add('is-done'); }
    }

    /* Stagger the lines across the window: first almost at once, last exactly at the end, the
       gaps between them uneven - a log that ticks on a metronome reads as a progress bar. */
    function runLog(lines, total, done) {
        clearLog();
        if (!log) { done(); return; }
        var n = lines.length, finished = false, i;
        function finish() { if (!finished) { finished = true; done(); } }

        var times = [30], weights = [], sumW = 0;
        for (i = 1; i < n; i++) { var w = 0.55 + Math.random() * 0.9; weights.push(w); sumW += w; }
        var span = Math.max(200, total - 30), acc = 30;
        for (i = 0; i < weights.length; i++) {
            acc += (weights[i] / sumW) * span;
            times.push(Math.round(acc));
        }
        times[times.length - 1] = total;

        for (i = 0; i < n; i++) {
            (function (idx, ms) {
                at(function () {
                    if (finished) { return; }
                    appendLine(lines[idx], idx === n - 1);
                    if (idx === n - 1) { finish(); }
                }, ms);
            })(i, times[i]);
        }
        /* whatever the timers did, the last line lands and onDone fires */
        at(function () {
            if (finished) { return; }
            for (var j = log.children.length; j < n; j++) { appendLine(lines[j], j === n - 1); }
            finish();
        }, total + 120);
    }

    function play(leaveNow) {
        if (running) { return; }
        running = true;
        if (!ov) { leaveNow(); return; }

        var data  = window.WCC_HANDOVER || {};
        var lines = (data.steps || []).slice();
        lines.push(<?= __js('install.index.loaded_completely') ?>);

        ov.hidden = false;
        ov.setAttribute('aria-hidden', 'false');
        ov.classList.remove('is-leaving');
        void ov.offsetWidth;                 /* commit the hidden state so the fade actually runs */
        ov.classList.add('is-visible');
        document.documentElement.classList.add('wcc-mod-transitioning');
        if (document.body) { document.body.classList.add('wcc-mod-transitioning'); }

        var total = writeMs();
        var left = false;
        function leave() {
            if (left) { return; }
            left = true;
            /* The sign-in page reads this and rises in behind its orb instead of cutting. */
            try { sessionStorage.setItem('wccSetupHandover', String(Date.now())); } catch (e) {}
            leaveNow();
        }
        runLog(lines, total, function () { at(leave, 420); });   /* a beat, so the last line reads */
        window.setTimeout(leave, total + 3000);                  /* and a floor under all of it */
    }

    document.querySelectorAll('a[data-handover]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (e.defaultPrevented || e.button !== 0) { return; }
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }   /* new tab: not ours */
            var href = a.getAttribute('href') || '/login.php';
            e.preventDefault();
            try { play(function () { window.location.href = href; }); }
            catch (err) { window.location.href = href; }
        });
    });

    document.querySelectorAll('form[data-handover]').forEach(function (f) {
        f.addEventListener('submit', function (e) {
            if (f.checkValidity && !f.checkValidity()) { return; }
            e.preventDefault();
            /* the prototype's submit, so this handler does not see its own submission */
            var send = function () { HTMLFormElement.prototype.submit.call(f); };
            try { play(send); } catch (err) { send(); }
        });
    });

    /* Back button onto this page must not restore it wearing the veil. */
    window.addEventListener('pageshow', function () {
        running = false;
        if (!ov) { return; }
        ov.classList.remove('is-visible', 'is-leaving');
        ov.hidden = true;
        ov.setAttribute('aria-hidden', 'true');
        document.documentElement.classList.remove('wcc-mod-transitioning');
        if (document.body) { document.body.classList.remove('wcc-mod-transitioning'); }
        clearLog();
    });
})();
</script>
</body>
</html>
