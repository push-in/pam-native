# Community plugin example

The reference Composer package for a PAM Native plugin, Android and iOS: one
native module and one native view, with the PHP side that exposes them. Copy it
to start a plugin; the [plugin guide](../../docs/plugins.md) explains every
field and hook.

## What is in it

- `composer.json`: a package of type `pam-native-plugin` whose
  `extra.pam-native.plugin` points at the manifest.
- `pam-native.plugin.json`: the manifest. It declares the PAM Native range the
  plugin supports, the PHP provider, the Kotlin namespace and source
  directories (`android`), the Swift source directories (`ios`), the module
  `community.echo` and the view `community.badge`, each with its Android
  `class` and its iOS `iosClass`.
- `src/ExamplePluginProvider.php`: the PHP provider. `register()` adds the
  `CommunityBadge` template component, which sends its `label` and `enabled`
  props to the `community.badge` native view (other props stay in the
  template). `enabled` takes `true` or `false`; any other value is ignored and
  the view keeps its default.
- `community.echo` (`android/.../EchoModule.kt`, `ios/Sources/EchoModule.swift`):
  `echo` returns the payload it receives, `timestamp` returns
  `{"milliseconds": <now>}`, and any other method fails with
  `Unknown method <name>`.
- `community.badge` (`android/.../BadgeViewFactory.kt`,
  `ios/Sources/BadgeViewFactory.swift`): white bold text on violet. It shows
  the `label` prop (default `Pam Native plugin`), honours `enabled`, and emits
  `{"pressed": true}` when tapped.

## Use it from an app

The package is not published. Add it to an app through a Composer path
repository that copies it and gives it a fixed version (the [plugin
guide](../../docs/plugins.md#install-and-inspect) explains why both are
needed):

```bash
pam composer config repositories.community-plugin '{"type":"path","url":"../community-plugin","options":{"symlink":false,"versions":{"pam-community/example-plugin":"1.0.0"}}}'
pam composer require 'pam-community/example-plugin:^1.0'
pam mobile plugin:doctor
```

Then, in a component template:

```html
<CommunityBadge label="Plugin ready" />
```

and from PHP:

```php
use Pam\Native\Modules\NativeModuleResult;
use Pam\Native\Modules\NativeModules;

NativeModules::call('community.echo', 'timestamp', [], function (NativeModuleResult $result): void {
    if ($result->succeeded()) {
        $milliseconds = $result->values()['milliseconds'];
    }
});
```
