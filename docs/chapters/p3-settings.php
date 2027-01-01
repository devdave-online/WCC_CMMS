<?php
/* Part 3 - Reference: Settings (DR-03). Every setting an administrator can change, grouped as the Admin Control Panel
   groups them, then the notifications and the module settings: what it does, its default, who may change it.
   The words: lang/manual/<locale>.json, manual.ref_settings.* */
?>
<p><?= __m('manual.ref_settings.lead') ?></p>

<h3 id="set-assets"><?= __m('manual.ref_settings.s_assets') ?></h3>
<p><?= __m('manual.ref_settings.assets_lead') ?></p>
<h4><?= __m('manual.ref_settings.equip_h') ?></h4>
<p><?= __m('manual.ref_settings.equip_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.label_setup') ?></td><td><?= __m('manual.ref_settings.label_setup_does') ?></td><td><?= __m('manual.ref_settings.label_setup_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.label_code') ?></td><td><?= __m('manual.ref_settings.label_code_does') ?></td><td><?= __m('manual.ref_settings.label_code_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.uuid') ?></td><td><?= __m('manual.ref_settings.uuid_does') ?></td><td><?= __m('manual.ref_settings.uuid_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.tool_h') ?></h4>
<p><?= __m('manual.ref_settings.tool_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.tool_code') ?></td><td><?= __m('manual.ref_settings.tool_code_does') ?></td><td><?= __m('manual.ref_settings.tool_code_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.tool_rules') ?></td><td><?= __m('manual.ref_settings.tool_rules_does') ?></td><td><?= __m('manual.ref_settings.tool_rules_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.lines_h') ?></h4>
<p><?= __m('manual.ref_settings.lines_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.line_labels') ?></td><td><?= __m('manual.ref_settings.line_labels_does') ?></td><td><?= __m('manual.ref_settings.line_labels_default') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="set-maint"><?= __m('manual.ref_settings.s_maint') ?></h3>
<p><?= __m('manual.ref_settings.maint_lead') ?></p>
<h4><?= __m('manual.ref_settings.kpi_h') ?></h4>
<p><?= __m('manual.ref_settings.kpi_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.kpi_mode') ?></td><td><?= __m('manual.ref_settings.kpi_mode_does') ?></td><td><?= __m('manual.ref_settings.kpi_mode_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.kpi_mtta') ?></td><td><?= __m('manual.ref_settings.kpi_mtta_does') ?></td><td><?= __m('manual.ref_settings.kpi_mtta_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.kpi_mttr') ?></td><td><?= __m('manual.ref_settings.kpi_mttr_does') ?></td><td><?= __m('manual.ref_settings.kpi_mttr_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.kpi_mtbf') ?></td><td><?= __m('manual.ref_settings.kpi_mtbf_does') ?></td><td><?= __m('manual.ref_settings.kpi_mtbf_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.kpi_fail') ?></td><td><?= __m('manual.ref_settings.kpi_fail_does') ?></td><td><?= __m('manual.ref_settings.kpi_fail_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.qr_h') ?></h4>
<p><?= __m('manual.ref_settings.qr_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.qr_on') ?></td><td><?= __m('manual.ref_settings.qr_on_does') ?></td><td><?= __m('manual.ref_settings.qr_on_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.qr_buttons') ?></td><td><?= __m('manual.ref_settings.qr_buttons_does') ?></td><td><?= __m('manual.ref_settings.qr_buttons_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.qr_pre') ?></td><td><?= __m('manual.ref_settings.qr_pre_does') ?></td><td><?= __m('manual.ref_settings.qr_pre_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.qr_max') ?></td><td><?= __m('manual.ref_settings.qr_max_does') ?></td><td><?= __m('manual.ref_settings.qr_max_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.wf_h') ?></h4>
<p><?= __m('manual.ref_settings.wf_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.wf_mode') ?></td><td><?= __m('manual.ref_settings.wf_mode_does') ?></td><td><?= __m('manual.ref_settings.wf_mode_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.wf_start') ?></td><td><?= __m('manual.ref_settings.wf_start_does') ?></td><td><?= __m('manual.ref_settings.wf_start_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.wf_machine') ?></td><td><?= __m('manual.ref_settings.wf_machine_does') ?></td><td><?= __m('manual.ref_settings.wf_machine_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.pm_h') ?></h4>
<p><?= __m('manual.ref_settings.pm_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.pm_levels') ?></td><td><?= __m('manual.ref_settings.pm_levels_does') ?></td><td><?= __m('manual.ref_settings.pm_levels_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.pm_overlap') ?></td><td><?= __m('manual.ref_settings.pm_overlap_does') ?></td><td><?= __m('manual.ref_settings.pm_overlap_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.pm_plan') ?></td><td><?= __m('manual.ref_settings.pm_plan_does') ?></td><td><?= __m('manual.ref_settings.pm_plan_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.pm_presets') ?></td><td><?= __m('manual.ref_settings.pm_presets_does') ?></td><td><?= __m('manual.ref_settings.pm_presets_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.pm_cycle') ?></td><td><?= __m('manual.ref_settings.pm_cycle_does') ?></td><td><?= __m('manual.ref_settings.pm_cycle_default') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="set-inventory"><?= __m('manual.ref_settings.s_inventory') ?></h3>
<h4><?= __m('manual.ref_settings.health_h') ?></h4>
<p><?= __m('manual.ref_settings.health_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.band') ?></td><td><?= __m('manual.ref_settings.band_does') ?></td><td><?= __m('manual.ref_settings.band_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.life') ?></td><td><?= __m('manual.ref_settings.life_does') ?></td><td><?= __m('manual.ref_settings.life_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.tol_h') ?></h4>
<p><?= __m('manual.ref_settings.tol_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.tol') ?></td><td><?= __m('manual.ref_settings.tol_does') ?></td><td><?= __m('manual.ref_settings.tol_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.powf_h') ?></h4>
<p><?= __m('manual.ref_settings.powf_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.powf') ?></td><td><?= __m('manual.ref_settings.powf_does') ?></td><td><?= __m('manual.ref_settings.powf_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.fx_h') ?></h4>
<p><?= __m('manual.ref_settings.fx_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.fx_plant') ?></td><td><?= __m('manual.ref_settings.fx_plant_does') ?></td><td><?= __m('manual.ref_settings.fx_plant_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.fx_list') ?></td><td><?= __m('manual.ref_settings.fx_list_does') ?></td><td><?= __m('manual.ref_settings.fx_list_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.fx_rates') ?></td><td><?= __m('manual.ref_settings.fx_rates_does') ?></td><td><?= __m('manual.ref_settings.fx_rates_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.fx_mode') ?></td><td><?= __m('manual.ref_settings.fx_mode_does') ?></td><td><?= __m('manual.ref_settings.fx_mode_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.fx_limit') ?></td><td><?= __m('manual.ref_settings.fx_limit_does') ?></td><td><?= __m('manual.ref_settings.fx_limit_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.dept_h') ?></h4>
<p><?= __m('manual.ref_settings.dept_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.dept') ?></td><td><?= __m('manual.ref_settings.dept_does') ?></td><td><?= __m('manual.ref_settings.dept_default') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="set-people"><?= __m('manual.ref_settings.s_people') ?></h3>
<h4><?= __m('manual.ref_settings.pick_h') ?></h4>
<p><?= __m('manual.ref_settings.pick_who') ?></p>
<p><?= __m('manual.ref_settings.pick_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.pick_pic') ?></td><td><?= __m('manual.ref_settings.pick_pic_does') ?></td><td><?= __m('manual.ref_settings.pick_pic_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.pick_esc') ?></td><td><?= __m('manual.ref_settings.pick_esc_does') ?></td><td><?= __m('manual.ref_settings.pick_esc_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.pick_close') ?></td><td><?= __m('manual.ref_settings.pick_close_does') ?></td><td><?= __m('manual.ref_settings.pick_close_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.pick_wo') ?></td><td><?= __m('manual.ref_settings.pick_wo_does') ?></td><td><?= __m('manual.ref_settings.pick_wo_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.pick_boards') ?></td><td><?= __m('manual.ref_settings.pick_boards_does') ?></td><td><?= __m('manual.ref_settings.pick_boards_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.sched_h') ?></h4>
<p><?= __m('manual.ref_settings.sched_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.sched_roster') ?></td><td><?= __m('manual.ref_settings.sched_roster_does') ?></td><td><?= __m('manual.ref_settings.sched_roster_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sched_weekends') ?></td><td><?= __m('manual.ref_settings.sched_weekends_does') ?></td><td><?= __m('manual.ref_settings.sched_weekends_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sched_holidays') ?></td><td><?= __m('manual.ref_settings.sched_holidays_does') ?></td><td><?= __m('manual.ref_settings.sched_holidays_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sched_colors') ?></td><td><?= __m('manual.ref_settings.sched_colors_does') ?></td><td><?= __m('manual.ref_settings.sched_colors_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.sec_h') ?></h4>
<p><?= __m('manual.ref_settings.sec_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.sec_on') ?></td><td><?= __m('manual.ref_settings.sec_on_does') ?></td><td><?= __m('manual.ref_settings.sec_on_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sec_style') ?></td><td><?= __m('manual.ref_settings.sec_style_does') ?></td><td><?= __m('manual.ref_settings.sec_style_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sec_hours') ?></td><td><?= __m('manual.ref_settings.sec_hours_does') ?></td><td><?= __m('manual.ref_settings.sec_hours_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sec_newip') ?></td><td><?= __m('manual.ref_settings.sec_newip_does') ?></td><td><?= __m('manual.ref_settings.sec_newip_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sec_lockout') ?></td><td><?= __m('manual.ref_settings.sec_lockout_does') ?></td><td><?= __m('manual.ref_settings.sec_lockout_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sec_idle') ?></td><td><?= __m('manual.ref_settings.sec_idle_does') ?></td><td><?= __m('manual.ref_settings.sec_idle_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.agent_h') ?></h4>
<p><?= __m('manual.ref_settings.agent_text') ?></p>

