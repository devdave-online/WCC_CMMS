package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.ManualSkillDto
import com.example.wcc_companion_app.data.remote.models.TeamMemberDto
import com.example.wcc_companion_app.data.remote.models.jsonNumber
import com.example.wcc_companion_app.data.remote.models.jsonText
import com.example.wcc_companion_app.ui.theme.localTitle
import com.google.gson.JsonObject
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import kotlin.math.abs

/**
 * Profile's card for the module the app is in (CA-19): what this account may do there, in the
 * server's own words. Public because MmmLayout (public, generic) carries it to the Profile view.
 */
data class ModuleAccessView(
    val title: String,
    val role: String?,
    val abilities: List<String>,
    val scope: String?,
    val message: String?,
)

/**
 * My Shift when it follows the module, and the machine RACI by scan (companion CA-19). Pure rules
 * over the rows the server already sends - no fetching here, so every rule is unit-tested on the
 * server's exact shapes (inc/ppr_core.php ppr_log_row, inc/ppcl_execute.php record payload,
 * api/companion/profile_achievements.php manual_skills, api/get_team.php?equip_id).
 */
internal object ModuleShift {

    // ── certificates (PCM): the server's own judgement, never re-derived here ──

    /** A certificate that needs attention. [days] is negative once expired (the server's sign). */
    data class CertAlert(
        val name: String,
        val expired: Boolean,
        val days: Int?,
        val label: String,
        val expiry: String?,
    )

    /**
     * Expired first (longest overdue first), then expiring (soonest first). "expiring" is decided by
     * the server against PCM's configured warning period; valid and no-expiry certificates never show.
     */
    fun certAlerts(skills: List<ManualSkillDto>?): List<CertAlert> =
        skills.orEmpty().mapNotNull { m ->
            when (m.state.orEmpty().lowercase()) {
                "expired", "expiring" -> CertAlert(
                    name = m.name.orEmpty().ifBlank { ModuleText.s(R.string.mod_cert) },
                    expired = m.state.equals("expired", ignoreCase = true),
                    days = m.days,
                    label = certLine(m),
                    expiry = m.expiry_date?.takeIf { it.isNotBlank() },
                )
                else -> null
            }
        }.sortedWith(compareBy<CertAlert>({ !it.expired }, { it.days ?: Int.MAX_VALUE }, { it.name.lowercase() }))

