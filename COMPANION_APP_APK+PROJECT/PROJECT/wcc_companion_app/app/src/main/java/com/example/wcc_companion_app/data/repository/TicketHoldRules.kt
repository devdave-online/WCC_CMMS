package com.example.wcc_companion_app.data.repository

/**
 * CA-38 - the web's Hold rules (OP-64, 22 Oct; docs/COMPANION_APP_CHANGES.md section 9), on the phone:
 * hold any open ticket (a held one = change its reason), only with hold_tickets, a reason the server knows and an
 * explanation of at most 1000 characters. David 28 Oct: "Yes, all of it".
 */
object TicketHoldRules {

    /** The server's exact values (submit_hold.php; anything else is refused with 422). */
    val REASONS = listOf(
        "Waiting for Parts",
        "Waiting for External Vendor",
        "Waiting for Production Clearance",
        "End of Shift / Handover",
        "Other",
    )

    /** At most this many characters after trimming (the server counts characters, not bytes). */
    const val EXPLANATION_MAX = 1000

    /** Why the explanation would be refused, or null when the server takes it. */
    fun explanationProblem(text: String): String? {
        val t = text.trim()
        val n = t.codePointCount(0, t.length)
        return when {
            n == 0 -> "Explanation is required."
            n > EXPLANATION_MAX -> "At most $EXPLANATION_MAX characters (now $n)."
            else -> null
        }
    }

    enum class Action { TAKE_OVER, RESUME, CLOSE_OUT, HOLD }

    /**
     * The actions a ticket card offers. Hold is offered on every open ticket (OPEN, ESCALATED, PENDING, IN PROGRESS
     * and HOLD, where it changes the reason) to accounts with hold_tickets; it used to be PENDING only.
     */
    fun cardActions(status: String?, canCloseout: Boolean, canHold: Boolean): List<Action> {
        val hold = if (canHold) listOf(Action.HOLD) else emptyList()
        return when (status?.trim()?.uppercase()) {
            "CLOSED", "VOIDED" -> emptyList()
            "HOLD" -> listOf(Action.RESUME) + hold
            "PENDING" -> (if (canCloseout) listOf(Action.CLOSE_OUT) else emptyList()) + hold
            else -> listOf(Action.TAKE_OVER) + hold
        }
    }
}
