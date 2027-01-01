<?php
/* Part 3 - KPIs. The words: lang/manual/<locale>.json, manual.ref_kpi.*. Every number in the examples was checked
   against the KPI engine (inc/kpi.php) with the plant calendar; the sources are listed in the drafting notes. */
?>
<p><?= __m('manual.ref_kpi.lead') ?></p>

<h3 id="kpi-scope"><?= __m('manual.ref_kpi.s_scope') ?></h3>
<p><?= __m('manual.ref_kpi.scope_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_kpi.scope_closed') ?></li>
    <li><?= __m('manual.ref_kpi.scope_date') ?></li>
</ul>
<p><?= __m('manual.ref_kpi.scope_entries') ?></p>
<p><?= __m('manual.ref_kpi.scope_unusable') ?></p>

<h3 id="kpi-calendar"><?= __m('manual.ref_kpi.s_calendar') ?></h3>
<p><?= __m('manual.ref_kpi.cal_lead') ?></p>
<p><?= __m('manual.ref_kpi.cal_fixed') ?></p>
<p><?= __m('manual.ref_kpi.cal_ex_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_kpi.cal_ex_1') ?></li>
    <li><?= __m('manual.ref_kpi.cal_ex_2') ?></li>
    <li><?= __m('manual.ref_kpi.cal_ex_3') ?></li>
</ul>
<p><?= __m('manual.ref_kpi.cal_sched') ?></p>

<h3 id="kpi-times"><?= __m('manual.ref_kpi.s_times') ?></h3>
<p><?= __m('manual.ref_kpi.times_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_kpi.times_col_figure') ?></th><th><?= __m('manual.ref_kpi.times_col_means') ?></th><th><?= __m('manual.ref_kpi.times_col_how') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_kpi.mtta_name') ?></td><td><?= __m('manual.ref_kpi.mtta_means') ?></td><td><?= __m('manual.ref_kpi.mtta_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.mttr_name') ?></td><td><?= __m('manual.ref_kpi.mttr_means') ?></td><td><?= __m('manual.ref_kpi.mttr_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.mdt_name') ?></td><td><?= __m('manual.ref_kpi.mdt_means') ?></td><td><?= __m('manual.ref_kpi.mdt_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.active_name') ?></td><td><?= __m('manual.ref_kpi.active_means') ?></td><td><?= __m('manual.ref_kpi.active_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.ghost_name') ?></td><td><?= __m('manual.ref_kpi.ghost_means') ?></td><td><?= __m('manual.ref_kpi.ghost_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.hold_name') ?></td><td><?= __m('manual.ref_kpi.hold_means') ?></td><td><?= __m('manual.ref_kpi.hold_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.holdpre_name') ?></td><td><?= __m('manual.ref_kpi.holdpre_means') ?></td><td><?= __m('manual.ref_kpi.holdpre_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.labour_name') ?></td><td><?= __m('manual.ref_kpi.labour_means') ?></td><td><?= __m('manual.ref_kpi.labour_how') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_kpi.times_ex_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_kpi.ex_1') ?></li>
    <li><?= __m('manual.ref_kpi.ex_2') ?></li>
    <li><?= __m('manual.ref_kpi.ex_3') ?></li>
    <li><?= __m('manual.ref_kpi.ex_4') ?></li>
    <li><?= __m('manual.ref_kpi.ex_5') ?></li>
    <li><?= __m('manual.ref_kpi.ex_6') ?></li>
</ul>

<h3 id="kpi-averages"><?= __m('manual.ref_kpi.s_averages') ?></h3>
<p><?= __m('manual.ref_kpi.avg_lead') ?></p>
<p><?= __m('manual.ref_kpi.avg_out_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_kpi.avg_out_1') ?></li>
    <li><?= __m('manual.ref_kpi.avg_out_2') ?></li>
</ul>
<p><?= __m('manual.ref_kpi.avg_still') ?></p>
<p><?= __m('manual.ref_kpi.avg_population') ?></p>
<p><?= __m('manual.ref_kpi.avg_timed') ?></p>

