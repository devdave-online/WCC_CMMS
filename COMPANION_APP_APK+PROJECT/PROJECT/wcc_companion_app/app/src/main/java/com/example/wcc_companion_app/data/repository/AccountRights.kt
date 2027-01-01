package com.example.wcc_companion_app.data.repository

/**
 * CA-31 / X-11: what the signed-in account may do, from GET /api/v1/me `permissions` (api/v1/index.php:220-228:
 * the granted keys, resolved like every page resolves them - role plus personal exceptions, sorted).
 * Judge by permission, never by role name: custom roles carry any name.
 */
object AccountRights {

    const val CLOSEOUT = "closeout_tickets"
    /** CA-38 / OP-64: put a ticket on hold (Technician, Supervisor, Admin, Engineer by default). */
    const val HOLD = "hold_tickets"
    /** CA-55 / web OP-97 C: a Supervisor completes work orders without running them. */
    const val SUPERVISE_WO = "supervise_work_orders"

    /** The granted keys in a /me answer; null when the server sent none (a server from before X-11). */
    fun fromMe(data: Map<String, Any?>?): Set<String>? =
        (data?.get("permissions") as? List<*>)?.filterIsInstance<String>()?.toSet()

    /**
     * Whether to offer Close on a ticket. Unknown (null: offline since install, or an older server) offers
     * it: the server still refuses with a plain reason (OP-65), and an offline close-out is kept, never lost.
     */
    fun canSignOff(granted: Set<String>?): Boolean = granted == null || CLOSEOUT in granted

    /** Whether to offer Hold (CA-38). Unknown offers it, as for Close: the server refuses with its own reason. */
    fun canHold(granted: Set<String>?): Boolean = granted == null || HOLD in granted

    /**
     * Whether to offer Complete on a work order (web contract section 11): to its assignee and to supervisors. Unknown
     * rights, an unknown own id or an order nobody holds offer it; the server refuses with its own reason.
     */
    fun canCompleteOrder(granted: Set<String>?, assignedTo: Int?, me: Int?): Boolean =
        assignedTo == null || me == null || assignedTo == me || granted == null || SUPERVISE_WO in granted
}
