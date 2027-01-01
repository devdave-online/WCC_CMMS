<?php
/* Part 1 - Notifications and the bell (DR-03; the reader's part of the old chapter 17 - who hears what is set up in
   Part 2, Admin). The words: lang/manual/<locale>.json, manual.notifications.*; the picture: img/docs/manual/, made by
   _audit/docs_shots/shots.js (fixture 'bells': six notifications loaded for the shot and removed after it) */
?>
<h3 id="ntf-bell"><?= __m('manual.notifications.s_bell') ?></h3>
<p><?= __m('manual.notifications.bell_lead') ?></p>
<p><?= __m('manual.notifications.bell_live') ?></p>

<h3 id="ntf-list"><?= __m('manual.notifications.s_list') ?></h3>
<ol>
    <li><?= __m('manual.notifications.list_1') ?></li>
    <li><?= __m('manual.notifications.list_2') ?></li>
    <li><?= __m('manual.notifications.list_3') ?></li>
</ol>
<figure class="docs-figure">
    <img src="/img/docs/manual/p1-bell.webp" alt="<?= htmlspecialchars(__mt('manual.notifications.shot_list'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
    <figcaption><?= __m('manual.notifications.shot_list') ?></figcaption>
</figure>
<p><?= __m('manual.notifications.icons') ?></p>
<p><?= __m('manual.notifications.language') ?></p>

<h3 id="ntf-desktop"><?= __m('manual.notifications.s_desktop') ?></h3>
<p><?= __m('manual.notifications.desktop_1') ?></p>
<p><?= __m('manual.notifications.desktop_2') ?></p>

<h3 id="ntf-who"><?= __m('manual.notifications.s_who') ?></h3>
<p><?= __m('manual.notifications.who_1') ?></p>
<p><?= __m('manual.notifications.who_2') ?></p>
