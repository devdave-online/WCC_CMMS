package com.example.wcc_companion_app.data.local.dao

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import androidx.room.Transaction
import com.example.wcc_companion_app.data.local.entity.LocalWorkBlockEntity
import kotlinx.coroutines.flow.Flow

/** CA-21: the phone's copy of PPR WorkBlocks (LocalWorkBlockEntity). */
@Dao
interface WorkBlockDao {
    @Query("SELECT * FROM local_workblock WHERE lineId = :lineId AND shiftId = :shiftId AND businessDate = :businessDate ORDER BY logId")
    fun observeShift(lineId: String, shiftId: String, businessDate: String): Flow<List<LocalWorkBlockEntity>>

    @Query("SELECT * FROM local_workblock WHERE lineId = :lineId AND shiftId = :shiftId AND businessDate = :businessDate")
    suspend fun getShift(lineId: String, shiftId: String, businessDate: String): List<LocalWorkBlockEntity>

    @Query("SELECT * FROM local_workblock WHERE logId = :logId LIMIT 1")
    suspend fun getById(logId: String): LocalWorkBlockEntity?

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun upsert(row: LocalWorkBlockEntity)

    @Query("DELETE FROM local_workblock WHERE lineId = :lineId AND shiftId = :shiftId AND businessDate = :businessDate")
    suspend fun clearShift(lineId: String, shiftId: String, businessDate: String)

    /** A fresh read of one line's shift replaces what the phone held for it (a block voided or archived meanwhile goes). */
    @Transaction
    suspend fun replaceShift(lineId: String, shiftId: String, businessDate: String, rows: List<LocalWorkBlockEntity>) {
        clearShift(lineId, shiftId, businessDate)
        rows.forEach { upsert(it) }
    }

    @Query("DELETE FROM local_workblock")
    suspend fun clearAll()
}
