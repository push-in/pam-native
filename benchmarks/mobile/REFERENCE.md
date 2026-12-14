# Physical-device reference

Reference run on 2026-07-23 using a Samsung Galaxy S23 Ultra (`SM-S918B`),
Android 16/API 36, locked benchmark CPU clocks and the minified `benchmark`
build. Raw JSON and Perfetto traces are emitted by `pam mobile benchmark`.

| Scenario | Metric | Result |
| --- | --- | ---: |
| cold startup, 10 runs | time to initial display, median | 346.866 ms |
| cold startup, 10 runs | time to fully drawn, median | 408.258 ms |
| 30 property patches | decode sum, median | 1.361 ms |
| 30 property patches | mount sum, median | 25.053 ms |
| property patches | CPU/frame P50 / P95 | 4.032 / 6.409 ms |
| property patches | frame overrun P50 / P95 | -3.009 / -0.613 ms |
| property patches | anonymous RSS, median | 46,020 KiB |
| 10,000-row list, 6 swipes | CPU/frame P50 / P95 | 4.215 / 14.543 ms |
| 10,000-row list, 6 swipes | frame overrun P50 / P95 | 0.835 / 23.483 ms |

The property-patch medians equal roughly 0.045 ms of binary decode and 0.835 ms
of UI-thread mount per patch. The list P99 overrun was 67.872 ms, so tail
latency remains an explicit optimization target even though median frames are
within budget.

The signed, minified benchmark APK was 5.8 MiB and passed Android's 16 KiB page
alignment check.

These values are a Pam Native baseline, not evidence of a speedup over Nitro
Modules. A valid multiplier requires a React Native/New Architecture report
produced from `contract.json` on the same device, OS, payload and thermal state,
then processed by `compare.py`.


## Emulator, PAM Native vs platform native

`.github/workflows/android-native-baseline.yml` runs the showcase and the
Compose app in `benchmarks/baseline/android` (`:contract`) with the same
`PamNativeBenchmark` class, one after the other on one API 34 x86_64 emulator
(`google/sdk_gphone64_x86_64`, software rendering, `CompilationMode.Full`).
Three runs on 2026-12-14 (pam-native runs 49363625349, 49363631381 and
49363638209); the PAM ÷ native column gives the range of the three ratios of
medians. Read the ratios only: the emulator renders on the CPU, so almost every
frame of both apps overruns, and absolute times are not device times.

| Scenario | Metric | PAM Native (median of runs) | Native | PAM ÷ native |
| --- | --- | ---: | ---: | ---: |
| cold startup | time to full display | 2,916 ms | 1,190 ms | 2.40–2.45× |
| idle, 5 s after first frame | anonymous RSS | 71,264 KiB | 42,340 KiB | 1.66–1.71× (+28.2 MiB) |
| idle, 5 s after first frame | Java heap | 11,065 KiB | 5,167 KiB | 2.14–2.16× |
| 30 property patches | anonymous RSS | 51,004 KiB | 46,316 KiB | 1.10–1.12× |
| PHP state every 8 ms, 5 s | state changes produced (8 ms ticks completed) | 82–124 (median 92) | 365–424 (median 394) | — |
| PHP state every 8 ms, 5 s | frames drawn (`frameCount`) | 137–188 (median 154) | 149–207 (median 164) | 0.90–0.98× |
| PHP state every 8 ms, 5 s | screen patches applied (`PamNative.mount`) | 67–97 (median 77) | — | — |
| PHP state every 8 ms, 5 s | frame overrun P95 | 97.5 ms | 95.8 ms | 0.95–1.03× |
| 10,000-row list | frame overrun P99 | 86.5 ms | 86.1 ms | 1.00–1.05× |
| list with photos | frame overrun P99 | 83.7 ms | 91.7 ms | 0.83–1.12× |

- Startup and idle memory are stable across runs and well above the #702
  targets (at most 1.2× startup, native + 15 MB idle RAM).
- The state stream asks for 625 state changes in 5 s. The produced counts are
  the producers' own counters (PHP ticks, values the Compose flow wrote into
  its state), not what reached the screen: a frame shows at most one state.
  The Compose app produces about 400 but draws 149–207 frames, so more than
  half of its states are overwritten before a frame shows them, and every
  frame can show a new one. PAM Native completes 82–124 PHP ticks and
  mounts 67–97 patches (batches join ticks) in about as many frames, so about
  half of its frames show a new state. The frame times of this scenario are
  comparable; the number of states shown is not. `phpStateStream-updates.json`
  holds the produced counts, and the summary of `compare.py --native` puts
  them beside `frameCount` and `PamNative.mountCount` per iteration. The
  `PamNative.mount` counts above come from the traces of the three runs
  (`trace_processor_shell` v59.1); the reports carry `PamNative.mountCount`
  from the next run on.
