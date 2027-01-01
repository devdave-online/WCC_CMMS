package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.AchievementsDataDto
import com.example.wcc_companion_app.data.remote.models.PPCL_BREAKDOWN_LIMIT
import com.example.wcc_companion_app.data.remote.models.PpclBreakdownDto
import com.example.wcc_companion_app.data.remote.models.PprDayStatusDto
import com.example.wcc_companion_app.data.remote.models.PprScheduleDto
import com.example.wcc_companion_app.data.remote.models.PpclOosDto
import com.example.wcc_companion_app.data.remote.models.PpclRecordsDto
import com.example.wcc_companion_app.data.remote.models.PprDashboardDto
import com.example.wcc_companion_app.data.remote.models.PprHandoffDto
import com.example.wcc_companion_app.data.remote.models.PprShiftDto
import com.example.wcc_companion_app.data.remote.models.jsonNumber
import com.example.wcc_companion_app.data.remote.models.jsonText
import com.example.wcc_companion_app.ui.components.ModuleAccess
import java.time.LocalDateTime
import kotlin.math.roundToInt

/** Glyph per card, mapped to an icon by the UI (keeps these models free of Compose types). */
enum class ModuleGlyph { SHIFT, BOARD, HANDOVER, QUALITY, RECORD, SKILL, CERT, LADDER, INFO, ERROR }

/**
 * One card on a PPR / PPCL / PCM rail. Read-only by design: the write actions these modules
 * have on the web need server endpoints the app cannot use yet (companion board CA-16).
 */
sealed interface ModuleRailItem {
    val key: String
    val glyph: ModuleGlyph

    /** A headline block of figures (a shift's board, the day's quality). */
    data class Stats(
        override val key: String,
        override val glyph: ModuleGlyph,
        val title: String,
        val subtitle: String,
        val stats: List<Pair<String, String>>,
        val footnote: String? = null,
    ) : ModuleRailItem

    /** One thing: a shift, a WorkBlock, a record, a skill. */
    data class Entry(
        override val key: String,
        override val glyph: ModuleGlyph,
        val title: String,
        val subtitle: String? = null,
        val lines: List<String> = emptyList(),
        val badge: String? = null,
        val highlight: Boolean = false,
        val emoji: String? = null,
        /** The state behind [badge], language-free (FAIL, OPEN, EXPIRING…): the card colour keys on this, not on the translated words. */
        val status: String? = null,
    ) : ModuleRailItem

    /** Nothing to show, or why it could not be loaded. */
    data class Notice(
        override val key: String,
        override val glyph: ModuleGlyph,
        val title: String,
        val message: String,
        val isError: Boolean = false,
    ) : ModuleRailItem
}

/** A fetch that answered, or why not (HTTP code + the server's own message, or a network failure). */
sealed interface Fetched<out T> {
    data class Ok<T>(val value: T) : Fetched<T>
    data class Failed(val httpCode: Int?, val message: String?) : Fetched<Nothing>
}

/**
 * Only a successful "who am I" without the module's view permission is a refusal. A 401 means
 * the module did not accept this sign-in, a 403 can be the session gate (password change,
 * picture passcode) — neither says the account lacks access, so both stay UNREACHABLE.
 */
fun moduleAccessFrom(httpCode: Int?, permissions: List<String>?, viewPermission: String): ModuleAccess = when {
    httpCode == null -> ModuleAccess.UNREACHABLE
    httpCode in 200..299 ->
        if (permissions.orEmpty().contains(viewPermission)) ModuleAccess.ALLOWED else ModuleAccess.DENIED
    else -> ModuleAccess.UNREACHABLE
}

internal object ModuleRailItems {

    /** CA-17: every card text comes from string resources in the app's language (ModuleText). */
    private fun s(id: Int, vararg a: Any): String = ModuleText.s(id, *a)

    fun failed(key: String, what: String, f: Fetched.Failed): ModuleRailItem.Notice =
        ModuleRailItem.Notice(
            key = "$key-error",
            glyph = ModuleGlyph.ERROR,
            title = s(R.string.mod_err_title, what),
            message = when {
                f.httpCode == null -> s(R.string.mod_err_offline)
                f.httpCode == 401 -> s(R.string.mod_err_401) +
                    (f.message?.let { " $it" } ?: "")
                !f.message.isNullOrBlank() -> s(R.string.mod_err_with_code, f.message, f.httpCode)
                else -> s(R.string.mod_err_code, f.httpCode)
            },
            isError = true,
        )

