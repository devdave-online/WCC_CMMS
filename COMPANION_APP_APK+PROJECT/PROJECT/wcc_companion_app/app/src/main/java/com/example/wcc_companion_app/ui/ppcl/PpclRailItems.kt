package com.example.wcc_companion_app.ui.ppcl

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.ppcl.PpclRegister
import com.example.wcc_companion_app.data.ppcl.PpclRequest
import com.example.wcc_companion_app.data.ppcl.PpclRun
import com.example.wcc_companion_app.data.ppcl.PpclStore
import com.example.wcc_companion_app.ui.modules.ModuleGlyph
import com.example.wcc_companion_app.ui.modules.ModuleRailItem
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.ppr.fmt

/**
 * CA-22: the two PPCL entry menus. Checklists: the start card (ppcl.execute) and this phone's drafts with where each
 * stands. Approvals: an engineer's queue (web X-10 view=queue) and the operator's own requests (view=mine).
 * Pure - built from what the repository already holds; the status codes stay English, the words are the app's.
 */
internal object PpclRailItems {
    const val START = "ppcl-start"
    const val DRAFT = "ppcl-draft-"
    const val QUEUE = "ppcl-q-"
    const val MINE = "ppcl-mine-"

    private fun s(id: Int, vararg a: Any): String = ModuleText.s(id, *a)

    /** [refused]: record id -> the server's reason, for checklists the server did not accept (CA-67). */
    fun checklists(store: PpclStore?, drafts: List<PpclRun>, queued: Set<String>, mine: List<PpclRequest>, canStart: Boolean,
                   refused: Map<String, String?> = emptyMap()): List<ModuleRailItem> {
        val out = mutableListOf<ModuleRailItem>()
        if (canStart) out += ModuleRailItem.Entry(key = START, glyph = ModuleGlyph.RECORD, title = s(R.string.mod_pc_start_title), subtitle = s(R.string.mod_pc_start_card))
        // the newest first: the one just started or touched is the one the person is after
        drafts.sortedByDescending { it.startedAt }.forEach { run ->
            out += draft(store, run, run.id in queued, mine, refused = run.id in refused, why = refused[run.id])
        }
        if (out.isEmpty()) out += ModuleRailItem.Notice(key = "ppcl-run-none", glyph = ModuleGlyph.INFO, title = s(R.string.mod_cat_ppcl_run), message = s(R.string.mod_pc_no_execute))
        return out
    }

    internal fun draft(store: PpclStore?, run: PpclRun, queued: Boolean, mine: List<PpclRequest>,
                       refused: Boolean = false, why: String? = null): ModuleRailItem.Entry {
        val config = store?.configs?.firstOrNull { it.id == run.configId }
        val line = store?.lines?.firstOrNull { it.id == run.lineId }
        val total = config?.sets?.sumOf { it.params.size } ?: 0
        // a sampled value counts once every sample is in (one of three is not "filled")
        val filled = config?.sets?.sumOf { s ->
            s.params.count { p ->
                val r = run.reading(s.id, p.id)
                if (p.sampleCount > 1) (0 until p.sampleCount).all { r.samples.getOrNull(it).orEmpty().isNotBlank() }
                else r.value.isNotBlank() || r.checked
            }
        } ?: 0
        val oos = config?.let { c -> PpclRegister.judged(c, run).values.sumOf { ps -> ps.values.count { it.needsApproval } } } ?: 0
        val waiting = mine.count { it.status == "pending" && it.processId == run.configId && it.lineId == run.lineId }
        return ModuleRailItem.Entry(
            key = DRAFT + run.id,
            glyph = ModuleGlyph.RECORD,
            title = config?.name ?: run.configId,
            subtitle = line?.label ?: run.lineId,
            lines = listOfNotNull(
                s(R.string.mod_pc_started, run.startedAt.toString().replace('T', ' ').take(16)),
                // CA-67: the server did not accept it - say so on the card, with its reason, and how to go on
                if (refused && !queued) s(R.string.mod_pc_refused_line) else null,
                if (refused && !queued) why?.takeIf { it.isNotBlank() } else null,
                if (queued) s(R.string.mod_pc_queued_line) else if (total > 0) s(R.string.mod_pc_draft_progress, filled.coerceAtMost(total), total) else null,
                if (!queued && oos > 0) s(R.string.mod_pc_draft_oos, oos) else null,
                if (!queued && waiting > 0) s(R.string.mod_pc_draft_waiting, waiting) else null,
                run.batch.takeIf { it.isNotBlank() }?.let { "${s(R.string.mod_pc_batch)}: $it" },
            ),
            badge = when { queued -> s(R.string.mod_pc_badge_queued); refused -> s(R.string.ui_sync_st_refused); waiting > 0 -> s(R.string.mod_pc_badge_waiting); else -> s(R.string.mod_pc_badge_draft) },
            status = when { queued -> "IN PROGRESS"; refused -> "ESCALATED"; waiting > 0 -> "PENDING"; else -> "OPEN" },
            highlight = !queued,
        )
    }

