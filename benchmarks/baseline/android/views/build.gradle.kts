// Pure native baseline: Kotlin + framework Views, no AndroidX.
plugins {
    id("com.android.application")
}
android {
    namespace = "dev.pam.bench.views"
    compileSdk = 36
    defaultConfig {
        minSdk = 26
        targetSdk = 36
        versionCode = 1
        versionName = "0.1.0"
        ndk { abiFilters += "arm64-v8a" }
    }
    buildTypes {
        release {
            // Same shrinking as the PAM Native host release/benchmark build.
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"))
            signingConfig = signingConfigs.getByName("debug")
        }
    }
}
