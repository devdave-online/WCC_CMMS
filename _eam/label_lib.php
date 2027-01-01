<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/label_flow.php';
/**
 * Equipment label shared library — settings, payload, and ZPL builders.
 * Pure functions, no side effects. Used by:
 *   _eam/equipment_labels.php     (print/preview page + JSON API)
 *   _eam/setup_vault_equipment.php (configurator modal + preview defaults)
 *
 * Payload format (compact "thin QR", intranet-offline):
 *   WCC|<equip_id>|<asset_uuid>|<name≤40>|SN:<oem_serial>
 * Empty segments are omitted; '|' inside data is replaced with '/'.
 */

const WCC_LABEL_DEFAULTS = [
    'equip_label_symbology'      => 'qrcode',       // qrcode | datamatrix
    'tooling_label_symbology'    => 'code128',      // code128 | qrcode | datamatrix (tooling vault)
    'equip_label_fields'         => '{"uuid":true,"serial":true,"brand_model":false,"location":true,"category_crit":false}',
    'equip_label_method'         => 'browser_sheet', // browser_sheet | browser_single | network_zpl
    'equip_label_width_mm'       => '50.8',
    'equip_label_height_mm'      => '25.4',
    'equip_label_page_preset'    => 'a4',            // a4 | letter | custom
    'equip_label_page_width_mm'  => '210',
    'equip_label_page_height_mm' => '297',
    'equip_label_margin_mm'      => '10',
    'equip_label_gap_x_mm'       => '3',
    'equip_label_gap_y_mm'       => '3',
    'equip_label_printer_ip'     => '',
    'equip_label_printer_port'   => '9100',
    'equip_label_dpi'            => '203',           // 203 | 300
    'equip_label_darkness'       => '10',            // ^MD 0-30
    'equip_label_speed'          => '4',             // ^PR ips
    'equip_label_layout_json'    => '{}',            // Advanced layout configurator
];

/** Load settings with self-healing defaults (missing keys are seeded). */
function wcc_label_settings(PDO $pdo): array {
    $cfg = WCC_LABEL_DEFAULTS;
    try {
        $in = implode(',', array_fill(0, count($cfg), '?'));
        $st = $pdo->prepare("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ($in)");
        $st->execute(array_keys($cfg));
        $have = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($cfg as $k => $def) {
            if (array_key_exists($k, $have)) {
                $cfg[$k] = $have[$k];
            } else {
                $pdo->prepare("INSERT IGNORE INTO app_settings (category, setting_key, setting_value) VALUES ('EquipmentLabels', ?, ?)")
                    ->execute([$k, $def]);
            }
        }
    } catch (Exception $e) { /* table missing → run on defaults */ }
    return $cfg;
}

/**
 * Validate + normalize a settings map from the configurator.
 * Returns only known keys with safe values; throws InvalidArgumentException on bad input.
 */
