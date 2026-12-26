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
| idle, 5 s after first frame¹ | anonymous RSS | 47,780 KiB | 42,044 KiB | 1.13–1.14× (+5.6 to +5.8 MiB) |
| idle, 5 s after first frame¹ | Java heap | 5,753 KiB | 5,248 KiB | 1.09–1.10× |
| 30 property patches | anonymous RSS | 51,004 KiB | 46,316 KiB | 1.10–1.12× |
| PHP state every 8 ms, 5 s | state changes produced (8 ms ticks completed) | 82–124 (median 92) | 365–424 (median 394) | — |
| PHP state every 8 ms, 5 s | frames drawn (`frameCount`) | 137–188 (median 154) | 149–207 (median 164) | 0.90–0.98× |
| PHP state every 8 ms, 5 s | screen patches applied (`PamNative.mount`) | 67–97 (median 77) | — | — |
| PHP state every 8 ms, 5 s | frame overrun P95 | 97.5 ms | 95.8 ms | 0.95–1.03× |
| 10,000-row list | frame overrun P99 | 86.5 ms | 86.1 ms | 1.00–1.05× |
| list with photos | frame overrun P99 | 83.7 ms | 91.7 ms | 0.83–1.12× |

¹ Runs 49405231794, 49405240136 and 49405245553 (2026-12-14), after
`idleMemory` stopped reopening the image list the PAM Router had persisted
(0 bitmap decodes per launch in both apps). The first three runs measured
71,264 against 42,340 KiB (+28.2 MiB) with that list open; see "Idle memory,
where it goes" below.

- Startup is stable across runs and well above the #702 target (at most
  1.2×). Idle memory on the launch screen is within its target (native +
  15 MB).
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

### Timers off the main thread (phase 3)

Board #797. `TimersModule` fires PHP timers on its own `pam-timers` thread
(Android) or serial queue (iOS) instead of the main thread. Three runs of
`android-native-baseline.yml` on 2026-12-16 (pam-native runs 49801096613,
49801105395 and 49801114275, head `0d00caa8`), 15 iterations per variant,
against the stream table above:

| | List before | List after | Bare before | Bare after |
| --- | ---: | ---: | ---: | ---: |
| `timer` median, 8 ms asked | 41.28 | 8.96 | 34.03 | 9.00 |
| `timer` P95 | 81.97 | 23.91 | 77.08 | 24.84 |
| interval between two handled ticks, median | 51.05 | 15.46 | 37.00 | 10.18 |
| ticks PHP handled per iteration (625 asked) | 87 | 235 | 120 | 369 |
| frames PAM Native drew | 158 | 171 | 163 | 189 |
| batches the host mounted (states on screen) | 76 | 124 | 83 | 173 |
| **states on screen per frame drawn** | 0.48 | **0.73** | 0.51 | **0.91** |

- Bare, the host now has a new batch for 0.91 of the frames (range 0.84–0.99
  over the 15 iterations), against 1 for the Compose app.
- With the list, PHP `render()` of the unchanged 10,000-row list is now the
  limit. It holds the worker for 9.5 ms in median and 45 ms at P95, and the
  timer result waits for it (`queue.result` P95 39 ms). That is phase 2.
- `queue.batch` (the batch waiting for its frame, about 41 ms) is unchanged.
  It is bounded by the emulator's ~55 ms CPU frames, and more ticks per frame
  only mean that PHP overwrites a state before the frame draws it.
- The `pam-timers` thread runs 30 ms (list) and 72 ms (bare) of the 5 s
  stream (1%). It does not exist in the `idleMemory` traces, since no timer
  was armed (0 threads and 0 slices in all 15).
- No other scenario moved outside the spread of the three reference runs.
  The `listWithImages` CPU-frame median ratio is the closest (0.51–0.54× then,
  0.66–0.74× now; PAM values 11.6–18.8 then, 14.1–22.3 ms now).

### Unchanged list in a re-rendered component (phase 2)

Board #822. With the timers off the main thread (phase 3, board #797), the
10,000-row list still held the PHP worker: `php.render` 9.52 ms in median and
45.11 ms at P95, against 0.25 and 2.47 ms bare.

