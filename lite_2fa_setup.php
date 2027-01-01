<?php

require_once __DIR__ . '/inc/i18n.php';   /* __e() below (the icon buttons' names) - loaded here, not assumed */
require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/inc/session.php';
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/inc/lite2fa.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: /login.php");
    exit;
}

/* a locked workstation reaches nothing but the lock screen (inc/session_gate.php 2b), and this page does not pass the gate:
   a session answered before the lock could change the passcode here without its password */
if (!empty($_SESSION['locked'])) {
    header('Location: /lock.php');
    exit;
}

$pdo = get_wcc_db_connection();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['secret'])) {
    /* G53. Two things were missing here, and together they made the challenge optional:
        - no CSRF token, so a page on another origin could silently re-enrol a signed-in victim
          with a passcode the attacker chose;
        - no proof of the EXISTING passcode, so the documented way past the challenge was not to
          answer it but to re-enrol. Line 21 then set 2fa_verified = true, completing the bypass.
       First enrolment has nothing to prove and is allowed on the password session alone. Changing
       an existing one requires that the challenge has already been ANSWERED in this session. */
    require_once __DIR__ . '/inc/csrf.php';
    wcc_csrf_require_json($_POST['csrf'] ?? null);

    $existingRow = $pdo->prepare('SELECT lite_2fa_secret FROM users WHERE user_id = ?');
    $existingRow->execute([$_SESSION['user_id']]);
    $existing = wcc_lite2fa_decode((string)$existingRow->fetchColumn());

    if ($existing !== null && empty($_SESSION['2fa_verified'])) {
        /* Proof of the old passcode is ANSWERING THE REAL CHALLENGE, not a second rail built
           here. lite_2fa.php already does that under its own ten-per-quarter-hour limit and with
           the constant-time comparison, so re-implementing it would be a second thing to keep
           right. Somebody who has genuinely forgotten theirs cannot re-enrol - which is the point,
           and why the challenge page offers an administrator reset instead. */
        http_response_code(403);
        echo json_encode([
            'status'  => 'error',
            'message' => __('lite2fa.setup.answer_first'),
            'answer_first' => '/lite_2fa.php',
        ]);
        exit;
    }

    /* Shape-checked in one place (inc/lite2fa.php) so the challenge page cannot disagree about
       what a passcode is. */
    $secret = wcc_lite2fa_decode($_POST['secret']);
    if ($secret !== null) {
        $ip = $_SERVER['REMOTE_ADDR'];
        
        /* Encrypted with the installation key (G57). json_encode() here wrote the passcode
           as plain JSON, and there are 56 SQL dumps in backups/. */
        $encoded = wcc_lite2fa_encode_for_storage($secret);
        $stmt = $pdo->prepare("UPDATE users SET lite_2fa_secret = ?, lite_2fa_last_ip = ?, lite_2fa_last_time = NOW() WHERE user_id = ?");
        $stmt->execute([$encoded, $ip, $_SESSION['user_id']]);

        /* READ IT BACK. This database runs without STRICT_TRANS_TABLES, so a value too long for
           its column is silently cut to fit and the UPDATE still reports success - which is how
           every passcode set before 2026-09-22 was stored half-finished while this page said
           "saved", and how the login rail came to offer six symbols instead of nine, none of
           them the answer. Proving the round trip costs one SELECT and is the only check that
           would have caught it. */
        $check = $pdo->prepare('SELECT lite_2fa_secret FROM users WHERE user_id = ?');
        $check->execute([$_SESSION['user_id']]);
        $stored = $check->fetchColumn();

        if (wcc_lite2fa_decode($stored === false ? null : (string)$stored) === null) {
            error_log('[WCC lite2fa] passcode did not survive the write for user '
                    . (int)$_SESSION['user_id'] . ': sent ' . strlen((string)$encoded)
                    . ' bytes, stored ' . strlen((string)$stored)
                    . ' - check the width of users.lite_2fa_secret');
            $pdo->prepare('UPDATE users SET lite_2fa_secret = NULL WHERE user_id = ?')
                ->execute([$_SESSION['user_id']]);
            echo json_encode([
                'status'  => 'error',
                'message' => __('lite2fa.setup.not_stored'),
            ]);
            exit;
        }
        
        $_SESSION['2fa_verified'] = true;
        /* a rail drawn from the passcode this replaces (the person stood on the challenge when it was reset) has no answer in it */
        unset($_SESSION['lite_2fa_challenge_set']);
        echo json_encode(['status' => 'success']);
        exit;
    }
    echo json_encode(['status' => 'error', 'message' => __('lite2fa.setup.bad_shape')]);
    exit;
}

