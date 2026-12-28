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
import org.gradle.api.provider.Property
import org.gradle.api.tasks.Input
import org.gradle.api.tasks.InputDirectory
import org.gradle.api.tasks.InputFile
import org.gradle.api.tasks.InputFiles
import org.gradle.api.tasks.Internal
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
 * CLI staged in `pam-notices/bundle.txt`, then the Maven modules on the
 * variant's runtime classpath ([PamNotices]). A module the notices cannot
 * carry a text for is listed with what its POM declares and named in a build
 * warning; `-Ppam.notices.strict=true` turns the warning into a failure.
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

    /** `pam.notices.strict`: fail the build on a module listed under other licenses. */
    @get:Input
    abstract val strict: Property<Boolean>

    @get:OutputDirectory
    abstract val outputDirectory: DirectoryProperty

    @TaskAction
    fun write() {
        val notices = PamNotices.render(
            modules.get(),
            pomFiles.files.map(PamPom::read).associateBy(PamPom::id),
            { id -> licenseTexts.file("$id.txt").get().asFile.readText() },
            bundleNotices.orNull?.asFile?.readText(),
        )
        notices.enforce(strict.get(), logger::warn)
        val target = outputDirectory.file("pam/NOTICES").get().asFile
        target.parentFile.mkdirs()
        target.writeText(notices.text)
    }
}

/** The Android part of the notices, from the modules' POMs (ADR 0043). */
class PamNotices(
    /** The whole `pam/NOTICES` text. */
    val text: String,
    /** `module: what its POM declares` for the modules under other licenses. */
    val unlisted: List<String>,
) {
    /**
     * Fails the build on a module under other licenses when [strict], and
     * otherwise names those modules through [warn].
     */
    fun enforce(strict: Boolean, warn: (String) -> Unit) {
        if (unlisted.isEmpty()) {
            return
        }
        val list = unlisted.joinToString("\n  ")
        if (strict) {
            throw GradleException(
                "Third-party notices: these Android libraries have a license the PAM notices table " +
                    "(android/app/licenses) does not cover, so the app cannot carry their notice " +
                    "(pam.notices.strict is on):\n  $list",
            )
        }
        warn(
            "Third-party notices: these Android libraries are listed under \"other licenses\" " +
                "without a license text, because the PAM notices table (android/app/licenses) " +
                "does not cover what their POM declares:\n  $list",
        )
    }

    companion object {
        /**
         * One section per license in the `licenses/` table (with its text),
         * one for the modules under proprietary SDK terms (named, with the
         * link to the terms) and one for the modules under any other
         * license or none, with what their POM declares.
         */
        fun render(
            modules: List<String>,
            poms: Map<String, PamPom>,
            licenseText: (String) -> String,
            bundle: String?,
        ): PamNotices {
            val sections = sortedMapOf<String, MutableList<String>>()
            val terms = sortedMapOf<String, MutableList<String>>()
            val unlisted = mutableListOf<String>()
            val other = mutableListOf<String>()
            for (module in modules) {
                val library = module.substringBeforeLast(':') + " " + module.substringAfterLast(':')
                var pom = poms[module]
                if (pom == null) {
                    other += "$library: its POM was not resolved"
                    unlisted += "$module: its POM was not resolved"
                    continue
                }
                if (pom.pomOnly) {
                    continue
                }
                val named = library + (pom.url?.let { " ($it)" } ?: "")
                // A POM without <licenses> inherits them from its parent.
                while (pom!!.licenses.isEmpty()) {
                    pom = poms[pom.parent ?: break] ?: break
                }
                val licenses = pom.licenses
                val ids = licenses.map { (name, url) -> PamPom.spdx(name, url) }
                val proprietary = licenses.map { (name, url) -> PamPom.terms(name, url) }
                when {
                    licenses.isNotEmpty() && null !in ids ->
                        sections.getOrPut(ids.filterNotNull().distinct().sorted().joinToString(" OR ")) {
                            mutableListOf()
                        } += named
                    licenses.isNotEmpty() && null !in proprietary ->
                        proprietary.filterNotNull().distinct().forEach { terms.getOrPut(it) { mutableListOf() } += named }
                    else -> {
                        val declared = licenses.joinToString(", ") { (name, url) ->
                            listOfNotNull(name, url).joinToString(" ").ifEmpty { "an unnamed license" }
                        }.ifEmpty { "no license declared in its POM" }
                        other += "$named: $declared"
                        unlisted += "$module: $declared"
                    }
                }
            }
            val rule = "=".repeat(78)
            val notices = StringBuilder()
            if (bundle != null) {
                notices.append(bundle.trimEnd()).append('\n')
            } else {
                notices.append("THIRD-PARTY NOTICES\n\nThis application includes third-party software, listed below with its\nlicense terms.\n")
            }
            fun heading(title: String, license: String) {
                notices.append('\n').append(rule).append('\n').append(title)
                    .append("\nLicense: ").append(license).append('\n').append(rule).append("\n\n")
            }
            for ((license, libraries) in sections) {
                heading("Android libraries under $license", license)
                libraries.forEach { notices.append(it).append('\n') }
                license.split(" OR ").forEach { id ->
                    notices.append('\n').append(licenseText(id).trimEnd()).append('\n')
                }
            }
            if (terms.isNotEmpty()) {
                heading("Android libraries under proprietary terms", "see the terms of each library")
                notices.append("These libraries are not open source. Their use is subject to the terms\nnamed above them.\n")
                for ((name, libraries) in terms) {
                    notices.append('\n').append(name).append('\n')
                    libraries.forEach { notices.append(it).append('\n') }
                }
            }
            if (other.isNotEmpty()) {
                heading("Android libraries under other licenses", "as declared by each library")
                notices.append("The license texts of these libraries are not included here. Each line\nnames the license the library declares.\n\n")
                other.forEach { notices.append(it).append('\n') }
            }
            return PamNotices(notices.toString(), unlisted)
        }
    }
}

