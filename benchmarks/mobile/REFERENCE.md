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
   of 128 MiB are used and 8.7 MiB are resident. To measure: sizing
   `opcache.memory_consumption` and `opcache.interned_strings_buffer` to the
   app (4.7 of 16 MiB interned strings used), and loading scripts from the
   file cache without a shared segment.
2. **Native malloc, about 2.7 MiB (phase 7).** Allocations outside the Zend
   heap, not attributed yet (engine start-up, the bridge and ICU are the
   candidates). The next step is heapprofd on the same scenario.
3. **Zend MM chunks, about 2.4 MiB (phase 7).** Two 2 MiB chunks are
   resident for 1.4 MiB in use. Releasing the cached chunk after boot
   (`gc_mem_caches()`) or a smaller first chunk saves up to about 1 MiB.

The 6 MB of `.apk mmap` PSS that PAM adds over native are file-backed pages of
the PHP bundle and engine inside the APK (phase 6, package), outside RssAnon.
