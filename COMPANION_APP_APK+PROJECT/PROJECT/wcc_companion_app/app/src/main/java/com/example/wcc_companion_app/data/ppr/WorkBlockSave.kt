package com.example.wcc_companion_app.data.ppr

import com.google.gson.JsonArray
import com.google.gson.JsonElement
import com.google.gson.JsonObject
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter

/**
 * CA-21: one hour as the operator typed it - the PPR Hour board's own fields (js/ppr-logging.js:348-366).
 * A number left empty is null ("not entered"), exactly as the page posts ''.
 */
data class HourEntry(
    /** The slot's hourStart exactly as the server sent it ("Y-m-d H:i:s", server wall time). */
    val hourStart: String,
    val productId: String? = null,
    val good: Double? = null,
    val scrap: Double? = null,
    val rework: Double? = null,
    val changeoverMin: Double? = null,
    val downtimeMin: Double? = null,
    val downtimeCodeId: String = "",
    val downtimeNote: String = "",
    val note: String = "",
    /** One per scrapped part: a category (scrap code id) and the issue. at = "HH:MM" or "Y-m-d H:i:s", "" = default. */
    val finds: List<ScrapFind> = emptyList(),
)

data class ScrapFind(val codeId: String = "", val note: String = "", val at: String = "")

/** A downtime or scrap reason code from /api/ppr/downtime.php or /api/ppr/scrap.php (active ones only). */
data class ReasonCode(val id: String, val code: String, val name: String)

/**
 * CA-21: what the PPR Hour board would refuse, in the order it checks (inc/ppr_logs.php:1801-1931,
 * ppr_logs_page_save). The app applies the page's rules, not the looser API's, so the phone and the web make the
 * same data (David: "in sync").
 */
enum class SaveRefusal { BLOCK, CLOSED, PLAN, TEXT_500, HOUR, FUTURE, QTY, MINUTES, SCRAP_WHOLE, DT_CODE, DT_REASON, TEXT_200, PRODUCT, SCRAP_CODE, FOUND_AT, OVER_HOUR }

sealed interface SaveResult {
    /** The API body for PATCH /api/ppr/logs.php: always carries action "update" (no action = close, R-01). */
    data class Ok(val body: Map<String, Any?>) : SaveResult
    /** [hour] = "HH:mm–HH:mm" when the refusal is about one hour, as the page words it. */
    data class Refused(
        val why: SaveRefusal, val hour: String? = null,
        /** OVER_HOUR only: the changeover + stop minutes entered, and the hour's working minutes. */
        val entered: Int = 0, val working: Int = 0,
    ) : SaveResult
}

/**
 * CA-21: the page's save of a WorkBlock's hours, mirrored on the phone (inc/ppr_logs.php:1801-1931), building the
 * API body the page builds (hourEnd from the slot, minutes as seconds, one scrap item per part, flag echoed, the
 * hour's other segments kept). Pure: the server's own copy of the block in, the body or the first refusal out.
 */
object WorkBlockSave {

    private val TS: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")
    private val HM: DateTimeFormatter = DateTimeFormatter.ofPattern("HH:mm")
    private val HHMM = Regex("^(\\d{2}):(\\d{2})$")

