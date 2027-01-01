<?php
/* Part 3 - Troubleshooting. The words: lang/manual/<locale>.json, manual.ref_trouble.* - each table is symptom, cause,
   what to do. */
?>
<p><?= __m('manual.ref_trouble.lead') ?></p>

<h3 id="tr-errors"><?= __m('manual.ref_trouble.s_errors') ?></h3>
<p><?= __m('manual.ref_trouble.er_log') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_trouble.er_col_symptom') ?></th><th><?= __m('manual.ref_trouble.er_col_cause') ?></th><th><?= __m('manual.ref_trouble.er_col_do') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_trouble.er_fault') ?></td><td><?= __m('manual.ref_trouble.er_fault_c') ?></td><td><?= __m('manual.ref_trouble.er_fault_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.er_refused') ?></td><td><?= __m('manual.ref_trouble.er_refused_c') ?></td><td><?= __m('manual.ref_trouble.er_refused_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.er_serverlog') ?></td><td><?= __m('manual.ref_trouble.er_serverlog_c') ?></td><td><?= __m('manual.ref_trouble.er_serverlog_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.er_missing') ?></td><td><?= __m('manual.ref_trouble.er_missing_c') ?></td><td><?= __m('manual.ref_trouble.er_missing_d') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="tr-signin"><?= __m('manual.ref_trouble.s_signin') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_trouble.si_col_symptom') ?></th><th><?= __m('manual.ref_trouble.si_col_cause') ?></th><th><?= __m('manual.ref_trouble.si_col_do') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_trouble.si_invalid') ?></td><td><?= __m('manual.ref_trouble.si_invalid_c') ?></td><td><?= __m('manual.ref_trouble.si_invalid_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.si_throttled') ?></td><td><?= __m('manual.ref_trouble.si_throttled_c') ?></td><td><?= __m('manual.ref_trouble.si_throttled_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.si_inactive') ?></td><td><?= __m('manual.ref_trouble.si_inactive_c') ?></td><td><?= __m('manual.ref_trouble.si_inactive_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.si_cross') ?></td><td><?= __m('manual.ref_trouble.si_cross_c') ?></td><td><?= __m('manual.ref_trouble.si_cross_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.si_expired') ?></td><td><?= __m('manual.ref_trouble.si_expired_c') ?></td><td><?= __m('manual.ref_trouble.si_expired_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.si_change') ?></td><td><?= __m('manual.ref_trouble.si_change_c') ?></td><td><?= __m('manual.ref_trouble.si_change_d') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="tr-passcode"><?= __m('manual.ref_trouble.s_passcode') ?></h3>
<p><?= __m('manual.ref_trouble.pc_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_trouble.pc_col_symptom') ?></th><th><?= __m('manual.ref_trouble.pc_col_cause') ?></th><th><?= __m('manual.ref_trouble.pc_col_do') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_trouble.pc_locked') ?></td><td><?= __m('manual.ref_trouble.pc_locked_c') ?></td><td><?= __m('manual.ref_trouble.pc_locked_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pc_again') ?></td><td><?= __m('manual.ref_trouble.pc_again_c') ?></td><td><?= __m('manual.ref_trouble.pc_again_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pc_forgot') ?></td><td><?= __m('manual.ref_trouble.pc_forgot_c') ?></td><td><?= __m('manual.ref_trouble.pc_forgot_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pc_restore') ?></td><td><?= __m('manual.ref_trouble.pc_restore_c') ?></td><td><?= __m('manual.ref_trouble.pc_restore_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pc_basic') ?></td><td><?= __m('manual.ref_trouble.pc_basic_c') ?></td><td><?= __m('manual.ref_trouble.pc_basic_d') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="tr-phone"><?= __m('manual.ref_trouble.s_phone') ?></h3>
<p><?= __m('manual.ref_trouble.ph_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_trouble.ph_col_symptom') ?></th><th><?= __m('manual.ref_trouble.ph_col_cause') ?></th><th><?= __m('manual.ref_trouble.ph_col_do') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_trouble.ph_limit') ?></td><td><?= __m('manual.ref_trouble.ph_limit_c') ?></td><td><?= __m('manual.ref_trouble.ph_limit_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.ph_removed') ?></td><td><?= __m('manual.ref_trouble.ph_removed_c') ?></td><td><?= __m('manual.ref_trouble.ph_removed_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.ph_code') ?></td><td><?= __m('manual.ref_trouble.ph_code_c') ?></td><td><?= __m('manual.ref_trouble.ph_code_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.ph_off') ?></td><td><?= __m('manual.ref_trouble.ph_off_c') ?></td><td><?= __m('manual.ref_trouble.ph_off_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.ph_refused') ?></td><td><?= __m('manual.ref_trouble.ph_refused_c') ?></td><td><?= __m('manual.ref_trouble.ph_refused_d') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="tr-tickets"><?= __m('manual.ref_trouble.s_tickets') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_trouble.tk_col_symptom') ?></th><th><?= __m('manual.ref_trouble.tk_col_cause') ?></th><th><?= __m('manual.ref_trouble.tk_col_do') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_trouble.tk_nomachine') ?></td><td><?= __m('manual.ref_trouble.tk_nomachine_c') ?></td><td><?= __m('manual.ref_trouble.tk_nomachine_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.tk_stranded') ?></td><td><?= __m('manual.ref_trouble.tk_stranded_c') ?></td><td><?= __m('manual.ref_trouble.tk_stranded_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.tk_hold') ?></td><td><?= __m('manual.ref_trouble.tk_hold_c') ?></td><td><?= __m('manual.ref_trouble.tk_hold_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.tk_start') ?></td><td><?= __m('manual.ref_trouble.tk_start_c') ?></td><td><?= __m('manual.ref_trouble.tk_start_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.tk_missing') ?></td><td><?= __m('manual.ref_trouble.tk_missing_c') ?></td><td><?= __m('manual.ref_trouble.tk_missing_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.tk_mtbf') ?></td><td><?= __m('manual.ref_trouble.tk_mtbf_c') ?></td><td><?= __m('manual.ref_trouble.tk_mtbf_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.tk_type') ?></td><td><?= __m('manual.ref_trouble.tk_type_c') ?></td><td><?= __m('manual.ref_trouble.tk_type_d') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="tr-pm"><?= __m('manual.ref_trouble.s_pm') ?></h3>
<p><?= __m('manual.ref_trouble.pm_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_trouble.pm_col_symptom') ?></th><th><?= __m('manual.ref_trouble.pm_col_cause') ?></th><th><?= __m('manual.ref_trouble.pm_col_do') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_trouble.pm_never') ?></td><td><?= __m('manual.ref_trouble.pm_never_c') ?></td><td><?= __m('manual.ref_trouble.pm_never_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pm_stale') ?></td><td><?= __m('manual.ref_trouble.pm_stale_c') ?></td><td><?= __m('manual.ref_trouble.pm_stale_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pm_failed') ?></td><td><?= __m('manual.ref_trouble.pm_failed_c') ?></td><td><?= __m('manual.ref_trouble.pm_failed_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pm_skipped') ?></td><td><?= __m('manual.ref_trouble.pm_skipped_c') ?></td><td><?= __m('manual.ref_trouble.pm_skipped_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pm_notdue') ?></td><td><?= __m('manual.ref_trouble.pm_notdue_c') ?></td><td><?= __m('manual.ref_trouble.pm_notdue_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pm_cycles') ?></td><td><?= __m('manual.ref_trouble.pm_cycles_c') ?></td><td><?= __m('manual.ref_trouble.pm_cycles_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.pm_busy') ?></td><td><?= __m('manual.ref_trouble.pm_busy_c') ?></td><td><?= __m('manual.ref_trouble.pm_busy_d') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="tr-notify"><?= __m('manual.ref_trouble.s_notify') ?></h3>
<p><?= __m('manual.ref_trouble.nt_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_trouble.nt_col_symptom') ?></th><th><?= __m('manual.ref_trouble.nt_col_cause') ?></th><th><?= __m('manual.ref_trouble.nt_col_do') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_trouble.nt_none') ?></td><td><?= __m('manual.ref_trouble.nt_none_c') ?></td><td><?= __m('manual.ref_trouble.nt_none_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.nt_pic') ?></td><td><?= __m('manual.ref_trouble.nt_pic_c') ?></td><td><?= __m('manual.ref_trouble.nt_pic_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.nt_sup') ?></td><td><?= __m('manual.ref_trouble.nt_sup_c') ?></td><td><?= __m('manual.ref_trouble.nt_sup_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.nt_tech') ?></td><td><?= __m('manual.ref_trouble.nt_tech_c') ?></td><td><?= __m('manual.ref_trouble.nt_tech_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.nt_desk') ?></td><td><?= __m('manual.ref_trouble.nt_desk_c') ?></td><td><?= __m('manual.ref_trouble.nt_desk_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.nt_late') ?></td><td><?= __m('manual.ref_trouble.nt_late_c') ?></td><td><?= __m('manual.ref_trouble.nt_late_d') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="tr-stock"><?= __m('manual.ref_trouble.s_stock') ?></h3>
<p><?= __m('manual.ref_trouble.so_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_trouble.so_1') ?></li>
    <li><?= __m('manual.ref_trouble.so_2') ?></li>
    <li><?= __m('manual.ref_trouble.so_3') ?></li>
    <li><?= __m('manual.ref_trouble.so_4') ?></li>
    <li><?= __m('manual.ref_trouble.so_5') ?></li>
