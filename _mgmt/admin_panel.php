<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../inc/version.php';   /* wcc_asset() for the limited view below */
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/inventory_checks.php';

require_once __DIR__ . '/../inc/demo_mode.php';
wcc_demo_guard_destructive_get();   // public demo: block ?delete_*=… handlers before they run

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/people.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/kpi.php';   // WCC_EVENT_CLASSES for the failure-class config
$pdo = get_wcc_db_connection();

// ------------------------------------------------------------------
// Admin board tile registry — single source of truth for the panel grid.
// Render order, the edit-layout whitelist, and defaults all come from here.
// Adding a tile here is enough: it appears at the end of everyone's board.
// ------------------------------------------------------------------
/* OP-86 (David, 2026-10-17): the tiles are grouped, and a drawer at the top of the page (inc/drawer.php) chooses
   the group shown. Every tile names its group; the groups are listed in $ADMIN_GROUPS below. Removed the same day:
   the three 'Coming soon' placeholders and 'Refresh Tickets' (it did nothing - its handler stays, as a redirect). */
$ADMIN_TILES = [
    /* users and access_roles moved to People & Competence (/_pcm/people.php, /_pcm/roles.php), 2026-10-01 -
       David: accounts leave the Admin Panel; the read-only directory stays in the CMMS sidebar. A saved
       layout that still names them simply loses them (unknown ids are dropped when the board is built). */
    'equipment_vault'  => ['group'=>'assets','type'=>'link','icon'=>'🔒','title_key'=>'admin.tile.equipment_vault','desc_key'=>'admin.tile.equipment_vault_desc','href'=>'/_eam/setup_vault_equipment.php'],
    /* OP-109: the one list machines are sorted by; its own permission */
    'equipment_categories' => ['group'=>'assets','type'=>'link','icon'=>'🏷️','title_key'=>'admin.tile.equipment_categories','desc_key'=>'admin.tile.equipment_categories_desc','href'=>'/_eam/equipment_categories.php'],
    'tooling_vault'    => ['group'=>'assets','type'=>'link','icon'=>'🔧','title_key'=>'admin.tile.tooling_vault','desc_key'=>'admin.tile.tooling_vault_desc','href'=>'/_eam/setup_vault_toolings.php'],
    'vendors'          => ['group'=>'inventory','type'=>'link','icon'=>'🏢','title_key'=>'admin.tile.vendors','desc_key'=>'admin.tile.vendors_desc','href'=>'/_logi/setup_vault_vendors.php'],
    'departments'      => ['group'=>'inventory','type'=>'link','icon'=>'🏬','title_key'=>'admin.tile.departments','desc_key'=>'admin.tile.departments_desc','href'=>'/_mgmt/setup_vault_departments.php'],
    /* DR-01 B4 (2026-10-20): the first page that edits a part after it is registered, with its batch bar */
    'parts_vault'      => ['group'=>'inventory','type'=>'link','icon'=>'🗃️','title_key'=>'admin.tile.parts_vault','desc_key'=>'admin.tile.parts_vault_desc','href'=>'/_logi/setup_vault_parts.php'],
    'inventory_audit'  => ['group'=>'inventory','type'=>'link','icon'=>'📋','title_key'=>'admin.tile.inventory_audit','desc_key'=>'admin.tile.inventory_audit_desc','href'=>'/_logi/inventory_audit.php'],
    /* OP-44: machine walk-rounds and blind stock counts; shown to whoever may open the page (invc_can_open_page) */
    'inventory_checks' => ['group'=>'inventory','type'=>'link','icon'=>'🧾','title_key'=>'admin.tile.inventory_checks','desc_key'=>'admin.tile.inventory_checks_desc','href'=>'/_mgmt/inventory_checks.php'],
    'inventory_health' => ['group'=>'inventory','type'=>'modal','icon'=>'🩺','title_key'=>'admin.tile.inventory_health','desc_key'=>'admin.tile.inventory_health_desc','modal'=>'invHealthModal'],
    'purchase_orders'  => ['group'=>'inventory','type'=>'link','icon'=>'📝','title_key'=>'nav.purchase_orders','desc_key'=>'admin.tile.purchase_orders_desc','href'=>'/_logi/purchase_orders.php'],
    /* OP-47: plant currency, exchange rates and the auto-approve policy; shown to manage_currencies holders only */
    'currencies'       => ['group'=>'inventory','type'=>'link','icon'=>'💱','title_key'=>'nav.currencies','desc_key'=>'admin.tile.currencies_desc','href'=>'/_logi/currencies.php'],
    /* OP-66: who hears which event, and the plant language for webhooks; shown to manage_notifications holders only */
    'notifications'    => ['group'=>'system','type'=>'link','icon'=>'🔔','title_key'=>'admin.tile.notifications','desc_key'=>'admin.tile.notifications_desc','href'=>'/_mgmt/notifications.php'],
    'production_lines' => ['group'=>'assets','type'=>'link','icon'=>'🏭','title_key'=>'admin.tile.workshops_lines','desc_key'=>'admin.tile.production_lines_desc','href'=>'/_mgmt/setup_workshops_lines.php',
                           'shared'=>['ppr', 'pcm']],
    'line_equip_audit' => ['group'=>'assets','type'=>'link','icon'=>'🔗','title_key'=>'admin.tile.line_equip_audit','desc_key'=>'admin.tile.line_equip_audit_desc','href'=>'/_mgmt/setup_line_equip_audit.php'],
    /* OP-86 phase D (2026-10-20): one PM setup tile, steps inside - the simple PM configurator is retired; its
       schedules are step 5. Same id as before, so a personal tile order keeps its place. */
    'pm_checklists'    => ['group'=>'maintenance','type'=>'link','icon'=>'🗓️','title_key'=>'admin.tile.pm_setup','desc_key'=>'admin.tile.pm_setup_desc','href'=>'/_eam/setup_vault_pm_actions.php',
                           'shared'=>['pcm']],
    /* OP-105: only a way to the plan; it is the PM calendar's year view and is changed there */
    'pm_plan'          => ['group'=>'maintenance','type'=>'link','icon'=>'📆','title_key'=>'admin.tile.pm_plan','desc_key'=>'admin.tile.pm_plan_desc','href'=>'/_maint/pm_plan.php'],
    'adhoc_wo'         => ['group'=>'maintenance','type'=>'modal','icon'=>'📝','title_key'=>'admin.tile.adhoc_wo','desc_key'=>'admin.tile.adhoc_wo_desc','modal'=>'addWOModal'],
    /* 'documents': moved to the equipment and tooling records (DR-07 A16) */
    'kpi_targets'      => ['group'=>'maintenance','type'=>'modal','icon'=>'📈','title_key'=>'admin.tile.kpi_targets','desc_key'=>'admin.tile.kpi_targets_desc','modal'=>'kpiModal'],
    'quick_resolve'    => ['group'=>'maintenance','type'=>'modal','icon'=>'⚡','title_key'=>'admin.tile.quick_resolve','desc_key'=>'admin.tile.quick_resolve_desc','modal'=>'quickResolveModal'],
    'ticket_workflow'  => ['group'=>'maintenance','type'=>'modal','icon'=>'🎫','title_key'=>'admin.tile.ticket_workflow','desc_key'=>'admin.tile.ticket_workflow_desc','modal'=>'ticketWorkflowModal'],
    'people_pickers'   => ['group'=>'people','type'=>'modal','icon'=>'👥','title_key'=>'admin.tile.people_pickers','desc_key'=>'admin.tile.people_pickers_desc','modal'=>'peoplePickerModal'],
    'schedule_manager' => ['group'=>'people','type'=>'link','icon'=>'📅','title_key'=>'admin.tile.schedule_setup','desc_key'=>'admin.tile.schedule_setup_desc','href'=>'/_mgmt/setup_schedule.php',
                           'shared'=>['pcm']],
    /* OP-86 phase C (2026-10-20): both moved to People & Competence; they apply to every module's sign-in, so the
       CMMS keeps them as link tiles (same ids, so a personal tile order keeps its place) */
    'mfa_config'       => ['group'=>'people','type'=>'link','icon'=>'👁️','title_key'=>'pcm.page.security','desc_key'=>'pcm.page.security_desc','href'=>'/_pcm/security.php',
                           'lives_key'=>'drawer.lives.pcm_access'],
    'agent_access'     => ['group'=>'people','type'=>'link','icon'=>'🤖','title_key'=>'pcm.page.agent_access','desc_key'=>'pcm.page.agent_access_desc','href'=>'/_pcm/agent_access.php',
                           'lives_key'=>'drawer.lives.pcm_access'],
    /* the two pages that sat in a link bar under the board, now tiles of the System group */
    'app_settings'     => ['group'=>'system','type'=>'link','icon'=>'⚙️','title_key'=>'admin.tile.app_settings','desc_key'=>'admin.tile.app_settings_where','href'=>'/_mgmt/app_settings.php'],
    'data_admin'       => ['group'=>'system','type'=>'link','icon'=>'🗄️','title_key'=>'admin.tile.data_admin','desc_key'=>'admin.tile.data_admin_desc','href'=>'/_mgmt/admin_backup.php'],
];
/* The drawer's groups, in display order (OP-86). Accent names are classes in css/wcc-drawer.css. */
$ADMIN_GROUPS = [
    'assets'      => ['icon' => '🏭', 'title_key' => 'admin.group.assets',      'hint_key' => 'admin.group.assets_hint',      'accent' => 'sky'],
    'maintenance' => ['icon' => '🛠️', 'title_key' => 'admin.group.maintenance', 'hint_key' => 'admin.group.maintenance_hint', 'accent' => 'amber'],
    'inventory'   => ['icon' => '📦', 'title_key' => 'admin.group.inventory',   'hint_key' => 'admin.group.inventory_hint',   'accent' => 'green'],
    'people'      => ['icon' => '👥', 'title_key' => 'admin.group.people',      'hint_key' => 'admin.group.people_hint',      'accent' => 'violet'],
    'system'      => ['icon' => '⚙️', 'title_key' => 'admin.group.system',      'hint_key' => 'admin.group.system_hint',      'accent' => 'slate'],
];
if (!invc_has_any_perm() || !invc_can_open_page($pdo)) {
    unset($ADMIN_TILES['inventory_checks']);   /* an admin without any check permission: no tile to a page that refuses them */
}
/* OP-99 A: a tile shows only to someone its page lets in (WCC_ADMIN_TILE_PERMS, inc/pcm_permissions.php). Inventory checks
   was decided above: its door has a time lock. */
