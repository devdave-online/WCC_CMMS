<?php
/* Part 3 - States. The words: lang/manual/<locale>.json, manual.ref_states.* */
?>
<p><?= __m('manual.ref_states.lead') ?></p>

<h3 id="st-tickets"><?= __m('manual.ref_states.s_tickets') ?></h3>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_states.tk_col_status') ?></th><th><?= __m('manual.ref_states.tk_col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_states.tk_open') ?></td><td><?= __m('manual.ref_states.tk_open_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.tk_esc') ?></td><td><?= __m('manual.ref_states.tk_esc_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.tk_pend') ?></td><td><?= __m('manual.ref_states.tk_pend_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.tk_hold') ?></td><td><?= __m('manual.ref_states.tk_hold_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.tk_closed') ?></td><td><?= __m('manual.ref_states.tk_closed_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.tk_void') ?></td><td><?= __m('manual.ref_states.tk_void_m') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_states.tk_lists') ?></p>
<p><?= __m('manual.ref_states.tk_marks') ?></p>

<h3 id="st-moves"><?= __m('manual.ref_states.s_moves') ?></h3>
<p><?= __m('manual.ref_states.mv_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_states.mv_col_step') ?></th><th><?= __m('manual.ref_states.mv_col_from') ?></th><th><?= __m('manual.ref_states.mv_col_to') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_states.mv_report') ?></td><td><?= __m('manual.ref_states.mv_report_from') ?></td><td><?= __m('manual.ref_states.mv_report_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_finish') ?></td><td><?= __m('manual.ref_states.mv_finish_from') ?></td><td><?= __m('manual.ref_states.mv_finish_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_escalate') ?></td><td><?= __m('manual.ref_states.mv_escalate_from') ?></td><td><?= __m('manual.ref_states.mv_escalate_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_hold') ?></td><td><?= __m('manual.ref_states.mv_hold_from') ?></td><td><?= __m('manual.ref_states.mv_hold_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_reason') ?></td><td><?= __m('manual.ref_states.mv_reason_from') ?></td><td><?= __m('manual.ref_states.mv_reason_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_resume') ?></td><td><?= __m('manual.ref_states.mv_resume_from') ?></td><td><?= __m('manual.ref_states.mv_resume_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_signoff') ?></td><td><?= __m('manual.ref_states.mv_signoff_from') ?></td><td><?= __m('manual.ref_states.mv_signoff_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_quick') ?></td><td><?= __m('manual.ref_states.mv_quick_from') ?></td><td><?= __m('manual.ref_states.mv_quick_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_onepass') ?></td><td><?= __m('manual.ref_states.mv_onepass_from') ?></td><td><?= __m('manual.ref_states.mv_onepass_to') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.mv_void') ?></td><td><?= __m('manual.ref_states.mv_void_from') ?></td><td><?= __m('manual.ref_states.mv_void_to') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_states.mv_signoff_also') ?></p>
<p><?= __m('manual.ref_states.mv_void_rules') ?></p>

<h3 id="st-modes"><?= __m('manual.ref_states.s_modes') ?></h3>
<p><?= __m('manual.ref_states.md_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_states.md_col_mode') ?></th><th><?= __m('manual.ref_states.md_col_how') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_states.md_1') ?></td><td><?= __m('manual.ref_states.md_1_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.md_2') ?></td><td><?= __m('manual.ref_states.md_2_how') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.md_3') ?></td><td><?= __m('manual.ref_states.md_3_how') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_states.md_switch') ?></p>

<h3 id="st-late"><?= __m('manual.ref_states.s_late') ?></h3>
<p><?= __m('manual.ref_states.lt_lead') ?></p>
<ul>
    <li><?= __m('manual.ref_states.lt_1') ?></li>
    <li><?= __m('manual.ref_states.lt_2') ?></li>
    <li><?= __m('manual.ref_states.lt_3') ?></li>
    <li><?= __m('manual.ref_states.lt_4') ?></li>
</ul>