**Where the time went** (headless showcase, `phpStateStream`, 300 ticks after
20 warm-up ticks, PHP 8.5 on x86): only one component renders on every tick,
`BenchmarkStream`. The state that changes (`$updates`, `$progress`) is its
own, so component reuse (`shouldUpdate()`, the dependency snapshot) correctly
renders it again. The list is not a child component but a
`NativeList::make($this->rows())` call inside the same `render()`, with the
same array every time. Packing that array was the repeated work: 2.9 ms per
call for 10,000 rows, of which `Wire::stringList` (one UTF-8 `preg_match` and
one size check per row) took nearly all and the `is_string` validation
0.16 ms.

**Fix.** The string-list components reuse the packed rows when they get the
same array again (`Internal\PackedLists`, one `===` per live list), the
encoder writes that packed property once for consecutive frames, and a new
list is checked for UTF-8 once over its joined rows. Headless, `render` went
from 2.43 to 0.17 ms in median and from 5.0 to 0.23 ms at P95.

Three runs of `android-native-baseline.yml` on 2026-12-16 with this change
over phase 3 (pam-native runs 49837142379, 49837156628 and 49837171593, head
`55a8f3f0`), against the three phase 3 runs (49801096613, 49801105395 and
49801114275), 15 iterations per variant, in milliseconds:

| | List before | List after | Bare before | Bare after |
| --- | ---: | ---: | ---: | ---: |
| `php.render` median | 9.52 | 0.29 | 0.25 | 0.28 |
| `php.render` P95 | 45.11 | 3.35 | 2.47 | 2.89 |
| `php.flush` (render pass) P95 | 49.04 | 9.90 | 6.05 | 8.14 |
| `queue.result` P95 | 39.46 | 16.30 | 10.11 | 12.84 |
| interval between two handled ticks, median | 15.46 | 10.70 | 10.18 | 10.29 |
| **states on screen per frame drawn** | 0.73 | **0.91** | 0.91 | 0.91 |

- The list variant now matches the bare one: the range over the 15 iterations
  is 0.87–1.01 states per frame with the list and 0.82–0.97 bare.
- The other scenarios did not move against the platform-native app measured
  in the same run. Run 49837142379 had a slower emulator: the native app,
  which this change does not touch, drew `propertyPatches` frames with a
  96 ms overrun median (64–76 ms in the reference runs), and every PAM value
  of that run is higher with it. `virtualizedListScroll` jank is the noisiest
  ratio (PAM ÷ native 0.45–0.52× before, 0.34–0.79× after); that scenario
  renders its list once and scrolls natively.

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
   makes the bundle smaller). A later launch already finds the bundle
   extracted (measured below): the wait drops from 1,015 to 105 ms, the tail
   of the library load, and the launch from 2.54× to 1.86×. What is left is
   the first launch after an install or update, which needs the bundle read
   in place, from an uncompressed APK asset or a mapped archive, or verified
   lazily: about −910 ms on that launch.
2. **A lighter APK for `bindApplication`** (phase 6). The bind takes 186 ms
   more than in Compose. Inside it, the platform's `base.apk` slice (opening
   the APK) has a median of 318 ms in PAM Native against 170 ms in Compose
   (10 launches each in run 49410365304; both vary widely, 5–528 ms). A
   local `pam mobile build` APK is about 42 MB, with four ABIs and 227 loose
   asset entries. Per-ABI APKs or AABs and the bundle as one asset are
   estimated to save 100–190 ms.
3. **No PHP bootstrap on the path** (phase 5: boot image or snapshot). The
   entry script takes 216 ms with an empty opcache file cache: Composer
   autoload and the app bootstrap, plus `render()` of the first screen
   (24 ms). A boot snapshot saves up to ~190 ms (everything except the first
   render). Precompiled bytecode alone does not: with the opcache file cache
   warm (below), the PHP side of the path stays where it was (411 against
   399 ms).

On a later launch, levers 2 and 3 bring PAM Native from 2.1 s to about 1.8 s
(~1.6×). The 1.2× target of #702 also needs a smaller bind and the work
between `onCreate` and the first frame that only a boot snapshot removes;
lever 1 is what keeps the first launch after an install or update in line.