    // ── PPR ──

    fun pprShifts(shifts: List<PprShiftDto>, now: LocalDateTime): List<ModuleRailItem> {
        val ordered = PprShiftClock.activeInClockOrder(shifts)
        if (ordered.isEmpty()) {
            return listOf(
                ModuleRailItem.Notice("ppr-shifts-empty", ModuleGlyph.SHIFT, s(R.string.mod_ppr_shifts_empty_title), s(R.string.mod_ppr_shifts_empty_msg))
            )
        }
        val current = PprShiftClock.current(shifts, now)
        val running = current?.takeIf { it.running }
        // The running shift leads; the rest keep clock order.
        val sorted = ordered.sortedBy { if (it.id == running?.shift?.id) 0 else 1 }
        return sorted.map { s ->
            val isNow = s.id == running?.shift?.id
            ModuleRailItem.Entry(
                key = "ppr-shift-${s.id}",
                glyph = ModuleGlyph.SHIFT,
                title = s.name ?: s.code ?: s.id.orEmpty(),
                subtitle = "${s.code ?: ""} · ${PprShiftClock.hhmm(s.startTime)}–${PprShiftClock.hhmm(s.endTime)}".trimStart(' ', '·'),
                lines = s.breaks.orEmpty().map { b ->
                    "${PprShiftClock.hhmm(b.startTime)}–${PprShiftClock.hhmm(b.endTime)}  ${b.name.orEmpty()}".trim()
                }.ifEmpty { listOf(s(R.string.mod_ppr_no_breaks)) },
                badge = if (isNow && running?.endsAt != null) s(R.string.mod_ppr_now_left, PprShiftClock.leftLabel(now, running.endsAt)) else null,
                highlight = isNow,
            )
        }
    }

    /**
     * @param scopedToMyProjects the viewer sees only some projects (auth.php: not allProjects, a projectIds list). Since
     *   OP-61 a site can show each person only their own projects' blocks, so an empty board then says so (CA-37).
     */
    fun pprBoard(d: PprDashboardDto, shiftName: String, running: Boolean, scopedToMyProjects: Boolean = false): List<ModuleRailItem> {
        val sum = d.summary
        val head = ModuleRailItem.Stats(
            key = "ppr-board-summary",
            glyph = ModuleGlyph.BOARD,
            title = s(R.string.mod_ppr_board_title),
            subtitle = "$shiftName · ${d.businessDate.orEmpty()}" + if (running) "" else " " + s(R.string.mod_not_running),
            stats = listOf(
                s(R.string.mod_ppr_stat_open_blocks) to (sum?.openCount ?: 0).toString(),
                s(R.string.mod_ppr_stat_behind) to num(sum?.behindHours),
                s(R.string.mod_ppr_stat_quantity) to num(sum?.totalQty),
                s(R.string.mod_ppr_stat_avg_uph) to num(sum?.avgUph),
            ),
        )
        val logs = d.logs.orEmpty().mapIndexed { i, log ->
            val good = log.jsonNumber("goodQuantity")
            val plan = log.jsonNumber("planQuantity")
            ModuleRailItem.Entry(
                key = "ppr-log-${log.jsonText("id") ?: i}",
                glyph = ModuleGlyph.BOARD,
                title = log.jsonText("lineName") ?: log.jsonText("lineId") ?: s(R.string.mod_line),
                subtitle = listOfNotNull(log.jsonText("productName"), log.jsonText("projectName")).joinToString(" · ")
                    .ifBlank { null },
                lines = listOfNotNull(
                    if (good != null || plan != null) s(R.string.mod_ppr_good_plan, num(good), num(plan)) else null,
                    log.jsonNumber("uph")?.let { s(R.string.mod_ppr_uph, num(it)) },
                    log.jsonNumber("oee")?.let { s(R.string.mod_ppr_oee, pct(it)) },
                    log.jsonText("openedByName")?.let { s(R.string.mod_ppr_opened_by, it) },
                ),
                badge = log.jsonText("status")?.uppercase(),
                status = log.jsonText("status")?.uppercase(),
            )
        }
        return listOf(head) + logs.ifEmpty {
            listOf(ModuleRailItem.Notice("ppr-board-empty", ModuleGlyph.INFO, s(R.string.mod_ppr_board_empty_title),
                s(if (scopedToMyProjects) R.string.mod_ppr_board_empty_mine else R.string.mod_ppr_board_empty_all)))
        }
    }

