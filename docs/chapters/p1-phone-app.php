<?php
/* Part 1 - The phone app (DR-03). Drafted by the companion session from the app's own screens (CA-44), fitted here with
   the web-side steps checked. The words: lang/manual/<locale>.json, manual.phone.*; written by scratchpad phone_gen.php.
   Pictures: the companion's phone screenshots (emulator, dark), made small by _audit/docs_shots/phone_import.js. */
?>
<p><?= __m('manual.phone.lead') ?></p>

<h3 id="phone-pair"><?= __m('manual.phone.s_pair') ?></h3>
<ol>
    <li><?= __m('manual.phone.pair_1') ?></li>
    <li><?= __m('manual.phone.pair_2') ?></li>
    <li><?= __m('manual.phone.pair_3') ?></li>
    <li><?= __m('manual.phone.pair_4') ?></li>
    <li><?= __m('manual.phone.pair_5') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-pair-web.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_01'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="401" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_01') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-02-pair-screen.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_02'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_02') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.pair_after') ?></p>
<p><?= __m('manual.phone.pair_needs') ?></p>

<h3 id="phone-sign"><?= __m('manual.phone.s_sign') ?></h3>
<p><?= __m('manual.phone.sign_lead') ?></p>
<ol>
    <li><?= __m('manual.phone.sign_1') ?></li>
    <li><?= __m('manual.phone.sign_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-04-sign-in.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_04'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_04') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-05-pick-module.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_05'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_05') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.sign_stays') ?></p>
<p><?= __m('manual.phone.sign_first') ?></p>
<h4><?= __m('manual.phone.signout_h') ?></h4>
<p><?= __m('manual.phone.signout_lead') ?></p>
<ol>
    <li><?= __m('manual.phone.signout_1') ?></li>
    <li><?= __m('manual.phone.signout_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-32-sign-out.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_32'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_32') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-32b-sign-out-paired.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_32b'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="501" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_32b') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.signout_after') ?></p>
<p><?= __m('manual.phone.signout_remove') ?></p>

<h3 id="phone-around"><?= __m('manual.phone.s_around') ?></h3>
<p><?= __m('manual.phone.around_bar') ?></p>
<p><?= __m('manual.phone.around_menu') ?></p>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-06-menu.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_06'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_06') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-10-my-shift.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_10'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_10') ?></figcaption>
    </figure>
</div>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.phone.around_h_to') ?></th><th><?= __m('manual.phone.around_h_portrait') ?></th><th><?= __m('manual.phone.around_h_landscape') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.phone.around_browse') ?></td><td><?= __m('manual.phone.around_browse_p') ?></td><td><?= __m('manual.phone.around_browse_l') ?></td></tr>
        <tr><td><?= __m('manual.phone.around_open') ?></td><td><?= __m('manual.phone.around_open_p') ?></td><td><?= __m('manual.phone.around_open_l') ?></td></tr>
        <tr><td><?= __m('manual.phone.around_shift') ?></td><td><?= __m('manual.phone.around_shift_p') ?></td><td><?= __m('manual.phone.around_shift_l') ?></td></tr>
        <tr><td><?= __m('manual.phone.around_search') ?></td><td><?= __m('manual.phone.around_search_p') ?></td><td><?= __m('manual.phone.around_search_l') ?></td></tr>
        <tr><td><?= __m('manual.phone.around_profile') ?></td><td><?= __m('manual.phone.around_profile_p') ?></td><td><?= __m('manual.phone.around_profile_l') ?></td></tr>
    </tbody>
</table>
</div>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-07-guide.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_07'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_07') ?></figcaption>
    </figure>
    <figure class="docs-figure is-wide">
        <img src="/img/docs/manual/p1-phone-08-guide-landscape.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_08'), ENT_QUOTES, 'UTF-8') ?>" width="456" height="203" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_08') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.around_cards') ?></p>
<h4><?= __m('manual.phone.around_switch_h') ?></h4>
<p><?= __m('manual.phone.around_switch_lead') ?></p>
<ol>
    <li><?= __m('manual.phone.around_switch_1') ?></li>
    <li><?= __m('manual.phone.around_switch_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-09-switcher.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_09'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_09') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.around_switch_chip') ?></p>
