<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * Real Excel files (.xlsx), written and read with nothing but zlib.
 *
 * David, 2026-09-19: "cvs or excel (xls/xlsx) files required... were in 2026 not in the 2000's".
 *
 * An .xlsx is a zip of XML parts. The obvious way to handle one is ZipArchive - which THIS PHP
 * does not have (php_zip.dll is present but commented out in php.ini), and which a plant server
 * may equally not have. A package that only works where an extension happens to be enabled is not
 * ready to go, so the zip layer is here: ZipArchive when it exists, and a direct reader/writer
 * (local headers, central directory, gzdeflate/gzinflate from zlib) when it does not.
 *
 * Scope, stated rather than discovered later:
 *   - writes one sheet, strings inline, real dates, a bold header row. No formulas, no merges, no charts.
 *   - reads the first worksheet: shared strings, inline strings, numbers, and dates (serial
 *     numbers converted through the 1899-12-30 epoch when the cell carries a date format).
 *   - .xls (the pre-2007 binary format) is NOT supported. Excel saves .xlsx by default and
 *     converts an .xls in two clicks; a BIFF parser is a different project.
 */

/* ============================================================================ writing */

/**
 * Build an .xlsx from rows of scalars. The first row is treated as the header and made bold.
 *
 * A DateTimeInterface becomes a real date (with its time when it is not midnight). Text that starts like a formula
 * (= + - @) carries Excel's text mark, so it stays text also after someone edits the cell (OP-108).
 *
 * @param array<int,array<int,string|int|float|DateTimeInterface|null>> $rows
 * @param array{text?:list<int>, widths?:array<int,int>, freeze?:bool} $opts  text: columns (from 0) formatted as text, so
 *        a code keeps its leading zeros when it is edited; widths: column => characters; freeze: the heading row stays put
 */
