package dev.pam.nativeapp.benchmark

import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.TraceMetric
import androidx.benchmark.traceprocessor.TraceProcessor

/**
 * Where a cold start spends its time until the first frame is fully drawn
 * (board #731). For every stage it reports, per iteration, when the stage
 * started (`PamNative.start.<stage>AtMs`) and how long it took
 * (`PamNative.start.<stage>Ms`), both from the start of the platform's
 * `launching: <package>` slice, which ends when the launch's first frame is
 * drawn (`PamNative.start.launchMs`, what `timeToFullDisplayMs` measures
 * from the intent). `benchmarks/mobile/startup.py` lays the stages out on
 * the path to the first frame.
 *
 * The platform stages (`ActivityThreadMain`, `bindApplication`,
 * `activityStart`, `activityResume`) are reported for any app, so the
 * platform-native baseline is measured the same way. The PAM Native stages,
 * by thread:
 * - main: `onCreate` (all of `PamActivity.onCreate`), the first `queue.batch`
 *   (first batch waiting for the main thread), the first `mount` and
 *   `reportFullyDrawn`;
 * - `pam-asset-install`: `bundleInstall` (embedded bundle extracted and
 *   verified);
 * - `pam-startup`: `library` (`System.loadLibrary` of the engine) and
 *   `bundleResolve` (embedded or OTA entry);
 * - `pam-runtime-launch`: `awaitBundle` (waits for `pam-startup`) and
 *   `runtime` (environment, opcache stamp, `nativeStart`);
 * - PHP worker: `php` (`php_embed_init`: SAPI, modules, opcache, request
 *   startup), `entry` (the app's entry script: Composer autoload, bootstrap
 *   and whatever it renders), then the first `php.flush`, `php.render`,
 *   `engine.commit` and `decode`.
 *
 * Inside `bundleInstall` (board #798), every `PamNative.bundle.<step>`
 * section of the launch is summed over its threads and occurrences
 * (`PamNative.bundle.<step>SumMs`, CPU-side cost: the chunk steps run on
 * several workers at once), spanned from its first start to its last end
 * (`…WallMs`, time on the install's critical path) and counted (`…Count`).
 * Every step is reported once any of them is in the trace (zero when it did
 * not run), so a launch that reuses an extracted release reports only
 * `manifest` and `reuse`.
 *
 * An app without `PamNative.*` sections (the platform-native baseline)
 * reports only the launch and the platform stages; a PAM app that misses a
 * stage fails the iteration.
 */
@OptIn(ExperimentalMetricApi::class)
class PamStartupStagesMetric : TraceMetric() {
    override fun getMeasurements(
        captureInfo: CaptureInfo,
        traceSession: TraceProcessor.Session,
    ): List<Measurement> {
        val packageName = captureInfo.targetPackageName
        val launch = traceSession.query(launchQuery(packageName))
            .map { row -> Section("launching", row.long("ts"), row.long("dur")) }
            .firstOrNull() ?: error("No 'launching: $packageName' slice in the trace")
        val slices = traceSession.query(sliceQuery(packageName))
            .map { row -> Section(row.string("name"), row.long("ts"), row.long("dur")) }
            .filter { it.startNs >= launch.startNs }
            .toList()
        val pam = slices.any { it.name.startsWith(PREFIX) }
        val stages = if (pam) PLATFORM_STAGES + PAM_STAGES else PLATFORM_STAGES
        // The first occurrence of each stage in this launch.
        val first = stages.associateWith { stage -> slices.firstOrNull { it.name == sliceName(stage) } }
        val missing = stages.filter { first[it] == null && it !in OPTIONAL }
        check(missing.isEmpty()) {
            "Cold-start trace sections missing for ${missing.joinToString()} " +
                "(found ${slices.map { it.name }.distinct().sorted().joinToString()})"
        }

        val measurements = mutableListOf(Measurement("${START}launchMs", launch.durationNs / NS_PER_MS))
        for (stage in stages) {
            val section = first[stage] ?: continue
            measurements += Measurement("${START}${stage}AtMs", (section.startNs - launch.startNs) / NS_PER_MS)
            measurements += Measurement("${START}${stage}Ms", section.durationNs / NS_PER_MS)
        }
        // #702 probe: every outermost Composer autoload of the launch.
        val classLoads = slices.filter { it.name == "${START}classLoad" }
        if (pam) {
            measurements += Measurement("${START}classLoadSumMs", classLoads.sumOf { it.durationNs } / NS_PER_MS)
            measurements += Measurement("${START}classLoadCount", classLoads.size.toDouble())
        }
        val bundle = slices.filter { it.name.startsWith(BUNDLE) }
        if (bundle.isNotEmpty()) {
            for (step in BUNDLE_STEPS) {
                val sections = bundle.filter { it.name == "$BUNDLE$step" }
                val wall = if (sections.isEmpty()) {
                    0L
                } else {
                    sections.maxOf { it.startNs + it.durationNs } - sections.minOf { it.startNs }
                }
                measurements += Measurement("$BUNDLE${step}SumMs", sections.sumOf { it.durationNs } / NS_PER_MS)
                measurements += Measurement("$BUNDLE${step}WallMs", wall / NS_PER_MS)
                measurements += Measurement("$BUNDLE${step}Count", sections.size.toDouble())
            }
        }
        return measurements
    }

