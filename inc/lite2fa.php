<?php
/**
 * The visual passcode: one definition of what a secret is, and what the challenge looks like.
 *
 * Until 2026-09-22 this lived as two copies of a 40-element icon list and an implicit contract
 * nobody checked. That cost David his own installation: `users.lite_2fa_secret` was VARCHAR(64)
 * while the JSON it stores is 105-145 characters, so MariaDB - running here without
 * STRICT_TRANS_TABLES - CUT every passcode to 64 bytes on write and reported success:
 *
 *     [{"icon":"flame","color":"#ef4444"},{"icon":"circle-key","color"
 *
 * json_decode() of that is null. lite_2fa.php builds its rail by adding the three correct
 * symbols first - `foreach ($secret as $s)` - which over null adds nothing, so the rail came out
 * as six decoys and none of the answers. David reported exactly that from both ends: "the KEYS
 * required are not in the list", and "the rail should have 9 elements, not 6".
 *
 * So the shape is checked here, in one place, by both pages:
 *   - the setup page refuses to report success for a secret that did not survive the write;
 *   - the challenge page refuses to render a rail it knows cannot be answered.
 *
 * Widening the column (migration 0043) stops it happening again. These two stop it happening
 * SILENTLY, which is the part that turned a sizing mistake into a lockout.
 */

/** Exactly three symbols, in order. */
const WCC_LITE2FA_LENGTH = 3;

/** How many symbols the rail offers: the three correct ones plus decoys. */
const WCC_LITE2FA_RAIL = 9;

/**
 * Every icon a passcode may be built from.
 *
 * One list. lite_2fa.php and lite_2fa_setup.php each carried their own copy of this; they
 * happened to be identical, which is luck rather than a guarantee - a symbol present at setup
 * and missing from the challenge is unanswerable in precisely the way this feature already
 * failed once.
 */
const WCC_LITE2FA_ICONS = [
    'flame', 'pentagon', 'home-2', 'circle-key', 'triangle-inverted', 'seedling', 'cookie-man',
    'magnet', 'spade', 'clover', 'triangle', 'hexagon', 'sun-high', 'heart', 'leaf', 'spider',
    'meteor', 'circles', 'square', 'feather', 'air-balloon', 'circle', 'square-dot',
    'square-rotated', 'rectangle-vertical', 'square-asterisk', 'pinned', 'cone', 'bolt',
    'jewish-star', 'paw', 'cactus', 'sun-low', 'circle-letter-y', 'bug', 'truck', 'car',
    'anchor', 'crown', 'diamond',
];

/**
 * The palette a symbol may be CHOSEN in.
 *
 * Until 2026-09-23 a symbol's colour was `WCC_LITE2FA_COLORS[icon_index % 8]` - computed the same
 * way at enrolment and in the rail. Colour was therefore a restatement of the symbol: it carried
 * zero additional entropy, and the colour comparison in wcc_lite2fa_matches() could never fire,
 * because there was exactly one colour each symbol could ever appear in.
 *
 * Colour is now an independent third of the secret: the user picks it at enrolment, the rail
 * paints every cell at random, and the answer is the colour they SET, not the one they were
 * shown. 40*39*38 orderings * 8^3 colourings = 30,351,360, or 24.9 bits against 15.9.
 */
const WCC_LITE2FA_COLORS = [
    '#ef4444', '#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#eab308',
];

/**
 * Read a stored or submitted secret, or return null if it is not one.
 *
 * Null means REFUSE, in both directions: the challenge will not render from it and the setup
 * page will not claim to have saved it. Every reason a secret can be unusable - truncated,
 * malformed, wrong length, an icon no longer in the pool, a colour outside the palette - comes
 * back the same way, because the caller's response to all of them is the same: this person has
 * no usable passcode and must enrol again.
 *
 * @param string|array|null $raw JSON as stored, or an already-decoded array
 * @return array<int,array{icon:string,color:string}>|null
 */
