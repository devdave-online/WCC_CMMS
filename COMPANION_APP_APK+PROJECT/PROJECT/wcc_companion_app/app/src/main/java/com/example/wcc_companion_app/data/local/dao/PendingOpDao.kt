package com.example.wcc_companion_app.data.local.dao

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import kotlinx.coroutines.flow.Flow

/**
 * The phone's queue of unsent actions (CA-04). Everything is per OWNER: a session counts, shows
 * and sends only its own account's work; another person's waits for them. Nothing here deletes
 * a row except [delete] after the server accepted it.
 */
@Dao
interface PendingOpDao {
    /** Still to send (incl. a send in progress). */
    @Query(
        """
        SELECT COUNT(*) FROM pending_ticket_op
        WHERE owner = :owner AND status IN ('PENDING','FAILED','IN_FLIGHT')
        """
    )
    fun observeUnsyncedCount(owner: String): Flow<Int>

    /** Refused by the server and not yet seen by its owner - the badge's "needs attention". */
    @Query(
        """
        SELECT COUNT(*) FROM pending_ticket_op
        WHERE owner = :owner AND status = 'REFUSED' AND acknowledgedAt IS NULL
        """
    )
    fun observeRefusedCount(owner: String): Flow<Int>

    /** CA-43: notes of work the server kept after a change (KEPT) - shown until their owner taps "Got it". */
    @Query("SELECT COUNT(*) FROM pending_ticket_op WHERE owner = :owner AND status = 'KEPT'")
    fun observeKeptLateCount(owner: String): Flow<Int>

    @Query(
        """
        SELECT * FROM pending_ticket_op
        WHERE owner = :owner AND status IN ('PENDING','FAILED')
        ORDER BY createdAt ASC
        """
    )
    suspend fun getPendingOrdered(owner: String): List<PendingTicketOpEntity>

    /** Unsent work of this owner (sign-out warning). */
    @Query(
        """
        SELECT COUNT(*) FROM pending_ticket_op
        WHERE owner = :owner AND status IN ('PENDING','FAILED','IN_FLIGHT')
        """
    )
    suspend fun countUnsent(owner: String): Int

    /** Refusals the owner already saw ("Got it") - still on the phone, reachable from the badge. */
    @Query("SELECT COUNT(*) FROM pending_ticket_op WHERE owner = :owner AND status = 'REFUSED' AND acknowledgedAt IS NOT NULL")
    suspend fun countKept(owner: String): Int

    /** Everything still on the phone for the outbox screen (refused rows included, newest last). */
    @Query("SELECT * FROM pending_ticket_op WHERE owner = :owner ORDER BY createdAt ASC")
    fun observeOps(owner: String): Flow<List<PendingTicketOpEntity>>

    /** Other people's unsent work waiting on this phone for them to sign in. */
    @Query(
        """
        SELECT COUNT(*) FROM pending_ticket_op
        WHERE (owner IS NULL OR owner != :owner) AND status IN ('PENDING','FAILED','IN_FLIGHT')
        """
    )
    fun observeOthersUnsent(owner: String): Flow<Int>

    /** Queued (not refused) work of anyone - stock reservations read the parts out of these. */
    @Query(
        """
        SELECT * FROM pending_ticket_op
        WHERE status IN ('PENDING','FAILED','IN_FLIGHT')
        ORDER BY createdAt ASC
        """
    )
    suspend fun getAllOpenOrdered(): List<PendingTicketOpEntity>

    /** CA-67: "key|status" of every entry of one type - the PPCL Checklists rail follows them (queued, sent, refused). */
    @Query("SELECT ticketId || '|' || status FROM pending_ticket_op WHERE type = :type")
    fun observeKeyStates(type: String): Flow<List<String>>

    @Query("SELECT * FROM pending_ticket_op WHERE ticketId = :ticketId AND status = 'REFUSED'")
    suspend fun getRefusedFor(ticketId: String): List<PendingTicketOpEntity>

    /**
     * Rows from before v5 have no owner. Every sign-out used to wipe the queue, so they can only
     * be the work of whoever is signed in when the app was updated: give them to that person.
     */
    @Query("UPDATE pending_ticket_op SET owner = :owner WHERE owner IS NULL")
    suspend fun claimUnowned(owner: String): Int

    /** A send cut off by the app being killed: back in the queue (it used to stay stuck forever). */
    @Query("UPDATE pending_ticket_op SET status = 'PENDING' WHERE owner = :owner AND status = 'IN_FLIGHT'")
    suspend fun resetInFlight(owner: String): Int

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun insert(op: PendingTicketOpEntity)

    @Query("UPDATE pending_ticket_op SET status = :status, lastError = :error, retryCount = retryCount + :retryInc WHERE opId = :opId")
    suspend fun updateStatus(opId: String, status: String, error: String? = null, retryInc: Int = 0)

    /** "Got it" on a refusal: out of the badge, still kept on the phone. */
    @Query("UPDATE pending_ticket_op SET acknowledgedAt = :at WHERE opId = :opId AND status = 'REFUSED'")
    suspend fun acknowledge(opId: String, at: Long)

    /**
     * "Send again" on a refusal, as a new action: the server answers a known action id with its first answer, the
     * refusal (web X-09 step 12). The row keeps when it was made and its place in the queue.
     */
    @Query("UPDATE pending_ticket_op SET opId = :newId, status = 'PENDING', acknowledgedAt = NULL WHERE opId = :opId AND status = 'REFUSED'")
    suspend fun resendAsNew(opId: String, newId: String = java.util.UUID.randomUUID().toString())

    /** Only after the server accepted the action. */
    @Query("DELETE FROM pending_ticket_op WHERE opId = :opId")
    suspend fun delete(opId: String)

    /** CA-43: the owner read the note of a late action the server kept ("Got it") - only such a note goes. */
    @Query("DELETE FROM pending_ticket_op WHERE opId = :opId AND status = 'KEPT'")
    suspend fun dismissKept(opId: String)
}
