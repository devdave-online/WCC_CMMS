<?php
/**
 * inc/pcm_wi.php - People & Competence: the WORK INSTRUCTION a training document is.
 *
 * A version's content (pcm_doc_versions.content) is JSON:
 *   { "wi": 1, "purpose": "...", "ppe": ["..."], "tools": ["..."], "parts": ["..."],
 *     "sections": [ { "title": "...", "steps": [ { "text": "...", "key_points": ["..."], "reasons": ["..."],
 *                                                  "callout": {"kind": "warning|caution|note", "text": "..."} | null,
 *                                                  "image": {"id": <pcm_doc_images.image_id>, "alt": "..."} | null } ] } ] }
 * The shape follows TWI Job Instruction (important step, key points, reasons) with ANSI Z535.6-style safety
 * messages placed BEFORE the step they guard. Everything is plain text: the renderer escapes every character.
 *
 * pcm_wi_parse() is the one gate: it normalises what an editor or an import sends (unknown keys dropped,
 * strings capped, empty steps and sections dropped) and refuses anything that is not this shape or exceeds
 * the counts below. Content written before this format ({"blocks": [...]} - the first editor and DTMS) is
 * read into it.
 */

require_once __DIR__ . '/i18n.php';

const PCM_WI_MAX_SECTIONS = 50;
const PCM_WI_MAX_STEPS    = 100;    /* per section */
const PCM_WI_MAX_TOTAL    = 500;    /* steps in the whole document */
const PCM_WI_MAX_LINES    = 10;     /* key points or reasons per step */
const PCM_WI_MAX_ITEMS    = 30;     /* PPE, tools or parts */
const PCM_WI_CALLOUTS     = ['warning', 'caution', 'note'];

function pcm_wi_empty(): array
{
    return ['wi' => 1, 'purpose' => '', 'ppe' => [], 'tools' => [], 'parts' => [], 'sections' => [['title' => '', 'steps' => []]]];
}

/** A list of short strings: trimmed, empty ones dropped, each capped; null when not a list or too many. */
function pcm_wi_list($v, int $max, int $len): ?array
{
    if ($v === null) { return []; }
    if (is_string($v)) { $v = preg_split('/\R/u', $v) ?: []; }
    if (!is_array($v)) { return null; }
    $out = [];
    foreach ($v as $s) {
        if (!is_scalar($s)) { return null; }
        $s = trim((string)$s);
        if ($s !== '') { $out[] = mb_substr($s, 0, $len); }
    }
    return count($out) > $max ? null : $out;
}

/**
 * Normalise content into the work-instruction shape, or null when it is not one.
 * @return array|null
 */
