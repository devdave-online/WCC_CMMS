package com.example.wcc_companion_app.ui.toolings

import com.example.wcc_companion_app.data.remote.models.CompanionListResponseDto
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import retrofit2.Response

/**
 * CA-35 (David, 22 Oct: "make it load everything as in equipments"): the Toolings rail reads the phone's own copy
 * of the registry, like Equipment - every row, offline too. The sync fills the copy from the paged v1 list with
 * equipment and parts (SyncCoordinator -> ReferenceCacheRepository.pullToolings, CA-29).
 *
 * Before, the rail fetched for itself at every start and, when v1 failed, filled itself from the companion list - a
 * fixed LIMIT 50 - so it could show 50 of 153; offline it showed nothing. The companion list is now asked one thing
 * only, and only while the copy is empty: whether the registry exists at all (CA-08's "not set up yet" card).
 */
object ToolingsRailLoader {

    /** True when the server has no tooling registry; never asked while the copy holds a row. */
    suspend fun registryMissing(
        copyIsEmpty: suspend () -> Boolean,
        companion: suspend () -> Response<CompanionListResponseDto<ToolingDto>>,
    ): Boolean {
        if (!copyIsEmpty()) return false
        val resp = try { companion() } catch (_: Exception) { return false }
        if (!resp.isSuccessful) return false
        return ToolingsEmptyState.registryMissing(resp.body()?.meta?.table_exists)
    }
}
