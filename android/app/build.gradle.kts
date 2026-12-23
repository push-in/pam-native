import java.util.Properties
import org.gradle.api.DefaultTask
import org.gradle.api.file.RegularFileProperty
import org.gradle.api.tasks.InputFile
import org.gradle.api.tasks.OutputFile
import org.gradle.api.tasks.TaskAction

plugins {
    id("com.android.application")
}

abstract class SyncGoogleServicesTask : DefaultTask() {
    @get:InputFile
    abstract val sourceFile: RegularFileProperty

    @get:OutputFile
    abstract val targetFile: RegularFileProperty

    @TaskAction
    fun sync() {
        sourceFile.get().asFile.copyTo(targetFile.get().asFile, overwrite = true)
    }
}

val pamProperties = Properties().apply {
    rootProject.file("pam-native.properties").reader(Charsets.UTF_8).use { input ->
        load(input)
    }
}
val pamPluginProperties = Properties().apply {
    val pluginFile = rootProject.file("pam-plugins.properties")
    if (pluginFile.isFile) {
        pluginFile.reader(Charsets.UTF_8).use { input ->
            load(input)
        }
    }
}
val pamApplicationId = pamProperties.getProperty("applicationId", "dev.pam.nativeapp")
val pamDebugApplicationIdSuffix = pamProperties.getProperty("debugApplicationIdSuffix")
    ?.takeIf(String::isNotBlank)
// Installable release-optimized (benchmark) builds may use their own package
// so a profiling install never replaces production; they then omit Firebase.
val pamBenchmarkApplicationIdSuffix = pamProperties.getProperty("benchmarkApplicationIdSuffix")
    ?.takeIf(String::isNotBlank)
val pamApplicationName = pamProperties.getProperty("applicationName", "Pam Native")
val pamNativeHome = providers.gradleProperty("pamNativeRoot")
    .orElse(providers.environmentVariable("PAM_NATIVE_ROOT"))
    .orElse(pamProperties.getProperty("nativeHome"))
    .get()
val pamRuntimeHome = pamProperties.getProperty(
    "runtimeHome",
    "$pamNativeHome/runtime/android",
)
val pamMinSdk = pamProperties.getProperty("minSdk", "26").toInt()
// Lowest minSdk the host supports. Its Build.VERSION checks are written for
// this floor, and the framework's own lint run (android/pam-native.properties)
// keeps them clean there.
val pamMinSdkFloor = 24
val pamTargetSdk = pamProperties.getProperty("targetSdk", "36").toInt()
val pamVersionCode = pamProperties.getProperty("versionCode", "1").toInt()
val pamVersionName = pamProperties.getProperty("versionName", "0.2.1")
val pamHotReloadP95BudgetMs = requireNotNull(
    pamProperties.getProperty("hotReloadP95BudgetMs", "1000").toLongOrNull(),
) {
    "hotReloadP95BudgetMs must be an integer from 1 through 60000"
}
require(pamHotReloadP95BudgetMs in 1L..60_000L) {
    "hotReloadP95BudgetMs must be an integer from 1 through 60000"
}
val pamAbis = pamProperties.getProperty("abis", "arm64-v8a,x86_64")
    .split(',')
    .filter(String::isNotBlank)
// ABIs that only carry the web build of an Android TV app (PamWebActivity);
// the others link the PHP runtime and the engine.
val pamWebAbis = pamProperties.getProperty("webAbis", "")
    .split(',')
    .filter(String::isNotBlank)
// `pam mobile build` also passes the project's path as -Ppam.projectRoot.
// Reading it here makes it an input of the configuration cache: a project
// copied with `cp -a` carries the original's cache entry, which still points
// at the original's files and would build the original instead (board #285).
val pamProjectRoot = providers.gradleProperty("pam.projectRoot")
    .orElse(pamProperties.getProperty("projectRoot", ""))
    .get()
val pamGoogleServicesSource = listOf(
    file("$pamProjectRoot/.pam/google-services.json"),
    file("$pamProjectRoot/google-services.json"),
).firstOrNull(File::isFile) ?: file("$pamProjectRoot/.pam/google-services.json")
// google-services.json configures Firebase for the app's Firebase SDKs.
val pamFirebaseConfigured = pamProjectRoot.isNotBlank()
    && pamGoogleServicesSource.isFile
// Firebase Cloud Messaging (the dependency, its service and token bridge)
// only when an installed plugin asks for it (`android.firebaseMessaging`,
// ADR 0034): google-services.json alone brings no push.
val pamFirebaseMessagingEnabled = pamFirebaseConfigured
    && pamProperties.getProperty("firebaseMessaging", "false") == "true"