<p><?= __m('manual.phone.around_places') ?></p>

<h3 id="phone-scan"><?= __m('manual.phone.s_scan') ?></h3>
<p><?= __m('manual.phone.scan_lead') ?></p>
<ol>
    <li><?= __m('manual.phone.scan_1') ?></li>
    <li><?= __m('manual.phone.scan_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-11-search.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_11'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_11') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-12-scan-result.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_12'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_12') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.scan_typed') ?></p>
<p><?= __m('manual.phone.scan_ticket') ?></p>
<p><?= __m('manual.phone.scan_lot') ?></p>

<h3 id="phone-tickets"><?= __m('manual.phone.s_tickets') ?></h3>
<p><?= __m('manual.phone.tickets_lead') ?></p>
<h4><?= __m('manual.phone.take_h') ?></h4>
<ol>
    <li><?= __m('manual.phone.take_1') ?></li>
    <li><?= __m('manual.phone.take_2') ?></li>
    <li><?= __m('manual.phone.take_3') ?></li>
    <li><?= __m('manual.phone.take_4') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-13-ticket-card.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_13'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_13') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-14-log-intervention.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_14'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="501" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_14') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.take_more') ?></p>
<h4><?= __m('manual.phone.hold_h') ?></h4>
<ol>
    <li><?= __m('manual.phone.hold_1') ?></li>
    <li><?= __m('manual.phone.hold_2') ?></li>
    <li><?= __m('manual.phone.hold_3') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-15-hold.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_15'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_15') ?></figcaption>
    </figure>
</div>
<h4><?= __m('manual.phone.close_h') ?></h4>
<ol>
    <li><?= __m('manual.phone.close_1') ?></li>
    <li><?= __m('manual.phone.close_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-16-closeout.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_16'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_16') ?></figcaption>
    </figure>
</div>
<h4><?= __m('manual.phone.comments_h') ?></h4>
<p><?= __m('manual.phone.comments') ?></p>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-17-comments.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_17'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_17') ?></figcaption>
    </figure>
</div>

<h3 id="phone-wo"><?= __m('manual.phone.s_wo') ?></h3>
<ol>
    <li><?= __m('manual.phone.wo_1') ?></li>
    <li><?= __m('manual.phone.wo_2') ?></li>
    <li><?= __m('manual.phone.wo_3') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-18a-work-order-safety.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_18a'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="489" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_18a') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-18-work-order.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_18'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="489" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_18') ?></figcaption>
    </figure>
</div>

<h3 id="phone-wb"><?= __m('manual.phone.s_wb') ?></h3>
<p><?= __m('manual.phone.wb_needs') ?></p>
<h4><?= __m('manual.phone.wb_start_h') ?></h4>
<ol>
    <li><?= __m('manual.phone.wb_start_1') ?></li>
    <li><?= __m('manual.phone.wb_start_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-19-wb-start.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_19'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_19') ?></figcaption>
    </figure>
</div>
<h4><?= __m('manual.phone.wb_hours_h') ?></h4>
<ol>
    <li><?= __m('manual.phone.wb_hours_1') ?></li>
    <li><?= __m('manual.phone.wb_hours_2') ?></li>
    <li><?= __m('manual.phone.wb_hours_3') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-20-wb-hours.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_20'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_20') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-21-wb-hour.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_21'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_21') ?></figcaption>
    </figure>
</div>
<h4><?= __m('manual.phone.wb_close_h') ?></h4>
<ol>
    <li><?= __m('manual.phone.wb_close_1') ?></li>
    <li><?= __m('manual.phone.wb_close_2') ?></li>
</ol>
<p><?= __m('manual.phone.wb_after') ?></p>

<h3 id="phone-ppcl"><?= __m('manual.phone.s_ppcl') ?></h3>
<h4><?= __m('manual.phone.ppcl_start_h') ?></h4>
<ol>
    <li><?= __m('manual.phone.ppcl_1') ?></li>
    <li><?= __m('manual.phone.ppcl_2') ?></li>
    <li><?= __m('manual.phone.ppcl_3') ?></li>
    <li><?= __m('manual.phone.ppcl_4') ?></li>
