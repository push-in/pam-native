package dev.pam.nativeapp.benchmark

import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.TraceMetric
import androidx.benchmark.traceprocessor.TraceProcessor

/**
 * The last value of the `PamNative.php.*` counters that the Android bridge
 * writes while a trace records the app (PHP heap and OPcache memory, see
 * `trace_php_memory` in pam_android_bridge.cpp). Byte counters are reported
 * in KiB (`php<Name>Kb`), the script count as is. An app without the
 * counters (the platform-native one) reports none.
 */
@OptIn(ExperimentalMetricApi::class)
class PhpMemoryMetric : TraceMetric() {
    override fun getMeasurements(
        captureInfo: CaptureInfo,
        traceSession: TraceProcessor.Session,
    ): List<Measurement> {
        val packageName = captureInfo.targetPackageName.replace("'", "''")
        val rows = traceSession.query(
            """
            SELECT track.name AS counter_name, counter.value AS value, MAX(counter.ts)
            FROM counter
                JOIN process_counter_track AS track ON counter.track_id = track.id
                JOIN process USING (upid)
            WHERE (process.name = '$packageName' OR process.name LIKE '$packageName:%')
                AND track.name LIKE '$PREFIX%'
            GROUP BY counter_name
            """.trimIndent(),
        ).toList()
        return rows.map { row ->
            measurement(row.string("counter_name").removePrefix(PREFIX), row.double("value"))
        }.sortedBy { it.name }
    }

    companion object {
        const val PREFIX = "PamNative.php."

        /** `heapBytes` → `phpHeapKb` (KiB), `opcacheScripts` → `phpOpcacheScripts`. */
        fun measurement(counter: String, value: Double): Measurement {
            val name = counter.replaceFirstChar { it.uppercaseChar() }
            return if (name.endsWith("Bytes")) {
                Measurement("php${name.removeSuffix("Bytes")}Kb", value / 1024)
            } else {
                Measurement("php$name", value)
            }
        }
    }
}
