<?php
/**
 * A PDF to a printer in the network (OP-111, David 2026-12-24).
 *
 *   raw  port 9100: the file as it is, with PJL before it that names the language. The printer must read PDF itself.
 *   ipp  port 631, /ipp/print: a Print-Job request (RFC 8011) without encryption.
 *
 * This must not become a way to look around in the network: only these two ports; only private or link-local addresses unless the
 * caller allows more; a name is resolved and judged at every print and the connection goes to the very address that was judged; and
 * nothing of what the other side answers is handed on - the result is one of four words:
 *   sent | address (not allowed, or the name is not known) | unreachable | refused
 */
require_once __DIR__ . '/net_private.php';

const WCC_PRINTER_PORTS = ['raw' => 9100, 'ipp' => 631];
const WCC_PRINTER_CONNECT = 5;    /* seconds */
const WCC_PRINTER_SECONDS = 60;

/** A host as it is stored: without spaces and brackets, small letters. */
function wcc_printer_host(string $host): string
{
    $host = strtolower(trim($host));
    return preg_match('/^\[([0-9a-f:.]+)\]$/D', $host, $m) === 1 ? $m[1] : $host;
}

/**
 * The addresses a print may go to, or [] when one of them is not allowed.
 * @param callable(string):list<string>|null $resolve how a name becomes addresses; the tests give their own
 * @return list<string>
 */
function wcc_printer_addresses(string $host, bool $any, ?callable $resolve = null): array
{
    $ips = ($resolve ?? 'wcc_net_addresses')($host);
    foreach ($ips as $ip) {
        $k = wcc_net_ip_kind($ip);
        if ($k === 'bad' || (!$any && $k !== 'private')) { return []; }
    }
    return array_slice($ips, 0, 3);
}

/** The bytes of a raw job. $job: title, paper, colour, two_sided, landscape. @param array<string,mixed> $job */
function wcc_printer_pjl(string $pdf, array $job): string
{
    $esc = "\x1B%-12345X";
    $name = substr((string)preg_replace('/[^A-Za-z0-9 ._-]+/', '-', (string)($job['title'] ?? '')), 0, 60);   /* PJL is a line of text: nothing may end it */
    return $esc . "@PJL JOB NAME=\"$name\"\r\n"
        . '@PJL SET PAPER=' . match ($job['paper'] ?? '') { 'A3' => 'A3', 'Letter' => 'LETTER', default => 'A4' } . "\r\n"
        . '@PJL SET RENDERMODE=' . (!empty($job['colour']) ? 'COLOR' : 'GRAYSCALE') . "\r\n"
        . (!empty($job['two_sided']) ? "@PJL SET DUPLEX=ON\r\n@PJL SET BINDING=" . (!empty($job['landscape']) ? 'SHORTEDGE' : 'LONGEDGE') . "\r\n" : "@PJL SET DUPLEX=OFF\r\n")
        . "@PJL ENTER LANGUAGE=PDF\r\n" . $pdf . $esc . "@PJL EOJ\r\n" . $esc;
}

/** The bytes of an IPP request, HTTP head included. @param array<string,mixed> $job */
function wcc_printer_ipp(string $pdf, string $host, array $job): string
{
    $h = str_contains($host, ':') ? '[' . $host . ']' : $host;
    $a = static fn(int $tag, string $name, string $value): string => chr($tag) . pack('n', strlen($name)) . $name . pack('n', strlen($value)) . $value;
    $title = trim((string)mb_strcut((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)($job['title'] ?? '')), 0, 200, 'UTF-8'));
    $body = "\x02\x00" . pack('n', 0x0002) . pack('N', random_int(1, 0x7FFFFFFF)) . "\x01"
        . $a(0x47, 'attributes-charset', 'utf-8') . $a(0x48, 'attributes-natural-language', 'en')
        . $a(0x45, 'printer-uri', 'ipp://' . $h . ':631/ipp/print') . $a(0x42, 'requesting-user-name', 'WCC')
        . $a(0x42, 'job-name', $title !== '' ? $title : 'WCC') . $a(0x49, 'document-format', 'application/pdf')
        . "\x02"
        . $a(0x44, 'media', match ($job['paper'] ?? '') { 'A3' => 'iso_a3_297x420mm', 'Letter' => 'na_letter_8.5x11in', default => 'iso_a4_210x297mm' })
        . $a(0x44, 'sides', empty($job['two_sided']) ? 'one-sided' : (!empty($job['landscape']) ? 'two-sided-short-edge' : 'two-sided-long-edge'))
        . $a(0x44, 'print-color-mode', !empty($job['colour']) ? 'color' : 'monochrome')
        . "\x03" . $pdf;
    return "POST /ipp/print HTTP/1.1\r\nHost: " . $h . ":631\r\nContent-Type: application/ipp\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\nUser-Agent: WCC\r\n\r\n" . $body;
}