function wcc_lite2fa_decode($raw): ?array
{
    if ($raw === null || $raw === '' || $raw === false) { return null; }

    /* At rest the secret is ENCRYPTED with the installation's own key (G57, migration 0044), so
       a stolen SQL dump is useless on its own. Decryption happens here rather than in each
       caller: this function is already the one place that decides what a passcode is, and every
       surface - the challenge, enrolment, the gate, the verifiers - goes through it.
       A plaintext row is still accepted, because installs upgrade in place and a passcode that
       stopped working on deploy would lock people out of their own plant. Those rows are
       converted by migrations/0044_encrypt_lite_2fa_secret.php and re-written encrypted the next
       time anybody enrols. */
    if (is_string($raw)) {
        require_once __DIR__ . '/appkey.php';
        if (wcc_is_encrypted($raw)) {
            try {
                $plain = wcc_decrypt_value($raw);
            } catch (Throwable $e) {
                /* No key, or the wrong key. REFUSE rather than guess: the caller's response to a
                   secret it cannot read is to send the person to enrol again, which is right. */
                error_log('[WCC lite2fa] cannot decrypt a stored passcode: ' . $e->getMessage());
                return null;
            }
            if ($plain === null) { return null; }      /* tampered, or another installation's key */
            $raw = $plain;
        }
    }

    $data = is_array($raw) ? $raw : json_decode((string)$raw, true);
    if (!is_array($data) || count($data) !== WCC_LITE2FA_LENGTH) { return null; }

    $out = [];
    foreach ($data as $pair) {
        if (!is_array($pair)) { return null; }
        $icon  = isset($pair['icon'])  && is_string($pair['icon'])  ? $pair['icon']  : null;
        $color = isset($pair['color']) && is_string($pair['color']) ? $pair['color'] : null;
        if ($icon === null || $color === null) { return null; }
        if (!in_array($icon, WCC_LITE2FA_ICONS, true))   { return null; }
        if (!in_array($color, WCC_LITE2FA_COLORS, true)) { return null; }
        $out[] = ['icon' => $icon, 'color' => $color];
    }
    return $out;
}

/**
 * The form a secret is STORED in: encrypted with the installation key.
 *
 * Paired with wcc_lite2fa_decode(), which reverses it. Exists so that no caller writes a
 * passcode in plaintext by accident - there were three write sites, and one of them silently
 * storing plaintext would undo the whole of G57 without anything going red.
 *
 * @param array<int,array{icon:string,color:string}> $secret already validated by decode()
 */
function wcc_lite2fa_encode_for_storage(array $secret): string
{
    require_once __DIR__ . '/appkey.php';
    return wcc_encrypt_value((string)json_encode($secret));
}

/**
 * The longest secret this pool can produce, so a column can be sized from the data rather than
 * from a guess. Migration 0043 uses it; so does the verifier.
 */
function wcc_lite2fa_max_encoded_length(): int
{
    $longest = '';
    foreach (WCC_LITE2FA_ICONS as $i) {
        if (strlen($i) > strlen($longest)) { $longest = $i; }
    }
    $worst = [];
    for ($i = 0; $i < WCC_LITE2FA_LENGTH; $i++) {
        $worst[] = ['icon' => $longest, 'color' => WCC_LITE2FA_COLORS[0]];
    }
    return strlen((string)json_encode($worst));
}