    /**
     * [queue] null = this account is not an approver (or the queue could not be read: [queueFailed]); [readOnly] = it may
     * look (ppcl.audit.view) but not decide.
     */
    fun approvals(queue: List<PpclRequest>?, readOnly: Boolean, queueFailed: Boolean, mine: List<PpclRequest>): List<ModuleRailItem> {
        val out = mutableListOf<ModuleRailItem>()
        if (queue != null) {
            if (queue.isEmpty()) out += ModuleRailItem.Notice(key = "ppcl-q-none", glyph = ModuleGlyph.INFO, title = s(R.string.mod_pc_queue_title), message = s(R.string.mod_pc_queue_none))
            queue.sortedBy { it.expiresAt ?: "" }.forEach { out += request(it, QUEUE, forEngineer = true, readOnly = readOnly) }
        } else if (queueFailed) {
            out += ModuleRailItem.Notice(key = "ppcl-q-error", glyph = ModuleGlyph.ERROR, title = s(R.string.mod_pc_queue_title), message = s(R.string.mod_pc_needs_network), isError = true)
        }
        // pending first, then the newest decided; one already on the queue above is not shown twice
        val onQueue = queue.orEmpty().map { it.id }.toSet()
        mine.filter { it.id !in onQueue }.sortedWith(compareBy<PpclRequest> { it.status != "pending" }.thenByDescending { it.requestedAt ?: "" })
            .forEach { out += request(it, MINE, forEngineer = false, readOnly = true) }
        if (out.isEmpty()) out += ModuleRailItem.Notice(key = "ppcl-mine-none", glyph = ModuleGlyph.INFO, title = s(R.string.mod_cat_ppcl_approvals), message = s(R.string.mod_pc_mine_none))
        return out
    }

    internal fun request(r: PpclRequest, prefix: String, forEngineer: Boolean, readOnly: Boolean): ModuleRailItem.Entry {
        val unit = r.unit?.takeIf { it.isNotBlank() }?.let { " $it" }.orEmpty()
        val lim = listOfNotNull(r.min?.let { fmt(it) }, r.max?.let { fmt(it) }).joinToString(" – ")
        val decided = r.decidedByName?.let { by -> r.decisionReason?.let { "$by: $it" } ?: by }
        return ModuleRailItem.Entry(
            key = prefix + r.id,
            glyph = ModuleGlyph.QUALITY,
            title = "${r.paramLabel ?: r.paramId}: ${r.valueDisplay ?: r.value}$unit",
            subtitle = listOfNotNull(r.processName, r.lineName).joinToString(" · ").ifBlank { null },
            lines = listOfNotNull(
                lim.takeIf { it.isNotBlank() }?.let { s(R.string.mod_pc_limits, "$it$unit") },
                if (forEngineer) r.requesterName?.let { s(R.string.mod_pc_asked_by, it, hm(r.requestedAt)) } else null,
                if (r.status == "pending") r.expiresAt?.let { s(R.string.mod_pc_req_until, hm(it)) } else decided,
                r.note?.takeIf { forEngineer && it.isNotBlank() }?.let { "“$it”" },
                if (forEngineer && readOnly) s(R.string.mod_pc_read_only) else null,
            ),
            badge = when (r.status) {
                "pending" -> if (r.escalated) s(R.string.mod_pc_badge_escalated) else s(R.string.mod_pc_badge_waiting)
                "approved" -> s(R.string.mod_pc_badge_approved)
                "rejected" -> s(R.string.mod_pc_badge_rejected)
                "expired" -> s(R.string.mod_pc_badge_expired)
                else -> s(R.string.mod_pc_badge_withdrawn)
            },
            status = when (r.status) {
                "pending" -> if (r.escalated) "ESCALATED" else "PENDING"
                "approved" -> "APPROVED"
                "rejected" -> "FAIL"
                "expired" -> "EXPIRED"
                else -> "CANCELLED"
            },
            highlight = forEngineer && r.canDecide,
        )
    }

    /** "HH:mm" of the endpoint's ISO / 'Y-m-d H:i:s' time; the whole text when it has no time. */
    private fun hm(at: String?): String = at?.takeIf { it.length >= 16 }?.substring(11, 16) ?: at.orEmpty()
}
