# Responsive layout: any screen size, any text size

How PAM Native sizes UI for small phones, large phones, tablets, split
screen and accessibility text sizes, and how that maps to React Native and
Flutter. Rule of thumb: **lay out relative to the window, the safe area and
the parent; never with a value measured on one device.**

## What the references do

### React Native
- `useWindowDimensions()` / `Dimensions.get('window' | 'screen')`: `width`,
  `height`, `scale`, `fontScale`, re-rendered on rotation, fold and split
  screen. `window` is the app's area; `screen` the whole display (rarely
  what layout needs).
- `PixelRatio.get()`, `getFontScale()`, `roundToNearestPixel()`; layout in
  dp/pt, snapped to physical pixels.
- `react-native-safe-area-context`: `SafeAreaProvider`, `useSafeAreaInsets()`,
  `SafeAreaView edges`.
- Text grows with the system font size by default (`allowFontScaling`
  true); `maxFontSizeMultiplier` caps one text; apps cap compact chrome
  (badges, tab labels) and let body text grow.
- Layout primitives: flex, `%`, `aspectRatio`, min/max sizes.
- Weak spot: every `useWindowDimensions()` reader re-renders on any change
  of the window object.

### Flutter
- `MediaQuery`: `size`, `padding` (safe area minus what the keyboard
  covers), `viewPadding` (raw system bars), `viewInsets` (keyboard),
  `textScaler`, `devicePixelRatio`.
- `MediaQuery.sizeOf(context)`, `paddingOf`, `textScalerOf`...: a widget
  rebuilds only when the aspect it read changes (`MediaQuery.of` rebuilds on
  any change).
- `LayoutBuilder` / `BoxConstraints`: size from the parent's constraints, not
  the window (the right input for reusable components).
- `SafeArea`, `Flexible`/`Expanded`, `AspectRatio`, `FractionallySizedBox`,
  `FittedBox` (scale content down to fit).
- `TextScaler.clamp(minScaleFactor, maxScaleFactor)` and
  `MediaQuery.withClampedTextScaling` bound text growth per subtree.
- Material window size classes: width compact < 600, medium 600–839,
  expanded >= 840 (large 1200, extra-large 1600); height compact < 480,
  medium 480–899, expanded >= 900.

### Copy
- Window metrics as reactive values with **per-property** rebuilds (Flutter).
- Safe-area insets as values and as CSS `env(safe-area-inset-*)`.
- Font scaling on by default, capped per text (`maxFontSizeMultiplier`) and
  per role (`TextScalePolicy`), plus a clamp for sizes derived from text.
- Material breakpoints as the only named breakpoints.
- Relative layout first: flex, `%`, `aspect-ratio`, `vw`/`vh`, `clamp()`.

### Avoid
- Whole-object window reads in hot components (re-render on keyboard
  resize, inset or font-scale changes).
- `screen` dimensions for layout; the window is what the app owns.
- Device-measured constants (`height: 412px` for a stage that "fits" one
  phone). Derive from the window or the parent and clamp.
- Disabling font scaling to keep a layout from breaking: give the row room
  (min height, wrap, `numberOfLines` + ellipsis) and cap with a multiplier.
- Fixed-height rows with unbounded text.

## PAM Native API

Core (always available):

| Need | API | Reference |
| --- | --- | --- |
| Window size | `useWindowDimensions()->width/height/scale/fontScale/landscape` (`$window.width` in templates when registered as a global) | RN `useWindowDimensions`, Flutter `MediaQuery.sizeOf` |
| Width/height class | `->deviceClass` (compact/medium/expanded), `->heightClass`, `AdaptiveLayout::classify()/classifyHeight()/select()` | Material window size classes |
| Safe area | `useSafeAreaInsets()->top/right/bottom/left`, CSS `env(safe-area-inset-bottom, 0px)`, `safeAreaBottom` style | `react-native-safe-area-context`, Flutter `SafeArea` |
| Keyboard | `useKeyboard()->visible/height` | Flutter `viewInsets` |
| Font scale | `useFontScale()->value/effective/display/for($size)`; `->clamp($min, $max)`; `->scaled($size, $max)` | RN `PixelRatio.getFontScale`, Flutter `TextScaler.clamp` |
| Per text | `allowFontScaling` (default true), `maxFontSizeMultiplier`, `numberOfLines` + `ellipsizeMode`, `adjustsFontSizeToFit` | RN `Text` |
| App-wide caps | `TextScalePolicy::set(maximum:, display:, displayFontSize:)` | theme-level caps |
| Pixels | `PixelRatio::get()/getFontScale()/roundToNearestPixel()/hairlineWidth()` | RN `PixelRatio` |
| Parent size | `onLayout(fn (LayoutEvent $e) => ...)` | RN `onLayout`; Flutter `LayoutBuilder` (see below) |
| PHP clamp | `AdaptiveLayout::clamp($extent, $fraction, $min, $max)` | CSS `clamp()` |

