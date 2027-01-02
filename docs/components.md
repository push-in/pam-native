# PAM components

PAM supports two authoring styles over one renderer. Normal `.php` components
build an explicit `Element` tree and remain the default starting point.
`.pam` components are the recommended single-file syntax for teams that prefer
Laravel, Vue, or React-style composition.

Both styles become the same `Renderable -> Element -> PNT1/PNP1` render plan.
There is no WebView, JavaScript runtime, virtual DOM, or second native bridge.

## Adaptive design system

PAM Native ships semantic light, dark, and high-contrast themes instead of
requiring raw colors in every screen. Theme modes are sequential integer enums:
`Light = 1`, `Dark = 2`, and `HighContrast = 3`.

```php
use Pam\Native\App;
use Pam\Native\DesignTokens;
use Pam\Native\Theme;
use Pam\Native\ThemeMode;

App::theme(Theme::adaptive(ThemeMode::Dark));
```

The theme registers `surface`, `surface-muted`, `card`, `text-primary`,
`text-muted`, `heading`, `accent`, `danger`, `metric`, `label`,
`button-primary`, `button-secondary`, `input`, and `focus-ring`. Semantic
foreground/background pairs are checked against WCAG AA contrast when the theme
is built. This includes normal/muted text on both surfaces, text on accent and
danger actions, accent metrics on the main surface, and a 3:1 focus indicator
against both surface levels. `Theme::pamLab()` remains a compatible alias for
the dark palette.

`DesignTokens` supplies a 4/8dp spacing rhythm, 8/12/20dp radii, a
14/16/20/24sp type scale, 150/240ms motion, and a 48dp minimum touch target.
Applications should combine semantic classes with native accessibility labels,
roles, states, Dynamic Type/font scaling, safe areas, and reduced-motion support;
color is never the only status indicator.

The Android API 26/36 instrumentation suite and UIKit simulator suite render
the same state fixture and assert the host-native result: checkbox role,
assertive/live updates, mixed checked state, collapsed state, busy state,
explicit value, numeric range, and hidden decorative content. Separate paired
tests execute a bounded custom TalkBack action and VoiceOver rotor action and
verify the semantic identifier returned to PHP. These tests prove renderer
mapping and event parity; they do not replace a manual screen-reader journey on
release hardware, which remains a release-evidence requirement.

Motion follows one host policy rather than component-specific guesses. Android
honors the system animator-duration setting; iOS honors Reduce Motion. Native
navigation, shared elements, modals, drawers, bottom sheets, keyframes,
worklets, property changes, ripple/press feedback and indefinite indicators
either commit their terminal semantic state immediately or retain a static
progress affordance. Reduced motion never delays navigation completion and a
finite authored animation still emits its completion event exactly once. The
host policy has an internal test-only override so both suites prove the reduced
path without changing a developer or CI runner's global accessibility setting.

System text scaling is enabled by default for labels, button titles and text
fields. Android resolves the active configuration `fontScale`; iOS resolves
`UIFontMetrics` against the mounted view's own trait collection, including
per-window accessibility categories. `maxFontSizeMultiplier(0)` means no PAM
cap. A positive value is normalized to at least `1`; for example `1.5` permits
growth through 150% of the authored size without ever turning a large-text
preference into an accidental shrink cap. `allowFontScaling(false)` is an
explicit product opt-out. `adjustsFontSizeToFit()` only controls bounded
shrink-to-fit behavior and does not replace wrapping or responsive layout.
Android API 26/36 and UIKit tests exercise unbounded growth, a `1.5` cap, the
opt-out path and invalid positive caps before the evidence check is emitted.

Semantic `textColor` reaches Android `TextView`-based labels, buttons and inputs
and UIKit `UILabel`, `UIButton`, `UITextField` and `UITextView` without changing
ARGB channels. The cross-platform evidence tests that transport using the dark
theme accent color. This proves protocol/host fidelity and the PHP contrast
gate; it does not replace screenshot inspection, system high-contrast mode or
manual checks on composited imagery and user-authored colors.

Compact buttons and pressables keep their authored visual dimensions while
their native hit area expands to at least 48dp on Android and 44pt on iOS.
Android classifies both the custom `PamPressable` and the actual platform
`Button`, then composes automatic expansion with explicit `hitSlop` in a
sibling-aware touch delegate. iOS uses `PamPressButton` for both node kinds and
composes the same per-edge `hitSlop` values with its expanded hit testing.
Explicit values cannot shrink the platform minimum, and negative values are
clamped to zero. Disabled or hidden controls do not become actionable. Keep
sufficient spacing between adjacent controls so expanded targets do not compete
for the same gesture.

The Android evidence sends a complete down/up gesture outside two compact
buttons' visual bounds but inside their overlapping 48dp targets. The grouped
delegate must activate exactly the higher-z sibling, proving dispatch and
ambiguity resolution in addition to the target-size calculation. Disabled,
hidden or effectively transparent entries are filtered when a gesture starts;
the same point immediately falls through to an eligible sibling without
waiting for another layout pass.

The UIKit evidence resolves a point outside two compact buttons' visual bounds
but inside both expanded 44pt targets through the parent view. The frontmost
sibling must be returned by `hitTest` and dispatch exactly one control action,
proving container routing and overlap resolution in addition to geometry. When
that front sibling becomes disabled, it leaves hit testing and the same point
routes to the enabled sibling behind it instead of becoming a dead touch zone.

Hardware-keyboard and switch navigation use the platform focus engine.
`Pressable` participates in directional focus on Android without stealing touch
focus and renders the system default focus highlight. `PamPressButton` uses the
adaptive UIKit focus halo. Disabled controls are removed from both focus paths,
so the visible indicator and operability remain synchronized.

CI preserves Android connected-test XML/HTML for API 26 and 36 and the complete
UIKit simulator `.xcresult` for seven days. PAM Native releases depend on that
source-contract workflow, so a failed mapping test blocks publication while its
native diagnostic bundle remains available for review.

After both native jobs pass, CI produces
`pam-native-accessibility-evidence.json`, verifies it again from the downloaded
reports, and retains it for 30 days. Tagged releases publish and attest that
compact evidence file. It records the tested Git SHA, byte count and SHA-256 of
each source report, plus these sequential integer enums:

- environment: Android API 26 = `1`, Android API 36 = `2`, iOS Simulator = `3`;
- platform: Android = `1`, iOS = `2`;
- check: semantic role/state/value = `1`, bounded custom action = `2`,
  reduced-motion navigation commit = `3`, bounded system text scaling = `4`,
  semantic text-color transport = `5`, platform-minimum touch target = `6`,
  visible keyboard focus = `7`;
- result: passed = `1`, failed = `2` (failed input never produces evidence).

The producer rejects missing, duplicated, skipped, or failed Android checks,
missing or failed UIKit checks, duplicate/missing environments, symlink inputs,
oversized reports, invalid revisions, and stale evidence. Its public JSON
contract is `scripts/accessibility-evidence.schema.json`; the raw seven-day
artifacts remain the detailed diagnostic source behind the 30-day summary.

### Custom screen-reader actions

Expose a short alternative to swipe, drag, context-menu, or another complex
gesture with localized actions. TalkBack publishes them in its actions menu;
VoiceOver publishes them through the actions rotor. The handler receives the
stable action name as its event payload.

```php
use Pam\Native\AccessibilityAction;

$message->accessibilityActions(
    new AccessibilityAction('reply', 'Reply'),
    new AccessibilityAction('archive', 'Archive'),
)->onAccessibilityAction(function (string $action): void {
    $this->performMessageAction($action);
});
```

Single-file components accept the same contract through a bound array:

```xml
<MessageRow
    :accessibilityActions="[
        ['name' => 'reply', 'label' => 'Reply'],
        ['name' => 'archive', 'label' => 'Archive'],
    ]"
    on:accessibilityAction="performMessageAction"
/>
```