    fun pprHandover(h: PprHandoffDto, running: Boolean): List<ModuleRailItem> {
        val sum = h.summary
        val head = ModuleRailItem.Stats(
            key = "ppr-handover-summary",
            glyph = ModuleGlyph.HANDOVER,
            title = s(R.string.mod_ppr_handover_title),
            subtitle = "${h.shiftName ?: h.shiftId.orEmpty()} · ${h.businessDate.orEmpty()}" + if (running) "" else " " + s(R.string.mod_not_running),
            stats = listOf(
                s(R.string.mod_ppr_stat_good) to num(sum?.goodQuantity),
                s(R.string.mod_ppr_stat_scrap) to num(sum?.scrapQuantity),
                s(R.string.mod_ppr_stat_downtime_min) to num(sum?.downtimeMin),
                s(R.string.mod_ppr_stat_changeover_min) to num(sum?.changeoverMin),
                s(R.string.mod_ppr_stat_blocks_open_closed) to "${sum?.openBlocks ?: 0} / ${sum?.closedBlocks ?: 0}",
                s(R.string.mod_ppr_stat_quality) to (sum?.quality?.let { pct(it) } ?: "—"),
            ),
        )
        // pareto rows (inc/ppr_analytics.php:423-429, from ppr_hours_downtime_pareto): codeId, code, name, seconds, count
        val pareto = h.downtimePareto.orEmpty().mapIndexed { i, r ->
            ModuleRailItem.Entry(
                key = "ppr-dt-$i",
                glyph = ModuleGlyph.HANDOVER,
                title = r.jsonText("name") ?: r.jsonText("code") ?: s(R.string.mod_ppr_downtime),
                subtitle = r.jsonText("code")?.takeIf { r.jsonText("name") != null },
                lines = listOfNotNull(
                    r.jsonNumber("minutes")?.let { s(R.string.mod_ppr_minutes, num(it)) } ?: r.jsonNumber("seconds")?.let { s(R.string.mod_ppr_minutes, num(it / 60)) },
                    r.jsonNumber("count")?.let { s(R.string.mod_ppr_times, num(it)) },
                ),
                badge = s(R.string.mod_ppr_badge_downtime),
                status = "DOWNTIME",
            )
        }
        // an hour that was behind, flagged or noted (inc/ppr_analytics.php:431-441): logId, lineName,
        // interval "Y-m-d H:i:s → Y-m-d H:i:s", band, flag (none | warn | critical), note, uph
        val issues = h.issues.orEmpty().mapIndexed { i, r ->
            val (from, to) = r.jsonText("interval").orEmpty().split("→").map { hhmm(it.trim()) } + listOf(null, null)
            ModuleRailItem.Entry(
                key = "ppr-issue-$i",
                glyph = ModuleGlyph.INFO,
                title = r.jsonText("lineName") ?: s(R.string.mod_ppr_issue),
                subtitle = if (from != null) s(R.string.mod_ppr_from_to, from, to ?: "?") else null,
                lines = listOfNotNull(
                    r.jsonNumber("uph")?.let { s(R.string.mod_ppr_uph, num(it)) },
                    r.jsonText("note")?.takeIf { it.isNotBlank() },
                ),
                badge = s(R.string.mod_ppr_badge_issue),
                status = "ISSUE",
                highlight = r.jsonText("flag") == "critical",
            )
        }
        return listOf(head) + pareto + issues
    }

    /** A PPCL result as a badge in the app's language; the raw PASS / FAIL stays the colour key (Entry.status). */
    private fun resultBadge(status: String?): String? = PpclRecordDetail.resultLabel(status)

    /**
     * "yyyy-MM-dd HH:mm" in plant time from a PPCL time: ISO 8601 with the plant's offset (timestamp, completedAt -
     * X-07 showed the raw "2026-10-21T21:41:00+03:00" on the card) or the server's 'Y-m-d H:i:s'.
     */
    private fun timeLabel(at: String?): String? {
        if (at.isNullOrBlank()) return null
        runCatching { return java.time.OffsetDateTime.parse(at).toLocalDateTime().toString().replace('T', ' ').take(16) }
        return if (at.length >= 16 && at[10] == ' ') at.take(16) else at
    }

