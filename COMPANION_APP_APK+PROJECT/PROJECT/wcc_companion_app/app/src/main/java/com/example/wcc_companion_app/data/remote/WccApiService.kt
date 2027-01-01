package com.example.wcc_companion_app.data.remote

import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.remote.models.WccApiResponse
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.data.remote.models.TakeoverRequestDto
import com.example.wcc_companion_app.data.remote.models.CloseoutRequestDto
import com.example.wcc_companion_app.data.remote.models.HoldRequestDto
import com.example.wcc_companion_app.data.remote.models.TeamMemberDto
import com.example.wcc_companion_app.data.remote.models.TicketActionDto
import com.example.wcc_companion_app.data.remote.models.InventoryPartDto
import com.example.wcc_companion_app.data.remote.models.TicketCommentDto
import com.example.wcc_companion_app.data.remote.models.CompanionListResponseDto
import com.example.wcc_companion_app.data.remote.models.CompanionStatusResponseDto
import com.example.wcc_companion_app.data.remote.models.AddCommentRequestDto
import com.example.wcc_companion_app.data.remote.models.EquipmentDto
import okhttp3.MultipartBody
import okhttp3.RequestBody
import okhttp3.ResponseBody
import retrofit2.Response
import retrofit2.http.*

interface WccApiService {
    @GET("tickets")
    suspend fun getTickets(
        @Query("status") status: String? = null,
        @Query("page") page: Int = 1,
        @Query("per_page") perPage: Int = 50
    ): Response<WccApiResponse<List<TicketDto>>>

    @GET("tickets/{id}")
    suspend fun getTicket(
        @Path("id") id: String
    ): Response<WccApiResponse<TicketDto>>

    @GET("me")
    suspend fun getCurrentUser(): Response<WccApiResponse<Map<String, Any>>>

    @POST("ticket-actions")
    suspend fun logAction(
        @Body action: Map<String, String>
    ): Response<WccApiResponse<Map<String, Int>>>

    @PUT("tickets/{id}")
    suspend fun updateTicket(
        @Path("id") id: String,
        @Body updates: Map<String, String>
    ): Response<WccApiResponse<Unit>>

    @GET("work-orders")
    suspend fun getWorkOrders(
        @Query("status") status: String? = null,
        @Query("page") page: Int = 1,
        @Query("per_page") perPage: Int = 50
    ): Response<WccApiResponse<List<WorkOrderDto>>>

    @PUT("work-orders/{id}")
    suspend fun updateWorkOrder(
        @Path("id") id: Int,
        @Body updates: Map<String, String>
    ): Response<WccApiResponse<Unit>>

    // --- NEW TICKET WORKFLOW ENDPOINTS ---

    // Note: These hit the root /api/ directory, not /api/v1/resources/
    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/submit_takeover.php")
    suspend fun submitTakeover(
        @Body request: TakeoverRequestDto,
        // CA-04: the queued action's id (repeats recognisable) and when it was made (server clock);
        // the server ignores them until X-09 - they never change what the body says
        @Header("X-Client-Action-Id") actionId: String? = null,
        @Header("X-Client-Made-At") madeAt: String? = null,
    ): Response<Map<String, String>>

    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/submit_closeout.php")
    suspend fun submitCloseout(
        @Body request: CloseoutRequestDto,
        // CA-04: the queued action's id (repeats recognisable) and when it was made (server clock);
        // the server ignores them until X-09 - they never change what the body says
        @Header("X-Client-Action-Id") actionId: String? = null,
        @Header("X-Client-Made-At") madeAt: String? = null,
    ): Response<Map<String, String>>

    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/submit_hold.php")
    suspend fun submitHold(
        @Body request: HoldRequestDto,
        // CA-04: the queued action's id (repeats recognisable) and when it was made (server clock);
        // the server ignores them until X-09 - they never change what the body says
        @Header("X-Client-Action-Id") actionId: String? = null,
        @Header("X-Client-Made-At") madeAt: String? = null,
    ): Response<Map<String, String>>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/get_team.php")
    suspend fun getTeamMembers(
        @Query("role") role: String = "technical"
    ): Response<com.example.wcc_companion_app.data.remote.models.LegacyTeamResponseDto>

