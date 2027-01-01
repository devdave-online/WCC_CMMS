package com.example.wcc_companion_app.data.remote

import com.example.wcc_companion_app.data.local.entity.LocalEquipmentEntity
import com.example.wcc_companion_app.data.remote.models.EquipmentDto
import com.example.wcc_companion_app.ui.scan.hitToEquipment
import com.google.gson.Gson
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-39 / web DR-06: a placeholder machine holds a line slot until the real machine arrives (equipment.is_placeholder,
 * served by GET /api/v1/equipment's SELECT * - api/v1/resources/equipment.php:120). David 28 Oct: "placeholder is
 * still a machine, just not fully registered" - it stays in the rail, the counts and scans, marked.
 */
class PlaceholderMachineTest {

    private fun row(flag: String) = """{"equip_id":7,"asset_uuid":"DEV000007","equip_name":"Press 7","category":null,"criticality":"B",
        "equipment_type":"Press","oem_brand":null,"oem_model":null,"oem_serial":null,"plant_name":"DEV Plant 1","line_name":"Line 1",
        "station_name":null$flag}"""

    @Test fun theFlagIsReadAsTheServerSendsIt() {
        assertTrue("a number", Gson().fromJson(row(""","is_placeholder":1"""), EquipmentDto::class.java).isPlaceholder)
        assertTrue("PDO may send it as text", Gson().fromJson(row(""","is_placeholder":"1""""), EquipmentDto::class.java).isPlaceholder)
        assertFalse(Gson().fromJson(row(""","is_placeholder":0"""), EquipmentDto::class.java).isPlaceholder)
        assertFalse("a server from before DR-06: a real machine", Gson().fromJson(row(""), EquipmentDto::class.java).isPlaceholder)
    }

    @Test fun thePhonesCopyKeepsTheMark() {
        val dto = Gson().fromJson(row(""","is_placeholder":1"""), EquipmentDto::class.java)
        val back = LocalEquipmentEntity.fromDto(dto).toDto()
        assertTrue(back.isPlaceholder)
        assertEquals("still a machine: the same machine comes back", "Press 7", back.equip_name)
        assertFalse(LocalEquipmentEntity.fromDto(dto.copy(is_placeholder = 0)).toDto().isPlaceholder)
    }

    @Test fun aScannedPlaceholderIsMarkedToo() {
        val hit = mapOf<String, Any?>("equip_id" to 7.0, "equip_name" to "Press 7", "is_placeholder" to "1")
        assertTrue(hitToEquipment("equipment", hit)!!.isPlaceholder)
        assertFalse(hitToEquipment("equipment", hit + ("is_placeholder" to 0.0))!!.isPlaceholder)
    }
}
