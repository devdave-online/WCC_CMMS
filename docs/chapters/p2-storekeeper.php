<?php
/* Part 2 - Storekeeper (DR-03; from the old chapters 15 and 16). The words: lang/manual/<locale>.json,
   manual.storekeeper.*; the pictures: img/docs/manual/, made by _audit/docs_shots/shots.js (fixture 'store') */
?>
<p><?= __m('manual.storekeeper.lead') ?></p>

<h3 id="sk-find"><?= __m('manual.storekeeper.s_find') ?></h3>
<p><?= __m('manual.storekeeper.find_lead') ?></p>
<figure class="docs-figure">
    <img src="/img/docs/manual/p2-sk-stock.webp" alt="<?= htmlspecialchars(__mt('manual.storekeeper.shot_stock'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
    <figcaption><?= __m('manual.storekeeper.shot_stock') ?></figcaption>
</figure>
<p><?= __m('manual.storekeeper.find_states') ?></p>
<p><?= __m('manual.storekeeper.find_details') ?></p>
<p><?= __m('manual.storekeeper.find_history') ?></p>

<h3 id="sk-parts"><?= __m('manual.storekeeper.s_parts') ?></h3>
<p><?= __m('manual.storekeeper.parts_lead') ?></p>
<ul>
    <li><?= __m('manual.storekeeper.parts_register') ?></li>
    <li><?= __m('manual.storekeeper.parts_edit') ?></li>
    <li><?= __m('manual.storekeeper.parts_stock') ?></li>
</ul>

<h3 id="sk-order"><?= __m('manual.storekeeper.s_order') ?></h3>
<ol>
    <li><?= __m('manual.storekeeper.order_1') ?></li>
    <li><?= __m('manual.storekeeper.order_2') ?></li>
    <li><?= __m('manual.storekeeper.order_3') ?></li>
    <li><?= __m('manual.storekeeper.order_4') ?></li>
</ol>
<p><?= __m('manual.storekeeper.order_after') ?></p>
<p><?= __m('manual.storekeeper.order_auto') ?></p>

<h3 id="sk-receive"><?= __m('manual.storekeeper.s_receive') ?></h3>
<p><?= __m('manual.storekeeper.receive_lead') ?></p>
<ol>
    <li><?= __m('manual.storekeeper.receive_1') ?></li>
    <li><?= __m('manual.storekeeper.receive_2') ?></li>
    <li><?= __m('manual.storekeeper.receive_3') ?></li>
</ol>
<figure class="docs-figure">
    <img src="/img/docs/manual/p2-sk-receive.webp" alt="<?= htmlspecialchars(__mt('manual.storekeeper.shot_receive'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
    <figcaption><?= __m('manual.storekeeper.shot_receive') ?></figcaption>
</figure>
<p><?= __m('manual.storekeeper.receive_after') ?></p>

<h3 id="sk-count"><?= __m('manual.storekeeper.s_count') ?></h3>
<p><?= __m('manual.storekeeper.count_lead') ?></p>
<ol>
    <li><?= __m('manual.storekeeper.count_1') ?></li>
    <li><?= __m('manual.storekeeper.count_2') ?></li>
    <li><?= __m('manual.storekeeper.count_3') ?></li>
</ol>
<p><?= __m('manual.storekeeper.count_after') ?></p>