    /**
     * Who is Responsible / Accountable for one machine (People & Competence, CA-19): the audience's
     * people, with `raci` on those marked. R and A only; people outside [audience] never appear.
     */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/get_team.php")
    suspend fun getTeamForEquipment(
        @Query("equip_id") equipId: Int,
        @Query("audience") audience: String
    ): Response<com.example.wcc_companion_app.data.remote.models.LegacyTeamResponseDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @FormUrlEncoded
    @POST("/login.php")
    suspend fun loginForm(
        @Field("username") user: String,
        @Field("password") pass: String
    ): Response<ResponseBody>

    // These hit the standard v1 REST API
    @GET("inventory")
    suspend fun getInventory(
        @Query("search") search: String? = null,
        @Query("per_page") perPage: Int = 100,
        @Query("page") page: Int = 1
    ): Response<WccApiResponse<List<InventoryPartDto>>>

    /** Free-text equipment search (name / asset tag / model). `page` added so the
     *  reference cache can page past the server's 100-row cap and load the full fleet. */
    @GET("equipment")
    suspend fun searchEquipment(
        @Query("search") search: String? = null,
        @Query("per_page") perPage: Int = 25,
        @Query("page") page: Int = 1
    ): Response<WccApiResponse<List<com.example.wcc_companion_app.data.remote.models.EquipmentDto>>>

    /** CA-29: every tooling, paged (api/v1/resources/toolings.php: view_toolings, deleted_at IS NULL,
     *  newest first, at most 100 a page). The companion list below stops at the newest 50. */
    @GET("toolings")
    suspend fun listToolings(
        @Query("per_page") perPage: Int = V1_PAGE_CAP,
        @Query("page") page: Int = 1
    ): Response<WccApiResponse<List<com.example.wcc_companion_app.data.remote.models.ToolingDto>>>

    /** Exact asset-tag lookup used by the QR/barcode scanner. */
    @GET("equipment")
    suspend fun findEquipmentByAssetTag(
        @Query("asset_uuid") assetUuid: String
    ): Response<WccApiResponse<List<com.example.wcc_companion_app.data.remote.models.EquipmentDto>>>

    @GET("ticket-actions")
    suspend fun getTicketActions(
        @Query("ticket_id") ticketId: String
    ): Response<WccApiResponse<List<TicketActionDto>>>

    @GET("equipment/{id}")
    suspend fun getEquipment(
        @Path("id") id: Int
    ): Response<WccApiResponse<EquipmentDto>>

    /**
     * Factory health — read-only parity with `_maint/active_tickets.php` health panel.
     * Does not modify the web page.
     */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/companion/factory_health.php")
    suspend fun getFactoryHealth(): Response<com.example.wcc_companion_app.data.remote.models.FactoryHealthResponseDto>

    /**
     * CA-93 / X-17 (COMPANION_APP_CHANGES 14): a phone signing out ends its own pairing. The key goes in the header
     * explicitly - the phone has already forgotten it, so the interceptor sends none. 200 = revoked, 401 = already gone.
     */
    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/companion/unpair.php")
    suspend fun unpairDevice(@Header("X-WCC-Device") deviceKey: String): Response<com.google.gson.JsonObject>

