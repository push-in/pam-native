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
 *   `bundleResolve` (embedded or OTA entry), and inside it, only with an
 *   active OTA update, `otaDigest` (SHA-256 of `active.bundle`) and
 *   `otaSlot` (completion check of its extracted release);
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
 * Inside `onCreate` (board #1198), each `PamNative.create.<step>` section
 * (`PamNative.create.<step>Ms`, zero when absent): the steps of
 * `PamActivity.onCreate`, one after the other. Inside the first `mount`, the
 * renderer's commit sections right under it (`PamNative.mount.<step>Ms`:
 * `PamCommit.mutations`, `slicedMount`, `lists`, `layout`).
 *
 * For any app (board #1198), the render thread's way to the first frame:
 * the window's `setSurface` (`PamNative.render.setSurfaceAtMs`/`…Ms`) and the
 * first `DrawFrames` after it (`PamNative.render.drawAtMs`/`…Ms`).
 *
 * Inside `bindApplication` (board #1096), for any app, the main thread's
 * time by scheduler state (`PamNative.bind.<state>Ms`: running, waiting for
 * a CPU, in uninterruptible sleep, the disk reads of page faults on the APK
 * and its oat files, and sleeping) and the platform's own sections in it
 * (`PamNative.bind.<section>Ms`, zero when absent): the dex files opened
 * from their oat files (`OpenDexFilesFromOat`, and `GetBestInfo`, the oat
 * file status check inside it), the Jetpack App Startup initializers
 * (`Startup`), `makeApplication`, the graphics setup and the resources. The
 * same states are reported inside `OpenDexFilesFromOat`
 * (`PamNative.bind.openDex<State>Ms`).
 *
 * An app without `PamNative.*` sections (the platform-native baseline)
 * reports only the launch, the platform stages and the bind; a PAM app that
 * misses a stage fails the iteration.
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
        measurements += bindMeasurements(traceSession, packageName, launch.startNs)
        measurements += renderMeasurements(traceSession, packageName, launch)
        if (pam) {
            measurements += installMeasurements(traceSession, packageName, launch.startNs)
            slices.firstOrNull { it.name == "${RENDER}warmup" }?.let { warmup ->
                measurements += Measurement("${RENDER}warmupAtMs", (warmup.startNs - launch.startNs) / NS_PER_MS)
                measurements += Measurement("${RENDER}warmupMs", warmup.durationNs / NS_PER_MS)
            }
            for (step in CREATE_STEPS) {
                val section = slices.firstOrNull { it.name == "$CREATE$step" }
                measurements += Measurement("$CREATE${step}Ms", (section?.durationNs ?: 0L) / NS_PER_MS)
            }
            first["mount"]?.let { mount ->
                val steps = traceSession.query(mountStepsQuery(packageName, mount.startNs))
                    .map { row -> row.string("name") to row.long("dur") }
                    .toList()
                for (step in MOUNT_STEPS) {
                    val ns = steps.filter { (name, _) -> name == "$COMMIT$step" }.sumOf { it.second }
                    measurements += Measurement("$MOUNT$step" + "Ms", ns / NS_PER_MS)
                }
            }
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

    /**
     * The render thread's way to the launch's first frame (board #1198), for
     * any app: the last `setSurface` that ends before the first `DrawFrames`
     * (the window's EGL surface and context) and that `DrawFrames`. The gap
     * between them is the main thread recording the frame after the surface
     * was ready. Nothing when the trace has no `DrawFrames` in the launch.
     */
    private fun renderMeasurements(
        traceSession: TraceProcessor.Session,
        packageName: String,
        launch: Section,
    ): List<Measurement> {
        val sections = traceSession.query(renderQuery(packageName, launch.startNs, launch.startNs + launch.durationNs))
            .map { row -> Section(row.string("name"), row.long("ts"), row.long("dur")) }
            .toList()
        val draw = sections.firstOrNull { it.name.startsWith("DrawFrame") } ?: return emptyList()
        val surface = sections.lastOrNull { it.name == "setSurface" && it.startNs + it.durationNs <= draw.startNs }
            ?: return emptyList()
        return listOf(
            Measurement("${RENDER}setSurfaceAtMs", (surface.startNs - launch.startNs) / NS_PER_MS),
            Measurement("${RENDER}setSurfaceMs", surface.durationNs / NS_PER_MS),
            Measurement("${RENDER}drawAtMs", (draw.startNs - launch.startNs) / NS_PER_MS),
            Measurement("${RENDER}drawMs", draw.durationNs / NS_PER_MS),
        )
    }

    private fun bindMeasurements(
        traceSession: TraceProcessor.Session,
        packageName: String,
        launchStartNs: Long,
    ): List<Measurement> {
        val bind = traceSession.query(bindQuery(packageName, launchStartNs))
            .map { row -> Bind(row.long("id"), row.long("ts"), row.long("dur"), row.long("utid")) }
            .firstOrNull() ?: return emptyList()
        val sections = traceSession.query(bindSectionsQuery(bind.id))
            .map { row -> row.string("name") to Section(row.string("name"), row.long("ts"), row.long("dur")) }
            .toList()
        val measurements = mutableListOf<Measurement>()
        for ((section, glob) in BIND_SECTIONS) {
            val found = sections.filter { (name, _) -> globMatches(glob, name) }.map { it.second }
            measurements += Measurement("$BIND${section}Ms", found.sumOf { it.durationNs } / NS_PER_MS)
        }
        measurements += threadStates(traceSession, bind.utid, listOf(bind.startNs to bind.durationNs), "")
        val openDex = sections.filter { (name, _) -> globMatches(OPEN_DEX_GLOB, name) }.map { it.second }
        measurements += threadStates(traceSession, bind.utid, openDex.map { it.startNs to it.durationNs }, "openDex")
        return measurements
    }

    /**
     * Inside `bundleInstall` (board #1107): every install thread's time by
     * scheduler state, summed per role (the threads are told apart by the
     * sections they run, their names are truncated alike to 15 characters),
     * and how busy the CPUs were.
     */
    private fun installMeasurements(
        traceSession: TraceProcessor.Session,
        packageName: String,
        launchStartNs: Long,
    ): List<Measurement> {
        val threads = traceSession.query(threadSlicesQuery(packageName, launchStartNs))
            .map { row -> Triple(row.string("name"), row.long("utid"), row.long("ts") to row.long("dur")) }
            .toList()
        val install = threads.firstOrNull { it.first == "${START}bundleInstall" } ?: return emptyList()
        val (startNs, durationNs) = install.third
        val window = listOf(startNs to durationNs)
        val measurements = mutableListOf<Measurement>()
        for ((role, section) in INSTALL_ROLES) {
            val utids = threads.filter { it.first == section }.map { it.second }.distinct()
            measurements += Measurement("${INSTALL}${role}Threads", utids.size.toDouble())
            val totals = THREAD_STATES.keys.associateWith { 0L }.toMutableMap()
            for (utid in utids) {
                traceSession.query(threadStateQuery(utid, startNs, startNs + durationNs)).forEach { row ->
                    val state = stateGroup(row.string("state"))
                    totals[state] = totals.getValue(state) + row.long("dur")
                }
            }
            totals.forEach { (state, ns) ->
                measurements += Measurement("$INSTALL$role${state.replaceFirstChar { it.uppercase() }}Ms", ns / NS_PER_MS)
            }
        }
        val cpus = traceSession.query(CPU_COUNT_QUERY).map { it.long("cpus") }.firstOrNull() ?: 0L
        val busy = traceSession.query(busyQuery(startNs, startNs + durationNs, null)).map { it.long("busy") }.firstOrNull() ?: 0L
        val app = traceSession.query(busyQuery(startNs, startNs + durationNs, packageName))
            .map { it.long("busy") }.firstOrNull() ?: 0L
        measurements += Measurement("${INSTALL}cpus", cpus.toDouble())
        measurements += Measurement("${INSTALL}cpuBusyMs", busy / NS_PER_MS)
        measurements += Measurement("${INSTALL}cpuAppMs", app / NS_PER_MS)
        val groups = traceSession.query(cpuGroupsQuery(startNs, startNs + durationNs, packageName))
            .associate { it.string("grp") to it.long("busy") }
        for (group in CPU_GROUPS) {
            measurements += Measurement("${INSTALL}cpu${group.replaceFirstChar { it.uppercase() }}Ms", (groups[group] ?: 0L) / NS_PER_MS)
        }
        measurements += Measurement("${INSTALL}windowMs", durationNs / NS_PER_MS)
        return measurements
    }

    private fun threadStates(
        traceSession: TraceProcessor.Session,
        utid: Long,
        windows: List<Pair<Long, Long>>,
        prefix: String,
    ): List<Measurement> {
        val totals = THREAD_STATES.keys.associateWith { 0L }.toMutableMap()
        for ((startNs, durationNs) in windows) {
            traceSession.query(threadStateQuery(utid, startNs, startNs + durationNs)).forEach { row ->
                val state = stateGroup(row.string("state"))
                totals[state] = totals.getValue(state) + row.long("dur")
            }
        }
        return totals.map { (state, ns) ->
            val name = if (prefix.isEmpty()) state else prefix + state.replaceFirstChar { it.uppercase() }
            Measurement("$BIND${name}Ms", ns / NS_PER_MS)
        }
    }

    private data class Section(val name: String, val startNs: Long, val durationNs: Long)

    private data class Bind(val id: Long, val startNs: Long, val durationNs: Long, val utid: Long)

    private companion object {
        const val PREFIX = "PamNative."
        const val START = "PamNative.start."
        const val BUNDLE = "PamNative.bundle."
        const val BIND = "PamNative.bind."
        const val OPEN_DEX_GLOB = "OpenDexFilesFromOat*"
        const val INSTALL = "PamNative.install."
        const val CREATE = "PamNative.create."
        const val RENDER = "PamNative.render."

        // setSurface and DrawFrames (DrawFrame on older releases) of the
        // target process's RenderThread in [start, end).
        fun renderQuery(packageName: String, startNs: Long, endNs: Long) = """
            SELECT s.name AS name, s.ts AS ts, s.dur AS dur
            FROM slice s
            JOIN thread_track tt ON s.track_id = tt.id
            JOIN thread t ON tt.utid = t.utid
            JOIN process p ON t.upid = p.upid
            WHERE (p.name = '$packageName' OR p.name GLOB '$packageName:*')
              AND t.name = 'RenderThread' AND s.depth = 0 AND s.dur > 0
              AND s.ts >= $startNs AND s.ts < $endNs
              AND (s.name = 'setSurface' OR s.name GLOB 'DrawFrame*')
            ORDER BY s.ts
        """.trimIndent()
        const val MOUNT = "PamNative.mount."
        const val COMMIT = "PamCommit."

        /** `PamTrace.CREATE_*`, in the order `PamActivity.onCreate` runs them (board #1198). */
        val CREATE_STEPS = listOf(
            "prepare",
            "theme",
            "appearance",
            "views",
            "runtime",
            "modules",
            "window",
            "content",
            "callbacks",
        )

        /** `PamCommit.*` sections of the renderer's commit, in the order it runs them. */
        val MOUNT_STEPS = listOf("mutations", "slicedMount", "lists", "layout")

        // The renderer's commit sections right under the first mount (the
        // `PamNative.mount` slice of the target process that starts at mountStartNs).
        fun mountStepsQuery(packageName: String, mountStartNs: Long) = """
            SELECT d.name AS name, d.dur AS dur
            FROM slice m
            JOIN thread_track tt ON m.track_id = tt.id
            JOIN thread t ON tt.utid = t.utid
            JOIN process p ON t.upid = p.upid
            JOIN descendant_slice(m.id) d
            WHERE m.name = 'PamNative.mount' AND m.ts = $mountStartNs
              AND (p.name = '$packageName' OR p.name GLOB '$packageName:*')
              AND d.depth = m.depth + 1 AND d.name GLOB '$COMMIT*'
        """.trimIndent()

        /** Install roles (metric name to the section that marks the thread). */
        val INSTALL_ROLES = listOf(
            "installer" to "${START}bundleInstall",
            "workers" to "${BUNDLE}inflate",
            "plain" to "${BUNDLE}plain",
            "startup" to "${START}library",
            "launch" to "${START}awaitBundle",
            "main" to "${START}onCreate",
        )

        const val CPU_COUNT_QUERY = "SELECT COUNT(DISTINCT cpu) AS cpus FROM sched"

        // CPU time on every CPU in [start, end), of every thread but the idle
        // ones (utid 0) or only of the target process.
        fun busyQuery(startNs: Long, endNs: Long, packageName: String?) = """
            SELECT COALESCE(SUM(MIN(s.ts + s.dur, $endNs) - MAX(s.ts, $startNs)), 0) AS busy
            FROM sched s
            JOIN thread t USING (utid)
            LEFT JOIN process p ON t.upid = p.upid
            WHERE s.utid != 0 AND s.ts < $endNs AND s.ts + s.dur > $startNs
            ${if (packageName == null) "" else "AND (p.name = '$packageName' OR p.name GLOB '$packageName:*')"}
        """.trimIndent()

        /** Groups of the other processes' CPU time in the install window, in report order. */
        val CPU_GROUPS = listOf("systemServer", "graphics", "tracing", "compiler", "harness", "kernel", "other")

        // CPU time in [start, end) of every process but the target one, by
        // group: who else the install shares the CPUs with on a first launch.
        fun cpuGroupsQuery(startNs: Long, endNs: Long, packageName: String) = """
            SELECT CASE
                WHEN p.name = 'system_server' THEN 'systemServer'
                WHEN p.name GLOB '*surfaceflinger*' OR p.name GLOB '*graphics*' OR p.name GLOB '*composer*'
                  OR p.name GLOB '*hwcomposer*' OR p.name GLOB '*gralloc*' THEN 'graphics'
                WHEN p.name GLOB '*traced*' OR p.name GLOB '*perfetto*' OR p.name GLOB '*heapprofd*' THEN 'tracing'
                WHEN p.name GLOB '*dex2oat*' OR p.name GLOB '*artd*' OR p.name GLOB '*installd*'
                  OR p.name GLOB '*dexopt*' OR p.name GLOB '*odrefresh*' OR p.name GLOB '*profman*' THEN 'compiler'
                WHEN p.name GLOB '*benchmark*' OR p.name GLOB '*adbd*' OR p.name GLOB '*logcat*'
                  OR p.name GLOB '/system/bin/sh' OR p.name GLOB '*app_process*' OR p.name GLOB '*cmd' THEN 'harness'
                WHEN p.upid IS NULL OR p.name IS NULL OR p.pid = 2
                  OR p.parent_upid IN (SELECT upid FROM process WHERE pid = 2)
                  OR p.name GLOB 'kworker/*' OR p.name GLOB 'ksoftirqd/*' OR p.name GLOB 'rcu_*' THEN 'kernel'
                ELSE 'other'
            END AS grp, COALESCE(SUM(MIN(s.ts + s.dur, $endNs) - MAX(s.ts, $startNs)), 0) AS busy
            FROM sched s
            JOIN thread t USING (utid)
            LEFT JOIN process p ON t.upid = p.upid
            WHERE s.utid != 0 AND s.ts < $endNs AND s.ts + s.dur > $startNs
              AND (p.name IS NULL OR (p.name != '$packageName' AND p.name NOT GLOB '$packageName:*'))
            GROUP BY grp
        """.trimIndent()

        // PamNative thread slices of the target process with their thread.
        fun threadSlicesQuery(packageName: String, launchStartNs: Long) = """
            SELECT s.name AS name, s.ts AS ts, s.dur AS dur, t.utid AS utid
            FROM slice s
            JOIN thread_track tt ON s.track_id = tt.id
            JOIN thread t ON tt.utid = t.utid
            JOIN process p ON t.upid = p.upid
            WHERE (p.name = '$packageName' OR p.name GLOB '$packageName:*')
              AND s.name GLOB '$PREFIX*' AND s.dur > 0 AND s.ts >= $launchStartNs
            ORDER BY s.ts
        """.trimIndent()

        /**
         * Platform sections inside `bindApplication` (metric name to slice
         * name, `*` as in SQL GLOB), at any depth: `GetBestInfo` is inside
         * `OpenDexFilesFromOat`, which is inside a slice named after the APK.
         */
        val BIND_SECTIONS = listOf(
            "openDex" to OPEN_DEX_GLOB,
            "getBestInfo" to "GetBestInfo",
            "startup" to "Startup",
            "makeApplication" to "makeApplication",
            "graphics" to "setupGraphicsSupport",
            "resources" to "ResourcesManager#getResources",
        )

        /**
         * Scheduler states (perfetto `thread_state.state`) by group: running,
         * runnable (preempted or woken, waiting for a CPU), uninterruptible
         * sleep (`D`: disk reads, page faults on file mappings) and sleeping
         * (`S`: locks, binder, futex). Anything else counts as `other`.
         */
        val THREAD_STATES = linkedMapOf(
            "running" to setOf("Running"),
            "runnable" to setOf("R", "R+"),
            "diskWait" to setOf("D", "DK", "D+"),
            "sleeping" to setOf("S"),
            "other" to emptySet(),
        )

        fun stateGroup(state: String) =
            THREAD_STATES.entries.firstOrNull { (_, states) -> state in states }?.key ?: "other"

        /** SQL GLOB with only `*`, the only wildcard [BIND_SECTIONS] uses. */
        fun globMatches(glob: String, name: String) =
            if (glob.endsWith("*")) name.startsWith(glob.dropLast(1)) else name == glob

        // The first bindApplication of the target process in this launch.
        fun bindQuery(packageName: String, launchStartNs: Long) = """
            SELECT s.id AS id, s.ts AS ts, s.dur AS dur, t.utid AS utid
            FROM slice s
            JOIN thread_track tt ON s.track_id = tt.id
            JOIN thread t ON tt.utid = t.utid
            JOIN process p ON t.upid = p.upid
            WHERE s.name = 'bindApplication' AND s.dur > 0 AND s.ts >= $launchStartNs
              AND (p.name = '$packageName' OR p.name GLOB '$packageName:*')
            ORDER BY s.ts LIMIT 1
        """.trimIndent()

        // Every slice under bindApplication on its thread.
        fun bindSectionsQuery(bindId: Long) = """
            SELECT s.name AS name, s.ts AS ts, s.dur AS dur
            FROM descendant_slice($bindId) s
            WHERE s.dur > 0
        """.trimIndent()

        // The thread's scheduler states, clipped to [start, end).
        fun threadStateQuery(utid: Long, startNs: Long, endNs: Long) = """
            SELECT COALESCE(ts.state, '?') AS state,
              MIN(ts.ts + ts.dur, $endNs) - MAX(ts.ts, $startNs) AS dur
            FROM thread_state ts
            WHERE ts.utid = $utid AND ts.ts < $endNs AND ts.ts + ts.dur > $startNs
        """.trimIndent()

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
            "prefetch",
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
            "otaDigest",
            "otaSlot",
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
            "reportFullyDrawn",
        )

        /**
         * Platform slices whose names changed across releases,
         * `queue.batch`, an async slice (API 29+), and the OTA stages inside
         * `bundleResolve`, only when an OTA update is active.
         */
        val OPTIONAL = setOf("ActivityThreadMain", ACTIVITY_START, ACTIVITY_RESUME, "queue.batch", "otaDigest", "otaSlot")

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
