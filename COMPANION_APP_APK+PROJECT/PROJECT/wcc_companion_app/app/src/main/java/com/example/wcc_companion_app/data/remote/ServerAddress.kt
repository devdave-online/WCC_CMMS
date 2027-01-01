package com.example.wcc_companion_app.data.remote

/**
 * The plant server's address, HTTPS only (companion CA-06, approved by David 2026-10-20).
 *
 * Until CA-06 a bare address became http:// and the login screen showed the saved address with
 * its scheme cut off - so every re-login quietly turned a saved https:// into http://. The
 * password then went out in clear, and on this server's HTTPS port the sign-in failed with
 * HTTP 400. Pure, so it is unit-tested.
 */
object ServerAddress {

    /** What the person typed (host, host:port, with or without a scheme or /api/v1) -> https://.../api/v1/ */
    fun normalize(input: String): String {
        var url = toHttps(input.trim())
        if (!url.contains("/api/v1")) {
            url = if (url.endsWith("/")) "${url}api/v1/" else "$url/api/v1/"
        }
        if (!url.endsWith("/")) url = "$url/"
        return url
    }

    /** A saved address from before CA-06: same host and port, https. Blank stays blank. */
    fun upgradeSaved(saved: String?): String? {
        val s = saved?.trim() ?: return saved
        if (s.isEmpty()) return saved
        return toHttps(s)
    }

    private fun toHttps(s: String): String = when {
        s.startsWith("https://", ignoreCase = true) -> "https://" + s.substring(8)
        s.startsWith("http://", ignoreCase = true) -> "https://" + s.substring(7)
        else -> "https://$s"
    }
}