    /** Companion JSON comments — does not replace web HTML get_comments.php */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/companion/ticket_comments.php")
    suspend fun getTicketComments(
        @Query("ticket_id") ticketId: String
    ): Response<CompanionListResponseDto<TicketCommentDto>>

    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/companion/ticket_comments.php")
    suspend fun addTicketComment(
        @Body request: AddCommentRequestDto,
        // CA-04: the queued action's id (repeats recognisable) and when it was made (server clock);
        // the server ignores them until X-09 - they never change what the body says
        @Header("X-Client-Action-Id") actionId: String? = null,
        @Header("X-Client-Made-At") madeAt: String? = null,
    ): Response<CompanionStatusResponseDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/companion/work_order.php")
    suspend fun getWorkOrderDetail(
        @Query("wo_id") woId: Int
    ): Response<com.example.wcc_companion_app.data.remote.models.CompanionWoResponseDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/companion/work_order.php")
    suspend fun workOrderAction(
        @Body request: com.example.wcc_companion_app.data.remote.models.CompanionWoRequestDto,
        // CA-04: the queued action's id (repeats recognisable) and when it was made (server clock);
        // the server ignores them until X-09 - they never change what the body says
        @Header("X-Client-Action-Id") actionId: String? = null,
        @Header("X-Client-Made-At") madeAt: String? = null,
    ): Response<com.example.wcc_companion_app.data.remote.models.CompanionWoResponseDto>

    /** QR / DataMatrix → equipment | part | tooling */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/companion/scan_lookup.php")
    suspend fun scanLookup(
        @Query("code") code: String
    ): Response<com.example.wcc_companion_app.data.remote.models.ScanLookupResponseDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/companion/toolings.php")
    suspend fun searchToolings(
        @Query("search") search: String? = null,
        @Query("barcode") barcode: String? = null
    ): Response<com.example.wcc_companion_app.data.remote.models.CompanionListResponseDto<com.example.wcc_companion_app.data.remote.models.ToolingDto>>

    /** Gamified proficiencies + manual skills for Profile trophy case. */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/companion/profile_achievements.php")
    suspend fun getProfileAchievements(): Response<com.example.wcc_companion_app.data.remote.models.AchievementsResponseDto>

    /** Offline-queued photo evidence upload. */
    @Headers("DynamicBaseUrl-Skip: true")
    @Multipart
    @POST("/api/companion/evidence_upload.php")
    suspend fun uploadEvidence(
        @Part("parent_type") parentType: RequestBody,
        @Part("parent_id") parentId: RequestBody,
        @Part("caption") caption: RequestBody,
        @Part file: MultipartBody.Part,
        // CA-04: the queued action's id (repeats recognisable) and when it was made (server clock);
        // the server ignores them until X-09 - they never change what the body says
        @Header("X-Client-Action-Id") actionId: String? = null,
        @Header("X-Client-Made-At") madeAt: String? = null,
    ): Response<com.example.wcc_companion_app.data.remote.models.EvidenceUploadResponseDto>

    // ── Module menus (DR-01): read-only. PPR / PPCL authenticate these through the CMMS
    //    session cookie the app holds from /login.php (ppr_current_user checks it first). ──

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/auth.php")
    suspend fun pprMe(): Response<com.example.wcc_companion_app.data.remote.models.ModuleMeResponseDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppcl/auth.php")
    suspend fun ppclMe(): Response<com.example.wcc_companion_app.data.remote.models.ModuleMeResponseDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/shifts.php")
    suspend fun pprShifts(): Response<com.example.wcc_companion_app.data.remote.models.PprShiftsResponseDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/analytics.php?view=dashboard")
    suspend fun pprDashboard(
        @Query("businessDate") businessDate: String,
        @Query("shiftId") shiftId: String
    ): Response<com.example.wcc_companion_app.data.remote.models.PprDashboardDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/analytics.php?view=handoff")
    suspend fun pprHandoff(
        @Query("businessDate") businessDate: String,
        @Query("shiftId") shiftId: String
    ): Response<com.example.wcc_companion_app.data.remote.models.PprHandoffDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppcl/analytics.php?view=oos")
    suspend fun ppclOos(
        @Query("from") from: String
    ): Response<com.example.wcc_companion_app.data.remote.models.PpclOosDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppcl/records.php")
    suspend fun ppclRecords(
        @Query("from") from: String,
        @Query("limit") limit: Int = 50
    ): Response<com.example.wcc_companion_app.data.remote.models.PpclRecordsDto>