/**
 * Contracts of [PamNotices] on POM fixtures; `testDebugUnitTest` runs them
 * (the task code lives in this script, out of reach of the unit tests).
 */
abstract class PamThirdPartyNoticesContractTask : DefaultTask() {
    @get:Internal
    abstract val workDirectory: DirectoryProperty

    @TaskAction
    fun check() {
        val root = workDirectory.get().asFile
        root.deleteRecursively()
        root.mkdirs()
        fun pom(id: String, vararg licenses: Pair<String?, String?>, parent: String? = null): PamPom {
            val (group, artifact, version) = id.split(':')
            val parentXml = parent?.split(':')?.let { (g, a, v) ->
                "<parent><groupId>$g</groupId><artifactId>$a</artifactId><version>$v</version></parent>"
            } ?: ""
            val licensesXml = if (licenses.isEmpty()) "" else licenses.joinToString("", "<licenses>", "</licenses>") { (name, url) ->
                "<license>" + (name?.let { "<name>$it</name>" } ?: "") + (url?.let { "<url>$it</url>" } ?: "") + "</license>"
            }
            val file = root.resolve("$artifact-$version.pom")
            file.writeText(
                "<?xml version=\"1.0\"?><project>$parentXml<groupId>$group</groupId><artifactId>$artifact</artifactId>" +
                    "<version>$version</version>$licensesXml</project>",
            )
            return PamPom.read(file)
        }
        val poms = listOf(
            pom("androidx.core:core:1.17.0", "The Apache Software License, Version 2.0" to "http://www.apache.org/licenses/LICENSE-2.0.txt"),
            pom("com.google.mlkit:barcode-scanning:17.3.0", "ML Kit Terms of Service" to "https://developers.google.com/ml-kit/terms"),
            pom("com.google.android.play:integrity:1.4.0", "Play Integrity API Terms of Service" to "https://developer.android.com/google/play/integrity/overview#tos"),
            pom("com.google.android.play:core-common:2.0.4", "Play Core Software Development Kit Terms of Service" to "https://developer.android.com/guide/playcore/license"),
            pom("com.example:foo:1.0.0", "Foo License" to "https://example.com/foo"),
            pom("com.example:bare:2.0.0"),
            pom("com.example:mixed:3.0.0", "Apache-2.0" to null, "Foo License" to null),
            pom("com.example:child:4.0.0", parent = "com.example:parent:1"),
            pom("com.example:parent:1", "ISC License" to "https://opensource.org/licenses/ISC"),
            pom("com.example:mpl:5.0.0", "Mozilla Public License, Version 2.0" to "https://www.mozilla.org/MPL/2.0/"),
            // Rhino's real POM links the MPL text file; the other two name their license without a URL.
            pom("org.mozilla:rhino:1.7.15", "Mozilla Public License, Version 2.0" to "http://www.mozilla.org/MPL/2.0/index.txt"),
            pom("com.example:mpl-name:1.0.0", "Mozilla Public License, Version 2.0" to null),
            pom("com.example:isc-name:1.0.0", "ISC" to null),
        ).associateBy(PamPom::id)
        val texts = { id: String -> "<$id text>" }
        fun expect(condition: Boolean, what: String) {
            if (!condition) throw GradleException("Third-party notices contract failed: $what")
        }

        val google = PamNotices.render(
            listOf(
                "androidx.core:core:1.17.0",
                "com.google.mlkit:barcode-scanning:17.3.0",
                "com.google.android.play:integrity:1.4.0",
                "com.google.android.play:core-common:2.0.4",
            ),
            poms, texts, null,
        )
        expect(google.unlisted.isEmpty(), "Google SDK terms are known, got unlisted ${google.unlisted}")
        expect(
            "Android libraries under proprietary terms\n" in google.text &&
                "\nML Kit Terms of Service https://developers.google.com/ml-kit/terms\ncom.google.mlkit:barcode-scanning 17.3.0\n" in google.text &&
                "\nPlay Integrity API Terms of Service https://developer.android.com/google/play/integrity/overview#tos\ncom.google.android.play:integrity 1.4.0\n" in google.text &&
                "\nPlay Core Software Development Kit Terms of Service https://developer.android.com/guide/playcore/license\ncom.google.android.play:core-common 2.0.4\n" in google.text,
            "proprietary section names each module under its terms:\n${google.text}",
        )
        expect("Android libraries under Apache-2.0\n" in google.text && "<Apache-2.0 text>" in google.text, "table licenses keep their section and text")
        expect("other licenses" !in google.text, "no other-licenses section without such a module")

        val other = PamNotices.render(
            listOf("com.example:foo:1.0.0", "com.example:bare:2.0.0", "com.example:mixed:3.0.0", "com.example:gone:1.0"),
            poms, texts, "BUNDLE\n",
        )
        expect(
            other.unlisted == listOf(
                "com.example:foo:1.0.0: Foo License https://example.com/foo",
                "com.example:bare:2.0.0: no license declared in its POM",
                "com.example:mixed:3.0.0: Apache-2.0, Foo License",
                "com.example:gone:1.0: its POM was not resolved",
            ),
            "unlisted modules and what their POM declares, got ${other.unlisted}",
        )
        expect(
            other.text.startsWith("BUNDLE\n") &&
                "Android libraries under other licenses\n" in other.text &&
                "\ncom.example:foo 1.0.0: Foo License https://example.com/foo\n" in other.text &&
                "\ncom.example:bare 2.0.0: no license declared in its POM\n" in other.text &&
                "\ncom.example:gone 1.0: its POM was not resolved\n" in other.text &&
                "<Apache-2.0 text>" !in other.text,
            "other-licenses section lists each module with what it declares:\n${other.text}",
        )

        val warnings = mutableListOf<String>()
        other.enforce(false, warnings::add)
        expect(
            warnings.size == 1 && "\n  com.example:foo:1.0.0: Foo License https://example.com/foo\n" in warnings[0],
            "without pam.notices.strict, one warning names the modules: $warnings",
        )
        val failure = runCatching { other.enforce(true) { throw GradleException("strict mode warned: $it") } }.exceptionOrNull()
        expect(
            failure is GradleException && failure.message.orEmpty().startsWith(
                "Third-party notices: these Android libraries have a license the PAM notices table " +
                    "(android/app/licenses) does not cover, so the app cannot carry their notice",
            ) && "com.example:bare:2.0.0: no license declared in its POM" in failure.message.orEmpty(),
            "pam.notices.strict fails the build with the modules: $failure",
        )
        google.enforce(true) { throw GradleException("strict mode warned on known terms: $it") }

        val inherited = PamNotices.render(listOf("com.example:child:4.0.0", "com.example:mpl:5.0.0"), poms, texts, null)
        expect(inherited.unlisted.isEmpty(), "ISC and MPL-2.0 are in the table, got ${inherited.unlisted}")
        expect(
            "Android libraries under ISC\nLicense: ISC\n" in inherited.text && "\ncom.example:child 4.0.0\n" in inherited.text &&
                "<ISC text>" in inherited.text && "Android libraries under MPL-2.0\n" in inherited.text && "<MPL-2.0 text>" in inherited.text,
            "a parent's license and the ISC/MPL-2.0 texts:\n${inherited.text}",
        )
        val byName = PamNotices.render(
            listOf("org.mozilla:rhino:1.7.15", "com.example:mpl-name:1.0.0", "com.example:isc-name:1.0.0"),
            poms, texts, null,
        )
        expect(byName.unlisted.isEmpty(), "the MPL text file URL and the MPL-2.0 and ISC names alone are recognized, got ${byName.unlisted}")
        expect(
            "Android libraries under MPL-2.0\n" in byName.text && "\norg.mozilla:rhino 1.7.15\ncom.example:mpl-name 1.0.0\n" in byName.text &&
                "Android libraries under ISC\n" in byName.text && "\ncom.example:isc-name 1.0.0\n" in byName.text,
            "license names without a known URL keep their section:\n${byName.text}",
        )
        root.deleteRecursively()
        logger.lifecycle("Third-party notices contracts passed")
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
                address in setOf("opensource.org/licenses/isc", "opensource.org/license/isc", "opensource.org/license/isc-license-txt") ||
                    label in setOf("isc", "isc license", "the isc license") -> "ISC"
                address in setOf(
                    "mozilla.org/mpl/2.0", "mozilla.org/en-us/mpl/2.0", "mozilla.org/mpl/2.0/index",
                    "opensource.org/licenses/mpl-2.0", "opensource.org/license/mpl-2-0",
                ) ||
                    label in setOf("mpl 2.0", "mozilla public license 2.0", "mozilla public license version 2.0") -> "MPL-2.0"
                address == "developer.android.com/studio/terms" ||
                    label == "android software development kit license" -> "Android-SDK-License"
                else -> null
            }
        }

        /**
         * Proprietary SDK terms a notice names by reference (there is no text
         * to copy): `name URL` for a POM license, by URL or name; null for
         * any other license.
         */
        fun terms(name: String?, url: String?): String? {
            val address = url?.lowercase()?.trim()?.substringAfter("://")?.removePrefix("www.")?.removeSuffix("/")
            val label = name?.lowercase()?.replace(Regex("[^a-z0-9.]+"), " ")?.trim()
            return when {
                address == "developers.google.com/ml-kit/terms" || label == "ml kit terms of service" ->
                    "ML Kit Terms of Service https://developers.google.com/ml-kit/terms"
                address == "developer.android.com/guide/playcore/license" ||
                    label == "play core software development kit terms of service" ->
                    "Play Core Software Development Kit Terms of Service https://developer.android.com/guide/playcore/license"
                address == "developer.android.com/google/play/integrity/overview#tos" ||
                    label == "play integrity api terms of service" ->
                    "Play Integrity API Terms of Service https://developer.android.com/google/play/integrity/overview#tos"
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
            // Profile collection (#702 probe): real names, as the Baseline Profile plugin's nonMinified variant.
            isMinifyEnabled = false
            isShrinkResources = false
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
            strict.set(providers.gradleProperty("pam.notices.strict").map(String::toBoolean).orElse(false))
            bundleNotices.set(
                providers.provider { layout.projectDirectory.file("pam-notices/bundle.txt").takeIf { it.asFile.isFile } },
            )
        }
        variant.sources.assets?.addGeneratedSourceDirectory(notices, PamThirdPartyNoticesTask::outputDirectory)
    }
}
val pamThirdPartyNoticesContract = tasks.register<PamThirdPartyNoticesContractTask>("pamThirdPartyNoticesContract") {
    workDirectory.set(layout.buildDirectory.dir("tmp/pamThirdPartyNoticesContract"))
}
tasks.matching { it.name == "testDebugUnitTest" }.configureEach {
    dependsOn(pamThirdPartyNoticesContract)
}