<h3 id="kpi-reliability"><?= __m('manual.ref_kpi.s_reliability') ?></h3>
<p><?= __m('manual.ref_kpi.rel_down') ?></p>
<p><?= __m('manual.ref_kpi.rel_every') ?></p>
<p><?= __m('manual.ref_kpi.rel_hold_close') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_kpi.rel_col_figure') ?></th><th><?= __m('manual.ref_kpi.rel_col_how') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_kpi.rel_sched_name') ?></td><td><?= __m('manual.ref_kpi.rel_sched_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.rel_up_name') ?></td><td><?= __m('manual.ref_kpi.rel_up_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.rel_avail_name') ?></td><td><?= __m('manual.ref_kpi.rel_avail_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.rel_availf_name') ?></td><td><?= __m('manual.ref_kpi.rel_availf_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.rel_mtbf_name') ?></td><td><?= __m('manual.ref_kpi.rel_mtbf_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_kpi.rel_pmtbf_name') ?></td><td><?= __m('manual.ref_kpi.rel_pmtbf_how') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_kpi.rel_fleet') ?></p>
<p><?= __m('manual.ref_kpi.rel_long') ?></p>
<p><?= __m('manual.ref_kpi.rel_example') ?></p>
<p><?= __m('manual.ref_kpi.rel_example_offline') ?></p>

<h3 id="kpi-classes"><?= __m('manual.ref_kpi.s_classes') ?></h3>
<p><?= __m('manual.ref_kpi.cls_types') ?></p>
<p><?= __m('manual.ref_kpi.cls_fail') ?></p>
<p><?= __m('manual.ref_kpi.cls_other') ?></p>
<p><?= __m('manual.ref_kpi.cls_special') ?></p>
<p><?= __m('manual.ref_kpi.cls_fixed') ?></p>

<h3 id="kpi-special"><?= __m('manual.ref_kpi.s_special') ?></h3>
<h4><?= __m('manual.ref_kpi.sp_quick_h') ?></h4>
<p><?= __m('manual.ref_kpi.sp_quick') ?></p>
<p><?= __m('manual.ref_kpi.sp_quick_ex') ?></p>
<h4><?= __m('manual.ref_kpi.sp_back_h') ?></h4>
<p><?= __m('manual.ref_kpi.sp_back') ?></p>
<p><?= __m('manual.ref_kpi.sp_back_count') ?></p>
<p><?= __m('manual.ref_kpi.sp_back_limit') ?></p>
<h4><?= __m('manual.ref_kpi.sp_late_h') ?></h4>
<p><?= __m('manual.ref_kpi.sp_late_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_kpi.sp_late_1') ?></li>
    <li><?= __m('manual.ref_kpi.sp_late_2') ?></li>
    <li><?= __m('manual.ref_kpi.sp_late_3') ?></li>
</ul>
<p><?= __m('manual.ref_kpi.sp_late_ex') ?></p>

<h3 id="kpi-screens"><?= __m('manual.ref_kpi.s_screens') ?></h3>
<h4><?= __m('manual.ref_kpi.scr_analytics_h') ?></h4>
<p><?= __m('manual.ref_kpi.scr_analytics_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_kpi.scr_events') ?></li>
    <li><?= __m('manual.ref_kpi.scr_mdt') ?></li>
    <li><?= __m('manual.ref_kpi.scr_mtbf') ?></li>
    <li><?= __m('manual.ref_kpi.scr_avail') ?></li>
    <li><?= __m('manual.ref_kpi.scr_ghost') ?></li>
    <li><?= __m('manual.ref_kpi.scr_explorer') ?></li>
    <li><?= __m('manual.ref_kpi.scr_trend') ?></li>
    <li><?= __m('manual.ref_kpi.scr_asset') ?></li>
    <li><?= __m('manual.ref_kpi.scr_fault') ?></li>
    <li><?= __m('manual.ref_kpi.scr_workload') ?></li>
    <li><?= __m('manual.ref_kpi.scr_exports') ?></li>
</ul>
<p><?= __m('manual.ref_kpi.scr_targets') ?></p>
<h4><?= __m('manual.ref_kpi.scr_floor_h') ?></h4>
<p><?= __m('manual.ref_kpi.scr_health') ?></p>
<p><?= __m('manual.ref_kpi.scr_pmcal') ?></p>
<p><?= __m('manual.ref_kpi.scr_active') ?></p>
<h4><?= __m('manual.ref_kpi.scr_reports_h') ?></h4>
<p><?= __m('manual.ref_kpi.scr_monthly') ?></p>
<p><?= __m('manual.ref_kpi.scr_fault_why') ?></p>
<p><?= __m('manual.ref_kpi.scr_diag') ?></p>
<p><?= __m('manual.ref_kpi.scr_oee') ?></p>