    /** CA-21: the shift's plan. Always send businessDate + shiftId (the server's default date is the calendar
     *  date, wrong for the night shift after midnight). No line filter: the app filters. */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/schedule.php")
    suspend fun pprSchedule(
        @Query("businessDate") businessDate: String,
        @Query("shiftId") shiftId: String
    ): Response<com.example.wcc_companion_app.data.remote.models.PprScheduleDto>

    /** CA-21: which lines run on each shift of the day, plan vs closed output (scoped to the viewer). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/schedule.php?action=dayStatus")
    suspend fun pprDayStatus(
        @Query("businessDate") businessDate: String
    ): Response<com.example.wcc_companion_app.data.remote.models.PprDayStatusDto>

    /** CA-22: record counts per line or per process ([view] = "by-line" | "by-process"). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppcl/analytics.php")
    suspend fun ppclBreakdown(
        @Query("view") view: String,
        @Query("from") from: String,
        @Query("limit") limit: Int = com.example.wcc_companion_app.data.remote.models.PPCL_BREAKDOWN_LIMIT
    ): Response<com.example.wcc_companion_app.data.remote.models.PpclBreakdownDto>

    /** PPR lines (CA-19 search): the viewer's project scope applies on the server. */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/lines.php")
    suspend fun pprLines(): Response<com.example.wcc_companion_app.data.remote.models.PprLinesDto>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/products.php")
    suspend fun pprProducts(
        @Query("q") q: String,
        @Query("limit") limit: Int = 20
    ): Response<com.example.wcc_companion_app.data.remote.models.PprProductsDto>

    /**
     * PPCL record search (CA-19). The server applies [limit] BEFORE the text match and returns
     * whole payloads (signatures included), so this covers only the most recent records.
     */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppcl/records.php")
    suspend fun ppclSearch(
        @Query("q") q: String,
        @Query("limit") limit: Int = 100
    ): Response<com.example.wcc_companion_app.data.remote.models.PpclRecordsDto>

    // ── CA-21 WorkBlock entry (WORKBLOCK_API.md). The server's own objects come back whole (JsonObject): the phone
    //    keeps the server's copy of a block and sends each hour back complete. Writes are taken with the paired
    //    device key (X-WCC-Device, NetworkModule); a cookie session would need a CSRF token the app cannot get. ──

    /** A line's blocks of one business date + shift, open and closed (newest first), plus serverNow. */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/logs.php")
    suspend fun pprLogs(
        @Query("lineId") lineId: String,
        @Query("shiftId") shiftId: String,
        @Query("businessDate") businessDate: String,
        @Query("limit") limit: Int = 100,
    ): Response<com.google.gson.JsonObject>

    // ── CA-22: running a PPCL configuration on the phone (paired device key; ppcl_contract: store / records / X-10) ──

    /** Configurations, sets, parameters, lines, buildings, assignment and revision, with serverTime. ppcl.view */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppcl/store.php")
    suspend fun ppclStore(): Response<com.google.gson.JsonObject>

    /** Register a complete checklist in one call. 201 {record, recordNumber, overallStatus, statuses}. ppcl.execute */
    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/ppcl/records.php")
    suspend fun ppclRegister(@Body body: com.google.gson.JsonObject): Response<com.google.gson.JsonObject>

    /** X-10: view = "queue" (an engineer's) or "mine" (the operator's own requests). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/companion/ppcl_approvals.php")
    suspend fun ppclApprovals(@Query("view") view: String): Response<com.google.gson.JsonObject>

    /** X-10: {action: request | decide | withdraw, ...}; refusals carry a `reason` code. */
    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/companion/ppcl_approvals.php")
    suspend fun ppclApprovalAction(
        @Body body: com.google.gson.JsonObject,
        @Header("X-Client-Action-Id") actionId: String? = null,
    ): Response<com.google.gson.JsonObject>

