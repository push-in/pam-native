import java.util.Properties
import javax.xml.parsers.DocumentBuilderFactory
import org.gradle.api.DefaultTask
import org.gradle.api.GradleException
import org.gradle.api.artifacts.component.ModuleComponentIdentifier
import org.gradle.api.artifacts.dsl.DependencyHandler
import org.gradle.api.artifacts.result.ResolvedArtifactResult
import org.gradle.api.artifacts.result.ResolvedComponentResult
import org.gradle.api.artifacts.result.ResolvedDependencyResult
import org.gradle.api.file.ConfigurableFileCollection
import org.gradle.api.file.DirectoryProperty
import org.gradle.api.file.RegularFileProperty
import org.gradle.api.provider.ListProperty
import org.gradle.api.tasks.Input
import org.gradle.api.tasks.InputDirectory
import org.gradle.api.tasks.InputFile
import org.gradle.api.tasks.InputFiles
import org.gradle.api.tasks.Optional
import org.gradle.api.tasks.OutputDirectory
import org.gradle.api.tasks.OutputFile
import org.gradle.api.tasks.PathSensitive
import org.gradle.api.tasks.PathSensitivity
import org.gradle.api.tasks.TaskAction
import org.gradle.maven.MavenModule
import org.gradle.maven.MavenPomArtifact
import org.w3c.dom.Element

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

/**
 * An app's third-party notices (ADR 0043), the `pam/NOTICES` asset that
 * `Licenses::notices()` reads: the PHP runtime and Composer sections the PAM
 * CLI staged in `pam-notices/bundle.txt`, then one section per license for
 * the Maven modules on the variant's runtime classpath. Licenses come from
 * each module's POM (or the nearest parent POM that declares one); their
 * texts from the `licenses/` table. A license outside the table fails the
 * build with the module's name, so an app never ships without a notice.
 */
abstract class PamThirdPartyNoticesTask : DefaultTask() {
    @get:InputFile
    @get:Optional
    @get:PathSensitive(PathSensitivity.NONE)
    abstract val bundleNotices: RegularFileProperty

    /** `group:module:version` of every Maven module on the runtime classpath. */
    @get:Input
    abstract val modules: ListProperty<String>

    /** The modules' POMs and the parent POMs they inherit a license from. */
    @get:InputFiles
    @get:PathSensitive(PathSensitivity.NONE)
    abstract val pomFiles: ConfigurableFileCollection

    @get:InputDirectory
    @get:PathSensitive(PathSensitivity.RELATIVE)
    abstract val licenseTexts: DirectoryProperty

    @get:OutputDirectory
    abstract val outputDirectory: DirectoryProperty

