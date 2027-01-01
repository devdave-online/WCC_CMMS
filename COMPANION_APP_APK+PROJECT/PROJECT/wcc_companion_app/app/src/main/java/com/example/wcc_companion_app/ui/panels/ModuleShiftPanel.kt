package com.example.wcc_companion_app.ui.panels

import com.example.wcc_companion_app.ui.modules.PpclRecordDetail
import com.example.wcc_companion_app.ui.theme.localTitle
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.R
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.example.wcc_companion_app.data.remote.models.AchievementsDataDto
import com.example.wcc_companion_app.data.remote.models.jsonNumber
import com.example.wcc_companion_app.data.remote.models.jsonText
import com.example.wcc_companion_app.ui.modules.Fetched
import com.example.wcc_companion_app.ui.modules.ModuleRailItems
import com.example.wcc_companion_app.ui.modules.ModuleShift
import com.example.wcc_companion_app.ui.modules.ModuleViewModel
import com.example.wcc_companion_app.ui.modules.PprShiftClock
import com.example.wcc_companion_app.ui.profile.ProfileViewModel
import com.example.wcc_companion_app.ui.theme.WccModule
import java.time.LocalDate
import java.time.LocalDateTime
import kotlin.math.roundToInt

// CA-27: the app's one status palette (the CMMS hues), so an expired certificate or a FAIL is the
// same red as an escalated ticket and a PASS the green of a closed one
private val Expired = com.example.wcc_companion_app.ui.theme.WccStatus.Red
private val Expiring = com.example.wcc_companion_app.ui.theme.WccStatus.Amber
private val Pass = com.example.wcc_companion_app.ui.theme.WccStatus.Green

/**
 * My Shift in PPR, PPCL and PCM (companion CA-19): the same panel and swipe as CMMS's, showing
 * what is yours in that module right now. Reads only - the rails' own fetches, refreshed when
 * the panel opens. CMMS keeps [MyShiftPanel].
 */
@Composable
internal fun ModuleShiftPanel(
    isDark: Boolean,
    module: WccModule,
    shift: ModuleViewModel.ShiftData,
    profileViewModel: ProfileViewModel,
    onRefresh: () -> Unit,
    onClose: () -> Unit,
) {
    val profile by profileViewModel.userProfile.collectAsState()
    val achievements by profileViewModel.achievements.collectAsState()
    val achievementsError by profileViewModel.achievementsError.collectAsState()
    LaunchedEffect(Unit) {
        profileViewModel.refresh()
        onRefresh()
    }
    val userName = profile?.get("username")?.toString()?.takeIf { it.isNotBlank() }
    val fullName = profile?.get("name")?.toString()?.takeIf { it.isNotBlank() }
        ?: profile?.get("full_name")?.toString()?.takeIf { it.isNotBlank() }
    val userId = ((profile?.get("user_id") as? Number) ?: (profile?.get("id") as? Number))?.toLong()?.toString()
    val alerts = remember(achievements) { ModuleShift.certAlerts(achievements?.manual_skills) }

    PanelScaffold(
        isDark = isDark,
        title = ModuleText.s(R.string.mod_panel_my_shift),
        subtitle = listOfNotNull(module.localTitle, (fullName ?: userName)?.let { ModuleText.s(R.string.mod_panel_signed_in_as, it) }).joinToString(" · "),
        edge = PanelEdge.START,
        onClose = onClose
    ) {
        when (module) {
            WccModule.PPR -> PprShift(isDark, shift, userId)
            WccModule.PPCL -> PpclShift(isDark, shift, userId, userName)
            WccModule.PCM -> PcmShift(isDark, achievements, achievementsError, alerts)
            WccModule.CMMS -> Unit
        }
    }
}

/**
 * PCM's My Shift only (David 2026-10-20: "PCM only") - when a certificate is expired or inside
 * PCM's warning period. CMMS / PPR / PPCL do not repeat it.
 */
