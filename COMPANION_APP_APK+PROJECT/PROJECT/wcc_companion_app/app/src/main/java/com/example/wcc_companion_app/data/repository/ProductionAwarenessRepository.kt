package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.data.remote.WccApiService
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/**
 * Read-only plant production pulse from the PPR / PPCL health APIs (`/api/ppr/health.php`,
 * `/api/ppcl/health.php` - CA-05; the old `/_mes/...` and `/_qual/...` paths answered 404).
 * No webapp files modified.
 */
@Singleton
class ProductionAwarenessRepository @Inject constructor(
    private val apiService: WccApiService,
) {
    data class ProductionPulse(
        val available: Boolean,
        val openLogs: Int = 0,
        val mesLines: Int = 0,
        val ppclRecords: Int = 0,
        val ppclLines: Int = 0,
        /** Each service answered, and whether it sent its numbers. The words are the chip's (CA-49). */
        val mesOk: Boolean = false,
        val mesCounted: Boolean = false,
        val ppclOk: Boolean = false,
        val ppclCounted: Boolean = false,
    )

    private val mutex = Mutex()
    @Volatile
    private var cached: ProductionPulse? = null
    @Volatile
    private var cachedAtMs: Long = 0L

    /** Cached probe (30s) so opening equipment details stays snappy. */
    suspend fun pulse(force: Boolean = false): ProductionPulse = mutex.withLock {
        val now = System.currentTimeMillis()
        val hit = cached
        if (!force && hit != null && now - cachedAtMs < 30_000L) return hit
        val fresh = probe()
        cached = fresh
        cachedAtMs = now
        fresh
    }

    private suspend fun probe(): ProductionPulse {
        val ppr = try {
            apiService.pprHealth().let { if (it.isSuccessful) it.body() ?: emptyMap() else null }
        } catch (_: Exception) { null }          // plant offline or path unavailable
        val ppcl = try {
            apiService.ppclHealth().let { if (it.isSuccessful) it.body() ?: emptyMap() else null }
        } catch (_: Exception) { null }
        return pulseFrom(ppr, ppcl)
    }

    companion object {
        /**
         * CA-05: the pulse from the two health answers (null = not reachable). Field names from the
         * PHP that builds them - api/ppr/health.php :27-46 and api/ppcl/health.php :31-53, both wrapped
         * flat by ppr_ok / ppcl_ok (inc/ppr_core.php :46, inc/ppcl_core.php :45). The `counts` block is
         * only sent to a caller with ppr.view / ppcl.view (or the server itself); without it the
         * service is up but the numbers are unknown - shown as "online", never as a made-up 0.
         */
        fun pulseFrom(ppr: Map<String, Any?>?, ppcl: Map<String, Any?>?): ProductionPulse {
            val mesOk = ppr != null && ppr["ok"] != false
            val ppclOk = ppcl != null && ppcl["ok"] != false
            if (!mesOk && !ppclOk) {
                return ProductionPulse(available = false)
            }
            val mesCounts = ppr?.get("counts") as? Map<*, *>
            val ppclCounts = ppcl?.get("counts") as? Map<*, *>
            fun Map<*, *>.int(k: String) = (this[k] as? Number)?.toInt() ?: 0
            val openLogs = mesCounts?.int("openLogs") ?: 0
            val mesLines = mesCounts?.int("lines") ?: 0
            val ppclRecords = ppclCounts?.int("records") ?: 0
            val ppclLines = ppclCounts?.int("lines") ?: 0
            return ProductionPulse(
                available = true,
                openLogs = openLogs,
                mesLines = mesLines,
                ppclRecords = ppclRecords,
                ppclLines = ppclLines,
                mesOk = mesOk,
                mesCounted = mesCounts != null,
                ppclOk = ppclOk,
                ppclCounted = ppclCounts != null,
            )
        }
    }
}
