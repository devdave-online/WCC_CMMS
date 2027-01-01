package com.example.wcc_companion_app.ui.scan

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** CA-73 (David's grill, 10 Dec): a scanned tool opens its page, so the scan hit must become the rail's tool. */
class ToolingScanHitTest {

    /** api/companion/scan_lookup.php sends the tool's whole row; Gson reads its numbers as Double, PDO may send text. */
    private val row = mapOf<String, Any?>(
        "tooling_id" to 35.0, "tooling_name" to "Assembly Fixture 01", "tooling_code" to "TL-00035",
        "barcode" to "800000000035", "asset_tag" to "TAG-00035", "category" to "Assembly Fixture",
        "status" to "Maintenance", "location" to "Hall C Tool Crib", "linked_equip_id" to "12",
    )

    @Test fun aToolHitBecomesTheToolWithItsMachine() {
        val t = hitToTooling("tooling", row)!!
        assertEquals(35, t.tooling_id)
        assertEquals("Assembly Fixture 01", t.tooling_name)
        assertEquals("TL-00035", t.tooling_code)
        assertEquals("800000000035", t.barcode)
        assertEquals("TAG-00035", t.asset_tag)
        assertEquals("Maintenance", t.status)
        assertEquals("Hall C Tool Crib", t.location)
        assertEquals("the machine as text still counts", 12, t.linked_equip_id)
    }

    @Test fun otherKindsAndBrokenRowsAreNotTools() {
        assertNull(hitToTooling("equipment", row))
        assertNull(hitToTooling("tooling", null))
        assertNull("no id, nothing to open", hitToTooling("tooling", row - "tooling_id"))
    }

    @Test fun noMachineAndBlankTextReadAsNothing() {
        val t = hitToTooling("tooling", row + mapOf("linked_equip_id" to 0.0, "location" to "  ", "category" to null))!!
        assertNull("0 is no machine", t.linked_equip_id)
        assertNull(t.location)
        assertNull(t.category)
    }
}