    @TaskAction
    fun write() {
        val poms = pomFiles.files.map(PamPom::read).associateBy(PamPom::id)
        val sections = sortedMapOf<String, MutableList<String>>()
        val failures = mutableListOf<String>()
        for (module in modules.get()) {
            var pom = poms[module]
            if (pom == null) {
                failures += "$module: its POM was not resolved"
                continue
            }
            if (pom.pomOnly) {
                continue
            }
            val url = pom.url
            // A POM without <licenses> inherits them from its parent.
            while (pom!!.licenses.isEmpty()) {
                pom = poms[pom.parent ?: break] ?: break
            }
            val licenses = pom.licenses
            val ids = licenses.map { (name, licenseUrl) -> PamPom.spdx(name, licenseUrl) }
            when {
                licenses.isEmpty() -> failures += "$module: no license in its POM or its parent POMs"
                null in ids -> failures += "$module: " + licenses.joinToString(", ") { (name, licenseUrl) ->
                    listOfNotNull(name, licenseUrl).joinToString(" ")
                }
                else -> sections.getOrPut(ids.filterNotNull().distinct().sorted().joinToString(" OR ")) {
                    mutableListOf()
                } += module.substringBeforeLast(':') + " " + module.substringAfterLast(':') +
                    (url?.let { " ($it)" } ?: "")
            }
        }
        if (failures.isNotEmpty()) {
            throw GradleException(
                "Third-party notices: these Android libraries have a license the PAM notices table " +
                    "(android/app/licenses) does not cover, so the app cannot carry their notice:\n  " +
                    failures.joinToString("\n  "),
            )
        }
        val rule = "=".repeat(78)
        val notices = StringBuilder()
        val bundle = bundleNotices.orNull?.asFile
        if (bundle != null) {
            notices.append(bundle.readText().trimEnd()).append('\n')
        } else {
            notices.append("THIRD-PARTY NOTICES\n\nThis application includes third-party software, listed below with its\nlicense terms.\n")
        }
        for ((license, libraries) in sections) {
            notices.append('\n').append(rule).append("\nAndroid libraries under ").append(license)
                .append("\nLicense: ").append(license).append('\n').append(rule).append("\n\n")
            libraries.forEach { notices.append(it).append('\n') }
            license.split(" OR ").forEach { id ->
                notices.append('\n').append(licenseTexts.file("$id.txt").get().asFile.readText().trimEnd()).append('\n')
            }
        }
        val target = outputDirectory.file("pam/NOTICES").get().asFile
        target.parentFile.mkdirs()
        target.writeText(notices.toString())
    }
}

