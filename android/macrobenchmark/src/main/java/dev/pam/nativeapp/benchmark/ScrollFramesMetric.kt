package dev.pam.nativeapp.benchmark

import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.TraceMetric
import androidx.benchmark.traceprocessor.TraceProcessor
import androidx.test.platform.app.InstrumentationRegistry
import java.io.File

/**
 * What the frames of a scroll were spent on, frame by frame (board #1138,
 * the #702 targets "% of late frames and frame time p99 equal to native").
 *
 * `FrameTimingMetric` says how late the slow frames were, not why. For every
 * frame of the app in Perfetto's FrameTimeline (`actual_frame_timeline_slice`)
 * this metric saves, per iteration, `<scenario>-<n>-frames.tsv`
 * (`benchmarks/mobile/scroll_frames.py` reads it):
 *
 * - `F` rows: the frame's token, how far it ended past its deadline (the
 *   `frameOverrunMs` of `FrameTimingMetric`), its duration and the jank types
 *   SurfaceFlinger gave it;
 * - `S` rows: the self time of every trace section under the frame's
 *   `Choreographer#doFrame <token>` (main thread) and `DrawFrames <token>`
 *   (RenderThread), summed by name. Self times add up to the two root
 *   sections, so nothing is counted twice;
 * - `T` rows: the scheduler states (Running, R, R+, S, D) of the main thread
 *   and the RenderThread inside the frame, which tell CPU contention from
 *   waiting.
 *
 * Reported per iteration, from the jank types: `frameBufferStuffingPercent`
 * (the app queued frames faster than SurfaceFlinger presented them, so a
 * frame is late without being slow) and `frameAppDeadlineMissedPercent`.
 */
@OptIn(ExperimentalMetricApi::class)
class ScrollFramesMetric(private val scenario: String) : TraceMetric() {
    private var iteration = 0

    override fun getMeasurements(
        captureInfo: CaptureInfo,
        traceSession: TraceProcessor.Session,
    ): List<Measurement> {
        val app = captureInfo.targetPackageName.replace("'", "''")
        val frames = traceSession.query(framesQuery(app))
            .map { row ->
                Frame(
                    token = row.long("token"),
                    overrunNs = row.long("overrun"),
                    durationNs = row.long("dur"),
                    jankType = row.nullableString("jank_type") ?: "",
                )
            }
            .toList()
        check(frames.isNotEmpty()) {
            "No frame of $app in the FrameTimeline of the $scenario trace"
        }
        val sections = traceSession.query(sectionsQuery(app))
            .map { row -> Row(row.long("token"), row.string("role"), row.nullableString("name") ?: "", row.long("ns")) }
            .toList()
        val states = traceSession.query(statesQuery(app))
            .map { row -> Row(row.long("token"), row.string("role"), row.nullableString("state") ?: "", row.long("ns")) }
            .toList()
        writeFrames(frames, sections, states)
        return listOf(
            Measurement("frameBufferStuffingPercent", percent(frames) { BUFFER_STUFFING in it.jankTypes }),
            Measurement("frameAppDeadlineMissedPercent", percent(frames) { APP_DEADLINE_MISSED in it.jankTypes }),
        )
    }

    private fun percent(frames: List<Frame>, predicate: (Frame) -> Boolean): Double =
        100.0 * frames.count(predicate) / frames.size

    private fun writeFrames(frames: List<Frame>, sections: List<Row>, states: List<Row>) {
        val name = "$scenario-${iteration++}-frames.tsv"
        val directory = InstrumentationRegistry.getArguments().getString("additionalTestOutputDir") ?: return
        val lines = buildList {
            add("# F\ttoken\toverrun_ms\tdur_ms\tjank_type")
            add("# S\ttoken\trole\tself_ms\tsection")
            add("# T\ttoken\trole\tstate\tms")
            for (frame in frames) {
                add("F\t${frame.token}\t${ms(frame.overrunNs)}\t${ms(frame.durationNs)}\t${clean(frame.jankType)}")
            }
            for (row in sections) add("S\t${row.token}\t${row.role}\t${ms(row.ns)}\t${clean(row.name)}")
            for (row in states) add("T\t${row.token}\t${row.role}\t${clean(row.name)}\t${ms(row.ns)}")
        }
        File(directory, name).writeText(lines.joinToString("\n", postfix = "\n"))
    }