function pcm_wi_parse(?string $json): ?array
{
    $d = json_decode((string)$json, true);
    if (!is_array($d)) { return null; }
    if (!isset($d['wi']) && isset($d['blocks']) && is_array($d['blocks'])) { return pcm_wi_from_blocks($d['blocks']); }
    if ((int)($d['wi'] ?? 0) !== 1 || !isset($d['sections']) || !is_array($d['sections'])) { return null; }
    $out = ['wi' => 1, 'purpose' => mb_substr(trim((string)($d['purpose'] ?? '')), 0, 2000)];
    foreach (['ppe', 'tools', 'parts'] as $k) {
        $l = pcm_wi_list($d[$k] ?? [], PCM_WI_MAX_ITEMS, 100);
        if ($l === null) { return null; }
        $out[$k] = $l;
    }
    if (count($d['sections']) > PCM_WI_MAX_SECTIONS) { return null; }
    $out['sections'] = [];
    foreach ($d['sections'] as $sec) {
        if (!is_array($sec) || !is_array($sec['steps'] ?? [])) { return null; }
        if (count($sec['steps'] ?? []) > PCM_WI_MAX_STEPS) { return null; }
        $steps = [];
        foreach ($sec['steps'] ?? [] as $st) {
            if (!is_array($st)) { return null; }
            $kp = pcm_wi_list($st['key_points'] ?? [], PCM_WI_MAX_LINES, 300);
            $rs = pcm_wi_list($st['reasons'] ?? [], PCM_WI_MAX_LINES, 300);
            if ($kp === null || $rs === null) { return null; }
            $callout = null;
            if (is_array($st['callout'] ?? null) && trim((string)($st['callout']['text'] ?? '')) !== '') {
                $kind = (string)($st['callout']['kind'] ?? '');
                if (!in_array($kind, PCM_WI_CALLOUTS, true)) { return null; }
                $callout = ['kind' => $kind, 'text' => mb_substr(trim((string)$st['callout']['text']), 0, 500)];
            }
            $image = null;
            if (is_array($st['image'] ?? null) && (int)($st['image']['id'] ?? 0) > 0) {
                $image = ['id' => (int)$st['image']['id'], 'alt' => mb_substr(trim((string)($st['image']['alt'] ?? '')), 0, 200)];
            }
            $step = ['text' => mb_substr(trim((string)($st['text'] ?? '')), 0, 1000), 'key_points' => $kp, 'reasons' => $rs,
                     'callout' => $callout, 'image' => $image];
            if ($step['text'] === '' && $kp === [] && $rs === [] && $callout === null && $image === null) { continue; }   /* an empty row is not content */
            $steps[] = $step;
        }
        $title = mb_substr(trim((string)($sec['title'] ?? '')), 0, 200);
        if ($title === '' && $steps === []) { continue; }
        $out['sections'][] = ['title' => $title, 'steps' => $steps];
    }
    return pcm_wi_step_count($out) > PCM_WI_MAX_TOTAL ? null : $out;
}

/** The first editor's blocks (and DTMS's): a heading starts a section, a text block becomes a step. */
function pcm_wi_from_blocks(array $blocks): array
{
    $wi = ['wi' => 1, 'purpose' => '', 'ppe' => [], 'tools' => [], 'parts' => [], 'sections' => []];
    $cur = ['title' => '', 'steps' => []];
    foreach ($blocks as $b) {
        if (!is_array($b) || ($b['type'] ?? '') === 'participant') { continue; }
        if (($b['type'] ?? '') === 'heading') {
            if ($cur['title'] !== '' || $cur['steps'] !== []) { $wi['sections'][] = $cur; }
            $cur = ['title' => mb_substr(trim((string)($b['title'] ?? '')), 0, 200), 'steps' => []];
            continue;
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)($b['body'] ?? $b['content'] ?? '')) ?: []), static fn($l) => $l !== ''));
        $title = trim((string)($b['title'] ?? ''));
        $text = $title !== '' ? $title : (string)array_shift($lines);
        if ($text === '' && $lines === []) { continue; }
        $cur['steps'][] = ['text' => mb_substr($text, 0, 1000), 'key_points' => array_slice(array_map(static fn($l) => mb_substr($l, 0, 300), $lines), 0, PCM_WI_MAX_LINES),
                           'reasons' => [], 'callout' => null, 'image' => null];
    }
    if ($cur['title'] !== '' || $cur['steps'] !== []) { $wi['sections'][] = $cur; }
    return $wi;
}

/** Every image id a work instruction shows. */
function pcm_wi_image_ids(array $wi): array
{
    $ids = [];
    foreach ($wi['sections'] as $sec) {
        foreach ($sec['steps'] as $st) { if ($st['image'] !== null) { $ids[] = (int)$st['image']['id']; } }
    }
    return array_values(array_unique($ids));
}

/** How many steps it has. */
function pcm_wi_step_count(array $wi): int
{
    $n = 0;
    foreach ($wi['sections'] as $sec) { $n += count($sec['steps']); }
    return $n;
}

/* ------------------------------------------------------------------ rendering */

