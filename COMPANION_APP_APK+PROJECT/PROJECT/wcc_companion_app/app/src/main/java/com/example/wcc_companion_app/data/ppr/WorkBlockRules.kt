package com.example.wcc_companion_app.data.ppr

import com.example.wcc_companion_app.data.sync.OutboxRules
import com.google.gson.JsonObject
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.LocalTime
import java.time.format.DateTimeFormatter

/**
 * CA-21: the WorkBlock rules David chose (CA-34, 22 Oct) plus the server's own (WORKBLOCK_API.md). Pure.
 *  1 start online only - [WorkBlockStart] plans it, the repository sends it at once;
 *  2 a close carries the moment it was pressed ([WorkBlockClose.body]);
 *  3 an hour that will be marked "backfilled" gets a hint ([BackfillHint]);
 *  4 hours for a block a colleague closed are kept, marked not delivered ([WorkBlockOutcome]);
 *  6 the start is this shift's last close on the line or the shift start, and a product change asks the
 *    changeover minutes in the first hour ([WorkBlockStart]).
 */
internal val PPR_TS: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")

internal fun JsonObject.text(k: String): String? =
    get(k)?.takeIf { it.isJsonPrimitive }?.asString?.trim()?.takeIf { it.isNotEmpty() }

internal fun JsonObject.flag(k: String): Boolean = get(k)?.takeIf { it.isJsonPrimitive }?.let {
    val p = it.asJsonPrimitive; if (p.isBoolean) p.asBoolean else p.asString == "1" || p.asString == "true"
} ?: false

internal fun parseTs(s: String?): LocalDateTime? = s?.let { runCatching { LocalDateTime.parse(it.trim(), PPR_TS) }.getOrNull() }

object WorkBlockStart {

    data class Plan(
        val startAt: LocalDateTime,
        /** The product differs from the line's last closed block in this shift: ask the changeover minutes. */
        val productChange: Boolean,
        val previousProductId: String?,
    )

    /** businessDate + the shift's start time ("06:00:00"). */
    fun shiftStart(businessDate: LocalDate, startTime: String?): LocalDateTime? =
        startTime?.let { runCatching { businessDate.atTime(LocalTime.parse(it.trim())) }.getOrNull() }

    /**
     * @param closedOnLine the line's blocks of this business date + shift (logs GET; open / voided ones are ignored)
     */
    fun plan(shiftStart: LocalDateTime, closedOnLine: List<JsonObject>, productId: String): Plan {
        val last = closedOnLine
            .filter { it.text("status") == "closed" && !it.flag("voided") }
            .mapNotNull { b -> parseTs(b.text("endAt"))?.let { it to b } }
            .maxByOrNull { it.first }
            ?: return Plan(shiftStart, productChange = false, previousProductId = null)
        val prev = last.second.text("productId")
        return Plan(maxOf(last.first, shiftStart), productChange = prev != null && prev != productId, previousProductId = prev)
    }

    /** The block's hour slot that holds [at] - where the changeover minutes of a product change go. */
    fun slotHolding(log: JsonObject, at: LocalDateTime): JsonObject? =
        log.getAsJsonArray("hours")?.mapNotNull { it as? JsonObject }?.firstOrNull { h ->
            val hs = parseTs(h.text("hourStart")); val he = parseTs(h.text("hourEnd"))
            hs != null && he != null && !at.isBefore(hs) && at.isBefore(he)
        }

    private val TYPED: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm")

    /** CA-42: the start as the form shows it ("2026-10-28 06:00"), editable like the Hour board's. */
    fun shown(at: LocalDateTime): String = at.format(TYPED)

    /** CA-42: a start the operator typed - "yyyy-MM-dd HH:mm" (or with seconds); null when it is not a time. */
    fun typed(text: String): LocalDateTime? {
        val t = text.trim()
        return runCatching { LocalDateTime.parse(t, TYPED) }.getOrNull() ?: parseTs(t)
    }

    /** CA-42: a plan the schedule holds for the line - the start form's chips (the Hour board's data-pprl-sched). */
    data class Scheduled(val productId: String, val quantity: Double, val label: String)

    /**
     * The schedule's rows for [lineId] in the planner's order (api/ppr/schedule.php day rows), only products the
     * project can run - the first one pre-fills the form, as on the web (_ppr/logging.php startForm).
     */
    fun scheduled(rows: List<JsonObject>, lineId: String, productIds: Set<String>): List<Scheduled> =
        rows.filter { it.text("lineId") == lineId }
            .sortedBy { it.get("sortOrder")?.takeIf { e -> e.isJsonPrimitive }?.asInt ?: 0 }
            .mapNotNull { r ->
                val pid = r.text("productId")?.takeIf { it in productIds } ?: return@mapNotNull null
                val qty = r.get("expectedQty")?.takeIf { it.isJsonPrimitive }?.let { runCatching { it.asDouble }.getOrNull() } ?: return@mapNotNull null
                Scheduled(pid, qty, listOfNotNull(r.text("productCode"), r.text("productName")).joinToString(" · ").ifEmpty { pid })
            }
}