function wcc_xlsx_write(array $rows, string $sheetName = 'Sheet1', array $opts = []): string
{
    $textCols = array_fill_keys($opts['text'] ?? [], true);
    $sheetName = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/', '-', $sheetName);
    $sheetName = mb_substr($sheetName !== '' ? $sheetName : 'Sheet1', 0, 31);

    $xmlRows = '';
    foreach ($rows as $r => $row) {
        $cells = '';
        $c = 0;
        foreach ($row as $value) {
            $ref = wcc_xlsx_col_name($c) . ($r + 1);
            $style = $r === 0 ? ' s="1"' : '';
            if ($value === null || $value === '') {
                $c++;
                continue;                       /* an empty cell is simply absent */
            }
            if ($value instanceof DateTimeInterface) {
                /* Excel counts days; 1970-01-01 is day 25569 */
                $day = intdiv((int)gmmktime(0, 0, 0, (int)$value->format('n'), (int)$value->format('j'), (int)$value->format('Y')), 86400) + 25569;
                $sec = (int)$value->format('G') * 3600 + (int)$value->format('i') * 60 + (int)$value->format('s');
                $cells .= '<c r="' . $ref . '" s="' . ($sec > 0 ? 3 : 2) . '"><v>' . ($sec > 0 ? round($day + $sec / 86400, 8) : $day) . '</v></c>';
            } elseif (is_int($value) || is_float($value)) {
                $cells .= '<c r="' . $ref . '"' . $style . '><v>' . $value . '</v></c>';
            } else {
                /* inline strings: no sharedStrings part to keep in step, and Excel reads them */
                $value = mb_substr((string)$value, 0, 32767);   /* the longest text a cell may hold */
                if ($r > 0) {
                    $formula = preg_match('/^[=+\-@\t\r]/', $value) === 1;
                    $style = isset($textCols[$c]) ? ($formula ? ' s="6"' : ' s="5"') : ($formula ? ' s="4"' : '');
                }
                $cells .= '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">'
                        . wcc_xlsx_esc($value) . '</t></is></c>';
            }
            $c++;
        }
        $xmlRows .= '<row r="' . ($r + 1) . '">' . $cells . '</row>';
    }

    $colXml = '';
    foreach ($opts['widths'] ?? [] as $i => $w) { $colXml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (int)$w . '" customWidth="1"/>'; }

    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . (!empty($opts['freeze']) ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' : '')
        . ($colXml !== '' ? '<cols>' . $colXml . '</cols>' : '')
        . '<sheetData>' . $xmlRows . '</sheetData></worksheet>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . wcc_xlsx_esc($sheetName) . '" sheetId="1" r:id="rId1"/></sheets></workbook>';

    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
        . ' Target="worksheets/sheet1.xml"/></Relationships>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
        . ' Target="xl/workbook.xml"/></Relationships>';

    /* 0 normal, 1 the bold heading, 2 date, 3 date and time, 4 text that starts like a formula, 5 text, 6 both */
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
        . '<borders count="1"><border/></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '<cellXfs count="7"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="14" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="22" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" quotePrefix="1"/>'
        . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" quotePrefix="1"/></cellXfs>'
        . '</styleSheet>';

    $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    return wcc_zip_write([
        '[Content_Types].xml'      => $types,
        '_rels/.rels'              => $rels,
        'xl/workbook.xml'          => $workbook,
        'xl/_rels/workbook.xml.rels' => $wbRels,
        'xl/styles.xml'            => $styles,
        'xl/worksheets/sheet1.xml' => $sheet,
    ]);
}

function wcc_xlsx_esc(string $v): string
{
    /* control characters are illegal in XML 1.0 and make Excel refuse the whole file */
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? $v;
    return htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** 0 -> A, 25 -> Z, 26 -> AA */
function wcc_xlsx_col_name(int $i): string
{
    $s = '';
    $i++;
    while ($i > 0) {
        $m = ($i - 1) % 26;
        $s = chr(65 + $m) . $s;
        $i = (int)(($i - $m) / 26);
    }
    return $s;
}

/* ============================================================================ reading */

/**
 * Read the first worksheet of an .xlsx into rows of strings.
 *
 * @return array{ok:bool, rows:array<int,array<int,string>>, error:?string}
 */
function wcc_xlsx_read(string $path): array
{
    $parts = wcc_zip_read($path, [
        'xl/sharedStrings.xml', 'xl/styles.xml',
        'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet.xml',
    ]);
    if ($parts === null) {
        return ['ok' => false, 'rows' => [], 'error' => __('api.msg.this_file_is_not_a_readable_xlsx_the_zip_could_not_be_598c')];
    }
    $sheetXml = $parts['xl/worksheets/sheet1.xml'] ?? $parts['xl/worksheets/sheet.xml'] ?? null;
    if ($sheetXml === null) {
        foreach ($parts as $name => $body) {
            if (str_starts_with($name, 'xl/worksheets/') && str_ends_with($name, '.xml')) { $sheetXml = $body; break; }
        }
    }
    if (!is_string($sheetXml) || $sheetXml === '') {
        return ['ok' => false, 'rows' => [], 'error' => __('api.msg.no_worksheet_found_inside_the_file')];
    }

    /* shared strings */
    $shared = [];
    if (!empty($parts['xl/sharedStrings.xml'])) {
        $sx = @simplexml_load_string($parts['xl/sharedStrings.xml']);
        if ($sx !== false) {
            foreach ($sx->si as $si) {
                $shared[] = trim((string)($si->t ?? '')) !== ''
                    ? (string)$si->t
                    : implode('', array_map(static fn($r) => (string)$r->t, iterator_to_array($si->r ?? [], false)));
            }
        }
    }

    /* which cell formats are dates - otherwise a date arrives as 45000 */
    $dateStyles = [];
    if (!empty($parts['xl/styles.xml'])) {
        $st = @simplexml_load_string($parts['xl/styles.xml']);
        if ($st !== false && isset($st->cellXfs->xf)) {
            $custom = [];
            if (isset($st->numFmts->numFmt)) {
                foreach ($st->numFmts->numFmt as $nf) {
                    $code = (string)$nf['formatCode'];
                    if (preg_match('/[dmyh]/i', $code) && !preg_match('/\[[^\]]*\]/', $code)) {
                        $custom[(int)$nf['numFmtId']] = true;
                    }
                }
            }
            $builtin = array_flip([14, 15, 16, 17, 22, 27, 30, 36, 45, 46, 47, 50, 57]);
            $i = 0;
            foreach ($st->cellXfs->xf as $xf) {
                $id = (int)$xf['numFmtId'];
                if (isset($builtin[$id]) || isset($custom[$id])) { $dateStyles[$i] = true; }
                $i++;
            }
        }
    }

    $sx = @simplexml_load_string($sheetXml);
    if ($sx === false) {
        return ['ok' => false, 'rows' => [], 'error' => __('api.msg.the_worksheet_inside_the_file_could_not_be_parsed')];
    }

    $rows = [];
    foreach ($sx->sheetData->row as $row) {
        $r = ((int)$row['r'] ?: count($rows) + 1) - 1;
        $cells = [];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $col = 0;
            if ($ref !== '' && preg_match('/^([A-Z]+)/', $ref, $m)) {
                $col = -1;
                foreach (str_split($m[1]) as $ch) { $col = ($col + 1) * 26 + (ord($ch) - 65); }
            } else {
                $col = count($cells);
            }
            $type = (string)$c['t'];
            if ($type === 's') {
                $value = $shared[(int)$c->v] ?? '';
            } elseif ($type === 'inlineStr') {
                $value = (string)($c->is->t ?? '');
            } elseif ($type === 'str') {
                $value = (string)($c->v ?? '');
            } else {
                $value = (string)($c->v ?? '');
                $sIdx = (string)$c['s'];
                if ($value !== '' && is_numeric($value) && $sIdx !== '' && isset($dateStyles[(int)$sIdx])) {
                    /* Excel's epoch is 1899-12-30 (its 1900 leap-year bug included) */
                    $ts = (int)round(((float)$value - 25569) * 86400);
                    $value = gmdate('Y-m-d', $ts);
                }
            }
            $cells[$col] = trim((string)$value);
        }
        if ($cells === []) { continue; }
        ksort($cells);
        $max = max(array_keys($cells));
        $flat = [];
        for ($i = 0; $i <= $max; $i++) { $flat[] = $cells[$i] ?? ''; }
        $rows[$r] = $flat;
    }
    ksort($rows);
    return ['ok' => true, 'rows' => array_values($rows), 'error' => null];
}

/* ============================================================================ the zip layer */

/** @param array<string,string> $files name => contents */
function wcc_zip_write(array $files): string
{
    if (class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'wccxlsx');
        $z = new ZipArchive();
        if ($z->open($tmp, ZipArchive::OVERWRITE) === true) {
            foreach ($files as $name => $body) { $z->addFromString($name, $body); }
            $z->close();
            $out = (string)file_get_contents($tmp);
            @unlink($tmp);
            return $out;
        }
        @unlink($tmp);
    }

    /* No ZipArchive: write the container directly. Deflate through zlib, which IS loaded. */
    $local = '';
    $central = '';
    $offset = 0;
    foreach ($files as $name => $body) {
        $crc  = crc32($body);
        $size = strlen($body);
        $comp = function_exists('gzdeflate') ? (string)gzdeflate($body, 6) : $body;
        $method = ($comp !== '' && strlen($comp) < $size) ? 8 : 0;
        if ($method === 0) { $comp = $body; }
        $csize = strlen($comp);

        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, 0, 0, $crc, $csize, $size, strlen($name), 0) . $name;
        $local .= $header . $comp;

        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, 0, 0, $crc, $csize, $size,
                strlen($name), 0, 0, 0, 0, 32, $offset) . $name;
        $offset += strlen($header) + $csize;
    }
    $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), $offset, 0);
    return $local . $central . $eocd;
}