/** Did an IPP printer take the job? Its answer is read here and goes nowhere else. */
function wcc_printer_ipp_took(string $answer): bool
{
    $cut = strpos($answer, "\r\n\r\n");
    if ($cut === false || preg_match('~^HTTP/1\.[01] 200[ \r]~', $answer) !== 1) { return false; }
    $body = substr($answer, $cut + 4);
    if (preg_match('/^transfer-encoding:\s*chunked\s*$/mi', substr($answer, 0, $cut)) === 1) { $body = (string)preg_replace('/^[0-9a-fA-F]+[^\r\n]*\r\n/', '', $body, 1); }
    return strlen($body) >= 8 && (int)(unpack('n', substr($body, 2, 2))[1] ?? 0xFFFF) < 0x0100;   /* successful-ok ... */
}

/**
 * Send a PDF. $job: title, paper, colour, two_sided, landscape.
 * @param array<string,mixed> $job
 * @param callable(string):list<string>|null $resolve
 */
function wcc_printer_send(string $kind, string $host, string $pdf, array $job, bool $any, ?callable $resolve = null): string
{
    $port = WCC_PRINTER_PORTS[$kind] ?? null;
    if ($port === null) { return 'address'; }
    $ips = wcc_printer_addresses($host, $any, $resolve);
    if ($ips === []) { return 'address'; }
    $s = false;
    foreach ($ips as $ip) {
        $s = @stream_socket_client('tcp://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port, $no, $msg, WCC_PRINTER_CONNECT);
        if ($s !== false) { break; }
    }
    if ($s === false) { return 'unreachable'; }
    try {
        stream_set_blocking($s, false);
        $until = microtime(true) + WCC_PRINTER_SECONDS;
        $data = $kind === 'raw' ? wcc_printer_pjl($pdf, $job) : wcc_printer_ipp($pdf, $host, $job);
        for ($off = 0, $len = strlen($data); $off < $len;) {
            $r = null; $w = [$s]; $x = null;
            $left = $until - microtime(true);
            if ($left <= 0 || @stream_select($r, $w, $x, (int)ceil($left)) !== 1) { return 'unreachable'; }
            $n = @fwrite($s, substr($data, $off, 65536));
            if ($n === false || $n === 0) { return $kind === 'ipp' ? 'refused' : 'unreachable'; }   /* writable and yet nothing goes: it hung up */
            $off += $n;
        }
        if ($kind === 'raw') {
            /* all handed over: close our side and wait for the printer to close its own, so that the end is not lost. What it says is not read out */
            @stream_socket_shutdown($s, STREAM_SHUT_WR);
            for ($end = microtime(true) + 3; microtime(true) < $end && !feof($s);) { $r = [$s]; $w = null; $x = null; if (@stream_select($r, $w, $x, 1) === 1) { @fread($s, 8192); } }
            return 'sent';
        }
        $answer = '';
        while (strlen($answer) < 65536 && !feof($s) && microtime(true) < $until) {
            $r = [$s]; $w = null; $x = null;
            if (@stream_select($r, $w, $x, 1) === 1) { $answer .= (string)@fread($s, 8192); }
            if (wcc_printer_ipp_took($answer)) { return 'sent'; }
        }
        return 'refused';
    } finally {
        fclose($s);
    }
}