/** What the notices need from a POM. */
class PamPom(
    val id: String,
    val parent: String?,
    val url: String?,
    val licenses: List<Pair<String?, String?>>,
    /** A POM-only module (a BOM or a parent) puts no code in the app. */
    val pomOnly: Boolean,
) {
    companion object {
        fun read(file: File): PamPom {
            val factory = DocumentBuilderFactory.newInstance().apply {
                setFeature("http://apache.org/xml/features/disallow-doctype-decl", true)
                isExpandEntityReferences = false
            }
            val project = factory.newDocumentBuilder().parse(file).documentElement
            val parent = project.child("parent")
            fun coordinate(element: Element?, fallback: Element?, name: String): String? =
                element?.child(name)?.textContent?.trim() ?: fallback?.child(name)?.textContent?.trim()
            val group = coordinate(project, parent, "groupId")
            val version = coordinate(project, parent, "version")
            val artifact = project.child("artifactId")?.textContent?.trim()
            if (group == null || artifact == null || version == null) {
                throw GradleException("Third-party notices: $file is not a POM with coordinates")
            }
            val licenses = project.child("licenses")?.children("license").orEmpty().map { license ->
                license.child("name")?.textContent?.trim() to license.child("url")?.textContent?.trim()
            }
            return PamPom(
                "$group:$artifact:$version",
                parent?.let { "${coordinate(it, null, "groupId")}:${coordinate(it, null, "artifactId")}:${coordinate(it, null, "version")}" },
                project.child("url")?.textContent?.trim()?.takeIf(String::isNotEmpty),
                licenses,
                project.child("packaging")?.textContent?.trim() == "pom",
            )
        }

        /** The `licenses/` table entry for a POM license, by URL or name; null when the table lacks it. */
        fun spdx(name: String?, url: String?): String? {
            val address = url?.lowercase()?.trim()?.substringAfter("://")?.removePrefix("www.")
                ?.removeSuffix("/")?.removeSuffix(".txt")?.removeSuffix(".html")?.removeSuffix(".php")
            val label = name?.lowercase()?.replace(Regex("[^a-z0-9.]+"), " ")?.trim()
            return when {
                address == "apache.org/licenses/license-2.0" ||
                    label in setOf(
                        "apache 2.0", "apache license 2.0", "apache license version 2.0",
                        "the apache license version 2.0", "the apache software license version 2.0",
                    ) -> "Apache-2.0"
                address in setOf("opensource.org/licenses/mit", "opensource.org/license/mit") ||
                    label in setOf("mit", "mit license", "the mit license") -> "MIT"
                address in setOf("opensource.org/licenses/bsd-3-clause", "opensource.org/license/bsd-3-clause") ||
                    label in setOf("bsd 3 clause", "bsd 3 clause license", "the 3 clause bsd license", "new bsd license") ->
                    "BSD-3-Clause"
                address in setOf("opensource.org/licenses/bsd-2-clause", "opensource.org/license/bsd-2-clause") ||
                    label in setOf("bsd 2 clause", "bsd 2 clause license", "the 2 clause bsd license", "simplified bsd license") ->
                    "BSD-2-Clause"
                address == "developer.android.com/studio/terms" ||
                    label == "android software development kit license" -> "Android-SDK-License"
                else -> null
            }
        }

        /**
         * The POMs of [modules] and, for a POM that declares no license, of
         * its parents (up to four levels).
         */
        fun resolve(handler: DependencyHandler, modules: List<String>): List<File> {
            val files = mutableListOf<File>()
            val seen = mutableSetOf<String>()
            var requested = modules.toSet()
            repeat(5) {
                seen += requested
                val query = handler.createArtifactResolutionQuery()
                requested.forEach { id ->
                    val (group, module, version) = id.split(':')
                    query.forModule(group, module, version)
                }
                val poms = query.withArtifacts(MavenModule::class.java, MavenPomArtifact::class.java).execute()
                    .resolvedComponents
                    .flatMap { it.getArtifacts(MavenPomArtifact::class.java) }
                    .filterIsInstance<ResolvedArtifactResult>()
                    .map(ResolvedArtifactResult::getFile)
                files += poms
                requested = poms.map(::read).filter { it.licenses.isEmpty() }.mapNotNull(PamPom::parent)
                    .filterNot(seen::contains).toSet()
                if (requested.isEmpty()) {
                    return files
                }
            }
            return files
        }

        /** `group:module:version` of the Maven modules a resolved graph selected. */
        fun modules(root: ResolvedComponentResult): List<String> {
            val seen = linkedSetOf(root)
            val queue = ArrayDeque(listOf(root))
            while (queue.isNotEmpty()) {
                for (dependency in queue.removeFirst().dependencies) {
                    if (dependency is ResolvedDependencyResult && !dependency.isConstraint &&
                        seen.add(dependency.selected)
                    ) {
                        queue += dependency.selected
                    }
                }
            }
            return seen.mapNotNull { it.id as? ModuleComponentIdentifier }
                .map { "${it.group}:${it.module}:${it.version}" }
                .distinct()
                .sortedWith(compareBy({ it.substringBeforeLast(':') }, { it }))
        }

        private fun Element.children(name: String): List<Element> {
            val nodes = childNodes
            return (0 until nodes.length).map(nodes::item).filterIsInstance<Element>().filter { it.tagName == name }
        }

        private fun Element.child(name: String): Element? = children(name).firstOrNull()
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

// Third-party notices (ADR 0043). The POMs are fetched when Gradle stores
// the task, through an artifact query rather than extra configurations.
androidComponents {
    onVariants { variant ->
        val name = variant.name.replaceFirstChar(Char::uppercase)
        val modules = variant.runtimeConfiguration.incoming.resolutionResult.rootComponent.map(PamPom::modules)
        val handler = dependencies
        val notices = tasks.register<PamThirdPartyNoticesTask>("pamThirdPartyNotices$name") {
            this.modules.set(modules)
            pomFiles.from(modules.map { PamPom.resolve(handler, it) })
            licenseTexts.set(layout.projectDirectory.dir("licenses"))
            bundleNotices.set(
                providers.provider { layout.projectDirectory.file("pam-notices/bundle.txt").takeIf { it.asFile.isFile } },
            )
        }
        variant.sources.assets?.addGeneratedSourceDirectory(notices, PamThirdPartyNoticesTask::outputDirectory)
    }
}