/**
 * Read named entries out of a zip. Returns null if the file is not a zip at all.
 *
 * @param array<int,string> $wanted
 * @return array<string,string>|null
 */
function wcc_zip_read(string $path, array $wanted): ?array
{
    if (!is_file($path)) { return null; }

    if (class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($path) !== true) { return null; }
        $out = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $name = (string)$z->getNameIndex($i);
            if (in_array($name, $wanted, true) || str_starts_with($name, 'xl/worksheets/')) {
                $out[$name] = (string)$z->getFromIndex($i);
            }
        }
        $z->close();
        return $out;
    }

    $raw = (string)file_get_contents($path);
    if (strncmp($raw, "PK\x03\x04", 4) !== 0) { return null; }

    /* find the end-of-central-directory record, scanning back over any comment */
    $eocd = false;
    for ($i = strlen($raw) - 22; $i >= 0 && $i > strlen($raw) - 22 - 65536; $i--) {
        if (substr($raw, $i, 4) === "PK\x05\x06") { $eocd = $i; break; }
    }
    if ($eocd === false) { return null; }
    $end = unpack('Vsig/vdisk/vcddisk/vcount/vtotal/Vsize/Voffset/vcomment', substr($raw, $eocd, 22));
    if (!is_array($end)) { return null; }

    $out = [];
    $p = (int)$end['offset'];
    for ($n = 0; $n < (int)$end['total']; $n++) {
        if (substr($raw, $p, 4) !== "PK\x01\x02") { break; }
        $cd = unpack('Vsig/vver/vmin/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnamelen/vextralen/vcommentlen/vdisk/vinternal/Vexternal/Vlocal', substr($raw, $p, 46));
        $name = substr($raw, $p + 46, (int)$cd['namelen']);
        $p += 46 + (int)$cd['namelen'] + (int)$cd['extralen'] + (int)$cd['commentlen'];

        if (!in_array($name, $wanted, true) && !str_starts_with($name, 'xl/worksheets/')) { continue; }

        $lp = (int)$cd['local'];
        if (substr($raw, $lp, 4) !== "PK\x03\x04") { continue; }
        $lh = unpack('Vsig/vver/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnamelen/vextralen', substr($raw, $lp, 30));
        $data = substr($raw, $lp + 30 + (int)$lh['namelen'] + (int)$lh['extralen'], (int)$cd['csize']);
        if ((int)$cd['method'] === 8) {
            $data = function_exists('gzinflate') ? (string)@gzinflate($data) : '';
        }
        $out[$name] = $data;
    }
    return $out;
}