    /**
     * @param log the block as the server last answered it (the `log` object, §3.2)
     * @param serverNow now on the SERVER's clock (Europe/Bucharest wall time) - every "now" there is the server's
     * @param canFillAhead the user may fill hours that have not begun (ppr_user_is_master)
     */
    fun build(
        log: JsonObject,
        entries: List<HourEntry>,
        downtimeCodes: List<ReasonCode>,
        scrapCodeIds: Set<String>,
        projectProductIds: Set<String>,
        serverNow: LocalDateTime,
        canFillAhead: Boolean,
        planQuantity: Double? = null, setPlan: Boolean = false,
        remarks: String? = null,
    ): SaveResult {
        val id = log.str("id")
        if (id.isEmpty() || id.length > 64 || log.bool("voided")) return SaveResult.Refused(SaveRefusal.BLOCK)
        if (log.str("status") != "open") return SaveResult.Refused(SaveRefusal.CLOSED)

        val body = linkedMapOf<String, Any?>("id" to id, "action" to "update")
        if (setPlan) {
            if (planQuantity != null && (planQuantity < 0 || planQuantity > 10_000_000 || !planQuantity.isFinite())) return SaveResult.Refused(SaveRefusal.PLAN)
            body["planQuantity"] = planQuantity
        }
        if (remarks != null) {
            if (remarks.codePointCount(0, remarks.length) > 500) return SaveResult.Refused(SaveRefusal.TEXT_500)
            body["remarks"] = remarks.trim()
        }
        if (entries.size > 40) return SaveResult.Refused(SaveRefusal.HOUR)
        if (entries.isEmpty()) return SaveResult.Ok(body)

        val stored = log.arr("hours").mapNotNull { it as? JsonObject }.filter { it.str("hourStart").isNotEmpty() }
            .associateBy { slotKey(it.str("hourStart")) }
        val dt = downtimeCodes.associateBy { it.id }
        val blockProduct = log.str("productId")
        val seen = HashSet<String>()
        val out = ArrayList<Map<String, Any?>>()

        for (h in entries) {
            val key = slotKey(h.hourStart.trim())
            val slot = stored[key]
            if (slot == null || !seen.add(key)) return SaveResult.Refused(SaveRefusal.HOUR)
            val hs = LocalDateTime.parse(slot.str("hourStart"), TS)
            val he = LocalDateTime.parse(slot.str("hourEnd"), TS)
            val label = "${hs.format(HM)}–${he.format(HM)}"
            if (!canFillAhead && hs.isAfter(serverNow)) return SaveResult.Refused(SaveRefusal.FUTURE, label)

            if (!inRange(h.good, 100_000.0) || !inRange(h.scrap, 10_000.0) || !inRange(h.rework, 100_000.0)) return SaveResult.Refused(SaveRefusal.QTY, label)
            if (!inRange(h.changeoverMin, 60.0) || !inRange(h.downtimeMin, 60.0)) return SaveResult.Refused(SaveRefusal.MINUTES, label)
            if (h.scrap != null && Math.floor(h.scrap) != h.scrap) return SaveResult.Refused(SaveRefusal.SCRAP_WHOLE, label)
            val coSec = Math.round((h.changeoverMin ?: 0.0) * 60).toInt()
            val dtSec = Math.round((h.downtimeMin ?: 0.0) * 60).toInt()
            val dtCode = h.downtimeCodeId.trim()
            if (dtCode.isNotEmpty() && dtCode !in dt) return SaveResult.Refused(SaveRefusal.DT_CODE, label)
            if (dtSec > 0 && dtCode.isEmpty()) return SaveResult.Refused(SaveRefusal.DT_REASON, label)
            val dtNote = h.downtimeNote.trim()
            val note = h.note.trim()
            if (dtNote.cpLen() > 200) return SaveResult.Refused(SaveRefusal.TEXT_200, label)
            if (note.cpLen() > 500) return SaveResult.Refused(SaveRefusal.TEXT_500, label)

            val segs = slot.arr("segments").mapNotNull { it as? JsonObject }
            val oldPid = segs.firstOrNull { it.str("type", "run") == "run" }?.str("productId").orEmpty()
            val pid = h.productId?.trim().orEmpty().ifEmpty { oldPid.ifEmpty { blockProduct } }
            if (pid != oldPid && pid != blockProduct && pid !in projectProductIds) return SaveResult.Refused(SaveRefusal.PRODUCT)

            // one find per scrapped part - exactly as many as the scrap count
            val nScrap = h.scrap?.toInt() ?: 0
            val items = ArrayList<Map<String, Any?>>()
            for (n in 0 until nScrap) {
                val f = h.finds.getOrNull(n) ?: ScrapFind()
                val code = f.codeId.trim()
                if (code.isNotEmpty() && code !in scrapCodeIds) return SaveResult.Refused(SaveRefusal.SCRAP_CODE, label)
                val fnote = f.note.trim()
                if (fnote.cpLen() > 200) return SaveResult.Refused(SaveRefusal.TEXT_200, label)
                var at = minOf(hs.plusMinutes(n.toLong()), he)
                val a = f.at.trim()
                if (a.isNotEmpty()) {
                    val m = HHMM.matchEntire(a)
                    at = (if (m != null) runCatching { hs.toLocalDate().atTime(m.groupValues[1].toInt(), m.groupValues[2].toInt()) }.getOrNull()
                    else runCatching { LocalDateTime.parse(a, TS) }.getOrNull())
                        ?: return SaveResult.Refused(SaveRefusal.FOUND_AT, label)
                    if (at.isBefore(hs) || at.isAfter(he)) return SaveResult.Refused(SaveRefusal.FOUND_AT, label)
                }
                items += linkedMapOf("qty" to 1, "codeId" to code, "note" to fnote, "at" to at.format(TS))
            }
            val run0 = linkedMapOf<String, Any?>("type" to "run", "productId" to pid, "quantity" to h.good, "scrapQty" to h.scrap,
                "reworkQty" to h.rework, "scrapItems" to items)
            val co0 = linkedMapOf<String, Any?>("type" to "changeover", "durationSec" to coSec)
            val code = dt[dtCode]
            val dt0 = linkedMapOf<String, Any?>("type" to "downtime", "codeId" to dtCode, "code" to (code?.code ?: ""),
                "name" to (code?.name ?: ""), "durationSec" to dtSec, "note" to dtNote)

            // the first run / changeover / downtime are the page's fields; every other stored segment is kept as is
            val put = mutableMapOf("run" to false, "changeover" to false, "downtime" to false)
            val new = ArrayList<Any?>()
            for (s in segs) {
                val t = s.str("type", "run")
                if (put[t] == false) {
                    put[t] = true
                    when {
                        t == "run" -> new += run0
                        t == "changeover" && coSec > 0 -> new += co0
                        t == "downtime" && dtSec > 0 -> new += dt0
                    }
                    continue
                }
                new += plain(s)
            }
            if (put["run"] == false) new.add(0, run0)
            if (put["changeover"] == false && coSec > 0) new += co0
            if (put["downtime"] == false && dtSec > 0) new += dt0
            // CA-105 (web P3-283, David 24 Dec 2026): changeover + stops must fit the hour's working time - from the
            // block's start on, breaks taken out, as the server counts it and sends it with each hour. As there, an
            // hour saved as it stands is left alone; a server that sends no working time judges it itself.
            val lost = new.sumOf { lostSec(it) }
            val working = slot.get("availableSeconds")?.takeIf { it.isJsonPrimitive }?.let { runCatching { it.asInt }.getOrNull() }
            if (lost > 0 && working != null && lost > working && h != entryOf(slot)) {
                return SaveResult.Refused(SaveRefusal.OVER_HOUR, label, entered = (lost + 59) / 60, working = working / 60)
            }
            out += linkedMapOf("hourStart" to slot.str("hourStart"), "hourEnd" to slot.str("hourEnd"), "productId" to pid,
                "segments" to new, "note" to note, "flag" to slot.str("flag", "none"))
        }
        body["hours"] = out
        return SaveResult.Ok(body)
    }