$page_title = __('lite2fa.setup.title');
require_once __DIR__ . '/inc/head.php';

/* The pool and the palette come from inc/lite2fa.php, which is also what validates a secret and
   what the challenge builds its rail from. This file used to carry its own copy - and a comment
   claiming 37 icons for a list of 40, which is how much that copy was worth. */
$all_icons = WCC_LITE2FA_ICONS;
$colors    = WCC_LITE2FA_COLORS;
/* The swatch row is permuted per page load for the same reason the challenge rail is: a fixed
   palette order lets an observer read colour off POSITION, which would hand away the third of
   the secret we just added more cheaply than the symbols. */
$swatches = wcc_lite2fa_swatch_order();
require_once __DIR__ . "/inc/csrf.php";
?>
<style nonce="<?= WCC_CN ?>">
    body { background: #0f172a; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow-y: auto; margin: 0 !important; font-family: monospace; }
    .setup-container { background: var(--panel-bg); padding: 30px; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); max-width: 820px; width: 92%; text-align: center; margin: 24px auto; }
    .icon-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(60px, 1fr)); gap: 15px; margin-top: 20px; }

    @keyframes alienGlow {
        0%   { box-shadow: 0 0 5px rgba(16, 185, 129, 0.2); }
        50%  { box-shadow: 0 0 15px rgba(16, 185, 129, 0.6); }
        100% { box-shadow: 0 0 5px rgba(16, 185, 129, 0.2); }
    }
    @keyframes pulseHover {
        0%   { box-shadow: 0 0 5px rgba(6, 182, 212, 0.2); }
        50%  { box-shadow: 0 0 20px rgba(6, 182, 212, 0.6); }
        100% { box-shadow: 0 0 5px rgba(6, 182, 212, 0.2); }
    }
    /* Waiting for a colour. Unmissable, because a half-finished pick that looks finished is how
       somebody enrols a passcode they cannot reproduce. */
    @keyframes awaitColor {
        0%, 100% { box-shadow: 0 0 6px rgba(245, 158, 11, .35); }
        50%      { box-shadow: 0 0 22px rgba(245, 158, 11, .85); }
    }

    .icon-btn {
        background: transparent; border: 2px solid var(--panel-border); border-radius: 8px;
        padding: 15px; cursor: pointer; transition: all .3s cubic-bezier(.4, 0, .2, 1);
        display: flex; align-items: center; justify-content: center;
        color: #64748b;                      /* the pool is NEUTRAL - colour is chosen, not given */
    }
    .icon-btn:hover    { border-color: var(--text-accent); transform: scale(1.1); animation: pulseHover 1.5s infinite; color: #94a3b8; }
    .icon-btn.selected { border-color: var(--success); background: rgba(16, 185, 129, .1); animation: alienGlow 2s infinite; transform: scale(1.05); }
    .icon-btn.awaiting { border-color: var(--warning); animation: awaitColor 1.1s infinite; color: #f59e0b; }

    .selection-display { display: flex; justify-content: center; gap: 20px; margin: 20px 0; min-height: 70px; }
    .slot { width: 60px; height: 60px; border: 2px dashed var(--text-muted); border-radius: 8px;
            display: flex; align-items: center; justify-content: center; transition: all .3s; position: relative; }
    .slot.filled { border: 2px solid var(--text-accent); border-style: solid; box-shadow: 0 0 10px rgba(6, 182, 212, .3); }
    /* Order is part of the secret, so the slots say which position is which. */
    .slot::after { content: attr(data-pos); position: absolute; top: -9px; left: -9px;
                   font-size: .62rem; color: var(--text-muted); background: var(--panel-bg);
                   border-radius: 50%; width: 17px; height: 17px; line-height: 17px; }

    /* ---- the colour chooser ------------------------------------------------ */
    .pc-colorbar { margin: 4px auto 18px; max-width: 520px; padding: 12px 14px;
                   border: 1px solid var(--panel-border); border-radius: 10px;
                   background: rgba(15, 23, 42, .5); transition: opacity .25s ease; }
    .pc-colorbar[hidden] { display: none !important; }
    .pc-colorbar-label { font-size: .72rem; letter-spacing: .1em; text-transform: uppercase;
                         color: var(--warning); margin-bottom: 10px; }
    .pc-swatches { display: flex; justify-content: center; gap: 10px; flex-wrap: wrap; }
    .pc-swatch { width: 38px; height: 38px; border-radius: 9px; cursor: pointer;
                 border: 2px solid rgba(255,255,255,.14); transition: transform .15s ease, box-shadow .15s ease; }
    .pc-swatch:hover, .pc-swatch:focus-visible { transform: scale(1.14); outline: none;
                 box-shadow: 0 0 0 2px rgba(255,255,255,.35); }

    .modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,.8); display: none;
                     align-items: center; justify-content: center; z-index: 1000; backdrop-filter: blur(4px); }
    /* global.css pins .modal-content to a fixed width, so max-width alone never widens it and the
       rehearsal grid comes out clipped. Both, explicitly. */
    .modal-overlay .modal-content { background: var(--panel-bg); padding: 30px; border-radius: 12px;
                     width: min(620px, 92vw) !important; max-width: min(620px, 92vw) !important;
                     max-height: 92vh; overflow-y: auto; text-align: center;
                     border: 1px solid rgba(6,182,212,.2); box-shadow: 0 0 30px rgba(6,182,212,.1); }

    @media (prefers-reduced-motion: reduce) {
        .icon-btn, .icon-btn:hover, .icon-btn.selected, .icon-btn.awaiting { animation: none !important; transform: none !important; }
        .pc-swatch:hover { transform: none; }
    }