function wcc_label_validate_settings(array $s): array {
    $out = [];
    $enums = [
        'equip_label_symbology'   => ['qrcode', 'datamatrix'],
        'tooling_label_symbology' => ['code128', 'qrcode', 'datamatrix'],
        'equip_label_method'      => ['browser_sheet', 'browser_single', 'network_zpl'],
        'equip_label_page_preset' => ['a4', 'letter', 'custom'],
        'equip_label_dpi'         => ['203', '300'],
    ];
    $ranges = [ // key => [min, max]
        'equip_label_width_mm'       => [10, 300],
        'equip_label_height_mm'      => [10, 300],
        'equip_label_page_width_mm'  => [50, 500],
        'equip_label_page_height_mm' => [50, 500],
        'equip_label_margin_mm'      => [0, 50],
        'equip_label_gap_x_mm'       => [0, 50],
        'equip_label_gap_y_mm'       => [0, 50],
        'equip_label_printer_port'   => [1, 65535],
        'equip_label_darkness'       => [0, 30],
        'equip_label_speed'          => [1, 14],
    ];
    foreach ($s as $k => $v) {
        if (!array_key_exists($k, WCC_LABEL_DEFAULTS)) continue; // ignore unknown keys
        if (isset($enums[$k])) {
            if (!in_array((string)$v, $enums[$k], true)) throw new InvalidArgumentException(__('api.msg.invalid_value_for', ['name' => $k]));
            $out[$k] = (string)$v;
        } elseif (isset($ranges[$k])) {
            $n = (float)$v;
            [$min, $max] = $ranges[$k];
            if ($n < $min || $n > $max) throw new InvalidArgumentException(__('api.msg.must_be_between', ['name' => $k, 'min' => $min, 'max' => $max]));
            $out[$k] = (string)$n;
        } elseif ($k === 'equip_label_fields') {
            $f = is_array($v) ? $v : json_decode((string)$v, true);
            if (!is_array($f)) throw new InvalidArgumentException(__('api.msg.invalid_field_toggles'));
            $clean = [];
            foreach (['uuid', 'serial', 'brand_model', 'location', 'category_crit'] as $fk) {
                $clean[$fk] = !empty($f[$fk]);
            }
            $out[$k] = json_encode($clean);
        } elseif ($k === 'equip_label_printer_ip') {
            $ip = trim((string)$v);
            if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP) && !preg_match('/^[a-zA-Z0-9.\-]+$/', $ip)) {
                throw new InvalidArgumentException(__('api.msg.invalid_printer_ip_hostname'));
            }
            $out[$k] = $ip;
        } elseif ($k === 'equip_label_layout_json') {
            $j = json_decode((string)$v, true);
            if (!is_array($j)) throw new InvalidArgumentException(__('api.msg.invalid_layout_json'));
            $out[$k] = json_encode($j);
        } else {
            $out[$k] = (string)$v;
        }
    }
    return $out;
}

/** Compact scannable payload — minimal but complete identity. */
function wcc_label_payload(array $row): string {
    $seg = function ($s) { return str_replace('|', '/', trim((string)$s)); };
    $parts = ['WCC', (string)(int)$row['equip_id']];
    if (!empty($row['asset_uuid'])) $parts[] = $seg($row['asset_uuid']);
    $name = $seg($row['equip_name'] ?? '');
    if ($name !== '') $parts[] = mb_substr($name, 0, 40);
    if (!empty($row['oem_serial'])) $parts[] = 'SN:' . $seg($row['oem_serial']);
    return implode('|', $parts);
}

/** Human-readable text lines per the field toggles. Name (bold) always first. */
function wcc_label_text_lines(array $row, array $cfg): array {
    $f = json_decode($cfg['equip_label_fields'] ?? '{}', true) ?: [];
    $lines = [['b', (string)($row['equip_name'] ?? '')]];
    if (!empty($f['uuid']) && !empty($row['asset_uuid'])) $lines[] = ['n', (string)$row['asset_uuid']];
    if (!empty($f['serial']) && !empty($row['oem_serial'])) $lines[] = ['n', 'SN: ' . $row['oem_serial']];
    if (!empty($f['brand_model'])) {
        $bm = trim(($row['oem_brand'] ?? '') . ' ' . ($row['oem_model'] ?? ''));
        if ($bm !== '') $lines[] = ['n', $bm];
    }
    if (!empty($f['location'])) {
        $loc = trim(($row['plant_name'] ?? '') . (empty($row['line_name']) ? '' : ' / ' . $row['line_name']));
        if ($loc !== '') $lines[] = ['n', $loc];
    }
    if (!empty($f['category_crit'])) {
        $cc = trim(($row['category'] ?? '') . (empty($row['criticality']) ? '' : ' · Class ' . $row['criticality']));
        if ($cc !== '') $lines[] = ['n', $cc];
    }
    return $lines;
}

/**
 * Plot box for a field. Uses the full label width unless the logo
 * actually overlaps this text band (then only that strip is reserved).
 * @return array{0:int,1:int} [originX, width]
 */
