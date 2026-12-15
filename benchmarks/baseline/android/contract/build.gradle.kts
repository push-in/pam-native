// Platform-native side of benchmarks/mobile/contract.json: the PAM Native
// showcase screens the macrobenchmark drives, written with Kotlin + Jetpack
// Compose (Material 3) and shrunk with R8 like the PAM benchmark build.
plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.plugin.compose")
}

// benchmarks/mount-scenarios/generate-photos.py writes the 32 photos of the
// listWithImages scenario to build/contract-photos/photos
// (scripts/ci-native-baseline-benchmark.sh build).
val contractPhotos = layout.buildDirectory.dir("contract-photos").get().asFile

android {
    namespace = "dev.pam.bench.contract"
    compileSdk = 36
    defaultConfig {
        applicationId = "dev.pam.bench.contract"
        minSdk = 26
        targetSdk = 36
        versionCode = 1
        versionName = "0.1.0"
    }
    buildTypes {
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"))
            signingConfig = signingConfigs.getByName("debug")
        }
        // The variant the :macrobenchmark module installs, as in the PAM host.
        create("benchmark") {
            initWith(getByName("release"))
            matchingFallbacks += listOf("release")
            isDebuggable = false
        }
    }
    sourceSets.getByName("main").assets.directories.add(contractPhotos.path)
    buildFeatures { compose = true }
}

dependencies {
    implementation(platform("androidx.compose:compose-bom:2025.12.00"))
    implementation("androidx.activity:activity-compose:1.12.1")
    implementation("androidx.compose.material3:material3")
    implementation("androidx.profileinstaller:profileinstaller:1.4.1")
    // Coil 3.3.0 is the newest release built with Kotlin 2.2 (3.4.0+ needs a
    // newer compiler than the Compose plugin above); see benchmarks/baseline/README.md.
    implementation("io.coil-kt.coil3:coil-compose:3.3.0")
}