@Composable
internal fun CertAlertCard(isDark: Boolean, alerts: List<ModuleShift.CertAlert>, title: String = ModuleText.s(R.string.mod_panel_certs_to_renew)) {
    if (alerts.isEmpty()) return
    PanelCard(isDark, "$title (${alerts.size})") {
        Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
            alerts.forEach { a ->
                ShiftRow(
                    primary = a.name,
                    secondary = listOfNotNull(a.label, a.expiry?.let(ModuleText::data)).joinToString(" · "),
                    trailing = if (a.expired) ModuleText.s(R.string.mod_panel_expired) else ModuleText.s(R.string.mod_panel_expiring),
                    trailingColor = if (a.expired) Expired else Expiring,
                    secondaryLines = 2,   // a long language needs the second line, or the date is cut off
                )
            }
        }
    }
}

@Composable
private fun PprShift(isDark: Boolean, shift: ModuleViewModel.ShiftData, userId: String?) {
    val now = remember { LocalDateTime.now() }
    val cur = shift.pprCurrent
    val board = shift.pprBoard
    val floor = remember(board, userId) { ModuleShift.pprFloor((board as? Fetched.Ok)?.value?.logs, userId) }
    val loaded = board is Fetched.Ok
    val left = if (cur != null && cur.running && cur.endsAt != null) PprShiftClock.leftLabel(now, cur.endsAt) else null

    // shift names are long ("Schimb de dupamasa"): the tile takes the code, the line below the full name
    val s = cur?.shift
    Row(Modifier.height(androidx.compose.foundation.layout.IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        StatTile(
            isDark,
            s?.code?.takeIf { it.isNotBlank() } ?: s?.startTime?.let { PprShiftClock.hhmm(it) } ?: "—",
            if (cur?.running == false) ModuleText.s(R.string.mod_panel_next_shift) else ModuleText.s(R.string.mod_panel_shift),
            Modifier.weight(1f)
        )
        StatTile(isDark, left ?: "—", ModuleText.s(R.string.mod_panel_time_left), Modifier.weight(1f))
        StatTile(isDark, if (loaded) floor.mine.size.toString() else "—", ModuleText.s(R.string.mod_panel_mine), Modifier.weight(1f))
        StatTile(isDark, if (loaded) (floor.mine.size + floor.others.size).toString() else "—", ModuleText.s(R.string.mod_panel_open), Modifier.weight(1f))
    }
    if (s != null) {
        Text(
            listOfNotNull(
                s.name ?: s.code,
                "${PprShiftClock.hhmm(s.startTime)}–${PprShiftClock.hhmm(s.endTime)}",
                if (cur?.running == false) ModuleText.s(R.string.mod_panel_not_running) else null,
            ).joinToString(" · "),
            fontSize = 13.sp,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.6f),
            modifier = Modifier.padding(horizontal = 4.dp)
        )
    }

    val problem = when {
        !shift.pprLoaded -> ModuleText.s(R.string.mod_panel_loading_ppr)
        shift.pprShiftsFailed != null -> ModuleRailItems.failed("ppr", ModuleText.s(R.string.mod_what_ppr_shifts), shift.pprShiftsFailed).message
        cur == null -> ModuleText.s(R.string.mod_ppr_shifts_empty_msg)
        board is Fetched.Failed -> ModuleRailItems.failed("ppr-board", ModuleText.s(R.string.mod_what_board), board).message
        board == null -> ModuleText.s(R.string.mod_panel_loading_ppr)
        else -> null
    }
    if (problem != null) {
        PanelCard(isDark, ModuleText.s(R.string.mod_panel_my_workblocks)) { PanelEmpty(problem) }
        return
    }
    PanelCard(isDark, ModuleText.s(R.string.mod_panel_my_workblocks_n, floor.mine.size)) {
        if (floor.mine.isEmpty()) {
            PanelEmpty(
                if (cur?.running == false) ModuleText.s(R.string.mod_panel_no_shift_running)
                else ModuleText.s(R.string.mod_panel_no_wb_mine)
            )
        } else {
            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                floor.mine.forEach { b -> BlockRow(b, showOpener = false) }
            }
        }
    }
    PanelCard(isDark, ModuleText.s(R.string.mod_panel_on_floor_n, floor.others.size)) {
        if (floor.others.isEmpty()) {
            PanelEmpty(ModuleText.s(R.string.mod_panel_no_wb_others))
        } else {
            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                floor.others.forEach { b -> BlockRow(b, showOpener = true) }
            }
        }
    }
}

