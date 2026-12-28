# Navigation

For the new root container, typed action/event API, screen options, canonical
paths, preload, retained route instances, predictive Back and top tabs, see
[Navigation Core 2](navigation-core-2.md).

Named routes are the default way to declare application navigation. Internal
routes are identities, not URLs; paths are only added when an external deep
link is required.

```php
use Pam\Native\Routing\Route;

$navigator = Route::stack(
    name: 'main',
    initial: 'home',
    routes: function (): void {
        Route::screen('home', HomeScreen::class);
        Route::screen('product', ProductScreen::class);
        Route::modal('filters', FiltersScreen::class)->sheet();
    },
);

App::run($navigator);
```

The Android back button and back gesture are connected automatically. They pop
the stack when another route exists and close the activity from the root route.
Use `handleSystemBack: false` on `Navigator`, or `->systemBack(false)` on
`Router`, only when the application provides a custom `App::onBack()` handler.

The swipe back of a stack (`gestureEnabled`, from the leading edge or, with
`fullScreenGestureEnabled`, anywhere) yields to content under the finger that
still moves with the drag: a pager with a previous page, a scrolled tab strip,
a horizontal pan or slider. From the edge it only yields to views that own
every drag (a drawing surface, a zoomed photo, `blocksNavigationGesture`).
Each route's gesture options apply on their own: a route without
`fullScreenGestureEnabled` pushed over one with it goes back from the edge
only. See [Gestures](gestures.md#who-owns-a-drag).

Components navigate without receiving a `Navigator` instance:

```php
$this->pushRoute('product', productId: 42);
$this->navigateRoute('home');
$this->replaceRoute('login');
$this->popRoute();
```

String-backed enums can make route names refactor-safe, and `Route::to()`
packages a validated destination for passing through application code:

```php
enum AppRoute: string
{
    case Home = 'home';
    case Product = 'product';
}

Route::stack('main', AppRoute::Home, static function (): void {
    Route::screen(AppRoute::Home, HomeScreen::class);
    Route::screen(AppRoute::Product, ProductScreen::class);
});

Route::to(AppRoute::Product, productId: 42, preview: true)->push();

$navigator->push(AppRoute::Product, ['productId' => 42]);
$navigator->navigate(AppRoute::Home);
$navigator->replace(AppRoute::Product);
$navigator->reset(AppRoute::Home);
$navigator->preload(AppRoute::Product);
```

`prewarm($route, $params)` mounts a route hidden under the current screen so
the next push of the same route and params starts at once; it is released
after 4 s unused or on any other navigation. `prewarm($route, $params,
releaseAfterMs: null)` holds it with no timer: keep a row warm while a list
stays idle without renewing it every few seconds. A held screen survives tab
switches: while the screen that warmed it (its owner) stays kept alive
(`keepAlive()`), navigating between kept-alive screens leaves it mounted, so
returning to the owner does not mount it again. It is released by a navigation
to a screen that is not kept alive (a detail pushed from the owner or from
another tab), by the owner leaving the stack (a reset), by another
`prewarm()`, by `cancelPrewarm()` and by `trimMemory()`, which the runtime
also runs on every navigator on memory pressure (Android `onTrimMemory` and
`onLowMemory`, the iOS memory warning). One warm screen is kept per navigator.
On the native host it stays hidden and, never shown, holds no retained display
list. `Route::prewarm($route, $params)` does
the same through the route table: params validated against the screen and
middleware run first, as for `Route::navigate()`.

### Press-in prewarm and the push on the next frame

A template can declare where a press navigates, and the framework mounts that
destination while the finger is down, with no handler in the app:

```html
<!-- A Link warms its own destination. -->
<Link route="chat" :params="{ id: $chat['id'] }" prewarm>
    <ChatRow :chat="$chat" />
</Link>

<!-- A Pressable whose handler navigates declares the same destination. -->
<Pressable
    :prewarm="$selecting ? null : 'chat'"
    :prewarmParams="{ chatId: $chat['id'], title: $chat['title'] }"
    on:press="openChat($chat['id'])"
>
    ...
</Pressable>
```

`prewarm` takes a route name, an enum case or a `Routes::chat(...)`
`TypedRoute`; `prewarmMode="push"` warms for a push (a `navigate()`, the
default, warms nothing when the route is already in the stack, since it goes
back to that entry). A false, null or empty value disables it, so a list in
selection mode does not mount anything. In PHP the same is
`Pressable::prewarm($route, $params, $mode, $releaseAfterMs)`; it composes
with the element's own `onPressIn()`/`onPressOut()`.

- Press-in mounts the destination hidden under the current screen
  (`Navigator::isPrewarming()` is true during its `mount()`, focus comes with
  the push). The handler is pure: only the navigator renders again.
- The press that navigates to the same route and params reuses that screen:
  same instance, same native views, its first layout already done. Different
  params at the press (the list changed in between) mount a new screen as
  usual and release the warm one.
- A press-out without a press (the finger left, a scroll or a parent gesture
  took the touch, a long press) releases the screen 300 ms later, unless a
  navigation used it. An abandoned one is released after `$releaseAfterMs`
  (4 s). A screen the app already holds warm (an idle warmup with
  `prewarm(..., releaseAfterMs: null)`) keeps its own lifetime: the press only
  tags it with its intent.
- Middleware that refuses the destination, an unknown route, a tab and
  replace/reset modes mount nothing.

**The push starts natively.** A press with a declared destination carries its
intent key (`Navigator::intentKey($route, $params)`, prop
`PressNavigationIntent`), and the navigation host advertises the intent and
push motion of its warm screen (`NavigationWarmIntent`,
`NavigationWarmTransition`, `NavigationWarmDurationMs`). When they match, the
Android host starts the push on the tap itself: the first animation frame is
the next display frame, instead of waiting ~70-150 ms for PHP to handle the
press, encode and commit. The commit of the push then adopts the running
animation (no restart); the route becomes active, focused and resumed only at
that commit, so every lifecycle event and all state still come from PHP.
`navigatesTo($route, $params)` (template: `navigatesTo="chat"
:navigatesToParams="{ ... }"`) declares the intent without a press-in
prewarm, for a destination the app warmed itself (the first row of an idle
inbox).

The native start applies only to a plain card push at rest: the warm screen
and the current one are cards without a native header, not `secure`, with the
same orientation; the transition is animated (not `None`); no shared element
flies between them; motion is not reduced; no transition, back gesture or
navigation is pending. Anything else waits for the commit as before. The press
must navigate synchronously to the same route and params: a press that
navigates elsewhere drops the started push at that commit, and one that does
not navigate slides it back ~1 s after the animation. A press that navigates
with its own action transition declares it (`prewarm(..., transition:
NavigationTransition::None)`, template `prewarmTransition="none"`): the host
starts only that same motion, so a tab bar switching with `None` warms on
press-in and still switches at its commit. An undeclared action transition
lands on the destination at once when its commit arrives.
iOS and older renderers keep the commit-driven push (the intent props are
only sent to renderers that declare them).

A push from a commit (no press launch) of a warm screen starts in the frame of
that commit: the screen was laid out while it was hidden, so there is no
staged layout frame. A screen mounted by the push itself is laid out on the
frame after its mount, then the transition starts.

An individual navigation can override the route or stack animation. This is
useful for peer destinations such as a bottom navigation bar, without changing
how the same screen animates when it is pushed from elsewhere:

```php
$navigator->navigate(
    AppRoute::Home,
    transition: NavigationTransition::None,
    durationMs: 0,
);
```

The override applies only to that action. After its native transition settles,
the navigator resumes the animation configured by `Route::screen()`,
`Route::group()` or `Route::stack()`.

`pushRoute()`, `navigateRoute()`, `replaceRoute()`, `Route::screen()`,
`Route::modal()`, `Route::to()`, lower-level `Navigator` operations,
`NavigationAction`, tabs and drawer selectors accept the same string-backed
enum cases. The persisted and native wire state always receives the normalized
string value.
Integer-backed enums are rejected as route names because route identity is
persisted and linked by stable textual names.

Named arguments are validated against the screen constructor when the route is
mounted:

```php
final class ProductScreen extends Component
{
    public function __construct(
        public readonly int $productId,
        public readonly bool $preview = false,
    ) {
    }
}
```

For a protected area, declare its access check once around the destinations.
Nested guards and a destination's own `guard()` are evaluated from outermost to
innermost, then per destination. The first denied check stops navigation,
including deep links and restored routes. Keep an unguarded initial route, such
as `login`, available for a denied destination.

```php
use Pam\Native\Navigation\RouteContext;

Route::stack('main', 'login', static function () use ($session): void {
    Route::screen('login', LoginScreen::class);

    Route::guard(
        static fn (RouteContext $route): bool => $session->isSignedIn(),
        static function (): void {
            Route::screen('inbox', InboxScreen::class);
            Route::screen('thread', ThreadScreen::class)
                ->guard(static fn (RouteContext $route): bool => $route->integer('id') !== null);
        },
    );
});
```

Deep links remain explicit and optional:

```php
Route::screen('profile', ProfileScreen::class)
    ->deepLink('/profiles/{userId}');
```

Routes may expose more than one external alias. Chain `deepLink()` calls and
all unique patterns will resolve to the same named screen:

```php
Route::screen('profile', ProfileScreen::class)
    ->deepLink('/u/{username}')
    ->deepLink('/profile/{username}');
```

## Route groups and per-screen motion

Route options are composable. Stack defaults are resolved first, followed by
outer-to-inner groups, the screen's fluent option layers and finally options
set dynamically by the mounted screen. A later sparse option changes only the
properties it declares.

```php
use Pam\Native\Navigation\NavigationGestureDirection;
use Pam\Native\Navigation\NavigationTransition;
use Pam\Native\Navigation\ScreenOptions;
use Pam\Native\Navigation\ScreenOptionsPatch;

$editor = Route::preset(ScreenOptionsPatch::from([
    'headerShown' => true,
    'animation' => NavigationTransition::FadeFromBottom,
]));

$navigator = Route::stack(
    name: 'main',
    initial: 'home',
    options: new ScreenOptions(headerShown: false),
    routes: function () use ($editor): void {
        Route::group(
            $editor,
            routes: function (): void {
                Route::screen('profile', ProfileScreen::class)
                    ->transition(NavigationTransition::SlideFromRight, 240)
                    ->gesture(
                        direction: NavigationGestureDirection::Horizontal,
                        fullScreen: true,
                    );
            },
        );

        Route::modal('filters', FiltersScreen::class)
            ->transition(NavigationTransition::SlideFromBottom, 260)
            ->sheet(
                detents: [0.4, 1.0],
                grabber: true,
                cornerRadius: 24.0,
            );
    },
);
```

`transition()` accepts every native `NavigationTransition` and a per-route
duration from 0 through 2,000 ms. `gesture()` controls enablement, direction
and full-screen recognition. `presentation()`, `fullScreen()` and `sheet()` are
sparse layers and can safely be chained with `options()` in any order.
`Route::preset()` creates a reusable, immutable option layer accepted by both
`Route::group()` and a destination's `preset()` or `options()` method. Presets
are ordinary PHP values, so feature route modules can export them without a
global string registry or declaration-order coupling.

Feature packages can implement `RouteModule` and compose their graph through
`Route::module(new ChatRoutes($dependencies))` inside a stack. A module's
`register()` method uses the same `Route::screen()`, `group()` and nested
navigator declarations; it does not own or attach a native host. Stateless
modules may be passed by class name, while modules with dependencies should be
constructed explicitly. Closures remain supported for small inline modules.

## Keep-alive destinations (tab screens)

An app that draws its own bottom bar on top of a stack (each primary screen
renders the bar and switches with `navigate()`) gets React Navigation tab
semantics with `keepAlive()`:

```php
Route::screen(AppRoute::Feed, fn () => new FeedScreen($navigator))->keepAlive();
Route::screen(AppRoute::Profile, fn (RouteContext $route) => new ProfileScreen($route))
    ->keepAlive(fn (RouteContext $route): bool => $route->all() === []);
```

When navigation removes a kept-alive entry from the stack (`navigate()` back
to another tab, `pop()`, `popToTop()`, `replace()`), its screen is parked: it
stays mounted and hidden under the visible routes, with its component state,
native views and scroll offsets. Pushing or navigating to the route again with
the same params reuses that very screen instead of building a new one, without
a visible jump. Kept-alive entries deeper in the stack also stay mounted (the
stack otherwise keeps only its top two screens). The optional predicate limits
it to some entries (the own-profile tab, not visited profiles). At most three
entries per route are parked; `reset()` and restored state release them.
Parked screens receive blur/focus events, not `navigationRemoved()`.

Switching between kept-alive destinations is a reorder of mounted routes and
a visibility swap: nothing is removed or created. On Android 10+ the two
routes shown last before the current one keep their display lists while
hidden (drawn at zero alpha, nothing reaches the GPU), and styled views
ignore the visibility flip of their backgrounds and images, so the screen
shown again records only its root instead of every view (a route holding a
`SurfaceView` or `WebView` is not kept). Its images keep their pixels for 5 s
after it is hidden (a detached list cell still releases at once), so a quick
switch back redraws nothing. Do not gate content on focus for this: a covered
route already releases its media natively (below), and state a focus listener
changes while the screen is hidden is rendered into it on the next global
invalidation (theme, metrics), adding removes and creates to the switch.

`NavigationLifecycleAware::navigationRemoved()` runs once when a route instance
leaves both the stack and keep-alive storage. Covering a route with `push()` only
blurs it. An outgoing screen receives removal after its exit animation; discarded
history, reset/restored state and evicted parked screens are released immediately.
If another navigation interrupts the exit animation, the discarded outgoing
screen is still released. Use this callback to cancel route-owned subscriptions
and other work that must outlive a temporary blur.

## Route error boundaries

A route whose screen throws while it is created, mounted or rendered can show
a fallback instead of taking the whole app down. Only that route is replaced;
the other routes of the stack, tabs and navigators keep working:

```php
Route::errorBoundary(static fn (Throwable $error, RouteContext $route, Closure $retry): Renderable =>
    new ErrorScreen($error->getMessage(), onRetry: $retry));

Route::stack('main', AppRoute::Feed, static function (): void {
    Route::screen(AppRoute::Feed, FeedScreen::class);
    Route::screen(AppRoute::Post, PostScreen::class)
        ->errorBoundary(static fn (Throwable $error, RouteContext $route, Closure $retry): Renderable =>
            new PostUnavailable($route->integer('id'), $retry));
});
```

- `PendingRoute::errorBoundary()` wins over the global `Route::errorBoundary()`;
  `Router::errorBoundary($route, $boundary)` is the builder equivalent.
  `Route::errorBoundary(null)` removes the global one. Without any boundary a
  route error propagates exactly as before (fatal render error, error overlay
  in development, release fallback).
- The boundary is called once per error; its `Renderable` is kept (with its
  component state) and rendered inside the route's own screen options, so the
  header and back navigation still work. The route is not rendered again
  until `$retry()`.
- `$retry()` clears the error and renders the route again (the same route
  instance; a route that failed in its constructor is created again).
- Component-level `failed()` / `fallback()` still run first; the route
  boundary only sees errors they do not recover.
- A caught error is reported once as non-fatal (`RuntimeErrorPhase::Other`):
  `App::onError()` listeners receive it and, in development, the error
  overlay shows it as a toast instead of the full-screen inspector.
- Boundaries apply to stack routes (`Route::screen()`, `modal()`,
  `navigator()`, `Router::stack()`), including stacks nested in tabs and
  drawers; a direct `Route::tab()` / `drawerScreen()` item has none.
- Hot reload starts a fresh runtime: errors are cleared, the route renders
  with the new code and the global boundary is declared again by the routes.

## Covered routes release native media

A screen below another route keeps its native tree (its PHP element tree is
frozen until it is on top again), but it must not keep heavy native resources
alive. Since 1.41.0 this is the platform default on Android and iOS: when a
route is covered by a full-screen route, or its native tab becomes inactive,
every `MediaPlayer` in it releases its player, decoder (MediaCodec/AVPlayer)
and video surface. When the route is visible again (pop, gesture back, tab
reselected) the player is recreated at the same position and play intent.
Contained modals and form sheets leave the route below visible, so it keeps
playing state. Nothing has to be done in PHP; apps that released players
before pushing (rendering without the player, then navigating on the next
tick) can drop that workaround.

Opt a player out with `keepAliveWhenCovered` (audio that must continue under
another screen); it is then only paused while hidden, as before:

```xml
<MediaPlayer source="$track" keepAliveWhenCovered="true" />
```

Any element can react to the same native state without polling or a
navigation listener, even inside a nested navigator or tab:

```xml
<View on:routeCovered="pauseTimers" on:routeFocused="resumeTimers">...</View>
```

```php
View::make($feed)
    ->onRouteCovered(fn () => $this->ticker->pause())
    ->onRouteFocused(fn () => $this->ticker->resume());
```

`routeCovered` fires when the route (or tab scene) holding the view is covered,
`routeFocused` when it is visible again; each fires once per change, never per
frame. A view mounted in a covered route (prewarmed, parked by `keepAlive()`)
reports `routeCovered` once. The events reach the frozen screen's own
handlers; re-render work they cause is applied when it is on top again.

## Nested navigators

Stacks and tabs may be declared inline and registered as ordinary named route
content. Only the outermost navigator becomes the application navigation
scope; actions and Back bubble through the focused children.

```php
$root = Route::stack('root', 'main', static function (): void {
    Route::navigator(
        'main',
        Route::tabs('main-tabs', 'feed', static function (): void {
            Route::tab(
                'feed',
                Route::stack('feed-stack', 'feed-index', static function (): void {
                    Route::screen('feed-index', FeedScreen::class);
                    Route::screen('post', PostScreen::class);
                }),
                label: 'Feed',
            );
            Route::tab('account', AccountScreen::class, label: 'Account');
        }),
    );

    Route::modal('create', CreateScreen::class)->fullScreen();
});
```

Every child keeps independent state and history. A Back action is offered to
the focused child first and reaches the parent only when that child is already
at its root.

## Shared element transitions

Give corresponding elements a stable tag on both screens. The native host
captures bounded snapshots once, then owns geometry, easing and crossfade on
the Android/iOS UI thread. PHP is not called for animation frames.

```php
use Pam\Native\Navigation\SharedTransitionResizeMode;
use Pam\Native\Navigation\SharedTransitionStyle;

$style = SharedTransitionStyle::spring(
    durationMs: 420,
    damping: 0.76,
    stiffness: 240,
)->resize(SharedTransitionResizeMode::Clip)->crossFade();

Image::make($thumbnail)
    ->sharedTransition("post-media:{$postId}", $style);
```

The same contract is available in PAM templates. A bound style remains a typed
PHP value and is encoded before it reaches the retained tree:

```php
<Image
    :source="$thumbnail"
    :shared-transition="'post-media:'.$postId"
    :shared-transition-style="$sharedStyle"
/>
```

`timing()` uses native ease-in-out movement. `spring()` adds bounded damping,
stiffness and mass. Resize modes are `Scale`, `Clip` and `None`; crossfade (snapshot
flights) uses separate source and destination snapshots so asynchronous image changes do not
flash during the handoff. The legacy one-argument `sharedTransition($tag)`
remains valid and uses the route transition duration.

Any element takes a tag in templates with `shared` (and `sharedStyle`); `null`
or `''` leaves it untagged, so list items can opt in per row:

```php
<Pressable on:press="open($item)">
    <Image :source="$item['thumb']" resizeMode="cover" :shared="'media:'.$item['id']" />
</Pressable>
<!-- destination route -->
<Image :source="$photo" resizeMode="contain" :shared="'media:'.$id" :sharedStyle="$style" />
```

What flies, with no app measuring or animation code:

- **Media.** When the tagged view is an `Image` or `MediaPlayer` (or contains
  one that fills it), the flight draws the whole media once, reusing the
  decoded bitmap (Android) / `UIImage` (iOS), or for a playing video its
  current frame, and interpolates three things together: the content rect,
  the visible crop (a `cover` thumbnail becomes a `contain` full-screen view
  without stretching) and the corner radius, including the radius of a
  rounded parent that clips the view. Other views fly as a snapshot.
- **On screen only.** A tag takes part when its view is on screen on both
  routes (at least half visible on the leaving one). An element on an
  off-screen pager page or a row scrolled away has no flight: the route
  transition runs alone, so a gallery that paged to another photo returns
  into that photo's thumbnail, or fades when it is gone.
- **Which style.** The style of the element on the top route wins: the
  destination of a push, the source of a pop. `returning($ms, $easing)` gives
  the flight home its own curve (spring in, `EaseIn` home).
- **Pace.** While elements fly, the route transition follows their duration
  and curve; with `NavigationTransition::Fade` only the top route fades (the
  screen below stays put, a `TransparentModal` keeps it visible). A pop uses
  the transition of the route being removed.
- **Interactive.** Predictive back (Android) and the edge-swipe back (iOS)
  drive the flights with the finger and settle or cancel them. For a drag to
  dismiss, `Drag::holdAt(...)` keeps the dragged view where it was released,
  and the pop that follows flies it home from there.
- **Late destination.** A destination image still decoding keeps its flight
  on top (up to 0.7 s) instead of showing an empty frame.
- **Modals.** A `<Modal>` (the component, not a route) pairs with the screen
  under it the same way: when it opens, every tag on screen below that the
  Modal also shows flies into it, and when it closes (`visible` false, or the
  Modal unmounted by `p-if`) its tags fly home to the instance they came from
  (or the one now on screen for that tag). Media keep the decoded picture and
  morph frame, crop and radius; `launchOnTap()` hands its flight to the Modal
  the tap opened; a view released with `Drag::holdAt(...)` flies home from
  where the finger left it. While anything flies, the Modal fades in step
  with the flights instead of its own `animationType`, and the screen below
  takes touches again as soon as the Modal starts closing. A Modal opened
  over another Modal pairs with that one. No app code: tag both sides.

  ```php
  <Pressable on:press="openPhoto">
      <Avatar :source="$avatar" :shared="'avatar:'.$userId" />
  </Pressable>
  <Modal p-if="$photoOpen" presentation="fullScreen" animationType="fade" on:requestClose="closePhoto">
      <View class="photo" :shared="'avatar:'.$userId" :sharedStyle="$style">
          <Image :source="$avatarFull" resizeMode="contain" class="fill" />
      </View>
  </Modal>
  ```

  Android and iOS. On iOS the flights draw in the window overlay above the
  Modal (`PamModalSharedTransition`); an unmounted Modal leaves a cover of
  its full-window background that fades under the flights. Not yet on iOS:
  handing a `launchOnTap()` flight to the Modal (the route keeps it) and
  `Drag::holdAt(...)` release positions for a Modal flight home.
- **Platforms.** Android draws flights in the navigation host overlay from the
  transition animator; iOS animates them with a `UIViewPropertyAnimator`
  (`UISpringTimingParameters` for springs) above the routes, and presents a
  `TransparentModal` + `Fade` route with a custom
  `UIViewControllerAnimatedTransitioning` so the flights run there too.

At most 16 matching elements participate in one transition. Reduced Motion or
disabled platform animations bypasses the effect, and cleanup always restores
the original views and releases Android bitmaps after completion or cancel.

The lower-level `Router`, `Navigator`, `NavigationContainer`, action, event,
and `RouteContext` APIs remain available for custom navigation infrastructure
and are source-compatible with existing applications.

`open('pam://app/profiles/42?preview=1')` resolves percent-encoded path
parameters and bounded scalar query values. `navigate()` returns to an existing
stack entry when possible instead of duplicating it. Persistence format v3
stores route names and parameters with an integrity checksum; legacy v1/v2
stacks still restore.
Route parameters are limited to 64 safe keys, scalar values, and 16 KiB
strings so untrusted deep links cannot inflate the retained tree.

### Incoming application links

Let the root container own Android intents and iOS application links for its
entire mounted lifetime:

```php
$navigation = NavigationContainer::make($navigator)->linking(
    static function (string $url, bool $handled): void {
        // Optional analytics or fallback handling.
    },
);
```

The container consumes the cold-start URL, keeps one bounded listener armed for
warm-start URLs delivered through `singleTask` `onNewIntent()`, and releases it
automatically on unmount. `Linking::listenAndRoute()` remains available when a
non-container owner needs explicit subscription control.

On iOS, forward the initial and subsequent URLs from the application or scene
delegate:

```swift
PamLinking.captureInitial(launchURL)
PamLinking.open(incomingURL)
```

Custom schemes support both path-only matching and host-plus-path matching, so
`pushin://profile/david` can resolve a `/profile/{username}` pattern without
breaking existing schemes that intentionally ignore the host.

On Android, a URL reaches PHP only when one of the app's declared links
(`links`, or `android.deepLinks`, in `pam-native.json`: the activity's `VIEW`
intent filters) accepts it: another app that starts the activity directly with any other
`data` is ignored, as iOS ignores schemes the app does not declare. A declared
link is still input from anyone: every route with a path is reachable by any
installed app (Android) or any web page (iOS custom scheme) with
attacker-chosen parameters, so use `guard()` for state and `->deepLink(false)`
for screens that act on open. Parse `launchUrl()` and never forward it as is
(to `openUrl()` or a web view).

Available transitions are `PlatformDefault`, `SlideFromRight`,
`SlideFromLeft`, `SlideFromBottom`, `Fade`, `FadeFromBottom`, `Scale`, and
`None`, plus `SlideFromTop`, `SharedAxisX`, and `SharedAxisY`. They are
integer-backed enums and are rendered natively with transform
and opacity. A slide also darkens the screen it uncovers or leaves under the
moving one (18% horizontally, 12% vertically) toward whatever is behind the
navigator. When that backdrop is one known opaque color (a plain
`backgroundColor` on the navigator or an ancestor, else the window
background), the screen stays opaque under a veil of that color: the same
pixels, without rendering the whole screen offscreen (a hardware layer whose
first paint costs a frame on mid-range Android phones, group opacity on iOS).
A translucent window, an image, gradient, border or rounded background behind
the navigator keeps the offscreen fade, as does a pop, where the top screen
fades over the one below. An opaque background on the app root keeps every
push on the cheap path. Android's disabled-animation accessibility setting is respected,
horizontal transitions automatically mirror in RTL layouts, and only the
incoming screen remains reachable by TalkBack during and after a transition.
When the native transition completes, the outgoing route is released and the
host returns to the `Idle` operation before subsequent renders. A completed
pop is therefore never replayed against the remaining single-screen host.
During reconciliation, Android identifies a newly inserted route independently
from retained routes that are temporarily detached and reinserted for ordering.
The inserted route remains the transition target, and system Back then pops it
directly to the previously active route.

## Adaptive tabs

Use named tabs for one to five top-level destinations:

```php
$tabs = Route::tabs('main-tabs', initial: 'overview', routes: function (): void {
    Route::tab('overview', OverviewScreen::class, label: 'Overview', icon: $overviewIcon);
    Route::tab('orders', OrdersScreen::class, label: 'Orders', icon: $ordersIcon, badge: '3');
});
```

Adaptive presentation uses a bottom bar below 840 dp and a navigation rail at
or above that width. Only the selected native screen is mounted to minimize
cold-start work; PHP component instances and `State` preserve each
destination's state. Selection exposes tab semantics and triggers native
selection haptics.

Top tabs and drawers use the same declarative route tree. The optional final
configurator exposes every specialized native router option without expanding
the common `Route` API:

```php
$topTabs = Route::topTabs('profile-tabs', 'posts', function (): void {
    Route::topTab('posts', PostsScreen::class, label: 'Posts');
    Route::topTab('media', MediaScreen::class, label: 'Media');
}, fn (TopTabRouter $tabs) => $tabs->behavior(scrollEnabled: true));

$drawer = Route::drawer('workspace', 'inbox', function (): void {
    Route::drawerScreen('inbox', InboxScreen::class, label: 'Inbox');
    Route::drawerScreen('archive', ArchiveScreen::class, label: 'Archive', group: 'Library');
}, fn (DrawerRouter $drawer) => $drawer->responsive(720));
```

`Route::stack()`, `Route::tabs()`, `Route::topTabs()` and `Route::drawer()` may
be passed directly to `Route::navigator()` or used as the content of an item.
Registrar contexts are restored after each nested declaration, so route modules
can compose navigator trees without global bootstrap ordering or manual host
attachment.

## Generated typed destinations

For larger applications, keep the public route contract in a small JSON
manifest and generate both the string-backed destination enum and typed target
helpers:

```json
{
  "namespace": "App\\Navigation\\Generated",
  "enum": "AppRoute",
  "helper": "Routes",
  "routes": [
    { "name": "home" },
    {
      "name": "chat.thread",
      "case": "ChatThread",
      "method": "chatThread",
      "params": [
        { "name": "threadId", "type": "int" },
        { "name": "preview", "type": "bool", "required": false, "default": false }
      ]
    }
  ]
}
```

```bash
vendor/bin/pam-native-routes routes.json src/Navigation/Generated
```

The generated call `Routes::chatThread(threadId: 42)->push()` is checked by PHP
and static analyzers before runtime, while `AppRoute::ChatThread` is accepted by
all `Route` and navigation methods. Supported route parameter types are the
wire-safe scalar types `string`, `int`, `float`, `bool`, with optional nullable
parameters. Invalid identifiers, duplicate destinations, unsafe defaults and
required parameters placed after optional ones fail generation atomically.
