# Ecosystem certification

The certification builds every official PAM Native plugin, at the release an
application installs today, against the candidate core of this checkout.

- `plugins.json` is the one list of official plugins. `scripts/ecosystem-plugins.php`
  writes it from the ecosystem inventory of `push-in/pam`
  (`config/ecosystem-packages.json`, the catalog of
  `scripts/ecosystem-compatibility.py`): for each Native package, the newest
  release on Packagist, its commit, whether that release has Android and iOS
  sources (`sourceDirs` in its `pam-native.plugin.json`), and whether the
  plugin repository builds its Android code on pull requests (`prCi`: its
  `ci.yml` or `android.yml` runs a Gradle task on it).
- `ecosystem/` is an application that requires `pushinbr/pam-native` `^1.0`
  and every plugin with native sources at its newest release. Both platforms
  install its `composer.lock`:
  - Android: `pam-native prepare` generates the application host and Gradle
    compiles and lints the application with every plugin.
  - iOS: `pam-native plugin:harness` writes the `PamNativePlugins` Swift
    package that `ios:prepare` generates, plus the app extension sources, and
    `xcodebuild` compiles it for the iOS Simulator.

## Updating

When a plugin publishes a release, or the inventory changes:

```bash
php scripts/ecosystem-plugins.php
composer update --working-dir=certification/ecosystem
php scripts/ecosystem-plugins.php --check
```

`--check` fails when `plugins.json` or `ecosystem/composer.json` differ from
the inventory and Packagist, or when `ecosystem/composer.lock` does not lock
exactly the listed releases. A release that does not install with the current
core, such as one that still requires `pushinbr/pam-native` `^0.8.0`, makes
`composer update` fail.
