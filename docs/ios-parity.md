# iOS rendering parity (1.9.0)

PAM Native 1.2.0–1.7.0 shipped rendering, layout, typography, CSS and runtime
features on Android first. 1.9.0 brings the iOS host and renderer to the same
contract (iOS gestures, animations and native modules shipped in 1.8.0).

> **Status: written and reviewed on Linux without Xcode — uncompiled.** Every
> item below needs a build and the XCTest suite on a Mac (see *Validation*).

| Release | Feature | iOS | Notes |
| --- | --- | --- | --- |
| 1.2.0 | Per-side border colors | ✅ | Drawn above the children with CSS miter joins; uniform borders keep `CALayer.border`. |
| 1.2.0 | `text-shadow` | ✅ | Core Graphics shadow while drawing the glyphs. |
| 1.2.0 | `font-variant-numeric` / `font-feature-settings` | ✅ | OpenType feature settings on the CoreText font. |
| 1.2.0 | `text-align: justify` | ✅ | `CTLineCreateJustifiedLine`, last line of each paragraph natural. |
| 1.2.0 | `transform-origin`, `%` translate | ✅ | One composed transform (translate, rotate, scale around the origin); size-dependent parts update on layout. |
| 1.2.0 | Per-corner radii | ✅ | `cornerRadius` + `maskedCorners` when possible, a path mask otherwise. |
| 1.2.1/1.2.2 | Stale coalesced events | ✅ | Events of nodes removed before the frame are dropped. |
| 1.2.2/1.5.1 | Virtual list view pooling | ✅ | Scrolled-out cell views (view/row/column/text/image/pressable/spacer) are pooled by kind + authored property set and fully re-applied; images, text, pressed state and UIActions are cleared. |
| 1.5.1 | Image cache identity cost | ✅ | Identities hashed once per source; hex without `String(format:)`. |
| 1.3.0 | Linear/radial/repeating gradients | ✅ | Core Graphics, premultiplied stops, clipped to the radius. |
| 1.3.0 | `border-image` gradient ring | ✅ | |
| 1.3.0 | Multiple / inset / spread `box-shadow` | ✅ | `shadowPath` layers (cached by Core Animation); outer shadows of clipping views move to a sibling layer. |
| 1.3.0 | `filter` | ⚠️ images | Images: blur (σ, opaque edges) + color matrix via Core Image. Other views: debug diagnostic (no public API). |
| 1.3.0 | `backdrop-filter` | ⚠️ blur | `UIVisualEffectView` scrubbed to the radius; color functions log a diagnostic. |
| 1.3.0 | `<Shimmer>` | ✅ | `CAGradientLayer` sweep below the children. |
| 1.3.0 | `<Image blurRadius>` | ✅ | |
| 1.3.0 | Modal/BottomSheet `backdropColor` | ✅ | Also `animationType`, `transparent`, swipe dismissal. |
| 1.4.0 | Exact text measurement | ✅ | CoreText measurer installed in the engine before the first frame. |
| 1.4.0 | Line height + `fontScale` (1.6.1) | ✅ | Line height scales with `fontScale`. |
| 1.4.0 | Nested spans + per-span press | ✅ | One paragraph; `SpanPress` with the slot. |
| 1.4.0 | `on:layout` | ✅ | Relative to the parent, coalesced per frame. |
| 1.4.0 | Engine safe areas (+1.6.1 race fix) | ✅ | Boot insets set before the worker starts; native SafeAreaView insets disabled once the engine owns them; `PAM_BOOT_METRICS` exported. |
| 1.4.0 | `appearance.splash` | ✅ | `UILaunchScreen` from `App/PamLaunch.xcassets` (PNG logo, light/dark background); the host keeps the logo until the first frame. WebP logos are Android-only. |
| 1.4.0 | Hairline / PixelRatio | ✅ | PHP side; iOS reports `density = UIScreen.scale`. |
| 1.5.0 | `on:textLayout`, marquee | ✅ | Reported from the CoreText layout that draws the text; `ellipsizeMode="marquee"` scrolls the drawn line. |
| 1.5.2 | Content-sized cells, scroll-to-end | ✅ | Frames come from the engine; scroll targets use the real viewport; a list resting at its end stays there. |
| 1.6.0 | `<Icon>` | ✅ | Packaged icon font through `asset://`. |
| 1.6.0 | Sticky headers | ✅ | ScrollView and VirtualizedList (the pinned cell stays mounted). |
| 1.6.0 | `fullSpan` | ✅ | Engine layout. |
| 1.6.0 | Pressed `translate` | ✅ | Points, composed with `pressScale`. |
| 1.6.0 | Media `loadStart`/`buffering`/`ready` | ✅ | `MediaReadyEvent` natural size + duration. |
| 1.6.0 | `Toast::message()` | ✅ | react-native-toast-message styled card. |
| 1.6.0 | `ScrollView keyboardInset` | ✅ | |
| 1.6.0 | `overflow: hidden` inside the radius | ✅ | Border ring stays above clipped content. |
| 1.6.0 | Bottom sheet slide + fade, `%` snap points minus top inset | ✅ | Also `animationType="slide-fade"` for modals. |
| 1.6.0 | Font family conventions | ✅ | `{Family}-{Weight}`, `_weight`, `_bold/_italic`, `{Family}` under `pam/assets/fonts` and `pam/fonts`. |
| 1.7.0 | Error overlay | ✅ | Toast + inspector, Dismiss/Copy/Reload, queue/counter, release fallback with retry, `devErrorOverlay` (`PamDevErrorOverlay` in Info.plist). |
| 1.14.1 | Interactive pinned sticky headers | ✅ (uncompiled) | ScrollView and VirtualizedList/VirtualGrid hosts hit-test the sticky children before the rows (`zPosition` only reorders drawing): presses reach the pinned header and never the row under it. `testPinnedVirtualListHeaderReceivesTouchesInsteadOfTheRowUnderIt`. |
| 1.14.2 | Moved views stay attached | ✅ (uncompiled) | `move()` keeps a view in its superview when its sibling position is unchanged, so a sheet moved by a closing overlay before it keeps its focused `autoFocus` field and keyboard. `testMoveThatKeepsThePositionLeavesTheFocusedInputInPlace`. |
| 1.15.0 | Splash held until the first PHP frame | ✅ (uncompiled) | The launch-screen cover is always installed (logo optional), hidden on the first committed frame, a fatal error or after 4 s; the first batch of a host mounts on arrival instead of the next display-link tick; PHP boots with the window safe area when the root view has not been laid out yet. |
| 1.16.0 | Share Extension activation rule from `plugins.shareExtension` | ✅ (uncompiled) | Prepare writes `NSExtensionActivationRule` from the accepted MIME types (dictionary for text/URL, images, movies and `*/*`; `SUBQUERY` predicate for specific file types). Validate on a Mac that the extension is offered only for the configured types. |
| 1.28.0 | `KeyboardAvoidingView` inside modals | ✅ (uncompiled) | `PamModalHost` publishes the keyboard overlap in its own coordinate space (sheets: 0, they ride on the keyboard); the renderer re-expresses it from the root view bottom and the runtime feeds `pam_native_runtime_set_surface_keyboard_inset`, animating the new frames with the keyboard's duration and curve. Engine lays out `resize`/`padding`/`position`. `swift test --filter PamModalKeyboardAvoidingTests`; on a device, a full-screen modal with `behavior="padding"` keeps its bottom bar above the keyboard. |
| 1.17.0 | ext-mbstring polyfill + extension audit | ✅ (PHP only) | The iOS runtime is built with the same `--disable-all` extension set as Android (no mbstring, no intl), so the SDK's PHP `mb_*` polyfill applies unchanged; no Swift change. |
| 1.18.0 | Single-file prebuilt component cache | ✅ (uncompiled) | `PamBundle/pam-prebuilt/components/components.pack` replaces four files per component. The app bundle is read-only, so a component's class/template files are written on first use under `Documents/pam/state/prebuilt-components/<pack id>/` (other packs' directories are dropped). No Swift change: iOS runs `PamBundle/` in place, there is no bundle install to speed up. |
| 1.19.0 | Native crypto for `Pam\Native\Crypto` | ✅ (uncompiled) | `PamCrypto.swift` installs the `pam_native_crypto()` provider (CryptoKit `AES.GCM`, `Curve25519.Signing` after libsodium's S/small-order/canonical checks) from `PamRuntime`; `PamCryptoTests` replays `packages/native/tests/Fixtures/crypto-vectors.json`. |
| 1.19.1 | Inline `data:image/*` images and `<Image tintColor>` | ✅ (uncompiled) | Data URIs decode synchronously into their own `NSCache` (`PamInlineImages`) instead of staying empty; `tintColor` renders the bitmap as an `.alwaysTemplate` image in that color (Android `imageTintList`). `PamInlineImageTests`. |
| 1.20.0 | Per-surface safe areas | ✅ (uncompiled) | The iOS bridge sets the engine surface policy `0` (in-window): a `SafeAreaView` inside a full-screen/dialog `Modal` gets every window inset, inside a `BottomSheet` or a page/form-sheet route (`modal`, `formSheet`) no top inset. `PamSurfaceSafeAreaTests` pins each rule to UIKit's own `safeAreaInsets` for the same surface. |
| 1.29.0 | `appearance.firstFrame: "window"` | ✅ | The host skips the launch cover held until PHP's first frame (`PamFirstFrameWaitsForPHP` = NO in Info.plist); the window shows `PamAppearance.backgroundColor` at once. |
| 1.29.0 | Drag config parsing per list row | ✅ | `PamDragConfig.cached` memoizes `parse` by source (bounded `PamParseCache`). |
| 1.29.0 | Prepend/append prefetch ramp, spinner style, opcache stats, queued module calls | n/a | Android-only causes (RecyclerView extra layout space, ProgressBar theme AVD, the Android opcache file cache, module registry built on the UI thread). |
| 1.29.0 | Boot from the bundle's component pack listing | ✅ | PHP SDK change, shared by both hosts. |
| 1.29.1 | In-cell moves keep their views | ✅ | iOS `move` already re-attaches the existing views of a list cell. |
| 1.29.2 | A Modal's `StatusBar` reaches its window | n/a | Android-only cause (the Dialog window is created after the StatusBar commits and `enableEdgeToEdge` resets its icons); the iOS `StatusBar` node does not drive the status bar yet. |
| 1.30.0 | `aspect-ratio` with min/max (Yoga rules) | ✅ | C layout engine, shared by both hosts. |
| 1.30.0 | A Modal's navigation bar follows the app theme | n/a | Android-only (Dialog window navigation bar); iOS has no navigation bar. |
| 1.30.0 | `StatusBar` on iOS | ✅ (uncompiled) | `PamStatusBarCoordinator` resolves the active `StatusBar` nodes (visible route, open or opening modals) in mount order; `PamHostViewController`, `PamNativeViewController` and presented route controllers report `preferredStatusBarStyle`/`prefersStatusBarHidden`/`preferredStatusBarUpdateAnimation` and every change calls `setNeedsStatusBarAppearanceUpdate()` (animated with `animated`). `UIViewControllerBasedStatusBarAppearance` NO falls back to the application status bar like RN. `PamStatusBarTests`. |
| 1.30.1 | Heavy batches committed after the frame | ✅ (uncompiled) | `PamRuntime.deferHeavyCommitPastFrame`: a batch of 32+ mutations runs in a one-shot `beforeWaiting` run loop observer ordered after Core Animation's commit (2_000_001) instead of inside the display link tick. Android also defers any batch while a list scrolls and lays the dirtied lists out between frames (RecyclerView passes). |
| 1.30.1 | Runtime statistics read lazily | ✅ (uncompiled) | `RuntimeFrameMetrics.stats` is read from the engine on first access (`PamLazyRuntimeStats`); the public memberwise-style initializer is kept. |
| 1.30.1 | Spinner without ProgressBar, pooled TextView size reset | n/a | Android-only causes (the ProgressBar constructor's AnimatedVectorDrawable, a pooled TextView's stale width laying text out twice). |
| 1.32.1 | Modal backdrop hit test across flattened siblings | n/a | Android-only cause (`PamModalContent` observed only the first child's bounds). |
| 1.31.0 | App text scale | ✅ (uncompiled) | `PamTextScale` (UserDefaults) multiplies the Dynamic Type scale given to the engine in `PamNativeViewController.start/updateViewport`; `accessibility` module `textScale`/`setTextScale`. Values apply on the next launch, like Android. |
| 1.31.0 | Biometrics and secure storage | ✅ (uncompiled) | `BiometricsModule` (LocalAuthentication, `deviceOwnerAuthenticationWithBiometrics`; apps declare `NSFaceIDUsageDescription`) and `SecureStorageModule` (Keychain, `WhenUnlockedThisDeviceOnly`, SHA-256 account names) in `Modules/SecurityModules.swift`. |
| 1.31.0 | Named secure-screen claims | n/a | PHP only (`Screen::claim/release`); the native `window.secure` call is unchanged. |
| next | Safe area by default, dynamic sheet sizing, safe-area inspector | ✅ (uncompiled) | Engine-side padding and lint are shared. `PamModalHost.setBottomSheetSnapPoints([])`/`setDynamicSheetContentHeight` size the sheet from the engine frame of its content (`sheetHeight`); `PamSafeAreaInspector` (debug) scans the window after each commit against `safeAreaInsets` and logs `PamSafeArea:` lines, `PAM_SAFE_AREA_OVERLAY=1` paints the insets. |
| next | UI polish: styled `Toast::message()` (border, radius, strip, elevation, paddings, `titleLines`, `fitContent`, glyph or `asset://` PNG icon, offsets from the safe area, bottom toast above the keyboard) | ✅ (uncompiled) | `PamToastSpec` decodes the new keys; `PamToastPresenter.cardView/iconView`; XCTest `testToastMessageDecodesCardStyleAndIcon`. |
| next | UI polish: `asset://` icons ≤16 KiB decode in the frame | ✅ | Already on iOS (`PamInlineImages.smallAsset`); Android now matches it. |
| next | UI polish: paused `MediaPlayer` draws the frame at `currentTime` | ✅ | Already on iOS (seek on `readyToPlay` when it will not play); Android MediaPlayer path now seeks too. |
| next | UI polish: Modal remounted with the same key reports `on:layout` again | ✅ | Already on iOS (`layoutEvents.forget` on remove); Android now clears its layout-event caches. |
| next | UI polish: list `followEndOnResize` (extension PropKey 1001) | n/a | iOS lists never follow the end on resize; `PamConstants.listFollowEndOnResize` only names the key. |
| next | UI polish: gray focus veil after the keyboard closes | n/a | Android-only (`defaultFocusHighlightEnabled`); UIKit draws no focus highlight on touch. |
| next | Reader's place across re-measures and remounts | ✅ (uncompiled) | A Dynamic Type change (`refreshTextScale`) and a remount on a new renderer (`attach` over a live host, `resynchronize`) keep every ScrollView and virtual list (inverted included) on the row under its leading screen edge, by node id and with the row's new extent (`PamScrollRemountAnchor`, Android `docs/android-activity-lifecycle.md`); a container at either end stays there; a paging ScrollView rests on its page. A host attached after `detach()` and `App::reload()` keep nothing: `App::reload()` mounts its new request's tree on a fresh renderer (`pam_native_runtime_reload_fresh_prepared`), like a cold start. `PamScrollRemountAnchorTests`. |
| 1.43.0 | Zoomed child keeps its tap target (Android `hasIndependentTouchTargetAt`) | n/a | Android-only cause; UIKit hit testing already applies the full transform. |
| 1.43.0 | Bounded photo zoom (`gestureNativeBounds`, `gestureNativeContentAspect`) | ✅ (uncompiled) | `PamNativeGestureTransform.bounded/settled`: pan and pinch clamp the translation to the contained content scaled around the layer's anchor point; the last bounded gesture on the surface (`boundedGestures`) springs to rest and reports it. XCTest `testBoundedPhotoTransformKeepsTheContainedContentCoveringTheViewport`. |
| 1.32.0 | Focal pinch zoom (`gestureNativeFocalZoom`) | ✅ (uncompiled) | `PamNativeGestureTransform.apply(focal:pivot:)`: the pinch keeps the content point under `location(in:)` fixed around the child's untranslated `center`; an adjacent pan rebases while the surface is in `focalZoomTargets`. XCTest `testFocalPinchKeepsTheContentPointUnderTheFingersAndPanResumesFromIt`. |
| 1.32.0 | System photo picker for images/videos | ✅ (uncompiled) | `FilesModule` presents `PHPickerViewController` (filter images/videos/both, selection limit) and copies each `loadFileRepresentation` file before importing it; other types keep `UIDocumentPickerViewController`. |
| 1.33.0 | `Share::files()` text | ✅ (uncompiled) | `FilesModule.shareFiles` appends the text to the `UIActivityViewController` items. |
| 1.33.0 | `BottomSheetKeyboardBehavior::Contain` | ✅ (uncompiled) | `PamModalHost.setBottomSheetKeyboardBehavior(4)`: no sheet lift, the keyboard overlap is published as the surface keyboard inset. |
| 1.33.0 | `Location.watch` / `clearWatch` | ✅ (uncompiled) | `LocationModule` creates one `CLLocationManager` per subscription (`LocationWatch`, `distanceFilter`, `desiredAccuracy`), buffers fixes in `WatchChannel` and stops on `stop`/module close. Android registers a `LocationListener` per watch with `minTime`/`minDistance`. |
| 1.33.1 | Header-less `Files::download*` | ✅ (PHP only) | PHP sends `{}` for no headers; `FilesModule.downloadHeaders` decodes `[String: String]` and rejected `[]`. |
| 1.34.0 | Absolute insets from the padding box | ✅ | C layout engine, shared by both hosts. |
| 1.34.0 | Wrapping text measures the available width | n/a | Android-only (RN 0.85 `TextLayoutManager`); iOS keeps RN iOS `usedRect` (widest line). |
| 1.34.0 | `opacity` without offscreen compositing, `needsOffscreenAlphaCompositing` (527) | n/a | Android-only (RN `ReactViewGroup.hasOverlappingRendering`); iOS keeps group opacity like RN iOS. `PamConstants.needsOffscreenAlphaCompositing` exists for protocol parity. |
| 1.34.0 | AppCompat `Switch` geometry | n/a | Android-only; iOS uses `UISwitch` like RN iOS. |
| 1.34.0 | Edge-to-edge `BottomSheet` window | ✅ | iOS sheets already lie in the host window (`InWindow`), with the detent over `bounds.height - safeAreaInsets.top`. |
| 1.34.0 | Removed transform/opacity runs the transition | ✅ (uncompiled) | `resetProperty` calls `motion.animateTransition` to the default (translate 0, scale 1, rotate 0, opacity 1) before `applyTransform`; a removed `opacity` now resets `alpha` to 1. |
| 1.34.0 | `preloadSeconds` forward buffer | ✅ (uncompiled) | `PamMediaView.setForwardBufferSeconds` sets `preferredForwardBufferDuration` on the current and every new `AVPlayerItem`. Android uses Media3 ExoPlayer only for those players, from `pushinbr/pam-native-video` (since 1.58.0). |
| 1.34.0 | PHP lifetimes serialized, `PamRuntime` init order, `Trace.isEnabled` | n/a | Android-only causes (JNI bridge worker threads, Kotlin initialisation order, API 29 call). |
| 1.35.0 | `Location.lastKnown`, `servicesEnabled`, `requestServices`, `openSettings`, coded failures | ✅ (uncompiled) | `LocationModule`: `lastKnown` = `CLLocationManager.location`; `servicesEnabled` = `CLLocationManager.locationServicesEnabled()` (read off the main thread); `requestServices` resolves 1 (on) or 3 (off: no system dialog exists for apps); `openSettings` opens `UIApplication.openSettingsURLString`. Failures are `"<code>: <detail>"` (`LocationFailure`: permission, disabled, unavailable, timeout); with Location Services off iOS reports `.denied`, so the switch is checked before the permission. Android uses the Play Services fused provider and its settings dialog. XCTest `LocationModuleTests`. |
| 1.35.0 | A hidden Modal never takes touches after the activity returns | n/a | Android-only cause (a hidden, still-mounted Dialog window re-shown as an input target after the activity is stopped and restarted). The iOS `PamModalHost` is a view in the host window and a closed one is `isHidden = true`, which UIKit already excludes from hit testing. |
| 1.41.0 | `Contacts::openNewContactForm()` | ✅ (uncompiled) | `ContactsModule.openNewContactForm` presents `CNContactViewController(forNewContact:)` in a `UINavigationController` (`isModalInPresentation`, so only Cancel/Done answer) from the top presenter; `PamNewContactForm` answers `created = contact != nil` once and fails on module close. Android uses `ACTION_INSERT` through `PamActivity.launchForResult`. |
| 1.41.0 | `Share::text()` `$opened`/`$failure` | ✅ (uncompiled) | `SystemModule.share` completes after `present` (popover anchored for iPad) and fails without a presenter; it used to answer success before presenting. |
| 1.41.0 | `Alert::choose()` | ✅ (uncompiled) | `PamAlertButtons.decode` + `UIAlertController` actions with `.default`/`.cancel`/`.destructive`; the pressed index answers once; open choices are dismissed with -1 on close. XCTest `PamAlertButtonsTests`. |
| 1.41.0 | `Permissions::shouldShowRationale()` / `PermissionRationale` | ✅ | iOS has no rationale: `shouldShowRationale` always answers `false`, so `requestKind(rationale:)` requests directly. |
| 1.41.0 | `failure` callbacks on `Permissions::status/requestKind`, `Caches::usage/clear` | ✅ | PHP only. |
| — | `ScrollView` content size | ✅ (fix) | iOS never set `contentSize` for `<ScrollView>`; it now follows its children. |

| 1.44.0 | Prop parity audit (Input multiline/caret/placeholder/debounce, Text selectable/dataDetector, list `horizontal`/`inverted`/`initialScrollIndex`/`prefetch`, scroll `scrollEnabled`/indicators/`contentOffset`/`keyboardDismissMode`, `pointerEvents`, ActivityIndicator props, `Element::animate()`, `pressRetentionOffset`) | ✅ | Keys Android applied and iOS silently ignored; XCTest `PamListScrollPropParityTests`, `PamInputParityTests`, `PamTouchParityTests`. Toggling `multiline` after creation keeps the first host; `inputFormat` masks are single-line only. |
| 1.44.0 | UIScene URL delivery + `PamNativeUITests` driver | ✅ | `PamSceneDelegate` forwards URLs/activities and starts PHP after the scene connects; `xcodebuild test -scheme PamNativeUITests` drives the installed app headlessly. |

## Validation on a Mac

Run `swift test` (or the `PamNativeTests` scheme on an iOS simulator) for
`ios/Package.swift`, then a generated app (`pam run ios`). New XCTest files
mirror the Android instrumented tests: `PamCssPaintTests`,
`PamCssEffectsTests`, `PamTextParityTests`, `PamLayoutParityTests`,
`PamComponentParityTests`, `PamErrorOverlayTests`, `PamStatusBarTests`.

Visual checks that tests cannot fully cover:

- Scroll content min/max (1.37.1): engine-only (C engine); in Zé Chat Editar
  perfil scrolled to the end the "Senha" row must sit 68 pt above the home
  indicator, as in RN.
- ScrollView bottom padding (1.36.0): no Swift change (iOS already sizes the
  content from the engine frames); in Zé Chat, Editar perfil and Configurações
  scrolled to the end must show the bottom padding above the home indicator.
  A collaboration invite rule with `requires('collaboration_invite_id')` must
  not match a push without that field.
- Notification actions (1.36.0): `swift build` and `swift test`
  (`testReplyFailuresResolveStatusesServerMessagesAndOffline`,
  `testRuleCategoriesAndMostSpecificMatch`). Then in Zé Chat, with the app
  killed: a message push with category `ZE_MESSAGE_REPLY` shows "Responder"
  and "Marcar como lida"; `ZE_MESSAGE` only "Marcar como lida". A reply goes
  to `POST /chats/{chat}/notification-replies` with the push account's
  Keychain credential and a numeric `client_message_id`; on success the
  thread's notifications leave the tray. In Airplane mode the reply stays as
  "Não enviada" with "Sem conexão. Toque em Tentar de novo." and "Tentar de
  novo" re-sends the same `client_message_id` (one message on the server);
  removing the account's credential shows "Sua sessão expirou. Abra o Zé para
  enviar." without retry; tapping the failed notification opens the chat
  with the text in the composer (`reply_draft`). A collaboration invite
  (`POST_COLLABORATION_INVITE`) answers "Aceitar"/"Recusar" in the
  background and leaves the tray. Text: a wrapped note inside a column with
  `align-items: center` keeps its lines left-aligned inside the centered box
  (Perfil → Compartilhar perfil note matches RN).
- `text-shadow` direction (positive `y` must go down) and blur strength.
- Text measured vs. drawn (no clipped descenders, same line breaks) with
  `lineHeight`, emoji, `fontScale` at the largest accessibility size.
- Backdrop blur strength vs. Android, and that it survives app
  background/foreground.
- Sticky headers in a chat list, and a pinned VirtualizedList header with a
  pressable tab rail: taps on the pinned tabs press them (pressed state
  visible, VoiceOver reaches them), never the row underneath; shadows of
  `overflow: hidden` cards while
  pressed (sibling shadow follows the press scale only at rest).
- Splash: logo size/position matches between the launch screen and the
  first-frame overlay, in light and dark.
- First launch after deleting and reinstalling the app (1.18.0): every
  screen renders; `Documents/pam/state/prebuilt-components/` holds one
  directory with `<key>.class.php`/`<key>.template.php` files only for the
  components shown; a second launch writes nothing there; after installing a
  build with changed components the old directory is gone.
- Cold start (1.15.0): no frame between the launch screen and the first PHP
  frame, with and without `appearance.splash.logo`; the first frame already
  has the notch/home-indicator safe area (no inset jump right after launch);
  a re-attached `PamNativeViewController` mounts its tree without waiting a
  display-link tick; a missing entry still shows its alert (splash removed).
- mbstring (1.17.0): confirm the iOS runtime still has no ext-mbstring
  (`runtime-builder/ios/build.sh` keeps `--disable-all` without
  `--enable-mbstring`) and that a screen calling `mb_strlen()`/`mb_substr()`/
  `mb_strtoupper()` on accented text and emoji renders the same values as on
  Android; `pam-native build ios` prints no extension-audit warning for the
  app.
- Crypto (1.19.0): `swift test --filter PamCryptoTests` must pass, in
  particular the two mixed-order Ed25519 vectors (they fail if CryptoKit's
  verification were cofactored) and the small-order ones; then a signed OTA
  manifest must be approved on a device and an `EncryptedJournal` sealed on
  iOS must open on Android and on desktop PHP.
- `StatusBar` (1.30.0): `swift test --filter PamStatusBarTests`; then in a
  generated app (Info.plist has `UIViewControllerBasedStatusBarAppearance`
  YES) a screen with `barStyle="dark-content"` shows dark icons in light mode,
  a full-screen `Modal` with `barStyle="light-content"` switches them to
  light while it opens and back as it closes, `hidden="true"` hides the bar
  (fading with `animated="true"`), a pushed route's bar replaces the one
  below it and the previous one returns on pop (also after an interactive
  back swipe), and a route presented as a full-screen modal keeps the bar it
  declares. With the key set to NO the same screens must drive the bar
  through the application API (no console warning about the key).
- App text scale, biometrics and secure storage (1.31.0): `swift build` and
  the module tests must pass; then `Accessibility::setTextScale(1.3, 1.6)` and a
  relaunch must enlarge every text (and its measured layout) by 1.3, Face ID /
  Touch ID must prompt from `Biometrics::authenticate()` (cancel answers
  `Cancelled`), and a `SecureStorage` value must survive a relaunch and be
  absent from UserDefaults.
- Focal pinch zoom (1.32.0): `swift test --filter PamNativeGestureTransformTests`;
  then in Ze Chat, Editar perfil → foto: pinching on a corner of the photo
  must zoom around the fingers (not the center), moving two fingers must
  carry the photo, and releasing out of bounds must glide back inside.
- Photo picker (1.32.0): Criar → post opens PHPicker with photos and videos
  (multi-select up to 20), loop opens it with videos only, cancelling returns
  an empty selection, and the picked files import with their real names.
- Share with text and contained sheets (1.33.0): `swift build` and tests must
  pass; `Share::files(['card.jpg'], 'image/jpeg', text: 'link')` must offer the
  image with the text (Messages/WhatsApp keep both); a `BottomSheet` with
  `keyboardBehavior="contain"` and a bottom composer inside a
  `KeyboardAvoidingView` must keep the sheet's top edge in place while the
  composer rises right above the keyboard.
- Contacts form, share, choice alerts (1.41.0): `swift build` and
  `swift test --filter PamAlertButtonsTests` must pass. Then in Zé Chat:
  "add contact" must open the iOS new-contact editor full height (no
  swipe-down dismiss); Done answers `created = true`, Cancel `false`, and a
  second call while it is open fails. `Share::text()` must fire `$opened` only
  after the sheet appears (iPad: centered popover, no crash). `Alert::choose()`
  with Cancel + Destructive must show the red destructive action and answer
  the pressed index; `Permissions::shouldShowRationale()` answers `false`.
- Location services and coded failures (1.35.0): `swift build` and `swift test`
  (`LocationModuleTests`) must pass. Then in Zé Chat: with Location Services
  off (Settings → Privacy → Location Services), "send my location" must report
  `LocationError::Disabled` (the app's "turn on location" copy, not the
  permission one) and `requestServices` must resolve `Unavailable`, so the app
  offers `openSettings`, which must open the app's Settings page; with the
  permission denied it must report `Permission`; after turning location back
  on, `servicesEnabled` must be true, `lastKnown` must return the last fix
  without starting GPS, and `current`/`watch` must keep working (no
  main-thread `locationServicesEnabled` warning in the Xcode console).
- Renderer parity (1.34.0): `swift build` and `swift test` must pass
  (`PamRenderer.resetProperty` gained `where motion.animateTransition` cases);
  then in Zé Chat: a view with `transition: transform` whose transform class
  is removed must slide back (not jump), and toggling the class twice within
  a frame must not move it; removing `opacity` must restore full opacity; a
  feed/reel video with `preloadSeconds="12"` must play and keep buffering
  ahead (Network Link Conditioner "3G": fewer stalls than without it); badges
  with `position: absolute; top: 0; right: 0` inside padded avatars must sit
  on the avatar's edge like the React Native build; OptionDialog/BottomSheet
  detents and backdrops must match the RN screenshots.
- ViewCapture and pan under transformed ancestors (1.37.0): `swift build` and
  `swift test` (`ViewCaptureModuleTests`, `PamNativeGestureTransformTests`)
  must pass; then in Zé Chat, "Compartilhar no story" of a feed post must open
  the composer on the blurred cover with the repost card (avatar, @author,
  media with play badge for a video, caption) and, from Lembranças, the
  "Lembrança" sticker above it; tapping the card cycles light/dark and
  with/without caption; dragging any story layer (text, card, sticker) must
  follow the finger exactly, also after resizing it with −/+ and on a
  rotated layer.
- HLS with forward buffer and Switch thumb (1.34.1): no Swift change (AVPlayer
  plays HLS natively and `PamVuetifySwitch` already draws a thumb shadow);
  `swift build` and `swift test` must pass, then in Zé Chat a feed/reel video
  whose source is an `.m3u8` with `preloadSeconds="12"` must play (and keep
  buffering ahead), and a `Switch` must show its thumb shadow in both
  positions and themes.
- Header-less downloads (1.33.1): in Zé Chat, Perfil → Compartilhar must offer the profile card image (downloaded from `/api/share-cards/users/...` without headers) with the link text; no "Download request headers are invalid or unsafe" failure.
- Location watch (1.33.0): `swift build`; in Zé Chat share a live
  location for 15 min, walk ~30 m with the app open and confirm the bubble
  moves (PATCH within 3 s), backgrounding stops the updates and `stop`
  releases the location indicator.
- Heavy commits after the frame (1.30.1): `swift build` and the runtime tests
  must pass; then in Ze Chat, scrolling a chat until older pages load and
  swiping Reels must show each new page on the frame after it is ready (no
  blank cell, no flash), typing in the composer must echo in the same frame
  as before, and the dev tools overlay must still show commit statistics.

## Covered routes, exact scroll requests and native media clock (1.41.0)

Swift sources and `PamCoveredRouteTests` are written but not compiled on Linux.

Mac validation:

- `swift build`, then `swift test --filter PamCoveredRouteTests` and
  `swift test --filter PamProtocolTests` (event kinds 78-79, properties
  530-536).
- Push a full-screen route over a screen with an autoplaying video: the
  covered `PamMediaView` drops its `AVPlayer` (Instruments → Allocations shows
  no `AVPlayer`/`FigPlayer` for it; Activity Monitor CPU falls back), and pop
  or the edge-swipe back resumes at the same position. Repeat with
  UINavigationController routes (window removal), hidden routes and an
  inactive `PamTabHost` scene. A `formSheet`/`containedModal` above it keeps
  the player. `keepAliveWhenCovered="true"` keeps the player (paused).
- `on:routeCovered`/`on:routeFocused` fire once per push/pop and tab switch,
  including in nested navigators, and once for a prewarmed route.
- Fling a long `VirtualizedList` and a `ScrollView`, then trigger a scroll
  request to the top while still decelerating: it must land at exactly 0 and
  stop. With `scrollAnimated="true"` it glides and lands at 0.
- `mediaClock`/`mediaProgress`: the label keeps its font/color while the time
  changes (attributes preserved), the bar fills from the leading edge (also in
  RTL), and nothing updates while paused or covered.
- `clock*`/`progress*`/`reveal*` (native time primitives): a call timer label
  ticks once per second with no PHP render and keeps its font; covering the
  route (push, tab switch) or backgrounding the app stops its timer/display
  link (Instruments → Time Profiler shows no `PamTimeBinding.tick`), and it
  shows the right time at once when seen again. A `progressStartedAt` bar
  fills from the leading edge (also RTL) and holds when `progressRunning`
  turns false; with Reduce Motion it steps once per second. A `revealCharMs`
  text types character by character without reflowing; VoiceOver reads the
  whole text and the current clock value.
- `#[PureHandler]` is PHP-only: no Swift change.

## Keyboard visibility events (1.38.0)

`Keyboard::isVisible()`, `onVisibilityChange()` and `offVisibilityChange()` use
binary native visibility, independently of input focus. Android Back can hide
an IME while the field remains focused. An interactive sheet may have zero
avoidance inset while the keyboard is visible; both hosts report visibility
separately from that geometry. Insets animate natively without PHP callbacks
per frame. Pause/detach clears the state; unsubscribing releases the consumer.

Mac validation (not compiled on Linux):

- Build the SDK and run `swift test --filter PamKeyboardVisibilityTests`.
- On a device, observe a normal input, fullscreen Modal and interactive sheet:
  one true event on show and one false on hide, with no events per frame.
- Hide without blur, switch focused fields and change keyboard height; no
  duplicate events. Check hardware keyboard and floating keyboard.
- Background while visible, foreground, dismiss a modal and detach/reattach
  the host. State must clear/reconcile and covered consumers must unsubscribe.
- Reload while visible: the new PHP runtime receives the host snapshot and
  no subscription from the old runtime survives.

- Resume while the keyboard remains onscreen, without blurring/refocusing: the
  active event must precede one true visibility snapshot. Repeat on iPad with
  docked and floating keyboards, then with a hardware keyboard and the home
  indicator visible (false). The snapshot uses `UIKeyboardLayoutGuide` with
  `followsUndockedKeyboard = true`; check the guide is laid out on attach and
  foreground. UIKit lifecycle callbacks and reducer access stay on the main
  thread; `dispatchLifecycle` redirects callers from other threads.

UIKit guide behavior: [Apple documentation](https://developer.apple.com/documentation/uikit/uikeyboardlayoutguide/followsundockedkeyboard).

## Media thumbnails, Files::exists, raw drag drivers and accessibilitySelected (1.42.0)

Mac validation (not compiled on Linux):

- `swift build` and `swift test --filter "MediaLibraryModuleTests|PamMotionTests|PamProtocolTests|CapabilityIntegrationTests"`.
- Photos grid: `Image` with `$asset->thumbnailUri` (a `phasset://` source)
  draws photos and video poster frames at the cell size.
- `MediaLibrary::thumbnail($id, 256, ...)` returns a `file://` JPEG in
  `Caches/pam-media-thumbnails` whose longer edge is at most 256 px, for a
  photo, a video and an iCloud-only asset; a second call is a cache hit (same
  URI, no PhotoKit request). Edit the photo: a new URI.
- With "Selected Photos" access, `refreshLimitedSelection` presents the
  limited picker; after Done it answers `limited: true` and `assets()` reflects
  the new selection. With full access it answers false without UI.
- `assets()`/`albums()` with permission denied call `failure` (no exception).
- `Files::exists` (file true, directory false, missing false) and
  `Files::stat` on a missing file call `missing` without throwing.
- `Drag::driveRaw('hero', 'scale', [0, 200], [1, 1.4])` on a drag bounded at
  0: the hero keeps scaling past 200 pt while the target stays pinned; after
  release it follows the settle.
- VoiceOver reads "selected" for `accessibilitySelected="true"` without the
  visual selected style, and not for `selected` + `accessibilitySelected="false"`.

## keyboardShouldPersistTaps (property 538)

Swift sources (`PamKeyboardPersistTaps.swift`) and
`PamKeyboardPersistTapsTests` are written but not compiled on Linux.

Mac validation:

- `swift build`, then `swift test --filter PamKeyboardPersistTapsTests` and
  `swift test --filter PamProtocolTests` (properties 537-538).
- With the keyboard open over a `ScrollView` and a `FlatList`:
  `never` - tapping a pressable or empty space only dismisses the keyboard
  (no `on:press`), tapping another input moves focus, dragging still scrolls;
  `handled` - tapping a pressable fires it and keeps the keyboard, empty space
  dismisses it; `always` and absent - the keyboard never closes on tap.
- Without the attribute, `PamAnchoredScrollView` / `PamVirtualListView` have no
  extra gesture recognizer (view debugger).

## Idle work: off-screen spinners and DeviceStatus changes (unreleased)

- Android spinners (`ActivityIndicator`, `Button loading`) tick only while
  their host is attached, shown and in a visible window; iOS
  `PamVuetifySpinner` already installs its Core Animation only with a window
  (`didMoveToWindow`), so there is no Swift change for spinners.
- `DeviceStatus::watch()` delivers the first status and then only changes.
  Android listens to the default network callback and the battery and
  power-save broadcasts (no timer); iOS keeps its timer but drops unchanged
  samples (`DeviceStatusChanges`).

Mac validation (not compiled on Linux):

- `swift test --filter DeviceStatusChangesTests`.
- On a device, `DeviceStatus::watch(fn, 3_000)`: one callback at start, none
  while nothing changes; toggling Wi-Fi or Low Power Mode delivers one.

## Animated images, video posters and media taps (Unreleased)

Compiled and unit-tested on the Simulator (`PamAnimatedImageTests`,
`PamMediaParityTests`). Validate on an iPhone:

- Chat emoji panels and bubbles: animated Noto emoji (`512.webp`),
  GIFs and WebP stickers animate; scrolling them away stops their decoding
  (Instruments Time Profiler shows no `dev.pam.image.animated` work for
  off-screen cells) and memory stays flat after 10 open/close cycles.
- Feed, reels and stories: no black box before the first frame; the
  `thumbnail()` poster shows until the video draws. Single tap on a reel runs
  the app's action (mute/pause) and never also toggles playback; double-tap
  like and hold-to-pause work.
- WebM stickers: AVFoundation has no WebM demuxer, so `MediaPlayer` with a
  `.webm`/`.mkv` source creates no player and downloads nothing; it keeps the
  poster and emits `on:error` with "WebM video is not supported on iOS". Apps
  show a static fallback sticker or serve MP4/HEVC with alpha
  to iOS. Android plays WebM through ExoPlayer.
- Hidden (not covered) videos release their decoder after 5 s and resume at
  the same position when shown.

## UI polish (Unreleased)

Not compiled on Linux. On a Mac:

- `swift test --filter PamComponentParityTests` (toast decoding).
- On an iPhone with a Dynamic Island: `Toast::message()` at the top starts
  below the island (offset from the safe area, not the window top); a bottom
  toast with the keyboard open rests above it and drops back when it closes.
- Styled toast (`borderColor`, `cornerRadius: 16`, `accentWidth: 0`,
  `fitContent: true`, `titleLines: 2`, glyph `icon`): hairline border, no
  strip, icon left of a bold two-line text, the card hugs short text and
  wraps long text inside 16 pt gutters; light and dark backgrounds.
- `icon: 'asset://…png'` (≤16 KiB) shows immediately; a missing asset draws
  the toast without icon.

## Keyboard height and view refs

- `Keyboard::height()`/`onChange()`: `PamKeyboardVisibility` publishes the
  `keyboardWillChangeFrame`/`WillHide` end frame (window-covered height) and
  its duration as `<visible>;<height>;<durationMs>`; a resume reads the
  window keyboard layout guide. Equal settled heights are not republished.
- `ViewRef` (module `view-ref`): `ViewRefModule` finds the view by
  `nativeRef` in every window, focuses with `becomeFirstResponder`, clears
  with an `editingChanged` action (UITextField) or `textViewDidChange`
  (UITextView), selects through `UITextInput` offsets (UTF-16) and measures
  with `convert(_:to:)` (window and root view).

Mac validation (not compiled on Linux): `swift test --filter
PamKeyboardVisibilityTests` and `--filter ViewRefModuleTests`; on a device,
show/hide the keyboard, switch to the emoji keyboard (one height change),
and run focus/selection/clear/measure on a composer inside a sheet.