/**
 * The direction a document is written in: that of the first letter of its title, else of its first step. A
 * work instruction is laid out in ITS language's direction whatever the reader's interface is - an English SOP
 * read in Arabic keeps its numbers on the left beside the steps, as its printout does; only the labels follow
 * the reader.
 */
function pcm_wi_dir(array $wi, string $title): string
{
    $text = $title;
    foreach ($wi['sections'] as $sec) {
        $text .= ' ' . $sec['title'];
        foreach ($sec['steps'] as $st) { $text .= ' ' . $st['text']; }
        if (mb_strlen($text) > 400) { break; }
    }
    if (!preg_match('/\p{L}/u', $text, $m)) { return 'ltr'; }
    return preg_match('/[\p{Arabic}\p{Hebrew}\p{Syriac}\p{Thaana}\p{Nko}]/u', $m[0]) ? 'rtl' : 'ltr';
}

/** Step numbers: "1.2", or "2" when the document is one untitled section. */
function pcm_wi_numbering(array $wi): bool
{
    return !(count($wi['sections']) === 1 && $wi['sections'][0]['title'] === '');
}

/**
 * The work instruction as HTML, in the controlled-document layout every view shares - the page, the editor's
 * preview, the print. $meta: code, title, doc_type, number, status, owner, approved_by, approved_at, trains
 * (list of names). $images: [image_id => row] of this version. Every value is escaped; text blocks take their
 * direction from their own text (a document is written in the plant's language, not the reader's).
 */