CSS (compiled to bytecode, re-evaluated natively on resize, no PHP render):
`%`, `vw`, `vh`, `vmin`, `vmax`, `dvh`/`svh`/`lvh`, `env(safe-area-inset-*)`,
`calc()`, `min()`, `max()`, `clamp()`, `aspect-ratio`, `@media (width >= 600px)`
and height/orientation queries. Prefer CSS for geometry: a resize never
re-renders PHP.

### Display cutout

`useSafeAreaInsets()->cutoutTop/cutoutRight/cutoutBottom/cutoutLeft` is the
display cutout alone (notch, punch hole, Dynamic Island), without the status
bar, navigation bar or home indicator. Immersive screens (game, video, camera:
`StatusBar` hidden and `navigationBarHidden`) pad with these instead of the
full safe area so content uses the whole screen but never sits under the
camera. Android reads `WindowInsets.displayCutout` (zero when the window is
not laid out into the cutout); iOS has no cutout API and reports the top safe
area on phones with a sensor housing (above the classic 20 pt bar) and the
side insets in landscape. `toArray()` keeps returning the four safe-area edges.

### Rebuild granularity
Every property of `useWindowDimensions()`, `useSafeAreaInsets()` and
`useFontScale()` is its own signal (`SharedSource::field()`): a component
reading `$window->width` is not re-rendered when the keyboard resizes the
window height, the insets change or the font scale changes. Read
`->metrics` only when you really need every field.

### Parent constraints (LayoutBuilder)
Layout runs in the native engine after PHP renders, so constraints are not
known while a template is built. The PAM equivalent is the RN one: lay out
with flex/percent/`aspect-ratio` first; when a value truly depends on the
parent size, store `onLayout` in state and render again (one extra frame,
only when the size changes). A synchronous `LayoutBuilder` would need the
engine to call back into PHP mid-layout and is intentionally not offered.

### Platform guards
- Android `minSdk` 26 (Android 8.0) by default and 24 (Android 7.0) at the
  lowest ([Android 7.x](android-min-sdk.md)). Every API newer than 24 sits
  behind a `Build.VERSION.SDK_INT` check with a fallback; `lintDebug` (NewApi
  as an error) runs in CI against minSdk 24.
- iOS deployment target from `pam-native.json` (`__PAM_IOS_MINIMUM__`);
  newer APIs behind `if #available` with a fallback.

## Large screens, foldables and Google Play

From April 2027, Google Play stops publishing and updating apps that miss
Tier 3 of the [adaptive app quality guidelines](https://developer.android.com/docs/quality-guidelines/adaptive-app-quality/tier-3)
on foldables ([announcement](https://developer.android.com/blog/posts/google-play-adaptive-quality-standards)).
Most of Tier 3 is the host's job. Where PAM Native's Android host stands:

- **Full screen.** `PamActivity` handles rotation, resizing, folding and
  density changes in place (see
  [android-activity-lifecycle.md](android-activity-lifecycle.md)), so it is
  never relaunched for them, and its window is as large as the display
  allows: no letterbox, no size compatibility mode.
- **Kept state.** A rotation or a resize lays the same views out again, so
  scroll positions, typed text and playing media stay as they are. A
  density, font scale or locale change rebuilds the views;
  [android-activity-lifecycle.md](android-activity-lifecycle.md) lists the
  state that the rebuild keeps.
- **Multi-window and multi-resume.** In split screen the Activity fills its
  part of the display. From Android 10 it stays resumed while the other app
  has the focus, so PHP and video keep running; before Android 10 the
  system pauses the app without the focus.
- **Keyboards.** Plugging or unplugging a keyboard is a declared
  configuration change, not a relaunch.

The instrumented contracts behind these points
(`PamActivityConfigurationChangeInstrumentedTest`,
`PamConfigurationRemountStateInstrumentedTest`) run on phone, foldable and
tablet emulators in CI.

What stays with the app:

- **Layouts for every width.** Android 16 ignores
  `android.orientations` on screens at least 600 dp wide (`targetSdk` 36),
  so a portrait-only app also runs in landscape on tablets and unfolded
  foldables. Use the window size classes above rather than the device type.
  iPadOS 26 does the same for an app with fewer than four `ios.orientations`:
  `UIRequiresFullScreen`, which used to keep such an app full screen, is
  deprecated, so `ios:prepare` also writes
  `UIRequiresFullScreenIgnoredStartingWithVersion` (26). On iPadOS 26 and
  later the app resizes in a window like any other and keeps its orientation
  only while it fills the screen; earlier versions keep the full-screen mode.
- **Plugins with a camera or other native views** follow their own
  documentation for rotation.
- **Test on a foldable and a tablet emulator** (Android Studio's "Foldable"
  and "Pixel Tablet" profiles, API 31 or later): rotate, fold and unfold,
  enter split screen, and check that every screen keeps its scroll position,
  typed text and playback.

## Checklist for screens
1. No fixed width >= 200 or height >= 120 on layout containers; use flex,
   `%`, `aspect-ratio`, window fractions with `clamp()`.
2. Fixed-height rows hold text with `numberOfLines` and ellipsis, or grow
   with `useFontScale()->scaled()`.
3. Sheets and stages bound by the window height minus insets and keyboard.
4. Test at 360x640 dp, at >= 450 dp width and at font scale 1.3.
