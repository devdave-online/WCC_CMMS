package com.example.wcc_companion_app.data.local.entity

import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey

/**
 * One action done on the phone, waiting to reach the server (companion CA-04, David 2026-10-20:
 * "data is never lost and is synced once online"). A row leaves this table only when the server
 * has it; a refusal keeps it here, visible, for good.
 */
@Entity(
    tableName = "pending_ticket_op",
    indices = [Index("status"), Index("ticketId"), Index("createdAt"), Index("owner")]
)
data class PendingTicketOpEntity(
    /** Also the action id sent to the server, so a repeated send can be recognised. */
    @PrimaryKey val opId: String,
    /** ticket_id, or "wo:{id}" for work-order ops */
    val ticketId: String,
    /**
     * COMMENT | TAKEOVER | HOLD | CLOSEOUT | RESUME
     * WO_START | WO_COMPLETE | WO_TICK
     */
    val type: String,
    val payloadJson: String,
    val createdAt: Long = System.currentTimeMillis(),
    val retryCount: Int = 0,
    val lastError: String? = null,
    /**
     * PENDING | IN_FLIGHT | FAILED (will retry) | REFUSED (the server said no - kept and shown,
     * never retried by itself, never deleted). CONFLICT is the pre-v5 name; v5 turns it back into
     * PENDING because conflicts are now sent and decided by the server ("keep both").
     */
    val status: String = "PENDING",
    /** Server status snapshot expected when op was enqueued. */
    val expectedBaseStatus: String? = null,
    /** v5: who did it. Sent only under this account - never under the next person's sign-in. */
    val owner: String? = null,
    /** v5: when it was done, on the server's clock (phone time corrected by the measured offset). */
    val madeAtServer: Long? = null,
    /** v5: when the owner saw a refusal ("Got it") - it leaves the badge but stays on the phone. */
    val acknowledgedAt: Long? = null,
)