<h3 id="set-system"><?= __m('manual.ref_settings.s_system') ?></h3>
<h4><?= __m('manual.ref_settings.backup_h') ?></h4>
<p><?= __m('manual.ref_settings.backup_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.backup_keep') ?></td><td><?= __m('manual.ref_settings.backup_keep_does') ?></td><td><?= __m('manual.ref_settings.backup_keep_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.sys_h') ?></h4>
<p><?= __m('manual.ref_settings.sys_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.site_name') ?></td><td><?= __m('manual.ref_settings.site_name_does') ?></td><td><?= __m('manual.ref_settings.site_name_default') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_settings.system_text') ?></p>

<h3 id="set-notify"><?= __m('manual.ref_settings.s_notify') ?></h3>
<p><?= __m('manual.ref_settings.notify_lead') ?></p>
<p><?= __m('manual.ref_settings.notify_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.notify_events') ?></td><td><?= __m('manual.ref_settings.notify_events_does') ?></td><td><?= __m('manual.ref_settings.notify_events_default') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_settings.notify_table_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_event') ?></th><th><?= __m('manual.ref_settings.col_heard') ?></th></tr></thead>
    <tbody>
        <tr><th colspan="2"><?= __m('manual.ref_settings.nm_tickets') ?></th></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ticket_new') ?></td><td><?= __m('manual.ref_settings.ev_ticket_new_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ticket_finished') ?></td><td><?= __m('manual.ref_settings.ev_ticket_finished_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ticket_escalated') ?></td><td><?= __m('manual.ref_settings.ev_ticket_escalated_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ticket_hold') ?></td><td><?= __m('manual.ref_settings.ev_ticket_hold_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ticket_resumed') ?></td><td><?= __m('manual.ref_settings.ev_ticket_resumed_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ticket_closed') ?></td><td><?= __m('manual.ref_settings.ev_ticket_closed_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ticket_report_added') ?></td><td><?= __m('manual.ref_settings.ev_ticket_report_added_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_entry_late') ?></td><td><?= __m('manual.ref_settings.ev_entry_late_who') ?></td></tr>
        <tr><th colspan="2"><?= __m('manual.ref_settings.nm_wo') ?></th></tr>
        <tr><td><?= __m('manual.ref_settings.ev_wo_assigned') ?></td><td><?= __m('manual.ref_settings.ev_wo_assigned_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_wo_completed') ?></td><td><?= __m('manual.ref_settings.ev_wo_completed_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_pm_generated') ?></td><td><?= __m('manual.ref_settings.ev_pm_generated_who') ?></td></tr>
        <tr><th colspan="2"><?= __m('manual.ref_settings.nm_proc') ?></th></tr>
        <tr><td><?= __m('manual.ref_settings.ev_pr_pending') ?><br><?= __m('manual.ref_settings.must_reach') ?></td><td><?= __m('manual.ref_settings.ev_pr_pending_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_po_awaiting') ?><br><?= __m('manual.ref_settings.must_reach') ?></td><td><?= __m('manual.ref_settings.ev_po_awaiting_who') ?></td></tr>
        <tr><th colspan="2"><?= __m('manual.ref_settings.nm_inv') ?></th></tr>
        <tr><td><?= __m('manual.ref_settings.ev_stock_low') ?></td><td><?= __m('manual.ref_settings.ev_stock_low_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_invc') ?></td><td><?= __m('manual.ref_settings.ev_invc_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_invc_appr') ?><br><?= __m('manual.ref_settings.must_reach') ?></td><td><?= __m('manual.ref_settings.ev_invc_appr_who') ?></td></tr>
        <tr><th colspan="2"><?= __m('manual.ref_settings.nm_pcm') ?></th></tr>
        <tr><td><?= __m('manual.ref_settings.ev_gate_rec') ?></td><td><?= __m('manual.ref_settings.ev_gate_rec_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_gate_granted') ?></td><td><?= __m('manual.ref_settings.ev_subject_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_cred_pending') ?><br><?= __m('manual.ref_settings.must_reach') ?></td><td><?= __m('manual.ref_settings.ev_cred_pending_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_cred_person') ?></td><td><?= __m('manual.ref_settings.ev_subject_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_pto_req') ?><br><?= __m('manual.ref_settings.must_reach') ?></td><td><?= __m('manual.ref_settings.ev_pto_req_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_pto_dec') ?></td><td><?= __m('manual.ref_settings.ev_subject_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_cred_mgr') ?></td><td><?= __m('manual.ref_settings.ev_cred_mgr_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_doc_review') ?><br><?= __m('manual.ref_settings.must_reach') ?></td><td><?= __m('manual.ref_settings.ev_doc_review_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_doc_author') ?></td><td><?= __m('manual.ref_settings.ev_doc_author_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_doc_assigned') ?></td><td><?= __m('manual.ref_settings.ev_doc_assigned_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ready') ?></td><td><?= __m('manual.ref_settings.ev_ready_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_raci') ?></td><td><?= __m('manual.ref_settings.ev_raci_who') ?></td></tr>
        <tr><th colspan="2"><?= __m('manual.ref_settings.nm_ppcl') ?></th></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ov_req') ?><br><?= __m('manual.ref_settings.must_reach') ?></td><td><?= __m('manual.ref_settings.ev_ov_req_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ov_esc') ?><br><?= __m('manual.ref_settings.must_reach') ?></td><td><?= __m('manual.ref_settings.ev_ov_esc_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_ov_person') ?></td><td><?= __m('manual.ref_settings.ev_ov_person_who') ?></td></tr>
        <tr><th colspan="2"><?= __m('manual.ref_settings.nm_setup') ?></th></tr>
        <tr><td><?= __m('manual.ref_settings.ev_batch') ?></td><td><?= __m('manual.ref_settings.ev_batch_who') ?></td></tr>
        <tr><th colspan="2"><?= __m('manual.ref_settings.nm_boards') ?></th></tr>
        <tr><td><?= __m('manual.ref_settings.ev_board_locked') ?></td><td><?= __m('manual.ref_settings.ev_board_locked_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_board_done') ?></td><td><?= __m('manual.ref_settings.ev_board_author_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ev_board_comment') ?></td><td><?= __m('manual.ref_settings.ev_board_author_who') ?></td></tr>
    </tbody>
