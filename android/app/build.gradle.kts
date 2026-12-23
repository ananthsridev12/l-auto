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

        // The live server this native app talks to over OAuth 2.1+PKCE
        // and the /mcp JSON-RPC endpoint — the same auth/API surface
        // built for the Claude/ChatGPT connector, reused here instead of
        // a separate REST API. Override locally with
        // -PappBaseUrl=http://10.0.2.2:8099 to point an emulator build
        // at a local dev server instead of production.
        val appBaseUrl = (project.findProperty("appBaseUrl") as String?) ?: "https://postpilot.easi7.in"
        buildConfigField("String", "APP_BASE_URL", "\"$appBaseUrl\"")
        // Must exactly match includes/oauth_server.php's
        // OAUTH_NATIVE_APP_SCHEME allowlist entry and the intent-filter
        // in AndroidManifest.xml.
        buildConfigField("String", "OAUTH_REDIRECT_URI", "\"com.easi7.postpilot://oauth/callback\"")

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
        compose = true
    }
    composeOptions {
        // Paired per Google's official Compose-to-Kotlin compatibility
        // map for Kotlin 1.9.24 (the version pinned in the root
        // build.gradle.kts) — must be bumped together with Kotlin if
        // that version ever changes.
        kotlinCompilerExtensionVersion = "1.5.14"
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
    }

    packaging {
        resources {
            excludes += "/META-INF/{AL2.0,LGPL2.1}"
        }
    }
}

dependencies {
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.activity:activity-compose:1.9.3")
    implementation("androidx.lifecycle:lifecycle-runtime-ktx:2.8.7")
    implementation("androidx.lifecycle:lifecycle-viewmodel-compose:2.8.7")

    val composeBom = platform("androidx.compose:compose-bom:2024.11.00")
    implementation(composeBom)
    implementation("androidx.compose.ui:ui")
    implementation("androidx.compose.ui:ui-graphics")
    implementation("androidx.compose.ui:ui-tooling-preview")
    implementation("androidx.compose.material3:material3")
    // Icons.Filled.* (PostListScreen's FAB icon) — not pulled in
    // automatically by material3 itself.
    implementation("androidx.compose.material:material-icons-core")
    implementation("androidx.navigation:navigation-compose:2.8.4")

    // Chrome Custom Tabs — the OAuth login/consent step opens here
    // rather than an in-app WebView, per RFC 8252's recommendation for
    // native apps (the server never sees this app's code, and a
    // phished/fake login page is much harder to pull off in the user's
    // own real browser context, with its own saved passwords/autofill,
    // than inside a WebView this app fully controls).
    implementation("androidx.browser:browser:1.8.0")

    // The stored OAuth access token is the single credential that acts
    // as this user's login — encrypted at rest rather than a plain
    // SharedPreferences file.
    implementation("androidx.security:security-crypto:1.1.0-alpha06")

    implementation("com.squareup.okhttp3:okhttp:4.12.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.9.0")

    // Renders a picked image's content:// URI as a preview in Create
    // Post — a plain Compose Image() composable needs a decoded Bitmap
    // handed to it manually; Coil does that decode (and the lifecycle-
    // aware caching/recycling that goes with it) in one composable.
    implementation("io.coil-kt:coil-compose:2.7.0")

    debugImplementation("androidx.compose.ui:ui-tooling")
}