/**
 * The rail a person is shown: their three symbols in the colours they chose, plus random decoys.
 *
 * WCC_LITE2FA_RAIL symbols in total - nine. A rail that is short is the symptom of a secret that
 * did not decode, which is why this function takes an already-validated secret and states the
 * count it produces rather than counting whatever turned up.
 *
 * The three answers wear their ENROLLED colour, because the passcode has to be recognised and not
 * recalled: nobody can be asked to sign in by clicking a green arrow when they set up a red one.
 * The six decoys are painted at random from the palette.
 *
 * This arrangement was wrong once and is right now, and the difference is worth stating because
 * it is easy to re-break. While colour was `WCC_LITE2FA_COLORS[icon_index % 8]`, every symbol had
 * a PUBLIC canonical colour, so "answers in their own colour, decoys random" let anyone compute
 * which cells were correctly coloured - the three answers fell out by inspection and 504 ordered
 * guesses became about six. The fix at the time was to derive the decoy colours too. Now that the
 * user CHOOSES the colour there is no canonical colour to compare against, so the same
 * arrangement leaks nothing: an observer has no way to know red was the arrow's enrolled colour.
 *
 * The rule to keep: answers may wear their enrolled colour only for as long as colour is chosen
 * rather than computed. If colour ever becomes a function of the symbol again, this leaks again.
 * _audit/verify_lite2fa.php asserts both halves.
 *
 * @param array<int,array{icon:string,color:string}> $secret
 * @return array<int,array{icon:string,color:string}>
 */
function wcc_lite2fa_build_rail(array $secret): array
{
    $rail = $secret;

    $taken = array_column($secret, 'icon');
    $pool  = array_values(array_filter(
        WCC_LITE2FA_ICONS,
        static fn($i) => !in_array($i, $taken, true)
    ));
    shuffle($pool);

    $decoys = WCC_LITE2FA_RAIL - count($secret);
    for ($i = 0; $i < $decoys && $pool !== []; $i++) {
        $rail[] = [
            'icon'  => array_shift($pool),
            'color' => wcc_lite2fa_random_color(),
        ];
    }

    shuffle($rail);
    return $rail;
}

/** One colour from the palette, uniformly, from the CSPRNG. */
function wcc_lite2fa_random_color(): string
{
    return WCC_LITE2FA_COLORS[random_int(0, count(WCC_LITE2FA_COLORS) - 1)];
}

/**
 * The order the colour swatches are offered in, reshuffled per challenge.
 *
 * A swatch row in palette order would let a camera read colour off POSITION - "third swatch" is
 * always green - which hands an observer the colour third of the secret as cheaply as the symbol.
 * The rail already reshuffles every login for exactly this reason; the swatches have to as well,
 * or the dimension we just added is the easiest one to steal.
 *
 * @return array<int,string> palette colours, permuted
 */
function wcc_lite2fa_swatch_order(): array
{
    $c = WCC_LITE2FA_COLORS;
    shuffle($c);
    return $c;
}

/**
 * How many distinct passcodes the current pool admits, and in bits.
 *
 * Stated in code rather than in a comment so the verifier can assert it, and so that changing
 * WCC_LITE2FA_LENGTH or either list cannot quietly make the security claim in the docs false.
 *
 * @return array{combinations:float,bits:float}
 */
function wcc_lite2fa_entropy(): array
{
    $symbols = count(WCC_LITE2FA_ICONS);
    $orderings = 1.0;
    for ($i = 0; $i < WCC_LITE2FA_LENGTH; $i++) {
        $orderings *= ($symbols - $i);           /* ordered, without repetition */
    }
    $colourings = count(WCC_LITE2FA_COLORS) ** WCC_LITE2FA_LENGTH;

    $total = $orderings * $colourings;
    return ['combinations' => $total, 'bits' => log($total, 2)];
}

/** Do two sequences match, symbol for symbol, in order? Length-safe and shape-safe. */
function wcc_lite2fa_matches(?array $attempt, ?array $secret): bool
{
    if ($attempt === null || $secret === null) { return false; }
    if (count($attempt) !== count($secret))    { return false; }
    foreach ($secret as $i => $s) {
        if (!isset($attempt[$i]['icon'], $attempt[$i]['color']))  { return false; }
        if (!hash_equals((string)$s['icon'],  (string)$attempt[$i]['icon']))  { return false; }
        if (!hash_equals((string)$s['color'], (string)$attempt[$i]['color'])) { return false; }
    }
    return true;
}
