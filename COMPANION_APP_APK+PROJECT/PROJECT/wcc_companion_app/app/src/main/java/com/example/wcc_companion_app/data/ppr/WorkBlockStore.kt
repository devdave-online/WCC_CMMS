package com.example.wcc_companion_app.data.ppr

import com.example.wcc_companion_app.data.local.dao.WorkBlockDao
import com.example.wcc_companion_app.data.local.entity.LocalWorkBlockEntity
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flowOn
import kotlinx.coroutines.flow.map
import javax.inject.Inject
import javax.inject.Singleton

/**
 * CA-21: the phone's copy of PPR WorkBlocks - always the server's last word on each block (every read, and every
 * answer to a send, replaces it: WORKBLOCK_API.md 4.2.4). The queue and the WorkBlock screens share it.
 */
@Singleton
class WorkBlockStore @Inject constructor(private val dao: WorkBlockDao) {

    /** Keeps one block as the server just gave it. A block without its keys is not kept. */
    suspend fun adopt(log: JsonObject) {
        entity(log)?.let { dao.upsert(it) }
    }

    /** A fresh read of one line's shift: replaces what the phone held for that line, date and shift. */
    suspend fun adoptShift(lineId: String, shiftId: String, businessDate: String, logs: List<JsonObject>) {
        dao.replaceShift(lineId, shiftId, businessDate, logs.mapNotNull { entity(it) }
            .filter { it.lineId == lineId && it.shiftId == shiftId && it.businessDate == businessDate })
    }

    fun observeShift(lineId: String, shiftId: String, businessDate: String): Flow<List<JsonObject>> =
        dao.observeShift(lineId, shiftId, businessDate)
            .map { rows -> rows.mapNotNull { parse(it.logJson) } }
            .flowOn(Dispatchers.Default)

    suspend fun get(logId: String): JsonObject? = dao.getById(logId)?.let { parse(it.logJson) }

    suspend fun shift(lineId: String, shiftId: String, businessDate: String): List<JsonObject> =
        dao.getShift(lineId, shiftId, businessDate).mapNotNull { parse(it.logJson) }

    suspend fun clearAll() = dao.clearAll()

    companion object {
        fun entity(log: JsonObject): LocalWorkBlockEntity? {
            val id = log.text("id") ?: return null
            val status = if (log.flag("voided")) "voided" else log.text("status") ?: return null
            return LocalWorkBlockEntity(
                logId = id,
                lineId = log.text("lineId") ?: return null,
                shiftId = log.text("shiftId") ?: return null,
                businessDate = log.text("businessDate") ?: return null,
                status = status,
                logJson = log.toString(),
            )
        }

        private fun parse(json: String): JsonObject? =
            runCatching { JsonParser.parseString(json).asJsonObject }.getOrNull()
    }
}