    /** "HH:mm" from the server's 'Y-m-d H:i:s' (PPR times carry no zone; they are plant-local). */
    private fun hhmm(at: String?): String? = at?.takeIf { it.length >= 16 && it[10] == ' ' }?.substring(11, 16)

    /**
     * CA-21 WorkBlocks: the shift's blocks from the handoff answer, open first. A block this account opened
     * is marked (openedBy is the CMMS user id - the same id PPR's auth.php reports).
     */
    /** CA-21: the WorkBlocks rail's first card - start a work block (shown to accounts that may log: ppr.execute). */
    const val PPR_WB_START = "ppr-wb-start"

    fun pprStartCard(): ModuleRailItem = ModuleRailItem.Entry(
        key = PPR_WB_START, glyph = ModuleGlyph.BOARD, title = s(R.string.mod_wb_start_title), subtitle = s(R.string.mod_wb_start_card),
    )

    fun pprBlocks(h: PprHandoffDto, myUserId: String?): List<ModuleRailItem> {
        val me = myUserId?.trim()?.takeIf { it.isNotEmpty() }
        fun row(b: com.google.gson.JsonObject, i: Int, open: Boolean): ModuleRailItem.Entry {
            val mine = me != null && b.jsonText("openedBy") == me
            val from = hhmm(b.jsonText("startAt"))
            val to = hhmm(b.jsonText("endAt"))
            return ModuleRailItem.Entry(
                key = "ppr-wb-${b.jsonText("id") ?: "${if (open) "o" else "c"}$i"}",
                glyph = ModuleGlyph.BOARD,
                title = b.jsonText("lineName") ?: s(R.string.mod_line),
                subtitle = listOfNotNull(b.jsonText("productName"), b.jsonText("projectName")).joinToString(" · ").ifBlank { null },
                lines = listOfNotNull(
                    when { from == null -> null; open -> s(R.string.mod_ppr_since, from); else -> s(R.string.mod_ppr_from_to, from, to ?: "?") },
                    s(R.string.mod_ppr_good_scrap_rework, num(b.jsonNumber("goodQuantity")), num(b.jsonNumber("scrapQuantity")), num(b.jsonNumber("reworkQuantity"))),
                    b.jsonNumber("uph")?.let { s(R.string.mod_ppr_uph, num(it)) },
                    if (mine) s(R.string.mod_ppr_you_opened) else b.jsonText("openedByName")?.let { s(R.string.mod_ppr_opened_by, it) },
                    if (open) null else b.jsonText("signedByName")?.let { s(R.string.mod_ppr_closed_by, it) },
                ),
                badge = if (open) s(R.string.mod_badge_open) else s(R.string.mod_badge_closed),
                status = if (open) "OPEN" else "CLOSED",
                highlight = open && mine,
            )
        }
        val rows = h.open.orEmpty().mapIndexed { i, b -> row(b, i, true) } + h.closed.orEmpty().mapIndexed { i, b -> row(b, i, false) }
        return rows.ifEmpty {
            listOf(ModuleRailItem.Notice("ppr-wb-empty", ModuleGlyph.BOARD, s(R.string.mod_ppr_board_empty_title), s(R.string.mod_ppr_blocks_empty_msg)))
        }
    }

    /** dayStatus "status" in words (inc/ppr_core.php ppr_sched_grain_status: the plan vs CLOSED output). */
    fun lineStatusLabel(status: String?): String? = when (status) {
        "empty" -> s(R.string.mod_ppr_status_empty)
        "upcoming" -> s(R.string.mod_ppr_status_upcoming)
        "hit" -> s(R.string.mod_ppr_status_hit)
        "part_hit" -> s(R.string.mod_ppr_status_part_hit)
        "mismatch" -> s(R.string.mod_ppr_status_mismatch)
        "part_mismatch" -> s(R.string.mod_ppr_status_part_mismatch)
        "unsked" -> s(R.string.mod_ppr_status_unsked)
        "retro" -> s(R.string.mod_ppr_status_retro)
        else -> null
    }

