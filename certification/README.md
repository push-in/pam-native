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
exactly the listed releases.

Two of those differences come from outside this repository: a plugin publishes
a newer release, or a plugin repository adds or drops its pull request CI
(`prCi`). With `--allow-newer-releases`, `--check` passes when they are the
only differences and the committed `ecosystem/composer.json` and
`ecosystem/composer.lock` match the committed list. It prints one line per
plugin (`package 0.7.4 → 0.8.0, prCi false → true`) and the update command,
and on GitHub Actions a `::warning::` annotation. The certification then
builds the committed list. A plugin added to or removed from the inventory, a
release that changes the platforms a plugin builds, a version that went back
or a release retagged under the same version still fails.

The Android certification runs `--check --allow-newer-releases` on every pull
request, push to `main` and manual run, so a plugin release does not change
the result of a run: it certifies the committed list and warns about newer
releases. A plugin added to or removed from the inventory, or a release that
changes a plugin's platforms, still fails. Plain `--check` is the strict local
check after updating the list.

The daily run and the release workflow do not check the list; they take the
newest releases and build them. When the daily build passes, its `pins` job
(`scripts/ci-certification-pins-pr.sh`) commits the files it built on the
branch `automation/certification-pins`, opens or updates the pull request
`chore(certification): pin the latest plugin releases` with one line per
changed plugin, and starts the Android and iOS certifications on the branch
(`workflow_dispatch`: a pull request opened with the workflow token starts no
`pull_request` run). If the repository does not let GitHub Actions open pull
requests, the job pushes the branch and its warning links the page that opens
the pull request. The next daily run replaces the branch when another release
comes out, and leaves it alone while the open pull request already has those
pins.

A release that does not install with the current core, such as one that still
requires `pushinbr/pam-native` `^0.8.0`, makes `composer update` fail, and the
daily run with it.
