package com.example.wcc_companion_app.data.locale

import android.app.LocaleManager
import android.content.Context
import android.content.res.Configuration
import android.os.Build
import android.os.LocaleList

/**
 * CA-17: puts the app in the language picked in the app.
 *
 * AppCompatDelegate.setApplicationLocales could not: on Android 13+ it reaches the system only through an
 * AppCompat activity, and MainActivity is a FragmentActivity, so the call did nothing. Found 21 Oct: the
 * app's pref said "de", the system's per-app language list was empty, every screen was English.
 *
 * - The activity's base context always carries the language ([wrap]), so the first screen is right from the start.
 * - Android 13+ also gets it as the system's per-app language ([LocaleManager]), and restarts the activity in it
 *   when the picker changes it; on 12 and older the app recreates the activity itself ([activityRecreates]).
 */
object AppLanguage {

    /** Hands [tag] to the system on Android 13+ (no-op when it already has it, so a start never restarts). */
    fun apply(context: Context, tag: String) {
        if (Build.VERSION.SDK_INT < 33) return
        val lm = context.getSystemService(LocaleManager::class.java) ?: return
        val want = LocaleList.forLanguageTags(tag)
        if (lm.applicationLocales.toLanguageTags() != want.toLanguageTags()) lm.applicationLocales = want
    }

    /** Whether a language change must recreate the activity itself (Android 12 and older). */
    val activityRecreates: Boolean get() = Build.VERSION.SDK_INT < 33

    /**
     * The activity's base context, in [tag] on every Android version. On 13+ the system's per-app language alone is
     * not enough: set from Application.onCreate it reaches the process after the first activity was already made in
     * the old language (seen 22 Oct: module texts Arabic, every screen text still German until a restart).
     */
    fun wrap(base: Context, tag: String): Context = localized(base, tag)

    /** [context] with its resources in [tag] - for texts built outside an activity (module cards, CA-17). */
    fun localized(context: Context, tag: String): Context = context.createConfigurationContext(overrideFor(tag))

    /**
     * The override: the language and nothing else. 22 Oct (found by the visual-upgrade session): a copy of the whole
     * configuration also pinned the attach-time density and screen size in the activity's context - the activity
     * handles density / size changes itself (CA-23 / CA-28), so after a live switch to the tablet size Compose drew the
     * new pixels with the old density and the rails sat ~80 dp off centre. Fields left undefined follow the device.
     */
    fun overrideFor(tag: String): Configuration = Configuration().apply {   // a new Configuration is all-undefined
        setLocales(LocaleList.forLanguageTags(tag))
    }
}