    /** CA-22: a photo of a registered record (multipart file, entityType "record", entityId = the record's id; 8 MB). ppcl.execute */
    @Headers("DynamicBaseUrl-Skip: true")
    @Multipart
    @POST("/api/ppcl/attachments.php")
    suspend fun ppclAttach(
        @Part("entityType") entityType: RequestBody,
        @Part("entityId") entityId: RequestBody,
        @Part file: MultipartBody.Part,
        // web P3-273: a resend with the same id gets the first answer back and stores nothing again
        @Header("X-Client-Action-Id") actionId: String? = null,
    ): Response<com.google.gson.JsonObject>

    /** CA-42: the start the Hour board suggests - the line's latest close on any shift, else the shift start (+ serverNow). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/logs.php?suggestStart=1")
    suspend fun pprSuggestStart(
        @Query("lineId") lineId: String,
        @Query("shiftId") shiftId: String,
        @Query("businessDate") businessDate: String,
    ): Response<com.google.gson.JsonObject>

    /** The shift's end countdown - used for its serverNow: the start form picks the shift on the server's clock. */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/logs.php?shiftCountdown=1")
    suspend fun pprShiftCountdown(
        @Query("shiftId") shiftId: String,
        @Query("businessDate") businessDate: String,
    ): Response<com.google.gson.JsonObject>

    /** Start a block: online only (David, CA-34). 201 {log}; 409 + logId when the line already has an open one. */
    @Headers("DynamicBaseUrl-Skip: true")
    @POST("/api/ppr/logs.php")
    suspend fun pprStartLog(
        @Body body: com.google.gson.JsonObject,
        // CA-45 (web X-09 step 11): a resent start gets the first answer back (the same block), not "already open"
        @Header("X-Client-Action-Id") actionId: String? = null,
        @Header("X-Client-Made-At") madeAt: String? = null,
    ): Response<com.google.gson.JsonObject>

    /** Hours / close: the body always says its action - without one the server closes the block (R-01). */
    @Headers("DynamicBaseUrl-Skip: true")
    @PATCH("/api/ppr/logs.php")
    suspend fun pprChangeLog(
        @Body body: com.google.gson.JsonObject,
        // CA-45: a resent change is not applied twice
        @Header("X-Client-Action-Id") actionId: String? = null,
        @Header("X-Client-Made-At") madeAt: String? = null,
    ): Response<com.google.gson.JsonObject>

    /** One block by id (the module endpoint has no id read; the v1 gateway does). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/v1/logs/{id}")
    suspend fun pprLog(@Path("id") id: String): Response<com.google.gson.JsonObject>

    /** Active lines this user may log ({lines}). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/lines.php?for=logging")
    suspend fun pprLoggingLines(): Response<com.google.gson.JsonObject>

    /** Every project - not scope-filtered: intersect with the user's projectIds and the line's mappedProjectIds. */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/projects.php")
    suspend fun pprProjects(): Response<com.google.gson.JsonObject>

    /** A project's active products with their UPH targets (at most 500 a call, no offset). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/products.php")
    suspend fun pprProjectProducts(
        @Query("projectId") projectId: String,
        @Query("limit") limit: Int = 500,
    ): Response<com.google.gson.JsonObject>

    /** Downtime reason codes ({codes}, active only). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/downtime.php")
    suspend fun pprDowntimeCodes(): Response<com.google.gson.JsonObject>

    /** Scrap codes ({codes}, active only; no v1 route). */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/scrap.php")
    suspend fun pprScrapCodes(): Response<com.google.gson.JsonObject>

    /**
     * Production Pack read-only probes (web `_mes` / `_qual`).
     * Health endpoints are intentionally lightweight; no plant schema writes.
     */
    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppr/health.php")   // CA-05: the module APIs moved under /api (the old path 404s)
    suspend fun pprHealth(): Response<Map<String, Any>>

    @Headers("DynamicBaseUrl-Skip: true")
    @GET("/api/ppcl/health.php")  // CA-05
    suspend fun ppclHealth(): Response<Map<String, Any>>
}