function wcc_label_justify_block(int $labelW, int $pad, array $layout, bool $fitLogo, int $textY = 0, int $textH = 0): array {
    $origin = 0;
    $blockW = max(20, $labelW);
    $logo = $layout['logo'] ?? [];
    if (!$fitLogo && empty($logo['reserve'])) return [$origin, $blockW];
    if (empty($logo['enabled'])) return [$origin, $blockW];
    $lx = (int)($logo['x'] ?? 0);
    $ly = (int)($logo['y'] ?? 0);
    $lw = (int)($logo['width'] ?? 0);
    $lh = (int)($logo['height'] ?? 0);
    if ($lw < 8) $lw = 100;
    if ($lh < 8) $lh = 50;
    if ($textH > 0 && ($textY >= ($ly + $lh) || ($textY + $textH) <= $ly)) {
        return [$origin, $blockW];
    }
    $gap = max(4, (int)round($pad * 0.5));
    $mid = $lx + ($lw / 2);
    if ($mid < ($labelW / 2)) {
        $origin = max(0, $lx + $lw + $gap);
        $blockW = max(20, $labelW - $origin);
    } else {
        $origin = 0;
        $blockW = max(20, $lx - $gap);
    }
    return [$origin, $blockW];
}

/** Fit text in a block: wrap (2 rows) or shrink font. Keeps original size when it fits. */
function wcc_label_overflow_fit(int $fh, int $blockW, string $text, string $mode): array {
    $fh = max(8, $fh);
    $len = max(1, function_exists('mb_strlen') ? mb_strlen($text) : strlen($text));
    $char = $fh * 0.48;
    $need = $len * $char;
    $mode = strtolower(trim($mode));
    if ($mode === 'shrink') {
        if ($need > $blockW) {
            $fh = max(8, (int)floor($blockW / ($len * 0.48)));
        }
        return [$fh, 1];
    }
    $lines = ($need > $blockW) ? 2 : 1;
    return [$fh, $lines];
}

/** One complete ZPL label (^XA…^XZ). Code left, text block right.
 *  $opts: payload (string), lines (array), qr (string) — used by line labels. */
