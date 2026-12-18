package dev.pam.nativeapp.benchmark

import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.TraceMetric
import androidx.benchmark.traceprocessor.TraceProcessor

/**
 * Where one PHP state update spends its time (board #730): every
 * `PamNative.*` trace section of the target process, per stage, as sampled
 * metrics in milliseconds (`PamNative.<stage>Ms`, one sample per section),
 * plus a count per stage (`PamNative.<stage>Count`), the interval between
 * consecutive module results that PHP handled (`PamNative.resultIntervalMs`:
 * one timer tick of the stream to the next) and the bytes of each commit
 * (`PamNative.frameBytes` from PHP, `PamNative.batchBytes` to the host).
 * Over the stream (first to last module result, `PamNative.streamWindowMs`)
 * it also sums how long the PHP worker, the main thread and the
 * RenderThread were running and runnable (waiting for a CPU):
 * `PamNative.thread.<role>RunningMs` / `RunnableMs`. A busy CPU shows up as
 * runnable time, which no section of the app can show. `PamNative.thread.
 * mainInFrameMs` is the time the main thread spent inside
 * `Choreographer#doFrame` (where a timer or a batch posted to it waits).
 *
 * The sections come from the Android bridge (C: `php.*`, `engine.commit`,
 * `queue.event`/`queue.result`), the SDK (`php.detect`/`render`/`theme`/
 * `encode`, nested in `php.flush`) and the host (Kotlin: `timer`, `decode`,
 * `queue.batch`, `mount`). `benchmarks/mobile/stages.py` reads the result.
 *
 * An app without any `PamNative.*` section (the platform-native baseline)
 * reports nothing; a PAM app that misses a stage fails the iteration, since
 * the stage table would silently leave it out.
 */
@OptIn(ExperimentalMetricApi::class)
class PamUpdateStagesMetric : TraceMetric() {
    override fun getMeasurements(
        captureInfo: CaptureInfo,
        traceSession: TraceProcessor.Session,
    ): List<Measurement> {
        val packageName = captureInfo.targetPackageName
        val slices = traceSession.query(sliceQuery(packageName))
            .map { row -> Section(row.string("name"), row.long("ts"), row.long("dur")) }
            .toList()
        if (slices.isEmpty()) return emptyList()

        val byStage = slices.groupBy { it.name.removePrefix(PREFIX) }
        val missing = SAMPLED_STAGES.filter { byStage[it].isNullOrEmpty() }
        check(missing.isEmpty()) {
            "PamNative trace sections missing for ${missing.joinToString()} " +
                "(found ${byStage.keys.sorted().joinToString()})"
        }

        val measurements = mutableListOf<Measurement>()
        for (stage in COUNTED_STAGES) {
            val sections = byStage[stage].orEmpty()
            measurements += Measurement("$PREFIX${stage}Count", sections.size.toDouble())
            if (stage in SAMPLED_STAGES || stage == THEME && sections.isNotEmpty()) {
                measurements += Measurement("$PREFIX${stage}Ms", sections.map { it.durationNs / NS_PER_MS })
            }
        }
        val results = byStage.getValue("php.result").map { it.startNs }.sorted()
        check(results.size >= 2) { "Fewer than two module results: no interval between updates" }
        measurements += Measurement(
            "${PREFIX}resultIntervalMs",
            results.zipWithNext { previous, next -> (next - previous) / NS_PER_MS },
        )

        val counters = traceSession.query(counterQuery(packageName))
            .groupBy({ it.string("name") }, { it.double("value") })
        for (counter in COUNTERS) {
            val values = counters[counter].orEmpty()
            check(values.isNotEmpty()) { "No $counter counter in the trace" }
            measurements += Measurement(counter, values)
        }

        val window = results.first() to results.last()
        measurements += Measurement("${PREFIX}streamWindowMs", (window.second - window.first) / NS_PER_MS)
        val states = traceSession.query(threadStateQuery(packageName, window.first, window.second))
            .associate { row -> (row.string("role") to row.string("kind")) to row.long("dur") }
        for (role in THREAD_ROLES) {
            for (kind in listOf("running", "runnable")) {
                val nanos = states[role to kind] ?: 0L
                measurements += Measurement(
                    "${PREFIX}thread.$role${kind.replaceFirstChar(Char::uppercaseChar)}Ms",
                    nanos / NS_PER_MS,
                )
            }
        }
        val inFrame = traceSession.query(mainInFrameQuery(packageName, window.first, window.second))
            .firstOrNull()?.nullableLong("dur") ?: 0L
        measurements += Measurement("${PREFIX}thread.mainInFrameMs", inFrame / NS_PER_MS)
        return measurements
    }

    private data class Section(val name: String, val startNs: Long, val durationNs: Long)

