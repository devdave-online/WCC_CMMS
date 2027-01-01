plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("com.google.dagger.hilt.android")
    id("kotlin-kapt")
    alias(libs.plugins.kotlin.compose)
}

android {
    namespace = "com.example.wcc_companion_app"
    compileSdk = 37

    defaultConfig {
        // Public id for Open Beta 1.0.0 (namespace stays for code packages).
        applicationId = "com.wcc.companion"
        minSdk = 24
        targetSdk = 34
        // OB1.5.0 (CA-13, David 2026-10-21): the app shares the web app's release number from here on.
        versionCode = 10500
        versionName = "1.5.0"

        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        vectorDrawables {
            useSupportLibrary = true
        }
        buildConfigField("String", "CHANNEL", "\"OPEN_BETA\"")
        buildConfigField("String", "DISPLAY_VERSION", "\"OB1.5.0\"")
    }

    buildTypes {
        debug {
            isDebuggable = true
            // Keep same applicationId as release for device continuity during OB1.0.0.
        }
        release {
            // CA-28: R8 on - Compose is several times faster shrunk and optimised (its own rules strip
            // the debug-only source information). proguard-rules.pro keeps the Gson DTOs intact.
            isMinifyEnabled = true
            isShrinkResources = true
            isDebuggable = false
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro"
            )
        }
        // CA-28: release code paths for performance measurement on the emulator / a phone. Signed with
        // the local debug key so it installs over the debug build (same id, data kept); not debuggable,
        // so frame and start-up numbers are not inflated by the debugger the way debug builds are.
        create("benchmark") {
            initWith(getByName("release"))
            signingConfig = signingConfigs.getByName("debug")
            matchingFallbacks += listOf("release")
            isDebuggable = false
        }
        // CA-28: only for capturing the baseline profile (tools/emulator/capture_baseline_profile.sh):
        // like benchmark but NOT shrunk, so the profile ART records carries the real class / method
        // names that src/main/baseline-prof.txt needs (R8 then rewrites it for release itself).
        create("profiling") {
            initWith(getByName("benchmark"))
            isMinifyEnabled = false
            isShrinkResources = false
        }
    }
    compileOptions {
        // java.time (LocalDate / DateTimeFormatter / Instant) on minSdk 23–25 emulators
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_11
        targetCompatibility = JavaVersion.VERSION_11
    }
    kotlinOptions {
        jvmTarget = "11"
    }
    buildFeatures {
        compose = true
        buildConfig = true
    }
    packaging {
        resources {
            excludes += "/META-INF/{AL2.0,LGPL2.1}"
        }
    }
    // CA-04: the exported Room schemas (app/schemas) feed the database-upgrade test
    sourceSets {
        getByName("androidTest").assets.srcDir("$projectDir/schemas")
    }
}

// CA-04: export each database version's schema so every upgrade can be tested (no more wipe-on-upgrade)
kapt {
    arguments {
        arg("room.schemaLocation", "$projectDir/schemas")
    }
}

dependencies {
    // Backport java.time for API < 26 (Medium_Phone AVD is API 25)
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.0.4")

    implementation(libs.androidx.core.ktx)
    implementation(libs.androidx.appcompat)
    implementation(libs.androidx.lifecycle.runtime.ktx)
    implementation(libs.androidx.activity.compose)
    implementation(platform(libs.androidx.compose.bom))
    implementation(libs.androidx.compose.ui)
    implementation(libs.androidx.compose.ui.graphics)
    implementation(libs.androidx.compose.ui.tooling.preview)
    implementation(libs.androidx.compose.material3)
    implementation(libs.androidx.compose.material.icons.extended)
    implementation(libs.androidx.navigation.compose)
    implementation(libs.androidx.lifecycle.viewmodel.compose)

    // Networking
    implementation(libs.retrofit)
    implementation(libs.retrofit.gson)
    implementation(libs.okhttp)
    implementation(libs.okhttp.logging)

    // Camera + barcode scanning (equipment asset-tag lookup)
    implementation(libs.androidx.camera.core)
    implementation(libs.androidx.camera.camera2)
    implementation(libs.androidx.camera.lifecycle)
    implementation(libs.androidx.camera.view)
    implementation(libs.mlkit.barcode.scanning)

    // Hilt
    implementation(libs.hilt.android)
    kapt(libs.hilt.compiler)
    implementation(libs.hilt.navigation.compose)

    // Offline: Room + WorkManager
    implementation(libs.androidx.room.runtime)
    implementation(libs.androidx.room.ktx)
    kapt(libs.androidx.room.compiler)
    implementation(libs.androidx.work.runtime.ktx)
    implementation(libs.androidx.hilt.work)
    kapt(libs.androidx.hilt.compiler)
    
    // Fix for Kotlin 2.1.0 metadata
    kapt("org.jetbrains.kotlin:kotlin-metadata-jvm:2.1.10")


    // Device-local app lock (fingerprint / face / device credential) — no server sync.
    implementation(libs.androidx.biometric)

    testImplementation(libs.junit)
    androidTestImplementation(libs.androidx.junit)
    androidTestImplementation(libs.androidx.espresso.core)
    androidTestImplementation(platform(libs.androidx.compose.bom))
    androidTestImplementation(libs.androidx.compose.ui.test.junit4)
    debugImplementation(libs.androidx.compose.ui.tooling)
    debugImplementation(libs.androidx.compose.ui.test.manifest)
}

// CA-17: unit tests read res/values*/strings.xml and tools/locale directly (EnglishModuleText, ModuleTranslationsTest).
// Gradle did not know, so a text-only change left the test task "up to date" and its old green result stood.
tasks.withType<Test>().configureEach {
    inputs.dir("src/main/res").withPropertyName("stringsRes").withPathSensitivity(PathSensitivity.RELATIVE)
    inputs.dir("../tools/locale").withPropertyName("localeSources").withPathSensitivity(PathSensitivity.RELATIVE)
}

// Allow references to generated code