- List frame times are within noise of each other on the emulator; the S23
  Ultra numbers above remain the device reference.

### PHP state stream, stage by stage

Board #730. Every stage of an update is a trace section in the same Perfetto
trace (`PamNative.*`, `benchmarks/mobile/stages.py`). The stream ran with the
10,000-row list (`phpStateStream`) and without it (`phpStateStreamBare`, only
the text and the bar), in three runs of `android-native-baseline.yml` on
2026-12-14 (pam-native runs 49397394964, 49397400949 and 49397406085, head
`38ced56d`). The table pools 15 iterations per variant, in milliseconds.

| Stage | Thread | List median | List P95 | Bare median | Bare P95 |
| --- | --- | ---: | ---: | ---: | ---: |
| `timer`: 8 ms timer, armed to fired | main | 41.28 | 81.97 | 34.03 | 77.08 |
| `queue.result`: result waits for the PHP worker | worker | 2.69 | 38.69 | 0.39 | 14.20 |
| `php.result`: PHP handles the tick | worker | 0.24 | 2.18 | 0.26 | 2.38 |
| `php.flush`: render pass | worker | 17.58 | 73.35 | 0.85 | 9.29 |
| ↳ `php.render`: `render()` to an element tree | worker | 16.01 | 69.29 | 0.34 | 3.87 |
| ↳ `php.encode`: diff and encode | worker | 0.22 | 2.64 | 0.15 | 2.14 |
| ↳ `engine.commit`: C engine, layout, batch | worker | 0.05 | 0.11 | 0.05 | 0.12 |
| ↳ `decode`: host decodes the batch | worker | 0.06 | 0.13 | 0.04 | 0.09 |
| `queue.batch`: batch waits for the frame that mounts it | main | 36.68 | 79.61 | 28.79 | 74.41 |
| `mount`: host applies the batch | main | 0.24 | 1.13 | 0.26 | 1.67 |
| **interval between two handled ticks** | — | 51.05 | 95.83 | 37.00 | 81.93 |

| Per 5 s iteration (median of 15) | List | Bare |
| --- | ---: | ---: |
| ticks PHP handled (625 asked) | 87 | 120 |
| frames PAM Native drew | 158 | 163 |
| batches the host mounted (states on screen) | 76 | 83 |
| states on screen per frame drawn | 0.48 | 0.51 |
| frames the Compose app drew (one new state each: its producer emits 332–435) | 166 | 153 |

- Nothing is missing: on the tick loop, `php.result` + `timer` +
  `queue.result` add up to 52.64 ms against a mean interval of 52.92 ms with
  the list (0.99×) and to 40.34 against 40.41 ms bare (1.00×).
- The main thread is inside `Choreographer#doFrame` for 83% (list) and 78%
  (bare) of the stream: the emulator renders on the CPU, and a frame costs
  about 63 ms of CPU in both apps. A timer or a batch posted to the main
  thread waits for the frame to end.
- With the list, the PHP worker is running 24% and waiting for a CPU 36% of
  the stream; bare, 4% and 9%.

**Conclusion.** The `timer` stage dominates: an 8 ms `Timers::timeout` fires
after 41 ms with the list and 34 ms bare in median (81% and 92% of the mean
interval in mean),
because `TimersModule` posts it to the main thread, which is inside a frame
most of the time. The Compose producer runs on `Dispatchers.Default` and never
waits for a frame, so every native frame shows a new state, while PAM Native
handles one tick per 1.3 to 1.8 frames and mounts a new state in about half of
them (0.48 and 0.51 per frame). The rest of the bridge costs nothing at this
scale (encode, commit, decode and mount stay under 0.3 ms in median). The PHP
side matters only with the list: `render()` rebuilds the unchanged
10,000-row list on every tick (16 ms median, 69 ms P95). That holds the worker,
so the timer result waits (`queue.result` P95 39 ms), and adds 12.5 ms to
the mean interval (52.9 against 40.4 ms).

Estimates from these numbers: scheduling the PHP timer off the main thread
(the bridge and scheduling work of phase 3) takes the ~26–33 ms of
frame-waiting out of a 40–53 ms interval. The tick would then be bound by PHP
work (about 1 to 4 ms bare, 18 to 26 ms with the list), which is faster than
one frame, so the host would have a new batch for every frame: about 1.0
state per frame, about twice today's and on par with Compose.
Fine-grained reactivity (phase 2: skip the unchanged list) alone brings the
list variant to the bare one: interval 52.9 → about 40 ms (+31% ticks),
states on screen 76 → about 83 per iteration (+9%). It closes the list
penalty, not the 2× gap. With both, the list variant matches the bare one.

### Cold start, stage by stage

