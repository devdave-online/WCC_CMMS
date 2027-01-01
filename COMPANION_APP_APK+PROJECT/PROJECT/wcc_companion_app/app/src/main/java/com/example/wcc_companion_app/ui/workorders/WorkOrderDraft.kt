package com.example.wcc_companion_app.ui.workorders

import android.content.Context
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.repository.WorkOrderSteps
import com.example.wcc_companion_app.data.sync.QueueClock
import com.google.gson.JsonArray
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

/**
 * CA-103 (Redmi walk-through, 12 Dec): the tasks a technician ticked and the notes they typed on a work order, kept on
 * the phone until they complete it. Before, leaving the order (Back, another module, the phone sleeping) lost every
 * tick - on an order whose tasks take 30 minutes and more, and that the phone will not complete sooner (CA-55). As
 * the take-over's draft (CA-94): nothing of it is sent; Complete still sends the ticks and notes as one action.
 */
data class WorkOrderDraft(
    val ticked: Set<Int> = emptySet(),
    val notes: String = "",
    val savedAt: Long = 0L,
    /** Step times (David 19 Dec 2026): when each task was ticked, server time in ms, by its place in the list. */
    val tickedAt: Map<Int, Long> = emptyMap(),
    /** Why it went faster than the tasks' minutes ("Warn and ask reason", 19 Dec). */
    val fastReason: String = "",
    /** CA-104: ticks the server confirmed, and tasks taken back here that it has not (WorkOrderSteps). */
    val confirmed: Set<Int> = emptySet(),
    val takenBack: Set<Int> = emptySet(),
) {
    constructor(steps: WorkOrderSteps, notes: String, savedAt: Long, fastReason: String) :
        this(steps.ticked, notes, savedAt, steps.tickedAt, fastReason, steps.confirmed, steps.takenBack)

    val steps: WorkOrderSteps get() = WorkOrderSteps(ticked, tickedAt, confirmed intersect ticked, takenBack - ticked)

    /** Something the person ticked or typed - said on the order when it comes back. */
    val hasInput: Boolean get() = ticked.isNotEmpty() || notes.isNotBlank() || fastReason.isNotBlank()

    /** Nothing a person would miss: such a draft is not kept. */
    val isEmpty: Boolean get() = !hasInput && takenBack.isEmpty()

    fun toJson(): JsonObject = JsonObject().apply {
        add("ticked", places(ticked))
        addProperty("notes", notes)
        addProperty("savedAt", savedAt)
        add("tickedAt", JsonObject().apply { tickedAt.toSortedMap().forEach { (i, at) -> addProperty(i.toString(), at) } })
        addProperty("fastReason", fastReason)
        add("confirmed", places(confirmed))
        add("takenBack", places(takenBack))
    }

    private fun places(set: Set<Int>) = JsonArray().apply { set.sorted().forEach { add(it) } }

    companion object {
        fun fromJson(text: String?): WorkOrderDraft? = runCatching {
            val o = JsonParser.parseString(text ?: return null).asJsonObject
            fun places(key: String): Set<Int> = o.get(key)?.takeIf { it.isJsonArray }?.asJsonArray
                ?.mapNotNull { e -> runCatching { e.asInt }.getOrNull() }?.filter { it >= 0 }?.toSet().orEmpty()
            val ticked = places("ticked")
            WorkOrderDraft(
                ticked = ticked,
                notes = o.get("notes")?.takeIf { it.isJsonPrimitive }?.asString.orEmpty(),
                savedAt = o.get("savedAt")?.asLong ?: 0L,
                // a draft from before 19 Dec has none; a time for a task no longer ticked is dropped
                tickedAt = o.get("tickedAt")?.takeIf { it.isJsonObject }?.asJsonObject?.entrySet()
                    ?.mapNotNull { (k, v) ->
                        val i = k.toIntOrNull() ?: return@mapNotNull null
                        val at = runCatching { v.asLong }.getOrNull() ?: return@mapNotNull null
                        (i to at).takeIf { i in ticked && at > 0 }
                    }?.toMap().orEmpty(),
                fastReason = o.get("fastReason")?.takeIf { it.isJsonPrimitive }?.asString.orEmpty(),
                confirmed = places("confirmed") intersect ticked,
                takenBack = places("takenBack") - ticked,
            ).takeUnless { it.isEmpty }
        }.getOrNull()

        /** One person's draft for one order - on a shared phone each person's ticks are their own (CA-11). */
        fun key(owner: String, woId: Int): String = "$owner|$woId"

        /** As CA-97: after a whole pull, this person's drafts for orders that are no longer live go. */
        fun staleKeys(keys: Collection<String>, owner: String, liveWoIds: Set<Int>): List<String> =
            keys.filter { it.startsWith("$owner|") && it.removePrefix("$owner|").toIntOrNull()?.let { id -> id !in liveWoIds } == true }
    }
}

/** CA-103: the drafts, on this phone only (never synced), per signed-in person and work order. */
@Singleton
class WorkOrderDraftStore @Inject constructor(
    @ApplicationContext context: Context,
    private val auth: AuthRepository,
) {
    private val prefs = context.getSharedPreferences("work_order_drafts", Context.MODE_PRIVATE)
    private fun owner(): String? = QueueClock.ownerOf(auth.signedInUser())

    fun read(woId: Int): WorkOrderDraft? = owner()?.let { WorkOrderDraft.fromJson(prefs.getString(WorkOrderDraft.key(it, woId), null)) }

    fun write(woId: Int, draft: WorkOrderDraft) {
        val me = owner() ?: return
        val k = WorkOrderDraft.key(me, woId)
        if (draft.isEmpty) prefs.edit().remove(k).apply() else prefs.edit().putString(k, draft.toJson().toString()).apply()
    }

    fun clear(woId: Int) {
        val me = owner() ?: return
        prefs.edit().remove(WorkOrderDraft.key(me, woId)).apply()
    }

    fun keepOnly(liveWoIds: Set<Int>) {
        val me = owner() ?: return
        val stale = WorkOrderDraft.staleKeys(prefs.all.keys, me, liveWoIds)
        if (stale.isNotEmpty()) prefs.edit().apply { stale.forEach { remove(it) } }.apply()
    }
}