    private companion object {
        const val PREFIX = "PamNative."
        const val NS_PER_MS = 1_000_000.0

        /** Present in every PHP state update (async ones need API 29+). */
        val SAMPLED_STAGES = listOf(
            "timer",
            "queue.result",
            "php.result",
            "php.flush",
            "php.detect",
            "php.render",
            "php.encode",
            "engine.commit",
            "decode",
            "queue.batch",
            "mount",
        )

        /** Only in apps with a theme (the showcase has one): sampled when present. */
        const val THEME = "php.theme"

        /** Also counted: sections a given update may not have (no theme, no input). */
        val COUNTED_STAGES = SAMPLED_STAGES + listOf(THEME, "php.event", "queue.event")

        val COUNTERS = listOf("PamNative.frameBytes", "PamNative.batchBytes")

        val THREAD_ROLES = listOf("worker", "main", "renderThread", "timers")

        // Thread slices (begin/endSection) and process-scoped async slices
        // (begin/endAsyncSection) of the target process. Async slices that
        // never ended (a cancelled timer) have dur = -1 and are left out.
        fun sliceQuery(packageName: String) = """
            SELECT s.name AS name, s.ts AS ts, s.dur AS dur
            FROM slice s
            LEFT JOIN thread_track tt ON s.track_id = tt.id
            LEFT JOIN thread t ON tt.utid = t.utid
            LEFT JOIN process_track pt ON s.track_id = pt.id
            JOIN process p ON p.upid = COALESCE(t.upid, pt.upid)
            WHERE (p.name = '$packageName' OR p.name GLOB '$packageName:*')
              AND s.name GLOB '$PREFIX*'
              AND s.dur > 0
            ORDER BY s.ts
        """.trimIndent()

        fun processFilter(packageName: String) = "(p.name = '$packageName' OR p.name GLOB '$packageName:*')"

        // The worker is the thread that ran the render passes; the main
        // thread has tid = pid; timers fire on `pam-timers` (TimersModule). States are clipped to [start, end].
        fun threadStateQuery(packageName: String, start: Long, end: Long) = """
            WITH roles AS (
                SELECT DISTINCT tt.utid AS utid, 'worker' AS role
                FROM slice s JOIN thread_track tt ON s.track_id = tt.id
                JOIN thread t ON tt.utid = t.utid JOIN process p ON p.upid = t.upid
                WHERE s.name = '${PREFIX}php.flush' AND ${processFilter(packageName)}
                UNION ALL
                SELECT t.utid, 'main' FROM thread t JOIN process p ON p.upid = t.upid
                WHERE t.tid = p.pid AND ${processFilter(packageName)}
                UNION ALL
                SELECT t.utid, 'renderThread' FROM thread t JOIN process p ON p.upid = t.upid
                WHERE t.name = 'RenderThread' AND ${processFilter(packageName)}
                UNION ALL
                SELECT t.utid, 'timers' FROM thread t JOIN process p ON p.upid = t.upid
                WHERE t.name = 'pam-timers' AND ${processFilter(packageName)}
            )
            SELECT r.role AS role,
                CASE WHEN ts.state = 'Running' THEN 'running'
                     WHEN ts.state IN ('R', 'R+') THEN 'runnable'
                     ELSE 'other' END AS kind,
                SUM(MIN(ts.ts + ts.dur, $end) - MAX(ts.ts, $start)) AS dur
            FROM thread_state ts JOIN roles r ON ts.utid = r.utid
            WHERE ts.dur > 0 AND ts.ts < $end AND ts.ts + ts.dur > $start
            GROUP BY r.role, kind
        """.trimIndent()

        fun mainInFrameQuery(packageName: String, start: Long, end: Long) = """
            SELECT SUM(MIN(s.ts + s.dur, $end) - MAX(s.ts, $start)) AS dur
            FROM slice s JOIN thread_track tt ON s.track_id = tt.id
            JOIN thread t ON tt.utid = t.utid JOIN process p ON p.upid = t.upid
            WHERE t.tid = p.pid AND ${processFilter(packageName)}
              AND s.depth = 0 AND s.name GLOB 'Choreographer#doFrame*'
              AND s.dur > 0 AND s.ts < $end AND s.ts + s.dur > $start
        """.trimIndent()

        fun counterQuery(packageName: String) = """
            SELECT ct.name AS name, c.value AS value
            FROM counter c
            JOIN process_counter_track ct ON c.track_id = ct.id
            JOIN process p ON p.upid = ct.upid
            WHERE (p.name = '$packageName' OR p.name GLOB '$packageName:*')
              AND ct.name IN (${COUNTERS.joinToString { "'$it'" }})
            ORDER BY c.ts
        """.trimIndent()
    }
}
