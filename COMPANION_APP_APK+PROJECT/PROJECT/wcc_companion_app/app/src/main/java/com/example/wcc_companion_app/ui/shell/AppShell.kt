package com.example.wcc_companion_app.ui.shell

import com.example.wcc_companion_app.ui.theme.localTitle
import com.example.wcc_companion_app.ui.modules.ModuleText
import android.app.Activity
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.*
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.unit.dp
import androidx.compose.ui.graphics.Color
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.sync.SyncCoordinator
import com.example.wcc_companion_app.ui.components.MmmCategory
import com.example.wcc_companion_app.ui.components.MmmLayout
import com.example.wcc_companion_app.ui.components.ModuleAccess
import com.example.wcc_companion_app.ui.components.ModuleBackground
import com.example.wcc_companion_app.ui.components.ModuleKnobOverlay
import com.example.wcc_companion_app.ui.components.ModuleKnobState
import com.example.wcc_companion_app.ui.components.WccSounds
import com.example.wcc_companion_app.ui.modules.ModuleSwitchRules
import com.example.wcc_companion_app.ui.modules.ModuleShift
import com.example.wcc_companion_app.ui.modules.ModuleMmmItem
import com.example.wcc_companion_app.ui.modules.ModuleRailItem
import com.example.wcc_companion_app.ui.modules.ModuleViewModel
import com.example.wcc_companion_app.ui.modules.moduleLoadingItem
import com.example.wcc_companion_app.ui.theme.WccModule
import com.example.wcc_companion_app.ui.tickets.TicketViewModel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch

/**
 * Signed-in floor shell: MMM chrome, rails, top bar, overlay host.
 * Extracted from MainActivity so the activity only owns process entry + login nav.
 */