    /** ppr_hour_slot_key: hours match at minute precision. */
    fun slotKey(hourStart: String): String = hourStart.take(16)

    /**
     * What the Hour board shows in an hour's fields (WORKBLOCK_API.md 9.2): the first run, changeover and downtime
     * segments, the note and the finds - the starting point of an edit, so a save sends back what was there.
     */
    fun entryOf(slot: JsonObject): HourEntry {
        val segs = slot.arr("segments").mapNotNull { it as? JsonObject }
        val run = segs.firstOrNull { it.str("type", "run") == "run" }
        val co = segs.firstOrNull { it.str("type") == "changeover" }
        val dt = segs.firstOrNull { it.str("type") == "downtime" }
        fun JsonObject.num(k: String): Double? = get(k)?.takeIf { it.isJsonPrimitive }?.let { p ->
            runCatching { p.asDouble }.getOrNull()?.takeIf { it.isFinite() } }
        return HourEntry(
            hourStart = slot.str("hourStart"),
            productId = run?.str("productId")?.ifEmpty { null } ?: slot.str("productId").ifEmpty { null },
            good = run?.num("quantity"),
            scrap = run?.num("scrapQty"),
            rework = run?.num("reworkQty"),
            changeoverMin = co?.num("durationSec")?.let { it / 60.0 },
            downtimeMin = dt?.num("durationSec")?.let { it / 60.0 },
            downtimeCodeId = dt?.str("codeId").orEmpty(),
            downtimeNote = dt?.str("note").orEmpty(),
            note = slot.str("note"),
            finds = run?.arr("scrapItems")?.mapNotNull { it as? JsonObject }.orEmpty()
                .map { ScrapFind(codeId = it.str("codeId"), note = it.str("note"), at = it.str("at")) },
        )
    }

    /** Seconds a segment takes from the hour: a changeover or a stop; a run takes none. */
    private fun lostSec(segment: Any?): Int {
        val s = segment as? Map<*, *> ?: return 0
        if (s["type"] != "changeover" && s["type"] != "downtime") return 0
        return (s["durationSec"] as? Number)?.toInt()?.coerceAtLeast(0) ?: 0
    }

    private fun inRange(v: Double?, max: Double) = v == null || (v.isFinite() && v >= 0 && v <= max)
    private fun String.cpLen() = codePointCount(0, length)

    private fun JsonObject.str(k: String, def: String = ""): String =
        get(k)?.takeIf { it.isJsonPrimitive }?.asString?.trim()?.ifEmpty { null } ?: def
    private fun JsonObject.bool(k: String): Boolean = get(k)?.takeIf { it.isJsonPrimitive }?.let {
        val p = it.asJsonPrimitive; if (p.isBoolean) p.asBoolean else p.asString == "1" || p.asString == "true"
    } ?: false
    private fun JsonObject.arr(k: String): JsonArray = get(k)?.takeIf { it.isJsonArray }?.asJsonArray ?: JsonArray()

    /** A kept segment, sent back as the server gave it (Gson tree -> plain maps / lists / values). */
    private fun plain(e: JsonElement): Any? = when {
        e.isJsonNull -> null
        e.isJsonObject -> e.asJsonObject.entrySet().associate { it.key to plain(it.value) }
        e.isJsonArray -> e.asJsonArray.map { plain(it) }
        e.asJsonPrimitive.isBoolean -> e.asBoolean
        e.asJsonPrimitive.isNumber -> e.asNumber.toDouble()
        else -> e.asString
    }
}
