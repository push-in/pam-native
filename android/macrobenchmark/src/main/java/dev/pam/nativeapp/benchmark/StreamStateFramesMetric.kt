package dev.pam.nativeapp.benchmark

import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.TraceMetric
import androidx.benchmark.traceprocessor.TraceProcessor

/**
 * How many of the frames a state stream drew showed a new state (board
 * #1057), measured the same way in both apps of the contract:
 *
 * - a frame is a `traversal` of the app's main thread (the views were
 *   measured, laid out and drawn);
 * - a new state is a marker section that ended before that traversal and
 *   after the previous one: `PamNative.mount` in PAM Native (the host
 *   applied a PHP batch to its views) and `PamBench.state` in the
 *   platform-native app (Compose applied a recomposition that read a new
 *   value of the stream, `benchmarks/baseline/android/contract`).
 *
 * Only the stream counts: from the first marker to the frame that drew the
 * last one, so the frames of the tap before it and of the idle screen after
 * it stay out. Reported per iteration: `streamFrames`, `streamNewStateFrames`
 * and `streamNewStatePerFrame` (their ratio: 1 when every frame showed a
 * state the previous frame did not have).
 */
@OptIn(ExperimentalMetricApi::class)
class StreamStateFramesMetric : TraceMetric() {
    override fun getMeasurements(
        captureInfo: CaptureInfo,
        traceSession: TraceProcessor.Session,
    ): List<Measurement> {
        val packageName = captureInfo.targetPackageName.replace("'", "''")
        val row = traceSession.query(query(packageName)).firstOrNull()
        val frames = row?.nullableLong("frames") ?: 0L
        val newState = row?.nullableLong("new_state_frames") ?: 0L
        check(frames > 0L) {
            "No frame drawn between the first and the last state of the stream " +
                "(markers: ${MARKERS.joinToString()})"
        }
        return listOf(
            Measurement("streamFrames", frames.toDouble()),
            Measurement("streamNewStateFrames", newState.toDouble()),
            Measurement("streamNewStatePerFrame", newState.toDouble() / frames),
        )
    }

    companion object {
        val MARKERS = listOf("PamNative.mount", "PamBench.state")

        fun query(packageName: String) = """
            WITH app AS (
                SELECT upid, pid FROM process
                WHERE name = '$packageName' OR name GLOB '$packageName:*'
            ),
            markers AS (
                SELECT s.ts AS ts, s.ts + s.dur AS ended
                FROM slice s JOIN thread_track tt ON s.track_id = tt.id
                JOIN thread t ON tt.utid = t.utid JOIN app ON t.upid = app.upid
                WHERE s.name IN (${MARKERS.joinToString { "'$it'" }}) AND s.dur >= 0
            ),
            traversals AS (
                SELECT s.ts AS ts
                FROM slice s JOIN thread_track tt ON s.track_id = tt.id
                JOIN thread t ON tt.utid = t.utid JOIN app ON t.upid = app.upid
                WHERE t.tid = app.pid AND s.name = 'traversal'
            ),
            stream AS (
                SELECT MIN(ts) AS first_marker, MAX(ended) AS last_marker FROM markers
            ),
            last_frame AS (
                SELECT MIN(traversals.ts) AS ts FROM traversals, stream
                WHERE traversals.ts >= stream.last_marker
            ),
            frames AS (
                SELECT ts, LAG(ts) OVER (ORDER BY ts) AS previous
                FROM traversals
                WHERE ts > (SELECT first_marker FROM stream)
                  AND ts <= (SELECT ts FROM last_frame)
            )
            SELECT COUNT(*) AS frames,
                SUM(EXISTS (
                    SELECT 1 FROM markers m
                    WHERE m.ended <= frames.ts
                      AND m.ended > COALESCE(frames.previous, (SELECT first_marker FROM stream) - 1)
                )) AS new_state_frames
            FROM frames
        """.trimIndent()
    }
}