<h3 id="st-wo"><?= __m('manual.ref_states.s_wo') ?></h3>
<p><?= __m('manual.ref_states.wo_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_states.wo_col_status') ?></th><th><?= __m('manual.ref_states.wo_col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_states.wo_sched') ?></td><td><?= __m('manual.ref_states.wo_sched_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.wo_prog') ?></td><td><?= __m('manual.ref_states.wo_prog_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.wo_done') ?></td><td><?= __m('manual.ref_states.wo_done_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.wo_missed') ?></td><td><?= __m('manual.ref_states.wo_missed_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.wo_cancel') ?></td><td><?= __m('manual.ref_states.wo_cancel_m') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_states.wo_final') ?></p>
<p><?= __m('manual.ref_states.wo_rules') ?></p>
<p><?= __m('manual.ref_states.wo_overdue') ?></p>
<p><?= __m('manual.ref_states.wo_cal') ?></p>
<p><?= __m('manual.ref_states.wo_pm') ?></p>
<p><?= __m('manual.ref_states.wo_covered') ?></p>
<p><?= __m('manual.ref_states.wo_plan') ?></p>

<h3 id="st-po"><?= __m('manual.ref_states.s_po') ?></h3>
<p><?= __m('manual.ref_states.po_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_states.po_col_status') ?></th><th><?= __m('manual.ref_states.po_col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_states.po_pending') ?></td><td><?= __m('manual.ref_states.po_pending_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.po_issued') ?></td><td><?= __m('manual.ref_states.po_issued_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.po_shipped') ?></td><td><?= __m('manual.ref_states.po_shipped_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.po_transit') ?></td><td><?= __m('manual.ref_states.po_transit_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.po_partial') ?></td><td><?= __m('manual.ref_states.po_partial_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.po_full') ?></td><td><?= __m('manual.ref_states.po_full_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.po_closed') ?></td><td><?= __m('manual.ref_states.po_closed_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.po_cancel') ?></td><td><?= __m('manual.ref_states.po_cancel_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.po_draft') ?></td><td><?= __m('manual.ref_states.po_draft_m') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_states.po_who') ?></p>
<p><?= __m('manual.ref_states.po_rate') ?></p>

<h3 id="st-ppr"><?= __m('manual.ref_states.s_ppr') ?></h3>
<p><?= __m('manual.ref_states.pp_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_states.pp_col_status') ?></th><th><?= __m('manual.ref_states.pp_col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_states.pp_open') ?></td><td><?= __m('manual.ref_states.pp_open_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.pp_closed') ?></td><td><?= __m('manual.ref_states.pp_closed_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.pp_exc') ?></td><td><?= __m('manual.ref_states.pp_exc_m') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_states.pp_hours') ?></p>
<p><?= __m('manual.ref_states.pp_void') ?></p>

<h3 id="st-ppcl"><?= __m('manual.ref_states.s_ppcl') ?></h3>
<p><?= __m('manual.ref_states.pc_lead') ?></p>
<p><?= __m('manual.ref_states.pc_oos') ?></p>
<p><?= __m('manual.ref_states.pc_register') ?></p>
<p><?= __m('manual.ref_states.pc_void') ?></p>
<p><?= __m('manual.ref_states.pc_approvals') ?></p>

<h3 id="st-pcm"><?= __m('manual.ref_states.s_pcm') ?></h3>
<p><?= __m('manual.ref_states.cr_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_states.cr_col_status') ?></th><th><?= __m('manual.ref_states.cr_col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_states.cr_wait') ?></td><td><?= __m('manual.ref_states.cr_wait_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.cr_valid') ?></td><td><?= __m('manual.ref_states.cr_valid_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.cr_soon') ?></td><td><?= __m('manual.ref_states.cr_soon_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.cr_expired') ?></td><td><?= __m('manual.ref_states.cr_expired_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.cr_rej') ?></td><td><?= __m('manual.ref_states.cr_rej_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.cr_rev') ?></td><td><?= __m('manual.ref_states.cr_rev_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.cr_sup') ?></td><td><?= __m('manual.ref_states.cr_sup_m') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __m('manual.ref_states.cr_counts') ?></p>
<p><?= __m('manual.ref_states.doc_lead') ?></p>
<div class="table-scroll">
<table>
    <thead><tr><th><?= __m('manual.ref_states.doc_col_status') ?></th><th><?= __m('manual.ref_states.doc_col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><?= __m('manual.ref_states.doc_draft') ?></td><td><?= __m('manual.ref_states.doc_draft_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.doc_review') ?></td><td><?= __m('manual.ref_states.doc_review_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.doc_approved') ?></td><td><?= __m('manual.ref_states.doc_approved_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.doc_super') ?></td><td><?= __m('manual.ref_states.doc_super_m') ?></td></tr>
        <tr><td><?= __m('manual.ref_states.doc_withdrawn') ?></td><td><?= __m('manual.ref_states.doc_withdrawn_m') ?></td></tr>
    </tbody>
</table>
</div>
