# Android Activity lifecycle and configuration changes

PHP runs once per process. `PamActivity` is only its surface: when Android
destroys and recreates the Activity while the process lives, the new Activity
re-attaches to the same runtime and remounts the retained tree (PHP state is
kept, nothing is re-executed). The native module registry, however, is bound
to the Activity: a recreation builds a new registry and **retires** the old
one. Modules that implement `SurfaceRetirableModule` release only their
surface resources (`retireSurface()`); every other `AutoCloseable` module is
**closed**, so its sockets, sessions, listeners and pending callbacks end.

To keep that rare, every configuration change the renderer can apply in
place is declared in the `PamActivity` manifest entry
(`android/app/src/main/AndroidManifest.xml`, copied into every generated
`.pam-native/android` workspace by `pam`).

## Locking the orientation

`android.orientations` in `pam-native.json` (same values as
`ios.orientations`) becomes `android:screenOrientation` on `PamActivity`:

| `android.orientations` | `screenOrientation` |
| --- | --- |
| `["portrait"]` | `portrait` |
| `["portraitUpsideDown"]` | `reversePortrait` |
| `["portrait", "portraitUpsideDown"]` | `sensorPortrait` |
| `["landscapeRight"]` | `landscape` (natural landscape, home side on the right) |
| `["landscapeLeft"]` | `reverseLandscape` |
| `["landscapeLeft", "landscapeRight"]` | `sensorLandscape` |
| omitted, or portrait and landscape mixed | not set: follows the sensor and the user's rotation lock |

A route's `NavigationOrientation::PlatformDefault` returns to this value, so
a portrait app stays portrait after a route that freed rotation. With
`targetSdk` 36, Android 16 ignores the lock on large screens
(`smallestScreenWidthDp` >= 600), so tablets and unfolded foldables still
rotate. `orientation` stays in `configChanges`: rotations that do happen are
applied in place.

```json
{ "android": { "orientations": ["portrait"] } }
```

## Declared `configChanges`