foreach (array_keys($ADMIN_TILES) as $__tid) {
    if ($__tid !== 'inventory_checks' && !wcc_admin_tile_held((string)$__tid)) {
        unset($ADMIN_TILES[$__tid]);
    }
}

/* OP-99 A (David, 2026-11-04): "open the Admin Panel to anyone holding one of its tiles' permissions, showing only their
   tiles". manage_settings has the whole panel: its dialogs and every write below. Anyone else who holds a tile's permission
   (wcc_admin_panel_opens) gets a plain page of the tiles they hold, each a link to a page with its own require_perm().
   OP-44, the time-locked door (David, 2026-10-14), stands: someone who holds no such permission but may work on a check that
   is open and inside its time window is shown the Inventory checks tile and NOTHING else. This view is rendered here and the
   request ends here: every POST branch, GET handler, data query and modal below this block runs only for manage_settings,
   exactly as before. A non-admin's POST is refused outright (403) - there is nothing on this view to post - and so is a GET
   carrying any parameter but ?group= (a back link names one; ?delete_workshop=, ?msg= ...): a request naming a handler is
   answered as the refusal it is, not with a page. */
if (!can('manage_settings')) {
    $__door = wcc_admin_panel_opens();
    $__invcMode = invc_panel_mode($pdo);
    if ((!$__door && $__invcMode !== 'checks') || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || array_diff_key($_GET, ['group' => 1]) !== []) {
        require_perm('manage_settings');
    }
    if (!$__door) {
        $ADMIN_TILES = array_intersect_key($ADMIN_TILES, ['inventory_checks' => 1]);
    }
    $__invcUntil = $__door ? null : invc_access_until($pdo);
    $page_title = __('nav.admin_panel');
    $extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/inventory-checks.css')];
    require_once __DIR__ . '/../inc/head.php';
    include __DIR__ . '/../nav.php';
    ?>
<main class="dashboard-container pcm-wrap invc-panel-only">
    <header class="pcm-head">
        <h1>🛡️ <?= __e('nav.admin_panel') ?></h1>
        <p><?= $__door ? __e('admin.limited_intro') : ($__invcUntil !== null
            ? __e('invc.panel.limited_until', ['at' => wcc_date('j M Y H:i', (int)strtotime($__invcUntil))])
            : __e('invc.panel.limited')) ?></p>
    </header>
    <div class="pcm-grid">
        <?php foreach ($ADMIN_TILES as $__tid => $__tile): ?>
        <a class="pcm-tile" href="<?= htmlspecialchars((string)($__tile['href'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-tile-id="<?= htmlspecialchars((string)$__tid, ENT_QUOTES, 'UTF-8') ?>">
            <span class="icon" aria-hidden="true"><?= htmlspecialchars((string)($__tile['icon'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            <h3><?= __e((string)($__tile['title_key'] ?? '')) ?></h3>
            <p><?= __e((string)($__tile['desc_key'] ?? '')) ?></p>
        </a>
        <?php endforeach; ?>
    </div>
</main>
</body>
</html>
<?php
    exit;
}

// JSON API: save / reset the current user's board layout (fetch from the Edit Layout UI).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
    header('Content-Type: application/json');
    $body = json_decode(file_get_contents('php://input'), true);
    $action = $body['action'] ?? '';
    if (in_array($action, ['save_admin_layout', 'reset_admin_layout'], true)) {
        if (!wcc_csrf_valid($body['csrf'] ?? null)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => __('common.security_check')]);
            exit;
        }
        try {
            if ($action === 'save_admin_layout') {
                $order = $body['order'] ?? null;
                if (!is_array($order)) {
                    echo json_encode(['status' => 'error', 'message' => __('mgmt.admin_panel.layout_invalid')]);
                    exit;
                }
                // Whitelist against the registry, no duplicates, keep the given order.
                $clean = [];
                foreach ($order as $id) {
                    if (is_string($id) && isset($ADMIN_TILES[$id]) && !in_array($id, $clean, true)) {
                        $clean[] = $id;
                    }
                }
                if (count($clean) !== count($order)) {
                    echo json_encode(['status' => 'error', 'message' => __('mgmt.admin_panel.layout_unknown_tiles')]);
                    exit;
                }
                $pdo->prepare("UPDATE users SET admin_layout_json = ? WHERE user_id = ?")
                    ->execute([json_encode($clean), $_SESSION['user_id']]);
                echo json_encode(['status' => 'success', 'message' => __('mgmt.admin_panel.layout_saved')]);
            } else {
                $pdo->prepare("UPDATE users SET admin_layout_json = NULL WHERE user_id = ?")
                    ->execute([$_SESSION['user_id']]);
                echo json_encode(['status' => 'success', 'message' => __('api.msg.layout_reset_to_default')]);
            }
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => __('mgmt.admin_panel.layout_save_failed', ['error' => $e->getMessage()])]);
        }
        exit;
    }
    echo json_encode(['status' => 'error', 'message' => __('api.msg.unknown_action')]);
    exit;
}

// Resolve this user's tile order: saved order first (stale ids dropped),
// then any tiles missing from the saved list appended in registry order.
$tile_order = array_keys($ADMIN_TILES);
try {
    $st = $pdo->prepare("SELECT admin_layout_json FROM users WHERE user_id = ?");
    $st->execute([$_SESSION['user_id']]);
    $saved = json_decode($st->fetchColumn() ?: 'null', true);
    if (is_array($saved)) {
        $known = array_values(array_intersect($saved, array_keys($ADMIN_TILES)));
        $tile_order = array_merge($known, array_values(array_diff(array_keys($ADMIN_TILES), $known)));
    }
} catch (Exception $e) { /* column missing pre-migration → default order */ }

// Force "Coming Soon" placeholders to ALWAYS render at the very end,
// regardless of saved user layouts or future additions to the registry.
$functional = [];
$placeholders = [];
foreach ($tile_order as $tid) {
    if (str_starts_with($tid, 'placeholder_')) {
        $placeholders[] = $tid;
    } else {
        $functional[] = $tid;
    }
}
$tile_order = array_merge($functional, $placeholders);