function wcc_label_zpl(array $row, array $cfg, array $opts = []): string {
    $dpi = (int)$cfg['equip_label_dpi'] ?: 203;
    $dots = function (float $mm) use ($dpi) { return (int)round($mm * $dpi / 25.4); };
    $w = $dots((float)$cfg['equip_label_width_mm']);
    $h = $dots((float)$cfg['equip_label_height_mm']);
    $pad = $dots(2.0);
    // ZPL control chars stripped from data
    $zseg = function ($s) { return str_replace(['^', '~'], ['/', '/'], (string)$s); };
    
    $zpl  = "^XA";
    $zpl .= "^PW{$w}^LL{$h}^LH0,0";
    $zpl .= "^MD" . (int)$cfg['equip_label_darkness'];
    $zpl .= "^PR" . (int)$cfg['equip_label_speed'];

    $layout = json_decode($cfg['equip_label_layout_json'] ?? '{}', true) ?: [];
    
    // Parse technical details for custom fields
    $tech = json_decode($row['technical_details'] ?? '{}', true) ?: [];
    
    $getFieldVal = function($source) use ($row, $tech) {
        if (strpos($source, 'custom:') === 0) {
            $key = substr($source, 7);
            return $tech[$key] ?? '';
        }
        return $row[$source] ?? '';
    };

    if (!empty($layout['fields']) || !empty($layout['logo']) || !empty($layout['qr'])) {
        // ADVANCED LAYOUT
        
        // Logo
        if (!empty($layout['logo']['enabled']) && !empty($layout['logo']['hex'])) {
            $lx = (int)$layout['logo']['x'];
            $ly = (int)$layout['logo']['y'];
            $tb = (int)$layout['logo']['totalBytes'];
            $bpr = (int)$layout['logo']['bytesPerRow'];
            $hex = $layout['logo']['hex'];
            $zpl .= "^FO{$lx},{$ly}^GFA,{$tb},{$tb},{$bpr},{$hex}^FS";
        }
        
        // QR Code (UUID by default; line labels pass $opts['qr'])
        if (!empty($layout['qr']['enabled'])) {
            $qx = (int)$layout['qr']['x'];
            $qy = (int)$layout['qr']['y'];
            $qsize = (int)($layout['qr']['size'] ?? 4);
            $uuid = $zseg($opts['qr'] ?? ($row['asset_uuid'] ?? ''));
            if (($cfg['equip_label_symbology'] ?? 'qrcode') === 'datamatrix') {
                $zpl .= "^FO{$qx},{$qy}^BXN,{$qsize},200^FD{$uuid}^FS";
            } else {
                $zpl .= "^FO{$qx},{$qy}^BQN,2,{$qsize}^FDQA,{$uuid}^FS";
            }
        }
        
        /* OP-114: a text with its own box, and every text once the logo or the code has "text flows around it" on, is broken
           into lines by inc/label_flow.php; every other text is printed below as before, byte for byte */
        $flowCode = (string)($opts['qr'] ?? ($row['asset_uuid'] ?? ''));
        $around = wcc_label_flow_obstacles($layout, $zseg($flowCode), (string)($cfg['equip_label_symbology'] ?? 'qrcode'));

        // Text Fields — ^FB L/C/R; overflow wrap (2 rows) or shrink font
        if (!empty($layout['fields'])) {
            $prepared = [];
            foreach ($layout['fields'] as $f) {
                $val = $getFieldVal($f['source'] ?? '');
                $text = ($f['prefix'] ?? '') . $val . ($f['suffix'] ?? '');
                if (trim($text) === '') continue;
                $prepared[] = [$f, $text];
            }
            $singleField = count($prepared) === 1;
            foreach ($prepared as [$f, $text]) {
                $flowed = wcc_label_text_lines_of($layout, $f, $zseg($text), $w, $pad, $around, false);
                if ($flowed !== null) {
                    $zpl .= wcc_label_lines_zpl($flowed[0], $flowed[1], $flowed[2], (string)($f['font_type'] ?? '0'), $w);
                    continue;
                }
                $fx = (int)$f['x'];
                $fy = (int)$f['y'];
                $fh = (int)($f['font_size'] ?? $dots(2.6));
                $ft = $f['font_type'] ?? '0';
                $alignRaw = strtolower(trim((string)($f['align'] ?? '')));
                $fbAlign = match ($alignRaw) {
                    'left' => 'L',
                    'center' => 'C',
                    'right' => 'R',
                    default => null,
                };
                $fitLogo = !empty($f['fit_logo']);
                $bandH = $fh;
                $ovPre = strtolower(trim((string)($f['overflow'] ?? 'wrap')));
                if ($ovPre !== 'shrink') $bandH = $fh * 2;
                [$autoO, $autoW] = wcc_label_justify_block($w, $pad, $layout, $fitLogo, $fy, $bandH);
                if ($fbAlign !== null) {
                    $origin = $autoO;
                    $blockW = $autoW;
                } else {
                    $origin = max(0, $fx);
                    $blockW = max(20, $w - $origin);
                    $fbAlign = 'L';
                }
                $mode = strtolower(trim((string)($f['overflow'] ?? 'wrap')));
                if ($mode !== 'shrink') $mode = 'wrap';
                [$fh, $fbLines] = wcc_label_overflow_fit($fh, $blockW, $text, $mode);
                if ($mode === 'wrap' && $singleField && $fbLines > 1) {
                    $fbLines = 2;
                }
                $zpl .= "^FO{$origin},{$fy}^A{$ft}N,{$fh},{$fh}^FB{$blockW},{$fbLines},0,{$fbAlign}^FD" . $zseg($text) . "^FS";
            }
        }
        
        // Footer Block
        if (!empty($layout['footer']['enabled']) && !empty($layout['footer']['text'])) {
            $flowed = wcc_label_text_lines_of($layout, $layout['footer'], $zseg($layout['footer']['text']), $w, $pad, $around, true);
            if ($flowed !== null) {
                return $zpl . wcc_label_lines_zpl($flowed[0], $flowed[1], $flowed[2], (string)($layout['footer']['font_type'] ?? '0'), $w) . '^XZ';
            }
            $fy = (int)$layout['footer']['y'];
            $fh = (int)($layout['footer']['font_size'] ?? $dots(2.0));
            $ft = $layout['footer']['font_type'] ?? '0';
            [$origin, $mw] = wcc_label_justify_block($w, $pad, $layout, false);
            $lines = explode("\n", $layout['footer']['text']);
            $maxL = count($lines) + 2;
            $alignRaw = strtolower((string)($layout['footer']['align'] ?? 'center'));
            $fbAlign = match ($alignRaw) {
                'left' => 'L',
                'right' => 'R',
                default => 'C',
            };
            $zpl .= "^FO{$origin},{$fy}^A{$ft}N,{$fh},{$fh}^FB{$mw},{$maxL},0,{$fbAlign}^FD";
            $zpl .= $zseg(implode("\\&", $lines)); // \& is newline in ZPL Field Block
            $zpl .= "^FS";
        }

    } else {
        // LEGACY FALLBACK LAYOUT
        $payload = $zseg($opts['payload'] ?? wcc_label_payload($row));
        $codeSize = min($h - 2 * $pad, (int)($w * 0.40));
        $mag = max(2, min(10, intdiv($codeSize, 33)));

        if (($cfg['equip_label_symbology'] ?? 'qrcode') === 'datamatrix') {
            $zpl .= "^FO{$pad},{$pad}^BXN,{$mag},200^FD{$payload}^FS";
        } else {
            $zpl .= "^FO{$pad},{$pad}^BQN,2,{$mag}^FDQA,{$payload}^FS";
        }
        $tx = $pad + $codeSize + $pad;
        $maxTextW = max(10, $w - $tx - $pad);
        $y = $pad;
        foreach (($opts['lines'] ?? wcc_label_text_lines($row, $cfg)) as $line) {
            [$style, $text] = $line;
            $fh = $style === 'b' ? $dots(3.5) : $dots(2.6);
            if ($y + $fh > $h - $pad) break;
            $zpl .= "^FO{$tx},{$y}^A0N,{$fh},{$fh}^FB{$maxTextW},1,0,L^FD" . $zseg($text) . "^FS";
            $y += $fh + $dots(0.8);
        }
    }

    $zpl .= "^XZ";
    return $zpl;
}