</style>

<div class="setup-container">
    <h2 data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin-top:0;"><?= __e('lite2fa.setup.title') ?></h2>
    <p class="text-muted">
        <?= __e('lite2fa.setup.intro') ?>
    </p>

    <div class="selection-display" id="slots">
        <div class="slot" id="slot-0" data-pos="1"></div>
        <div class="slot" id="slot-1" data-pos="2"></div>
        <div class="slot" id="slot-2" data-pos="3"></div>
    </div>

    <div class="pc-colorbar" id="colorBar" hidden>
        <div class="pc-colorbar-label" id="colorBarLabel"><?= __e('lite2fa.setup.pick_colour') ?></div>
        <div class="pc-swatches" id="colorSwatches">
            <?php foreach ($swatches as $c): ?>
                <button type="button" class="pc-swatch"
                        data-cn="<?= WCC_CN ?>" data-css="background: <?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>;"
                        data-color="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>"
                        aria-label="<?= __e('lite2fa.setup.use_this_colour') ?>"></button>
            <?php endforeach; ?>
        </div>
    </div>

    <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 20px;">
        <button class="btn btn-secondary" data-cn="<?= WCC_CN ?>" data-on-click="clearSelection()"><?= __e('lite2fa.setup.clear_selection') ?></button>
        <button class="btn btn-primary" id="continueBtn" disabled data-cn="<?= WCC_CN ?>" data-on-click="showVerifyModal()"><?= __e('lite2fa.setup.continue') ?></button>
    </div>

    <div class="icon-grid" id="poolGrid">
        <?php foreach ($all_icons as $icon): ?>
            <button type="button" class="icon-btn"
                    data-icon="<?= htmlspecialchars((string)$icon, ENT_QUOTES, 'UTF-8') ?>"
                    aria-label="<?= __e('a11y.passcode_icon', ['name' => str_replace(['-', '_'], ' ', (string)$icon)]) ?>"
                    data-cn="<?= WCC_CN ?>" data-on-click="selectIcon(this)">
                <?= wcc_icon($icon, ['size' => 32]) ?>
            </button>
        <?php endforeach; ?>
    </div>
</div>

<div class="modal-overlay" id="verifyModal">
    <div class="modal-content">
        <h2 data-cn="<?= WCC_CN ?>" data-css="color: var(--warning);"><?= __e('lite2fa.setup.remember_title') ?></h2>
        <p><?= __e('lite2fa.setup.remember_text') ?></p>

        <div class="selection-display" id="verifySlotsDisplay"></div>

        <p data-cn="<?= WCC_CN ?>" data-css="margin-top: 20px; color: var(--text-muted);">
            <?= __e('lite2fa.setup.rehearse_text') ?>
        </p>

        <div class="selection-display" id="verifyInputSlots">
            <div class="slot" id="vslot-0" data-pos="1"></div>
            <div class="slot" id="vslot-1" data-pos="2"></div>
            <div class="slot" id="vslot-2" data-pos="3"></div>
        </div>

        <div class="icon-grid" data-cn="<?= WCC_CN ?>" data-css="grid-template-columns: repeat(3, 1fr); max-width: 300px; margin: 20px auto 0;" id="verifyGrid"></div>

        <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 20px; display: flex; justify-content: center; gap: 10px;">
            <button class="btn btn-secondary" data-cn="<?= WCC_CN ?>" data-on-click="closeVerifyModal()"><?= __e('lite2fa.setup.go_back') ?></button>
            <button class="btn btn-primary" id="confirmBtn" disabled data-cn="<?= WCC_CN ?>" data-on-click="savePasscode()"><?= __e('lite2fa.setup.confirm_save') ?></button>
        </div>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