    private class Frame(val token: Long, val overrunNs: Long, val durationNs: Long, val jankType: String) {
        val jankTypes: Set<String> = jankType.split(',').map { it.trim() }.toSet()
    }

    private class Row(val token: Long, val role: String, val name: String, val ns: Long)

    companion object {
        private const val BUFFER_STUFFING = "Buffer Stuffing"
        private const val APP_DEADLINE_MISSED = "App Deadline Missed"

        private fun ms(ns: Long): String = "%.4f".format(java.util.Locale.ROOT, ns / 1_000_000.0)

        private fun clean(text: String): String = text.replace('\t', ' ').replace('\n', ' ')

        private fun app(packageName: String) =
            "(process.name = '$packageName' OR process.name GLOB '$packageName:*')"

        /** Overrun as `FrameTimingMetric` computes it: actual end minus expected end. */
        fun framesQuery(packageName: String) = """
            SELECT CAST(a.name AS INT) AS token, a.dur,
                (a.ts + a.dur) - (e.ts + e.dur) AS overrun, a.jank_type
            FROM actual_frame_timeline_slice a
                JOIN expected_frame_timeline_slice e ON e.upid = a.upid AND e.name = a.name
                JOIN process ON process.upid = a.upid
            WHERE ${app(packageName)} AND a.dur > 0
            ORDER BY a.ts
        """.trimIndent()

        /**
         * Self time (duration minus the duration of the direct children) of the
         * two root sections of every frame and of everything under them.
         */
        fun sectionsQuery(packageName: String) = """
            WITH roots AS (
                SELECT s.id, CAST(substr(s.name, instr(s.name, ' ') + 1) AS INT) AS token,
                    CASE WHEN s.name GLOB 'DrawFrames *' THEN 'render' ELSE 'main' END AS role
                FROM slice s
                    JOIN thread_track tt ON tt.id = s.track_id
                    JOIN thread USING (utid)
                    JOIN process USING (upid)
                WHERE (s.name GLOB 'Choreographer#doFrame [0-9]*' OR s.name GLOB 'DrawFrames [0-9]*')
                    AND ${app(packageName)}
            ),
            nodes AS (
                SELECT r.token, r.role, s.id, s.name, s.dur FROM roots r JOIN slice s ON s.id = r.id
                UNION ALL
                SELECT r.token, r.role, d.id, d.name, d.dur FROM roots r JOIN descendant_slice(r.id) d
            )
            SELECT n.token, n.role, n.name,
                SUM(n.dur - COALESCE(
                    (SELECT SUM(c.dur) FROM slice c WHERE c.parent_id = n.id AND c.dur > 0), 0
                )) AS ns
            FROM nodes n
            WHERE n.dur > 0
            GROUP BY n.token, n.role, n.name
        """.trimIndent()

        /** Scheduler states of the main thread and the RenderThread, clipped to each frame. */
        fun statesQuery(packageName: String) = """
            WITH frames AS (
                SELECT CAST(a.name AS INT) AS token, a.ts, a.ts + a.dur AS ends, a.upid
                FROM actual_frame_timeline_slice a JOIN process ON process.upid = a.upid
                WHERE ${app(packageName)} AND a.dur > 0
            ),
            threads AS (
                SELECT thread.utid, thread.upid,
                    CASE WHEN thread.tid = process.pid THEN 'main' ELSE 'render' END AS role
                FROM thread JOIN process USING (upid)
                WHERE ${app(packageName)} AND (thread.tid = process.pid OR thread.name = 'RenderThread')
            )
            SELECT f.token, th.role, ts.state,
                SUM(MIN(ts.ts + ts.dur, f.ends) - MAX(ts.ts, f.ts)) AS ns
            FROM frames f
                JOIN threads th ON th.upid = f.upid
                JOIN thread_state ts ON ts.utid = th.utid
                    AND ts.ts < f.ends AND ts.ts + ts.dur > f.ts AND ts.dur > 0
            GROUP BY f.token, th.role, ts.state
        """.trimIndent()
    }
}