/** True when the configured host is this PC (USB Zebra via Windows queue). */
function wcc_label_is_local_host(string $ip): bool {
    $ip = strtolower(trim($ip));
    return $ip === '' || $ip === '127.0.0.1' || $ip === 'localhost' || $ip === '::1';
}

/** Installed Windows printer names. */
function wcc_label_windows_printers(): array {
    if (PHP_OS_FAMILY !== 'Windows') return [];
    $out = [];
    @exec('powershell -NoProfile -NonInteractive -Command "Get-Printer | Select-Object -ExpandProperty Name"', $out);
    return array_values(array_filter(array_map('trim', $out), static fn($n) => $n !== ''));
}

function wcc_label_guess_windows_printer(?string $preferred = null): ?string {
    $printers = wcc_label_windows_printers();
    if ($preferred && in_array($preferred, $printers, true)) return $preferred;
    foreach ($printers as $p) {
        if (preg_match('/zdesigner|zebra|zd\\d{3}/i', $p)) return $p;
    }
    return null;
}

function wcc_label_send_zpl_windows(string $zpl, string $printer): array {
    $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'print_zpl_windows.ps1';
    if (!is_file($script)) {
        return ['ok' => false, 'message' => __('api.msg.windows_zpl_helper_missing_scripts_print_zpl_windows_62a2')];
    }
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wcc_zpl_' . bin2hex(random_bytes(4)) . '.zpl';
    if (file_put_contents($file, $zpl) === false) {
        return ['ok' => false, 'message' => __('api.msg.could_not_write_temporary_zpl_file')];
    }
    $cmd = 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File '
        . escapeshellarg($script)
        . ' -Printer ' . escapeshellarg($printer)
        . ' -File ' . escapeshellarg($file);
    $desc = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $desc, $pipes);
    if (!is_resource($proc)) {
        @unlink($file);
        return ['ok' => false, 'message' => __('api.msg.could_not_start_windows_print_helper')];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    @unlink($file);
    if ($code !== 0) {
        $err = trim($stderr . ' ' . $stdout);
        return ['ok' => false, 'message' => __('api.msg.usb_print_failed', ['detail' => $err !== '' ? $err : "exit $code"])];
    }
    return ['ok' => true, 'message' => __('api.msg.sent_to_usb', ['printer' => $printer]), 'via' => 'windows', 'printer' => $printer];
}

