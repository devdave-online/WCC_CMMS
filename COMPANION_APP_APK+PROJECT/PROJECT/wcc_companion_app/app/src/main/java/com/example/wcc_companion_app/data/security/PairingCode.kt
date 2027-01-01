package com.example.wcc_companion_app.data.security

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.google.gson.JsonParser

/**
 * CA-12: the pairing code the web shows once under My Profile -> Companion app (docs/COMPANION_APP_CHANGES.md 6):
 * a QR, and the same code as text, encoding
 *   {"wcc": "pair", "v": 1, "url": "https://<server>", "token": "WCD-<device_id>-<48 hex>"}
 * The phone keeps only the token (sealed) and the server address; no password (David, X-12).
 */
object PairingCode {

    data class Pairing(val serverUrl: String, val token: String)

    sealed interface Parsed {
        data class Ok(val pairing: Pairing) : Parsed
        data class Bad(val reason: String) : Parsed
    }

    /** The server's own check, inc/devices.php:19 (WCC_DEVICE_TOKEN_RE). */
    private val TOKEN = Regex("^WCD-(\\d{1,10})-([0-9a-f]{48})$")

    fun isToken(s: String): Boolean = TOKEN.matches(s.trim())

    /**
     * The scanned or pasted text. A bare token is accepted too (a person copying only the code); it then
     * pairs with the server address already set in the app ([knownServerUrl]).
     */
    fun parse(raw: String, knownServerUrl: String? = null): Parsed {
        val text = raw.trim()
        if (text.isEmpty()) return Parsed.Bad(ModuleText.s(R.string.ui_pair_nothing_scanned))
        if (isToken(text)) {
            val url = knownServerUrl?.trim()?.takeIf { it.startsWith("https://") }
                ?: return Parsed.Bad(ModuleText.s(R.string.ui_pair_set_server))
            return Parsed.Ok(Pairing(url, text))
        }
        val obj = runCatching { JsonParser.parseString(text).asJsonObject }.getOrNull()
            ?: return Parsed.Bad(ModuleText.s(R.string.ui_pair_not_wcc))
        fun str(k: String) = obj.get(k)?.takeIf { it.isJsonPrimitive }?.asString?.trim()
        if (str("wcc") != "pair") return Parsed.Bad(ModuleText.s(R.string.ui_pair_not_wcc))
        if (obj.get("v")?.takeIf { it.isJsonPrimitive }?.asString != "1")
            return Parsed.Bad(ModuleText.s(R.string.ui_pair_newer))
        val url = str("url")?.trimEnd('/')
        if (url == null || !url.startsWith("https://") || url.length <= "https://".length)
            return Parsed.Bad(ModuleText.s(R.string.ui_pair_no_https))
        val token = str("token")
        if (token == null || !isToken(token)) return Parsed.Bad(ModuleText.s(R.string.ui_pair_damaged))
        return Parsed.Ok(Pairing(url, token))
    }
}
