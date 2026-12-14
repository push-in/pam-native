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