</table>
</div>

<p><?= __m('manual.ref_settings.notify_boards') ?></p>

<h3 id="set-ppr"><?= __m('manual.ref_settings.s_ppr') ?></h3>
<p><?= __m('manual.ref_settings.ppr_lead') ?></p>
<p><?= __m('manual.ref_settings.ppr_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.ppr_url') ?></td><td><?= __m('manual.ref_settings.ppr_url_does') ?></td><td><?= __m('manual.ref_settings.ppr_url_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ppr_hours') ?></td><td><?= __m('manual.ref_settings.ppr_hours_does') ?></td><td><?= __m('manual.ref_settings.ppr_hours_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ppr_live') ?></td><td><?= __m('manual.ref_settings.ppr_live_does') ?></td><td><?= __m('manual.ref_settings.ppr_live_default') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_settings.ppr_more') ?></p>

<h3 id="set-ppcl"><?= __m('manual.ref_settings.s_ppcl') ?></h3>
<p><?= __m('manual.ref_settings.ppcl_lead') ?></p>
<p><?= __m('manual.ref_settings.ppcl_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.ppcl_keep') ?></td><td><?= __m('manual.ref_settings.ppcl_keep_does') ?></td><td><?= __m('manual.ref_settings.ppcl_keep_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ppcl_counter') ?></td><td><?= __m('manual.ref_settings.ppcl_counter_does') ?></td><td><?= __m('manual.ref_settings.ppcl_counter_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ppcl_nightly') ?></td><td><?= __m('manual.ref_settings.ppcl_nightly_does') ?></td><td><?= __m('manual.ref_settings.ppcl_nightly_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.ppcl_pdf') ?></td><td><?= __m('manual.ref_settings.ppcl_pdf_does') ?></td><td><?= __m('manual.ref_settings.ppcl_pdf_default') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_settings.ppcl_more') ?></p>

