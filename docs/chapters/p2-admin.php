<?php
/* Part 2 - Administrator (DR-03; from the old chapters 2, 9, 10, 19, 20, 25 and 28). The words: lang/manual/<locale>.json,
   manual.admin.*. Written in passes: the first run, people, roles; then the Admin Panel, notifications and sign-in; then
   backups, data and API keys. */
?>
<p><?= __m('manual.admin.lead') ?></p>

<h3 id="adm-first"><?= __m('manual.admin.s_first') ?></h3>
<p><?= __m('manual.admin.first_lead') ?></p>
<ul>   <?php /* the wizard numbers its own steps */ ?>
    <li><?= __m('manual.admin.first_1') ?></li>
    <li><?= __m('manual.admin.first_2') ?></li>
    <li><?= __m('manual.admin.first_3') ?></li>
    <li><?= __m('manual.admin.first_4') ?></li>
    <li><?= __m('manual.admin.first_5') ?></li>
    <li><?= __m('manual.admin.first_6') ?></li>
</ul>
<p><?= __m('manual.admin.first_after') ?></p>

<h3 id="adm-people"><?= __m('manual.admin.s_people') ?></h3>
<p><?= __m('manual.admin.people_lead') ?></p>
<ol>
    <li><?= __m('manual.admin.people_add_1') ?></li>
    <li><?= __m('manual.admin.people_add_2') ?></li>
    <li><?= __m('manual.admin.people_add_3') ?></li>
    <li><?= __m('manual.admin.people_add_4') ?></li>
</ol>
<p><?= __m('manual.admin.people_detail') ?></p>
<p><?= __m('manual.admin.people_monthly') ?></p>
<p><?= __m('manual.admin.people_actions') ?></p>
<p><?= __m('manual.admin.people_batch') ?></p>

<h3 id="adm-roles"><?= __m('manual.admin.s_roles') ?></h3>
<p><?= __m('manual.admin.roles_lead') ?></p>
<figure class="docs-figure">
    <img src="/img/docs/manual/p2-adm-roles.webp" alt="<?= htmlspecialchars(__mt('manual.admin.shot_roles'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
    <figcaption><?= __m('manual.admin.shot_roles') ?></figcaption>
</figure>
<ol>
    <li><?= __m('manual.admin.roles_1') ?></li>
    <li><?= __m('manual.admin.roles_2') ?></li>
    <li><?= __m('manual.admin.roles_3') ?></li>
</ol>
<p><?= __m('manual.admin.roles_custom') ?></p>
<p><?= __m('manual.admin.roles_exceptions') ?></p>
<p><?= __m('manual.admin.roles_levels') ?></p>

<h3 id="adm-panel"><?= __m('manual.admin.s_panel') ?></h3>
<p><?= __m('manual.admin.panel_lead') ?></p>
<ul>
    <li><?= __m('manual.admin.panel_assets') ?></li>
    <li><?= __m('manual.admin.panel_maint') ?></li>
    <li><?= __m('manual.admin.panel_inventory') ?></li>
    <li><?= __m('manual.admin.panel_people') ?></li>
    <li><?= __m('manual.admin.panel_system') ?></li>
</ul>
<p><?= __m('manual.admin.panel_where') ?></p>

<h3 id="adm-notify"><?= __m('manual.admin.s_notify') ?></h3>
<p><?= __m('manual.admin.notify_lead') ?></p>
<ol>
    <li><?= __m('manual.admin.notify_1') ?></li>
    <li><?= __m('manual.admin.notify_2') ?></li>
    <li><?= __m('manual.admin.notify_3') ?></li>
</ol>
<p><?= __m('manual.admin.notify_accountable') ?></p>

<h3 id="adm-security"><?= __m('manual.admin.s_security') ?></h3>
<p><?= __m('manual.admin.security_lead') ?></p>
<p><?= __m('manual.admin.security_passcode') ?></p>
<p><?= __m('manual.admin.security_passcode_phone') ?></p>
<p><?= __m('manual.admin.security_idle') ?></p>
<p><?= __m('manual.admin.security_throttle') ?></p>

