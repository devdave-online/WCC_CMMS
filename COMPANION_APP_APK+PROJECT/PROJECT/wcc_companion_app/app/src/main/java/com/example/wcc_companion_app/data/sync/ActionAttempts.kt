package com.example.wcc_companion_app.data.sync

import java.util.UUID

/**
 * CA-45 (web X-09 step 11): one action id per thing the person does, kept until the server has answered it. A try
 * whose answer was lost (no network mid-way) and is made again reuses the id, so the server answers it with its
 * first answer instead of doing it twice; once answered, the next try is a new action.
 */
class ActionAttempts(private val newId: () -> String = { UUID.randomUUID().toString() }) {
    private val open = HashMap<String, String>()

    /** The id for [key]: the open one, or a new one. */
    @Synchronized
    fun idFor(key: String): String = open.getOrPut(key, newId)

    /** The server answered [key] (taken or refused): its next try is a new action. */
    @Synchronized
    fun done(key: String) {
        open.remove(key)
    }
}
