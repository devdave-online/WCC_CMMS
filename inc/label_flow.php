<?php
/**
 * Label text, line by line (OP-114): where the lines of a text break and stand when it has its own box or flows around the
 * logo and the code. js/label-flow.js is the same rule for the designer's preview; _audit/verify_label_designer.php
 * compares the two. Whole numbers only (printer dots, and thousandths for letter widths), so both give the same answer.
 *
 * WCC breaks the lines itself and prints each on its own. The printer's own wrapping knows no obstacles, and its letter
 * widths are not known here; the widths below are a little wide on purpose.
 */

const WCC_LABEL_LETTERS = [   /* the printer's scalable font 0, in thousandths of the letter height; any other ASCII sign 540 */
    280 => " !'|ijl.,:;I",
    360 => 'frt()[]{}/\\-`"*',
    620 => 'ABCDEFGHJKLNOPQRSTUVXYZ&#',
    820 => 'mwMW%@',
];

/** Width of a text in thousandths of a dot. */
function wcc_label_text_units(string $s, int $fh): int
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (WCC_LABEL_LETTERS as $units => $signs) {
            foreach (str_split($signs) as $c) { $map[$c] = $units; }
        }
    }
    $sum = 0;
    foreach (mb_str_split($s, 1, 'UTF-8') as $c) {
        $sum += $map[$c] ?? (strlen($c) === 1 ? 540 : (mb_ord($c, 'UTF-8') < 0x2E80 ? 620 : 1000));
    }
    return $sum * $fh;
}

/** Modules along one side of the printed code: QR at level Q as ^BQ prints it, or DataMatrix ECC 200. */
function wcc_label_code_modules(string $data, string $symbology): int
{
    if ($symbology === 'datamatrix') {
        /* two digits share a codeword, a sign beyond ASCII takes two */
        $n = 0;
        for ($i = 0, $len = strlen($data); $i < $len; $i++) {
            if ($i + 1 < $len && ctype_digit($data[$i]) && ctype_digit($data[$i + 1])) { $i++; }
            $n += ord($data[$i]) > 127 ? 2 : 1;
        }
        foreach ([3 => 10, 5 => 12, 8 => 14, 12 => 16, 18 => 18, 22 => 20, 30 => 22, 36 => 24, 44 => 26, 62 => 32, 86 => 36, 114 => 40, 144 => 44, 174 => 48, 204 => 52] as $cap => $side) {
            if ($n <= $cap) { return $side; }
        }
        return 64;
    }
    $caps = preg_match('~^[0-9]*$~D', $data) === 1 ? [27, 48, 77, 111, 144, 178, 207, 259, 312, 364, 427, 489, 580, 621, 703]
        : (preg_match('~^[0-9A-Z $%*+\-./:]*$~D', $data) === 1 ? [16, 29, 47, 67, 87, 108, 125, 157, 189, 221, 259, 296, 352, 376, 426]
        : [11, 20, 32, 46, 60, 74, 86, 108, 130, 151, 177, 203, 241, 258, 292]);
    foreach ($caps as $i => $cap) {
        if (strlen($data) <= $cap) { return 21 + 4 * $i; }
    }
    return 21 + 4 * count($caps);
}

/** What the texts flow around: the logo and the code, each when its switch is on and it is printed.
 *  @return list<array{0:int,1:int,2:int,3:int}> left, top, right, bottom, the margin included */
function wcc_label_flow_obstacles(array $layout, string $code, string $symbology): array
{
    $out = [];
    $add = static function (array $e, int $w, int $h) use (&$out): void {
        $m = max(0, min(200, (int)($e['margin'] ?? 0)));
        $x = (int)($e['x'] ?? 0);
        $y = (int)($e['y'] ?? 0);
        $out[] = [$x - $m, $y - $m, $x + $w + $m, $y + $h + $m];
    };
    $logo = $layout['logo'] ?? [];
    if (!empty($logo['flow']) && !empty($logo['enabled']) && !empty($logo['hex'])) {
        $add($logo, max(1, (int)($logo['width'] ?? 0)), max(1, (int)($logo['height'] ?? 0)));
    }
    $qr = $layout['qr'] ?? [];
    if (!empty($qr['flow']) && !empty($qr['enabled'])) {
        /* the designer keeps the room the longest code of the register needs: every label then breaks as the preview shows */
        $side = max(wcc_label_code_modules($code, $symbology), min(200, (int)($qr['modules'] ?? 0))) * max(1, (int)($qr['size'] ?? 4));
        $add($qr, $side, $side);
    }
    return $out;
}

/** The widest free part of a line, the left one when two are equal, and the height at which an obstacle ends.
 *  @return array{0:int,1:int,2:?int} left, width, next height (null: nothing in the way) */
function wcc_label_free_part(int $x, int $w, int $y, int $fh, array $obstacles): array
{
    $free = [[$x, $x + $w]];
    $next = null;
    foreach ($obstacles as [$l, $t, $r, $b]) {
        if ($t >= $y + $fh || $b <= $y || $l >= $x + $w || $r <= $x) { continue; }
        $next = $next === null ? $b : min($next, $b);
        $rest = [];
        foreach ($free as [$a, $z]) {
            if ($r <= $a || $l >= $z) { $rest[] = [$a, $z]; continue; }
            if ($l > $a) { $rest[] = [$a, $l]; }
            if ($r < $z) { $rest[] = [$r, $z]; }
        }
        $free = $rest;
    }
    $best = [$x, 0];
    foreach ($free as [$a, $z]) {
        if ($z - $a > $best[1] || ($z - $a === $best[1] && $a < $best[0])) { $best = [$a, $z - $a]; }
    }
    return [$best[0], $best[1], $next];
}

