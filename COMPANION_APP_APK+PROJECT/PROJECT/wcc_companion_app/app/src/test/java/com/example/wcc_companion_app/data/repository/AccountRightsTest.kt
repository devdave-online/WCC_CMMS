package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.ui.scan.ScanWithheld
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-31: the app follows the web's 21 Oct changes - /me permissions (X-11) and scan `withheld` (X-03). */
class AccountRightsTest {

    // /api/v1/me (api/v1/index.php:211-232), as Gson hands it over: a Map with a List of String
    private fun me(perms: List<String>?) = buildMap<String, Any?> {
        put("username", "technician001"); put("role_name", "Technician")
        if (perms != null) put("permissions", perms)
    }

    @Test fun closeIsOfferedOnlyWithTheSignOffRight() {
        assertFalse(AccountRights.canSignOff(AccountRights.fromMe(me(listOf("take_tickets", "view_tickets")))))   // technician since OP-65
        assertTrue(AccountRights.canSignOff(AccountRights.fromMe(me(listOf("closeout_tickets", "view_tickets"))))) // supervisor
    }

    @Test fun anUnknownAnswerKeepsCloseAndLetsTheServerDecide() {
        assertNull(AccountRights.fromMe(me(null)))                 // a server from before X-11
        assertTrue(AccountRights.canSignOff(null))
        assertEquals(emptySet<String>(), AccountRights.fromMe(me(emptyList())))
        assertFalse(AccountRights.canSignOff(emptySet()))           // a known answer with nothing granted hides it
    }

    @Test fun aWithheldScanSectionIsNotPermittedNotEmpty() {
        com.example.wcc_companion_app.ui.modules.EnglishModuleText.install()
        val w = listOf("part", "open_work_orders")                  // api/companion/scan_lookup.php:39-40
        assertTrue(ScanWithheld.parts(w))
        assertFalse(ScanWithheld.toolings(w))
        assertFalse(ScanWithheld.tickets(w))
        assertTrue(ScanWithheld.workOrders(w))
        assertEquals(listOf("Parts: not permitted for your role"), ScanWithheld.assetNotes(w))
        assertTrue(ScanWithheld.assetNotes(null).isEmpty())         // older server: no withheld list
    }
}
