// Top-level build file where you can add configuration options common to all sub-projects/modules.
plugins {
    id("com.android.application") version "9.4.1" apply false
    id("org.jetbrains.kotlin.android") version "2.1.10" apply false
    id("com.google.dagger.hilt.android") version "2.60.1" apply false
    // (KSP was declared here but never applied - Hilt and Room run on kapt; removed in CA-13. A move to
    // KSP would speed up builds only, not the app.)
    id("org.jetbrains.kotlin.plugin.compose") version "2.1.10" apply false
}