</ul>
<p><?= __m('manual.ref_trouble.so_after') ?></p>

<h3 id="tr-lang"><?= __m('manual.ref_trouble.s_lang') ?></h3>
<p><?= __m('manual.ref_trouble.la_where') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_trouble.la_col_symptom') ?></th><th><?= __m('manual.ref_trouble.la_col_cause') ?></th><th><?= __m('manual.ref_trouble.la_col_do') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_trouble.la_english') ?></td><td><?= __m('manual.ref_trouble.la_english_c') ?></td><td><?= __m('manual.ref_trouble.la_english_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.la_key') ?></td><td><?= __m('manual.ref_trouble.la_key_c') ?></td><td><?= __m('manual.ref_trouble.la_key_d') ?></td></tr>
        <tr><td><?= __m('manual.ref_trouble.la_manual') ?></td><td><?= __m('manual.ref_trouble.la_manual_c') ?></td><td><?= __m('manual.ref_trouble.la_manual_d') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="tr-backup"><?= __m('manual.ref_trouble.s_backup') ?></h3>
<p><?= __m('manual.ref_trouble.bk_where') ?></p>
<p><?= __m('manual.ref_trouble.bk_sched') ?></p>
<p><?= __m('manual.ref_trouble.bk_files') ?></p>
<p><?= __m('manual.ref_trouble.bk_key') ?></p>
<p><?= __m('manual.ref_trouble.bk_restore') ?></p>