@Composable
fun AppShell(
    isDark: Boolean,
    onToggleTheme: () -> Unit = {},
    appLocale: com.example.wcc_companion_app.data.locale.AppLocale =
        com.example.wcc_companion_app.data.locale.AppLocale.ENGLISH,
    onLocaleSelected: (com.example.wcc_companion_app.data.locale.AppLocale) -> Unit = {},
    module: WccModule = WccModule.DEFAULT,
    onModuleSelected: (WccModule) -> Unit = {},
    authRepository: AuthRepository,
    apiService: WccApiService,
    syncCoordinator: com.example.wcc_companion_app.data.sync.SyncCoordinator,
    onLogout: () -> Unit = {},
    /** CA-12: "Pair this phone" in Profile (null = no row). */
    onPairPhone: (() -> Unit)? = null,
    ticketViewModel: TicketViewModel = hiltViewModel(),
    workOrderViewModel: com.example.wcc_companion_app.ui.workorders.WorkOrderViewModel = hiltViewModel(),
    equipmentViewModel: com.example.wcc_companion_app.ui.equipment.EquipmentViewModel = hiltViewModel(),
    inventoryViewModel: com.example.wcc_companion_app.ui.inventory.InventoryViewModel = hiltViewModel(),
    historyViewModel: com.example.wcc_companion_app.ui.history.HistoryViewModel = hiltViewModel(),
    moduleViewModel: ModuleViewModel = hiltViewModel(),
    toolingsViewModel: com.example.wcc_companion_app.ui.toolings.ToolingsViewModel = hiltViewModel()
) {
    val tickets by ticketViewModel.tickets.collectAsState()
    /** CA-31: the account may close tickets out (closeout_tickets); without it Close out is hidden. */
    val canSignOff by ticketViewModel.canSignOff.collectAsState()
    /** CA-38: the account may put tickets on hold (hold_tickets); without it Hold is hidden. */
    val canHold by ticketViewModel.canHold.collectAsState()
    val workOrders by workOrderViewModel.workOrders.collectAsState()
    val equipment by equipmentViewModel.equipment.collectAsState()
    val parts by inventoryViewModel.parts.collectAsState()
    val historyItems by historyViewModel.items.collectAsState()

    // Rail filters — Equipment / Toolings / Inventory (compact strip → setup sheet)
    var equipQuery by remember { mutableStateOf("") }
    var equipCritChip by remember { mutableStateOf<String?>(null) } // A | B | C
    var toolingQuery by remember { mutableStateOf("") }
    var invQuery by remember { mutableStateOf("") }
    var invStockChip by remember { mutableStateOf<String?>(null) } // healthy|low|reorder|out
    var ticketsMineOnly by remember { mutableStateOf(false) }
    var workOrdersPick by remember { mutableStateOf(com.example.wcc_companion_app.ui.workorders.WorkOrderView.ALL) }
    // CA-35: the phone's copy, like Equipment - every tooling, offline too (ToolingsRailLoader)
    val toolings by toolingsViewModel.toolings.collectAsState()
    val toolingsTableOnline = toolings.isNotEmpty()

    // No criteria ⇒ every item matches (show the full rail). Only narrow when the
    // user typed a query and/or picked a chip.
    val filteredEquipment = remember(equipment, equipQuery, equipCritChip) {
        val q = equipQuery.trim()
        if (q.isEmpty() && equipCritChip == null) {
            equipment
        } else {
            equipment.filter { e ->
                val critOk = equipCritChip == null ||
                    e.criticality.equals(equipCritChip, ignoreCase = true)
                val textOk = q.isEmpty() ||
                    e.equip_name.contains(q, true) ||
                    (e.asset_uuid?.contains(q, true) == true) ||
                    (e.category?.contains(q, true) == true) ||
                    (e.equipment_type?.contains(q, true) == true) ||
                    (e.oem_brand?.contains(q, true) == true) ||
                    (e.oem_model?.contains(q, true) == true) ||
                    (e.oem_serial?.contains(q, true) == true) ||
                    (e.plant_name?.contains(q, true) == true) ||
                    (e.line_name?.contains(q, true) == true) ||
                    (e.station_name?.contains(q, true) == true)
                critOk && textOk
            }
        }
    }
    val filteredParts = remember(parts, invQuery, invStockChip) {
        val q = invQuery.trim()
        if (q.isEmpty() && invStockChip == null) {
            parts
        } else {
            parts.filter { p ->
                val stock = com.example.wcc_companion_app.ui.inventory.classifyStock(p)
                val chipOk = when (invStockChip) {
                    "healthy" -> stock == com.example.wcc_companion_app.ui.inventory.StockState.HEALTHY
                    "low" -> stock == com.example.wcc_companion_app.ui.inventory.StockState.APPROACHING
                    "reorder" -> stock == com.example.wcc_companion_app.ui.inventory.StockState.REORDER ||
                        stock == com.example.wcc_companion_app.ui.inventory.StockState.NO_VENDOR
                    "out" -> stock == com.example.wcc_companion_app.ui.inventory.StockState.OUT
                    "obsolete" -> stock == com.example.wcc_companion_app.ui.inventory.StockState.OBSOLETE
                    else -> true
                }
                val textOk = q.isEmpty() ||
                    p.part_name.contains(q, true) ||
                    p.internal_code.contains(q, true) ||
                    (p.oem_part_number?.contains(q, true) == true) ||
                    (p.bin_code?.contains(q, true) == true) ||
                    (p.aisle?.contains(q, true) == true)
                chipOk && textOk
            }
        }
    }
    val filteredToolings = remember(toolings, toolingQuery) {
        val q = toolingQuery.trim()
        if (q.isEmpty()) {
            toolings
        } else {
            toolings.filter { t ->
                (t.tooling_name?.contains(q, true) == true) ||
                    (t.tooling_code?.contains(q, true) == true) ||
                    (t.barcode?.contains(q, true) == true) ||
                    (t.asset_tag?.contains(q, true) == true) ||
                    (t.category?.contains(q, true) == true) ||
                    (t.location?.contains(q, true) == true)
            }
        }
    }

    // Shell: single overlay back-stack owner (tickets / WO / scan / details / outbox).
    val overlays = remember { com.example.wcc_companion_app.ui.shell.FloorOverlayState() }

    // CA-89 (Redmi A5, 10 Dec): Android may kill the app in the background (the camera, another app, a 4 GB phone) and
    // the open ticket or work-order form came back closed and empty. Which form is open goes into the saved state and
    // opens again on return; each form keeps its own typed text the same way.
    val savedForm = androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf<String?>(null) }
    var restoringForm by remember { mutableStateOf(savedForm.value != null) }
    LaunchedEffect(overlays.takeoverTicket?.ticket_id, overlays.closeoutTicket?.ticket_id, overlays.holdTicket?.ticket_id, overlays.activeWorkOrder?.wo_id) {
        if (restoringForm) return@LaunchedEffect
        savedForm.value = when {
            overlays.takeoverTicket != null -> "takeover:" + overlays.takeoverTicket!!.ticket_id
            overlays.closeoutTicket != null -> "closeout:" + overlays.closeoutTicket!!.ticket_id
            overlays.holdTicket != null -> "hold:" + overlays.holdTicket!!.ticket_id
            overlays.activeWorkOrder != null -> "wo:" + overlays.activeWorkOrder!!.wo_id
            else -> null
        }
    }
    LaunchedEffect(restoringForm, tickets, workOrders) {
        if (!restoringForm) return@LaunchedEffect
        val parts = savedForm.value?.split(":", limit = 2)
        if (parts == null || parts.size != 2) { restoringForm = false; return@LaunchedEffect }
        val (kind, id) = parts
        if (kind == "wo") {
            val wo = workOrders.firstOrNull { it.wo_id.toString() == id }
            if (wo == null && workOrders.isEmpty()) return@LaunchedEffect   // the list is not loaded yet
            if (wo != null) overlays.activeWorkOrder = wo
        } else {
            val t = tickets.firstOrNull { it.ticket_id == id }
            if (t == null && tickets.isEmpty()) return@LaunchedEffect
            if (t != null) when (kind) {
                "takeover" -> overlays.takeoverTicket = t
                "closeout" -> overlays.closeoutTicket = t
                "hold" -> overlays.holdTicket = t
            }
        }
        restoringForm = false
    }

    val snackbarHostState = remember { SnackbarHostState() }
    val scope = rememberCoroutineScope()

    val mmmNav = com.example.wcc_companion_app.ui.components.rememberMmmNavController()

    val profileViewModel: com.example.wcc_companion_app.ui.profile.ProfileViewModel = hiltViewModel()
    val productionVm: com.example.wcc_companion_app.ui.equipment.ProductionAwarenessViewModel =
        hiltViewModel()
    val liveBadge by syncCoordinator.badgeState.collectAsState()
    val profileData by profileViewModel.userProfile.collectAsState()

    // Warm MES/QUAL health cache so equipment/ticket chips open fast (read-only).
    LaunchedEffect(Unit) {
        productionVm.refresh()
    }

    // Identity for Mine filter / My Shift (profile first, then offline cache).
    val myUserName = remember(profileData) {
        profileData?.get("username")?.toString()?.takeIf { it.isNotBlank() }
            ?: authRepository.getCachedUsername()
    }
    val myFullName = remember(profileData) {
        profileData?.get("name")?.toString()?.takeIf { it.isNotBlank() }
            ?: profileData?.get("full_name")?.toString()?.takeIf { it.isNotBlank() }
            ?: authRepository.getCachedFullName()
    }
    val myUserId = remember(profileData) {
        (profileData?.get("user_id") as? Number)?.toInt()
            ?: (profileData?.get("id") as? Number)?.toInt()
            ?: authRepository.getCachedUserId()
    }
    val myIdentities = remember(myUserName, myFullName) {
        listOfNotNull(myUserName, myFullName)
            .map { it.trim().lowercase() }
            .filter { it.isNotEmpty() }
            .toSet()
    }
    val myTickets = remember(tickets, myIdentities) {
        tickets.filter { t ->
            val pic = t.pic?.trim()?.lowercase() ?: return@filter false
            pic in myIdentities
        }
    }
    val myWorkOrders = remember(workOrders, myUserId) {
        if (myUserId == null) emptyList()
        else workOrders.filter { wo ->
            val st = wo.status ?: ""
            // CA-55 / web X-13: Missed is closed on the server
            val active = st.equals("In Progress", true) || st.equals("Scheduled", true)
            active && wo.assigned_to == myUserId
        }
    }
    val railTickets = remember(tickets, ticketsMineOnly, myTickets) {
        if (ticketsMineOnly) myTickets else tickets
    }
    // CA-109 (web OP-105): orders planned for later days stay apart from what is due
    val today = com.example.wcc_companion_app.ui.workorders.rememberToday()
    val (dueWorkOrders, laterWorkOrders) = remember(workOrders, today) {
        com.example.wcc_companion_app.ui.workorders.WorkOrderDays.split(workOrders, today)
    }
    val myDueWorkOrders = remember(myWorkOrders, today) {
        com.example.wcc_companion_app.ui.workorders.WorkOrderDays.split(myWorkOrders, today).first
    }
    // the last later order can go (started, moved, skipped) while its list is open
    val workOrdersView = workOrdersPick.takeIf {
        it != com.example.wcc_companion_app.ui.workorders.WorkOrderView.LATER || laterWorkOrders.isNotEmpty()
    } ?: com.example.wcc_companion_app.ui.workorders.WorkOrderView.ALL
    val railWorkOrders = when (workOrdersView) {
        com.example.wcc_companion_app.ui.workorders.WorkOrderView.ALL -> dueWorkOrders
        com.example.wcc_companion_app.ui.workorders.WorkOrderView.MINE -> myDueWorkOrders
        com.example.wcc_companion_app.ui.workorders.WorkOrderView.LATER -> laterWorkOrders
    }

    var factoryHealth by remember {
        mutableStateOf<com.example.wcc_companion_app.data.remote.models.FactoryHealthDto?>(null)
    }
    var factoryHealthStale by remember { mutableStateOf(false) }

    // CA-21: the WorkBlock screen open, and the start form
    var workBlockOpen by remember { mutableStateOf<com.example.wcc_companion_app.ui.ppr.WorkBlockRef?>(null) }
    var workBlockStart by remember { mutableStateOf(false) }
    // CA-22: a PPCL checklist open (its draft id), the start form, an engineer's decision
    var ppclRunOpen by remember { mutableStateOf<String?>(null) }
    var ppclStart by remember { mutableStateOf(false) }
    var ppclDecide by remember { mutableStateOf<com.example.wcc_companion_app.data.ppcl.PpclRequest?>(null) }

    val toolingsMissing by toolingsViewModel.registryMissing.collectAsState()   // CA-08: meta.table_exists == false
    val toolingPlaceholder = remember(toolingsMissing) {
        listOf(com.example.wcc_companion_app.ui.toolings.ToolingPlaceholder(registryMissing = toolingsMissing))
    }

    suspend fun loadFactoryHealth() {
        try {
            val resp = apiService.getFactoryHealth()
            val body = resp.body()
            if (resp.isSuccessful && body?.status == "success" && body.data != null) {
                factoryHealth = body.data
                factoryHealthStale = false
            } else if (factoryHealth != null) {
                factoryHealthStale = true
            }
        } catch (_: Exception) {
            if (factoryHealth != null) factoryHealthStale = true
        }
    }

    LaunchedEffect(Unit) {
        // CA-28: let the first frame draw before the boot work starts competing with it
        androidx.compose.runtime.withFrameNanos { }
        syncCoordinator.start()
        if (authRepository.canAuthenticate()) {   // CA-12: a paired phone has no password
            // Full sync: tickets + outbox drain + work orders + equip/parts/toolings, all into Room. It
            // signs in itself (/login.php for the session cookie) - this effect used to post that a
            // second time first.
            // CA-28: after it, only what the sync does not pull: the team list (a session endpoint, so
            // after the sign-in) and factory health. The work orders, parts and History used to be
            // pulled again right here (History pulls its own at creation). CA-35: the toolings too -
            // the sync fills their copy; an empty one asks whether the registry exists.
            syncCoordinator.syncNow(pullReferences = true, skipIfFreshMs = SyncCoordinator.AUTO_SYNC_FRESH_MS)
            ticketViewModel.refreshTeam()
            toolingsViewModel.checkRegistry()
            loadFactoryHealth()
        }
    }

    // Soft poll plant health while signed in (foreground).
    LaunchedEffect(Unit) {
        while (true) {
            kotlinx.coroutines.delay(75_000)
            if (authRepository.canAuthenticate()) {
                loadFactoryHealth()
            }
        }
    }

    val resync: () -> Unit = {
        scope.launch {
            val ok = syncCoordinator.syncNow(pullReferences = true)
            // (the sync already pulled the work orders into Room - CA-28)
            historyViewModel.loadHistory()
            toolingsViewModel.checkRegistry()
            loadFactoryHealth()
            snackbarHostState.showSnackbar(
                when {
                    ok -> ModuleText.s(R.string.ui_snack_refreshed)
                    syncCoordinator.notUpdating.value -> ModuleText.s(R.string.ui_snack_not_refreshed)
                    else -> ModuleText.s(R.string.ui_snack_offline)
                }
            )
        }
    }

    // CA-55 / web X-13: what the server says after a take-over (parts that did not leave the shelf as entered)
    LaunchedEffect(Unit) {
        ticketViewModel.notices.collect { snackbarHostState.showSnackbar(it, duration = SnackbarDuration.Long) }
    }
    // CA-69: what the server said about queued work it accepted (a checklist above today's limit)
    LaunchedEffect(Unit) {
        syncCoordinator.notices.collect { snackbarHostState.showSnackbar(it, duration = SnackbarDuration.Long) }
    }

    // Failed outbox drain → snackbar with Retry (also opens sheet for detail).
    LaunchedEffect(Unit) {
        syncCoordinator.syncEvents.collect { event ->
            when (event) {
                is com.example.wcc_companion_app.data.sync.SyncUiEvent.Failed -> {
                    val result = snackbarHostState.showSnackbar(
                        message = event.message,
                        actionLabel = if (event.pendingCount > 0) ModuleText.s(R.string.ui_snack_retry) else null,
                        duration = SnackbarDuration.Long,
                    )
                    if (result == SnackbarResult.ActionPerformed) {
                        overlays.showOutboxSheet = true
                        resync()
                    }
                }
            }
        }
    }

    fun openTicketFromScan(t: com.example.wcc_companion_app.data.remote.models.TicketDto) {
        mmmNav.focusCategory("tickets")
        overlays.openTicketByStatus(t, canSignOff)
    }

    fun openWorkOrderFromScan(wo: com.example.wcc_companion_app.data.remote.models.WorkOrderDto) {
        mmmNav.focusCategory("work_orders")
        overlays.activeWorkOrder = wo
    }

    val handleLogout: () -> Unit = {
        scope.launch {
            syncCoordinator.clearLocalData()
            authRepository.clearCachedUserIdentity()
            onLogout()
        }
    }

    // ── Module switcher (DR-01 v2): hold an icon 3 s → switcher; keep holding → favourite ──
    val moduleKnob = remember { ModuleKnobState() }
    val moduleAccess by moduleViewModel.access.collectAsState()
    val moduleRails by moduleViewModel.rails.collectAsState()
    val moduleShift by moduleViewModel.shift.collectAsState()
    val moduleRaci by moduleViewModel.raci.collectAsState()
    val moduleMe by moduleViewModel.moduleMe.collectAsState()
    val moduleSearch by moduleViewModel.search.collectAsState()
    val moduleUsage by moduleViewModel.usage.collectAsState()
    val knobOnLeft by profileViewModel.knobOnLeft.collectAsState()
    val previousModule by moduleViewModel.previous.collectAsState()
    val favourites = remember(moduleUsage) { ModuleSwitchRules.favourites(moduleUsage) }
    val fastTarget = ModuleSwitchRules.fastTarget(module, favourites, previousModule)
    // The hold's favourite counter only runs toward a module this account may open.
    SideEffect { moduleKnob.fastTarget = fastTarget?.module?.takeIf { moduleAccess[it] != ModuleAccess.DENIED } }
    // The ring is fixed while the switcher is open, so nothing reorders under the finger.
    var knobRing by remember { mutableStateOf(ModuleSwitchRules.ringOrder(module, favourites, moduleUsage)) }
    LaunchedEffect(module) { moduleViewModel.load(module) }
    LaunchedEffect(moduleKnob.isOpen) {
        if (moduleKnob.isOpen) {
            moduleViewModel.flush()
            knobRing = ModuleSwitchRules.ringOrder(module, favourites, moduleViewModel.usage.value)
            moduleViewModel.refreshAccess()
        }
    }

    // Time spent counts for the module on screen while the app is in front (favourites).
    val currentModuleRef = rememberUpdatedState(module)
    val lifecycleOwner = androidx.compose.ui.platform.LocalLifecycleOwner.current
    DisposableEffect(lifecycleOwner) {
        val obs = androidx.lifecycle.LifecycleEventObserver { _, e ->
            when (e) {
                androidx.lifecycle.Lifecycle.Event.ON_RESUME -> moduleViewModel.foreground(currentModuleRef.value)
                androidx.lifecycle.Lifecycle.Event.ON_PAUSE -> moduleViewModel.background()
                else -> Unit
            }
        }
        lifecycleOwner.lifecycle.addObserver(obs)
        onDispose { lifecycleOwner.lifecycle.removeObserver(obs); moduleViewModel.background() }
    }
    LaunchedEffect(module) { moduleViewModel.foreground(module) }
    LaunchedEffect(Unit) { while (true) { kotlinx.coroutines.delay(60_000); moduleViewModel.flush() } }

    val switchContext = LocalContext.current
    val switchHaptic = androidx.compose.ui.platform.LocalHapticFeedback.current
    // CA-27: the menu "assembles" when it first shows (cold start, right after sign-in) and after every
    // module change; the rail's discs and the top bar read it in their graphicsLayer only.
    val menuIntro = remember { androidx.compose.animation.core.Animatable(0f) }
    var introPlayedFor by remember { mutableStateOf<WccModule?>(null) }
    LaunchedEffect(module) {
        val first = introPlayedFor == null
        introPlayedFor = module
        if (first) {
            androidx.compose.runtime.snapshotFlow { com.example.wcc_companion_app.ui.components.BrandIntro.holdMenu }
                .first { !it }
        } else {
            menuIntro.snapTo(0f)
            kotlinx.coroutines.delay(com.example.wcc_companion_app.ui.theme.WccMotion.SWITCH_ASSEMBLE_DELAY_MS.toLong())
        }
        menuIntro.animateTo(1f, androidx.compose.animation.core.tween(
            if (first) com.example.wcc_companion_app.ui.theme.WccMotion.ASSEMBLE_MS else com.example.wcc_companion_app.ui.theme.WccMotion.ASSEMBLE_AFTER_SWITCH_MS,
            easing = androidx.compose.animation.core.LinearEasing))
    }
    com.example.wcc_companion_app.ui.perf.HighRefreshWhile(active = menuIntro.isRunning)
    val menuSettled by remember { derivedStateOf { menuIntro.value >= 1f } }

    fun switchModule(next: WccModule, fast: Boolean) {
        moduleKnob.close()
        moduleViewModel.markChosen()
        if (next == module) return
        moduleViewModel.onSwitched(module, next)
        WccSounds.play(next, if (fast) WccSounds.Kind.FAST else WccSounds.Kind.CONFIRM)
        com.example.wcc_companion_app.ui.components.WccHaptics.confirm(switchHaptic, switchContext)
        onModuleSelected(next)
    }
    fun fastSwitch() {
        val ft = ModuleSwitchRules.fastTarget(module, favourites, previousModule)
        when {
            ft == null -> {
                WccSounds.play(module, WccSounds.Kind.REJECT)
                com.example.wcc_companion_app.ui.components.WccHaptics.reject(switchHaptic, switchContext)
                scope.launch { snackbarHostState.showSnackbar(ModuleText.s(R.string.mod_switch_nothing)) }
            }
            moduleAccess[ft.module] == ModuleAccess.DENIED -> {
                WccSounds.play(ft.module, WccSounds.Kind.REJECT)
                com.example.wcc_companion_app.ui.components.WccHaptics.reject(switchHaptic, switchContext)
                scope.launch { snackbarHostState.showSnackbar(ModuleText.s(R.string.mod_switch_no_access, ft.module.localTitle)) }
            }
            else -> scope.launch {
                // CA-27 "Glide": the icons step back, then the new module's arrive one by one
                menuIntro.animateTo(0f, androidx.compose.animation.core.tween(com.example.wcc_companion_app.ui.theme.WccMotion.GHOST_OUT_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.EmphasizedAccel))
                switchModule(ft.module, fast = true)
            }
        }
    }
    LaunchedEffect(moduleKnob.fastSwitchRequests) { if (moduleKnob.fastSwitchRequests > 0) fastSwitch() }

    // The read-only rails of the other modules (ModuleViewModel); CMMS keeps its own below.
    // CA-28: both lists are remembered - a fresh list on every AppShell recomposition (every badge
    // change, profile update, filter keystroke) made MmmLayout's `categories` parameter "changed"
    // each time, so the whole menu recomposed with it.
    val moduleCategories: List<MmmCategory> = remember(module, moduleRails) { when (module) {
        WccModule.PPR -> listOf(
            MmmCategory(ModuleViewModel.PPR_SHIFTS, ModuleText.s(R.string.mod_cat_ppr_shifts), Icons.Rounded.Schedule, ModuleText.s(R.string.mod_cat_ppr_shifts_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPR_BOARD, ModuleText.s(R.string.mod_cat_ppr_board), Icons.Rounded.Dashboard, ModuleText.s(R.string.mod_cat_ppr_board_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPR_HANDOVER, ModuleText.s(R.string.mod_cat_ppr_handover), Icons.Rounded.SwapHoriz, ModuleText.s(R.string.mod_cat_ppr_handover_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPR_PLAN, ModuleText.s(R.string.mod_cat_ppr_plan), Icons.Rounded.EventNote, ModuleText.s(R.string.mod_cat_ppr_plan_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPR_LINES, ModuleText.s(R.string.mod_cat_ppr_lines), Icons.Rounded.Factory, ModuleText.s(R.string.mod_cat_ppr_lines_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPR_BLOCKS, ModuleText.s(R.string.mod_cat_ppr_blocks), Icons.Rounded.ViewAgenda, ModuleText.s(R.string.mod_cat_ppr_blocks_desc), Color.Unspecified),
        )
        WccModule.PPCL -> listOf(
            MmmCategory(ModuleViewModel.PPCL_RUN, ModuleText.s(R.string.mod_cat_ppcl_run), Icons.Rounded.Checklist, ModuleText.s(R.string.mod_cat_ppcl_run_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPCL_APPROVALS, ModuleText.s(R.string.mod_cat_ppcl_approvals), Icons.Rounded.Verified, ModuleText.s(R.string.mod_cat_ppcl_approvals_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPCL_QUALITY, ModuleText.s(R.string.mod_cat_ppcl_quality), Icons.Rounded.Insights, ModuleText.s(R.string.mod_cat_ppcl_quality_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPCL_RECORDS, ModuleText.s(R.string.mod_cat_ppcl_records), Icons.Rounded.FactCheck, ModuleText.s(R.string.mod_cat_ppcl_records_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPCL_BY_LINE, ModuleText.s(R.string.mod_cat_ppcl_by_line), Icons.Rounded.Insights, ModuleText.s(R.string.mod_cat_ppcl_by_line_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PPCL_BY_PROCESS, ModuleText.s(R.string.mod_cat_ppcl_by_process), Icons.Rounded.AccountTree, ModuleText.s(R.string.mod_cat_ppcl_by_process_desc), Color.Unspecified),
        )
        WccModule.PCM -> listOf(
            MmmCategory(ModuleViewModel.PCM_SKILLS, ModuleText.s(R.string.mod_cat_pcm_skills), Icons.Rounded.Psychology, ModuleText.s(R.string.mod_cat_pcm_skills_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PCM_CERTS, ModuleText.s(R.string.mod_cat_pcm_certs), Icons.Rounded.WorkspacePremium, ModuleText.s(R.string.mod_cat_pcm_certs_desc), Color.Unspecified),
            MmmCategory(ModuleViewModel.PCM_LADDER, ModuleText.s(R.string.mod_cat_pcm_ladder), Icons.Rounded.MilitaryTech, ModuleText.s(R.string.mod_cat_pcm_ladder_desc), Color.Unspecified),
        )
        WccModule.CMMS -> emptyList()
    }.map {
        // every module category says something under its title, as the CMMS ones do (CA-27); until its
        // rail answers, the same "Loading…" its card shows
        it.copy(live = com.example.wcc_companion_app.ui.rails.RailLive.module(moduleRails[it.id]) ?: ModuleText.s(R.string.mod_loading))
    } }

    // Rail order locked: Tickets → WO → Equipment → Toolings → Inventory → History
    // (the texts are read here, in composition, so a language change still rebuilds the list)
    val railTexts = listOf(
        androidx.compose.ui.res.stringResource(R.string.rail_tickets),
        androidx.compose.ui.res.stringResource(R.string.rail_tickets_desc),
        androidx.compose.ui.res.stringResource(R.string.rail_work_orders),
        androidx.compose.ui.res.stringResource(R.string.rail_work_orders_desc),
        androidx.compose.ui.res.stringResource(R.string.rail_equipment),
        androidx.compose.ui.res.stringResource(R.string.rail_equipment_desc),
        androidx.compose.ui.res.stringResource(R.string.rail_toolings),
        androidx.compose.ui.res.stringResource(R.string.rail_toolings_desc),
        androidx.compose.ui.res.stringResource(R.string.rail_inventory),
        androidx.compose.ui.res.stringResource(R.string.rail_inventory_desc),
        androidx.compose.ui.res.stringResource(R.string.rail_history),
        androidx.compose.ui.res.stringResource(R.string.rail_history_desc),
    )
    // CA-27 "Title + live line": what is waiting in each category, from data the rails already hold
    val liveLines = remember(tickets, workOrders, today, equipment.size, toolings.size, toolingsMissing, parts) {
        val rl = com.example.wcc_companion_app.ui.rails.RailLive
        mapOf(
            "tickets" to rl.tickets(tickets.map { it.status }),
            "work_orders" to rl.workOrders(workOrders.map { it.status to it.scheduled_date }, today),
            "equipment" to rl.machines(equipment.size),
            "toolings" to rl.toolings(toolings.size, toolingsMissing),
            "inventory" to rl.parts(
                parts.count {
                    when (com.example.wcc_companion_app.ui.inventory.classifyStock(it)) {
                        com.example.wcc_companion_app.ui.inventory.StockState.OUT,
                        com.example.wcc_companion_app.ui.inventory.StockState.REORDER,
                        com.example.wcc_companion_app.ui.inventory.StockState.NO_VENDOR -> true
                        else -> false
                    }
                },
                parts.size
            ),
            "history" to rl.HISTORY,
        )
    }
    val cmmsCategories = remember(railTexts, liveLines) {
        listOf(
            MmmCategory(id = "tickets", title = railTexts[0], icon = Icons.Rounded.ConfirmationNumber, description = railTexts[1], color = Color(0xFFFF1744)),
            MmmCategory(id = "work_orders", title = railTexts[2], icon = Icons.Rounded.Build, description = railTexts[3], color = Color(0xFFFF9100)),
            MmmCategory(id = "equipment", title = railTexts[4], icon = Icons.Rounded.Settings, description = railTexts[5], color = Color(0xFFD500F9)),
            MmmCategory(id = "toolings", title = railTexts[6], icon = Icons.Rounded.Construction, description = railTexts[7], color = Color(0xFF7C4DFF)),
            MmmCategory(id = "inventory", title = railTexts[8], icon = Icons.Rounded.Inventory2, description = railTexts[9], color = Color(0xFF00E5FF)),
            MmmCategory(id = "history", title = railTexts[10], icon = Icons.Rounded.History, description = railTexts[11], color = Color(0xFF1DE9B6)),
        ).map { it.copy(live = liveLines[it.id]) }
    }
    val categories = if (module == WccModule.CMMS) cmmsCategories else moduleCategories

    var showQuitDialog by remember { mutableStateOf(false) }
    val activity = LocalContext.current as? Activity
    var showBetaDisclaimer by remember {
        mutableStateOf(!authRepository.isBetaDisclaimerAccepted())
    }
    var showBetaBanner by remember {
        mutableStateOf(!authRepository.isBetaBannerDismissed())
    }

    // First sign-in on this phone: the switcher opens so the user picks (grill Q39), after the Open Beta notice.
    fun openFirstPick() {
        if (ModuleSwitchRules.opensFirstPick(moduleViewModel.hasChosenModule(), showBetaDisclaimer)) {
            moduleKnob.open("first")
        }
    }
    LaunchedEffect(Unit) { openFirstPick() }

    if (showBetaDisclaimer) {
        com.example.wcc_companion_app.ui.components.OpenBetaDisclaimerDialog(
            onAccept = {
                authRepository.setBetaDisclaimerAccepted(true)
                showBetaDisclaimer = false
                openFirstPick()   // in the same step as the notice closing: the guide waits for both, so it cannot slip in first
            }
        )
    }

    BackHandler(enabled = overlays.anyOverlay) {
        overlays.popTop()
    }

    // Root back (category rail, no overlay): MmmLayout's BackHandler is off at CATEGORY,
    // so this asks before finishing the Activity.
    BackHandler(enabled = !overlays.anyOverlay) {
        showQuitDialog = true
    }

    if (showQuitDialog) {
        // CA-27: the app's own dialog, not the stock Material one
        com.example.wcc_companion_app.ui.components.WccConfirmDialog(
            title = ModuleText.s(R.string.ui_quit_title),
            message = ModuleText.s(R.string.ui_quit_message),
            confirmLabel = ModuleText.s(R.string.ui_quit_confirm),
            onConfirm = {
                showQuitDialog = false
                activity?.finish()
            },
            dismissLabel = ModuleText.s(R.string.ui_quit_stay),
            onDismiss = { showQuitDialog = false },
            destructive = true,
        )
    }

    val equipmentById = remember(equipment) { equipment.associateBy { it.equip_id } }
    androidx.compose.runtime.CompositionLocalProvider(
        com.example.wcc_companion_app.ui.components.LocalEquipmentLookup provides { id -> equipmentById[id] }
    ) {
    Box {
      // key(module): a module switch swaps the whole category list, and MmmLayout keeps
      // scroll / focus / gesture state sized to the list it started with — rebuild it fresh.
      key(module) {
        MmmLayout(
            isDark = isDark,
            categories = categories,
            itemsProvider = { category ->
                if (module != WccModule.CMMS) {
                    return@MmmLayout moduleRails[category.id] ?: listOf(moduleLoadingItem(category.title))
                }
                when (category.id) {
                    "tickets" -> railTickets
                    "work_orders" -> railWorkOrders
                    "equipment" -> filteredEquipment // empty query+chip ⇒ full list
                    "toolings" -> if (toolingsTableOnline) {
                        filteredToolings // empty query ⇒ full list; may be empty if filtered out
                    } else {
                        toolingPlaceholder
                    }
                    "inventory" -> filteredParts // empty query+chip ⇒ full list
                    "history" -> historyItems
                    else -> emptyList()
                }
            },
            hasItemFilterBar = { category ->
                category.id == "equipment" ||
                    category.id == "toolings" ||
                    category.id == "inventory" ||
                    category.id == "tickets" ||
                    category.id == "work_orders"
            },
            itemsKey = workOrdersView,
            itemFilterBar = { category ->
                when (category.id) {
                    "tickets" -> com.example.wcc_companion_app.ui.components.MineFilterStrip(
                        mineOnly = ticketsMineOnly,
                        mineCount = myTickets.size,
                        totalCount = tickets.size,
                        onMineOnlyChange = { ticketsMineOnly = it }
                    )
                    "work_orders" -> com.example.wcc_companion_app.ui.components.WorkOrderFilterStrip(
                        view = workOrdersView,
                        dueCount = dueWorkOrders.size,
                        mineCount = myDueWorkOrders.size,
                        laterCount = laterWorkOrders.size,
                        onViewChange = { workOrdersPick = it }
                    )
                    "equipment" -> com.example.wcc_companion_app.ui.components.RailFilterStrip(
                        domain = com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT,
                        query = equipQuery,
                        chipId = equipCritChip,
                        matchCount = filteredEquipment.size,
                        totalCount = equipment.size,
                        onOpenSetup = {
                            overlays.filterSheetDomain =
                                com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT
                        },
                        onClear = {
                            equipQuery = ""
                            equipCritChip = null
                        }
                    )
                    "toolings" -> com.example.wcc_companion_app.ui.components.RailFilterStrip(
                        domain = com.example.wcc_companion_app.ui.components.RailFilterDomain.TOOLINGS,
                        query = toolingQuery,
                        chipId = null,
                        matchCount = if (toolingsTableOnline) filteredToolings.size else 0,
                        totalCount = if (toolingsTableOnline) toolings.size else 0,
                        onOpenSetup = {
                            overlays.filterSheetDomain =
                                com.example.wcc_companion_app.ui.components.RailFilterDomain.TOOLINGS
                        },
                        onClear = { toolingQuery = "" }
                    )
                    "inventory" -> com.example.wcc_companion_app.ui.components.RailFilterStrip(
                        domain = com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY,
                        query = invQuery,
                        chipId = invStockChip,
                        matchCount = filteredParts.size,
                        totalCount = parts.size,
                        onOpenSetup = {
                            overlays.filterSheetDomain =
                                com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY
                        },
                        onClear = {
                            invQuery = ""
                            invStockChip = null
                        }
                    )
                    else -> { /* tickets / WO / history — no rail filter */ }
                }
            },
            // Six independent rail containers (see ui/rails/RailContainers.kt)
            itemContent = { item, isFocused ->
                when (item) {
                    is ModuleRailItem -> {
                        // CA-22: a PPCL record card opens its full record (null = older than the loaded list: no action)
                        val record = remember(item) { moduleViewModel.ppclRecordFor(item.key) }
                        // CA-21: a WorkBlock card opens its block; the first card starts one
                        val block = remember(item) { moduleViewModel.pprBlockFor(item.key) }
                        val isStart = item.key == com.example.wcc_companion_app.ui.modules.ModuleRailItems.PPR_WB_START
                        // CA-22: a Checklists card continues its draft, the first starts one; a queue card is decided
                        val ppclDraft = remember(item) { moduleViewModel.ppclDraftFor(item.key) }
                        val ppclRequest = remember(item) { moduleViewModel.ppclRequestFor(item.key) }
                        val isPpclStart = item.key == com.example.wcc_companion_app.ui.ppcl.PpclRailItems.START
                        ModuleMmmItem(
                            item = item,
                            isFocused = isFocused,
                            onOpen = when {
                                record != null -> ({ overlays.moduleRecord = record })
                                block != null -> ({ workBlockOpen = block })
                                isStart -> ({ workBlockStart = true })
                                ppclDraft != null -> ({ ppclRunOpen = ppclDraft })
                                ppclRequest != null -> ({ ppclDecide = ppclRequest })
                                isPpclStart -> ({ ppclStart = true })
                                else -> null
                            },
                            openLabel = when {
                                isStart -> androidx.compose.ui.res.stringResource(R.string.mod_wb_start_btn)
                                block != null && moduleViewModel.pprBlockIsMine(item.key) -> androidx.compose.ui.res.stringResource(R.string.mod_wb_log_hours)
                                isPpclStart -> androidx.compose.ui.res.stringResource(R.string.mod_pc_start_btn)
                                ppclDraft != null -> androidx.compose.ui.res.stringResource(R.string.mod_pc_open_btn)
                                ppclRequest != null -> androidx.compose.ui.res.stringResource(R.string.mod_pc_decide_btn)
                                else -> null
                            },
                            openIcon = when {
                                isStart || isPpclStart -> Icons.Rounded.PlayArrow
                                block != null && moduleViewModel.pprBlockIsMine(item.key) -> Icons.Rounded.MoreTime
                                ppclDraft != null -> Icons.Rounded.EditNote
                                ppclRequest != null -> Icons.Rounded.FactCheck
                                else -> Icons.Rounded.Info
                            },
                        )
                    }
                    is com.example.wcc_companion_app.data.remote.models.TicketDto -> {
                        com.example.wcc_companion_app.ui.rails.TicketRailContainer(
                            ticket = item,
                            isFocused = isFocused,
                            canCloseout = canSignOff,
                            canHold = canHold,
                            onTakeover = { overlays.takeoverTicket = it },
                            onCloseout = { overlays.closeoutTicket = it },
                            onHold = { overlays.holdTicket = it }
                        )
                    }
                    is com.example.wcc_companion_app.data.remote.models.WorkOrderDto -> {
                        com.example.wcc_companion_app.ui.rails.WorkOrderRailContainer(
                            wo = item,
                            isFocused = isFocused,
                            onTakeover = { overlays.activeWorkOrder = it }
                        )
                    }
                    is com.example.wcc_companion_app.data.remote.models.EquipmentDto -> {
                        com.example.wcc_companion_app.ui.rails.EquipmentRailContainer(
                            equipment = item,
                            isFocused = isFocused,
                            onOpen = { overlays.selectedEquipment = it },
                            onScan = {
                                overlays.scanStatus = null
                                overlays.showEquipScanner = true
                            }
                        )
                    }
                    is com.example.wcc_companion_app.data.remote.models.ToolingDto -> {
                        com.example.wcc_companion_app.ui.rails.ToolingRailContainer(
                            tooling = item,
                            isFocused = isFocused,
                            onOpen = { overlays.selectedTooling = it },
                            onScan = {   // CA-73: "Scan a tool" - the app's scanner; a tool's code opens its page
                                overlays.scanStatus = null
                                overlays.showEquipScanner = true
                            }
                        )
                    }
                    is com.example.wcc_companion_app.ui.toolings.ToolingPlaceholder -> {
                        com.example.wcc_companion_app.ui.rails.ToolingRailContainer(
                            tooling = null,
                            isFocused = isFocused,
                            registryMissing = item.registryMissing
                        )
                    }
                    is com.example.wcc_companion_app.data.remote.models.InventoryPartDto -> {
                        com.example.wcc_companion_app.ui.rails.InventoryRailContainer(
                            part = item,
                            isFocused = isFocused,
                            onOpen = { overlays.selectedPart = it }
                        )
                    }
                    is com.example.wcc_companion_app.ui.history.HistoryRailItem -> {
                        com.example.wcc_companion_app.ui.rails.HistoryRailContainer(
                            item = item,
                            isFocused = isFocused,
                            onFilter = { historyViewModel.setFilter(it) },
                            onOpenEvent = { overlays.selectedHistoryEvent = it },
                            onOpenWo = { overlays.selectedHistoryWo = it }
                        )
                    }
                }
            },
            onItemSelected = { item ->
                when (item) {
                    is com.example.wcc_companion_app.data.remote.models.TicketDto ->
                        overlays.selectedTicket = item
                    is com.example.wcc_companion_app.data.remote.models.WorkOrderDto ->
                        overlays.activeWorkOrder = item
                    is com.example.wcc_companion_app.data.remote.models.EquipmentDto ->
                        overlays.selectedEquipment = item
                    is com.example.wcc_companion_app.data.remote.models.ToolingDto ->
                        overlays.selectedTooling = item
                    is com.example.wcc_companion_app.data.remote.models.InventoryPartDto ->
                        overlays.selectedPart = item
                    is com.example.wcc_companion_app.ui.history.HistoryRailItem.Event ->
                        overlays.selectedHistoryEvent = item.ticket
                    is com.example.wcc_companion_app.ui.history.HistoryRailItem.WorkOrder ->
                        overlays.selectedHistoryWo = item.wo
                }
            },
            onRefresh = if (module == WccModule.CMMS) resync else ({ moduleViewModel.load(module) }),
            onLogout = handleLogout,
            moduleKnob = moduleKnob,
            currentModule = module,
            profileModuleAccess = ModuleShift.accessView(module, moduleMe[module]),
            onProfileOpened = { if (module == WccModule.PPR || module == WccModule.PPCL) moduleViewModel.refreshAccess() },
            profileUnsentCount = { syncCoordinator.unsentCount() },
            profileIsPaired = { authRepository.isPaired() },
            onProfileSyncNow = resync,
            introProgress = { menuIntro.value },
            profileLocale = appLocale,
            onProfileLocaleSelected = onLocaleSelected,
            onProfilePairPhone = onPairPhone,
            background = {
                // the switcher previews the module on its beam; the favourite counter fades toward it
                ModuleBackground(
                    isDark = isDark,
                    module = if (moduleKnob.isOpen) (moduleKnob.beamModule ?: module) else module,
                    override = moduleKnob.preview?.let { it to moduleKnob.previewFraction },
                    // CA-28: hold still under dialogs and the scanner
                    animate = !overlays.anyOverlay
                )
            },
            snackbarHostState = snackbarHostState,
            navController = mmmNav,
            profileViewModel = profileViewModel,
            initialCategoryId = authRepository.getLastRailCategoryId(),
            onCategorySettled = { id -> authRepository.setLastRailCategoryId(id) },
            myShiftContent = { close ->
                // Identity from the same ProfileViewModel / GET me as Profile.
                if (module == WccModule.CMMS) {
                    com.example.wcc_companion_app.ui.panels.MyShiftPanel(
                        isDark = isDark,
                        tickets = tickets,
                        workOrders = workOrders,
                        onOpenTicket = { overlays.selectedTicket = it },
                        onOpenWorkOrder = { overlays.activeWorkOrder = it },
                        onClose = close,
                        profileViewModel = profileViewModel
                    )
                } else {
                    // CA-19: My Shift follows the module (the module can't change while a panel is open)
                    com.example.wcc_companion_app.ui.panels.ModuleShiftPanel(
                        isDark = isDark,
                        module = module,
                        shift = moduleShift,
                        profileViewModel = profileViewModel,
                        onRefresh = { moduleViewModel.load(module) },
                        onClose = close
                    )
                }
            },
            searchContent = { close ->
                // PCM: a machine found or scanned here shows who is responsible. Cleared when the panel
                // opens afresh - not on dispose, which also fires on rotation and lost the answer.
                val searchOpened = androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf(false) }
                LaunchedEffect(Unit) {
                    if (!searchOpened.value) {
                        moduleViewModel.clearRaci()
                        moduleViewModel.clearSearch()
                        searchOpened.value = true
                    }
                }
                if (module == WccModule.PPR || module == WccModule.PPCL) {
                    // CA-19: PPR finds lines / products (scan a machine -> its line); PPCL finds records
                    com.example.wcc_companion_app.ui.panels.ModuleSearchPanel(
                        isDark = isDark,
                        module = module,
                        view = moduleSearch,
                        onQuery = { q -> if (module == WccModule.PPR) moduleViewModel.searchPpr(q) else moduleViewModel.searchPpcl(q) },
                        onScanMachine = { code -> moduleViewModel.scanPpr(code) },
                        onPickLine = { l -> moduleViewModel.focusPprLine(l.name, listOf(l)) },
                        onClose = close
                    )
                } else com.example.wcc_companion_app.ui.panels.SearchPanel(
                    module = module,
                    raci = moduleRaci,
                    onMachine = if (module == WccModule.PCM) { id, name -> moduleViewModel.loadRaci(id, name) } else null,
                    isDark = isDark,
                    tickets = tickets,
                    workOrders = workOrders,
                    apiService = apiService,
                    onOpenTicket = { openTicketFromScan(it) },
                    onOpenEquipment = {
                        mmmNav.focusCategory("equipment")
                        overlays.selectedEquipment = it
                    },
                    onOpenPart = {
                        mmmNav.focusCategory("inventory")
                        overlays.selectedPart = it
                    },
                    onOpenTooling = {   // CA-73
                        mmmNav.focusCategory("toolings")
                        overlays.selectedTooling = it
                    },
                    onOpenWorkOrder = { openWorkOrderFromScan(it) },
                    onClose = close
                )
            }
        )
      }

        if (!mmmNav.currentDepth.isPanel) {
            val showBanner = showBetaBanner && !showBetaDisclaimer
            Column(
                modifier = Modifier
                    .align(Alignment.TopCenter)
                    .fillMaxWidth()
                    .statusBarsPadding()
                    .displayCutoutPadding()
            ) {
                if (showBanner) {
                    com.example.wcc_companion_app.ui.components.OpenBetaBanner(
                        onDismiss = {
                            authRepository.setBetaBannerDismissed(true)
                            showBetaBanner = false
                        }
                    )
                }
                com.example.wcc_companion_app.ui.components.WccTopBar(
                    modifier = Modifier.graphicsLayer {
                        val t = com.example.wcc_companion_app.ui.theme.WccMotion.topBarFor(menuIntro.value)
                        alpha = t
                        translationY = (1f - t) * (-8).dp.toPx()
                    },
                    initials = com.example.wcc_companion_app.ui.components.initialsOf(myFullName ?: myUserName),
                    autoOpenGuide = menuSettled && !moduleKnob.isOpen && !showBetaDisclaimer && !overlays.anyOverlay,
                    isDark = isDark,
                    liveBadge = liveBadge,
                    factoryHealth = factoryHealth,
                    factoryHealthStale = factoryHealthStale,
                    currentLocale = appLocale,
                    onToggleTheme = onToggleTheme,
                    onOpenProfile = {
                        mmmNav.open(com.example.wcc_companion_app.ui.components.NavDepth.PROFILE)
                    },
                    onResync = resync,
                    onLiveBadgeClick = {
                        when (val b = liveBadge) {
                            is com.example.wcc_companion_app.data.sync.LiveBadgeState.Syncing ->
                                if (b.remaining > 0) overlays.showOutboxSheet = true else resync()
                            is com.example.wcc_companion_app.data.sync.LiveBadgeState.OfflineUnsynced,
                            is com.example.wcc_companion_app.data.sync.LiveBadgeState.Conflict,
                            is com.example.wcc_companion_app.data.sync.LiveBadgeState.Kept ->
                                overlays.showOutboxSheet = true
                            else -> {
                                resync()
                                // CA-04: refusals kept after "Got it" must stay reachable
                                scope.launch {
                                    if (syncCoordinator.keptCount() > 0) overlays.showOutboxSheet = true
                                }
                            }
                        }
                    },
                    onLocaleSelected = onLocaleSelected,
                    applyStatusBars = false,
                    module = module,
                    onModuleChipHold = { fastSwitch() },
                )
            }
        }

        // Above the rail AND the top bar: the knob owns the whole screen while it is open.
        if (moduleKnob.isOpen) {
            ModuleKnobOverlay(
                state = moduleKnob,
                current = module,
                ring = knobRing,
                favourites = favourites,
                access = moduleAccess,
                isDark = isDark,
                bulbOnLeft = knobOnLeft,
                onEnter = { next -> switchModule(next, fast = false) },
                onFastSwitch = { fastSwitch() },
                onDismiss = {
                    if (moduleKnob.reason == "first") moduleViewModel.markChosen()
                    moduleKnob.close()
                }
            )
        }

        if (overlays.showOutboxSheet) {
            com.example.wcc_companion_app.ui.sync.OutboxSheet(
                onDismiss = { overlays.showOutboxSheet = false },
                onRetry = {
                    resync()
                }
            )
        }

        overlays.selectedTicket?.let { ticket ->
            com.example.wcc_companion_app.ui.tickets.TicketDetailScreen(
                ticket = ticket,
                onClose = { overlays.selectedTicket = null }
            )
        }

        /**
         * CA-77 (Redmi A5, 10 Dec): offline, a saved action is only on this phone until the plant network is back -
         * say that, not "logged" / "closed" / "completed" (the Sync queue sends it, nothing is lost).
         */
        fun savedText(sentText: String): String = when (syncCoordinator.badgeState.value) {
            is com.example.wcc_companion_app.data.sync.LiveBadgeState.Offline,
            is com.example.wcc_companion_app.data.sync.LiveBadgeState.OfflineUnsynced -> ModuleText.s(R.string.mod_wb_saved_phone)
            else -> sentText
        }

        overlays.takeoverTicket?.let { ticket ->
            com.example.wcc_companion_app.ui.tickets.TicketTakeoverScreen(
                ticket = ticket,
                onDismiss = { overlays.takeoverTicket = null },
                onComplete = {
                    overlays.takeoverTicket = null
                    ticketViewModel.loadTickets()
                    scope.launch { snackbarHostState.showSnackbar(savedText(ModuleText.s(R.string.ui_snack_intervention_logged))) }
                }
            )
        }

        overlays.closeoutTicket?.let { ticket ->
            com.example.wcc_companion_app.ui.tickets.TicketCloseoutScreen(
                ticket = ticket,
                onDismiss = { overlays.closeoutTicket = null },
                onComplete = {
                    overlays.closeoutTicket = null
                    ticketViewModel.loadTickets()
                    // History is a separate feed — must refresh or closed events never appear.
                    historyViewModel.loadHistory()
                    scope.launch { snackbarHostState.showSnackbar(savedText(ModuleText.s(R.string.ui_snack_ticket_closed))) }
                }
            )
        }

        overlays.holdTicket?.let { ticket ->
            com.example.wcc_companion_app.ui.tickets.TicketHoldScreen(
                ticket = ticket,
                onDismiss = { overlays.holdTicket = null },
                onComplete = {
                    overlays.holdTicket = null
                    ticketViewModel.loadTickets()
                    scope.launch { snackbarHostState.showSnackbar(savedText(ModuleText.s(R.string.ui_snack_ticket_on_hold))) }
                }
            )
        }

        overlays.selectedEquipment?.let { eq ->
            val openOnAsset = tickets.filter {
                it.equip_id == eq.equip_id && !it.status.equals("CLOSED", ignoreCase = true)
            }
            com.example.wcc_companion_app.ui.equipment.EquipmentDetailScreen(
                equipment = eq,
                openTickets = openOnAsset,
                onClose = { overlays.selectedEquipment = null },
                onOpenTicket = {
                    overlays.selectedEquipment = null
                    overlays.selectedTicket = it
                }
            )
        }

        overlays.selectedTooling?.let { tooling ->
            com.example.wcc_companion_app.ui.toolings.ToolingDetailScreen(
                tooling = tooling,
                onClose = { overlays.selectedTooling = null },
                machineName = tooling.linked_equip_id?.let { equipmentById[it]?.equip_name },   // CA-73
            )
        }

        overlays.selectedPart?.let { part ->
            com.example.wcc_companion_app.ui.inventory.InventoryDetailScreen(
                part = part,
                onClose = { overlays.selectedPart = null }
            )
        }

        overlays.selectedHistoryEvent?.let { ticket ->
            com.example.wcc_companion_app.ui.history.HistoryEventDetailScreen(
                ticket = ticket,
                onClose = { overlays.selectedHistoryEvent = null }
            )
        }

        overlays.selectedHistoryWo?.let { wo ->
            com.example.wcc_companion_app.ui.history.HistoryWoDetailScreen(
                wo = wo,
                onClose = { overlays.selectedHistoryWo = null }
            )
        }

        workBlockOpen?.let { ref ->
            com.example.wcc_companion_app.ui.ppr.WorkBlockScreen(
                ref = ref,
                onClose = { workBlockOpen = null; moduleViewModel.reloadPpr() }
            )
        }
        if (workBlockStart) {
            com.example.wcc_companion_app.ui.ppr.WorkBlockStartDialog(
                onDismiss = { workBlockStart = false },
                onStarted = { ref -> workBlockStart = false; workBlockOpen = ref; moduleViewModel.reloadPpr() }
            )
        }

        ppclRunOpen?.let { id ->
            com.example.wcc_companion_app.ui.ppcl.PpclRunScreen(
                runId = id,
                onClose = { ppclRunOpen = null; moduleViewModel.reloadPpclEntry() }
            )
        }
        if (ppclStart) {
            com.example.wcc_companion_app.ui.ppcl.PpclStartDialog(
                onDismiss = { ppclStart = false },
                onStarted = { id -> ppclStart = false; ppclRunOpen = id; moduleViewModel.reloadPpclEntry() }
            )
        }
        ppclDecide?.let { r ->
            com.example.wcc_companion_app.ui.ppcl.PpclDecideSheet(
                request = r,
                onDone = { ppclDecide = null; moduleViewModel.reloadPpclEntry() }
            )
        }

        overlays.moduleRecord?.let { record ->
            com.example.wcc_companion_app.ui.modules.PpclRecordDetailSheet(
                detail = record,
                onDismiss = { overlays.moduleRecord = null }
            )
        }

        overlays.activeWorkOrder?.let { wo ->
            com.example.wcc_companion_app.ui.workorders.WorkOrderExecutionScreen(
                wo = wo,
                onDismiss = { overlays.activeWorkOrder = null },
                onCompleted = { notice ->
                    overlays.activeWorkOrder = null
                    workOrderViewModel.loadWorkOrders()
                    scope.launch {
                        snackbarHostState.showSnackbar(savedText(ModuleText.s(R.string.ui_snack_wo_completed, wo.wo_id)))
                        // CA-55: what the server says about it (a qualification warning), in the person's language
                        notice?.let { snackbarHostState.showSnackbar(it, duration = SnackbarDuration.Long) }
                    }
                }
            )
        }

        if (overlays.showEquipScanner) {
            com.example.wcc_companion_app.ui.scan.ScannerScreen(
                title = com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_search_scan_qr),
                statusMessage = overlays.scanStatus,
                isLookingUp = overlays.isLookingUp,
                onClose = { overlays.showEquipScanner = false },
                onCodeScanned = { code ->
                    if (!overlays.isLookingUp) {
                        scope.launch {
                            overlays.isLookingUp = true
                            overlays.scanStatus = com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_scan_looking_up, code)
                            try {
                                val resp = apiService.scanLookup(code)
                                val body = resp.body()
                                if (resp.isSuccessful && body?.status == "success" && body.data != null) {
                                    overlays.showEquipScanner = false
                                    overlays.scanStatus = null
                                    overlays.scanResult = body.data
                                } else {
                                    // Fallback: local equipment cache only
                                    val hit = equipmentViewModel.findByAssetTag(code)
                                    if (hit != null) {
                                        overlays.showEquipScanner = false
                                        overlays.scanStatus = null
                                        overlays.scanResult = com.example.wcc_companion_app.data.remote.models.ScanLookupDataDto(
                                            code = code,
                                            kind = "equipment",
                                            hits = listOf(
                                                com.example.wcc_companion_app.data.remote.models.ScanLookupHitDto(
                                                    kind = "equipment",
                                                    data = mapOf(
                                                        "equip_id" to hit.equip_id,
                                                        "asset_uuid" to hit.asset_uuid,
                                                        "equip_name" to hit.equip_name,
                                                        "category" to hit.category,
                                                        "criticality" to hit.criticality,
                                                        "equipment_type" to hit.equipment_type,
                                                        "oem_brand" to hit.oem_brand,
                                                        "oem_model" to hit.oem_model,
                                                        "oem_serial" to hit.oem_serial,
                                                        "plant_name" to hit.plant_name,
                                                        "line_name" to hit.line_name,
                                                        "station_name" to hit.station_name
                                                    )
                                                )
                                            ),
                                            count = 1,
                                            open_tickets = tickets.filter {
                                                it.equip_id == hit.equip_id &&
                                                    !it.status.equals("CLOSED", ignoreCase = true)
                                            },
                                            open_work_orders = workOrders.filter {
                                                it.equipment_id == hit.equip_id &&
                                                    !it.status.equals("Completed", ignoreCase = true) &&
                                                    !it.status.equals("Cancelled", ignoreCase = true) &&
                                                    !it.status.equals("Missed", ignoreCase = true)
                                            }
                                        )
                                    } else {
                                        overlays.scanStatus = body?.message
                                            ?: com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_scan_nothing_for, code)
                                    }
                                }
                            } catch (e: Exception) {
                                overlays.scanStatus = com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_scan_unreachable)
                            }
                            overlays.isLookingUp = false
                        }
                    }
                }
            )
        }

        overlays.scanResult?.let { result ->
            com.example.wcc_companion_app.ui.scan.ScanResultModal(
                result = result,
                onDismiss = { overlays.scanResult = null },
                onScanAgain = {
                    overlays.scanResult = null
                    overlays.scanStatus = null
                    overlays.showEquipScanner = true
                },
                onOpenEquipment = {
                    overlays.scanResult = null
                    mmmNav.focusCategory("equipment")
                    overlays.selectedEquipment = it
                },
                onOpenPart = {
                    overlays.scanResult = null
                    mmmNav.focusCategory("inventory")
                    overlays.selectedPart = it
                },
                onOpenTooling = {   // CA-73
                    overlays.scanResult = null
                    mmmNav.focusCategory("toolings")
                    overlays.selectedTooling = it
                },
                onOpenTicket = { t ->
                    overlays.scanResult = null
                    openTicketFromScan(t)
                },
                onOpenWorkOrder = { wo ->
                    overlays.scanResult = null
                    openWorkOrderFromScan(wo)
                },
                picUnlisted = { id -> tickets.any { it.ticket_id == id && it.picUnlisted } }
            )
        }

        overlays.filterSheetDomain?.let { domain ->
            val chips = when (domain) {
                com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT -> listOf(
                    com.example.wcc_companion_app.ui.components.RailFilterChip("A", com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_card_pill_crit, "A").uppercase()),
                    com.example.wcc_companion_app.ui.components.RailFilterChip("B", com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_card_pill_crit, "B").uppercase()),
                    com.example.wcc_companion_app.ui.components.RailFilterChip("C", com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_card_pill_crit, "C").uppercase())
                )
                com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY -> listOf(
                    com.example.wcc_companion_app.ui.components.RailFilterChip("healthy", com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_langpicker_ok)),
                    com.example.wcc_companion_app.ui.components.RailFilterChip("low", com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_filter_low)),
                    com.example.wcc_companion_app.ui.components.RailFilterChip("reorder", com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_filter_reorder)),
                    com.example.wcc_companion_app.ui.components.RailFilterChip("out", com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_filter_out))
                )
                com.example.wcc_companion_app.ui.components.RailFilterDomain.TOOLINGS -> emptyList()
            }
            com.example.wcc_companion_app.ui.components.RailFilterSheet(
                domain = domain,
                query = when (domain) {
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT -> equipQuery
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.TOOLINGS -> toolingQuery
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY -> invQuery
                },
                chipId = when (domain) {
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT -> equipCritChip
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY -> invStockChip
                    else -> null
                },
                chips = chips,
                matchCount = when (domain) {
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT ->
                        filteredEquipment.size
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.TOOLINGS ->
                        if (toolingsTableOnline) filteredToolings.size else 0
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY ->
                        filteredParts.size
                },
                totalCount = when (domain) {
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT -> equipment.size
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.TOOLINGS ->
                        if (toolingsTableOnline) toolings.size else 0
                    com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY -> parts.size
                },
                onQueryChange = { q ->
                    when (domain) {
                        com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT ->
                            equipQuery = q
                        com.example.wcc_companion_app.ui.components.RailFilterDomain.TOOLINGS ->
                            toolingQuery = q
                        com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY ->
                            invQuery = q
                    }
                },
                onChipSelect = { id ->
                    when (domain) {
                        com.example.wcc_companion_app.ui.components.RailFilterDomain.EQUIPMENT ->
                            equipCritChip = id
                        com.example.wcc_companion_app.ui.components.RailFilterDomain.INVENTORY ->
                            invStockChip = id
                        else -> {}
                    }
                },
                onDismiss = { overlays.filterSheetDomain = null },
                onApply = { overlays.filterSheetDomain = null }
            )
        }
    }
    } // CompositionLocalProvider (LocalEquipmentLookup)
}