/**
 * Send raw ZPL. LAN IP uses TCP :9100. 127.0.0.1 / localhost / refused socket
 * falls back to the installed ZDesigner USB queue (same path equipment used).
 */
function wcc_label_send_zpl(string $zpl, string $ip, int $port = 9100, array $opts = []): array {
    if (trim($zpl) === '') {
        return ['ok' => false, 'message' => __('api.msg.empty_zpl')];
    }
    $ip = trim($ip);
    $port = $port > 0 ? $port : 9100;
    $tryTcp = !wcc_label_is_local_host($ip);
    if ($tryTcp) {
        $errno = 0;
        $errstr = '';
        $sock = @fsockopen($ip, $port, $errno, $errstr, 3);
        if ($sock) {
            stream_set_timeout($sock, 5);
            $n = fwrite($sock, $zpl);
            fclose($sock);
            if ($n === false || $n < strlen($zpl)) {
                return ['ok' => false, 'message' => __('api.msg.incomplete_write', ['printer' => "{$ip}:{$port}"])];
            }
            return ['ok' => true, 'message' => __('api.msg.sent_to', ['printer' => "{$ip}:{$port}"]), 'via' => 'tcp'];
        }
        if ($errno !== 10061) {
            return ['ok' => false, 'message' => __('api.msg.printer_unreachable', ['printer' => "{$ip}:{$port}", 'detail' => $errstr])];
        }
        // 10061 = actively refused — typical when 9100 is not a USB redirect
    }
    $printer = wcc_label_guess_windows_printer($opts['windows_printer'] ?? null);
    if (!$printer) {
        return ['ok' => false, 'message' => __('api.msg.no_zebra_windows_printer_found_usb_zd888_is_a_windows_4867')];
    }
    return wcc_label_send_zpl_windows($zpl, $printer);
}

/** Sheet-grid geometry for the browser_sheet mode. */
function wcc_label_grid(array $cfg): array {
    $pw = (float)$cfg['equip_label_page_width_mm'];
    $ph = (float)$cfg['equip_label_page_height_mm'];
    $m  = (float)$cfg['equip_label_margin_mm'];
    $lw = (float)$cfg['equip_label_width_mm'];
    $lh = (float)$cfg['equip_label_height_mm'];
    $gx = (float)$cfg['equip_label_gap_x_mm'];
    $gy = (float)$cfg['equip_label_gap_y_mm'];
    $cols = max(1, (int)floor(($pw - 2 * $m + $gx) / ($lw + $gx)));
    $rows = max(1, (int)floor(($ph - 2 * $m + $gy) / ($lh + $gy)));
    return ['cols' => $cols, 'rows' => $rows, 'per_page' => $cols * $rows];
}

