package com.example.wcc_companion_app.data.locale

import android.content.Context
import com.example.wcc_companion_app.data.repository.AuthRepository
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Applies the in-app language ([AppLanguage]) and persists the choice.
 */
@Singleton
class LocaleController @Inject constructor(
    private val authRepository: AuthRepository,
    @ApplicationContext private val context: Context,
) {
    fun current(): AppLocale = AppLocale.fromTag(authRepository.getAppLocaleTag())

    /** CA-17: the language in force; texts built outside composition (view models) rebuild when it changes. */
    private val _locale = kotlinx.coroutines.flow.MutableStateFlow(current())
    val locale: kotlinx.coroutines.flow.StateFlow<AppLocale> = _locale

    fun applyStored() {
        apply(current(), persist = false)
    }

    fun setLocale(locale: AppLocale) {
        apply(locale, persist = true)
    }

    private fun apply(locale: AppLocale, persist: Boolean) {
        if (persist) authRepository.setAppLocaleTag(locale.tag)
        AppLanguage.apply(context, locale.tag)
        _locale.value = locale
    }
}