    /**
     * A certificate's line in the app's language, from the state and days the server judged: its `label` says
     * the same in the server's language. A state this app doesn't know yet keeps that label.
     */
    fun certLine(m: ManualSkillDto): String = when (m.state.orEmpty().lowercase()) {
        "none" -> ModuleText.s(R.string.ui_profile_cert_no_expiry)
        "valid" -> m.expiry_date?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.mod_cert_valid_until, certDay(it)) } ?: m.label.orEmpty()
        "expired" -> when (val ago = m.days?.let { abs(it) }) {
            null -> ModuleText.s(R.string.mod_cert_expired)
            1 -> ModuleText.s(R.string.mod_cert_expired_ago_one)
            else -> ModuleText.s(R.string.mod_cert_expired_ago_many, ago)
        }
        "expiring" -> when (val left = m.days) {
            null -> ModuleText.s(R.string.mod_cert_expiring)
            0 -> ModuleText.s(R.string.mod_cert_expires_today)
            1 -> ModuleText.s(R.string.mod_cert_expires_in_one)
            else -> ModuleText.s(R.string.mod_cert_expires_in_many, left)
        }
        else -> m.label.orEmpty()
    }

    /** "10 Nov 2026" as on the web, the month in the current language; a date it can't read stays as sent. */
    private fun certDay(date: String): String =
        runCatching { LocalDate.parse(date.trim().take(10)).format(DateTimeFormatter.ofPattern("d MMM yyyy")) }.getOrDefault(date)

    // ── PPR: the open WorkBlocks of the running shift (analytics dashboard rows) ──

    data class Block(
        val id: String,
        val line: String,
        val product: String?,
        val good: Double?,
        val scrap: Double?,
        val openedBy: String?,
        val startAt: String?,
        val lineId: String? = null,
    )

    data class PprFloor(val mine: List<Block>, val others: List<Block>)

    /**
     * Splits the shift's open WorkBlocks into mine and the rest. "Mine" = opened by this account:
     * `openedBy` is the CMMS user id as a string (ppr_logs.php insert, $actor['id']). With no id
     * known nothing is mine - a name match could claim a namesake's block.
     */
    fun pprFloor(logs: List<JsonObject>?, myUserId: String?): PprFloor {
        val blocks = logs.orEmpty()
            .filter { (it.jsonText("status") ?: "open").equals("open", ignoreCase = true) && it.jsonText("voided") != "true" }
            .mapIndexed { i, l ->
                l to Block(
                    id = l.jsonText("id") ?: "blk-$i",
                    line = l.jsonText("lineName") ?: l.jsonText("lineId") ?: ModuleText.s(R.string.mod_line),
                    product = l.jsonText("productName"),
                    good = l.jsonNumber("goodQuantity") ?: l.jsonNumber("totalQuantity"),
                    scrap = l.jsonNumber("scrapQuantity"),
                    openedBy = l.jsonText("openedByName"),
                    startAt = l.jsonText("startAt"),
                    lineId = l.jsonText("lineId"),
                )
            }
        val me = myUserId?.trim()?.takeIf { it.isNotEmpty() }
        val (mine, others) = blocks.partition { (l, _) -> me != null && l.jsonText("openedBy") == me }
        return PprFloor(mine.map { it.second }, others.map { it.second })
    }

    // ── PPCL: today's checklists (records.php payloads) ──

    data class Rec(
        val id: String,
        val process: String,
        val number: String?,
        val line: String?,
        val status: String?,
        val at: String?,
        val lot: String? = null,
    )

    data class PpclDay(val mine: List<Rec>, val total: Int, val fail: Int)

    /** One record payload as a row (inc/ppcl_execute.php keys; batchOrLot only on older shapes). */
    fun rec(r: JsonObject, i: Int): Rec = Rec(
        id = r.jsonText("id") ?: r.jsonText("recordNumber") ?: "rec-$i",
        process = r.jsonText("hierarchy.processName") ?: r.jsonText("processName") ?: ModuleText.s(R.string.mod_checklist),
        number = r.jsonText("recordNumber"),
        line = r.jsonText("productionLineName"),
        status = r.jsonText("overallStatus")?.uppercase(),
        at = recordTime(r),
        lot = r.jsonText("batchOrLotNumber") ?: r.jsonText("batchOrLot"),
    )

    /** records.php?q rows, voided ones left out (the server already excludes them unless asked). */
    fun records(rows: List<JsonObject>?): List<Rec> =
        rows.orEmpty().filter { it.jsonText("voided") != "true" }.mapIndexed { i, r -> rec(r, i) }

    /** The record's completion time. Both registration paths write `timestamp` (inc/ppcl_execute.php:1353);
     *  completedAt exists only on analytics rows, createdAt is the server's registration time. */
    fun recordTime(r: JsonObject): String? =
        r.jsonText("completedAt") ?: r.jsonText("timestamp") ?: r.jsonText("createdAt")

    /**
     * Today's registered checklists, and the ones this account filled in or registered (by id;
     * by username only when the record carries no id - records imported before ids existed).
     */
    fun ppclDay(records: List<JsonObject>?, today: LocalDate, myUserId: String?, myUsername: String?): PpclDay {
        val day = today.toString()
        val todays = records.orEmpty().filter { recordTime(it)?.take(10) == day && it.jsonText("voided") != "true" }
        val id = myUserId?.trim()?.takeIf { it.isNotEmpty() }
        val user = myUsername?.trim()?.lowercase()?.takeIf { it.isNotEmpty() }
        fun isMine(r: JsonObject): Boolean {
            val ids = listOfNotNull(r.jsonText("filledByUserId"), r.jsonText("registeredByUserId"))
            if (ids.isNotEmpty()) return id != null && id in ids
            val names = listOfNotNull(r.jsonText("filledByUsername"), r.jsonText("registeredByUsername"), r.jsonText("createdByUsername"))
                .map { it.lowercase() }
            return user != null && user in names
        }
        val mine = todays.filter(::isMine).mapIndexed { i, r -> rec(r, i) }
        return PpclDay(
            mine = mine,
            total = todays.size,
            fail = todays.count { it.jsonText("overallStatus").equals("FAIL", ignoreCase = true) },
        )
    }

    // ── PCM: who is responsible for a machine (get_team.php?equip_id) ──

    data class RaciPerson(val name: String, val badge: String?, val raci: String, val rank: Int)

    sealed interface RaciView {
        val machine: String
        data class Loading(override val machine: String) : RaciView
        data class Ready(override val machine: String, val people: List<RaciPerson>) : RaciView
        data class Failed(override val machine: String, val message: String) : RaciView
    }

    /**
     * The R and A people, closest to the machine first (the server's rank), R before A at the same
     * rank. Rows from several audiences are merged by badge (else name), keeping the closest mark.
     */
    fun raci(rows: List<TeamMemberDto>?): List<RaciPerson> =
        rows.orEmpty()
            .filter { it.raci == "R" || it.raci == "A" }
            .map { RaciPerson(it.full_name.orEmpty().ifBlank { it.badge_number.orEmpty() }, it.badge_number, it.raci!!, it.raci_rank ?: Int.MAX_VALUE) }
            .filter { it.name.isNotBlank() }
            .groupBy { it.badge?.takeIf { b -> b.isNotBlank() } ?: it.name.lowercase() }
            .map { (_, same) -> same.minWith(compareBy({ it.rank }, { it.raci != "R" })) }
            .sortedWith(compareBy({ it.rank }, { it.raci != "R" }, { it.name.lowercase() }))

    // ── Search in PPR: lines, products, and a scanned machine's line ──

    data class LineRow(val id: String, val name: String, val code: String?, val project: String?, val cmmsLineId: String?)

    data class ProductRow(val id: String, val label: String, val uph: String?)

    /** What a PPR search shows; [focus] = one line (picked, or a scanned machine's) and what is open on it. */
    data class LineFocus(val title: String, val lines: List<LineRow>, val blocks: List<Block>, val note: String? = null)

    data class SearchView(
        val loading: Boolean = false,
        val error: String? = null,
        val lines: List<LineRow> = emptyList(),
        val products: List<ProductRow> = emptyList(),
        val records: List<Rec> = emptyList(),
        val focus: LineFocus? = null,
        val note: String? = null,
    )

    /** api/ppr/lines.php rows; inactive lines left out (the logging page hides them too). */
    fun lineRows(rows: List<JsonObject>?): List<LineRow> =
        rows.orEmpty().filter { it.jsonText("active") != "false" }.mapNotNull { r ->
            val id = r.jsonText("id") ?: return@mapNotNull null
            LineRow(id, r.jsonText("name") ?: r.jsonText("code") ?: id, r.jsonText("code"), r.jsonText("projectName"), r.jsonText("cmmsLineId"))
        }

    fun linesMatching(lines: List<LineRow>, q: String): List<LineRow> {
        val t = q.trim().lowercase()
        if (t.length < 2) return emptyList()
        return lines.filter { l -> listOfNotNull(l.name, l.code, l.project).any { t in it.lowercase() } }
    }

    /** PPR lines linked to a CMMS line: ppr_lines.cmms_line_id is text holding equipment.line_id. */
    fun linesForCmmsLine(lines: List<LineRow>, cmmsLineId: Int?): List<LineRow> =
        if (cmmsLineId == null) emptyList()
        else lines.filter { it.cmmsLineId?.trim()?.toDoubleOrNull()?.toInt() == cmmsLineId }

    /** The scanned machine's CMMS line (equipment.line_id in the scan lookup's raw row). */
    fun cmmsLineOf(hits: List<Pair<String?, Map<String, Any?>?>>): Int? {
        val eq = hits.firstOrNull { it.first == "equipment" }?.second ?: return null
        return when (val v = eq["line_id"]) {
            is Number -> v.toInt()
            is String -> v.trim().toDoubleOrNull()?.toInt()
            else -> null
        }?.takeIf { it > 0 }
    }

    /** The open WorkBlocks of this shift on these lines (the dashboard rows My Shift already holds). */
    fun blocksOn(logs: List<JsonObject>?, lineIds: Set<String>): List<Block> =
        pprFloor(logs, null).others.filter { it.lineId != null && it.lineId in lineIds }

    /** api/ppr/products.php rows: the server's PN-first label, and the target rate when set. */
    fun productRows(rows: List<JsonObject>?): List<ProductRow> = rows.orEmpty().mapNotNull { p ->
        val id = p.jsonText("id") ?: return@mapNotNull null
        val min = p.jsonNumber("targetUphMin")
        val max = p.jsonNumber("targetUphMax")
        val uph = when {
            min != null && max != null -> ModuleText.s(R.string.mod_uph_range, ModuleRailItems.num(min), ModuleRailItems.num(max))
            min != null -> ModuleText.s(R.string.mod_uph_min, ModuleRailItems.num(min))
            max != null -> ModuleText.s(R.string.mod_uph_max, ModuleRailItems.num(max))
            else -> null
        }
        ProductRow(id, p.jsonText("label") ?: p.jsonText("name") ?: p.jsonText("code") ?: id, uph)
    }

    // ── Profile: module access (GET /api/ppr/auth.php, /api/ppcl/auth.php) ──

    /** The server's own labels and order - inc/pcm_permissions.php:224-254 (the one permission list, DR-04). */
    private val PERMISSION_LABELS = linkedMapOf(
        "ppr.view" to R.string.mod_perm_ppr_view,
        "ppr.execute" to R.string.mod_perm_ppr_execute,
        "ppr.supervise" to R.string.mod_perm_ppr_supervise,
        "ppr.blocks.others" to R.string.mod_perm_ppr_blocks_others,
        "ppr.reports" to R.string.mod_perm_ppr_reports,
        "ppr.config.view" to R.string.mod_perm_ppr_config_view,
        "ppr.config.edit" to R.string.mod_perm_ppr_config_edit,
        "ppr.audit.view" to R.string.mod_perm_ppr_audit_view,
        "ppr.settings" to R.string.mod_perm_ppr_settings,
        "ppr.planning" to R.string.mod_perm_ppr_planning,
        "ppr.integrations" to R.string.mod_perm_ppr_integrations,
        "ppr.data" to R.string.mod_perm_ppr_data,
        "ppr.manage" to R.string.mod_perm_ppr_manage,
        "ppcl.view" to R.string.mod_perm_ppcl_view,
        "ppcl.execute" to R.string.mod_perm_ppcl_execute,
        "ppcl.records.view" to R.string.mod_perm_ppcl_records_view,
        "ppcl.records.print" to R.string.mod_perm_ppcl_records_print,   // CA-110 / web OP-111
        "ppcl.records.void" to R.string.mod_perm_ppcl_records_void,
        "ppcl.coverage.view" to R.string.mod_perm_ppcl_coverage_view,
        "ppcl.config.view" to R.string.mod_perm_ppcl_config_view,
        "ppcl.config.edit" to R.string.mod_perm_ppcl_config_edit,
        "ppcl.config.delete" to R.string.mod_perm_ppcl_config_delete,
        "ppcl.audit.view" to R.string.mod_perm_ppcl_audit_view,
        "ppcl.override.approve" to R.string.mod_perm_ppcl_override_approve,
        "ppcl.integrations" to R.string.mod_perm_ppcl_integrations,
        "ppcl.data" to R.string.mod_perm_ppcl_data,
        "ppcl.settings" to R.string.mod_perm_ppcl_settings,   // CA-55 / web OP-99 M
        "ppcl.manage" to R.string.mod_perm_ppcl_manage,
    )

    /** This module's permissions as the server words them; a key the app doesn't know yet shows as-is, last. */
    fun abilities(permissions: List<String>?, moduleCode: String): List<String> {
        val mine = permissions.orEmpty().map { it.trim() }.filter { it.startsWith("$moduleCode.") }.toSet()
        val known = PERMISSION_LABELS.filter { (k, _) -> k in mine }.map { ModuleText.s(it.value) }
        val unknown = mine.filter { it !in PERMISSION_LABELS }.sorted()
        return known + unknown
    }

    /** Null outside PPR / PPCL: CMMS and PCM have no module "who am I" (PCM's Profile is its own record). */
    fun accessView(module: com.example.wcc_companion_app.ui.theme.WccModule, answer: Fetched<com.example.wcc_companion_app.data.remote.models.ModuleMeResponseDto>?): ModuleAccessView? {
        val code = when (module) {
            com.example.wcc_companion_app.ui.theme.WccModule.PPR -> "ppr"
            com.example.wcc_companion_app.ui.theme.WccModule.PPCL -> "ppcl"
            else -> return null
        }
        // the module's name in the app language (CA-17); .title is the English source
        val title = ModuleText.s(R.string.mod_access_title, module.localTitle.uppercase())
        return when (answer) {
            null -> ModuleAccessView(title, null, emptyList(), null, ModuleText.s(R.string.mod_access_checking))
            is Fetched.Failed -> ModuleAccessView(title, null, emptyList(), null,
                ModuleRailItems.failed("access", ModuleText.s(R.string.mod_what_access, code.uppercase()), answer).message)
            is Fetched.Ok -> {
                val u = answer.value.user
                val abilities = abilities(u?.permissions, code)
                val scope = if (code != "ppr") null else when {
                    u?.allProjects == true -> ModuleText.s(R.string.mod_access_all_projects)
                    u?.noProjects == true -> ModuleText.s(R.string.mod_access_no_project)
                    else -> u?.projectIds?.size?.let { if (it == 1) ModuleText.s(R.string.mod_access_one_project) else ModuleText.s(R.string.mod_access_n_projects, it) }
                }
                ModuleAccessView(
                    title = title,
                    role = u?.role?.takeIf { it.isNotBlank() }?.replace('_', ' ')?.replaceFirstChar { it.uppercase() },
                    abilities = abilities,
                    scope = scope,
                    message = if (abilities.isEmpty()) ModuleText.s(R.string.mod_access_none, code.uppercase()) else null,
                )
            }
        }
    }

    /** The machine in a scan lookup: the first equipment hit's id and name (Gson gives numbers as Double). */
    fun machineOf(hits: List<Pair<String?, Map<String, Any?>?>>): Pair<Int, String>? {
        val eq = hits.firstOrNull { it.first == "equipment" }?.second ?: return null
        val id = when (val v = eq["equip_id"]) {
            is Number -> v.toInt()
            is String -> v.trim().toDoubleOrNull()?.toInt()
            else -> null
        } ?: return null
        if (id <= 0) return null
        val name = (eq["equip_name"] as? String)?.takeIf { it.isNotBlank() } ?: ModuleText.s(R.string.mod_machine_n, id)
        return id to name
    }
}
