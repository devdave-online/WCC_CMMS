package com.example.wcc_companion_app.data.sync

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Test

/** CA-45: a try whose answer was lost keeps its action id; an answered one starts a new action. */
class ActionAttemptsTest {

    private var n = 0
    private val attempts = ActionAttempts { "id-${++n}" }

    @Test fun aRetryAfterALostAnswerReusesTheIdAndAnAnsweredOneDoesNot() {
        val first = attempts.idFor("start:L1")
        assertEquals("no answer yet: the same action", first, attempts.idFor("start:L1"))
        assertNotEquals("another action has its own id", first, attempts.idFor("overtime:log_1"))
        attempts.done("start:L1")
        assertNotEquals("answered: the next start is a new action", first, attempts.idFor("start:L1"))
        assertEquals("the other action is still open", "id-2", attempts.idFor("overtime:log_1"))
    }
}
