<?php
/* Part 3 - Reference: Permissions (DR-03). The permission catalog in the groups of Roles & permissions: what each one
   allows and which built-in roles hold it on a new installation (seed.sql role presets as rbac.php resolves them).
   The words: lang/manual/<locale>.json, manual.ref_perms.* */
?>
<p><?= __m('manual.ref_perms.lead') ?></p>

<h3 id="perm-how"><?= __m('manual.ref_perms.s_how') ?></h3>
<ul>
    <li><?= __m('manual.ref_perms.how_role') ?></li>
    <li><?= __m('manual.ref_perms.how_change') ?></li>
    <li><?= __m('manual.ref_perms.how_page') ?></li>
    <li><?= __m('manual.ref_perms.how_rules') ?></li>
    <li><?= __m('manual.ref_perms.how_keys') ?></li>
</ul>

<h3 id="perm-roles"><?= __m('manual.ref_perms.s_roles') ?></h3>
<p><?= __m('manual.ref_perms.roles_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_perms.role_op') ?></li>
    <li><?= __m('manual.ref_perms.role_tech') ?></li>
    <li><?= __m('manual.ref_perms.role_sup') ?></li>
    <li><?= __m('manual.ref_perms.role_admin') ?></li>
    <li><?= __m('manual.ref_perms.role_sk') ?></li>
    <li><?= __m('manual.ref_perms.role_eng') ?></li>
    <li><?= __m('manual.ref_perms.role_custom') ?></li>
    <li><?= __m('manual.ref_perms.role_agent') ?></li>
</ul>