Board #731. Every stage of a cold start is a trace section in the same
Perfetto trace (`PamNative.start.*`, `PamStartupStagesMetric`,
`benchmarks/mobile/startup.py`), timed from the platform's
`launching: <package>` slice, which runs from the intent to the first frame
drawn. Three runs of `android-native-baseline.yml` on 2026-12-14 (pam-native
runs 49410365304, 49410370677 and 49410375398, head `49ce3c59`), 30 launches
per app. Every launch follows `pm clear`, so PAM Native extracts its bundle
and compiles PHP the way it does on the first launch after an install or an
update. Milliseconds; the range runs from the lowest to the highest median of
a run.

| Segment (on the path to the first frame) | Thread | Median | Range | Of the gap |
| --- | --- | ---: | ---: | ---: |
| process start: intent to `bindApplication` (platform) | system | 401 | 282–642 | 23% |
| `bindApplication` (platform) | main | 361 | 270–434 | 21% |
| `PamActivity.onCreate` until it launches PHP | main | 125 | 92–159 | 7% |
| `awaitBundle`: launch thread waits for the library and the bundle | launch | 1,079 | 630–1,516 | 63% |
| `runtime`: environment, opcache stamp, `nativeStart` | launch | 12 | 8–13 | 1% |
| `php`: `php_embed_init` | worker | 36 | 26–66 | 2% |
| `entry`: Composer autoload, bootstrap, first `render()` (24 ms) | worker | 216 | 167–308 | 13% |
| first batch waits for the main thread, then mounts | main | 27 | 21–35 | 2% |
| first draw of that frame (platform) | main | 419 | 365–471 | 24% |
| gaps between sections | — | 31 | | 2% |
| **launch** (intent to first frame drawn) | — | **2,788** | | |

| Platform stages | PAM Native | Native | Difference |
| --- | ---: | ---: | ---: |
| process start (intent to `bindApplication`) | 401 | 389 | +12 |
| `bindApplication` | 361 | 175 | +186 |
| `bindApplication` to first frame drawn | 2,040 | 552 | +1,488 |
| **launch** | **2,788** | **1,077** | **+1,711 (2.59×)** |

- Nothing is missing. The segments add up to the launch (2,788 against
  2,788 ms, 1.00×; `timeToFullDisplayMs` 2,797 ms). PAM Native sections
  cover 55%, the platform phases they sit between cover 43%, and gaps cover
  2%, so 98% of the launch is in a named stage.
- Off the path, `bundleInstall` (thread `pam-asset-install`) takes 1,236 ms
  and starts 775 ms into the launch, from the content provider in
  `bindApplication`. `System.loadLibrary` takes 169 ms in parallel.
  `bundleResolve` (1,042 ms) is mostly the wait for the install.
- The first frame draws in 419 ms. That is the emulator rendering on the
  CPU: the Compose app's first `Choreographer#doFrame` and `DrawFrames` take
  just as long in its own traces. It is not a PAM Native cost.

**Conclusion and the three levers.** The bundle install dominates: the
launch thread waits 1,079 ms for it, which is 63% of the 1,711 ms gap to
Compose. The PHP side proper is small (`php_embed_init` 36 ms, the entry
script 216 ms), and the bridge to the first mount takes 27 ms.

1. **No bundle extraction on the path to the first frame** (phase 5; phase 6
   makes the bundle smaller). A later launch finds the bundle already
   extracted, so its wait shrinks to the tail of the library load (~115 ms):
   about −960 ms, a launch of ~1.8 s (~1.7×). The first launch after an
   install or update needs the bundle read in place, from an uncompressed
   APK asset or a mapped archive, or verified lazily. A `coldStartup`
   variant without `pm clear` should measure the later launch before that
   card starts.
2. **A lighter APK for `bindApplication`** (phase 6). The bind takes 186 ms
   more than in Compose. Inside it, the platform's `base.apk` slice (opening
   the APK) has a median of 318 ms in PAM Native against 170 ms in Compose
   (10 launches each in run 49410365304; both vary widely, 5–528 ms). A
   local `pam mobile build` APK is about 42 MB, with four ABIs and 227 loose
   asset entries. Per-ABI APKs or AABs and the bundle as one asset are
   estimated to save 100–190 ms.
3. **No PHP bootstrap on the path** (phase 5: boot image or precompiled
   bytecode). The entry script takes 216 ms with an empty opcache file cache:
   Composer autoload and the app bootstrap, plus `render()` of the first
   screen (24 ms). A boot snapshot saves up to ~190 ms (everything except
   the first render). A warm opcache file cache alone saves part of that,
   to be measured with the same no-`pm clear` variant.

Together, the three levers bring the later launch to about 1.5 s (~1.4×).
The 1.2× target of #702 also needs a faster first-launch path (lever 1) and
a smaller bind.
