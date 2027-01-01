package com.example.wcc_companion_app.data.remote

import retrofit2.Response

/**
 * The human-readable `message` of a WCC error payload, e.g. the 422
 * `{"status":"error","message":"The job cannot start before the ticket was reported …"}`,
 * or null when the body is empty, not JSON, or carries no message.
 *
 * Deliberately a regex, not Gson: error bodies are sometimes an HTML error page or a
 * truncated JSON fragment, and a parse failure must yield null, never throw.
 */
internal fun parseServerMessage(raw: String?): String? {
    if (raw.isNullOrBlank()) return null
    val value = MESSAGE_RE.find(raw)?.groupValues?.get(1) ?: return null
    return unescapeJson(value).replace(WHITESPACE_RUN, " ").trim().ifBlank { null }
}

/**
 * Retrofit puts a non-2xx payload in errorBody(), NOT body(), so reading `body()?.message`
 * on a real 4xx/5xx is always null and the user only ever saw "… failed (HTTP N)".
 * errorBody() can be read once; call this at most once per response.
 */
internal fun Response<*>.serverMessage(): String? = serverAnswer().message

/**
 * CA-41 / web X-09: a refusal's machine-readable `reason` ("in_progress", "other_account", "bad_action_id", ...) -
 * the app decides on it, never on the message text, which may change. null when there is none.
 */
internal fun parseServerReason(raw: String?): String? {
    if (raw.isNullOrBlank()) return null
    return REASON_RE.find(raw)?.groupValues?.get(1)?.trim()?.ifBlank { null }
}

/** A non-2xx answer's message and reason, read from errorBody() - which can be read only once. */
internal data class ServerAnswer(val message: String?, val reason: String?)

internal fun Response<*>.serverAnswer(): ServerAnswer = try {
    val raw = errorBody()?.string()
    ServerAnswer(parseServerMessage(raw), parseServerReason(raw))
} catch (_: Exception) {
    ServerAnswer(null, null)
}

private val REASON_RE = Regex("\"reason\"\\s*:\\s*\"([a-z_]{1,64})\"")
private val MESSAGE_RE = Regex("\"message\"\\s*:\\s*\"((?:[^\"\\\\]|\\\\.)*)\"")
private val WHITESPACE_RUN = Regex("\\s+")

/**
 * Undo JSON string escapes: quote, backslash, slash, newline/tab (to a space) and the
 * four-hex-digit unicode form (PHP's json_encode escapes every non-ASCII character and "/").
 * Not spelled out literally here: kapt copies KDoc into Java stubs, and javac rejects a
 * backslash-u sequence even inside a comment.
 */
private fun unescapeJson(s: String): String {
    val sb = StringBuilder(s.length)
    var i = 0
    while (i < s.length) {
        val c = s[i]
        if (c != '\\' || i + 1 >= s.length) { sb.append(c); i++; continue }
        when (val n = s[i + 1]) {
            'n', 'r', 't' -> { sb.append(' '); i += 2 }
            'u' -> {
                val code = s.substring(i + 2, minOf(i + 6, s.length)).takeIf { it.length == 4 }?.toIntOrNull(16)
                if (code != null) { sb.append(code.toChar()); i += 6 }
                else { sb.append(n); i += 2 }
            }
            else -> { sb.append(n); i += 2 }   // \" \\ \/ and anything unexpected
        }
    }
    return sb.toString()
}
