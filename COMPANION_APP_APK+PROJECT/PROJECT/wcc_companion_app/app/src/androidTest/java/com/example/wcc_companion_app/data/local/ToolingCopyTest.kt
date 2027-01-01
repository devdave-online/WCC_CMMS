package com.example.wcc_companion_app.data.local

import androidx.room.Room
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.example.wcc_companion_app.data.remote.V1_PAGE_CAP
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.MetaData
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import com.example.wcc_companion_app.data.remote.models.WccApiResponse
import com.example.wcc_companion_app.data.repository.ReferenceCacheRepository
import com.example.wcc_companion_app.data.repository.StockMutationHelper
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import retrofit2.Response
import java.lang.reflect.Proxy

/**
 * CA-35 (David, 22 Oct: "make it load everything as in equipments"): the Toolings rail reads the phone's copy.
 * The real repository and Room tables, a server of 153 toolings in v1 pages of 100 + 53, newest first.
 */
@RunWith(AndroidJUnit4::class)
class ToolingCopyTest {

    private val db = Room.inMemoryDatabaseBuilder(
        InstrumentationRegistry.getInstrumentation().targetContext, WccDatabase::class.java,
    ).build()

    @After fun close() = db.close()

    private var online = true
    /** the network drops before this page (CA-36) */
    private var cutAtPage: Int? = null

    /** Only the v1 toolings list answers; the sync's other calls are not this test's. */
    private val api = Proxy.newProxyInstance(WccApiService::class.java.classLoader, arrayOf(WccApiService::class.java)) { _, m, args ->
        when (m.name) {
            "listToolings" -> {
                if (!online) throw IllegalStateException("offline")
                val page = args[1] as Int
                if (page == cutAtPage) throw IllegalStateException("network dropped before page $page")
                val from = (page - 1) * V1_PAGE_CAP
                val rows = (from until minOf(153, from + V1_PAGE_CAP)).map { ToolingDto(tooling_id = 153 - it, tooling_name = "Tool %03d".format(153 - it)) }
                Response.success(WccApiResponse(true, rows, null, null, MetaData(page, V1_PAGE_CAP, rows.size)))
            }
            else -> throw UnsupportedOperationException(m.name)
        }
    } as WccApiService

    private val repo = ReferenceCacheRepository(
        api, db.equipmentDao(), db.partDao(), db.toolingDao(), StockMutationHelper(db.partDao(), db.pendingOpDao()),
    )

    @Test fun theRailGetsEveryToolingSortedByName() = runBlocking {
        assertTrue(repo.pullToolings())
        val rail = repo.toolings.first()
        assertEquals("was 50: the companion list's fixed LIMIT", 153, rail.size)
        assertEquals("Tool 001", rail.first().tooling_name)
        assertEquals(rail.map { it.tooling_name }.sortedBy { it }, rail.map { it.tooling_name })
        assertEquals(153, repo.toolingCount())
    }

    /** CA-36 (David 22 Oct, "fix all lists"): a sync cut between page 1 and 2 used to leave 100 of 153. */
    @Test fun aSyncCutHalfwayKeepsTheWholeCopy() = runBlocking {
        assertTrue(repo.pullToolings())
        cutAtPage = 2
        assertFalse(repo.pullToolings())
        assertEquals(153, repo.toolings.first().size)
    }

    @Test fun offlineTheRailKeepsTheWholeCopy() = runBlocking {
        assertTrue(repo.pullToolings())
        online = false
        assertFalse(repo.pullToolings())
        assertEquals(153, repo.toolings.first().size)
    }
}
