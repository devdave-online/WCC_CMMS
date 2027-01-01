package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.data.local.dao.EquipmentDao
import com.example.wcc_companion_app.data.local.dao.PartDao
import com.example.wcc_companion_app.data.local.dao.ToolingDao
import com.example.wcc_companion_app.data.local.entity.LocalEquipmentEntity
import com.example.wcc_companion_app.data.local.entity.LocalPartEntity
import com.example.wcc_companion_app.data.local.entity.LocalToolingEntity
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.EquipmentDto
import com.example.wcc_companion_app.data.remote.models.InventoryPartDto
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import com.example.wcc_companion_app.data.remote.models.WccApiResponse
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flowOn
import kotlinx.coroutines.flow.map
import retrofit2.Response
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Infrequently changing reference tables (equip / parts / toolings).
 * Pull when online; Room feeds UI when offline.
 */
@Singleton
class ReferenceCacheRepository @Inject constructor(
    private val apiService: WccApiService,
    private val equipmentDao: EquipmentDao,
    private val partDao: PartDao,
    private val toolingDao: ToolingDao,
    private val stockHelper: StockMutationHelper,
) {
    // CA-28: the entity -> DTO mapping runs off the main thread. The view models collect on Main, and
    // every sync rewrite of a table re-emits the whole list (a plant can have thousands of machines).
    val equipment: Flow<List<EquipmentDto>> =
        equipmentDao.observeAll().map { list -> list.map { it.toDto() } }.flowOn(Dispatchers.Default)

    val parts: Flow<List<InventoryPartDto>> =
        partDao.observeAll().map { list -> list.map { it.toDto() } }.flowOn(Dispatchers.Default)

    val toolings: Flow<List<ToolingDto>> =
        toolingDao.observeAll().map { list -> list.map { it.toDto() } }.flowOn(Dispatchers.Default)

    /** CA-79: a machine's name from the phone's own copy (offline the ticket page showed its code, "EQ-3"). */
    suspend fun storedEquipmentName(id: Int): String? = equipmentDao.getById(id)?.equipName?.takeIf { it.isNotBlank() }

    suspend fun pullEquipment(): Boolean {
        // Page past the server's 100-row cap: the rail previously held only the newest
        // 100 of 322 machines because the app asked per_page=200 (silently truncated to
        // 100) and never fetched page 2.
        val dtos = fetchAllPages { page -> apiService.searchEquipment(search = null, perPage = SERVER_PAGE_CAP, page = page) }
        if (dtos.isNullOrEmpty()) return false   // null = fetch failed; empty = don't wipe a good cache
        equipmentDao.replaceAll(dtos.map { LocalEquipmentEntity.fromDto(it) })
        return true
    }

    suspend fun pullParts(): Boolean {
        // Same cap applies to inventory (latent until parts pass 100); page it too.
        val dtos = fetchAllPages { page -> apiService.getInventory(search = null, perPage = SERVER_PAGE_CAP, page = page) }
        if (dtos.isNullOrEmpty()) return false
        val rows = dtos.map { LocalPartEntity.fromDto(it) }
        // Keep offline reservations so stock UI doesn't bounce back until outbox drains.
        val reserved = stockHelper.reservedByPartId()
        if (reserved.isEmpty()) {
            partDao.replaceAll(rows)
        } else {
            partDao.replaceAllWithReservations(rows, reserved)
        }
        return true
    }

    /** Every page of a v1 list - the shared pager (data/remote/V1Paging.kt, CA-01 / CA-03). */
    private suspend fun <T> fetchAllPages(
        fetch: suspend (page: Int) -> Response<WccApiResponse<List<T>>>,
    ): List<T>? = com.example.wcc_companion_app.data.remote.fetchAllV1Pages(fetch = fetch)

    suspend fun pullToolings(): Boolean {
        // CA-29: the paged v1 list - the companion list this used stops at the newest 50.
        // An empty answer still replaces the cache (as before): an emptied registry is real.
        val dtos = fetchAllPages { page -> apiService.listToolings(perPage = SERVER_PAGE_CAP, page = page) } ?: return false
        toolingDao.replaceAll(dtos.mapNotNull { LocalToolingEntity.fromDto(it) })
        return true
    }

    /** CA-35: rows in the phone's copy of the tooling registry. */
    suspend fun toolingCount(): Int = toolingDao.count()

    suspend fun pullAll(): Boolean {
        val e = pullEquipment()
        val p = pullParts()
        val t = pullToolings()
        return e || p || t
    }

    suspend fun clearAll() {
        equipmentDao.clearAll()
        partDao.clearAll()
        toolingDao.clearAll()
    }

    private companion object {
        /** Max rows the v1 API returns per page regardless of what we ask for. */
        const val SERVER_PAGE_CAP = com.example.wcc_companion_app.data.remote.V1_PAGE_CAP
    }
}
