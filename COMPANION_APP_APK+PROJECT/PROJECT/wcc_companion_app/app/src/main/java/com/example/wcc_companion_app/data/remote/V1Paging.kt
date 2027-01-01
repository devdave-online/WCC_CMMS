package com.example.wcc_companion_app.data.remote

import com.example.wcc_companion_app.data.remote.models.WccApiResponse
import retrofit2.Response

/**
 * The v1 API caps `per_page` at 100 (api/v1/bootstrap.php get_pagination :203-207) and says how many
 * rows a page returned in `meta.returned` (build_meta :211-215; tickets.php :58, work_orders.php :76).
 */
const val V1_PAGE_CAP = 100

/**
 * Pulls EVERY page of a paginated v1 list and concatenates the rows (CA-01 for equipment and parts,
 * CA-03 for tickets and work orders). A single request silently truncates at the cap - the rails
 * showed the newest 100 of 322 machines, and at most 50 tickets / work orders per status.
 *
 * Requests full-cap pages and keeps going while the server returns a full page. Returns null when ANY
 * page fails: the caller then keeps the copy it has (CA-36, David 22 Oct "fix all lists"). It used to
 * hand back the pages gathered so far, and every caller REPLACES its copy with the answer - a drop
 * between page 1 and 2 shrank the machines from 322 to 100 until the next sync.
 */
suspend fun <T> fetchAllV1Pages(
    maxPages: Int = 100,
    fetch: suspend (page: Int) -> Response<WccApiResponse<List<T>>>,
): List<T>? {
    val all = mutableListOf<T>()
    var page = 1
    while (page <= maxPages) {
        val resp = try {
            fetch(page)
        } catch (_: Exception) {
            return null
        }
        if (!resp.isSuccessful) return null
        val rows = resp.body()?.data.orEmpty()
        all += rows
        val returned = resp.body()?.meta?.returned ?: rows.size
        // A short (or empty) page means we've reached the end.
        if (rows.isEmpty() || returned < V1_PAGE_CAP) break
        page++
    }
    return all
}

/**
 * CA-36: one list per status (tickets: OPEN, PENDING...; work orders: Scheduled...), all of them or null. The caller
 * replaces its copy with the answer, so a status that did not arrive whole must stop the replace - otherwise that
 * status's clean rows vanish from the phone until the next sync.
 */
suspend fun <T> fetchEveryStatus(statuses: List<String>, fetch: suspend (status: String) -> List<T>?): List<T>? {
    val all = mutableListOf<T>()
    for (s in statuses) all += fetch(s) ?: return null
    return all
}
