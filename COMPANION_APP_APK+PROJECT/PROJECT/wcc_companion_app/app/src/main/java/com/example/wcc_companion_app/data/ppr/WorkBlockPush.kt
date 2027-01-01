package com.example.wcc_companion_app.data.ppr

import com.example.wcc_companion_app.data.remote.serverMessage
import com.example.wcc_companion_app.data.sync.OutboxRules
import com.google.gson.JsonObject
import retrofit2.Response

/**
 * CA-21: sends one queued WorkBlock action and judges the answer. The body was built on the phone when the operator
 * pressed Save ([WorkBlockSave]) or Close ([WorkBlockClose]) and goes as it is: PATCH /api/ppr/logs.php, one request,
 * one transaction on the server (WORKBLOCK_API.md 4.2 / 4.5).
 */
object WorkBlockPush {

    /**
     * @param myUserId the signed-in user's id as PPR writes it (users.user_id as text)
     * @param change the PATCH
     * @param fetch GET /api/ppr/v1/logs/{id} - asked only after a "closed" refusal, to learn by whom
     * @param adopt keeps the copy of the block an answer carries (the server's word replaces the phone's, 4.2.4)
     */
    suspend fun send(
        type: String,
        body: JsonObject,
        myUserId: String?,
        change: suspend (JsonObject) -> Response<JsonObject>,
        fetch: suspend (String) -> Response<JsonObject>,
        adopt: suspend (JsonObject) -> Unit,
    ): OutboxRules.Outcome {
        // R-01: a PATCH without an action used to CLOSE the block. A body that does not say what it is never leaves.
        val id = body.text("id")
        val action = body.text("action")
        val expected = if (type == WorkBlockOutcome.WB_CLOSE) "close" else "update"
        if (id == null || action != expected) {
            return OutboxRules.Outcome(OutboxRules.Verdict.REFUSED, "This saved entry is damaged - kept on the phone, not sent.")
        }

        val resp = change(body)
        val answer = resp.body()
        if (resp.isSuccessful && answer?.text("status") == "success") {
            val log = answer.obj("log")
            log?.let { adopt(it) }
            if (type == WorkBlockOutcome.WB_HOURS && log != null) {
                // R-02: an hour that matches no slot of the block is skipped without a word, and the answer is 200
                val dropped = droppedHours(body, log)
                if (dropped.isNotEmpty()) {
                    return OutboxRules.Outcome(OutboxRules.Verdict.REFUSED,
                        "Not taken by the server: ${dropped.joinToString()} - the block has no such hour any more.")
                }
            }
            return OutboxRules.Outcome(OutboxRules.Verdict.SENT, null)
        }

        val message = if (resp.isSuccessful) answer?.text("message") else resp.serverMessage()
        if (WorkBlockOutcome.isClosedRefusal(resp.code(), message)) {
            val now = fetch(id)
            val current = now.body()?.obj("log")
            if (!now.isSuccessful || current == null) {
                return WorkBlockOutcome.about(now.code(), now.serverMessage())
                    ?: OutboxRules.Outcome(OutboxRules.Verdict.RETRY, "The block was closed on the server; checking by whom - will try again.")
            }
            adopt(current)
            return WorkBlockOutcome.afterClosed(type, current, myUserId)
        }
        WorkBlockOutcome.about(resp.code(), message)?.let { return it }
        return OutboxRules.classify(type, resp.code(), bodySuccess = false, serverMessage = message)
    }

    /** The sent hours ("HH:mm–HH:mm") the answer's block does not hold. */
    fun droppedHours(body: JsonObject, log: JsonObject): List<String> {
        val held = log.getAsJsonArray("hours")?.mapNotNull { (it as? JsonObject)?.text("hourStart")?.let(WorkBlockSave::slotKey) }.orEmpty().toSet()
        return body.getAsJsonArray("hours")?.mapNotNull { it as? JsonObject }.orEmpty()
            .filter { h -> h.text("hourStart")?.let { WorkBlockSave.slotKey(it) !in held } ?: true }
            .map { h -> "${h.text("hourStart")?.drop(11)?.take(5)}–${h.text("hourEnd")?.drop(11)?.take(5)}" }
    }

    private fun JsonObject.obj(k: String): JsonObject? = get(k)?.takeIf { it.isJsonObject }?.asJsonObject
}
