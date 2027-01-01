package com.example.wcc_companion_app.data.sync

/**
 * What one answer from the server means for one queued action (companion CA-04). Pure, so it is
 * unit-tested.
 *
 * David 2026-10-20: data is never lost; when two people change the same thing, keep both. So the
 * app no longer holds back an action it guesses is a conflict - it SENDS it, and the server
 * decides. A refusal is final for that attempt but nothing is deleted: the action stays on the
 * phone, shown with the server's own reason, until its owner sends it again or acknowledges it.
 */
object OutboxRules {

    enum class Verdict {
        /** The server has it - the row may go. */
        SENT,
        /** The server said no and repeating will not change that - keep it, show it, don't retry by itself. */
        REFUSED,
        /** Not decided (server down, signed out, overloaded) - keep it queued and try again later. */
        RETRY,
        /**
         * CA-43 (web X-09 steps 5-10): the server has it, but it came too late - the ticket or work order was already
         * closed / voided / completed / cancelled / missed, or a newer entry was there - so it is kept with the record
         * and changed nothing. Never sent again; the phone takes the server's state and tells its owner.
         */
        KEPT,
    }

    /** [afterState] / [statusNow]: for [Verdict.KEPT], what the server said the record already was. */
    data class Outcome(val verdict: Verdict, val message: String?, val afterState: String? = null, val statusNow: String? = null)

    /** The actions that change a ticket's or work order's state - the only ones a late arrival is "kept" for. */
    private val STATE_CHANGES = setOf("TAKEOVER", "RESUME", "TAKEOVER_HOLD", "HOLD", "CLOSEOUT", "WO_START", "WO_COMPLETE")

    /** A close-out signed off a ticket someone else had already closed: added as "also signed off by" (web X-09 step 8). */
    const val ALSO_SIGNED = "also_signed"

    /** A success answer that names an after_state for a state change = kept with the record, nothing changed (CA-43). */
    fun keptLate(type: String, afterState: String?): Boolean = type in STATE_CHANGES && !afterState.isNullOrBlank()

    /**
     * The after_state of a ticket answer (take-over, hold, close-out): a second sign-off on a closed ticket that the
     * server added as "also signed off by" is told apart from one it only kept.
     */
    fun lateState(body: Map<String, String>?): String? =
        if (body?.get("also_signed") == "true") ALSO_SIGNED else body?.get("after_state")?.trim()?.takeIf { it.isNotEmpty() }

    /** CA-104: one task of a work order ticked or taken back. */
    const val WO_TICK = "WO_TICK"

    /**
     * CA-104: a tick only brings the step times in early - Complete carries them all again. So it leaves the queue on
     * any final answer (nothing to review), never holds back what comes after it, and is not tried for ever.
     */
    fun tickDone(verdict: Verdict, failedTries: Int): Boolean = verdict != Verdict.RETRY || failedTries >= 4

    /**
     * CA-104: does a new tick ([completed]) or taking back replace a waiting one ([olderCompleted]) of the same task?
     * Taking back replaces everything before it. A tick replaces only a tick: behind a waiting taking back it must
     * follow it, or the server would keep the time of the tick it still has ("the first tick stands").
     */
    fun tickReplaces(completed: Boolean, olderCompleted: Boolean): Boolean = !completed || olderCompleted

    /** A work order the server already had past its working life. */
    val ORDER_PAST = setOf("completed", "cancelled", "missed")

    /** The ticket was already closed or voided on the server: it leaves the phone's active lists. */
    fun ticketPast(afterState: String?, statusNow: String?): Boolean =
        afterState in setOf("closed", "voided", ALSO_SIGNED) || statusNow?.trim()?.uppercase() in setOf("CLOSED", "VOIDED")

    /** The X-09 reasons the app acts on (inc/client_actions.php). */
    const val IN_PROGRESS = "in_progress"
    /** CA-55: the after_state of a queued work-order completion the server refused (web section 11). */
    const val REFUSED_STATE = "refused"
    const val OTHER_ACCOUNT = "other_account"

