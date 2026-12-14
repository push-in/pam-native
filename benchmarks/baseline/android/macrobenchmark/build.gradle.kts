// Runs the PAM Native macrobenchmark (android/macrobenchmark) against the
// platform-native :contract app: one scenario source for both sides.
plugins {
    id("com.android.test")
}

val pamMacrobenchmark = rootDir.resolve("../../../android/macrobenchmark")

android {
    namespace = "dev.pam.nativeapp.benchmark"
    compileSdk = 36
    targetProjectPath = ":contract"
    experimentalProperties["android.experimental.self-instrumenting"] = true

    defaultConfig {
        minSdk = 26
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        buildConfigField("String", "TARGET_PACKAGE", "\"dev.pam.bench.contract\"")
    }

    buildTypes {
        create("benchmark") {
            isDebuggable = false
            isMinifyEnabled = true
            signingConfig = signingConfigs.getByName("debug")
            matchingFallbacks += listOf("benchmark", "release")
            testProguardFiles(pamMacrobenchmark.resolve("proguard-rules.pro"))
        }
    }

    // The shared sources are Kotlin: AGP's built-in Kotlin compiles the
    // kotlin source directories, and a java.srcDir alone leaves
    // compileBenchmarkKotlin with NO-SOURCE and an APK without tests.
    sourceSets.getByName("main").kotlin.srcDir(pamMacrobenchmark.resolve("src/main/java"))

    buildFeatures {
        buildConfig = true
    }
}

dependencies {
    // Same versions as android/macrobenchmark/build.gradle.kts.
    implementation("androidx.benchmark:benchmark-macro-junit4:1.4.1")
    implementation("androidx.test.ext:junit:1.3.0")
    implementation("androidx.test.uiautomator:uiautomator:2.4.0")
}

androidComponents {
    beforeVariants(selector().all()) { variant ->
        variant.enable = variant.buildType == "benchmark"
    }
}