    /** The same states as a short badge, in the app's language (the raw code stays the colour key, Entry.status). */
    fun lineStatusBadge(status: String?): String? = when (status) {
        "empty" -> s(R.string.mod_ppr_line_badge_empty)
        "upcoming" -> s(R.string.mod_ppr_line_badge_upcoming)
        "hit" -> s(R.string.mod_ppr_line_badge_hit)
        "part_hit" -> s(R.string.mod_ppr_line_badge_part_hit)
        "mismatch" -> s(R.string.mod_ppr_line_badge_mismatch)
        "part_mismatch" -> s(R.string.mod_ppr_line_badge_part_mismatch)
        "unsked" -> s(R.string.mod_ppr_line_badge_unsked)
        "retro" -> s(R.string.mod_ppr_line_badge_retro)
        else -> null
    }

    /** CA-21 Lines on this shift: the lines switched on (or with a plan or closed output) for [shiftId]. */
    fun pprLines(d: PprDayStatusDto, shiftId: String, shiftName: String): List<ModuleRailItem> {
        val on = d.lines.orEmpty().filter { it.jsonText("shifts.$shiftId.on") == "true" }
        val rows = on.mapIndexed { i, l ->
            val st = l.jsonText("shifts.$shiftId.status")
            ModuleRailItem.Entry(
                key = "ppr-line-${l.jsonText("id") ?: i}",
                glyph = ModuleGlyph.SHIFT,
                title = l.jsonText("name") ?: l.jsonText("code") ?: s(R.string.mod_line),
                subtitle = l.jsonText("code"),
                lines = listOfNotNull(
                    lineStatusLabel(st),
                    s(R.string.mod_ppr_plan_closed, num(l.jsonNumber("shifts.$shiftId.expected")), num(l.jsonNumber("shifts.$shiftId.good"))),
                ),
                badge = lineStatusBadge(st) ?: st?.replace('_', ' ')?.uppercase(),   // the app's words; an unknown state as sent
                status = st?.replace('_', ' ')?.uppercase(),
                highlight = st == "mismatch" || st == "part_mismatch",
            )
        }
        val head = ModuleRailItem.Stats(
            key = "ppr-lines-summary",
            glyph = ModuleGlyph.SHIFT,
            title = s(R.string.mod_ppr_lines_title),
            subtitle = "$shiftName · ${d.businessDate.orEmpty()}",
            stats = listOf(s(R.string.mod_ppr_stat_running) to on.size.toString(), s(R.string.mod_ppr_stat_lines) to d.lines.orEmpty().size.toString()),
            footnote = s(R.string.mod_ppr_lines_footnote),
        )
        return listOf(head) + rows.ifEmpty {
            listOf(ModuleRailItem.Notice("ppr-lines-empty", ModuleGlyph.SHIFT, s(R.string.mod_ppr_lines_empty_title), s(R.string.mod_ppr_lines_empty_msg)))
        }
    }

    /**
     * CA-21 Plan: the shift's plan rows, [myLineId]'s first (PPR assigns no line to a person - the app takes
     * the line of the viewer's own open WorkBlock). hourQty[i] is hour i from the shift start; may be empty.
     */
    fun pprPlan(s: PprScheduleDto, myLineId: String?): List<ModuleRailItem> {
        val rows = s.rows.orEmpty().sortedBy { if (myLineId != null && it.jsonText("lineId") == myLineId) 0 else 1 }
        val items = rows.mapIndexed { i, r ->
            val mine = myLineId != null && r.jsonText("lineId") == myLineId
            val hours = r.get("hourQty")?.takeIf { it.isJsonArray }?.asJsonArray
                ?.mapNotNull { e -> runCatching { e.asDouble }.getOrNull() }.orEmpty()
            ModuleRailItem.Entry(
                key = "ppr-plan-${r.jsonText("lineId") ?: i}-${r.jsonText("productId") ?: i}",
                glyph = ModuleGlyph.SHIFT,
                title = r.jsonText("productName") ?: r.jsonText("productCode") ?: s(R.string.mod_product),
                subtitle = listOfNotNull(r.jsonText("lineName"), r.jsonText("lineCode")).joinToString(" · ").ifBlank { null },
                lines = listOfNotNull(
                    s(R.string.mod_ppr_plan_qty, num(r.jsonNumber("expectedQty"))),
                    hours.takeIf { it.isNotEmpty() }?.let { h -> s(R.string.mod_ppr_per_hour, h.joinToString(" · ") { num(it) }) },
                    if (r.jsonText("source") == "retro") s(R.string.mod_ppr_plan_retro) else null,
                    r.jsonText("notes"),
                ),
                badge = if (mine) s(R.string.mod_ppr_badge_your_line) else null,
                highlight = mine,
            )
        }
        return items.ifEmpty {
            listOf(ModuleRailItem.Notice("ppr-plan-empty", ModuleGlyph.SHIFT, s(R.string.mod_ppr_plan_empty_title), s(R.string.mod_ppr_plan_empty_msg)))
        }
    }

