package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.data.repository.ProductionAwarenessRepository.Companion.pulseFrom
import com.example.wcc_companion_app.ui.components.pulseDetail
import com.example.wcc_companion_app.ui.components.pulseLabel
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-05: the production pulse from api/ppr/health.php + api/ppcl/health.php. The shapes below are the
 * server's own answers (read 2026-10-21 from the dev box; PHP: api/ppr/health.php :27-46,
 * api/ppcl/health.php :31-53, flattened by ppr_ok / ppcl_ok).
 */
class ProductionPulseTest {

    @org.junit.Before fun english() = com.example.wcc_companion_app.ui.modules.EnglishModuleText.install()

    private val pprWithCounts = mapOf(
        "status" to "success", "service" to "ppr", "ok" to true, "time" to "2026-10-21T17:16:30+03:00",
        "counts" to mapOf("users" to 428.0, "lines" to 3.0, "projects" to 0.0, "products" to 0.0, "shifts" to 3.0, "logs" to 9.0, "openLogs" to 2.0)
    )
    private val ppclWithCounts = mapOf(
        "status" to "success", "ok" to true, "api" to "ppcl-v2", "serverTime" to "2026-10-21T17:16:30+03:00",
        "counts" to mapOf("buildings" to 0.0, "processes" to 0.0, "lines" to 1.0, "records" to 12.0)
    )
    // what a caller without ppr.view / ppcl.view gets: liveness only
    private val pprLiveOnly = mapOf("status" to "success", "service" to "ppr", "ok" to true,
        "detail" to "omitted - authenticate with ppr.view, or call from the server itself")
    private val ppclLiveOnly = mapOf("status" to "success", "ok" to true, "api" to "ppcl-v2",
        "detail" to "omitted - authenticate with ppcl.view, or call from the server itself")

    @Test fun countsFromTheServersOwnFields() {
        val p = pulseFrom(pprWithCounts, ppclWithCounts)
        assertTrue(p.available)
        assertEquals("Line activity · 2 open logs", pulseLabel(p))
        assertEquals("MES: 3 lines, 2 open logs · QUAL: 12 records, 1 lines", pulseDetail(p))
    }

    @Test fun withoutPermissionItSaysOnlineNotZero() {
        val p = pulseFrom(pprLiveOnly, ppclLiveOnly)
        assertTrue(p.available)
        assertEquals("Production online", pulseLabel(p))          // not "Execution OK · 0 lines"
        assertEquals("MES: online · QUAL: online", pulseDetail(p))
    }

    @Test fun oneServiceDownOrBothDown() {
        assertEquals("Process control online", pulseLabel(pulseFrom(null, ppclLiveOnly)))
        assertEquals("Execution OK · 3 lines", pulseLabel(pulseFrom(pprWithCounts - "counts" + ("counts" to mapOf("lines" to 3.0, "openLogs" to 0.0)), null)))
        assertFalse(pulseFrom(null, null).available)
        assertFalse(pulseFrom(pprLiveOnly + ("ok" to false), null).available)
    }
}
