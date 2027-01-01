<?php
/* Part 3 - Reference: Pages (DR-03). Every page by area and menu group: what it is for and the permission that opens
   it. The words: lang/manual/<locale>.json, manual.ref_pages.*. Sources: nav.php, hub.php, index.php, inc/pcm.php,
   inc/ppr.php, inc/ppcl.php, _mgmt/admin_panel.php and each page's require_perm(). */
?>
<p><?= __m('manual.ref_pages.lead') ?></p>

<h3 id="pg-everyone"><?= __m('manual.ref_pages.s_everyone') ?></h3>
<p><?= __m('manual.ref_pages.everyone_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_pages.dial_name') ?></td><td><?= __m('manual.ref_pages.dial_what') ?></td><td><?= __m('manual.ref_pages.dial_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.profile_name') ?></td><td><?= __m('manual.ref_pages.profile_what') ?></td><td><?= __m('manual.ref_pages.profile_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.password_name') ?></td><td><?= __m('manual.ref_pages.password_what') ?></td><td><?= __m('manual.ref_pages.password_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.lock_name') ?></td><td><?= __m('manual.ref_pages.lock_what') ?></td><td><?= __m('manual.ref_pages.lock_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.manual_name') ?></td><td><?= __m('manual.ref_pages.manual_what') ?></td><td><?= __m('manual.ref_pages.manual_who') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="pg-ops"><?= __m('manual.ref_pages.s_ops') ?></h3>
<p><?= __m('manual.ref_pages.ops_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_pages.tickets_name') ?></td><td><?= __m('manual.ref_pages.tickets_what') ?></td><td><?= __m('manual.ref_pages.tickets_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.register_name') ?></td><td><?= __m('manual.ref_pages.register_what') ?></td><td><?= __m('manual.ref_pages.register_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.active_name') ?></td><td><?= __m('manual.ref_pages.active_what') ?></td><td><?= __m('manual.ref_pages.active_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.instant_name') ?></td><td><?= __m('manual.ref_pages.instant_what') ?></td><td><?= __m('manual.ref_pages.instant_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.takeover_name') ?></td><td><?= __m('manual.ref_pages.takeover_what') ?></td><td><?= __m('manual.ref_pages.takeover_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.hold_name') ?></td><td><?= __m('manual.ref_pages.hold_what') ?></td><td><?= __m('manual.ref_pages.hold_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.closeout_name') ?></td><td><?= __m('manual.ref_pages.closeout_what') ?></td><td><?= __m('manual.ref_pages.closeout_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.phone_entries_name') ?></td><td><?= __m('manual.ref_pages.phone_entries_what') ?></td><td><?= __m('manual.ref_pages.phone_entries_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.voidfill_name') ?></td><td><?= __m('manual.ref_pages.voidfill_what') ?></td><td><?= __m('manual.ref_pages.voidfill_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.workorders_name') ?></td><td><?= __m('manual.ref_pages.workorders_what') ?></td><td><?= __m('manual.ref_pages.workorders_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pmcal_name') ?></td><td><?= __m('manual.ref_pages.pmcal_what') ?></td><td><?= __m('manual.ref_pages.pmcal_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pmplan_name') ?></td><td><?= __m('manual.ref_pages.pmplan_what') ?></td><td><?= __m('manual.ref_pages.pmplan_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.wotake_name') ?></td><td><?= __m('manual.ref_pages.wotake_what') ?></td><td><?= __m('manual.ref_pages.wotake_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.boards_name') ?></td><td><?= __m('manual.ref_pages.boards_what') ?></td><td><?= __m('manual.ref_pages.boards_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.board_name') ?></td><td><?= __m('manual.ref_pages.board_what') ?></td><td><?= __m('manual.ref_pages.board_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.boardprint_name') ?></td><td><?= __m('manual.ref_pages.boardprint_what') ?></td><td><?= __m('manual.ref_pages.boardprint_who') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="pg-assets"><?= __m('manual.ref_pages.s_assets') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_pages.equipment_name') ?></td><td><?= __m('manual.ref_pages.equipment_what') ?></td><td><?= __m('manual.ref_pages.equipment_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.tooling_name') ?></td><td><?= __m('manual.ref_pages.tooling_what') ?></td><td><?= __m('manual.ref_pages.tooling_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.lines_name') ?></td><td><?= __m('manual.ref_pages.lines_what') ?></td><td><?= __m('manual.ref_pages.lines_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.map_name') ?></td><td><?= __m('manual.ref_pages.map_what') ?></td><td><?= __m('manual.ref_pages.map_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.inventory_name') ?></td><td><?= __m('manual.ref_pages.inventory_what') ?></td><td><?= __m('manual.ref_pages.inventory_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.parts_name') ?></td><td><?= __m('manual.ref_pages.parts_what') ?></td><td><?= __m('manual.ref_pages.parts_who') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="pg-records"><?= __m('manual.ref_pages.s_records') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_pages.history_name') ?></td><td><?= __m('manual.ref_pages.history_what') ?></td><td><?= __m('manual.ref_pages.history_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.vendors_name') ?></td><td><?= __m('manual.ref_pages.vendors_what') ?></td><td><?= __m('manual.ref_pages.vendors_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.prs_name') ?></td><td><?= __m('manual.ref_pages.prs_what') ?></td><td><?= __m('manual.ref_pages.prs_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.fx_name') ?></td><td><?= __m('manual.ref_pages.fx_what') ?></td><td><?= __m('manual.ref_pages.fx_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pos_name') ?></td><td><?= __m('manual.ref_pages.pos_what') ?></td><td><?= __m('manual.ref_pages.pos_who') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="pg-insights"><?= __m('manual.ref_pages.s_insights') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_pages.master_name') ?></td><td><?= __m('manual.ref_pages.master_what') ?></td><td><?= __m('manual.ref_pages.master_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.users_name') ?></td><td><?= __m('manual.ref_pages.users_what') ?></td><td><?= __m('manual.ref_pages.users_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.analytics_name') ?></td><td><?= __m('manual.ref_pages.analytics_what') ?></td><td><?= __m('manual.ref_pages.analytics_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.reportshub_name') ?></td><td><?= __m('manual.ref_pages.reportshub_what') ?></td><td><?= __m('manual.ref_pages.reportshub_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.diag_name') ?></td><td><?= __m('manual.ref_pages.diag_what') ?></td><td><?= __m('manual.ref_pages.diag_who') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="pg-admin"><?= __m('manual.ref_pages.s_admin') ?></h3>
<p><?= __m('manual.ref_pages.admin_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_pages.adminpanel_name') ?></td><td><?= __m('manual.ref_pages.adminpanel_what') ?></td><td><?= __m('manual.ref_pages.adminpanel_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.settings_name') ?></td><td><?= __m('manual.ref_pages.settings_what') ?></td><td><?= __m('manual.ref_pages.settings_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.notify_name') ?></td><td><?= __m('manual.ref_pages.notify_what') ?></td><td><?= __m('manual.ref_pages.notify_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.checks_name') ?></td><td><?= __m('manual.ref_pages.checks_what') ?></td><td><?= __m('manual.ref_pages.checks_who') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_pages.tiles_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_tile') ?></th><th><?= __m('manual.ref_pages.col_opens') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_assets') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.t_equip_name') ?></td><td><?= __m('manual.ref_pages.t_equip_what') ?></td><td><?= __m('manual.ref_pages.t_equip_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_eqcat_name') ?></td><td><?= __m('manual.ref_pages.t_eqcat_what') ?></td><td><?= __m('manual.ref_pages.t_eqcat_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_tool_name') ?></td><td><?= __m('manual.ref_pages.t_tool_what') ?></td><td><?= __m('manual.ref_pages.t_tool_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_lines_name') ?></td><td><?= __m('manual.ref_pages.t_lines_what') ?></td><td><?= __m('manual.ref_pages.t_lines_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_lineeq_name') ?></td><td><?= __m('manual.ref_pages.t_lineeq_what') ?></td><td><?= __m('manual.ref_pages.t_lineeq_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_maint') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.t_pm_name') ?></td><td><?= __m('manual.ref_pages.t_pm_what') ?></td><td><?= __m('manual.ref_pages.t_pm_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_pmplan_name') ?></td><td><?= __m('manual.ref_pages.t_pmplan_what') ?></td><td><?= __m('manual.ref_pages.t_pmplan_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_adhoc_name') ?></td><td><?= __m('manual.ref_pages.t_adhoc_what') ?></td><td><?= __m('manual.ref_pages.t_adhoc_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_kpi_name') ?></td><td><?= __m('manual.ref_pages.t_kpi_what') ?></td><td><?= __m('manual.ref_pages.t_kpi_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_qr_name') ?></td><td><?= __m('manual.ref_pages.t_qr_what') ?></td><td><?= __m('manual.ref_pages.t_qr_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_wf_name') ?></td><td><?= __m('manual.ref_pages.t_wf_what') ?></td><td><?= __m('manual.ref_pages.t_wf_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_inv') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.t_vendors_name') ?></td><td><?= __m('manual.ref_pages.t_vendors_what') ?></td><td><?= __m('manual.ref_pages.t_vendors_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_depts_name') ?></td><td><?= __m('manual.ref_pages.t_depts_what') ?></td><td><?= __m('manual.ref_pages.t_depts_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_parts_name') ?></td><td><?= __m('manual.ref_pages.t_parts_what') ?></td><td><?= __m('manual.ref_pages.t_parts_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_audit_name') ?></td><td><?= __m('manual.ref_pages.t_audit_what') ?></td><td><?= __m('manual.ref_pages.t_audit_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_checks_name') ?></td><td><?= __m('manual.ref_pages.t_checks_what') ?></td><td><?= __m('manual.ref_pages.t_checks_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_health_name') ?></td><td><?= __m('manual.ref_pages.t_health_what') ?></td><td><?= __m('manual.ref_pages.t_health_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_po_name') ?></td><td><?= __m('manual.ref_pages.t_po_what') ?></td><td><?= __m('manual.ref_pages.t_po_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_fx_name') ?></td><td><?= __m('manual.ref_pages.t_fx_what') ?></td><td><?= __m('manual.ref_pages.t_fx_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_people') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.t_pickers_name') ?></td><td><?= __m('manual.ref_pages.t_pickers_what') ?></td><td><?= __m('manual.ref_pages.t_pickers_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_sched_name') ?></td><td><?= __m('manual.ref_pages.t_sched_what') ?></td><td><?= __m('manual.ref_pages.t_sched_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_sec_name') ?></td><td><?= __m('manual.ref_pages.t_sec_what') ?></td><td><?= __m('manual.ref_pages.t_sec_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_agents_name') ?></td><td><?= __m('manual.ref_pages.t_agents_what') ?></td><td><?= __m('manual.ref_pages.t_agents_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_system') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.t_notify_name') ?></td><td><?= __m('manual.ref_pages.t_notify_what') ?></td><td><?= __m('manual.ref_pages.t_notify_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_sys_name') ?></td><td><?= __m('manual.ref_pages.t_sys_what') ?></td><td><?= __m('manual.ref_pages.t_sys_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.t_backup_name') ?></td><td><?= __m('manual.ref_pages.t_backup_what') ?></td><td><?= __m('manual.ref_pages.t_backup_who') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="pg-ppr"><?= __m('manual.ref_pages.s_ppr') ?></h3>
<p><?= __m('manual.ref_pages.ppr_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_overview') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_overview_name') ?></td><td><?= __m('manual.ref_pages.ppr_overview_what') ?></td><td><?= __m('manual.ref_pages.ppr_overview_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.ppr_g_production') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_live_name') ?></td><td><?= __m('manual.ref_pages.ppr_live_what') ?></td><td><?= __m('manual.ref_pages.ppr_live_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_hour_name') ?></td><td><?= __m('manual.ref_pages.ppr_hour_what') ?></td><td><?= __m('manual.ref_pages.ppr_hour_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_sched_name') ?></td><td><?= __m('manual.ref_pages.ppr_sched_what') ?></td><td><?= __m('manual.ref_pages.ppr_sched_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_block_name') ?></td><td><?= __m('manual.ref_pages.ppr_block_what') ?></td><td><?= __m('manual.ref_pages.ppr_block_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.ppr_g_reports') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_reports_name') ?></td><td><?= __m('manual.ref_pages.ppr_reports_what') ?></td><td><?= __m('manual.ref_pages.ppr_reports_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_archive_name') ?></td><td><?= __m('manual.ref_pages.ppr_archive_what') ?></td><td><?= __m('manual.ref_pages.ppr_archive_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.ppr_g_setup') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_catalog_name') ?></td><td><?= __m('manual.ref_pages.ppr_catalog_what') ?></td><td><?= __m('manual.ref_pages.ppr_config_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_shifts_name') ?></td><td><?= __m('manual.ref_pages.ppr_shifts_what') ?></td><td><?= __m('manual.ref_pages.ppr_config_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_reasons_name') ?></td><td><?= __m('manual.ref_pages.ppr_reasons_what') ?></td><td><?= __m('manual.ref_pages.ppr_config_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_manage') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_admin_name') ?></td><td><?= __m('manual.ref_pages.ppr_admin_what') ?></td><td><?= __m('manual.ref_pages.ppr_admin_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_settings_name') ?></td><td><?= __m('manual.ref_pages.ppr_settings_what') ?></td><td><?= __m('manual.ref_pages.ppr_settings_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_integ_name') ?></td><td><?= __m('manual.ref_pages.ppr_integ_what') ?></td><td><?= __m('manual.ref_pages.ppr_integ_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_data_name') ?></td><td><?= __m('manual.ref_pages.ppr_data_what') ?></td><td><?= __m('manual.ref_pages.ppr_data_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppr_events_name') ?></td><td><?= __m('manual.ref_pages.ppr_events_what') ?></td><td><?= __m('manual.ref_pages.ppr_events_who') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="pg-ppcl"><?= __m('manual.ref_pages.s_ppcl') ?></h3>
<p><?= __m('manual.ref_pages.ppcl_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_overview') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_overview_name') ?></td><td><?= __m('manual.ref_pages.ppcl_overview_what') ?></td><td><?= __m('manual.ref_pages.ppcl_overview_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.ppcl_g_checklists') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_run_name') ?></td><td><?= __m('manual.ref_pages.ppcl_run_what') ?></td><td><?= __m('manual.ref_pages.ppcl_run_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_records_name') ?></td><td><?= __m('manual.ref_pages.ppcl_records_what') ?></td><td><?= __m('manual.ref_pages.ppcl_records_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_appr_name') ?></td><td><?= __m('manual.ref_pages.ppcl_appr_what') ?></td><td><?= __m('manual.ref_pages.ppcl_appr_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.ppcl_g_insight') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_cov_name') ?></td><td><?= __m('manual.ref_pages.ppcl_cov_what') ?></td><td><?= __m('manual.ref_pages.ppcl_cov_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_an_name') ?></td><td><?= __m('manual.ref_pages.ppcl_an_what') ?></td><td><?= __m('manual.ref_pages.ppcl_an_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.ppcl_g_config') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_struct_name') ?></td><td><?= __m('manual.ref_pages.ppcl_struct_what') ?></td><td><?= __m('manual.ref_pages.ppcl_config_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_tmpl_name') ?></td><td><?= __m('manual.ref_pages.ppcl_tmpl_what') ?></td><td><?= __m('manual.ref_pages.ppcl_config_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_lines_name') ?></td><td><?= __m('manual.ref_pages.ppcl_lines_what') ?></td><td><?= __m('manual.ref_pages.ppcl_config_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_manage') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_admin_name') ?></td><td><?= __m('manual.ref_pages.ppcl_admin_what') ?></td><td><?= __m('manual.ref_pages.ppcl_admin_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_settings_name') ?></td><td><?= __m('manual.ref_pages.ppcl_settings_what') ?></td><td><?= __m('manual.ref_pages.ppcl_settings_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_integ_name') ?></td><td><?= __m('manual.ref_pages.ppcl_integ_what') ?></td><td><?= __m('manual.ref_pages.ppcl_integ_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_data_name') ?></td><td><?= __m('manual.ref_pages.ppcl_data_what') ?></td><td><?= __m('manual.ref_pages.ppcl_data_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.ppcl_events_name') ?></td><td><?= __m('manual.ref_pages.ppcl_events_what') ?></td><td><?= __m('manual.ref_pages.ppcl_events_who') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="pg-pcm"><?= __m('manual.ref_pages.s_pcm') ?></h3>
<p><?= __m('manual.ref_pages.pcm_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_pages.col_page') ?></th><th><?= __m('manual.ref_pages.col_what') ?></th><th><?= __m('manual.ref_pages.col_who') ?></th></tr></thead>
    <tbody>
        <tr><th colspan="3"><?= __m('manual.ref_pages.g_overview') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_overview_name') ?></td><td><?= __m('manual.ref_pages.pcm_overview_what') ?></td><td><?= __m('manual.ref_pages.pcm_overview_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_record_name') ?></td><td><?= __m('manual.ref_pages.pcm_record_what') ?></td><td><?= __m('manual.ref_pages.pcm_record_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.pcm_g_people') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_people_name') ?></td><td><?= __m('manual.ref_pages.pcm_people_what') ?></td><td><?= __m('manual.ref_pages.pcm_people_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_roles_name') ?></td><td><?= __m('manual.ref_pages.pcm_roles_what') ?></td><td><?= __m('manual.ref_pages.pcm_roles_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_pto_name') ?></td><td><?= __m('manual.ref_pages.pcm_pto_what') ?></td><td><?= __m('manual.ref_pages.pcm_pto_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_sec_name') ?></td><td><?= __m('manual.ref_pages.pcm_sec_what') ?></td><td><?= __m('manual.ref_pages.pcm_sec_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_agents_name') ?></td><td><?= __m('manual.ref_pages.pcm_agents_what') ?></td><td><?= __m('manual.ref_pages.pcm_agents_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.pcm_g_competence') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_matrix_name') ?></td><td><?= __m('manual.ref_pages.pcm_matrix_what') ?></td><td><?= __m('manual.ref_pages.pcm_matrix_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_skills_name') ?></td><td><?= __m('manual.ref_pages.pcm_skills_what') ?></td><td><?= __m('manual.ref_pages.pcm_skills_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_cov_name') ?></td><td><?= __m('manual.ref_pages.pcm_cov_what') ?></td><td><?= __m('manual.ref_pages.pcm_cov_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_gate_name') ?></td><td><?= __m('manual.ref_pages.pcm_gate_what') ?></td><td><?= __m('manual.ref_pages.pcm_gate_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_ladder_name') ?></td><td><?= __m('manual.ref_pages.pcm_ladder_what') ?></td><td><?= __m('manual.ref_pages.pcm_ladder_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.pcm_g_certs') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_creds_name') ?></td><td><?= __m('manual.ref_pages.pcm_creds_what') ?></td><td><?= __m('manual.ref_pages.pcm_creds_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_types_name') ?></td><td><?= __m('manual.ref_pages.pcm_types_what') ?></td><td><?= __m('manual.ref_pages.pcm_types_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_appr_name') ?></td><td><?= __m('manual.ref_pages.pcm_appr_what') ?></td><td><?= __m('manual.ref_pages.pcm_appr_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.pcm_g_training') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_mytr_name') ?></td><td><?= __m('manual.ref_pages.pcm_mytr_what') ?></td><td><?= __m('manual.ref_pages.pcm_mytr_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_docs_name') ?></td><td><?= __m('manual.ref_pages.pcm_docs_what') ?></td><td><?= __m('manual.ref_pages.pcm_docs_who') ?></td></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_signed_name') ?></td><td><?= __m('manual.ref_pages.pcm_signed_what') ?></td><td><?= __m('manual.ref_pages.pcm_signed_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.pcm_g_resp') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_raci_name') ?></td><td><?= __m('manual.ref_pages.pcm_raci_what') ?></td><td><?= __m('manual.ref_pages.pcm_raci_who') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_pages.pcm_g_settings') ?></th></tr>
        <tr><td><?= __m('manual.ref_pages.pcm_admin_name') ?></td><td><?= __m('manual.ref_pages.pcm_admin_what') ?></td><td><?= __m('manual.ref_pages.pcm_admin_who') ?></td></tr>
    </tbody>
</table>
</div>
