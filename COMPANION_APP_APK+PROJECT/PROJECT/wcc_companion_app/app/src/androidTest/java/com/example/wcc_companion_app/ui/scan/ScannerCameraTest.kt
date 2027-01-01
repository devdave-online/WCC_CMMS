package com.example.wcc_companion_app.ui.scan

import android.Manifest
import android.content.Context
import android.hardware.camera2.CameraCharacteristics
import android.hardware.camera2.CameraManager
import android.os.Handler
import android.os.Looper
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import org.junit.After
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import java.util.Collections

/**
 * CA-08: the scanner's camera was bound to the activity, so it kept running after Close until the app left
 * the screen. Closing the scanner must free the back camera while the app stays open.
 */
@RunWith(AndroidJUnit4::class)
class ScannerCameraTest {

    @get:Rule val compose = createComposeRule()

    private lateinit var cameras: CameraManager
    private lateinit var back: String
    private val inUse = Collections.synchronizedSet(mutableSetOf<String>())
    private val watch = object : CameraManager.AvailabilityCallback() {
        override fun onCameraUnavailable(cameraId: String) { inUse += cameraId }
        override fun onCameraAvailable(cameraId: String) { inUse -= cameraId }
    }

    @Before fun setUp() {
        val ins = InstrumentationRegistry.getInstrumentation()
        ins.uiAutomation.grantRuntimePermission(ins.targetContext.packageName, Manifest.permission.CAMERA)
        cameras = ins.targetContext.getSystemService(Context.CAMERA_SERVICE) as CameraManager
        back = cameras.cameraIdList.first {
            cameras.getCameraCharacteristics(it).get(CameraCharacteristics.LENS_FACING) == CameraCharacteristics.LENS_FACING_BACK
        }
        cameras.registerAvailabilityCallback(watch, Handler(Looper.getMainLooper()))
    }

    @After fun tearDown() = cameras.unregisterAvailabilityCallback(watch)

    @Test fun closingTheScannerFreesTheCamera() {
        var scanning by mutableStateOf(true)
        compose.setContent { if (scanning) ScannerScreen(onCodeScanned = {}, onClose = { scanning = false }) }
        compose.waitUntil(15_000) { back in inUse }

        compose.runOnIdle { scanning = false }
        compose.waitUntil(10_000) { back !in inUse }
    }
}
