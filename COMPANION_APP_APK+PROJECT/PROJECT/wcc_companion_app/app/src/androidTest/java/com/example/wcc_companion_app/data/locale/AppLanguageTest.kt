package com.example.wcc_companion_app.data.locale

import android.app.LocaleManager
import android.os.Build
import android.os.LocaleList
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.example.wcc_companion_app.R
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assume.assumeTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * CA-17: the language picked in the app reaches Android. Until 21 Oct it did not: the picker went through
 * AppCompat, which on Android 13+ needs an AppCompat activity (MainActivity is not one), so the system's
 * per-app list stayed empty and every screen stayed English.
 */
@RunWith(AndroidJUnit4::class)
class AppLanguageTest {

    private val context = InstrumentationRegistry.getInstrumentation().targetContext

    @Test fun thePickedLanguageReachesTheSystem() {
        assumeTrue("per-app languages are an Android 13+ system feature", Build.VERSION.SDK_INT >= 33)
        val lm = context.getSystemService(LocaleManager::class.java)
        val before = lm.applicationLocales
        try {
            AppLanguage.apply(context, "de")
            assertEquals("de", lm.applicationLocales.toLanguageTags())
            AppLanguage.apply(context, "pt-BR")
            assertEquals("pt-BR", lm.applicationLocales.toLanguageTags())
        } finally {
            lm.applicationLocales = before ?: LocaleList.getEmptyLocaleList()
        }
    }

    /** 22 Oct: with the system list still on the old language, the first screen came up in it (German texts in an Arabic app). */
    @Test fun theScreenContextCarriesThePickedLanguageWhateverTheSystemSays() {
        val lm = if (Build.VERSION.SDK_INT >= 33) context.getSystemService(LocaleManager::class.java) else null
        val before = lm?.applicationLocales
        try {
            lm?.applicationLocales = LocaleList.forLanguageTags("de")
            val screen = AppLanguage.wrap(context, "ar")
            assertEquals("ar", screen.resources.configuration.locales[0].language)
            assertNotEquals("the Arabic pack answers", "By line", screen.getString(R.string.mod_ppcl_by_line_title))
        } finally {
            if (lm != null) lm.applicationLocales = before ?: LocaleList.getEmptyLocaleList()
        }
    }

    /**
     * 22 Oct: the language override copied the whole configuration, so the activity's context kept the density and
     * screen size of the moment it was made - a live switch to the tablet size drew off centre. Only the language may
     * be overridden; everything else must stay "undefined" so it follows the device.
     */
    @Test fun theLanguageOverrideCarriesTheLanguageAndNothingElse() {
        val o = AppLanguage.overrideFor("de")
        assertEquals("de", o.locales[0].language)
        assertEquals(android.content.res.Configuration.DENSITY_DPI_UNDEFINED, o.densityDpi)
        assertEquals(android.content.res.Configuration.SCREEN_WIDTH_DP_UNDEFINED, o.screenWidthDp)
        assertEquals(android.content.res.Configuration.SCREEN_HEIGHT_DP_UNDEFINED, o.screenHeightDp)
        assertEquals(android.content.res.Configuration.ORIENTATION_UNDEFINED, o.orientation)
        assertEquals(android.content.res.Configuration.UI_MODE_TYPE_UNDEFINED, o.uiMode)
        assertEquals("the person's font size is not pinned", 0f, o.fontScale, 0f)
        // and the wrapped context still has the device's own density and size
        val screen = AppLanguage.wrap(context, "de")
        assertEquals(context.resources.configuration.densityDpi, screen.resources.configuration.densityDpi)
        assertEquals(context.resources.configuration.screenWidthDp, screen.resources.configuration.screenWidthDp)
    }

    @Test fun moduleTextsResolveInThePickedLanguage() {
        val en = AppLanguage.localized(context, "en").getString(R.string.mod_ppcl_by_line_title)
        val de = AppLanguage.localized(context, "de").getString(R.string.mod_ppcl_by_line_title)
        assertEquals("By line", en)
        assertNotEquals("the German pack answers, not the English default", en, de)
    }
}