    // ── PPCL ──

    fun ppclQuality(o: PpclOosDto, day: String): List<ModuleRailItem> {
        val sum = o.summary
        val head = ModuleRailItem.Stats(
            key = "ppcl-quality-summary",
            glyph = ModuleGlyph.QUALITY,
            title = s(R.string.mod_ppcl_quality_title),
            subtitle = s(R.string.mod_ppcl_registered_since, day),
            stats = listOf(
                s(R.string.mod_ppcl_stat_records) to (sum?.recordsScanned ?: 0).toString(),
                s(R.string.mod_ppcl_stat_pass) to (sum?.pass ?: 0).toString(),
                s(R.string.mod_ppcl_stat_fail) to (sum?.fail ?: 0).toString(),
                s(R.string.mod_ppcl_stat_oos) to (sum?.oosFlags ?: 0).toString(),
                s(R.string.mod_ppcl_stat_pass_rate) to (sum?.passRatePct?.let { "${num(it)}%" } ?: "—"),
            ),
        )
        // one row per RECORD with out-of-limit values (api/ppcl/analytics.php recentOos): recordId,
        // recordNumber, lineName, processName, overallStatus, oosCount, completedAt, batchOrLot -
        // no parameter name or value on this endpoint
        val oos = o.recentOos.orEmpty().mapIndexed { i, r ->
            val n = r.jsonNumber("oosCount")?.roundToInt()
            ModuleRailItem.Entry(
                key = "ppcl-oos-${r.jsonText("recordId") ?: i}",
                glyph = ModuleGlyph.QUALITY,
                title = r.jsonText("processName") ?: s(R.string.mod_checklist),
                subtitle = listOfNotNull(r.jsonText("recordNumber"), r.jsonText("lineName") ?: r.jsonText("productionLineName"))
                    .joinToString(" · ").ifBlank { null },
                lines = listOfNotNull(
                    n?.let { if (it == 1) s(R.string.mod_ppcl_one_oos) else s(R.string.mod_ppcl_n_oos, it) },
                    r.jsonText("batchOrLot")?.let { s(R.string.mod_lot, it) },
                    timeLabel(r.jsonText("completedAt")),
                ),
                badge = resultBadge(r.jsonText("overallStatus")?.uppercase()) ?: s(R.string.mod_ppcl_badge_oos),
                status = r.jsonText("overallStatus")?.uppercase() ?: "OOS",
                highlight = true,
            )
        }
        return listOf(head) + oos
    }

    fun ppclRecords(r: PpclRecordsDto, since: String): List<ModuleRailItem> {
        val rows = r.records.orEmpty().mapIndexed { i, rec ->
            val status = rec.jsonText("overallStatus")?.uppercase()
            ModuleRailItem.Entry(
                key = "ppcl-rec-${rec.jsonText("id") ?: rec.jsonText("recordNumber") ?: i}",
                glyph = ModuleGlyph.RECORD,
                title = rec.jsonText("hierarchy.processName") ?: rec.jsonText("processName") ?: s(R.string.mod_checklist),
                subtitle = listOfNotNull(rec.jsonText("recordNumber"), rec.jsonText("productionLineName"))
                    .joinToString(" · ").ifBlank { null },
                // payload keys (inc/ppcl_execute.php): batchOrLotNumber, timestamp / completedAt, filledBy
                lines = listOfNotNull(
                    rec.jsonText("hierarchy.productName"),
                    (rec.jsonText("batchOrLotNumber") ?: rec.jsonText("batchOrLot"))?.let { s(R.string.mod_lot, it) },
                    timeLabel(ModuleShift.recordTime(rec)),
                    (rec.jsonText("filledBy") ?: rec.jsonText("filledByName") ?: rec.jsonText("filledBy.name"))?.let { s(R.string.mod_ppcl_by, it) },
                ),
                badge = resultBadge(status),
                status = status,
                highlight = status == "FAIL",
            )
        }
        return rows.ifEmpty {
            listOf(ModuleRailItem.Notice("ppcl-rec-empty", ModuleGlyph.RECORD, s(R.string.mod_ppcl_records_empty_title), s(R.string.mod_ppcl_records_empty_msg, since)))
        }
    }

