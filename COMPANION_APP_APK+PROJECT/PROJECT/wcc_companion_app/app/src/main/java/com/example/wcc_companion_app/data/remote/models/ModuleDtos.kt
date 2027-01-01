package com.example.wcc_companion_app.data.remote.models

import com.google.gson.JsonObject

/*
 * Read models for the PPR / PPCL module menus (DR-01). Every field is nullable: Gson does
 * not apply Kotlin defaults, and these endpoints belong to other modules that evolve on
 * their own. Rows whose shape could not be checked against real data on the dev server
 * (PPR WorkBlocks, PPCL records — both tables empty there) stay JsonObject and are read
 * through [jsonText] / [jsonNumber], so an unexpected type yields "missing", never a crash.
 */

/** GET /api/ppr/auth.php and /api/ppcl/auth.php — who the module thinks is signed in. */
data class ModuleMeResponseDto(
    val status: String? = null,
    val user: ModuleUserDto? = null,
)

data class ModuleUserDto(
    val id: String? = null,
    val username: String? = null,
    val displayName: String? = null,
    val role: String? = null,
    val permissions: List<String>? = null,
    // PPR only (inc/ppr_core.php ppr_user_from_cmms_row): null projectIds = every project
    val projectIds: List<String>? = null,
    val allProjects: Boolean? = null,
    val noProjects: Boolean? = null,
)

// ── PPR ──

data class PprShiftsResponseDto(
    val status: String? = null,
    val shifts: List<PprShiftDto>? = null,
)

data class PprShiftDto(
    val id: String? = null,
    val name: String? = null,
    val code: String? = null,
    val startTime: String? = null,
    val endTime: String? = null,
    val crossesMidnight: Boolean? = null,
    val active: Boolean? = null,
    val breaks: List<PprBreakDto>? = null,
)

data class PprBreakDto(
    val id: String? = null,
    val name: String? = null,
    val startTime: String? = null,
    val endTime: String? = null,
)

/** GET /api/ppr/analytics.php?view=dashboard&businessDate&shiftId */
data class PprDashboardDto(
    val status: String? = null,
    val businessDate: String? = null,
    val shiftId: String? = null,
    val logs: List<JsonObject>? = null,
    val summary: PprDashboardSummaryDto? = null,
    val serverNow: String? = null,
)

data class PprDashboardSummaryDto(
    val openCount: Int? = null,
    val behindHours: Double? = null,
    val totalQty: Double? = null,
    val avgUph: Double? = null,
)

/** GET /api/ppr/analytics.php?view=handoff&businessDate&shiftId */
data class PprHandoffDto(
    val status: String? = null,
    val businessDate: String? = null,
    val shiftId: String? = null,
    val shiftName: String? = null,
    val summary: PprHandoffSummaryDto? = null,
    val downtimePareto: List<JsonObject>? = null,
    val issues: List<JsonObject>? = null,
    // CA-21: the shift's WorkBlocks, open first, voided left out (inc/ppr_analytics.php:387-471). Same row as
    // logs.php (inc/ppr_core.php:3437-3493): id, lineName, productName, projectName, status, startAt / endAt
    // ('Y-m-d H:i:s'), openedBy (CMMS user id), openedByName, signedByName, goodQuantity, scrapQuantity,
    // reworkQuantity, uph, band.
    val open: List<JsonObject>? = null,
    val closed: List<JsonObject>? = null,
)

/** CA-21: GET /api/ppr/schedule.php?businessDate&shiftId - the shift's plan (inc/ppr_schedule.php:402-425). Rows:
 *  lineId, lineCode, lineName, productId, productName, productCode, expectedQty, sortOrder, source ("planner" |
 *  "retro"), hourQty [per hour from the shift start, may be empty], notes. Not scoped: every line. */
data class PprScheduleDto(
    val status: String? = null,
    val businessDate: String? = null,
    val shiftId: String? = null,
    val rows: List<JsonObject>? = null,
)

/** CA-21: GET /api/ppr/schedule.php?action=dayStatus&businessDate (inc/ppr_schedule.php:358-375). Lines the
 *  viewer may see: id, code, name, shifts {"<shiftId>": {status, source, expected, good, on}} - status compares
 *  the plan with CLOSED output only (inc/ppr_core.php:2471-2512, 2604-2625). */
data class PprDayStatusDto(
    val status: String? = null,
    val businessDate: String? = null,
    val lines: List<JsonObject>? = null,
)

data class PprHandoffSummaryDto(
    val openBlocks: Int? = null,
    val closedBlocks: Int? = null,
    val goodQuantity: Double? = null,
    val scrapQuantity: Double? = null,
    val changeoverMin: Double? = null,
    val downtimeMin: Double? = null,
    val quality: Double? = null,
)

/** GET /api/ppr/lines.php - rows: id, code, name, active, projectName, cmmsLineId (api/ppr/lines.php:38-50). */
data class PprLinesDto(
    val status: String? = null,
    val lines: List<JsonObject>? = null,
)

/** GET /api/ppr/products.php?q - rows ppr_product_row (inc/ppr_core.php:3203): id, name, code, label, targetUphMin/Max, projectName. */
data class PprProductsDto(
    val status: String? = null,
    val products: List<JsonObject>? = null,
    val count: Int? = null,
)

// ── PPCL ──

/** GET /api/ppcl/records.php — each record is its registered payload. */
data class PpclRecordsDto(
    val status: String? = null,
    val records: List<JsonObject>? = null,
    val count: Int? = null,
)

/** GET /api/ppcl/analytics.php?view=oos */
data class PpclOosDto(
    val status: String? = null,
    val summary: PpclOosSummaryDto? = null,
    val recentOos: List<JsonObject>? = null,
)

/** The server's maximum (api/ppcl/analytics.php:17-21: 1-500, default 100). */
const val PPCL_BREAKDOWN_LIMIT = 500

/** CA-22: GET /api/ppcl/analytics.php?view=by-line|by-process&from&limit (api/ppcl/analytics.php:77, 85, 126-133).
 *  byLine: lineId, lineName, total, pass, fail, voided, oos. byProcess: processId, processName, total, pass, fail,
 *  oos. "oos" counts FAILED records (line 102), not out-of-limit values. The limit applies before counting. */
data class PpclBreakdownDto(
    val status: String? = null,
    val summary: PpclOosSummaryDto? = null,
    val byLine: List<JsonObject>? = null,
    val byProcess: List<JsonObject>? = null,
)

data class PpclOosSummaryDto(
    val recordsScanned: Int? = null,
    val pass: Int? = null,
    val fail: Int? = null,
    val voided: Int? = null,
    val oosFlags: Int? = null,
    val passRatePct: Double? = null,
)

/** A text field at a dotted path ("hierarchy.processName"), or null if absent / not a primitive. */
fun JsonObject.jsonText(path: String): String? {
    var node: com.google.gson.JsonElement = this
    for (key in path.split('.')) {
        if (!node.isJsonObject) return null
        node = node.asJsonObject.get(key) ?: return null
    }
    if (!node.isJsonPrimitive) return null
    return runCatching { node.asString }.getOrNull()?.trim()?.takeIf { it.isNotEmpty() }
}

/** A number field at a dotted path, or null if absent / not numeric. */
fun JsonObject.jsonNumber(path: String): Double? = jsonText(path)?.toDoubleOrNull()
