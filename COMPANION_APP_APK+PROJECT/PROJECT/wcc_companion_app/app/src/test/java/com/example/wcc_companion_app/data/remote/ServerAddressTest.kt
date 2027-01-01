package com.example.wcc_companion_app.data.remote

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/**
 * CA-06 - David 2026-10-20: HTTPS only. Before, the login screen showed the saved address without
 * its scheme and signing in put http:// back in front: every re-login downgraded the connection
 * (seen 2026-10-21 on the emulator: "Login failed (Code 400)" from the server's HTTPS port).
 */
class ServerAddressTest {

    @Test fun whatTheLoginScreenShowsSignsBackInOverHttps() {
        // savedServerUrlDisplay() turns https://localhost:9443/api/v1/ into "localhost:9443"
        assertEquals("https://localhost:9443/api/v1/", ServerAddress.normalize("localhost:9443"))
        assertEquals("https://192.168.1.20/api/v1/", ServerAddress.normalize(" 192.168.1.20 "))
    }

    @Test fun anExplicitHttpIsUpgradedNotKept() {
        assertEquals("https://192.168.1.20/api/v1/", ServerAddress.normalize("http://192.168.1.20"))
        assertEquals("https://plant.local/api/v1/", ServerAddress.normalize("HTTP://plant.local/"))
        assertEquals("https://plant.local:8443/api/v1/", ServerAddress.normalize("https://plant.local:8443/api/v1"))
    }

    @Test fun aSavedHttpAddressIsUpgradedInPlace() {
        assertEquals("https://localhost:9443/api/v1/", ServerAddress.upgradeSaved("http://localhost:9443/api/v1/"))
        assertEquals("https://192.168.1.20/api/v1/", ServerAddress.upgradeSaved("https://192.168.1.20/api/v1/"))
        // nothing saved stays nothing - not "https://"
        assertEquals("", ServerAddress.upgradeSaved(""))
        assertNull(ServerAddress.upgradeSaved(null))
    }
}
