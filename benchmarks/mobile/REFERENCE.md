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