/* The POST that saves a passcode is CSRF-checked server-side (G53), so the page has to
   carry a token. It did not before, which is how a cross-origin page could silently re-enrol a
   signed-in victim with a passcode the attacker picked. */
const WCC_CSRF = <?= json_encode(wcc_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

/* The palette, in the order PHP permuted it for this page load. */
const PALETTE = <?= json_encode(array_values($swatches), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

let selection = [];          /* [{icon, color}] - the passcode being built */
let pendingIcon = null;      /* a symbol tapped but not yet coloured */
let verifySelection = [];

/** An integer in [0, bound), unbiased, from the CSPRNG where the browser has one. */
function randomBelow(bound) {
    if (bound <= 0) { return 0; }
    try {
        if (window.crypto && window.crypto.getRandomValues) {
            const limit = Math.floor(0x100000000 / bound) * bound;
            const a = new Uint32Array(1);
            do { window.crypto.getRandomValues(a); } while (a[0] >= limit);
            return a[0] % bound;
        }
    } catch (e) { /* fall through */ }
    return Math.floor(Math.random() * bound);
}

/** Fisher-Yates. `sort(() => Math.random() - 0.5)` is not a shuffle and leaves a third in place. */
function shuffled(arr) {
    const a = arr.slice();
    for (let i = a.length - 1; i > 0; i--) {
        const j = randomBelow(i + 1);
        [a[i], a[j]] = [a[j], a[i]];
    }
    return a;
}

function glyphHtml(icon) {
    const src = document.querySelector('#poolGrid .icon-btn[data-icon="' + icon + '"]');
    return src ? src.innerHTML : '';
}

/* ------------------------------------------------------------------ building it */

function selectIcon(btn) {
    const icon = btn.dataset.icon;

    /* Tapping a chosen symbol takes it back out, colour and all. */
    const at = selection.findIndex(s => s.icon === icon);
    if (at !== -1) {
        selection.splice(at, 1);
        btn.classList.remove('selected');
        closeColorBar();
        updateSlots();
        return;
    }

    if (selection.length >= 3) { return; }

    /* Tapping a different symbol while one is awaiting a colour replaces the pending one -
       nothing is half-committed. */
    if (pendingIcon && pendingIcon !== icon) { markAwaiting(pendingIcon, false); }
    pendingIcon = icon;
    markAwaiting(icon, true);
    openColorBar(icon);
}

function markAwaiting(icon, on) {
    const el = document.querySelector('#poolGrid .icon-btn[data-icon="' + icon + '"]');
    if (el) { el.classList.toggle('awaiting', !!on); }
}

function openColorBar(icon) {
    const bar = document.getElementById('colorBar');
    document.getElementById('colorBarLabel').textContent =
        t('lite2fa.setup.pick_colour_n', { n: selection.length + 1 });
    bar.hidden = false;
}

function closeColorBar() {
    if (pendingIcon) { markAwaiting(pendingIcon, false); }
    pendingIcon = null;
    document.getElementById('colorBar').hidden = true;
}

document.getElementById('colorSwatches').addEventListener('click', function (ev) {
    const sw = ev.target.closest('.pc-swatch');
    if (!sw || !pendingIcon) { return; }

    const icon = pendingIcon;
    selection.push({ icon: icon, color: sw.dataset.color });
    markAwaiting(icon, false);
    const el = document.querySelector('#poolGrid .icon-btn[data-icon="' + icon + '"]');
    if (el) { el.classList.add('selected'); el.style.color = sw.dataset.color; }
    pendingIcon = null;
    document.getElementById('colorBar').hidden = true;
    updateSlots();
});

function clearSelection() {
    selection = [];
    closeColorBar();
    document.querySelectorAll('#poolGrid .icon-btn').forEach(b => {
        b.classList.remove('selected', 'awaiting');
        b.style.color = '';
    });
    updateSlots();
}

function updateSlots() {
    for (let i = 0; i < 3; i++) {
        const slot = document.getElementById('slot-' + i);
        if (selection[i]) {
            slot.innerHTML = glyphHtml(selection[i].icon);
            slot.style.color = selection[i].color;
            slot.classList.add('filled');
        } else {
            slot.innerHTML = '';
            slot.style.color = '';
            slot.classList.remove('filled');
        }
    }
    document.getElementById('continueBtn').disabled = selection.length !== 3;
}

/* ------------------------------------------------------------------ rehearsing it */

function showVerifyModal() {
    document.getElementById('verifyModal').style.display = 'flex';

    const disp = document.getElementById('verifySlotsDisplay');
    disp.innerHTML = '';
    selection.forEach((s, i) => {
        const d = document.createElement('div');
        d.className = 'slot filled';
        d.dataset.pos = String(i + 1);
        d.innerHTML = glyphHtml(s.icon);
        d.style.color = s.color;
        disp.appendChild(d);
    });

    verifySelection = [];
    updateVerifySlots();

    /* The rehearsal has to be the SAME gesture as the real challenge, or they practise something
       they will never do. So: their three in the colours they chose, six decoys in random
       colours, and three taps - exactly what wcc_lite2fa_build_rail() produces. */
    const pool = Array.from(document.querySelectorAll('#poolGrid .icon-btn'))
        .map(b => b.dataset.icon)
        .filter(i => !selection.find(s => s.icon === i));

    const cells = selection.map(s => ({ icon: s.icon, color: s.color }));
    shuffled(pool).slice(0, 6).forEach(icon => {
        cells.push({ icon: icon, color: PALETTE[randomBelow(PALETTE.length)] });
    });

    const vGrid = document.getElementById('verifyGrid');
    vGrid.innerHTML = '';
    shuffled(cells).forEach(cell => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'icon-btn';
        b.dataset.icon = cell.icon;
        b.dataset.color = cell.color;
        b.innerHTML = glyphHtml(cell.icon);
        b.style.color = cell.color;
        b.onclick = function () { vSelectIcon(b); };
        vGrid.appendChild(b);
    });
}

function vSelectIcon(btn) {
    if (verifySelection.length >= 3) { return; }
    const icon = btn.dataset.icon;
    if (verifySelection.find(s => s.icon === icon)) { return; }

    verifySelection.push({ icon: icon, color: btn.dataset.color });
    btn.classList.add('selected');
    updateVerifySlots();
}

function updateVerifySlots() {
    for (let i = 0; i < 3; i++) {
        const slot = document.getElementById('vslot-' + i);
        if (verifySelection[i]) {
            slot.innerHTML = glyphHtml(verifySelection[i].icon);
            slot.style.color = verifySelection[i].color;
            slot.classList.add('filled');
        } else {
            slot.innerHTML = '';
            slot.style.color = '';
            slot.classList.remove('filled');
        }
    }

    /* Symbol AND colour AND order. The old check compared only `icon`, so somebody could rehearse
       a colour they had not chosen and be told they had remembered it. */
    const isMatch = verifySelection.length === 3 && selection.every((s, i) =>
        verifySelection[i] && verifySelection[i].icon === s.icon && verifySelection[i].color === s.color);

    document.getElementById('confirmBtn').disabled = !isMatch;

    if (verifySelection.length === 3 && !isMatch) {
        setTimeout(() => {
            alert(<?= __js('lite2fa.setup.rehearsal_mismatch') ?>);
            /* Rebuild the whole rehearsal rather than recolour the cells in place: the three
               answers have to keep the colours they were enrolled in, and only the six decoys are
               random. Repainting everything at random was how an earlier version of this reset
               quietly wiped the thing being rehearsed. */
            showVerifyModal();
        }, 300);
    }
}

function closeVerifyModal() {
    document.getElementById('verifyModal').style.display = 'none';
}

function savePasscode() {
    fetch('lite_2fa_setup.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'csrf=' + encodeURIComponent(WCC_CSRF)
            + '&secret=' + encodeURIComponent(JSON.stringify(selection))
    })
        .then(r => r.json())
        .then(data => {
            if (data.status === 'success') {
                if (typeof showToast === 'function') { showToast(<?= __js('lite2fa.setup.saved_toast') ?>, 'success'); }
                else { alert(<?= __js('lite2fa.setup.saved_alert') ?>); }
                setTimeout(() => window.location.href = <?= json_encode(wcc_safe_login_next(is_string($_SESSION['login_next'] ?? null) ? $_SESSION['login_next'] : ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, 1000);   /* OP-68: the page this sign-in was for, else the landing page */
            } else {
                alert(data.message || <?= __js('lite2fa.setup.save_error') ?>);
            }
        })
        .catch(() => alert(<?= __js('lite2fa.setup.unreachable') ?>));
}
</script>
</body>
</html>
