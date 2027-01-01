package com.example.wcc_companion_app.data.remote

import com.example.wcc_companion_app.data.remote.models.MetaData
import com.example.wcc_companion_app.data.remote.models.WccApiResponse
import kotlinx.coroutines.runBlocking
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import retrofit2.Response

/**
 * CA-01 / CA-03: the v1 lists cap a page at 100 rows. Tickets and work orders used to stop at one page
 * of 50 per status; equipment at 100 of 322. The pager keeps going while pages come back full.
 */
class V1PagingTest {

    /** A fake v1 list of [total] rows served in pages of up to [V1_PAGE_CAP]. */
    private fun server(total: Int, failOnPage: Int? = null, calls: MutableList<Int> = mutableListOf()):
        suspend (Int) -> Response<WccApiResponse<List<Int>>> = { page ->
        calls += page
        if (page == failOnPage) Response.error(503, "down".toResponseBody(null))
        else {
            val from = (page - 1) * V1_PAGE_CAP
            val rows = (from until minOf(total, from + V1_PAGE_CAP)).toList()
            Response.success(WccApiResponse(true, rows, null, null, MetaData(page, V1_PAGE_CAP, rows.size)))
        }
    }

    @Test fun allRowsAcrossPages() = runBlocking {
        val calls = mutableListOf<Int>()
        val rows = fetchAllV1Pages(fetch = server(322, calls = calls))
        assertEquals(322, rows!!.size)                 // was 50 (tickets / work orders) or 100 (equipment)
        assertEquals(listOf(1, 2, 3, 4), calls)        // stops at the short page
    }

    @Test fun anExactMultipleEndsOnTheEmptyPage() = runBlocking {
        val calls = mutableListOf<Int>()
        assertEquals(200, fetchAllV1Pages(fetch = server(200, calls = calls))!!.size)
        assertEquals(listOf(1, 2, 3), calls)
    }

    /** CA-36 (David 22 Oct, "fix all lists"): a list that did not arrive whole is no answer - the caller keeps its copy. */
    @Test fun anyPageFailureLeavesTheCacheAlone() = runBlocking {
        assertNull(fetchAllV1Pages(fetch = server(322, failOnPage = 1)))      // an error answer: null, nothing replaced
        assertNull("was 100 of 322: page 1 replaced the whole copy", fetchAllV1Pages(fetch = server(322, failOnPage = 2)))
        assertNull("the short last page too", fetchAllV1Pages(fetch = server(322, failOnPage = 4)))
    }

    @Test fun noNetworkBehavesLikeAFailedPage() = runBlocking {
        val ok = server(322)
        // no answer at all (offline, timeout) - the request throws instead of answering
        assertNull(fetchAllV1Pages<Int> { page -> if (page == 1) throw java.io.IOException("offline") else ok(page) })
        assertNull(fetchAllV1Pages<Int> { page -> if (page == 2) throw java.io.IOException("offline") else ok(page) })
    }

    /** CA-36: tickets / work orders come one list per status; one list missing = no answer (its clean rows would vanish). */
    @Test fun everyStatusWholeOrNoAnswer() = runBlocking {
        val asked = mutableListOf<String>()
        val sizes = mapOf("OPEN" to 150, "PENDING" to 20, "HOLD" to 5)
        suspend fun list(status: String, failHoldPage: Int? = null): List<Int>? {
            asked += status
            return fetchAllV1Pages(fetch = server(sizes.getValue(status), failOnPage = if (status == "HOLD") failHoldPage else null))
        }
        assertEquals(175, fetchEveryStatus(listOf("OPEN", "PENDING", "HOLD")) { list(it) }!!.size)
        assertEquals(listOf("OPEN", "PENDING", "HOLD"), asked)
        assertNull("HOLD did not arrive", fetchEveryStatus(listOf("OPEN", "PENDING", "HOLD")) { list(it, failHoldPage = 1) })
        assertNull("a later page of OPEN did not arrive", fetchEveryStatus(listOf("OPEN", "PENDING")) { s ->
            fetchAllV1Pages(fetch = server(sizes.getValue(s), failOnPage = if (s == "OPEN") 2 else null))
        })
    }
}