<h3 id="perm-tickets"><?= __m('manual.ref_perms.s_tickets') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><th colspan="3"><?= __m('manual.ref_perms.g_tickets') ?></th></tr>
        <tr><td><?= __m('manual.ref_perms.view_tickets') ?></td><td><?= __m('manual.ref_perms.view_tickets_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.create_tickets') ?></td><td><?= __m('manual.ref_perms.create_tickets_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.takeover_tickets') ?></td><td><?= __m('manual.ref_perms.takeover_tickets_does') ?></td><td><?= __m('manual.ref_perms.r_tae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.hold_tickets') ?></td><td><?= __m('manual.ref_perms.hold_tickets_does') ?></td><td><?= __m('manual.ref_perms.r_tsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.closeout_tickets') ?></td><td><?= __m('manual.ref_perms.closeout_tickets_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.void_tickets') ?></td><td><?= __m('manual.ref_perms.void_tickets_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.view_history') ?></td><td><?= __m('manual.ref_perms.view_history_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><th colspan="3"><?= __m('manual.ref_perms.g_reports') ?></th></tr>
        <tr><td><?= __m('manual.ref_perms.view_statistics') ?></td><td><?= __m('manual.ref_perms.view_statistics_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="perm-assets"><?= __m('manual.ref_perms.s_assets') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_perms.view_equipment') ?></td><td><?= __m('manual.ref_perms.view_equipment_does') ?></td><td><?= __m('manual.ref_perms.r_all') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_equipment') ?></td><td><?= __m('manual.ref_perms.manage_equipment_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_equipment_categories') ?></td><td><?= __m('manual.ref_perms.manage_equipment_categories_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.view_toolings') ?></td><td><?= __m('manual.ref_perms.view_toolings_does') ?></td><td><?= __m('manual.ref_perms.r_all') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_toolings') ?></td><td><?= __m('manual.ref_perms.manage_toolings_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.view_production_lines') ?></td><td><?= __m('manual.ref_perms.view_production_lines_does') ?></td><td><?= __m('manual.ref_perms.r_all') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_production_lines') ?></td><td><?= __m('manual.ref_perms.manage_production_lines_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.view_inventory') ?></td><td><?= __m('manual.ref_perms.view_inventory_does') ?></td><td><?= __m('manual.ref_perms.r_tsake') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_inventory') ?></td><td><?= __m('manual.ref_perms.manage_inventory_does') ?></td><td><?= __m('manual.ref_perms.r_ak') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_inventory_checks') ?></td><td><?= __m('manual.ref_perms.manage_inventory_checks_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.tick_equipment_checks') ?></td><td><?= __m('manual.ref_perms.tick_equipment_checks_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.count_stock_checks') ?></td><td><?= __m('manual.ref_perms.count_stock_checks_does') ?></td><td><?= __m('manual.ref_perms.r_ak') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.approve_stock_counts') ?></td><td><?= __m('manual.ref_perms.approve_stock_counts_does') ?></td><td><?= __m('manual.ref_perms.r_ak') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="perm-procure"><?= __m('manual.ref_perms.s_procure') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_perms.view_vendors') ?></td><td><?= __m('manual.ref_perms.view_vendors_does') ?></td><td><?= __m('manual.ref_perms.r_ak') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_vendors') ?></td><td><?= __m('manual.ref_perms.manage_vendors_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.view_purchase_requests') ?></td><td><?= __m('manual.ref_perms.view_purchase_requests_does') ?></td><td><?= __m('manual.ref_perms.r_take') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.create_purchase_requests') ?></td><td><?= __m('manual.ref_perms.create_purchase_requests_does') ?></td><td><?= __m('manual.ref_perms.r_take') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.approve_purchase_orders') ?></td><td><?= __m('manual.ref_perms.approve_purchase_orders_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.fulfill_purchase_orders') ?></td><td><?= __m('manual.ref_perms.fulfill_purchase_orders_does') ?></td><td><?= __m('manual.ref_perms.r_ak') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_currencies') ?></td><td><?= __m('manual.ref_perms.manage_currencies_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="perm-maint"><?= __m('manual.ref_perms.s_maint') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_perms.view_work_orders') ?></td><td><?= __m('manual.ref_perms.view_work_orders_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_work_orders') ?></td><td><?= __m('manual.ref_perms.manage_work_orders_does') ?></td><td><?= __m('manual.ref_perms.r_tae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.supervise_work_orders') ?></td><td><?= __m('manual.ref_perms.supervise_work_orders_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_pm') ?></td><td><?= __m('manual.ref_perms.manage_pm_does') ?></td><td><?= __m('manual.ref_perms.r_ae') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="perm-admin"><?= __m('manual.ref_perms.s_admin') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_perms.manage_users') ?></td><td><?= __m('manual.ref_perms.manage_users_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_settings') ?></td><td><?= __m('manual.ref_perms.manage_settings_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_notifications') ?></td><td><?= __m('manual.ref_perms.manage_notifications_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_api_keys') ?></td><td><?= __m('manual.ref_perms.manage_api_keys_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.reset_passwords') ?></td><td><?= __m('manual.ref_perms.reset_passwords_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.delete_users') ?></td><td><?= __m('manual.ref_perms.delete_users_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.manage_pto') ?></td><td><?= __m('manual.ref_perms.manage_pto_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.personal_session_timeout') ?></td><td><?= __m('manual.ref_perms.personal_session_timeout_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.batch_sensitive_fields') ?></td><td><?= __m('manual.ref_perms.batch_sensitive_fields_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="perm-boards"><?= __m('manual.ref_perms.s_boards') ?></h3>
<p><?= __m('manual.ref_perms.boards_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_perms.boards_view') ?></td><td><?= __m('manual.ref_perms.boards_view_does') ?></td><td><?= __m('manual.ref_perms.r_all') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.boards_create') ?></td><td><?= __m('manual.ref_perms.boards_create_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.boards_admin') ?></td><td><?= __m('manual.ref_perms.boards_admin_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="perm-ppr"><?= __m('manual.ref_perms.s_ppr') ?></h3>
<p><?= __m('manual.ref_perms.ppr_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_perms.ppr_view') ?></td><td><?= __m('manual.ref_perms.ppr_view_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_execute') ?></td><td><?= __m('manual.ref_perms.ppr_execute_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_supervise') ?></td><td><?= __m('manual.ref_perms.ppr_supervise_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_blocks_others') ?></td><td><?= __m('manual.ref_perms.ppr_blocks_others_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_reports') ?></td><td><?= __m('manual.ref_perms.ppr_reports_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_config_view') ?></td><td><?= __m('manual.ref_perms.ppr_config_view_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_config_edit') ?></td><td><?= __m('manual.ref_perms.ppr_config_edit_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_audit_view') ?></td><td><?= __m('manual.ref_perms.ppr_audit_view_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_settings') ?></td><td><?= __m('manual.ref_perms.ppr_settings_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_planning') ?></td><td><?= __m('manual.ref_perms.ppr_planning_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_integrations') ?></td><td><?= __m('manual.ref_perms.ppr_integrations_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_data') ?></td><td><?= __m('manual.ref_perms.ppr_data_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppr_manage') ?></td><td><?= __m('manual.ref_perms.ppr_manage_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="perm-ppcl"><?= __m('manual.ref_perms.s_ppcl') ?></h3>
<p><?= __m('manual.ref_perms.ppcl_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_perms.ppcl_view') ?></td><td><?= __m('manual.ref_perms.ppcl_view_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_execute') ?></td><td><?= __m('manual.ref_perms.ppcl_execute_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_records_view') ?></td><td><?= __m('manual.ref_perms.ppcl_records_view_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_records_print') ?></td><td><?= __m('manual.ref_perms.ppcl_records_print_does') ?></td><td><?= __m('manual.ref_perms.r_otsae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_records_void') ?></td><td><?= __m('manual.ref_perms.ppcl_records_void_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_coverage_view') ?></td><td><?= __m('manual.ref_perms.ppcl_coverage_view_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_config_view') ?></td><td><?= __m('manual.ref_perms.ppcl_config_view_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_config_edit') ?></td><td><?= __m('manual.ref_perms.ppcl_config_edit_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_config_delete') ?></td><td><?= __m('manual.ref_perms.ppcl_config_delete_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_settings') ?></td><td><?= __m('manual.ref_perms.ppcl_settings_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_audit_view') ?></td><td><?= __m('manual.ref_perms.ppcl_audit_view_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_override_approve') ?></td><td><?= __m('manual.ref_perms.ppcl_override_approve_does') ?></td><td><?= __m('manual.ref_perms.r_ae') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_integrations') ?></td><td><?= __m('manual.ref_perms.ppcl_integrations_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_data') ?></td><td><?= __m('manual.ref_perms.ppcl_data_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.ppcl_manage') ?></td><td><?= __m('manual.ref_perms.ppcl_manage_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
    </tbody>
</table>
</div>

<h3 id="perm-pcm"><?= __m('manual.ref_perms.s_pcm') ?></h3>
<p><?= __m('manual.ref_perms.pcm_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_perms.col_perm') ?></th><th><?= __m('manual.ref_perms.col_allows') ?></th><th><?= __m('manual.ref_perms.col_roles') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_perms.pcm_view') ?></td><td><?= __m('manual.ref_perms.pcm_view_does') ?></td><td><?= __m('manual.ref_perms.r_all') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_people_view') ?></td><td><?= __m('manual.ref_perms.pcm_people_view_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_skills_assess') ?></td><td><?= __m('manual.ref_perms.pcm_skills_assess_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_skills_manage') ?></td><td><?= __m('manual.ref_perms.pcm_skills_manage_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_certs_approve') ?></td><td><?= __m('manual.ref_perms.pcm_certs_approve_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_certs_manage') ?></td><td><?= __m('manual.ref_perms.pcm_certs_manage_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_docs_author') ?></td><td><?= __m('manual.ref_perms.pcm_docs_author_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_docs_approve') ?></td><td><?= __m('manual.ref_perms.pcm_docs_approve_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_resp_manage') ?></td><td><?= __m('manual.ref_perms.pcm_resp_manage_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_gate_override') ?></td><td><?= __m('manual.ref_perms.pcm_gate_override_does') ?></td><td><?= __m('manual.ref_perms.r_sa') ?></td></tr>
        <tr><td><?= __m('manual.ref_perms.pcm_manage') ?></td><td><?= __m('manual.ref_perms.pcm_manage_does') ?></td><td><?= __m('manual.ref_perms.r_a') ?></td></tr>
    </tbody>
</table>
</div>
