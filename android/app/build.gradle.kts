plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "com.easi7.postpilot"
    compileSdk = 35

    defaultConfig {
        applicationId = "com.easi7.postpilot"
        // minSdk 26 (Android 8.0) rather than lower: lets the app icon
        // be a pure vector adaptive icon (res/mipmap-anydpi-v26) with no
        // raster PNG fallback needed for older API levels — by 2026 the
        // API 24/25 install base is negligible, so this isn't a real
        // compatibility tradeoff.
        minSdk = 26
        targetSdk = 35
        // Overridable from CI (-PversionName=/-PversionCode=) so a
        // tagged release's APK version matches the git tag instead of
        // always being 1/"1.0.0" — see .github/workflows/android-release.yml.
        versionCode = (project.findProperty("versionCode") as String?)?.toIntOrNull() ?: 1
        versionName = (project.findProperty("versionName") as String?) ?: "1.0.0"

        // The live app this is a thin native wrapper around. Override
        // locally with -PappBaseUrl=http://10.0.2.2:8099 to point an
        // emulator build at a local dev server instead of production.
        val appBaseUrl = (project.findProperty("appBaseUrl") as String?) ?: "https://postpilot.easi7.in"
        buildConfigField("String", "APP_BASE_URL", "\"$appBaseUrl\"")

        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
    }

    // Populated from GitHub Secrets via env vars in CI (never committed
    // — see android/README.md for the exact secret names and how to
    // generate the keystore). storeFile only gets set when a real,
    // non-empty keystore file is actually present, so a build run
    // before those secrets exist yet still configures and compiles —
    // buildTypes.release below just leaves it unsigned in that case,
    // rather than failing the whole build.
    signingConfigs {
        create("release") {
            val keystorePath = System.getenv("ANDROID_KEYSTORE_PATH")
            if (!keystorePath.isNullOrBlank() && file(keystorePath).let { it.exists() && it.length() > 0 }) {
                storeFile = file(keystorePath)
                storePassword = System.getenv("ANDROID_KEYSTORE_PASSWORD")
                keyAlias = System.getenv("ANDROID_KEY_ALIAS")
                keyPassword = System.getenv("ANDROID_KEY_PASSWORD")
            }
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            val releaseSigning = signingConfigs.getByName("release")
            if (releaseSigning.storeFile != null) {
                signingConfig = releaseSigning
            }
        }
        debug {
            applicationIdSuffix = ".debug"
            versionNameSuffix = "-debug"
        }
    }

    buildFeatures {
        buildConfig = true
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
    }
}

dependencies {
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.appcompat:appcompat:1.7.0")
    implementation("androidx.activity:activity-ktx:1.9.3")
    implementation("androidx.swiperefreshlayout:swiperefreshlayout:1.1.0")
    implementation("com.google.android.material:material:1.12.0")
}