// ---------------------------------------------------------------------------
// Production-line labels (workshops page). Separate settings from equipment
// so line tags can use their own size/fields without changing asset labels.
// ---------------------------------------------------------------------------
const WCC_LINE_LABEL_DEFAULTS = [
    'line_label_symbology'      => 'qrcode',
    'line_label_fields'         => '{"old_code":true,"sub_segment":true,"workshop":true,"products":false,"codes":true}',
    'line_label_method'         => 'browser_sheet',
    'line_label_width_mm'       => '50.8',
    'line_label_height_mm'      => '25.4',
    'line_label_page_preset'    => 'a4',
    'line_label_page_width_mm'  => '210',
    'line_label_page_height_mm' => '297',
    'line_label_margin_mm'      => '10',
    'line_label_gap_x_mm'       => '3',
    'line_label_gap_y_mm'       => '3',
    'line_label_printer_ip'     => '',
    'line_label_printer_port'   => '9100',
    'line_label_dpi'            => '203',
    'line_label_darkness'       => '10',
    'line_label_speed'          => '4',
    'line_label_layout_json'    => '{}',
];

function wcc_line_label_settings(PDO $pdo): array {
    $cfg = WCC_LINE_LABEL_DEFAULTS;
    try {
        $in = implode(',', array_fill(0, count($cfg), '?'));
        $st = $pdo->prepare("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ($in)");
        $st->execute(array_keys($cfg));
        $have = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($cfg as $k => $def) {
            if (array_key_exists($k, $have)) {
                $cfg[$k] = $have[$k];
            } else {
                $pdo->prepare("INSERT IGNORE INTO app_settings (category, setting_key, setting_value) VALUES ('LineLabels', ?, ?)")
                    ->execute([$k, $def]);
            }
        }
    } catch (Exception $e) { /* table missing → run on defaults */ }
    return $cfg;
}

function wcc_line_label_validate_settings(array $s): array {
    $out = [];
    $enums = [
        'line_label_symbology'   => ['qrcode', 'datamatrix'],
        'line_label_method'      => ['browser_sheet', 'browser_single', 'network_zpl'],
        'line_label_page_preset' => ['a4', 'letter', 'custom'],
        'line_label_dpi'         => ['203', '300'],
    ];
    $ranges = [
        'line_label_width_mm'       => [10, 300],
        'line_label_height_mm'      => [10, 300],
        'line_label_page_width_mm'  => [50, 500],
        'line_label_page_height_mm' => [50, 500],
        'line_label_margin_mm'      => [0, 50],
        'line_label_gap_x_mm'       => [0, 50],
        'line_label_gap_y_mm'       => [0, 50],
        'line_label_printer_port'   => [1, 65535],
        'line_label_darkness'       => [0, 30],
        'line_label_speed'          => [1, 14],
    ];
    foreach ($s as $k => $v) {
        if (!array_key_exists($k, WCC_LINE_LABEL_DEFAULTS)) continue;
        if (isset($enums[$k])) {
            if (!in_array((string)$v, $enums[$k], true)) throw new InvalidArgumentException(__('api.msg.invalid_value_for', ['name' => $k]));
            $out[$k] = (string)$v;
        } elseif (isset($ranges[$k])) {
            $n = (float)$v;
            [$min, $max] = $ranges[$k];
            if ($n < $min || $n > $max) throw new InvalidArgumentException(__('api.msg.must_be_between', ['name' => $k, 'min' => $min, 'max' => $max]));
            $out[$k] = (string)$n;
        } elseif ($k === 'line_label_fields') {
            $f = is_array($v) ? $v : json_decode((string)$v, true);
            if (!is_array($f)) throw new InvalidArgumentException(__('api.msg.invalid_field_toggles'));
            $clean = [];
            foreach (['old_code', 'sub_segment', 'workshop', 'products', 'codes'] as $fk) {
                $clean[$fk] = !empty($f[$fk]);
            }
            $out[$k] = json_encode($clean);
        } elseif ($k === 'line_label_printer_ip') {
            $ip = trim((string)$v);
            if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP) && !preg_match('/^[a-zA-Z0-9.\-]+$/', $ip)) {
                throw new InvalidArgumentException(__('api.msg.invalid_printer_ip_hostname'));
            }
            $out[$k] = $ip;
        } elseif ($k === 'line_label_layout_json') {
            $j = json_decode((string)$v, true);
            if (!is_array($j)) throw new InvalidArgumentException(__('api.msg.invalid_layout_json'));
            $out[$k] = json_encode($j);
        } else {
            $out[$k] = (string)$v;
        }
    }
    return $out;
}

