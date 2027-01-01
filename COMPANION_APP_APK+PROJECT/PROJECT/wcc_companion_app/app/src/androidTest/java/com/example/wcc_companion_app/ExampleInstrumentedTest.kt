package com.example.wcc_companion_app

import androidx.test.platform.app.InstrumentationRegistry
import androidx.test.ext.junit.runners.AndroidJUnit4

import org.junit.Test
import org.junit.runner.RunWith

import org.junit.Assert.*

/**
 * Instrumented test, which will execute on an Android device.
 *
 * See [testing documentation](http://d.android.com/tools/testing).
 */
@RunWith(AndroidJUnit4::class)
class ExampleInstrumentedTest {
    @Test
    fun useAppContext() {
        // Context of the app under test. The application id has been com.wcc.companion since Open Beta
        // 1.0.0 (the Kotlin namespace stayed com.example.wcc_companion_app) - CA-13: this asserted the
        // namespace and failed on every connected run.
        val appContext = InstrumentationRegistry.getInstrumentation().targetContext
        assertEquals("com.wcc.companion", appContext.packageName)
    }
}