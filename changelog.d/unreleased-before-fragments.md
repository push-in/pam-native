- Performance (epic #702): on Android and iOS, a structural patch (a row, a
  toast or a badge joining or leaving the screen) lays out only what it
  touched, as property patches and the PAM Desktop engine already did. It
  used to lay out the whole tree and ask the host to measure every text
  again: with a toast shown and hidden 500 times over a 300-row
  `ScrollView`, the host text measurer went from 90,768 calls to 1,268, and
  the engine's instructions per patch dropped by 76%. The batches are
  byte-for-byte the same as with a full layout. A patch that follows a
  change of viewport, text scale, insets, keyboard, surface policy, text
  measurer or fonts still lays out the whole tree (board #1213).

- Fix: two cases where the incremental layout of a patch differed from a
  full layout. A modal (laid out on its own surface) inside a container that
  was laid out again kept the frames of its place in the container's flow,
  and a list row whose margins took its whole height reused a wrong row
  extent. `scripts/engine-check.sh` now checks the golden corpus against a
  full-layout build of the engine (board #1213).

- `Timers::every()` and `$this->timers()->every()` accept intervals down to
  8 ms (one frame at 120 Hz), and `Timers::MIN_INTERVAL_MS` holds the limit.
  They stopped at 16 ms, so state that changes at 120 Hz had to re-arm
  `Timers::timeout()` from each callback, and that chain fell behind by the
  host's and the worker's delay on every tick (about 92 updates a second for
  125 asked on the Android baseline). The showcase stream screens now use
  `every(8)` (board #1197).

- Android: a `Button` no longer lifts itself with the Material theme's
  state list animator (2 dp of elevation, 4 dp more while pressed). Every
  button cast a shadow that iOS and Compose Material 3 buttons do not have,
  and the render thread drew it again on each frame that crossed it: on the
  120 Hz stream benchmark, two shadow ops per frame. The animator also reset
  an authored `elevation` on each press or enabled change. A button now has
  only the elevation its style gives it; the press ripple stays (board #1211).

- Performance (epic #702): a component passed as a child to an element
  builder (`Column::make($this->clock)`) now updates without its parent
  rendering, as one placed by a `.pam` component tag already did. Before, a
  change in the child ran the parent's `render()` again and the encoder walked
  the parent's whole new tree, so the cost of a one-`Text` change grew with
  the parent: a clock ticking at 120 Hz next to 500 inline rows took 2.9 ms
  per tick on the host build (100 rows: 0.59 ms). Now 0.30 ms (100 rows:
  0.13 ms). Recording where builders place their component children costs
  about 4% of a full render of 1,000 trivial child components. The result
  is the tree a full render produces (checked in `granular_render.php`, also
  next to holes and under nested builders); a child used twice by one render
  (also through `toElement()`), passed only as an element, or built in a
  lazy list row still renders its parent.

- Android benchmark builds no longer write a `PamNativePerf` log line for
  every commit. At 120 state updates a second, each line woke logd and the
  logcat reader, and they took the UI thread's CPU in the middle of the
  frame: in the `phpStateStreamBare` macrobenchmark, the UI thread spent
  0.51 ms per frame preempted inside the commit, against 0.005 ms in the
  platform app, so the scoreboard of epic #702 counted a cost that release
  builds never pay (board #1211). The `PamNative.mount` trace section still
  measures each commit; debug builds keep the full line behind
  `setprop log.tag.PamNativePerf DEBUG`.

- CI: before the one retry of the Android instrumented tests, the emulator is
  restored. A test that changed `wm size`, `wm density`, `font_scale` or the
  fold state and crashed before its `@After` left the whole second attempt on
  a tablet-sized screen, where 4 text-measure tests failed and turned the job
  red (pam-native#423, API 26). `scripts/ci-flaky-retry.py` now waits for the
  emulator (60 s; a device that does not come back gets no second attempt and
  a clear error), resets size, density, font scale, fold state, lock screen
  and foreground app (a reset command that fails is logged and the retry goes
  on), and prints size, density and font scale before each attempt
  (board #1124).

- Benchmarks: the cold-start reports break `PamActivity.onCreate` and the
  first mount down step by step (theme, appearance, views, runtime, modules,
  window, content; the renderer's mutations, sliced mount, lists and layout),
  and compare the render thread's way to the first frame in both apps (the
  window's `setSurface`, the wait until the first `DrawFrames`, and that
  draw), so a gap after the bind shows whether it is the host's own work or
  the main thread waiting for the EGL context (board #1198).

- `Timers::every()` keeps a fixed cadence. Each tick used to wait a whole
  interval after PHP handled the previous one, so the host's and the worker's
  delay added up: `every(16)` ran at about 54 Hz, and a clock ticking with
  `every(1_000)` fell behind by a few milliseconds a second. Now tick n is due
  n intervals after the call, and ticks that came due while PHP was busy are
  skipped instead of run in a burst (board #1193).

- Android: a cold start reads the OPcache file cache into the page cache
  from the process start, on four threads beside the bundle install and the
  engine library load. When the app had not run for a while, PHP loaded each
  compiled script from disk one at a time, and the showcase's entry script
  took 160-500 ms in median on the 4-vCPU emulator; it now takes 55 ms, as
  with a warm cache (board #1191). Only the page cache is filled (the app's
  memory does not grow), at most 32 MiB, and the threads end once it is read.

- Performance (epic #702): the native tree encoder keeps the encoded bytes of
  large property values (4 KB and up, such as the packed rows of a
  `NativeList`) between frames while the component passes the same PHP
  string again. A render that only changes a status text next to a list of
  10,000 rows no longer copies the ~320 KB of rows into a new buffer, checks
  them again, or compares them byte by byte against the last frame. Host
  build: 37.5 µs to 11.6 µs per frame for that screen. The frames are
  byte-for-byte the same; `native_encoder_equivalence.php` covers the shared
  values (same string, same bytes in a new string, changed string, one string
  as text and as binary, invalid UTF-8, template-encoded values).
  The encoder also stops testing every row of a `VirtualizedList::of()`
  list against the window on each frame: rows outside the window only grow
  the placeholder run, so it walks the window ranges and builds those rows.
  Host build, a status change next to a 10,000-message chat: 0.21 ms to
  0.17 ms per frame (50,000 messages: 0.51 ms to 0.28 ms).

- Android: OPcache reserves 8 MiB for interned strings, PHP's default,
  instead of 16. The buffer's hash table, a quarter of it, is resident from
  the start, so an idle application keeps 2 MiB less memory (board #1173).
  The showcase interns under 1 MiB of strings; an application that fills the
  buffer keeps working, with the extra strings stored per script.

- Benchmarks: the Android baseline run fails when the idle memory of PAM
  Native, by `dumpsys meminfo` Pss Total (OPcache's shared memory included),
  is more than native + 15 MB, the board #702 target (board #1179).

- Benchmarks: the board #702 goals are read on a 4-vCPU emulator, with a
  2-vCPU pass beside it as a stress reading (ADR 0047). Pull requests run the
  4-vCPU pass; a weekly run and `workflow_dispatch` with `4,2` run both in one
  run. Every native baseline report's title gives the emulator's vCPU count,
  and `benchmarks/mobile/vcpus.py` puts the goal lines of both passes side by
  side (cold start, frame overrun P95/P99, idle RAM, new state per frame).
  Earlier baseline numbers came from 2 vCPUs and compare with the 2-vCPU
  column only (board #1150).

- Performance: a data-driven list (`VirtualizedList::of`) with a `static`
  row builder reuses its rows when its component renders again. A row whose
  key and item (`===`) are unchanged is neither built nor diffed again, so a
  chat receiving a message from PHP builds that row instead of every row on
  screen: on the showcase chat, the encode of each message fell from
  1.18-1.61 ms to 0.29-0.37 ms with the native encoder, with byte-identical
  frames. A row is still built again when its item, the
  builder's captured variables or (for a builder that takes it) its index
  change, when it read tracked state or mounted a component, and after a
  global invalidation. Only a closure written `static fn`/`static function`
  is reused; any other builder (a plain `fn`, a callable such as
  `self::row(...)`) is built on every render. Items and captured variables
  are compared with `===`, so an object mutated in place keeps its row:
  replace it (board #1095).