| Value | What PamActivity does in `onConfigurationChanged` |
| --- | --- |
| `orientation`, `screenSize`, `smallestScreenSize`, `screenLayout` | Engine relayout with the new window size, safe area and a `dimensions` event (deviceType follows `smallestScreenWidthDp`). A focused input keeps its focus, selection and keyboard (see [The focused input across a rotation or a resize](#the-focused-input-across-a-rotation-or-a-resize)). |
| `keyboard`, `keyboardHidden`, `navigation` | Same relayout/`dimensions` event; `inputMode` is recomputed from the new configuration. |
| `uiMode` | Window background and system bars restyled, `dimensions` event with the new appearance (see [appearance.md](appearance.md)). |
| `fontScale` | Cached engine text measurements are dropped, the engine relayouts with the new effective text scale (`PamTextScale`), PHP receives the new `fontScale`, then the mounted views are rebuilt from the retained tree so every text size is applied again. |
| `density` | Same as `fontScale`: text is measured again and the remount converts every dp value (frames, borders, radii, shadows, image targets) with the new density. |
| `locale`, `layoutDirection` | Same remount (text transforms, number formats, hyphenation and RTL-resolved gravities are rebuilt); the window resolves the new direction itself. The `dimensions` event carries the system `locale`; `useLocale()` asks DeviceInfo again when it differs from the one it knows. |
| `mcc`, `mnc` | Nothing to apply: the PAM UI does not use carrier-qualified resources. |

The remount is the same operation a recreated Activity performs (all views
rebuilt from the engine's retained tree, PHP untouched), minus the module
registry replacement. These changes come from system settings, so they usually
happen while the app is in the background.

### View state kept across the remount

Node ids are stable across the replay, so the renderer captures the native
state PHP does not own right before it drops the old views and puts it back on
the rebuilt ones:

- **Scroll position, by anchor row.** A `ScrollView` records the node under its
  leading edge (descending through content wrappers at least a viewport long to
  the row the reader sees) and how far into it the edge is, as a fraction of
  its extent; a `FlatList`/`VirtualizedList`/`SectionList` records the row
  under the top (left) edge the same way, by item id. After the replay the
  same row is put back under the edge with its re-measured extent, so a font
  that grew does not push the reader elsewhere. A list or scroll resting at
  either end stays there (an inverted chat at its newest message, a feed at
  its top, a log at its end). The retained `contentOffset` and
  `initialScrollIndex` do not apply again: the reader had already left them.
- **The focused input**: it gets the focus back with its selection, and the
  keyboard reopens if it was open. The handoff is invisible to PHP (no
  `onBlur`/`onEndEditing`/`onFocus`); a pending draft is still delivered
  before the old editor goes, as on any blur. The input is captured when the
  configuration change arrives: the IME restarts for the new font scale or
  locale and hides for a moment, which does not count as the user closing it
  (the usual blur on a hidden keyboard is held until 2 s after the remount; any
  remount that rebuilds a focused input holds it, since dropping the old editor
  hides the keyboard too). If
  the IME hid before the change reached the Activity, PHP saw that blur and then
  sees the refocus.

- **Pagers.** A paging `ScrollView` anchors on its page (not a row inside it)
  and is put back on a page boundary; a paging list keeps its item like any
  other list.
- **Media.** A video or audio clip is put back at its position, playing or
  paused as it was: a clip the user paused stays paused even if its node
  autoplays. This also holds when the change came while the app was stopped
  (a font size set in the system settings) and its decoder was freed: the
  clip resumes from its place when the app is back. A `currentTime` that PHP
  sends with the replayed tree wins over the saved position, and visibility
  autoplay still decides whether a clip plays.

Not kept: a fling in progress (it stops) and state inside views that are not
mounted when the remount runs (a nested list in an off-screen cell).

### The focused input across a rotation or a resize

A rotation or a new window size (split screen, a fold, a tablet-sized display)
keeps the mounted views, so the focused input stays the same view. On Android
11 and later the IME still hides for a moment while the window reconfigures,
and the root host would take that for the user closing the keyboard and blur
the input. Every such change holds that blur as a remount does: until 2 s after
the change, a hidden keyboard does not blur the focused input, which keeps its
selection, and the keyboard comes back. If the IME hid before the change
reached the Activity, the input it blurred gets its focus, selection and
keyboard back, and PHP sees that blur, then the focus.

The hold covers only the restart's own hides. Once the keyboard has stayed up
for 500 ms, counted from when it came back (or from the change, if it never
went down), closing it (back, or a gesture) blurs the input and the keyboard
stays down, even within those 2 s, as without a configuration change, and a
remount that follows does not give that input its focus or keyboard back. A
restarting IME can show and hide more than once before it stays up (twice
after a font size change on Android 11), so a close within those 500 ms is
still taken for the restart's. Another change, a remount that rebuilds the
focused input, or the IME starting to serve that input again (a new input
connection, as for the rebuilt input) starts the 500 ms again. If the keyboard that was open has not
settled when the 2 s are up (a slow device whose IME keeps restarting), the
hold waits for it, for at most 1.5 s more; a keyboard the user closed is not
waited for.

Changes can come in a burst: a tablet-sized display, or a fold, arrives as a
new size and then a new density, and each may remount. The keyboard that was
open when the first one arrived counts as open for every change of the burst,
even if the second one lands before the IME is back up, and the editor
rebuilt last gets the focus, selection and keyboard.

"Closing" is the IME turning invisible, not its inset reaching 0. A floating
keyboard (Gboard "Floating") or a fullscreen one (extract mode, common in phone
landscape) is visible with no inset, because it covers no reserved area of the
window: the input keeps its focus, and closing that keyboard blurs it as a
docked one does. `Keyboard` in PHP reports the area the keyboard covers, so
it reads hidden with height 0 while the keyboard floats (see
[Keyboard visibility and height](keyboard.md#floating-and-fullscreen-keyboards-android)).

### Recreated Activity

When the Activity is still recreated (an undeclared change below, or the
system reclaiming a stopped Activity while the process lives),
`PamActivity.onDestroy` detaches with `keepViewState`: PamRuntime captures the
same scroll anchors from the old renderer and hands them to the renderer of
the next Activity, whose first remount restores them with the rows measured
for the new configuration. Focus is not carried (the old window's editor and
keyboard go with it). An Activity the user finished (back out of the app)
keeps nothing: the next launch opens like a new screen.

### `App::reload()`

`App::reload()` relaunches PHP like a cold start, and the surface follows: the
new request's first frame is not applied as a diff against the old tree (node
ids are derived from the tree position, so a ScrollView or list at the same
place would have kept its views and their offsets). The runtime replaces it
with a remount on a cleared renderer that carries no view state: every
ScrollView and list starts at its `contentOffset`/`initialScrollIndex`, the
same as on a cold start. The old screen stays up until that remount replaces
it. The development hot reload and the error overlay's Reload still patch the
mounted views in place (Fast Refresh).

## Not declared (the Activity is still recreated)

- `fontWeightAdjustment` (Android 12 "Bold text"), `grammaticalGender`,
  `colorMode`, `touchscreen`: not applied in place yet. The text measurer and
  the views would disagree on bold text until a remount; they keep the
  platform behaviour.
- Asset path changes (`assetsPaths`: a runtime resource overlay, an installed
  split, a WebView update). Before Android 16 (API 36) no `configChanges` value
  covers them, so Android always recreates the Activity. From API 36,
  `assetsPaths` can be declared; PamActivity does not declare it, so it is
  still recreated on these changes.

`PamWebActivity` (the WebView fallback) keeps its own, shorter list.

## Plugins: when to implement `SurfaceRetirableModule`

Recreations are now rare but not impossible (the cases above, plus the system
reclaiming a stopped Activity). A plugin module must implement
`SurfaceRetirableModule` when it owns state that belongs to the **runtime**,
not to the Activity:

- open network connections (WebSockets, realtime channels, calls, streams),
- event waiters PHP subscribed to (`onX` listeners that a later event
  completes),
- in-flight work whose result PHP is still awaiting.

`retireSurface()` releases only what is tied to the old Activity (an
`Activity` reference, a view, a window callback, a permission launcher) and
keeps the rest; the new registry's instance can pick the runtime state up from
a process-wide owner (a singleton or `Application` scoped object). `close()`
remains the final shutdown (process end, reload).

A module that holds nothing beyond a single call can stay a plain
`AutoCloseable` (or not be closeable at all).
