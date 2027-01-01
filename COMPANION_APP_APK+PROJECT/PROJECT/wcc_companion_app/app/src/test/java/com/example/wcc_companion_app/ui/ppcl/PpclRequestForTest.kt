package com.example.wcc_companion_app.ui.ppcl

import com.example.wcc_companion_app.data.ppcl.PpclParam
import com.example.wcc_companion_app.data.ppcl.PpclRequest
import com.example.wcc_companion_app.data.ppcl.PpclRun
import com.example.wcc_companion_app.data.ppcl.PpclSet
import com.example.wcc_companion_app.data.ppcl.PpclType
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import java.time.LocalDateTime

/**
 * CA-22: which of the operator's requests a reading shows - the same checklist, line, set, parameter AND value
 * (an approval of 12 says nothing about 13). Seen on the emulator: the row has to follow the list it is given.
 */
class PpclRequestForTest {

    private val run = PpclRun("ca-1", "x07_cfg1", "x07_la", LocalDateTime.parse("2026-10-28T16:17"))
    private val set = PpclSet("s1", "Assembly", 0, false, emptyList())
    private val torque = PpclParam("p_num", "Torque", PpclType.NUMBER, true, min = 0.0, max = 10.0)

    private fun req(id: Long, value: String, status: String = "pending", line: String = "x07_la", param: String = "p_num") = PpclRequest(
        id = id, status = status, attempt = 1, requestedAt = null, expiresAt = null, escalated = false, requesterName = null,
        processId = "x07_cfg1", processName = null, lineId = line, lineName = null, setId = "s1", setName = null,
        paramId = param, paramLabel = null, value = value, valueDisplay = value, min = 0.0, max = 10.0, unit = "Nm", direction = null,
        mustSign = false, note = null, firstRejection = null, canDecide = false, decidedByName = null, decidedAt = null,
        decisionReason = null, withdrawReason = null,
    )

    @Test fun aReadingShowsTheRequestForItsOwnValueOnly() {
        // another line's and another parameter's request for the same value come first: neither is this reading's
        val mine = listOf(req(570, "13", line = "x07_lb"), req(9, "13", param = "p_yes"), req(567, "12"), req(1085, "13", status = "approved"))
        assertEquals(1085L, PpclRunViewModel.requestFor(mine, run, set, torque, "13")!!.id)
        assertEquals(567L, PpclRunViewModel.requestFor(mine, run, set, torque, "12")!!.id)
        assertNull("no request for 14 yet: the row offers to ask", PpclRunViewModel.requestFor(mine, run, set, torque, "14"))
        assertNull(PpclRunViewModel.requestFor(emptyList(), run, set, torque, "13"))
    }
}