</ol>
<p><?= __m('manual.phone.ppcl_kept') ?></p>
<h4><?= __m('manual.phone.ppcl_oos_h') ?></h4>
<ol>
    <li><?= __m('manual.phone.ppcl_oos_1') ?></li>
    <li><?= __m('manual.phone.ppcl_oos_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-22-ppcl-oos.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_22'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_22') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-23-ppcl-waiting.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_23'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_23') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.ppcl_oos_after') ?></p>
<h4><?= __m('manual.phone.ppcl_eng_h') ?></h4>
<p><?= __m('manual.phone.ppcl_eng_lead') ?></p>
<ol>
    <li><?= __m('manual.phone.ppcl_eng_1') ?></li>
    <li><?= __m('manual.phone.ppcl_eng_2') ?></li>
    <li><?= __m('manual.phone.ppcl_eng_3') ?></li>
    <li><?= __m('manual.phone.ppcl_eng_4') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-24-ppcl-approvals.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_24'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_24') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-25-ppcl-decide.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_25'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_25') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.ppcl_eng_after') ?></p>
<h4><?= __m('manual.phone.ppcl_register_h') ?></h4>
<p><?= __m('manual.phone.ppcl_register') ?></p>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-26-ppcl-missing.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_26'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_26') ?></figcaption>
    </figure>
</div>

<h3 id="phone-photos"><?= __m('manual.phone.s_photos') ?></h3>
<p><?= __m('manual.phone.photos_lead') ?></p>
<ol>
    <li><?= __m('manual.phone.photos_1') ?></li>
    <li><?= __m('manual.phone.photos_2') ?></li>
    <li><?= __m('manual.phone.photos_3') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-27-photos.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_27'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_27') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.photos_after') ?></p>

<h3 id="phone-offline"><?= __m('manual.phone.s_offline') ?></h3>
<p><?= __m('manual.phone.offline_lead') ?></p>
<p><?= __m('manual.phone.offline_keeps') ?></p>
<p><?= __m('manual.phone.offline_queue') ?></p>
<ul>
    <li><?= __m('manual.phone.offline_send') ?></li>
    <li><?= __m('manual.phone.offline_attention') ?></li>
    <li><?= __m('manual.phone.offline_after') ?></li>
    <li><?= __m('manual.phone.offline_photos') ?></li>
</ul>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-28-pill-offline.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_28'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_28') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-29-sync-queue.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_29'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_29') ?></figcaption>
    </figure>
</div>
<h4><?= __m('manual.phone.offline_marks_h') ?></h4>
<p><?= __m('manual.phone.offline_marks_lead') ?></p>
<ul>
    <li><?= __m('manual.phone.offline_mark_made') ?></li>
    <li><?= __m('manual.phone.offline_mark_after') ?></li>
    <li><?= __m('manual.phone.offline_mark_late') ?></li>
</ul>

<h3 id="phone-lang"><?= __m('manual.phone.s_lang') ?></h3>
<ol>
    <li><?= __m('manual.phone.lang_1') ?></li>
    <li><?= __m('manual.phone.lang_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-30-language.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_30'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_30') ?></figcaption>
    </figure>
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-31-text-style.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_31'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_31') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.lang_after') ?></p>

<h3 id="phone-lock"><?= __m('manual.phone.s_lock') ?></h3>
<ol>
    <li><?= __m('manual.phone.lock_1') ?></li>
    <li><?= __m('manual.phone.lock_2') ?></li>
</ol>
<div class="docs-phones">
    <figure class="docs-figure">
        <img src="/img/docs/manual/p1-phone-33-app-lock.webp" alt="<?= htmlspecialchars(__mt('manual.phone.shot_33'), ENT_QUOTES, 'UTF-8') ?>" width="220" height="494" loading="lazy">
        <figcaption><?= __m('manual.phone.shot_33') ?></figcaption>
    </figure>
</div>
<p><?= __m('manual.phone.lock_after') ?></p>