// android.debugFirebase=false keeps Firebase out of debug builds, e.g. when a
// debugApplicationIdSuffix has no matching client in google-services.json.
val pamDebugFirebaseEnabled = pamFirebaseConfigured
    && pamProperties.getProperty("debugFirebase", "true") != "false"
val pamBenchmarkFirebaseEnabled = pamFirebaseConfigured
    && pamBenchmarkApplicationIdSuffix == null

if (pamFirebaseConfigured) {
    apply(plugin = "com.google.gms.google-services")
    val pamGoogleServicesTarget = file("google-services.json")
    val syncPamGoogleServices = tasks.register<SyncGoogleServicesTask>("syncPamGoogleServices") {
        sourceFile.fileValue(pamGoogleServicesSource)
        targetFile.fileValue(pamGoogleServicesTarget)
    }
    tasks.matching {
        it.name.startsWith("process") && it.name.endsWith("GoogleServices")
    }.configureEach {
        dependsOn(syncPamGoogleServices)
        if (!pamDebugFirebaseEnabled && name == "processDebugGoogleServices") {
            enabled = false
        }
        if (!pamBenchmarkFirebaseEnabled && name == "processBenchmarkGoogleServices") {
            enabled = false
        }
    }
}

android {
    namespace = "dev.pam.nativeapp"
    compileSdk = 36
    ndkVersion = "27.1.12297006"

    defaultConfig {
        applicationId = pamApplicationId
        minSdk = pamMinSdk
        targetSdk = pamTargetSdk
        versionCode = pamVersionCode
        versionName = pamVersionName
        buildConfigField("long", "PAM_HOT_RELOAD_P95_BUDGET_MS", "${pamHotReloadP95BudgetMs}L")
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        manifestPlaceholders["pamApplicationName"] = pamApplicationName
        manifestPlaceholders["pamFirebaseMessagingEnabled"] =
            pamFirebaseMessagingEnabled.toString()
        manifestPlaceholders["pamFirebaseMessagingService"] =
            if (pamFirebaseMessagingEnabled) {
                "dev.pam.nativeapp.modules.PamFirebaseMessagingService"
            } else {
                "dev.pam.nativeapp.modules.PamDisabledFirebaseMessagingService"
            }

        externalNativeBuild {
            cmake {
                arguments += "-DPAM_NATIVE_ROOT=$pamNativeHome"
                arguments += "-DPAM_PHP_RUNTIME_ROOT=$pamRuntimeHome"
                if (pamWebAbis.isNotEmpty()) {
                    arguments += "-DPAM_WEB_ABIS=${pamWebAbis.joinToString(";")}"
                }
                cppFlags += listOf(
                    "-std=c++20",
                    "-fexceptions",
                    "-frtti",
                    "-fvisibility=hidden",
                )
            }
        }

        ndk {
            abiFilters += pamAbis
        }
    }

    val pamKeystore = providers.environmentVariable("PAM_ANDROID_KEYSTORE").orNull
    val pamKeyAlias = providers.environmentVariable("PAM_ANDROID_KEY_ALIAS").orNull
    val pamStorePassword = providers.environmentVariable("PAM_ANDROID_KEYSTORE_PASSWORD").orNull
    val pamKeyPassword = providers.environmentVariable("PAM_ANDROID_KEY_PASSWORD").orNull
    if (pamKeystore != null && pamKeyAlias != null && pamStorePassword != null && pamKeyPassword != null) {
        signingConfigs.create("pamRelease") {
            storeFile = file(pamKeystore)
            storePassword = pamStorePassword
            keyAlias = pamKeyAlias
            keyPassword = pamKeyPassword
        }
    }

    buildTypes {
        debug {
            if (pamDebugApplicationIdSuffix != null) {
                applicationIdSuffix = pamDebugApplicationIdSuffix
            } else if (!pamDebugFirebaseEnabled) {
                applicationIdSuffix = ".debug"
            }
            val messaging = pamDebugFirebaseEnabled && pamFirebaseMessagingEnabled
            manifestPlaceholders["pamFirebaseMessagingEnabled"] = messaging.toString()
            manifestPlaceholders["pamFirebaseMessagingService"] =
                if (messaging) {
                    "dev.pam.nativeapp.modules.PamFirebaseMessagingService"
                } else {
                    "dev.pam.nativeapp.modules.PamDisabledFirebaseMessagingService"
                }
            isJniDebuggable = true
        }
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro",
            )
            if (signingConfigs.names.contains("pamRelease")) {
                signingConfig = signingConfigs.getByName("pamRelease")
            }
        }
        create("benchmark") {
            initWith(getByName("release"))
            signingConfig = signingConfigs.getByName("debug")
            matchingFallbacks += listOf("release")
            if (pamBenchmarkApplicationIdSuffix != null) {
                applicationIdSuffix = pamBenchmarkApplicationIdSuffix
            }
            val messaging = pamBenchmarkFirebaseEnabled && pamFirebaseMessagingEnabled
            manifestPlaceholders["pamFirebaseMessagingEnabled"] = messaging.toString()
            manifestPlaceholders["pamFirebaseMessagingService"] =
                if (messaging) {
                    "dev.pam.nativeapp.modules.PamFirebaseMessagingService"
                } else {
                    "dev.pam.nativeapp.modules.PamDisabledFirebaseMessagingService"
                }
        }
    }

    externalNativeBuild {
        cmake {
            path = file("src/main/cpp/CMakeLists.txt")
            version = "3.22.1"
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    sourceSets {
        getByName("main").kotlin.directories.add(
            pamProperties.getProperty("projectRoot") + "/android/src/main/kotlin",
        )
        if (pamFirebaseMessagingEnabled) {
            getByName("main").kotlin.directories.add("src/firebase/kotlin")
        }
    }

    buildFeatures {
        buildConfig = true
    }

    androidResources {
        // The PHP bundle pack (pam-bundle.pnb) is already deflated in chunks
        // that install workers inflate in parallel; storing it avoids a
        // second, serial inflate through AssetManager on first launch.
        noCompress += "pnb"
        // Typeface.Builder can map stored fonts directly. A deflated variable
        // font otherwise inflates synchronously on its first native use.
        noCompress += listOf("ttf", "otf")
    }

    packaging {
        jniLibs {
            useLegacyPackaging = false
        }
        // Probe (board #1096, not for main): dex stored, not deflated.
        dex {
            useLegacyPackaging = false
        }
        resources {
            excludes += setOf(
                "META-INF/DEPENDENCIES",
                "META-INF/LICENSE",
                "META-INF/LICENSE.txt",
                "META-INF/NOTICE",
                "META-INF/NOTICE.txt",
            )
        }
    }

    lint {
        abortOnError = true
        checkReleaseBuilds = true
        warningsAsErrors = true
        disable += setOf(
            "AndroidGradlePluginVersion",
            "ChromeOsAbiSupport",
            "GradleDependency",
        )
        // Above the floor some of those checks are always true. That is the
        // host's support for older devices, not a defect of the app.
        if (pamMinSdk > pamMinSdkFloor) {
            disable += "ObsoleteSdkInt"
        }
    }
}

dependencies {
    implementation(project(":plugin-api"))
    implementation("androidx.core:core-ktx:1.17.0")
    implementation("androidx.fragment:fragment-ktx:1.8.9")
    implementation("androidx.profileinstaller:profileinstaller:1.4.1")
    implementation("androidx.recyclerview:recyclerview:1.4.0")
    implementation("androidx.swiperefreshlayout:swiperefreshlayout:1.1.0")
    // HTTP module transport: Happy Eyeballs (IPv6/IPv4 fast fallback), HTTP/2
    // and per-host request limits.
    implementation("com.squareup.okhttp3:okhttp:5.3.0")
    // Forward-buffered video (preloadSeconds/startBufferMs) is pam-native-video's
    // Media3 player (dev.pam.nativeapp.media.PamBufferedPlaybacks): an app
    // without video carries no Media3.
    if (pamFirebaseMessagingEnabled) {
        implementation("com.google.firebase:firebase-messaging:25.1.1")
    }
    add("benchmarkImplementation", "androidx.tracing:tracing:1.1.0")
    testImplementation("junit:junit:4.13.2")
    // The framework org.json is a stub in JVM unit tests (HttpModule parses headers with it).
    testImplementation("org.json:json:20240303")
    androidTestImplementation("androidx.test.ext:junit:1.3.0")
    androidTestImplementation("androidx.test:runner:1.7.0")
    androidTestImplementation("androidx.test.espresso:espresso-core:3.7.0")
    // Reference widget for the Switch pixel-parity test (React Native's ReactSwitch is a SwitchCompat).
    androidTestImplementation("androidx.appcompat:appcompat:1.7.1")
    val pluginCount = pamPluginProperties.getProperty("plugin.count", "0").toInt()
    repeat(pluginCount) { index ->
        val module = pamPluginProperties.getProperty("plugin.$index.module")
            ?: error("pam-plugins.properties is missing plugin.$index.module")
        add("implementation", project(module))
    }
}
