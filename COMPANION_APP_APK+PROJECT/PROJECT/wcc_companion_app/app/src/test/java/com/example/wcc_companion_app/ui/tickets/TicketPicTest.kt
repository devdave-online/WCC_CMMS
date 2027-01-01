package com.example.wcc_companion_app.ui.tickets

import com.example.wcc_companion_app.data.local.entity.LocalTicketEntity
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.ui.scan.withPicFlags
import com.google.gson.Gson
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-40 / web OP-69: a ticket registered with a person in charge the People Pickers don't offer carries
 * active_tickets.pic_unlisted = 1; the app shows the web's "not in the list" after the name. David 28 Oct: "approved".
 */
class TicketPicTest {

    private fun row(flag: String) = """{"ticket_id":"TK-1","equip_id":7,"report_date":"2026-10-28","report_time":"08:00:00",
        "announced_by":"Operator 001","pic":"Jane Doe","fault_desc":"leak","priority":"High","status":"OPEN","created_at":null$flag}"""

    private fun parse(flag: String) = Gson().fromJson(row(flag), TicketDto::class.java)

    @Test fun theNameCarriesTheMarkOnlyWhenTheTicketIsFlagged() {
        // brackets: the take-over line is "Reported by … · PIC … · 2026-10-23", a " · " mark read as a part of its own
        assertEquals("Jane Doe (not in the list)", TicketPic.shown("Jane Doe", unlisted = true, mark = "not in the list"))
        assertEquals("Jane Doe", TicketPic.shown("Jane Doe", unlisted = false, mark = "not in the list"))
        assertEquals("the name itself is never changed, only trimmed", "Jane Doe (x)", TicketPic.shown("  Jane Doe ", true, "x"))
        assertNull("no name, no mark", TicketPic.shown("  ", unlisted = true, mark = "x"))
        assertNull(TicketPic.shown(null, unlisted = true, mark = "x"))
    }

    @Test fun onACardTheMarkSitsUnderTheName() {
        // a card fact is one line wide: "Jane Doe · not in…" was cut, so the mark gets its own line (as on the web)
        assertEquals("Jane Doe\nnot in the list", TicketPic.fact("Jane Doe", unlisted = true, mark = "not in the list"))
        assertEquals("Jane Doe", TicketPic.fact("Jane Doe", unlisted = false, mark = "not in the list"))
        assertNull(TicketPic.fact(" ", unlisted = true, mark = "x"))
    }

    @Test fun theFlagIsReadAsTheServerSendsIt() {
        assertTrue(parse(""","pic_unlisted":1""").picUnlisted)
        assertTrue("PDO may send it as text", parse(""","pic_unlisted":"1"""").picUnlisted)
        assertFalse(parse(""","pic_unlisted":0""").picUnlisted)
        assertFalse("a server from before OP-69", parse("").picUnlisted)
    }

    @Test fun thePhonesCopyKeepsTheFlag() {
        val dto = parse(""","pic_unlisted":1""")
        val back = LocalTicketEntity.fromDto(dto).toDto()
        assertTrue(back.picUnlisted)
        assertEquals("Jane Doe", back.pic)
        assertFalse(LocalTicketEntity.fromDto(dto.copy(pic_unlisted = 0)).toDto().picUnlisted)
    }

    @Test fun aScannedTicketTakesTheFlagFromThePhonesCopy() {
        val scanned = listOf(parse(""), parse("").copy(ticket_id = "TK-2"), parse(""","pic_unlisted":1""").copy(ticket_id = "TK-3"))
        val flagged = withPicFlags(scanned) { it == "TK-1" }.associate { it.ticket_id to it.picUnlisted }
        assertEquals(mapOf("TK-1" to true, "TK-2" to false, "TK-3" to true), flagged)
    }
}