/**
 * CA-42: whose block this phone may change - the server's own rule (inc/ppr_core.php
 * ppr_actor_can_mutate_workblock): ppr.supervise any; everyone else only in a project they work in, and only their
 * own block unless they hold ppr.blocks.others (shift handover). A block without a project: only its opener.
 * The phone used to let anyone fill a colleague's block; the server refused it at the next sync.
 */
object WorkBlockAccess {
    /** @param projects the projects the user works in; null = every project */
    fun canChange(log: JsonObject, me: String?, permissions: Set<String>, projects: Set<String>?): Boolean {
        if ("ppr.supervise" in permissions) return true
        val own = me != null && log.text("openedBy") == me
        val pid = log.text("projectId") ?: return own
        if (projects != null && pid !in projects) return false
        return own || "ppr.blocks.others" in permissions
    }
}

object BackfillHint {
    /** The server stamps "backfilled" when an hour's first entry arrives more than 20 min after it ended. */
    const val GRACE_MINUTES = 20L

    fun willBeMarked(hourEnd: String?, serverNow: LocalDateTime): Boolean =
        parseTs(hourEnd)?.let { serverNow.isAfter(it.plusMinutes(GRACE_MINUTES)) } ?: false

    /** CA-42: the last moment an hour can reach the server without being marked "backfilled". */
    fun deadline(hourEnd: String?): LocalDateTime? = parseTs(hourEnd)?.plusMinutes(GRACE_MINUTES)
}

/**
 * CA-42: an hour's scrap finds as the editor holds them. The first [ONE_BY_ONE] parts are explained one by one; a
 * bigger count gets one category and issue for all the parts after them (the phone used to stop at 50, so such an
 * hour could not be explained and its block could not be closed). The server still gets one find per part.
 */
object ScrapFinds {
    const val ONE_BY_ONE = 50

    /** One find per part: the first [ONE_BY_ONE] as typed, every later part [rest] when it was set, else as it was. */
    fun expand(typed: List<ScrapFind>, kept: List<ScrapFind>, parts: Int, rest: ScrapFind?): List<ScrapFind> =
        (0 until parts).map { i -> if (i < ONE_BY_ONE) typed.getOrNull(i) ?: ScrapFind() else rest ?: kept.getOrNull(i) ?: ScrapFind() }

    /** The category and issue every part after the first [ONE_BY_ONE] shares; null when they differ or there are none. */
    fun sharedRest(finds: List<ScrapFind>): ScrapFind? =
        finds.drop(ONE_BY_ONE).map { it.copy(at = "") }.distinct().singleOrNull()
}

object WorkBlockClose {

    /** PATCH body for a close: always the action, and the moment it was pressed (David, CA-34 2). */
    fun body(logId: String, pressedAt: LocalDateTime, hours: List<Map<String, Any?>>? = null): Map<String, Any?> =
        linkedMapOf<String, Any?>("id" to logId, "action" to "close", "endAt" to pressedAt.format(PPR_TS)).apply {
            if (!hours.isNullOrEmpty()) put("hours", hours)
        }

    /**
     * Hours ("HH:mm–HH:mm") whose scrap is not explained part by part: the server refuses the close then
     * (inc/ppr_core.php:920-962 - each unit needs its own category AND issue). [log] is the block with the
     * phone's unsent hours already applied.
     */
    fun unexplainedScrap(log: JsonObject): List<String> =
        log.getAsJsonArray("hours")?.mapNotNull { it as? JsonObject }?.mapNotNull { h ->
            val runs = h.getAsJsonArray("segments")?.mapNotNull { it as? JsonObject }?.filter { (it.text("type") ?: "run") == "run" }.orEmpty()
            val bad = runs.any { s ->
                val scrap = s.get("scrapQty")?.takeIf { it.isJsonPrimitive }?.asDouble ?: 0.0
                val items = s.getAsJsonArray("scrapItems")?.mapNotNull { it as? JsonObject }.orEmpty()
                val explained = items.count { it.text("codeId") != null && it.text("note") != null }
                scrap > 0 && explained < Math.round(scrap)
            }
            if (bad) "${h.text("hourStart")?.substring(11, 16)}–${h.text("hourEnd")?.substring(11, 16)}" else null
        }.orEmpty()
}

object WorkBlockView {

    /** The chip on an hour row of the WorkBlock screen. */
    enum class HourState { UNSENT, BACKFILLED, LOGGED, LATER, NOW, EMPTY }

