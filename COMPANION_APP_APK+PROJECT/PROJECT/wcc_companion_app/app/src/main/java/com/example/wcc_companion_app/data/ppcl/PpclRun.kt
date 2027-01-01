package com.example.wcc_companion_app.data.ppcl

import com.google.gson.JsonArray
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import java.time.LocalDateTime
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter

/**
 * CA-22: one checklist being filled on the phone - kept as a draft until it is registered (the server keeps no draft
 * for a phone: api/ppcl/drafts.php is shared studio drafts only). [id] is the record's id on the server: a resend of
 * the same registration is answered 409 "already registered" instead of making a second record (:1816-1821).
 */
data class PpclRun(
    val id: String,
    val configId: String,
    val lineId: String,
    /** server wall time when the person started (Europe/Bucharest) */
    val startedAt: LocalDateTime,
    /** setId -> paramId -> reading */
    val readings: Map<String, Map<String, PpclReading>> = emptyMap(),
    val batch: String = "",
    val shift: String = "",
    val notes: String = "",
    val reaction: String = "",
    /** setId -> the filler's drawing (PNG data URL), for must-sign sets */
    val setSignatures: Map<String, String> = emptyMap(),
    /** the record's sign-off (PNG data URL), when the configuration asks it (store.php "recordSignature", CA-66) */
    val recordSignature: String? = null,
) {
    fun reading(setId: String, paramId: String): PpclReading = readings[setId]?.get(paramId) ?: PpclReading()

    fun with(setId: String, paramId: String, r: PpclReading): PpclRun =
        copy(readings = readings + (setId to (readings[setId].orEmpty() + (paramId to r))))

    fun toJson(): JsonObject = JsonObject().apply {
        addProperty("id", id); addProperty("configId", configId); addProperty("lineId", lineId)
        addProperty("startedAt", startedAt.toString())
        add("readings", JsonObject().apply {
            readings.forEach { (set, ps) ->
                add(set, JsonObject().apply { ps.forEach { (pid, r) -> add(pid, readingJson(r)) } })
            }
        })
        addProperty("batch", batch); addProperty("shift", shift); addProperty("notes", notes); addProperty("reaction", reaction)
        add("setSignatures", JsonObject().apply { setSignatures.forEach { (k, v) -> addProperty(k, v) } })
        recordSignature?.let { addProperty("recordSignature", it) }
    }

    private fun readingJson(r: PpclReading) = JsonObject().apply {
        addProperty("value", r.value); addProperty("checked", r.checked); addProperty("comment", r.comment)
        add("samples", JsonArray().apply { r.samples.forEach { add(it) } })
    }

    companion object {
        /** The shift names a configuration without its own schedule offers (inc/ppcl_execute.php:50). */
        val DEFAULT_SHIFTS = listOf("Day", "Evening", "Night", "A", "B", "C")

        fun fromJson(o: JsonObject): PpclRun? = runCatching {
            PpclRun(
                id = o.str("id")!!, configId = o.str("configId")!!, lineId = o.str("lineId")!!,
                startedAt = LocalDateTime.parse(o.str("startedAt")!!),
                readings = o.get("readings").obj()?.entrySet()?.associate { (set, ps) ->
                    set to ps.obj()!!.entrySet().associate { (pid, r) ->
                        val ro = r.obj()!!
                        pid to PpclReading(ro.raw("value").orEmpty(), ro.arr("samples").map { it.asString }, ro.bool("checked"), ro.raw("comment").orEmpty())
                    }
                }.orEmpty(),
                batch = o.raw("batch").orEmpty(), shift = o.raw("shift").orEmpty(), notes = o.raw("notes").orEmpty(), reaction = o.raw("reaction").orEmpty(),
                setSignatures = o.get("setSignatures").obj()?.entrySet()?.associate { (k, v) -> k to v.asString }.orEmpty(),
                recordSignature = o.raw("recordSignature"),
            )
        }.getOrNull()

        fun fromJson(text: String): PpclRun? = runCatching { JsonParser.parseString(text).asJsonObject }.getOrNull()?.let(::fromJson)
    }
}

/** CA-22: what is still missing before a checklist can be registered - the server's own sign-off rules, in order. */
object PpclRegister {

    sealed interface Missing {
        data class Reading(val setId: String, val paramId: String, val problem: PpclJudge.Problem) : Missing
        /** out of limits: an engineer's approval (asked from this phone, X-10) must be granted first */
        data class Approval(val setId: String, val paramId: String) : Missing
        data object Batch : Missing
        data object Reaction : Missing
        data class SetSignature(val setId: String) : Missing
        /** CA-65: a configuration checked per shift needs one of its own shifts */
        data object Shift : Missing
        /** CA-65: the shift is not one of this configuration's (a draft from before, or the list changed) */
        data object ShiftNotListed : Missing
        /** CA-66: the configuration asks for the record's sign-off */
        data object RecordSignature : Missing
    }

    /** Each parameter judged on the run's line (the line's own limits), set by set. */
    fun judged(config: PpclConfig, run: PpclRun): Map<String, Map<String, PpclJudge.Result>> =
        config.sets.associate { s -> s.id to s.params.associate { p -> p.id to PpclJudge.judge(config.effective(p, run.lineId), run.reading(s.id, p.id)) } }