@Composable
private fun BlockRow(b: ModuleShift.Block, showOpener: Boolean) {
    ShiftRow(
        primary = listOfNotNull(b.line, b.product).joinToString(" · "),
        secondary = listOfNotNull(
            b.good?.let { ModuleText.s(R.string.mod_panel_good, ModuleRailItems.num(it)) },
            b.scrap?.takeIf { it > 0 }?.let { ModuleText.s(R.string.mod_panel_scrap, ModuleRailItems.num(it)) },
            if (showOpener) b.openedBy else null,
            clock(b.startAt)?.let { ModuleText.s(R.string.mod_panel_since, it) },
        ).joinToString(" · ").ifBlank { ModuleText.s(R.string.mod_panel_open_row) },
        trailing = ModuleText.s(R.string.mod_badge_open),
        trailingColor = MaterialTheme.colorScheme.primary,
    )
}

@Composable
private fun PpclShift(
    isDark: Boolean,
    shift: ModuleViewModel.ShiftData,
    userId: String?,
    userName: String?,
) {
    val records = shift.ppclRecords
    val day = remember(records, userId, userName) {
        ModuleShift.ppclDay((records as? Fetched.Ok)?.value?.records, LocalDate.now(), userId, userName)
    }
    val oos = (shift.ppclOos as? Fetched.Ok)?.value
    val loaded = records is Fetched.Ok

    Row(Modifier.height(androidx.compose.foundation.layout.IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        StatTile(isDark, if (loaded) day.total.toString() else "—", ModuleText.s(R.string.mod_panel_today), Modifier.weight(1f))
        StatTile(isDark, if (loaded) day.mine.size.toString() else "—", ModuleText.s(R.string.mod_panel_mine), Modifier.weight(1f))
        StatTile(isDark, if (loaded) day.fail.toString() else "—", ModuleText.s(R.string.mod_panel_fail), Modifier.weight(1f))
        StatTile(isDark, oos?.summary?.oosFlags?.toString() ?: "—", ModuleText.s(R.string.mod_panel_out_of_limits), Modifier.weight(1f))
    }

    PanelCard(isDark, if (loaded) ModuleText.s(R.string.mod_panel_my_checklists_n, day.mine.size) else ModuleText.s(R.string.mod_panel_my_checklists)) {
        when (records) {
            null -> PanelEmpty(ModuleText.s(R.string.mod_panel_loading_ppcl))
            is Fetched.Failed -> PanelEmpty(ModuleRailItems.failed("ppcl-records", ModuleText.s(R.string.mod_what_records), records).message)
            is Fetched.Ok ->
                if (day.mine.isEmpty()) PanelEmpty(ModuleText.s(R.string.mod_panel_no_checklist_today))
                else Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    day.mine.forEach { r ->
                        ShiftRow(
                            primary = r.process,
                            secondary = listOfNotNull(r.number, r.line, clock(r.at)).joinToString(" · ").ifBlank { ModuleText.s(R.string.mod_panel_registered) },
                            trailing = PpclRecordDetail.resultLabel(r.status) ?: "",
                            trailingColor = if (r.status == "FAIL") Expired else Pass,
                        )
                    }
                }
        }
    }
    val oosRows = oos?.recentOos.orEmpty()
    PanelCard(isDark, if (oos != null) ModuleText.s(R.string.mod_panel_oos_today_n, oosRows.size) else ModuleText.s(R.string.mod_panel_oos_today)) {
        when (val o = shift.ppclOos) {
            null -> PanelEmpty(ModuleText.s(R.string.mod_panel_loading_ppcl))
            is Fetched.Failed -> PanelEmpty(ModuleRailItems.failed("ppcl-quality", ModuleText.s(R.string.mod_what_quality), o).message)
            is Fetched.Ok ->
                if (oosRows.isEmpty()) PanelEmpty(ModuleText.s(R.string.mod_panel_no_oos))
                else Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    oosRows.take(12).forEach { r ->
                        val n = r.jsonNumber("oosCount")?.roundToInt()
                        ShiftRow(
                            primary = r.jsonText("processName") ?: ModuleText.s(R.string.mod_checklist),
                            secondary = listOfNotNull(r.jsonText("recordNumber"), r.jsonText("lineName"), clock(r.jsonText("completedAt")))
                                .joinToString(" · "),
                            trailing = n?.let { ModuleText.s(R.string.mod_panel_n_oos, it) } ?: ModuleText.s(R.string.mod_panel_oos),
                            trailingColor = Expired,
                        )
                    }
                }
        }
    }
}

