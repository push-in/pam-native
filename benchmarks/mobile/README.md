# Mobile benchmark contract

The comparison harness accepts React Native, Flutter and platform-native
reports; it needs at least one of them. A matrix is emitted only for
measurements present in every report, preventing selective claims:

```bash
python3 benchmarks/mobile/compare.py \
  --pam evidence/pam --react-native evidence/react-native \
  --flutter evidence/flutter --native evidence/platform-native \
  --output evidence/framework-matrix.md
```

The Android host contains a `:macrobenchmark` module with three identical,
automation-friendly scenarios:

1. cold startup from clean application state until `reportFullyDrawn()`;
2. 30 keyed property patches, including memory plus decode/mount trace sections;
3. repeated flings through 10,000 recycled rows (six swipes whose events
   carry the same times on both apps, 12 moves 33 ms apart, injected without
   waiting for the app, then 3 s for the last fling to end inside the trace;
   `listWithImages` swipes the same way).

The contract adds five more, which run when the instrumentation receives
`pamContractScenarios=all` (`pam mobile benchmark` and the renderer CI job
keep the three above):

4. `phpStateStream`: PHP changes a text and a progress bar every 8 ms for 5 s
   while the 10,000-row list below keeps scrolling (alternating swipes, from
   six swipes below the top so that a fling never reaches the edge: the
   overscroll stretch draws into an offscreen layer, a 100-260 ms frame on
   the emulator), on `Timers::every(8, …)`
   (fixed cadence: each tick is due 8 ms after the previous one, however
   late the timer and the worker were). The Compose app's stream and chat
   keep the same cadence and skip overdue ticks the same way. The state changes
   the stream produced per iteration (its own tick counter, not what a frame
   showed) are written to `phpStateStream-updates.json`. A frame shows at most
   one state, so `frameCount`, and on PAM Native `PamNative.mountCount`, bound
   what reached the screen; `compare.py --native` prints the three per
   iteration. `StreamStateFramesMetric` measures what did, the same way in
   both apps: `streamFrames` (main-thread traversals from the first state of
   the stream to the frame that drew the last one), `streamNewStateFrames`
   (those preceded by a new state since the previous traversal:
   `PamNative.mount` in PAM Native, `PamBench.state` in the Compose app,
   which emits it when a recomposition reads a new value) and their ratio
   `streamNewStatePerFrame` (1 when every frame showed a new state).
   `phpStateStreamBare` is the same stream started with
   `benchmark-stream-start-bare`, with the list off the screen (text and
   progress bar only, same swipes): the fixed cost of an update, apart from
   the cost of a large tree. Both report the stages of every update (below);