/** Break a text into lines at one letter height. A word that does not fit beside an obstacle goes below it; a word wider
 *  than the whole box is cut. @return list<array{0:int,1:int,2:int,3:string}> left, top, width, text */
function wcc_label_break(string $text, int $x, int $y, int $w, int $fh, array $obstacles): array
{
    $lines = [];
    foreach (explode("\n", str_replace(["\r", "\t"], ['', ' '], $text)) as $para) {
        $words = array_values(array_filter(explode(' ', $para), static fn(string $s): bool => $s !== ''));
        if ($words === []) { $y += $fh; continue; }
        while ($words !== []) {
            [$sx, $sw, $next] = wcc_label_free_part($x, $w, $y, $fh, $obstacles);
            $line = '';
            while ($words !== [] && wcc_label_text_units(($line === '' ? '' : $line . ' ') . $words[0], $fh) <= $sw * 1000) {
                $line .= ($line === '' ? '' : ' ') . array_shift($words);
            }
            if ($line === '') {
                if ($next !== null && ($sw < 3 * $fh || wcc_label_text_units($words[0], $fh) <= $w * 1000)) { $y = $next; continue; }
                $signs = mb_str_split($words[0], 1, 'UTF-8');
                do { $line .= array_shift($signs); } while ($signs !== [] && wcc_label_text_units($line . $signs[0], $fh) <= $sw * 1000);
                if ($signs === []) { array_shift($words); } else { $words[0] = implode('', $signs); }
            }
            $lines[] = [$sx, $y, $sw, $line];
            $y += $fh;
        }
    }
    return $lines;
}

/** The lines of a text and its letter height. "Shrink" looks for the largest height at which the text is one line, first
 *  where it starts, then below what is in the way. @return array{0:int,1:list<array{0:int,1:int,2:int,3:string}>} */
function wcc_label_flow(string $text, int $x, int $y, int $w, int $fh, array $obstacles, bool $shrink): array
{
    $fh = max(8, $fh);
    if ($shrink) {
        foreach ([true, false] as $here) {
            for ($f = $fh; $f >= 8; $f--) {
                $lines = wcc_label_break($text, $x, $y, $w, $f, $obstacles);
                if (count($lines) === 1 && (!$here || $lines[0][1] === $y)) { return [$f, $lines]; }
            }
        }
        $fh = 8;
    }
    return [$fh, wcc_label_break($text, $x, $y, $w, $fh, $obstacles)];
}

/** One printed text of the designer's layout - a data field or the footer - or null when it uses neither its own box nor
 *  the flow, and is printed as it always was.
 *  @return ?array{0:int,1:list<array{0:int,1:int,2:int,3:string}>,2:string} letter height, lines, L / C / R */
function wcc_label_text_lines_of(array $layout, array $f, string $text, int $labelW, int $pad, array $obstacles, bool $footer): ?array
{
    $own = !empty($f['box']);
    if (!$own && $obstacles === []) { return null; }
    $align = ['left' => 'L', 'center' => 'C', 'right' => 'R'][strtolower(trim((string)($f['align'] ?? '')))] ?? null;
    $y = max(0, (int)($f['y'] ?? 0));
    $fh = max(8, (int)($f['font_size'] ?? 24));
    $shrink = !$footer && strtolower(trim((string)($f['overflow'] ?? 'wrap'))) === 'shrink';
    if ($own || (!$footer && $align === null)) {
        $x = max(0, (int)($f['x'] ?? 0));
        $w = $own ? (int)($footer ? ($f['max_width'] ?? 0) : ($f['w'] ?? 0)) : 0;
        if ($w <= 0) { $w = max(20, $labelW - $x); }
    } else {
        /* the whole label, or the strip beside the logo; text that flows around the logo needs no strip */
        $strip = $layout;
        $fit = !$footer && !empty($f['fit_logo']);
        if (!empty($layout['logo']['flow'])) { $fit = false; $strip['logo'] = []; }
        [$x, $w] = $footer ? wcc_label_justify_block($labelW, $pad, $strip, false)
                           : wcc_label_justify_block($labelW, $pad, $strip, $fit, $y, $shrink ? $fh : $fh * 2);
    }
    [$fh, $lines] = wcc_label_flow($text, $x, $y, $w, $fh, $obstacles, $shrink);
    return [$fh, $lines, $align ?? ($footer ? 'C' : 'L')];
}

/** The lines as ZPL. A centred or right-aligned line gets the widest box with the same middle or right edge, so the
 *  printer has no reason to break it again. */
function wcc_label_lines_zpl(int $fh, array $lines, string $align, string $font, int $labelW): string
{
    $zpl = '';
    foreach ($lines as [$x, $y, $w, $text]) {
        if ($align === 'R') {
            $zpl .= "^FO0,{$y}^A{$font}N,{$fh},{$fh}^FB" . ($x + $w) . ",1,0,R^FD{$text}^FS";
        } elseif ($align === 'C') {
            $mid2 = 2 * $x + $w;
            $bw = max(1, min($mid2, 2 * $labelW - $mid2));
            $zpl .= '^FO' . max(0, intdiv($mid2 - $bw, 2)) . ",{$y}^A{$font}N,{$fh},{$fh}^FB{$bw},1,0,C^FD{$text}^FS";
        } else {
            $zpl .= "^FO{$x},{$y}^A{$font}N,{$fh},{$fh}^FD{$text}^FS";
        }
    }
    return $zpl;
}
