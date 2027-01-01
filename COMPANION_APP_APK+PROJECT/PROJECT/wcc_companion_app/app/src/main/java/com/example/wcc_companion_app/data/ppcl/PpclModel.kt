package com.example.wcc_companion_app.data.ppcl

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.google.gson.JsonArray
import com.google.gson.JsonElement
import com.google.gson.JsonObject

/**
 * CA-22: PPCL configurations as the phone runs them - read from GET /api/ppcl/store.php and shaped exactly as the
 * server shapes them before judging (inc/ppcl_execute.php:245-309 sets and parameters, :381-398 a line's limits).
 * The server stays the judge; the phone mirrors it to colour the readings and to say what is missing.
 */
enum class PpclType(val wire: String) {
    NUMBER("number"), TEXT("text"), TEXTAREA("textarea"), SELECT("select"), CHECKBOX("checkbox"),
    YESNO("yesno"), DATE("date"), TIME("time"), DATETIME("datetime-local");

    companion object {
        /** Anything the server does not know is text (inc/ppcl_execute.php:250-251). */
        fun of(s: String?): PpclType = entries.firstOrNull { it.wire == s?.trim() } ?: TEXT
    }
}

data class PpclParam(
    val id: String,
    val label: String,
    val type: PpclType,
    val required: Boolean,
    val unit: String = "",
    val min: Double? = null,
    val max: Double? = null,
    val step: Double? = null,
    /** 1..20, only numbers take more than one (inc/ppcl_execute.php:268) */
    val sampleCount: Int = 1,
    val varLength: Int? = null,
    /** select only, kept as stored (compared untrimmed) */
    val options: List<String> = emptyList(),
    val helpText: String = "",
    val order: Int = 0,
)

data class PpclSet(val id: String, val name: String, val order: Int, val mustSign: Boolean, val params: List<PpclParam>)

data class PpclConfig(
    val id: String,
    val name: String,
    val revision: Int?,
    val assignedLineIds: List<String>,
    val sets: List<PpclSet>,
    /** lineId -> paramId -> the line's own limits (store.php lineParamOverrides) */
    val lineOverrides: Map<String, Map<String, JsonObject>> = emptyMap(),
    /**
     * CA-65: the shift names a record may carry (store.php "shifts".list = ppcl_exe_shifts()); [shiftScheduled] = the
     * configuration is checked per shift and names its own, and a record must name one. An older server sends no
     * "shifts": the studio's list, optional - as before.
     */
    val shifts: List<String> = PpclRun.DEFAULT_SHIFTS,
    val shiftScheduled: Boolean = false,
    /** CA-66: the record itself must be signed off (store.php "recordSignature"; a PNG of at most 200 KB). */
    val recordSignature: Boolean = false,
) {
    /** A parameter as it is judged on [lineId] (inc/ppcl_execute.php:381-398 ppcl_exe_effective). */
    fun effective(p: PpclParam, lineId: String): PpclParam {
        val o = lineOverrides[lineId]?.get(p.id) ?: return p
        return p.copy(
            min = o.num("min") ?: p.min,
            max = o.num("max") ?: p.max,
            step = o.num("step")?.takeIf { it > 0 } ?: p.step,
            unit = o.get("unit")?.takeIf { it.isJsonPrimitive && it.asJsonPrimitive.isString }?.asString?.takeIf { it.isNotEmpty() } ?: p.unit,
            required = o.get("required")?.takeIf { it.isJsonPrimitive && it.asJsonPrimitive.isBoolean }?.asBoolean ?: p.required,
        )
    }

    fun runsOn(line: PpclLine): Boolean = line.active && line.id in assignedLineIds
}

data class PpclLine(val id: String, val name: String, val code: String, val buildingId: String?, val active: Boolean) {
    /** The server writes a line as "name (code)" (inc/ppcl_execute.php:124-128). */
    val label: String get() = if (code.isNotBlank()) "$name ($code)" else name
}

data class PpclBuilding(val id: String, val name: String)