    private data class Section(val name: String, val startNs: Long, val durationNs: Long)

    private companion object {
        const val PREFIX = "PamNative."
        const val START = "PamNative.start."
        const val BUNDLE = "PamNative.bundle."

        /** `PamTrace.BUNDLE_*`, in the order an install reaches them. */
        val BUNDLE_STEPS = listOf(
            "manifest",
            "reuse",
            "index",
            "backpressure",
            "read",
            "inflate",
            "verify",
            "write",
            "plain",
            "drain",
            "activate",
            "inventory",
            "syncFiles",
            "syncDirectories",
            "seal",
        )
        const val NS_PER_MS = 1_000_000.0
        const val ACTIVITY_START = "activityStart"
        const val ACTIVITY_RESUME = "activityResume"

        /** The platform's, in the target process: same in every app. */
        val PLATFORM_STAGES = listOf("ActivityThreadMain", "bindApplication", ACTIVITY_START, ACTIVITY_RESUME)

        /** Stage name to slice name: platform slices keep theirs. */
        fun sliceName(stage: String) = when (stage) {
            in PLATFORM_STAGES -> stage
            "php.flush", "php.render", "engine.commit", "decode", "queue.batch", "mount" -> "$PREFIX$stage"
            else -> "$START$stage"
        }

        /** PAM Native's, in the order a cold start reaches them. */
        val PAM_STAGES = listOf(
            "bundleInstall",
            "onCreate",
            "library",
            "bundleResolve",
            "awaitBundle",
            "runtime",
            "php",
            "entry",
            "entryAutoload",
            "entryBootstrap",
            "bootViews",
            "bootComponents",
            "bootTheme",
            "bootScreens",
            "bootRoutes",
            "php.flush",
            "php.render",
            "engine.commit",
            "decode",
            "queue.batch",
            "mount",
            "reportFullyDrawn",
        )

        /**
         * Platform slices whose names changed across releases, and
         * `queue.batch`, an async slice (API 29+).
         */
        val OPTIONAL = setOf("ActivityThreadMain", ACTIVITY_START, ACTIVITY_RESUME, "queue.batch")

        // system_server's async slice for the launch: from the intent to the
        // first frame drawn (the end of a cold launch).
        fun launchQuery(packageName: String) = """
            SELECT s.ts AS ts, s.dur AS dur FROM slice s
            WHERE s.name = 'launching: $packageName' AND s.dur > 0
            ORDER BY s.ts LIMIT 1
        """.trimIndent()

        // Thread slices and process-scoped async slices of the target process.
        fun sliceQuery(packageName: String) = """
            SELECT s.name AS name, s.ts AS ts, s.dur AS dur
            FROM slice s
            LEFT JOIN thread_track tt ON s.track_id = tt.id
            LEFT JOIN thread t ON tt.utid = t.utid
            LEFT JOIN process_track pt ON s.track_id = pt.id
            JOIN process p ON p.upid = COALESCE(t.upid, pt.upid)
            WHERE (p.name = '$packageName' OR p.name GLOB '$packageName:*')
              AND (s.name GLOB '$PREFIX*' OR s.name IN (${PLATFORM_STAGES.joinToString { "'$it'" }}))
              AND s.dur > 0
            ORDER BY s.ts
        """.trimIndent()
    }
}
