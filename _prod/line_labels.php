<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_production_lines');

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../_eam/label_lib.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/demo_mode.php';
$pdo = get_wcc_db_connection();

/* Public demo (OP-60): the line pages' print button and their batch bar's "Print labels" post here as JSON. A
   network print makes the server open a socket to whatever printer address the settings name, so on a public
   demo it is refused, and so is changing that address. The browser print sheet (GET) stays: it only renders. */
wcc_demo_guard_post([
    'print_labels'        => 'Printing to a network printer',
    'test_print'          => 'Printing to a network printer',
    'save_label_settings' => 'Changing the label printer settings',
]);

/** One audit row per printed line (OP-60: printing, single or batch, logged nothing). */
$audit_printed = static function (array $rows, string $via): void {
    foreach ($rows as $r) {
        $id = (int)($r['line_id'] ?? 0);
        if ($id <= 0) { continue; }   /* the test label is not a line */
        wcc_audit_log('production_line.label_print', 'production_lines', (string)$id, null,
            ['via' => $via, 'name' => (string)($r['name'] ?? '')], 'Line label printed (' . $via . ')');
    }
};

$fetch_rows = function (array $ids) use ($pdo): array {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT l.*, w.name AS workshop_name, w.location AS workshop_location,
                                w.display_order AS workshop_order
                           FROM production_lines l
                           LEFT JOIN workshops w ON l.workshop_id = w.workshop_id
                          WHERE l.line_id IN ($in)
                          ORDER BY w.display_order ASC,
                                   CAST(SUBSTRING(l.sub_segment_id, 3, 2) AS UNSIGNED) ASC,
                                   l.line_id ASC");
    $st->execute($ids);
    $rows = array_map('wcc_line_label_enrich', $st->fetchAll(PDO::FETCH_ASSOC));
    usort($rows, static function ($a, $b) {
        $wa = (int)($a['workshop_order'] ?? 0);
        $wb = (int)($b['workshop_order'] ?? 0);
        if ($wa !== $wb) return $wa <=> $wb;
        $na = (int)($a['line_num'] ?? 0);
        $nb = (int)($b['line_num'] ?? 0);
        if ($na !== $nb) return $na <=> $nb;
        return ((int)($a['line_id'] ?? 0)) <=> ((int)($b['line_id'] ?? 0));
    });
    return $rows;
};

// ------------------------------------------------------------------
// JSON API: save settings / direct Zebra printing
// ------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
    header('Content-Type: application/json');
    $body = json_decode(file_get_contents('php://input'), true);
    $action = $body['action'] ?? '';
    if (!in_array($action, ['print_labels', 'test_print', 'save_label_settings'], true)) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.unknown_action')]);
        exit;
    }
    if (!wcc_csrf_valid($body['csrf'] ?? null)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => __('api.msg.security_check_failed')]);
        exit;
    }
    try {
        if ($action === 'save_label_settings') {
            $clean = wcc_line_label_validate_settings((array)($body['settings'] ?? []));
            if (!$clean) {
                echo json_encode(['status' => 'error', 'message' => __('api.msg.no_valid_settings')]);
                exit;
            }
            wcc_line_label_settings($pdo);
            $up = $pdo->prepare("UPDATE app_settings SET setting_value = ? WHERE setting_key = ?");
            foreach ($clean as $k => $v) {
                $up->execute([$v, $k]);
            }
            echo json_encode(['status' => 'success', 'message' => __('api.msg.line_label_settings_saved')]);
            exit;
        }

        $cfg = wcc_line_label_settings($pdo);
        if ($cfg['line_label_method'] !== 'network_zpl') {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.use_the_browser_print_window_for_this_method')]);
            exit;
        }
        if ($action === 'test_print') {
            $rows = [wcc_line_label_enrich([
                'line_id' => 0, 'name' => 'WCC Test Line', 'old_code' => 'TEST-01',
                'sub_segment_id' => '1A01', 'pu_c_id' => 'A', 'products_built' => 'Test product',
                'workshop_name' => 'Test Workshop', 'workshop_location' => 'Bay 0',
            ])];
        } else {
            $ids = array_values(array_filter(array_unique(array_map('intval', (array)($body['ids'] ?? []))), fn($v) => $v > 0));
            if (!$ids) {
                echo json_encode(['status' => 'error', 'message' => __('api.msg.no_lines_selected')]);
                exit;
            }
            $rows = $fetch_rows($ids);
            if (!$rows) {
                echo json_encode(['status' => 'error', 'message' => __('api.msg.selected_lines_not_found')]);
                exit;
            }
        }
        $ip = trim((string)$cfg['line_label_printer_ip']);
        $port = (int)$cfg['line_label_printer_port'] ?: 9100;
        $zpl = '';
        foreach ($rows as $r) {
            $zpl .= wcc_line_label_zpl($r, $cfg);
        }
        $sent = wcc_label_send_zpl($zpl, $ip, $port);
        if (!$sent['ok']) {
            echo json_encode(['status' => 'error', 'message' => $sent['message']]);
            exit;
        }
        $audit_printed($rows, 'network_zpl');
        echo json_encode(['status' => 'success', 'message' => $sent['message'] . ' (' . count($rows) . ')', 'printed' => count($rows), 'via' => $sent['via'] ?? '']);
    } catch (InvalidArgumentException $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => __('prod.line_labels.err', ['detail' => $e->getMessage()])]);
    }
    exit;
}

