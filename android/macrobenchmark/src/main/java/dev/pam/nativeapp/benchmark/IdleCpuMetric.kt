package dev.pam.nativeapp.benchmark

import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.TraceMetric
import androidx.benchmark.traceprocessor.TraceProcessor
import androidx.test.platform.app.InstrumentationRegistry
import java.io.File

/**
 * CPU the app uses while its screen sits untouched (board #1076, the #702
 * target "idle CPU and battery ≈ 0, no background work").
 *
 * The window is the [WINDOW_SECTION] trace section that
 * `PamNativeBenchmark.idleCpu` opens in the benchmark process around its
 * sleep (Macrobenchmark traces the benchmark package as well as the target).
 * From the kernel's scheduler slices (`sched`, the atrace `sched` tag of
 * Macrobenchmark's Perfetto config), for every thread of the app clipped to
 * the window, it reports per iteration:
 * - `idleCpuMs`: CPU time of all the app's threads;
 * - `idleWakeups`: how many times a thread of the app was put on a CPU (a
 *   slice that starts inside the window: a wakeup, or a preempted thread
 *   resuming, which an idle app does not do);
 * - `idleMainThreadWakeups`: the same for the main thread, where a polling
 *   loop or a repeating animation shows first.
 *
 * Each iteration also saves the split by thread as
 * `idleCpu-<n>-threads.tsv` (`benchmarks/mobile/idle_cpu.py` reads it), so a
 * difference with the platform-native app names its thread.
 */
@OptIn(ExperimentalMetricApi::class)
class IdleCpuMetric : TraceMetric() {
    private var iteration = 0

    override fun getMeasurements(
        captureInfo: CaptureInfo,
        traceSession: TraceProcessor.Session,
    ): List<Measurement> {
        val window = traceSession.query(windowQuery())
            .map { row -> row.long("ts") to row.long("dur") }
            .toList()
        check(window.size == 1 && window[0].second > 0) {
            "Expected one $WINDOW_SECTION section in the trace, found ${window.size}: " +
                "the benchmark process is not traced, or idleCpu did not open it"
        }
        val (start, duration) = window[0]
        val threads = traceSession.query(threadQuery(captureInfo.targetPackageName, start, start + duration))
            .map { row ->
                ThreadUse(
                    tid = row.long("tid"),
                    name = row.nullableString("thread") ?: "",
                    main = row.long("main") == 1L,
                    cpuNs = row.long("cpu_ns"),
                    runs = row.long("runs"),
                )
            }
            .toList()
        writeThreads(threads, duration)
        return listOf(
            Measurement("idleCpuMs", threads.sumOf { it.cpuNs } / NS_PER_MS),
            Measurement("idleWakeups", threads.sumOf { it.runs }.toDouble()),
            Measurement("idleMainThreadWakeups", threads.filter { it.main }.sumOf { it.runs }.toDouble()),
        )
    }

    private fun writeThreads(threads: List<ThreadUse>, windowNs: Long) {
        val name = "idleCpu-${iteration++}-threads.tsv"
        val directory = InstrumentationRegistry.getArguments().getString("additionalTestOutputDir") ?: return
        val lines = buildList {
            add("# window_ms\t${windowNs / NS_PER_MS}")
            add("tid\tthread\tmain\tcpu_ms\truns")
            for (thread in threads.sortedByDescending { it.cpuNs }) {
                val threadName = thread.name.replace('\t', ' ').replace('\n', ' ')
                add("${thread.tid}\t$threadName\t${if (thread.main) 1 else 0}\t${thread.cpuNs / NS_PER_MS}\t${thread.runs}")
            }
        }
        File(directory, name).writeText(lines.joinToString("\n", postfix = "\n"))
    }

    private data class ThreadUse(
        val tid: Long,
        val name: String,
        val main: Boolean,
        val cpuNs: Long,
        val runs: Long,
    )

    companion object {
        const val WINDOW_SECTION = "PamBenchmark.idleWindow"
        private const val NS_PER_MS = 1_000_000.0

        private fun windowQuery() = """
            SELECT ts, dur FROM slice WHERE name = '$WINDOW_SECTION'
        """.trimIndent()

        /**
         * One row per thread of the app that ran in [start, end). A slice still
         * running when the trace stops has a negative `dur`: it runs to the
         * end of the window.
         */
        private fun threadQuery(packageName: String, start: Long, end: Long): String {
            val name = packageName.replace("'", "''")
            return """
                WITH runs AS (
                    SELECT sched.utid, sched.ts,
                        CASE WHEN sched.dur < 0 THEN $end ELSE sched.ts + sched.dur END AS ends
                    FROM sched
                    WHERE sched.ts < $end
                )
                SELECT thread.tid, thread.name AS thread, thread.tid = process.pid AS main,
                    SUM(MIN(runs.ends, $end) - MAX(runs.ts, $start)) AS cpu_ns,
                    SUM(runs.ts >= $start) AS runs
                FROM runs
                    JOIN thread USING (utid)
                    JOIN process USING (upid)
                WHERE runs.ends > $start
                    AND (process.name = '$name' OR process.name LIKE '$name:%')
                GROUP BY runs.utid
            """.trimIndent()
        }
    }
}
