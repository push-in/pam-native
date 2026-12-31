# Changelog

## 1.61.1 - 2026-12-31

- **Security:** on iOS, importing a picked file refuses a symbolic link (one
  into the app's container would have imported the app's own files), a
  directory or any other item that is not a regular file, and the document
  picker hands over copies (`asCopy`) that are deleted once imported.

- **Security:** on Android, `importUri` and every picker import refuse a URI
  of the app's own content providers (its FileProvider or any authority of
  the app), besides any scheme other than `content`.

- **Security:** on Android, a deep link reaches PHP only when one of the
  app's declared links matches it; an explicit intent with any other `data`
  is ignored, as on iOS. `docs/navigation.md` says what a declared link may
  still carry.

- **Security:** releases attest their assets in a job of its own. The iOS,
  Android and PHP SDK packaging jobs, which run xcodebuild, Gradle and its
  Maven dependencies, no longer get an OIDC token: they report the SHA-256 of
  each file they built, and the new `attest` job, which checks nothing out,
  downloads the artifacts by ID, refuses any digest mismatch (the
  accessibility evidence included) and attests only the files it checked. A
  compromised build dependency can no longer request a provenance attestation
  of `push-in/pam-native` for a file of its choosing. The SBOM is generated in
  the PHP SDK job and attested by `attest`.

- **Security:** on iOS, OTA slots move from
  `Documents/pam/{updates,ota-releases}`, which iCloud and Finder back up,
  to `Library/Application Support/pam/`, excluded from backups. The host
  hashed `active.bundle` against `active.json` only, and both sat in the
  same directory, so an edited backup restore could plant PHP that ran inside
  the app with its keychain and session. Now the host reads slots only from
  the new directories and deletes what is left in `Documents` on the first
  launch, without reading it: the update is downloaded again. The host passes
  the path to PHP as `PAM_NATIVE_UPDATES_DIR`, and
  `UpdateSlotManager::forRuntime()` prefers it. The record of the newest
  activated OTA sequence (`updates.sequence`) moves along with the slots, so
  the anti-replay check keeps refusing older manifests after the move.
  Android is unchanged (`allowBackup=false`).

- Android: release and benchmark APKs carry less Composer metadata. The
  `installed.json` drops `extra.pam` (the commands of the `pam` CLI, which
  the device never runs), and each `composer.json` of the SDK and of the
  PAM Native plugins becomes a marker with only the package name: on the
  device these files only bound a package, and nothing reads their content.
  The empty app's APK is 3,152 bytes smaller. The app's own
  `composer.json`, other packages' manifests and iOS bundles are unchanged.

- iOS: lists of strings show their rows. `NativeList::make()`,
  `FlatList::make()` with strings, `SectionList::make()` and the legacy
  `VirtualizedList::make()` came out empty on iOS (the rows, `rowHeight` and
  the section headers were decoded and never drawn), so the list did not
  scroll. They now draw like on Android: one row per item at `rowHeight`
  (48 pt by default), 16 pt text, bold section headers that read as headers,
  the list's `textColor`, `initialScrollIndex`, `inverted` and the
  horizontal axis, with recycled labels for the rows on screen and the
  prefetch window only. A `rowHeight` is at most 2,000 pt there, so a huge
  or infinite one no longer stops the app, and a list filtered while
  scrolled past its new end lands on that end instead of showing nothing.

- Tests: the route check cache test (`arch_v2_route_compiler.php`) and the
  route stamp test in `tests/cli/unit.php` give the edited file an mtime two
  seconds ahead instead of counting on the write and the check landing in the
  same second. When the clock turned between the two, the file was older than
  the check, was cached as it should be, and the test failed.

- iOS: an app with fewer than four `ios.orientations` opened scaled in a
  window on iPadOS 26 and later: `UIRequiresFullScreen`, which `ios:prepare`
  writes for App Store validation, is deprecated there and only scales the
  app when the user resizes it. `ios:prepare` now also writes
  `UIRequiresFullScreenIgnoredStartingWithVersion` = 26, so iPadOS 26.2 and
  later resize the scene like any other, and the host locks the scene's
  orientation with `prefersInterfaceOrientationLocked` while it fills the
  screen. Earlier versions and apps with all four orientations are unchanged.

- Tests: two CI contracts no longer depend on the simulator's or emulator's
  speed. The iOS modal test waits for the modal to present and then for
  editing to end (5 s ceiling) instead of 0.05 s and 0.6 s, and checks that
  the field was editing first. The Android settling-tap pager test treats a
  pager that came to rest before the tap as inconclusive and tries again (3
  attempts); a valid attempt still fails on zero or repeated momentum ends.

- Fixed: `pam dev` on Android stopped with "cannot bind hot
  reload server on 127.0.0.1:<port>: Address already in use (another `pam
  dev`?)" when no other session was running. The host port is the app's
  device port, 39100-39899, which lies inside the Linux ephemeral range, so
  any outgoing connection on the computer can hold it. Without
  `PAM_NATIVE_ANDROID_DEV_PORT`, `pam dev` and `dev:serve` now listen on a
  free port the OS picks when that one is taken, print it, and point
  `adb reverse` at it (the device port does not change). A port set through
  `PAM_NATIVE_ANDROID_DEV_PORT`, or `dev:serve` with
  `PAM_NATIVE_DEV_NO_ADB=1`, still stops with the error, which now says the
  port is taken by another program and what to do.

- iOS: `PushEventHandler` gains an optional
  `presentationOptions(for:)` hook. The host's `willPresent` uses its answer
  for a push that arrives while the app is in the foreground, so a plugin
  can hide an APNs alert that one of its rules suppresses (`[]`). Handlers
  without the hook, or that return `nil`, keep banner, list, sound and badge.

- PHPStan: `Pam\Native\Async\Thenable` is generic (`@template-covariant T`,
  the fulfilled value's type), so a typed callback such as
  `$client->get('/me')->then(fn (Response $r) => ...)` no longer fails
  `argument.type` at level 5 and above. `PendingResponse` is a
  `Thenable<Response>`, `text()` a `Thenable<string>`, `json()` a
  `Thenable<mixed>`; `Promise` is `Promise<T>` with typed `resolved()`,
  `from()`, `all()` and `value()`. `then()`, `catch()` and `finally()` return
  `Thenable<mixed>`, and rejections stay `Throwable` (narrow with
  `instanceof`). PHPDoc only: no runtime change. `T` defaults to `mixed`, so
  code that names a bare `Thenable` or `Promise` gets no new
  `missingType.generics` report. Plugins can now declare
  `@return Thenable<string>` and similar on their APIs.

- A component instance used in more than one place, by its owner's
  `render()` and by a component the owner renders
  (`Column::make(View::make($this->clock), $this->inner)` with `$inner`
  also placing `$this->clock`), or moved to another parent while memoized,
  no longer leaves a stale copy on screen when its state changes. Its
  changes only reached the parent it last rendered under, so the other
  parent kept its memoized render with the old element. A full render of
  1,000 memoized children costs 0.5% more instructions (callgrind).

- Fixed (Android): an app with `appearance.defaultMode: dark` showed a light
  starting window on a light system on its first launch after install or
  `pm clear` (every launch on Android 8–11), then switched to dark, and the
  system animated the gesture handle between the two. PamActivity now starts
  with `Theme.PamNative.Starting`, which the build generates with the dark
  palette and `darkLogo` in every configuration; Android 13+ goes back to the
  DayNight starting window once the user picks Light or System. The dark logo
  is still stored once in the APK. `light`, `system` and no `defaultMode`
  generate the same resources as before. See `docs/appearance.md`.

- Fix (Android, iOS): an app crashed on launch (SIGSEGV on the PHP worker)
  when code in the global namespace checked for a bridge function with a
  literal name, such as `function_exists('pam_native_commit')` or
  `is_callable('pam_native_error')`. OPcache's optimizer folds those calls
  and reads the module of the function it finds; the bridges registered
  their functions without one. They are now registered under the standard
  module, the way PHP registers a SAPI's functions and the PAM runtime
  registers its own.

- Performance: the cycle collection the runtime runs between
  frames adapts its root budget, as PHP's own collector does. With a fixed
  budget of 40,000 roots, a component holding 40,000 or more arrays (a chat
  with 50,000 messages in a `VirtualizedList::of`) ran a full collection
  after every change and freed nothing: each change copies the list, and
  releasing the old copy puts every item back in the root buffer. A
  collection that frees fewer than 100 values now moves the budget to its
  roots plus the base budget; a productive one lowers it a step, back to the
  base. Host build, one new message per tick: 221 collections in 220 ticks
  (~5 ms per tick at 50,000 messages, ~10 ms at 100,000) to 1. Cyclic garbage
  is still collected after the base budget of new roots
  (`frame_cycle_collection.php`). `PAM_NATIVE_FRAME_GC` is unchanged.

- iOS: OPcache reserves 8 MiB for interned strings, PHP's default, instead
  of 16, as Android already does. The buffer's hash table, a
  quarter of it, is written at start-up and stays in the app's memory
  footprint, so an idle application keeps 2 MiB less. The
  showcase interns about 600 KiB of strings; an application that fills the
  buffer keeps working, with the extra strings stored per script.

- iOS: the `[PamNativePerf] php` boot line logs `opcache=on|off`, the OPcache
  setting the host asks for, instead of a fixed `opcache=file-cache` that read
  as the storage mode even with shared memory. The mode stays on the bridge's
  first batch line (`opcache=shm|file-only|off`).

- iOS: small batches of a PHP state stream that pile up during one long
  frame are committed in that frame's tick again, as on Android. The
  heavy-commit rule (32 or more mutations wait for the commit after Core
  Animation's) counted every update of every pending batch; an update now
  counts once per node and property, and a layout once per node, across the
  pending batches.

- Scroll-driven motion: `->scrollDriven(ScrollDriver)` binds opacity,
  translation, scale or rotation of a view to the scroll offset of the
  `Scroll` or list whose `nativeRef` it names, on the UI thread, with no PHP
  event while the user scrolls (a header that fades and lifts, parallax, a bar
  that appears after the first screen). Each track is a worklet whose input is
  the offset in dp/pt; `ScrollAxis::Horizontal` reads a pager's x offset. A
  driven view follows the closest scroll view of that name, so the same screen
  pushed twice keeps its headers apart. New extension property
  `ScrollDriver` (1043); a renderer that predates it leaves the view static.
  Android and iOS; see "Scroll-driven motion" in docs/animations.md.

- Android: apps carry their third-party notices (ADR 0043). The
  build writes a `NOTICES` asset with the license texts of the PHP runtime
  (from the runtime's `THIRD-PARTY-NOTICES`; a runtime from an older PAM
  release prints a warning and still builds), of every Composer package the
  bundle ships and of the Android libraries in the APK, from their POMs
  (Gradle task `pamThirdPartyNotices<Variant>`). An Android library under
  Google's proprietary SDK terms (ML Kit, Play Core, Play Integrity) is
  listed with the link to its terms; one under a license outside the host's
  short table, or without one, is listed with what its POM declares and
  named in a build warning (`-Ppam.notices.strict=true` fails the build
  instead).
  `Licenses::notices($callback, $failure)` reads the asset for an app's
  licenses screen; see `docs/third-party-notices.md`. An app file named
  `NOTICES` at the project root now fails the build. `Files::copyAsset()` and
  `Files::read()` take an optional `$failure` callback.

- Android: the OPcache prefetch at process start reads through 8 KiB buffers
  instead of 128 KiB ones. The four 128 KiB buffers went to ART's large object
  space, which an idle app never gives back, and kept 512 KiB of garbage
  resident after every launch.

- Android: a hidden app keeps its decoded photos, as Coil does, and drops them
  when the process goes to the cached list (`TRIM_MEMORY_BACKGROUND` and up) or
  on critical memory pressure. Emptying the photo cache on
  `TRIM_MEMORY_UI_HIDDEN` (or 5 s after `onStop`) made the first scroll back
  from a quick app switch decode and upload every offscreen photo again.

- Android: a cold start no longer makes the main thread wait for
  SharedPreferences. The appearance mode and the text scale files start
  loading on the bundle install's thread when the process starts, instead of
  on the first read from `attachBaseContext` and `launchRuntime`, where the
  main thread slept up to 65 ms for the loader thread while the install's
  threads were being created. Android 12 and later no longer read the
  appearance mode in `attachBaseContext` at all: the system applies the
  per-app night mode there.

- Benchmarks: `benchmarks/mobile/frames.py --pam <runs> --native <runs>`
  pools several runs of the platform-native baseline and gives, for every
  frame scenario, the PAM Native ÷ native ratio of the CPU frame time
  P50/P90/P99 and the overrun P99 per run, their geometric mean and a 95%
  interval, read against the ±5% frame goal; the new state per frame of the
  streams too. One run did not settle that goal: the same commit gave 1.01×
  to 1.29× for the `phpStateStream` P99.

- Benchmarks: the Android baseline fails at 4 vCPUs when a PHP state stream
  shows a new state on fewer frames than 0.98× the native app's, like it
  already did for idle memory. The earlier commit deferral (0.975×)
  had reached `main` without failing a job.

- Benchmarks: the Android native baseline's `virtualizedListScroll` and
  `listWithImages` swipe with event times on a fixed grid (12 moves, 33 ms
  apart), injected without waiting for the app, and wait 3 s after the last
  swipe on both apps. UiAutomator's swipe stamped each event when the app let
  it go out, 26 to 79 ms apart on the emulator, and both velocity trackers drop
  samples more than 40 ms apart: the Compose app flung after the last swipe in
  3 of 10 iterations and PAM Native in 9 of 10. Waiting only for UiAutomator's
  idle state also cut the Compose fling out of the trace.

- Benchmarks: `phpStateStream` starts with the list six swipes away from its
  top, and the swipes stop with the stream. From the top, the alternating
  swipes flung the list back into its edge, and the overscroll stretch frames
  (100-260 ms on the emulator, in both apps) were the scenario's P99. The
  swipes also kept going for up to 900 ms after the stream, and in
  `phpStateStreamBare` the list came back at its top under them.

- CI: the iOS jobs test the same PHP runtime as the Android ones, PHP 8.5.13
  and 8.4.28 from PAM v2.2.30. `runtime/catalog.json` still named 8.5.12-r1,
  an iOS runtime without shared memory, so OPcache ran in file-cache mode and
  the iOS benchmarks measured a configuration no app gets.
  `scripts/prepare-android-runtime.sh` now fails when the repository's
  catalog differs from the pinned PAM release's, so a new runtime tag moves
  both platforms.

- Performance: the native tree encoder (Android and iOS) no
  longer walks and encodes the whole tree on every frame. Like the PHP
  `TreeEncoder`, it now caches the encoded subtree of each keyed, DOM or
  reusable element by path, and the patch skips the subtrees the last frame
  emitted. Host build, a timer `Text` changing every tick next to a memoized
  component: 50 µs to 3 µs of encode per tick with 150 unchanged nodes,
  208 µs to 4 µs with 600, 3.4 ms to 43 µs with 6,000. The first frame of a
  tree made of 2,000 keyed rows costs about 7% more. Frames, callbacks and
  errors stay byte-for-byte those of the PHP encoder; the identity collision
  of a DOM id with a node inside an unchanged subtree now reports the same
  path as the PHP encoder.

- Fix: the PHP `TreeEncoder` no longer reuses subtrees encoded under a
  previous `TextScalePolicy`: after `TextScalePolicy::set()` or `reset()`,
  memoized `Text` and `Input` elements get the new font scale cap.

- Android: small batches of a PHP state stream that pile up during one long
  frame are committed in the next frame again. The heavy-commit rule (32 or
  more mutations leave the frame) counted every update of every pending
  batch, so 7 ticks that change the same few properties passed it, and the
  frame after them drew without the new state: 50 of the 58 stream frames
  without a new state on the CI emulator with 4 vCPUs. An update now counts
  once per node and property, and a layout once per node, across the pending
  batches.

- Performance: `VirtualizedList::of` keeps its keys across renders. The
  items of the list's previous render (an unchanged array, one with items
  added or removed at its start or end, or with a few edited) keep their
  keys, and only new or edited items get their key computed, instead of
  every item on every render. On a 10,000-message chat (host, one core,
  median of 3 rounds), the PHP time of `of()` for a new message fell from
  2.25 ms to 0.40 ms, for an edited message from 2.16 ms to 0.43 ms, and
  for an unchanged list from 2.03 ms to 0.013 ms; a list replaced on every
  render also got faster (1.95 to 1.35 ms), with the same keys. It applies
  to the default key and to a `static` `$key` taking the item only; an
  object item mutated in place keeps its key, like its row.

- App size: release builds no longer package the `AGENTS.md`
  and `CLAUDE.md` guides that `pam init` writes for coding agents, the SDK's
  seven CLI launchers (`packages/native/bin`) or the repository's
  `ci/quarantine.txt`, none of which the device reads. The launchers are
  still staged while the release autoloader is written, because
  `pam composer` resolves its command through them, and removed right after;
  `ci/` leaves the Composer dist. Debug bundles (`pam dev`) are unchanged.
  The empty-app benchmark APK (arm64, pam 2.2.43) goes from 9,319,742 to
  9,302,372 bytes.

- Benchmarks: the Compose reference app's `phpStateStream` and `chatStream`
  tick on the fixed cadence of `Timers::every(8)`, overdue ticks skipped,
  instead of a `delay(8)` loop that fell behind by each wake-up's delay. The
  native side made about 90 changes a second for the 125 asked, fewer than
  PAM Native with `every(8)`, so the two apps no longer did the same work.

- Benchmarks: the Android native baseline records a heapprofd profile of
  each app from launch to the idle point and reports, in `native-heap.md`,
  which libraries and which engine functions hold the `malloc` memory still
  allocated there. PAM's native heap was 2.4 MiB above the Compose app's with
  nothing to say where it went, and the idle memory target has 2 MiB left.

- Contributing: a pull request describes its user-visible change in a
  fragment, a new file in `changelog.d/` (see `changelog.d/README.md`),
  instead of adding it on top of `## Unreleased`, so merging one pull request
  no longer leaves the others in conflict on `CHANGELOG.md`. CI refuses a new
  entry written straight into `## Unreleased`. The version pull request runs
  `scripts/changelog-release.py X.Y.Z`, which writes the release's section
  from the fragments as they are written, the newest first. The release
  workflow and `scripts/composer-package.sh validate-tag` refuse a release
  that leaves a fragment behind or has no section for its version.

- Performance: on Android and iOS, a structural patch (a row, a
  toast or a badge joining or leaving the screen) lays out only what it
  touched, as property patches and the PAM Desktop engine already did. It
  used to lay out the whole tree and ask the host to measure every text
  again: with a toast shown and hidden 500 times over a 300-row
  `ScrollView`, the host text measurer went from 90,768 calls to 1,268, and
  the engine's instructions per patch dropped by 76%. The batches are
  byte-for-byte the same as with a full layout. A patch that follows a
  change of viewport, text scale, insets, keyboard, surface policy, text
  measurer or fonts still lays out the whole tree.

- Fix: two cases where the incremental layout of a patch differed from a
  full layout. A modal (laid out on its own surface) inside a container that
  was laid out again kept the frames of its place in the container's flow,
  and a list row whose margins took its whole height reused a wrong row
  extent. `scripts/engine-check.sh` now checks the golden corpus against a
  full-layout build of the engine.

- `Timers::every()` and `$this->timers()->every()` accept intervals down to
  8 ms (one frame at 120 Hz), and `Timers::MIN_INTERVAL_MS` holds the limit.
  They stopped at 16 ms, so state that changes at 120 Hz had to re-arm
  `Timers::timeout()` from each callback, and that chain fell behind by the
  host's and the worker's delay on every tick (about 92 updates a second for
  125 asked on the Android baseline). The showcase stream screens now use
  `every(8)`.

- Android: a `Button` no longer lifts itself with the Material theme's
  state list animator (2 dp of elevation, 4 dp more while pressed). Every
  button cast a shadow that iOS and Compose Material 3 buttons do not have,
  and the render thread drew it again on each frame that crossed it: on the
  120 Hz stream benchmark, two shadow ops per frame. The animator also reset
  an authored `elevation` on each press or enabled change. A button now has
  only the elevation its style gives it; the press ripple stays.

- Performance: a component passed as a child to an element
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
  platform app, so the performance scoreboard counted a cost that release
  builds never pay. The `PamNative.mount` trace section still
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
  on), and prints size, density and font scale before each attempt.

- Benchmarks: the cold-start reports break `PamActivity.onCreate` and the
  first mount down step by step (theme, appearance, views, runtime, modules,
  window, content; the renderer's mutations, sliced mount, lists and layout),
  and compare the render thread's way to the first frame in both apps (the
  window's `setSurface`, the wait until the first `DrawFrames`, and that
  draw), so a gap after the bind shows whether it is the host's own work or
  the main thread waiting for the EGL context.

- `Timers::every()` keeps a fixed cadence. Each tick used to wait a whole
  interval after PHP handled the previous one, so the host's and the worker's
  delay added up: `every(16)` ran at about 54 Hz, and a clock ticking with
  `every(1_000)` fell behind by a few milliseconds a second. Now tick n is due
  n intervals after the call, and ticks that came due while PHP was busy are
  skipped instead of run in a burst.

- Android: a cold start reads the OPcache file cache into the page cache
  from the process start, on four threads beside the bundle install and the
  engine library load. When the app had not run for a while, PHP loaded each
  compiled script from disk one at a time, and the showcase's entry script
  took 160-500 ms in median on the 4-vCPU emulator; it now takes 55 ms, as
  with a warm cache. Only the page cache is filled (the app's
  memory does not grow), at most 32 MiB, and the threads end once it is read.

- Performance: the native tree encoder keeps the encoded bytes of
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
  the start, so an idle application keeps 2 MiB less memory.
  The showcase interns under 1 MiB of strings; an application that fills the
  buffer keeps working, with the extra strings stored per script.

- Benchmarks: the Android baseline run fails when the idle memory of PAM
  Native, by `dumpsys meminfo` Pss Total (OPcache's shared memory included),
  is more than native + 15 MB, the idle memory target.

- Benchmarks: the performance goals are read on a 4-vCPU emulator, with a
  2-vCPU pass beside it as a stress reading (ADR 0047). Pull requests run the
  4-vCPU pass; a weekly run and `workflow_dispatch` with `4,2` run both in one
  run. Every native baseline report's title gives the emulator's vCPU count,
  and `benchmarks/mobile/vcpus.py` puts the goal lines of both passes side by
  side (cold start, frame overrun P95/P99, idle RAM, new state per frame).
  Earlier baseline numbers came from 2 vCPUs and compare with the 2-vCPU
  column only.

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
  replace it.

## 1.61.0 - 2026-12-24

- SQLite: deleted text no longer stays in the free space of database files.
  Databases open with `secure_delete=ON`, the new `SQLite::compact()` empties
  the log and rebuilds the file off the screen thread (call it at sign-out),
  and databases of older versions are cleaned once, in an idle moment and
  giving way to any SQLite call. Without room or on failure nothing is lost.

- Android: closing the SQLite module waits for the statements already queued
  instead of closing the database under them.

- Plugins: an option flag can add iOS app extensions
  (`options.flags.<flag>.ios.extensions`), so only the applications that turn
  the flag on get the extra target, bundle identifier and provisioning
  profile. Option fields with `ios.plistKey` are also written to the
  `Info.plist` of the plugin's app extensions. A flag can list in `requires`
  the fields it needs, so prepare fails when an application turns it on
  without them. Nothing changes for plugins that do not use them.

- Benchmarks: three Android scenarios for the board #702 goal lines that had
  no score, each measured on PAM Native and on the Compose reference:
  `keyboardOpen` (the keyboard opens over a message field under a 10,000-row
  list and 24 characters are typed), `animation` (12 cards scale, fade and
  lift on the UI thread for 5 s) and `chatStream` (PHP adds a message every
  8 ms to an inverted, keyed chat list that rests on the newest message)
  (boards #1074 and #1095).
- Benchmarks: the two scroll scenarios (`listWithImages`,
  `virtualizedListScroll`) save, for every frame, its overrun, the jank types
  SurfaceFlinger gave it, the self time of the main thread's and the
  RenderThread's sections and the two threads' scheduler states, and the
  native baseline report compares the slowest tenth of the frames with the
  others, PAM Native next to the platform-native app, so a worse
  `frameOverrunMs` P95 shows whether it is the app's own work, the emulator's
  GPU or frames queued faster than they are shown (board #1138).

- Tests: a failure in the Android split-screen contract still ends the split
  screen, and the contract then checks that a new task takes the window focus
  (closing system dialogs and going home once if it does not), naming the
  window that holds the focus otherwise, instead of leaving 57 later tests
  without window focus and the API 36 job out of time (board #1103).

- Android 16 (API 36): an auto-focused input in a sheet that is closed and
  opened again could stay focused with no keyboard. The window's insets
  controller kept the keyboard as requested visible while the window never
  received the keyboard inset, so every new request was dropped as unchanged.
  After six unanswered requests (about 0.7 s) the auto-focus retry now hides
  the keyboard request once, and the next request opens it. In the CI probe
  the stuck case went from 6 of 90 opens to 0 of 80, with the reset firing
  11 times.

- Benchmarks: the cold-start reports break the first launch's bundle install
  down by thread role (installer, chunk workers, plain copy, engine library,
  launch, main) and scheduler state, with how busy the CPUs were in the
  window, how much of it was the app and which other processes took the rest
  (`system_server`, graphics, perfetto, ART compilation, the harness, kernel
  threads), so a slow install shows whether it is its own work, waiting for a
  CPU or waiting for the disk (board #1107).

- Benchmarks: the cold-start reports break `bindApplication` down for PAM
  Native and the platform-native app: the main thread's time by scheduler
  state (running, waiting for a CPU, disk wait, sleeping) and the platform's
  sections in it (`OpenDexFilesFromOat`, `GetBestInfo`, the App Startup
  initializers, `makeApplication`, graphics and resources setup), so a gap in
  the bind shows whether it is the app's own work or the emulator's disk
  (board #1096).

- Benchmarks: the cold-start reports give the PAM Native ÷ native launch
  ratio with a 95% bootstrap interval and read it against the ≤ 1.20× goal
  of board #702 (meets, misses, or does not settle it). Runs of the same code
  passed in the same order to `--pam` and `--native` are paired, so a slower
  CI runner does not widen the interval (board #1094).

- Benchmarks: the cold-start reports (`startup.md`, `startup-installed.md`
  and `startup-ota.md`) give the absolute time to initial display
  (`timeToInitialDisplayMs`) of PAM Native and of the platform-native app,
  against the 400 ms the Google Play Apps Experience Program asks of an
  alternative UI toolkit. `androidx.benchmark` already reported it, and the
  reports left it out (board #1071).

- Benchmarks: the contract measures the CPU of an idle screen (`idleCpu`,
  board #1076), the #702 target that had no number. A cold start sits 8 s on
  its launch screen, then `IdleCpuMetric` reads the scheduler slices of the
  app's threads over a 10 s window from the Perfetto trace: `idleCpuMs`,
  `idleWakeups` (a thread of the app put on a CPU) and
  `idleMainThreadWakeups`, for PAM Native and the platform-native app alike.
  Every iteration saves the split by thread, which
  `benchmarks/mobile/idle_cpu.py` lays out next to the native app's.

- Android: a PHP state that is decoded while the UI thread is busy in a long
  frame now shows in the next frame, not in the one after. When a long
  frame ends, the next vsync is dispatched with its earlier timestamp, ahead
  of the deliveries the runtime worker posted meanwhile, so that frame drew
  without them; on the CI emulator, about 6% of the frames of a PHP state
  stream missed a state that was already decoded (board #1057). A batch now
  also registers a frame callback from the runtime worker, and the
  deliveries keep their order. The state stream benchmark reports how many
  of its frames showed a new state, the same way for PAM Native and for the
  Compose baseline (`streamNewStatePerFrame`, `benchmarks/mobile/README.md`).

- Android: an inverted list (a chat) resting on its newest row shows each
  row that becomes the newest, as on iOS and in a React Native inverted
  `FlatList`. RecyclerView's own anchor kept the previous newest row on the
  edge, so every message received pushed itself out of view until the user
  scrolled. The newest row counts as resting when it sits on the list's
  edge, so a row taller than the list (a photo with the keyboard open) is
  followed too. A reader scrolled into the history still keeps their place
  (board #1095).

## 1.60.0 - 2026-12-23

- iOS: a native progress fill (`progress*`) added to a screen that is
  already shown grows from its leading edge and moves from its first frames.
  It was bound before its first layout, with no width: its first tick came
  after half its duration and its shift left it scaled about its centre
  (board #1008).

- Android: a multi-touch release on a ScrollView no longer crashes the app.
  On `ACTION_POINTER_UP`, `HorizontalScrollView.onInterceptTouchEvent` and
  `ScrollView.onTouchEvent` read their active pointer's position without
  checking that it is in the event, so a release whose pointers the view had
  not all seen threw `IllegalArgumentException` (`invalid pointerIndex -1`)
  and killed the app, on every API level. The
  vertical and horizontal scroll views now swallow that exception, like
  React Native, and drop the gesture as on `ACTION_CANCEL`: the rest of it
  neither scrolls from the stale pointer nor clicks, a drag that had moved
  the content still rests on a page or snap point, and the next gesture
  scrolls normally. Lists (RecyclerView) already check the pointer index.

- CI: one rule for flaky tests (ADR 0042 of the PAM team, board #994).
  A push to `main` now runs only the platform areas it changed, like a pull
  request, and a change of docs only (or of `ci/quarantine.txt`) runs no
  emulator and no macOS job; a daily schedule runs everything. A failed
  instrumented test gets one more attempt in the same job, for the methods
  that failed only (`scripts/ci-flaky-retry.py`; `-retry-tests-on-failure`
  on iOS). A test that passes only on that attempt leaves the job green and
  is reported as `flaky-retried` (warning, job summary and
  `flaky-retried.txt` in the job's artifact); one that fails both attempts
  fails the job. Tests listed in `ci/quarantine.txt` leave the gate and run
  five times in non-blocking `quarantine-*` jobs on `main` and on the
  schedule (`ci/README.md`).
- Android: an input keeps its focus when the display becomes a tablet, or its
  density changes, with the keyboard open on a slow device. The keyboard
  takes its own configuration change after the app, reads visible with no
  height meanwhile, and then hides; the focus hold counted that time as the
  keyboard being up and took the hide for the user closing it, so PHP got a
  blur and the keyboard came back with no input focused. A docked keyboard
  now counts as up only once it is back with its height (board #993).

- README: the install section starts with the PAM CLI install line
  (`curl -fsSL https://pamphp.com/install | sh`), so `pam init` works on a
  machine without PAM (board #981).
- Android and iOS: a Firebase client file (`google-services.json`,
  `GoogleService-Info.plist`) no longer turns on Firebase Cloud Messaging by
  itself. An app with `pushinbr/pam-native-firebase` for Analytics or Remote
  Config and no notifications plugin got `firebase-messaging`,
  `POST_NOTIFICATIONS`, the C2DM receiver and the FCM service on Android, and
  `FirebaseMessaging` with `aps-environment` on iOS: push capabilities the app
  does not use, which the Play Console and App Review ask about. FCM now
  comes only when an installed plugin asks for it with
  `android.firebaseMessaging` / `ios.firebaseMessaging` in its descriptor
  (ADR 0034); the file alone only configures Firebase. On iOS the app's
  `ios.firebaseMessaging: false` still turns it off. **Migration:** an app
  that receives FCM pushes updates `pushinbr/pam-native-notifications` to
  0.4.0, which asks for Firebase Messaging, together with the core
  (`pam composer require -W pushinbr/pam-native:^1.60
  pushinbr/pam-native-notifications:^0.4`; `composer update` alone stays on
  the old pair, as `^0.3` excludes 0.4). The package conflicts with
  `pushinbr/pam-native-notifications` below 0.4.0, so Composer refuses the
  partial update instead of building an app whose pushes stop arriving.
- Plugin options: a flag can carry an entitlements fragment
  (`options.flags.<flag>.ios.entitlements`), merged only into the apps that
  turn the flag on. A capability the provisioning profile must allow, such as
  Sign in with Apple, no longer reaches every app that installs the plugin.
  See "Options an application turns on" in `docs/plugins.md`.
- Performance (board #924, epic #702): on Android, a PHP state update that
  arrives while the window already has a frame on its way is mounted in that
  frame. The host delivered batches with plain UI-thread messages, which the
  window holds behind its traversal barrier, so a decoded state waited for
  the next frame. Batches, remounts and runtime errors now reach the UI
  thread as asynchronous messages, in the same order as before. On the
  Android emulator baseline (two runs started together, equal frame cost),
  the time from decode to mount of the PHP state stream went from 42.9 to
  34.4 ms (median) and from 44.8 to 36.1 ms with a list.
- Android: sealing an extracted release no longer lists the release tree.
  The files and sizes of a packed bundle come from its index, verified as
  they were written, so the seal skips a directory walk that took 160–240 ms
  of I/O and CPU right after the first frame on the baseline emulator. A
  file that shows up in the release before the seal (one the first launch
  writes there) is no longer recorded in the completion marker, so it can
  neither block nor count toward reusing the release. Bundles without a pack
  (1.14 listings and older) are still listed.
- Android: the first launch after an install or update starts PHP as soon
  as the embedded bundle is extracted and verified. The fsync of every file
  and directory and the completion marker now run on a background thread
  (`pam-release-seal`) once the first frame is drawn (10 s at most in a
  process that never draws), instead of before it. Plain APK assets of the
  bundle (licenses, Composer JSON) are no longer fsynced one by one during
  the extraction: the seal covers them. A release is still reused only once
  its marker is written, so a process killed before that extracts the
  bundle again on the next launch. The OPcache stamp of that first launch
  keys on the installation id staged in `.pam-installation`. On the CI
  emulator the launch thread waits 276 ms for the bundle instead of 1,011
  (median of 3 runs), and the first launch takes 1.89× the platform-native
  app instead of 2.36×.
- Android: trace sections inside the embedded bundle install (manifest,
  release reuse check, pack index, chunk read, inflate, SHA-256 check and
  write on each worker, plain assets, fsync of files and directories,
  activation). The `coldStartup` macrobenchmark reports each step's span,
  its sum over threads and its count, and `benchmarks/mobile/startup.py`
  adds the table. Every file of a packed chunk is now checked before the
  first one is written, so a chunk that fails verification leaves none of
  its files behind.
- Benchmarks: the platform-native `:contract` app opens with a light window
  (`Theme.Material.Light.NoActionBar`), like the showcase on the light
  emulator. With a dark window it skipped the gesture-handle animation the
  system UI runs on a light launch, which made the cold start ratio 1.62×
  instead of 1.23× (`benchmarks/mobile/REFERENCE.md`, "Same appearance in
  both apps").
- PHP: `Pam\Native\UI\ViewEvent` decodes the payload a native view sends with
  `emit` (`ViewEvent::fromValues()` builds one for tests). It has
  `values()`, `has()`, and typed `string()`, `int()`,
  `float()` and `bool()` readers that return a default instead of casting.
  `CustomView::onViewEvent()` hands the handler the decoded event, and a
  malformed payload throws before the handler runs. `onNativeEvent()` is
  unchanged. `NativeModuleResult::values()` now returns an empty array for
  an answer without values instead of throwing. Plugins should move to these
  APIs from `Pam\Native\Internal\Wire`, which is now marked `@internal`
  and `@deprecated` for them.
- Performance (board #890, epic #702): a release or benchmark launch
  registers the bundle's prebuilt components without loading the component
  compiler. Reading the pack moved to `Internal\PrebuiltComponents`; the
  compiler (220 KB of opcode cache) now loads only when a component has to
  compile on the device (an edited one, or one outside `src/` and the
  plugins' component libraries, which the build does not precompile). The
  components of installed plugins are served by the pack too: the lookup
  resolved each plugin's own `composer.json` as the bundle root, so every
  app using a plugin's components (all `native-ui` apps, through
  `pam-native-ui`) compiled them on the device at the first launch and
  loaded the compiler on every launch. On a host boot of a `native-ui`
  release bundle (5 fresh copies), `App::components` plus the plugins took
  139–175 ms before and 3.4–8.6 ms after, with 0 files compiled instead of
  124. The showcase keeps its component under `src/` like an app from
  `pam init`: it used to compile it on the device at the first launch.
  On the Android emulator baseline (2 runs per side, medians of 10
  iterations), the showcase bootstrap (`entryBootstrap`) went from 188/187 to
  78/56 ms at the first launch and from 67/38 to 21/22 ms on an installed
  launch (PAM ÷ native, installed: 1.64×/1.66× → 1.44×/1.52×).
- iOS: cancelling an `Http::multipart()` upload right after it starts no
  longer leaves the partial request body (`pam-multipart-*.tmp`, with the
  form fields and possibly bytes of the uploaded file) in the app's
  `Caches`. A cancel that landed between choosing the body file and creating
  it found nothing to delete, and the writer then created the file and lost
  track of it; it also made `HttpUploadTests` flaky (board #919).
- Android: a tap that catches a paging `ScrollView` while it is still
  settling now leaves it on the nearest page. Caught more than halfway to the
  next page (50% to 82% of the way), it used to go back to the page it came
  from; a tap at rest at the end of a partial final page shorter than half a
  page used to pull it back one page. A drag or fling that starts between
  two pages moves to the next page boundary in its direction (board #657).
- Performance (board #822, epic #702): a component that renders a string list
  (`FlatList`, `SectionList`, `NativeList`, the legacy `VirtualizedList`
  array) and re-renders on every state change no longer validates and packs
  every row each time: the same array reuses the previous packed rows (an
  array whose rows hold PHP references is compared row by row, so a change
  made through a reference is packed again), and their encoded property is
  built once. Packing a new list checks UTF-8 once for all rows instead of
  once per row (10,000 rows: 2.9 → 1.0 ms on x86).
  In the showcase `phpStateStream` screen (10,000 rows, a state change every
  8 ms), PHP `render` per tick went from 2.43 to 0.17 ms (median) and from
  5.0 to 0.23 ms (P95). On the Android emulator baseline, the stream with the
  list went from 0.73 to 0.91 states on screen per frame drawn, the same as
  without the list (`benchmarks/mobile/REFERENCE.md`).
- Benchmarks: `benchmarks/mobile/idle_memory.py` breaks the idle memory of
  PAM Native down against the native app by mapping group (smaps, `/proc`
  status, `dumpsys meminfo -d`, a Java heap dump and the PHP heap and OPcache
  counters), from what `PamNativeBenchmark.idleMemory` saves with
  `pamIdleMemoryDetail=true`; `idleMemory` also reports the PHP counters
  (`PhpMemoryMetric`). `idleMemory` now measures the launch screen: a
  cold start used to reopen the image list the Router had persisted from
  `listWithImages`, which made the idle gap 28.2 MiB instead of about 6 MiB
  (`benchmarks/mobile/REFERENCE.md`).
- Android: while a Perfetto trace records the app, the bridge writes counters
  of the PHP heap (`PamNative.php.heapBytes`, `heapUsedBytes`,
  `heapPeakBytes`) after every event drain and of OPcache memory
  (`opcacheUsedBytes`, `internedUsedBytes`, `opcacheScripts`, …) when PHP
  has included another file. Without a trace the cost is one
  `ATrace_isEnabled()` check per drain.
- Android and iOS: PHP timers (`Timers::timeout` / `interval`) fire on a
  thread of their own (Android `pam-timers`, display priority) or a serial
  queue (iOS `dev.pam.native.timers`, user-interactive), not on the main
  thread. On the main looper an 8 ms timer waited for the frame being drawn
  and fired after 34–41 ms in the CI stream benchmark. Mounting still happens
  on the main thread. The thread starts with the first timer and sleeps while
  none is pending. On iOS, `cancel` now stops the pending timer (it used to
  fire anyway) and fails its wait, as on Android, and closing the runtime
  cancels every pending timer.
- iOS: a native module result that completes off the main thread (timers,
  HTTP, app modules) is handed to the PHP worker under the runtime's state
  lock, as on Android. Closing or reloading the runtime while such a result
  was in flight could free the native state under it (use-after-free).
- CLI: `pam mobile doctor`, and so `pam release --check`, find Java the way
  Gradle does: `$JAVA_HOME/bin/java` first, then `java` on the PATH
  (push-in/pam-team#113). A JDK reachable only through `JAVA_HOME` (Android
  Studio's, SDKMAN's) was reported as `[missing] Java 17+`, and the release
  check of a new app failed although the app built. The row says where Java
  came from (`(JAVA_HOME)` or `(PATH)`), and a `JAVA_HOME` without
  `bin/java` is a `[warn]` row before the PATH is tried.
- CLI: a plugin whose iOS `minimumVersion` is above the app's
  `ios.minimumVersion` no longer stops every command. It blocks only iOS work
  (`ios:prepare`, iOS builds and releases, the app plugin harness), with the
  same message and a pointer to the fix; `pam mobile build` for Android and
  `release --platform android` go on. `pam mobile doctor` and `ios:doctor`
  report it as an `iOS minimum version` row with their other checks (exit
  code 1), and `pam mobile doctor --fix` raises `ios.minimumVersion` to the
  highest minimum of the installed plugins (never lower), replacing only that
  value in `pam-native.json` and printing
  `ios.minimumVersion 15.0 → 18.0 (<plugin>)`. Before, installing
  `pushinbr/pam-native-intents` (iOS 18) in a new app failed `doctor`,
  `doctor --fix` and the Android build with that one line.
- `pam mobile build` and `ios:build`/`tvos:build` end with
  `Built <path>`, naming the copy in `dist/` (relative to the working directory
  when the project is below it; for an APK, with the SHA-256 of its
  `.sha256`). They used to print Gradle's or Xcode's own output under
  `.pam-native/`, which the mandatory cleanup deletes right after, and never
  named the file that stays. The iOS `Preserved dist/…` line is now that
  `Built` line.
- Tooling: `MobileRuntimeAudit::auditDirectory()` starts from an empty state
  on every call. A second call on the same instance used to repeat the
  findings of the directories audited before, with paths relative to their
  roots, and a function those directories declared hid an unguarded call to
  it in the new one. The CLI creates one instance per build and was not
  affected.
- The `extra.pam-native` paths of the published `pushinbr/pam-native` package
  (`manifest-schema`, `plugin-schema` and `template-custom-data`) name the files
  under `packages/native/resources/`, where the package ships them. They named a
  `resources/` directory the package root never had.
- CI: pull requests run the macOS work only when they change what it builds
  or tests (`scripts/ci-changed-areas.py`). The Swift package contracts run
  for `ios/`, the C engine and the Swift fixtures; the App Store audit of the
  empty app's IPA also runs for the PHP SDK and CLI, `ios-host/` and the
  audit itself. A pull request that changes only Kotlin, docs or benchmarks
  holds no macOS runner: the Android half of the accessibility evidence is
  checked on Linux. Pushes to `main`, releases and manual runs still run
  everything, and a failed classification runs everything too.
- Plugins: `options.fields` in `pam-native.plugin.json` declares values an
  application sets in `plugins.<configKey>.<field>` of `pam-native.json`
  (`string`, `url`, `bool` or `int`; `required` or a `default`). Prepare fails
  on a missing required field, a value of the wrong type, or text its target
  would not keep as is (`${` or a leading `@`/`?`, even after spaces, in a
  manifest placeholder, `$(` or `${` in an Info.plist string; board #922),
  then writes each value as an Android resource or manifest placeholder of the
  plugin's library and as an `App/Info.plist` key. The plugin lock and
  `plugin:doctor` name the fields that have a value, never the values. A
  plugin may now declare fields without flags. Plugins that use fields need
  `pamNative.minimum` 1.60.0 (`docs/plugins.md`, "Values an application
  sets").

- Android and iOS: a cold start with an OTA update active no longer hashes the whole
  `active.bundle` (up to 256 MiB, on the startup path) when it is the file
  already verified into its release: the host compares the bundle's `lstat`
  with the record it wrote after the last matching hash
  (`ota-releases/<digest>/.source`). Any other state hashes the bundle as
  before, so an activation or rollback that left `active.bundle` and
  `active.json` out of step is still quarantined (`docs/ota.md`). On iOS
  this skips reading the bundle on the main thread in
  `application(_:didFinishLaunchingWithOptions:)`, and the manifest digest
  must be exactly 64 lowercase hex digits (the regular expression used to
  accept a final newline).
- Benchmarks: `PamNativeBenchmark.coldStartupOtaActive` measures a cold start
  with an OTA update active, which `scripts/ci-native-baseline-benchmark.sh`
  stages from the app's own extracted release (`benchmarks/mobile/ota_bundle.py`)
  and reports in `startup-ota.md`. The Android host traces the two OTA steps
  of a launch inside `PamNative.start.bundleResolve`: `otaDigest` (SHA-256 of
  `active.bundle`) and `otaSlot` (completion check of its extracted release).
- Android 11+: a floating keyboard (Gboard "Floating") or a fullscreen one
  (extract mode, common in phone landscape) no longer blurs the focused input.
  Both are visible with no inset, because they cover no reserved area of the
  window, and the root host took the inset dropping to 0 for the user closing
  the keyboard. Closing is now the IME turning invisible
  (`WindowInsets.isVisible(ime())`), so closing a floating keyboard blurs the
  input as a docked one does. `Keyboard` in PHP keeps reporting the area the
  keyboard covers: hidden, height 0, while it floats.
- Android: closing the keyboard within 2 s of a rotation, a fold, a window
  resize or a remount (font size, density, locale) keeps it closed. The focus
  hold of the configuration change took every hide in that window for the
  restarted IME's own and asked the keyboard back, so closing it with Back
  (which leaves the input focused) reopened it about 60 ms later. The hold now
  absorbs a hide only until the keyboard has stayed up for 500 ms (a restarting
  IME can show and hide more than once, and a resize may not hide it at all);
  a close after that blurs the input as it does outside the hold. On a slow
  device whose IME is still restarting when the 2 s are up, the hold waits for
  the keyboard to settle, for at most 1.5 s more, so the restart's last hide
  does not blur the input. A keyboard that stayed up across a remount settles
  from when the IME starts serving the rebuilt input, not from the change.
- Android: after a display change that arrives as two (a size, then a
  density: a tablet-sized display, a fold), the focused input keeps its
  keyboard. The second change could read the keyboard as closed while it was
  coming back for the first, and a focus restore of the first remount could
  cancel the second one's, leaving the rebuilt input without its keyboard (or
  focus) (board #921).
- Android: `Permissions::requestKind()` asks only for the permissions the
  app's merged manifest declares. `LocationWhenInUse` with only the
  approximate location declared (`pushinbr/pam-native-location` 0.2.0) no
  longer asks for `ACCESS_FINE_LOCATION`, which Android denied on the spot and
  logged. A kind the app declares none of (`Photos` without the media lines
  that `pushinbr/pam-native-media` 0.8.0 leaves to the app) answers
  `Unavailable` from `status()` and `requestKind()` instead of `Blocked`,
  which sent the user to a Settings page without that permission, and logcat
  names the `android.permissions` lines to add. `Photos` is `Granted` once
  every declared library permission is, so an images-only app is no longer
  `Limited` forever.
- CLI: `pam mobile runtime:install` (and `pam mobile build`, which runs it)
  no longer reports an Android runtime it did not install. The download comes
  from the latest PAM release, and when its catalog pins another build of the
  PHP series than the PAM running the CLI (PAM 2.2.40 pins PHP 8.5.13, PAM
  2.2.42 ships 8.5.14), the command copied that build next to the PAM and
  printed "Installed verified PHP 8.5.13", and the build then failed. It now
  stops with exit 1, names both runtimes and says to run `pam self-update`,
  then `pam mobile runtime:install`; nothing is copied or locked. A release
  that holds the pinned build installs as before. `pam mobile doctor` shows
  the same advice when a newer build of the pinned series is all that is
  installed, and the advice to run `runtime-builder/android/build.sh` (in
  `runtime:use` and the build error) only appears in a PAM checkout, where
  that script exists (board #939).
- Android: a cold start with a valid OTA update active no longer waits for
  the embedded bundle's install, which it does not run: the host reads the
  embedded release name from the APK's bundle manifest and checks the OTA
  slot right away. The embedded install still completes in the background as
  the fallback of a later launch, and every fallback (digest mismatch,
  quarantine, a slot over another embedded release, no update) waits for it
  as before (board #886).
- Android: `onMomentumScrollEnd` of a paging or `snapToInterval` ScrollView
  reports the page the scroll snaps to. A release without a fling starts its
  snap on the next message, and when the main thread was busy as the finger
  lifted, frames could run before the snap moved: the event came at the
  dragged offset, between pages, with the page the user was leaving, and no
  event followed the snap. The momentum end now waits for a page or snap
  point (or 30 stable frames, when a layout or a `contentOffset` leaves the
  scroll off one).

- **Security:** an installation refuses signed OTA manifests older than the
  newest one it activated. A fresh install has no record yet: `docs/ota.md`
  shows how to ship a minimum sequence with the app. Version 2
  manifests sign a `sequence` (and an optional `expiresAt`); `UpdateSlotManager`
  records the newest activated sequence in `pam/updates.sequence`, which store
  updates do not erase, and `UpdateVerifier::evaluate()` takes it
  (`minimumSequence`) with the installation's `channel` and refuses an older or
  equal sequence (`Rollback`), another channel (`WrongChannel`) or an expired
  manifest (`Expired`); `stage()` and `activate()` check the sequence again
  under the slot lock. Before, any older signed manifest served by a
  compromised feed or CDN was `Approved` and put back a bundle with a fixed
  bug, and a Nightly manifest installed on Stable. Version 1 manifests are
  accepted only until the installation activates a version 2 one.
  **Migration:** sign version 2 manifests for apps built with 1.60.0 or
  later, and keep a version 1 feed for installations of older builds, which
  refuse version 2 (`docs/ota.md`). The sequence goes up to 2^53 - 1
  (`SignedUpdateManifest::MAX_SEQUENCE`); a larger one is refused when the
  manifest is built, so it can never be recorded on a device. The Android and
  iOS hosts accept version 2 slot metadata.
- **Security:** on Android, secure mode (`Route::secure()`, `Screen::secure()`)
  no longer stops at screenshots (push-in/pam-team#305). The screen also drops
  touches that pass through another app's window drawn over it
  (`filterTouchesWhenObscured`, tapjacking) and, on Android 14+, is hidden
  from accessibility services that are not accessibility tools
  (`accessibilityDataSensitive`); TalkBack and other tools keep working.
  `Modal` and `Alert` windows opened over a secure screen now get
  `FLAG_SECURE` too; before, a screenshot taken with one open captured it.
  New `->sensitive()` on any element (template attribute `sensitive`,
  extension property 1042) applies the two view layers to that element only;
  single-line password inputs get them by default. iOS ignores `sensitive`.
  See "Screen privacy and accessibility" in `docs/native-capabilities.md`.
- Performance (epic #702): on Android, the renderer checks the UTF-8 of
  text, list rows, section rows and native module payloads in place instead
  of opening a decoder per value. `Charsets.UTF_8.newDecoder()` is an ICU
  decoder on Android, with a native converter that only the GC frees:
  mounting the showcase's 10,000-row `NativeList` held ~3.3 MB of native heap
  in ICU converters (heapprofd) and left ~2.9 MB of garbage on the Java heap.
  Text that is not strict UTF-8 is still refused with the same errors.
  For plugins, `StrictUtf8` (plugin API) throws `IllegalArgumentException`
  for a range outside the buffer, a reversed one included, instead of
  reporting it as valid.
- Android 11+: an input keeps its focus and keyboard when the display
  becomes a tablet's on a slow device. While the keyboard restarts for the
  new configuration, the IME can read visible with an inset that covers only
  the navigation bar. The focus hold counted that
  as the keyboard being up, took the restart's next hide for the user
  closing it, sent PHP a blur and left the input without a keyboard. Under
  the hold, a docked keyboard now counts as up only with a height above the
  system bars (board #1016).
- Android: switching a loaded video between the platform player and the
  buffered one (changing `preloadSeconds` or `startBufferMs`, or a source
  change that crosses them) no longer leaves the poster and an `onError` in
  place of the video. The new player connected to the video surface while
  the previous one was still letting go of it on its own thread, and the
  surface refused it; it now connects once the previous player is released.
  The same holds for a platform player that replaces one still being
  created (a quick source change). A quick back-and-forth creates only the
  last player. A platform player that fails to be created now reports
  `onError` instead of ending the app (board #999).

- Android: the renderer's `PamAutoFocus` log names each `autoFocus` request,
  the hidden ancestor that defers it and the moment the input is shown, and
  the keyboard and slide-fade modal instrumented tests explain or avoid their
  timing failures on API 36. No behavior change (boards #1027, #978).

- Security (board #111): release builds no longer write the full report of
  an uncaught PHP error to logcat or the iOS unified log. The host and the
  Android bridge log only the error class, the phase and the fingerprint
  (`docs/error-overlay.md`); debug builds still log the whole report.
  `error_log()`/`log_errors` output still goes to the system log, as the app
  asked. **Change for users:** the message of an `HttpError` for a
  status of 400 or more no longer includes the query string or the userinfo
  of the URL
  (`HTTP 401 from GET https://api.example.com/me.`; tokens in
  `?access_token=` or pre-signed URLs used to reach logs and crash reports).
  The full URL is in the new `HttpError::$url`; `HttpError::redactUrl()`
  gives the same redaction to apps that log URLs themselves, and
  `[malformed URL]` for a URL without a readable host. On iOS, a PHP fatal
  error reported without a fingerprint gets a hash of its text, as on
  Android, and the native bridge no longer writes reports to stderr in
  release builds.

- Android: `pam mobile build` in a copy of an already built project
  (`cp -a app app-v2`) builds the copy. Gradle reused the configuration cache
  entry copied in `.pam-native/android/.gradle`, which points at the
  original's files: it rebuilt the original project and the copy failed with
  "Gradle did not produce an APK". The CLI now passes the project's path as
  `-Ppam.projectRoot`, which the app build reads, so the cache entry of
  another path is not reused; a second build of the same project still
  reuses it. The "did not produce an APK" error now says to delete the
  project's `.pam-native/` (board #285).

## 1.59.1 - 2026-12-17

- Android: content dragged by a native pan (`gestureNativeTransform`) is
  painted where its transform puts it. While the finger moved, the gesture
  surface moved its canvas by the same translation and recorded it in its own
  display list; nothing redrew that surface afterwards, so a zoomed photo that
  was panned stayed off centre once it returned to 1x, with no way back but
  leaving the screen.
- Android: a tap on a pager or list that is still settling no longer loses its
  `momentumScrollEnd`. The touch stopped the watch that reports it and, with
  no drag after it, nothing started it again: the app kept waiting for a page
  that had long stopped.
- iOS (debug builds): the hot reload client no longer ends the app when it
  is closed in the middle of a sync, between two of its downloads (a reload,
  a dev server switch, the owning screen going away). The next download
  created its task on the invalidated `URLSession`, an Objective-C exception
  Swift cannot catch. Tasks are now created only while the client is open,
  under the lock `close()` takes, and that sync ends as unavailable.

## 1.59.0 - 2026-12-16

- CI: `scripts/app-store-audit.py` audits what a built app ships for the
  capability an App Store reviewer flags as hidden features (guideline
  2.5.19): messaging and calling intents, symbols, entitlements, linked
  frameworks (`CallKit`, `PushKit`, `MessageUI`), device APIs the app never
  asks permission for (bluetooth, location, contacts, photos, camera),
  background modes, usage descriptions and missing privacy manifests in an
  IPA, `.app` or Xcode project, and telephony and SMS permissions, services,
  intent filters and the advertising ID in an Android manifest or APK.
  `scripts/app-store-audit.sh` builds an app the way the store receives it and
  audits it; `certification/app-store/empty` is the app every PAM Native app
  starts from. See `certification/app-store/README.md`.
- Android: trace sections for each stage of a cold start, shown in Perfetto
  and Android Studio. They cover the embedded bundle install,
  `PamActivity.onCreate`, the engine library load, the bundle resolution,
  the launch thread waiting for it, the runtime start, `php_embed_init`,
  the app's entry script and `reportFullyDrawn()`. Like the update stages,
  they run only while a trace is being captured. The `coldStartup`
  macrobenchmark reports when each one started and how long it took from
  the launch intent (`PamStartupStagesMetric`, with the platform stages for
  the platform-native app too), and `benchmarks/mobile/startup.py` writes the
  path to the first full frame to the CI job summary. The new
  `coldStartupInstalled` scenario measures a later launch (bundle extracted,
  opcache file cache warm) next to the first one after an install.
- Android: trace sections for each stage of a PHP state update, shown in
  Perfetto and Android Studio. They cover a timer from arm to fire, a module
  result or UI event waiting for the PHP worker, PHP handling it, and the
  render pass. The pass is split into state check, `render()`, theme, encode,
  engine commit and decode. They also cover the decoded batch waiting for a
  frame and the mount, plus the frame and batch size of each commit. They run
  only while a trace is being captured (`ATrace_isEnabled()` /
  `Trace.isEnabled()`). The macrobenchmark reports them for the stream
  scenarios (`PamUpdateStagesMetric`). The contract adds `phpStateStreamBare`,
  the same stream without the 10,000-row list. `benchmarks/mobile/stages.py`
  writes the per-stage table (median, P95, mean) to the CI job summary.
- Showcase and benchmarks: the lab screen and the PHP state stream are
  components, so a counter press or a timer tick renders them again. They were
  elements returned by route closures, which the stack calls once per route
  entry: on the CI emulator every `propertyPatches` iteration decoded and
  mounted nothing (`PamNative.decodeCount` and `mountCount` 0), and the
  stream would never have finished. `compare.py` and `gate.py` now refuse a
  PAM report whose iterations decode fewer than 30 batches or mount nothing
  (`pamMinimums` in the contract, `minimum` budgets), and
  `packages/native/tests/showcase_benchmark_screens.php` boots the showcase
  and checks one patch per press and per tick.
- Benchmarks: a platform-native Compose app (`benchmarks/baseline/android`
  `:contract`) implements `benchmarks/mobile/contract.json`, and
  `scripts/ci-native-baseline-benchmark.sh` runs it and the showcase with the
  same macrobenchmark on one emulator. The contract gains `phpStateStream`
  (PHP state every 8 ms for 5 s while a list scrolls), `listWithImages` and
  `idleMemory`. `compare.py --native` no longer needs a React Native report,
  prints PAM ÷ native and the janky-frame rate, and refuses a report that
  misses a scenario. The contract and `budgets.json` now use the metric names
  AndroidX writes (`memoryRssAnonLastKb`, `PamNative.decodeSumMs`,
  `PamNative.mountSumMs`); the old names matched no report.
- Benchmarks: `phpStateStream-updates.json` counts the state changes the
  stream produced (its tick counter), not the ones the screen showed. The
  scenario now records `PamNative.mountCount`, and `compare.py --native`
  prints the produced counts beside `frameCount` and the mounts per iteration;
  `REFERENCE.md` no longer reads the produced counts as states drawn.
- iOS: the core references Camera, Microphone, Photos, Contacts, Location and
  Bluetooth APIs only when the app declares their usage description
  (`ios.usageDescriptions`, or a plugin's). App Store review rejects a binary
  that references a protected API without one (ITMS-90683); until now every
  app carried `CBCentralManager`, `CLLocationManager`, `CNContactStore`,
  `PHPhotoLibrary` and `AVCaptureDevice`. `pam mobile ios:prepare` sets one
  Swift condition per declared key (`PAM_PERMISSION_CAMERA`, ...) on the
  PamNative target. Without the key, `Permissions` answers `Unavailable` (5)
  for that kind, and `phasset://` sources and `Files::importUri()` (Photos)
  and the `files.capture` call behind `MediaCapture::capture()` (Camera) fail
  with a message naming the key. Apps that ask for a permission already
  declare its key, because iOS ends an app that asks without one;
  `pushinbr/pam-native-media` brings the camera key and links Photos, which
  keeps the public `PamPhotoAssetURI.asset(_:)`/`primaryResource(for:)` API
  built. See `docs/native-capabilities.md#permissions`.
- Release process: a release is built from a commit of `main` into a draft
  GitHub release, and its tag only appears when the draft is published, with
  the iOS engine and every other asset already attached. Composer no longer
  offers a version whose engine `ios:prepare` cannot download (1.58.0 was on
  Packagist 4h30 before its assets). `ios:prepare` now says when the engine of
  the installed version is not published yet (HTTP 404) and how to stay on
  the previous release.

## 1.58.0 - 2026-12-15

- iOS: the host template no longer declares `NSUserActivityTypes`
  (`INSendMessageIntent`) for every application. App Review rejected a
  payments app built with PAM Native under guideline 2.5.19 ("hidden
  features: messaging and calling functionality"); an app now declares
  messaging only through a plugin option that needs it
  (`pushinbr/pam-native-notifications` 0.3.0 with
  `plugins.notifications.conversation: true`). With an older notifications
  plugin, conversation notifications still show, without the sender avatar
  layout of iOS communication notifications.
- iOS: the host template no longer declares the `remote-notification`
  background mode for every application either; the plugin that receives
  pushes declares it (`pushinbr/pam-native-notifications` 0.2.2 and later,
  as `pushinbr/pam-native-calls` already does). **Migration:** an app with
  `pushinbr/pam-native-notifications` 0.2.1 or older updates it together with
  the core (`pam composer update pushinbr/pam-native
  pushinbr/pam-native-notifications`); otherwise iOS stops waking the app for
  data-only pushes in the background. The package conflicts with
  `pushinbr/pam-native-notifications` below 0.2.2, so Composer refuses the
  partial update instead.
- Plugin options: each flag an application turns on becomes the Swift
  compilation condition `PAM_OPTION_<FLAG>` of that plugin's target, so a
  plugin can keep opt-in code, and the frameworks it imports, out of the
  binary of the other applications. `pam-native plugin:harness` compiles with
  every flag on. See "Options an application turns on" in `docs/plugins.md`.
- Release bundles (Android and iOS release builds and OTA update bundles)
  also leave out `composer.lock`, `vendor/bin`, the app's test suites (the
  PHPUnit `<testsuite>` paths and `autoload-dev`), and the SDK's JSON schemas
  and editor data. `installed.json` keeps only the runtime packages and the
  fields the device reads. A new native app's staged bundle shrinks by
  261 KB (8%). Debug bundles are unchanged. See `docs/bundling.md`.
- Android: the host library stores its relative relocations packed
  (`-Wl,--pack-dyn-relocs=android`, read by Android's loader from API 23).
  With the PAM runtime built without the OPcache JIT (PAM 2.2.39 and later),
  an empty app's arm64 library goes from 9,708,368 to 7,605,696 bytes and
  its APK from 11,988,325 to 9,885,653 bytes. On older runtimes the 2 MiB
  code alignment absorbs the difference and the library keeps its size.
- Benchmarks: `benchmarks/package/android-composition.md` measures what an
  empty application's APK is made of (11.99 MB for one ABI, against 0.76 MB
  for the same screen in Compose and 0.02 MB in Views), with
  `benchmarks/package/composition.py` (APK components and linker-map
  attribution of `libpam_native_android.so`) and the native baselines in
  `benchmarks/baseline/android`. It lists measured levers: building the PHP
  runtime without the unused opcache JIT and huge-page stub, and packing
  relocations, saves 2.1 MB of the native library.
- Android: Media3 leaves the core. A `MediaPlayer`/`Video` with
  `preloadSeconds` or `startBufferMs` plays through the forward-buffered
  player a plugin installs (`dev.pam.nativeapp.media.PamBufferedPlaybacks` in
  the plugin API, with `PamMediaLoadPolicy`, the host's retry and per-host
  pause policy); `pushinbr/pam-native-video` installs its ExoPlayer there.
  Without it, those players play with `MediaPlayer`, without a forward
  buffer, and the first one logs why. An app without video no longer carries
  Media3 or Guava: the core's release DEX goes from 2,657,736 to 1,605,444
  bytes (829 Media3 and 116 Guava classes fewer). **Migration:** an app that
  uses `preloadSeconds` or `startBufferMs` on Android adds
  `pam composer require pushinbr/pam-native-video`.
- Docs: the plugin guide (`docs/plugins.md`) shows each Kotlin module and view
  with its Swift equivalent (`public` classes with a `public init()`, as the
  generated registry needs). New sections cover events (watch/next/stop over
  `WatchChannel`, the 4-value queue that drops the oldest) and starting from
  the plugin kit, and the build section covers PHP tests with
  `pushinbr/pam-native-testing`. The example descriptor's range moves from
  `0.2.0`-`0.3.0`, which the build refuses, to `1.54.0`-`2.0.0`. The example
  `composer.json` requires `pushinbr/pam-native` `^1.54`, matching that minimum;
  "Install and inspect" shows the path repository (copied, fixed version) that
  `plugin:doctor` accepts for an unpublished package; the vendor SDK names are
  marked as placeholders.
- Example: `examples/community-plugin` has its iOS side, `EchoModule` and
  `BadgeViewFactory` in Swift, declared with `iosClass`.

## 1.57.0 - 2026-12-12

- **Plugin options:** a plugin descriptor can declare `options`, opt-in
  capabilities that an application turns on with
  `plugins.<configKey>.<flag>: true` in `pam-native.json`. Each flag carries
  an Android manifest fragment and/or an Info.plist fragment that only the
  applications enabling it receive, so a plugin no longer gives every app a
  foreground service, a sensitive permission or a background mode that only
  some of them use. Unknown flags and non-boolean values fail prepare;
  `pam-native plugin:doctor` lists the flags and the plugin lock records the
  enabled ones. Descriptors without options and apps that turn none on build
  exactly as before. See "Options an application turns on" in
  `docs/plugins.md`.

## 1.56.0 - 2026-12-10

- iOS hot reload: the device's `/reloaded` report to `pam dev` (the "screen
  updated in N ms" line) is no longer lost when the dev server misses it. It
  had a 2 s limit and one attempt; each attempt now has 5 s, and a transport
  error with no answer is retried twice (after 0.5 s and 1 s), so a loaded
  device or a dev server that is restarting still gets the reload time.
- Android 11+: rotating the device or resizing the window (split screen, a
  fold, a tablet-sized display) with the keyboard open no longer blurs the
  focused input. The IME hides for a moment while the window reconfigures, and
  the root host took that for the user closing the keyboard: the input lost
  its focus and the keyboard did not come back. Such changes now hold that
  blur for 2 s, as a font-scale or locale change already did; an input
  blurred before the change reached the Activity is refocused, with its
  selection and keyboard. Closing the keyboard yourself still blurs the input.

- Android: a permission the application lists in `android.permissions` of
  `pam-native.json` is declared for every Android release, even when a plugin
  library caps it. With `pushinbr/pam-native-bluetooth` installed, an app that
  declared `ACCESS_FINE_LOCATION` shipped it with the plugin's
  `android:maxSdkVersion="30"`. On Android 12 and later it could not ask for
  precise location, so `pam-native-location` with `highAccuracy` and the
  precise layer of a map stayed approximate. The generated manifest now adds
  `tools:remove="android:maxSdkVersion"` to the application's own uncapped
  declarations. Permissions that only plugins declare merge as before, and the
  caps PAM applies itself (`WRITE_EXTERNAL_STORAGE`, `BLUETOOTH`,
  `BLUETOOTH_ADMIN`) stay.
- iOS: `ios.firebaseMessaging: false` in `pam-native.json` keeps push on raw
  APNs tokens (`PushProvider::Apns`) while `GoogleService-Info.plist` still
  configures Firebase for the SDKs plugins link, such as Analytics. `ios:prepare`
  then links only `FirebaseCore` and compiles `PamFirebaseCore` (it configures
  the default Firebase app before PHP starts) instead of `FirebaseMessaging`
  and `PamFirebaseMessaging`. The host entitlements keep `aps-environment`, so
  `register()` still gets the APNs token. Apps
  whose server sends through APNs (or an APNs relay) can collect Analytics on
  iOS without moving push to FCM. The default stays `true`.
### Changed

- Release and update bundles (`pam mobile package`, release
  `pam mobile build`, Android and iOS) leave the `require-dev` packages out:
  the packages Composer lists in `dev-package-names`, their `vendor/bin`
  proxies and the root `phpunit.xml`, `phpunit.xml.dist` and
  `phpunit.dist.xml`. The staged copy's autoloader is written again with
  `composer dump-autoload --no-dev --no-scripts --no-plugins` (the Composer of
  `pam composer`, or `composer` on the PATH), so it names neither those
  packages nor `autoload-dev`. For a new `pam init --template native` app
  (PAM 2.2.33), the release pack drops from 2,219 files and 1.48 MB to 606
  files and 0.69 MB, the APK from 39.8 MB to 38.5 MB and the AAB from 31.2 MB
  to 30.0 MB. The project's own `vendor/` is not touched, and debug bundles
  are unchanged, and a `.pamignore` that leaves `composer.json` or
  `installed.json` out still gets an autoloader without the dev packages. An
  app that uses a class of a dev package at run time fails
  as it would after `composer install --no-dev`: move that package to
  `require`.

## 1.55.1 - 2026-12-09

- **Security:** the Android PHP runtimes move to PHP 8.5.13 and 8.4.28, the
  PHP security releases of 2026-11-19 (they were 8.5.12 and 8.4.27). An
  application takes the runtime of the PAM release that builds it, so run
  `pam self-update` (PAM 2.2.30 or later) and build it again. This package's
  CI, certification and release builds now use the runtimes of PAM 2.2.30
  instead of PAM 2.2.21's.
- Package: the Composer dist drops from 24.8 MiB to 4.7 MiB (45.8 MiB to
  15.1 MiB unpacked), so every new application and every plugin CI downloads
  a fifth of it. A 19 MiB debug APK of `examples/tv` was committed by mistake
  and is no longer tracked, and `.gitattributes` leaves `examples/`,
  `docs/assets/`, `engine/tests/`, `certification/`, `.github/` and `.claude/`
  out of the archive; the CLI and the native builds read none of them.
  `scripts/test-composer-dist.php` keeps the archive under 8 MiB and every
  file in it under 2 MiB.
- Release: the publish job attaches exactly the release assets of the
  version. `scripts/release-assets.py` fails it on any other top-level file
  in `dist/`, where the release artifacts are merged, and on a missing
  asset, so a test report at the top of an artifact can never become a
  release asset outside the checksums, attestations and SBOM. It downloads the
  release artifacts by the IDs the packaging jobs reported, not by name, so an
  artifact another job of the run uploads, or overwrites, under a release
  artifact's name never reaches the release, and it checks every `.sha256`
  against its archive before attaching.
- CLI: `pam-native plugin:harness [plugin or project]` builds plugins without
  an application, on the SDK that Composer installed. It writes a Gradle build
  with the SDK's `plugin-api` and the plugin module that applications get
  (`harnessAssemble`, `harnessTest`, `harnessLint`), plus the plugin's JVM
  tests and `android/harness.gradle.kts` on the plugin's own checkout, and the
  generated `PamNativePlugins` Swift package with the app extension sources
  (`PamNativeHarness`). See "Build and test a plugin on its own" in
  `docs/plugins.md`.
- `pam format`, `pam format --check` and `pam lint` work in a new PAM Native
  project. Without a path, `pam-native-format` checks the project's own
  sources in the order `pam format` uses for every other project: `sources`
  in `pam.json`, the PSR-4 directories of `composer.json`, then `src/` or
  `app/`, never `vendor/`. It used to print its usage and exit 2, because
  `pam` hands a package's formatter only the arguments the user typed.
  A project created by `pam` 2.2.29 or older from the `native-ui` template (any
  starter) or the `product` template has a `src/Hello.pam` the formatter
  changes, so its first `pam lint` reports `Needs formatting: src/Hello.pam`:
  run `pam format` once. Newer `pam` releases format it when they create the
  project.
- `pam release --check` runs the release gates (Native doctor and plugin
  certification) and stops before signing and packaging. It used to stop
  with `unknown release option --check`. `certify` refuses `--check`.
- `pam mobile doctor` no longer fails a new project only because the Android
  PHP runtime is not installed yet: `pam mobile build` (and
  `pam mobile doctor --fix`) download it, verified, before they compile. The
  doctor shows it as `[auto] PHP <version> runtime (<abi>)  installed by pam
  mobile build`, says how to install it now, and exits 0 when nothing else is
  missing. A missing JDK, SDK, NDK, platform, CMake or ADB still fails it.
- Android, 16 KB page size: `pam mobile build --release` and `pam mobile package`
  (the `package` step of `pam release`) check every native library of the APK
  and App Bundle they build, the app's own and those of plugins and their
  dependencies, and stop the release when a 64-bit library cannot load on a
  16 KB page-size device: a LOAD segment aligned below 16 KB, writable data in
  the range a 16 KB device makes read-only after GNU_RELRO, or an uncompressed
  library at a zip offset that is not a multiple of 16 KB. Google Play refuses
  app updates without 16 KB support. Debug builds print a warning instead.
- `pam mobile android:page-size <apk|aab|so>...` prints that verdict for each
  library and exits 1 when one fails.
- `libpam_native_android.so` also links with `-z common-page-size=16384`, so
  its RELRO ends on a 16 KB boundary; `scripts/android-php-runtime-test.sh`
  links its device runner with the same flags.
- Android media: a density, font scale, locale or layout direction change
  no longer sends a video or audio clip back to its start, paused. The
  remount puts the rebuilt view at the clip's position, playing or paused as
  it was, also when the app was stopped for the change; a `currentTime` that
  PHP sends with the re-render still wins (Google Play's Tier 3,
  T-Config_State).

## 1.55.0 - 2026-12-05

No Rust anywhere in Pam Native: the engine is C, the developer CLI is PHP.

- Engine: the layout, protocol and text measurement engine is portable C11
  (`engine/`), byte-for-byte equal to the previous Rust engine on the golden
  corpus (1,735 native and 1,798 desktop-profile cases), ASan/UBSan clean.
  Android compiles it with CMake; iOS uses `PamNativeEngine.xcframework`
  built by `scripts/build-ios-engine.sh` (about 0.36 MiB zipped instead of
  21 MiB).
- CLI: every `pam-native` command (`prepare`, `build`, `run`, `dev`,
  `ios:*`, `tvos:*`, `release`, `production:certify`, `plugin:*`,
  `runtime:*`, `make:*`, `safe-area-lint`, …) runs in PHP; no prebuilt CLI
  binary is downloaded. The dev index is kept between sessions and help
  prints without loading the CLI classes.
- iOS: the hot reload report (`/reloaded`) goes out on its own queue, so the
  CLI no longer learns of a reload up to 20 s late while the `/status` long
  poll is parked.
- Release: `release.yml` packages only the C engine sources, the iOS engine
  xcframework and the PHP SDK; the community first run uses the released
  `pam`, which reads `Protocol::SDK_VERSION` from the candidate checkout.

Migration: no API, wire or protocol changes, and the engine ABI
(`native/pam_native_engine.h`) is unchanged. Run `ios:prepare` (or `pam dev`)
again so the iOS host picks up the C engine; Android rebuilds it from source.
Projects no longer need a Rust toolchain. Requires `pam` 2.2.29 or later, which
reads `Protocol::SDK_VERSION` for local `PAM_NATIVE_PACKAGE_PATH` checkouts
(this runtime was first tagged `pam` 3.0.0; that tag is withdrawn).

## 1.54.17 - 2026-12-02

- Styles: add the `justify-start`, `justify-center`, `justify-end`,
  `justify-between`, `justify-around` and `justify-evenly` utilities. The
  `make:component` template uses `justify-between`, so the generated component
  failed to mount with "Unknown Pam Native class justify-between".
- CLI: a test runs `make:screen`, `make:component` and `make:feature`, checks
  every class against the `pamLab` theme and utilities, and mounts each
  generated component.
- iOS: the generated host bundles `PrivacyInfo.xcprivacy`, which App Store
  Connect requires. It declares no tracking and no collected data, plus the
  required-reason APIs the runtime uses: UserDefaults (CA92.1), file
  timestamps (C617.1), system boot time (35F9.1) and disk space (E174.1).

Migration: no API or protocol changes. Run `ios:prepare` again so the iOS
host picks up the privacy manifest; apps that collect data or call other
required-reason APIs must still declare them for App Store review.

## 1.54.16 - 2026-11-25

- Android: forward Firebase token creation and rotation to a package-restricted
  native plugin event, including when the PHP runtime is suspended.
- The event rejects blank or oversized tokens without truncating opaque values.
- Regression coverage exercises the Firebase callback and the plugin contract.

Migration: existing APIs and protocol remain compatible. Plugins consuming the
new token event require SDK 1.54.16. Rebuild native applications.

## 1.54.15 - 2026-11-25

- Navigation: commit the departing screen state before freezing it, so closing
  a sheet and navigating in the same event cannot retain an open native modal.
- Android: covered modals no longer consume Back; distinguish new Back key
  interactions from duplicate delivery instead of suppressing both.
- iOS: covered sheets cannot claim Escape or act on an earlier keyboard command.
- Regression coverage includes retained sheets, pending presentation, repeated
  Back keys, canceled input, programmatic dismissal and covered autofocus.

Migration: no public API, protocol or dependency changes. Rebuild native apps.

## 1.54.13 - 2026-11-25

- Android spinner: the `ActivityIndicator` ring follows its diameter (1/10,
  at least 1.5 dp) instead of a fixed 4 dp stroke that read heavy at the
  default 20 dp size. iOS already uses the system indicator.

Migration: no public API, protocol or dependency changes are required. Rebuild
native applications to include the renderer fix.

## 1.54.12 - 2026-11-25

- Runtime: commit discrete user interactions before draining queued progress
  events. Continue deferred PHP rendering and scheduler work without waiting for
  another native event, and sleep without polling once pending work is drained.
- Android inputs: index retained editors instead of scanning every render node
  before a press; preserve pending edits and restore watchers when virtualized
  editors are rematerialized. Ignore callbacks from detached or closed editors.
- iOS interaction: prioritize recent user actions without reordering commits,
  flush only pending editors, and preserve authoritative controlled input values.
- iOS shared elements: skip covered source branches while preserving lookup of
  pre-mounted destinations for shared transitions.
- iOS images: bound decode concurrency, cancel obsolete decode deliveries and
  placeholder requests, and keep local placeholder reads off the main thread.
- Image prefetch: deduplicate and bound queued work on both platforms, stop it
  while the app is inactive, and settle cancelled callbacks once. Queued duplicate
  requests inherit higher priority without restarting active downloads.

- Android test isolation: transfer focus explicitly on Android 8 and keep the
  synthetic latency benchmark independent of keyboard dictionary work.

Migration: no public API, protocol or dependency changes are required. Rebuild
native applications to include the host and renderer fixes.

## 1.54.10 - 2026-11-24

- iOS media: invalidate stale surface callbacks, cancel poster requests when
  the video frame is ready, and bound failed poster retries with backoff.
  Layout passes no longer decode a poster behind an already visible video.
- iOS animations: active worklets and scroll glides request the display's
  supported refresh rate up to 120 Hz, capped at 60 Hz in Low Power Mode.
  Glides use the actual frame duration and respect Reduce Motion; weak display
  link targets prevent abandoned worklets from staying alive. Regression tests
  account for physical pixel rounding when checking glide timing.
- Navigation: expose `Navigator::isTransitioning()` so applications can wait for
  native push, pop and replace completion without mistaking restored stacks or
  resets for pending animations.
- Android startup: create the window decor before configuring system bars,
  avoiding access to an uninitialized window inset controller.
- Android lists: preserve horizontal swipes in scrollable list headers while
  retaining vertical list scrolling.
- Android media replacement: release the previous player as soon as its source
  changes and reject cache callbacks from older sources, including while the
  next source is still resolving or fails to load.
- Android media posters and progress: keep renewed thumbnails behind an already
  rendered video frame, including while paused. Run at most one progress poll
  while a prepared, attached player may play; cancel polling when it becomes
  paused, covered, suspended, hidden, idle or detached.

Migration: no API, protocol or dependency changes are required. Rebuild native
applications to include these renderer and lifecycle fixes.

## 1.54.9 - 2026-11-24

- Component state snapshot: a property holding a `Disposable` handle
  (`ComponentTimer`, `Subscription`, `Debouncer`, `Throttler`, `Watcher`,
  plugin media players) now counts only by presence (its class). Handle state
  and swapping one handle for another no longer re-render the component;
  setting the field to or from `null` still does. `Resource` keeps comparing
  by identity. Handle fields no longer disable pure-handler inference.

## 1.54.8 - 2026-11-23

- Android/iOS: a VirtualizedList opened at its start that the user has not
  scrolled yet stays at offset 0 when rows land above or right below its first
  rows, or are re-measured, like a React Native FlatList; it used to open
  ~70 dp down when the API page followed a cached one (#290).
- An `<Icon>` keeps its icon font over an inherited
  `font-family`/`font-weight`/`font-style`, and its `size`/`color` over
  inherited ones; without those props it still inherits the size and color
  (#291).
- A vertical ScrollView without a height is measured by its content and
  shrinks by default (`flexShrink: 1`, like React Native): inside a sheet or
  dialog that fits its content it is min(content, available space) instead of
  a fixed ~240 dp (#292).

## 1.54.7 - 2026-11-23

- Fixed: apps no longer crash at launch from a read-only bundle (iOS device:
  "Cannot create PAM component cache"). The component cache is created only
  when a component actually compiles; an unwritable cache path falls back to a
  per-build directory under `$HOME/Library/Caches/pam-native/components` (else
  `PAM_NATIVE_STATE_DIR`, else the system temp directory). The iOS simulator's
  writable bundle hid this; every device launch of an app on 1.54.x hit it.

## 1.54.6 - 2026-11-22

- `MediaPlayer` audio and subtitle tracks: `on:mediaTracks` (`onTracks()`,
  `MediaTracksEvent` with the audio and text tracks: id, language, label,
  selected) and the `audioTrack` / `textTrack` properties pick one by id.
  Android selects them on Media3 (`TrackSelectionOverride`, the choice is
  applied again when the tracks change) and draws the cues of the selected
  text track over the video, sized to the view, deduplicating cues repeated
  across segmented WebVTT; text tracks stay disabled (not parsed) until one
  is chosen. iOS/tvOS select the `AVMediaSelectionGroup` options and the
  player layer draws the subtitles. Extension properties 1039-1041 and
  extension event 1002; players that do not use them send nothing new.

## 1.54.5 - 2026-11-21

- Performance: production and benchmark builds load `.pam` components on
  demand. `PamPhpRegistry::discover` used to load every component class,
  build its contract by reflection and validate every template at boot, even
  for screens never opened; on an app with ~180 components that kept ~365
  files and tens of MB of OPcache and heap resident from launch. The boot now
  only registers the tags; the class and its contract
  (`TemplateRegistry::tagContract`) are built on first use. Development and
  tests keep the eager boot; `PAM_NATIVE_EAGER=1` restores it in production for
  diagnosis. Measured on a Samsung S10 (PushinPay release): home screen
  177 MB → 117 MB PSS, after opening the store 225 MB → 172 MB.
- `PamPhpCompiler::prebuild` now runs the full template contract validation
  on the build host (`PamPhpRegistry::validateIsolated`, plugins before the
  app, without touching the caller's registry), after writing the pack and
  with a 512 MB limit for that step only, so an invalid template still fails
  the release build.

## 1.54.4 - 2026-11-20

- Fixed: iOS/tvOS — an application name with accents or other non-ASCII
  characters (e.g. "Zé Chat") no longer breaks the code signature. Xcode's
  `PRODUCT_NAME` (executable and `.app` folder) is now an ASCII spelling of
  the name (`Ze Chat`); APFS stored the non-ASCII executable decomposed
  while `CFBundleExecutable` stayed composed, so codesign sealed the binary
  as a missing resource and App Store Connect rejected the upload with
  ITMS-90034. `CFBundleDisplayName` and `CFBundleName` keep the exact
  manifest name. ASCII names are unchanged; `ios:build`, `ios:logs` and the
  release IPA follow the new product name.
- Fixed: iOS — `ios.orientations` with fewer than all four orientations also
  sets `UIRequiresFullScreen`, so a locked universal (iPhone and iPad) app
  passes App Store validation; the lock applies full screen on iPad.

## 1.54.3 - 2026-11-19

- Added: the `#[Transient]` property attribute keeps bookkeeping fields
  (caches, counters, handles, timestamps) out of the render snapshot, so
  writing them from hooks, timers or callbacks no longer re-renders the
  component. Fields without it behave as before.
- Fixed: a child component rendered outside a render pass keeps its tracked
  parent, so its later changes still re-render through a memoized parent.
- Fixed: iOS — animated GIF/WebP images move on to the current frame when a
  slow frame decode lands, instead of standing still until the next tick
  changes the target; frames decode at user-initiated QoS.
- Tests: CI contracts wait for the state they assert (route installed, first
  clock tick, IME shown, synthetic insets applied, recycled row mounted)
  instead of fixed sleeps; the sliced-mount budget compares view building
  instead of whole commits.
- CI: instrumented-test emulators hide error dialogs, so a System UI ANR no
  longer takes window focus for the rest of the run.

## 1.54.2 - 2026-11-19

- Fixed: Android — while a panning KeyboardAvoidingView is translated by the
  keyboard, a gesture enters through the highest ancestor whose hit test still
  reaches the touched control, so a GestureDetector (or pager/ScrollView)
  around the panned container receives the drag as with the keyboard closed,
  not only the Pressables inside it.
- Fixed: Android — a recreated Activity (an undeclared configuration change,
  the system reclaiming it) reopens with every ScrollView and
  FlatList/VirtualizedList/SectionList (inverted included) on the row the
  reader saw, by item identity and re-measured; an Activity the user finished
  keeps nothing.
- Fixed: `App::reload()` mounts the relaunched request's tree from scratch on
  Android and iOS: a ScrollView or list at the same tree position no longer
  keeps its views and scroll offset; lists start where a cold start puts them.
  The development hot reload still patches in place.
- Fixed: Android — a paging ScrollView keeps its page across a configuration
  remount.
- Fixed: iOS — a Dynamic Type change and a remount on a new renderer
  (re-attached host, resynchronization) keep every ScrollView and virtual list
  (inverted included) on the row under its leading edge instead of the pixel
  offset; containers at either end stay there; a paging ScrollView rests on
  its page. The iOS bridge adds `pam_native_runtime_reload_fresh_prepared`.

## 1.54.1 - 2026-11-19

- Fixed: `App::reload()` relaunches PHP like a cold start in the same window:
  the old request no longer records hot reload state, so no `#[State]` from
  the previous run is restored between `setup()` and `mount()` (release
  builds restored it, e.g. translated date labels stayed in the previous
  language after a language change). The `pam dev` hot reload and the error
  overlay's Reload still preserve component state. Android
  `PamRuntime.reload()` gains `fresh`; iOS adds
  `pam_native_runtime_reload_fresh`.
- Fixed: Android — `android.orientations` also declares the portrait and
  landscape screen features as optional, so locking the orientation no longer
  makes Google Play drop devices without that screen feature.

## 1.54.0 - 2026-11-18

App-declared Android capabilities (queries, orientation, picture-in-picture, URL schemes), media and notification-permission fixes, link navigation that stacks, and localized formatting.

- Added: Android — apps declare package visibility in `android.queries` (`packages`, `intents`); the host manifest no longer queries Instagram, WhatsApp or `smsto`.
- Added: Android — `android.orientations` locks PamActivity's `screenOrientation` (same values as `ios.orientations`).
- Added: Android — `android.pictureInPicture` declares `supportsPictureInPicture`; in PiP the host keeps media playing and PHP active.
- Changed: Android data extraction rules exclude every domain from cloud backup and device transfer.
- Fixed: media — a streamed or while-playing cache copy is cancelled with its player; a download no other player needs stops.
- Fixed: media — a playing `MediaPlayer` keeps the screen on; with sound it holds audio focus (pauses on loss or unplugged headphones).
- Fixed: Android `Notifications` permission follows `areNotificationsEnabled()` below Android 13 (Blocked when off).
- Added: `DeviceStatus::watch()` accepts `DeviceStatusField` filters; `useNetwork()` watches only the network.
- Fixed: Android uses no deprecated `Window` bar colour setters (Play edge-to-edge warning); modal bar colours are painted by the host.
- Added: plugin-api `PamTextProcessors` lets a plugin rewrite text spans before measure and draw (e.g. EmojiCompat).
- Added: `fadingEdgeLength` on `VirtualizedList`, `FlatList` and `SectionList` (Android).
- Added: `Route::open()`/`Route::openInitial()` accept a `mode`; `'push'` opens the link over the current screen and reuses the focused screen only for the same route with the same path params. Default stays `navigate`.
- Fixed: `OfflineMutationQueue::online(true)` after `online(false)` makes every waiting retry due now before draining.
- Added: `pam-native.json` `linking.openSchemes` (e.g. `["otpauth"]`): extra schemes for `Linking::open()`/`canOpen()`, with Android `<queries>` and iOS `LSApplicationQueriesSchemes` generated; file/content/intent/javascript/data-like schemes are rejected.
- Fixed: Android `Linking::open()`/`canOpen()` match URL schemes case-insensitively; `Linking::open()` hands the URL to the system directly on Android and iOS.
- Changed (breaking): removed the 1.46 `MovedToPlugin` aliases due in 1.47 (location, contacts, sensors, audio, media, media editor, auth, notifications, share extension); import the plugin classes. Drawer, Toast and `UI\WebView` aliases remain.
- Changed: device bundles no longer ship `packages/native/benchmarks` or the SDK build-time audits.
- Changed: `Files::delete()` accepts an optional `failure` closure and treats a missing file as deleted (Android, iOS).
- Added: `Files::cachePath()` / `Files::CACHE_DIRECTORY` (a sandbox cache folder `Caches::clear()` empties) and `CacheUsage::$importBytes`; `Caches::clear(imports: true)` removes picker/import copies.
- Added: `useSafeAreaInsets()->cutoutTop/Right/Bottom/Left` and `WindowMetrics::$cutout*`: the display cutout alone, for immersive screens.
- Added: `App::reload()` relaunches PHP on the active entry (e.g. after a language change); older hosts report to `failure`.
- Changed: `Support\Format` formats Spanish and French, and without `useLocale()` follows the active `I18n` locale when catalogs are registered (pt-BR otherwise).
- Changed: Android IME tests re-request the keyboard while waiting and the configuration-remount test restarts the IME once per class.
- Fixed: Android — a remount that rebuilds a focused input (not only one caused by a configuration change) keeps it focused; the keyboard hiding when the old editor goes no longer blurs it.

### Upgrading from the 1.46 aliases

No published PAM Native plugin or `pam init` template uses these names. Replace each import and require the plugin:

| Removed name | Use | Package |
|---|---|---|
| `Pam\Native\AudioRecording` | `Pam\Native\Audio\AudioRecording` | `pushinbr/pam-native-audio` |
| `Pam\Native\AudioRecordingProgress` | `Pam\Native\Audio\AudioRecordingProgress` | `pushinbr/pam-native-audio` |
| `Pam\Native\BiometricError` | `Pam\Native\Auth\BiometricError` | `pushinbr/pam-native-auth` |
| `Pam\Native\BiometricKind` | `Pam\Native\Auth\BiometricKind` | `pushinbr/pam-native-auth` |
| `Pam\Native\CapturedImage` | `Pam\Native\Media\CapturedImage` | `pushinbr/pam-native-media` |
| `Pam\Native\CaptureType` | `Pam\Native\Media\CaptureType` | `pushinbr/pam-native-media` |
| `Pam\Native\Contact` | `Pam\Native\Contacts\Contact` | `pushinbr/pam-native-contacts` |
| `Pam\Native\ImageCaptureFormat` | `Pam\Native\Media\ImageCaptureFormat` | `pushinbr/pam-native-media` |
| `Pam\Native\ImageCropRatio` | `Pam\Native\MediaEditor\ImageCropRatio` | `pushinbr/pam-native-media-editor` |
| `Pam\Native\ImageFilterType` | `Pam\Native\MediaEditor\ImageFilterType` | `pushinbr/pam-native-media-editor` |
| `Pam\Native\ImageTextLayerStyle` | `Pam\Native\MediaEditor\ImageTextLayerStyle` | `pushinbr/pam-native-media-editor` |
| `Pam\Native\IncomingShare` | `Pam\Native\ShareExtension\IncomingShare` | `pushinbr/pam-native-share-extension` |
| `Pam\Native\LocationError` | `Pam\Native\Location\LocationError` | `pushinbr/pam-native-location` |
| `Pam\Native\LocationPosition` | `Pam\Native\Location\LocationPosition` | `pushinbr/pam-native-location` |
| `Pam\Native\LocationServicesResult` | `Pam\Native\Location\LocationServicesResult` | `pushinbr/pam-native-location` |
| `Pam\Native\MediaAlbum` | `Pam\Native\Media\MediaAlbum` | `pushinbr/pam-native-media` |
| `Pam\Native\MediaAssetPage` | `Pam\Native\Media\MediaAssetPage` | `pushinbr/pam-native-media` |
| `Pam\Native\MediaAsset` | `Pam\Native\Media\MediaAsset` | `pushinbr/pam-native-media` |
| `Pam\Native\NotificationImportance` | `Pam\Native\Notifications\NotificationImportance` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\ActionEndpoint` | `Pam\Native\Notifications\Contracts\ActionEndpoint` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\ConversationNotification` | `Pam\Native\Notifications\Contracts\ConversationNotification` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\NotificationAction` | `Pam\Native\Notifications\Contracts\NotificationAction` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\NotificationActionType` | `Pam\Native\Notifications\Contracts\NotificationActionType` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\NotificationCredentials` | `Pam\Native\Notifications\Contracts\NotificationCredentials` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\Person` | `Pam\Native\Notifications\Contracts\Person` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\PushRendering` | `Pam\Native\Notifications\Contracts\PushRendering` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\PushRenderingRule` | `Pam\Native\Notifications\Contracts\PushRenderingRule` | `pushinbr/pam-native-notifications` |
| `Pam\Native\Notifications\ReplyFailures` | `Pam\Native\Notifications\Contracts\ReplyFailures` | `pushinbr/pam-native-notifications` |
| `Pam\Native\PushEventType` | `Pam\Native\Notifications\PushEventType` | `pushinbr/pam-native-notifications` |
| `Pam\Native\PushMessage` | `Pam\Native\Notifications\PushMessage` | `pushinbr/pam-native-notifications` |
| `Pam\Native\PushProvider` | `Pam\Native\Notifications\PushProvider` | `pushinbr/pam-native-notifications` |
| `Pam\Native\PushToken` | `Pam\Native\Notifications\PushToken` | `pushinbr/pam-native-notifications` |
| `Pam\Native\SensorReading` | `Pam\Native\Sensors\SensorReading` | `pushinbr/pam-native-sensors` |
| `Pam\Native\SensorType` | `Pam\Native\Sensors\SensorType` | `pushinbr/pam-native-sensors` |
| `Pam\Native\System\AudioRecorder` | `Pam\Native\Audio\AudioRecorder` | `pushinbr/pam-native-audio` |
| `Pam\Native\System\Biometrics` | `Pam\Native\Auth\LegacyBiometrics` | `pushinbr/pam-native-auth` |
| `Pam\Native\System\Contacts` | `Pam\Native\Contacts\Contacts` | `pushinbr/pam-native-contacts` |
| `Pam\Native\System\ImageEditor` | `Pam\Native\MediaEditor\ImageEditor` | `pushinbr/pam-native-media-editor` |
| `Pam\Native\System\IncomingShares` | `Pam\Native\ShareExtension\IncomingShares` | `pushinbr/pam-native-share-extension` |
| `Pam\Native\System\Location` | `Pam\Native\Location\Location` | `pushinbr/pam-native-location` |
| `Pam\Native\System\MediaCapture` | `Pam\Native\Media\MediaCapture` | `pushinbr/pam-native-media` |
| `Pam\Native\System\MediaLibrary` | `Pam\Native\Media\MediaLibrary` | `pushinbr/pam-native-media` |
| `Pam\Native\System\Notifications` | `Pam\Native\Notifications\Notifications` | `pushinbr/pam-native-notifications` |
| `Pam\Native\System\PushNotifications` | `Pam\Native\Notifications\PushNotifications` | `pushinbr/pam-native-notifications` |
| `Pam\Native\System\Sensors` | `Pam\Native\Sensors\Sensors` | `pushinbr/pam-native-sensors` |
| `Pam\Native\System\Sms` | `Pam\Native\Contacts\Sms` | `pushinbr/pam-native-contacts` |
| `Pam\Native\System\ViewCapture` | `Pam\Native\Media\ViewCapture` | `pushinbr/pam-native-media` |

## 1.53.9 - 2026-11-18

- Added: app theme tokens. `pam-native.json` `"theme": {"tokens":
  "src/theme.css"}` names a file of `:root { --token: value; }`
  declarations that the compiler appends after every component library's own
  `src/app.css` (and to the app's components): a library such as PAM Native
  UI takes the app's palette, radii and sizes at compile time, in light and
  dark. The file may only declare custom properties (64 KiB), is validated by
  the CLI and the JSON schema, and is part of every compiled component's
  cache key, so editing it recompiles and hot reloads. Apps without it are
  untouched (one cached lookup per directory).
- Fixed: `pam dev` on Android can no longer take the adb server down. When
  a session ended, the device client could still connect to a mapping that
  was gone; adb 37 aborts the whole server on that ("handle_packet
  disallowed connect to tcp:39100"), which dropped every device, and a
  Galaxy S10 on wireless debugging stayed off adb until debugging was
  toggled by hand. Now every adb call names the device (`-s`, from
  `ANDROID_SERIAL` or the only connected device; several devices without it
  is an error), the mapping is added with `--no-rebind` and a device port
  mapped by another session is never taken over, and a watcher process that
  survives Ctrl+C, SIGTERM, crashes and SIGKILL stops the app before it
  removes only this session's own mapping. Tests drive the real watcher
  against a fake adb and check the order of the calls.

## 1.53.8 - 2026-11-18

Font size and language changes keep the reader's place.

- Fixed: Android — a font scale, density or locale change no longer loses
  the reader's place: ScrollView and FlatList/VirtualizedList/SectionList
  (inverted included) keep the row under their top edge, by item identity and
  with its re-measured height, and lists resting at either end stay there.
- Fixed: Android — the focused input keeps its focus, selection and open
  keyboard across that remount, without `onBlur`/`onEndEditing`/`onFocus`
  reaching PHP; the IME restart caused by the configuration change no longer
  blurs it.
- Fixed: Android — the focused input also survives the IME restart a font
  scale or locale change causes (it may hide right before or after the
  remount); when it hid first, PHP sees the blur and then the refocus.
- Fixed: Android — while a panning KeyboardAvoidingView is translated by the
  keyboard, a gesture enters through the outermost Pressable/GestureDetector
  enclosing the touched control, so an enclosing GestureDetector (e.g. pan to
  slide-cancel a voice recording) receives gestureBegin/Update/End while the
  inner Pressable keeps its press, longPress and pressOut, as with the
  keyboard closed.

## 1.53.7 - 2026-11-18

- Fixed: a cold start under `pam dev` no longer restarts the PHP request
  when the installed bundle already is the served version. It switched to
  the live directory (a full PHP restart) even with "0 files changed",
  right after the first mount, dropping every pending native callback: a
  biometric prompt opened in onMounted then answered nobody (Galaxy S10,
  pam-native-auth). The client hashes the installed bundle once against the
  manifest; any difference still reloads as before.
- Fixed: a hot reload closes prompts that would otherwise answer a PHP
  request that no longer exists: system choice dialogs, and any module
  implementing the new plugin API `ReloadAwareModule.prepareReload()`.
- Fixed: each Android app talks to its own `pam dev` device port
  (39100-39899 from its package name; the CLI computes the same). Every app
  used device port 39100, so a second `pam dev` on the same phone pushed its
  bundle into another app. The host port follows the device port unless
  `PAM_NATIVE_ANDROID_DEV_PORT` is set, and a busy host port says so.

## 1.53.6 - 2026-11-18

Android keeps the running app and its plugins alive through font, display
size and language changes.

- Changed: PamActivity handles `density|fontScale|layoutDirection|locale|mcc|mnc|navigation`
  in place instead of being recreated, so plugin modules (realtime, calls…)
  keep their state. Font scale, density, locale and layout direction changes
  re-measure text and remount the retained tree on the same surface. See
  `docs/android-activity-lifecycle.md`.
- Added: `pam_native_engine_invalidate_text_measurements` FFI drops cached host
  text measurements.
- Changed: the dimensions event carries the system `locale`; `useLocale()`
  re-asks DeviceInfo when it changed without a background/foreground cycle.
- Fixed: `pam dev` and `pam run` only require the connected device's ABI
  runtime and engine, so a PAM without the 32-bit runtimes no longer blocks
  them or downloads the runtime bundle on every run; store builds name a
  missing 32-bit runtime; the release community gate uploads its starter logs
  on failure.
- Fixed: Android translated touch targets (a panning KeyboardAvoidingView
  shifted by the IME): a Pressable receives the whole gesture (up/cancel
  included) instead of a direct click on release, so a tap no longer fires
  `longPress` after `press`, `pressOut` is always emitted and the control
  never stays pressed. A pointer-down the translated target does not handle
  no longer leaves it routing the next gesture.

## 1.53.5 - 2026-11-18

1.53.4, released: its tag was not published because the release hit
Maven Central rate limits and a lost macOS runner.

- Fixed (Android): restoring a keyboard-avoiding input, a modal's focused
  field and a root host's target ask for the IME with
  `WindowInsetsController.show(ime())` next to `SHOW_IMPLICIT`, as autofocus
  already did: an implicit request made before the field's input connection
  is served is dropped. The keyboard instrumented tests request it the same
  way (each CI run had one keyboard test time out waiting for the IME).
- CI: Gradle resolves Maven Central through Google's public mirror
  (`scripts/ci-gradle-mirror.sh`, an init script). A release starts dozens of
  Gradle jobs at once and repo.maven.apache.org answered 429 for longer than
  three retries; the mirror serves the same artifacts.

## 1.53.4 - 2026-11-18

A fresh Mac runs `pam mobile ios:*` with no manual step.

- Added: `ios:prepare` downloads the verified iOS PHP runtime
  (PamPhp.xcframework, device arm64 + simulator arm64/x86_64) when PAM's
  slot is empty, as PAM's macOS release ships it. The runtime is built once
  per PHP version and revision by PAM's `iOS PHP runtime` workflow and
  published as the immutable `runtime-ios-<id>` release; the CLI verifies
  the SHA-256 pinned in PAM's `runtime/ios-runtimes.json` (PAM 2.2.22+) or
  the `.sha256` beside the asset, accepts only `PamPhp.xcframework/` and a
  matching `runtime.json`, and caches it in `<engine cache>/ios-runtime`.
  Building PHP locally stays an explicit opt-in (`runtime-builder/ios/build.sh`)
  named in the error. `ios:doctor` reports a downloadable runtime as ready.
- Fixed: Gradle builds (`pam dev`, `pam mobile build`, bundles) retry up to
  three times on transient repository errors (Maven Central 429, 5xx,
  timeouts) and return build failures at once.
- Tests: the story-reply and tall-sheet keyboard tests ask the IME again
  with an explicit `WindowInsetsController.show(ime())` while they wait:
  after an earlier test hid the keyboard, `SHOW_IMPLICIT` alone was ignored
  on CI (28 keyboard tests pass locally, idle and under CPU load).
- CI: `scripts/ci-ime-ready.sh` waits for the default IME, binds it and lets
  the soft keyboard show next to the emulator's hardware keyboard before the
  instrumented contracts; a different keyboard test timed out waiting for
  the IME on each API 36 run.

## 1.53.3 - 2026-11-18

The 1.53.2 fixes, released: that tag was not published because the release
gate failed on the two items below.

- Fixed: the component prebuild, the TV audit and the route and web tools
  run the host PHP with its own `PHP_INI_SCAN_DIR`. `pam` starts package
  executables with it blanked (so its ini reaches no other PHP), which left a
  distribution PHP (Ubuntu, setup-php) without its `conf.d` extensions:
  "Call to undefined function token_get_all()" during `pam dev`. Reproduced
  with `PHP_INI_SCAN_DIR= php`; a unit test covers the environment.
- CI: the ecosystem Android certification and the release Android builds
  retry Gradle only on transient repository errors (Maven Central 429), as
  the contract jobs already did; main's ecosystem run failed on one.
- Ecosystem: pam-native-audio 0.3.2, pam-native-calls 0.2.3,
  pam-native-share-extension 0.4.8 and pam-native-webrtc 0.3.3 check their
  PAM Native range against their own composer requirement; their releases
  raised it to 1.53.1 with the old expectation and failed certification.

## 1.53.2 - 2026-11-18

The fixes below plus the 1.53.0 and 1.53.1 changes; neither of those tags
was published (the release community gate failed; see "Fixed (release)").

- Fixed (Android): closing the HTTP module (hot reload, activity finished)
  while `Http::upload` streamed a file threw an `IllegalStateException` from
  the request body, which OkHttp rethrows on its dispatcher thread: the app
  crashed. The upload now fails with an `IOException` and its call reports
  the failure to PHP. A JVM test closes the module mid-upload and asserts
  that no thread dies.
- Fixed (Android): a centred dialog card (`Modal` `presentation="dialog"`)
  was re-measured from its children and lost its padding: PAM Native UI's
  320 dp confirm dialog came out 272 dp wide with "Cancel" and "Delete"
  ellipsized to "C..." and "...". The card keeps the engine's size and is
  centred; an instrumented test checks the width and the labels.
- Fixed (Android): the follow-up check of a keyboard reveal (one frame
  after the focus scroll) yields to a scroll made in between. On a slow
  frame it ran after a finger or PHP `scrollTo` and dragged the viewport
  back to the field. Reproduced with a loaded emulator (2 of 3 runs of
  `PamKeyboardAwareScrollInstrumentedTest` failed, the CI flake); 4 of 4
  pass loaded and all 55 keyboard and scroll instrumented tests pass.
- Changed (Android): the first-launch bundle install inflates each chunk in
  128 KiB steps. One call over a multi-MB chunk pinned its arrays (a JNI
  critical section that blocks the GC) for 16 ms; ART logged it once in a
  clean `pam init --template native-ui` run.
- Changed (debug): the layout snapshot reports `ellipsized` for text that
  PamTextView truncated by replacing it (React Native tail truncation),
  which has no ellipsis in its own layout. The geometry check missed the
  dialog's "C..." because of this.
- Fixed (iOS): switching light/dark at runtime (`Appearance::set`) after
  the keyboard had been shown left a blank screen in the background colour.
  The new opaque background was also given to UIKit's transparent
  `UITextEffectsWindow`, which sits above the app. Only the app's own
  opaque windows are repainted now; every window still gets the style.
- Fixed (macOS): on a fresh Mac `pam mobile` could not fetch the Native
  CLI ("cannot download"): the assets are public, but PAM's macOS PHP looks
  for CA certificates in its build directory, so TLS verification failed.
  The launcher now verifies against the system bundle (`/etc/ssl/cert.pem`
  and the usual Linux and Homebrew paths) when PHP has none, and falls back
  to the system `curl` (HTTPS only), still checking the SHA-256.
- Fixed (release): the community gate prebuilds components with the
  runner's PHP CLI, which has the tokenizer the embedded runtime lacks.
- Tests: the iOS recycled-cell test mounts its list on screen. Off screen
  the list mounts cells within a per-frame time budget, which a loaded CI
  simulator exceeded (reproduced in a full local run, 969 tests twice green
  after the change). The animated-image test reports the visibility state
  when it fails.
- Tests: the iOS clock-label test skips when the CI host scene is in the
  background, where the binding correctly does not tick.

## 1.53.1 - 2026-11-17

- Fixed: apps above minSdk 24 (including the default 26) no longer fail
  `:app:lintDebug` with `ObsoleteSdkInt` on the host's Android 7.0 version
  checks; the framework still lints the host at minSdk 24. 1.53.0 was tagged
  but never published because the ecosystem Android certification caught
  this.

## 1.53.0 - 2026-11-17

Android apps reach the same devices as a typical React Native app: 32-bit
ARM and x86 phones and Android 7.0/7.1.

- Added: native `armeabi-v7a` and `x86` builds. `pam-native build android`
  now packages arm64-v8a, armeabi-v7a, x86 and x86_64 by default, linked
  against the 32-bit PHP 8.5 runtimes from PAM v2.2.21 (64-bit integers on
  every ABI). The bridge refuses a runtime without 64-bit `zend_long`.
- Added: Android 7.0/7.1 support. `android.minSdk` accepts 24 (the default
  stays 26) and plugins default to minSdk 24. Below API 26 the host links a
  small bionic shim (`mblen`, `nl_langinfo`) for the prebuilt PHP runtime,
  and `android.icon` adds a square pre-adaptive launcher icon.
- Fixed: every API newer than 24 in the Android host has a version check and
  fallback (hardware bitmaps no longer throw `NoSuchFieldError`,
  `Typeface.Builder`, `java.nio.file`, `java.util.Base64`, `java.time`,
  autofill, tooltip, justification, autosize, focus highlight, light
  navigation bar, vibration, network callback, `MediaPlayer` seek, animator
  scale, dev-tools receiver); lint runs at minSdk 24.
- Changed: the engine and the Android runtimes are pinned to PAM v2.2.21.

## 1.52.0 - 2026-11-17

HTTP that survives broken IPv6, input that never loses its last keystrokes,
pixel-exact centring and the evidence tools behind PAM Native UI 2.1.

- Changed: Android HTTP runs on OkHttp 5 (the HTTP module, remote images and
  `Files::download`), sharing one connection pool. Happy Eyeballs (RFC 8305)
  races IPv6 and IPv4 250 ms apart: on a network whose IPv6 is broken a
  request to a dual-stack host took 15-21 s (the connect timeout per AAAA
  address) and now takes the normal round trip. HTTP/2 is used when the
  server offers it.
- Changed: HTTP requests run at most 6 per host and 32 in total on threads
  that end when idle. The previous fixed pool of 4 let a few slow requests
  block every other host.
- Added: `PendingResponse::cancel()` (and `Http::cancelRequest($id)` for the
  callback API) aborts the native request, so a screen that unmounts can
  stop its downloads: `$this->onUnmounted(fn () => $pending->cancel())`.
- Fixed: a debounced text change still coalescing is delivered before
  `submit`, `blur` and any press (Android and iOS): the submit handler and a
  button tapped right after typing see the text on screen, not the value from
  before the last keystrokes.
- Fixed: after a hot reload that changed several files, "Only one deep-link
  listener can wait at a time" (Module callback error). A new deep-link wait
  now supersedes a stale one from the replaced request on Android and iOS.
- Fixed: a `VirtualizedList` mounted inside deferred content (a long list in
  a `BottomSheet`) is built through its adapter instead of receiving its rows
  as children (#262).
- Fixed: an `Input` with a CSS box (background, border, radius) and
  `underlineColorAndroid="transparent"` lost its whole box on Android: the
  underline tint was applied to PAM's own background drawable. The tint now
  colours only the platform underline.
- Changed: Android and iOS snap every edge on the absolute pixel grid: a view's
  position is its rounded absolute start minus its host's, so siblings that
  share an edge in dp share it in pixels (a card's button started 1px right
  of its title at 2.625x, and a centred icon could sit 2px off). React
  Native's Yoga rounds positions relative to the parent instead.
- Fixed: closing a bottom sheet with Back or a tap on the backdrop now
  emits `sheetDismiss`, like a swipe down (Android and iOS). PHP's bound
  state stayed open, so the next open request changed nothing and the sheet
  never reopened.
- Fixed (iOS): a `Modal` with `presentation="dialog"` keeps its card at the
  size the layout gave it; the card stretched with the window (a 300pt
  dialog drew window-sized). An explicit `backdropColor` dims behind a
  transparent modal, as on Android.
- Fixed: a bottom sheet's drag handle is drawn 10dp below the sheet's top
  edge on every frame. It used to keep the position of an earlier snap point
  (after a list in the sheet scrolled, it sat at the top of the screen over a
  half-height sheet).
- Fixed: opening a sheet no longer requests a layout during layout
  ("requestLayout() improperly called"), which Android deferred to the next
  frame.
- Fixed: `testID` (React Native's spelling) sets the native test identifier
  like `testId`; it was dropped silently, so test ids written that way never
  reached Android or iOS.
- Fixed: `pam dev` hot-reloads Composer path packages linked into `vendor/`
  (a component library or plugin developed next to the app).
- Added: every release publishes a prebuilt `PamNativeEngine.xcframework`
  (iOS arm64 device, arm64 and x86_64 simulator) as
  `pam-native-ios-engine-<version>-<protocol>-<engine>.zip` with its SHA-256.
  `pam mobile ios:*` downloads it once, verifies it and caches it per
  version and fingerprint (`~/Library/Caches/pam-native/engines`,
  `PAM_NATIVE_ENGINE_CACHE` overrides), so projects on different pam-native
  versions no longer depend on, or overwrite, the single engine slot of the
  shared PHP runtime. A matching locally rebuilt engine in that slot is still
  used first.
- Added: debug layout snapshots for UI geometry tests: Android
  `am broadcast -a dev.pam.nativeapp.action.CAPTURE_LAYOUT` and the iOS UI
  driver's `{"layout": "name"}` step write every view's frame, visible part,
  real touch target and text metrics. The iOS driver also gains
  `{"expectText": id, "contains": [...]}`.
- CI: instrumentation resolves its dependencies before the emulator boots
  and retries only transient repository errors (Maven Central 429s); the
  iOS plugin aggregate no longer imports the private media editor.

## 1.51.0 - 2026-11-17

Two-way binding for components, plugin component libraries and the fixes
found while rebuilding PAM Native UI 2.0 and porting PushinPay.

- Added: `p-model` on component tags. `<my-field p-model="$email" />` passes
  the bound value as the `modelValue` prop and writes back what the component
  emits as `model` (`$this->emit('model', $value)`), cast to the bound
  property's scalar type. `p-model="$form->email"` writes one level into an
  object; a `NativeForm` field is set through `set()` (dirty, touched, error
  cleared). Before, `p-model` on any component threw "The model attribute is
  only valid on Input".
- Added: plugins can ship `.pam` components. `"php": {"components": "dir"}` in
  `pam-native.plugin.json` registers every component of that package
  directory at boot, and the component prebuild packs them, so release builds
  compile none on the device.
- Added: `#[Event('change', 'string')]`: component events accept scalar
  payload types (`mixed`, `string`, `int`, `float`, `bool`, `array`, `null`).
- Changed: `on:change` on a component that declares a `change` event is that
  component event, like `@change` (native elements already accepted both).
  It no longer fails with "PAM2401 unknown prop".
- Fixed: a static attribute reaches a typed string prop as written
  (`label="2.0"` stayed `2`), numeric props accept integral values, and `key`
  is no longer reported as an unknown prop of a typed component.
- Fixed: a `VirtualizedList` whose `p-for` is empty on the first render
  (data still loading) stays a virtualized list; it used to become a legacy
  string list, and the rows that arrived later never appeared ("Node … cannot
  contain children"). An empty `ScrollView` renders instead of throwing.
- Fixed: `flex-wrap: wrap` with percentage widths (a 3x4 keypad of
  `width: 33.333%` keys) measures every wrapped line; the container was one
  line tall and the lines overlapped what followed.
- Fixed: `->statusBar('light')` on a route rendered an empty screen; the
  status bar wrapper now fills the scene.
- Fixed: `Icon` finds `assets/fonts/<Font>.ttf` and its glyph map from the
  project root, not the working directory, so icon fonts work during Android
  hot reload.
- Fixed: an image or font added while `pam dev` runs loads on the next
  Android reload (packaged `asset://` paths resolve from the synced tree
  first) instead of after restarting `pam dev`.
- Fixed: a PHP-only plugin (no `android` section) defaults to `minSdk` 26
  instead of 0, which the CLI rejected.
- Added: `maxResponseBytes` for HTTP: per client
  (`Http::create(maxResponseBytes: 2 * 1024 * 1024)`, `withMaxResponseBytes()`)
  and per request (`Request::withMaxResponseBytes()`, `Http::request(...,
  maxResponseBytes:)`). The default stays 1 MiB; the hard limit is 16 MiB.
  Responses were capped at 900 KiB by the native module bridge ("HTTP response
  exceeds one MiB"); bodies over 900 KiB now reach PHP through a private cache
  file on Android and iOS (a 1.17 MB store page loads with a 2 MiB limit).
- Fixed: the mobile PHP extension audit skips Composer `require-dev`
  packages: a fresh `pam init --template native-ui` printed 34 warnings for
  PHPUnit files that never run on the device.
- Performance: each `@media`/`@container` block of a component stylesheet
  carried a full copy of the sheet-level IR, bytecode, source map and the
  20 KB compatibility table (~75 KB per block). Query blocks keep only their
  rules now: a themed component with light, dark and platform blocks compiles
  ~4x smaller and loads with less memory.

## 1.50.5 - 2026-11-16

- Fixed: Android reads `pam-native.properties` and `pam-plugins.properties` as
  UTF-8, so an app name with accents ("Zé Chat") reaches the launcher label
  intact instead of "ZÃ© Chat".

## 1.50.4 - 2026-11-16

Crash-safe release extraction. No API change.

- Fixed: Android no longer reuses an embedded release left incomplete by a
  process killed during first-launch extraction (zero-byte or missing PHP
  sources caused "Class not found" on every launch until reinstall). Files and
  directories are fsynced before the release is renamed into place, and a
  `.pam-release` completion marker (file sizes) is written last.
- Fixed: a release (embedded or OTA) is reused only when its `.pam-release`
  marker matches and every listed file has its recorded size (parallel stat,
  no hashing); otherwise it is discarded and extracted again. The first launch
  after installing or updating takes ~190 ms longer (fsync, 16 threads); later
  launches are unchanged.
- Fixed: the Android OPcache stamp includes the release installation id, so
  opcodes compiled from truncated sources are dropped when a release is
  re-extracted at the same path.
- Fixed: OTA slots on Android and iOS use the same crash-safe extraction and
  completion marker; iOS drops the OPcache file cache when a slot is
  re-extracted.

## 1.50.3 - 2026-11-16

- Navigation: a held prewarm (`releaseAfterMs: null`) now survives switches
  between kept-alive screens (tabs) while the screen that warmed it stays kept
  alive; returning to it no longer remounts the warm screen (Galaxy S10: a
  17-20 ms commit ~1 s after returning to the inbox is gone). Navigating to a
  screen that is not kept alive, a reset, another prewarm, `cancelPrewarm()`
  and `trimMemory()` still release it.
- Runtime: every memory-pressure event (Android onTrimMemory/onLowMemory, iOS
  memory warning) now runs `trimMemory()` on every live navigator, releasing
  preloaded and warm screens before `App::onMemoryPressure()`.

## 1.50.2 - 2026-11-16

Tab switches in one cheap frame (Galaxy S10: Chats → Feed worst frame 16 → 8.7 ms,
display-list recording 7.9 → 0.5 ms, no missed deadline). No API change.

- Android: switching to a hidden route (kept-alive tab, screen under a pop)
  records only its root: the two routes shown last keep their display lists
  while hidden (zero-alpha RenderNode, Android 10+, not for routes with a
  SurfaceView or WebView).
- Android: styled views ignore the visibility flip of static backgrounds,
  foregrounds and images, so hiding or showing a route no longer invalidates
  every view in it.
- Android: an image hidden in place keeps its pixels for 5 s before releasing
  them; detached list cells still release at once.
- Android: `PamMount.remove.<KIND>` / `PamMount.move.<KIND>` trace sections
  name the node kind while tracing.
- Android: an image that failed loads again when shown again even if it is
  shown right as its failure is reported (a failed shared load was reused).
- `Navigator::preload()` of a route already mounted in the stack no longer
  builds a second, unused instance.

## 1.50.1 - 2026-11-16

Frame-cost and media-loading fixes measured on a Galaxy S10 after 1.50.0. No API change.

- Navigation: a slide dims the screen it leaves under a veil of the opaque
  backdrop instead of a hardware layer, so the first transition frame no
  longer paints the whole outgoing screen offscreen (drawLayer + flush layers:
  ~30 ms on the S10). Pops, fades and unknown backdrops keep the layer. iOS
  mirrors it.
- Lists (Android): cells reuse their Text views (the cell pool never matched
  `PamTextView`): in a long fling a row binds ~30% faster and creates ~6x
  fewer text views. A recycled cell releases the layout, resize/mutate,
  click-outside, span-press and keyboard-progress bindings its nodes
  installed, so a reused view never reports events under the previous row's
  id. A Pressable is configured once per mount. A list's first layout binds
  only the rows in its viewport; a hidden list (a pushed screen's first
  layout) mounts its on-screen rows while binding them, removing a
  window-wide second layout pass.
- Images: Android decodes images with `blurRadius` to the heap and blurs them
  on the image loader's workers, never on the UI thread, and never reads a
  GPU bitmap back (15.5 ms per image on the S10). Blurred bitmaps are cached
  per sigma and size, so recycled rows paint them in the bind frame. A
  blurred image (spoiler) never shows a sharp frame; changing `blurRadius` or
  resizing re-blurs off the UI thread. iOS runs blur and color-matrix filters
  off the main thread, cached on the shared decoded image.
- Media networking: remote images and videos retry transient failures
  (408/429/502/503/504, timeouts, dropped connections) with exponential
  backoff and jitter, honoring `Retry-After` (capped at 30 s); other 4xx fail
  at once. A 429/503 pauses its host for every image, prefetch and video, so
  queued media waits instead of spending the rate limit. Android downloads
  (5 threads) and decodes (3) run on separate priority lanes: visible images
  first, a recycled cell's queued work is dropped, one download is shared
  across sizes. First-byte timeout 7 s, up to 15 s on retries (iOS: was
  60 s). A failed image or video loads again when shown or attached again;
  failures no longer stick. `Cache-Control: no-store` keeps image bytes off
  disk unless `cacheKey` is set.
- Native clocks render and measure their current label (the template text is
  only the fallback without a clock value) and are measured again when the
  label gains or loses a character (9:59 → 10:00, 99:59 → 100:00), with one
  timer per component and no per-second render. `ClockFormat::format()`.
- Tests: the sliced mount budget test checks each slice's mount work on any
  host (internal `mountSliceObserver`); whole-frame budgets apply only on
  hardware GL (SwiftShader CI emulators skip them).

## 1.50.0 - 2026-11-16

Native-level interaction release: the UI thread never waits for PHP to
answer a touch, never builds more than the screen shows in one frame, and
PHP re-renders only what changed — state and logic stay in PHP.

- Performance: a component dirty only through a descendant keeps its last
  render and re-renders only the path to it (call-site class/key/style
  replayed, path copy); slot content, lazy rows, portals and PHP-built
  children fall back to the full render. `component.patch` Profiler spans;
  `GranularRender::enabled(false)` turns it off. (Typing in a comment field
  inside a sheet of a large screen: 45 component renders → 15.)
- Android: a commit creating 40+ nodes under a vertical ScrollView builds only
  the views its viewport shows before its frame and the rest in 6 ms frame
  slices; content scrolled, laid out or moved into view is built at once.
  Layout, scroll offset, view order and on:layout are unchanged (60-row
  screen on the CI emulator: worst UI frame 56 ms → 17 ms). The commit layout
  pass lays out each new view once instead of twice. ScrollView content views
  keep their logical order. Per-kind Perfetto sections inside
  `PamCommit.mutations` while a trace records.
- Navigation: `Pressable::prewarm()`, `<Link prewarm>`,
  `<Pressable prewarm :prewarmParams prewarmMode prewarmTransition>` mount the
  destination on press-in (validated, middleware); the press reuses it; a
  press-out without a press releases it after 300 ms. `navigatesTo()`,
  `Route::prewarm()`, `Navigator::intentKey()`. Android: a press whose
  declared destination is the warm route starts the push on the tap and the
  commit adopts the running animation. `prewarm()`/`cancelPrewarm()` mark the
  navigator for render.
- Gestures: an arbiter decides who owns a drag under the finger. The
  navigator's back gesture (full screen or vertical) yields to a pager with a
  previous page, a scrolled tab strip, a horizontal pan/swipe/Drag, a slider,
  a drawing canvas or a zoomed photo; from the leading edge only exclusive
  owners keep it. Shared pans yield to an inner scroller that can still
  scroll; pull to refresh, sheets and swipeable tabs yield to owners nested
  under the finger. New `blocksNavigationGesture` attribute.
- Fix: both renderers ignored a lone `gestureDirection` /
  `fullScreenGestureEnabled` change, so a route pushed over a full-screen-back
  route (stories over a chat) went back from anywhere. Android: the back
  gesture works over scrollable vertical lists again.
- Native time primitives driven by PHP state, with no PHP render per tick:
  `Text::clock()`, `countdown()`, `countdownTo()`, `ClockFormat`
  (`clockStartedAt`, `clockEndsAt`, `clockDurationMs`, `clockOffsetMs`,
  `clockRunning`, `clockFormat`), `Element::timeProgress()`
  (`progressStartedAt`, `progressDurationMs`, `progressOffsetMs`,
  `progressRunning`) and `Text::reveal()`/`revealOver()` (`revealCharMs`,
  `revealDurationMs`, `revealKey`). They tick only on screen and catch up
  from the wall clock; reduced motion steps fills each second and shows
  reveals at once.
- `BottomSheet`/`Modal` unmounted while presented (`p-if`) plays the same exit
  as `visible = false` over a snapshot of its content before the window goes;
  it takes no touches, notifies nothing, and a sheet reopened meanwhile
  presents above it. Android: closing a sheet no longer drops its backdrop to
  a third of its opacity on the first frame.
- Protocol: extension properties 1021 (`blocksNavigationGesture`), 1022–1034
  (time primitives), 1035–1038 (press navigation intent and warm launch).

## 1.49.13 - 2026-11-16

- Templates: an event handler written as one call of a `#[PureHandler]`
  method (`on:press="open($post['id'])"`, a relay with an argument) no longer
  marks its component before it runs: like a method-name handler, the
  component re-renders only when its own state changed. Inside list rows
  each such press re-rendered the row, the list and every ancestor screen.
  Any other expression (`relay('a') || bump()`) keeps marking its component.
- Media (`cache` with `streamingCache`/`downloadWhilePlaying`): a remote
  video not in the cache streams alone first; the copy for the cache starts
  4 s later. Both downloads started together and split the bandwidth, so the
  first frame took about twice as long on a mobile network. iOS also plays a
  fresh cached copy from disk (it streamed it from the network again).

## 1.49.12 - 2026-11-16

- Navigation: the host's transition-end and gesture callbacks and a system
  Back that pops a route re-render the navigator they changed (child
  navigators and listeners' components by the render's change detection),
  not the whole tree. As plain closures they invalidated everything: every
  kept-alive screen (tab roots, the stack below) rendered again after each
  push and pop, ~120 ms of PHP on a large app (Zé Chat on a Galaxy S10), and
  before each Back the pop waited ~200 ms for it. A Back an app interceptor
  consumes (`interceptSystemBack()`) still re-renders everything, and so does
  a handler set with `App::onBack()`.
- Lists: a pager (`pagingEnabled` with `estimatedRowHeight`/`rowHeight`)
  plans its first frame by pages instead of the 900 pt fallback screen:
  `windowSize="3"` opens with the page at `initialScrollIndex` and one on
  each side (it built 5 and released 2 once the host reported).

## 1.49.11 - 2026-11-16

- `PamPhpCompiler::prebuild()` streams the component pack to disk instead of
  holding every compiled class and template twice (once per entry, once in
  the packed string): a 444-component app peaked at 124 MB and a release
  build ran out of the CLI's 128 MB `memory_limit`; it now peaks at 68 MB.
  The pack is byte-identical.

## 1.49.10 - 2026-11-16

- `Route::openInitial($uri)` opens a link without a transition, settled
  before the next frame (React Navigation's initial state from a deep link),
  the stack under it kept for Back. It matches routes.php links itself, so it
  works with `Route::linking(false)`, runs middleware like `Route::open()`
  and builds no screen while resolving the link (`Navigator::openInitial()`
  only knew the native stack's own deep links and mounted the current screen
  looking for a nested handler).
- Android: gesture `translationX/Y` are in the detector's own space, as iOS
  `translation(in: view)`: under a scaled or rotated ancestor (or detector)
  the screen delta is mapped through the inverse of their scale and rotation,
  so `x - translationX` stays the touch-down point, `velocityX/Y` (already
  local) agree with it, and a native `Drag` (`atTouch`, `bounds`) follows the
  finger. Pan and swipe distance/direction use the same space; tap slop and
  the pager hand-back stay in screen pixels. Without scale or rotation the
  values are unchanged.
- iOS: a native pan transform (`gestureNativeTransform`) on a rotated or
  scaled detector, or inside a scaled canvas, follows the finger again. The
  renderer handed it the detector-space translation, which
  `parentSpaceVector` then mapped through the same transforms a second time
  (a story layer inside a 0.69 canvas moved about 1.45x the finger, a rotated
  one off its axis); it now gets `translation(in: nil)`. PHP's
  `translationX/Y` stay in the detector's space. Android's native transform
  likewise maps the screen delta (not the payload's detector-space
  translation) once into the target's parent, now also for the pan a focal
  pinch owns.
- iOS: `PushEventHandler` gains `didLaunch(response:)` and
  `didLaunch(remoteNotification:)`, with empty default implementations. The
  host forwards UIScene `connectionOptions.notificationResponse` (the
  notification tap that launched the app, which reaches no other callback)
  from `scene(_:willConnectTo:options:)`, and
  `launchOptions[.remoteNotification]` from `didFinishLaunching` once the
  plugins are built, both before PHP boots, so a plugin can hand PHP the
  launching notification.
- Android: a pushed route's players are created on the frame that lays the
  route out, before its transition shows it: the route is being revealed,
  not covered, so the decoder starts a frame (and that layout) earlier. A
  route mounted hidden without a transition, or a reveal another push
  supersedes, still allocates nothing.

## 1.49.9 - 2026-11-16

- iOS: a Pressable/GestureDetector with `accessibilityLabel` (or any other
  accessibility prop) stays a VoiceOver element, as on Android and in RN;
  role generic reads as a button. Before, the first accessibility prop turned
  it into an unreachable node. `accessible="false"` still exposes its
  children.
- iOS: container roles (alert, menu, menubar, radiogroup, tablist, toolbar,
  grid, list) on a View/Row/Column set `accessibilityContainerType`
  (`list`/`semanticGroup`) and keep their children reachable instead of
  becoming one silent element; a header/text/listitem/summary container
  without a label does the same. A label-less View element with an
  interactive role reads its content (RN `RCTRecursiveAccessibilityLabel`).
- iOS: `accessibilityLiveRegion` polite/assertive posts a VoiceOver
  announcement (queued/interrupting) of the region's label or visible text
  when it appears with content or that content changes, as TalkBack reads
  Android live regions. Nothing runs while VoiceOver is off, and what
  changed meanwhile is not read when it turns back on.
- `accessibilityRole="adjustable"` with `on:accessibilityAction` receives
  `increment`/`decrement` from VoiceOver's swipe up/down and TalkBack's
  slider scroll forward/backward, without declaring them in
  `accessibilityActions`.
- `AccessibilityCheckedState::None` (`0`, template `none`) documents "no
  checked state"; Android treats it like the absent property.
- Templates report accessibility attributes no renderer applies on native
  tags (RN `accessibilityElementsHidden`, `accessibilityState`, `aria-*`,
  typos) as `PAM2302`: a development warning, an error in strict/release
  builds.

## 1.49.8 - 2026-11-16

- Android images that arrive within 120 ms (disk cache, fast network)
  replace the placeholder at once instead of cross-fading 300 ms over a
  frame already on screen; only a load the user waited for fades in, as
  Coil and Glide skip the fade for cache hits.
- Android: a `MediaPlayer` with `preloadSeconds` and no `startBufferMs`
  starts after 1 s of buffered media (2 s after a stall) instead of
  ExoPlayer's 2.5 s / 5 s, like AVPlayer: feeds and viewers no longer hold
  the poster for seconds.
- Android: a Media3 player whose first frame reached the surface before it
  reported ready hides its poster on ready instead of on the next frame (a
  paused player could keep the poster over its first frame).

## 1.49.7 - 2026-11-15

- Gestures inside pagers and lists keep the drag. A pan with
  `gestureMinDistance="0"` that is not simultaneous (a seek bar, a slider,
  a trim handle) owns the touch from the first point on Android, and an
  off-axis drag hands it back to the ancestors; any recognized
  exclusive/race pan now keeps the rest of the touch instead of being
  intercepted midway by an ancestor scroll. iOS: ancestor pans wait for an
  immediate pan to fail. Dragging a video seek bar inside a horizontal
  gallery no longer pages to the next video.
- 120 Hz: the iOS host declares `CADisableMinimumFrameDurationOnPhone`, so
  ProMotion iPhones run PAM animations and display links above 60 Hz. On
  Android the engine sizes each frame's work for the display's peak rate
  at its resolution (adaptive panels report 60 Hz while idle), as iOS does
  with `maximumFramesPerSecond`.
- Android: a Modal or BottomSheet window hides while its route is covered
  by a full-screen route or an inactive tab and shows again when the route
  returns, as on iOS (a sheet no longer stays on top of the screen it
  navigated to).
- Android: `Keyboard::dismiss()` hides the keyboard through the window when
  no view holds focus (the field already blurred with the keyboard up).
- A gesture start counts as a user action for list scroll requests, so an
  index rail grabbed while its list still flings jumps instead of being
  dropped (Android and iOS).

## 1.49.6 - 2026-11-15

- Release, benchmark and update bundles precompile components in strict
  mode, the mode those devices run since 1.49.1. The prebuilt cache was
  compiled lenient, so a store build ignored it and compiled every component
  on the phone after each install or update (Zé Chat on a Galaxy S10: first
  launch 5.3 s -> 0.9 s, PSS after it 239 -> 178 MB). A strict-validated
  cache serves every mode; a release build whose components fail strict
  validation (PAM2104/PAM2105) now fails at build time instead of aborting
  the app at boot. Debug builds warn and fall back to a lenient prebuild.
- Device bundles drop package material no device reads: plugin
  `android/`, `ios/`, `tests/`, `docs/` and `scripts/`, Markdown, licences,
  `composer.lock`, Kotlin/Swift/Gradle/Python sources and the web/TV
  compiler (`packages/web`, not autoloaded on Android or iOS). Apps no longer
  list them in `.pamignore` (Zé Chat: 2 MB of plain assets -> 278 KB).

## 1.49.5 - 2026-11-12

- Handler purity analysis no longer spikes the PHP heap on the device: it
  reads only the analyzed method's lines (not the whole file once per
  method) and tokenizes only a file's top-level `use` header, not the whole
  source. A large trait or a locale table added ~10-12 MB per analysis and
  exhausted a 128 MB `memory_limit` mid-flush ("Allowed memory size ...
  exhausted while running Runtime::flush") on a 2 GB phone. Closure `use`
  lists are no longer mistaken for imports.
- Android: devices that report 2.5 GB of RAM or more ("3 GB" phones) get a
  192 MB PHP `memory_limit`; 128 MB stays for smaller devices.

## 1.49.4 - 2026-11-12

- Vertical scroll content measures each stacked child inside its own width
  (content width minus its side margins, or its width, clamped by min/max),
  like final layout. Cards with side margins were measured across the full
  width, wrapped to fewer lines, and still ate part of the bottom padding on
  narrow screens after 1.49.3.

## 1.49.3 - 2026-11-12

- Vertical scroll content measures a row's children at the widths the final
  layout gives them (icon, flex text, chevron), like intrinsic layout does.
  Text measured across the whole row wrapped to fewer lines than it laid out
  on narrow screens (320-360 dp), so the extra lines ate the content's bottom
  padding and the last rows ended under the navigation bar.
- Android `DeviceModule` registers its battery/power receiver and network
  callback on the application context: a recreated Activity (font size,
  display size, language) no longer leaks the previous one.

## 1.49.2 - 2026-11-12

- Android release builds keep `PamRuntime.onNativeRemount` from R8. The JNI
  lookup failed in minified builds, so the retained tree was never replayed
  onto a recreated Activity: changing the font size, display size or language
  with the app open left the window undrawn (ANR "no focused window"). Debug
  builds hid it (no R8). `scripts/check-jni-keep-rules.py` now fails when a
  method the bridge looks up by name has no keep rule.

## 1.49.1 - 2026-11-12

- Android and iOS export `PAM_NATIVE_MODE` before PHP starts:
  `production` for release builds, `development` for debug builds and
  `benchmark` for the Android benchmark build type. Release builds used to run
  as development, so `BuildConfiguration::mode()` could not tell them apart
  and the profiler, dev warnings and error snippets stayed on.

## 1.49.0 - 2026-11-11

Apple TV (tvOS): the UIKit renderer and the PHP runtime run on tvOS. See
[docs/tv.md](docs/tv.md#apple-tv-tvos).

- CLI: `tvos:prepare`, `tvos:build` and `tvos:run` build the iOS host for
  tvOS with the runtime of `runtime/tvos/<runtime>` (`runtime-builder/ios/
  build.sh tvos` in pam); simulator builds link only the architectures the
  runtime ships.
- Renderer on tvOS: a 960 x 540 dp canvas scaled to the screen; the Siri
  Remote's focus and keys (`autoFocus`, `focusGroup`, `captureKeys`,
  `@keyDown`, `@focus` / `@blur`, `:focus` styles, the default focus ring);
  select presses Pressables; tvOS stand-ins for haptics, the clipboard,
  `Switch` and pull to refresh.
- UI test driver: `key`, `expect`, `expectNot`, `expectFocus` and `wait`
  with a label, so `tests/e2e.json` runs on the tvOS Simulator.
- `examples/tv` passes its end-to-end script on the Apple TV Simulator.
- The generated `PamNativePlugins` package declares tvOS 15.

## 1.48.0 - 2026-11-11

Samsung (Tizen) and LG (webOS) TVs, without a server: the PHP app is compiled
ahead of time to static HTML/JS. See
[docs/tv.md](docs/tv.md#samsung-and-lg-tvs-tizen-and-webos).

- `pushinbr/pam-native-web` (`packages/web`): PHP to JavaScript compiler
  (nikic/php-parser) for components, templates, scoped styles, classes and
  enums, with a 20 KB gzip runtime (signals, focus engine, remote keys,
  960x540 logical screen, overscan).
- Manifest: `tizen` and `webos` targets and `web` (`icon`, `tv.overscan`).
- CLI: `tizen:build`, `tizen:package`, `tizen:run`, `webos:build`,
  `webos:package`, `webos:run` and `web:build`.
- `scripts/web-e2e.py`: the end-to-end scripts on a web build, with Tizen and
  webOS key codes.
- Web TV builds compile the Composer packages the app uses: the build follows
  `vendor/composer` (classmap, PSR-4, PSR-0, `files`) from `src/` and the
  entry script and compiles only the classes, interfaces, traits and functions
  the app reaches; anything it cannot compile fails the build with the
  package's file and line.
- Web builds: traits, interfaces with `instanceof` and constants, `preg_*`
  (PCRE to RegExp, named groups on Chromium 63) and about 70 more string,
  array, ctype and URL functions.
- 32-bit Android TVs (`armeabi-v7a`): apps with the `android-tv` target and
  `pushinbr/pam-native-web` ship the web build in the APK; on 32-bit devices
  `PamActivity` hands off to `PamWebActivity` (WebView), with the remote's
  keys and Back. 64-bit devices keep the native renderer.
- `scripts/web-e2e.py --adb` sends the keys through adb for the Android WebView.

## 1.47.0 - 2026-11-11

TV apps: Android TV, Google TV and Fire TV from the same code as the phone app.
See [docs/tv.md](docs/tv.md).

- Manifest: `targets` (`android`, `ios`, `android-tv`) and `android.tv`
  (`banner`, `overscan`). The `android-tv` target adds the TV launcher entry,
  the banner and optional touch screen and leanback features. TVs need 64-bit
  Android: `armeabi-v7a` is refused with a clear message, because the PHP SDK
  needs 64-bit integers.
- Remote and keyboard keys: `on:keyDown` with a typed `KeyEvent` (W3C names:
  arrows, `Enter`, `GoBack`, `ContextMenu`, media and colour keys) and
  `captureKeys`, like PAM Desktop.
- Focus: `focusable`, `autoFocus` on any element, `focusGroup` (rails and menus
  remember their last focused child), `nextFocusUp/Down/Left/Right` and a
  default focus ring that follows the corners while a remote drives the app
  (`focusRing="none"` or a `:focus` style replace it). `on:focus`/`on:blur`
  now reach any element.
- `useFormFactor()` (`type`, `tv`, `phone`, `tablet`, `remote`, `touch`), and
  `deviceClass` is `Television` on a TV. The pointer of a remote is `none`.
- `Name.tv.pam.php` (and `.phone`/`.tablet`) variants: another template for
  the same component class.
- Overscan: 5% safe-area margins on TVs (`android.tv.overscan`).
- The build warns about elements only touch gestures reach when the app
  targets `android-tv`.
- `scripts/android-e2e.py`: end-to-end scripts that drive an app with the
  remote and check the screen and the focus. `examples/tv` (PAM TV) runs one
  on a Google TV emulator.
- Protocol: extension event 1001 (`KeyDown`) and properties 1012-1020.
- mbstring polyfill: like ext-mbstring since PHP 8.5.12, a lone surrogate
  from UCS-2/4 written to UTF-8 is substituted instead of kept.

## 1.46.34 - 2026-11-02

Platform media queries and a lighter component precompile on top of 1.46.33.

- Styles: `@media (platform: ios)` / `@media (platform: android)` select rules
  by operating system, like React Native's `Platform.OS` / `Platform.select`
  (an iOS line height without Android's font padding, for example).
- Compiler: the prebuilt component pack is written in parts and the
  per-component sources are released before the index is encoded. Joining the
  header with a large app's pack copied it once more and ran `ios:prepare`
  out of the CLI's 128 MB.

## 1.46.33 - 2026-11-02

Android list rows on the React Native pixel grid for any list origin, and
empty list rows that take no space, on top of 1.46.32.

- Android: a list row steps by `round(origin + height) - round(origin)` from
  the pixel fraction of the list's content origin, like a FlashList cell whose
  edges Fabric rounds. The floored step of 1.46.31 is the half-pixel-origin
  case; a list starting on a whole pixel (a notifications screen) lost one
  pixel per row against React Native.
- Layout engine: a list row with an authored height of 0 measures 0, not 1 dp.
- Android: an empty list cell takes no pixel (an empty FlashList item), so
  hidden header cards no longer push the rows below them down.

## 1.46.32 - 2026-11-02

iOS pixel grid like React Native and a keyboard fix for end-anchored lists on
top of 1.46.31.

- iOS: frames mount on Yoga's pixel grid like React Native
  (`roundLayoutResultsToPixelGrid`): the position is rounded relative to the
  parent, the size comes from the rounded absolute edges, and measured nodes
  (Text, TextInput, Switch, ActivityIndicator) floor their position and ceil a
  fractional size. Engine floats were mounted as-is, so edges fell between
  pixels (soft borders and text) and fractions accumulated one pixel off
  React Native.
- iOS: a `stackFromEnd` list whose rows rested against the end and stop
  fitting because only the viewport shrank (the keyboard opening over a short
  chat) lands on its end, and such a list follows its end on resize. It
  stayed at the top of the gap it lost, hiding the newest rows behind the
  composer.
- iOS (debug): `PamFrameTrace` logs every applied frame (engine floats and the
  mounted pixels), enabled with `PAM_FRAME_TRACE=1` or the `PamFrameTrace`
  user default, like the Android log tag.

## 1.46.31 - 2026-11-02

Android list pixel grid like FlashList and an empty-container fix in the
layout engine on top of 1.46.30.

- Layout engine: an empty container with no authored size measures its
  padding and border like Yoga (0 when it has none), not a 48 dp control
  placeholder. An empty Row (a badge strip with no badges) pushed the content
  below it 48 dp down.
- Android: list cells step by their extent floored to the pixel grid, like
  FlashList's measured item size. Rounding added one pixel for every row whose
  height ends past half a pixel, so a list drifted down a pixel per such row.
- Android: rows of a list anchored at its end hang from their slot's end edge
  like an inverted FlashList cell; a row keeps the extent Yoga rounds it to
  and may draw one pixel past its floored step (a card's bottom border was
  clipped).
- Android: a list cell's content is rounded from the cell's Yoga origin (the
  first row's origin plus the whole-pixel steps before it) instead of the
  engine's list coordinates, which carried each earlier row's fraction and
  rounded a card's edges one pixel off.
- Android: leading `fullSpan` rows are the list's header (ListHeaderComponent):
  they sit at their Yoga-rounded offset from the header's top and their
  layout-only roots are flattened like a fragment, instead of stepping by
  floored heights (a header split into rows lost a pixel per row).
- Android: when only a layout-only node moves (a header actions row widened
  by a new button), its hosted descendants are re-applied; their pixel
  offsets include its rounded origin and the engine resends no frame for them.

## 1.46.30 - 2026-11-02

Android list-cell pixel grid and component-root text styles on top of
1.46.29.

- Templates: a text style a component's call site only inherited from an
  ancestor (a `color` on a dark container) no longer decorates the component's
  root over its own attributes; it reaches the component as an inherited
  style. A component whose root is a Text (an icon glyph) was drawn in the
  container's text colour instead of its own.

- Android: list cells sum the rounded origin of every layout-only ancestor up
  to the slot, a layout-only cell root included, as React Native's cell view
  flattens it. A child 2 + 2 dp below such a root rounded its whole 4 dp
  offset at once (11 px instead of 5 + 5 at 2.625), one pixel low.
- Android: a list cell's children subtract their scroll host's content insets
  like the non-cell layout does. A horizontal ScrollView with
  `paddingHorizontal` inside a list row drew its items one padding further in.

## 1.46.29 - 2026-11-02

Layout engine aspect-ratio measurement on top of 1.46.28.

- Engine: an `aspectRatio` box with a definite width (points or a percentage
  of its containing block) contributes its ratio height when a content-sized
  parent measures itself, as in Yoga. It counted as an unsized leaf (48), so a
  fixed-width card holding a `width: 100%; aspect-ratio` map was measured at
  the map alone and clipped the footer below it.
- Android (debug builds): `adb shell setprop log.tag.PamFrameTrace DEBUG`
  logs every applied frame with its engine floats and snapped pixels, to
  compare a screen's pixel grid with another renderer.

## 1.46.28 - 2026-11-02

Android pixel grid like React Native's Yoga rounding on top of 1.46.27.

- Android: frames snap to the pixel grid like Yoga's
  `roundLayoutResultsToPixelGrid`, as React Native mounts them: positions are
  rounded relative to the parent, sizes come from the rounded absolute edges,
  and measured kinds (text, input, switch, activity indicator: Yoga's text
  node type) floor their position and ceil a fractional trailing edge; a
  child of layout-only (flattened) ancestors adds each ancestor's rounded
  origin. Rounding absolute edges moved centered children one pixel to the
  right/bottom at fractional densities (2.625: tab bar items, grid rows).

## 1.46.27 - 2026-11-02

iOS video audio session like expo-video (#223) and a lighter Android debug
commit path on top of 1.46.26.

- Android debug builds: the per-commit `PamNativePerf` line (frame kind,
  sizes, node counts, engine totals) is written only with
  `setprop log.tag.PamNativePerf DEBUG` set before the app starts. The line
  and the engine statistics read behind it (JNI under the handle lock) ran on
  the UI thread for every commit and skewed debug frame timings.
- iOS: video players configure the shared `AVAudioSession` like React Native
  expo-video (`audioMixingMode: 'auto'`): `.playback`/`.moviePlayback` while a
  video plays, so sound plays with the silent switch on; `.mixWithOthers`
  while no audible video plays, so muted autoplay never stops another app's
  music; an audible video takes the session over. A recording or call
  session is never taken by a muted video. Interruptions (calls, alarms)
  pause playing videos and resume them when the system says `shouldResume`;
  unplugged headphones pause audible videos (muted ones keep playing).
- iOS: an item that fails in the audio renderer (OSStatus -12746, e.g. a
  simulator without audio output) keeps the poster without `on:error`, like
  expo-video; network and file errors still report `on:error`.

## 1.46.26 - 2026-11-01

Android list scrolling (first scroll after opening a list), lighter debug
tooling, and the list `stackFromEnd` property (#220) on top of 1.46.25.

- Android: a list row lays itself out when a view inside it changes (rows are
  sized by the engine) instead of requesting a full layout of the list. Cell
  slices that build a row over several frames triggered a 5 to 9 ms layout of
  every row in each frame while the list moved; with heavy touch input that
  frame came late and left the window buffer-stuffed for the rest of the
  fling (7 to 25% janky frames in the first chat scroll in some runs).
- Android: off-screen cell slices only use what the current frame has left
  (half the frame interval from vsync, at least one view per frame). A list
  keeps at least one viewport of rows laid out on each side (its configured
  prefetch when larger) and, at rest, grows them one row per frame and builds
  them in slices, so the rows next to the viewport are ready before the next
  drag instead of being completed at the edge of a fast drag.
- Android: list cells pre-measure their texts at the engine frame inside the
  cell slice, so the text layout and tail truncation are built within the
  slice budget; the truncation key no longer allocates on each measure.
- Android (debug builds): the `PamListTrace` motion log batches its lines and
  reuses its buffers; the safe-area inspector scans after the window is still,
  at most every 2 s, on an idle main looper, and skips clipping groups that
  stay clear of the insets. Trace sections `PamList.slice` and
  `PamList.mountShown`.
- Lists: `stackFromEnd` rests rows that do not fill the viewport against its
  end, like an inverted React Native list (#220).
- iOS: image disk-cache trims coalesce into one background directory scan per
  burst and cache hits decode on the image decode queue (an Explorar grid of
  cached thumbnails went from 8-15 s to about 1 s on the Simulator); a photo
  library request made while the system alert is up shares its answer (#221).

## 1.46.25 - 2026-11-01

Android list scrolling fix and iOS Switch parity on top of 1.46.24.

- Android: a list cell bound ahead of a moving list (a fling laying out rows
  beyond the screen, a window slide repairing an off-screen row) is built in
  slices within the per-frame mount budget and resumed on the next frames,
  instead of all at once once the budget allowed it to start. A feed row of
  40 to 150 views took 20 to 50 ms in one frame (debug builds); the late frame
  left the window buffer-stuffed (each following frame waiting a whole vsync
  for a buffer) for the rest of the fling, which showed as 5 to 11% janky
  frames in a third of the feed scrolls. A row reaching the screen is always
  completed before it draws. A node gaining a native view inside a row whose
  slices have not built its host yet is created by the remaining slices.
- iOS: `Switch` is the system `UISwitch` (React Native parity) instead of a
  drawn Android-style track and thumb. The engine gives a `Switch` without
  explicit dimensions the UISwitch size reported by the host
  (`pam_native_engine_set_switch_size`; Android keeps `46.5 × 27`), and
  `trackColorTrue`/`trackColorFalse`/`thumbColor` map to
  `onTintColor`/`tintColor`/`thumbTintColor` only when set; removing one
  restores the system color.

## 1.46.24 - 2026-11-01

Android autoFocus fix and iOS parity on top of 1.46.23.

- Android: an `autoFocus` input mounted in a pushed route focuses and opens
  the keyboard once the route is shown. A pushed route mounts hidden until its
  transition starts, and the focus attempt for a hidden input was dropped
  without a retry, so the keyboard never opened on screens whose only input
  auto-focuses (React Native focuses it on mount, the keyboard rising with the
  push). Inputs of retained routes still never focus while hidden.
- iOS: a route change releases the focused input of the routes left behind and
  hides its keyboard (as on Android since 1.46.23); the incoming route's input
  keeps its focus.
- iOS: `StatusBar` `backgroundColor` paints no band by default, as in React
  Native where it is Android-only; `PamStatusBarPaintsBackground` in
  Info.plist opts back in. UI driver bundle target for host UI tests.

## 1.46.23 - 2026-11-01

Android keyboard layout and navigation fixes on top of 1.46.22.

- Android: a `KeyboardAvoidingView` with `behavior` `height` or `padding`
  outside a modal is laid out above the keyboard by the engine (as on iOS and
  inside modals) from the root IME inset, every frame. The native viewport
  reduction was invisible to layout: absolutely positioned children docked
  against the unreduced frame (a button meant 8 dp above the keyboard rested
  48 dp above it) and `onLayout` reported the full height. Android 8-10 keeps
  the native reduction.
- Android: when the focused route changes, a focused input of the route left
  behind is blurred and its keyboard hidden (React Navigation behavior), so the
  keyboard no longer stays over a pushed screen or story viewer and the Back
  key reaches the activity. An input of the incoming route keeps its focus.

## 1.46.22 - 2026-11-01

Android keyboard avoidance fix on top of 1.46.21.

- Android: a `KeyboardAvoidingView` with `behavior` `height` or `padding`
  outside a modal measures its keyboard overlap from the bottom it had before
  giving the viewport up. Measured from the reduced bottom the overlap read 0,
  so the viewport was restored and reduced again on the next layout: the
  screen relaid out every frame while the keyboard was up (about 60 frames/s
  of idle work) and a button docked above the keyboard flickered behind it.

## 1.46.21 - 2026-11-01

Engine wrap measurement fix and iOS transparent modal presentation on top of 1.46.20 (includes #212).

- Engine: an item of a wrapping row (`flex-wrap`) measures its height at its
  own resolved width, as the line layout does. A fixed-width cell with a
  label that wraps to two lines was measured against the whole row (one
  line), so a vertical `ScrollView` holding the wrap ended one label short:
  the last line's labels stayed hidden under a footer and could not be
  scrolled into view.
- iOS (#212): a transparent modal opens and closes over the screen below (the
  route still presented modally stays out of the stack sync, the screen on
  display stays drawn until the navigation's transition runs, and a fading
  transparent modal's container is clear), so a story opened over the feed no
  longer shows the bare window background.

## 1.46.20 - 2026-11-01

Dialog modal layout like React Native and lower background memory on Android, on top of 1.46.19 (includes the iOS fixes of #209 and #210).

- Engine: a dialog `Modal`'s growing child (`flex: 1` / `flex-grow`), React
  Native's modal root such as a full-window backdrop or
  `KeyboardAvoidingView`, fills the window (width stretched, height grown)
  like React Native. It was laid out at its intrinsic width and centered, so
  apps needed `width: 100%` on it. Compact cards keep the centered contract.
- Android: a hidden app releases what only offscreen content holds: decoded
  images no view shows, parked list cells, recycled row pools, the PHP
  allocator's cached chunks and the native allocator's free pages. It runs
  5 s after `onStop` (cancelled on resume), because some devices never send
  `TRIM_MEMORY_UI_HIDDEN`, and on the UI_HIDDEN/background trim levels.
- iOS (#209): a cached video plays (the player gets a symlink named after the
  sniffed container), a video is ready on its first frame, and a panning
  `KeyboardAvoidingView` resting on the keyboard follows it natively.
- iOS (#210): Dynamic Type Larger Text reaches the app with React Native's
  per-category multipliers.

## 1.46.19 - 2026-11-01

Android modal keyboard fix on top of 1.46.18.

- Android: a dialog `Modal`'s child whose frame spans the whole modal (a
  full-window backdrop or `KeyboardAvoidingView`) fills the window. It was
  wrapped and centered, so with the keyboard up its padded content shrank
  and the sheet inside slid down by half the IME, under the keyboard.
- Android: a modal whose `KeyboardAvoidingView` (resize/padding) the engine
  lays out above the IME keeps `adjustNothing`; `adjustResize` shrank the
  window a second time (Android 14 and older, non edge-to-edge dialogs).

## 1.46.18 - 2026-11-01

Android keyboard, sheet and video follow-ups plus responsive signals, on top of 1.46.17.

- Android: a panning KeyboardAvoidingView (a chat composer) follows every
  IME animation frame natively: its residual translation is applied in
  `onProgress` and again when the trailing engine frame lands. It used to
  hide under the rising keyboard until the animation ended.
- Android: a bottom sheet's posted entrance keeps its offscreen start
  through relayouts that land before the slide; one frame was drawn open.
- Android: a video player reports ready once its first frame is on the
  surface (400 ms fallback), so a poster faded out on ready no longer
  reveals a black surface.
- Responsive (#206): window, insets and font-scale readers re-render only
  for the property they read, Material height class, `useFontScale()`
  clamp/scaled, `AdaptiveLayout::clamp()`, docs/responsive.md; Android lint
  clean on minSdk 26 (the root insets animation callback is set only on
  Android 11+, a crash on Android 8-10).

## 1.46.17 - 2026-11-01

Touch follow-ups, on top of 1.46.16.

- Android: a pending long press is cancelled once the finger travels more
  than 10 dp from the touch-down point (React Native Pressability
  deactivation distance). A quick horizontal swipe across a full-width row
  used to turn into a long press; it now presses on release.
- iOS: a zoomed native transform owns its pan, a double-tap surface never
  dims on press, a transition turned on with its first change animates it,
  and an animated scroll farther than two viewports glides only the last
  stretch (#203).

## 1.46.16 - 2026-11-01

Android text and sheet follow-ups, on top of 1.46.15.

- Android: `onTextLayout` measures the full text of a tail-truncated text
  view. It measured the copy shown on screen (already cut with the
  ellipsis), so a caption limited to two lines never reported `truncated`
  and its "more" affordance disappeared.
- Android: a bottom sheet is placed below the window before its posted
  entrance slide; its first frame was drawn at rest (a one-frame flash of
  the open sheet before it slid in).
- macOS CLIs are not attached to this release.

## 1.46.15 - 2026-10-31

Android rendering and scrolling follow-ups, on top of 1.46.14.

- Android: `overflow: hidden` clips the subtree to the container's box only
  (React Native semantics). The container no longer sets `clipChildren`,
  which also clipped every child to its own bounds and cut a descendant
  that overflows a smaller child (an animated tap effect past its
  Pressable was cut off mid-shape).
- Android: an animated scroll request more than two viewports away (scroll
  to top of a long list) jumps to one viewport from the target and glides
  only that last screen, instead of animating across every row
  (ScrollView-based lists and the recycler list).
- macOS CLIs are not attached to this release.

## 1.46.14 - 2026-10-31

Android sheet keyboard, zoom and camera follow-ups, on top of 1.46.13.

- Android: an interactive BottomSheet over the IME rises to the safe top
  and shrinks so its footer stays above the keyboard (gorhom `interactive`);
  a KeyboardAvoidingView that is the sheet's root no longer resets that lift.
- Android: while a native transform shows its content zoomed in (scale above
  the identity snap), a drag over it pans the content for the whole touch:
  a navigator's swipe-back or a pager never intercepts it. At scale 1
  nothing changes.
- Android: a custom view's native event closes only an engine-local Modal
  ancestor (iOS parity); a camera inside an app Modal no longer dismisses it
  when it becomes ready.
- macOS CLIs are not attached to this release.

## 1.46.13 - 2026-10-31

Android glide, modal and press follow-ups, on top of 1.46.12.

- Android: resetting `contentOffsetAnimationMs` no longer cuts a page glide
  that is already running; re-requesting the glide target keeps it (the
  Android twin of the 1.46.12 iOS fix).
- Modal: `navigationBarColor` (extension property 1010) paints the modal
  window's navigation bar with that colour, no system scrim, buttons by
  contrast. Android only; iOS has no navigation bar.
- Android: a modal opening without autoFocus never focuses an input, so no
  caret blinks without a keyboard; the modal container holds the idle focus.
- Android: a Pressable that also takes a double tap shows no press dimming
  or ripple (each tap of the double tap flashed it).
- Android: a transition (and its animate-changes switch) turned on in the
  same commit as the property it animates is applied first, so that first
  change animates (the first double-tap zoom jumped).

## 1.46.12 - 2026-10-31

iOS keyboard and pager glide follow-ups, on top of 1.46.11.

- iOS keyboard: a list whose first layout response to the keyboard arrives
  late eases in with the keyboard's curve instead of jumping.
- iOS: resetting `contentOffsetAnimationMs` no longer snaps a page glide
  that is already running. `PamOffsetGlideTests`.

## 1.46.11 - 2026-10-31

Android gestures and keyboard, list content insets, navigation insets and
encoder memory, on top of 1.46.10.

- Pressable: `pressedBackgroundColor` paints the pressed state natively
  (extension property 1008), with no PHP round trip per touch.
- Drag: `Drag::follow()` takes a proportional factor, so a dragged view can
  follow the finger at a fraction of its travel (Android).
- `KeyboardProgress` (extension property 1009): a native IME driver that
  binds a view's translation to the keyboard's live progress on Android.
- VirtualizedList and Scroll apply `paddingTop`/`paddingBottom` as native
  scroll content padding (Android and iOS) while preserving keyed anchors;
  the last row clears the padding at the end of the list.
- Android navigation insets: when the window reports no bottom inset while
  a navigation bar is present, a 48 dp fallback keeps content clear of it.
- BottomSheet follows intermediate IME insets while the keyboard closes.
- TreeEncoder: the integer encoding memo is bounded to recurring small
  values, so long navigation sessions no longer grow it without limit.
- iOS declares extension properties 1008 and 1009 (protocol parity).

## 1.46.10 - 2026-10-30

iOS keyboard, cube pager, media and layout follow-ups to the 1.46.9 iOS port, on top of 1.46.9.

- iOS keyboard: every commit made while the keyboard moves (and up to 1 s
  after it settles) follows the keyboard's curve for the rest of its
  animation, not only the first one; keyboard frames animate for the whole
  keyboard animation.
- iOS cube pager: faces follow every content offset (a programmatic jump or
  the last glide step no longer leaves them turned); a view with a 3D layer
  transform is laid out through bounds/center, never frame, so a face laid
  out mid-turn rests without a shift; the pager turns the pages of a
  wrapper content row (the widest child wider than the viewport), like
  Android; a glide's clock starts at its first drawn step.
- iOS: a requested scroll offset applies as soon as its content size
  arrives.
- iOS media: memory-cache hits and their decode leave the main thread; a
  pager gliding to a page creates its players after the glide.
- iOS media: a released player is paused, emptied and freed on a
  background queue after its loading is cancelled; the main thread never
  waits on an item still loading over the network. `PamMediaRetireTests`.
- iOS list trace: decelerating reads `fling` (UIScrollView keeps
  `isDragging` through it) and changes made inside an animation (keyboard
  follow) read `anim`; with the trace on, `PamGlide` lines log every
  `contentOffset` request and glide stall (debug builds).
- iOS: a list opened at its end whose rows still fit keeps following its
  end over the key anchor.

## 1.46.9 - 2026-10-30

iOS port of the Android list, keyboard, media and Pressable guarantees, iOS bubble borders and cube pager glide, Android document paint order and keyboardDismissMode on lists, on top of 1.46.8.

- Android: siblings paint in document order with `zIndex` respected, like
  React Native and iOS. A native `elevation` keeps its shadow but no longer
  lifts the view above its later siblings; a view raised only to keep that
  order casts no shadow. `PamPaintOrderTest`,
  `PamZIndexHostInstrumentedTest`.
- `keyboardDismissMode` (`on-drag` / `interactive`) applies to
  `VirtualizedList`, `FlatList` and `SectionList` too. On Android a user drag
  that scrolls the list closes the keyboard; nothing changes unless the
  template sets it.
- iOS virtual lists follow the native scrolling guarantees: a
  `scrollRequest` committed during the user's drag or fling is dropped
  unless the user asked for it (press, long press or submit since the
  gesture began); rows inserted, removed or re-measured above the viewport
  keep a row on screen at its pixel offset by key (older pages, rows
  prepended after a leading header/loader row, a partly hidden top row that
  grew at rest), and a list resting at its end keeps following it; window
  reports carry the row count and a released fling's path to its landing
  screen (UIScrollView's projected target); `endReached` counts the
  projected fling. `PamListNativeScrollTests`.
- iOS keyboard: frames laid out for a new root keyboard inset animate with
  the keyboard's own duration and curve, so content above it moves with the
  keyboard instead of jumping to the end state.
- iOS MediaPlayer `autoPlayVisible` / `autoPlayGroup` (1006/1007) decided
  natively like Android; videos in scrolling (not paged) lists prepare once
  on screen outside a fling. `PamVisibleAutoplayTests`.
- iOS borders with mixed corner radii (a chat bubble with one tight corner)
  draw one ring that follows each radius; per-side colors split at the
  miter lines (corners had no stroke and straight sides overshot them).
- iOS `contentOffsetAnimationMs`: the same target committed again while the
  glide runs keeps it (a pager re-rendered every frame crept and stalled
  between pages).
- iOS debug builds: `PAM_LIST_TRACE=1` (or the `PamListTrace` user default)
  logs each list frame's row motion like Android's `PamListTrace`.
- iOS Pressable: a nested Pressable without `onLongPress` lends the long
  press to the nearest enclosing Pressable that has one (never across a
  scroll view or list), with that receiver's `delayLongPress`; the nested
  press is cancelled. A nested Pressable with its own `onLongPress` keeps
  it. `PamNestedLongPressTests`.
- iOS shared elements between a screen and a `<Modal>` component, like
  Android: opening flies every tag on screen below into the Modal and closing
  (`visible` false or unmounted) flies them home, with the Modal fading in
  step; an unmounted Modal fades a cover of its background under the flights.
  `launchOnTap()` hand-off to a Modal stays Android-only.
  `PamModalSharedTransitionTests`.

## 1.46.8 - 2026-10-29

Runtime batch FIFO fix (intermittent "cannot contain children"), nested Pressable long press, RN tail truncation and subpixel styled text on top of 1.46.7.

- Android: engine batches are delivered in FIFO order, including after an
  interaction. Sending each batch to the front of the queue reversed pending
  patches and could attach children before their parent was created
  (`Node ... cannot contain children`). The immediate flush of an
  interaction's response stays, after the earlier batches.
- Android Pressable: a nested Pressable without `onLongPress` lends the long
  press to the nearest enclosing Pressable that has one (never across a
  scroll view or list), like React Native, using that receiver's
  `delayLongPress`. The nested press is cancelled, so its `onPress` does not
  fire on release. Before, the inner Pressable kept the gesture and the long
  press was lost (e.g. a play button inside a long-pressable card).
- Android text with `numberOfLines` and the tail ellipsis is cut exactly
  where React Native 0.85.3's TextLayoutManager lays it out (StaticLayout,
  maxLines, TruncateAt.END at the floor of the available width) and shown as
  that copy, re-cut when the text or its paint changes at an unchanged size.
  Frames and ink x are unchanged.
- Android styled text (family, weight, italic or font features) measures
  and draws with subpixel advances like React Native's CustomStyleSpan;
  unstyled text stays hinted.

## 1.46.7 - 2026-10-29

Keyboard follow, native visible autoplay (extension props 1006/1007) and list seam fix on top of 1.46.6.

- Android keyboard: the root follows every frame of the IME show/hide
  animation (engine viewport and layout), so content above the keyboard
  moves with it in one motion instead of jumping to the end state; keyboard
  visibility observers see a closing keyboard hidden from its first frame and
  an opening one once it is up (keyboardWillHide / keyboardDidShow). A list
  resting at its end pins its newest row in the same layout pass as a
  resize (no one-frame lag). PamKeyboardFollowTest.
- Android virtual lists: a cell root without margins fills its slot (a 1 px
  seam showed between rows); the cumulative row snap of f9437e1b is
  reverted (it moved chat rows 1-2 px against React Native).
  PamListPixelSnapTest.
- Android virtual lists snap rows like Yoga: a row spans round(start) ..
  round(start + extent) of the running offset instead of rounding each
  height alone (rows drifted 1-2 px and left a 1 px hairline between
  cells). Kept rows keep their sub-pixel phase, so rows joining above or
  below never resize the rows shown; a cell root without margins fills its
  snapped slot. PamListPixelSnapTest.

- MediaPlayer `autoPlayVisible` / `autoPlayGroup` (extension properties 1006
  and 1007, `MediaPlayer::autoPlayWhenVisible()`): Android plays a video while
  at least that share of it shows and its list is at rest, one per group and
  list, pausing below `fraction - 0.2` and releasing the decoder 1.5 s later;
  positions resume per source. No PHP round-trip for autoplay changes.
  PamAutoplayPolicyTest (JVM), PamVisibleAutoplayInstrumentedTest.

## 1.46.6 - 2026-10-29

RN layout/text parity and Android list/media fixes on top of 1.46.5, no protocol change.

- Layout: a stretched flex item is bounded by its own min/max cross size
  like Yoga, so a `max-width` child of a column (View or Text) wraps its
  text at that width instead of the column's.
- Android `Input` font sizes are whole (ceiled) pixels like React Native's
  TextInput (15sp at 2.625 draws at 40 px, not 39.375).
- Android text: `numberOfLines="1"` lays the text out as one unwrapped line
  (horizontally scrolling TextView, no input or marquee change), so the tail
  ellipsis cuts mid-word like React Native ("hoje à…") instead of breaking
  at the last word first and dropping text that fits ("hoje …"). Head and
  middle ellipsize modes now work on single lines too.
- Android media in scrolling (not paged) lists prepares its player when the
  view shows on screen and the list is not flinging, instead of when the row
  is bound ahead of the viewport (S23 feed: PSS 389 -> 310 MB, p99 32 -> 23 ms,
  janky 3.84% -> 2.57%). Pagers (reels) keep preparing their next page.
- Android media: a player lets go of its video surface on its own thread
  before the surface (and texture) is released, and its owner thread
  outlives the release by 3 s, so a codec still starting never writes into
  an abandoned queue (CodecException, "flush() ... at Released state") and
  late codec events never hit a dead thread. PamMediaChurnInstrumentedTest.

- Android lists: a page landing above the rows on screen (older history)
  never moves or rebuilds them: window reports made before the rows changed
  are recognized (`@first,last,rows`) and ignored, a full rebind keeps the
  first visible row by id, and the row-index anchor (for placeholder runs)
  no longer applies to single rows (it jumped by the rows that joined).
- Android: during a fling, windowed lists ask for rows three screens ahead.

- `windowSize` lists follow their rows by key when rows join or leave
  before the window (an older page above a conversation): the rows on screen
  stay built instead of being released and replaced (a visible swap/jump).
- Android: media players run under a manifest-declared `media` attribution
  tag (Samsung logged an AppOps "attributionTag not declared" error per
  playback). Debug builds: `setprop log.tag.PamCellPerf DEBUG` profiles each
  list cell bind (create, attach, properties per key, events, layout).

- `windowSize` lists: a row released by the window keeps its native node
  (its placeholder takes the row's root kind), so the list keeps its anchor
  and pixel position; a list opened with `initialScrollIndex` past its end
  plans its first window around the end.
- Android virtual lists: a scroll to a cell anchors on that cell (estimated
  placeholder heights above it no longer move the target away); a windowed
  list keeps a visible single row in place when rows join above it (the row
  index anchor used to jump by those rows).

- Navigation focus follows the first mount: a screen opened through
  `Route::navigate()` (or any router entry) now gets
  `NavigationLifecycleAware::navigationFocused()` after `setup()` and
  `onMounted()`, then its `onFocus()` hooks, as in Vue/React Navigation.
  Previously `navigationFocused()` ran before the first render, so a focus
  handler using something `setup()` created saw it unset. Blur, back,
  kept-alive, modal and tab ordering are unchanged; a screen left before its
  first mount gets neither focus nor blur.

- Windowed virtual lists opened with `initialScrollIndex` past the last row
  (a conversation opening at its newest message) materialize their last rows
  instead of the first 48 (PHP and the Android/iOS native encoder).

- Android: a virtual list row re-measured while the list rests keeps the
  first fully visible row at its pixel offset (a partly hidden top row that
  grew used to push every row on screen).

- Android debug builds: `adb shell setprop log.tag.PamListTrace DEBUG` logs
  each drawn frame's visual row motion of virtual lists (`dy`, rows in common,
  scroll state), a recording-free way to prove there are no jumps or snaps.

- Virtual lists (Android): a `scrollRequest` committed while the user's own
  drag or fling moves the list is dropped unless the user asked for it (a
  press, long press or submit since the gesture began, e.g. send or "jump to
  latest"). Anchor-style requests issued while a window shifted cut flings
  short and jumped the list; run after the fling they snapped it at rest.
- Android: rows prepended right below a leading row on screen (a header, a
  "loading older" row) keep the first row after them at its pixel offset,
  like any prepend above the viewport (RecyclerView kept the header and
  pushed the content down). New docs section "Native scrolling guarantees of
  long lists", PHP test `list_native_scroll.php`, Android
  `PamListNativeScrollInstrumentedTest` and `PamHeadInsertAnchorTest`.
- Android: the per-frame "Received a PHP render frame" log is verbose and
  compiled out of release builds (NDEBUG); debug `PamNativePerf` lines now
  show each commit's own kind and sizes (`frame=`, `frameIn=`, `frameOut=`)
  next to the engine totals (`totalFull=`, `totalPatch=`, `totalInBytes=`),
  which used to read like per-frame values.
- Shared elements between a screen and a `<Modal>` (the component, not a
  route), with the same `shared` tag and no app code: opening the Modal flies
  every tag on screen below into it, and closing it (`visible` false or
  unmounted) flies its tags home to the instance they came from. Media reuse
  the decoded picture and morph frame, crop and radius; a `launchOnTap()`
  flight is handed to the Modal the tap opened; a view released by
  `Drag::holdAt(...)` flies home from where it was let go. The Modal fades in
  step with the flights, an unmounted Modal keeps its window (untouchable)
  until they land, and a Modal over a Modal pairs with the one below
  (Android; iOS keeps the Modal animation for now).
- A shared element flies home to the instance it left from while that
  instance is still on screen, even when the last touch was elsewhere (a close
  button), and the touch that picks among repeated tags is tracked on screen
  coordinates across windows.

## 1.46.5 - 2026-10-28

Shared element fixes and instant launch on top of 1.46.4, no protocol change.

- Shared elements: a destination whose media is not drawn yet (a video before
  its poster or first frame, an image still decoding) keeps the picture that
  flew in as its placeholder until its own media draws, with no time limit,
  instead of the flight disappearing after 0.7 s over a black frame
  (Android, iOS).
- Shared elements: `SharedTransitionStyle::launchOnTap()` on a tapped
  element (a thumbnail) starts its flight on the tap itself, natively, in the
  next frame: toward the media contain-fit on the whole screen over a fading
  backdrop, before the app has handled the press. The pushed route takes the
  flight over (it continues from where it is to the real frame, and the route
  fade continues from the backdrop); with no route it flies back home
  (Android, iOS).
- Android: a scroll view applies its requested initial offset in its first
  layout, so a pager opened on page N draws (and is measured on) page N before
  the first frame, instead of page 0 for one frame.
- Shared elements: when one tag is on screen more than once (an author's
  avatar on several posts), the instance under the finger that opened the
  route flies, and the flight home lands on it (Android, iOS).

## 1.46.4 - 2026-10-28

One fix on top of 1.46.3, no protocol change.

- Android: a motion program on a view that is not laid out yet starts on its
  first pre-draw instead of a posted runnable, so entrance initial values
  (opacity 0, offset) apply on that frame; the posted start ran after the
  first draw and flashed the end state for one frame (list rows entering).

## 1.46.3 - 2026-10-28

Real shared elements on top of 1.46.2, no protocol change (core and extension identifiers as in 1.46.2; the shared tag and style use the existing core keys).

- Shared elements: any element takes a `shared` tag in templates
  (`sharedStyle` for its motion). Media flights reuse the decoded image or
  the current video frame and morph frame, crop (cover to contain) and corner
  radius (also of a rounded clipping parent); only elements on screen on both
  routes fly, otherwise the route transition runs alone. The top route's
  style wins and `SharedTransitionStyle::returning()` sets the curve home
  (`SharedTransitionEasing::EaseIn`); springs are physical (damping ratio,
  stiffness, mass). With `Fade` only the top route fades, in step with the
  flights; a `TransparentModal` + `Fade` route flies on iOS too (custom
  presentation). Predictive back / edge swipe drive the flights (Android, iOS).
- A pop animates with the transition of the route being removed (React
  Navigation), not the screen below's.
- `Drag::holdAt(...)`: a release toward those snaps keeps the view where the
  finger let go and reports the settle at once (drag to dismiss into a shared
  element flight). Drag drivers resolve `nativeRef`s on the whole screen when
  the detector does not contain them.

## 1.46.2 - 2026-10-28

Fixes and one addition on top of 1.46.1, no protocol change (core and extension identifiers as in 1.46.1).

- `Image::prefetch()` accepts packaged `asset://` images: each is decoded once
  per process at full resolution, off the UI thread, and kept (a GPU bitmap on
  Android 9+; at most 8 images / 48 MiB, dropped on a critical memory trim or
  iOS memory warning). An Image with that exact source then paints in the
  frame that binds it, before layout, with no decode, cache-size match or
  fade, and a theme switch between two preloaded sources only swaps the
  bitmap (Android, iOS). Use it for a screen background that must be there in
  the first frame of a push.
- Lists (Android): a list opened at its end (`initialScrollIndex`) that the
  reader scrolled away from is no longer pulled back to the end when a row
  re-measures (an image finished loading), its viewport resizes or rows land;
  nothing re-pins a list while it is dragged or flung, and a list scrolled back
  to its end follows it again. Previously `followEndOnResize` treated every
  list opened at its end as still resting there, so a long chat timeline
  snapped back to the bottom while the reader scrolled up.
- Scroll phases (`on:scrollBeginDrag`, `on:scrollEndDrag`,
  `on:momentumScrollEnd`) carry RN's `contentSize`/`layoutMeasurement` as
  `ScrollPhaseEvent::$contentWidth`/`$contentHeight`/`$layoutWidth`/
  `$layoutHeight`, and `ScrollPhaseEvent::distanceFromEnd()` tells how far the
  viewport is from the content's end (Android, iOS).

## 1.46.1 - 2026-10-28

Fixes on top of 1.46.0, no protocol change (core and extension identifiers as in 1.46.0).

- Android Back: a Back that never drags (the Back key, which on Android 15+
  also starts a predictive back) moves no route. Routes are prepared on the
  first progress past 0, so a Back the app consumes through
  `Navigator::interceptSystemBack()` (closing a GIF or emoji panel) changes
  nothing on screen instead of flickering the route, and one that pops plays
  its normal transition, like React Navigation with a consuming BackHandler.
- `TapEffect::layer()`: a tap effect can animate more than one layer. Each
  extra program plays on the anchor's next child alongside the first (Android,
  iOS; the protocol string carries one `pam-motion` program per layer).

## 1.46.0 - 2026-10-28

Core slimming: optional native capabilities move to plugins, the core keeps
the runtime, protocol, renderer/layout, primitives, navigation, state, basic
HTTP, gestures/accessibility, storage and the generic hooks plugins need.
Includes everything since 1.45.1.

### Upgrade notes

The core no longer ships these APIs. Each old class name still works in
1.46 as a deprecated alias of the plugin class, but only when the plugin is
installed; without it, the first use throws `PluginException` naming the
package. Add the plugin and switch to the new namespace before 1.47, which
removes the aliases. Plugin versions below are the first ones built for
`pushinbr/pam-native ^1.46`.

| Old core API (`Pam\Native\…`) | New class | Install |
| --- | --- | --- |
| `System\Location`, `LocationError`, `LocationPosition`, `LocationServicesResult` | `Pam\Native\Location\*` | `composer require pushinbr/pam-native-location:^0.1` |
| `System\Contacts`, `Contact`, `System\Sms` | `Pam\Native\Contacts\*` | `composer require pushinbr/pam-native-contacts:^0.1` |
| `System\Sensors`, `SensorReading`, `SensorType` | `Pam\Native\Sensors\*` | `composer require pushinbr/pam-native-sensors:^0.1` |
| `System\AudioRecorder`, `AudioRecording`, `AudioRecordingProgress` | `Pam\Native\Audio\*` | `composer require pushinbr/pam-native-audio:^0.3` |
| `System\ImageEditor`, `ImageCropRatio`, `ImageFilterType`, `ImageTextLayerStyle` | `Pam\Native\MediaEditor\*` | `composer require pushinbr/pam-native-media-editor:^0.5.1` |
| `System\MediaLibrary`, `System\MediaCapture`, `System\ViewCapture`, `MediaAsset`, `MediaAssetPage`, `MediaAlbum`, `CapturedImage`, `CaptureType`, `ImageCaptureFormat` | `Pam\Native\Media\*` | `composer require pushinbr/pam-native-media:^0.7` |
| `System\Biometrics`, `BiometricKind`, `BiometricError` | `Pam\Native\Auth\*` (`System\Biometrics` → `Auth\LegacyBiometrics`) | `composer require pushinbr/pam-native-auth:^0.4.1` |
| `System\Notifications`, `System\PushNotifications`, `PushMessage`, `PushToken`, `PushProvider`, `PushEventType`, `NotificationImportance`, `Notifications\*` (`ConversationNotification`, `NotificationAction`, `NotificationActionType`, `NotificationCredentials`, `Person`, `PushRendering`, `PushRenderingRule`, `ActionEndpoint`, `ReplyFailures`) | `Pam\Native\Notifications\*` (the `Notifications\*` value types → `Notifications\Contracts\*`) | `composer require pushinbr/pam-native-notifications:^0.1.2` |
| `System\IncomingShares`, `IncomingShare` | `Pam\Native\ShareExtension\*` | `composer require pushinbr/pam-native-share-extension:^0.4.1` |
| `UI\WebView` | `Pam\Native\WebView\WebView` | `composer require pushinbr/pam-native-webview:^0.1.1` |

- The native side moves with the PHP classes: permissions, manifest entries,
  Gradle/Swift dependencies (Play Services Location, CameraX/Media3,
  biometric, WebKit, Contacts, CoreMotion…) now come only from the
  installed plugins, so an app that does not use them builds smaller.
- `NativeOperation::SensorRead` (19) and the WebView `NodeKind` stay
  reserved in the protocol and answer a failure that names the plugin.
- No protocol change: core PropKeys, events and extension identifiers are
  as in 1.45.1 (`protocol=` marker unchanged).

### Moved to plugins

- Wave two: notifications, incoming shares, biometrics, media library/system
  capture/view capture, and WebView move to optional plugins. Deprecated
  `MovedToPlugin` PHP aliases remain until 1.47; `suggest` lists their packages.
- Generic plugin hooks: activity intents/foreground/reload, permission and
  native-ref hosts, PHP runtime reset/route focus, reserved-node property/event
  delegation. The WebView NodeKind stays reserved and delegates to its plugin.
- iOS keeps push-provider/delegate hooks and photo-URI helpers used by basic
  Image/MediaPlayer/Files; optional notification presentation leaves the core.

- Core slimming (the core keeps only runtime, protocol, renderer/layout,
  primitives, navigation, state, basic HTTP, gestures/a11y, storage and the
  generic hooks plugins need). Moved to plugins, each with its native
  module, permissions and dependencies:
  - `System\Location` and `LocationError`/`LocationPosition`/
    `LocationServicesResult` → `pushinbr/pam-native-location`
    (`Pam\Native\Location\*`). Play Services Location and the location
    permissions leave the core Android build.
  - `System\Contacts`, `Contact` and `System\Sms` →
    `pushinbr/pam-native-contacts` (`Pam\Native\Contacts\*`); the
    contacts permission leaves the core manifest.
  - `System\Sensors`, `SensorReading`, `SensorType` →
    `pushinbr/pam-native-sensors` (`Pam\Native\Sensors\*`); the core
    `NativeOperation::SensorRead` (19) stays reserved and answers a failure
    that names the plugin.
  - `System\AudioRecorder`, `AudioRecording`, `AudioRecordingProgress` →
    `pushinbr/pam-native-audio` (`Pam\Native\Audio\*`).
  - `System\ImageEditor`, `ImageCropRatio`, `ImageFilterType`,
    `ImageTextLayerStyle` → the media editor plugin
    (`Pam\Native\MediaEditor\*`).
  Migration: every old class name is a deprecated shim for 1.46 only. With
  the plugin installed it is an alias of the plugin class (same class, so
  `instanceof`, enum cases and type hints keep working); without it the
  autoload throws `PluginException` with the exact `composer require`. The
  plugins are listed under `suggest`. The shims are removed in 1.47.
- Plugin API (generic hooks the moved modules need): `WatchChannel`
  (bounded watch/next/stop channel) moves to the Android plugin API and is
  public on iOS; Android `ActivityResultHost` (implemented by the PAM
  activity) lets a plugin module start a system screen and get its result.
- iOS plugin API: `PamMediaDiskCache.shared.data(source:stableKey:maxAgeMs:completion:)`
  and `PamPrivateFilePath.resolve(root:path:)` are public, so the
  notifications plugin (a separate Swift module) reads conversation avatars
  from the image cache and the private files directory. Before, the moved
  plugin did not compile on iOS.

### Fixes

- Android Back: a predictive back (Android 15+ also starts one for the
  Back key) that the app consumes through `Navigator::interceptSystemBack()`
  no longer leaves the screen. The released gesture waits for the next
  committed frame: a pop completes it, and without one it settles back
  (1 s safety timeout). Before, the stack host slid the route away while
  PHP kept it, so closing a panel with Back looked like leaving the screen.
- Android text: font size, line height and letter spacing convert like
  React Native's `PixelUtil.toPixelFromSP`, through Android 14's non-linear
  font scale (`TypedValue.applyDimension(SP)`); an app text scale applies
  to the style first, as RN's StyleSheet patch does. At an OS scale of 1.3
  a 20 dp line height is 23.6 dp instead of 26 dp, so multiline text is no
  longer taller than in RN. iOS already scales `lineHeight` linearly like
  RN (`RCTTextAttributes`). A text with no colour is opaque (RN draws
  black): the light theme's 87 % primary colour faded colour emoji.
- Automatic safe area: a vertical pager (a `pagingEnabled` list or scroll)
  is full-bleed like React Native and Android. The screen container is no
  longer padded 62/34 pt around it, which shrank the pager below the window
  while each page stayed one window tall and clipped the bottom chrome of
  every page.

## 1.45.1 - 2026-10-28

Fixes on top of 1.45.0, no protocol change (core and extension identifiers as in 1.45.0).

- Lazy list rows: presses inside a row of a windowed list reach their
  handlers after the window moves. A row brought back through the compiled
  fast path no longer resets its owner's active instances (which released
  every other row on screen), and a row component that leaves the window
  drops its cached element on unmount, so it renders anew (with live
  handlers) when it comes back.
- iOS VirtualizedList: the bottom padding extends the scrollable content
  past the last row (React Native `contentContainerStyle`, Android
  `clipToPadding=false`), so a list padded to clear floating buttons no
  longer ends under them.
- Image `blurRadius`: σ is authored in view points and now follows the
  drawn scale (Android multiplied it by the density as well), and an image
  with a translucent border blurs into transparency instead of clamping, so
  a glyph used as its own shadow no longer becomes a translucent square.

- Signals: every watcher, computed value and effect of a signal sees every
  change. `Signal::set()` and `ComputedSignal` iterated their live observer
  `WeakMap` while each effect detached and re-attached itself on re-run,
  which moved it in the map and skipped the next observer: with two or more
  watchers each one missed about half of the changes (`useResource` readers
  and `key:` on a shared signal, `computed` chains, globals, composables).
  Observers are now notified from a snapshot; one disposed earlier in the
  same change is skipped. `batch()` still coalesces the render request, and
  an effect still never re-enters itself.
- `useResource()`: `initial:` shows synchronous data at once (stale, refreshed
  behind it); `cache: ['store' => $adapter]` reads and writes an app's own
  cache instead of a second copy; `onSettled()` and `onPage()` events;
  `manual: true` never loads by itself, only on `load()` / `reload()`.

- Android navigation: a transition or back gesture never leaves a route
  faded, moved or scaled. Every exit path restores the routes it touched:
  finished, released early, cancelled, interrupted by another navigation
  (also while the gesture settles), the window hidden (app sent to the
  background) and the host detached. A navigation that arrived during a back
  drag left the route below at the gesture's 0.82–1 alpha, so the whole
  screen stayed ~8% darker until a relaunch. A touch only starts the gesture
  once it moves past the touch slop along the gesture axis: a tap or a
  vertical scroll on a full-screen-gesture route no longer makes the route
  below visible and active, nor fires `onGestureStart`.
- Navigator: the back gesture is enabled only when the stack has a route to
  go back to. On a stack's root, an edge swipe uncovered the screen mounted
  below it by `prewarm()` (or kept alive) and left it on screen with nothing
  popped.
- Android `ViewRef::blur()` moves focus off the input: the window's decor
  view gives focus to its descendants first, so parking focus on it handed
  it straight back to the first input.

## 1.45.0 - 2026-10-28

Architecture v2, the extension protocol table and the Android/iOS parity
fixes ship together. Everything is backward compatible: the APIs that
architecture v2 replaces (`routes.json`, `Routing\Route::stack()`,
`Routing\Navigation`, `RouteTarget`, direct `Navigator` use, `mount()` with
`own()`, `effects()`/`watchers()`, `initialState()`) are `@deprecated` and keep
working; the core protocol identifiers do not change. Upgrade notes:

- `Component` no longer declares an empty `setup()`, so a component can declare
  `setup()` with typed route parameters. A `setup(): void` override keeps
  working; only a `parent::setup()` call on the old no-op hook has to go.
- A host that exports a renderer contract makes the PHP SDK refuse an
  incompatible ABI or protocol at boot; hosts without one keep working with
  core identifiers.
- The Android renderer archive carries its engine marker
  (`target/pam-native-engine-version`: version, `protocol=` and `engine=`).
  `pam-native` installs a release engine only when its engine sources match
  the local ones and records `engine=` in the installed marker.

- iOS `<Switch checked>`: the switch follows `checked` (sent by the template
  Switch and `Toggle::make`), like the Android Switch. It only reached the
  accessibility state, so every template switch stayed visually off (a
  real-world app's "send in original quality" row said on next to an off
  switch).

- iOS `followEndOnResize` (extension property 1001, on by default): a
  VirtualizedList opened at its end (`initialScrollIndex`) or scrolled there
  keeps its end visible when its viewport shrinks, even while all of its rows
  still fit, as on Android. A real-world app's chat timeline hid its newest
  messages behind the composer when the keyboard opened. Inverted lists are
  left alone, and `followEndOnResize=false` turns the behaviour off.

### Protocol

- `MediaPlayer idleSurface` (extension property `1004`, Android and iOS):
  while true the player, decoder and cache work are released and the poster
  covers the view, but the view and its empty video surface stay mounted.
  A list cell that plays again, such as a vertical pager neighbour, reuses
  that surface instead of building a new video view. In a real-world app's
  video pager, creating that view cost ~15 ms of a settle frame on a
  Galaxy S10. An idle view never prepares a source, also when it is first
  created, and gives its surface buffers back in the background. Only apps
  that set it send `1004`, so renderers without it keep working. The Android
  renderer's property switch also covers the reserved `1001`–`1003`, which
  it did not compile without.

- ScrollView `pageTransform` (`ScrollPageTransform::Cube`, template
  `pageTransform="cube"`, extension property `1002`): a horizontal paging
  ScrollView turns its pages like a cube (Instagram stories): each page
  rotates up to 90° around the edge it shares with its neighbour, with
  perspective 2.4× the page width, and darkens up to 55% while it turns away.
  Android (`rotationY`/`cameraDistance`/foreground shade) and iOS
  (`CATransform3D` with `m34`, shade sublayer) apply it from the scroll offset
  on the UI thread, only while the offset changes; pages off-screen are reset.
- ScrollView `contentOffsetAnimationMs` (`Scroll::contentOffsetAnimation()`,
  extension property `1005`): a changed `contentOffset` glides there in that
  time (ease-in-out, like RN `withTiming`) instead of jumping, one offset per
  frame (Android `ValueAnimator`, iOS `CADisplayLink`), so scroll listeners
  and `pageTransform` run during it and the requested offset stays the
  source of truth. The first offset after mount still jumps; a finger down
  completes the glide at once (a pager never rests between pages). Property `1004` (`MediaIdleSurface`) is declared on every
  layer to keep the extension table contiguous; its behaviour comes with its
  own change.
- MediaPlayer `startBufferMs` (template `startBufferMs="350"`, extension
  property `1003`): playback starts once that much media is buffered, like
  ExoPlayer `bufferForPlaybackMs` (and resumes after a stall at twice that,
  capped by the ExoPlayer default). Android plays such a player through
  ExoPlayer; iOS waits on `loadedTimeRanges` (KVO, no polling) and reports
  the wait as buffering.
- TapEffect `origin` (`Touch`, `Center`, `Anchor`), `trigger` (`DoubleTap`,
  `Tap`) and `armed`. `TapEffect::pop($ref)` plays a squash-and-spring on the
  anchor in place on a single tap, on the UI thread before PHP hears the
  press, for like/save toggles; `armed(false)` silences it, and
  `unlessSelected()` silences it while the Pressable is `accessibilitySelected`
  (a toggle that is already on), so the effect string never changes between
  renders and a toggle patches one flag. The double-tap heart keeps its
  encoding.
- iOS MediaPlayer: `autoPlay=false` on a ready player called the POSIX
  `pause()` (suspending the main thread until a signal) instead of pausing the
  player; it now pauses the AVPlayer.

- Template event handlers are inferred pure, with no opt-in: a handler method
  whose body (and the same-class methods it calls) reads no static or global
  state, creates no objects and calls no services, running on a component
  whose state holds no objects, skips its component's render when the state
  snapshot did not change (React: no state change, no render). Development
  builds render anyway and compare; a handler whose skipped render would have
  changed the tree gets a `PamNativePurity` warning and stays impure for the
  session. `#[PureHandler]` still forces purity.
- Lazy list rows built by the encoder after their owner rendered stay mounted
  in later passes when the owner is nested (its ancestors' cached descendant
  lists were stale: a pass that rendered nothing unmounted the rows and lost
  their state).
- `LazyRows::shown()` (tests and dev tools): a lazy list's rows as sent,
  built rows and placeholders.
- Protocol: the core identifier tables are closed (properties `1`–`543`,
  events `1`–`80`), and new identifiers go to an extension table that starts
  at `1001`. Extension IDs use the existing `u16` property field, so frames
  and golden bytes do not change. Android and iOS hosts export a renderer
  contract (`PAM_RENDERER_CONTRACT`: ABI, protocol range, highest core and
  extension IDs). The PHP SDK checks it at boot, refusing an incompatible
  ABI or protocol before the first frame. It also checks it while encoding,
  and throws `ProtocolMismatchException` with the property or event name
  instead of sending an ID the renderer would reject or ignore. Hosts that
  export no contract keep working with apps that use only core IDs.
  Properties `1001` (`ListFollowEndOnResize`), `1002` (`ScrollPageTransform`)
  and `1003` (`MediaStartBufferMs`) are reserved as constants on every layer;
  their behaviour is not part of this change. The parity gate now checks the
  extension constants, both tables' sequences and the iOS contract ceilings.
  See `docs/protocol-extension-table.md`.

- PHP heap no longer grows over a session. `TreeEncoder` kept the identity
  memo (`identityIds`, `idIdentities`, `childPaths`) of every node ever
  encoded, so each route instance, keyed row or sheet stayed for the life of
  the process (a real-world app: +1.75 MB per navigation cycle, "Allowed
  memory size of 134217728 bytes exhausted (while running Runtime::flush)"
  after ~45 min).
  Removed nodes are forgotten (ids are XXH3 of the identity, so a node that
  comes back gets the same id). A retained element (remembered screen,
  memoized row) shown under new paths kept one encoded subtree per path ever
  used; only the 2 newest are kept. A `mount()` that throws releases what it
  already owned (subscriptions, listeners, timers), so retried error-boundary
  renders no longer stack listeners. Regression test: `tests/memory_bounds.php`.
- Between frames, a PHP heap above 75% of `memory_limit` runs the cycle
  collector at once and logs one warning. Android sets `memory_limit` from
  device RAM as a safety net (128M; 192M from 3.5 GB; 256M from 6 GB;
  `PAM_NATIVE_MEMORY_LIMIT` overrides it). A growing heap is still a leak.
- Android runtime: after an idle cycle collection, free Zend MM chunks are
  returned to the system once more than 8 MB of the PHP heap is unused (iOS
  bridge parity). A render peak no longer leaves its pages in the process
  PSS for the rest of the session.
- Android: one invalid prop no longer breaks the whole tree. The renderer
  applies each prop under a guard: a native exception is logged, the prop is
  skipped, the rest of the batch mounts, and the host shows it as a non-fatal
  "Native runtime error" in the debug overlay (once per node/prop/message).
- Android `RefreshControl.progressBackgroundColor` takes an ARGB colour. The
  container's `setProgressBackgroundColor(Int?)` resolved to
  `SwipeRefreshLayout.setProgressBackgroundColor(@ColorRes int)` for non-null
  values and threw `Resources.NotFoundException: Resource ID #0xff1d231e`
  (any screen with a pull-to-refresh and that colour lost its whole layout
  until a force-stop).
- Android images: packaged `asset://` files up to 16 KiB (icon masks) decode
  in the frame and live in the glyph cache like `data:` icons, so apps can ship
  icons as files instead of ~2 KB `data:` URIs per node in every frame. The
  shared image disk cache is capped at 256 MB (RN/Glide budget) even when a
  request asks for more.
- Android media: a player hidden without being covered (inactive tab kept
  attached, GONE subtree, hidden window) releases its MediaCodec, player and
  surface after 5 s and resumes at the same position when shown again. The
  `PamMediaPlayer` worker thread ends after 10 s without commands. The media
  disk cache keeps at most 256 MB (a request can still allow one file up to
  2 GB) and never trims the file it just handed to a player.
- `Storage::get()` and `Storage::set()` now pass every key through
  `Storage::safeKey()`, like `Cache\StoragePersistence` already did. Before,
  only `BoundedStore` persistence mapped keys: a direct call with a key
  outside `[A-Za-z0-9_.-]{1,128}` (for example `composer:emoji-recents:v1`)
  reached the native store, which rejected it with "Invalid storage key";
  without `onError` the failure was thrown from the module result and shown
  as a runtime error on every read and write. Keys that already match
  `Storage::KEY_PATTERN` are sent unchanged, so stored values keep their
  keys. `safeKey()` is lossy (`a:b` and `a-b` share a key): hash owner ids
  that must stay distinct.

### Safe area by default (sheet safe area)
- **Safe area by default (engine, Android and iOS).** Every presentation
  surface (the screen root, each navigation route, each `Modal` and
  `BottomSheet`) keeps its text, inputs, buttons, pressables and the end of
  its lists out of the status bar, display cutout, navigation bar (gesture
  handle or three buttons) and home indicator without a `SafeAreaView`.
  After layout the engine measures how far the content stays from each
  inset and pads the surface's content container (the first node of its
  single-child wrapper chain) by the missing part only, so the effective
  padding is `max(inset, padding the app already has)`: screens and sheets
  that clear the bars themselves do not move and nothing is applied twice.
  Backgrounds and media keep reaching the edges (wrappers above the
  container still span the surface; images and media are not content). The
  padding is sticky per container, so a settled surface costs one layout
  pass; inset changes (rotation, gesture/three-button switch, multi-window,
  cutout) relayout immediately. A `SafeAreaView` in the wrapper chain keeps
  explicit control; one with every edge disabled is the full-bleed opt-out.
- **Bottom sheets lay out at their detent.** The engine places sheet content
  at the snap height (window minus top inset, like the native sheets)
  anchored to the screen bottom, so safe-area padding, flex and keyboard
  avoidance see the real sheet. The content of a fixed detent ends above the
  navigation bar; content that does not fit the detent is reported by the
  lint.
- **Dynamic sheet sizing.** `BottomSheet::make($content, [])`,
  `->dynamicSizing()` or `snapPoints="content"` fits the sheet to its content
  plus the bottom inset the content does not already clear, capped at the
  available height (@gorhom `enableDynamicSizing`). Android and iOS hosts
  take the detent from the engine frame. Requires this renderer (older
  Android renderers reject an empty snap list).
- **Floating content stays in the safe area.** An absolutely positioned
  node anchored to one edge whose subtree holds text or controls (FAB,
  toast, close button) and whose containing block reaches into an inset is
  moved out of it by the covered part (`max(inset, offset)`). Stretched or
  decorative overlays and nodes inside scrolling content are unchanged.
- **Safe-area lint.** `Engine::safe_area_violations()`, the CLI
  `pam-native safe-area-lint <frame>... [--insets l,t,r,b]... [--json] [--explicit-only]`
  (default: three-button 48 and gesture 24 under a 24 pt status bar; exit 1
  on violations) and the PHP helper `Pam\Native\Tooling\SafeAreaLint::check()`
  for app validators and CI.
- **Debug inspector and overlay.** Debuggable Android builds check the real
  views of the activity and of every Modal/BottomSheet window after layout
  and log each intrusion (`adb logcat -s PamSafeArea`; content in a scroll
  counts only when it cannot scroll further toward that edge).
  `adb shell setprop debug.pam.safearea.overlay 1` paints the insets and
  outlines offenders; `debug.pam.safearea 0` disables it. iOS debug builds
  log `PamSafeArea:` lines (`PAM_SAFE_AREA_OVERLAY=1` for the overlay).
- Tests: engine `auto_safe_area_tests` (screens, routes, fitted/fixed/
  scrolling sheets, FAB, opt-out, sticky padding and runtime inset changes
  with three-button, gesture and landscape cutout insets), instrumented
  `PamSheetSafeAreaInstrumentedTest` (three-button and gesture navigation
  switched through the system overlays, tall display cutout), PHP SDK
  contract (dynamic sizing, `SafeAreaLint`).

### UI polish
- **Styled in-app toast (Android and iOS).** `Toast::message()` takes
  `borderColor`/`borderWidth`, `cornerRadius`, `accentWidth` (0 removes the
  left strip), `elevation`, paddings, `minHeight`, `titleLines` (a bold title
  on up to 4 lines), `fitContent` (the card hugs its text inside 16 dp
  gutters) and a leading `icon`: a glyph of an icon font (`iconFont`,
  default `Ionicons`; new public `UI\Icon::glyph()`) or a packaged
  `asset://….png` of at most 16 KiB, tinted with `iconColor`. Defaults keep
  the react-native-toast-message card. The iOS offset now counts from the
  safe area like Android (a top toast no longer sits under the Dynamic
  Island), and a bottom toast rests above the open keyboard on both
  platforms. No protocol change.
- **`asset://` icons paint in their first frame (Android).** A packaged
  image of at most 16 KiB (an app's `assets/icons`, referenced by path
  instead of a `data:` URI) is read once, decoded on the UI thread in the
  frame that lays its view out and kept in the inline icon cache, like iOS
  `PamInlineImages.smallAsset`. Larger assets are remembered (bounded set)
  and keep the async lane and the photo cache.
- **Lists in sheets no longer open scrolled to the end (Android).** A
  RecyclerView-backed list follows its end on a viewport resize only when it
  was opened at its end (`initialScrollIndex`) or a real scroll left it
  there; a list at offset 0 inside a sheet or modal that animates its height
  keeps offset 0, and inverted lists are never moved. New list prop
  `followEndOnResize` (`FlatList`/`SectionList`/`VirtualizedList`, template
  attribute; default true) turns following off. It uses extension PropKey
  `1001` (`ListFollowEndOnResize`); iOS lists never follow the end, so the
  prop is a no-op there.
- **Wrapping rows inside a ScrollView (engine).** A `flexWrap` row in a
  vertical scroll measures every line: the natural scroll extent uses the
  wrapped cross size at the width inside the padding, so the last lines are
  no longer cut off and the content can scroll to them.
- **Paused `MediaPlayer` shows its frame (Android).** With `autoPlay=false`
  the MediaPlayer path seeks (`SEEK_CLOSEST`) to `currentTime` once prepared
  so the surface draws that frame instead of staying black (ExoPlayer and
  iOS already did).
- **Modal remounted with the same key (Android).** Removing a node clears
  its pending and last `on:layout`, so a Modal (ids derive from keys)
  mounted again reports `on:layout` again and replays its entrance. iOS
  already forgot them on remove.
- **No gray veil after the keyboard closes (Android).** The root host turns
  off the default focus highlight (API 26+) and leaves touch-mode focus
  after a blur, so a search field's screen no longer keeps a gray overlay.
- Tests: engine `wrapping_row_in_a_vertical_scroll_measures_every_line`;
  PHP SDK (toast style and icon payloads);
  instrumented `PamListFollowEndOnResizeInstrumentedTest`,
  `PamAssetIconInstrumentedTest`, `PamInAppToastInstrumentedTest`,
  `PamImeFocusHighlightInstrumentedTest`, `PamModalRemountInstrumentedTest`,
  `PamMediaPlaybackInstrumentedTest` (paused players); XCTest
  `testToastMessageDecodesCardStyleAndIcon`.

### Architecture v2

- Architecture v2 routing: Laravel-style `routes.php` with `Pam\Native\Route`
  (`screen`, `modal`, `tabs`, `group`, `middleware`, `name`, `prefix`,
  `layout`, chained screen options, `->alias()`, `->unique()`,
  `->keepAlive(rule)`, error boundaries), the `Middleware` interface with
  `App::middleware()` aliases, `navigate()` / `back()` / `redirect()`, typed
  `setup()` params with `Navigator`/`RouteContext` injected by type, and the
  `<Link route :params>` template component (`{ key: value }` object literals
  in template expressions). `App::run(require 'routes.php')` boots them.
- `pam-native-routes routes.php <dir>` (run by the CLI before every build)
  generates typed `RouteName`/`Routes` helpers and a route manifest, and fails
  the build on a wrong route name, parameter or literal type in
  `navigate()`/`redirect()`/`<Link>`. The CLI derives Android app links and
  iOS URL schemes / associated domains from route paths through the new
  `links` manifest key. `routes.json`, `Routing\Route::stack()`,
  `Routing\Navigation`, `RouteTarget` and direct `Navigator` use are
  `@deprecated` (they keep working).
- Axios-style HTTP: `Http::create()` returns an immutable `HttpClient` with
  `onRequest`/`onResponse`/`onError` interceptors, timeout, retry for
  idempotent requests, `multipart()` and `upload()` with progress, immutable
  `Request` (`withToken`, `withHeader`, ...), `Response` (`json()`, `status`,
  `headers`), `HttpError`, and `PendingResponse` (a `Thenable` that
  `useResource()` accepts and cancels). `Pam\Native\Async\Promise` backs it.

### Integration

- Keyboard height (Android and iOS): `Keyboard::height()`, `lastHeight()`,
  `metrics()` and `onChange(fn (KeyboardMetrics $k))`/`offChange()`, like
  React Native `Keyboard.metrics()` and the `keyboardWill*` events. Hosts
  publish one value per settled change (show, hide, a new height such as a
  suggestion strip or the emoji keyboard), never per animation frame; the
  `KeyboardVisibility` event payload grows to `<visible>;<height>;<durationMs>`
  (visibility-only payloads are still accepted). `onVisibilityChange()` is
  unchanged.
- `System\ViewRef` (Android and iOS): imperative `focus()`, `blur()`,
  `clear()`, `setSelection()` and `isFocused()` on inputs and `measure()` /
  `measureInWindow()` on any view, found by `nativeRef` (React Native refs).
  Calls are sent after the current handler's UI update is committed, so a
  caret placed right after changing the value lands in the new text.
  `Runtime::afterCommit()` (internal) queues them.
- Portals: `<Portal name host>` / `<PortalHost name>` (and `UI\Portal::make()`,
  `to()`, `host()`) render content outside the parent tree in the same window,
  like `@gorhom/portal`. A portal lives while its component renders it and is
  removed on re-render without it or unmount.

- `Pam\Native\I18n\I18n`: message catalogs per locale (lazy loaders), a
  source-locale fallback, `{name}` interpolation with locale number grouping,
  `_zero`/`_one`/`_other` plurals (French `n < 2`, pluggable rules) and
  locale resolution by language subtag. Templates get a `t()` built-in.
  `DeviceInfo::$locale` carries the system language (BCP 47). See `docs/i18n.md`.
- `DeviceInfo` exposes the installed `appVersion` (Android `versionName`, iOS
  `CFBundleShortVersionString`) and `buildNumber` (Android `versionCode`, iOS
  `CFBundleVersion`), so an app can enforce a minimum supported version
  (forced-update screen) without a plugin. Both are `''` when unknown.
- iOS modals: when the app answers a bottom sheet's close request (a tap on
  the backdrop) with `visible = false` while the native dismissal runs, the
  repeated hide no longer restarts the dismissal, whose earlier completion
  presented the sheet again with the app's emptied content.
- iOS Pressable without its own `accessibilityLabel` announces the labels of
  its content, like React Native (`RCTRecursiveAccessibilityLabel`) and a
  focusable Android ViewGroup. A `GestureDetector` around a labelled button
  became an unnamed button that hid the inner label from VoiceOver and UI
  tests.

- Android navigation bar buttons follow the authored `<StatusBar barStyle>`
  (as React Native apps do when every StatusBar style change also styles the
  navigation bar): over the transparent edge-to-edge bar, `light-content`
  gives light buttons and `dark-content` dark ones, so an always-dark viewer
  in the light theme no longer hides the buttons, and light screens in the
  dark theme get dark ones. Without a StatusBar style the theme's
  `pam_light_navigation_bar` still applies. An edge-to-edge modal (Android
  10+) uses the StatusBar declared inside it; opaque bars keep the theme's
  buttons. iOS has no navigation bar (the home indicator adapts itself).
- `MediaPlayer` background suspension (Android and iOS): when the app goes
  to the background (Android `onStop`, iOS `didEnterBackground`) every player
  without `keepAliveWhenCovered` releases its decoder, player and video
  surface, keeping its position and play intent. On resume only a player
  with play intent (autoPlay or a native play) is prepared again; a paused
  one, such as a warm neighbour in a vertical video pager, is restored on
  demand (play or seek). A player given a source while the app is in the
  background allocates nothing until it is active again, and its progress
  polling stops meanwhile. Before, background only paused the players, so a
  real-world app's pager kept two hardware decoders and their buffers alive
  while hidden. No protocol change.
- `MediaPlayer` poster (`thumbnail`): its decoded bitmap is released while
  the painted video covers it and decoded again from the cache when the
  poster must show (player released, error), also with `cache="disk"`
  (Android kept those posters decoded under the video). No protocol change.
- iOS Image: switching a view's `source` to a local file (`pam-file://`,
  `file://`, `asset://`, `data:`) now cancels the photo-library or network
  load started for its previous source. That load used to finish afterwards
  and paint the previous picture over the new one, so a recycled thumbnail
  cell (a video timeline whose posters are local files) showed gallery
  photos. Android already discarded stale loads per view.
- Keyboard dock contract (engine test): a padding `KeyboardAvoidingView` in a
  modal rests where its own frame ends (a safe-area padding around it, or
  below the window inside scrolled content) and keeps its content exactly
  `keyboardVerticalOffset` above the keyboard. See `docs/keyboard.md`.
- WebView: pages written for react-native-webview work unchanged:
  `window.ReactNativeWebView.postMessage(text)` exists from document start
  (Android `addJavascriptInterface`, iOS document-start script, main frame
  only), next to `window.PamNative.postMessage`. `onMessage` handlers get the
  posting page URL as a second argument (one-argument handlers keep
  working). A loaded page runs each new `injectedJavaScript` once, so the
  host can answer the page. `scrollEnabled(false)` / `overScrollMode(Never)`
  on the existing scroll keys give a fixed page (no scroll, bounce, pinch or
  over-scroll). Hardened defaults: no link previews, data detectors,
  back/forward swipes, popups, file/content access, mixed content,
  geolocation, third-party cookies or zoom controls. Android pauses a
  WebView whose route is covered (not only in the background). No protocol
  change.
- Android device gallery images (MediaStore `content://media/...`): thumbnails
  come from the provider's typed `image/*` stream at the cell size (Android
  10+, cancelled when the cell is recycled or rebound) or its cached MINI_KIND
  thumbnail (Android 8-9), decoded as RGB_565 (half the bitmap, also for the
  HARDWARE copy). A video is never decoded frame by frame per cell nor read
  as image bytes: at any view size (a preview still too) it draws the
  platform thumbnail, and without one the load fails instead of reading the
  container. No protocol change.
- `TextScalePolicy::set(maximum, display, displayFontSize)`: app-wide font
  scale caps by typographic role (React Native apps install the same rule in
  their theme). Every Text and Input without its own `maxFontSizeMultiplier`
  or `allowFontScaling="false"` gets the cap of its size, so display text no
  longer outgrows body text at accessibility sizes. No protocol change.
- iOS single-line Input: the placeholder is no longer indented by the
  padding twice, and a colored placeholder follows Dynamic Type (it kept the
  font from before the field joined the window).

- Template components: a compiled component's declared props (constructor
  parameters, public properties) are no longer also applied as attributes of
  its root element. A `height` prop used as the root's `minHeight` became a
  fixed root height, so a content-sized list cell (a real-world app's profile
  summary) stopped growing at large Dynamic Type sizes and overlapped the
  next row.

- `<ScrollView keyboardInset>` (iOS and Android): when everything from the
  focused field to the end of the content fits above the keyboard, the whole
  tail is revealed instead of just the field, so a short form keeps the
  button under its field visible, as a resized viewport (a keyboard-aware
  sheet) does. In a real-world app's signup the primary button sat under the
  iOS suggestion bar. Longer content still reveals only the field.

- One list window for every `VirtualizedList`/`VirtualGrid` (Android and
  iOS). `windowSize` (React Native FlatList `windowSize`; template attribute
  or `->windowSize(n)`) keeps the rows within `(n - 1) / 2` screens of the
  visible ones built and mounted, a screen being the rows the host reports
  on screen; the rows outside are childless `ListPlaceholder` nodes with the
  height (and margins) their row last measured, or `estimatedRowHeight`
  before that, so the content height and the scroll position stay put. Rows
  leave and rejoin the window in batches (half a margin of slack), a
  `scrollRequest` with a target offset materializes the rows around it at
  once, and rows leaving unmount their components. Static children around
  the `p-for` (a feed header, a footer) are rows of the same window. PHP is
  woken by the host's `ListWindow` event only when a placeholder comes near
  the screen (no scroll-phase handlers, no per-frame events). Lists without
  `windowSize` keep the automatic window of long lists (below). The tree
  encoders (PHP and native) forget the identities of removed nodes. In a
  real-world app's feed after 30 swipes (iOS Simulator, first `windowSize`
  version): PHP memory 51.6 MB to 33.9 MB, encoded nodes 3,688 to 742,
  footprint 208 MB to 184 MB.
- iOS UI driver (`ios-host/UITests`): `{"fling": "up"|"down"}` step, a fast
  flick that returns while the list still decelerates (scroll QA).

- Bottom sheets: the engine lays out a sheet's content at its current snap
  point of the window below the top inset, the same rule iOS and Android use
  for the panel, instead of the whole window. Content that fills the panel
  (a list over a composer) kept its bottom below the screen.

- iOS image blur (`blurRadius`, CSS `blur()`): blurred on the CPU with vImage
  (three box passes on a copy downscaled so σ stays near 4 px), like
  Android's `PamBitmapBlur`, instead of a Core Image context. A feed of
  shadowed icons no longer keeps GPU textures and compiled kernels alive:
  in a real-world app's feed MALLOC_LARGE went from 52 MB to 8 MB and the
  footprint from 241 MB to 211 MB (peak 342 MB to 234 MB, Simulator).
- Engine text metrics: every weight of a variable font shares one copy of
  the font file instead of reading it once per weight (7.2 MB for seven
  weights of one family).

- iOS Modal / BottomSheet: a modal declared inside a tab scene or a route is
  mounted on the root host at its absolute engine frame, so later siblings (a
  real-world app's tab bar) no longer paint over the sheet and hide its
  bottom; it hides with its logical parent (covered route, inactive tab).
  Closing a modal ends editing inside it, so the keyboard no longer stays up
  after the sheet that owned the focused input closed.

- iOS images: remote photos far from the screen release their decoded pixels
  and restore them within one screen of the window (cells beyond the list
  prefetch, album pages, covered routes, inactive tabs), like Android's
  shown/detached release; one shared decoded-image cache (identity + pixel
  size) stops decoding the same photo twice. Encoded bytes keep a quarter of
  the media memory budget. In a real-world app's photo feed the ImageIO
  memory went from 161 MB to 26-47 MB and the footprint from 325-395 MB to
  about 250-260 MB.
- iOS PHP runtime: after an idle cycle collection, more than 8 MB of free
  Zend MM chunks are returned to the system instead of waiting for a memory
  warning. The first batch perf line reports the OPcache mode and counters.
- iOS RefreshControl: UIKit could leave the refresh spinner rotating forever
  while hidden and not refreshing, which kept Core Animation drawing and UI
  tests waiting for idle for a minute per step. Outside a pull and a refresh,
  the control's repeating animations are dropped.

- iOS manifest: `ios.usageDescriptions` (NS*UsageDescription privacy strings
  the app needs, e.g. Photos, Contacts, Location, Face ID; app values override
  plugin defaults), `ios.orientations` (portrait-only apps) and
  `ios.bundleIdentifier` (an iOS id that differs from `applicationId`, used for
  the app, extensions, App Group, launch and diagnostics). Without the privacy
  strings iOS terminated the app the first time it asked for Photos, Contacts,
  Location or Face ID.
- iOS media parity with Android (`PamMediaView.kt`, `NativeImageLoader.kt`,
  the `fix/critical-20261014` and `fix/ui-polish` media fixes):
  - Animated GIF, WebP, APNG and HEICS (animated emoji, the GIF panel, WebP
    stickers) now play instead of freezing on the first frame. Frames decode
    on demand through `CGImageSource` at the covering view size, on a
    background queue, with a small per-animation frame cache (6 MB) that is
    purged on memory warnings. One shared 30 Hz display link drives every
    animation and stops when none is attached; time only advances while the
    image is really on screen (window, no hidden/transparent ancestor, inside
    the window bounds). Animations loop forever like `AnimatedImageDrawable`.
  - `MediaPlayer` `thumbnail()` is drawn as a poster over the video until its
    first frame is ready (cached as `<cacheKey>:thumbnail`, like Android), and
    the view is transparent instead of black, so feed, reels and stories no
    longer flash a black box while the video loads.
  - A tap on a video no longer toggles play/pause. As on Android it only shows
    the controls when `controls=true`; with `controls=false` touches reach the
    app's own gestures (mute, double-tap like, hold to pause).
  - Videos without controls render through a bare `AVPlayerLayer`; an
    `AVPlayerViewController` is created only while `controls=true`.
  - A paused player (`autoPlay=false`) and paused seeks draw the exact frame
    at `currentTime` (zero-tolerance seek, Android `SEEK_CLOSEST`).
  - A playing video hidden without a coverage notification (hidden or
    transparent ancestor) is released after 5 s and recreated at the same
    position when shown (Android `HIDDEN_RELEASE_MS`).
  - WebM/Matroska sources (no AVFoundation demuxer) create no player and
    download nothing: the poster stays and `on:error` reports
    "WebM video is not supported on iOS" so the app can show its fallback
    (for example a WebM sticker's static image). Android keeps playing them.
  - The image/media disk cache keeps at most 256 MB (was 512 MB; a node's
    `cacheMaxBytes` can lower it, never raise it) and never trims the newest
    file, matching `NativeMediaFileCache`.
  - Packaged `asset://` images of at most 16 KiB (icon masks) decode once and
    stay in the inline glyph cache, like Android's synchronous small assets.
  - XCTest: `PamAnimatedImageTests`, `PamMediaParityTests`.
- iOS push: Firebase is configured once at install without probing
  `FirebaseApp.app()` first (that probe logs I-COR000003 before
  `configure()`), and `registerForRemoteNotifications()` is asked at most
  once per process: concurrent `Notifications::registerPush()` calls share
  the registration in flight and a cached token no longer re-registers on
  every call. A failed or cancelled registration may ask again. Android needs
  no change (Firebase initializes from google-services and has no APNs step).

- iOS push parity with Android: a `GoogleService-Info.plist` (`.pam/` or the
  project root) turns on Firebase Messaging in the generated iOS plugin
  package, like `google-services.json` on Android. `registerPush()` then
  answers with the FCM token and `PushProvider::Fcm` instead of the raw APNs
  token, so FCM-only servers reach iOS. New public hook
  `PamPushTokenProvider` / `PamPushNotifications.tokenProvider` (plus
  `didRefresh(token:provider:)`); `unregisterPush()` deletes the provider
  token. The host signs `aps-environment` per configuration through
  `$(PAM_APS_ENVIRONMENT)` (Debug `development`, Release `production`),
  replacing fixed plugin values. A cached token no longer skips
  `registerForRemoteNotifications()` on later launches. Tests:
  `PamPushTokenProviderTests` (XCTest) and the CLI
  `ios_push_entitlement_follows_the_build_configuration` /
  `ios_firebase_config_compiles_the_fcm_token_bridge`.

- iOS manifest: `ios.developmentRegion` (BCP 47, e.g. `pt-BR`) and
  `ios.localizations`. The CLI writes them to the Xcode project
  (`developmentRegion`, `knownRegions`) and to the app Info.plist
  (`CFBundleDevelopmentRegion`, `CFBundleLocalizations`), so system UI (photo
  picker, share sheet, default alert buttons) follows the app's language
  instead of English. Omitted, the host template keeps `en`. Test:
  `ios_development_region_and_localizations_reach_info_plist_and_project`.
- Push rendering: route aliases let a screen known by several route ids
  suppress the pushes of any of them while it is shown (a real-world app's
  conversation reached by more than one route).

- Long lists are materialized by window, with no app change (Android and
  iOS): a vertical `VirtualizedList`/`VirtualGrid` (or `p-for` inside
  `<VirtualizedList>`) with more than 96 rows ships its first 48 rows (and
  the rows around `initialScrollIndex`) plus childless placeholder roots,
  sized by their authored height or the list estimate. Hosts report the rows
  on screen when a placeholder comes within a screen of them and the next
  frame turns the rows ahead into full rows in place (same node ids, so
  views, decoded images and state are kept). Sticky headers and full-span
  rows are always materialized; horizontal and short lists are unchanged.
  The window slides: rows more than four margins (256+ rows) away from the
  visible ones go back to placeholders (their row components unmount), and
  the first 48 rows stay, so memory stays bounded however far a list is
  scrolled.
  On the framework suite's 10,000-row list (x86_64 API 36 emulator, release
  builds, three alternating runs against 1.43.0) the content shows in
  ~1.0 s instead of ~2.9 s and PSS drops from 336-383 MB to 205 MB, with
  frame p99 unchanged at 16 ms; PHP encodes a 424 KB first frame instead of
  2 MB, 4x faster with 3.6x less memory. Flinging through placeholders costs
  ~20% more CPU (each window growth is still an O(rows) patch).
- Rows outside the window cost O(1) per run, not per row: a single-column
  list sends each run of them as one placeholder node sized rows x the
  estimate (`ListPlaceholderRows`), so PHP, the engine and the host keep
  O(window) nodes for any list length. Hosts report the visible rows by
  index (also inside a run) and Android keeps the row at the top of the
  screen in place while a run splits into rows. A 10,000-row list's first
  frame drops from 270 KB / 10,051 nodes to ~3 KB / 50 nodes; encoding it
  takes 1.2 ms natively (was 9.1 ms) and 5.1 ms in PHP (was 31.9 ms).
- Protocol: properties 541 (`ListPlaceholder`), 542 (`ListWindowed`) and 543
  (`ListPlaceholderRows`) and event 80 (`ListWindow`, consumed by the
  runtime; payload `@first,last` row indexes or legacy node ids) are
  appended. Android, iOS, Rust and PHP tables stay in parity.
- Rows are rendered only when the window reaches them, with no app change:
  a `p-for` that is the only child of `<VirtualizedList>`/`<VirtualGrid>`
  (more than 96 items) renders each row when the encoder materializes it,
  exactly as the eager loop would (same keys, slots, events and component
  instances). Row components mount as children of the component that owns
  the template, keep their state by key across re-renders and reorders, and
  unmount when they leave the list (or the materialized window). On the
  10,000-row list the template screen builds 48 rows instead of 10,000.
  `VirtualizedList::make()` defers closure rows (and generators of them) the
  same way, and `VirtualizedList::of($items, $row, $key)` / `VirtualGrid::of()`
  remain as the data-driven builder (FlatList `data` + `renderItem`).
- Android renderer: node and frame maps are O(1) (`PamLongMap`; hashed node
  ids made `LongSparseArray.put` O(n²)); virtual-list row removals/reorders
  are applied once per commit and the adapter updates by ranges in one O(N)
  walk instead of DiffUtil's O(N+D²); the answer to a press/text change/
  submit/toggle jumps the main queue and mounts as soon as it is decoded, so
  the next traversal draws it, like a native click handler (it used to wait
  for a frame callback, a full frame whenever it landed after a vsync):
  touch-to-pixel of a like went from ~47 ms to ~37 ms (native ~34 ms). A filter keystroke over 10,000
  rows went from seconds of UI-thread work to milliseconds.
- `Style::properties()` is read natively on Android/iOS (same result, 14x).
- Android renderer: re-applying an unchanged layout no longer redraws or
  re-lays out the screen (the ancestor invalidation only follows a changed
  frame; `TextView.setJustificationMode()`, which drops the text layout even
  for the same mode, is only called on a change; the same safe-area insets
  dispatched again skip the subtree relayout). A cold start drew 4 extra
  frames after the content (window focus and insets dispatches); now 2.
- `NavigationContainer::linking()` routes the launch URL before the first
  frame (Android/iOS export `PAM_NATIVE_LAUNCH_URL`), without a transition
  (no AnimationComplete round trip re-renders the stack after it), and the
  Android navigation host lays out and shows the top route in the very first
  frame when it is mounted with the host (it used to show the screen under
  it first and the deep-linked one a frame later).
- Native tree encoder (Android and iOS, transparent): the hosts register a
  C++ port of `Internal\TreeEncoder` and the runtime uses it automatically.
  Frames, patches, node ids, callbacks and errors are byte-for-byte those of
  the PHP encoder (`tests/native_encoder_equivalence.php`, run by
  `scripts/native-encoder-test.sh`; `PAM_NATIVE_ENCODER=php` keeps the PHP
  encoder). Re-encoding a rebuilt 43,000-node tree drops from ~257 ms to
  ~35 ms on the host.

## 1.44.0 - 2026-10-26
- iOS runtime: OPcache is now enabled in the embedded PHP (JIT stays off: iOS
  forbids W^X). Compiled scripts persist in a file cache under
  `Library/Caches/pam/opcache` (never backed up, purgeable), dropped whenever
  the app bundle path or build changes; release builds mark sources immutable
  (`opcache.validate_timestamps=0`), debug builds revalidate for hot reload.
  Runtimes built before the builder forced the `mmap(MAP_ANON)` probe have no
  shared memory model, so the bridge falls back to `opcache.file_cache_only`.
- iOS runtime: `memory_limit` follows device RAM like Android (128/192/256M),
  capped at a third of `os_proc_available_memory()`;
  `PAM_NATIVE_MEMORY_LIMIT`, `PAM_NATIVE_OPCACHE=0`,
  `PAM_NATIVE_OPCACHE_MEMORY` override it (`PamPhpRuntimeConfiguration`).
- iOS runtime: memory warnings and going to background now also return the
  Zend MM cached pages to the system (`gc_collect_cycles` + `zend_mm_gc`, the
  `gc_mem_caches()` of PHP) after the PHP `MemoryPressure` handlers ran.
- iOS runtime: an invalid property value (malformed UTF-8, non-finite
  decimal, invalid boolean, malformed list/section/host map, duplicate id) is
  skipped and reported as a non-fatal render error instead of dropping the
  whole batch (Android `guardProperty` parity). `BatchDecoder.decode` stays
  strict; the runtime uses `BatchDecoder.decodeTolerant`.
- iOS runtime: `[PamNativePerf] firstFrameMs=` is logged once per process
  (cold start from process creation to the first committed frame).

- PHP SDK: the ext-mbstring polyfill functions moved from
  `src/Polyfill/mbstring.php` to `src/Polyfill/mbstring_functions.php`. The old
  name differed from the `Mbstring` class file only by case, so on
  case-insensitive filesystems (macOS APFS, exFAT, Windows) one of the two files
  silently replaced the other and `mb_*` calls or the `Mbstring` class went
  missing on device. Composer `autoload.files` now points at the new name.
- iOS renderer parity (props Android applied and iOS ignored): `Input`
  `multiline`, `minLines`, `textAlignVertical`, `scrollEnabled` (a
  `UITextView` host that grows with content), `placeholderColor`,
  `cursorColor`/`selectionColor`, `caretHidden`, `contextMenuHidden`,
  `selectTextOnFocus`, `debounceMs`/`syncMode`; `Text::selectable()` (copy
  menu) and `dataDetectorType` (tel/mailto/http taps); FlatList/SectionList
  `horizontal`, `inverted`, `initialScrollIndex`, `prefetch`; scroll views and
  lists `scrollEnabled`, `showsScrollIndicator`, `contentOffset` (applied after
  layout) and `keyboardDismissMode`; `pointerEvents` (`none`, `box-none`,
  `box-only`) on views, pressables, images and text; `ActivityIndicator`
  `animating`, `hidesWhenStopped`, `size` and `color`; `Element::animate()`
  without a transition spec now animates property changes with the authored
  duration/easing; `Pressable` `pressRetentionOffset`. Each group ships XCTest
  coverage (`PamListScrollPropParityTests`, `PamInputParityTests`,
  `PamTouchParityTests`).
- iOS: a `Pressable` only responded on its own padding. Touches on its
  `Row`/`Column`/`View` content were claimed by the container view, and
  `UIControl` only tracks a touch whose hit view is the control itself, so the
  press never fired (the gallery cards of the showcase did nothing). Content
  containers without handlers of their own are now touch-transparent like an
  Android `View` without listeners; a container with its own `onPress`/gesture
  still receives the touch. XCTest `testPressableContentContainersAreTouchTransparent`.
- Navigator: a restored (or reset) stack mounts the route below the top like
  an idle stack does. After a cold start into a persisted sub-route the iOS
  back gesture had nothing to reveal and stayed inert until the next
  navigation; Android's system back hid this.
- iOS: the back gesture is a screen-edge recognizer that scroll views wait
  for (UIKit's own interactive-pop rule). The previous plain pan never
  received the touch on screens with a `ScrollView`/list, so edge-swipe back
  did not work on most screens.
- iOS: `Text` boxes taller than their content centre the lines vertically,
  like Android's `gravity = CENTER_VERTICAL` (fixed-height badges and pills
  such as `DB`, `CALL` and `LAB` were pinned to the top). Span presses and
  data-detector taps use the same offset.
- Showcase: the chat and marketplace screens declare dark status-bar icons on
  their light bars, and the LAB/details screens use `SafeAreaView`.
- iOS: a `StatusBar` committed before the host view joins the window (every
  cold start since PHP waits for the scene) is applied once it does. The
  showcase gallery's light icons stayed dark on its dark background until the
  first navigation. XCTest
  `testStatusBarCommittedBeforeTheHostJoinsAWindowAppliesOnceItDoes`.
- iOS: `StatusBar` `backgroundColor` paints the band behind the status bar like
  Android (`translucent` keeps it off), so light-on-dark bars stay readable on
  light screens.
- iOS host: a `PamSceneDelegate` now receives URL opens, cold-start URLs and
  `NSUserActivity` continuations. Since the `UIApplicationSceneManifest` was
  added in 1.30.0, UIKit delivered those only to a scene delegate, so custom
  scheme deep links, universal links and `pam mobile ios:diagnostics` /
  `ios:devtools` never reached the application delegate on iOS.
- iOS host: generated Debug projects now explicitly compile with `DEBUG` and
  `-Onone`, keeping diagnostics and developer tooling available even when the
  embedding Xcode environment does not supply those defaults. Diagnostics
  also tolerate a slower Simulator cold launch before reporting no snapshot.
- iOS host: a `PamNativeUITests` target (`ios-host/UITests/PamUIDriverTests.swift`)
  drives the installed application from a JSON step list
  (`TEST_RUNNER_PAM_UI_SCRIPT`: tap by label/identifier/coordinates, swipe,
  edge-swipe back, type, system alerts, open URL, wait, screenshot to
  `TEST_RUNNER_PAM_UI_SHOT_DIR`). It is the installed-app Simulator gate the
  headless XCTest host cannot provide (safe-area geometry, navigation, sheets)
  and needs no GUI session on the build host.
- CLI launcher: Intel macOS hosts (`Darwin/x86_64`) resolve the
  `macos-x86_64` Native CLI instead of failing with "unsupported host"; the
  release workflow now also packages that target.
- Runtime catalog: PHP 8.4.27 and 8.5.12 (security releases) replace 8.4.23 and
  8.5.8 on Android and iOS.

## 1.43.1 - 2026-10-15

- Android baseline profile covers Media3 (ExoPlayer, common, decoder,
  datasource, extractor): with `speed-profile` the playback loop no longer
  runs interpreted. A feed video on the S10 went from 66% to 56% process CPU
  (ExoPlayer playback thread 13% → 9%, codec callbacks 9.5% → 6%).
- Android `ScrollView`: a requested content offset (`contentOffsetX/Y`,
  initial offsets, scroll requests) on a container that is not laid out yet
  (GONE, never measured, or still without content) waits for its next layout.
  It used to re-post itself to the UI thread on every looper iteration for as
  long as the container stayed unlaid: on the Zé Chat feed, with a video
  playing, the main thread sat at ~64% CPU. iOS applies offsets from layout
  and has no such retry.
- Android spinners stop ticking off screen. `ActivityIndicator` and the
  `Button` loading arc started their infinite `ValueAnimator` as soon as the
  renderer created them, before (or without ever) being attached: a spinner
  in a prewarmed or hidden subtree drove Choreographer frames forever, also
  with the app in the background (Zé Chat inbox on the S10: ~60 main-thread
  wakeups/s, 4-5% CPU idle and in background). The loop now runs only while
  its host is attached, shown and in a visible window, pauses when the host
  leaves and resumes on its next draw. iOS spinners already animate only in a
  window.
- `DeviceStatus::watch()` delivers the first status and then only changes.
  Android drops the per-interval main-thread poll (three binder calls and a
  PHP callback every interval, in the background too) for the default
  network callback and the battery/power-save broadcasts; changes closer
  than the interval are coalesced. iOS keeps its timer and drops unchanged
  samples. Mac checklist in `docs/ios-parity.md`.
- `Navigator::prewarm($route, $params, releaseAfterMs: null)` keeps the warm
  screen until another navigation, `cancelPrewarm()` or `trimMemory()`
  instead of releasing it after 4 s unused. A screen that keeps its first
  row warm while idle no longer renews it with a timer (every renewal woke
  PHP and ran two render passes: ~40 wakeups/min on the Zé Chat inbox). The
  default stays 4 s. PHP only.

## 1.43.0 - 2026-10-14

- Add bounded native photo zoom: `gestureNativeBounds` and
  `gestureNativeContentAspect` on `GestureDetector` (and
  `nativeTransform(bounds:, contentAspect:)`), property keys 539/540. Pan and
  pinch keep the scaled content (the child, or the contained image rectangle)
  covering the viewport, a reversed drag responds at once, and on release the
  surface springs to rest: at or below 1.02x back to the centred identity,
  otherwise inside the bounds. End events report the resting values. Android
  and iOS.
- Fix taps on a scaled child of a gesture `Pressable` on Android: the
  independent-touch-target probe mapped the point with the translation only,
  so outside the untransformed box the detector stole the touch (a zoomed
  photo's double tap to zoom out failed on most of the screen). It now maps
  through the child's full matrix like ViewGroup hit testing.
- Fix photo viewers built on native transforms showing the background past
  the photo after a pan: a PHP clamp equal to the previous commit produced no
  property change, so the native view kept the unclamped translation.

## 1.42.1 - 2026-10-14

Android and iOS host fix; PHP SDK, protocol and engine are unchanged from
1.42.0 (only the version moves).

- A PHP error never ends the app process anymore. A fatal error PHP cannot
  turn into an exception (memory limit, `E_USER_ERROR`, compile errors), an
  exception escaping the runtime, or `exit()`/`die()` in an event handler,
  render, cycle collection or shutdown reached `zend_bailout()` without a
  bailout address: PHP called `exit(-1)`, the app died with code 255 and the
  C++ static destructors ran under the live render thread
  (`~EglManager() leaked an EGL context`, then FORTIFY
  `pthread_mutex_lock called on a destroyed mutex`), as seen on Zé Chat
  during pull to refresh.
- The bridges now run every PHP entry point of the worker under a bailout
  guard, report the abandoned request as a fatal error (`PHP Fatal error`,
  `PHP Parse error` or `PHP exit`, phase `terminated`, with PHP's message,
  file and line), drop the events queued for it and wait for the next
  reload: debug builds open the error inspector, release builds retry with a
  fresh request. Closing a failed runtime shuts PHP down cleanly.
- A fatal error or `exit()` in the app entry is detected too
  (`php_execute_script()` returns `bool`; the old `FAILURE` comparison never
  matched). Optional `Runtime::checkpointHotReload()`/`shutdown()` are probed
  before being called.
- Tests: `PamPhpFatalRecoveryInstrumentedTest` (exit, memory exhaustion and an
  escaping exception in an event; memory exhaustion and exit in the entry;
  closing a failed runtime), `scripts/test_php_bailout_guard.py` (every PHP
  call of the worker is guarded, Android and iOS share the guard) and an iOS
  report-parsing XCTest.

## 1.42.0 - 2026-10-14

Protocol: property 537 (`accessibilitySelected`) and 538
(`keyboardShouldPersistTaps`), append-only. New module methods need no
protocol change.

- Media library thumbnails: every `MediaAsset` carries `thumbnailUri` (Android
  the typed images/video MediaStore URI that `Image` decodes at the view size
  from the platform thumbnail cache, videos as a frame; iOS the `phasset://`
  source drawn at the view size). `MediaLibrary::thumbnail($assetId, $maxPx,
  $done, $failure)` writes a JPEG of at most `$maxPx` (32-1024) on its longer
  edge, video frames included, decoded at that size (Android 10+
  `loadThumbnail`, sampled decode or `getScaledFrameAtTime` before; PhotoKit
  on iOS) into a bounded disk cache (24 MiB / 600 files, LRU trimmed to 75%,
  keyed by the asset's modification date) and reports its `file://` URI.
- `MediaLibrary::assets(..., failure:)` and `albums(..., $failure)`: native
  failures (missing permission, closed module) reach the closure instead of
  throwing.
- `MediaLibrary::refreshLimitedSelection(fn (bool $limited) => ...)`: with
  limited photo access, shows the system selection again (iOS 14+
  `presentLimitedLibraryPicker`, Android 14+ re-request of the visual media
  permissions); full or no access completes at once without UI.
- `Files::exists($path, fn (bool $exists) => ...)` and `Files::find()`
  (`?FileReference`); `Files::stat()` no longer throws for a missing file: it
  calls the new optional `missing` closure (or nothing), other failures go to
  the optional `failure` closure.
- `Drag::driveRaw()` drives a property from the raw finger translation (before
  `bounds()`/`rubberBand()`) and extrapolates past its points;
  `driveUnbounded()` makes every `drive()` of the drag behave that way.
- `accessibilitySelected` (`Element::accessibilitySelected()`): announces
  selection to TalkBack (`AccessibilityNodeInfo.isSelected`) and VoiceOver
  (`.selected` trait) without the visual `selected` state; it wins over
  `selected` for assistive technology only.
- Add `Contacts::openNewContactForm(fn (bool $created), $failure)`: system
  "new contact" editor (Android `ACTION_INSERT`, iOS
  `CNContactViewController(forNewContact:)`), no contacts permission needed;
  failures go to `$failure`.
- `Share::text()` gains `?Closure $failure`; `$opened` now fires only once the
  sheet was presented (iOS answered before presenting; failures no longer
  call `$opened`).
- Add `Alert::choose()` with 1-3 `AlertButton`s (`AlertButtonStyle`
  Default/Cancel/Destructive) answering the pressed index (`Alert::DISMISSED`
  = -1); optional keys on the existing Alert operation.
- Add `Permissions::shouldShowRationale()` (Android
  `shouldShowRequestPermissionRationale`, iOS always false) and
  `PermissionRationale`: `requestKind(..., rationale:)` explains a re-request
  in a native alert first; cancelling answers the current status.
- `Permissions::status()/requestKind()` and `Caches::usage()/clear()` accept
  `?Closure $failure`; with it native failures are delivered instead of
  thrown (still thrown without it).
- Android: `PamActivity.launchForResult` drops its callback when the launch
  throws and pending activity-result callbacks are cleared on destroy; open
  choice alerts and contact forms are failed/dismissed when their module
  closes.
- `keyboardShouldPersistTaps` on `ScrollView`, `FlatList`, `SectionList` and
  `VirtualizedList`, as in React Native: `never` (a tap dismisses the keyboard
  and is consumed), `handled` (dismisses only when no child handles the tap)
  and `always`, plus RN's booleans; enum `KeyboardPersistTaps`. Without the
  attribute the current behaviour stays (a tap never closes the keyboard);
  nothing is installed when absent or `always`.
- Per-route error boundaries: `PendingRoute::errorBoundary()`,
  `Router::errorBoundary()` and the global `Route::errorBoundary()` render a
  fallback in place of a stack route that throws while created, mounted or
  rendered; other routes and tabs keep working, `$retry()` renders the route
  again and the error is reported once as non-fatal. Direct `Route::tab()` /
  `drawerScreen()` items have no boundary.

## 1.41.0 - 2026-10-14

- Covered routes release native media (Android and iOS): a route covered by a
  full-screen route, or an inactive native tab, frees every player's decoder
  (ExoPlayer/MediaPlayer + MediaCodec, AVPlayer), video surface and progress
  loop, and recreates it at the same position and play intent when visible
  again. Contained modals and form sheets keep the route below playing. Opt
  out per player with `keepAliveWhenCovered`. Apps no longer need to release
  players before pushing (Zé Chat's `ReleasesMediaWhenCovered`).
- `on:routeCovered`/`on:routeFocused` (`onRouteCovered()`/`onRouteFocused()`
  on any element): native, edge-triggered route coverage events, also inside
  nested navigators and tabs; a view mounted covered reports it once.
- Scroll requests land exactly: an Android fling still running is stopped
  before `ScrollView`, `FlatList`, `SectionList` and `VirtualizedList` jump
  (a scroll to the top used to stop ~40 px short), offset 0 on Android
  virtual lists is the very top (it resolved to 1 px), and iOS deceleration
  is halted the same way. New `scrollAnimated` / `scrollRequest(..., animated:)`
  glides there and snaps exactly; iOS virtual lists no longer animate every
  request by default.
- `#[PureHandler]` event handlers (template methods and element closures) do
  not mark their component dirty: the runtime renders after them only when
  its state, a tracked store/signal or an explicit request changed, so
  timer-like events no longer re-render the screen.
- Native media clock and progress: `<Text mediaClock="ref"
  mediaClockFormat="remaining">` and `mediaProgress="ref"` (`Text::mediaClock()`,
  `Element::mediaProgress()`, `MediaClockFormat`) follow a player's position
  natively with no PHP tick, nothing while paused or covered.
- Protocol: event kinds 78-79 and properties 530-536 (append-only). Android
  JVM/instrumented regressions and iOS `PamCoveredRouteTests` (Mac validation
  checklist in `docs/ios-parity.md`).

## 1.40.0 - 2026-10-14

Pure PHP SDK release: Android and iOS hosts, the protocol and native
artifacts are unchanged from 1.39.4 (only the version moves).

- Add `Events\EventBus` (named and typed events, `once()`, shared buses,
  bounded listeners, error isolation) and `Events\Observable` (Signal-backed
  value with change listeners). `on()` returns a `Subscription`.
- Add `Disposable`, `Component::own()` and `owner:` arguments: subscriptions,
  timers and rate limiters owned by a component are released on unmount.
- Add `Component::timers()` (`ComponentTimers`): timeouts and intervals that
  cancel on unmount and follow `TimerBackgroundPolicy` (Suspend by default,
  re-armed on resume with the wall-clock time left), `ensure()`, `restart()`,
  `onCancel`/`onFinish` hooks, `failure` handlers, delays longer than a day,
  plus owned `debounce()` and `throttle()`.
- Add `Scheduling\Debouncer` (maxWait, flush, setDelay, markSent),
  `Scheduling\Throttler` (leading/trailing, `rearm: false` batching windows,
  setInterval, markSent) — both with injectable scheduler/clock and failure
  handlers — and `Scheduling\SingleFlight` (joined callers, `again` refresh,
  bounded keys).
- Add `Support\ProgressiveListWindow`: viewport-first list windows (row or
  cost/height budgets, `admitLeading` for top inserts) whose deferred rows
  join on the next frame through a component timer.
- Add `Cache\BoundedStore` (LRU with max items, TTL, byte budget, account
  scope, `get/peek/put/replace/forget/remember/trim/persist/hydrate`) and
  `Cache\IdLedger` (bounded id set with TTL), persisted through
  `Cache\CachePersistence` (`StoragePersistence`, `CallbackPersistence` for
  Nitro or other stores, `MemoryPersistence`) with snapshots trimmed to the
  backend's `maxValueBytes()`.
- Add `Storage\StorageBudget` (`trimList/encodeList/encodeMap/encodeObject`)
  and `Storage::MAX_VALUE_BYTES`/`KEY_PATTERN`/`safeKey()` for the native
  256 KiB value and `[A-Za-z0-9_.-]{1,128}` key limits.
- Add `Store\OptimisticOverlay`: `begin/settle/rollback/set/apply/applyAll`,
  revision- and age-based `dropSettled()`, change-only listeners and LRU that
  never evicts in-flight entries.
- Add `Support\Format` (`count`, `countLabel`, `compact`, `relative` with
  Short/Long/Narrow/Tiny styles, `date`/`dateTime` with `DateStyle`, `bytes`, `duration`,
  `time`; pt-BR and English, no ext-intl) and
  `Support\Text` (`fold`, `foldWithMap`, `contains`, `length`).
- Harden `Sync\OfflineMutationQueue`: `BackoffPolicy` (base, cap, factor,
  jitter, maxAttempts), `dedupeKey` coalescing of unsent intents, `stored`/
  `failed` write callbacks, `batch()`, `clear()`, `createdAtMs`, persistence
  with `hydrate()`/`persist()` (interrupted sends restored as Retry) and
  `drainOn()` triggers (Enqueue, Connectivity, Foreground, RetryDue) that run
  only while mutations are pending in the foreground. Existing calls keep
  their behaviour.
- Guide: `docs/app-infrastructure.md`; example:
  `examples/showcase/src/InfrastructureDemo.php`.

## 1.39.4 - 2026-10-14

- `pam dev` hot reload has no bundle size limit anymore. The CLI serves a
  content-addressed manifest; the first sync streams only the files the
  device lacks (files of the installed bundle and APK assets are verified and
  reused), and every later save arrives as a one-round-trip delta with only
  the edited files. `vendor/` is resent only when Composer changed it.
- Edits are applied in place to a stable development tree between two PHP
  requests, keeping OPcache and the component compile cache warm: editing a
  `.pam.php` file in Zé Chat (2,100 files) updates the S10 screen in about
  300 ms on the device and about 0.5 s from save.
- Fast Refresh: `#[State]` of mounted components survives a hot reload by
  tree position and is restored before `mount()`; props, objects and plain
  fields start fresh, and snapshots never reach a cold start.
- Long-polling replaces 300 ms polling; the CLI restores `adb reverse` after
  USB/Wi-Fi/adb reconnects and the device client resumes by itself.
- Terminal logs name the changed files, bytes sent, device reload time and
  change-to-screen time. New `pam native dev:serve` serves an installed app
  without rebuilding.
- Syntax errors and exceptions keep showing the error overlay without closing
  the app and clear on the next good save.
- iOS simulator client, bridge (`pam_native_runtime_reload_prepared`) and
  XCTest sources follow the same protocol; see the Mac checklist in
  docs/devtools.md.
- Tests: CLI protocol and scanner tests, Android JVM store tests, PHP state
  preservation tests and `scripts/test_hot_reload_large_app.py` (end-to-end,
  35 MiB generated app).

## 1.39.3 - 2026-10-13

- Pull to refresh with RN `RefreshControl` behavior straight on `ScrollView`,
  `VirtualizedList`, `FlatList` and `SectionList` (`:refreshing`,
  `on:refresh`, `tintColor`, `refreshColors`, `progressBackgroundColor`,
  `progressViewOffset`, `refreshIndicatorSize`, `refreshEnabled`), lowered to
  a native host automatically. Android now uses SwipeRefreshLayout and iOS
  UIRefreshControl: pulls start only at the top, work on empty/short content,
  ignore horizontal gestures, and the controlled `refreshing` always wins.
- Add `on:pageChange`/`onPageChange()` (`PageChangeEvent`) to scroll views and
  lists: fires once when the current page changes mid-drag, never per frame.
- Android `onTrimMemory` now empties caches only on RUNNING_CRITICAL/COMPLETE
  (RN parity); UI_HIDDEN/BACKGROUND halve them. iOS halves the media memory
  cache on entering background and still empties it on memory warnings.
- A mounted VirtualizedList cell whose content is empty or hidden measures 0
  instead of taking the row estimate; only unmounted cells use the estimate.
- Dismiss an IME still serving a hidden Android editor after the system has
  already cleared its focus; preserve the destination editor and valid autofocus.
- Reorder focused descendants within their existing Android/iOS host without
  detaching them, preserving draft, selection and keyboard across sibling moves.
- Preserve authored stacking contexts in Android layout-only containers and
  synchronize iOS visual stacking with hit testing, including property removal.
- Bound interactive sheet keyboard lift to the safe viewport and deliver the
  remaining overlap to its keyboard avoider instead of moving headers offscreen.
- Encode empty HTTP headers as an object for both native decoders.
- Retire iOS editors in hidden ordinary subtrees and inactive retained tabs.
  Add Android native regressions and iOS XCTest source; Mac execution remains
  a separate validation requirement.

## 1.39.2 - 2026-10-13

- Retire editor focus and pending autofocus when a retained Android route becomes
  hidden, stopping invisible IME redraw work without resigning the destination input.
- Restore autofocus when a visible modal is shown again; hidden inputs cannot
  steal focus on queued callbacks.
- Resign editors within hidden iOS navigation subtrees on completed/cancelled
  transitions. Add Android navigation/keyboard regressions and three iOS XCTest cases.

## 1.39.1 - 2026-10-13

- Preserve Android push, notification-action, deep-link and incoming-share
  subscriptions when an Activity is recreated while PHP remains alive.
- Transfer context-free timers, HTTP, storage, SQLite and cache work to the new
  surface registry instead of cancelling pending callbacks or writes. Surface
  resources still close, and final runtime shutdown releases retained resources.
- Avoid retaining a destroyed Activity through completion-generation guards.
  Add registry lifecycle regressions and a real bundled-app recreation check.

## 1.39.0 - 2026-10-13

- Target Android packages and use the iOS activity sheet with captioned files;
  expose availability checks without opening another application. Android keeps
  URI grants and ClipData for every attachment, including multiple-file shares.
- Deliver iOS custom scheme and universal links through the shared linking
  module, including cold starts, runtime reset and observer replacement. Add
  manifest configuration for schemes and associated domains.
- Materialize nested Android virtual lists through their own adapters, preserving
  bounded recycling and route visibility instead of attaching children directly
  to RecyclerView. Add native scroll, recycle, rebind and hide/show regressions.

## 1.38.1 - 2026-10-13

- Android inputs retain their authored/default font family, weight and style
  after secure text entry, keyboard, alignment and autocorrection configuration.
  Password input types no longer silently replace the font with monospace.
- Add real Android creation/update regression coverage for font, value and
  selection preservation; extend the equivalent iOS secure-toggle contract.
  No API or application migration is required.

## 1.38.0 - 2026-10-13

- `System\Keyboard::isVisible()`, `onVisibilityChange()` and
  `offVisibilityChange()` expose binary native IME visibility on Android and
  iOS, including dialog windows, sheets and hardware Back without input blur.
  Native animation frames stay on the host; PHP receives only transitions.
- Keyboard subscriptions are cleared on runtime shutdown. Backgrounding clears
  stale visibility, inactive native surfaces cannot re-open it, and detached
  modal sources are removed. The current snapshot is synchronized on boot and
  hot reload and foreground resume without requiring input blur. Android 26–29
  uses a shared legacy window observer even for plain inputs; iOS resumes from
  the main-thread keyboard layout guide, including floating keyboards. Existing
  keyboard avoidance and input focus APIs are unchanged.
- Add PHP subscription/invalidation contracts, native reducer tests and real
  Android IME assertions across fitted/translucent modals and interactive sheets.
  The iOS checklist records the equivalent Xcode/device journey.

## 1.37.1 - 2026-10-10

- Scroll content measures each node's `minHeight` / `maxHeight` (and
  `minWidth` / `maxWidth` on horizontal scrollers) like layout does. A
  content Column holding rows with `minHeight: 52` whose content was shorter
  was measured several rows short, so the scroll extent ended before the
  content's bottom padding (Zé Chat Editar perfil: the last row sat on the
  navigation bar instead of 68 dp above it). Android and iOS share the fix.

## 1.37.0 - 2026-10-10

- `System\ViewCapture::capture()` (new, Android and iOS): renders a mounted
  view found by its `nativeRef`, with its subtree, into a private PNG or JPEG
  (`ImageCaptureFormat`), `pixelRatio` output pixels per point (each side
  capped at 4096), and returns a `CapturedImage` (file, width, height). The
  view is drawn with its own content only, so a view kept invisible by an
  ancestor (`opacity: 0`) captures as it would look on screen — React
  Native's view-shot, used by Zé Chat for story stickers (repost card,
  memory sticker, blurred background) drawn with real text layout.
- `gestureNativeTransform` pan: the translation follows the finger under a
  scaled or rotated ancestor. It was applied in screen pixels to the child's
  translation, which lives in its parent's space, so a story layer on a
  logical canvas drawn at half size moved twice as far as the finger (and a
  rotated parent sent it sideways). The vector is now mapped through the
  inverse of every ancestor transform (Android `View.getMatrix()`, iOS
  `layer.affineTransform()`); without transformed ancestors nothing changes.

## 1.36.0 - 2026-10-10

Notification actions for every app (found porting Zé Chat's notification
"Responder" and collaboration invites):

- `PushRenderingRule::reply(..., hideWhen: ['can_reply' => '0'])` leaves the
  inline reply out for pushes whose data says the recipient may not reply.
- `PushRenderingRule::replyFailures(ReplyFailures)`: the reply is sent first;
  if the endpoint fails (offline, 401/403/404/409/422/429, other errors, or no
  account credential = 401) the unsent text stays in the conversation
  notification under the configured sender ("Not sent") with the reason (or
  the server's JSON `message` with `serverMessage`), an optional retry button
  that re-sends the same request and, when opened, the text in the push data
  field `draftField`. `NotificationAction::$failureShown` tells PHP not to
  resend it.
- `{action_id}`: a positive integer unique per action (milliseconds × 1000 +
  random) for numeric client ids; `{action_id}` and `{uuid}` keep their values
  across a retry so the server can dedupe.
- `PushRenderingRule::where($field, $value)` and `requires(...$fields)` (present,
  non-empty): extra data conditions; the most
  specific matching rule wins.
- `PushRenderingRule::action($id, $label, ActionEndpoint, dismiss:)`:
  background buttons (up to 3) on standard notifications, sent natively with
  the app killed; reported as `NotificationActionType::Button` with
  `NotificationAction::$action`.
- iOS: `PushRenderingRule::category($id, withoutReply:)` registers the APNs
  categories with the rule's reply (`UNTextInputNotificationAction`),
  mark-as-read, retry and buttons and answers them natively from
  `PamPushNotifications.didReceive(response:)`; failed replies stay as a
  local notification in the same thread.
- Android text: a text without allocated width centered (or end-aligned) by
  its parent now moves as a block with its lines start-aligned, like the RN
  shrink-wrapped Text box, instead of centering each wrapped line (iOS:
  alignments 5/6 in `PamTextLayout`).
- Templates: a `Text` / `Span` leaf no longer trims the spaces of
  interpolated values (`{{ ' · '.$pronouns }}` kept its separator only through
  an `<If>` workaround); only the template's own whitespace at the edges is
  dropped, like the string RN renders.
- `RefreshControl` adopts the flex item sizing of its scroll content
  (`flexGrow`, `flexShrink`, `flexBasis`, `minHeight`, `alignSelf`) unless it
  authors its own: RN's `refreshControl` is a prop of the ScrollView, whose
  `flex: 1` fills the screen, so a wrapper no longer needs its own `flexGrow`.
- Android `ScrollView`: the scrollable extent is the engine frame of the
  content (padding included). A layout-only content `Column` has no view, so
  the content measured only to its last child and a bottom padding (e.g.
  `safeBottom + 20` above the navigation bar) could never be scrolled into
  view; iOS already used the frames.

## 1.35.0 - 2026-10-09

- Android `Location`: `current()`, `watch()` and the new `lastKnown()` use the
  Google Play Services fused provider (`FusedLocationProviderClient`,
  `com.google.android.gms:play-services-location:21.4.0`) whenever Google Play
  Services is available, like React Native's `locationProvider:
  'playServices'`; `highAccuracy` picks `PRIORITY_HIGH_ACCURACY` or
  `PRIORITY_BALANCED_POWER_ACCURACY` and a fused `lastLocation` at most
  `maximumAgeMs` old answers without a new request. Without Play Services the
  platform `LocationManager` path is unchanged.
- `Location::lastKnown(Closure $callback, ?Closure $failure = null)`: the last
  position the platform holds (fused `lastLocation`, then the newest
  `LocationManager` provider fix; iOS `CLLocationManager.location`) without
  starting GPS; fails with `LocationError::Unavailable` when there is none.
- Location services switch (not the permission):
  `Location::servicesEnabled(Closure(bool): void)`,
  `Location::requestServices(Closure(LocationServicesResult): void)` (Android:
  Play Services' "turn on location" dialog through `SettingsClient`, resolved
  from the activity result; `LocationServicesResult` Enabled = 1, Denied = 2,
  Unavailable = 3, where Unavailable means no dialog is possible and the app
  should offer the settings screen) and
  `Location::openSettings(?Closure(bool): void $completed = null)` (Android
  `ACTION_LOCATION_SOURCE_SETTINGS`, iOS the app's Settings page).
- Location failures are coded: Android and iOS send `"<code>: <detail>"`
  with code `permission`, `disabled`, `unavailable` or `timeout`; the
  `$failure` callbacks still receive the string and
  `LocationError::fromFailure(string): LocationError` (Permission = 1,
  Disabled = 2, Unavailable = 3, Timeout = 4) gives the typed reason, also for
  the bare messages of older runtimes. `LocationError::detail()` strips the
  code. A location switched off is now `disabled` on both platforms (Android
  checked only for an enabled provider; iOS reported a `.denied` permission).
- Android `Modal`/`BottomSheet`: a closed modal keeps its Dialog mounted and
  hidden (`Dialog.hide()`), and once the activity was stopped and restarted by
  another activity (Play Services' "turn on location" dialog from
  `Location::requestServices`, a share sheet, the camera) Android 12 showed
  the hidden window's surface again as a fill-parent input target: no touch
  reached the screen below until the user left it with Back. A hidden modal
  window is now `FLAG_NOT_TOUCHABLE` and `FLAG_NOT_FOCUSABLE`, cleared before
  the same mounted modal is shown again. The host also tells a hidden Dialog
  from a presented one by its decor visibility: older platforms (API 26) keep
  `Dialog.isShowing` true after `hide()`, so a reopened modal was never shown
  again and a close notified `onDismiss` twice.

## 1.34.1 - 2026-10-09

- Android `BottomSheet`: the edge-to-edge sheet window no longer enforces
  navigation bar contrast. On Android 10–14 with three-button navigation the
  system drew its scrim over the bottom of every sheet (near white over a light
  sheet, near black over a dark one) while React Native's @gorhom sheet, inside
  the edge-to-edge root, shows its own surface behind the transparent bar.
  `navigationBarTranslucent` full-screen modals keep the scrim like RN `Modal`.
- Android `MediaPlayer` with `preloadSeconds` > 0: HLS (`.m3u8`) sources play.
  Those players run on Media3 ExoPlayer, which was shipped without its HLS
  module, so preparing an `.m3u8` failed (`ClassNotFoundException:
  androidx.media3.exoplayer.hls.HlsMediaSource$Factory`) where the platform
  MediaPlayer (no `preloadSeconds`) plays the same stream. The renderer now depends on
  `androidx.media3:media3-exoplayer-hls:1.10.1` (same Media3 version), so HLS
  keeps the forward buffer instead of falling back to MediaPlayer.
- Android `Switch`: drawn with React Native's (AppCompat `SwitchCompat`)
  track and thumb 9-patches, tinted with MULTIPLY like `ReactSwitch`. The thumb
  now has RN's baked drop shadow (black, also under `thumbColor`), and its
  3.5 dp optical insets place the switch area like SwitchCompat: PAM's flat
  disc sat flush with the view's right edge, so the off thumb was 15 px
  (density 2.625) right of RN's. A `SwitchCompat` reference test now matches
  PAM pixel for pixel in both positions. The view no longer sets a 2 dp
  elevation (RN's switch has none).

## 1.34.0 - 2026-10-09

Renderer parity with React Native found while porting Zé Chat to PAM.

- Layout (Android and iOS, Rust engine): `top`/`right`/`bottom`/`left` of a
  `position: absolute` child are measured from the parent's padding box
  (inside its border, ignoring its padding) like Yoga 3 / React Native 0.74+,
  and so are their percentages and the size given by two opposite insets.
  They were measured from the content box, so a badge with `top: 0; right: 0`
  inside a padded avatar or button sat `padding` dp too low and to the left.
  An absolute child without insets on an axis keeps its static position in
  the content box. Grid absolute children follow the same rule.
- Android text measurement: wrapping text measures the whole available width,
  like React Native 0.85 `TextLayoutManager` (the layout is built at
  min(desired, available) and its width is the result). It used the widest
  wrapped line, so a row with a 16 dp avatar beside "Seguido(a) por …" was
  laid out ~13 px off. Single-line and hard-break text keep their desired
  width. iOS keeps React Native iOS semantics (TextKit `usedRect`).
- Android `opacity`: a View/Pressable fades its subtree like React Native
  Android — `hasOverlappingRendering()` is false, so the fill and then each
  child are drawn with the opacity and a white label inside a faded button
  blends with the faded fill instead of staying white over the screen. The new
  `needsOffscreenAlphaCompositing` attribute / `Element::needsOffscreenAlphaCompositing()`
  (property 527, RN prop of the same name) restores one flattened layer.
  iOS already fades a subtree as a group, like React Native iOS.
- Android `Switch`: AppCompat geometry of React Native's `SwitchCompat` — a
  14 dp track inset 4 dp under a 20 dp thumb with 3.5 dp of padding. The
  platform `Switch` stretched the old track drawable to the full 20 dp height.
- Android `BottomSheet`: the sheet window is always edge to edge, like the
  @gorhom sheet in React Native's edge-to-edge root. The backdrop covers the
  status and navigation bars, a percentage detent resolves against the window
  minus the top inset (the sheet top no longer lands 36–80 px higher on
  Android 14 and older), and the sheet reaches the screen bottom; a
  `SafeAreaView` inside it pads the navigation bar (the engine's surface
  policy treats sheets as edge to edge). Android 15+ already behaved so.
- Transitions (Android and iOS): removing a value (a class toggled off) runs a
  declared `transition` / `animate` back to the default instead of snapping;
  re-adding it before a frame continues from where the view is, so a
  `transition: transform` survives a class removed and re-added within one
  frame. iOS now also resets a removed `opacity`.
- `MediaPlayer::preloadSeconds()` / `preloadSeconds="12"` is the forward
  buffer: iOS sets `AVPlayerItem.preferredForwardBufferDuration`; Android
  plays those players through Media3 ExoPlayer with a `DefaultLoadControl`
  that keeps that many seconds loaded ahead (Android `MediaPlayer` has no
  buffer control). Players without it keep `MediaPlayer`. Adds
  `androidx.media3:media3-exoplayer:1.10.1` (and Guava) to the Android host.
- Android runtime: `PamRuntime(...)` with the default `installModules = true`
  no longer throws a NullPointerException (the queue of module calls was
  initialised after the `init` block that locks it; since 1.29.0). A runtime
  started right after another one closed no longer crashes the process: each
  PHP lifetime (`php_embed_init` … `php_embed_shutdown`) holds a process-wide
  lock on its worker thread, so the next one waits for the previous shutdown
  (they used to overlap — the crash seen when the crypto bridge and reload
  tests ran back to back). The mount trace no longer calls the API 29
  `Trace.isEnabled()` on API 26–28.

## 1.33.1 - 2026-10-09

- `Files::download()` / `Files::downloadWithProgress()` without request
  headers now send `{}` instead of `[]`. Android (`JSONObject`) and iOS
  (`[String: String]`) rejected the empty JSON array, so every header-less
  download failed with "Value [] of type org.json.JSONArray cannot be
  converted to JSONObject" (Android) or "Download request headers are invalid
  or unsafe" (iOS). Downloads with headers are unchanged.

## 1.33.0 - 2026-10-09

- `Location::watch()` / `Location::clearWatch()`: continuous position updates
  like React Native's `watchPosition`, with a distance filter and (Android) a
  minimum interval, delivered through the same subscription channel as
  `Sensors::watch()`. Android registers one `LocationListener` per watch on the
  enabled GPS/network providers; iOS uses one `CLLocationManager` per watch
  with `distanceFilter`. A watch cleared before the platform answers stops the
  late subscription; closing the module stops every watch. Covered by the PHP
  suite and an instrumented mock-provider test on API 26/36; the iOS side
  needs the Mac checklist.
- `Share::files()` takes an optional `text` shared beside the files (Android
  `EXTRA_TEXT`, iOS an extra activity item), so a picture goes out with its
  caption or link in one share sheet (React Native `Share`/`shareLocalFileWithText`).
- `BottomSheetKeyboardBehavior::Contain` (4, template `keyboardBehavior="contain"`):
  the sheet keeps its detent and position — its top edge never moves — and the
  keyboard inset is published to its content, so a `KeyboardAvoidingView` or a
  keyboard-inset `ScrollView` inside it lifts a bottom composer above the IME
  while the list above shrinks (a @gorhom sheet with `adjustResize` and a
  self-lifting composer). Android keeps `adjustNothing` for that window; iOS
  stops lifting the sheet and publishes the overlap instead.

## 1.32.1 - 2026-10-08

- Android Modal: a tap on the modal's content no longer counts as a backdrop
  tap when its layout-only wrapper was flattened into several sibling views
  (for example a full-height `Column` holding a dismiss `Pressable` and an
  option panel). The backdrop check now tests every top-level child; before,
  only the first one was tested, so a press on an option row also fired
  `requestClose`, the modal unmounted first and the row's own press was lost.

## 1.32.0 - 2026-10-08

- Gestures: `gestureNativeFocalZoom="true"` (`GestureDetector::nativeTransform(focalZoom: true)`,
  property 526) makes a native-transform pinch keep the content point under
  the fingers' centroid in place and carry the content when the fingers move
  (the React Native/Instagram cropper behaviour). It runs entirely on the UI
  thread; an adjacent native pan on the same surface yields the translation
  while the pinch is active and resumes from wherever the pinch left it.
  `nativeScale`/`nativeTranslationX/Y` report the applied values as before.
- Files: `Files::pick()`/`Files::pickMany()` for images, videos or both open
  the system Photo Picker on Android when it is available (Android 13+, or the
  Google Play backport on Android 11/12) and PHPicker on iOS, like
  `react-native-image-picker`. Other types, an explicit MIME type and devices
  without the Photo Picker keep the documents UI. Results, limits and
  cancellation are unchanged.
- `Files::pickMany()` accepts `failure` and `maximumBytes` (per file, 1 byte to
  8 GiB, default 64 MiB) like `Files::pick()`: a large video no longer fails
  the whole pick with an uncaught error, and the selection may import at
  least 256 MiB (up to 8 GiB).

## 1.31.0 - 2026-10-08

- App text scale: `Accessibility::setTextScale(float $multiplier, float
  $maxSystemScale = 0)` persists an in-app "text size" natively and every text
  then renders at `multiplier * min(system font scale, maxSystemScale)` from
  the next launch, read before the first frame so measurement and drawing
  agree (Android `PamTextScale`, iOS Dynamic Type multiplier).
  `Accessibility::textScale()` reports the stored and applied values
  (`TextScale::pendingRestart()`).
- `System\Biometrics`: `status()` (`BiometricKind`) and `authenticate()`
  (`BiometricError`) over Android `BiometricPrompt` (Android 10+, weak or
  strong biometrics, `USE_BIOMETRIC` in the host manifest) and iOS
  LocalAuthentication.
- `Storage\SecureStorage`: get/set/delete of small secrets (64 KiB) in
  Keystore-sealed preferences (AES-256-GCM, non-exportable key) on Android and
  the Keychain (`WhenUnlockedThisDeviceOnly`) on iOS.
- `Screen::claim(string $owner)` / `release()` / `claimed()`: named secure-mode
  claims, so independent features (an app lock, a screen showing a secret)
  never drop each other's `FLAG_SECURE`.

## 1.30.1 - 2026-10-07

- Commits between frames: a batch that builds something (32 mutations or
  more: a page of older chat rows, a reel's chrome) and any batch while a
  virtual list is dragged or flinging is committed right after the running
  frame instead of inside its animation callback, then the virtual lists it
  dirtied are measured and laid out there too, at their current size. The
  frame keeps only what was already running (the scroll, a playing video);
  the work uses the idle time before the next vsync while the render thread
  draws, and the next traversal shows the rows. Small batches (a keystroke
  echo, a toggle) still land in the frame that asked for them. iOS defers the
  same heavy batches to a one-shot `beforeWaiting` observer ordered after
  Core Animation's commit.
- Android `ActivityIndicator`: the spinner is a plain `View` drawing the same
  Vuetify-style arc instead of a `ProgressBar`, whose constructor loaded the
  platform's indeterminate AnimatedVectorDrawable even without a style
  (15-25 ms on the UI thread for every new spinner, e.g. a list's "loading
  older rows" cell, on Samsung). Accessibility still reports a ProgressBar.
- Android text cells: a pooled `TextView` taken for a new list cell no longer
  keeps the previous cell's size, so `setText` defers to the single
  measure instead of laying the text out at the old width and again at the
  new one.
- Runtime statistics (`RuntimeFrameMetrics.stats`) are read from the engine on
  first access (the dev tools) instead of on every commit, where the JNI call
  cost up to milliseconds on the UI thread. Benchmark builds log
  `batches/decodeNs/mountNs` per commit without them; debug builds keep the
  full line. iOS reads them lazily too.

## 1.30.0 - 2026-10-07

- Layout: `aspect-ratio` follows Yoga's rules with min/max constraints on both
  axes. In a flex container the main size comes from the cross size (the
  authored one, or the stretched line for an item with neither size) and is
  bounded by the main-axis min/max; the cross size is then derived from that
  bounded main size (over an authored cross size, like Yoga) and bounded by
  its own min/max. An absolutely positioned item whose width or height comes
  from both insets drives the other through the ratio. A `width: 100%;
  max-height: 100%; aspect-ratio` stage now narrows, keeping its ratio, when
  its parent shrinks above the keyboard instead of keeping its width and
  overflowing under the status bar. Rust tests replay Yoga's
  `YGAspectRatioTest` reference cases.
- Android `Modal`: the navigation bar follows the app's light/dark appearance
  like React Native's Modal instead of the Dialog theme's black bar with light
  icons. An edge-to-edge (`navigationBarTranslucent` or
  `statusBarTranslucent`) modal gets RN's transparent, system-scrimmed bar
  (RN's translucent colours before Android 10) with icons for the app theme;
  a fitted modal paints the app window background; the declared
  `navigationBarHidden` hides it. Re-applied after each window configuration.
- iOS `StatusBar`: `barStyle` (`light-content`/`dark-content`), `hidden` and
  `animated` now drive the status bar like React Native. The active
  `StatusBar` nodes (visible route, open or opening modals) stack in mount
  order, the latest winning property by property; the host, brownfield and
  presented route controllers report `preferredStatusBarStyle`,
  `prefersStatusBarHidden` and `preferredStatusBarUpdateAnimation`, and each
  change calls `setNeedsStatusBarAppearanceUpdate()` (inside an animation
  when `animated`). With `UIViewControllerBasedStatusBarAppearance` NO the
  application status bar is driven instead, as RN does. The host template
  declares the key YES. Written without Xcode: `PamStatusBarTests` and the
  Mac checklist in `docs/ios-parity.md` must pass on a Mac.

## 1.29.2 - 2026-10-07

- Android `Modal`: the `StatusBar` declared by a modal's content (or the
  screen's, for a modal without one) now reaches the modal's own window. A
  Dialog created after the bars last changed never received them, and every
  window configuration (`enableEdgeToEdge`) reset its icons to the app
  theme's: a dark full-screen modal in the light theme showed dark status bar
  icons on black. The config is kept and re-applied after each window
  configuration; a `statusBarTranslucent` modal keeps its transparent bar.

## 1.29.1 - 2026-10-07

- Android `VirtualizedList`: a node of a mounted cell whose index changes
  under the same parent (a conditional sibling inserted or removed before
  it) keeps its views and is only re-ordered when its place changed. It used
  to be dematerialized and rebuilt with every following sibling: a Loops
  page swapping its poster for its player rebuilt ~55 views on every swipe
  (S10 settle frame 55-84 ms -> 20-27 ms, Loops p99 46-61 -> 27-29 ms). iOS
  already re-attaches the existing views.

## 1.29.0 - 2026-10-07

- `appearance.firstFrame` (`"php"` default, `"window"`): with `"window"`
  the Android activity draws its themed window at once instead of holding
  the launch screen until PHP's first frame, and builds the native modules
  right after that first draw; iOS skips the launch cover. For apps whose
  first PHP frame only paints the background it shows the same pixels
  sooner (Galaxy S10 cold start, Zé Chat: TTID 316 -> 230-237 ms median).
- Android: a module call made before the native modules exist is queued
  and replayed in order once they are built, instead of blocking the PHP
  thread (calls complete asynchronously anyway).
- PHP SDK: the prebuilt component pack lists every component source; a
  staged bundle (`manifest.sha256` beside the pack) boots from that listing
  without walking `src/` or reading and fingerprinting each component
  (S10: component discovery 33 -> 3 ms of the first frame). Development
  trees and hot reload bundles carry no pack and keep validating.
- Android: release bundles live in content-addressed directories, so PHP's
  opcache no longer stats the source of every include
  (`opcache.validate_timestamps=0` outside debug builds, which hot reload in
  place).
- Android `VirtualizedList`: history prepended above the rows (also when a
  bounded window drops rows at its other end) restarts the prefetch ramp of
  that side only, like appended pages; the rows laid out on the other side
  stay bound instead of being recycled and bound again.
- Android cell binds: the pool key of a cell view is a property bit set
  (no sorting/joining strings), image request identity is the immutable
  request itself (no joined signature), and drag and tap-effect programs
  are parsed once per distinct source (`PamParseCache`; iOS: drag configs).
- Android: `ActivityIndicator` no longer inflates the theme's
  AnimatedVectorDrawable it immediately replaces (15-25 ms on the UI thread
  for each new spinner, e.g. a list's "loading older rows" cell).

## 1.28.0 - 2026-10-07

- `KeyboardAvoidingView` works inside `Modal` and `BottomSheet` surfaces.
  On Android a modal is its own `Dialog` window: the activity window never
  receives that window's IME, so a modal's KAV read a zero inset (and
  mounting one replaced the screen KAV's window-inset listeners, which its
  unmount then cleared). A KAV inside a modal now follows the IME of the
  modal's own window, frame by frame through `WindowInsetsAnimation`, and no
  longer touches the activity window's listeners.
- Engine: per-surface keyboard insets
  (`Engine::set_surface_keyboard_inset`,
  `pam_native_engine_set_surface_keyboard_inset`). The `resize` (RN
  `height`) and `padding` behaviors of a KAV inside a modal are laid out by
  the engine above that modal's keyboard (RN `relativeKeyboardHeight`,
  including `keyboardVerticalOffset`): the content box shrinks, so flexible
  and absolutely positioned descendants (a bottom palette) move above the
  keyboard. The root keyboard inset still never reaches a modal, and a
  modal's keyboard never moves the screen below it.
- Android: `pan` KAVs inside a modal translate natively against the dialog
  window's IME; an interactive `BottomSheet` keeps lifting itself and its
  KAVs only avoid what that lift leaves.
- iOS: modals publish the keyboard overlap measured in their own coordinate
  space; the engine lays out `resize`/`padding`/`position` KAVs inside a
  full-screen or dialog modal and the frames animate with the keyboard's
  duration and curve.
- Templates accept React Native's KAV behavior names: `height` (= `resize`)
  and `position` (= `pan`).

## 1.27.1 - 2026-10-07

- Android: appending a page to a `VirtualizedList` (or raising the adaptive
  prefetch distance during a fling) no longer lays out and binds the whole
  prefetched area in one frame. The off-screen layout space shrinks at once
  but grows back by at most one row per layout pass, restarting from the
  viewport when rows are appended. On a Galaxy S10 a device-gallery grid
  fling went from p99 41 ms and ~5 missed vsyncs per run to p99 29 ms and
  none (jank 3.7% → 2.9%).
- Android: `MediaLibrary::assets()` and `albums()` sort through the SQL sort
  order (`date_added DESC, date_modified DESC, _id DESC`). MediaProvider on
  Android 11/12 ignored the structured sort columns and returned the oldest
  media first; pages are now newest first like the camera roll (iOS already
  sorted by `creationDate` descending).

## 1.27.0 - 2026-10-07

- Keyed `VirtualizedList` sections for tabs over one list: rows set
  `listSection` (`Element::listSection()`) and the list `activeSection`
  (`VirtualizedList::activeSection()`). Unsectioned rows (header, sticky tab
  rail, footer) are always shown; rows of inactive sections stay mounted and
  hidden, so switching tabs is a property update: no PHP rebuild of the rows
  and no remount.
- Engine: every section of a contiguous block is laid out from the block
  origin, so row frames never depend on the active section, and a vertical
  list reuses the previous extent of rows off the dirty path (a section
  switch or one changed row no longer re-measures every row). Clean subtrees
  under a dirty node keep their previous frames in incremental layouts
  (they were dropped and re-sent).
- Android: the adapter lists only shared and active rows; holders of an
  inactive section are recycled into the shared pool while their views stay
  materialized (parked) with their decoded bitmaps, and binding them again
  reattaches the same views. Each section keeps its own scroll anchor while
  the rail is pinned; a first visit starts with the rail at the top. Parked
  rows not bound after a switch, and all of them under critical memory
  pressure, return to ordinary recycling.
- iOS: same contract: inactive sections are detached from the list and
  reattached on return, content size and windowing follow the active
  section, and each section keeps its own content offset while the rail is
  pinned.
- Protocol: `ListSection` (524) and `ListActiveSection` (525) property
  identifiers (append-only).
- Benchmarks: `mount-scenarios` adds chat-details tabs over one
  `VirtualizedList` (header, sticky rail, 40 rows with a photo per tab,
  switched back and forth 9 times) built by rebuilding the active tab
  (`details`) or with keyed sections (`details-keep`), with tap-to-commit and
  tap-to-frame latency. API 35 emulator (SwiftShader, benchmark build,
  4 runs, 28 returns to a visited tab):
  - native commit of a switch back: 1.9 -> 0.5 ms (median), p90 2.2 -> 0.5;
  - image decode / texture upload after a switch: 16.9 / 3.3 -> 0 / 0 ms;
  - tap to first presented frame: median 32.9 -> 28.4 ms, p90 40.7 -> 35.5;
  - the remaining latency is the PHP render of the screen (about 24 ms in
    both modes here, where the rows are inline template elements);
    memoized row components keep it to the rail.
- See [migration notes](docs/migration-1.27.0.md).

## 1.26.0 - 2026-10-07

- Android images decode at the display size: a source larger than its view
  is subsampled and then scaled in the same `BitmapFactory` pass to the
  smallest size that still covers the view (`resizeMethod` `auto`/`resize`),
  instead of keeping up to twice the view's pixels per edge. A 1080x1350
  photo in a 360 px grid cell now holds 360x450 pixels (was 540x675).
  Tiled (`repeat`) images only subsample; `scale`/`none` are unchanged.
- Android photos decode to `Bitmap.Config.HARDWARE` on API 28+ (GPU memory
  only: no heap copy and no texture upload in the first frame that draws
  them); opaque JPEGs use `RGB_565` on API 26-27. Inline `data:` glyphs and
  images under 128x128 px stay `ARGB_8888`. Software canvases (shared-element
  snapshots, non-accelerated windows) draw a heap copy instead of failing;
  blur already copied. MediaStore thumbnails follow the same storage.
- Android decoded-image memory cache is sized from
  `ActivityManager.memoryClass` (1/8, 1/16 on low-RAM devices, 8-64 MiB)
  instead of a fixed 32 MiB.
- Android releases the bitmap of an `Image` hidden by an ancestor (a covered
  route, an inactive tab or page) or detached from the window, so the memory
  cache bound really bounds decoded images. Showing it again restores it in
  the same frame from the memory cache, or decodes it again without repeating
  load events. Animated, inline and non-memory-cacheable images are kept.
- Android mount: a new image drawable no longer requests a layout pass of the
  engine-sized `ImageView` (one ancestor re-measure per arriving photo), each
  ancestor is invalidated once per commit instead of once per laid-out
  descendant, and the view prewarm pools refill on idle after a commit drains
  them, so the next large subtree takes ready views. Commits emit
  `PamCommit.mutations`, `PamCommit.lists` and `PamCommit.layout` trace
  sections.
- iOS: network, media-cache, bundled `asset://`, `pam-file://` and `file://`
  images decode through ImageIO at the size that covers the view (both
  edges; a portrait photo in a square cell was decoded to the cell's longest
  edge and upscaled), and small images are decoded off the main thread with
  `preparingForDisplay()`. The encoded media memory cache (1/32 of RAM,
  16-96 MB) and the inline glyph cache (2-8 MB) are sized from physical
  memory.
- No PHP API, protocol identifiers or dependency requirements changed.
  Rebuild the Android and iOS hosts; see [migration notes](docs/migration-1.26.0.md).
- Measured on an API 35 emulator (SwiftShader, release-optimized benchmark
  build, 4 runs each) with a synthetic profile (header + 3-column grid of 30
  photos), a 20-row tab switch and a full-screen video page swap:
  - video page swap: worst frame p90 56.7 -> 34.1 ms (median 27.0 -> 16.2),
    slow frames 21 -> 16, slow UI-thread frames 16 -> 3, worst UI-thread
    frame 16.1 -> 5.7 ms;
  - tab switch: mount 9.1 -> 4.1 ms (median), worst UI-thread frame 11.7 ->
    4.5 ms, slow frames 12 -> 9;
  - profile first open: mount 6.6 -> 4.4 ms, worst UI-thread frame 404.8 ->
    262.3 ms (SwiftShader-bound first draw);
  - after a navigation tour: native heap 60-82 -> 32 MB, PSS 97-122 -> 72 MB
    (the emulator does not attribute GPU buffers to the app's PSS).
## 1.25.4 - 2026-10-07

- Android lint (`lintDebug`, warnings as errors) passes with zero findings.
- Android: the process-scoped `PamRuntime` holds its Activity context only
  weakly (falling back to the application context) and drops it on `detach`,
  so a destroyed Activity is no longer retained through `PamRuntimeHost`
  (StaticFieldLeak).
- Android: `PamNotificationCredentials.replace` validates and seals every
  token first and clears and writes the store in a single commit; an invalid
  entry leaves the previous credentials intact instead of an emptied store.
- Android: the `PamList.layout` trace section is always closed, also when
  layout throws (UnclosedTrace).
- Android: the bottom-anchored window-sized modal child uses a named physical
  gravity constant (its left margin is the engine's physical x).
- Lint suppressions limited to verified false positives, each justified in
  place: `WrongConstant` on `TextView.breakStrategy` (Layout and LineBreaker
  constants are equal; LineBreaker is API 29, minSdk 26) and
  `UnusedResources` for the CLI-managed splash drawables.
- Rust: `cargo clippy --all-targets -D warnings` is clean on the toolchain in
  use (collapsible `if` in `appearance.rs`, `app_icon.rs` and `mobile.rs`;
  `double_ended_iterator_last` in `layout.rs`). No behavior change.

## 1.25.3 - 2026-10-07

- Android: a hidden route mounted outside a Choreographer frame (a direct
  commit, not an engine batch) is laid out on the frame after the one that
  lays out its mount, as 1.25.0 intended. Before, its release callback ran in
  the very frame that mounted it (frame callbacks precede the traversal), so
  mount and first layout shared a frame.
- Android: an attached `PamNavigationHost` mounts a route straight through its
  route controller and restores its position with
  `detachViewFromParent`/`attachViewToParent`. A new screen enters the window
  once instead of being attached, detached for its fragment and moved back
  (three attaches and two detaches of the whole subtree).
- Android and iOS: a drag whose settle completes within the release (reduced
  motion, or system animations off) reports `onGestureSettle` after
  `onGestureEnd`, never before it.
- Android: a text input with a mask or currency format turns IME
  suggestions off (`TYPE_TEXT_FLAG_NO_SUGGESTIONS`); the IME composed over
  text the formatter rewrites on every keystroke. iOS: formatted fields turn
  autocorrection and spell checking off.
- Android 12+: a `backdrop-filter` container no longer redraws on every
  frame of an idle screen. It re-records what is behind it only in frames
  where something in the window changed; before, its own invalidation
  scheduled the next frame forever (continuous rendering, and a main thread
  that never went idle, which hung `waitForIdleSync` in tests).
- Android: a visible DevTools overlay moved to another window resumes its
  frame-rate loop there. iOS: the overlay's `CADisplayLink` (which retains
  its target) runs only while the overlay is in a window, so a removed overlay
  is released instead of ticking forever; showing it twice no longer adds a
  second display link.
- iOS parity written on Linux, not compiled: XCTest
  `testReducedMotionDragSettleIsReportedAfterTheRelease` and
  `testVisibleDevToolsOverlayIsReleasedAfterLeavingItsWindow`; validate on a
  Mac. New Android instrumented tests
  `reducedMotionDragReportsItsSettleAfterTheEnd` and
  `backdropFilterRedrawsOnlyWhenTheWindowChanges`.
- The Android instrumented suite is green and deterministic on API 26, 31,
  35 and 36 with system animations on or off: frame-ordered assertions wait
  for rendered frames (`awaitFrames`) instead of `waitForIdleSync`/sleeps,
  tests that observe motion in flight enable animations through
  `PamAnimationsEnabledRule`, window captures wait for a stable composited
  frame, the layout-origin test expects edge-snapped sizes (1 px at density
  2.75), the status-bar and transition-layer tests follow the 1.25.0
  transition timing, the double-tap test dispatches both taps in one main
  thread message, the controlled-input echo test types into the field, the
  rapid formatted input test waits until the IME serves the focused field
  before its key burst, and the DevTools test no longer waits for an idle
  main thread (its snapshot checks use JUnit instead of Kotlin `assert`, a
  no-op on Android). The reload and crypto bridge tests no longer read the
  PHP report list while the runtime thread appends to it (a
  `ConcurrentModificationException`).
- No PHP API or protocol identifiers changed. See
  [migration notes](docs/migration-1.25.3.md).

## 1.25.2 - 2026-10-07

- Android device-gallery images (`content://media/...` photos and videos,
  including the Files collection `MediaLibrary::assets()` pages) up to 640 px
  load from the platform thumbnail cache (`ContentResolver.loadThumbnail`)
  and are downscaled to cover the cell, instead of reading the whole file
  into the heap and decoding it. Videos show a frame instead of failing to
  decode after reading up to 16 MiB. Natural size events still report the
  MediaStore width and height. Larger views and other sources keep the
  regular decode.
- iOS: `ph://` photo-library sources of video assets draw their poster frame
  (previously an image error), matching Android.
- No PHP API, protocol identifiers or dependency requirements changed.
  Rebuild the Android and iOS hosts; see [migration notes](docs/migration-1.25.2.md).
- Measured on a Galaxy S10 (Android 12) Create gallery, 4 columns, 14 flings:
  janky frames 7.9% → 4.0% (p99 61–81 → 44 ms); app-process GC time during a
  14 s trace 1.12 s → 0.14 s.

## 1.25.1 - 2026-10-07

- VirtualizedList/VirtualGrid cells include their root's margins, like React
  Native/Yoga: a content-sized cell's slot (row height, or column width in a
  horizontal list) is the root's margin box, and the root is inset by its
  margins on every side. An authored `height` (`width` horizontally) stays
  the root's own height and the margins are added around it; `rowHeight` of
  a horizontal list stays the slot extent. Applies to grid rows (the tallest
  margin box) and `fullSpan` cells. Before, the margins were dropped from the
  slot and the root sat at its top-left corner.
- Android and iOS size and position cell holders from the margin box
  (content size, item starts and the visible window on iOS).
- Sticky children of a `ScrollView` (and sticky virtual list cells on iOS)
  pin and are pushed by their margin box, like React Native's sticky header
  wrapper: a pinned header keeps its top margin above it.
- No PHP API or protocol identifiers changed. See
  [migration notes](docs/migration-1.25.1.md).

## 1.25.0 - 2026-10-07

- `Navigator::prewarm($route, $params)` mounts a screen ahead of navigation,
  hidden under the current one; a following `push()`/`navigate()` with the
  same route and params reuses it (same element, views and first layout), so
  the transition starts on the next frame. One prewarmed screen is kept; it is
  released after 4 s unused or by any other navigation. `isPrewarmed()`,
  `cancelPrewarm()` and the static `Navigator::isPrewarming()` (true while a
  prewarmed screen renders, so `mount()` can defer focus-only work to
  `navigationFocused()`) complete the API. Call it from a row's `on:pressIn`.
- Android: a route mounted hidden is measured and laid out on the frame after
  its mount (the push transition waits that frame), so mount and first layout
  never add up in one frame; a route moving inside its navigation host is
  reordered with `detachViewFromParent`/`attachViewToParent` instead of
  leaving the window, so a press in progress on the Inbox is no longer
  cancelled and kept-alive routes keep their views and list layout.
- Android: a hidden virtual list (`!isShown`) creates its cells within 5 ms
  per frame and finishes them on the following frames (10 ms once shown);
  cell extents are laid out at once. The first layout after a commit starts
  at `initialScrollIndex` instead of binding position 0 and scrolling a frame
  later. A list resting at its start whose rows all fit is no longer treated
  as "at its end" when its viewport shrinks (an Inbox banner no longer jumps
  the list to its last rows).
- Android: the outgoing screen of a navigation transition is drawn into a
  hardware layer for the duration of the animation instead of re-rendering
  its translucent subtree every frame.
- iOS parity (written on Linux, not compiled): `PamNavigationHost.reorderRoute`
  and `PamRenderer.move` reorder routes without `removeFromSuperview`, hidden
  `PamVirtualListView`s materialize visible cells within 5 ms per frame, and
  the outgoing route is rasterized during the transition. XCTest
  `testReorderingAPrewarmedRouteKeepsItInTheWindow`; validate on a Mac.
- Measured in Zé Chat on a Galaxy S10 (R8 build, cold process, phone lock
  held, five taps of ~95 ms on an Inbox row): the slide starts 15-32 ms after
  the finger lifts instead of ~100 ms, the commit frame drops from up to
  44-49 ms to 21-26 ms on the UI thread and every other frame of the open stays
  under 16.7 ms. New PHP SDK cases and Android instrumented tests
  (`reorderingAPrewarmedRouteKeepsItAttachedAndItsLayout`,
  `hiddenRouteIsNotLaidOutInTheFrameThatMountsIt`); see
  [migration notes](docs/migration-1.25.0.md).

## 1.24.0 - 2026-10-07

- Faster render pipeline, same frames: on the Zé Chat host benchmark suite
  (16 screens, nine interleaved processes per screen against 1.22.7/1.23.1,
  whose render path is identical) the summed per-screen medians fall 34%
  (570.8 to 375.5 ms) and the p90 across processes 38% (625.2 to 387.1 ms);
  per operation, the median falls 30% (1.80 to 1.26 ms). Every encoded frame
  of every benchmark is byte-identical to 1.22.7, and render counts and
  lifecycle hook counts are unchanged.
- Encoder: a subtree the previous frame already emitted is diffed in O(1)
  (only its root placement can change), so patches cost what changed instead
  of the tree size; constant element properties are encoded once per
  template element; long strings (inline images) are validated and copied
  once within a byte budget; node ids come from the binary digest.
- Renderer: compiled component call sites whose evaluated inputs did not
  change skip prop diffing, configuration, contract validation and
  decoration; native elements dispatch straight to the fast path from cached
  style entries (also with dynamic classes, alternating classes and
  environment-dependent styles, now cached per window/container/style
  environment); text-only children interpolate without child render data;
  method event handlers are built once per scope; render data is handed to
  children without copies.
- Runtime: component bookkeeping is updated in place (no quadratic copies
  for long lists); reused subtrees are retained from a cached state list;
  commit visits only components that need attach, resume or effects;
  discarded components and trees are freed without the cycle collector
  (released render references, weak state callbacks, no recursive closures).
  PHP's cycle collector runs between frames once 40,000 roots are buffered
  (`PAM_NATIVE_FRAME_GC=0` keeps PHP's own scheduling, a number sets the
  budget) and at shutdown. The first runtime checkpoint is written after the
  runtime stays up for five seconds instead of in the first frame.
- Hot paths compile to dedicated opcodes (`use function` imports) and
  generated expressions read the missing-value sentinel directly (component
  cache format 6: caches are rebuilt once).
- `Element` exposes its encoding fields as read-only public properties
  (`kind`, `properties`, `events`, `children`, `elementKey`, `domIdentity`,
  `identitySlot`, `reusable`); `TreeEncoder::frameNodes()` returns the last
  frame's nodes. No protocol identifiers, wire format, Android or iOS code
  changed. See [migration notes](docs/migration-1.24.0.md).

## 1.23.1 - 2026-10-06

- iOS: `PamHeldPanGestureRecognizer` imports `UIKit.UIGestureRecognizerSubclass`,
  which declares the `touchesBegan`/`touchesMoved`/`reset` overrides it uses;
  without it the iOS host does not compile ("method does not override any
  method from its superclass"). Found by a Linux Swift 6.4 pre-check (every
  Swift file parses; Foundation-only sources type-check); a full Xcode build
  still needs the Mac.
- No PHP API, protocol identifiers, Android code or dependency requirements
  changed. Rebuild the iOS host; see [migration notes](docs/migration-1.23.1.md).

## 1.23.0 - 2026-10-06

- Notification action endpoints authenticate per account while the app is
  killed: `ActionEndpoint::bearerFromCredential('user_id', 'recipient_user_id')`
  resolves natively the token of the account named by the push data, from the
  new `Pam\Native\Notifications\NotificationCredentials` store
  (`set`, `remove`, `sync`, `clear`).
- Android seals credentials with an Android Keystore AES-256-GCM key; iOS keeps
  them in the Keychain (this device only, after first unlock). Slots are keyed
  by a SHA-256 of the account id.
- A push whose account has no credential sends nothing and is dismissed;
  `NotificationAction::$credentialMissing` reports it. Credentials resolve only
  in headers.
- Android JVM and emulator (API 35) tests cover resolution, Keystore sealing,
  the per-account request and the dismissed no-credential case; the iOS
  XCTests need Mac validation. Rebuild the native hosts; see
  [migration notes](docs/migration-1.23.0.md).

## 1.22.7 - 2026-10-06

- Android scroll views consume an authored content offset once that axis reaches
  its requested position. Later child layouts or insertions no longer replay a
  completed initial offset after the user reaches the last page or scrolls away.
- Requests clamped by insufficient content remain pending until content grows
  enough to reach them. Explicit property changes can request another position;
  end anchoring, keyboard clearance and tokenized scroll requests retain their
  existing contracts.
- Three regressions fail on 1.22.6 and pass with the correction on Android
  APIs 26 and 36; the twelve existing scroll-container regressions also pass.
  Final application swipe/zoom acceptance is separate from these native tests.
- No PHP API, numeric protocol identifiers or dependency requirements changed.
  Rebuild the Android host; see [migration notes](docs/migration-1.22.7.md).

## 1.22.6 - 2026-10-06

- Prebuilt PHP class/template caches recover empty or truncated derived files
  from their unchanged bundle pack on first materialization. Complete caches
  remain untouched; repairs use atomic publication and invalidate only the
  repaired opcode. Failed pack reads remain retryable without adding checks
  to the render hot path.
- Native module completions remain tied to the PHP request that issued them.
  Android and iOS bridges discard callbacks from a previous request, including
  cleanup callbacks and late asynchronous results after hot reload. Internal
  opaque callback IDs prevent reused PHP IDs from consuming unrelated results;
  the public module and wire contracts remain unchanged.
- Compiled image handlers typed as `ImageLoadEvent`, `ImageErrorEvent` or
  `ImageProgressEvent` receive decoded event objects instead of wire strings.
  Direct handlers, explicit event arguments and generated/interpreted template
  expressions share the existing decoder. String, untyped and zero-argument
  handlers retain their contracts; forwarded event objects retain identity.
- Android applies initial rich-text effects once after the complete property
  pass, avoiding repeated content, font, sizing and letter-spacing work while
  native cells materialize. Incremental mutations remain immediate.
- Android batches initial PamContainer background requests and applies the
  final authored colors once. Native controls, ImageBackground and custom views
  keep their existing paths; drawable, ripple, clipping and shadow behavior
  are unchanged.
- Regression coverage exercises actual compiled image callbacks and checks
  text assignments/spans, background pixels, interaction state and incremental
  updates. Local application samples showed less initial main-thread work;
  they do not establish sustained 60 FPS or remove cold shader costs.
- No protocol identifiers or dependency requirements changed. Rebuild the
  application bundle and Android host; see
  [migration notes](docs/migration-1.22.6.md).

## 1.22.5 - 2026-10-06

- Android virtual lists retain native cells when stable keyed rows move within
  the same list. Inserting loading headers or prepending pages no longer
  destroys visible text, decoded images or active row state before RecyclerView
  applies its position changes.
- Regression coverage checks view and decoded-image identity during header
  insertion and pagination, and a delayed native image request without PHP
  callbacks. Moves between different lists retain their existing lifecycle.
- Native Android gestures take over the currently displayed transform instead
  of competing with an unfinished CSS zoom or translation. Independent opacity
  animations continue, and the decoded image remains mounted.
- Adjacent native pan/pinch detectors share their content surface; an explicit
  intervening View keeps independent targets. The iOS renderer implements the
  same shared-target and component-preserving transform contract. UIKit tests
  are provided; iOS execution requires an Xcode host.
- Optional `GestureEvent::nativeScale`, `nativeTranslationX` and
  `nativeTranslationY` report the applied native transform; existing relative
  gesture deltas and positional constructor parameters remain compatible.
- Rebuild the Android host after updating. See
  [migration notes](docs/migration-1.22.5.md).

## 1.22.4 - 2026-10-06

- Android keyboard-aware scroll views follow keyboard animations and native
  focus changes while preserving the authored viewport height. The existing
  `keyboardVerticalOffset` adds focused-field clearance to `keyboardInset`.
- Repeated unchanged keyboard insets and keyboard dismissal preserve manual
  scrolling. Deferred reveal requests ignore stale insets and old focus targets;
  removing a scroll view or its keyboard-aware property releases its observers.
- Android 26–29 detects the real keyboard while the Activity keeps
  `adjustNothing`. Scroll and keyboard-avoiding overlays share one invisible,
  non-interactive measurement window per root, released when unused. Dialogs
  retain their own compatible window-inset path.
- No PHP API, protocol identifiers or dependency requirements changed. See
  [migration notes](docs/migration-1.22.4.md).

## 1.22.3 - 2026-10-06

- Android media observes its route view lifecycle after attachment. A player
  created before the route resumes can start when it becomes visible, while
  host backgrounding, route suspension and manual pause remain respected.
- Initial press and gesture properties are configured together, avoiding
  repeated gesture reconstruction for every property of virtualized rows.
  Subsequent property updates retain their immediate behavior.
- Android packages TTF/OTF font assets without ZIP compression, preserving
  their bytes and allowing the platform to map them directly.
- Android hot reload retains the executing PHP bundle until request shutdown
  finishes. Edits and restores are serialized around that acknowledgement;
  old files remain available for lazy autoloads and obsolete bundles are removed.
- No PHP API, protocol identifiers or dependency requirements changed.

## 1.22.2 - 2026-10-06

- Device bundles omit the official SDK's host sources and documentation while
  retaining PHP, resources and Composer dependencies. Fresh native/native-ui
  templates stay within the development hot-reload limit without manual ignores.
- Pan gestures honor an explicit minimum hold duration before activation.
  The default zero-duration behavior remains immediate. This enables media
  reordering after a hold without dispatching move events to PHP beforehand.
- Android media keeps playback intent separate from host/attachment visibility.
  A late prepare or playback-rate update cannot start sound in the background;
  native pause controls remain respected after resume and hidden views pause.
- Drag can update a referenced numeric/clock label on the native UI thread,
  follow the absolute touch position and retain a continuous release position.
  Existing drag contracts keep their defaults. Android and iOS share the API;
  iOS source validation requires a macOS/Xcode host and was not run here.
- No protocol identifiers or dependency requirements changed.

## 1.22.1 - 2026-10-06

- Navigation sends removal notifications when route instances are actually
  released, including reset, stack pruning and interrupted transitions. Kept-alive
  routes retain their state while parked; ordinary pushes do not remove them.
- Android `p-intersect` observes the drawn viewport through scrolling, detach and
  reattach. It emits only visibility transitions, allowing media to release
  decoders outside the viewport without PHP callbacks for every scroll pixel.
- `ImageEditor::render(imageLayers: ...)` composes private bitmap overlays,
  including a static GIF frame, with normalized geometry and bounded sequential
  decoding. Existing calls remain compatible; Android and iOS implementations
  share the contract. iOS source is included, but was not executed on this Linux host.
- Android development accepts `PAM_NATIVE_ANDROID_DEV_PORT` for concurrent
  projects. ADB maps the unchanged device port to the selected host port.
- No protocol additions or dependency changes.

## 1.22.0 - 2026-10-06

App icons, a React Native-style splash and a shorter cold start. Zé Chat on a
Galaxy S10 (Android 12, dark mode) showed ~1.7 s of a dark splash with no
logo while React Native showed its own splash: the app declared no splash
logo, and Android 12 draws the launcher icon there, which could only be PAM's
generic icon.

- `android.icon` (new): adaptive launcher icon from `foreground`,
  `background` (colour or image) and `monochrome` layers. The manifest icon
  is now `@drawable/pam_launcher`; without `android.icon` it is the bundled
  PAM icon as before. Notification small icons keep `pam_icon`. See
  [App icon](docs/app-icon.md).
- `ios.icon` (new): a 1024x1024 PNG written as `AppIcon.appiconset` with
  `ASSETCATALOG_COMPILER_APPICON_NAME = AppIcon`. iOS uncompiled on the
  release machine; needs device validation.
- `appearance.splash.android12Icon` (new): `"appIcon"` keeps the launcher
  icon on the Android 12+ splash (no `windowSplashScreenAnimatedIcon`), the
  way a React Native/Expo theme does, and the logo only paints the API 26-30
  starting window, so `size` may reach 288 dp (an xxhdpi 864 px bitmap).
  Default `"logo"` is unchanged.
- Android cold start: PHP boots right after the runtime is created. The
  native module registry (~13 ms of UI-thread work on the S10) is built while
  PHP boots; a module call that arrives earlier waits for it. Edge-to-edge
  and the bar colours, which do not change the boot metrics, are applied
  after the launch. The error overlay (~30 views, ~7 ms) is built the first
  time an error needs it.
- iOS: `PamErrorOverlay` builds its toast, inspector and fallback on first
  use. The module registry still starts with the runtime (the launch order
  differs from Android).
- Note for measurements: Android 12 shows the splash icon only for launches
  from the launcher; `adb shell am start` and notification launches get a
  plain `splashBackground` for every app.

## 1.21.0 - 2026-10-06

Keep-alive routes give a stack navigator React Navigation tab-screen
lifetime, and four Android fixes from the Zé Chat device QA on a Galaxy S10:
carousels page one page per fling, a swipe past the last loop no longer
pauses it, and decoded images and video players stop blocking scroll frames.

- Navigation: `Route::screen(...)->keepAlive()` (`Router::keepAlive()`). An
  app that draws its own bottom bar and switches tabs with `navigate()` lost
  the Feed scroll offset on every tab switch: the popped route was destroyed
  and rebuilt at offset zero. A kept-alive entry removed from the stack
  (`navigate()`, `pop()`, `popToTop()`, `replace()`) is now parked mounted
  and hidden, and a push or navigate with the same params reuses it with its
  state, native views and scroll offsets, without a visible jump. Kept-alive
  entries deeper in the stack stay mounted too. An optional `RouteContext`
  predicate limits it to some entries (the own-profile tab, not visited
  profiles); at most three entries per route are parked and `reset()`
  releases them. Parked screens get blur/focus events, not
  `navigationRemoved()`. PHP tests cover parking, reuse, deep entries,
  params and the predicate; instrumented tests cover the native host.
- iOS, navigation: `PamNavigationHost.insert()` reorders a moved route view
  instead of ignoring the move, so a parked route coming back on top is the
  transition destination (Android already moved it). Uncompiled here: needs
  Mac validation.
- Android, paging: Pressable pages consume `ACTION_DOWN`, so a paging
  `HorizontalScrollView`/`ScrollView` first saw the gesture at the
  intercepted move and paged from the dragged offset. A 700 px/250 ms fling
  on a feed carousel skipped two pages; a stale fling flag also skipped the
  snap of a later slow drag. The start page is now recorded in
  `onInterceptTouchEvent`. iOS already reads it in
  `scrollViewWillBeginDragging`.
- Android, lists: at its boundary a virtualized list released every drag to
  its parent even with no scrollable ancestor, so a row Pressable received
  the swipe as a press: each swipe up on the last Zé Chat loop toggled it to
  paused. The list now hands the drag only to an ancestor that can still
  scroll that way; otherwise it keeps it (overscroll), like React Native.
- Android, images: decoded bitmaps call `prepareToDraw()` on the decode
  thread, so the RenderThread texture upload (8.5 ms for a 1080x2042 photo)
  no longer lands in the scroll frame that first draws them.
- Android, video: `MediaPlayer` creation, data source, surface attach and
  detach, commands, progress polling and release run in order on one worker
  thread without a Looper (callbacks stay on the main thread). A feed settle
  that swapped the playing video blocked the UI thread 95-97 ms in binder
  calls to mediaserver. iOS is unaffected: AVPlayer item loading is already
  asynchronous.

Verified on the S10 (Zé Chat QA debug build, feed cold pass of 8 flings):
the Feed keeps its offset across tab switches with no visible jump, and the
remaining cold-pass jank is cell binding of the debug (JIT) build.

## 1.20.2 - 2026-10-06

`MediaPlayer` on Android keeps the video's aspect ratio and a paused player
stays paused. In Zé Chat on a Galaxy S10 a square (720x720) loop with
`resizeMode="contain"` filled the whole portrait screen, stretched and
upscaled (React Native letterboxes it), and the warm neighbour of the Loops
pager (`autoPlay` false, muted) decoded and ran next to the visible loop:
`dumpsys media.player` listed both players RUNNING.

- Android, fit: the `TextureView` fills the player box, so every frame is
  already stretched to the box; `resolveVideoScale` applied the fit scale on
  top of that. The view scale is now the displayed size divided by the box:
  `contain` letterboxes the whole frame, `cover` fills the box and crops the
  overflow (it over-zoomed one axis), `fill` keeps the stretch and `center`
  shows native pixels. Unit tests cover each mode.
- Android, paused players: `MediaPlayer.setPlaybackParams` with a non-zero
  speed starts a prepared or paused player, and every prepare applied the
  playback rate. The rate is applied only when it differs from 1, and a player
  that was not playing is paused again. Verified on the S10: one RUNNING
  player per Loops page, the warm neighbour PREPARED.
- iOS: unchanged. `AVPlayerLayer.videoGravity` already fits correctly and
  `AVPlayer.rate` is only set while playing.

## 1.20.1 - 2026-10-06

A property that gives a node inside a virtualized-list cell its own native
view, or takes it away, no longer rebuilds the whole cell on Android. In Zé
Chat on a Galaxy S10 a double tap on a feed post liked it and its like button
started its pop animation: that View had been flattened (no host property
until the animation appeared), so the renderer dematerialized and rebuilt the
entire post card. The media flashed for a frame, a carousel jumped back to
page 1 while its dots stayed on page 2, the header's "⋯" could vanish and the
double-tap heart, already playing on the UI thread, was dropped.

- Android: when a node's hosting flips (`update()` of a host property such as
  `animation`, `nativeRef`, `opacity` on a layout-only View) inside a mounted
  cell whose root is hosted, only that node is promoted or demoted in place
  (`promote()`/`demote()` with the hosted insertion index and the cell layout).
  The rest of the cell keeps its decoded images, players, scroll offsets and
  running motions. The cell is still rebuilt when the node is the cell root,
  the cell root is itself flattened, or the cell is not mounted
  (`virtualCellHostingRepair`, unit-tested). Verified on the S10: the
  double-tap heart plays its full ~700 ms and a carousel keeps its page.
- iOS: unchanged. It never flattens views, so the same update only applies
  the property to the existing view.

## 1.20.0 - 2026-10-06

Safe areas are per presentation surface. On Android a full-screen `Modal`
that was not `statusBarTranslucent`/`navigationBarTranslucent` showed an
extra status-bar-tall gap at the top (and a doubled gap above the navigation
bar): its Dialog window already starts below the status bar, and the
`SafeAreaView` inside it padded the activity window's insets again. Zé Chat
worked around it by making its modals translucent.

- Engine: every `Modal`/`BottomSheet` is laid out on its own surface
  (`surface.rs`). The surface viewport and the insets its `SafeAreaView`s
  see come from the window insets and a host surface policy,
  `pam_native_engine_set_surface_policy` (`SurfacePolicy`): `0` in-window
  (iOS) - full-screen and dialog modals get every inset; `1` system windows
  (Android 14 and older) - a non-translucent Dialog fits the system bars, so
  its viewport excludes them and its insets are zero, a translucent one is
  edge-to-edge and gets the real insets; `2` edge-to-edge windows (Android
  15+ with target SDK 35+, where `setDecorFitsSystemWindows(true)` is
  ignored) - every Dialog gets the real insets. Bottom sheets never get the
  top inset (snap points resolve below the status bar), and neither does the
  active route of a navigation `formSheet` (and, on iOS, `modal`, a page
  sheet). `position: fixed` inside a modal now anchors to its surface.
  Incremental layout keeps the surface insets.
- Android: the host derives the policy from the release and target SDK
  (`modalWindowSurfacePolicy`) and passes it to the engine before the first
  frame. iOS: the bridge sets policy `0` explicitly.
- Tests: Rust `surface::tests` and layout tests (fitted, translucent,
  enforced edge-to-edge, sheets, content-sized dialogs, incremental relayout,
  sheet routes, FFI). Android `PamSurfaceSafeAreaInstrumentedTest` lays
  modals out with the real engine (debug-only JNI `PamEngineLayoutProbe`) and
  shows them in real Dialog windows: on API 31 the fitted window starts at the
  status bar and the header sits there once (it was twice); on API 36 the
  window is edge-to-edge and the `SafeAreaView` pads once; translucent and
  not, full screen and sheet, top and bottom. JVM `PamModalSurfacePolicyTest`.
  XCTest `PamSurfaceSafeAreaTests` (uncompiled on this release host).
- Apps: a translucent modal wrapped in `SafeAreaView` keeps rendering the
  same; the translucency is no longer needed to avoid the doubled gap.

## 1.19.1 - 2026-10-06

Inline icon images (`data:image/*`, the masks behind an app's icon
component) paint in the frame that lays them out and can no longer vanish.
In Zé Chat on a Galaxy S10 (Android 12), the tab bar "Buscar" magnifier, the
Inbox search field magnifier and the ▶ badge of explore videos sometimes
stayed blank until the screen was rebuilt, and a reopened Profile painted its
first frame with no icons at all.

- Cause (Android): a decode was shared through
  `ConcurrentHashMap.computeIfAbsent` and removed itself from the map in its
  completion stage. A tiny inline decode on the idle inline lane can finish
  before `computeIfAbsent` returns; the completion stage then runs inside the
  map update, `remove()` throws "Recursive update", and the future stored for
  that key is already failed and never removed. While the bitmap stayed in
  memory the 32 ms retry hid it; once photos evicted it (inline glyphs shared
  the 32 MiB photo cache), every later load of that key (same source, same
  64 px bucket: the 22 dp tab magnifier and the 20 dp field magnifier share
  one) failed through the poisoned future, and after two retries the image
  stayed empty for good.
- Android: one load per decoded key is registered with `putIfAbsent` before
  its work starts and unregisters itself by identity when it completes, on
  any thread (`InFlightImageLoads`); a failed load is never reused. Inline
  sources up to 16 KiB decode synchronously on the UI thread in the layout
  pass (well under a millisecond for an icon mask), so an icon is in the
  first frame like a font glyph; they live in their own 4 MiB memory cache,
  which photos cannot evict and only a critical memory trim clears.
- iOS: `data:image/*` sources were not decoded at all (the image stayed
  empty) and `tintColor` on `<Image>` was ignored. Inline images now decode
  synchronously into their own cache (`PamInlineImages`), and `tintColor`
  renders the bitmap as a template in that color (Android `imageTintList`).
  Uncompiled on this release host; listed in `docs/ios-parity.md` for Mac
  validation.
- Tests: `InFlightImageLoadsTest` (a load finishing before `share` returns,
  a failed load, a throwing start, a shared pending load, the synchronous
  inline threshold) with `NativeImagePriorityTest`; XCTest
  `PamInlineImageTests`. Verified on the Galaxy S10 with Zé Chat: the
  reopened Profile, the tab bar and the Inbox paint every icon in their
  first frame.

## 1.19.0 - 2026-10-06

The Android and iOS PHP runtimes have neither ext-sodium nor ext-openssl, yet
the SDK called them directly: `Update\UpdateVerifier` (Ed25519 signature of
signed OTA manifests) and `LocalFirst\EncryptedJournal` (AES-256-GCM) died
with "Call to undefined function" on the device only. Both now go through
`Pam\Native\Crypto`, which the native host backs on Android and iOS with the
same bytes and decisions as libsodium and OpenSSL.

- PHP SDK: `Pam\Native\Crypto::ed25519Verify()`, `aes256GcmEncrypt()`
  (ciphertext . 16-byte tag) and `aes256GcmDecrypt()` (null when not
  authentic). ext-sodium/ext-openssl are used when loaded (desktop, server,
  tests); otherwise the host function `pam_native_crypto()`. With neither
  (a device host older than 1.19.0) they throw `CryptoUnavailableException`:
  `UpdateVerifier` refuses the update with `InvalidSignature`, and
  `EncryptedJournal` throws. Envelopes and signatures are unchanged: a journal
  sealed on desktop opens on a device and back.
- Android: `PamCrypto.kt` behind `PamRuntime.onNativeCrypto` (JNI, synchronous
  on the PHP worker). AES-256-GCM through the platform JCA/Conscrypt;
  Ed25519 verified in Kotlin on every API level with libsodium's rules
  (canonical S, no small-order R or public key, canonical public key,
  cofactorless equation); the platform Ed25519 (API 33+) skips the
  small-order checks, so it is not used. The 76 vectors take 235-291 ms on
  x86_64 emulators (under 10 ms per full verification). R8 keeps the callback.
- iOS: `PamCrypto.swift` installs the provider from `PamRuntime`: CryptoKit
  `AES.GCM`, and `Curve25519.Signing` after libsodium's encoding checks.
  Uncompiled here (Linux); `PamCryptoTests` to run on a Mac
  (`docs/ios-parity.md`).
- Why not compile the extensions: measured with the runtime's NDK flags,
  libsodium 1.0.20 is +267 KB (arm64-v8a) / +406 KB (x86_64) of code per ABI
  before ext-sodium's glue and its AES-256-GCM needs ARMv8 Crypto/AES-NI;
  OpenSSL 3.5's libcrypto is +4.2 MB per ABI. Either also needs a new PAM
  runtime and an iOS XCFramework rebuilt on a Mac.
- CLI: the extension audit now scans the SDK like any package (its own
  sources are clean and `tests/runtime_audit.php` keeps them so) and names the
  device-ready replacement in findings, e.g. `sodium_crypto_sign_verify_detached()`
  → `Pam\Native\Crypto::ed25519Verify()`, `openssl_encrypt()` →
  `aes256GcmEncrypt()`, `sodium_bin2hex()` → `bin2hex()`.
- Not covered: `Store\EncryptedStatePersistence` (XSalsa20-Poly1305
  secretbox) still requires ext-sodium and throws on the device, as before.
  HMAC/HKDF need nothing: `hash_hmac()`/`hash_hkdf()` are core.
- Tests: `tests/Fixtures/crypto-vectors.json` (`scripts/generate-crypto-vectors.php`:
  RFC 8032, GCM spec case 16, 76 Ed25519 and 48 AES-256-GCM vectors including
  S + L, every small-order encoding with and without the sign bit,
  non-canonical and off-curve keys, and mixed-order keys that separate
  cofactored from cofactorless verification) is replayed by
  `tests/native_crypto.php` (extensions, a fake of the host function, seeded
  random cross-checks, journal and OTA interop, fail-closed paths), the
  Android JVM test `PamCryptoTest`, the instrumented `NativeCryptoInstrumentedTest`
  and `NativeCryptoBridgeInstrumentedTest` (PHP → JNI → Kotlin through the
  real runtime) and the iOS `PamCryptoTests`. `tests/device/crypto_runtime.php`
  runs inside the Android PHP runtime. Passing on Android 8.0 (API 26) and
  Android 16 (API 36) x86_64 emulators.

## 1.18.0 - 2026-10-06

First launch after installing or updating an Android app: the PHP bundle is
one asset and the prebuilt component cache is one file. Zé Chat on a Galaxy
S10, release-optimized `.perf` build, process start → first commit (fresh
install each run; the phone was shared with other apps, so runs vary):

| | 1.14.0 | 1.18.0 |
|---|---|---|
| Bundle install (`bundleInstallMs`) | 1,720-2,167 ms | 164-278 ms |
| First launch after install | 2,172-2,683 ms | 453-681 ms |
| Normal cold start | 268-322 ms | 233-313 ms |
| Files created on device by the install | 2,165 | 1,261 |
| APK size | 69.1 MB | 67.9 MB |

- Android CLI: `pam-native build` writes `assets/pam-bundle.pnb` instead of
  ~2,000 `assets/pam/**` PHP assets (and drops 1.14's `pam-files.txt`): an
  index (`<sha256> <size> <p|a> <path>`, `c <compressed> <size>` per chunk)
  and the PHP code (`*.php`, `*.pam`, `pam-prebuilt/`) as independently
  raw-deflated chunks of ~512 KB, stored uncompressed in the APK
  (`noCompress "pnb"`). Images, fonts, CSS and every other file stay plain
  `assets/pam/` entries (`asset://`, fonts and `Files.copyAsset` read them
  from the APK as before) and are listed in the index with their SHA-256.
- Android host: the install starts with the process (`PamBundleInstallProvider`,
  before `Application.onCreate` and the Activity) instead of after the
  Activity is created. One sequential read of the pack feeds compressed
  chunks to 2-4 workers that inflate them and verify each file's size and
  SHA-256 against the index before writing it; plain assets are copied on
  their own thread; directories are created on first use. The index parser
  is hand-written (Regex parsing alone cost ~110 ms on a cold process).
  `PamStartup` (1.15.0) now waits for that install instead of running it.
  Staging, content-addressed activation, release pruning, OTA bundles and
  hot reload are unchanged. Debug/benchmark builds log `bundleInstallMs`
  (the unpack itself) and `bundleWaitMs` (how long startup waited for it).
- PHP SDK: `PamPhpCompiler::prebuild()` writes one
  `pam-prebuilt/components/components.pack` (`PNC1`, JSON index with every
  component's metadata, then class and template sources) instead of four
  files per component (904 files in Zé Chat). A component's class and
  template file (closures + template JSON in one opcode-cached file) are
  written from the pack the first time they are used: beside the pack when
  the bundle is writable (Android, per release), otherwise under
  `PAM_NATIVE_STATE_DIR` (a read-only iOS app bundle), keeping only the
  current pack's files. 1.14 prebuilt directories still load.
- iOS: the app runs `PamBundle/` in place from the signed app bundle, so it
  has no install step to speed up; it gets the same single-file prebuilt
  cache (one bundle file instead of four per component). Uncompiled on this
  release host; listed in `docs/ios-parity.md` for Mac validation.
- What remains of the gap to a normal cold start: creating ~1,260 files on
  f2fs + file-based encryption (~135 µs each, serialized by the kernel, so
  more writer threads do not help) and the opcode compilation + file-cache
  writes of the first PHP run (~130 ms).

## 1.17.0 - 2026-10-06

The mobile PHP runtime has no ext-mbstring (and no intl), so `mb_*` calls in
apps and community packages (`pam-native-calls`'s `Calls::text()`) died with
"Call to undefined function" on the device only; Zé Chat carried its own
partial polyfill. PAM Native now covers it in the SDK and warns at build time
about the extensions it cannot cover.

- PHP SDK: `src/Polyfill/mbstring.php` is autoloaded by Composer before any
  application code and defines 41 `mb_*` functions (every one in common use:
  length/width, substr/strcut/str_split/strimwidth/str_pad/trim, the strpos
  and strstr families, case conversion with all `MB_CASE_*` modes, ucfirst,
  convert_encoding/variables, detect_encoding, check_encoding/scrub,
  ord/chr, numeric entities, settings) and the `MB_CASE_*` constants, each
  only when missing: a real ext-mbstring or an app's own polyfill loaded
  first wins. `Pam\Native\Polyfill\Mbstring` follows PHP 8.5's
  ext-mbstring, including malformed input, substitution modes, full Unicode
  case mapping (final sigma, Turkish ISO-8859-9), East Asian widths and the
  same `ValueError`s, for UTF-8/16/32, UCS-2/4, ASCII, 8bit and every
  single-byte code page. Not covered: SJIS/EUC/BIG-5/GB18030/ISO-2022/UTF-7,
  `mb_ereg*`, `mb_convert_kana`, MIME headers, `mb_send_mail`.
- Why not compile ext-mbstring: +1.14 MB (arm64-v8a) / +1.16 MB (x86_64) of
  code and data per ABI (+2.1 MB of `.so` on x86_64 after page alignment,
  +0.63 MB compressed), measured with the runtime's NDK flags and no
  Oniguruma; it would also need a new PAM runtime release and an iOS
  XCFramework rebuilt on a Mac. intl (ICU, ~35 MB per ABI) stays out.
- CLI: staging an Android/iOS build runs
  `Pam\Native\Tooling\MobileRuntimeAudit` and prints a warning with file
  and line for each function or class (new, ::, extends, implements) of an
  extension the selected runtime does not compile (intl, iconv, zlib, gd,
  curl, dom...) that no bundled file or polyfill declares. Guarded uses,
  package tests/binaries and the SDK itself are skipped; findings never fail
  the build.
- Docs: `docs/platform-runtime.md#php-extensions` lists what Android and iOS
  have (identical sets), the polyfill coverage and the audit.
- iOS: same runtime extension set, so the PHP polyfill applies unchanged; no
  Swift change. Listed in `docs/ios-parity.md` for Mac validation.
- Tests: `tests/mbstring_polyfill.php` (recorded ext-mbstring results; with
  ext-mbstring on the host, every function compared over seeded valid and
  malformed strings in every encoding and substitution mode),
  `tests/runtime_audit.php`, and
  `scripts/android-php-runtime-test.sh`, which runs
  `tests/device/mbstring_runtime.php` inside the real Android runtime: passing
  on an Android 8.0 (API 26) x86_64 emulator and a Galaxy S10 (API 31,
  arm64-v8a). All 1.1M code points were also compared with ext-mbstring
  through every case mode, `mb_strlen()` and `mb_strwidth()`.

## 1.16.1 - 2026-10-06

- Plugins no longer declare a `plugins.share.v1` capability for `share`. 1.16.0
  accepted it at prepare, but the PHP runtime's `Protocol::CAPABILITIES` does
  not list it, so a plugin requiring it failed discovery at startup
  (`pam-native-share-extension` 0.3.0). Prepare now rejects it like any other
  unknown capability, and a test keeps the CLI's plugin capabilities within
  the runtime's. Gate `share` with `pamNative.minimum` 1.16.0 instead.

## 1.16.0 - 2026-10-06

Plugins configure the content they receive from share sheets per
application. Before, `pam-native-share-extension` hardcoded `*/*` (Android
`SEND` and `SEND_MULTIPLE`, iOS any file), so every app using it was offered
for every share, PDFs included.

- Plugin manifests declare `share` (`configKey`, default `accept` and
  `multiple`) with the new `plugins.share.v1` capability. Applications
  override `accept`/`multiple` under `plugins.<configKey>` in
  `pam-native.json` (new `plugins` section).
- Android prepare adds one `SEND` intent filter per accepted type to the
  launcher activity, with `SEND_MULTIPLE` only for the types in `multiple`,
  merged with `android.shareTargets`.
- iOS prepare replaces the plugin Share Extension's
  `NSExtensionActivationRule`: text/URL, image and movie counts for
  `text/plain`, `image/*`, `video/*` and `*/*` (unchanged legacy rule), and a
  `SUBQUERY` type-identifier predicate for specific types such as
  `application/pdf`. Uncompiled on this release host; listed in
  `docs/ios-parity.md` for Mac validation.
- Prepare fails on a `plugins` key no installed plugin declares, duplicate
  `configKey`s, invalid MIME types and `multiple` types missing from
  `accept`. JSON schemas and `docs/plugins.md` describe the contract.
- Tests: resolution, merge, Android filters on the real manifest template,
  legacy/media/predicate activation rules, invalid configuration.

## 1.15.0 - 2026-10-06

Telegram-style cold start: the system splash goes straight to the app's first
PHP frame, with nothing in between, and that frame arrives sooner. Measured on
a Galaxy S10 (Android 12), release-optimized `.perf` Zé Chat build, START to
the first frame with content (screen recording) and `Fully drawn`, 3+ cold
starts each (the shared `.perf` install was logged out, so the measured screen
is Auth; it streams in two PHP frames like the Inbox snapshot streams in one):

| | 1.14.x | 1.15.0 |
|---|---|---|
| START → first content frame (video) | 316–399 ms | 269–302 ms |
| Displayed (first window draw) | 213–238 ms, an empty window | = first PHP frame |
| Fully drawn (first PHP frame) | 331–377 ms | 303–316 ms |
| PHP worker start (from process start) | after the first draw | 77–101 ms, in onCreate |
| First-frame view creation | 11–14 ms (spinner alone 10–12 ms) | pooled/warmed |

- Android: the engine library and the bundle resolve on a startup thread from
  the top of `PamActivity.onCreate`; on API 30+ PHP boots before the rest of
  the native surface is built, with the window bounds and system-bar/cutout
  insets from `WindowMetrics` (below API 30 it boots from the held first
  pre-draw, once insets exist). The launch thread runs at display priority,
  which the PHP worker inherits.
- Android: the window's first draw is held (pre-draw) until the first PHP
  frame is committed, so the system splash / starting window stays up until
  the app has content. Released on runtime errors (the overlay or fallback
  must show) and after a 4 s safety timeout. A re-created Activity holds until
  its remount commits.
- Android and iOS: a surface's first batch mounts as soon as it reaches the UI
  thread instead of waiting for the next vsync / display-link tick.
- Android: while PHP boots, the UI thread prebuilds the first frame's views in
  2 ms slices (containers, text, pressables, images, inputs, one list) and
  warms the spinner and scroll classes; the first commit takes them from the
  pool. `ActivityIndicator`'s first instance cost 10–12 ms on the S10.
- iOS: the launch-screen cover is always installed (logo optional) until the
  first PHP frame, hidden on a fatal error and after 4 s; PHP boots with the
  window's safe area when the root view has not been laid out yet. Uncompiled
  on this release host; listed in `docs/ios-parity.md`.
- BottomSheet (Android): the first presentation was sized from
  `displayMetrics.heightPixels` before the dialog existed and never re-sized.
  It now estimates from the covered window and its insets and re-resolves on
  the first layout (and on width changes) within the same traversal. A fitted
  (base) sheet no longer subtracts the status bar twice and rests on the
  navigation bar; an edge-to-edge sheet (`navigationBarTranslucent` /
  `statusBarTranslucent`) resolves against the window minus the top inset and
  reaches the screen bottom. iOS already re-sized on layout.
- Navigation: `Navigator::reset()` followed one tick later by a push could
  land natively on the reset route while PHP's current route was the pushed
  one (a cold-start deep link opened the Inbox instead of the chat). When both
  reach the host in one commit, the new routes are created in node-id order
  and Android took the last inserted route as the destination, while the
  FragmentManager re-added each route after the previously added fragment's
  view. Route views now keep the engine's order and the destination is read
  from it, whatever the commit timing. iOS already used the route order.
- Tests: `PamBottomSheetSizingTest`;
  `resetThenPushLandsOnThePushedRouteWhateverTheCommitTiming` (fails on
  1.14.2); XCTest `testResetThenPushInOneCommitLandsOnThePushedRoute`.

## 1.14.2 - 2026-10-05

An `autoFocus` input in a Modal/BottomSheet presented while an overlay
before it closes gets the keyboard again. In Zé Chat, long-press on one's own
message → Editar opened the "Editar mensagem" sheet without the keyboard on a
Galaxy S10 (Android 12), 3 out of 3 times.

- Cause: removing the closing overlay shifts the sheet's index, so the engine
  emits a Move for it. The renderer detached and re-attached the moved view
  even though it kept its place among its host's views. Detaching a
  `PamModalHost` dismissed its Dialog and re-created the window 40 ms after
  it was shown, so the IME the autofocus pipeline had already requested was
  hidden (`HIDE_UNSPECIFIED_WINDOW`) and the new window had no focused
  editor (`SOFT_INPUT_STATE_ALWAYS_VISIBLE is ignored`).
- Android: `move()` leaves the view attached when its hosted position does
  not change; `PamModalHost` keeps its window across a detach that is undone
  in the same main-thread turn (a host that stays detached still closes it);
  the autofocus pipeline logs why it stops (`PamAutoFocus`).
- iOS: `move()` keeps the view in its superview when its sibling position
  does not change (removing it resigned the focused field). Uncompiled on
  this release host; listed in `docs/ios-parity.md` for Mac validation.
- Tests: `PamSheetKeyboardInstrumentedTest.autoFocusInASheetMovedByItsClosingOverlayKeepsWindowAndKeyboard`
  (fails on 1.14.1 with `focus=false`), passing with the rest of the
  render suite on an Android 12 (API 31) emulator; XCTest
  `testMoveThatKeepsThePositionLeavesTheFocusedInputInPlace`. Verified on the
  Galaxy S10: 3/3 openings with the keyboard up and the sheet above it.

## 1.14.1 - 2026-10-05

Pinned sticky headers in `VirtualizedList` and `VirtualGrid` are real,
interactive views (FlashList parity). Zé Chat's ChatDetails had to host its
sticky tab bar in a `ScrollView` because a tap on the pinned tabs reached the
row scrolling underneath.

- Android: the pinned header was a bitmap copy of the sticky cell drawn over
  the list (and re-captured on every frame), so presses, pressed state and
  accessibility went to the row below. It is now a real RecyclerView child:
  the layout manager ignores it (never scrapped or recycled while pinned),
  leaves it out of its child count and appends rows before it, so it stays
  the last child, drawn and hit-tested first. The cell's native views move
  into the pinned holder and back to their row (or unmount when the row is
  gone), so their state (a horizontal tab rail offset) survives pinning. A
  pinned holder owns every touch inside its bounds, its non-interactive
  background included. The next sticky cell still pushes it away. All of it
  runs inside the layout manager's scroll and layout passes: no PHP call and
  no bitmap copy per frame; rows keep virtualizing.
- iOS: ScrollView and VirtualizedList/VirtualGrid hosts hit-test their
  sticky children before the rows (`zPosition` only reorders drawing), so a
  press on a pinned header never reaches the row under it. Uncompiled on
  this release host; listed in `docs/ios-parity.md` for Mac validation.
- Tests: `PamVirtualListStickyHeaderInstrumentedTest` (press on the pinned
  button, background tap that no row receives, pressed state, accessibility
  visibility, push by the next header, VirtualGrid, stepping through the
  list with no blank row and exactly one mounted header, a commit while
  pinned), passing on an Android 12 (API 31) emulator;
  `PamStickyHeaderPositionsTest`; XCTest
  `testPinnedVirtualListHeaderReceivesTouchesInsteadOfTheRowUnderIt`.

## 1.14.0 - 2026-10-05

Per-component render cost and first launch after install (Zé Chat inbox on a
Galaxy S10, release-optimized `.perf` build, against 1.13.3):

| | 1.13.3 | 1.14.0 |
|---|---|---|
| One inbox row (`ChatListItem`), render + encode | 1.79 ms | 0.44 ms |
| Inbox first render (12 rows), render + encode | 43.4 ms | 13.1 ms |
| PHP component discovery on the first launch after install | 2,066 ms | 28-38 ms |
| First launch after install, process start → first commit | 3,396 ms | ~1,750 ms |

Host (`scripts/benchmark-inbox-render.php` / `benchmark-chat-render.php`,
PHP without JIT): inbox first render 9.6 → 2.7 ms, realtime row update
7.7 → 1.9 ms, filter back 6.7 → 1.7 ms; chat first render 17.8 → 7.1 ms,
incoming message 8.9 → 2.7 ms. Encoded frames are byte-identical.

- Templates: every node's directives, attribute classification, events and
  slot split are planned once; resolved styles/values are cached per (node,
  sheet environment, class list, ancestor chain, inherited styles); common
  native elements (View, Row, Column, Text, Image, Pressable...) and
  compiled component tags take fast paths that build each element as one
  object with precomputed constant properties, class tokens and inherited
  text styles. Native property conversions are memoized.
- Template expressions (and `:class` array literals) compile to plain PHP
  closures with the same grammar, eager evaluation order, missing-value
  rules and diagnostics; the closure-tree evaluator stays as reference and
  fallback (a differential test compares both).
- Encoder: memoized component subtrees (keyed rows and component elements)
  are reused through C-level array unions with their callbacks and encoded
  bytes, callback merging is incremental (was O(N) per reused subtree), and
  patches skip unchanged node objects.
- Build-time component cache: `pam-native build` and update bundles run
  `PamPhpCompiler::prebuild()` on the host, writing `pam-prebuilt/components`
  (class, runtime template, generated expressions) keyed by project-relative
  paths and validated by source/stylesheet fingerprints, so an installed or
  updated bundle compiles nothing at boot; an edited component (hot reload)
  still compiles into the writable cache.
- Android: the CLI writes `assets/pam-files.txt`; the first launch copies the
  bundle from that listing in parallel and verifies each file's SHA-256 while
  it streams (no `AssetManager.list()` walk). Debug/benchmark builds log
  `bundleInstallMs` (`PamNativePerf`).
- Runtime: press and gesture handlers that elements wrap to decode payloads
  (`on:pressIn`, `on:pressOut`, `on:pressMove`, `on:doubleTap`, image, media,
  input, modal and sheet events) now mark only their component, like
  `on:press`: one double tap or press-in re-renders one memoized row instead
  of the whole tree (no more `HoldPressable` workaround needed).
- Component snapshots and profiler spans are cheaper per render.

## 1.13.3 - 2026-10-05

- Android: `autoFocus` on an input inside a presented BottomSheet opens the
  keyboard on Android 11-14 (Zé's "Editar mensagem" on a Galaxy S10, where
  1.13.1 still issued no show request). The interactive sheet window keeps
  `adjustNothing` with an unspecified soft-input state, so the system never
  shows the IME when the window gains focus, and a request made before the
  IME serves the remounted input is dropped by the client. While an
  `autoFocus` input is pending, its modal window now asks for
  `SOFT_INPUT_STATE_ALWAYS_VISIBLE` (the platform itself shows the IME for
  the focused editor on focus gain) until the IME is visible (4 s at most);
  the input asks again as soon as the IME creates its input connection; and
  focus/keyboard retries are bounded by wall-clock time (3 s), not by attempt
  counts that a long UI-thread frame could burn in one burst.
- `PamAutoFocus` logcat lines (focus gave up, waiting for window focus,
  connection created, show issued, IME visible) trace the path on devices.
- `PamSheetKeyboardInstrumentedTest`: Zé's flow (kept sheet presented under
  a closing transparent overlay, multiline natively-synced input remounted
  with a new key and `autoFocus`, a 1.2 s UI-thread stall), passing on an
  Android 12 (API 31) emulator with three-button navigation.

## 1.13.2 - 2026-10-05

Zé Chat cold start on Android: a `position: absolute; top: -200px` child of
the root crashed every launch.

- Protocol: a layout frame's origin may be any finite value. CSS offsets and
  negative margins (`top: -200px`, `left: -34px`, `margin-top: -14px`) put a
  box outside its parent; only `width`/`height` must be finite and
  non-negative. The Android decoder read all four values as non-negative and
  threw `ProtocolException("Layout value must be finite and non-negative")`;
  the iOS decoder had the same rule ("Invalid layout value"). Both now read
  origins as finite coordinates and sizes as finite non-negative extents.
- Rust: `Layout::is_valid()`/`sanitized()`. The layout engine sanitizes every
  frame it emits (negative origins are kept), the encoder refuses an invalid
  frame and `decode_batch` rejects one (`ProtocolError::InvalidLayout`).
  `PROTOCOL.md` documents the rule.
- Android: a rejected batch no longer cascades into "Node N cannot contain
  children". The engine had already retained the dropped batch, so later
  patches targeted nodes the host never created. The runtime now replays the
  retained tree: a rejected batch, or a commit that throws part-way, clears
  the renderer (`PamRenderer.resetTree()`) and applies a full remount. A
  failing remount is reported and not retried.
- iOS: a rejected batch replays the retained tree onto a fresh renderer on
  the same host view.
- Tests: one golden negative-origin batch pinned by Rust, Android and iOS;
  invalid frames (NaN/infinite origins, negative/infinite sizes) rejected on
  all three; engine negative offsets and margins; instrumented negative-origin
  mount and reset + remount of a half-applied tree.

## 1.13.1 - 2026-10-05

Zé Chat device QA on 1.12.2 (Galaxy S10, Android 12).

- Android: `autoFocus` on an input inside a just-presented BottomSheet or
  Modal opens the keyboard, also when the input is remounted (a new key per
  open) in a re-presented or already-presented sheet. The renderer waited at
  most 200 ms for window focus and asked the IME once; on Android 11-12 a
  request from a window that is still gaining focus is dropped. It now waits
  for the input's own window focus (`OnWindowFocusChangeListener`), asks that
  window's insets controller (`show(ime())`) and the IMM, and re-asks until
  the IME is reported visible. The modal no longer moves focus to its first
  focusable (a header button) when an input already took it.
- Android: a `<Modal transparent presentation="fullScreen">` whose flattened
  full-height Column ends in a short options sheet (Zé's OptionDialog) is a
  short sheet over the translucent backdrop again. Every child hosted by a
  full-screen modal was forced to `MATCH_PARENT`, which drew the sheet as an
  opaque full-screen window with its title at the top. Only a child spanning
  the modal fills the window now; a bottom-anchored child keeps its height
  at the window bottom and other children keep their frames.
- `PamSheetKeyboardInstrumentedTest`: remounted `autoFocus` input with a
  focusable header button (first open, re-open, remount in an open sheet),
  and a screenshot pixel test of the transparent options modal (backdrop
  over the screen above, white sheet in its 44 % frame).
- iOS needs no change for either issue beyond 1.12.2 (`autoFocus` retried
  after presentation; no layout-only flattening).

## 1.13.0 - 2026-10-05

Cold start (Zé Chat on a Galaxy S10, release build): first PAM frame
870 ms -> 290-370 ms; the logged-in inbox shows its rows ~470 ms after launch.

- Component discovery no longer re-tokenizes every `.pam` file on each boot.
  An unchanged component (xxh128 of its source, the `src/app.css` location
  and every stylesheet it imported) reuses its cached class/tag, and its
  template tree is decoded lazily on first render. Zé Chat (103
  components, 4.3 MB of source): 590 ms -> 16 ms per cold start. Editing a
  component or any CSS it imports still recompiles it.
- An unchanged dimensions event (hosts re-send the window on every surface
  bind, including right after boot) keeps the `WindowMetrics` instance and
  no longer invalidates and re-renders the whole tree. Android exports the
  full style environment in `PAM_BOOT_METRICS` so the first event matches.
- `android.benchmarkApplicationIdSuffix` and `pam-native build --benchmark`:
  the installable release-optimized variant (R8, non-debuggable, baseline
  profile, signed with the local debug key) is written to
  `dist/<name>-<version>-android-benchmark.apk` and can install beside
  production for cold-start measurements; such builds omit Firebase.
  `run --release`, `benchmark` and `profile` use the same package.
- The Android baseline profile covers the whole `dev.pam.nativeapp` host.
- Android: an OTA slot activated over an older APK bundle is discarded when
  a new APK ships a different embedded bundle, so a reinstall never keeps
  running the previous PHP release until `pm clear`.
- iOS parity: the component cache and lazy templates are shared PHP; the
  stale OTA slot rule (keyed on the embedded `manifest.sha256`) and the full
  `PAM_BOOT_METRICS` environment are ported. **Uncompiled; needs Mac
  validation.**

## 1.12.2 - 2026-10-05

- Android: a BottomSheet with `keyboardBehavior="interactive"` (Zé's "Editar
  mensagem") rides above its own keyboard again. The sheet window keeps
  `adjustNothing` and read the IME from its content view, where a window
  fitting system windows (Android 11-14, the Galaxy S10) had already
  consumed the insets, so the field and Save button stayed behind the
  keyboard. The IME is now read on the dialog's decor view and followed
  frame by frame (`WindowInsetsAnimation`); the sheet's bottom edge is put
  on the IME top from the real window geometry (edge-to-edge or not).
- The covered window ignores the sheet's keyboard: a panning
  KeyboardAvoidingView (the chat composer) only avoids the IME of its own
  focused window, like the root host since 1.12.0.
- While the keyboard lifts a sheet, a tap on its upper part is no longer
  taken for a backdrop tap and dragging starts from the lifted position.
- `autoFocus` inside a sheet waits (up to 1 s) for the sheet window's focus
  before opening the keyboard.
- `PamSheetKeyboardInstrumentedTest`: tapped and auto-focused sheet inputs
  end directly above the IME with Save visible; the base composer and root
  IME inset stay at 0; Back settles the sheet.
- iOS: presented sheets follow `keyboardWillChangeFrame` with the keyboard's
  duration and curve, the screen below ignores the keyboard of an input
  inside a presented modal, and `autoFocus` inside a sheet runs once it is
  presented. **Uncompiled; needs Mac validation.**

## 1.12.1 - 2026-10-05

- Android: taps inside a Pressable nested in another Pressable reach the
  view under the finger again. Hit-slop delegates (every Pressable registers
  a minimum-touch-target delegate, routed before child hit testing) used the
  platform `TouchDelegate`, which re-centres each event in its target: a
  Pressable panel inside a Pressable backdrop sent every tap to the child at
  its centre, so all tiles of Zé's message-actions overlay fired the 5th
  ("react"). Delegates now keep the touch position (clamped onto the target
  only for slop points) and large-enough targets are not delegated at all.
  `PamNestedPressableInstrumentedTest` taps 12 tiles in nested Pressables and
  in a re-opened Modal and expects 12 distinct ids.
- Bottom sheets (Android and iOS) start drag-to-close only when the
  scrollable under the finger is at its top (gorhom semantics), instead of
  checking the sheet's non-scrolling direct child; a downward drag inside a
  scrolled list scrolls it. `PamSheetNestedScrollInstrumentedTest`.
- iOS needed no hit-test change (UIKit hit testing never re-centres); the new
  `PamNestedPressableTests` and the sheet change are **uncompiled and need Mac
  validation**.

## 1.12.0 - 2026-10-05

Keyboard, safe-area, input and text-fit fixes from Zé Chat device QA
(Galaxy S10, Android 12, three-button navigation).

- Keyboard avoidance is laid out by the engine. Hosts report the visible IME
  height (`pam_native_engine_set_keyboard_inset`; Android `WindowInsets` IME,
  iOS `keyboardWillChangeFrame`) and a `KeyboardAvoidingView
  behavior="pan"` that ends a vertical container (a chat composer after a
  flexible timeline) is laid out directly above the keyboard while the
  flexible siblings shrink, like `adjustResize` / react-native-keyboard-
  controller. The composer is visible, tappable and reported at its real
  bounds; the timeline keeps its last rows above the composer. Modal content
  is excluded (modal windows resize themselves). See
  [docs/android-safe-area.md](docs/android-safe-area.md).
- Android: a translated keyboard-avoiding container is lifted above siblings
  with a higher `z-index` (the composer was drawn under a `z-index: 1`
  timeline); the root host's inset handling keeps running while a KAV is
  mounted; the IME height is reconciled from the settled window insets.
- Closing the keyboard with Back or the IME key while an input keeps focus
  blurs it, so `on:blur` handlers restore resting layout (the composer went
  under the navigation bar).
- A window covered by a dialog, BottomSheet or permission prompt keeps its
  safe-area insets and ignores that window's IME.
- Controlled inputs: a rendered value echoing an older change event never
  overwrites newer IME text (React Native `mostRecentEventCount`; dropped
  characters such as "qa teste" -> "qa test"); authored values still apply.
  Plain inputs no longer remove a digit on Backspace ("J6pKK..." -> "JpK"):
  the masked-input digit rule now applies only to formatted inputs. iOS has
  the same echo guard.
- Text keeps its measured (ceiled) pixel width and height when frames are
  snapped, and a parent snapped one pixel narrower than its fractional frame
  is no longer treated as a reduced viewport. Fixes clipped avatar initials
  ("QA" drawn as "Q") and ellipsized bold labels ("Curtir" -> "Cur...",
  "Salvar" -> "Salv...").
- Modals: the dialog is tracked before it is shown, Back (down and up) is
  owned by the modal window, legacy cancellation suppresses the navigator
  Back, and a sheet opened while the keyboard hides settles at the bottom.
- PHP `error_log()` and logged errors reach logcat (tag `PamPHP`) for the
  whole process lifetime, including re-attached Activities.
- Tests: `PamKeyboardInstrumentedTest` (composer above the IME, Back blur,
  stale echoes, Backspace burst, unfocused window insets, overlay -> sheet in
  one commit), `PamTextClipInstrumentedTest` (pixel tests), engine layout
  tests, JVM and XCTest echo tests. iOS changes are not compiled here and
  need Mac validation.

## 1.11.1 - 2026-10-05

- `:key` (or `key`) on a `p-for` child is the loop identity exactly like
  `p-key`: the component instance, identity slot and native id follow the
  item, and duplicate keys are reported. Unkeyed loops keep one identity per
  iteration index.
- New device-path tests drive `p-for` loops of components (`:key`, `p-key`,
  unkeyed) through the runtime, decode the committed frames like a native
  host and dispatch presses by native node id with a pointer payload: every
  iteration runs its own callback on its own component instance across
  reorders and conditional siblings.

## 1.11.0 - 2026-10-05

Unkeyed siblings keep their native identity when a conditional sibling
appears or disappears (React-like reconciliation). Behaviour change: apps no
longer need `:key` on every sibling of a `p-if` to avoid remounts.

- The tree encoder identifies unkeyed children by their static slot (template
  position or builder argument position) instead of their output index. A
  false `p-if`, the inactive `p-if`/`p-else` branch, `If`/`Show`/`Match`/
  `Await` blocks, an empty `p-for` and `null`/`false` children passed to the
  Element API (`View`, `Column`, `Row`, `Screen`, `SafeAreaView`, `Pressable`,
  `Grid`, `VirtualizedList`, ...) leave a hole, so the siblings after them
  keep their identity: a sheet `Modal` no longer inherits the native host of
  a removed full-screen overlay `Modal`, and a `VirtualizedList` or
  `TextInput` after a conditional banner is not remounted (no empty timeline
  frame, focus and IME are kept).
- `p-for` children are identified by `p-key` (stable across reorders);
  unkeyed loops with more than one item log a one-time development warning.
- Slot content and component roots take the slot they are rendered at;
  slotted children mixed with positional children in PHP builders fall back
  to their position instead of colliding.
- Identities stay encoder-side: the wire protocol is unchanged and both
  Android and iOS apply the resulting moves by id. Unkeyed template nodes get
  new identities once after upgrading (a single remount on the first frame).

## 1.10.0 - 2026-10-05

Lifecycle and mount-cost fixes from Zé Chat device QA.

- Android relaunch after Back at the root no longer stays on the splash/dark
  window. Embedded PHP is now process scoped: a destroyed `PamActivity` only
  detaches its surface and the next Activity re-attaches to the live runtime
  (renderer, modules and callbacks rebound) while the engine replays the
  retained tree as a full mount (`pam_native_engine_remount`), in order with
  the worker's batches. PHP state survives; nothing re-executes. Relaunch
  renders in ~60 ms on the API 36 emulator
  (`PamActivityRelaunchInstrumentedTest`, budget 1 s).
- Root cause of the 1.7.0 Scudo abort ("corrupted chunk header" on the PHP
  worker after the Activity stopped): the bridge stored request-allocated
  (`emalloc`) strings in PHP's persistent ini configuration hash and
  `php_embed_shutdown` freed them with `free()`
  (`zend_hash_destroy` ← `php_shutdown_config`). The ini defaults are now
  persistent strings, and shutting the runtime down never blocks the UI
  thread.
- `CloseApp` (Back at the root of a stack) follows React Native's
  `invokeDefaultOnBackPressed()`: Android 12+ moves the root task to the
  background instead of finishing it; older releases finish and re-attach.
- Native module results above the bridge limit (raised from 1 MiB to
  32 MiB) reach PHP as a `Failure` with a clear message instead of being
  dropped, on Android and iOS.
- Android mount: no full-tree passes per commit. Hosted insertion indexes
  walk the host's children instead of every node, sibling lists use binary
  insertion (prepends were quadratic), only changed virtual lists are
  re-synced, StatusBar merging scans status-bar nodes only and touches the
  window/insets controller only when the merged state changed, host
  background is written on change, local modal triggers skip plain
  pressables, unmaterialized list rows skip layout work. Debug builds on the
  emulator: inline-keyboard tap 2.4 → 1.7 ms, timestamp refresh 1.9 → 1.6 ms
  (p50); release builds were already ~0.6 ms / ~0.8 ms. Batch decode stays on
  the PHP worker thread; prepending a 30-row page mounts no off-screen views
  and keeps the scroll anchor.
- Regression tests: virtual lists never draw a blank viewport when every
  visible cell changes props, is promoted to a host view, resized at the end
  or re-keyed in one commit (`PamVirtualListRebindInstrumentedTest`).
- iOS (written on Linux, bridge syntax-checked, **Swift needs Mac
  validation**): same remount bridge (`pam_native_runtime_remount`),
  `PamRuntime.attach(hostView:)`/`detach()`, `PamNativeViewController`
  re-attaches to the live runtime; renderer uses binary sibling insertion,
  dirty-list syncing and re-binds modal triggers only on structural or marker
  changes.

## 1.9.1 - 2026-10-05

- iOS SQLite reuses compiled statements per database (32-entry LRU keyed by
  SQL, oversized one-off statements excluded, finalized on close), matching
  Android's `SQLiteDatabase` statement cache; `pam-native-nitro` upserts,
  batches and paged reads no longer re-prepare SQL on every call. Statements
  are reset right after use so cached reads never hold a WAL snapshot.
- iOS: `onTextLayout` and `ellipsizeMode="marquee"` on `Text` are owned by
  `PamTextView` (1.9.0); the 1.8.0 UILabel fallback no longer duplicates
  text-layout events or reconfigures `PamTextView`.
- Uncompiled on the release machine (no Xcode); needs Mac validation
  (`SQLiteStatementCacheTests`).

## 1.9.0 - 2026-10-05

iOS rendering parity with the Android 1.2.0–1.7.0 releases (CSS paint and
effects, typography, layout, components and the error overlay). See
[docs/ios-parity.md](docs/ios-parity.md). Swift and the iOS bridge were
written on Linux: the bridge was syntax-checked with the PHP headers, the
Swift sources and the new XCTest suites are **uncompiled and need Mac
validation**.

- Text: `Text` draws with a CoreText layout (`PamTextLayout`) that the Rust
  engine also uses to measure every text box (`pam_native_ios_set_text_measurer`,
  installed before the first frame): React Native iOS line-height rule
  (scaled by `fontScale`), pixel-ceiled sizes, first baselines,
  `numberOfLines` ellipsis modes, `adjustsFontSizeToFit`, nested spans with
  per-span press (`SpanPress`), `text-shadow`, `font-feature-settings` /
  `font-variant-numeric`, `text-align: justify`, `on:textLayout` and marquee.
  A bare `fontFamily` resolves bundled files by React Native conventions;
  `<Icon>` fonts load from `asset://`.
- CSS paint/effects: per-side border colors, per-corner radii,
  `transform-origin` and `%` translations, linear/radial/repeating gradients
  with premultiplied stops clipped to the radius, `border-image` gradient
  rings, multiple/inset/spread `box-shadow` as cached Core Animation shadow
  paths (outer shadows of `overflow: hidden` views live in a sibling layer),
  image `filter`/`blurRadius` (blur with opaque edges + color matrix),
  `backdrop-filter: blur()`, `<Shimmer>`. Filters on non-image views and
  backdrop color functions log a one-time debug diagnostic.
- Layout: the engine owns SafeAreaView insets from boot (window insets set
  before the worker starts, `PAM_BOOT_METRICS` exported, native insets never
  applied twice, geometry changes relayout), `on:layout`, `ScrollView`
  content size (previously never set on iOS), sticky headers in ScrollView
  and VirtualizedList, `<ScrollView keyboardInset>`, lists resting at their
  end stay there, scroll targets use the real viewport, and scrolled-out cell
  views are pooled by kind and property set.
- Components: `MediaReadyEvent` natural size/duration, `on:mediaLoadStart`,
  `on:buffering`; pressed-state `translate` in points; `Toast::message()`
  card; Modal `backdropColor`/`animationType` (incl. `slide-fade`)/
  `transparent`; bottom sheets slide while the backdrop fades and resolve
  `%` snap points against the container minus the top inset.
- Runtime: LogBox-style error overlay (toast, scrollable inspector,
  Dismiss/Copy/Reload, queue and repeat counter, release fallback with retry,
  `devErrorOverlay` → `PamDevErrorOverlay`), coalesced events of removed
  nodes are dropped, media cache identities are hashed once with a fast hex
  encoder.
- CLI/host: `appearance.splash` builds the iOS launch screen
  (`App/PamLaunch.xcassets`, light/dark background, PNG logo) and the host
  keeps the logo until the first frame.
- PHP SDK, Rust workspace, CLI and protocol parity tests passed locally.

## 1.8.0 - 2026-10-05

iOS parity for the 1.5.0 gestures/animations and the 1.1.x native modules.
See [docs/gestures.md](docs/gestures.md), [docs/animations.md](docs/animations.md)
and [docs/native-capabilities.md](docs/native-capabilities.md).

- iOS motion runs on the main thread with no PHP round-trips while a finger
  moves: `PressEvent` coordinates for press/long press, `delayLongPress`,
  press-in/out delays (hold-to-record), `on:doubleTap` with deferred single
  press and `TapEffect` (heart burst), `Drag` (rubber band, drivers on
  `nativeRef` views, snaps with spring/timing settle, threshold/velocity
  release, haptic tick, groups, `dragSnap`), `Swipeable`, animation programs
  and presets, `replayKey`, per-property CSS transitions with `spring()`,
  per-keyframe `easing`, scroll begin/end drag and momentum end with page
  index, list `pagingEnabled`, `on:textLayout`, `ellipsizeMode="marquee"`
  and the `slide-fade` modal. The spring solver matches Android/PHP
  durations exactly.
- iOS native modules: `Http::multipart()` and upload transfers with progress
  and cancellation, `Image::prefetch()`, conversation notifications
  (communication notifications with avatar, inline reply, mark as read),
  durable `Notifications::onAction()` queue with native `ActionEndpoint`
  delivery, `PushRendering` for background (`content-available`) pushes with
  route suppression and `PushMessage::$rendered`.
- `Screen::secure()` on iOS: screenshots cannot be blocked, so secure mode
  shields every window while the screen is recorded/mirrored
  (`UIScreen.isCaptured`) and while the app is inactive (app switcher).
- iOS host: forwards APNs registration, background pushes and notification
  responses; declares `remote-notification` and `INSendMessageIntent`.
- Views with a transform are laid out through bounds/center on iOS.
- Tests: XCTest mirrors of the Android motion, drag, transfer and
  notification suites. Swift sources were parse-checked with Swift 6.1 and
  the pure motion and HTTP logic type-checked and exercised on Linux; the
  UIKit code was not compiled (no Xcode) and needs Mac validation.

## 1.7.0 - 2026-10-05

LogBox-style runtime error overlay. See [docs/error-overlay.md](docs/error-overlay.md).

- **Dismiss fixed**: the old overlay grew with the stack until its Dismiss
  button was pushed under the navigation bar, and any committed frame
  silently cleared it. Dismiss now always closes the error, Back closes the
  inspector, a dismissed error is not re-shown until the runtime reloads (no
  re-show loop), and the overlay never swallows touches outside its toast.
- **Debug builds**: non-fatal errors show a compact bottom toast that
  expands into a full-screen, scrollable inspector: exception class and
  message in large text, app frame first with app-relative paths
  (`/data/user/0/<pkg>/files/pam/releases/<hash>/` stripped), source
  snippet, collapsible framework/vendor frames, wrapped monospace stack,
  Dismiss / Copy / Reload, and `‹ 1 / N ›` for queued errors (repeats count
  as `×N`). Fatal render/boot errors open the inspector directly. Respects
  safe areas and the light/dark appearance.
- **Release builds never show stacks**: non-fatal errors are logged only;
  fatal errors retry with a fresh runtime and then show a localized
  "Something went wrong" / "Algo deu errado" screen with **Try again**
  (event-handler errors no longer reload the whole app). `pam-native.json`
  `devErrorOverlay`: `true` (default, debug only), `false`, or `"always"`.
- `App::onError(Closure(Throwable, RuntimeError))` / `offError()`: crash
  reporting hook (Sentry, observability) for every uncaught error, with
  `phase` (boot, render, event, module), `fatal()`, classified frames and a
  fingerprint.
- **Module failures reach the caller**: `SQLite::execute/query/executeMany/
  transaction` and `Storage::get/set` accept `onError`, and
  `NativeModules::call/callRaw` accept `onFailure`, so failures such as
  "Native module value is too large" go to that callback instead of the
  overlay. Without one they surface as a non-fatal
  `Pam\Native\Modules\NativeModuleException` (a `RuntimeException`).
- SQLite results over the 1 MiB bridge limit fail with an explicit size and
  paging hint; a native module that throws synchronously now completes with
  a failure instead of crashing.
- Diagnostics payload version 2 (`phase`, `fatal`, `frames`, `appFrame`,
  `snippet`, `fingerprint`); version 1 and plain-text errors still render.
- Android strings are translated to Portuguese (`values-pt`).

## 1.6.1 - 2026-10-05

Fixes for the React Native parity releases (1.4.0+), found on a Galaxy S10.

- **Release builds measured text with the estimator**: R8 stripped the JNI
  text-measurement callback (`PamRuntime.onMeasureText`), so minified builds
  silently fell back to the portable estimator (wrong text box heights, e.g.
  line pitch not following `fontScale`). The callback is now kept, with a unit
  test that every JNI callback looked up by the bridge has a keep rule.
- **SafeAreaView inset race**: the runtime now starts with the window safe
  area already set in the engine (and the renderer in engine-managed mode)
  before the first PHP frame, reconciles insets right after the
  off-UI-thread start, and drops any native SafeAreaView padding applied
  earlier, so a root SafeAreaView is never inset twice or not at all and its
  descendants are never shifted.
- `Text::rich()`/`<Span>` and `Icon` no longer require `ext-mbstring`
  (absent from the Android PHP runtime).
- Regression tests: engine layout of the Zé chat header under a top-edge
  root SafeAreaView, renderer ordering (legacy frame → engine insets),
  `lineHeight` × `fontScale` 1.1 parity, ProGuard JNI contract.
- `examples/layout_dump.rs` prints engine frames for a captured render frame
  and window safe area.

## 1.6.0 - 2026-10-05

React Native component parity on Android. See
[docs/react-native-components-parity.md](docs/react-native-components-parity.md).

- `<Icon font name size color>` / `Pam\Native\UI\Icon`: react-native-vector-icons
  glyph maps (`assets/fonts/{Font}.ttf` + `{Font}.json`, or `Icon::register()`)
  rendered as icon-font text, measured like React Native.
- Sticky headers (`stickyHeader="true"`, `Element::stickyHeader()`) in
  `ScrollView` and `VirtualizedList`.
- `VirtualizedList`: multi-column rows and horizontal cells are content-sized
  too (tallest cell per row); `fullSpan="true" (`Element::fullSpan()`, protocol `ListFullSpan` 523) for
  header/footer rows in multi-column lists.
- `:active` now applies like `:pressed`; pressed-state `transform: translate…`
  is in points and applies to `Pressable` (React Native `translateY: 1.1`).
- `MediaPlayer`: `on:mediaLoadStart`, `on:buffering`, `on:ready` with
  `MediaReadyEvent` (natural size, duration); existing handlers keep working.
- `Toast::message()` in-app toast with title and message
  (react-native-toast-message styling, position, duration, colors, font).
  iOS shows the message with the system presentation.
- `<ScrollView keyboardInset>`: keyboard-aware bottom content inset.
- `overflow: hidden` clips to the padding box with inner radii, so border
  rings stay visible around clipped content (avatars), like React Native.
- Bottom sheets: backdrop fade and sheet slide animate independently;
  percentage snap points resolve against the container minus the top inset.
- A bare `fontFamily` resolves bundled files by React Native naming
  conventions (`{Family}-{Weight}.ttf`, `_bold`, …) without synthetic bold
  when an exact file exists.

## 1.5.2 - 2026-10-05

Virtual list layout and scroll fixes (chat timelines).

- **Behaviour change:** single-column `VirtualizedList` cells without an
  authored `height` are now content-sized, like React Native `FlatList`
  cells. `rowHeight`/`estimatedRowHeight` remains the prefetch estimate and
  the extent of empty cells or cells whose content has no definite intrinsic
  height (e.g. percentage-sized media). Previously every such cell was
  clamped to the estimate, so variable rows (chat bubbles, comments) were
  clipped and overlapped. Multi-column grids keep the previous behaviour.
- Intrinsic and flex measurement wrap a column child's text at the child's
  own cross size (its horizontal margins and `min-width`/`max-width`), so
  capped content-sized boxes no longer clip their wrapped lines.
- Android: explicit scroll targets inside rich virtual cells are aligned with
  the adapter's per-cell pixel extents and the list's real native viewport
  (no accumulated rounding drift, no hidden end rows when host insets shrink
  the list). An `initialScrollIndex` applied in the same commit no longer
  overrides an explicit scroll request, and a list resting at its end stays
  there when its cells are re-measured or its viewport shrinks.
- CLI: a linked `git worktree` (whose `.git` is a file) is treated as a
  source checkout, so its locally built engine is no longer replaced by the
  release archive.

## 1.5.1 - 2026-10-05

Render pipeline performance, part 3 (from a Galaxy S10 cold-start trace and
the chat benchmark fixture). Chat fixture on an API 36 emulator, 3 runs
(1.2.2 → this release): scroll jank 6.0% → 2.9%, scroll frame p90/p99 26/61
→ 16/32 ms, typing frame p90 19 → 16 ms; app threads have no frame over
16 ms during scroll in a Perfetto trace (remaining jank is emulator
composition).

- Images: cache identities are hashed once per source and hex-encoded
  without `String.format`, which serialised the three image threads on ICU
  locale locks and accounted for most of their CPU at cold start on device.
- Lists: image and pressable cell views are pooled too; recycled image views
  are cleared so a reused row never shows the previous row's pixels, and
  pressables drop pressed state and local trigger actions.
- OPcache: 128 MB shared memory, 16 MB interned strings and 16000 scripts so
  large apps fit, and freshly installed bundles are cached on first launch
  (bundles are activated atomically by rename).
- iOS: the PHP worker drains events and module results and renders once per
  batch through `Runtime::deferRendering()`/`flush()` (12 ms budget), and
  collects cycles only when idle.
- Android API 36 instrumented suite (268/268), Android unit, PHP SDK and Rust
  tests passed locally. The iOS bridge was syntax-checked only (no Xcode).

## 1.5.0 - 2026-10-05

Gestures and animations on the UI thread (React Native Reanimated +
gesture-handler parity for the Zé Chat rewrite). During a drag or an
animation PHP receives no events; it gets the final semantic event only.

- Press: `on:press`/`on:longPress` handlers typed `PressEvent` receive
  `x`/`y` (RN locationX/Y) and `pageX`/`pageY`; untyped handlers keep the
  empty payload. Hold-to-record works with `delayLongPress` + `on:longPress`
  + `on:pressOut`.
- Double tap: `on:doubleTap` (+ `doubleTapDelay`) defers and cancels the
  single press natively; `tapEffect` (`TapEffect`) plays an animation
  centred on the tap (Reels heart burst) before PHP is notified.
- Drag (`Pam\Native\Animation\Drag`, `:drag` on a pan `GestureDetector`):
  bounded one-axis drag with rubber band, per-frame drivers on `nativeRef`
  views (opacity, translate, scale, rotate, borderRadius), snap points with
  spring or timing settle, distance/velocity thresholds, haptic tick, groups
  and programmatic `dragSnap="index@request"`. `GestureEvent` gains
  `snapIndex`/`thresholdReached`; new `on:gestureSettle`
  (`GestureSettleEvent`).
- `Swipeable` (PHP and `<Swipeable>` tag): left/right action panels, spring
  open/close, one open row per group, `closeRequest`.
- Animation programs (`Pam\Native\Animation\Animation`): timing, spring,
  set, wait, sequence, with, then, delay, repeat and replay `key()`, attached
  with `:animation` on any element or `<Animated :animation>`; presets
  `heartBurst`, `likeBounce`, `backToTop`, `shimmer`, `pulse`, `marquee`,
  `fadeInUp`; `replayKey`; per-keyframe `easing`.
- CSS transitions keep per-property durations, delays and timing functions
  (delays no longer rejected) and accept `spring(mass stiffness damping)`;
  `Element::transition()`.
- Scroll: `on:scrollBeginDrag`, `on:scrollEndDrag` (velocity) and
  `on:momentumScrollEnd` with the page index (`ScrollPhaseEvent`); lists
  accept `pagingEnabled` (one item per page).
- Text: `on:textLayout` (`TextLayoutEvent`: wrapped and visible lines,
  truncation, line widths); `ellipsizeMode="marquee"`.
- Modal: `animationType="slide-fade"` fades the backdrop while the content
  slides independently.
- Protocol: property IDs 509-522 and event kinds 70-75 (append-only).
- Tests: PHP SDK (new gesture/animation suite), Rust, Android unit (spring
  solver parity with PHP, release rules, bezier, programs) and Android API 26
  instrumented suite 134/134, including drag/swipe/double-tap/paging/text
  layout/modal/program tests that assert no PHP event while the finger moves
  and UI-thread frame work within a 60 Hz budget (story drag p95 ~2 ms).
  iOS decodes the protocol only; its native implementation is pending.

## 1.4.0 - 2026-10-05

React Native typography and layout parity (Android). See
[docs/typography.md](docs/typography.md).

- Exact text measurement: the engine measures every `Text` box with the
  Android text stack that draws it (`pam_native_engine_set_text_measurer`,
  `PamTextLayout`), following React Native: integer (ceil) font pixel sizes,
  hinted glyph advances, kerning, emoji/fallback fonts, `CustomLineHeightSpan`
  line heights, ceil widths, last-line heights and real first baselines.
  `numberOfLines` implies a tail ellipsis. iOS keeps the estimator.
- **Behaviour change:** `includeFontPadding` now defaults to `true` like React
  Native Android (single-line Roboto 14 sp is 49 px instead of 43 px at
  2.625×). Opt out with `include-font-padding: false`
  (`-pam-include-font-padding`), `includeFontPadding="false"` or
  `Text::includeFontPadding(false)`. Text nodes no longer force linear
  (subpixel) advances.
- Nested text: `Text` may contain text and nested `Text`/`Span` runs with
  their own size, weight, style, family, color, background, decoration,
  letter spacing and transform, rendered as one paragraph. `on:press` on a run
  makes it a link/mention (`EventKind::SpanPress`). PHP: `Text::rich()`.
  Whitespace inside `Text` follows JSX.
- `hairline` (= `StyleSheet.hairlineWidth`) and `Ndpx` device-pixel units in
  CSS; `Pam\Native\PixelRatio` (`get`, `getFontScale`, `roundToNearestPixel`,
  `getPixelSizeForLayoutSize`, `hairlineWidth`).
- Yoga layout semantics: border widths inset children and leaf content and
  grow content-sized boxes; `align-items/align-self: baseline` uses the first
  text baseline of container children recursively.
- `on:layout` / `Element::onLayout()` (`LayoutEvent` x/y/width/height relative
  to the parent), on mount and on frame changes, coalesced per frame.
- Safe areas: `SafeAreaView` insets are laid out by the engine for the window
  edges each view touches, at any nesting level (fixes a bottom-only nested
  `SafeAreaView` under a root without the bottom edge drawing under the
  navigation bar). `WindowMetrics` safe areas are correct from the first
  render (`PAM_BOOT_METRICS`) and `Dimensions` is re-sent when insets change.
  New `android.safeAreaBottomFallback` (dp) for devices reporting no bottom
  inset.
- `appearance.splash` (`logo`, `darkLogo`, `size`) for the Android 12+
  SplashScreen icon and the legacy starting window.
- `HttpResponse::date()` no longer uses the PHP 8.5-deprecated
  `DateTimeInterface::RFC7231` constant.
- Protocol (append-only): properties `TextSpans` (501) … `ScrollKeyboardInset`
  (508), events `SpanPress` (66), `Layout` (67), `MediaBuffering` (68),
  `MediaLoadStart` (69).

## 1.3.0 - 2026-10-05

Native CSS visual effects on top of the 1.2.0 complete-CSS compiler and the
1.2.x render-pipeline work:

- CSS gradients: `linear-gradient()`, `radial-gradient()` and their
  `repeating-*` variants (angles, `to <side>`, magic corners, circle/ellipse,
  size keywords, explicit radii, `at <position>`, multiple and double-position
  color stops, hard stops) in `background`/`background-image`, layered over
  `background-color` and clipped anti-aliased to `border-radius`. Stops
  interpolate in premultiplied space like browsers (`transparent` fades never
  darken).
- `<LinearGradient colors start end locations>` with `expo-linear-gradient`
  semantics for React Native ports.
- `border-image: <gradient> 1` paints a gradient stroke that follows
  `border-radius` (story rings).
- `box-shadow`: comma-separated lists, `inset` shadows and spread; CSS blur
  semantics (σ = blur / 2). Outer shadows use cached, downscaled ALPHA_8
  nine-slice masks shared across views and now follow the child's full
  transform (scale/rotation).
- `filter`: `blur()` plus `brightness()`, `contrast()`, `saturate()`,
  `grayscale()`, `sepia()`, `invert()`, `opacity()` and `hue-rotate()`,
  composed at compile time into one color matrix (RenderEffect on API 31+,
  hardware layer paint before). `blur()` below API 31 is now a logged no-op
  instead of a fake elevation.
- `backdrop-filter` on containers (Android 12+): GPU blur/color matrix of
  the content behind the element, clipped to its radius.
- `<Shimmer baseColor gradientColor duration enabled>` skeleton primitive
  (Zé Chat shimmer port, shared frame clock, pauses off screen).
- `<Image blurRadius>` / `filter: blur()` on images now blur the bitmap once
  with opaque edges on every API level (React Native semantics) instead of
  a GPU blur that needed API 31.
- Protocol: append-only property IDs 492–500 (`BackgroundGradient`,
  `BoxShadows`, `FilterColorMatrix`, `BackdropBlurRadius`,
  `BackdropColorMatrix`, `BorderGradient`, `ShimmerGradientColor`,
  `ShimmerDurationMs`, `ShimmerEnabled`).
- Still diagnosed at compile time: `conic-gradient()`, gradient color hints,
  `url()` backgrounds, `drop-shadow()`/`url()` filters, non-neutral
  `background-size/position/clip`. iOS paints colors and the first outer
  shadow only; the new effects log a one-time debug diagnostic there.
- Behaviour change: `background: <color>` now also clears gradients and
  `filter: <function>` resets the other filter functions, as in CSS.
- PHP SDK, Rust workspace (152), Android unit/lint, Android instrumented
  API 36 full suite (123/123) and API 26 effects/paint/renderer suites
  (60, 2 API-31-only skips) passed locally. iOS/Xcode gates were not run.
## 1.2.3 - 2026-10-05

- Fix frames rejected with `DuplicateSiblingIndex` ("Pam Native rejected an
  invalid render frame") after 1.2.1: a reused keyed or memoized subtree that
  moved to another sibling index under the same path kept its cached index,
  for example the previous screen of a navigation stack when pushing a third
  screen, or keyed list rows of a memoized component when items are inserted
  before them. The encoder now re-places the reused subtree root.

## 1.2.2 - 2026-10-05

Render pipeline performance, part 2. Chat benchmark fixture on an API 36
emulator (3 runs, 1.2.0 → 1.2.2): scroll jank 12.1% → 6.0%, scroll frame
p50 28 → 10 ms, send-to-frame 125 → 56 ms, open p50 150 → 85 ms, process
start to first committed frame ~230-330 → ~195-245 ms.

- Navigation: screens below the top of the stack (and outgoing screens
  during a transition) are frozen: their last element is reused while they
  are inactive, their components stay mounted, and they render their latest
  state as soon as they become the top again. Theme, metrics and other
  global invalidations still refresh them.
- Android decoder: `NodeKind`/`PropKey` resolve through dense lookup tables
  and the batch reader uses absolute little-endian reads instead of a buffer
  slice per scalar.
- Android lists: views of scrolled-out cells are pooled by node kind and
  authored property set and reused for cells of the same shape (every
  property is re-applied, so no stale value survives); the holder bound to a
  cell is found through its list instead of scanning every view; created
  nodes are appended to their siblings without an O(n log n) sort per insert.
- Coalesced UI events for nodes removed before the next frame are dropped
  instead of waking PHP.
- Native child visibility changes are applied by the PHP worker instead of
  committing and decoding on the UI thread.
- Startup: bundle installation/verification and OTA resolution run off the
  main thread (no ANR on first launch), and the manifest is verified in the
  CLI's path-component order first, avoiding a second full hash. OPcache is
  enabled (JIT off) with a file cache under the app state directory, so cold
  starts reuse the opcodes compiled by the previous launch.
- Android API 36 and API 26 instrumented suites (224/224 each), Android unit,
  PHP SDK and Rust tests passed locally. iOS sources unchanged.

## 1.2.1 - 2026-10-05

Render pipeline performance. On the host, a Zé-sized chat screen (32
messages, real templates) renders a state change in ~10 ms instead of
~170 ms, and an event or module result that changes nothing costs ~0.02 ms
instead of a full ~180 ms re-render.

- Template expressions are compiled once per source string into closure trees
  (same grammar, eager evaluation and `??` semantics); reflection lookups for
  properties, methods and enum imports are cached.
- Scoped stylesheets are decoded and validated once per compiled template.
  Cascade and state rules are indexed by their subject compound (id, class,
  tag, universal) while preserving source order, element descriptors are
  computed once per element and only evaluate attributes a selector
  (including `:not()`) can observe, and static attribute values, utility
  classes and font faces are cached.
- Component render memoization: a component is reused when its own
  properties (public, protected and private; arrays by value, plain objects
  two levels deep, components/closures by identity), props, slots, tracked
  state/stores/signals and injected providers are unchanged and no template
  event handler ran on it. Writes from module-result or timer callbacks are
  detected before each render and re-render only the changed component and
  its ancestors. Element closures that are not template handlers, back,
  app-state and memory-pressure handlers still re-render the whole tree.
  Subtrees of reused components stay mounted. Use `#[AlwaysRender]` for
  components whose templates read mutable external services,
  `$this->markForRender()` to invalidate explicitly, or
  `App::memoization(false)` to restore whole-tree re-renders.
- `Runtime::requestRender()` keeps its meaning (untracked change, everything
  re-renders); tracked changes use the new `Runtime::scheduleRender()`.
- No encode or commit happens when the rendered tree is identical; theme
  defaults are applied once per element instead of cloning the whole tree on
  every render.
- Android bridge: events and module results are drained and rendered once
  (`Runtime::deferRendering()`/`flush()`) within a 12 ms budget instead of one
  full render per item; interactive input (press, change, back, submit,
  toggle, key press, menu, modal close, navigation gesture) has its own
  priority lane ahead of module results and scroll/progress traffic; cycle
  collection runs when idle instead of after every event; the PHP worker
  attaches to the JVM once; `stats()` no longer blocks the UI thread behind a
  PHP commit. Older PHP SDKs keep the per-event behaviour; iOS keeps
  per-event rendering in this release.

## 1.2.0 - 2026-10-05

- Complete the CSS compiler: `flex-basis` (length, %, `auto`, `content`) and
  the full `flex` shorthand (`flex: 1 1 0`, `auto`, `none`, `<basis>`) now
  compile and drive the Rust layout engine, which implements CSS Flexbox
  §9.7 flexible lengths, `order`, `align-content`, `wrap-reverse`,
  `margin: auto` on every side, relative offsets, `position: fixed` and
  percentage minimum sizes.
- Add per-side border colors, any-order border shorthands, `text-shadow`,
  `font-variant-numeric`/`font-feature-settings`, `transform-origin`,
  percentage translations, `matrix()`, `text-align: justify`, unitless
  `line-height`, `em`/dynamic viewport units, `env()` fallbacks, `hwb()`,
  `lab()`, `lch()`, `oklab()`, `oklch()`, `color()`, `color-mix()`, `:not()`,
  `:is()`, `:where()`, `::placeholder`, `@supports`, `@media` and/or/not/range
  syntax and CSS `transition`.
- Report unsupported CSS at compile time as `<file>:<line>: <message>`;
  structural pseudo-classes, sibling combinators, `position: sticky`,
  gradients and skew transforms fail closed instead of silently rendering
  wrong. Repeated declarations act as CSS fallbacks.
- See `docs/css.md` for the full support matrix.
- Behaviour change: `flex: <number>` now compiles with a zero `flex-basis`
  (`flex: 1` = `flex: 1 1 0`), so sibling items share the main axis equally
  as in browsers. Use `flex: 1 1 auto` to keep content-sized starting points.
- PHP, Rust and Android unit/lint gates and the Android API 26 and API 36
  instrumented suites passed locally. iOS/Xcode gates were not run.

## 1.1.1 - 2026-10-05

- Remove release artifacts accidentally committed under `dist/` in 1.1.0 and
  ignore that directory, keeping Composer downloads small. No API or runtime
  change from 1.1.0.

## 1.1.0 - 2026-10-05

- Add `Http::multipart()` with fluent fields, private-file parts, headers,
  bearer auth, `onProgress(TransferProgress)` and a cancellable `HttpTransfer`;
  add byte progress and cancellation to `Http::upload(progress: ...)` /
  `Http::uploadWithProgress()`. `HttpResponse` now exposes response headers,
  `header()` and the server `date()`.
- Add `Share::files()`, `Files::move()`, `Files::copy()`,
  `Files::makeDirectory()` and `MediaLibrary::save()` (MediaStore on Android
  10+, `WRITE_EXTERNAL_STORAGE` with `maxSdkVersion=28` on Android 8–9,
  add-only Photos on iOS).
- Add `Screen::secure()` and route-scoped `->secure()` / `ScreenOptions::$secure`
  (Android `FLAG_SECURE`, cleared when the route is popped).
- Add conversation notifications (`Notifications::conversation()`, `Person`,
  MessagingStyle, inline `RemoteInput` replies, mark-as-read,
  `Notifications::cancelGroup()`), a persistent `Notifications::onAction()`
  stream, native `ActionEndpoint` delivery while PHP is suspended, and
  declarative `PushRendering` rules with `suppressWhenRoute()` for data-only
  Firebase pushes. `PushMessage::$rendered` marks pushes already displayed.
- Add `Accessibility::announce()`/`screenReaderEnabled()`, `Image::prefetch()`
  into the renderer disk cache, `DeviceInfo::$memoryClassMb`, `$lowRamDevice`,
  `$powerSaveMode`, cancellable `Timers::timeout()`/`every()`/`cancel()`,
  `App::onStateChange()` and `ScrollView` `on:endReached`.
- Add `PermissionKind::BluetoothConnect`, `FullScreenIntent`, `PhoneState` and
  `PermissionStatus::Unavailable`; mark `READ_PHONE_STATE` as sensitive in
  audits.
- Add `android.debugFirebase: false` to build debug variants without Firebase
  (for debug application-id suffixes missing from `google-services.json`) and
  accept `pam-native mobile <command>` as an alias.
- Android instrumented suites passed locally on API 36 and API 26 (109/109;
  load-induced renderer flakes re-run green), plus Android unit, PHP SDK and
  Rust tests. iOS sources were updated without an Xcode build; multipart
  transfers, image prefetch, notification actions and push rendering report
  "not available on iOS yet".

## 1.0.37 - 2026-10-05

- Add `Appearance` and the int-backed `AppearanceMode` enum (`System = 1`,
  `Light = 2`, `Dark = 3`): `Appearance::set()`, synchronous `mode()`,
  `current()`, `isDark()` and `system()`, and `onChange()`/`unsubscribe()`.
  The preference is persisted natively (Android SharedPreferences, iOS
  UserDefaults) and restyles the tree in place without remounting.
- Deliver the effective appearance to PHP before the first render, so
  `WindowMetrics::$appearance`, `App::appearance()` and CSS
  `@media (prefers-color-scheme)` match the native window from the first frame
  instead of defaulting to light until the first dimensions event.
- Make the Android host theme DayNight. Window background, status and
  navigation bar colours, bar icon contrast and the Android 12+ splash
  background come from the new `pam-native.json` `appearance` section
  (`defaultMode`, `light`, `dark`), generated into `values` and `values-night`
  resources by the mobile build. The persisted preference is applied before
  `setContentView()` (override configuration below Android 12,
  `UiModeManager.setApplicationNightMode()` on 12+) and runtime changes are
  handled as `uiMode` configuration changes without activity recreation.
- iOS applies the persisted preference as the window's
  `overrideUserInterfaceStyle` before it becomes visible and reports trait
  changes from the host root controller.
- Add `scripts/android-appearance-first-frame.py`, a cold-start screen
  recording gate proving a dark app never shows a light frame and that the
  override survives a process restart.
- Avoid global Android renderer work on idle commits.
- Android API 26 and API 36 instrumented appearance suites and the emulator
  cold-start gates passed locally.
  iOS Xcode, simulator and device gates were not run.

## 1.0.36 - 2026-10-05

- Add MIME filtering, an optional failure callback and an explicit import
  limit up to 8 GiB to `Files::pick()`, retaining the 64 MiB default and
  positional source compatibility.
- Stream Android document imports with bounded memory and copy iOS
  security-scoped documents without loading the whole file into `Data`.
- Android API 26 and API 36 instrumented suites passed locally. iOS device,
  Xcode and APNs gates were not run for this Android-focused patch release.

## 1.0.35 - 2026-10-05

- Add composable `Route::guard()` groups so protected nested routes and
  destinations share guards without repeating route definitions.
- Add `android.debugApplicationIdSuffix` for separate QA installations even
  when a Firebase application ID is present.
- Rearm rich `VirtualizedList` end-reached events when the item IDs change,
  allowing another page request after new rows arrive.
- Android API 26 and API 36 instrumented suites passed locally. iOS device,
  Xcode and APNs gates were not run for this Android-focused patch release.

## 1.0.34 - 2026-10-04

- Decode iOS mutation numbers from a single borrowed payload buffer instead of
  allocating a `Data` slice for every field. Two independent Release simulator
  microbenchmarks measured 9.1× and 13.1× faster scalar decoding across 20,000
  layout records; this does not measure application frame time.
- Preserve the wire format and validation rules. No app migration is required.

## 1.0.33 - 2026-10-04

- Add native PhotoKit gallery pages and albums on iOS, lazy `phasset://` image
  and video sources, and 64 MiB bounded streaming import of selected assets
  into the application sandbox.
- Bring iOS file downloads with headers, bounded progress and cancellation,
  plus private-file preview, into line with the public PHP Files API.
- Receive iOS App Group shares through the core `IncomingShares` API, preserving
  source titles and filenames when the share extension supplies them.
- Bound PhotoKit image requests to rendered size and release completed download
  observations after their terminal event is delivered.

## 1.0.32 - 2026-10-04

- Generate complete Language 2 features with a screen, component, PHP service,
  route module and service test. Existing generators now emit typed Language 2
  contracts and the formatter migrates event and model aliases.
- Preserve generated Android and iOS source files when their contents are
  unchanged so Gradle and Xcode can reuse incremental build outputs.

## 1.0.31 - 2026-10-03

- Stop hot reload from scanning Composer dependencies or reacting to app log
  writes. Source edits still refresh immediately, while development logs can
  no longer trigger an endless reload loop during a clean first run.

## 1.0.30 - 2026-10-03

- Resolve the SDK from the installed Composer package and install the Android
  renderer for the exact PAM Native version, preventing host and engine ABI
  mismatches during clean first runs.
- Complete iOS input editing contracts for keyboard modes, secure and readonly
  fields, length limits, selection, submit, blur and autofocus. Preserve native
  child visibility and responsive layout behavior across Android and iOS.
- Reuse Gradle dependencies across projects while removing project build outputs
  after each command. Certify both Core and official UI starters with rendered
  screen evidence and the exact candidate Android renderer.

## 1.0.29 - 2026-09-22

- Restore intrinsic row and text measurement: rows of flexible controls keep
  their full cross size, fixed-size controls beside text columns are laid out
  again, and the Android host preserves flattened row controls and stable
  text baselines. Fixes the collapsed quick-action rows seen since 1.0.14.

## 1.0.28 - 2026-09-22

- Pause components only when the application leaves the foreground
  (`AppState::Background`). Transient system UI such as permission prompts,
  document and photo pickers, share sheets and biometric dialogs now reports
  `inactive()`/`activated()` while the component stays resumed, so requests,
  pickers and prompts it started survive the interruption.

## 1.0.27 - 2026-09-12

- Preserve the active Android `Editable` while applying mask and currency
  formatting so rapid hardware/IME input cannot lose queued key events.
- Clamp the formatted cursor to the committed editable length, preventing
  backspace sequences from producing an invalid selection or crashing.

## 1.0.26 - 2026-09-08

- Add reusable native masked, currency and locale-aware input formatting.
- Add bounded native gesture translation and deterministic end-state reset.
- Preserve pull-to-refresh gestures when refresh surfaces are nested in scrolling pages.
- Install optimized local Android runs from the minified, locally signed Benchmark variant.

## 1.0.25 - 2026-09-07

- Isolate Android macrobenchmarks from the target process so the Kotlin instrumentation runtime loads reliably.
- Exercise the complete PAM Native showcase benchmark on Android API 36 in CI and preserve its reports and metrics.

## 1.0.24 - 2026-09-07

- Retry Android installs when a booting PackageInstaller leaves an inaccessible transient session.

## 1.0.23 - 2026-09-07

- Add `PushNotifications::unregister()` to invalidate FCM tokens and unregister from APNs without a broad provider plugin.
- Install the Android Rust cross-compilation target before certifying clean community starter projects.

## 1.0.22 - 2026-09-07

- Generate Android manifests with only the optional permissions selected by the app and its plugins.
- Preserve the core network permissions required by every PAM Native application.
- Remove broad camera, microphone, location, contacts and media access inherited from the SDK template when unused.

## 1.0.21 - 2026-09-06

- Add `Clipboard::setSensitiveText()` for expiring sensitive clipboard writes.
- Mark sensitive Android clips so supported keyboards and system surfaces avoid previews.
- Clear unchanged sensitive Android clips after a bounded lifetime and use native expiration on iOS.

## 1.0.20 - 2026-09-06

- Add `Http::upload()` for native streaming PUT uploads from private files, with bounded snapshots, network deadlines and cleanup on completion or failure.
- Refuse HTTP redirects on iOS, matching Android, including file uploads.
- Add `Files::sha256()` to hash private files in native workers without passing their bytes through PHP.
- Document upload limits and uncertain outcomes; foreground uploads do not provide progress, individual cancellation or restart recovery.
- Add reproducible VS Code extension packaging with metadata, license and checksum verification.

## 1.0.19 - 2026-09-06

- Allow applications to recover from native notification permission failures through an optional failure callback.
- Preserve the existing permission granted/denied callbacks and global error reporting when no failure callback is supplied.

## 1.0.18 - 2026-09-05

- Measure variable fonts using their requested weight and update automatic layout when weight or accessibility scale changes.
- Preserve exact Android font weights and fractional glyph advances to prevent text clipping.
- Load packaged iOS font assets with their requested OpenType weight through CoreText.
- Measure wrapped row children against their allocated width so text height grows with its lines.

## 1.0.17 - 2026-09-04

- Add exact project-relative `.pamignore` exclusions for mobile bundles.
- Restore PHP language tooling and embedded template/CSS highlighting for PAM components in VS Code.
- Publish editor package 0.1.1 with PHP definition/hover regression coverage.

## 1.0.16 - 2026-08-26

- Passes the short immutable release tag to every reusable certification
  workflow, preventing `refs/tags/*` from being interpreted as a Composer
  semantic version during ecosystem candidate resolution.
- Adds a release-workflow regression contract that rejects full Git refs at
  reusable workflow boundaries.

## 1.0.15 - 2026-08-26

- Adds the typed Visual DOM with indexed selectors, stable element handles,
  structural mutations, atomic rollback, observations, native motion, focus,
  asynchronous measurement and diagnostic snapshots.
- Connects declarative `id`, `class`, and `data-*` metadata to the same retained
  document while preserving the existing CSS compiler and test identifiers.
- Uses Visual DOM identities in incremental binary patches so sibling insertion
  preserves mounted Android and iOS views.
- Adds a mandatory 5,001-node performance gate for document indexing, 4,000
  indexed queries and 5,000 batched mutations.

## 1.0.14 - 2026-08-26

- Makes post-build cleanup mandatory for Android and iOS development, build,
  run and packaging flows while preserving only declared final deliverables in
  `dist`.
- Cleans the actual project-local Gradle home, Android build outputs, iOS
  DerivedData and temporary export workspace after successful and failed
  operations.

## 1.0.13 - 2026-08-26

- Recognizes Android's explicit `Too early to start activity` response as cold-boot readiness and continues the existing bounded launch retry.

## 1.0.12 - 2026-08-26

- Covers Android 36's late `PackageManagerInternal.isSameApp` initialization during cold-boot activity launch.
- Extends the bounded activity-registration recovery window to four minutes for slow emulators and first-run devices.

## 1.0.11 - 2026-08-26

- Waits for Android to register a successfully installed activity before launching it, covering the final package-manager cold-boot race with bounded retries.
- Keeps permission, manifest and other permanent launch failures fail-closed instead of retrying them.

## 1.0.10 - 2026-08-26

- Makes Android boot-cold installs resilient to partially initialized package/storage services with a bounded recovery window and automatic non-streaming ADB fallback.
- Recognizes the Android 36 `PackageManagerInternal.freeStorage` startup race without hiding permanent installation failures.

## 1.0.9 - 2026-08-25

- Require Android's storage manager to return mounted-volume state before APK
  installation, in addition to the package and settings readiness probes.
- Recover only from the exact Package Installer startup signature involving
  `InstallLocationUtils` and a null `StorageManager`, while unrelated null
  pointer failures remain fail-fast.

## 1.0.8 - 2026-08-25

- Require both Android's package service and global settings provider to be
  operational before APK installation, closing the gap between a superficial
  emulator boot and a usable Package Installer.
- Recover from the bounded Android startup state where system providers are
  still being installed without retrying permanent application failures.

## 1.0.7 - 2026-08-25

- Wait for Android's package manager service, not only `sys.boot_completed`,
  before installing an APK and after a transient package-service restart.
- Keep the recovery bounded and preserve fail-fast behavior for permanent APK
  installation errors.

## 1.0.6 - 2026-08-25

- Recover automatically from bounded transient Android package-service and ADB
  transport failures while preserving immediate failure for real APK errors.
- Keep clean first-run builds deterministic even on slow software-emulated CI
  devices without hiding invalid signatures, storage failures or bad packages.

## 1.0.5 - 2026-08-25

- Resolve the versioned PAM install root from the public launcher before clean
  mobile builds, keeping runtime discovery independent from install versions.
- Build iOS ZIP artifacts with normalized timestamps, modes and ordering for
  byte-identical cross-run release evidence.

## 1.0.4 - 2026-08-25

- Carry the installed PAM runtime catalog into clean Native starter execution,
  so the candidate CLI can resolve Android PHP runtimes without host setup.
- Keep Laravel/backend sync adapters independent from the Native frontend while
  still certifying their own PHP dependency graphs.

## 1.0.3 - 2026-08-25

- Certify Native 1.x dependents against this exact canonical release candidate
  before either side is published to Packagist.
- Preserve independent frontend, backend and plugin release ordering without a
  circular dependency on an already-public Native 1.x package.

## 1.0.2 - 2026-08-25

- Keep the checked-out PAM candidate outside the Native Cargo workspace during
  the mandatory clean-starter release gate.
- Restore the end-to-end `pam init --template mobile` plus `pam dev` journey in
  release certification without weakening workspace isolation.

## 1.0.1 - 2026-08-25

- Refresh the immutable Android ecosystem lock to the independently versioned
  plugin releases certified for the Native 1.x capability contract.
- Remove the final public Firebase-to-feature-flags dependency from aggregate
  release certification.

## 1.0.0 - 2026-08-25

- Freeze the ABI, protocol and capability-negotiation contract for the 1.x line.
- Add deterministic Freeze optimization, retained Fiber lanes, native worklets,
  signed atomic OTA boot, stable brownfield hosts and independent plugin gates.
- Certify clean `pam init --template mobile` plus `pam dev` launch as a hard
  release prerequisite on a real Android emulator.
- Require PHP 8.5 by default and retain frontend/backend independence.

## 0.10.0 - 2026-08-24

- Make reactive updates dependency-granular with indexed worklet bindings and a
  reusable evaluation stack, eliminating full binding scans and hot-path stack
  allocations.
- Add first-class 144 Hz scheduling alongside 60, 90, and 120 Hz budgets, and
  drive iOS commits at the display's real adaptive maximum frame rate.
- Add reproducible p50/p95/p99 engine budgets that fail CI on full-commit or
  patch regressions.
- Ship fat-LTO performance builds plus locally reproducible PGO training, while
  preserving symbols in the dedicated profiling artifact.
- Make the canonical monorepo directly Composer-installable so Packagist points
  to push-in/pam-native, while retaining the legacy split as a release mirror.

## 0.9.1 - 2026-08-24

- Propagate real safe-area, font-scale, refresh-rate, motion, pointer, input,
  device, memory, display, dynamic-range, and performance style environment
  values from Android and iOS.
- Add dependency-scoped reactive CSS variables and route optional utility
  classes through the same deterministic PAMS compiler and IR.
- Resolve application `R.color` resources and iOS Asset Catalog named colors
  through typed, append-only protocol properties with portable fallbacks.
- Lower pressed, focus/focus-visible, and hover declarations to native state
  maps while reconciling typed disabled, checked, selected, loading, error,
  active, and empty states.
- Add an executable CSS acceptance/rejection matrix and cross-platform protocol
  parity coverage.

## 0.9.0 - 2026-08-24

- Introduces PAM Style Language 1.0 with deterministic PAMS IR, bytecode, fingerprints, source maps, compatibility metadata, and granular invalidation dependencies.
- Adds compiled compound, ID, attribute, child, and descendant selectors with specificity, source order, cascade layers, and `!important`.
- Adds native Grid lowering, modern media/container queries, CSS math and relative units, native environment values, and scoped/module/global ownership.
- Adds typed design-token generation for PHP, Kotlin, and Swift plus `pam style inspect`, `manifest`, and `tokens` tooling.
- Certifies the new style pipeline on PHP 8.5, Rust, Android API 26–36, Swift/UIKit, and an Android API 36 visual consumer.

## 0.8.8 - 2026-08-24

- Align the public PHP SDK contract with the runtime release so the immutable
  Composer split, Packagist publication, and `pam production certify` can be
  validated from the same versioned source.

## 0.8.7 - 2026-08-24

- Add granular typed signals, computed values, effects, and batched reactive
  updates without replacing the existing component API.
- Add adaptive device/window metrics and stable device-class selection.
- Add the delegated `production:certify` release-readiness contract.
- Certify `pushinbr/pam-native-image` from public Composer distribution across
  the aggregate Android and iOS plugin hosts.

## 0.8.5 - 2026-08-23

- Add Vue-like `p-model` and `p-model:checked` two-way bindings to Language 2,
  while keeping the existing binding spellings compatible.
- Apply accessible semantic theme defaults to imperative element trees without
  replacing authored styles, preventing invisible dark-on-dark first frames.
- Expose the live native appearance to plugins so PAM Native UI follows system
  light and dark mode without environment configuration.
- Move Android application-bundle staging out of purgeable cache storage and
  certify a non-uniform visible first frame on API 36.1 and physical hardware.
- Add an Android pixel-level first-frame regression and a bounded theme-default
  performance budget for retained trees.

## 0.8.2 - 2026-08-23

- Resolve Android runtime bundles from the latest PAM runtime release instead
  of incorrectly treating the independently versioned Native SDK as a PAM tag.
- Preserve explicit `PAM_RELEASE_BASE_URL` mirrors while normalizing trailing
  slashes before resolving verified runtime assets.

## 0.8.1 - 2026-08-23

- Added production-grade camera, media editing, retained canvas, GPU shader and
  3D scene plugins to the independently installable official ecosystem.
- Certified every public plugin together in aggregate Android and iOS hosts.
- Build the Linux Native CLI on the Ubuntu 22.04 glibc baseline so published
  binaries run on supported LTS and Pop!_OS-era distributions.

## 0.8.0 - 2026-08-23

- Added opt-in PAM Native UI Language 2 with a stable, integer-capability UI IR.
- Added attribute-backed typed contracts for props, actions, events, slots and
  Composer-provided tags while retaining Language 1 and `#[Expose]` compatibility.
- Added compiled interaction states, design tokens, recipes, viewport/container
  queries and compositor-only keyframes without a runtime CSS engine.
- Added `Show`, strict `Match` and typed `Await` flow primitives.
- Added compile-time stable-key and accessibility diagnostics for virtual lists
  and meaningful images.
- Expanded the Composer-installed language server with references, rename,
  symbols, signatures, semantic tokens and Language 2 quick fixes.

## 0.7.0 - 2026-08-23

- Added schema-2 reflection contracts with generated PHP, Kotlin and Swift bindings.
- Added structured task groups, deadlines, cancellation and bounded async streams.
- Added transactional Rust render generations for atomic 60/90/120 Hz scheduling.
- Added encrypted local-first records, outbox batching and deterministic conflict policies.
- Added stateful hot reload snapshots and deterministic DevTools replay timelines.
- Added capability-governed plugin registry entries with trust tiers and quality scores.
- Added in-process HTTP routing and middleware through a socket-free local transport.
- Added `pam release` and four-framework physical-device comparison evidence.
- Added the Singularity showcase and architecture documentation.

## 0.6.78 - 2026-08-22

- Make PHP 8.5 the SDK, showcase, certification and release-pipeline baseline,
  and consume the verified PAM v2.0.7 mobile runtime by default.
- Replace the incomplete Native CLI help summary with the complete contextual,
  plugin, runtime, generator, Android and iOS command surface.
- Collapse the duplicated onboarding section into one canonical Start Here flow
  built around PAM, Composer and contextual project commands.
- Remove the PHP SDK's implicit ctype dependency so templates and scoped styles
  run on PAM's minimal verified PHP 8.5 extension profile.
- Avoid PHP 8.5's null array-offset deprecation when reactive state is read
  outside an active component render.
- Resolve PAM 2 runtime catalogs during Android source builds, require their
  declared PHP 8.5 default and expose the selected immutable runtime to Gradle.
- Accept Composer's canonical `vMAJOR.MINOR.PATCH` installed-package version
  while retaining strict SemVer validation for Native plugin compatibility.
- Certify public Android plugins with the candidate Native CLI and the verified
  public PAM runtime, removing the pre-release dependency on an older SDK CLI.
- Build the candidate Rust engine for both supported Android ABIs inside the
  aggregate plugin job instead of relying on artifacts from another workflow.

- Make all four iOS, Android renderer, Android plugin API and PHP SDK release
  artifacts reproducible from the tagged commit. The release gate constructs
  each artifact twice, including an isolated clean Gradle rebuild of the AAR,
  requires byte-for-byte equality, and only then emits checksums,
  package-budget evidence and provenance attestations. A strict, bounded
  reproducibility report records integer artifact/result codes, size and digest;
  the final release job re-hashes every downloaded package against it.
- Replace iOS development's rebuild/reinstall loop with bounded loopback hot
  reload. Debug hosts now poll the CLI, stream-validate and transactionally
  activate `PNA1` bundles from cache, reload the embedded PHP runtime, and
  measure accepted-version-to-first-frame latency with the same integer kind
  `6`, 64-sample p95/failure evidence contract used by Android.
- Add the bounded iOS `PNA1` development-bundle parser and transactional
  activator. It matches Android's file/count/size/path contract, rejects
  malformed or duplicate input before activation, preserves the live PHP app
  on failure and recovers an interrupted previous-directory swap.
- Measure Android development hot reload from accepted version through the
  first committed native frame or runtime failure. DevTools now retains a
  bounded 64-sample window, exports success/failure counts and nearest-rank
  p95, and evaluates it against a configurable device budget. An offline,
  size-bounded verifier turns exported physical-device snapshots into a CI
  gate for sample count, failures and p95.
- Add bounded custom TalkBack and VoiceOver actions across the PHP fluent API,
  `.pam` templates, binary protocol, Android renderer, and iOS renderer. Complex
  gesture controls can now expose localized screen-reader alternatives and
  receive one stable action-name event without sending UI data across bridges.

- Make Native source CI and both aggregate plugin certifications reusable and
  mandatory for every version tag. Android/iOS source changes now trigger their
  ecosystem workflows automatically instead of relying on a manual dispatch.
- Add bounded Android and iOS HTTP diagnostics to the redacted Native DevTools
  timeline. Exports include only integer method/status codes, byte counts,
  duration and failure state; URLs, headers and bodies remain excluded.
- Add strict, origin-scoped W3C `traceparent` propagation to the Native HTTP
  client, with generic-header spoofing blocked in PHP, Android and iOS.
- Add bounded, redacted Android and iOS Simulator DevTools snapshot transports
  for contextual `pam diagnostics`, backed by one-use private-cache files
  available only through debug hosts. Android is protected by the privileged
  `DUMP` permission; iOS uses an application-scoped URL and simulator container.
- Wire the generated iOS host to the UIKit DevTools overlay and runtime metrics
  by default in debug builds.

## 0.6.73 - 2026-08-10

- Added per-action transition and duration overrides to imperative stack navigation.
- Added documented support for instant peer navigation without changing route animations.

## 0.6.70 - 2026-08-10

- Completed typed imperative navigation: `Navigator`, `NavigationAction`,
  `NavigationRef`, legacy `Router`, bottom/top tabs and drawers now accept the
  same string-backed route enums as `Route::screen()` and `Route::to()`. Route
  names are normalized before lookup, persistence, events and native dispatch.

## 0.6.69 - 2026-08-10

- Added typed `shared-transition` and `shared-transition-style` attributes to
  PAM `Image` and `MediaPlayer` templates. Feed, gallery and other declarative
  media screens can now participate in Shared Elements 2 without dropping down
  to programmatic element construction.

## 0.6.68 - 2026-08-10

- Added the Laravel-inspired `Route::` navigation facade for composable native
  stacks, adaptive bottom tabs, swipeable top tabs and responsive drawers.
  Navigator declarations may be nested without manually attaching hosts, and
  actions, system Back, state restoration and deep links recurse through the
  focused child graph.
- Added composable stack defaults, nested option groups and route-local fluent
  presentation, sheet, gesture and transition overrides. Deep-link aliases now
  accumulate per destination instead of replacing earlier patterns. Reusable
  immutable presets and `RouteModule` composition let feature packages own
  their route declarations without global registration order.
- Added string-backed enum destinations, typed `Route::to()` targets and the
  `pam-native-routes` generator for enum cases and statically typed route helper
  methods from a validated JSON contract.
- Added Shared Elements 2 with route-element timing or spring motion, resize
  strategy, snapshot cross-fade, corner interpolation, Android predictive Back
  progress and UIKit controller-host support. Cancellation restores original
  views and temporary native snapshots are bounded and released.
- Fixed iOS application delegate compatibility by exposing the window contract
  required by UIKit embedding hosts.
- Fixed generated Xcode product-name quoting and compiled the iOS bridge
  cleanly against both PHP 8.4 and PHP 8.5 headers.

## 0.6.67 - 2026-08-10

- Fixed Android decorative children with ripple styling retaining clickable or
  long-clickable state without an event handler. Images and icons nested in a
  `Pressable` no longer intercept the parent's touch target, so tapping any
  point inside an icon button dispatches its action consistently.

## 0.6.66 - 2026-08-10

- Fixed Android `KeyboardAvoidingView` padding behavior to reduce the flex
  viewport above the IME. Bottom composer controls now reflow above the
  keyboard even when the layout has no scroll descendant.

## 0.6.65 - 2026-08-10

- Fixed Android `BottomSheet` interactive keyboard behavior to move its
  configured detent above the IME. Bottom-anchored composers no longer remain
  clipped below the keyboard with inverted accessibility bounds.

## 0.6.64 - 2026-08-10

- Bound Android rich-list empty-holder recovery to one attempt per holder and
  item identity. Legitimately empty conditional rows no longer trigger an
  endless RecyclerView rebind/layout loop at 60 FPS, while native subtrees
  released from a previously populated holder still remount on route resume.

## 0.6.63 - 2026-08-10

- Fix Android `KeyboardAvoidingView` instances mounted while the IME is closing
  retaining an intermediate resize inset after the keyboard is hidden. PAM now
  reconciles newly mounted views with the authoritative IME visibility after
  traversal and animation settling.

## 0.6.62 - 2026-08-10

- Fix Android `KeyboardAvoidingView` resize behavior to reduce its native
  viewport and reflow flex descendants. Fixed composers and footer actions now
  remain above the IME instead of staying at their pre-keyboard screen position.

## 0.6.61 - 2026-08-10

- Fixed Android intrinsic text measurement for packaged fonts by reserving a
  small relative shaping/hinting allowance. Multi-word labels no longer wrap
  their final word into a clipped second line when `numberOfLines="1"` and the
  native `TextView` rounds slightly wider than the TTF advance metrics.

## 0.6.60 - 2026-08-10

- Preserve native module results and runtime reload signals when sustained UI
  input fills the Android or iOS event queue. The bridge now evicts an older,
  disposable UI event instead of silently dropping HTTP, SQLite, timer, or
  other native completion callbacks, and prioritizes critical FIFO delivery
  ahead of the UI backlog so promises and durable outboxes cannot starve.

## 0.6.59 - 2026-08-09

- Decode Android inline `data:image/*` assets on an isolated image lane. Small
  bundled UI assets such as icon masks now reach the first interactive frame
  without waiting behind remote photos, disk reads, or animated media decoding.

## 0.6.58 - 2026-08-09

- Snapshot Android virtualized lists before critical memory trimming. Releasing
  recycled child trees may mutate the renderer view registry, so iterating the
  live `LongSparseArray` could crash a backgrounded application with
  `ArrayIndexOutOfBoundsException`. Critical trim now visits the stable snapshot
  exactly once while preserving the existing memory-release behavior.

## 0.6.57 - 2026-08-07

- Add Android `KeyboardAvoidingView` behavior `interactive` for bottom sheets.
  The sheet follows the IME but clamps below safe top chrome, keeping headers,
  search fields, and actions visible instead of panning the entire surface off
  screen.

## 0.6.56 - 2026-08-07

- Keep translated Android composer actions tappable above a geometrically
  overlapping message scroller while still honoring interactive camera and
  media overlays in the visual stacking order.

## 0.6.55 - 2026-08-07

- Publish the translated composer touch-target refresh with synchronized
  Android, Rust protocol, and PHP SDK version metadata.

## 0.6.54 - 2026-08-07

- Refresh Android translated keyboard-avoidance touch targets at pointer-down.
  Interactive composer descendants that change while the IME remains open,
  such as a microphone button becoming a send button, now receive taps at
  their visible position immediately.

## 0.6.53 - 2026-08-07

- Respect Android visual stacking when dispatching translated keyboard-avoidance
  touch targets. Absolute camera, media, and composer overlays now receive taps
  instead of leaking them to a visually covered input underneath.

## 0.6.52 - 2026-08-07

- Invalidate dependency-skipped component trees before invoking template event
  handlers. Direct mutations of component properties from press, native-view,
  gesture, input, and other template events now reach the next encoded patch
  instead of reusing stale elements and native host properties.

## 0.6.51 - 2026-08-07

- Remount empty Android rich-list holders when a retained navigation route
  becomes visible again. `VirtualizedList` and `VirtualGrid` now recover their
  cells after route transitions and reactive appearance changes even when the
  containing window itself never changed visibility.

## 0.6.50 - 2026-08-07

- Use the React Native-compatible `46.5 × 27` logical-pixel footprint in the
  layout engine's intrinsic `Switch` geometry. This removes the legacy
  `52 × 48` frame before Android receives its exact native measure specs.

## 0.6.49 - 2026-08-07

- Match the intrinsic Android `Switch` footprint used by React Native
  (`46.5 × 27` logical pixels) while preserving authored exact dimensions and
  respecting bounded measure specs. Switches no longer expand compact rows to
  the platform widget's legacy 40dp minimum height.

## 0.6.48 - 2026-08-07

- Remount empty Android rich-list holders when a retained window becomes
  visible again. `VirtualizedList` and `VirtualGrid` now recover cells whose
  native subtree was released while the app was backgrounded, without waiting
  for scrolling or a data change.

## 0.6.47 - 2026-08-07

- Fully bind empty Android rich-list holders when a layout payload arrives
  before their initial materialization. `VirtualizedList` and `VirtualGrid`
  cells no longer remain blank after row-height, prefetch, or clipping setup.

## 0.6.46 - 2026-08-07

- Respect `min-width` and `min-height` while intrinsically measuring the cross
  axis of flex children, including wrapped rows. Auto-sized controls now reserve
  their authored logical minimum before line sizing and placement instead of
  collapsing to their label's intrinsic extent.

## 0.6.45 - 2026-08-07

- Keep Android pinch and rotation gestures inside their detector when nested
  in a `ScrollView` or pager. The detector now claims the touch stream when the
  second pointer lands and releases it when the gesture finishes, preventing a
  gallery pinch from being misinterpreted as horizontal page navigation.

## 0.6.44 - 2026-08-06

- Recover Android `autoFocus` when an already-retained conditional ancestor
  becomes visible. Inputs inside `p-if` subtrees now focus and request the IME
  at the visibility transition, even after the initial bounded retry elapsed.

## 0.6.43 - 2026-08-06

- Keep reactive Android `autoFocus` pending while its screen is detached or a
  navigation transition does not yet own window focus. A bounded retry now
  focuses the input and opens the IME as soon as that screen becomes active.

## 0.6.42 - 2026-08-06

- Make Android `autoFocus` open the software keyboard for inputs introduced by
  reactive renders. The renderer waits for attachment/window focus with a
  bounded retry and respects `showSoftInputOnFocus="false"`.

## 0.6.41 - 2026-08-06

- Preserve independent CSS `column-gap` and `row-gap` values in flex and
  `flex-wrap` layouts. The retained Rust engine now applies the horizontal and
  vertical axes independently during line breaking, placement and intrinsic
  measurement, while `gap` remains the fallback for either omitted axis.

## 0.6.40 - 2026-08-06

- Add an optional failure callback to `PushNotifications::register()` so FCM
  and APNs provider/configuration failures can recover application UI without
  throwing from an asynchronous native-module result. Existing positional API
  and exception behavior remain compatible when no callback is supplied.

## 0.6.39 - 2026-08-06

- Add native baseline cross-axis alignment throughout the typed API, template
  renderer, scoped CSS utility compiler and Rust layout engine. Horizontal
  flex rows now align text and controls by their typographic baseline while
  wrapped lines calculate an independent baseline for each line.

## 0.6.38 - 2026-08-06

- Match React Native text-input baselines on Android by disabling the platform
  font padding, and retry imperative scroll requests after the next rendered
  frame so end/target jumps survive concurrent content layout.

## 0.6.37 - 2026-08-06

- Add bounded `pressedScale` feedback to `Pressable` on Android and iOS,
  compositing it with authored `scaleX`/`scaleY` transforms and the existing
  `pressedOpacity` animation. The declarative `pressedScale` attribute and
  fluent `Pressable::pressedScale()` API preserve a scale of `1` by default.

## 0.6.36 - 2026-08-06

- Add typed `scrollTargetAlignment` (`start`, `center`, or `end`) to tokenized
  descendant scroll requests on Android and iOS scroll views and virtualized
  lists. Alignment accounts for target and viewport extent and clamps edge
  targets without changing the existing start-aligned default.

## 0.6.35 - 2026-08-06

- Add an optional failure callback to `Location::current()` so permission,
  provider and timeout failures can recover application UI without throwing
  from an asynchronous native-module result. Existing positional parameters
  and exception behavior remain compatible when no failure callback is given.

## 0.6.34 - 2026-08-06

- Add authenticated, observable sandbox downloads through
  `Files::downloadWithProgress()`, including validated request headers, typed
  byte progress, explicit failure callbacks and cancellation. The Android
  implementation streams off the UI thread, enforces the existing 256 MiB
  ceiling and atomically publishes only completed files.
- Add `Files::open()` and an app-private Android `FileProvider`, allowing a
  downloaded sandbox document to open in a compatible platform application
  without exposing `file://` URIs or granting broad storage access.
- Extend `Files::download()` with optional validated request headers and a
  non-throwing failure callback while preserving its existing positional API.

## 0.6.33 - 2026-08-06

- Add optional failure callbacks to `Linking::open()`, `canOpen()`, and
  `initial()` so applications can recover from asynchronous platform link
  failures without an uncaught exception.

## 0.6.32 - 2026-08-06

- Add optional failure callbacks to `AudioRecorder::start()`, `stop()`,
  `cancel()`, `discard()`, and `watch()` so applications can recover their UI
  from asynchronous native recorder failures without an uncaught exception.

## 0.6.31 - 2026-08-05

- Support tokenized `scrollRequest`, `scrollTargetOffset`, and
  `scrollTargetTestId` on Android and iOS virtualized lists, grids, and section
  lists, including variable-height cells and offscreen targets.

## 0.6.30 - 2026-08-05

- Route Android `MediaPlayer` HTTP and HTTPS sources through the network URL
  overload instead of `ContentResolver`, fixing remote audio/video failures
  reported as `No content provider` while preserving `content://`, `file://`
  and `android.resource://` playback.

## 0.6.29 - 2026-08-05

- Preserve explicit reactive `scrollRequest` commands on Android instead of
  restoring the pre-commit viewport afterward, fixing jump-to-target and
  jump-to-end controls that appeared to run but left the list in place.

## 0.6.28 - 2026-08-05

- Treat Android and iOS file/media picker cancellation as normal UI control
  flow: `Files::pick()` now resolves `null` and `Files::pickMany()` resolves an
  empty list instead of raising a native-module failure when users press back.
- Resolve camera cancellation with `null` through `MediaCapture::capture()` as
  well, while preserving native failures for actual capture/import errors.

## 0.6.27 - 2026-08-05

- Render Android `MediaPlayer` thumbnails as native posters and keep them
  visible until the first video frame reaches the `TextureView`, preventing
  blank media surfaces while remote playback prepares or buffers.

## 0.6.26 - 2026-08-05

- Make declarative `MediaPlayer autoPlay` fully reactive on Android and iOS:
  switching the bound value to `false` now pauses a prepared player at its
  current position instead of leaving native playback running.

## 0.6.25 - 2026-08-05

- Match Android CameraRoll recent-media ordering by sorting equal added-time
  assets by modified time instead of media ID.
- Keep custom PAM galleries aligned with native React Native gallery order and
  initial selection when several captures enter MediaStore in the same second.

## 0.6.24 - 2026-08-05

- Make the Android renderer release artifact self-contained for SDK assembly
  by shipping its matching Cargo workspace and Rust engine/protocol sources.
- Prevent a copied older SDK workspace from rebuilding the bundled native
  libraries with a stale protocol after an upgrade.

## 0.6.23 - 2026-08-05

- Add the typed `BorderStyle`/`borderStyle` protocol contract with `solid`,
  `dashed`, and `dotted` values.
- Compile scoped CSS `border-style` and render uniform patterned borders
  natively on Android and iOS, including rounded corners and image hosts.

## 0.6.22 - 2026-08-05

- Fix `Image`/`ImageBackground` `cachePolicy="none"` so templates map it to a
  typed native policy instead of throwing `Unknown template option none`.
- Make the no-cache policy bypass decoded-memory, HTTP and PAM media-disk
  reads/writes on Android and iOS, enabling safe retry after corrupt/stale
  remote image cache entries.

## 0.6.21 - 2026-08-05

- Paint the active declarative `StatusBar` color over the Android 15+
  edge-to-edge status-bar inset, so a light root view cannot show through a
  dark authored system-bar surface.
- Cover the Android 15+ rendered status-bar pixels in instrumentation tests,
  in addition to checking the window color and icon appearance contracts.

## 0.6.20 - 2026-08-05

- Reapply the active declarative `StatusBar` configuration after host-root
  background synchronization on Android 15 and newer, so a status-bar color
  different from the screen root is not overwritten at the end of a render
  commit.

## 0.6.19 - 2026-08-04

- Decode declarative `MediaPlayer` progress payloads and invoke template
  handlers with the documented `(float $currentTime, float $duration)` pair,
  matching the programmatic component API instead of passing one wire string.
- Preserve the actual incoming Android stack route when reconciliation moves a
  retained route after inserting a new route, so media viewers open directly
  and one system Back returns to the originating screen.
- Reapply absolute descendant layout after the native safe-area viewport is
  measured, including layout-only parent chains and native padding, so floating
  controls remain fully visible above persistent app and system navigation bars.
- Leave Android system-navigation visibility unchanged when a declarative
  `StatusBar` omits `navigationBarHidden`, preventing retained routes from
  overriding the active global navigation-bar contract.

## 0.6.18 - 2026-08-04

- Add Android immersive navigation control through
  `StatusBar::navigationBarHidden()` and the declarative
  `navigationBarHidden` property, including transient swipe recovery and
  safe-area inset updates when system navigation is hidden.
- Apply declarative `StatusBar` color, icon appearance, visibility and
  translucency to active Android modal windows, so full-screen modal routes no
  longer retain the dialog theme's light system bar.

## 0.6.17 - 2026-08-04

- Add bounded, atomic `Files::download()` support on Android and iOS for
  materializing HTTPS media into the PAM sandbox as a typed `FileReference`.

## 0.6.16 - 2026-08-04

- Canonicalize the Android file-sandbox root before deriving returned relative
  paths, preventing `/data/user/0` and `/data/data` aliases from producing a
  traversal-shaped `FileReference` after `Files::copyAsset()`.

## 0.6.15 - 2026-08-04

- Add `Files::copyAsset()` for atomically materializing packaged project assets
  in the application file sandbox without transporting base64 bytes through
  PHP, with traversal protection and Android/iOS implementations.

## 0.6.14 - 2026-08-04

- Add bounded, normalized positioned text-layer compositing to
  `ImageEditor::render()`, including scale, radian rotation, color and integer
  presentation style for editable social-media compositions.

## 0.6.13 - 2026-08-04

- Decode explicitly passed `$event` expression arguments into `GestureEvent`
  when the target method uses that type, enabling contextual handlers such as
  `moveLayer($id, $event)` without exposing the binary wire payload.

## 0.6.12 - 2026-08-04

- Reject malformed `p-for` directives during template compilation instead of
  deferring the deterministic failure until the component renders on-device.
- Validate that declarative `GestureDetector` trees resolve to exactly one
  child across conditional branches, while accepting complete mutually
  exclusive `p-if`/`p-else-if`/`p-else` chains.

## 0.6.11 - 2026-08-04

- Measure dialog-modal cards at their authored percentage or fixed width and
  intrinsic content height in the shared layout engine, then center the result
  in the viewport instead of assigning an implicit full-screen height.
- Preserve explicit dialog dimensions, min/max constraints, edge-pinned portal
  content and the existing full-screen/sheet presentation contracts.

## 0.6.10 - 2026-08-04

- Reveal the focused input automatically when padding-mode Android keyboard
  avoidance owns a contained vertical scroll view.
- Preserve a 16 dp focus clearance and honor `keyboardVerticalOffset` as extra
  space for adjacent form actions, with API 26–36 instrumentation coverage.

## 0.6.9 - 2026-08-04

- Normalize declarative `ScrollView` deceleration aliases so `normal` and
  `fast` encode as numeric protocol values accepted by both native hosts.
- Clamp declarative numeric deceleration rates to the supported `0...1` range
  and cover alias and numeric behavior with PHP SDK regressions.

## 0.6.8 - 2026-08-04

- Add `Sms::isAvailable()` and `Sms::compose()` for querying platform support
  and opening a pre-addressed native SMS draft without sending automatically.
- Restrict Android drafts to `ACTION_SENDTO` with the `smsto:` scheme so only
  messaging applications can handle the request, declare the corresponding
  Android package-visibility query, and use MessageUI's native composer on iOS.
- Validate recipient count, recipient length and draft size in the PHP SDK and
  both native hosts, with PHP and Android regression coverage.

## 0.6.7 - 2026-08-04

- Preserve an Android dialog modal's intrinsic card width and height and center
  it inside the native backdrop instead of stretching every dialog child to a
  full-screen page.
- Keep full-screen and sheet modal sizing unchanged and cover all three Android
  presentation contracts with instrumentation tests.
- Start Android contact pagination at the requested row, including offset zero,
  instead of discarding the entire first page when the cursor is initially
  positioned before its first result.

## 0.6.6 - 2026-08-03

- Promote the remaining replacement route when a renderer update removes the
  currently active Android route after a completed pop. This prevents a valid
  navigation stack from becoming an entirely blank native surface.
- Return the PHP navigator operation to `Idle` after native transition
  completion instead of leaving a settled pop encoded in later renders.
- Cover active-route replacement and settled-pop finalization with Android and
  PHP regression tests.

## 0.6.5 - 2026-08-03

- Preserve a subpixel safety guard for intrinsic text measured from packaged
  TTF/OTF advances. This prevents Android `TextView` from wrapping a final word
  into a clipped second line when platform hinting rounds the run fractionally
  wider than the font's ideal advance sum.
- Cover packaged-font intrinsic measurement with a regression fixture based on
  a compact chat bubble whose full final word must remain on one line.

## 0.6.4 - 2026-08-03

- Expose the device's IANA time-zone identifier through `DeviceInfo::timeZone`
  on Android and iOS so applications can format API timestamps in local time.
- Preserve source compatibility for manually constructed `DeviceInfo` values
  with a documented `UTC` fallback when older native hosts omit the field.

## 0.6.3 - 2026-08-03

- Honor dark status-bar icons on Android 15 and newer instead of silently
  forcing light icons after the platform's edge-to-edge transition.
- Cover active retained-route status-bar appearance changes on both modern and
  legacy Android window APIs.
- Compile static and bound `disabled` template attributes to the inverse native
  enabled state so controls stop interaction and report their state correctly
  to accessibility services.

## 0.6.1 - 2026-08-01

- Add production plugin manifests for typed IDL fingerprints, Swift Package
  dependencies, Apple frameworks, purpose strings, app entitlements, Info.plist
  fragments, and signed iOS extension targets.
- Generate deterministic Android and iOS plugin registries so third-party
  modules and views autolink without editing the PAM Native host.
- Add an injectable native-module transport for deterministic ecosystem tests
  while retaining the production bridge as the default.
- Accept official namespaced Android permissions and Apple's
  `NFCReaderUsageDescription` key in validated plugin metadata.
- Publish the official 24-package ecosystem architecture and compatibility
  contract.

## 0.6.0 - 2026-07-31

- Add Laravel-inspired named route stacks, tabs, screens and modals. Components
  navigate through their nearest application scope without receiving a
  `Navigator`, and class-based screens hydrate typed constructor parameters.
- Add a bounded typed bridge IDL compiler with sequential module/method/field
  IDs, SHA-256 fingerprints and generated PHP, Kotlin, Swift and Rust
  contracts.
- Promote the priority scheduler into cancellable `AsyncResource` and
  `Suspense` APIs; add deterministic bounded numeric `PNW1` worklet bytecode.
- Formalize advanced retained list/grid/section virtualization and introduce
  recoverable background jobs plus an idempotent offline mutation queue with
  typed lifecycle states, persistence, conflict handling and capped backoff.
- Add append-only Canvas node/property contracts and hardware-accelerated
  Android/UIKit renderers for bounded retained vector commands.
- Add bounded server-driven UI documents with integer node kinds, allowlisted
  components/styles and locally resolved actions; remote documents cannot name
  or execute PHP functions or classes.
- Make Android paging move at most one page per gesture, protect programmatic
  flings from stale gesture origins, and add matching paging, snap interval and
  deceleration behavior plus tests on iOS.
- Replace the repository landing page with an adoption-focused English README,
  publish the platform-runtime guide and migrate the showcase to named routes.

## 0.5.94 - 2026-07-31

- Clear process-local linking, incoming-share, and push subscriptions during runtime shutdown so hot reload can rebuild an app without duplicate-listener exceptions.
- Let a focused native-synced input accept an authoritative PHP value after its latest native value has been acknowledged, allowing composers to clear after send without dismissing the keyboard.

## 0.5.93 - 2026-07-31

- Make Android activity and transparent full-screen modal windows share one
  explicit edge-to-edge contract, including stable system-bar/display-cutout
  insets on Samsung and other OEM window implementations.
- Correct geometric IME overlap in full-screen windows and keep translated
  composer inputs and actions touch-aligned throughout keyboard animations.
- Restrict the closed-IME touch fallback to text inputs so modal taps cannot
  leak through to retained activity buttons, tabs or routes underneath.
- Add an Android API 26–36, navigation-mode, cutout, orientation, multi-window
  and OEM safe-area compatibility contract with a repeatable release matrix.
- Update AndroidX Core to 1.17.0 and cover translated touch registration with
  regression tests.

## 0.5.92 - 2026-07-31

- Complete the 17-block native navigation parity program: route identity,
  layered options, typed actions and bubbling, recursive state, auth guards,
  linking ownership, native controllers, headers/search, sheets, retained
  bottom/top tabs, drawer coverage, gestures, transitions and shared elements.
- Run shared-element geometry, tab selection, controller transitions and
  interactive Back entirely on Kotlin/UIKit UI threads without per-frame PHP
  work; add full-screen and vertical gestures, flip and simple-push variants.
- Bound speculative routes and navigation traces, release subscriptions and
  option layers deterministically, and forward complete Android/iOS lifecycle
  and critical-memory events.
- Add recursive navigation inspection, transition average/p95 metrics,
  versioned JSON exports, deterministic performance gates and a public parity
  matrix covering all delivered behavior.

## 0.5.91 - 2026-07-31

- Introduce Navigation Core 2 with typed actions, interceptable lifecycle
  events, recursive navigation state, exact-route preloading, dynamic options,
  canonical deep links and checksummed state restoration.
- Retain stack, bottom-tab, top-tab and drawer scenes by route key, bubble
  nested state without polling, and recurse Back through the focused child
  before changing its parent.
- Add native top tabs, tab/drawer history policies, reselect-to-pop behavior,
  badges, drawer groups, native headers, search, modal and form-sheet screen
  presentations, orientation policies and light/dark navigation themes.
- Run all stack transitions and interactive gestures on UIKit/Android's UI
  thread; implement every public transition on iOS and Android 14 predictive
  Back without sending progress frames to PHP or replaying the committed pop.
- Extend the append-only protocol with navigation orientation and home-indicator
  intent, including matching PHP, Rust, Kotlin and Swift definitions.
- Add PHP, Rust, Android and iOS regression coverage plus a complete Navigation
  Core 2 guide and compatibility notes.

## 0.5.90 - 2026-07-31

- Establish one explicit Android edge-to-edge window contract before mounting
  the PAM host, avoiding OEM-dependent decor fitting on Samsung devices.
- Capture stable system-bar and display-cutout insets at the root host and use
  them as the lower bound for both `SafeAreaView` and early `DeviceInfo`
  queries, preventing transient zero bottom insets during cold start.
- Stop using Android's legacy visible display frame to compensate edge-to-edge
  flex layouts, which could subtract status/navigation bars a second time from
  fixed bottom siblings.
- Add `Router::restoreState(false)` for applications that require a
  deterministic initial route without deleting persisted domain state or
  briefly mounting a historical navigation stack.

## 0.5.89 - 2026-07-30

- Resolve Android safe areas from stable system-bar and display-cutout insets,
  including transient gesture/button navigation bars and early runtime device
  queries.
- Replace the decor-size heuristic with per-view geometric intersection
  against the window safe rectangle, preventing both missing and duplicated
  insets in edge-to-edge, decor-fitted, nested and bottom-bar layouts.
- Include display cutouts on Android API 28–29 and keep the same stable
  behavior through API 36, with regression coverage for portrait, landscape,
  fullscreen, fitted and bottom-overlap cases.
- Resolve iOS device information from the active window instead of the main
  screen, preserving correct dimensions and safe-area values for notches,
  home indicators, rotation and iPad multiwindow layouts.
- Add UI-thread-native transforms to `GestureDetector` for pan, pinch and
  rotation. High-refresh-rate media viewers can now follow the display cadence
  without dispatching a PHP event or committing a render tree on every frame.
- Add bounded native scale and revision-based transform reset properties with
  matching Android, iOS, PHP and Rust protocol contracts.
- Compose explicit `on:change` handlers with `bind:value` updates so input
  masks and validators observe the freshly bound value instead of being
  silently replaced by the model callback.

## 0.5.88 - 2026-07-30

- Added a public, package-restricted Android background-push broadcast contract
  to the plugin API. Plugins can now handle FCM data-only messages while the
  PHP runtime is suspended by declaring a non-exported receiver for
  `dev.pam.nativeapp.action.PUSH_RECEIVED`.
- Firebase delivery continues to persist the normal PAM push event before
  dispatching the native plugin broadcast, preserving foreground, opened and
  cold-start PHP routing.

## 0.5.87 - 2026-07-30

- Add an explicit pure-function allowlist to restricted template expressions
  for `trim`, `ltrim`, `rtrim`, byte/multibyte length, substring, and casing
  helpers.
- Compose those helpers in interpolations and conditional attributes without
  `eval`, while preserving public component-method calls.
- Reject filesystem, process, network, dynamic, and every other unlisted PHP
  function, with regression coverage for the exact nested expressions used by
  native search, comments, chat, and group-call screens.

## 0.5.86 - 2026-07-30

- Resolve safe-area padding against the system-bar space already consumed by
  Android's decor-fitted content frame. `SafeAreaView` no longer applies the
  status or navigation inset twice on Android versions and OEM windows that do
  not run edge-to-edge.
- Preserve full safe-area padding for edge-to-edge windows and preserve only
  the unconsumed edge in mixed layouts such as a translucent status bar with a
  decor-fitted navigation bar.
- Add unit coverage for decor-fitted, edge-to-edge, and mixed window modes.

## 0.5.85 - 2026-07-30

- Snap Android layout edges in the absolute physical-pixel grid, deriving each
  rendered extent from its rounded start and end edges instead of rounding
  position and size independently.
- Preserve the exact shared center of text-and-icon controls at fractional
  display densities, removing the remaining one-pixel vertical or horizontal
  drift in buttons, headers, tabs, badges, and nested flex layouts.
- Make adjacent siblings share the same rounded edge and round negative
  offsets symmetrically, with unit coverage for all three contracts.

## 0.5.84 - 2026-07-30

- Measure intrinsic text with the actual packaged TTF/OTF face selected by
  `@font-face`, eliminating clipped labels and font-specific centering drift.
- Cache font bytes and normalized glyph advances by asset face, sharing each
  immutable metric snapshot across every text node that uses it.
- Resolve asset fonts before the first native mount on Android and iOS, with no
  UI-thread measurement, post-render correction, or extra frame.
- Keep safe path resolution and the allocation-free generic estimator as the
  fallback for installed, missing, or unsupported font families.

## 0.5.83 - 2026-07-30

- Calibrate intrinsic text widths against Android sans-serif glyph advances
  instead of reserving broad per-run safety space.
- Keep centered text-and-icon rows optically aligned with their container while
  preserving the sub-pixel tolerance that prevents phantom wrapping.
- Refine narrow, punctuation, lowercase, uppercase, digit, and wide-glyph
  classes with regression coverage for text scale and letter spacing.

## 0.5.82 - 2026-07-30

- Preserve inherited CSS typography across compiled component boundaries
  through an internal style context, while keeping those values out of typed
  constructor props and declarative component variants.
- Fix nested icons and other prop-strict components failing when an ancestor
  authors `color`, font, line-height, alignment, letter spacing, or text case.
- Cover both the public prop boundary and inheritance into a nested
  `.pam.php` component with regression tests.

## 0.5.81 - 2026-07-30

- Add PHP-compatible, right-associative `??` null coalescing to restricted PAM
  template expressions, including safe missing and nested array/property paths.
- Keep missing values strict outside a coalescing expression and cover null,
  present, chained and nested fallback behavior without introducing `eval`.

## 0.5.80 - 2026-07-30

- Accept Expo Image's familiar `cachePolicy="memory-disk"` and camel-case
  `memoryDisk` spellings as aliases for PAM's native memory-plus-disk
  `force-cache` policy on `Image` and `ImageBackground`.
- Publish the aliases through the PAM template completion metadata and cover
  the mapping with a renderer regression test.

## 0.5.79 - 2026-07-30

- Accept `keyboardType="default"` and the familiar React Native keyboard names
  (`email-address`, `number-pad`, `numeric`, `phone-pad`, `decimal-pad`, and
  text-keyboard variants) as aliases for PAM's typed native keyboard modes.

## 0.5.78 - 2026-07-30

- Accept the standard CSS `text-align: left` and `text-align: right` values as
  aliases for PAM's direction-aware `start` and `end` alignment. Existing
  templates keep their behavior, while web-style component CSS no longer
  fails during mount.

## 0.5.77 - 2026-07-30

- Position absolute flex children with automatic insets from their CSS static
  position. `align-items`/`align-self` and `justify-content` now center or
  trail badges, tab indicators, logo layers, and other absolute adornments
  without app-specific offsets.

## 0.5.76 - 2026-07-30

- Add safe PHP `.` string concatenation to template expressions with PHP 8
  arithmetic precedence, while preserving PAM's `$object.property` shorthand.
  Only scalar, null, and `Stringable` operands are accepted; arrays and other
  unsafe coercions fail during rendering.

## 0.5.75 - 2026-07-30

- Resolve Android `StatusBar` from the active retained navigation route instead
  of letting a newer hidden route override the visible screen. Push, pop,
  replace, restored routes, and cancelled back gestures now update system UI
  from the actual route target.

## 0.5.74 - 2026-07-30

- Align conservative intrinsic text frames from the relevant flex axis:
  `align-items`/`align-self` in columns and `justify-content` in rows. Centered
  text-and-icon controls now stay optically centered without changing the
  authored alignment of explicitly sized or growing text.

## 0.5.73 - 2026-07-30

- Add typed, zero-selector-runtime CSS `box-shadow` with color, x/y offset,
  blur, spread, and `none` across Android and iOS.
- Center auto-width native text inside its deliberately conservative intrinsic
  frame whenever the parent cross-axis alignment is centered or trailing,
  eliminating visible drift without sacrificing glyph-clipping protection.
- Apply CSS `text-align` on iOS with the same start/center/end behavior as
  Android.
- Accept `backgroundColor`, `barStyle`, `animated`, and `translucent` on
  template `StatusBar`, matching familiar mobile authoring without silently
  leaving the platform defaults active.

## 0.5.72 - 2026-07-30

- Resolve every `asset://…` image and packaged font relative to the PAM
  project bundle on Android and iOS, without exposing the internal `pam/`
  namespace to application code.
- Reject empty, traversal, query, fragment, and malformed packaged-asset paths
  before they reach platform file APIs.

## 0.5.71 - 2026-07-30

- Compile CSS colors with web semantics: `transparent`, the complete named
  color set, `#RGB`, `#RGBA`, `#RRGGBB`, `#RRGGBBAA`, modern/legacy
  `rgb()`/`rgba()`, and `hsl()`/`hsla()`.
- Make scoped cascade independent from class order in markup: tag rules form
  the base, matching classes use stylesheet source order, and authored PAM
  attributes win last.
- Inherit native text color, family, size, weight, style, spacing, line height,
  alignment, and case through layout containers, while resolving each
  descendant against the best packaged `@font-face`.
- Add nested custom-property references and `var(--token, fallback)` with
  circular-reference and expansion-depth protection.
- Add `rem`, logical inline/block box shorthands, CSS `transform`,
  `object-fit`, `visibility`, `box-sizing: border-box`, percentage opacity,
  ratio syntax, font stacks, `border: none`, `background: none`, and common
  text-decoration syntax to the zero-runtime scoped CSS compiler.

## 0.5.70 - 2026-07-30

- Make the Android renderer artifact self-contained for Firebase-enabled apps
  by shipping the root Google Services plugin declaration, Firebase source
  set, and ProGuard configuration with the app renderer.

## 0.5.69 - 2026-07-30

- Retry transient Android image-load failures while their native view remains
  attached, preventing the first visible `VirtualizedList` cell from staying
  blank until it is recycled.
- Reuse a completed same-source image request only while it still owns visible
  pixels; a completed request without a drawable now starts fresh immediately.

## 0.5.68 - 2026-07-30

- Include the versioned native engine C header in the Android renderer archive,
  keeping bridge sources, static engines and their ABI contract self-contained.

## 0.5.67 - 2026-07-30

- Recover automatically from a rejected incremental render patch by preserving
  PHP component identity and immediately resynchronizing the native renderer
  with one complete tree.
- Make the property-only Rust fast path transactional with a proportional
  rollback journal, preserving its no-tree-clone performance on success.
- Expose the retained engine's last commit error through its stable C ABI and
  include the precise diagnostic in Android and iOS logs.
- Prevent recoverable patch desynchronization from opening a native runtime
  error overlay.
- Force release jobs to rebuild Android engine archives from source so cached
  cross-target artifacts cannot leak into a newer protocol release.

## 0.5.66 - 2026-07-30

- Allow a false conditional component root to render an inert invisible native
  placeholder that consumes no parent flow space, while continuing to reject
  ambiguous multiple-root templates.

## 0.5.65 - 2026-07-30

- Add safe numeric `+`, `-`, `*`, `/`, and integer `%` operators to template
  expressions with conventional precedence, grouping, numeric type checks, and
  division-by-zero protection.

## 0.5.64 - 2026-07-30

- Compile the complete one-to-four-value CSS `border-radius` shorthand into
  native per-corner radii while preserving the compact uniform-radius path.
- Add percentage `left`, `top`, `right`, and `bottom` offsets to the protocol
  and resolve them against the retained inner containing block in Rust.

## 0.5.63 - 2026-07-30

- Add native `flex-wrap` row and column layout to the retained Rust engine,
  including intrinsic cross-axis measurement for content-sized containers.
- Compile CSS `inset`, `translation-x`, and `translation-y` into native layout
  and compositor properties.
- Accept directional border color declarations while documenting that the
  current native border renderer uses one shared color for all four edges.

## 0.5.62 - 2026-07-30

- Compile native-safe `border-top`, `border-right`, `border-bottom`, and
  `border-left` CSS shorthands into directional widths and the shared native
  border color, matching the existing `border` shorthand.

## 0.5.61 - 2026-07-30

- Add a native `DrawingCanvas` on Android and iOS with coalesced freehand
  input, brush/eraser modes and tokenized undo/clear commands. Completed
  strokes cross the PHP boundary only once and stay normalized to the displayed
  image content.
- Let the off-render-thread image editor flatten bounded drawing documents
  before transforms and export.
- Enforce `maxWidth`, `maxHeight` and `outputQuality` in the iOS image editor,
  matching the Android contract introduced in 0.5.59.

## 0.5.60 - 2026-07-30

- Add `scrollTargetOffset` to tokenized `scrollRequest` operations so an
  application can restore an observed logical scroll offset without binding a
  continuously controlled `contentOffset`.
- Preserve existing descendant `scrollTargetTestId` priority and end-scroll
  behavior while applying explicit offset requests on Android and iOS.

## 0.5.59 - 2026-07-30

- Add bounded `maxWidth`, `maxHeight`, and `outputQuality` controls to the
  native image editor without breaking existing calls.
- Decode large Android images with a source-size-aware sample before crop,
  effects, and composition, then perform one final filtered resize off the UI
  thread.
- Document the optimized avatar and attachment pipeline in the package and
  public PAM Native media guides.

## 0.5.58 - 2026-07-30

- Use the context-aware `MediaRecorder` constructor on Android 12 and newer
  while retaining the API 26–30 fallback.
- Publish native tri-state accessibility check semantics on Android 16 and
  preserve boolean compatibility on earlier platform versions.
- Replace pooled accessibility range metadata on Android 11 and newer while
  retaining the legacy API 26–29 path.
- Keep Android media-path tests null-safe under the current Kotlin compiler.

## 0.5.57 - 2026-07-30

- Add a direct Android `MediaLibrary` API for paginated image/video metadata,
  album summaries and Android 14 selected-photo access, with all MediaStore
  work isolated from the UI thread.
- Add `Files::importUri()` so custom galleries copy only the asset the user
  actually selects into PAM's bounded private sandbox.
- Return typed `MediaAsset`, `MediaAssetPage` and `MediaAlbum` values without
  moving thumbnail bytes through the PHP bridge.
- Upgrade `PermissionKind::Photos` on Android to report granted, limited,
  denied and blocked access across the platform's versioned media permission
  model.

## 0.5.56 - 2026-07-30

- Synchronize Android `google-services.json` through an incremental Gradle
  task with exact file inputs and outputs, keeping Firebase builds correct
  after `mobile prepare` even when Gradle reuses its configuration cache.

## 0.5.55 - 2026-07-30

- Compile `text-decoration` from PAM styles into the existing typed native
  text-decoration contract, including underline and line-through variants.
- Remove empty scoped-style blocks during formatting.

## 0.5.54 - 2026-07-30

- Apply the conventional `src/app.css` stylesheet to every PAM component at
  compile time, with local scoped rules winning the cascade and no runtime CSS
  parser or selector pass.
- Resolve imports relative to the global or local stylesheet that declares
  them and include the complete global graph in component cache invalidation.
- Add optional zero-glue Android Firebase Cloud Messaging reception when
  `.pam/google-services.json` or `google-services.json` is present, without
  adding Firebase bytecode to applications that do not configure it.
- Persist received native push payloads across process/runtime startup so PHP
  listeners can reconcile background events reliably.

## 0.5.53 - 2026-07-30

- Expose top, right, bottom, and left safe-area insets through `DeviceInfo` in
  logical points on Android and iOS so custom native chrome can match each
  device without fixed status-bar or navigation-bar guesses.

## 0.5.52 - 2026-07-30

- Add compile-time relative `@import` support to scoped PAM styles so shared
  fonts, tokens, tag defaults, and semantic classes can live in ordinary CSS
  files without adding a runtime CSS engine.
- Resolve nested imports inside the nearest Composer project, reject traversal,
  remote sources, cycles, oversized graphs, and invalid syntax, and include
  imported contents in component cache invalidation.
- Preserve and normalize `@import` statements in `pam-native-format`.

## 0.5.51 - 2026-07-30

- Render Android video through a retained `TextureView` and native
  `MediaPlayer`, keeping playback inside ordinary view clipping, transforms,
  transitions, and z-order instead of a detached `SurfaceView` layer.
- Preserve native transport controls, seeking, looping, playback rate,
  lifecycle pause/resume, streaming cache, and media events on the new
  texture-backed player.
- Clip the complete Android virtual-list draw pass, including overlays and
  foregrounds, at the authored viewport.
- Install the release-like Android application target before Macrobenchmark
  instrumentation instead of treating the benchmark module as a
  self-instrumenting application.

## 0.5.50 - 2026-07-30

- Clip Android virtualized-list drawing directly at the native canvas
  viewport, including translated or animated rich descendants that platform
  child clipping alone cannot contain.
- Add compile-time scoped `@font-face` aliases for packaged TTF and OTF assets,
  with numeric weight and italic variant selection through familiar CSS
  `font-family`, `font-weight`, and `font-style` declarations.
- Resolve font aliases to cached native asset families before the component is
  rendered, preserving PAM's zero-CSS-runtime contract.

## 0.5.49 - 2026-07-30

- Keep Android virtual-list viewports and recycled holders as hard native paint
  boundaries so media cannot draw over headers, adjacent rows, or tab bars
  while scrolling.
- Preserve component-level `overflow` behavior inside each recycled cell.

## 0.5.48 - 2026-07-30

- Let rich `VirtualizedList` and `VirtualGrid` cells keep their authored
  heights, or widths for horizontal lists, while `rowHeight` remains the
  fallback and prefetch estimate.
- Size each Android `RecyclerView` holder from the Rust-computed cell frame and
  patch changed extents without remounting stable cells.
- Apply extent-only updates synchronously on already-bound Android holders and
  preserve their internal `RecyclerView.LayoutParams` ownership, avoiding a
  stale frame on older API levels.
- Add the clearer `estimatedRowHeight` PHP and template alias while preserving
  existing `rowHeight` call sites.

## 0.5.47 - 2026-07-29

- Clip Android container descendants to the authored rounded border path when
  `overflow: hidden` is active, including `View`, `Row`, `Column`,
  `Pressable`, and `ImageBackground`.
- Recompute the native clip path only when bounds or corner radii change and
  restore visible overflow immediately when the property is removed.
- Connect the same public overflow contract to UIKit `masksToBounds` on iOS.

## 0.5.46 - 2026-07-29

- Give declarative `ScrollView` a native `Row` or `Column` content container,
  allowing one or many direct children without stretching a compact item to
  the viewport or failing when a conditional loop renders multiple items.
- Keep low-level `Scroll` source-compatible with its explicit single-content
  contract.

## 0.5.45 - 2026-07-29

- Add compiled `<style scoped>` blocks to `.pam.php` components with native
  tag/class selectors, component-local custom properties, deterministic
  cascade, dynamic classes, percentages, and box/border shorthands.
- Reject unsupported selectors, nested rules, unresolved variables, and CSS
  properties without a native protocol contract during component compilation.
- Make `p-if`, `p-else-if`, `p-else`, and `p-for` the canonical PAM template
  directives while retaining deprecated `v-*` aliases for migration.
- Ship the idempotent `pam-native-format` Composer binary to indent templates,
  normalize scoped styles, and migrate legacy directives across files or
  directories.
- Redistribute flex growth after min/max constraints instead of leaving unused
  space, and reject non-finite flex bounds before they reach native frames.
- Match Rust text measurement to the logical-point letter-spacing contract and
  apply authored `lineHeight` exactly on retained Android text views.
- Convert non-animated translation values from logical points to Android pixels
  consistently with animated transforms.
- Fix `w-full` to resolve to 100% of the containing block and add `h-full`.
- Map `contain` images to Android `FIT_CENTER`, matching PAM's authored-frame
  contract by scaling small and large bitmaps proportionally to fit.
- Remove the need for layout-breaking scale transforms when rendering compact
  packaged icons and other low-resolution assets.

## 0.5.44 - 2026-07-29

- Cancel stale native long-poll waiters before a hot reload and let the new PHP
  runtime immediately re-arm deep-link, incoming-share, and push listeners.
- Drop asynchronous native completions from older runtime generations so a
  reload cannot deliver obsolete callbacks into the new application instance.

## 0.5.43 - 2026-07-29

- Convert logical-point text letter spacing to Android `em` units using the
  authored font size, matching the shared PAM and React Native-style contract.
- Reapply letter spacing when font size changes so retained text stays
  metrically stable.

## 0.5.42 - 2026-07-29

- Load project-packaged TTF and OTF families through `fontFamily="asset://…"`
  on Android, with guarded asset paths and a per-renderer native typeface cache.
- Preserve Android installed-family behavior for ordinary font family names and
  fall back safely when a packaged font cannot be decoded.

## 0.5.41 - 2026-07-29

- Prune obsolete content-addressed Android application releases outside the
  startup path while retaining the active bundle and one previous release for
  rollback or diagnostics.
- Preserve application state, Nitro databases, cached media, and the active
  executable bundle during release cleanup.

## 0.5.38 - 2026-07-29

- Keep the iOS image-editor wire decoding contract local to its module so the
  release renderer compiles independently from other module extensions.

## 0.5.37 - 2026-07-29

- Add a typed, asynchronous native image editor with crop, rotation, horizontal
  flip, filters, tonal adjustments, text overlays, and compact stickers.
- Keep edited images inside the guarded PAM file sandbox as upload-ready JPEGs.

## 0.5.36 - 2026-07-29

- Apply the shared `ImageFit` contract to native video players on Android and
  iOS, including aspect-fill `cover`, aspect-fit `contain`, and `stretch`.
- Expose `MediaPlayer::fit()` in the PHP SDK and keep its reset behavior
  consistent with native images.

## 0.5.35 - 2026-07-29

- Keep PAM layout frames authoritative for Android images so intrinsic drawable
  proportions cannot collapse full-width media inside virtualized list cells.

## 0.5.34 - 2026-07-29

- Add cross-platform cache usage and cleanup through `Caches`, reporting image,
  media and temporary bytes while preserving explicitly pinned offline media by
  default.

## 0.5.33 - 2026-07-29

- Add configurable Android share targets and a typed `IncomingShares` API for
  cold/warm `ACTION_SEND` and `ACTION_SEND_MULTIPLE`, importing shared files
  into the app sandbox before dispatch.

## 0.5.32 - 2026-07-29

- Parse template tags with a quote-aware scanner so comparison operators such
  as `<` and `>` remain valid inside bound and conditional attributes.

## 0.5.31 - 2026-07-29

- Added bounded incoming deep-link delivery for Android cold starts and
  `singleTask` warm starts through `Linking::initial()` and
  `Linking::listen()`.
- Added `Linking::listenAndRoute()` to connect native URL delivery directly to
  the existing typed navigator matcher.
- Added the public `PamLinking` bridge for iOS application and scene delegates.
- Custom schemes can match both URI path-only patterns and host-plus-path
  patterns such as `pushin://profile/david`.

## 0.5.30 - 2026-07-29

- Added cross-platform `MediaPickerType::Media` filtering for image-or-video
  social galleries without exposing unrelated documents.
- Sync the current development bundle when Android reconnects after process
  restart, eliminating stale embedded screens on the first render.

## 0.5.29 - 2026-07-29

- Added tokenized native `ScrollView` requests for instant jumps to the end or
  to a descendant identified by `testId`, without measuring content in PHP.
- Added PHP builder and template APIs through `scrollRequest` and
  `scrollTargetTestId`.
- Added Android instrumentation coverage for deterministic target and end
  scrolling.

## 0.5.28 - 2026-07-29

- Flush focused `sync="native"` input values before press actions so handlers
  always receive the exact text visible on screen without per-keystroke bridge
  traffic.
- Let Android's IME consume Back inside PAM modals before dispatching the
  modal's route-close callback.

## 0.5.27 - 2026-07-29

- Let media capture callers handle camera unavailability and user cancellation
  through an optional failure callback instead of crashing the PHP runtime.

## 0.5.26 - 2026-07-29

- Add cross-platform `AudioRecorder::watch()` telemetry with coalesced native
  duration and normalized amplitude samples on Android and iOS.
- Stop recorder observations automatically when a recording is stopped,
  cancelled or the runtime closes.

## 0.5.25 - 2026-07-29

- Add guarded `count()` and strict-capable `in_array()` collection helpers to
  declarative template expressions, enabling efficient derived list state
  without duplicating membership flags into every rendered item.

## 0.5.24 - 2026-07-29

- Keep the resolved Android sandbox file URI after the media-cache pass instead
  of allowing its no-op result to restore the original `pam-file:///` source.

## 0.5.23 - 2026-07-29

- Preserve the provider's original display name when Android and iOS import a
  picked file, while keeping the collision-resistant UUID exclusively in its
  opaque sandbox path.

## 0.5.22 - 2026-07-29

- Resolve `pam-file:///` video and audio sources into the application sandbox
  before Android playback, with the same authority, traversal, existence and
  percent-decoding guarantees already used by native images.

## 0.5.21 - 2026-07-29

- Cancel competing `Pressable` tap and long-press semantics as soon as a
  composed native gesture recognizes movement, preventing pan/swipe actions
  from also opening contextual menus.

## 0.5.20 - 2026-07-29

- Keep fixed header and footer dimensions intact inside Android
  `SafeAreaView`, while flex children consume the real visible window
  viewport exactly once across edge-to-edge and consumed-system-bar modes.
- Hydrate declarative gesture payloads as typed `GestureEvent` objects.
- Give template `GestureDetector` tags the same pointer and distance defaults
  as the imperative API, including two-pointer pinch and rotation gestures.

## 0.5.19 - 2026-07-29

- Persist completed audio recordings inside `pam-files/recordings` on Android
  and iOS so voice-message outboxes survive process death and device restarts.
- Expose the upload-ready sandbox `relativePath` while preserving the recording
  URI for playback and guarded deletion.

## 0.5.18 - 2026-07-29

- Deliver HTTP transport failures as status-zero `HttpResponse` values with a
  typed error instead of throwing across the component runtime.

## 0.5.15 - 2026-07-29

- Add typed `Files::pickMany()` on Android and iOS with native multi-selection,
  ordered background imports, bounded batches, unique sandbox paths, and
  transactional cleanup when an import fails.

## 0.5.14 - 2026-07-29

- Accept React Native/CSS-compatible `flex-start` and `flex-end` aliases for
  template `alignItems`, `alignSelf`, and `justifyContent` properties.

## 0.5.13 - 2026-07-29

### Added

- Add `SQLite::transaction()` for up to 10,000 heterogeneous prepared
  statements in one bridge call and one native Android/iOS transaction.
- Roll back the complete statement batch on the first preparation, binding, or
  execution failure, enabling atomic offline-first snapshot replacement.

## 0.5.12 - 2026-07-29

### Fixed

- Template `&&` and `||` expressions now always consume their right operand,
  preventing valid compound conditions from failing with an unexpected-token
  error when PHP short-circuits the evaluated boolean value.
- Empty successful storage reads are treated as cache misses instead of invalid
  wire maps, and iOS now returns the same encoded empty-map contract as Android.

## 0.5.11 - 2026-07-29

- Add a typed, asynchronous audio recorder for Android and iOS with AAC/M4A
  capture, real duration and file-size metadata.
- Support cancellation and guarded deletion of temporary recorder files.
- Release recorder resources and audio sessions deterministically during
  shutdown and failure paths.

## 0.5.10 - 2026-07-29

- Make template `bind:value` and `bind:checked` changes participate in the
  component lifecycle by invoking `updating`, `updated`, and `propsChanged`.
- Avoid lifecycle work when a native binding reports an unchanged value.
- Add PHP SDK contracts covering lifecycle-aware text and toggle bindings.

## 0.5.9 - 2026-07-28

- Give Android dialogs an overlay-priority predictive-back callback so one
  hardware Back gesture closes only the top modal instead of also popping the
  underlying PAM Native route.
- Decode cached GIF and animated WebP sources as native animated drawables on
  Android 9+, without re-downloading or flashing the image between renders.

## 0.5.8 - 2026-07-28

- Add typed, asynchronous current-location access on Android and iOS with
  configurable accuracy, timeout and cached-position age.
- Return coordinates, accuracy, altitude, speed, bearing and capture timestamp
  through the public PHP SDK without blocking rendering.

## 0.5.7 - 2026-07-28

- Coerce dynamically bound hexadecimal colors to native integer values across
  all color properties, matching static template color behavior.
- Include the received wire value type in Android integer-property errors.

## 0.5.6 - 2026-07-28

- Add a first-class system Back interceptor to stack navigation so screens can
  dismiss transient editing, selection, search, sheet, and viewer states before
  the route is popped.

## 0.5.4 - 2026-07-28

- Add a native SQLite bulk-write fast path that crosses the bridge once,
  reuses one prepared statement and commits one transaction.
- Enable WAL, normal synchronous durability, foreign keys, bounded lock waits,
  and memory-backed temporary storage for private application databases.

## 0.5.3 - 2026-07-28

- Keep flex layouts consistent after safe-area insets reduce their native
  viewport, so fixed headers and composers remain visible around flexible
  scroll content.
- Clip Android scroll content to its viewport and preserve end-following
  during renderer reconciliation.
- Ship the Android renderer sources and matching Rust engines together in the
  GitHub release to prevent mixed protocol versions.

## 0.5.2 - 2026-07-28

- Add typed, paginated Android and iOS contacts access with an explicit
  contacts permission.
- Add native chat timeline anchoring, near-end auto-follow and visible-position
  preservation to `ScrollView` across Android and iOS.

## 0.5.1 - 2026-07-28

- Add generic native HTTP requests across Android and iOS with GET, POST, PUT,
  PATCH and DELETE methods, bounded request bodies and timeouts, custom headers,
  Bearer authentication and JSON helpers while preserving the existing GET API.

## 0.5.0

- Consume independently versioned PHP 8.4 and 8.5 Android runtimes owned and
  verified by PAM, with side-by-side layouts and project-level selection
  compatible with reproducible CLI lock files.

## 0.4.8

- Reapply explicit Android scroll offsets after retained content completes its
  next layout pass, keeping newly appended chat bubbles visible above the
  composer and software keyboard.
- Tighten the showcase chat composer to the Android keyboard and add
  comfortable native input padding while keeping its header fixed above the
  keyboard-adjusted conversation.
- Keep showcase headers in a stable foreground layer and adapt Android 15+
  status-bar icons to the platform-enforced dark system-bar background.

## 0.4.7

- Keep the chat composer focused and the software keyboard visible after
  sending while clearing the retained native input authoritatively.
- Animate only newly sent bubbles with a short native spring using opacity,
  translation and scale, then keep the conversation pinned to its end.

## 0.4.6

- Give every Gallery detail screen a consistent, safe-area-aware header frame
  with centered 48 dp controls and deliberate spacing below system UI.
- Polish the chat with correctly aligned incoming and outgoing bubbles,
  append-only messages, automatic end positioning and a keyboard-safe composer.
- Translate the complete Gallery and engineering lab experience to English.

## 0.4.5

- Keep `KeyboardAvoidingView` composers and submit actions visible on
  edge-to-edge Android hosts by combining animated IME insets with the actual
  window-resize delta, including reliable listener cleanup on unmount.
- Add the presentation-ready PAM Native Gallery with commerce, offline
  finance, chat and field-operation experiences while preserving the original
  runtime laboratory and 10,000-row benchmark route.
- Replace default showcase header buttons with accessible 48 dp native
  pressables, consistent state feedback and product-specific visual treatment.
- Align the starter documentation, showcase and reference plugin with the
  current `0.4.x` SDK and add `pam mobile doctor` to the first-run path.

## 0.4.4

- Add first-class native image/video/audio caching with memory and disk
  policies, TTL, stable keys, offline pinning, checksums, deduplicated
  downloads, bounded eviction, cache lifecycle events, and declarative tag
  attributes on `Image` and `MediaPlayer`.
- Add production runtime fast paths: bounded priority scheduler, render
  coalescing, property-level dependency tracking, cached component factories,
  strict compiler checks, correlated profiling, confirmed-frame checkpoints,
  deterministic fuzzing and enforceable encoder performance budgets.
- Expand `Component` with typed immutable props, setup/render hooks, reactive
  local state, computed/memo values, update guards, effects/watchers, guaranteed
  cleanup, render error boundaries, provide/inject context, typed slots/events,
  exposed component refs and lifecycle-safe native refs.
- Add Pam Store global reactive state with atomic actions, computed values,
  selectors, transactions, subscriptions, versioned persistence, migrations,
  middleware, action policies, optimistic rollback, undo/redo, time travel,
  encrypted persistence and SQLite/API replica adapters.
- Add typed permission decisions, push receive/open streams with deep-link
  routing, continuous sensor/device observation and lifecycle-aware media.
- Expand DevTools with capability latency/failure timelines and native
  integration-test fixtures.
- Harden WebView navigation, file streaming, SQLite result sizes and bounded
  push payload queues.
- Add semantic gestures, interactive stack navigation and native Bottom Sheets.
- Add declarative keyframe animation, advanced image loading, WebView and native
  video/audio playback.
- Add typed files, document picking, camera capture, SQLite, background tasks,
  local/push notification registration, clipboard, drag/drop, native menus,
  sensors and device-state APIs across Android and iOS.

## 0.3.0

- Add integer-backed async, form, motion, haptic and adaptive-tab contracts.
- Add attribute-driven typed forms with drafts, server errors and explicit
  submission state.
- Add native Android and iOS motion with accessibility preferences respected.
- Add lazy adaptive tab navigation with persistence, branded appearance,
  accessibility semantics and selection haptics.
- Add Android system haptics, a live UIKit DevTools overlay and expanded
  product-level tests.

## 0.2.1

- Add Android protocol, renderer, event routing, view identity and navigation
  instrumentation coverage.
- Validate Android API 26 and 36 at the supported platform boundaries.
- Make runtime preparation reproducible from a pinned, checksummed PAM release.
- Publish the Android plugin API and PHP SDK alongside the iOS renderer.
- Align repository metadata, SDK constraints and protocol documentation.

## 0.2.0

- Add the UIKit renderer and the expanded protocol-compatible component surface.