// ------------------------------------------------------------------
// GET ?ids=1,2,3 → standalone print/preview page
// ------------------------------------------------------------------
$cfg = wcc_line_label_settings($pdo);
$ids = array_values(array_filter(array_unique(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))), fn($v) => $v > 0));
if (!$ids) {
    http_response_code(400);
    die(__e('api.msg.no_line_ids_provided'));
}
$rows = $fetch_rows($ids);
if (!$rows) {
    http_response_code(404);
    die(__e('api.msg.selected_lines_not_found'));
}

$single = ($cfg['line_label_method'] === 'browser_single');
/* the line pages' print buttons open this sheet to print it; the browser's own print dialog is invisible to the
   server, so opening the sheet is what is logged */
$audit_printed($rows, $single ? 'browser_single' : 'browser_sheet');
$lw = (float)$cfg['line_label_width_mm'];
$lh = (float)$cfg['line_label_height_mm'];
$symbology = $cfg['line_label_symbology'] === 'datamatrix' ? 'datamatrix' : 'qrcode';
$grid = wcc_line_label_grid($cfg);
$pages = $single ? array_chunk($rows, 1) : array_chunk($rows, $grid['per_page']);
$code_mm = min($lh - 4, $lw * 0.40);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= htmlspecialchars(wcc_locale_dir(), ENT_QUOTES, 'UTF-8') ?>">
<head>
<?= wcc_csp_script_tag() ?>
<meta charset="UTF-8">
<title><?= __e('prod.line_labels.line_labels_print') ?></title>
<script src="/js/bwip-js-min.js"></script>
<style nonce="<?= WCC_CN ?>">
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { background: #555; font-family: 'Segoe UI', Arial, sans-serif; }
    .toolbar {
        position: sticky; top: 0; z-index: 10; background: #1e293b; color: #f8fafc;
        padding: 12px 20px; display: flex; align-items: center; gap: 16px;
    }
    .toolbar button {
        background: #0284c7; color: #fff; border: none; border-radius: 8px;
        padding: 10px 22px; font-size: 1em; font-weight: 600; cursor: pointer;
    }
    .toolbar button:hover { background: #0369a1; }
    .toolbar .hint { font-size: 0.85em; color: #94a3b8; }
    .page {
        background: #fff; margin: 14px auto; box-shadow: 0 4px 14px rgba(0,0,0,0.4);
        width: <?= $single ? $lw : (float)$cfg['line_label_page_width_mm'] ?>mm;
        <?php if ($single): ?>
        height: <?= $lh ?>mm;
        <?php else: ?>
        min-height: <?= (float)$cfg['line_label_page_height_mm'] ?>mm;
        padding: <?= (float)$cfg['line_label_margin_mm'] ?>mm;
        display: flex; flex-wrap: wrap; align-content: flex-start;
        column-gap: <?= (float)$cfg['line_label_gap_x_mm'] ?>mm;
        row-gap: <?= (float)$cfg['line_label_gap_y_mm'] ?>mm;
        <?php endif; ?>
    }
    .label {
        width: <?= $lw ?>mm; height: <?= $lh ?>mm; overflow: hidden;
        display: flex; align-items: center; gap: 2mm; padding: 2mm;
        background: #fff; color: #000;
        <?php if (!$single): ?>outline: 1px dashed #ccc;<?php endif; ?>
    }
    .label .code canvas { width: <?= $code_mm ?>mm; height: <?= $code_mm ?>mm; display: block; }
    .label .txt { flex: 1; min-width: 0; overflow: hidden; line-height: 1.25; }
    .label .txt .b { font-weight: 700; font-size: 9pt; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .label .txt .n { font-size: 7pt; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    @media print {
        body { background: #fff; }
        .toolbar { display: none; }
        .page { margin: 0; box-shadow: none; page-break-after: always; }
        .label { outline: none; }
    }
    @page {
        <?php if ($single): ?>
        size: <?= $lw ?>mm <?= $lh ?>mm; margin: 0;
        <?php else: ?>
        size: <?= (float)$cfg['line_label_page_width_mm'] ?>mm <?= (float)$cfg['line_label_page_height_mm'] ?>mm; margin: 0;
        <?php endif; ?>
    }
</style>
</head>
<body>
    <div class="toolbar">
        <button data-cn="<?= WCC_CN ?>" data-on-click="window.print()">🖨️ <?= htmlspecialchars(__n('prod.line_labels.print_n', count($rows))) ?></button>
        <span class="hint">
            <?= __e('prod.line_labels.pick_printer') ?>
            <?= $single
                ? __e('prod.line_labels.one_per_page', ['w' => $lw, 'h' => $lh])
                : __e('prod.line_labels.per_sheet', ['cols' => $grid['cols'], 'rows' => $grid['rows'], 'n' => $grid['per_page']]) ?>
            <?= $symbology === 'datamatrix' ? 'DataMatrix' : 'QR Code' ?>.
        </span>
    </div>

    <?php foreach ($pages as $page_rows): ?>
    <?php /* the sheet of stickers is the same in every language: mirrored, the labels would miss the stickers */ ?>
    <div class="page" dir="ltr">
        <?php foreach ($page_rows as $r): ?>
        <div class="label">
            <div class="code"><canvas class="labelCode" data-payload="<?= htmlspecialchars(wcc_line_label_payload($r), ENT_QUOTES, 'UTF-8') ?>"></canvas></div>
            <div class="txt">
                <?php foreach (wcc_line_label_text_lines($r, $cfg) as $line): ?>
                <div class="<?= $line[0] === 'b' ? 'b' : 'n' ?>"><?= htmlspecialchars((string)$line[1]) ?></div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>

    <script nonce="<?= WCC_CN ?>">
        document.querySelectorAll('canvas.labelCode').forEach(cv => {
            try {
                bwipjs.toCanvas(cv, {
                    bcid: '<?= $symbology ?>',
                    text: cv.dataset.payload,
                    scale: 3,
                    includetext: false
                });
            } catch (e) {
                cv.closest('.label').insertAdjacentHTML('beforeend', '<span data-cn="<?= WCC_CN ?>" data-css="color:red;font-size:6pt;">code error</span>');
            }
        });
    </script>
</body>
</html>
