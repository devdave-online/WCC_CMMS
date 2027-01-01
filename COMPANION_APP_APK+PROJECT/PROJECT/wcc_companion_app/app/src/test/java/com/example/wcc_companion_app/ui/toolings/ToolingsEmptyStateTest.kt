package com.example.wcc_companion_app.ui.toolings

import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-08: the toolings empty state follows the server's meta.table_exists, never an empty list alone. */
class ToolingsEmptyStateTest {

    init { EnglishModuleText.install() }   // CA-17: the empty-state texts in English

    @Test fun theTextsKeepTheirEnglishWording() {
        assertEquals("No toolings registered yet.", ToolingsEmptyState.NONE_REGISTERED)
        assertEquals("The toolings registry isn't set up on the server yet.", ToolingsEmptyState.NOT_SET_UP)
    }

    @Test fun anEmptyListFromAnExistingTableIsNotNotSetUp() {
        assertNull(ToolingsEmptyState.searchNote(tableExists = true, matches = 0))
        assertEquals(ToolingsEmptyState.NONE_REGISTERED, ToolingsEmptyState.railText(ToolingsEmptyState.registryMissing(true)))
        assertEquals("EMPTY", ToolingsEmptyState.railBadge(false))
    }

    @Test fun onlyTheServerSayingSoMeansNotSetUp() {
        assertEquals(ToolingsEmptyState.NOT_SET_UP, ToolingsEmptyState.searchNote(tableExists = false, matches = 0))
        assertTrue(ToolingsEmptyState.registryMissing(false))
        assertEquals(ToolingsEmptyState.NOT_SET_UP, ToolingsEmptyState.railText(true))
        assertEquals("NOT SET UP", ToolingsEmptyState.railBadge(true))
    }

    @Test fun anOlderServerWithoutMetaIsTreatedAsExisting() {
        assertFalse(ToolingsEmptyState.registryMissing(null))
        assertNull(ToolingsEmptyState.searchNote(tableExists = null, matches = 0))
    }

    @Test fun matchesNeverCarryTheNote() {
        assertNull(ToolingsEmptyState.searchNote(tableExists = false, matches = 3))
        assertNull(ToolingsEmptyState.searchNote(tableExists = true, matches = 3))
    }
}
