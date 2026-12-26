# Community plugin example

A small Composer package that adds one native module and one native view to a
PAM Native app, on Android and iOS.

| File | What it does |
| --- | --- |
| `composer.json` | Has the type `pam-native-plugin` and names the manifest in `extra.pam-native.plugin`. |
| `pam-native.plugin.json` | The manifest: the supported PAM Native versions, the PHP provider, the native source directories, and the class behind each module and view. |
| `src/ExamplePluginProvider.php` | The PHP provider. It registers the `<CommunityBadge>` tag, which renders the `community.badge` view. |
| `EchoModule.kt`, `EchoModule.swift` | The `community.echo` module. `echo` returns the payload it gets, `timestamp` returns the device time in milliseconds. |
| `BadgeViewFactory.kt`, `BadgeViewFactory.swift` | The `community.badge` view: a label with the properties `label` and `enabled`. A tap emits a view event with `pressed` set to true. |

The Kotlin files are in `android/src/main/kotlin`, the Swift files in
`ios/Sources`.

## Use it in an app

The package is not published. Add it from the app's directory as a path
repository with a fixed version, and change `url` to where this directory is:

```bash
pam composer config repositories.example '{"type":"path","url":"../community-plugin","options":{"symlink":false,"versions":{"pam-community/example-plugin":"1.0.0"}}}'
pam composer require 'pam-community/example-plugin:^1.0'
pam mobile plugin:doctor
```

The app needs `android.minSdk` 26 or higher.

Show the badge in a template:

```html
<CommunityBadge label="Hello" />
```

Call the module from PHP:

```php
use Pam\Native\Modules\NativeModuleResult;
use Pam\Native\Modules\NativeModules;

NativeModules::call('community.echo', 'timestamp', [], function (NativeModuleResult $result): void {
    if ($result->succeeded()) {
        $milliseconds = $result->values()['milliseconds'];
    }
});
```

See the [Plugin SDK](../../docs/plugins.md) for every manifest key, view events
and publishing.