@Composable
private fun PcmShift(
    isDark: Boolean,
    achievements: AchievementsDataDto?,
    error: String?,
    alerts: List<ModuleShift.CertAlert>,
) {
    val s = achievements?.summary
    Row(Modifier.height(androidx.compose.foundation.layout.IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        StatTile(isDark, s?.cert_count?.toString() ?: "—", ModuleText.s(R.string.mod_panel_certificates), Modifier.weight(1f))
        StatTile(isDark, s?.certs_expiring?.toString() ?: "—", ModuleText.s(R.string.mod_panel_expiring), Modifier.weight(1f))
        StatTile(isDark, s?.certs_expired?.toString() ?: "—", ModuleText.s(R.string.mod_panel_expired), Modifier.weight(1f))
        StatTile(isDark, s?.cert_pending?.toString() ?: "—", ModuleText.s(R.string.mod_panel_pending), Modifier.weight(1f))
    }
    if (achievements == null) {
        PanelCard(isDark, ModuleText.s(R.string.mod_panel_needs_attention)) { PanelEmpty(error ?: ModuleText.s(R.string.mod_panel_loading_pcm)) }
        return
    }
    if (alerts.isNotEmpty()) {
        CertAlertCard(isDark, alerts, title = ModuleText.s(R.string.mod_panel_needs_attention))
    } else {
        PanelCard(isDark, ModuleText.s(R.string.mod_panel_needs_attention_n, 0)) {
            PanelEmpty(
                if (achievements.manual_skills.isEmpty()) ModuleText.s(R.string.mod_panel_no_certs)
                else ModuleText.s(R.string.mod_panel_certs_ok)
            )
        }
    }
    val skills = achievements.proficiencies
    PanelCard(isDark, ModuleText.s(R.string.mod_panel_skills_n, skills.size)) {
        if (skills.isEmpty()) {
            PanelEmpty(ModuleText.s(R.string.mod_panel_skills_empty))
        } else {
            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                skills.take(12).forEach { p ->
                    ShiftRow(
                        primary = p.skill_name.ifBlank { ModuleText.s(R.string.mod_panel_skill) },
                        secondary = listOfNotNull(p.category.ifBlank { null }, ModuleText.s(R.string.mod_panel_h_logged, ModuleRailItems.num(p.hours))).joinToString(" · "),
                        trailing = p.tier.uppercase(),
                        trailingColor = MaterialTheme.colorScheme.primary,
                    )
                }
            }
        }
    }
}

/** "14:05" from "2026-10-20 14:05:00" or "2026-10-20T14:05:00+03:00"; null when there is no time part. */
internal fun clock(s: String?): String? {
    val t = s?.trim() ?: return null
    val i = t.indexOfFirst { it == 'T' || it == ' ' }
    if (i < 0 || t.length < i + 6) return null
    return t.substring(i + 1, i + 6).takeIf { it[2] == ':' }
}

@Composable
private fun ShiftRow(primary: String, secondary: String, trailing: String, trailingColor: Color, secondaryLines: Int = 1) {
    // CA-27: the shared panel row (the trailing state in its readable colour)
    PanelRow(
        title = primary,
        subtitle = secondary.ifBlank { null },
        subtitleLines = secondaryLines,
        trailing = trailing.ifBlank { null },
        trailingColor = com.example.wcc_companion_app.ui.theme.toneText(trailingColor, com.example.wcc_companion_app.ui.theme.LocalWccGlass.current.isDark),
    )
}
