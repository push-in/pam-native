package dev.pam.nativeapp.benchmark

import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.TraceMetric
import androidx.benchmark.traceprocessor.TraceProcessor

/**
 * Where a cold start of PAM Native spends its time until the first frame is
 * fully drawn (board #731). For every stage it reports, per iteration, when
 * the stage started (`PamNative.start.<stage>AtMs`) and how long it took
 * (`PamNative.start.<stage>Ms`), both from the start of `bindApplication`
 * (the first thing the new process runs), plus the time from there to the
 * end of `reportFullyDrawn()` (`PamNative.start.processToFullyDrawnMs`).
 * `StartupTimingMetric`'s `timeToFullDisplayMs` of the same iteration also
 * counts the launch before the process exists; `benchmarks/mobile/startup.py`
 * reads both and lays the stages out on the path to the first frame.
 *
 * Stages, by thread:
 * - main: `bindApplication` and `activityStart` (the platform's),
 *   `onCreate` (all of `PamActivity.onCreate`), the first `queue.batch`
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
 * An app without `PamNative.*` sections (the platform-native baseline)
 * reports nothing; a PAM app that misses a stage fails the iteration.
 */
@OptIn(ExperimentalMetricApi::class)
class PamStartupStagesMetric : TraceMetric() {
    override fun getMeasurements(
        captureInfo: CaptureInfo,
        traceSession: TraceProcessor.Session,
    ): List<Measurement> {
        val packageName = captureInfo.targetPackageName
        val slices = traceSession.query(sliceQuery(packageName))
            .map { row -> Section(row.string("name"), row.long("ts"), row.long("dur")) }
            .toList()
        if (slices.none { it.name.startsWith(PREFIX) }) return emptyList()

        val origin = slices.firstOrNull { it.name == BIND_APPLICATION }?.startNs
            ?: error("No bindApplication slice in the target process")
        // The first occurrence of each stage after the process started.
        val first = STAGES.associateWith { stage ->
            slices.firstOrNull { it.name == sliceName(stage) && it.startNs >= origin }
        }
        val missing = STAGES.filter { first[it] == null && it !in OPTIONAL }
        check(missing.isEmpty()) {
            "Cold-start trace sections missing for ${missing.joinToString()} " +
                "(found ${slices.map { it.name }.distinct().sorted().joinToString()})"
        }

        val measurements = mutableListOf<Measurement>()
        for (stage in STAGES) {
            val section = first[stage] ?: continue
            measurements += Measurement("${START}${stage}AtMs", (section.startNs - origin) / NS_PER_MS)
            measurements += Measurement("${START}${stage}Ms", section.durationNs / NS_PER_MS)
        }
        val fullyDrawn = first.getValue(FULLY_DRAWN)!!
        measurements += Measurement(
            "${START}processToFullyDrawnMs",
            (fullyDrawn.startNs + fullyDrawn.durationNs - origin) / NS_PER_MS,
        )
        return measurements
    }

    private data class Section(val name: String, val startNs: Long, val durationNs: Long)

    private companion object {
        const val PREFIX = "PamNative."
        const val START = "PamNative.start."
        const val NS_PER_MS = 1_000_000.0
        const val BIND_APPLICATION = "bindApplication"
        const val ACTIVITY_START = "activityStart"
        const val FULLY_DRAWN = "reportFullyDrawn"

        /** Stage name to slice name: platform slices keep theirs. */
        fun sliceName(stage: String) = when (stage) {
            BIND_APPLICATION, ACTIVITY_START -> stage
            "php.flush", "php.render", "engine.commit", "decode", "queue.batch", "mount" -> "$PREFIX$stage"
            else -> "$START$stage"
        }

        /** In the order a cold start reaches them. */
        val STAGES = listOf(
            BIND_APPLICATION,
            "bundleInstall",
            ACTIVITY_START,
            "onCreate",
            "library",
            "bundleResolve",
            "awaitBundle",
            "runtime",
            "php",
            "entry",
            "php.flush",
            "php.render",
            "engine.commit",
            "decode",
            "queue.batch",
            "mount",
            FULLY_DRAWN,
        )

        /**
         * `activityStart` is a platform slice whose name changed across
         * releases; `queue.batch` is an async slice (API 29+).
         */
        val OPTIONAL = setOf(ACTIVITY_START, "queue.batch")

        // Thread slices and process-scoped async slices of the target process.
        fun sliceQuery(packageName: String) = """
            SELECT s.name AS name, s.ts AS ts, s.dur AS dur
            FROM slice s
            LEFT JOIN thread_track tt ON s.track_id = tt.id
            LEFT JOIN thread t ON tt.utid = t.utid
            LEFT JOIN process_track pt ON s.track_id = pt.id
            JOIN process p ON p.upid = COALESCE(t.upid, pt.upid)
            WHERE (p.name = '$packageName' OR p.name GLOB '$packageName:*')
              AND (s.name GLOB '$PREFIX*' OR s.name IN ('$BIND_APPLICATION', '$ACTIVITY_START'))
              AND s.dur > 0
            ORDER BY s.ts
        """.trimIndent()
    }
}