    /**
     * @param type the queued action (TAKEOVER, CLOSEOUT, WO_COMPLETE ...)
     * @param httpCode the HTTP status of the answer
     * @param bodySuccess the body said status = "success"
     * @param serverMessage the server's own text (body message, or the error body's)
     * @param reason the refusal's machine-readable reason (web X-09, inc/client_actions.php) - decided on, not the text
     * @param afterState a success's after_state (web X-09 steps 5-10): the record was already past this action
     * @param statusNow a success's status_now: the record's state on the server
     */
    fun classify(
        type: String, httpCode: Int, bodySuccess: Boolean, serverMessage: String?, reason: String? = null,
        afterState: String? = null, statusNow: String? = null,
    ): Outcome {
        val msg = serverMessage?.trim()?.takeIf { it.isNotEmpty() }
        // CA-55 (web section 11): a queued completion the server could not take answers 200 with after_state "refused" -
        // kept with the order, nothing taken. Its owner must see it and act: a refusal, not a late arrival.
        if (afterState?.trim().equals(REFUSED_STATE, ignoreCase = true)) return Outcome(Verdict.REFUSED, msg ?: "The server did not accept this.")
        if (httpCode in 200..299 && bodySuccess) {
            return if (keptLate(type, afterState)) Outcome(Verdict.KEPT, msg, afterState!!.trim(), statusNow) else Outcome(Verdict.SENT, null)
        }
        // the thing is already in the state the action wanted: done, not refused
        if (alreadyDone(type, msg)) return Outcome(Verdict.SENT, msg)
        // CA-41: the server still works on this very action (its first send, whose answer was lost): send it again later.
        // Every other 409 - "other_account" (that id is someone else's) among them - stays refused.
        if (httpCode == 409 && reason == IN_PROGRESS) return Outcome(Verdict.RETRY, msg ?: "The server is still handling this - sent again in a moment.")
        return when (httpCode) {
            in 200..299 -> Outcome(Verdict.REFUSED, msg ?: "The server did not accept this.")
            401 -> Outcome(Verdict.RETRY, msg ?: "Signed out on the server - sent again after the next sign-in.")
            // 403 is two things on this server: the role lacks the permission (final - OP-65 took
            // closeout_tickets from Technician / Operator / Engineer), or the session must first
            // change its password / answer the picture passcode (inc/session_gate.php - passes)
            403 -> notPermittedMessage(type, httpCode, msg)?.let { Outcome(Verdict.REFUSED, it) }
                ?: Outcome(Verdict.RETRY, msg ?: "The server would not take this from this sign-in (HTTP 403) - will try again.")
            // 423 is the session gate's locked workstation: unlocked, the same action goes through
            423 -> Outcome(Verdict.RETRY, msg ?: "The session is locked on the server (HTTP 423) - will try again.")
            408, 425, 429 -> Outcome(Verdict.RETRY, msg ?: "The server was busy (HTTP $httpCode) - will try again.")
            in 500..599 -> Outcome(Verdict.RETRY, msg ?: "The server had a problem (HTTP $httpCode) - will try again.")
            409 -> Outcome(Verdict.REFUSED, msg ?: "Someone changed this in the meantime (HTTP 409).")
            410 -> Outcome(Verdict.REFUSED, msg ?: "This no longer exists on the server (HTTP 410).")
            422 -> Outcome(Verdict.REFUSED, msg ?: "The server could not accept these details (HTTP 422).")
            400, 404 -> Outcome(Verdict.REFUSED, msg ?: "The server refused this (HTTP $httpCode).")
            else -> Outcome(Verdict.RETRY, msg ?: "Unexpected answer from the server (HTTP $httpCode) - will try again.")
        }
    }

    /**
     * A 403 that is the role's missing permission (api_guard: "Forbidden: insufficient permissions"),
     * worded for the floor; null for any other answer. Also used on the online path, which does
     * not queue, so it never says "will try again".
     */
    fun notPermittedMessage(type: String, httpCode: Int, serverMessage: String?): String? {
        if (httpCode != 403) return null
        val m = serverMessage?.lowercase() ?: return null
        if ("permission" !in m) return null
        return when (type) {
            "CLOSEOUT" -> "Your role cannot sign off tickets - a supervisor signs this one off."
            else -> "Your role is not allowed to do this on the server."
        }
    }

    /** Closing an already-closed ticket, completing an already-completed work order: idempotent. */
    private fun alreadyDone(type: String, msg: String?): Boolean {
        val m = msg?.lowercase() ?: return false
        return when (type) {
            "CLOSEOUT" -> "already" in m && "closed" in m
            "WO_COMPLETE" -> "already" in m && "complet" in m
            else -> false
        }
    }

    /**
     * Within one drain, a later action on the same record waits while an earlier one is undecided
     * (RETRY): a close-out must never overtake the take-over before it. A REFUSED earlier action
     * does not hold the rest back - the server still hears everything ("keep both").
     */
    fun mustWait(recordKey: String, undecided: Set<String>): Boolean = recordKey in undecided
}