/** Split sub_segment_id into WS / PU-C / line-num and alias names for the designer. */
function wcc_line_label_enrich(array $row): array {
    $sub = (string)($row['sub_segment_id'] ?? '');
    $row['ws_code']  = strlen($sub) >= 1 ? $sub[0] : '';
    $row['pu_c']     = strlen($sub) >= 2 ? $sub[1] : (string)($row['pu_c_id'] ?? '');
    $row['line_num'] = strlen($sub) >= 4 ? substr($sub, 2, 2) : '';
    $row['line_name'] = (string)($row['name'] ?? '');
    $row['plant_name'] = (string)($row['workshop_name'] ?? '');
    $row['location'] = trim((string)($row['workshop_name'] ?? '') . (empty($row['workshop_location']) ? '' : ' / ' . $row['workshop_location']));
    return $row;
}

function wcc_line_label_payload(array $row): string {
    $seg = function ($s) { return str_replace('|', '/', trim((string)$s)); };
    $parts = ['WCC-LINE', (string)(int)($row['line_id'] ?? 0)];
    if (!empty($row['sub_segment_id'])) $parts[] = $seg($row['sub_segment_id']);
    $name = $seg($row['name'] ?? '');
    if ($name !== '') $parts[] = mb_substr($name, 0, 40);
    if (!empty($row['old_code'])) $parts[] = $seg($row['old_code']);
    return implode('|', $parts);
}

function wcc_line_label_text_lines(array $row, array $cfg): array {
    $row = wcc_line_label_enrich($row);
    $f = json_decode($cfg['line_label_fields'] ?? '{}', true) ?: [];
    $lines = [['b', (string)($row['name'] ?? '')]];
    if (!empty($f['old_code']) && !empty($row['old_code'])) {
        $lines[] = ['n', (string)$row['old_code']];
    }
    if (!empty($f['sub_segment']) && !empty($row['sub_segment_id'])) {
        $lines[] = ['n', (string)$row['sub_segment_id']];
    }
    if (!empty($f['codes'])) {
        $bits = array_filter([$row['ws_code'] ?? '', $row['pu_c'] ?? '', $row['line_num'] ?? ''], fn($v) => $v !== '');
        if ($bits) $lines[] = ['n', implode(' · ', $bits)];
    }
    if (!empty($f['workshop']) && $row['location'] !== '') {
        $lines[] = ['n', $row['location']];
    }
    if (!empty($f['products']) && !empty($row['products_built'])) {
        $lines[] = ['n', (string)$row['products_built']];
    }
    return $lines;
}

/** Remap line_* settings onto the equipment-shaped keys the ZPL/grid helpers expect. */
function wcc_line_label_print_cfg(array $cfg): array {
    $out = $cfg;
    foreach ($cfg as $k => $v) {
        if (str_starts_with($k, 'line_label_')) {
            $out['equip_label_' . substr($k, strlen('line_label_'))] = $v;
        }
    }
    return $out;
}

function wcc_line_label_grid(array $cfg): array {
    return wcc_label_grid(wcc_line_label_print_cfg($cfg));
}

function wcc_line_label_zpl(array $row, array $cfg): string {
    $row = wcc_line_label_enrich($row);
    $payload = wcc_line_label_payload($row);
    $row['asset_uuid'] = $payload;
    return wcc_label_zpl($row, wcc_line_label_print_cfg($cfg), [
        'payload' => $payload,
        'lines'   => wcc_line_label_text_lines($row, $cfg),
        'qr'      => $payload,
    ]);
}