data class PpclStore(
    val buildings: List<PpclBuilding>,
    val lines: List<PpclLine>,
    val configs: List<PpclConfig>,
    /** store.php serverTime (ISO with offset) - the server's clock */
    val serverTime: String?,
) {
    /** The run page's line picker for a building: its active lines plus active lines with no building (:103-112). */
    fun linesOf(buildingId: String?): List<PpclLine> =
        lines.filter { it.active && (buildingId == null || it.buildingId == buildingId || it.buildingId == null) }

    fun configsOn(lineId: String): List<PpclConfig> {
        val line = lines.firstOrNull { it.id == lineId } ?: return emptyList()
        return configs.filter { it.runsOn(line) }
    }

    companion object {
        /** The answer of GET /api/ppcl/store.php ({status, store, serverTime}). */
        fun parse(answer: JsonObject): PpclStore? {
            val s = answer.get("store")?.takeIf { it.isJsonObject }?.asJsonObject ?: return null
            return PpclStore(
                buildings = s.arr("buildings").mapNotNull { (it as? JsonObject)?.let { b -> b.str("id")?.let { id -> PpclBuilding(id, b.str("name") ?: id) } } },
                lines = s.arr("productionLines").mapNotNull { (it as? JsonObject)?.let(::line) },
                configs = s.arr("processes").mapNotNull { (it as? JsonObject)?.let(::config) },
                serverTime = answer.str("serverTime"),
            )
        }

        private fun line(o: JsonObject): PpclLine? {
            val id = o.str("id") ?: return null
            return PpclLine(id, o.str("name") ?: id, o.str("code").orEmpty(), o.str("buildingId"), o.bool("active", default = true))
        }

        private fun config(o: JsonObject): PpclConfig? {
            val id = o.str("id") ?: return null
            return PpclConfig(
                id = id,
                name = o.str("name") ?: id,
                revision = o.num("revision")?.toInt(),
                assignedLineIds = o.arr("assignedLineIds").mapNotNull { e -> e.takeIf { it.isJsonPrimitive }?.asString },
                sets = sets(o),
                // an empty map arrives as [] (store.php:109, 121-125)
                lineOverrides = o.get("lineParamOverrides")?.takeIf { it.isJsonObject }?.asJsonObject?.entrySet()?.associate { (line, m) ->
                    line to (m.takeIf { it.isJsonObject }?.asJsonObject?.entrySet()?.mapNotNull { (pid, v) -> (v as? JsonObject)?.let { pid to it } }?.toMap().orEmpty())
                }.orEmpty(),
                shifts = shiftList(o) ?: PpclRun.DEFAULT_SHIFTS,
                shiftScheduled = shiftList(o) != null && (o.get("shifts") as? JsonObject)?.bool("scheduled") == true,
                recordSignature = o.bool("recordSignature"),
            )
        }

        /** CA-65: the names exactly as the server compares them (case and all); null = not sent or empty. */
        private fun shiftList(o: JsonObject): List<String>? = (o.get("shifts") as? JsonObject)?.arr("list")
            ?.mapNotNull { e -> e.takeIf { it.isJsonPrimitive }?.asString?.takeIf { it.isNotBlank() } }
            ?.distinct()?.takeIf { it.isNotEmpty() }

        /** inc/ppcl_execute.php:283-309: the stored sets in order, or one "Main checks" set of the flat list. */
        private fun sets(o: JsonObject): List<PpclSet> {
            val stored = o.get("parameterSets")?.takeIf { it.isJsonArray }?.asJsonArray
            if (stored == null || stored.size() == 0) {
                return listOf(PpclSet("main", ModuleText.s(R.string.mod_pc_main_checks), 0, false, params(o.arr("parameters"))))
            }
            return stored.mapIndexedNotNull { i, e ->
                val s = e as? JsonObject ?: return@mapIndexedNotNull null
                PpclSet(
                    id = s.str("id") ?: "set_$i",
                    name = s.str("name") ?: ModuleText.s(R.string.mod_pc_set_n, i + 1),
                    order = s.num("order")?.toInt() ?: i,
                    mustSign = s.bool("requireSignature"),
                    params = params(s.arr("parameters")),
                )
            }.sortedBy { it.order }
        }

        /** ppcl_exe_norm_param (:245-277), sorted by order. */
        private fun params(a: JsonArray): List<PpclParam> = a.mapIndexedNotNull { i, e ->
            val p = e as? JsonObject ?: return@mapIndexedNotNull null
            val id = p.str("id") ?: return@mapIndexedNotNull null
            val type = PpclType.of(p.raw("type"))
            PpclParam(
                id = id,
                label = p.str("label") ?: p.str("name") ?: id,
                type = type,
                required = p.bool("required"),
                unit = p.str("unit").orEmpty(),
                min = p.num("min"),
                max = p.num("max"),
                step = p.num("step")?.takeIf { it > 0 },
                sampleCount = if (type == PpclType.NUMBER) (p.num("sampleCount")?.toInt() ?: 1).coerceIn(1, 20) else 1,
                varLength = p.num("varLength")?.toInt()?.takeIf { it > 0 },
                options = p.arr("options").mapNotNull { o -> o.takeIf { it.isJsonPrimitive }?.asString?.takeIf { it.isNotEmpty() } },
                helpText = p.str("helpText").orEmpty(),
                order = p.num("order")?.toInt() ?: i,
            )
        }.sortedBy { it.order }
    }
}

// ── tolerant readers (the server stores numbers as numbers or numeric text; ppcl_exe_num :232-242) ──

internal fun JsonObject.raw(k: String): String? = get(k)?.takeIf { it.isJsonPrimitive }?.asString
internal fun JsonObject.str(k: String): String? = raw(k)?.trim()?.takeIf { it.isNotEmpty() }
internal fun JsonObject.num(k: String): Double? = get(k)?.takeIf { it.isJsonPrimitive }?.let { p ->
    runCatching { p.asString.trim().toDouble() }.getOrNull()?.takeIf { it.isFinite() }
}
internal fun JsonObject.bool(k: String, default: Boolean = false): Boolean = get(k)?.takeIf { it.isJsonPrimitive }?.asJsonPrimitive?.let {
    if (it.isBoolean) it.asBoolean else it.asString.trim().lowercase() in setOf("1", "true", "yes", "on")
} ?: default
internal fun JsonObject.arr(k: String): JsonArray = get(k)?.takeIf { it.isJsonArray }?.asJsonArray ?: JsonArray()
internal fun JsonElement.obj(): JsonObject? = takeIf { it.isJsonObject }?.asJsonObject