    /**
     * What the server would refuse (inc/ppcl_execute.php: judge errors, needApproval, batch, reaction when FAIL, must-sign
     * sets). [approved] = (setId, paramId, approvalValue) granted through X-10 - the server finds them itself.
     */
    fun missing(config: PpclConfig, run: PpclRun, approved: Set<Triple<String, String, String>>): List<Missing> {
        val out = ArrayList<Missing>()
        val j = judged(config, run)
        config.sets.forEach { s ->
            s.params.forEach { p ->
                val r = j[s.id]!![p.id]!!
                when {
                    r.problem != null -> out += Missing.Reading(s.id, p.id, r.problem)
                    r.needsApproval && Triple(s.id, p.id, r.approvalValue!!) !in approved -> out += Missing.Approval(s.id, p.id)
                }
            }
        }
        if (run.batch.isBlank()) out += Missing.Batch
        // the server's order and comparison (ppcl_exe_signoff_check): a name off the list, or none where one is required
        val shift = run.shift.trim()
        if (shift.isNotEmpty() && shift !in config.shifts) out += Missing.ShiftNotListed
        if (shift.isEmpty() && config.shiftScheduled) out += Missing.Shift
        if (PpclJudge.overall(j.values.flatMap { it.values }) == PpclJudge.Status.FAIL && run.reaction.isBlank()) out += Missing.Reaction
        config.sets.filter { it.mustSign && run.setSignatures[it.id].isNullOrBlank() }.forEach { out += Missing.SetSignature(it.id) }
        if (config.recordSignature && run.recordSignature.isNullOrBlank()) out += Missing.RecordSignature
        return out
    }

    /** CA-69: a registration the server accepted above the configuration's daily limit. */
    data class OverRate(val recordNumber: String, val count: Int, val limit: Int)

    /**
     * CA-69: the server's 201 answer {status, record: {..., overRate?}, recordNumber, ...} (api/ppcl/records.php,
     * inc/ppcl_execute.php:1418) - "overRate" is in the record, and only when it is flagged. The limit is a count
     * times an allowance (1..10, may be 1.5): shown whole, rounded down (7 of 4.5 reads "7 of 4").
     */
    fun overRate(answer: JsonObject?): OverRate? = runCatching {
        val record = answer?.get("record")?.takeIf { it.isJsonObject }?.asJsonObject
        val o = (record?.get("overRate") ?: answer?.get("overRate"))?.takeIf { it.isJsonObject }?.asJsonObject ?: return null
        if (o.get("flagged")?.takeIf { it.isJsonPrimitive }?.asBoolean == false) return null
        val count = o.get("count")?.asDouble?.toInt() ?: return null
        val limit = o.get("limit")?.asDouble?.let { kotlin.math.floor(it).toInt() } ?: return null
        val number = answer?.get("recordNumber")?.takeIf { it.isJsonPrimitive }?.asString
            ?: record?.get("recordNumber")?.takeIf { it.isJsonPrimitive }?.asString ?: ""
        OverRate(number, count, limit)
    }.getOrNull()

    private val ISO = DateTimeFormatter.ofPattern("yyyy-MM-dd'T'HH:mm:ssXXX")

    /** The server's wall clock (Europe/Bucharest) with its offset and no fraction (a 7+ digit fraction is refused). */
    fun iso(t: LocalDateTime, zone: ZoneId = SERVER_ZONE): String = OffsetDateTime.of(t, zone.rules.getOffset(t)).format(ISO)

    val SERVER_ZONE: ZoneId = ZoneId.of("Europe/Bucharest")

    /**
     * POST /api/ppcl/records.php (inc/ppcl_execute.php:1617-1740): readings by set id, numbers as strings, samples in
     * order; the X-10 approvals are found by the server (nothing in `approvals`, no approver drawings - they would
     * replace the engineer's own).
     */
    fun body(config: PpclConfig, run: PpclRun, completedAt: LocalDateTime): JsonObject = JsonObject().apply {
        addProperty("id", run.id)
        addProperty("processId", config.id)
        addProperty("lineId", run.lineId)
        config.revision?.let { addProperty("configRevision", it) }
        add("readings", JsonObject().apply {
            config.sets.forEach { s ->
                add(s.id, JsonObject().apply {
                    s.params.forEach { p ->
                        val r = run.reading(s.id, p.id)
                        add(p.id, JsonObject().apply {
                            when {
                                p.type == PpclType.CHECKBOX -> addProperty("value", r.checked)
                                p.type == PpclType.NUMBER && p.sampleCount > 1 -> {
                                    addProperty("value", "")
                                    add("samples", JsonArray().apply { (0 until p.sampleCount).forEach { i -> add(r.samples.getOrNull(i).orEmpty().trim()) } })
                                }
                                p.type == PpclType.NUMBER -> addProperty("value", r.value.trim())
                                else -> addProperty("value", r.value)
                            }
                            if (r.comment.isNotBlank()) addProperty("comment", r.comment.trim())
                        })
                    }
                })
            }
        })
        add("approvals", JsonObject())
        add("meta", JsonObject().apply {
            addProperty("batch", run.batch.trim())
            addProperty("shift", run.shift.trim())
            addProperty("notes", run.notes.trim())
            addProperty("reaction", run.reaction.trim())
            addProperty("startedAt", iso(run.startedAt))
            addProperty("completedAt", iso(completedAt))
        })
        val signed = config.sets.filter { it.mustSign }.mapNotNull { s -> run.setSignatures[s.id]?.let { s.id to it } }
        if (signed.isNotEmpty()) add("setSignatures", JsonObject().apply { signed.forEach { (k, v) -> addProperty(k, v) } })
        // CA-66: only where the configuration asks for it (a drawing left from an earlier revision is not sent)
        if (config.recordSignature) run.recordSignature?.takeIf { it.isNotBlank() }?.let { addProperty("signature", it) }
    }
}