function pcm_wi_render(array $wi, array $images, array $meta, string $mode = 'page'): string
{
    $e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $date = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '—';
    $bdi = static fn($s): string => '<bdi>' . $e($s) . '</bdi>';   /* a name or a date in the reader's script keeps its own order */
    $h = '<article class="pcm-wi pcm-wi-' . $e($mode) . '" dir="' . pcm_wi_dir($wi, (string)$meta['title']) . '">';

    /* the title block: what this is, which revision, who owns and who approved it */
    $h .= '<header class="pcm-wi-head"><div class="pcm-wi-id"><span class="pcm-wi-code">' . $e($meta['code']) . '</span>'
        . '<span class="pcm-wi-rev">' . __e('pcm.wi.rev', ['n' => $meta['number']]) . '</span>'
        . '<span class="pcm-wi-type">' . __e('pcm.doc.type.' . $meta['doc_type']) . '</span></div>'
        . '<h2 class="pcm-wi-title" dir="auto">' . $e($meta['title']) . '</h2>'
        . '<dl class="pcm-wi-meta">'
        . '<div><dt>' . __e('pcm.wi.owner') . '</dt><dd>' . $bdi($meta['owner'] ?: '—') . '</dd></div>'
        . '<div><dt>' . __e('pcm.wi.approved') . '</dt><dd>' . ($meta['approved_by'] ? $bdi($meta['approved_by']) . ' · ' . $bdi($date($meta['approved_at'])) : '—') . '</dd></div>'
        . '<div><dt>' . __e('pcm.wi.trains') . '</dt><dd>' . ($meta['trains'] ? implode(', ', array_map($bdi, $meta['trains'])) : '—') . '</dd></div>'
        . '</dl></header>';
    if (in_array($meta['status'], ['draft', 'review', 'superseded', 'withdrawn'], true)) {   /* not the version in force */
        $h .= '<p class="pcm-wi-banner" role="note">' . __e('pcm.wi.banner.' . $meta['status']) . '</p>';
    }

    if ($wi['purpose'] !== '') {
        $h .= '<section class="pcm-wi-purpose"><h3>' . __e('pcm.wi.purpose') . '</h3><p dir="auto">' . nl2br($e($wi['purpose']), false) . '</p></section>';
    }
    $req = '';
    foreach (['ppe' => '🦺', 'tools' => '🔧', 'parts' => '📦'] as $k => $icon) {
        if ($wi[$k] === []) { continue; }
        $req .= '<div class="pcm-wi-req-group"><h3><span aria-hidden="true">' . $icon . '</span> ' . __e('pcm.wi.' . $k) . '</h3><ul class="pcm-wi-chips">';
        foreach ($wi[$k] as $item) { $req .= '<li dir="auto">' . $e($item) . '</li>'; }
        $req .= '</ul></div>';
    }
    if ($req !== '') { $h .= '<section class="pcm-wi-req">' . $req . '</section>'; }

    $numbered = pcm_wi_numbering($wi);
    $h .= '<div class="pcm-wi-sections">';
    foreach ($wi['sections'] as $si => $sec) {
        $sn = $si + 1;
        $h .= '<section class="pcm-wi-section">';
        if ($sec['title'] !== '') { $h .= '<h3 class="pcm-wi-section-title"><span class="pcm-wi-n">' . $sn . '</span> <span dir="auto">' . $e($sec['title']) . '</span></h3>'; }
        $h .= '<ol class="pcm-wi-steps">';
        foreach ($sec['steps'] as $ti => $st) {
            $no = $numbered ? $sn . '.' . ($ti + 1) : (string)($ti + 1);
            $photo = $st['image'] !== null && isset($images[$st['image']['id']]);
            $h .= '<li class="pcm-wi-step' . ($photo ? ' has-photo' : '') . '"><span class="pcm-wi-stepno" aria-hidden="true">' . $e($no) . '</span><div class="pcm-wi-stepbody">';
            if ($st['callout'] !== null) {   /* the hazard is read before the step it guards */
                $icon = ['warning' => '⚠', 'caution' => '⚠', 'note' => 'ℹ'][$st['callout']['kind']];
                $h .= '<div class="pcm-wi-callout is-' . $e($st['callout']['kind']) . '" role="note"><strong><span aria-hidden="true">' . $icon . '</span> '
                    . __e('pcm.wi.callout.' . $st['callout']['kind']) . '</strong> <span dir="auto">' . $e($st['callout']['text']) . '</span></div>';
            }
            $h .= '<div class="pcm-wi-stepmain"><p class="pcm-wi-text" dir="auto"><span class="sr-only">' . __e('pcm.wi.step_n', ['n' => $no]) . ' </span>' . $e($st['text']) . '</p>';
            if ($st['key_points'] !== [] || $st['reasons'] !== []) {
                $h .= '<dl class="pcm-wi-tw">';
                foreach ($st['key_points'] as $kp) { $h .= '<div class="is-kp"><dt>' . __e('pcm.wi.key_point') . '</dt><dd dir="auto">' . $e($kp) . '</dd></div>'; }
                foreach ($st['reasons'] as $r) { $h .= '<div class="is-why"><dt>' . __e('pcm.wi.reason') . '</dt><dd dir="auto">' . $e($r) . '</dd></div>'; }
                $h .= '</dl>';
            }
            $h .= '</div>';
            if ($photo) {
                $src = '/_pcm/doc_image.php?id=' . (int)$st['image']['id'];
                $alt = $st['image']['alt'] !== '' ? $st['image']['alt'] : __('pcm.wi.photo_of', ['n' => $no]);
                $h .= '<figure class="pcm-wi-photo"><a href="' . $e($src) . '" target="_blank" rel="noopener"><img src="' . $e($src) . '" alt="' . $e($alt) . '" loading="lazy"></a>'
                    . ($st['image']['alt'] !== '' ? '<figcaption dir="auto">' . $e($st['image']['alt']) . '</figcaption>' : '') . '</figure>';
            }
            $h .= '</div></li>';
        }
        $h .= '</ol></section>';
    }
    if (pcm_wi_step_count($wi) === 0) { $h .= '<p class="pcm-empty">' . __e('pcm.doc.empty_body') . '</p>'; }
    $h .= '</div>';
    $h .= '<footer class="pcm-wi-foot">' . __e('pcm.wi.uncontrolled', ['code' => $meta['code'], 'n' => $meta['number']]) . '</footer>';
    return $h . '</article>';
}