try {
    /**
     * Every form POST to this page is token-checked here, once.
     *
     * Eight of the thirteen POST dispatchers below had no check of their own until
     * 2026-09-11: add_workshop, add_line, inventory part creation, edit_pm_checklist,
     * add_pm_checklist, add_pm_schedule, add_ad_hoc_wo and save_kpi_targets. One guard
     * above them all is the version a fourteenth dispatcher cannot forget, and it is
     * the pattern my_profile.php already uses.
     *
     * The JSON branch higher up validates its own token and exits before reaching here,
     * and the document upload form posts elsewhere with its own token, so neither is
     * double-checked.
     */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wcc_csrf_require();
    }

    /* OB1.5.0: the "refresh tickets" bulk rebuild is gone.

       It existed because reports were disk snapshots that went stale. They are now
       rendered from the database at the moment they are requested, so there is nothing
       to resynchronise - a report cannot disagree with the ticket it describes.

       Removing it also closes two findings outright rather than patching them:
         P2 - it ran two queries plus a file write per CLOSED ticket inside a single
              request (~1,650 queries and ~15 MB of writes at 826 tickets), and decided
              staleness with filemtime() vs closed_at on a host where PHP and MariaDB
              clocks differ by an hour.
         B3 - it interpolated ticket_id straight into both queries instead of binding.

       The POST handler is retained as a no-op redirect so an old bookmark or a stale
       form post lands on a message rather than falling through to the page body. */
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'refresh_tickets') {
        wcc_csrf_require();
        header("Location: /_mgmt/admin_panel.php?msg=" . urlencode(__('mgmt.admin_panel.reports_render_on_demand')));
        exit;
    }

    /* DR-07 A2 + D (David, 2026-10-21): the workshop and line handlers that stood here - add_workshop, add_line and the
       ?delete_workshop= / ?delete_line= deletes - had no form or link left, wrote no audit row, and deleted with none of
       the in-use checks (OP-90). Workshops and lines belong to Workshops & Lines (_mgmt/setup_workshops_lines.php). */
    /* DR-01 (David 2026-10-22): registering a part moved to the Parts page (_logi/setup_vault_parts.php, manage_inventory),
       through the one function REST uses (inc/parts_rules.php wcc_part_register). The dialog that stood here checked no
       token, cast every number, wrote no audit row and turned a duplicate code into an error page. */
    // Handle Ad-Hoc WO
    /* DR-07 A6 (2026-10-21): the ad-hoc work order goes through the one create function REST uses (inc/workorders.php):
       a real machine in service, a real date, an assignee the picker offers, a known checklist; audited. This handler
       used to check only that a title and a date were present. */
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_ad_hoc_wo') {
        require_once __DIR__ . '/../inc/workorders.php';
        $made = wcc_wo_create_adhoc($pdo, $_POST, (int)($_SESSION['user_id'] ?? 0), 'Admin Panel');
        if (!$made['ok']) {
            $_SESSION['admin_panel_refused'] = $made['message'];
            header("Location: /_mgmt/admin_panel.php?msg=adhoc_failed"); exit;
        }
        header("Location: /_mgmt/admin_panel.php?msg=adhoc_scheduled"); exit;
    }
    
    // Handle KPI Targets Form Submission
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_kpi_targets') {
        $calc_mode = $_POST['target_calc_mode'] ?? 'static';
        /* B3 (2026-10-20): in dynamic mode the dialog disables the static inputs, and a disabled input is not posted -
           so the old '?? 60 / 120 / 48' overwrote the static targets (still the fallback the KPI history uses) on
           every save. A target that was not posted keeps its stored value. */
        foreach (['target_mttd', 'target_mttr', 'target_mtbf'] as $tk) {
            if (isset($_POST[$tk]) && $_POST[$tk] !== '') {
                $pdo->prepare("UPDATE app_settings SET setting_value = ? WHERE setting_key = ?")->execute([(int)$_POST[$tk], $tk]);
            }
        }
        $pdo->prepare("UPDATE app_settings SET setting_value = ? WHERE setting_key = 'target_calc_mode'")->execute([$calc_mode]);

        // Which event classes count as a failure (for MTBF). Validate against the
        // known taxonomy so nothing arbitrary lands in the setting.
        $picked = array_values(array_intersect((array)($_POST['failure_classes'] ?? []), array_keys(WCC_EVENT_CLASSES)));
        if (empty($picked)) $picked = WCC_EVENT_CLASS_DEFAULT_FAILURES;   // never zero classes → MTBF would vanish
        $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('KPI','kpi_failure_classes',?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([json_encode($picked)]);

        header("Location: /_mgmt/admin_panel.php?msg=kpi_updated"); exit;
    }

    // ── Quick Resolve: the feature switch and the duration presets ──────────────
    // Everything is normalised through inc/quick_resolve.php before it is stored, so what
    // sits in app_settings is exactly what the page and the API will use - an admin never
    // ends up looking at a number the app quietly ignores.
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === 'save_quick_resolve') {
        require_once __DIR__ . '/../inc/quick_resolve.php';

        $enabled = isset($_POST['quick_resolve_enabled']) ? '1' : '0';

        $maxRaw = trim((string)($_POST['quick_resolve_max_minutes'] ?? ''));
        $max    = (ctype_digit($maxRaw) && (int)$maxRaw >= 1 && (int)$maxRaw <= WCC_QR_CEILING)
                ? (int)$maxRaw
                : (int)WCC_QR_DEFAULTS['quick_resolve_max_minutes'];

        $presets = wcc_quick_resolve_parse_presets((string)($_POST['quick_resolve_presets'] ?? ''), $max);

        $defRaw  = trim((string)($_POST['quick_resolve_default_minutes'] ?? ''));
        $default = (ctype_digit($defRaw) && (int)$defRaw >= 1 && (int)$defRaw <= $max)
                 ? (int)$defRaw
                 : $presets[0];
        if (!in_array($default, $presets, true)) { $presets[] = $default; sort($presets); }

        $upsert = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value)
                                 VALUES ('Maintenance', ?, ?)
                                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $upsert->execute(['quick_resolve_enabled',         $enabled]);
        $upsert->execute(['quick_resolve_max_minutes',     (string)$max]);
        $upsert->execute(['quick_resolve_presets',         implode(',', $presets)]);
        $upsert->execute(['quick_resolve_default_minutes', (string)$default]);

        header("Location: /_mgmt/admin_panel.php?msg=quick_resolve_saved"); exit;
    }

    /* ── Ticket workflow: one pass, two, or three with a supervisor sign-off ──────────
       CSRF is covered by the blanket guard above. The value is validated by the module that
       owns it rather than here, so the Admin panel and the endpoints cannot disagree about
       what a valid workflow is, and an unrecognised one is refused rather than rounded. */
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === 'save_ticket_workflow') {
        require_once __DIR__ . '/../inc/ticket_workflow.php';
        try {
            $saved = wcc_ticket_mode_set($pdo, $_POST['ticket_workflow_mode'] ?? null);
            header('Location: /_mgmt/admin_panel.php?msg=' . urlencode(
                __('mgmt.admin_panel.workflow_set', ['name' => __(WCC_TICKET_MODES[$saved]['name_key'])])));
        } catch (InvalidArgumentException $e) {
            header('Location: /_mgmt/admin_panel.php?msg=' . urlencode(
                __('mgmt.admin_panel.workflow_unknown')));
        }
        exit;
    }

    /* ── Repair start limit (OP-71, David 2026-10-21): how far before the report a repair may start. On the Ticket
       workflow card, manage_settings; validated and audited by inc/ticket_backfill.php, an unknown value refused. */
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === 'save_start_limit') {
        require_once __DIR__ . '/../inc/ticket_backfill.php';
        try {
            wcc_start_limit_set_site($pdo, $_POST['ticket_start_limit'] ?? null);
            header('Location: /_mgmt/admin_panel.php?msg=start_limit_saved');
        } catch (InvalidArgumentException $e) {
            header('Location: /_mgmt/admin_panel.php?msg=start_limit_invalid');
        }
        exit;
    }

    /* ── People pickers: who appears in each person dropdown (E7) ──────────────────
       Stored as one JSON row and normalised by inc/people.php before it is written, so what
       is saved is exactly what the pickers will use. A picker with nothing selected is NOT
       stored - an empty audience is the failure that made ticket registration impossible in
       a browser, and it is not something an admin should be able to configure by accident. */
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === 'save_people_pickers') {
        wcc_csrf_require();
        $posted = [];
        foreach (array_keys(WCC_PEOPLE_AUDIENCES) as $aud) {
            $posted[$aud] = [
                'perms'         => (array)($_POST['pp_perms'][$aud] ?? []),
                'include_roles' => (array)($_POST['pp_include'][$aud] ?? []),
                'exclude_roles' => (array)($_POST['pp_exclude'][$aud] ?? []),
            ];
        }
        wcc_people_save_picker_config($pdo, $posted);
        header("Location: /_mgmt/admin_panel.php?msg=people_pickers_saved"); exit;
    }

    // ── Inventory Health config: warning band % + per-part lifecycle ──────────
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === 'save_inventory_health') {
        wcc_csrf_require();
        $pct = max(0, min(200, (int)($_POST['stock_warn_pct'] ?? 25)));
        // upsert without needing a migration
        $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Inventory','stock_warn_pct',?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$pct]);
        header("Location: /_mgmt/admin_panel.php?msg=inv_health_saved#top"); exit;
    }
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === 'set_part_lifecycle') {
        wcc_csrf_require();
        if (!can('manage_inventory')) {   /* DR-01 (David 2026-10-22): a part's lifecycle follows manage_inventory, as on the Parts page */
            header("Location: /_mgmt/admin_panel.php?msg=lifecycle_failed#top"); exit;
        }
        $pid    = (int)($_POST['part_id'] ?? 0);
        $status = $_POST['lifecycle_status'] ?? 'Active';
        if (in_array($status, ['Active', 'Phasing Out', 'Obsolete'], true) && $pid > 0) {
            /* DR-01 B4: the Parts page's own retire / restore / update, so this change is audited like every other
               (it wrote nothing to the audit log before) */
            require_once __DIR__ . '/../inc/parts_rules.php';
            $curLife = $pdo->prepare('SELECT lifecycle_status FROM inventory_parts WHERE part_id = ?');
            $curLife->execute([$pid]);
            $was = $curLife->fetchColumn();
            /* what the shared functions answer is reported (2026-10-21: it always said saved); the same status again is
               a no-op, not a refusal */
            $lifeRefused = false;
            if ($was === false) {
                $lifeRefused = true;
            } elseif ($status === 'Obsolete') {
                $lifeRefused = $was !== 'Obsolete' && wcc_part_retire($pdo, $pid, ' (Inventory Health)') !== null;
            } elseif ($was === 'Obsolete') {
                $lifeRefused = wcc_part_restore($pdo, $pid, ['lifecycle_status' => $status], ' (Inventory Health)') !== null;
            } else {
                $lifeRefused = !wcc_part_update($pdo, $pid, ['lifecycle_status' => $status], ' (Inventory Health)')['ok'];
            }
            if ($lifeRefused) {
                header("Location: /_mgmt/admin_panel.php?msg=lifecycle_failed#top"); exit;
            }
        }
        header("Location: /_mgmt/admin_panel.php?msg=lifecycle_saved#top"); exit;
    }


    // stock_warn_pct default (upsert-on-read, same pattern as the KPI block below)
    $invHealth = ['stock_warn_pct' => '25'];
    $st = $pdo->prepare("SELECT setting_value FROM app_settings WHERE category='Inventory' AND setting_key='stock_warn_pct'");
    $st->execute();
    if ($st->rowCount() === 0) {
        $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Inventory','stock_warn_pct','25')")->execute();
    } else {
        $invHealth['stock_warn_pct'] = $st->fetchColumn();
    }
    // Parts for the lifecycle manager (all, with current status).
    $invParts = $pdo->query("SELECT part_id, internal_code, part_name, stock_level, minimum_threshold, lifecycle_status
                             FROM inventory_parts ORDER BY part_name ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Load Quick Resolve settings for its modal (same reader the page and API use)
    require_once __DIR__ . '/../inc/quick_resolve.php';
    $qrSettings = wcc_quick_resolve_settings($pdo);

    /* The ticket workflow, and what changing it would cost. The stranded count is computed by
       the same function the hub and the tests use, so the warning cannot promise one thing and
       the hub show another. */
    require_once __DIR__ . '/../inc/ticket_workflow.php';
    require_once __DIR__ . '/../inc/ticket_backfill.php';
    $startLimit = wcc_start_limit_site($pdo);
    $startLimitOverrides = (int)$pdo->query('SELECT COUNT(*) FROM equipment WHERE start_limit IS NOT NULL AND deleted_at IS NULL')->fetchColumn();
    $wfMode   = wcc_ticket_mode($pdo);
    $wfLive   = $pdo->query("SELECT ticket_id, status FROM active_tickets
                             WHERE status IN ('OPEN','ESCALATED','PENDING','HOLD')")->fetchAll(PDO::FETCH_ASSOC);
    $wfInFlight = count($wfLive);
    $wfStranded = [];
    foreach (array_keys(WCC_TICKET_MODES) as $__m) {
        $n = 0;
        foreach ($wfLive as $__t) { if (wcc_ticket_stranded($__t, $__m) !== null) { $n++; } }
        $wfStranded[$__m] = $n;
    }

    // Load KPI Targets for Modal
    $kpi_defaults = ['target_calc_mode' => 'static', 'target_mttd' => '60', 'target_mttr' => '120', 'target_mtbf' => '48'];
    $kpi_settings = [];
    foreach ($kpi_defaults as $key => $default) {
        $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        if ($stmt->rowCount() == 0) {
            $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('KPI', ?, ?)")->execute([$key, $default]);
            $kpi_settings[$key] = $default;
        } else {
            $kpi_settings[$key] = $stmt->fetchColumn();
        }
    }

    // Which event classes currently count as a failure (for the checkboxes).
    $kpi_failure_classes = wcc_kpi_failure_classes($pdo);
    // Seed the setting on first view so the row exists for the UI.
    $hasFC = $pdo->prepare("SELECT 1 FROM app_settings WHERE setting_key='kpi_failure_classes'");
    $hasFC->execute();
    if ($hasFC->rowCount() === 0) {
        $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('KPI','kpi_failure_classes',?)")
            ->execute([json_encode($kpi_failure_classes)]);
    }

    // Fetch data for modals
    $workshops    = $pdo->query("SELECT * FROM workshops ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $lines        = $pdo->query("SELECT l.*, w.name as workshop_name FROM production_lines l JOIN workshops w ON l.workshop_id = w.workshop_id ORDER BY w.name ASC, l.name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $all_equipment= $pdo->query("SELECT equip_id as equipment_id, equip_name as name, workshop_id, line_id FROM equipment ORDER BY equip_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    /* Ad-hoc work-order assignee (E7): a configurable audience instead of `role_level >= 2`. */
    $all_techs    = wcc_people_rows_for_audience($pdo, 'wo.assignee') ?? [];
    usort($all_techs, static fn($a, $b) => strcmp($a['badge_number'], $b['badge_number']));
    /* People-picker configuration, with the CURRENT match count per picker: an admin editing
       an audience needs to see how many people it resolves to, or the only feedback is a
       dropdown somewhere else being empty. */
    $pp_config    = wcc_people_picker_config($pdo);
    $pp_counts    = [];
    foreach (array_keys(WCC_PEOPLE_AUDIENCES) as $aud) {
        $pp_counts[$aud] = count(wcc_people_rows_for_audience($pdo, $aud) ?? []);
    }
    $pp_roles     = $pdo->query('SELECT role_level, name FROM role_definitions ORDER BY role_level')->fetchAll(PDO::FETCH_ASSOC);
    $pm_schedules = $pdo->query("SELECT p.*, e.equip_name as equipment_name, u.badge_number as assigned_user FROM pm_schedules p LEFT JOIN equipment e ON p.equipment_id = e.equip_id LEFT JOIN users u ON p.assigned_to = u.user_id ORDER BY p.title ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Fetch existing PM checklists
    $all_checklists_raw = $pdo->query("SELECT * FROM pm_checklists ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC);
    $all_checklists = [];
    foreach($all_checklists_raw as $cl) {
        $cl['items'] = $pdo->query("SELECT task_desc, expected_time_mins FROM pm_checklist_items WHERE checklist_id = " . intval($cl['checklist_id']) . " ORDER BY item_id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $all_checklists[] = $cl;
    }


} catch (PDOException $e) { wcc_user_error(__('error.load.admin_panel'), $e->getMessage()); }
?>
<?php
$page_title = __('nav.admin_panel');
/* OP-86: the drawer's stylesheet and script */
require_once __DIR__ . '/../inc/drawer.php';
$__drawer_assets = wcc_drawer_assets();
$extra_css = array_merge($extra_css ?? [], $__drawer_assets['css'], [wcc_asset('/css/pm-levels.css')]);
require_once __DIR__ . '/../inc/pm_levels.php';   /* OP-106: the ad-hoc order's level and its preview */
$extra_head = ($extra_head ?? '') . '<script src="' . htmlspecialchars(wcc_asset('/js/pm-preview.js'), ENT_QUOTES, 'UTF-8') . '" nonce="' . WCC_CN . '" defer></script>' . "\n";
$extra_head = $extra_head . $__drawer_assets['head'];
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .setting-card {
            background: var(--panel-bg);
            backdrop-filter: blur(15px);
            -webkit-backdrop-filter: blur(15px);
            border: 1px solid var(--panel-border);
            padding: 30px;
            border-radius: 24px;
            box-shadow: 0 10px 30px 0 rgba(0,0,0,0.5);
            text-align: center;
            transition: transform 0.4s cubic-bezier(0.175,0.885,0.32,1.275), box-shadow 0.3s ease, border 0.3s ease;
            text-decoration: none;
            color: var(--text-primary);
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            height: 200px;
            cursor: pointer;
        }
        .setting-card:hover {
            transform: translateY(-8px);
            border: 1px solid var(--panel-border-top);
            box-shadow: 0 20px 40px 0 rgba(0,0,0,0.2);
        }
        .setting-card h3 { color: var(--text-accent); margin-top: 15px; margin-bottom: 5px; font-size: 1.4em; }
        .setting-card p  { color: var(--text-secondary); font-size: 0.9em; margin: 0; }
        .panel-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-top: 30px; }
        /* Edit-layout mode: tiles become drag handles, clicks are suppressed */
        .panel-grid.editing .setting-card { cursor: grab !important; outline: 2px dashed var(--text-accent); outline-offset: -2px; opacity: 1 !important; }
        .panel-grid.editing .setting-card:active { cursor: grabbing !important; }
        .panel-grid.editing .setting-card:hover { transform: none; }
        .setting-card.dragging { opacity: 0.45 !important; }
        .enterprise-modal { width: 900px !important; max-width: 95% !important; }
        .form-section { margin-top: 20px; padding-top: 10px; border-top: 1px solid var(--panel-border); }
        .form-section h3 { color: var(--text-accent); margin-bottom: 15px; font-size: 1.1em; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .grid-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 15px; }
        .settings-link-bar {
            margin-top: 30px; padding: 16px 24px;
            background: var(--panel-bg); border: 1px solid var(--panel-border);
            border-radius: 14px; display: flex; align-items: center; justify-content: space-between;
        }
        .settings-link-bar span { color: var(--text-secondary); font-size: 0.9em; }
        .settings-link-bar a {
            display: inline-flex; align-items: center; gap: 8px;
            color: var(--text-accent); text-decoration: none; font-weight: 600; font-size: 0.9em;
            padding: 8px 16px; border: 1px solid var(--text-accent); border-radius: 8px; transition: background 0.2s, color 0.2s;
        }
        .settings-link-bar a:hover { background: var(--text-accent); color: #0f172a; }
    </style>
<?php include __DIR__ . '/../nav.php'; ?>
<?php require_once __DIR__ . '/../rbac.php'; ?>
<?php
/* OP-86: the drawer chooses which group of tiles the grid shows. It sits outside <main>: the container's
   backdrop-filter would clip its fixed backdrop. */
$__drawer_tools = [];
foreach ($tile_order as $__tid) {
    if (isset($ADMIN_TILES[$__tid]['group'])) { $__drawer_tools[$__tid] = $ADMIN_TILES[$__tid]; }
}
echo wcc_drawer_render('cmms', $ADMIN_GROUPS, $__drawer_tools, 'panelGrid');
/* The link mark (OP-86), explained on hover: "Also used by ..." on a CMMS tool another module uses too, or "Lives in
   ..." on a tool another module owns that the CMMS links to (lives_key) */
$__module_names = ['ppr' => __('hub.dial.ppr_name'), 'ppcl' => __('hub.dial.ppcl_name'), 'pcm' => __('hub.dial.pcm_name')];
$__shared_title = static function (array $tile) use ($__module_names): string {
    if (!empty($tile['lives_key'])) { return __((string)$tile['lives_key']); }
    $names = array_map(static fn(string $m): string => $__module_names[$m] ?? $m, (array)($tile['shared'] ?? []));
    return __('drawer.shared_here', ['modules' => implode(', ', $names)]);
};
?>

<main class="dashboard-container">
<?php if (!empty($_GET['msg'])): ?>
<script nonce="<?= WCC_CN ?>">
    document.addEventListener('DOMContentLoaded', function() {
        if(typeof showToast === 'function') {
            showToast(<?= json_encode(urldecode((string)($_GET['msg'] ?? '')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, 'success');
            // Clean URL to prevent re-triggering on manual refresh
            window.history.replaceState({}, document.title, window.location.pathname);
        }
    });
</script>
<?php endif; ?>
    <div class="page-header">
        <h1>🛡️ <?= __e('nav.admin_panel') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center;">
            <button type="button" id="editLayoutBtn" class="btn" data-cn="<?= WCC_CN ?>" data-on-click="enterLayoutEdit()">✏️ <?= __e('admin.edit_layout') ?></button>
            <div id="layoutEditControls" data-cn="<?= WCC_CN ?>" data-css="display:none; gap:10px; align-items:center;">
                <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em;"><?= __e('admin.drag_hint') ?></span>
                <button type="button" class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-on-click="saveLayout()">💾 <?= __e('admin.save_layout') ?></button>
                <button type="button" class="btn" data-cn="<?= WCC_CN ?>" data-on-click="resetLayout()">↺ <?= __e('admin.reset_layout') ?></button>
                <button type="button" class="btn" data-cn="<?= WCC_CN ?>" data-on-click="location.reload()"><?= __e('btn.cancel') ?></button>
            </div>
    <?= wcc_demo_notice(__('mgmt.admin_panel.demo_notice')) ?>
        </div>
    </div>

    <div class="panel-grid" id="panelGrid">
        <?php foreach ($tile_order as $tid): $tile = $ADMIN_TILES[$tid];
            $__grp = htmlspecialchars((string)$tile['group'], ENT_QUOTES, 'UTF-8');
            $__sh = !empty($tile['shared']) || !empty($tile['lives_key']); ?>
        <?php if ($tile['type'] === 'link'): ?>
        <a href="<?= htmlspecialchars((string)($tile['href']), ENT_QUOTES, 'UTF-8') ?>" class="setting-card<?= $__sh ? ' wcc-drawer-shared' : '' ?>" data-tile-id="<?= htmlspecialchars((string)($tid), ENT_QUOTES, 'UTF-8') ?>" data-drawer-group="<?= $__grp ?>">
            <?php if ($__sh): ?><span class="wcc-drawer-shared-mark" title="<?= htmlspecialchars($__shared_title($tile), ENT_QUOTES, 'UTF-8') ?>">🔗<span class="visually-hidden"> <?= htmlspecialchars($__shared_title($tile), ENT_QUOTES, 'UTF-8') ?></span></span><?php endif; ?>
            <div data-cn="<?= WCC_CN ?>" data-css="font-size:3em;"><?= htmlspecialchars((string)($tile['icon']), ENT_QUOTES, 'UTF-8') ?></div>
            <h2 data-cn="<?= WCC_CN ?>" data-css="font-size:1em;"><?= __e($tile['title_key']) ?></h2>
            <p><?= __e($tile['desc_key']) ?></p>
        </a>
        <?php elseif ($tile['type'] === 'modal'): ?>
        <div class="setting-card<?= $__sh ? ' wcc-drawer-shared' : '' ?>" data-tile-id="<?= htmlspecialchars((string)($tid), ENT_QUOTES, 'UTF-8') ?>" data-drawer-group="<?= $__grp ?>" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('<?= htmlspecialchars((string)($tile['modal']), ENT_QUOTES, 'UTF-8') ?>').style.display='flex'">
            <?php if ($__sh): ?><span class="wcc-drawer-shared-mark" title="<?= htmlspecialchars($__shared_title($tile), ENT_QUOTES, 'UTF-8') ?>">🔗<span class="visually-hidden"> <?= htmlspecialchars($__shared_title($tile), ENT_QUOTES, 'UTF-8') ?></span></span><?php endif; ?>
            <div data-cn="<?= WCC_CN ?>" data-css="font-size:3em;"><?= htmlspecialchars((string)($tile['icon']), ENT_QUOTES, 'UTF-8') ?></div>
            <h2 data-cn="<?= WCC_CN ?>" data-css="font-size:1em;"><?= __e($tile['title_key']) ?></h2>
            <p><?= __e($tile['desc_key']) ?></p>
        </div>
        <?php endif; ?>
        <?php endforeach; ?>
    </div>
</main>

<!-- Inventory Health Modal — warning band + per-part lifecycle -->
<div id="invHealthModal" class="modal">
  <!-- explicit width: .modal-content is fixed at 400px, so max-width alone can't widen it -->
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width:min(720px, 94vw); max-width:none;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('invHealthModal').style.display='none'">&times;</span>
    <h2 data-cn="<?= WCC_CN ?>" data-css="margin:0 0 6px 0; font-size:1.15em; color:var(--text-primary);">🩺 <?= __e('admin.section.inv_health') ?></h2>
    <p data-cn="<?= WCC_CN ?>" data-css="margin:0 0 18px 0; color:var(--text-secondary); font-size:0.9em;">
        <?= __e('mgmt.admin_panel.controls_the_stock_status_badges') ?>
    </p>

    <!-- Warning band -->
    <form method="POST" action="/_mgmt/admin_panel.php" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:22px; padding:14px; background:var(--surface-1); border:1px solid var(--panel-border); border-radius:var(--radius-md,8px);">
        <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
        <input type="hidden" name="action" value="save_inventory_health">
        <label data-cn="<?= WCC_CN ?>" data-css="display:block; font-weight:700; color:var(--text-primary); margin-bottom:6px;"><?= __e('mgmt.admin_panel.warning_band') ?></label>
        <p data-cn="<?= WCC_CN ?>" data-css="margin:0 0 10px 0; color:var(--text-secondary); font-size:0.85em;">
            <?= __('mgmt.admin_panel.how_far_above_the_minimum') ?>
        </p>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px;">
            <input type="number" name="stock_warn_pct" min="0" max="200" value="<?= htmlspecialchars((string)$invHealth['stock_warn_pct']) ?>"
                   data-cn="<?= WCC_CN ?>" data-css="width:90px; padding:8px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary);">
            <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);"><?= __e('mgmt.admin_panel.pct_above_minimum') ?></span>
            <button type="submit" class="pill-btn pill-success pill-sm" data-cn="<?= WCC_CN ?>" data-css="margin-left:auto;"><?= __e('mgmt.admin_panel.save_band') ?></button>
        </div>
        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:8px; font-size:0.8em; color:var(--text-muted);">
            <?= __e('mgmt.admin_panel.example_at_25_a_part') ?>
        </div>
    </form>

    <!-- Per-part lifecycle -->
    <label data-cn="<?= WCC_CN ?>" data-css="display:block; font-weight:700; color:var(--text-primary); margin-bottom:6px;"><?= __e('mgmt.admin_panel.part_lifecycle') ?></label>
    <p data-cn="<?= WCC_CN ?>" data-css="margin:0 0 10px 0; color:var(--text-secondary); font-size:0.85em;">
        <?= __('mgmt.admin_panel.marking_a_part_phasing_out') ?>
    </p>
    <input type="search" id="invLifeSearch" placeholder="<?= __e('admin.filter_parts') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="wccFilterLifeRows(this.value)"
           data-css="width:100%; padding:8px 10px; margin-bottom:10px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary);">
    <div data-cn="<?= WCC_CN ?>" data-css="max-height:320px; overflow-y:auto; border:1px solid var(--panel-border); border-radius:8px;">
        <table class="data-table" data-cn="<?= WCC_CN ?>" data-css="width:100%; font-size:0.9em;">
            <thead><tr>
                <th data-cn="<?= WCC_CN ?>" data-css="position:sticky; top:0; background:var(--modal-bg);"><?= __e('mgmt.admin_panel.part') ?></th>
                <th data-cn="<?= WCC_CN ?>" data-css="position:sticky; top:0; background:var(--modal-bg); width:90px;"><?= __e('th.stock') ?></th>
                <th data-cn="<?= WCC_CN ?>" data-css="position:sticky; top:0; background:var(--modal-bg); width:190px;"><?= __e('mgmt.admin_panel.lifecycle') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($invParts as $p): ?>
                <tr class="inv-life-row" data-search="<?= htmlspecialchars(strtolower($p['part_name'] . ' ' . $p['internal_code'])) ?>">
                    <td>
                        <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars((string)$p['part_name']) ?></strong><br>
                        <span data-cn="<?= WCC_CN ?>" data-css="font-family:monospace; color:var(--text-muted); font-size:0.85em;"><?= htmlspecialchars((string)$p['internal_code']) ?></span>
                    </td>
                    <td data-cn="<?= WCC_CN ?>" data-css="<?= $p['stock_level'] <= $p['minimum_threshold'] ? 'color:var(--danger); font-weight:bold;' : '' ?>">
                        <?= (int)$p['stock_level'] ?> / <?= (int)$p['minimum_threshold'] ?>
                    </td>
                    <td>
                        <?php if (!can('manage_inventory')): /* DR-01: the lifecycle follows manage_inventory */ ?>
                        <?= htmlspecialchars(__enum('inv.lifecycle', (string)($p['lifecycle_status'] ?? 'Active')), ENT_QUOTES, 'UTF-8') ?>
                        <?php else: ?>
                        <form method="POST" action="/_mgmt/admin_panel.php" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:6px; align-items:center; margin:0;">
                            <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
                            <input type="hidden" name="action" value="set_part_lifecycle">
                            <input type="hidden" name="part_id" value="<?= (int)$p['part_id'] ?>">
                            <select name="lifecycle_status" data-cn="<?= WCC_CN ?>" data-on-change="this.form.requestSubmit()"
                                    data-css="flex:1; padding:5px; border-radius:5px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary); font-size:0.85em;">
                                <?php foreach (['Active','Phasing Out','Obsolete'] as $opt): ?>
                                    <option value="<?= htmlspecialchars((string)($opt), ENT_QUOTES, 'UTF-8') ?>" <?= ($p['lifecycle_status'] ?? 'Active') === $opt ? 'selected' : '' ?>><?= htmlspecialchars(__enum('inv.lifecycle', (string)$opt), ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div id="invLifeNoMatch" data-cn="<?= WCC_CN ?>" data-css="display:none; padding:10px; color:var(--text-muted); font-style:italic;"><?= __e('mgmt.admin_panel.no_part_matches') ?></div>
  </div>
</div>
<script nonce="<?= WCC_CN ?>">
function wccFilterLifeRows(q) {
    q = (q || '').toLowerCase().trim();
    var shown = 0;
    document.querySelectorAll('.inv-life-row').forEach(function (r) {
        var hit = !q || (r.dataset.search || '').indexOf(q) > -1;
        r.style.display = hit ? '' : 'none';
        if (hit) shown++;
    });
    var nm = document.getElementById('invLifeNoMatch');
    if (nm) nm.style.display = shown ? 'none' : 'block';
}
</script>

<!-- DR-07 A16 (2026-10-21): the Documents dialog that stood here moved to each record (_eam/equipment.php, _eam/toolings.php), for the vault's permission -->


<!-- Ad-Hoc WO Modal -->
<div id="addWOModal" class="modal">
  <div class="modal-content enterprise-modal" data-cn="<?= WCC_CN ?>" data-css="width:700px;max-width:95%;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('addWOModal').style.display='none'">&times;</span>
    <h2>📝 <?= __e('admin.section.adhoc_wo') ?> <button type="button" class="pill-btn pill-outline pill-sm" data-cn="<?= WCC_CN ?>" data-css="margin-left: 10px; border-radius: 50%; width: 30px; height: 30px; padding: 0;" data-on-click="openHelpModal()" title="<?= __e('mgmt.admin_panel.help_guide') ?>">?</button></h2>
    <form method="POST">
        <input type="hidden" name="action" value="add_ad_hoc_wo">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <div data-cn="<?= WCC_CN ?>" data-css="display:grid;grid-template-columns:1fr 1fr;gap:15px;margin-top:20px;">
            <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none;margin:0;padding:0;">
                <label><?= __e('mgmt.admin_panel.title_2') ?></label>
                <input type="text" name="title" required data-cn="<?= WCC_CN ?>" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;">
                <label><?= __e('mgmt.admin_panel.description') ?></label>
                <textarea name="description" rows="3" data-cn="<?= WCC_CN ?>" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;"></textarea>
                <label><?= __e('mgmt.admin_panel.workshop') ?></label>
                <select id="wo_workshop" data-cn="<?= WCC_CN ?>" data-on-change="updateWOLine()" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;">
                    <option value=""><?= __e('mgmt.admin_panel.all_workshops') ?></option>
                    <?php foreach($workshops as $w): ?>
                        <option value="<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$w['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label><?= __e('mgmt.admin_panel.production_line') ?></label>
                <select id="wo_line" data-cn="<?= WCC_CN ?>" data-on-change="updateWOEquipment()" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;">
                    <option value=""><?= __e('mgmt.admin_panel.all_lines') ?></option>
                </select>
            </div>
            <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none;margin:0;padding:0;">
                <label><?= __e('mgmt.admin_panel.target_equipment') ?></label>
                <select name="equipment_id" id="wo_equipment" required data-cn="<?= WCC_CN ?>" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;">
                    <option value=""><?= __e('mgmt.admin_panel.select_equipment') ?></option>
                    <?php foreach($all_equipment as $eq): ?>
                        <option value="<?= htmlspecialchars((string)($eq['equipment_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$eq['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label><?= __e('mgmt.admin_panel.assigned_to') ?></label>
                <select name="assigned_to" data-cn="<?= WCC_CN ?>" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;">
                    <option value=""><?= __e('mgmt.admin_panel.unassigned') ?></option>
                    <?php foreach($all_techs as $t): ?>
                        <option value="<?= htmlspecialchars((string)($t['user_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($t['badge_number'] ?? 'IB-?????') ?> (<?= htmlspecialchars((string)$t['username']) ?>)</option>
                    <?php endforeach; ?>
                </select>
                <label for="wo_adhoc_level"><?= __e('pm_levels.level_optional') ?></label>
                <select name="level_id" id="wo_adhoc_level" data-cn="<?= WCC_CN ?>" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;">
                    <option value=""><?= __e('mgmt.app_settings.none_inherit_from_checklist') ?></option>
                    <?php foreach (wcc_pm_levels($pdo) as $lv): ?><option value="<?= $lv['id'] ?>"><?= htmlspecialchars((string)$lv['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                </select>
                <label for="wo_adhoc_checklist"><?= __e('mgmt.admin_panel.attach_checklist_optional') ?></label>
                <select name="checklist_id" id="wo_adhoc_checklist" data-cn="<?= WCC_CN ?>" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;">
                    <option value=""><?= __e('mgmt.admin_panel.no_checklist') ?></option>
                    <?php foreach($all_checklists as $cl): ?>
                        <option value="<?= htmlspecialchars((string)($cl['checklist_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$cl['title']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label><?= __e('mgmt.admin_panel.scheduled_date') ?></label>
                <input type="date" name="scheduled_date" required data-cn="<?= WCC_CN ?>" data-css="width:100%;box-sizing:border-box;margin-bottom:10px;">
            </div>
        </div>
        <div class="pm-preview" data-pm-preview data-machine="#wo_equipment" data-level="#wo_adhoc_level" data-checklist="#wo_adhoc_checklist" hidden></div>
        <button type="submit" class="pill-btn pill-info pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:20px;">+ <?= __e('mgmt.admin_panel.create_work_order') ?></button>
    </form>
  </div>
</div>


<!-- People Pickers Modal (E7) -->
<div id="peoplePickerModal" class="modal">
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width:min(900px, 96vw); max-width:none;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('peoplePickerModal').style.display='none'">&times;</span>
    <h2>👥 <?= __e('mgmt.admin_panel.people_pickers') ?></h2>
    <form method="POST">
      <input type="hidden" name="action" value="save_people_pickers">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none;margin-top:0;padding-top:0;">
        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.9em; margin-bottom:18px;">
          <?= __('mgmt.admin_panel.every_dropdown_that_asks_for') ?>
        </p>
        <?php foreach (WCC_PEOPLE_AUDIENCE_LABELS as $aud => $meta):
              $rule = $pp_config[$aud] ?? ['perms'=>[], 'include_roles'=>[], 'exclude_roles'=>[]]; ?>
        <details data-cn="<?= WCC_CN ?>" data-css="border:1px solid var(--border-color); border-radius:10px; padding:12px 14px; margin-bottom:14px;">
          <summary data-cn="<?= WCC_CN ?>" data-css="cursor:pointer; font-weight:bold; color:var(--text-primary);">
            <?= __e($meta[0]) ?>
            <span data-cn="<?= WCC_CN ?>" data-css="font-weight:normal; color:var(--text-secondary);">
              — <?= htmlspecialchars(__n('mgmt.admin_panel.people_match_now', (int)$pp_counts[$aud])) ?>
            </span>
          </summary>
          <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em; margin:8px 0 12px;"><?= __e($meta[1]) ?></p>

          <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; text-transform:uppercase; letter-spacing:.05em; color:var(--text-secondary); margin-bottom:6px;"><?= __e('mgmt.admin_panel.qualifying_permissions') ?></div>
          <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(auto-fill, minmax(230px, 1fr)); gap:4px 14px; max-height:190px; overflow:auto; padding:6px; border:1px solid var(--border-color); border-radius:8px;">
            <?php foreach (PERMISSION_LABELS as $pk => $pl): ?>
            <label data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:7px; align-items:flex-start; font-size:0.85em; cursor:pointer;">
              <input type="checkbox" name="pp_perms[<?= htmlspecialchars($aud) ?>][]" value="<?= htmlspecialchars($pk) ?>"
                     <?= in_array($pk, $rule['perms'], true) ? 'checked' : '' ?>>
              <span><?= htmlspecialchars(wcc_perm_label((string)$pk)) ?>
                <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);">(<?= htmlspecialchars(wcc_perm_group((string)$pl['group'])) ?>)</span>
              </span>
            </label>
            <?php endforeach; ?>
          </div>

          <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-top:12px;">
            <div>
              <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; text-transform:uppercase; letter-spacing:.05em; color:var(--text-secondary); margin-bottom:6px;"><?= __e('mgmt.admin_panel.always_include_roles') ?></div>
              <?php foreach ($pp_roles as $r): ?>
              <label data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:7px; font-size:0.85em; cursor:pointer;">
                <input type="checkbox" name="pp_include[<?= htmlspecialchars($aud) ?>][]" value="<?= (int)$r['role_level'] ?>"
                       <?= in_array((int)$r['role_level'], $rule['include_roles'], true) ? 'checked' : '' ?>>
                <span>L<?= (int)$r['role_level'] ?> <?= htmlspecialchars((string)$r['name']) ?></span>
              </label>
              <?php endforeach; ?>
            </div>
            <div>
              <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; text-transform:uppercase; letter-spacing:.05em; color:var(--text-secondary); margin-bottom:6px;"><?= __e('mgmt.admin_panel.never_include_roles') ?></div>
              <?php foreach ($pp_roles as $r): ?>
              <label data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:7px; font-size:0.85em; cursor:pointer;">
                <input type="checkbox" name="pp_exclude[<?= htmlspecialchars($aud) ?>][]" value="<?= (int)$r['role_level'] ?>"
                       <?= in_array((int)$r['role_level'], $rule['exclude_roles'], true) ? 'checked' : '' ?>>
                <span>L<?= (int)$r['role_level'] ?> <?= htmlspecialchars((string)$r['name']) ?></span>
              </label>
              <?php endforeach; ?>
            </div>
          </div>
        </details>
        <?php endforeach; ?>
        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.82em;">
          <?= __e('mgmt.admin_panel.a_picker_left_with_no') ?>
        </p>
      </div>
      <button type="submit" class="btn-primary" data-cn="<?= WCC_CN ?>" data-css="width:100%; margin-top:8px;"><?= __e('mgmt.admin_panel.save_people_pickers') ?></button>
    </form>
  </div>
</div>

<!-- Quick Resolve Modal -->
<div id="quickResolveModal" class="modal">
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width:min(680px, 94vw); max-width:none;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('quickResolveModal').style.display='none'">&times;</span>
    <h2>⚡ <?= __e('admin.section.quick_resolve') ?></h2>
    <form method="POST">
        <input type="hidden" name="action" value="save_quick_resolve">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none;margin-top:0;padding-top:0;">
            <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size: 0.9em; margin-bottom: 18px;">
                <?= __('mgmt.admin_panel.quick_resolve_logs_a_minor') ?>
            </p>

            <label data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px; margin-bottom:20px; cursor:pointer;">
                <input type="checkbox" name="quick_resolve_enabled" value="1" <?= $qrSettings['enabled'] ? 'checked' : '' ?>
                       data-cn="<?= WCC_CN ?>" data-css="width:20px; height:20px; accent-color: var(--text-accent); cursor:pointer; flex-shrink:0;">
                <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary); font-weight:bold;"><?= __e('mgmt.admin_panel.enable_quick_resolve') ?></span>
            </label>
            <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size: 0.85em; margin: -12px 0 20px 30px;">
                <?= __e('mgmt.admin_panel.when_off_the_hub_tile') ?>
            </p>

            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 18px;">
                <label for="qr_presets_input" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-bottom:5px; font-weight:bold;">
                    <?= __e('mgmt.admin_panel.duration_buttons_minutes_comma_separated') ?>
                </label>
                <input type="text" name="quick_resolve_presets" id="qr_presets_input"
                       value="<?= htmlspecialchars(implode(',', $qrSettings['presets']), ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="5,10,15,30,45,60"
                       data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:10px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary); box-sizing:border-box;">
                <small data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);"><?= __e('mgmt.admin_panel.presets_limit', ['n' => WCC_QR_MAX_PRESETS]) ?></small>
            </div>

            <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:16px;">
                <div>
                    <label for="qr_default_input" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-bottom:5px; font-weight:bold;">
                        <?= __e('mgmt.admin_panel.preselected_button') ?>
                    </label>
                    <input type="number" name="quick_resolve_default_minutes" id="qr_default_input" min="1" step="1"
                           value="<?= (int)$qrSettings['default_minutes'] ?>" required
                           data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:10px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary); box-sizing:border-box;">
                </div>
                <div>
                    <label for="qr_max_input" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-bottom:5px; font-weight:bold;">
                        <?= __e('mgmt.admin_panel.longest_allowed_minutes') ?>
                    </label>
                    <input type="number" name="quick_resolve_max_minutes" id="qr_max_input" min="1" max="<?= WCC_QR_CEILING ?>" step="1"
                           value="<?= (int)$qrSettings['max_minutes'] ?>" required
                           data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:10px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary); box-sizing:border-box;">
                </div>
            </div>
            <small data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-top:8px;">
                <?= __e('mgmt.admin_panel.max_minutes_hint', ['n' => WCC_QR_CEILING]) ?>
            </small>
        </div>
        <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:18px;">💾 <?= __e('mgmt.admin_panel.save_quick_resolve') ?></button>
    </form>
  </div>
</div>

<!-- Ticket Workflow Modal -->
<div id="ticketWorkflowModal" class="modal">
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width:min(720px, 94vw); max-width:none;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('ticketWorkflowModal').style.display='none'">&times;</span>
    <h2>🎫 <?= __e('admin.section.ticket_workflow') ?></h2>
    <form method="POST">
        <input type="hidden" name="action" value="save_ticket_workflow">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none;margin-top:0;padding-top:0;">
            <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.9em; margin-bottom:18px;">
                <?= __e('mgmt.admin_panel.how_many_people_a_ticket') ?>
            </p>

            <?php foreach (WCC_TICKET_MODES as $__k => $__mode): ?>
            <label data-cn="<?= WCC_CN ?>" data-css="display:block; border:1px solid <?= $__k === $wfMode ? 'var(--accent)' : 'var(--panel-border)' ?>;
                          border-radius:10px; padding:14px 16px; margin-bottom:12px; cursor:pointer;
                          background:<?= $__k === $wfMode ? 'var(--btn-hover-bg)' : 'transparent' ?>;">
                <span data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px;">
                    <input type="radio" name="ticket_workflow_mode" value="<?= (int)$__k ?>"
                           <?= $__k === $wfMode ? 'checked' : '' ?>
                           data-cn="<?= WCC_CN ?>" data-css="width:18px; height:18px; accent-color:var(--text-accent); flex-shrink:0;">
                    <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= (int)$__k ?> &middot; <?= __e($__mode['name_key']) ?></strong>
                    <?php if ($__k === $wfMode): ?>
                        <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.75em; font-weight:700; color:var(--success); letter-spacing:0.04em;"><?= __e('mgmt.admin_panel.in_use') ?></span>
                    <?php endif; ?>
                </span>
                <span data-cn="<?= WCC_CN ?>" data-css="display:block; margin:6px 0 0 28px; color:var(--text-secondary); font-size:0.86em; line-height:1.5;">
                    <?= __e($__mode['detail_key']) ?>
                </span>
                <?php if ($wfStranded[$__k] > 0): ?>
                <span data-cn="<?= WCC_CN ?>" data-css="display:block; margin:8px 0 0 28px; color:var(--warning); font-size:0.82em; font-weight:600;">
                    ⚠️ <?= htmlspecialchars(__n('mgmt.admin_panel.stranded', (int)$wfInFlight, ['stranded' => (int)$wfStranded[$__k]])) ?>
                </span>
                <?php endif; ?>
            </label>
            <?php endforeach; ?>

            <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.82em; margin:14px 0 0;">
                <?= __e('mgmt.admin_panel.tickets_already_finished_are_not') ?>
            </p>
        </div>
        <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:18px;">💾 <?= __e('mgmt.admin_panel.save_ticket_workflow') ?></button>
    </form>

    <?php /* OP-71: how far before the report a repair may start; each machine may override it on its record */ ?>
    <form method="POST" id="startLimitForm" data-cn="<?= WCC_CN ?>" data-css="margin-top:26px; border-top:1px solid var(--panel-border); padding-top:18px;">
        <input type="hidden" name="action" value="save_start_limit">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <h3 data-cn="<?= WCC_CN ?>" data-css="margin:0 0 6px;"><?= __e('admin.start_limit.title') ?></h3>
        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.88em; margin:0 0 12px;"><?= __e('admin.start_limit.intro') ?></p>
        <?php foreach (WCC_START_LIMITS as $__lim): ?>
        <label data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:flex-start; border:1px solid <?= $__lim === $startLimit ? 'var(--accent)' : 'var(--panel-border)' ?>; border-radius:10px; padding:12px 14px; margin-bottom:10px; cursor:pointer;">
            <input type="radio" name="ticket_start_limit" value="<?= htmlspecialchars($__lim) ?>" <?= $__lim === $startLimit ? 'checked' : '' ?>
                   data-cn="<?= WCC_CN ?>" data-css="width:18px; height:18px; margin-top:2px; accent-color:var(--text-accent); flex-shrink:0;">
            <span>
                <strong><?= __e('admin.start_limit.' . $__lim) ?></strong>
                <span data-cn="<?= WCC_CN ?>" data-css="display:block; color:var(--text-secondary); font-size:0.86em; margin-top:4px;"><?= __e('admin.start_limit.' . $__lim . '_detail') ?></span>
            </span>
        </label>
        <?php endforeach; ?>
        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.82em; margin:4px 0 0;"><?= __e('admin.start_limit.machine_note', ['overrides' => (int)$startLimitOverrides]) ?></p>
        <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:14px;">💾 <?= __e('admin.start_limit.save') ?></button>
    </form>
  </div>
</div>

<!-- KPI Targets Modal -->
<div id="kpiModal" class="modal">
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width:min(760px, 94vw); max-width:none;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('kpiModal').style.display='none'">&times;</span>
    <h2>📈 <?= __e('admin.section.kpi_targets') ?></h2>
    <form method="POST">
        <input type="hidden" name="action" value="save_kpi_targets">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none;margin-top:0;padding-top:0;">
            <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size: 0.9em; margin-bottom: 20px;">
                <?= __e('mgmt.admin_panel.these_baseline_targets_govern_the') ?>
            </p>
            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 20px;">
                <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-bottom: 5px; font-weight:bold;">
                    <?= __e('mgmt.admin_panel.calculation_mode') ?>
                    <button type="button" id="kpiModeHelpBtn" data-cn="<?= WCC_CN ?>" data-on-click="wccShowKpiModeHelp(true); event.stopPropagation();"
                            title="<?= __e('mgmt.admin_panel.how_are_these_targets_calculated') ?>" aria-label="<?= __e('mgmt.admin_panel.how_are_these_targets_calculated') ?>"
                            data-css="width:20px; height:20px; padding:0; border-radius:50%; cursor:pointer; line-height:1;
                                   border:1px solid var(--text-accent); background:transparent; color:var(--text-accent);
                                   font-size:0.78em; font-weight:700; display:none; align-items:center;
                                   justify-content:center; vertical-align:middle; margin-left:6px;">?</button>
                </label>
                <select name="target_calc_mode" id="targetCalcMode" data-cn="<?= WCC_CN ?>" data-on-change="toggleKpiInputs()" data-css="width: 100%; padding:10px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:white; box-sizing: border-box;">
                    <option value="static" <?= ($kpi_settings['target_calc_mode'] ?? 'static') === 'static' ? 'selected' : '' ?>><?= __e('mgmt.admin_panel.static_baseline_targets') ?></option>
                    <option value="dynamic" <?= ($kpi_settings['target_calc_mode'] ?? 'static') === 'dynamic' ? 'selected' : '' ?>><?= __e('mgmt.admin_panel.dynamic_rolling_average') ?></option>
                </select>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; color:var(--text-secondary); margin-top:5px;"><?= __e('mgmt.admin_panel.dynamic_mode_hint') ?></div>
            </div>

            <div id="kpiStaticInputs" data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:16px;">
                <div>
                    <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin:0 0 6px;"><?= __e('mgmt.admin_panel.target_mtta_label') ?></label>
                    <input type="number" name="target_mttd" id="target_mttd_input" value="<?= htmlspecialchars($kpi_settings['target_mttd'] ?? 60) ?>" required min="1" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding:10px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary); box-sizing: border-box;">
                </div>
                <div>
                    <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin:0 0 6px;"><?= __e('mgmt.admin_panel.target_mttr_label') ?></label>
                    <input type="number" name="target_mttr" id="target_mttr_input" value="<?= htmlspecialchars($kpi_settings['target_mttr'] ?? 120) ?>" required min="1" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding:10px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary); box-sizing: border-box;">
                </div>
                <div>
                    <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin:0 0 6px;"><?= __e('mgmt.admin_panel.target_mtbf_label') ?></label>
                    <input type="number" name="target_mtbf" id="target_mtbf_input" value="<?= htmlspecialchars($kpi_settings['target_mtbf'] ?? 48) ?>" required min="1" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding:10px; border-radius:6px; background:rgba(0,0,0,0.2); border:1px solid var(--panel-border); color:var(--text-primary); box-sizing: border-box;">
                </div>
            </div>
        </div>

        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:18px; padding-top:16px; border-top:1px solid var(--panel-border);">
            <div data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary); font-weight:700; margin-bottom:4px;"><?= __e('mgmt.admin_panel.failure_events') ?></div>
            <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; color:var(--text-secondary); margin-bottom:12px; line-height:1.5;">
                <?= __('mgmt.admin_panel.unticked_classes_still_count_as') ?>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(auto-fit, minmax(230px, 1fr)); gap:8px 16px;">
                <?php foreach (WCC_EVENT_CLASSES as $ck => $clabel):
                    $checked = in_array($ck, $kpi_failure_classes, true); ?>
                <label data-cn="<?= WCC_CN ?>" data-css="display:flex !important; align-items:center; gap:10px; margin:0; padding:9px 12px; font-weight:600; text-align:left; color:var(--text-primary); font-size:0.9em; background:rgba(0,0,0,0.15); border:1px solid var(--panel-border); border-radius:8px; cursor:pointer;">
                    <input type="checkbox" name="failure_classes[]" value="<?= htmlspecialchars($ck) ?>" <?= $checked ? 'checked' : '' ?> data-cn="<?= WCC_CN ?>" data-css="width:16px; height:16px; flex:0 0 auto; margin:0; accent-color: var(--text-accent); cursor:pointer;">
                    <span><?= htmlspecialchars($clabel) ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>

        <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:18px;">💾 <?= __e('mgmt.admin_panel.save_kpi_targets') ?></button>
    </form>
  </div>
</div>

<!-- Stacked ON TOP of #kpiModal, not nested inside it: .modal sits at z-index 10000,
     so this needs to outrank it. Sibling placement also keeps it out of the KPI
     <form>, where a stray input could otherwise be submitted with the targets. -->
<div id="kpiModeHelp" class="modal" data-cn="<?= WCC_CN ?>" data-css="z-index: 10001;" role="dialog" aria-modal="true" aria-labelledby="kpiModeHelpTitle">
  <!-- Explicit width: .modal-content is fixed at 400px, so max-width alone leaves it
       narrow and clips the formula block. -->
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width:min(660px, 92vw); max-width:none;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="wccShowKpiModeHelp(false)">&times;</span>
    <h2 id="kpiModeHelpTitle" data-cn="<?= WCC_CN ?>" data-css="margin:0 0 14px 0; font-size:1.15em; color:var(--text-primary);">
        📐 <?= __e('mgmt.admin_panel.how_the_dashed_target_lines') ?>
    </h2>

    <p data-cn="<?= WCC_CN ?>" data-css="margin:0 0 10px 0; color:var(--text-secondary); line-height:1.6; font-size:0.9em;">
        <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= __e('mgmt.admin_panel.static_baseline') ?></strong> <?= __e('mgmt.admin_panel.static_baseline_text') ?>
    </p>

    <p data-cn="<?= WCC_CN ?>" data-css="margin:0 0 14px 0; color:var(--text-secondary); line-height:1.6; font-size:0.9em;">
        <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= __e('mgmt.admin_panel.dynamic_rolling') ?></strong> <?= __('mgmt.admin_panel.dynamic_rolling_text') ?>
    </p>

    <div data-cn="<?= WCC_CN ?>" data-css="background: var(--surface-1); border: 1px solid var(--panel-border); border-radius: 6px; padding: 12px; font-family: ui-monospace, monospace; font-size: 0.8em; color: var(--text-primary); line-height:1.9; overflow-x:auto;">
        <?= __('mgmt.admin_panel.target_mtta_m_response_minutes') ?>
    </div>

    <ul data-cn="<?= WCC_CN ?>" data-css="margin:14px 0 0 0; padding-left:20px; color:var(--text-secondary); line-height:1.7; font-size:0.87em;">
        <li><?= __('mgmt.admin_panel.it_is_a_weighted_average') ?></li>
        <li><?= __('mgmt.admin_panel.only_the_previous_three_months') ?></li>
        <li><?= __('mgmt.admin_panel.mtta_mttr_targets_are_in') ?></li>
        <li><?= __e('mgmt.admin_panel.a_month_whose_preceding_window') ?></li>
    </ul>
  </div>
</div>

<script nonce="<?= WCC_CN ?>">
    // Opens only on an explicit click of the "?" — never automatically. The button
    // itself is only offered in Dynamic mode (see toggleKpiInputs), so the help
    // appears when the condition is met AND the admin asks for it.
    function wccShowKpiModeHelp(show) {
        const box = document.getElementById('kpiModeHelp');
        if (!box) return;
        box.style.display = (show === false) ? 'none' : 'block';
    }

    function toggleKpiInputs() {
        const mode = document.getElementById('targetCalcMode').value;

        // The "?" is only offered in Dynamic mode — that is the mode whose numbers stop
        // matching what was typed, so it is where an explanation is worth asking for.
        // It never opens by itself; the admin has to click it.
        const helpBtn = document.getElementById('kpiModeHelpBtn');
        if (helpBtn) helpBtn.style.display = (mode === 'dynamic') ? 'inline-flex' : 'none';
        if (mode !== 'dynamic') wccShowKpiModeHelp(false);

        const inputs = [
            document.getElementById('target_mttd_input'),
            document.getElementById('target_mttr_input'),
            document.getElementById('target_mtbf_input')
        ];
        
        inputs.forEach(el => {
            if (mode === 'dynamic') {
                el.setAttribute('disabled', 'disabled');
                el.style.opacity = '0.4';
                el.style.cursor = 'not-allowed';
            } else {
                el.removeAttribute('disabled');
                el.style.opacity = '1';
                el.style.cursor = 'text';
            }
        });
    }
    
    // Call once on load
    window.addEventListener('DOMContentLoaded', toggleKpiInputs);

    function filterParts() {
        let filter = document.getElementById('partSearch').value.toLowerCase();
        let labels = document.getElementById('partsList').getElementsByTagName('label');
        for (let i = 0; i < labels.length; i++) {
            let text = labels[i].querySelector('.part-name').innerText.toLowerCase();
            labels[i].style.display = text.includes(filter) ? 'block' : 'none';
        }
    }
    let woProductionLines = <?= json_encode($lines, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let woEquipmentData   = <?= json_encode($all_equipment, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    function updateWOLine() {
        const w_id = document.getElementById('wo_workshop').value;
        const lineSelect = document.getElementById('wo_line');
        lineSelect.innerHTML = '<option value="">' + escapeHtml(<?= __js('mgmt.admin_panel.all_lines') ?>) + '</option>';
        if (w_id) {
            woProductionLines.filter(l => String(l.workshop_id) === String(w_id)).forEach(l => {
                lineSelect.innerHTML += `<option value="${escapeHtml(l.line_id)}">${escapeHtml(l.name)}</option>`;
            });
        }
        updateWOEquipment();
    }
    function updateWOEquipment() {
        const w_id = document.getElementById('wo_workshop').value;
        const l_id = document.getElementById('wo_line');
        const l_val = l_id ? l_id.value : '';
        const equipSelect = document.getElementById('wo_equipment');
        equipSelect.innerHTML = '<option value="">' + escapeHtml(<?= __js('mgmt.admin_panel.select_equipment') ?>) + '</option>';
        woEquipmentData.filter(item => {
            if (w_id && String(item.workshop_id) !== String(w_id)) return false;
            if (l_val && String(item.line_id) !== String(l_val)) return false;
            return true;
        }).forEach(eq => {
            equipSelect.innerHTML += `<option value="${escapeHtml(eq.equipment_id)}">${escapeHtml(eq.name)}</option>`;
        });
    }
    <?php if(isset($_GET['msg'])): ?>
    window.addEventListener('DOMContentLoaded', () => {
        if (typeof openWccAlert === 'function') {
            <?php if(($_GET['msg'] ?? '') === 'adhoc_scheduled'): ?>
            openWccAlert(<?= __js('common.success') ?>, <?= __js('mgmt.admin_panel.adhoc_scheduled') ?>);
            <?php elseif(($_GET['msg'] ?? '') === 'kpi_updated'): ?>
            openWccAlert(<?= __js('common.success') ?>, <?= __js('mgmt.admin_panel.kpi_updated') ?>);
            <?php elseif(($_GET['msg'] ?? '') === 'quick_resolve_saved'): ?>
            openWccAlert(<?= __js('common.success') ?>, <?= __js('mgmt.admin_panel.quick_resolve_saved') ?>);
            <?php elseif(($_GET['msg'] ?? '') === 'people_pickers_saved'): ?>
            openWccAlert(<?= __js('common.success') ?>, <?= __js('mgmt.admin_panel.people_pickers_saved') ?>);
            <?php elseif(($_GET['msg'] ?? '') === 'adhoc_failed'): ?>
            openWccAlert(<?= __js('admin.adhoc_failed_title') ?>, <?= json_encode((string)($_SESSION['admin_panel_refused'] ?? __('wo.create.err.failed')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
            <?php unset($_SESSION['admin_panel_refused']); ?>
            <?php elseif(($_GET['msg'] ?? '') === 'start_limit_saved'): ?>
            openWccAlert(<?= __js('admin.start_limit.title') ?>, <?= __js('admin.start_limit.saved') ?>);
            <?php elseif(($_GET['msg'] ?? '') === 'start_limit_invalid'): ?>
            openWccAlert(<?= __js('admin.start_limit.title') ?>, <?= __js('admin.start_limit.invalid') ?>);
            <?php elseif(($_GET['msg'] ?? '') === 'lifecycle_failed'): ?>
            openWccAlert(<?= __js('admin.inventory_health.lifecycle_failed_title') ?>, <?= __js('admin.inventory_health.lifecycle_failed') ?>);
            <?php endif; ?>
        }
    });
    <?php endif; ?>

    // ---- Editable board layout (drag to reorder, per-user save) ----
    const WCC_CSRF = '<?= wcc_csrf_token() ?>';
    const panelGrid = document.getElementById('panelGrid');
    let layoutEditing = false;
    let draggedCard = null;
    let dragSrcEl = null;

    function enterLayoutEdit() {
        layoutEditing = true;
        panelGrid.classList.add('editing');
        document.getElementById('editLayoutBtn').style.display = 'none';
        document.getElementById('layoutEditControls').style.display = 'flex';
        panelGrid.querySelectorAll('.setting-card').forEach(c => c.setAttribute('draggable', 'true'));
    }

    function exitLayoutEdit() {
        layoutEditing = false;
        panelGrid.classList.remove('editing');
        document.getElementById('editLayoutBtn').style.display = '';
        document.getElementById('layoutEditControls').style.display = 'none';
        panelGrid.querySelectorAll('.setting-card').forEach(c => c.removeAttribute('draggable'));
    }

    // While editing, swallow tile clicks so links don't navigate and modals don't open.
    panelGrid.addEventListener('click', function (e) {
        if (layoutEditing) { e.preventDefault(); e.stopPropagation(); }
    }, true);

    panelGrid.addEventListener('dragstart', function (e) {
        if (!layoutEditing) { e.preventDefault(); return; }
        draggedCard = e.target.closest('.setting-card');
        if (draggedCard) draggedCard.classList.add('dragging');
    });
    panelGrid.addEventListener('dragend', function () {
        if (draggedCard) draggedCard.classList.remove('dragging');
        draggedCard = null;
    });
    panelGrid.addEventListener('dragover', function (e) {
        if (!layoutEditing || !draggedCard) return;
        e.preventDefault();
        const over = e.target.closest('.setting-card');
        if (!over || over === draggedCard) return;
        const cards = [...panelGrid.querySelectorAll('.setting-card')];
        const overIdx = cards.indexOf(over), dragIdx = cards.indexOf(draggedCard);
        panelGrid.insertBefore(draggedCard, overIdx < dragIdx ? over : over.nextSibling);
    });

    async function saveLayout() {
        const order = [...panelGrid.querySelectorAll('.setting-card')].map(c => c.dataset.tileId);
        try {
            const resp = await fetch('/_mgmt/admin_panel.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'save_admin_layout', csrf: WCC_CSRF, order })
            });
            const res = await resp.json();
            showToast(res.message, res.status === 'success' ? 'success' : 'error');
            if (res.status === 'success') exitLayoutEdit();
        } catch (err) {
            showToast(<?= __js('mgmt.admin_panel.layout_save_unreachable') ?>, 'error');
        }
    }

    async function resetLayout() {
        try {
            const resp = await fetch('/_mgmt/admin_panel.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'reset_admin_layout', csrf: WCC_CSRF })
            });
            const res = await resp.json();
            if (res.status === 'success') { location.reload(); return; }
            showToast(res.message, 'error');
        } catch (err) {
            showToast(<?= __js('mgmt.admin_panel.layout_reset_unreachable') ?>, 'error');
        }
    }
</script>
<!-- Refresh Tickets Modal -->
<!-- Refresh Tickets dialog removed (OP-86, 2026-10-17): it did nothing; the refresh_tickets handler above still redirects an old bookmark -->

<!-- Help Guide Modal -->
<div id="helpModal" class="modal">
    <div class="modal-content enterprise-modal" data-cn="<?= WCC_CN ?>" data-css="width:700px;max-width:95%;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('helpModal').style.display='none'">&times;</span>
        <h3 data-cn="<?= WCC_CN ?>" data-css="margin-top:0;">📖 <?= __e('mgmt.admin_panel.maintenance_workflow_guide') ?></h3>
        
        <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 20px; text-align: left; line-height: 1.6; color: var(--text-secondary);">
            <p><?= __e('mgmt.admin_panel.welcome_to_the_pm_action') ?></p>
            
            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(255,255,255,0.03); padding: 15px; border-radius: 8px; margin-top: 15px; border-left: 4px solid #3b82f6;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color: white; margin-bottom: 5px;"><?= __e('mgmt.admin_panel.guide_1_title') ?></h4>
                <p data-cn="<?= WCC_CN ?>" data-css="margin: 0; font-size: 0.9em;"><?= __('mgmt.admin_panel.guide_1_text') ?></p>
            </div>
            
            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(255,255,255,0.03); padding: 15px; border-radius: 8px; margin-top: 15px; border-left: 4px solid #10b981;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color: white; margin-bottom: 5px;"><?= __e('mgmt.admin_panel.guide_2_title') ?></h4>
                <p data-cn="<?= WCC_CN ?>" data-css="margin: 0; font-size: 0.9em;"><?= __('mgmt.admin_panel.guide_2_text') ?></p>
            </div>

            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(255,255,255,0.03); padding: 15px; border-radius: 8px; margin-top: 15px; border-left: 4px solid #f59e0b;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color: white; margin-bottom: 5px;"><?= __e('mgmt.admin_panel.guide_3_title') ?></h4>
                <p data-cn="<?= WCC_CN ?>" data-css="margin: 0; font-size: 0.9em;"><?= __e('mgmt.admin_panel.guide_3_text') ?></p>
            </div>
        </div>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
function openHelpModal() {
    document.getElementById('helpModal').style.display = 'flex';
}
</script>

</body>
</html>
