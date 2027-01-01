package com.example.wcc_companion_app.ui.tickets

import android.content.Context
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.sync.QueueClock
import com.google.gson.JsonArray
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

/**
 * CA-94 (X-15, David 11 Dec): what a technician typed in a take-over, kept on the phone for that ticket until they
 * finish or escalate - "Save and put on hold" is gone (DR-10), so a pause must not cost them the typing. Nothing of
 * it is sent: the take-over itself is still one entry, sent when they finish or escalate.
 */
data class TakeoverDraft(
    val faultType: String = "",
    val rootCause: String = "",
    val actionTaken: String = "",
    /** "yyyy-MM-dd HH:mm:ss" as the form sends it; null = the form's own default */
    val start: String? = null,
    val escalatedTo: String? = null,
    val backfillMode: String? = null,
    val backfillReason: String = "",
    /** part id -> quantity */
    val parts: Map<Int, Int> = emptyMap(),
    val savedAt: Long = 0L,
) {
    /** Nothing a person would miss: such a draft is not kept. The start alone is the form's default, not typing. */
    val isEmpty: Boolean
        get() = faultType.isBlank() && rootCause.isBlank() && actionTaken.isBlank() && escalatedTo == null &&
            backfillReason.isBlank() && parts.isEmpty()

    fun toJson(): JsonObject = JsonObject().apply {
        addProperty("faultType", faultType); addProperty("rootCause", rootCause); addProperty("actionTaken", actionTaken)
        start?.let { addProperty("start", it) }
        escalatedTo?.let { addProperty("escalatedTo", it) }
        backfillMode?.let { addProperty("backfillMode", it) }
        addProperty("backfillReason", backfillReason)
        add("parts", JsonArray().apply { parts.forEach { (id, q) -> add(JsonObject().apply { addProperty("id", id); addProperty("qty", q) }) } })
        addProperty("savedAt", savedAt)
    }

    companion object {
        fun fromJson(text: String?): TakeoverDraft? = runCatching {
            val o = JsonParser.parseString(text ?: return null).asJsonObject
            fun s(k: String) = o.get(k)?.takeIf { it.isJsonPrimitive }?.asString
            TakeoverDraft(
                faultType = s("faultType").orEmpty(), rootCause = s("rootCause").orEmpty(), actionTaken = s("actionTaken").orEmpty(),
                start = s("start"), escalatedTo = s("escalatedTo"), backfillMode = s("backfillMode"),
                backfillReason = s("backfillReason").orEmpty(),
                parts = o.get("parts")?.takeIf { it.isJsonArray }?.asJsonArray
                    ?.mapNotNull { (it as? JsonObject)?.let { p -> p.get("id")?.asInt?.let { id -> id to (p.get("qty")?.asInt ?: 1) } } }
                    ?.filter { it.second > 0 }?.toMap().orEmpty(),
                savedAt = o.get("savedAt")?.asLong ?: 0L,
            ).takeUnless { it.isEmpty }
        }.getOrNull()

        /** One person's draft for one ticket - on a shared phone each person's typing is their own (CA-11). */
        fun key(owner: String, ticketId: String): String = "$owner|$ticketId"

        /**
         * Your answer 11 Dec ("delete"): after a full pull, this person's drafts for tickets that are no longer live
         * (closed, voided, gone from the server) are dropped. Other people's drafts are left alone: their tickets may
         * be outside what this person sees.
         */
        fun staleKeys(keys: Collection<String>, owner: String, liveTicketIds: Set<String>): List<String> =
            keys.filter { it.startsWith("$owner|") && it.removePrefix("$owner|") !in liveTicketIds }
    }
}

/** CA-94: the drafts, on this phone only (never synced), per signed-in person and ticket. */
@Singleton
class TakeoverDraftStore @Inject constructor(
    @ApplicationContext context: Context,
    private val auth: AuthRepository,
) {
    private val prefs = context.getSharedPreferences("takeover_drafts", Context.MODE_PRIVATE)
    private fun owner(): String? = QueueClock.ownerOf(auth.signedInUser())

    fun read(ticketId: String): TakeoverDraft? = owner()?.let { TakeoverDraft.fromJson(prefs.getString(TakeoverDraft.key(it, ticketId), null)) }

    fun write(ticketId: String, draft: TakeoverDraft) {
        val me = owner() ?: return
        val k = TakeoverDraft.key(me, ticketId)
        if (draft.isEmpty) prefs.edit().remove(k).apply() else prefs.edit().putString(k, draft.toJson().toString()).apply()
    }

    fun clear(ticketId: String) {
        val me = owner() ?: return
        prefs.edit().remove(TakeoverDraft.key(me, ticketId)).apply()
    }

    /** After a full pull of live tickets: drops this person's drafts for tickets that are no longer live. */
    fun keepOnly(liveTicketIds: Set<String>) {
        val me = owner() ?: return
        val stale = TakeoverDraft.staleKeys(prefs.all.keys, me, liveTicketIds)
        if (stale.isNotEmpty()) prefs.edit().apply { stale.forEach { remove(it) } }.apply()
    }
}