<h3 id="set-pcm"><?= __m('manual.ref_settings.s_pcm') ?></h3>
<p><?= __m('manual.ref_settings.pcm_lead') ?></p>
<h4><?= __m('manual.ref_settings.gate_h') ?></h4>
<p><?= __m('manual.ref_settings.gate_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.gate_mode') ?></td><td><?= __m('manual.ref_settings.gate_mode_does') ?></td><td><?= __m('manual.ref_settings.gate_mode_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.skill_h') ?></h4>
<p><?= __m('manual.ref_settings.skill_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.sk_target') ?></td><td><?= __m('manual.ref_settings.sk_target_does') ?></td><td><?= __m('manual.ref_settings.sk_target_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sk_min') ?></td><td><?= __m('manual.ref_settings.sk_min_does') ?></td><td><?= __m('manual.ref_settings.sk_min_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sk_recert') ?></td><td><?= __m('manual.ref_settings.sk_recert_does') ?></td><td><?= __m('manual.ref_settings.sk_recert_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sk_crit') ?></td><td><?= __m('manual.ref_settings.sk_crit_does') ?></td><td><?= __m('manual.ref_settings.sk_crit_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.sk_enf') ?></td><td><?= __m('manual.ref_settings.sk_enf_does') ?></td><td><?= __m('manual.ref_settings.sk_enf_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.cert_h') ?></h4>
<p><?= __m('manual.ref_settings.cert_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.cert_lead') ?></td><td><?= __m('manual.ref_settings.cert_lead_does') ?></td><td><?= __m('manual.ref_settings.cert_lead_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.cert_mb') ?></td><td><?= __m('manual.ref_settings.cert_mb_does') ?></td><td><?= __m('manual.ref_settings.cert_mb_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.leave_h') ?></h4>
<p><?= __m('manual.ref_settings.leave_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.leave_on') ?></td><td><?= __m('manual.ref_settings.leave_on_does') ?></td><td><?= __m('manual.ref_settings.leave_on_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.leave_day') ?></td><td><?= __m('manual.ref_settings.leave_day_does') ?></td><td><?= __m('manual.ref_settings.leave_day_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.leave_max') ?></td><td><?= __m('manual.ref_settings.leave_max_does') ?></td><td><?= __m('manual.ref_settings.leave_max_default') ?></td></tr>
        <tr><td><?= __m('manual.ref_settings.leave_year') ?></td><td><?= __m('manual.ref_settings.leave_year_does') ?></td><td><?= __m('manual.ref_settings.leave_year_default') ?></td></tr>
    </tbody>
</table>
</div>
<h4><?= __m('manual.ref_settings.ladder_h') ?></h4>
<p><?= __m('manual.ref_settings.ladder_who') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_settings.col_setting') ?></th><th><?= __m('manual.ref_settings.col_does') ?></th><th><?= __m('manual.ref_settings.col_default') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_settings.ladder') ?></td><td><?= __m('manual.ref_settings.ladder_does') ?></td><td><?= __m('manual.ref_settings.ladder_default') ?></td></tr>
    </tbody>
</table>
</div>
