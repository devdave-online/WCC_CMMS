package com.example.wcc_companion_app.data.remote

import okhttp3.MediaType.Companion.toMediaType
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import retrofit2.Response

class ServerErrorsTest {

    /** api/submit_takeover.php:90 with lang/en.json "ticket.times_before_report", as json_encode emits it. */
    private val refusal422 =
        """{"status":"error","message":"The job cannot start before the ticket was reported (2026-10-17 09:17). Check the start time."}"""

    @Test fun realRefusalMessage() = assertEquals(
        "The job cannot start before the ticket was reported (2026-10-17 09:17). Check the start time.",
        parseServerMessage(refusal422),
    )

    @Test fun phpEscapesAreUndone() {
        // json_encode without flags escapes "/" and every non-ASCII character. The escapes are
        // assembled from the backslash's char code on purpose: a literal one in this file was
        // once decoded by the editor, and the test silently compared plain text with itself.
        val bs = 92.toChar()
        val raw = "{\"status\":\"error\",\"message\":\"Lucrarea nu poate ${bs}u00eencepe " +
            "${bs}u00eenainte de 09:17 $bs/ verific${bs}u0103\"}"
        assertEquals(4, raw.count { it == bs })   // the input really is escaped
        assertEquals("Lucrarea nu poate " + 238.toChar() + "ncepe " + 238.toChar() + "nainte de 09:17 / verific" +
            259.toChar(), parseServerMessage(raw))
    }

    @Test fun quotesAndNewlines() = assertEquals(
        "Fields \"Root cause\" missing: check form",
        parseServerMessage("""{"message":"Fields \"Root cause\" missing:\ncheck form"}"""),
    )

    @Test fun messageNotFirstKey() =
        assertEquals("Not found", parseServerMessage("""{"status":"error","code":404,"message" : "Not found"}"""))

    @Test fun nothingUsable() {
        assertNull(parseServerMessage(null))
        assertNull(parseServerMessage(""))
        assertNull(parseServerMessage("<html><body>502 Bad Gateway</body></html>"))
        assertNull(parseServerMessage("""{"status":"error"}"""))
        assertNull(parseServerMessage("""{"status":"error","message":"   "}"""))
        assertNull(parseServerMessage("""{"status":"error","message":"truncated"""))
    }

    @Test fun readsTheRetrofitErrorBody() {
        val resp = Response.error<Map<String, String>>(422, refusal422.toResponseBody("application/json".toMediaType()))
        assertNull(resp.body())   // the reason the old code only ever showed "Submit failed (HTTP 422)"
        assertEquals(
            "The job cannot start before the ticket was reported (2026-10-17 09:17). Check the start time.",
            resp.serverMessage(),
        )
    }
}
