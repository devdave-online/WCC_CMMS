package com.example.wcc_companion_app.ui.modules

import android.content.Context
import androidx.annotation.StringRes

/**
 * CA-17: the PPR / PPCL / PCM card texts come from string resources (values-xx/strings.xml, made by
 * tools/gen_locale_strings.py) in the language the user picked in the app.
 *
 * One app-wide accessor instead of a Context in every builder: ModuleRailItems, ModuleShift and
 * PpclRecordDetail are plain Kotlin (unit-tested without Android) and are called from view models and
 * composables alike. The app installs [ContextResolver] at start; unit tests install an English resolver.
 *
 * The language is read on every call (the one picked in the app), so a card built after a language
 * change is in the new language. Cards a view model built before the change are rebuilt by it
 * (ModuleViewModel listens to LocaleController).
 */
object ModuleText {

    fun interface Resolver {
        fun get(@StringRes id: Int, args: Array<out Any>): String
    }

    @Volatile private var resolver: Resolver? = null

    fun install(r: Resolver) { resolver = r }

    /**
     * CA-49: data shown on its own (a date and time, a code) keeps its own order inside a right-to-left line;
     * the isolate marks are invisible.
     */
    fun data(text: String): String = "\u2068$text\u2069"

    /** The text for [id] in the current app language, formatted with [args]. */
    fun s(@StringRes id: Int, vararg args: Any): String =
        (resolver ?: error("ModuleText not installed - WccApplication.onCreate installs it")).get(id, args)

    /**
     * Resolves through the application context, localized to the language picked in the app ([tag], read on
     * every call). Not AppCompat's per-app list: without an AppCompat activity it is always empty (AppLanguage).
     */
    class ContextResolver(private val app: Context, private val tag: () -> String) : Resolver {
        @Volatile private var cached: Pair<String, Context>? = null

        private fun localized(): Context {
            val t = tag()
            cached?.let { (ct, c) -> if (ct == t) return c }
            val c = if (t.isBlank()) app else com.example.wcc_companion_app.data.locale.AppLanguage.localized(app, t)
            cached = t to c
            return c
        }

        override fun get(id: Int, args: Array<out Any>): String {
            val c = localized()
            if (args.isEmpty()) return c.getString(id)
            // CA-49: in a right-to-left sentence the data keeps its own order ("3-Axis ..." must not turn around)
            val rtl = c.resources.configuration.layoutDirection == android.view.View.LAYOUT_DIRECTION_RTL
            return if (rtl) c.getString(id, *Array(args.size) { i -> (args[i] as? String)?.let(::data) ?: args[i] })
            else c.getString(id, *args)
        }
    }
}
