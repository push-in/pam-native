# Pam Native documentation

- [Performance offensive](performance-offensive.md): frame scheduling,
  incremental invalidation, reproducible tail-latency budgets, LTO, and PGO.

- [PHP Runtime Manager](runtime-manager.md)
- [Singularity architecture](singularity.md)
- [Stable 1.x architecture, independence, capabilities and Freeze](architecture-1.0.md)
- [PAM Native 1.0 roadmap evidence](roadmap-1.0-evidence.md)
- [UI Language 2](ui-language-2.md)

The published guides at <https://pamphp.com/native/overview/>
are built from these files: [Performance and memoization](https://pamphp.com/native/performance/),
[Gestures and animation](https://pamphp.com/native/gestures/),
[Keyboard, sheets and safe areas](https://pamphp.com/native/safe-areas/),
[Appearance and theming](https://pamphp.com/native/theming/) and the
[CSS reference](https://pamphp.com/native/styling/). Update both when a
behaviour changes.

Every public feature added to Pam Native must include a copyable example. Start
with the focused guide below or use the [capability cookbook](examples.md) for
short end-to-end recipes.

| Area | Guide with examples |
| --- | --- |
| Product-quality Android gallery and source tour | [Visual showcase](showcase.md) |
| CSS properties, values, selectors, units and at-rules | [CSS support reference](css.md) |
| Globals, `setup()`, lifecycle hooks, signals, composables and `useResource()` | [Architecture v2](architecture-v2.md) |
| Components, props, state, lifecycle, effects, slots, context and refs | [Component runtime](component-runtime.md) |
| Typed retained UI queries, transactions, events, animation and measurement | [Visual DOM](visual-dom.md) |
| TV targets, remote control, and HTML/JS builds for Tizen and webOS | [TV apps](tv.md) |
| Content padding and keyboard insets in scroll views and lists (Portuguese) | [Scroll content insets](scroll-content-insets.md) |
| Core and extension property and event identifiers | [Protocol extension table](protocol-extension-table.md) |
| Global store, transactions, persistence, sync, undo and optimistic state | [Pam Store](store.md) |
| Event bus, component timers, debounce/throttle/single-flight, bounded caches, optimistic overlay, formatting, offline queue | [App infrastructure](app-infrastructure.md) |
| Files, direct gallery, camera, notifications, SQLite, WebView, media, animation and device APIs | [Capability cookbook](examples.md) |
| Permissions, push, observation and lifecycle recovery | [Production capabilities](production-capabilities.md) |
| Light/dark preference, first-frame theming and native window colours | [Appearance](appearance.md) |
| Launcher icon (Android adaptive icon, iOS AppIcon) | [App icon](app-icon.md) |
| iOS rendering parity status (1.2.0–1.7.0 features) | [iOS parity](ios-parity.md) |
| Prebuilt iOS engine and PHP runtime downloads and caching | [iOS engine and runtime](ios-engine.md) |
| Installed-app Simulator scripts for native UI checks | [iOS UI driver](ios-ui-driver.md) |
| Gestures, press events, drags, swipeable rows and paging | [Gestures](gestures.md) |
| Android press feedback and native gesture drivers (Portuguese) | [Android gesture drivers](android-gesture-drivers.md) |
| UI-thread animations, transitions, presets and scroll-driven motion | [Animations](animations.md) |
| Bottom sheets | [Bottom Sheet](bottom-sheet.md) |
| Edge-to-edge, safe areas, keyboard avoidance and IME | [Android safe area](android-safe-area.md) |
| Activity recreation, `configChanges` and `SurfaceRetirableModule` | [Android Activity lifecycle](android-activity-lifecycle.md) |
| Keyboard visibility, height, and subscriptions | [Keyboard](keyboard.md) |
| Android 7.0/7.1 support (`android.minSdk` 24) | [Android 7.x](android-min-sdk.md) |
| Text measurement, nested spans, hairlines and fonts | [Typography](typography.md) |
| Icons, sticky headers, content-sized lists, toasts and other React Native parity | [React Native components parity](react-native-components-parity.md) |
| Runtime error overlay, `App::onError()` and module failures | [Error overlay](error-overlay.md) |
| Native modules added in 1.1.x (multipart, secure screens, conversation notifications) | [Native capabilities](native-capabilities.md) |
| Image, video and audio cache | [Native media cache](media-cache.md) |
| Scheduler, compiler fast paths, profiling and recovery | [Runtime performance](runtime-performance.md) |
| Typed IDL, Suspense, worklets, jobs, offline sync, Canvas and server-driven UI | [Platform runtime](platform-runtime.md) |
| Native navigation | [Navigation](navigation.md) |
| Custom URL schemes and universal links | [iOS incoming links](ios-deep-links.md) |
| Navigation Core 2 architecture, actions, lifecycle and top tabs | [Navigation Core 2](navigation-core-2.md) |
| React Navigation native-mobile parity across all 17 delivery blocks | [Navigation parity matrix](navigation-parity.md) |
| Components and tags reference | [Components](components.md) |
| Responsive layout for different screens and text sizes | [Responsive layout](responsive.md) |
| Container-relative grid thresholds and column limits (in progress) | [Responsive grid template](responsive-grid-template-contract.md) |
| Locale catalogs and message translation | [Internationalization](i18n.md) |
| Controlled refresh for lists and scroll views | [Pull to refresh](pull-to-refresh.md) |
| Granular state and invalidation in the retained component graph | [Signals](signals.md) |
| Debug overlay and diagnostics | [DevTools](devtools.md) |
| Native/community plugins | [Plugins](plugins.md) |
| Release process | [Releasing](releasing.md) |
| Declared build outputs and cleanup of regenerable artifacts | [Build hygiene](build-hygiene.md) |
| Exclude files from Android and iOS bundles with `.pamignore` | [Bundle exclusions](bundling.md) |
| Signed runtime bundles, rollout and rollback | [OTA](ota.md) |
| Incremental adoption in existing Android and iOS apps | [Brownfield](brownfield.md) |
| Complete chat app showing routes, middleware, composables, and screens | [Complete app](complete-app.md) |
| Official package boundaries, permissions, and release evidence | [Ecosystem architecture](ecosystem-architecture.md) |
| Optional Android share targets and package visibility | [Android share targets](package-sharing.md) |
| Historical record of the C engine and PHP CLI migration | [Pam Native without Rust](rustless-plan.md) |

Examples use integer-backed enums for every coded status, type, state and
priority. Imports are shown in the cookbook where they materially clarify a
recipe.

## Migrations

- [0.5 to 0.6](migration-0.6.md)
- [UI Language 2](migration-ui-language-2.md)
- [Production capability layer](migration-production-capabilities.md)
- [1.27.0](migration-1.27.0.md)
- [1.26.0](migration-1.26.0.md)
- [1.25.4](migration-1.25.4.md)
- [1.25.3](migration-1.25.3.md)
- [1.25.2](migration-1.25.2.md)
- [1.25.1](migration-1.25.1.md)
- [1.25.0](migration-1.25.0.md)
- [1.24.0](migration-1.24.0.md)
- [1.23.1](migration-1.23.1.md)
- [1.23.0](migration-1.23.0.md)
- [1.22.7](migration-1.22.7.md)
- [1.22.6](migration-1.22.6.md)
- [1.22.5](migration-1.22.5.md)
- [1.22.4](migration-1.22.4.md)

## Validation notes

- [Activity recreation and retained event streams](android-retained-events-2026-10-13.md)
- [Dynamic style validation — 2026-09-14](dynamic-style-validation-2026-09-14.md)
- [Flattened Row viewport correction](flattened-row-viewport-2026-09-14.md)
- [Minimum-width native grids](grid-auto-fit-2026-09-14.md)
- [Shared grid row alignment](grid-row-alignment-2026-09-14.md)
- [Retained route input focus](hidden-route-input-2026-10-13.md)
- [Inactive input leading text](inactive-input-leading-text-2026-09-14.md)
- [Persistent horizontal indicator: frame readiness](indicator-frame-readiness-2026-09-13.md)
- [Input runtime fixes: ownership and evidence](input-runtime-fixes-2026-09-14.md)
- [Preserve selection while reconfiguring Android inputs](input-selection-preservation-2026-09-14.md)
- [Android intrinsic text alignment](intrinsic-text-baseline-2026-09-14.md)
- [Full-window modal viewport correction](modal-window-viewport-2026-09-14.md)
- [Native-owned child visibility synchronization](native-child-visibility-2026-09-14.md)
- [Native UI candidate — Rust validation](native-ui-candidate-rust-validation-2026-09-14.md)
- [Reusable Android overlay collision resolution](overlay-collision-resolution-2026-09-14.md)
- [Reactive style metadata — 2026-09-14](reactive-style-metadata-2026-09-14.md)
- [Responsive style precedence — 2026-09-14](responsive-style-precedence-2026-09-14.md)
- [Selector and cascade validation — 2026-09-14](selector-cascade-validation-2026-09-14.md)
- [TemplateRenderer static-analysis closure — 2026-09-14](template-renderer-static-closure-2026-09-14.md)
- [Conditional descendants in mounted virtual cells](virtual-cell-insertion-2026-09-14.md)
- [Preserve RecyclerView accessibility behavior](virtual-list-accessibility-delegate-2026-09-14.md)
- [Partially visible virtual rows](virtual-row-accessibility-2026-09-14.md)
