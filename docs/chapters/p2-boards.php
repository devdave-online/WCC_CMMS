<?php
/* Part 2 - Boards (DR-02, David 2026-10-28): a short chapter beside the role chapters rather than a section inside one,
   because every role works with boards - all six built-in roles open them, Supervisor and Admin make them, Admin
   manages every board. The words: lang/manual/<locale>.json, manual.boards.*; every key is written out so that
   _audit/verify_manual.php sees it. No pictures yet. */
?>
<p><?= __m('manual.boards.lead') ?></p>

<h3 id="brd-who"><?= __m('manual.boards.s_who') ?></h3>
<p><?= __m('manual.boards.who_lead') ?></p>
<ul>
    <li><?= __m('manual.boards.who_owner') ?></li>
    <li><?= __m('manual.boards.who_member') ?></li>
    <li><?= __m('manual.boards.who_viewer') ?></li>
    <li><?= __m('manual.boards.who_admin') ?></li>
</ul>
<p><?= __m('manual.boards.who_author') ?></p>
<p><?= __m('manual.boards.who_states') ?></p>
<p><?= __m('manual.boards.who_bells') ?></p>

<h3 id="brd-make"><?= __m('manual.boards.s_make') ?></h3>
<p><?= __m('manual.boards.make_lead') ?></p>
<ol>
    <li><?= __m('manual.boards.make_1') ?></li>
    <li><?= __m('manual.boards.make_2') ?></li>
    <li><?= __m('manual.boards.make_3') ?></li>
    <li><?= __m('manual.boards.make_4') ?></li>
</ol>
<p><?= __m('manual.boards.make_after') ?></p>

<h3 id="brd-people"><?= __m('manual.boards.s_people') ?></h3>
<p><?= __m('manual.boards.people_lead') ?></p>
<ol>
    <li><?= __m('manual.boards.people_1') ?></li>
    <li><?= __m('manual.boards.people_2') ?></li>
</ol>
<p><?= __m('manual.boards.people_change') ?></p>
<p><?= __m('manual.boards.people_who') ?></p>

<h3 id="brd-add"><?= __m('manual.boards.s_add') ?></h3>
<p><?= __m('manual.boards.add_lead') ?></p>
<ol>
    <li><?= __m('manual.boards.add_1') ?></li>
    <li><?= __m('manual.boards.add_2') ?></li>
    <li><?= __m('manual.boards.add_3') ?></li>
    <li><?= __m('manual.boards.add_4') ?></li>
    <li><?= __m('manual.boards.add_5') ?></li>
</ol>
<p><?= __m('manual.boards.add_after') ?></p>
<p><?= __m('manual.boards.add_edit') ?></p>

<h3 id="brd-lock"><?= __m('manual.boards.s_lock') ?></h3>
<p><?= __m('manual.boards.lock_lead') ?></p>
<ol>
    <li><?= __m('manual.boards.lock_1') ?></li>
    <li><?= __m('manual.boards.lock_2') ?></li>
</ol>
<p><?= __m('manual.boards.lock_after') ?></p>
<p><?= __m('manual.boards.lock_frozen') ?></p>

<h3 id="brd-work"><?= __m('manual.boards.s_work') ?></h3>
<p><?= __m('manual.boards.work_lead') ?></p>
<ol>
    <li><?= __m('manual.boards.work_1') ?></li>
    <li><?= __m('manual.boards.work_2') ?></li>
    <li><?= __m('manual.boards.work_3') ?></li>
</ol>
<p><?= __m('manual.boards.work_back') ?></p>
<p><?= __m('manual.boards.work_links') ?></p>

<h3 id="brd-close"><?= __m('manual.boards.s_close') ?></h3>
<p><?= __m('manual.boards.close_lead') ?></p>
<ul>
    <li><?= __m('manual.boards.close_1') ?></li>
    <li><?= __m('manual.boards.close_2') ?></li>
</ul>
<p><?= __m('manual.boards.close_told') ?></p>
<p><?= __m('manual.boards.close_park') ?></p>
<p><?= __m('manual.boards.close_reopen') ?></p>
<p><?= __m('manual.boards.close_delete') ?></p>
<p><?= __m('manual.boards.close_several') ?></p>

<h3 id="brd-comment"><?= __m('manual.boards.s_comment') ?></h3>
<p><?= __m('manual.boards.comment_1') ?></p>
<p><?= __m('manual.boards.comment_2') ?></p>
<p><?= __m('manual.boards.comment_history') ?></p>

<h3 id="brd-find"><?= __m('manual.boards.s_find') ?></h3>
<p><?= __m('manual.boards.find_top') ?></p>
<p><?= __m('manual.boards.find_quick') ?></p>
<p><?= __m('manual.boards.find_bar') ?></p>
<p><?= __m('manual.boards.find_apply') ?></p>
<p><?= __m('manual.boards.find_fresh') ?></p>
<p><?= __m('manual.boards.find_stale') ?></p>

<h3 id="brd-export"><?= __m('manual.boards.s_export') ?></h3>
<p><?= __m('manual.boards.export_xlsx') ?></p>
<p><?= __m('manual.boards.export_print') ?></p>
<p><?= __m('manual.boards.export_pdf') ?></p>
<p><?= __m('manual.boards.export_who') ?></p>

<h3 id="brd-settings"><?= __m('manual.boards.s_settings') ?></h3>
<p><?= __m('manual.boards.settings_lead') ?></p>
<ul>
    <li><?= __m('manual.boards.settings_name') ?></li>
    <li><?= __m('manual.boards.settings_handover') ?></li>
    <li><?= __m('manual.boards.settings_archive') ?></li>
    <li><?= __m('manual.boards.settings_delete') ?></li>
</ul>