    /**
     * Saved here and not sent first, then the server's "backfilled", then anything entered. LATER / NOW only while
     * the block is open (28 Oct: a closed block still said NOW on the hour of its close) - a closed block is history.
     */
    fun hourState(hour: JsonObject, now: LocalDateTime?, blockOpen: Boolean): HourState {
        if (hour.flag("unsent")) return HourState.UNSENT
        if (hour.flag("backfilled")) return HourState.BACKFILLED
        val segs = hour.getAsJsonArray("segments")?.mapNotNull { it as? JsonObject }.orEmpty()
        fun JsonObject.number(k: String) = get(k)?.takeIf { it.isJsonPrimitive }?.let { runCatching { it.asDouble }.getOrNull() }
        val entered = segs.any { s ->
            when (s.text("type") ?: "run") {
                "run" -> s.number("quantity") != null
                else -> (s.number("durationSec") ?: 0.0) > 0
            }
        }
        if (entered) return HourState.LOGGED
        if (blockOpen && now != null) {
            if (parseTs(hour.text("hourStart"))?.isAfter(now) == true) return HourState.LATER
            if (parseTs(hour.text("hourEnd"))?.isAfter(now) == true) return HourState.NOW
        }
        return HourState.EMPTY
    }

    /**
     * The block as this phone sees it: the server's copy with the hours saved here and not yet sent laid over it,
     * oldest first (each sent hour replaces its slot whole, as the server will: R-03). [unsent] are WB_HOURS bodies.
     * The server's copy itself is never changed.
     */
    fun withUnsent(log: JsonObject, unsent: List<JsonObject>): JsonObject {
        val view = log.deepCopy()
        val hours = view.getAsJsonArray("hours") ?: return view
        for (body in unsent) {
            if (body.text("id") != log.text("id")) continue
            // CA-42: a plan or remarks saved here and not sent yet show as the block's, as the hours do
            for (k in listOf("planQuantity", "remarks")) if (body.has(k)) { view.add(k, body.get(k).deepCopy()); view.addProperty("unsentHeader", true) }
            for (h in body.getAsJsonArray("hours")?.mapNotNull { it as? JsonObject }.orEmpty()) {
                val key = h.text("hourStart")?.let(WorkBlockSave::slotKey) ?: continue
                val slot = hours.mapNotNull { it as? JsonObject }.firstOrNull { it.text("hourStart")?.let(WorkBlockSave::slotKey) == key } ?: continue
                for (k in listOf("segments", "note", "flag", "productId")) h.get(k)?.let { slot.add(k, it.deepCopy()) }
                slot.addProperty("unsent", true)
            }
        }
        return view
    }
}

object WorkBlockOutcome {

    /**
     * A queued hours / close send that the server answered "Closed WorkBlocks cannot be edited" (400): either this
     * phone's own earlier close went through and only its answer was lost (then it is done), or someone else closed
     * the block - the hours cannot be delivered any more, and are kept, marked so (David, CA-34 4).
     * [current] is the block as the server has it now (GET after the refusal); [myUserId] the signed-in user's id.
     */
    fun afterClosed(type: String, current: JsonObject?, myUserId: String?): OutboxRules.Outcome {
        val closedByMe = current?.text("status") == "closed" && myUserId != null && current.text("signedBy") == myUserId
        if (type == WB_CLOSE && closedByMe) return OutboxRules.Outcome(OutboxRules.Verdict.SENT, null)
        val who = current?.text("signedByName")
        return OutboxRules.Outcome(OutboxRules.Verdict.REFUSED,
            if (who != null) "Not delivered - the block was closed by $who." else "Not delivered - the block was already closed.")
    }

    /**
     * The other final answers about the block itself, worded for the floor; null = the general rules decide.
     * PPR's 403s about the block, its line or project (WORKBLOCK_API.md appendix A) are final: the general rules retry
     * a 403 that does not say "permission", as the CMMS session gate's are passing.
     */
    fun about(httpCode: Int, message: String?): OutboxRules.Outcome? {
        val m = message?.lowercase().orEmpty()
        return when {
            httpCode == 400 && "voided" in m -> OutboxRules.Outcome(OutboxRules.Verdict.REFUSED, "Not delivered - the block was voided.")
            httpCode == 404 && "not found" in m -> OutboxRules.Outcome(OutboxRules.Verdict.REFUSED, "Not delivered - the block is no longer on the server.")
            httpCode == 403 && "someone else opened" in m ->
                OutboxRules.Outcome(OutboxRules.Verdict.REFUSED, "Not delivered - a colleague opened this block, and your role may not change other people's blocks.")
            httpCode == 403 && ("workblock" in m || "project" in m || "line" in m) ->
                OutboxRules.Outcome(OutboxRules.Verdict.REFUSED, "Not delivered - ${message!!.trim()}")
            else -> null
        }
    }

    fun isClosedRefusal(httpCode: Int, message: String?): Boolean =
        httpCode == 400 && message?.lowercase()?.contains("closed workblocks cannot be edited") == true

    const val WB_HOURS = "WB_HOURS"
    const val WB_CLOSE = "WB_CLOSE"
    /** The queue's record key for a block: "wb:<log id>", like "wo:<id>" for work orders. */
    fun key(logId: String) = "wb:$logId"
}
