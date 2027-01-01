package com.example.wcc_companion_app.ui.panels

import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.R
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.QrCodeScanner
import androidx.compose.material.icons.rounded.Search
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.example.wcc_companion_app.ui.modules.ModuleShift
import com.example.wcc_companion_app.ui.modules.PpclRecordDetail
import com.example.wcc_companion_app.ui.theme.WccModule
import kotlinx.coroutines.delay

/**
 * Search in PPR and PPCL (companion CA-19) - reads only. PPR: find a line or a product; scan a
 * machine to see its line and what is open on it this shift. PPCL: find checklist records by lot,
 * record number, line or process; scanning a lot label searches for it. CMMS and PCM keep [SearchPanel].
 */
@Composable
internal fun ModuleSearchPanel(
    isDark: Boolean,
    module: WccModule,
    view: ModuleShift.SearchView,
    onQuery: (String) -> Unit,
    onScanMachine: (String) -> Unit,
    onPickLine: (ModuleShift.LineRow) -> Unit,
    onClose: () -> Unit,
) {
    val ppr = module == WccModule.PPR
    var query by rememberSaveable { mutableStateOf("") }        // survives rotation
    var showScanner by remember { mutableStateOf(false) }
    val focusManager = LocalFocusManager.current
    val keyboard = LocalSoftwareKeyboardController.current
    val q = query.trim()

    LaunchedEffect(q) {
        if (q.length >= 2) delay(350)
        onQuery(q)
    }

    Box(modifier = Modifier.fillMaxSize()) {
        PanelScaffold(
            isDark = isDark,
            title = if (ppr) ModuleText.s(R.string.mod_search_ppr_title) else ModuleText.s(R.string.mod_search_ppcl_title),
            subtitle = if (ppr) ModuleText.s(R.string.mod_search_ppr_sub)
                else ModuleText.s(R.string.mod_search_ppcl_sub),
            edge = PanelEdge.END,
            onClose = onClose,
            header = {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    OutlinedTextField(
                        value = query,
                        onValueChange = { query = it },
                        modifier = Modifier.weight(1f),
                        singleLine = true,
                        // CA-27: the same glass pill as the CMMS search
                        shape = RoundedCornerShape(50),
                        placeholder = { Text(if (ppr) ModuleText.s(R.string.mod_search_ppr_hint) else ModuleText.s(R.string.mod_search_ppcl_hint)) },
                        leadingIcon = { Icon(Icons.Rounded.Search, contentDescription = null) },
                        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                        colors = androidx.compose.material3.OutlinedTextFieldDefaults.colors(
                            focusedContainerColor = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current.surface,
                            unfocusedContainerColor = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current.surface,
                            unfocusedBorderColor = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current.hairline,
                            focusedBorderColor = MaterialTheme.colorScheme.primary,
                        )
                    )
                    Spacer(modifier = Modifier.width(12.dp))
                    Surface(
                        modifier = Modifier
                            .size(56.dp)
                            .clickable(
                                indication = null,
                                interactionSource = remember { MutableInteractionSource() },
                                onClick = {
                                    focusManager.clearFocus(force = true)
                                    keyboard?.hide()
                                    // a typed code counts as scanned (the same lookup), as in CMMS search
                                    if (ppr && q.length >= 2) onScanMachine(q) else showScanner = true
                                }
                            ),
                        // CA-27: the scan button is the module colour, filled (as in the CMMS search)
                        shape = androidx.compose.foundation.shape.CircleShape,
                        color = MaterialTheme.colorScheme.primary,
                        shadowElevation = 6.dp
                    ) {
                        Box(contentAlignment = Alignment.Center) {
                            Icon(
                                Icons.Rounded.QrCodeScanner,
                                contentDescription = if (ppr) ModuleText.s(R.string.mod_search_scan_machine) else ModuleText.s(R.string.mod_search_scan_lot),
                                tint = MaterialTheme.colorScheme.onPrimary,
                                modifier = Modifier.size(26.dp)
                            )
                        }
                    }
                }
                Spacer(modifier = Modifier.height(16.dp))
            }
        ) {
            if (view.loading) LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
            view.error?.let { PanelEmpty(it) }
            view.note?.let { PanelCard(isDark, ModuleText.s(R.string.mod_search_last_scan)) { PanelEmpty(it) } }

            view.focus?.let { f ->
                PanelCard(isDark, ModuleText.s(R.string.mod_search_open_on_n, f.title.uppercase(), f.blocks.size)) {
                    Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                        f.note?.let { PanelEmpty(it) }
                        if (f.lines.isNotEmpty()) {
                            Text(
                                f.lines.joinToString(" · ") { listOfNotNull(it.name, it.project).joinToString(" - ") },
                                fontSize = 12.sp,
                                color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.55f)
                            )
                            if (f.blocks.isEmpty()) PanelEmpty(ModuleText.s(R.string.mod_search_nothing_open))
                        }
                        f.blocks.forEach { b ->
                            SearchRow(
                                primary = listOfNotNull(b.line, b.product).joinToString(" · "),
                                secondary = listOfNotNull(
                                    b.good?.let { ModuleText.s(R.string.mod_panel_good, com.example.wcc_companion_app.ui.modules.ModuleRailItems.num(it)) },
                                    b.openedBy,
                                    clock(b.startAt)?.let { ModuleText.s(R.string.mod_panel_since, it) },
                                ).joinToString(" · "),
                                trailing = ModuleText.s(R.string.mod_badge_open),
                            )
                        }
                    }
                }
            }

            when {
                q.length < 2 && view.focus == null && view.note == null -> PanelEmpty(
                    if (ppr) ModuleText.s(R.string.mod_search_ppr_empty)
                    else ModuleText.s(R.string.mod_search_ppcl_empty)
                )
                q.length < 2 || view.loading -> Unit
                ppr -> {
                    if (view.lines.isEmpty() && view.products.isEmpty() && view.error == null) PanelEmpty(ModuleText.s(R.string.mod_search_no_line_match, q))
                    if (view.lines.isNotEmpty()) PanelCard(isDark, ModuleText.s(R.string.mod_search_lines_n, view.lines.size)) {
                        Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                            view.lines.take(12).forEach { l ->
                                SearchRow(
                                    primary = l.name,
                                    secondary = listOfNotNull(l.code, l.project).joinToString(" · ").ifBlank { ModuleText.s(R.string.mod_line) },
                                    trailing = ModuleText.s(R.string.mod_search_row_now),
                                    onClick = { onPickLine(l) },
                                )
                            }
                        }
                    }
                    if (view.products.isNotEmpty()) PanelCard(isDark, ModuleText.s(R.string.mod_search_products_n, view.products.size)) {
                        Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                            view.products.forEach { p -> SearchRow(primary = p.label, secondary = p.uph ?: ModuleText.s(R.string.mod_search_no_rate), trailing = "") }
                        }
                    }
                }
                else -> {
                    if (view.records.isEmpty() && view.error == null) PanelEmpty(ModuleText.s(R.string.mod_search_no_record_match, q))
                    if (view.records.isNotEmpty()) PanelCard(isDark, ModuleText.s(R.string.mod_search_records_n, view.records.size)) {
                        Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                            view.records.take(25).forEach { r ->
                                SearchRow(
                                    primary = r.process,
                                    secondary = listOfNotNull(r.number, r.line, r.lot?.let { ModuleText.s(R.string.mod_lot, it) }, clock(r.at)).joinToString(" · "),
                                    trailing = PpclRecordDetail.resultLabel(r.status) ?: "",
                                )
                            }
                        }
                    }
                    // the server matches only within its most recent records (records.php LIMIT before the text match)
                    if (view.records.isNotEmpty() || view.error == null) Text(
                        ModuleText.s(R.string.mod_search_recent_note),
                        fontSize = 11.sp,
                        color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.45f),
                        modifier = Modifier.padding(horizontal = 4.dp)
                    )
                }
            }
        }

        if (showScanner) {
            com.example.wcc_companion_app.ui.scan.ScannerScreen(
                title = if (ppr) ModuleText.s(R.string.mod_search_scan_machine) else ModuleText.s(R.string.mod_search_scan_lot),
                statusMessage = null,
                isLookingUp = false,
                onClose = { showScanner = false },
                onCodeScanned = { code ->
                    showScanner = false
                    // PPR: a machine code -> its line (not a text search); PPCL: the lot code becomes the search
                    if (ppr) onScanMachine(code) else query = code
                }
            )
        }
    }
}

@Composable
private fun SearchRow(primary: String, secondary: String, trailing: String, onClick: (() -> Unit)? = null) {
    // CA-27: the shared panel row
    PanelRow(title = primary, subtitle = secondary.ifBlank { null }, trailing = trailing.ifBlank { null },
        trailingColor = MaterialTheme.colorScheme.primary, onClick = onClick)
}