Names are stable lowercase identifiers; labels are localized user-facing text.
Each element accepts at most eight unique actions. PAM validates the PHP input
and independently bounds and validates the native payload before exposing it.
See the official [Android custom accessibility action](https://developer.android.com/reference/android/view/accessibility/AccessibilityNodeInfo.AccessibilityAction)
and [Apple `UIAccessibilityCustomAction`](https://developer.apple.com/documentation/uikit/uiaccessibilitycustomaction)
contracts for platform behavior.

### Sliders, containers and live regions

- An `accessibilityRole="adjustable"` node with an `on:accessibilityAction`
  handler receives `increment` and `decrement` from VoiceOver's swipe up/down
  and TalkBack's slider gestures (scroll forward/backward) without declaring
  them in `accessibilityActions`. Expose the position with
  `accessibilityValueMin/Max/Now` or `accessibilityValueText`.
- A `Pressable`/`GestureDetector` is one screen-reader element by default, as
  in React Native; `role` generic reads as a button. Use `accessible="false"`
  to expose its children separately (nested buttons inside a labelled row).
- Container roles (`alert`, `menu`, `menubar`, `radiogroup`, `tablist`,
  `toolbar`, `grid`, `list`) on a `View`/`Row`/`Column` keep their children
  reachable: iOS sets `accessibilityContainerType` (`list` or `semanticGroup`)
  instead of turning the container into one element. A `header`, `text`,
  `listitem` or `summary` container without `accessibilityLabel` also leaves
  its children reachable.
- `accessibilityLiveRegion="polite"` (queued) or `"assertive"` (interrupts):
  Android uses the platform live region; iOS posts a VoiceOver announcement
  of the region's label, or of its visible text, when it appears with content
  or that content changes.
- `AccessibilityCheckedState::None` (`accessibilityCheckedState="none"`, `0`)
  is the same as leaving the state out.
- An accessibility attribute no renderer applies on a native tag (React
  Native's `accessibilityElementsHidden`, `accessibilityState`, `aria-*`, or a
  typo) is `PAM2302`: a warning in development, an error in strict and release
  builds. Use `importantForAccessibility="no-hide-descendants"` to hide a
  decorative subtree.

## Register components

Register one or more source directories before running the root component:

```php
use App\Screens\Home;
use Pam\Native\App;

require __DIR__.'/vendor/autoload.php';

App::components(__DIR__.'/src', __DIR__.'/.pam-native/components');
App::run(App::make(Home::class, ['userName' => 'Taylor']));
```

Discovery recursively compiles `*.pam` and legacy `*.pam.php` files. PHP code and templates
are cached separately, while all expressions are parsed by PAM's restricted
expression engine. Templates never use `eval` and cannot call global PHP
functions.

The cache directory is created only when a component compiles; a release
bundle served by its prebuilt pack never writes it. A cache path that cannot be
written (the read-only iOS app bundle) falls back to a per-build directory
under `$HOME/Library/Caches/pam-native/components` (or `PAM_NATIVE_STATE_DIR`,
or the system temporary directory).

## Single-file component

```php
<?php

declare(strict_types=1);

namespace App\Components;

use Pam\Native\Attributes\State;
use Pam\Native\Component;

final class ProfileCard extends Component
{
    #[State]
    public bool $following = false;

    public function __construct(
        public string $name,
        public ?string $subtitle = null,
        public bool $elevated = false,
    ) {
    }

    public function toggleFollowing(): void
    {
        $this->following = !$this->following;
        $this->emit('changed', $this->following);
    }
}
?>

<template>
    <Column :class="['card', 'p-4', 'elevation-2' => $elevated]">
        <Row class="items-center justify-between">
            <Column>
                <Text>{{ $name }}</Text>
                <Text p-if="$subtitle" class="text-muted">
                    {{ $subtitle }}
                </Text>
            </Column>

            <Slot name="action" />
        </Row>

        <Button @press="toggleFollowing">
            {{ $following ? 'Following' : 'Follow' }}
        </Button>

        <Slot />
    </Column>
</template>
```

Constructor-promoted public properties are component props. Required
parameters are required props; PHP defaults define optional props. PAM updates
mutable public props on stable child instances. A changed private or readonly
constructor prop intentionally remounts the child instead of mutating it.

Props belong to the component only. A prop named like an element attribute
(`width`, `visible`, `translationX`, `maxWidth`, `top`...) is not also applied
to the component's root element; bind it in the template where it should
apply (`<Column :width="$width">`). `key`, `class` and events still reach the
root.

## Composition

Any discovered class can be used by its short class name:

```xml
<ProfileCard
    :name="$user->name"
    subtitle="PAM developer"
    :elevated="true"
    @changed="followingChanged"
>
    <template #action>
        <Button @press="openProfile">Open</Button>
    </template>

    <Text>Default slot content</Text>
</ProfileCard>
```

The template syntax includes:

- `{{ expression }}` interpolation;
- `:prop="expression"` and `:class="expression"` bindings;
- `@press="method"` native events and `@event="method"` component events;
- `bind:value="$property"` and `bind:checked="$property"` two-way bindings,
  and `p-model="$property"` on inputs, switches and components (below);
- `p-if`, `p-else-if`, and `p-else`;
- `p-for="$item in $items"` for arrays and `Traversable` values;
- `p-for="$number in $count"` for one-based repetition from `1` to `$count`;
- `<Slot />`, `<Slot name="..."/>`, and `<template #name>`;
- `key` for stable identity in repeated or reordered children.

Expressions support component properties, local loop values, public component
methods, arrays, comparisons, boolean operators, ternaries, and
right-associative null coalescing with `??`. Business logic stays in PHP
methods rather than in markup.

An integer `p-for` source repeats the element that many times and exposes the
current one-based number. Zero and negative integers render nothing:

```xml
<Column p-for="$number in $count" :key="$number">
    <Text>Item {{ $number }}</Text>
    <Text>Any subtree can be repeated.</Text>
</Column>
```

`p-for` syntax is validated while the component template is compiled. Invalid
indexed forms such as `$item, $index in $items` fail the build; use the loop
value itself, enrich the presented item with an integer index, or use an integer
source when an explicit one-based number is needed.

`GestureDetector` must resolve to exactly one native child for every state.
Wrap layered content in a `View`, or use a complete `p-if`/`p-else-if`/`p-else`
chain when the child type changes. The compiler rejects zero-child and
multi-child detector trees before they reach a device.

Legacy Vue-prefixed condition/repetition directives remain accepted temporarily when
migrating existing components. They are deprecated aliases; new code and
editor metadata use the distinctive `p-*` PAM directives.

A component still declares one root in source, but that root may use `p-if`.
When its condition is false, PAM emits an inert invisible placeholder that
consumes no flex space. Multiple rendered roots remain an error.

### Two-way binding with `p-model`

`p-model` works on components the way `v-model` works in Vue. The parent
writes:

```xml
<EmailField p-model="$email" />
<EmailField p-model="$form->email" />   <!-- one level into an object -->
```

and the component receives the value as its `modelValue` prop and sends
changes back by emitting `model`:

```php
#[Tag('email-field')]
#[Event('model', 'string')]
final class EmailField extends Component
{
    public function __construct(
        #[Prop(immutable: false)] public string $modelValue = '',
    ) {
    }

    #[Action]
    public function input(string $value): void
    {
        $this->modelValue = $value;
        $this->emit('model', $value);
    }
}
```

The written value is cast to the bound property's scalar type (`int`,
`float`, `string`, `bool`). On a `Pam\Native\Forms\NativeForm` the field is
set through `set()`, which marks it dirty and touched and clears its error.
An explicit `@model` listener still runs after the write.

### Events on components

A component declares its events with `#[Event(name, payload)]`; the payload is
a class name or a scalar type (`'string'`, `'int'`, `'float'`, `'bool'`,
`'array'`, `'mixed'`, `'null'`). Listen with `@change="method"` or
`on:change="method"`: both spellings reach the component event. An `on:` name
the component does not declare keeps its native meaning on the component's
root element.

### Expressions

Template expressions read component properties, loop values, array keys and
object properties (`$form->email`), call public methods of the component
(`error('email')`), and support comparisons, `&&`/`||`, ternaries, `??` and
string concatenation with `.` (`'Hello '.$name`; `+` is arithmetic only, as in
PHP). They cannot call methods on other objects (`$form->error('email')`,
`f($x)->g()`): templates only run the component's own public API, so wrap the
call in a component method.

## Native scoped CSS

A component may place one `<style scoped>` block after `</template>`. PAM
compiles this native-safe CSS subset into typed element properties when it
compiles the component. No CSS parser, WebView, selector engine, or style
recalculation exists in the application runtime.

Shared tokens, typography, tag defaults, and reusable classes belong in the
conventional application stylesheet `src/app.css`. PAM prepends it to every
component automatically:

```css
/* src/app.css */
:root {
    --ink-muted: #5C5C55;
}

@font-face {
    font-family: "Space Grotesk";
    src: url("asset://assets/fonts/SpaceGrotesk-Regular.ttf");
    font-weight: 400;
}

Text {
    font-family: "Space Grotesk";
}
```

`src/app.css` may itself use relative `@import` statements to split tokens,
fonts, and components into smaller files. Imports are expanded from the CSS
file that declares them when the component is compiled. They may be nested,
must stay inside the nearest Composer project, and participate in cache
invalidation. No stylesheet or selector engine is shipped in the app.

```php
<template>
    <Column class="profile">
        <Text class="profile-name">{{ $name }}</Text>
        <Text p-if="$bio !== ''" class="profile-bio">{{ $bio }}</Text>
    </Column>
</template>

<style scoped>
    .profile {
        padding: 0 16px;
        margin-top: 9px;
    }

    .profile-name {
        font-weight: 700;
        font-size: 15px;
    }

    .profile-bio {
        margin-top: 1px;
        color: var(--ink-muted);
        font-weight: 400;
        font-size: 13.5px;
        line-height: 18px;
    }
</style>
```

Here `--ink-muted`, the font faces, and the default `Text` family are declared
once in `src/app.css`. The local component sheet stays focused on its semantic
layout and overrides global rules when necessary.

The cascade is deterministic and follows useful CSS specificity: tag rules are
the base, matching class rules win over tags and follow stylesheet source
order, and an authored PAM attribute wins last. Reordering `class="card
selected"` to `class="selected card"` never changes the result. Both `class`
and `:class` participate. Component styles are isolated and cannot leak into a
child component's template.

Text color, font family/size/weight/style, letter spacing, line height,
alignment, and case inherit through `Column`, `Row`, and other native layout
containers, including across nested `.pam.php` component templates. Inherited
CSS travels as private render context and never becomes a constructor prop or
component variant; typed components therefore receive only attributes authored
on their tag. A child that changes only `font-weight` keeps the inherited
logical family and resolves the matching packaged `@font-face`.
Before the first native mount, the C layout engine reads each selected TTF
or OTF face directly from the extracted application assets and caches its
normalized glyph advances. Intrinsic widths, wrapping, accessibility font
scaling, and flex centering therefore use the metrics of the font Android and
iOS actually render. PAM retains a half-point subpixel guard around the ideal
advance sum because platform hinting can round a native text run fractionally
wider; this keeps the native widget's wrapping decision consistent with the
height reserved by the engine. A missing or unsupported face falls back to PAM's
allocation-free generic estimator; layout never waits for a native measurement
round trip and does not visibly correct itself after mount.
Android converts retained logical frames to physical pixels by rounding their
absolute start and end edges, then deriving width and height from those edges.
This preserves a shared physical center for icon-and-text controls at
fractional densities and guarantees that adjacent flex siblings meet on the
same rounded boundary.
`SafeAreaView` resolves stable Android system-bar and display-cutout insets
against the actual screen-space bounds of each safe-area view. A classic
decor-fitted view receives no duplicate padding, an edge-to-edge view receives
the full overlapping inset, and nested, mixed or bottom-bar layouts receive
only the edges they physically overlap. Transient gesture/button bars and
rotation therefore do not move interactive content underneath system chrome.
Absolute descendants hosted through layout-only rows or columns use the
materialized safe-area parent's measured content box after native padding is
applied. Their authored size and bottom/right offsets therefore remain intact
above persistent app bars on gesture and three-button Android navigation.
Conservative auto-width text frames follow the relevant flex alignment axis:
`align-items`/`align-self` in columns and `justify-content` in rows. Explicitly
sized or growing text keeps normal start alignment unless `text-align` is
authored. `text-align` accepts the familiar CSS values `left`, `center`, and
`right`, plus the logical aliases `start` and `end`.

### Input candidate implementation notes

The September 2026 candidate adds the following reusable input behavior. These
notes describe candidate source and scoped tests, not a published release or
complete cross-platform UI approval.

| Capability | Candidate behavior and remaining verification |
| --- | --- |
| Decimal entry on Android | Accepts negative decimals; Number/Numeric remain digit-only. Native acceptance and showcase lower-bound confirmation passed. |
| Normalized controlled text on Android | Preserves active editing, applies deferred normalization on blur and invalidates it on newer typing. Scoped cursor/isolation tests passed. |
| iOS keyboard and text traits | Applies keyboardType/inputMode, secure entry, autocorrection and capitalization. UIKit mapping/reset tests passed. |
| iOS read-only | Blocks mutation without disabling the field. UIKit regression passed; real selection/copy gestures remain to verify. |
| iOS maximum length | Bounds paste without splitting Unicode characters and applies the limit after composition. UIKit regression passed; real multilingual IME sessions remain to verify. |
| iOS autofill and action key | Maps standard hints and platform key glyphs. UIKit mapping tests passed; OS suggestions and complete form flows remain to verify. |
| iOS submit lifecycle | Current-text payload and Submit/BlurAndSubmit fixes are in candidate validation. Do not treat a key-label test as evidence of event delivery. |

The iOS single-line implementation does not provide full multiline editing.
`Newline` must not silently become Submit; a multiline native editor still needs
its own implementation and interaction validation. Platform autofill hints are
requests to the operating system, not guarantees that suggestions will appear.

See [input runtime evidence](input-runtime-fixes-2026-09-14.md) for revisions and
the exact scope of the existing checks.

`Input keyboardType` accepts the concise PAM values `text`, `email`, `number`,
`phone`, `decimal`, and `url`. React Native-compatible aliases are also valid:
`default`, `email-address`, `number-pad`, `numeric`, `phone-pad`,
`decimal-pad`, `ascii-capable`, `ascii-capable-number-pad`,
`numbers-and-punctuation`, `name-phone-pad`, `twitter`, `web-search`, and
`visible-password`.
On Android, `autoFocus="true"` focuses inputs added by a reactive render and
explicitly requests the software keyboard once the view and window are ready.
Retained inputs under conditionally visible ancestors retry autofocus when that
ancestor becomes visible, including subtrees controlled by `p-if`.
Set `showSoftInputOnFocus="false"` when focus is required without opening the
keyboard.

`pam-native-format` removes an empty `<style scoped>` block automatically, so
components that rely only on `src/app.css` keep no placeholder markup.

Template expressions support safe numeric arithmetic with conventional
precedence: `+`, `-`, `*`, `/`, integer `%`, and parentheses. For example,
`:height="72 + $bottomSpacing"` stays typed and is evaluated without `eval`.
PHP `.` concatenation accepts scalar, null, and `Stringable` operands, so
`'@'.$username` is valid without allowing array-to-string warnings. PHP `??`
returns the first present non-null value and safely handles missing nested
array or property paths. Templates may compose the pure helpers `trim`,
`ltrim`, `rtrim`, `strlen`, `mb_strlen`, `substr`, `mb_substr`, `strtolower`,
`strtoupper`, `mb_strtolower`, `mb_strtoupper`, `count`, and `in_array`.
Every other bare PHP function remains unavailable; application behavior stays
in public component methods and expressions never use `eval`.

Supported CSS covers PAM's common native layout and paint contracts:

- dimensions, min/max dimensions, `aspect-ratio`, position edges and `z-index`;
- `flex`, growth/shrink/direction, native `flex-wrap`, `gap`, independent
  `column-gap`/`row-gap`, alignment and justification;
- padding and margin edges, standard one-to-four-value shorthands, and
  `padding-inline/block` plus `margin-inline/block`;
- `inset`, `inset-inline/block`, individual position edges, `transform`
  (`translateX/Y`, `scale/X/Y`, and `rotate`), and compositor
  `translation-x/y`;
- border width/color/radii/style plus `border` and directional
  `border-top/right/bottom/left` `<width> solid <color>` shorthands, including
  `border: none`;
- background colors (including `background: none`), text color, percentage or
  numeric opacity, `box-shadow`, elevation, overflow and visibility;
  on Android an opacity is applied to each draw of the subtree like React
  Native (`needsOffscreenAlphaCompositing="true"` flattens it into one layer);
- font family stacks, size/weight/style, letter/line spacing, text alignment,
  decoration and case;
- `object-fit`, `box-sizing: border-box`, and `aspect-ratio: 16 / 9`.

`aspect-ratio` follows Yoga's rules: in a flex container the main size comes
from the cross size (authored, or the stretched line) and is bounded by the
main-axis min/max, then the cross size is derived from that bounded main size
and bounded by its own min/max. A `width: 100%; max-height: 100%;
aspect-ratio: 9 / 16` box therefore narrows, keeping its ratio, when its
parent gets shorter (for example above the keyboard).

Plain numbers and `px`, `dp`, or `pt` all represent PAM logical points. `rem`
uses a stable native root of 16 logical points.
Percentages are supported for width, height, max-width, and max-height.
Intrinsic flex measurement applies `min-width` and `min-height` before sizing
and placing each line, including `flex-wrap` rows, so auto-sized controls keep
the same logical minimum on every device density.
`align-items: baseline` and `align-self: baseline` are supported in templates
and scoped CSS, along with typed `Align::Baseline` and the `items-baseline`
utility. The `justify-start`, `justify-center`, `justify-end`, `justify-between`,
`justify-around`, and `justify-evenly` utilities set `justify-content`. Horizontal flex rows align text and input baselines; wrapped rows
resolve the baseline independently per line. On a vertical flex axis,
`baseline` follows the cross-axis start edge as defined by the native fallback.
They are also supported for absolute `left`, `top`, `right`, and `bottom`
offsets. `border-radius` accepts the standard one-to-four circular-radius
shorthand; elliptical slash syntax is intentionally rejected.
An absolutely positioned child with both insets on an axis left as `auto`
keeps its CSS flex static position: the parent's `justify-content` controls
the main axis and `align-items` or the child's `align-self` controls the cross
axis. This centers tab indicators and layered logos without calculating
device-specific offsets.
Directional border colors are accepted for familiar CSS authoring; Android
and iOS currently paint one shared native border color, so the last authored
directional color applies to every edge.
`border-style` accepts `solid`, `dashed`, and `dotted`. Patterned styles apply
to uniform borders and preserve the authored width, color, and corner radius;
directional per-edge widths continue to use solid native edge painting.
`box-shadow` accepts one native shadow in standard CSS order:
`x-offset y-offset [blur-radius] [spread-radius] [color]`, or `none`.
Multiple comma-separated shadows and inset shadows are rejected explicitly.
`StatusBar` templates accept both PAM's `color`/`appearance` names and the
familiar `backgroundColor`/`barStyle` aliases, including `animated` and
`translucent`.
Android resolves those properties from the active retained stack route; hidden
routes no longer override the system UI of the visible screen.
On Android 15 and newer, the active `StatusBar` color also remains authoritative
when it differs from the root view background and when either value changes in
the same render commit. PAM paints that color over exactly the status-bar safe
inset in the edge-to-edge host; the screen root cannot bleed through the system
icon surface, and application content below the inset remains untouched.
`appearance="dark"` requests dark system icons on every supported Android
version, including Android 15 and newer where edge-to-edge is enforced by the
platform. Use it over a light status-bar background; `appearance="light"`
keeps light icons for dark backgrounds.
On iOS, `barStyle` (`light-content`/`dark-content`), `hidden` and `animated`
drive the status bar like React Native (`backgroundColor` and `translucent`
are Android-only): the active `StatusBar` nodes of the visible route and open
modals stack in mount order, the latest winning, and the PAM controllers
report the result through `preferredStatusBarStyle`/`prefersStatusBarHidden`.
The screen's own background shows behind the bar, as in React Native. An app
that wants Android's opaque band on iOS too sets the Info.plist key
`PamStatusBarPaintsBackground` to YES: the opaque `backgroundColor` then
paints the top safe-area inset above the content.
With `UIViewControllerBasedStatusBarAppearance` NO in Info.plist the
application-level status bar is used instead.
Set `navigationBarHidden="true"` to enter Android immersive navigation mode
without hiding the status bar. System navigation remains transiently available
with an edge swipe, and the bottom safe-area inset updates after the bar hides
so application chrome does not retain an empty system-navigation strip.

Interactive templates accept either `enabled` or the familiar inverse
`disabled` attribute, including bound expressions. Disabled native controls
stop pointer activation and expose the disabled state to platform
accessibility services.

CSS custom properties are declared in `:root`, may reference one another, and
support nested fallbacks such as `var(--brand, var(--fallback, rebeccapurple))`.
Unknown variables without a fallback, cycles, and excessive expansion depth
fail compilation instead of producing a device-only visual error.

Stylesheet colors use web ordering and support the complete CSS named-color
set, `transparent`, `#RGB`, `#RGBA`, `#RRGGBB`, `#RRGGBBAA`, comma or
space-separated `rgb()`/`rgba()`, and `hsl()`/`hsla()` with alpha. They compile
directly to the protocol's ARGB integer:

```css
.glass {
    color: rgb(255 255 255 / 92%);
    background-color: #FFFFFF29;
    border: 1px solid hsl(140deg 45% 35% / 35%);
}
```

For backward compatibility, an eight-digit color written directly as a PAM
attribute remains `#AARRGGBB`. Use a stylesheet for CSS `#RRGGBBAA`; direct
attributes also accept named colors, `transparent`, `#RGB`, `#RGBA`, and CSS
color functions.
`:root` is reserved for component-local `--custom-properties`. Selectors are a
native tag, `.class`, or a comma-separated combination of those forms.
Packaged fonts use compile-time `@font-face` declarations with one safe
`url(asset://…ttf|otf)` source plus numeric `font-weight` and optional
`font-style`; the selected asset becomes the native `fontFamily` property
before rendering.
All `asset://` URLs are relative to the PAM project root. For example,
`asset://assets/brand.png` and
`url(asset://assets/fonts/Brand-Regular.ttf)` address files under the
project's `assets/` directory; never add the runtime's internal `pam/` bundle
prefix yourself.
Unsupported web-only properties such as `box-shadow`, nested selectors, media
queries, descendant selectors, and unknown variables fail the build instead of
silently producing a different native layout.

Press feedback is native and can combine opacity with a bounded scale while
preserving the element's authored transform:

```xml
<Pressable pressedOpacity="0.9" pressedScale="0.92" on:press="send">
    <AppIcon name="send" />
</Pressable>
```

The equivalent fluent API is
`Pressable::make($content)->pressedOpacity(0.9)->pressedScale(0.92)`.
Decorative descendants such as `Image`, `Text`, and icon components do not
become native touch targets merely because they render ripple styling. Unless
they declare their own event handler, a pointer anywhere inside them continues
to the enclosing `Pressable`.

Rounded clipping uses the platform compositor rather than a browser mask:

```xml
<Pressable class="avatar">
    <Image class="avatar-image" :source="$avatar" />
</Pressable>

<style scoped>
    .avatar,
    .avatar-image {
        width: 38px;
        height: 38px;
    }

    .avatar {
        overflow: hidden;
        border-radius: 19px;
    }
</style>
```

On Android, PAM retains and reuses a native rounded clip path until the bounds
or radii change. On iOS, the same property maps to the view layer's bounds
mask. Removing `overflow: hidden` restores visible overflow dynamically.

Inline properties remain useful for dynamic values and isolated exceptions:

```xml
<Text class="title" :textColor="$selected ? '#1B7A4E' : '#5C5C55'">
    {{ $label }}
</Text>
```

## Portals (render outside the parent tree)

`<Portal>` renders its children in a `<PortalHost>` instead of in place, in the
same window (React Native `@gorhom/portal`). Use it for menus, reaction bars,
tooltips or a lifted copy of a message that must draw above the whole screen
without a `Modal`: no new window opens, so a finger that started a long press
keeps streaming to the gesture that opened the overlay.

```html
<View class="chat-screen">
    <ChatTimeline />                 <!-- may open portals -->
    <PortalHost />                   <!-- last child: draws above its siblings -->
</View>

<!-- inside a message row component -->
<Portal p-if="$menuOpen" name="message-menu">
    <MessageMenu :top="$anchorY" />
</Portal>
```

PHP builders: `Portal::make('message-menu', ...$children)`,
`Portal::to('sheet', 'picker', ...$children)` and `Portal::host('screen')`.

- The host is a full-size, `pointerEvents: box-none` layer over its parent:
  touches outside the portal content reach the screen below.
- A portal lives while its component keeps rendering it. A re-render without
  it, or the component's unmount, removes it; a memoized component keeps it.
- Place the host after the components that open portals. A portal opened by a
  component rendered after its host is drawn by one extra render pass in the
  same frame.
- Anchor content with `ViewRef::of($ref)->measureInWindow()` (window
  coordinates); the host normally covers the window.
- Pure PHP composition: Android and iOS render the content like any other
  view.

## Modal presentation sizing

On Android, a `StatusBar` rendered inside an active `Modal` configures the
modal dialog window as well as the host activity. Full-screen modal content can
therefore declare its own background color, light/dark icon appearance,
visibility and translucency without inheriting the dialog theme's defaults.
The modal's navigation bar follows the app's light/dark appearance like React
Native's Modal instead of the dialog theme's black bar: a
`navigationBarTranslucent` (edge-to-edge) modal gets a transparent,
system-scrimmed bar with icons for the app's theme, a fitted modal the app's
window background, and `navigationBarHidden` hides it.

`ModalPresentation::Dialog` preserves the intrinsic width and height authored
on its single content card and centers that card over the native backdrop. Use
an explicit card width (and optional maximum width) plus intrinsic content
height for compact confirmations. Dialog presentation does not turn the card
into a full-screen page. Percentage widths are resolved against the modal
viewport before vertical intrinsic measurement, so wrapped copy and action rows
produce the same compact centered card on Android and iOS. Explicit height,
minimum/maximum constraints and edge-pinned portal content remain authoritative.
A growing child (`flex: 1` / `flex-grow`), React Native's modal root such as a
full-window backdrop or `KeyboardAvoidingView`, fills the dialog window like a
React Native `Modal`'s content (width stretched, height grown), so it needs no
`width: 100%`; explicit sizes and min/max constraints still apply to it.

`ModalPresentation::FullScreen` continues to fill the available window, while
`ModalPresentation::Sheet` fills the width and uses its selected snap-point
height. Choose the presentation from the intended interaction instead of
compensating with platform-specific inner padding.

```php
Modal::make(
    Column::make(/* title, copy and actions */)->width(320),
    presentation: ModalPresentation::Dialog,
);
```

Android contact reads likewise treat `offset: 0` as the first provider row;
subsequent offsets start exactly at the requested contact. This makes the
default `Contacts::all()` call and explicit paginated reads use the same
zero-based contract on Android and iOS.

## SMS drafts

`Sms` ships with `pushinbr/pam-native-contacts`. From 0.3.0 the composer is
the plugin's `sms` option: the app adds `"plugins": {"contacts": {"sms": true}}`
to `pam-native.json`. Without it, App Review sees no messaging code (guideline
2.5.19), `Sms::isAvailable()` answers `false` and `Sms::compose()` fails with a
message that names the option.

Use `Sms::isAvailable()` before presenting an invite action when the product
requires an SMS app. `Sms::compose()` opens the platform composer with the
recipients and body already filled; it never sends a message automatically.

```php
use Pam\Native\Contacts\Sms;

Sms::isAvailable(function (bool $available): void {
    if (!$available) {
        return;
    }

    Sms::compose(
        ['+5511999990000'],
        'Vem conversar comigo no Zé Chat!',
    );
});
```

Android uses an `ACTION_SENDTO` intent constrained to the `smsto:` scheme, so
the chooser cannot offer unrelated share targets. iOS presents
`MFMessageComposeViewController`. Applications should provide an unavailable
state because emulators, tablets and devices without a configured messaging
service can legitimately return `false`.

## Declarative scroll views

`ScrollView` accepts one or many direct children in `.pam.php` templates. PAM
builds a native `Row` content container when `horizontal` is true and a native
`Column` otherwise. This preserves the natural size of compact items instead
of stretching a lone child to the viewport and lets `p-for` or conditional
branches render any number of children safely:

```xml
<ScrollView horizontal="true" showsHorizontalScrollIndicator="false">
    <Pressable
        p-for="$story in $stories"
        :key="$story->id"
        width="66"
    >
        <Image :source="$story->avatar" width="66" height="66" />
        <Text>{{ $story->name }}</Text>
    </Pressable>
</ScrollView>
```

Without a height or `flex`, a vertical `ScrollView` is as tall as its
content and shrinks (`flexShrink: 1` by default, like React Native) to the
space its parent has left: in a sheet or dialog that fits its content it ends
up `min(content, available)`, so a footer below it stays visible. Give it
`flex: 1` to fill the remaining space instead.

The explicit PHP API remains intentionally lower-level:
`Scroll::make($content)` receives exactly one content element. Use a `Row` or
`Column` yourself when authoring an imperative element tree.

Declarative scroll views accept `decelerationRate="normal"` (`0.985`) and
`decelerationRate="fast"` (`0.9`) aliases as well as numeric values from `0`
through `1`. Numeric values outside that range are clamped before encoding.

Observed logical offsets can be restored without controlling the scroll on
every render:

```xml
<ScrollView
    anchorToEnd="true"
    :scrollTargetOffset="$savedOffset"
    scrollTargetAlignment="center"
    :scrollRequest="$restoreGeneration"
>
    <!-- timeline -->
</ScrollView>
```

`scrollRequest` is tokenized and runs only when its value changes. A non-empty
`scrollTargetTestId` has priority, a non-negative `scrollTargetOffset` restores
that logical offset, and omitting both targets preserves the scroll-to-end
behavior. The same request and target properties work on `VirtualizedList`,
`VirtualGrid`, and `SectionList`; virtual lists resolve offscreen targets from
their retained layout frames before asking the platform list to scroll.
`scrollTargetAlignment` accepts `start` (default), `center`, or `end` and aligns
the identified descendant within the visible viewport on both axes and both
platforms. Edge targets are clamped to the available scroll range.

A request always lands exactly on its target: a fling or deceleration still
running is stopped first (before 1.41.0 an Android fling kept moving after the
jump, so a "scroll to top" stopped about 40 px short). Add
`scrollAnimated="true"` (or `scrollRequest(..., animated: true)`) on
`ScrollView`, `FlatList`, `SectionList` and `VirtualizedList` to glide there
instead; virtual lists then snap exactly onto the target once the glide
settles, unless a finger took over. iOS lists now jump by default too
(they used to animate every request).

#### Native scrolling guarantees of long lists

Any `VirtualizedList`, `VirtualGrid` or `SectionList` (chat, feed, comments)
scrolls natively; no app code is needed for these (Android and iOS):

- **No PHP during a drag or fling.** Scrolling runs on the platform list. PHP
  hears only the phases an app binds (`scrollBeginDrag`, `scrollEndDrag`,
  `momentumScrollEnd`, `endReached`, at most a few per gesture); a phase
  handler marked `#[PureHandler]` that changes nothing commits no frame. Bind
  `on:scroll` (per frame, coalesced to one event per frame) only when the
  position itself is rendered.
- **Pages are incremental patches.** Rows prepended, appended or slid through
  a window are one patch frame with only the rows that join and leave; full
  frames happen only when a screen mounts.
- **Anchored inserts.** Rows inserted or removed above the viewport (an older
  page, a sliding window) keep the first visible row at its exact pixel
  offset. Rows prepended right below a leading row that is on screen (a
  header, a "loading older" row) go above the viewport too: the first row
  after them keeps its offset. A row re-measured at rest (an image, a link
  preview or reactions arriving) keeps the first fully visible row at its
  offset, even when the partly hidden top row grew (RecyclerView kept that
  row's top and pushed every row on screen); a list resting at its end with
  `followEndOnResize` keeps following the end. A list opened at its start
  (no `initialScrollIndex`) that the reader has not scrolled yet stays at
  offset 0 instead, like a React Native FlatList: rows landing above or
  right under its first rows (the API page after a cached one) or
  re-measuring show from the top. Windowing code must not "anchor" with a
  scroll request.
- **The user's gesture wins.** A `scrollRequest` committed while the user's
  own drag or fling moves the list is dropped, so it neither cuts the fling
  nor snaps the list once it settles. The exception is a request the user
  asked for: one committed after a press, long press or submit made since the
  gesture began (a send button, a "jump to latest" button) runs at once.
  Inserts during a fling do not stop it.
- **Pages arrive ahead of a fling.** `endReached` fires when the rows left
  are within `endReachedThreshold` screens (RN semantics, up to 10) plus the
  rows a running fling still projects to travel (the platform spline), so a
  fling toward the end asks for the next page early instead of resting at a
  temporary end (Android; iOS uses UIScrollView's projected target).
- **One window move per fling.** A `windowSize` list asks for the rows a
  released fling sweeps and the screen it lands on (the platform spline) in
  one request, built in one frame; nothing is released while it moves, and
  rows behind go with the next move that builds rows. Rows a commit changes
  while bound off screen build their views within the per-frame mount budget,
  always before they are drawn; an insert that lands mid-fling is checked
  before the next draw so the rows on screen never jump (Android; iOS
  sends the same one request per fling from UIScrollView's projected target).
- **Visibility settles with the fling.** A `p-intersect` inside the list
  (an autoplay sensor, an impression) does not report the edges a fling
  sweeps past: it reports once the list rests, with the visibility it rests
  at (Android). Under a finger, edges stay live; detaching reports `false`.
- **String rows are packed once.** `FlatList::make($rows)`, `NativeList::make($rows)`, `SectionList::make($sections)`
  and the legacy `VirtualizedList::make($rows)` reuse the packed rows of the
  previous render when they get the same array again, so a component that
  re-renders on every state change (a timer, a status text next to the list)
  does not validate and pack 10,000 rows each time. Keep the rows in a
  property (`$this->rows ??= ...`) rather than building a new array in
  `render()`: an equal new array is compared item by item, a changed one is
  packed again.
- **String rows are native rows.** Those lists send their strings, not one
  node per row: Android binds them in a RecyclerView adapter, iOS places a
  recycled label per row on screen (plus `prefetch` rows, at least half a
  screen, on each side) at `rowHeight` points each, so 10,000 rows cost one
  screen of views on both. On iOS a string row is at most 2,000 points long
  (more than any screen side), and filtering a list scrolled past its new
  end lands it on that end.

Covered by `packages/native/tests/list_native_scroll.php`,
`packages/native/tests/list_window_size.php` and the Android
`PamListNativeScrollInstrumentedTest` / `PamListFlingWindowInstrumentedTest` / `PamHeadInsertAnchorTest` /
`PamIntersectionObserverInstrumentedTest`; iOS `PamListNativeScrollTests` and
`PamStringRowsTests`.

To measure a list on a device (debug builds), enable the motion trace with
`adb shell setprop log.tag.PamListTrace DEBUG` and reopen the screen: every
drawn frame logs `dy` (how far the rows on screen moved, median over rows
present in both frames by stable id), `common`, `shown`, the scroll
`state`, the first row on screen (`above`, rows above the viewport) and the
row `count`; a frame where rows join or leave logs even when nothing moved,
so the arrival of a page and how much is loaded ahead show too. A jump, a snap at the end of a fling or a content swap (`dy=swap`)
shows exactly, without a screen recording; inserts that stay anchored log
`dy=0`.

### Taps while the keyboard is open (`keyboardShouldPersistTaps`)

`keyboardShouldPersistTaps` on `ScrollView`, `FlatList`, `SectionList` and
`VirtualizedList` follows React Native. It decides what a tap inside the
scroll view does while the soft keyboard is visible:

| Value | Tap while the keyboard is visible |
| --- | --- |
| `never` / `false` | Dismisses the keyboard (clears focus) and is consumed: children do not get the press. |
| `handled` | Reaches the children; if no child handles it (pressable, button, switch, input…), the keyboard is dismissed. |
| `always` / `true` | Never dismisses the keyboard. |

```html
<FlatList :items="$results" keyboardShouldPersistTaps="handled">…</FlatList>
```

```php
Scroll::make($form)->keyboardShouldPersistTaps(KeyboardPersistTaps::Handled);
FlatList::make($items)->keyboardShouldPersistTaps(true); // always
```

Without the attribute, PAM keeps its historical behaviour: a tap never
dismisses the keyboard, i.e. like `always` (React Native's default is
`never`, so set `never` explicitly for that parity). A tap on a text input
always passes through so it can move focus. Drags still scroll in every mode;
`keyboardDismissMode` (`on-drag`) is independent. Nothing is installed when
the attribute is absent or `always`: Android tracks the tap in the container's
touch dispatch (in `never` the release reaches children as a cancel, so press
feedback may flash but `on:press` does not fire); iOS adds a tap gesture
recognizer to the `UIScrollView` and, in `never`, makes the scroll view the
hit view while the keyboard is up. Protocol property `538`.

`fadingEdgeLength` (dp, Android only, like React Native) fades the scroll-axis
edges of a `Scroll` and of a `VirtualizedList`/`FlatList`/`SectionList` where
more content lies beyond them; an inverted chat list resting on its newest row
fades only its top. iOS ignores it.

Pull to refresh (`:refreshing`, `on:refresh`, `tintColor`, `refreshColors`,
`progressViewOffset`, `refreshEnabled`) goes straight on `ScrollView` and the
lists; see [Pull to refresh](pull-to-refresh.md).

File and media picker cancellation is a normal control-flow result. `Files::pick()`
invokes its callback with `null`, while `Files::pickMany()` invokes its callback
with an empty list. Platform back/cancel actions do not throw native-module
exceptions; actual picker/import failures still do.
Camera cancellation follows the same contract and invokes the
`MediaCapture::capture()` callback with `null`.

## Accessibility selection

`accessibilitySelected` (protocol property 537) tells TalkBack and VoiceOver
that an element is selected without touching its visual `selected` state:
Android sets `AccessibilityNodeInfo.isSelected`, iOS adds or removes the
`.selected` accessibility trait. When present it wins over `selected` for
assistive technology only; when absent, `selected` keeps announcing as before.

```html
<Pressable accessibilityRole="tab" :accessibilitySelected="$tab === 'feed'">...</Pressable>
```

PHP: `->accessibilitySelected(true)`.

## Format PAM components

The Composer package installs an official formatter:

```bash
vendor/bin/pam-native-format src
vendor/bin/pam-native-format --check src
```

It accepts any number of files or directories, recursively discovers
`*.pam.php`, preserves the PHP block for Pint/PHP-CS-Fixer, formats templates
and scoped styles deterministically, and migrates legacy `v-*` directives to
`p-*`, `on:press` to `@press`, and `v-model` to `p-model`. It preserves
`bind:value`, whose two-way behavior differs from `:value`. `--check` makes CI
fail when a component needs formatting.

## Responsive grid and flex

`Grid` is the explicit rich-content grid and defaults to 12 columns. `Row` and
`Column` remain normal flex containers unless a positive `columns` value is
set. A grid row uses 12 columns by convention, accepts any rich PAM
element as a child, wraps automatically, and measures every row from its
tallest child. It works inside scroll views and reflows when the window,
orientation, split-screen width, or foldable posture changes.

```xml
<Grid gutterX="16" gutterY="16">
    <Column span="12" spanSm="6" spanMd="4">
        <Image :source="$photo->url" aspectRatio="1" />
        <Text>{{ $photo->title }}</Text>
    </Column>

    <ProfileCard
        p-for="$profile in $profiles"
        :key="$profile->id"
        span="12"
        spanSm="6"
        spanLg="3"
    />
</Grid>
```

Every direct `Grid` child is a complete retained PAM subtree, so cells may
contain `Image`, `Pressable`, inputs, custom components, nested flex containers,
or another grid. Use `Grid` when the complete layout should stay mounted.

For large rich datasets, use `VirtualizedList` or `VirtualGrid`. Their cells
are real component trees, but Android materializes only the visible and
prefetched window through `RecyclerView`; recycled cells release their native
views while preserving stable keyed identity and event routing:

On Android, retained virtualized routes automatically remount any released
visible cell when the route becomes visible again. Applications do not need to
change list keys after navigation, theme, or other appearance updates merely
to recover recycled native subtrees.

```php
use Pam\Native\UI\{Column, Image, Pressable, Text, VirtualGrid};

$cells = array_map(
    fn (Photo $photo) => Pressable::make(
        Column::make(
            Image::make($photo->url),
            Text::make($photo->title),
        ),
    )
        ->key((string) $photo->id)
        ->onPress(fn () => $this->open($photo->id)),
    $this->photos,
);

return VirtualGrid::make(2, ...$cells)
    ->estimatedRowHeight(224)
    ->prefetch(6)
    ->onEndReached(fn () => $this->loadNextPage(), 0.35);
```

`estimatedRowHeight` controls prefetch distance and is the fallback for a cell
without an authored main-axis size. An explicit cell `height` (or `width` in a
horizontal list) remains authoritative, so one recycled list can render
different media aspect ratios without measuring them on the UI thread.
`rowHeight` remains a compatibility alias.

### List window (`windowSize`)

The native list only creates views near the viewport. The list window also
bounds what PHP builds and what the hosts keep as nodes, like React Native
FlatList `windowSize`:

```html
<VirtualizedList windowSize="5" estimatedRowHeight="600">
    <FeedHeader />
    <PostCard p-for="$post in $posts" :key="$post['id']" :post="$post" />
</VirtualizedList>
```

```php
VirtualizedList::of($posts, fn (array $post) => PostCard::make($post))
    ->estimatedRowHeight(600)
    ->windowSize(5);
```

Only the rows within `(windowSize - 1) / 2` screens above and below the rows
on screen are built and mounted; a screen is the number of rows the host
reports visible. Every other row is a childless placeholder with the height
(and margins) the row last measured, or `estimatedRowHeight` before it was
ever mounted, so the content height, the scroll position and the native cell
recycling do not move. Rows leaving the window unmount their components
(their local state is lost, as in React Native). Static children before and
after the `p-for` (a header, a footer) are rows of the same window, and a
`p-for` row is only rendered when the window reaches it.

The hosts send the rows on screen (event `ListWindow`) only when a
placeholder comes near them, and the window moves in batches of half a
margin, so PHP is never woken per scroll frame and needs no scroll handler.
A `scrollRequest` with a `scrollTargetOffset` materializes the rows around
the target before the list gets there. Several windowed lists in one
builder component need distinct keys.

Without `windowSize`, a vertical list (or a template `p-for` inside one) with
more than 96 rows is windowed automatically by rows: its first 48 rows, then
64-row margins around the rows on screen, with the rows outside sent as one
placeholder per run (`ListPlaceholderRows`) sized by the estimate. Horizontal
lists are never windowed. See [PROTOCOL.md](../PROTOCOL.md) for the wire
format.

The native list viewport and every recycled holder are paint boundaries.
Scrolling media cannot draw over screen headers, adjacent rows, or tab bars;
`overflow` remains available to control clipping inside the cell itself.
Layout-only updates also recover an empty recycled holder with a complete cell
bind, so changing `rowHeight`, prefetch, or clipping during the first layout
cannot leave visible rich cells blank. When a retained Android window returns
from the background, PAM also remounts any visible holder whose native subtree
was released; applications do not need to mutate list data or force a scroll.
The recovery attempt is bounded per holder and item identity, so intentionally
empty conditional rows do not keep the renderer active after layout settles
while released populated cells can still recover.

`FlatList` remains source-compatible for lightweight string arrays.

The responsive values are mobile-first. A missing value inherits the closest
smaller breakpoint:

| Suffix | Active from |
| --- | ---: |
| base | `0dp` |
| `Sm` | `600dp` |
| `Md` | `840dp` |
| `Lg` | `1200dp` |
| `Xl` | `1600dp` |

Grid properties:

- `columns`: activates grid layout and defines its track count;
- `span`, `spanSm`, `spanMd`, `spanLg`, `spanXl`: occupied columns;
- `offset`, and its responsive variants: empty columns before the item;
- `order`, and its responsive variants: visual order without changing data;
- `gutterX` and `gutterY`: independent horizontal and vertical spacing;
- `gap`: fallback used when a directional gutter is omitted.

The same API is available as utility classes:

```xml
<Row class="grid-12 gutter-x-4 gutter-y-4">
    <Column class="col-12 col-sm-6 col-md-4">...</Column>
    <Column class="col-6 col-lg-3 offset-lg-1 order-md-2">...</Column>
</Row>
```

Use regular flex whenever tracks are unnecessary:

```xml
<Row class="items-center gap-3">
    <Column flexGrow="1">...</Column>
    <Button @press="save">Save</Button>
</Row>
```

The tree API exposes the identical features through `Style`:

```php
$grid = Row::make(...$cards)->style(new Style(
    gridColumns: 12,
    gridColumnGap: 16,
    gridRowGap: 16,
));

$card = Column::make(...)->style(new Style(
    gridSpan: 12,
    gridSpanSm: 6,
    gridSpanLg: 3,
));
```

## Lifecycle

Override only the hooks a component needs:

```php
public function boot(): void {}
public function mount(): void {}
public function rendered(): void {}
public function attached(): void {}
public function resumed(): void {}
public function updated(string $property): void {}
public function inactive(): void {}
public function activated(): void {}
public function paused(): void {}
public function unmount(): void {}
```

`boot` runs once per instance. `mount` runs on its first render, `rendered`
runs after each render pass, and `attached` runs after the first native commit.
App state drives `resumed` and `paused`: a component is paused only when the
application leaves the foreground (`AppState::Background`, Android `onStop`,
iOS `didEnterBackground`). Transient system UI drawn over the still-visible
app (permission prompts, document and photo pickers, share sheets, biometric
dialogs; Android `onPause`, iOS `willResignActive`) reports
`AppState::Inactive` and invokes `inactive()`, then `activated()` when the app
becomes the foreground window again. Requests, pickers and prompts started by
the component therefore survive that interruption; only `paused()` should
discard private state. Stable constructor prop changes invoke `updated`;
removing a component invokes `unmount`.

`#[State]` marks local reactive state for tooling. Existing `Restorable`
components continue to control process recreation persistence. The marker does
not introduce proxies or a second state store: normal PHP properties remain
the source of truth.

## Keep the tree API

The tag convention is optional. A project, package, screen, or individual
component can always override `render()` and return a normal element tree:

```php
final class Checkout extends Component
{
    public function render(): Element
    {
        return Screen::make(
            Column::make(
                Text::make('Checkout'),
                Button::make('Pay')->onPress($this->pay(...)),
            ),
        );
    }
}
```

Tree components and `.pam` components can render each other because both
use the same component lifecycle, element identities, C diff engine, binary
protocol, and Android UI-thread commit queue.

## Media progress

Declarative `MediaPlayer` progress handlers receive the same typed arguments as
the programmatic `MediaPlayer::onProgress()` API:

```xml
<MediaPlayer source="$video" on:mediaProgress="trackProgress" />
```

### Native clock and progress bar

Time labels, countdowns and progress bars can follow a player natively, with
no PHP tick at all (no `on:mediaProgress` handler, nothing wakes PHP while it
plays, nothing runs while it is paused or covered):

```xml
<MediaPlayer source="$story" nativeRef="story" autoPlay />
<View class="h-1 bg-white/30"><View class="h-1 w-full bg-white" mediaProgress="story" /></View>
<Text mediaClock="story" mediaClockFormat="countdown" style="font-variant-numeric: tabular-nums">5</Text>
```

`mediaClock` names the player's `nativeRef`; `mediaClockFormat` is `elapsed`
(default, `0:42`), `remaining` (`1:18`), `elapsed-duration` (`0:42 / 2:00`),
`duration` (`2:00`) or `countdown` (whole seconds left, `5`) — the
`MediaClockFormat` enum in PHP (`Text::make('0:00')->mediaClock('story',
MediaClockFormat::Remaining)`). Hours appear past one hour (`1:01:05`). The
text content is the placeholder shown until the player is ready; give the
label a stable width (tabular digits) so updates never need a relayout.
`mediaProgress` (`->mediaProgress('story')` on any element) scales the view
horizontally from its leading edge to `position / duration`, gliding linearly
between samples; it owns that view's horizontal scale.

On Android, `http://` and `https://` sources are opened as network media URLs.
Provider and local sources keep their context-aware handling through
`content://`, `file://`, and `android.resource://` URIs.

`autoPlay` is reactive: changing it to `true` starts a prepared player and
changing it to `false` pauses playback without resetting the current position.
This makes a bound boolean suitable for custom play/pause controls.

### Visible autoplay

A feed of videos can autoplay with no PHP round-trip: the renderer decides
which player plays from what shows on screen.

```xml
<MediaPlayer
    :source="$post['video']"
    :thumbnail="$post['poster']"
    autoPlay="true"
    autoPlayVisible="0.5"
    autoPlayGroup="feed"
    loop="true"
    :muted="$muted"
/>
```

```php
MediaPlayer::make($url)->autoPlay()->autoPlayWhenVisible(0.5, group: 'feed');
```

- `autoPlayVisible` (`0 < fraction <= 1`, `true` = `0.5`): the player is
  created, prepared and played only while at least that share of it is on
  screen and every scrolling list holding it is at rest (not dragged, not
  flinging). A playing one keeps playing while the list moves, until it
  falls below `fraction - 0.2`; then it pauses at once and releases its
  decoder 1.5 s later (scrolling back within that time resumes instantly).
- `autoPlayGroup`: players sharing a group inside the same list play one at
  a time — the one already playing while it still meets its fraction, else
  the topmost that does. Without a group each player decides alone.
- Position: a source that plays again (the same view, or a recycled cell)
  resumes where it stopped. `muted`, `loop` and the rest stay ordinary props;
  `autoPlay` stays the play intent, so `autoPlay="false"` keeps a player
  paused whatever its visibility (data saver, an open sheet).
- Covered routes, inactive tabs and the app in background never play.
- Renderer support: Android and iOS (extension properties 1006 and 1007).
  Other renderers declare and ignore them, so keep a visibility gate of
  your own there (for example `p-intersect`).

Set `thumbnail` to avoid an empty surface while a video prepares. The Android
renderer keeps the poster in front of the video surface until the first frame
is actually rendered:

```xml
<MediaPlayer source="$video" thumbnail="$poster" autoPlay />
```

```php
public function trackProgress(float $currentTime, float $duration): void
{
    $this->progress = $duration > 0.0 ? $currentTime / $duration : 0.0;
}
```

The template runtime decodes the native wire map before invoking the handler.
A single-parameter handler remains available for applications that intentionally
consume the raw event payload.

## Audio and subtitle tracks

A source with several audio languages or subtitles (HLS, DASH, MKV, MP4)
reports them through `on:mediaTracks`; `audioTrack` and `textTrack` pick one
by id. Subtitles are drawn by the player over the video (Android: the cues of
the selected text track, sized to the view; iOS/tvOS: `AVPlayerLayer`), so
PHP is not woken per cue. Subtitles stay off, and are not parsed, until a
text track is chosen; `audioTrack=""` keeps the source's default audio.

```xml
<MediaPlayer source="$movie" :audioTrack="$audio" :textTrack="$text" on:mediaTracks="tracks" />
```

```php
public function tracks(MediaTracksEvent $event): void
{
    // $event->audio and $event->text: list of
    // ['id' => '1:0', 'language' => 'pt', 'label' => 'Dublado', 'selected' => true]
    $this->audio = $event->audio[0]['id'] ?? '';
}
```

Programmatically: `MediaPlayer::make($url)->audioTrack($id)->textTrack($id)->onTracks($handler)`.
The event fires once the tracks are known and again when they or the
selection change. Ids are stable while the source stays the same and are
opaque: keep a language and pick the matching id again for the next source.
A player that never uses these properties sends none of them (extension
properties 1039-1041, event 1002), so it keeps working on older renderers.

## Native clocks, timed progress and text reveal

Call timers, recording bars, countdowns and typewriter text move on the native
side, frame by frame, while PHP keeps the state: PHP sets when something
started, whether it runs and how long it lasts, and the renderer only
interpolates. There is no PHP render per second, frame or character, and
nothing runs while the element is off screen (hidden or covered route,
inactive tab, scrolled out of the window, app in the background); clocks and
bars read the wall clock, so they are right again the moment they are seen.

```xml
<!-- Call timer: 00:42, 75:03 past an hour -->
<Text :clockStartedAt="$call['started_at_ms']" clockFormat="mm:ss" style="font-variant-numeric: tabular-nums">00:00</Text>

<!-- Pausable stopwatch: PHP keeps the time counted before the last start -->
<Text :clockStartedAt="$resumedAt" :clockOffsetMs="$countedMs" :clockRunning="$running">0:00</Text>

<!-- Countdowns stop at 0 and round up (5, 4, ... 1, 0) -->
<Text :clockEndsAt="$offerEndsAt" clockFormat="seconds">5</Text>
<Text :clockStartedAt="$startedAt" clockDurationMs="30000" :clockRunning="$running" :clockOffsetMs="$countedMs">0:30</Text>

<!-- Recording bar: fills its track over 30 s, pausable -->
<View class="h-1 bg-white/30">
    <View class="h-1 w-full bg-red-500" :progressStartedAt="$recordingStartedAt" progressDurationMs="30000"
          :progressRunning="$recording" :progressOffsetMs="$recordedMs" />
</View>

<!-- Typewriter: one character every 55 ms, restarted by a new key -->
<Text revealCharMs="55" :revealKey="$previewKey">{{ $layer['text'] }}</Text>
```

```php
Text::make('00:00')->clock($startedAt, ClockFormat::PaddedMinutesSeconds);
Text::make('0:00')->clock($resumedAt, offsetMs: $countedMs, running: $running);
Text::make('0:30')->countdown(30_000, $startedAt, ClockFormat::MinutesSeconds);
Text::make('5')->countdownTo($endsAt);                 // ClockFormat::Seconds
View::make()->timeProgress($startedAt, 30_000, offsetMs: $recordedMs, running: $recording);
Text::make($text)->reveal(55, key: $previewKey);       // or ->revealOver(1_200, $key)
```

Times are epoch milliseconds (`(int) (microtime(true) * 1000)`; floats are
floored), the same clock the device's PHP and native code read.

**Clock** (`Text`): the value is `clockOffsetMs` plus, while `clockRunning`
(default `true`), the time since `clockStartedAt`. Without a start, or not
running, the clock stands at `clockOffsetMs`: to pause, set `clockRunning`
false and `clockOffsetMs` to the time counted so far; to resume, set a new
`clockStartedAt` and running again. `clockDurationMs` turns it into a
countdown of that duration (pausable the same way); `clockEndsAt` counts down
to a fixed instant and ignores running/offset. Counting up shows whole seconds
elapsed (rounded down); counting down shows the seconds left rounded up and
stops at zero. `clockFormat`: `m:ss` (default, `0:42`, `1:01:05` past an
hour), `mm:ss` (`00:42`, minutes keep counting: `75:03`), `h:mm:ss`
(`0:00:42`) or `seconds` (`42`) — the `ClockFormat` enum
(`ClockFormat::format($seconds)` gives the same label in PHP). The label is
the text's content, so screen readers read the current value. It wakes once
per label change; removing all `clock*` values shows the content again.

The framework renders the clock's current label as the text: the content you
write (`00:00` above) is only a fallback, shown when no `clock*` value is set,
so the engine measures what is drawn and the first frame already shows the
right time (a countdown written as `0` starts at `30`). The width follows the
digits: when the label gains a character (`9:59` → `10:00` and `59:59` →
`1:00:00` in `m:ss`, `99:59` → `100:00` in `mm:ss`, `9:59:59` → `10:00:00`,
`9` → `10` in `seconds`) the component renders once, one second before the
native clock shows it, so it is never clipped; when a countdown loses one
(`10` → `9`, `1:00:00` → `59:59`) it renders right after, so centered text
stays centered. That is one timer per component, armed only for the next such
instant (none while paused or not started), waiting in the background (the
render on return corrects the label) and cancelled on unmount — never a
render per second. Tabular digits (`font-variant-numeric: tabular-nums`)
still keep every other tick from shifting the text. Rich text (nested
`Span` runs) keeps its content as written.

**Timed progress** (any view): the view scales from its leading edge (also in
RTL) to `elapsed / progressDurationMs`, with the same
`progressStartedAt`/`progressOffsetMs`/`progressRunning` rules. It moves every
frame (or every half device pixel for a slow bar) and stops once full or
paused. With reduced motion it advances in 1 s steps and still shows the real
progress — it never jumps to full. It owns the view's horizontal scale, like
`mediaProgress`; size the view as the full bar (`w-full`) inside its track.

**Reveal** (`Text`): shows the text one grapheme every `revealCharMs`, or the
whole text over `revealDurationMs`, keeping the layout of the full text
(hidden characters hold their place, so nothing reflows). A new `revealKey`
starts over; changing the text alone does not. It advances only while seen;
with reduced motion the whole text shows at once; screen readers read the
whole text.

Hosts declaring extension properties up to 1034 receive these properties; an
older renderer refuses them by name (see the renderer contract).

## Native drawing canvas

`DrawingCanvas` layers a native freehand surface over an aspect-fit image:

```xml
<DrawingCanvas
    class="editor-canvas"
    :source="$previewSource"
    :value="$drawing"
    brushColor="#FF40C463"
    brushWidth="6"
    drawingMode="brush"
    :undoRequest="$undoRequest"
    :clearRequest="$clearRequest"
    on:change="updateDrawing"
/>
```

`drawingMode` accepts `brush` or `eraser`. `undoRequest` and `clearRequest`
are monotonically increasing command tokens. The native surface coalesces
touch samples and redraws locally during the gesture, then emits `change` once
when the stroke finishes. Its versioned JSON document is bounded to 256
strokes and 2,048 points per stroke; coordinates and widths are normalized to
the displayed image content so preview and export remain aligned at different
screen or image sizes.

Pass the emitted string to `System\ImageEditor::render(drawing: $drawing)` to
flatten it before crop, rotation, filters, resize, and JPEG encoding on the
native worker.

`ImageEditor::render()` also accepts `textLayers`, a bounded list of positioned
text maps for social-media compositions. Coordinates are normalized from `0`
to `1`, rotation uses radians, scale is clamped from `0.25` to `4`, and
`style_type` uses `ImageTextLayerStyle` (`1` plain, `2` filled card, `3`
translucent card):

```php
ImageEditor::render(
    source: $source,
    cropRatio: ImageCropRatio::Story,
    filter: ImageFilterType::Original,
    quarterTurns: 0,
    flipHorizontal: false,
    overlayText: '',
    callback: $done,
    textLayers: [[
        'color' => '#101318',
        'rotation' => 0.0,
        'scale' => 1.0,
        'style_type' => 2,
        'text' => 'Resposta',
        'x' => 0.5,
        'y' => 0.4,
    ]],
);
```

`imageLayers` optionally composites up to 80 private image files after the text
layers. Each map has `path`, normalized top-left `x`/`y`, normalized `width`
(default `0.25`), optional normalized `height` (`0` preserves aspect ratio),
and `rotation` in radians. Layers are fitted inside the image and clamped at
its edges. Download remote stickers with `Files::download()` first; native
resolution rejects files outside the private sandbox. Android and iOS decode
one layer at a time, limited to 2048 pixels on its longest side. GIFs use their
first frame. An unreadable layer fails the export instead of silently omitting it.
Android bitmap tests cover aspect, placement, large inputs and GIF decoding;
the corresponding iOS test requires an Xcode test run.

## Generators

```bash
pam make:screen Orders
pam make:component MetricCard
pam make:feature Checkout
```

The first two commands generate `src/Screens/Orders.pam` and
`src/Components/MetricCard.pam`. All new templates use Language 2, typed
`#[Prop]` inputs and `#[Action]` handlers. `make:feature` creates
`src/Features/Checkout/` with a screen, summary component, pure PHP service,
`RouteModule`, and a PHPUnit test of the service in `tests/Features/`, which
`pam test` runs with the rest of `tests/`. Register it inside a
stack with `Route::module(new App\Features\Checkout\CheckoutRoutes())`, after
calling `App::components(__DIR__.'/src')`. Keep state and event handlers in the
screen and domain calculations in the service. None of the generators overwrite
existing files. Legacy
`.pam.php` components remain supported throughout the 1.x compatibility line.
`pam init community-app --template native` still starts with the explicit PHP tree so the
lowest-level model is always visible and available.

## Switch sizing

On Android, the layout engine and native view give a `Switch` without explicit
dimensions a React Native-compatible intrinsic footprint of `46.5 × 27` logical
pixels. Explicit `width` or `height` still wins, and a parent `max-width` or
`max-height` constraint is respected.
Track and thumb colors remain configurable through `trackColorFalse`,
`trackColorTrue`, and `thumbColor`.
On iOS a `Switch` is the system `UISwitch`, as in React Native: without explicit
dimensions the engine sizes it by the UISwitch (`51 × 31` pt, `63 × 28` pt since
iOS 26; the host reports it with `pam_native_engine_set_switch_size`), and the
colors map to `onTintColor` (`trackColorTrue`), `tintColor` (`trackColorFalse`)
and `thumbTintColor` (`thumbColor`) only when set, so an app that passes no
colors gets the system switch.
On Android the track and thumb are React Native's AppCompat 9-patches (the
thumb is a 20 dp disc with a baked drop shadow and 3.5 dp optical insets),
tinted with MULTIPLY like `ReactSwitch`, so both positions and the shadow match
RN pixel for pixel.
