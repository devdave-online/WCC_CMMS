<?php
/**
 * Which way the visual passcode is drawn.
 *
 * The challenge asks the same question whichever style is chosen - nine symbols, pick three in
 * order - and inc/lite2fa.php decides whether the answer is right. A style is presentation only:
 * a stylesheet, some markup, and the three callbacks js/lite2fa-core.js will call. None of them
 * can change who gets in.
 *
 * That separation is the point. A site picks the one that suits the room it is mounted in - a
 * shop-floor terminal in bright light wants something different from a supervisor's office - and
 * nobody has to touch the code that verifies a passcode to give them it.
 */

const WCC_PASSCODE_STYLE_KEY     = 'mfa_style';
const WCC_PASSCODE_STYLE_DEFAULT = 'charged';

/**
 * The styles this application ships.
 *
 *   charged        nine nodes on a still line. Nothing moves until you touch it; choosing a symbol sends a discharge down
 *                  the rail, and the line only sweeps when you are let in.
 *   constellation  the symbols are scattered like stars. Each choice draws the next leg of a path between them, so the
 *                  sequence you are entering is something you can see.
 *   orbital        the symbols sit on a slowly turning ring. Choosing one locks it into the chamber at the centre. The most
 *                  theatrical, and the only one that moves what you are aiming at.
 *
 * @var array<string,array{name:string}> name: the key of the style's name
 */
const WCC_PASSCODE_STYLES = [
    'charged'       => ['name' => 'lite2fa.style.charged'],
    'constellation' => ['name' => 'lite2fa.style.constellation'],
    'orbital'       => ['name' => 'lite2fa.style.orbital'],
];

/** Validate a style name from anywhere. Null means refuse. */
function wcc_passcode_style_valid($raw): ?string
{
    if (!is_string($raw)) { return null; }
    $raw = trim($raw);
    return array_key_exists($raw, WCC_PASSCODE_STYLES) ? $raw : null;
}

/**
 * The style this site uses. Falls back to the shipped default and says so in the log - a stored
 * value naming a style that does not exist means somebody removed one, which is worth seeing.
 */
function wcc_passcode_style(PDO $pdo): string
{
    $raw = null;
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_PASSCODE_STYLE_KEY]);
        $v = $st->fetchColumn();
        $raw = ($v === false) ? null : (string)$v;
    } catch (PDOException $e) {
        error_log('[WCC passcode] style read failed: ' . $e->getMessage());
    }

    $style = wcc_passcode_style_valid($raw);
    if ($style === null) {
        if ($raw !== null && $raw !== '') {
            error_log('[WCC passcode] ' . WCC_PASSCODE_STYLE_KEY . ' is "' . $raw
                    . '", which is not a style this build ships - using ' . WCC_PASSCODE_STYLE_DEFAULT);
        }
        $style = WCC_PASSCODE_STYLE_DEFAULT;
    }
    return $style;
}

/**
 * A rejected value, rendered so it can appear in a message and a log without carrying anything.
 *
 * Alphanumerics, dash and underscore only, capped at 32 characters - which cannot express markup,
 * a CR/LF, or a SQL fragment. Anything that is not a string is reported by type instead, because
 * "an array was given" is the useful fact there.
 *
 * @param mixed $value
 */
function wcc_passcode_describe($value): string
{
    if (!is_string($value)) { return '(' . gettype($value) . ')'; }
    $safe = (string)preg_replace('/[^A-Za-z0-9_-]/', '', substr($value, 0, 32));
    return $safe === '' ? '(empty or non-printable)' : $safe;
}

/** Store a style. Throws rather than guessing when the name is not one of ours. */
function wcc_passcode_style_set(PDO $pdo, $style): string
{
    $new = wcc_passcode_style_valid($style);
    if ($new === null) {
        /* The rejected value is described, not echoed. An exception message is not a safe place
           to put request data: WCC's handler logs it and shows a friendly page, but that is one
           ini setting away from being rendered, and the value reaching here is by definition one
           the allow-list refused. Psalm reported this as TaintedHtml and was right to. */
        throw new InvalidArgumentException('not a passcode style: ' . wcc_passcode_describe($style));
    }
    $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value)
                   VALUES ('Security', ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
        ->execute([WCC_PASSCODE_STYLE_KEY, $new]);
    return $new;
}

/**
 * The file that draws it.
 *
 * Resolved from the registry, never from the request: a style name reaching this function has
 * already been through wcc_passcode_style_valid(), so nothing user-supplied ever becomes part
 * of a path. (This codebase has had two arbitrary-read holes from request data in file paths;
 * the rule now is that the allow-list IS the resolver.)
 */
function wcc_passcode_style_file(string $style): string
{
    $safe = wcc_passcode_style_valid($style) ?? WCC_PASSCODE_STYLE_DEFAULT;
    return __DIR__ . '/lite2fa_styles/' . $safe . '.php';
}
