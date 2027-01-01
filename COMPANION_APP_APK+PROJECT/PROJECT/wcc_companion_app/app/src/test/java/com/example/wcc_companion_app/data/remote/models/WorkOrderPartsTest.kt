package com.example.wcc_companion_app.data.remote.models

import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Test

/** CA-106 (web section 16): an order's parts, as planned, as entered, and what really left the shelf. */
class WorkOrderPartsTest {

    @Before fun texts() = EnglishModuleText.install()

    @Test fun everyShapeTheServerStoresIsRead() {
        assertEquals(listOf(10 to 2), parsePartsList("""[{"part_id":10,"qty":2}]"""))
        assertEquals("older orders: ids only", listOf(10 to 1, 12 to 1), parsePartsList("""[10,"12"]"""))
        assertEquals("closed on the web page", listOf(7 to 3), parsePartsList("""[{"id":"7","qty":"3"}]"""))
        assertEquals(emptyList<Pair<Int, Int>>(), parsePartsList("""[{"qty":2}]"""))
        listOf(null, "", "[]", "{broken", "Filter x2").forEach { assertEquals("$it", emptyList<Pair<Int, Int>>(), parsePartsList(it)) }
    }

    @Test fun fewerFromTheShelfIsSaid() {
        val raw = """[{"part_id":10,"qty":3,"taken":1},{"part_id":11,"qty":1,"taken":0},{"part_id":12,"qty":2}]"""
        assertEquals(listOf(PartLine(10, 3, 1), PartLine(11, 1, 0), PartLine(12, 2)), parsePartLines(raw))
        assertEquals("Part #10 ×3 (1 from stock) · Part #11 (0 from stock) · Part #12 ×2", formatPartsList(raw))
        assertEquals("taken as entered says nothing", PartLine(10, 3), parsePartLines("""[{"part_id":10,"qty":3,"taken":3}]""").single())
    }
}
