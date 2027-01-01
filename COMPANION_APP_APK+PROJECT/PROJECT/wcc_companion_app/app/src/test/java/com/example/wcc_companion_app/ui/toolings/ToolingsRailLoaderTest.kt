package com.example.wcc_companion_app.ui.toolings

import com.example.wcc_companion_app.data.remote.models.CompanionListMetaDto
import com.example.wcc_companion_app.data.remote.models.CompanionListResponseDto
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import kotlinx.coroutines.runBlocking
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import retrofit2.Response

/**
 * CA-35: the Toolings rail reads the phone's copy, like Equipment (the sync fills it from every v1 page, CA-29 -
 * ReferenceCacheRepository). The companion list - a fixed LIMIT 50 - used to stand in when v1 failed, so the rail
 * showed 50 of 153. It now only says whether the registry exists, and only while the copy is empty.
 */
class ToolingsRailLoaderTest {

    private fun tool(id: Int) = ToolingDto(tooling_id = id, tooling_name = "Tool $id")

    /** The companion list as the server builds it: at most the newest 50, plus meta.table_exists. */
    private fun companion(total: Int, tableExists: Boolean = true, calls: MutableList<Unit> = mutableListOf()):
        suspend () -> Response<CompanionListResponseDto<ToolingDto>> = {
        calls += Unit
        val rows = (0 until minOf(total, 50)).map { tool(total - it) }
        Response.success(CompanionListResponseDto("success", rows, null, CompanionListMetaDto(tableExists, rows.size)))
    }

    @Test fun aFilledCopyNeverAsksTheFiftyRowList() = runBlocking {
        val asked = mutableListOf<Unit>()
        assertFalse(ToolingsRailLoader.registryMissing(copyIsEmpty = { false }, companion(153, tableExists = false, calls = asked)))
        assertTrue("the copy holds rows - nothing to ask", asked.isEmpty())
    }

    @Test fun anEmptyRegistryIsToldApartFromAMissingOne() = runBlocking {
        assertFalse(ToolingsRailLoader.registryMissing({ true }, companion(0, tableExists = true)))   // "No toolings registered yet."
        assertTrue(ToolingsRailLoader.registryMissing({ true }, companion(0, tableExists = false)))   // "...isn't set up on the server yet." (CA-08)
    }

    @Test fun offlineOrRefusedIsNotAMissingRegistry() = runBlocking {
        assertFalse(ToolingsRailLoader.registryMissing({ true }) { throw java.io.IOException("offline") })
        assertFalse(ToolingsRailLoader.registryMissing({ true }) { Response.error(503, "down".toResponseBody(null)) })
    }
}
