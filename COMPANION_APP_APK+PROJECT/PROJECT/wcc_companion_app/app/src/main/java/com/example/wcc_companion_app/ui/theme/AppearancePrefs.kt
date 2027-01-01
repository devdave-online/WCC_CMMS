package com.example.wcc_companion_app.ui.theme

import android.content.Context
import androidx.annotation.StringRes
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/**
 * CA-27, David 2026-10-21: "make this an option inside the my profile area, let users choose" - three type
 * styles, Inter the default for a new install. Stored per phone in the app's prefs file under its own key.
 * CA-17: [code] is what is stored; [title] and [subtitle] are read in the app language.
 */
enum class TypeStyle(val code: String, @StringRes val titleRes: Int, @StringRes val subtitleRes: Int) {
    INTER("inter", R.string.ui_type_inter, R.string.ui_type_inter_sub),
    ROBOTO("roboto", R.string.ui_type_roboto, R.string.ui_type_roboto_sub),
    ROBOTO_BLACK("roboto_black", R.string.ui_type_roboto_black, R.string.ui_type_roboto_black_sub);

    val title: String get() = ModuleText.s(titleRes)
    val subtitle: String get() = ModuleText.s(subtitleRes)

    companion object {
        val DEFAULT = INTER
        fun fromCode(code: String?): TypeStyle = entries.firstOrNull { it.code == code } ?: DEFAULT
    }
}

object AppearancePrefs {
    private const val FILE = "wcc_prefs"
    private const val KEY_TYPE = "type_style"

    @Volatile private var typeState: MutableStateFlow<TypeStyle>? = null

    fun typeStyle(context: Context): StateFlow<TypeStyle> {
        typeState?.let { return it.asStateFlow() }
        synchronized(this) {
            val existing = typeState
            if (existing != null) return existing.asStateFlow()
            val prefs = context.applicationContext.getSharedPreferences(FILE, Context.MODE_PRIVATE)
            val s = MutableStateFlow(TypeStyle.fromCode(prefs.getString(KEY_TYPE, null)))
            typeState = s
            return s.asStateFlow()
        }
    }

    fun setTypeStyle(context: Context, style: TypeStyle) {
        context.applicationContext.getSharedPreferences(FILE, Context.MODE_PRIVATE)
            .edit().putString(KEY_TYPE, style.code).apply()
        typeStyle(context)
        typeState?.value = style
    }
}