5. `listWithImages`: 10,000 rows with a local photo each (the 32 photos of
   `benchmarks/mount-scenarios/generate-photos.py`, cycled). Here and in
   `virtualizedListScroll`, `ScrollFramesMetric` saves
   `<scenario>-<n>-frames.tsv` per iteration: every frame of the app in
   Perfetto's FrameTimeline with its overrun and jank types, the self time
   of every section under its `Choreographer#doFrame` and `DrawFrames`, and
   the scheduler states of the main thread and the RenderThread inside it.
   It reports `frameBufferStuffingPercent` and
   `frameAppDeadlineMissedPercent`, and
   `scroll_frames.py --scenario <id> --pam <dir> --native <dir> --output
   scroll-frames.md` compares the slow frames (at or above the iteration's
   P90 overrun) with the others in both apps (board #1138);
   `keyboardOpen`: the keyboard opens over a message field under a
   10,000-row list that resizes with it, 24 characters are typed one key
   event at a time (`input text`) and the keyboard closes, 3 times per
   iteration (no PHP per keystroke: the field has no change handler);
   `animation`: 12 cards scale to 1.15, fade to 0.6 and lift 12 dp and back
   (600 ms each way, CSS ease-in-out), forever, on the UI thread; 5 s are
   measured; `chatStream`: a chat receiving messages from PHP, one new
   message every 8 ms for 5 s at the bottom of an inverted, keyed list of
   bubbles of 1 to 3 lines (40 messages of history), resting on the newest
   one; nothing scrolls by hand, and the newest message has to be on screen
   when the stream ends. All three are `"platforms": ["android"]`: a reader
   for another platform skips them until it implements them;
6. `idleMemory`: memory of the launch screen 5 s after its first frame,
   without interaction.
7. `idleCpu`: CPU of the same untouched launch screen. After 8 s (past the
   baseline profile that AndroidX ProfileInstaller writes once, 5 to 6 s
   after the first frame), `PamNativeBenchmark.idleCpu` opens the `PamBenchmark.idleWindow` trace
   section in the benchmark process for 10 s, and `IdleCpuMetric` sums the
   kernel's scheduler slices (`sched`) of every thread of the app inside it:
   `idleCpuMs` (CPU time), `idleWakeups` (how many times a thread of the app
   was put on a CPU) and `idleMainThreadWakeups`. It also saves
   `idleCpu-<n>-threads.tsv` per iteration, the same numbers by thread, and
   `idle_cpu.py --pam <dir> --native <dir> --output idle-cpu.md` names the
   threads that differ (board #1076; the #702 target is idle CPU ≈ 0).

Metric names are the ones AndroidX Macrobenchmark 1.4.1 writes
(`memoryRssAnonLastKb`, `PamNative.mountSumMs`, …); `fixtures/` keeps a real
report and `test_compare.py` fails when the contract asks for a name AndroidX
does not produce. `pamMetrics` are PAM Native's own trace sections: only the
PAM report must carry them. `pamMinimums` floors their counts in every
iteration: `propertyPatches` presses the counter 30 times, so each iteration
decodes at least 30 PHP batches and mounts at least once. A count of 0 means
the screen never changed and the decode and mount times measured nothing (the
showcase lab once returned its element from a route closure, which the stack
builds once per route entry: the counter never rendered again). Screens with
state are `Component`s; `packages/native/tests/showcase_benchmark_screens.php`
boots the showcase and fails if the counter or the stream stops committing
patches.

## Stages of a PHP state update

The stream scenarios add `PamUpdateStagesMetric`
(`android/macrobenchmark/.../PamUpdateStagesMetric.kt`), which reads every
`PamNative.*` trace section of the app from the Perfetto trace and reports,
per stage, `PamNative.<stage>Ms` (one sample per section) and
`PamNative.<stage>Count` (per iteration):

| Stage | Thread | Emitted by | What |
| --- | --- | --- | --- |
| `timer` | main | `TimersModule` (async) | a PHP timer from arm to fire |
| `queue.result` / `queue.event` | worker | C bridge (async) | a module result / UI event waiting for the PHP worker |
| `php.result` / `php.event` | worker | C bridge | PHP handling it (the stream's tick) |
| `php.flush` | worker | C bridge | the render pass, containing the rows below |
| `php.detect`, `php.render`, `php.theme`, `php.encode` | worker | SDK (`Runtime::phase()`) | state snapshot check, `render()`, app theme, diff and encode |
| `engine.commit` | worker | C bridge | the engine applies the frame and builds the batch |
| `decode` | worker | host | batch decode |
| `queue.batch` | main | host (async) | the decoded batch waiting for the frame that mounts it |
| `mount` | main | host | the batch applied to the views |

Plus `PamNative.resultIntervalMs` (one handled module result to the next:
the stream's update interval) and the `PamNative.frameBytes` /
`PamNative.batchBytes` counters of each commit. Every section is behind
`ATrace_isEnabled()` / `Trace.isEnabled()` (the SDK asks the bridge, which
answers false outside a capture), so a normal run pays one atomic load per
section. `report` runs `stages.py --pam …` into `stages.md`: median, P95 and
mean of each stage for both stream scenarios, and whether the tick loop
(`php.result` + `timer` + `queue.result`) adds up to the interval (±15 %).

### Cold-start stages

`coldStartup` also runs `PamStartupStagesMetric` (board #731): for each stage
of a cold start, when it started and how long it took, from the start of the
platform's `launching: <package>` slice (`PamNative.start.<stage>AtMs` /
`…Ms`), and that slice's length (`PamNative.start.launchMs`: intent to first
frame drawn). The platform stages (`ActivityThreadMain`, `bindApplication`,
`activityStart`, `activityResume`) are reported for the platform-native app
too. Every iteration starts after `pm clear`, so PAM Native extracts the
bundle and compiles PHP like on the first launch after an install.

| Stage | Thread | Emitted by | What |
| --- | --- | --- | --- |
| `ActivityThreadMain`, `bindApplication`, `activityStart`, `activityResume` | main | platform | the new process before it binds, the bind (providers, `Application.onCreate`), the Activity's create and resume |
| `bundleInstall` | `pam-asset-install` | host | the embedded bundle extracted and verified (starts with the process) |
| `onCreate` | main | host | all of `PamActivity.onCreate` |
| `library` | `pam-startup` | host | `System.loadLibrary` of the engine |
| `bundleResolve` | `pam-startup` | host | the embedded or OTA entry (waits for the install) |
| `otaDigest` | `pam-startup` | host | inside `bundleResolve`, only with an OTA update active: SHA-256 of `active.bundle` |
| `otaSlot` | `pam-startup` | host | inside `bundleResolve`, only with an OTA update active: completion check of its extracted release |
| `awaitBundle` | `pam-runtime-launch` | host | the launch thread waiting for `pam-startup` |
| `runtime` | `pam-runtime-launch` | host | environment, opcache stamp and `nativeStart` |
| `php` | worker | C bridge | `php_embed_init`: SAPI, modules, opcache, request startup |
| `entry` | worker | C bridge | the app's entry script: Composer autoload, bootstrap, what it renders |
| `reportFullyDrawn` | main | host | `reportFullyDrawn()` after the first frame commits |

Inside `bindApplication` (board #1096), for both apps, the metric also
reports the main thread's time by scheduler state (`PamNative.bind.runningMs`,
`runnableMs`, `diskWaitMs`, `sleepingMs`, `otherMs`; they add up to the bind)
and the platform's sections in it (`openDexMs` for `OpenDexFilesFromOat`,
with its own `openDexRunningMs`, `openDexRunnableMs` and `openDexDiskWaitMs`,
`getBestInfoMs`, `startupMs` for the Jetpack App Startup initializers,
`makeApplicationMs`, `graphicsMs` and `resourcesMs`). The startup reports put
them side by side under "Inside `bindApplication`". On the CI emulator most of
the bind is uninterruptible sleep in `OpenDexFilesFromOat` (page faults on the
APK and its oat files) in both apps, so read the running time for the app's
own cost.

Inside `onCreate` and the first `mount` (board #1198), PAM Native only, the
metric reports each step's duration: `PamNative.create.<step>Ms` for the
steps of `PamActivity.onCreate` (`prepare`, `theme`, `appearance`, `views`,
`runtime`, `modules`, `window`, `content`, `callbacks`, traced by the host as
`PamNative.create.<step>`) and `PamNative.mount.<step>Ms` for the renderer's
commit sections right under the first mount (`PamCommit.mutations`,
`slicedMount`, `lists`, `layout`). The startup reports print them under
"step by step on the main thread". On the CI emulator most of `onCreate`
is uninterruptible sleep on the framework's resources (cold page cache), as
in the platform-native app's own Activity start.

For both apps the metric also reports the render thread's way to the first
frame: the window's `setSurface` (`PamNative.render.setSurfaceAtMs` and
`setSurfaceMs`: its EGL surface and, in a new process, the EGL context) and
the first `DrawFrames` after it (`drawAtMs`, `drawMs`). The reports print
them side by side; `recording` is the time from the end of `setSurface` to
`DrawFrames`. The platform-native app records its first frame before the
surface is ready (a few ms), PAM Native after it: the first traversal of a
PAM window cancels its draw until PHP's first frame, and `ViewRootImpl`
then makes a synchronous call to the render thread (it loads the
renderer's system properties), which waits for `setSurface`, so PHP's first
batch cannot mount before the EGL context exists (`batchWait`).

Inside `bundleInstall` (board #1107), PAM Native only, the metric reports
every install thread's time by scheduler state, summed per role
(`PamNative.install.<role><State>Ms` and `<role>Threads`; roles `installer`,
`workers`, `plain`, `startup`, `launch`, `main`, told apart by the sections
their threads run, since the kernel truncates the install threads' names
alike), and the CPU load of the window: `cpus`, `cpuBusyMs` (every process)
and `cpuAppMs` (the app), with `windowMs`, and the other processes' CPU time
by group: `cpuSystemServerMs`, `cpuGraphicsMs` (SurfaceFlinger, composer,
allocator), `cpuTracingMs` (perfetto), `cpuCompilerMs` (dex2oat, artd,
installd), `cpuHarnessMs` (the benchmark, adbd, shell, logcat),
`cpuKernelMs` (kernel threads) and `cpuOtherMs`. The startup reports print
them under "every install thread by scheduler state". When the CPUs are near
100% busy and most of it is other processes, a slow install is contention on
the emulator rather than the install's own work; the groups tell whether that
is the platform launching the app or the measurement itself.

With the first `php.flush`, `php.render`, `engine.commit`, `decode`,
`queue.batch` and `mount` of the launch, `report` runs `startup.py --pam …
--native …` into `startup.md`: the path to the first full frame as segments
that add up to the launch (median, range of the run medians, share of the
launch and of the gap to the platform-native app), the platform stages of
both apps side by side, and the stages off that path.

Each startup report also gives the absolute `timeToInitialDisplayMs` (the
activity's first frame) of both apps against 400 ms, the time to initial
display that the Google Play Apps Experience Program asks of an alternative UI
toolkit. With the default `appearance.firstFrame`, the host holds the
window's first draw until PHP's first frame commits, so the PAM Native value
is about `timeToFullDisplayMs`; with `"window"`, the themed window draws
first. Compare the absolute value with 400 ms on a physical device only: on
the CI emulator the platform-native app is itself far above it (about
1,490 ms on API 34 with 2 CPUs), so there the ratio is what counts.

With platform-native runs, the report also gives the launch ratio (PAM
Native ÷ native) with a 95% interval and reads it against the ≤ 1.20×
cold-start goal of board #702: it meets the goal when the whole interval is
at or below 1.20×, misses it when the whole interval is above, and does not
settle it otherwise. On the CI emulator one run's ratio moves by about ±10%
from sampling alone (8–10% spread per iteration, 10 iterations a side), and
the same code gave 1.22× to 1.42× across runs of one day (board #1094). The
interval is a percentile bootstrap (2,000 resamples, fixed seed) that draws
each run's iterations from that run only. Pool runs of the same code to
narrow it: pass them in the same order to `--pam` and `--native` (run *i* of
each from the same CI job), and the ratio becomes the geometric mean of the
per-run ratios, so a slower runner does not widen it. With a different number
of runs on each side, the pooled iterations are compared instead. Runs with
fewer than 3 iterations give no interval.

```sh
python3 benchmarks/mobile/startup.py --output startup.md \
  --pam run1/pam run2/pam run3/pam --native run1/native run2/native run3/native
```

`coldStartupOtaActive` (board #875) is `coldStartupInstalled` with an OTA
update active. Only the PAM app has OTA, and the update has to be in the
app's private directory before the run, so the test runs only with
`pamOtaActive=true`, which `measure` passes after it staged one: with a
rooted adb it pulls the release the app extracted on its first launch, packs
it again as `PNA1` (`ota_bundle.py`) and installs it as
`files/pam/updates/active.bundle` and `active.json`, as
`UpdateSlotManager::activate()` leaves them. The update holds the same PHP as
the store bundle, so the launch differs from `coldStartupInstalled` only by
the host's OTA path. The measured launches run unrooted, like the other
scenarios, so the page cache keeps `active.bundle` warm between them:
`otaDigest` is the hashing, not the disk reads of a launch after a reboot.
`measure` fails when the update did not run (quarantined as `failed.bundle`
or no extracted slot). `report` writes `startup-ota.md` with `--native-scenario
coldStartupInstalled`, since the platform-native app has no OTA.

## Platform-native baseline

`benchmarks/baseline/android` holds `:contract`, the showcase screens the
benchmark drives (gallery, lab, 10,000-row list, state stream, photo list)
written with Kotlin, Jetpack Compose and Material 3, shrunk with R8 and with
the same accessibility targets. Its `:macrobenchmark` compiles
`android/macrobenchmark/.../PamNativeBenchmark.kt`, so both apps run the same
steps. The stream comes from a `Flow` that emits every 8 ms off the main
thread; photos load with Coil.

```bash
scripts/prepare-android-runtime.sh
scripts/ci-native-baseline-benchmark.sh build results
scripts/ci-native-baseline-benchmark.sh measure results   # with one device attached
scripts/ci-native-baseline-benchmark.sh report results    # results/comparison.md
```

`build` fails when the native app's dependency tree contains a PAM package.
`report` runs `compare.py --pam … --native …`, which prints PAM, native and
PAM ÷ native for every contract metric, plus `jankyFrames` (the percentage of
frames with a positive overrun). CI runs it on an x86_64 API 34 emulator in
`.github/workflows/android-native-baseline.yml`. An emulator gives the
proportion between the two apps, not device values.

On iOS, `benchmarks/ios-native-baseline` holds the same gallery, lab and
10,000-row list in plain UIKit, and XCTest UI tests that measure both apps on
one simulator (`scripts/ci-ios-native-baseline-benchmark.sh`); see its
README.

### Emulator vCPUs

The board #702 goals are read on a 4-vCPU emulator, with a 2-vCPU pass kept
beside it as a stress reading (ADR 0047). With 2 vCPUs, the emulator's
software composition (graphics and SystemUI, ~470–500 ms of CPU in the first
~400 ms of a launch) competes with the app for half of the machine, which no
device does on its CPU: the cold-start ratio was 1.23–1.40× there and
1.13–1.17× with 4 vCPUs on the same build (board #1107). Every report's title
ends with the vCPU count the emulator had (`cpus=` in `device.txt`).

Numbers measured before board #1150 came from 2 vCPUs, the workflow's default
until then: compare them with the 2-vCPU column, not with the 4-vCPU one.

Pull requests run the 4-vCPU pass only. The weekly schedule (Tuesday) and
`workflow_dispatch` with `emulator-cores: 4,2` run both passes in one run, and
`vcpus.py` puts the goal lines side by side in the job summary:

```bash
python3 benchmarks/mobile/vcpus.py --run results-4 --run results-2 --output vcpus.md
```

| Goal line | Goal | 4 vCPUs (goal) | 2 vCPUs (stress) |
| --- | --- | ---: | ---: |
| Cold start, `coldStartup` (launch, PAM ÷ native, 95% interval) | ≤ 1.20× | … | … |
| `<scenario>` frame overrun P95 / P99 (ms, PAM vs native) | ≤ 1.05× native | … | … |
| Idle RAM, `idleMemory` `memoryRssAnonLastKb` (PAM − native) | ≤ +15 MB | … | … |
| New state per frame, `phpStateStream` (PAM ÷ native) | 1.00× ± 5% | … | … |

A change of more than 5% in the 2-vCPU column without an explanation is a
regression to look into. A pass that fails before its reports leaves its
column `missing` and says so under the table.

### Frame ratios across runs

Like the cold-start ratio, the frame goal of board #702 (PAM Native within
±5% of native) does not settle from one run: on the same commit, the
`phpStateStream` CPU P99 ratio was 1.13×, 1.29× and 1.01× in three runs
(board #1315). `frames.py` reads N runs of each app and gives, for each frame scenario
(`phpStateStream`, `phpStateStreamBare`, `chatStream`, `keyboardOpen`,
`animation`, `listWithImages`, `virtualizedListScroll`), the PAM ÷ native
ratio of `frameDurationCpuMs` P50, P90 and P99 and of `frameOverrunMs` P99:
the ratio of each run, their geometric mean and a 95% interval. A run's
percentile is the AndroidX one (linear interpolation over every frame of
every iteration), the value `comparison.md` prints for P50 and P99. The
interval comes from the bootstrap `startup.py` uses (`bootstrap.py`: 2,000
resamples, fixed seed, so the same reports always give the same interval),
and it resamples whole iterations within each run, since the frames of one
scroll or stream are not independent.

The last column reads the interval against 1.05×: `meets` when the whole
interval is at or below it, `misses` when the whole interval is above it,
and `undecided, pool more runs` otherwise. An overrun P99 at or below zero
(every frame on time) has no ratio. The new state per frame of the streams
(`streamNewStatePerFrame`, the median of each run's iterations) is pooled
the same way; there more is better, so it meets the 1.00× ± 5% goal when the
whole interval is at or above 0.95×.

Download each run's 4-vCPU artifact (a pull request run, or the `4` pass of
a scheduled one) and pass the runs in the same order to `--pam` and
`--native`. Pool only runs of the same commit:

```sh
for run in 52012282625 52014277976 52014281061; do
  gh run download "$run" -R push-in/pam-native -n native-baseline-benchmark-4vcpu -D "runs/$run"
done
python3 benchmarks/mobile/frames.py --output out \
  --pam runs/52012282625/pam runs/52014277976/pam runs/52014281061/pam \
  --native runs/52012282625/native runs/52014277976/native runs/52014281061/native
```

It writes `out/frames.md` and `out/frames.json` (per-run values and ratios,
the pooled ratio, the interval and the verdict of each row). With a
different number of runs on each side, the percentiles of the pooled
iterations are compared instead, and the table has no per-run columns. Each
artifact is about 220 MiB with its traces; `frames.py` reads only the JSON
reports, so the traces can go once it ran.


### Where the idle memory goes

After both runs, `measure` switches adb to root and runs `idleMemory` again in
both apps with `pamIdleMemoryDetail=true`. Each iteration then saves, 5 s after
the first frame, `/proc/<pid>/status`, `/proc/<pid>/smaps` and
`dumpsys meminfo -d`; a last launch, outside the measured iterations, saves a
Java heap dump (`am dumpheap -g`). The first runs stay unrooted because
Macrobenchmark drops the page cache before cold starts under root.
`idle_memory.py` (run by `report`) groups the smaps `Anonymous` memory, whose
sum is the `RssAnon` behind `memoryRssAnonLastKb`: ART heap spaces, other ART
runtime memory, scudo (native `malloc`), Zend MM chunks (unnamed private
mappings of whole 2 MiB-aligned chunks), the PAM engine's and other
libraries' written data and `.bss`, stacks, and the rest. It also lists the
`meminfo` rows and the largest Java classes by shallow size. OPcache's shared
memory is resident but counts as `RssShmem`, not `RssAnon`.

`report` fails when the median `dumpsys meminfo` Pss Total of PAM Native is
more than the board #702 target, native + 15 MB (14,648 KiB), above the native
app's (`idle_memory.py --fail-above-target`). Pss Total is what the system
charges each app, OPcache's shared memory included, and on the emulator it
repeats within about 100 KiB between runs of the same code, unlike the
startup and frame proportions. Every report is still written first. Where
the difference goes is in `idle-memory.md` of the run's artifact.

On an emulator with 4 vCPUs or more, the one the #702 goals are set on,
`report` also fails when either PHP state stream shows a new state on fewer
frames than the native app: the median `streamNewStatePerFrame` of PAM
Native divided by the native app's is below 0.98×
(`compare.py --fail-below-new-state-ratio`, board #1313). The proportion
leaves out the emulator's speed, since both apps lose frames on a slow
runner. After pam-native#462, six runs gave 0.989× to 1.01×; the commit
deferral that change fixed gave 0.975× to 0.989× and failed nothing. A stream
whose new state per frame is missing from either report fails too. The 2-vCPU
pass of the weekly run is a stress run and only reports.

Still under the rooted adb, `measure` then records one heapprofd profile per
app (`perfetto` on the emulator, `sampling_interval_bytes` 4096): a cold
launch, stopped 5 s after the first frame, so the allocations still
unreleased are the `malloc` memory the app holds at the idle point, the
`Native Heap` row of `dumpsys meminfo` (board #1225). `native_heap.py` (run by
`report`) charges each one to the library of the first frame above the
allocator and writes `native-heap.md`: both apps by library, and, inside the
PAM engine, the unreleased memory by function, inclusive. The APK holds a
stripped engine; the frames it leaves unnamed are named with the build's
unstripped copy (found under `app/build/intermediates` by GNU build ID) and
the NDK's `llvm-symbolizer`. The engine's exported JNI functions, which the
emulator names itself, check the address convention, and the report says how
many agree. The report downloads Perfetto's `trace_processor_shell` (see
"Evaluated packages"). It is a diagnostic: a missing trace or tool leaves a
note in the report, not a failed job.

While a trace records the app, the Android bridge writes Perfetto counters of
the PHP heap (`PamNative.php.heapBytes`, `heapUsedBytes`, `heapPeakBytes`, from
`memory_get_usage()`) after every event drain, and of OPcache
(`opcacheUsedBytes`, `internedUsedBytes`, `opcacheScripts`, …, from
`opcache_get_status(false)`) when PHP has included another file. Without a
trace, the cost is one `ATrace_isEnabled()` check per drain. `PhpMemoryMetric`
reports their last values as `php*Kb` metrics of `idleMemory`.

### Evaluated packages

| Package | Use | Evaluation |
| --- | --- | --- |
| `io.coil-kt.coil3:coil-compose` 3.3.0 | Photo rows of the native app only | Apache-2.0, coil-kt (Instacart origin), the image loader the Compose docs point to; no open advisories. 3.3.0 is the newest release built with Kotlin 2.2, the compiler of this Gradle build (3.4.0 needs 2.3, 3.7.0 needs 2.5). Never part of PAM Native. |
| Perfetto `trace_processor_shell` v59.1 (CI only) | Reads the heapprofd traces for `native_heap.py` | Apache-2.0, google/perfetto, the same release AndroidX Macrobenchmark reads its traces with; the job downloads the release's `linux-amd64.zip` and checks its sha256 before unzipping one binary. It only reads traces the job recorded. |
| `pillow` 13.0.0 (CI only) | Generates the photos | MIT-CMU, python-pillow, latest release (2026); 13.0.0 fixes every OSV advisory against 12.x. It only writes JPEGs from drawn shapes and never opens input files. Pinned so the JPEG bytes stay identical between runs. |

Run Pam Native:

```bash
pam mobile benchmark path/to/project
```

The benchmark module is a separate instrumented application. Gradle installs
the minified `benchmark` target and its test APK together, so the measurement
never falls back to an already-running `.debug` application. The command fails
when the target cannot be installed or discovered.

Generate the startup Baseline Profile independently with:

```bash
pam mobile profile path/to/project
```

An equivalent React Native/New Architecture app must expose the accessibility
targets and payloads declared in `contract.json`. A Nitro comparison should add
the same native round-trip operation to both apps; Nitro Modules is not itself a
UI renderer, so its module-call latency must not be confused with list or
startup performance.

Compare the generated AndroidX JSON reports:

```bash
python3 compare.py \
  --pam results/pam \
  --react-native results/react-native \
  --output results/comparison.md
```

The comparison validates both reports against `contract.json` and refuses to
produce a table if either implementation omits a required scenario or metric.
It publishes every shared median, P50, P95, P99 and maximum supplied by
AndroidX, so tail-frame regressions cannot be hidden behind a good median.

Block a release when startup, mount, memory or tail-frame latency regresses:

```bash
python3 gate.py --report results/pam
```

The checked-in `budgets.json` is intentionally stricter than a generic
"benchmark completed" check: absent metrics fail, list P95/P99 are gated
independently so a good median cannot hide visible jank, and a budget with
`minimum` (the trace section counts) fails when any iteration falls below it.

Use a physical device, release-like non-debuggable targets, a stable thermal
state and the same compilation mode. Keep raw JSON and Perfetto traces as CI
artifacts. Record APK/AAB size separately because it is a build artifact rather
than a runtime metric; the CI release gate reports it alongside these results.

`REFERENCE.md` records the latest physical-device Pam Native baseline and its
remaining tail-latency caveat.

## Verifiable evidence

Create and immediately verify an integrity manifest before publishing or
uploading a result directory:

```bash
python3 benchmarks/mobile/evidence.py results/pam 1
python3 benchmarks/mobile/evidence.py results/pam 1 --verify
```

The manifest hashes every AndroidX report, Perfetto trace, log, and other result
artifact recursively. It separately hashes `contract.json` and `budgets.json`,
so changing the benchmark scenario or its release limits invalidates existing
evidence. Suite IDs are sequential integers: `1` for a PAM baseline and `2` for
a framework comparison.
