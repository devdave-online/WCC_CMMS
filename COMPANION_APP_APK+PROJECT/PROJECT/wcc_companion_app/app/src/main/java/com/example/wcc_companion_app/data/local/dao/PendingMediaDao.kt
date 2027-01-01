package com.example.wcc_companion_app.data.local.dao

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import com.example.wcc_companion_app.data.local.entity.PendingMediaEntity
import kotlinx.coroutines.flow.Flow

/** Photos waiting to upload - per owner, like the action queue (CA-04). */
@Dao
interface PendingMediaDao {
    @Query(
        """
        SELECT COUNT(*) FROM pending_media
        WHERE owner = :owner AND status IN ('PENDING','FAILED','IN_FLIGHT')
        """
    )
    fun observePendingCount(owner: String): Flow<Int>

    @Query(
        """
        SELECT * FROM pending_media
        WHERE owner = :owner AND status IN ('PENDING','FAILED')
        ORDER BY createdAt ASC
        """
    )
    suspend fun getPendingOrdered(owner: String): List<PendingMediaEntity>

    @Query(
        """
        SELECT COUNT(*) FROM pending_media
        WHERE owner = :owner AND status IN ('PENDING','FAILED','IN_FLIGHT')
        """
    )
    suspend fun countUnsent(owner: String): Int

    @Query(
        """
        SELECT * FROM pending_media
        WHERE owner = :owner AND status IN ('PENDING','FAILED','IN_FLIGHT','REFUSED')
        ORDER BY createdAt ASC
        """
    )
    fun observeOpenMedia(owner: String): Flow<List<PendingMediaEntity>>

    /**
     * CA-22 fix (found taking the manual's screenshots, CA-47): a checklist's photo is HELD with its draft - not queued
     * work, so the pill no longer says "Syncing" while a draft has photos - and goes into the queue once the record is
     * on the server.
     */
    @Query("UPDATE pending_media SET status = 'PENDING' WHERE parentKey = :parentKey AND status = 'HELD'")
    suspend fun releaseHeld(parentKey: String): Int

    /** CA-41: photos the server refused for good - kept, shown, counted as "needs attention" until sent again or removed. */
    @Query("SELECT COUNT(*) FROM pending_media WHERE owner = :owner AND status = 'REFUSED'")
    fun observeRefusedCount(owner: String): Flow<Int>

    @Query(
        """
        SELECT COUNT(*) FROM pending_media
        WHERE (owner IS NULL OR owner != :owner) AND status IN ('PENDING','FAILED','IN_FLIGHT')
        """
    )
    fun observeOthersUnsent(owner: String): Flow<Int>

    @Query("UPDATE pending_media SET owner = :owner WHERE owner IS NULL")
    suspend fun claimUnowned(owner: String): Int

    @Query("UPDATE pending_media SET status = 'PENDING' WHERE owner = :owner AND status = 'IN_FLIGHT'")
    suspend fun resetInFlight(owner: String): Int

    @Query(
        """
        SELECT * FROM pending_media
        WHERE parentKey = :parentKey
        ORDER BY createdAt ASC
        """
    )
    fun observeForParent(parentKey: String): Flow<List<PendingMediaEntity>>

    @Query(
        """
        SELECT * FROM pending_media
        WHERE parentKey = :parentKey
        ORDER BY createdAt ASC
        """
    )
    suspend fun getForParent(parentKey: String): List<PendingMediaEntity>

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun insert(row: PendingMediaEntity)

    /** CA-100: every photo the phone still keeps a row for (any owner, any state) - its file must stay. */
    @Query("SELECT mediaId FROM pending_media")
    suspend fun allIds(): List<String>

    @Query(
        """
        UPDATE pending_media
        SET status = :status, lastError = :error, retryCount = retryCount + :retryInc,
            remoteUrl = COALESCE(:remoteUrl, remoteUrl)
        WHERE mediaId = :mediaId
        """
    )
    suspend fun updateStatus(
        mediaId: String,
        status: String,
        error: String? = null,
        retryInc: Int = 0,
        remoteUrl: String? = null,
    )

    /** Only after the server has the photo, or when the person removes it themselves. */
    @Query("DELETE FROM pending_media WHERE mediaId = :mediaId")
    suspend fun delete(mediaId: String)
}