#### A later launch

`coldStartupInstalled` launches the app once after `pm clear`, then measures
cold starts that keep the app's data, like every launch after the first one:
the bundle is extracted and the opcache file cache is warm. Three runs on
2026-12-15 (pam-native runs 49442780590, 49442791299 and 49442801831, head
`2531ede6`), 30 launches per app and scenario, next to the same runs'
`coldStartup`. Milliseconds, medians.

| Segment | First launch | Later launch | Difference |
| --- | ---: | ---: | ---: |
| process start (platform) | 472 | 463 | −9 |
| `bindApplication` (platform) | 286 | 305 | +19 |
| `PamActivity.onCreate` until it launches PHP | 198 | 74 | −124 |
| `awaitBundle` | 1,015 | 105 | **−910** |
| `runtime` + `php_embed_init` | 14 + 47 | 49 + 81 | +69 |
| `entry` (with the first `render()`) | 307 (30) | 237 (68) | −70 |
| first batch waits, mounts | 32 | 45 | +13 |
| first draw (platform) | 334 | 500 | +166 |
| **launch** PAM Native | **2,909** | **2,094** | **−815** |
| launch, platform-native app | 1,143 | 1,124 | −19 |
| PAM ÷ native | 2.54× | 1.86× | |

- The bundle is the whole difference between the two launches: the
  `bundleInstall` check of an extracted bundle takes 138 ms off the path
  (1,288 ms when it extracts), and `bundleResolve` no longer waits (0.1 ms).
- The PHP side does not shrink. `runtime`, `php_embed_init` and the entry
  script add up to 411 ms on the first launch and 399 ms on a later one (per
  launch, median). The bootstrap without the first render drops from 270 to
  185 ms with the warm file cache, but `php_embed_init`, the runtime start
  (opcache stamp) and the first `render()` take that back.
- The platform-native app takes as long either way (1,143 and 1,124 ms), as
  it should: it has no first-launch work.
- The first draw is longer on the later launch in all three runs (run
  medians 446–613 against 328–418 ms), and the app is not the reason. In
  the PAM Native launches the system UI redraws the navigation bar
  (`VRI[NavigationBar0]`, 45–65 frames in the traces opened) from about
  1 s after the intent until shortly after the first frame; the
  platform-native app never
  redraws it. Each of those frames goes through SurfaceFlinger and the
  composer HAL, which on this emulator compose on the CPU (2 vCPUs). The
  first launch draws its first frame at ~3 s, mostly after that burst; the
  later launch draws it at ~2 s, in the middle of it. In the first-draw
  window (end of `reportFullyDrawn()` to the end of the launch, medians per
  run):

  | | First launch | Later launch | Native, later launch |
  | --- | ---: | ---: | ---: |
  | navigation bar frames | 0–5 | 10–14 | 0 |
  | composer HAL CPU (ms) | 0–80 | 284–389 | 9–17 |
  | SurfaceFlinger + system UI CPU (ms) | 5–112 | 230–354 | 15–59 |
  | app `RenderThread` running / waiting for a CPU (ms) | 227–286 / 9–76 | 265–341 / 111–165 | 265–360 / 27–32 |

  The app's own first frame costs about the same (`RenderThread` running
  time moves by tens of ms under the same contention); the extra time is
  `RenderThread` waiting for a CPU. What makes the system UI animate the
  bar for PAM Native and not for the Compose app is still open. It is not
  the starting window's opaque navigation bar colour: with it transparent
  (`workflow_dispatch` run 49549872461, probe branch, not merged) the bar
  still draws 10 frames in the window and the composer HAL spends 249 ms.
  The answer is the appearance; see "Same appearance in both apps" below.

#### Same appearance in both apps

The showcase sets no `appearance.defaultMode`, so on the light emulator it
launches light. Until 2026-12-18 the `:contract` app used
`Theme.Material.NoActionBar`, a dark window. On a light launch over the
launcher the system UI animates the tint of the gesture handle
(`VRI[NavigationBar0]`, a frame per vsync until shortly after the first
frame), and on this emulator every one of those frames is composed on the
CPU. The platform-native app pays the same when it launches light. One run
per probe on 2026-12-16, 10 `coldStartupInstalled` launches per app,
medians:

| Run | Appearance PAM / native | Bar frames PAM | Bar frames native | PAM | Native | PAM ÷ native |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| 49809235095 | light / dark | 26–61 | 0 | 1,794 ms | 1,106 ms | 1.62× |
| 49898151369 | light / light | 35–57 | 27–42 | 1,830 ms | 1,490 ms | 1.23× |
| 49898156704 | dark / dark | 0 | 0 | 1,177 ms | 1,084 ms | 1.09× |

The `:contract` app now uses `Theme.Material.Light.NoActionBar`, the window
the showcase opens with (its content draws its own dark colours either way),
so the cold start ratios from here on compare equal launches. The tables
above, measured before the change, carry the light/dark difference in their
first draw. A dark app launches dark from the second launch on; its first
launch after an install is the subject of #834's fix.

#### The first launch without waiting for the seal

2026-12-16 (pam-native runs 49809235095, 49809240324 and 49809245971 on
`pam-team/798-bundle-first-start`, against 49789334102, 49789344558 and
49789354518 with only the install's trace sections), 10 `coldStartup`
launches per app and run. Milliseconds; the median of the three run
medians.

| Segment | Before | After | Difference |
| --- | ---: | ---: | ---: |
| process start (platform) | 366 | 456 | +90 |
| `bindApplication` (platform) | 346 | 280 | −66 |
| `PamActivity.onCreate` until it launches PHP | 152 | 121 | −31 |
| `awaitBundle` | 1,011 | 276 | **−735** |
| `runtime` + `php_embed_init` | 10 + 25 | 23 + 36 | +24 |
| `entry` | 341 | 320 | −21 |
| first draw (platform) | 459 | 487 | +28 |
| **launch** PAM Native | **2,924** | **2,061** | **−863** |
| PAM ÷ native (per run) | 2.36×, 2.46×, 2.17× | 1.89×, 2.06×, 1.85× | |

Inside `bundleInstall` (1,240 → 409 ms):

| Step | Before | After | |
| --- | ---: | ---: | --- |
| chunks: `inflate` / `verify` / `write` (span) | 225 / 219 / 243 | 201 / 220 / 213 | 3 workers, unchanged |
| `plain`: assets outside the chunks, one by one | 584 | 195 | no fsync per file |
| `drain`: waits for the workers and `plain` | 565 | 232 | |
| `inventory` + `syncFiles` + marker | 497 | — | after the first frame |

- The seal (inventory, fsync of every file on 16 threads, the completion
  marker) used to run before PHP; then it ran beside the entry script,
  which took 419–623 ms instead of 332–371 on this 2-vCPU emulator. It now
  waits until two frames after the first commit. `coldStartupInstalled`
  reuses the sealed release in every run (no `index` section), so the seal
  finishes before the next launch.
- `plain` copies the bundle files that are not PHP (licenses, Markdown,
  Composer JSON, XSD: 228 in an e2e app). Each one was fsynced before its
  rename, on the thread the install drains last.

### Idle memory, where it goes (#732)

The +28.2 MiB of the first three runs (¹ above) was not idle memory of the
launch screen. A cold start of the PAM app reopens the stack its `Router`
persisted
(`Router::restoreState()`, on by default), and in the full contract
`idleMemory` runs after `listWithImages`. Every measured PAM idle launch of
the three runs reopened the image list and decoded its 48 bitmaps (48
`decodeBitmap` slices per iteration in the perfetto traces, 0 for the native
app, which always opens on its launch screen). That accounts for about
22.5 MiB: 71,124 KiB in the contract against 48,064 KiB for the same app
launched alone on its launch screen (run 49388698495). `idleMemory` now pops
back to the launch screen and stops the process before each measured launch.

On the launch screen, `PamNativeBenchmark.idleMemory` with
`pamIdleMemoryDetail=true` saves `/proc/<pid>/status`, `/proc/<pid>/smaps`
and `dumpsys meminfo -d` 5 s after the first frame, and
`benchmarks/mobile/idle_memory.py` groups the anonymous memory by mapping.
Three runs on 2026-12-14 (pam-native runs 49387360633, 49388698495 and
49388704276), medians of 5 launches per app and run; the last column is the
range of the three runs:

| Group (smaps `Anonymous`, KiB) | PAM Native | Native | PAM − native |
| --- | ---: | ---: | ---: |
| Native malloc (scudo) | 16,900 | 14,196 | +2,664 to +2,736 |
| Zend MM chunks (PHP heap) | 2,424 | 0 | +2,424 |
| PAM engine .so (.data, .bss, relro) | 636 | 0 | +636 |
| Java heap (ART spaces) | 4,388 | 4,064 | +308 to +328 |
| Thread stacks | 504 | 416 | +76 to +116 |
| Other .so (.data, .bss, relro) | 2,120 | 2,088 | +28 to +32 |
| Dex, OAT, ART files | 24 | 12 | +12 |
| ART runtime (other dalvik-*) | 19,644 | 19,724 | −80 to −72 |
| Other | 608 | 596 | +8 to +12 |
| **smaps Anonymous** | 47,312 | 41,076 | +6,096 to +6,236 |
| **RssAnon (`/proc` status)** | 46,860 | 40,808 | +5,924 to +6,052 |

The named groups explain 102–103% of the RssAnon difference (smaps sums a
few pages more than `/proc` status). The idle gap on the launch screen is
about 6 MiB, under the #702 target of native + 15 MB.

The engine is mapped straight from `base.apk` (`extractNativeLibs=false`), so
smaps names its segments after the APK, not `libpam_native_android.so`.
`idle_memory.py` counts the run of APK mappings around an executable one,
with its `.bss`, as the engine. Its 636 KiB are mostly the relocated relro
(564 KiB): fewer relocations in the engine (phase 6, package; #707) shrink
them.

Outside RssAnon, the OPcache shared memory is resident at 8,728 KiB
(`RssShmem` 9,592 KiB against 868 KiB; `Other dev` in `dumpsys meminfo`). It
counts in PSS, not in the `memoryRssAnonLastKb` metric. The PHP counters at
the idle point: Zend heap 4,096 KiB reserved and 1,399 KiB used, OPcache
21,036 KiB used by 125 scripts, interned strings 4,698 of 16,384 KiB. The Java
heap after GC holds 1,294 KiB of app objects, 423 KiB of them `byte[]`.

Levers, largest first, with the #702 phase that owns them:

1. **OPcache shared memory, about 8.5 MiB of PSS (phase 7, arenas).** 21 MiB
   of 128 MiB are used and 8.7 MiB are resident. Untouched pages are never
   resident, so `opcache.memory_consumption` and `max_accelerated_files`
   barely count. The interned strings buffer does: its hash table, a quarter
   of the buffer, is filled at start-up and counts in the "used" figure
   (4,698 KiB used = 4,096 KiB of table + about 600 KiB of strings). Since
   board #1173 the host reserves PHP's default 8 MiB instead of 16: the
   resident shared memory drops 2,048 KiB (8,624 → 6,576 KiB, Pss Total
   difference from native +15.2 → +11.9 MiB, runs 51678433705 and
   51678439749 against main's 51678436726 and 51678442961, 4 vCPUs).
   Still to measure: loading scripts from the file cache without a shared
   segment.
2. **Native malloc, about 2.7 MiB (phase 7).** Allocations outside the Zend
   heap, not attributed yet (engine start-up, the bridge and ICU are the
   candidates). Since board #1225 the baseline's `native-heap.md` splits it
   by library and engine function (heapprofd on the same idle point).
3. **Zend MM chunks, about 2.4 MiB (phase 7).** Two 2 MiB chunks are
   resident for 1.4 MiB in use. Releasing the cached chunk after boot
   (`gc_mem_caches()`) or a smaller first chunk saves up to about 1 MiB.

The 6 MB of `.apk mmap` PSS that PAM adds over native are file-backed pages of
the PHP bundle and engine inside the APK (phase 6, package), outside RssAnon.