<h3 id="adm-data"><?= __m('manual.admin.s_data') ?></h3>
<p><?= __m('manual.admin.data_lead') ?></p>
<figure class="docs-figure">
    <img src="/img/docs/manual/p2-adm-data.webp" alt="<?= htmlspecialchars(__mt('manual.admin.shot_data'), ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
    <figcaption><?= __m('manual.admin.shot_data') ?></figcaption>
</figure>
<p><?= __m('manual.admin.data_backup') ?></p>
<p><?= __m('manual.admin.data_schedule') ?></p>
<p><?= __m('manual.admin.data_files') ?></p>
<p><?= __m('manual.admin.data_key') ?></p>
<p><?= __m('manual.admin.data_restore_lead') ?></p>
<ol>
    <li><?= __m('manual.admin.data_restore_1') ?></li>
    <li><?= __m('manual.admin.data_restore_2') ?></li>
</ol>
<p><?= __m('manual.admin.data_flush') ?></p>
<p><?= __m('manual.admin.data_reset') ?></p>
<p><?= __m('manual.admin.data_flush_care') ?></p>
<p><?= __m('manual.admin.data_modules') ?></p>

<h3 id="adm-tasks"><?= __m('manual.admin.s_tasks') ?></h3>
<p><?= __m('manual.admin.tasks_lead') ?></p>
<ul>
    <li><?= __m('manual.admin.tasks_win') ?></li>
    <li><?= __m('manual.admin.tasks_linux') ?></li>
</ul>
<p><?= __m('manual.admin.tasks_how') ?></p>
<p><?= __m('manual.admin.tasks_check') ?></p>
<p><?= __m('manual.admin.tasks_leave') ?></p>

<h3 id="adm-keys"><?= __m('manual.admin.s_keys') ?></h3>
<p><?= __m('manual.admin.keys_lead') ?></p>
<ul>
    <li><?= __m('manual.admin.keys_person') ?></li>
    <li><?= __m('manual.admin.keys_agent') ?></li>
    <li><?= __m('manual.admin.keys_module') ?></li>
</ul>
<p><?= __m('manual.admin.keys_webhooks') ?></p>
<p><?= __m('manual.admin.keys_send') ?></p>
<p><?= __m('manual.admin.keys_care') ?></p>

<h3 id="adm-upgrade"><?= __m('manual.admin.s_upgrade') ?></h3>
<p><?= __m('manual.admin.upgrade_lead') ?></p>
<p><?= __m('manual.admin.upgrade_agent') ?></p>
<p><?= __m('manual.admin.upgrade_list') ?></p>
<p><?= __m('manual.admin.upgrade_merge') ?></p>
<p><?= __m('manual.admin.upgrade_plain') ?></p>
<ol>
    <li><?= __m('manual.admin.upgrade_1') ?></li>
    <li><?= __m('manual.admin.upgrade_2') ?></li>
    <li><?= __m('manual.admin.upgrade_3') ?></li>
    <li><?= __m('manual.admin.upgrade_4') ?></li>
</ol>
<p><?= __m('manual.admin.upgrade_kept') ?></p>
<p><?= __m('manual.admin.upgrade_first') ?></p>

<h3 id="adm-checklist"><?= __m('manual.admin.s_checklist') ?></h3>
<p><?= __m('manual.admin.checklist_lead') ?></p>
<ul>
    <li><?= __m('manual.admin.checklist_https') ?></li>
    <li><?= __m('manual.admin.checklist_db') ?></li>
    <li><?= __m('manual.admin.checklist_pma') ?></li>
    <li><?= __m('manual.admin.checklist_errors') ?></li>
    <li><?= __m('manual.admin.checklist_key') ?></li>
    <li><?= __m('manual.admin.checklist_people') ?></li>
    <li><?= __m('manual.admin.checklist_roles') ?></li>
    <li><?= __m('manual.admin.checklist_keys') ?></li>
</ul>
