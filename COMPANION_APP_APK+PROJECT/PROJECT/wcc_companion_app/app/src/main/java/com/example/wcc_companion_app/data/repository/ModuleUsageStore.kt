package com.example.wcc_companion_app.data.repository

import android.content.Context
import com.example.wcc_companion_app.ui.theme.WccModule
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Time spent per module, per user, on THIS phone (DR-01 grill Q20 + Q33: all-time, per user;
 * floor phones are shared, so one person's habits never pick another's favourites).
 * Device-local and never sent anywhere; kept on sign-out like the theme.
 *
 * Also per user: the module they were in before (the fast switch's fallback, Q15) and whether
 * they have picked a module yet (first sign-in opens the switcher, Q39).
 */
@Singleton
class ModuleUsageStore @Inject constructor(
    @ApplicationContext context: Context,
) {
    private val prefs = context.getSharedPreferences("wcc_module_usage", Context.MODE_PRIVATE)

    private fun k(user: String, what: String) = "$what|${user.lowercase()}"

    fun timeMs(user: String): Map<WccModule, Long> =
        WccModule.entries.associateWith { prefs.getLong(k(user, "t:${it.code}"), 0L) }

    fun addTime(user: String, module: WccModule, ms: Long) {
        if (ms <= 0) return
        val key = k(user, "t:${module.code}")
        prefs.edit().putLong(key, prefs.getLong(key, 0L) + ms).apply()
    }

    fun previous(user: String): WccModule? =
        prefs.getString(k(user, "prev"), null)?.let { WccModule.fromCodeOrNull(it) }

    fun setPrevious(user: String, module: WccModule) {
        prefs.edit().putString(k(user, "prev"), module.code).apply()
    }

    fun hasChosen(user: String): Boolean = prefs.getBoolean(k(user, "chosen"), false)

    fun markChosen(user: String) {
        prefs.edit().putBoolean(k(user, "chosen"), true).apply()
    }
}