    /**
     * CA-22 By line / By process: record counts since [since]. The server counts only the newest
     * [PPCL_BREAKDOWN_LIMIT] records and says nothing when it stops there, so a full count is flagged.
     * Its "oos" is the number of FAILED records, not of out-of-limit values - shown as failed.
     */
    fun ppclBreakdown(b: PpclBreakdownDto, byProcess: Boolean, since: String): List<ModuleRailItem> {
        val rows = (if (byProcess) b.byProcess else b.byLine).orEmpty()
        val items = rows.mapIndexed { i, r ->
            val pass = r.jsonNumber("pass") ?: 0.0
            val fail = r.jsonNumber("fail") ?: 0.0
            val voided = r.jsonNumber("voided")
            ModuleRailItem.Entry(
                key = "ppcl-${if (byProcess) "proc" else "line"}-${r.jsonText(if (byProcess) "processId" else "lineId") ?: i}",
                glyph = ModuleGlyph.QUALITY,
                title = (if (byProcess) r.jsonText("processName") else r.jsonText("lineName"))
                    ?: if (byProcess) s(R.string.mod_ppcl_unknown_process) else s(R.string.mod_ppcl_no_line),
                lines = listOfNotNull(
                    s(R.string.mod_ppcl_counts, num(r.jsonNumber("total")), num(pass), num(fail)),
                    voided?.takeIf { it > 0 }?.let { s(R.string.mod_ppcl_voided, num(it)) },
                ),
                badge = if (pass + fail > 0) pct(pass / (pass + fail)) else null,
                highlight = fail > 0,
            )
        }
        val scanned = b.summary?.recordsScanned ?: 0
        val head = ModuleRailItem.Stats(
            key = "ppcl-${if (byProcess) "proc" else "line"}-summary",
            glyph = ModuleGlyph.QUALITY,
            title = if (byProcess) s(R.string.mod_ppcl_by_process_title) else s(R.string.mod_ppcl_by_line_title),
            subtitle = s(R.string.mod_ppcl_since, since),
            stats = listOf(
                s(R.string.mod_ppcl_stat_records) to scanned.toString(),
                s(R.string.mod_ppcl_stat_pass) to (b.summary?.pass ?: 0).toString(),
                s(R.string.mod_ppcl_stat_fail) to (b.summary?.fail ?: 0).toString(),
            ),
            footnote = if (scanned >= PPCL_BREAKDOWN_LIMIT) s(R.string.mod_ppcl_limit_footnote, PPCL_BREAKDOWN_LIMIT) else null,
        )
        return listOf(head) + items.ifEmpty {
            listOf(ModuleRailItem.Notice("ppcl-breakdown-empty", ModuleGlyph.QUALITY, s(R.string.mod_ppcl_records_empty_title), s(R.string.mod_ppcl_records_empty_msg, since)))
        }
    }

    // ── PCM ──

    fun pcmSkills(a: AchievementsDataDto): List<ModuleRailItem> {
        val skills = a.proficiencies.orEmpty().map { p ->
            ModuleRailItem.Entry(
                key = "pcm-skill-${p.category.orEmpty()}-${p.skill_name.orEmpty()}",
                glyph = ModuleGlyph.SKILL,
                title = p.skill_name.orEmpty(),
                subtitle = p.category.orEmpty().ifBlank { null },
                lines = listOfNotNull(
                    s(R.string.mod_pcm_hours_logged, num(p.hours)),
                    p.next?.let { n -> n.tier?.let { s(R.string.mod_pcm_next, it) } },
                ),
                badge = p.tier.orEmpty().uppercase().ifBlank { null },
                status = p.tier.orEmpty().uppercase().ifBlank { null },
                emoji = p.tier_icon.orEmpty().ifBlank { null },
            )
        }
        return skills.ifEmpty {
            listOf(ModuleRailItem.Notice("pcm-skills-empty", ModuleGlyph.SKILL, s(R.string.mod_pcm_skills_empty_title), s(R.string.mod_pcm_skills_empty_msg)))
        }
    }

    fun pcmCerts(a: AchievementsDataDto, today: java.time.LocalDate): List<ModuleRailItem> {
        val sum = a.summary
        val head = ModuleRailItem.Stats(
            key = "pcm-certs-summary",
            glyph = ModuleGlyph.CERT,
            title = s(R.string.mod_pcm_certs_title),
            subtitle = s(R.string.mod_pcm_as_of, today.toString()),
            stats = listOf(
                s(R.string.mod_pcm_stat_held) to (sum?.cert_count ?: 0).toString(),
                s(R.string.mod_pcm_stat_expiring) to (sum?.certs_expiring ?: 0).toString(),
                s(R.string.mod_pcm_stat_expired) to (sum?.certs_expired ?: 0).toString(),
            ),
        )
        // the same certificate can be held twice (a renewal next to the expired one - X-07), so the key carries
        // the expiry and the position; the badge is the state in the app's language, never the server's label
        val certs = a.manual_skills.orEmpty().mapIndexed { i, m ->
            val state = m.state.orEmpty().lowercase()
            ModuleRailItem.Entry(
                key = "pcm-cert-${m.code ?: m.name.orEmpty()}-${m.expiry_date.orEmpty()}-$i",
                glyph = ModuleGlyph.CERT,
                title = m.name.orEmpty(),
                lines = listOfNotNull(
                    m.expiry_date?.let { if ((m.days ?: 0) < 0) s(R.string.mod_pcm_expired_on, it) else s(R.string.mod_pcm_expires, it) },
                    m.days?.let {
                        when {
                            it == 1 -> s(R.string.mod_pcm_days_left_one)
                            it == -1 -> s(R.string.mod_pcm_days_ago_one)
                            it >= 0 -> s(R.string.mod_pcm_days_left, it)
                            else -> s(R.string.mod_pcm_days_ago, -it)
                        }
                    },
                ),
                badge = when (state) {
                    // the pill capitalises these in the app's language: a plain uppercase() here costs Turkish its dotted i
                    "expired" -> s(R.string.mod_cert_expired)
                    "expiring" -> s(R.string.mod_cert_expiring)
                    else -> ModuleShift.certLine(m).ifBlank { null }
                },
                // one that never expires is simply held: "NONE" has no colour, so it took PCM's red, the red of expired
                status = if (state == "none") "HELD" else m.state.orEmpty().uppercase().ifBlank { null },
                highlight = m.state.orEmpty().equals("expired", true) || m.state.orEmpty().equals("expiring", true),
                emoji = m.icon.orEmpty().ifBlank { null },
            )
        }
        return listOf(head) + certs
    }

    fun pcmLadder(a: AchievementsDataDto): List<ModuleRailItem> {
        val tiers = a.ladder.orEmpty().sortedBy { it.min }
        if (tiers.isEmpty()) {
            return listOf(ModuleRailItem.Notice("pcm-ladder-empty", ModuleGlyph.LADDER, s(R.string.mod_pcm_ladder_empty_title), s(R.string.mod_pcm_ladder_empty_msg)))
        }
        return tiers.map { t ->
            ModuleRailItem.Entry(
                key = "pcm-tier-${t.tier.orEmpty()}",
                glyph = ModuleGlyph.LADDER,
                title = t.tier.orEmpty(),
                subtitle = s(R.string.mod_pcm_from_hours, t.min.toString()),
                lines = listOf(t.blurb.orEmpty()).filter { it.isNotBlank() },
                emoji = t.icon.orEmpty().ifBlank { null },
            )
        }
    }

    /** Whole numbers without ".0"; one decimal otherwise; "—" for missing. */
    fun num(v: Double?): String = when {
        v == null -> "—"
        v == v.roundToInt().toDouble() -> v.roundToInt().toString()
        else -> "%.1f".format(java.util.Locale.ROOT, v)
    }

    /** A 0..1 ratio as a percentage; values already above 1 are taken as percent. */
    fun pct(v: Double): String = "${num(if (v <= 1.0) v * 100 else v)}%"
}
