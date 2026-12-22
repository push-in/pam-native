# Third-party notices

An Android app built with PAM Native ships software under other licenses:
the PHP runtime and the libraries PHP bundles (Zend, timelib, PCRE2, Lexbor,
uriparser…), the Composer packages in the app bundle and the Android
libraries in the APK (androidx, OkHttp, Kotlin and the ones plugins add). The
build collects their license texts into one `NOTICES` asset, so a store
listing or an "Open source licenses" screen can show them (ADR 0043).

## What the build writes

- `pam mobile build` (and `pam-native prepare`) writes the runtime and
  Composer part to `.pam-native/android/app/pam-notices/bundle.txt`:
  - the sections of the runtime's `THIRD-PARTY-NOTICES` for every ABI the
    app builds, each section once;
  - one section per Composer package the bundle ships (a `require-dev`
    package left out of a release bundle has none), with its declared
    licenses and the `LICENSE*`, `NOTICE*` and `COPYING*` files at the top of
    the installed package.
- The host's Gradle task `pamThirdPartyNotices<Variant>` adds one section per
  license for the Maven modules on the variant's runtime classpath (license
  from each module's POM, or the nearest parent POM that declares one) and
  writes the `pam/NOTICES` asset. It runs in every build that merges assets,
  including builds started from Android Studio.

The asset stays in the APK: the app does not extract it on first launch.

A runtime from a PAM release older than the one that ships
`THIRD-PARTY-NOTICES` still builds. The CLI prints a warning, and the PHP
section says the texts are missing.

### When the build fails

The Android library texts come from a short table in the host
(`android/app/licenses`): Apache-2.0, MIT, BSD-2-Clause, BSD-3-Clause and the
Android Software Development Kit License of Google Play services. A module
whose POM declares another license, or none, fails the build with its name:

```text
Third-party notices: these Android libraries have a license the PAM notices table
(android/app/licenses) does not cover, so the app cannot carry their notice:
  com.example:widget:1.0.0: Eclipse Public License 2.0 https://www.eclipse.org/legal/epl-2.0/
```

Report the module in the plugin that adds it; the table grows with a reviewed
license text, never with a guess.

An app file named `NOTICES` at the project root would take the asset's place,
so the CLI refuses it; rename the file.

## Show the notices

`Licenses::notices()` reads the asset on the native file worker and hands its
text to a callback (`$failure` gets the native error, for example on iOS,
where the asset does not exist yet). A screen in `src/Screens/OpenSourceLicenses.pam.php`:

```php
<?php

declare(strict_types=1);

namespace App\Screens;

use Pam\Native\Attributes\State;
use Pam\Native\Component;
use Pam\Native\Licenses;

final class OpenSourceLicenses extends Component
{
    #[State]
    public string $text = '';

    #[State]
    public ?string $error = null;

    public function setup(): void
    {
        Licenses::notices(
            function (string $text): void {
                $this->text = $text;
            },
            function (string $error): void {
                $this->error = $error;
            },
        );
    }
}
?>

<template>
    <ScrollView class="p-4">
        <Text p-if="$error">Licenses are not available: {{ $error }}</Text>
        <Text selectable="true">{{ $text }}</Text>
    </ScrollView>
</template>
```

The text goes through the 1 MiB file bridge. The empty app's notices are
about 77 KB: 17 KB for the packages and Android libraries, plus about 60 KB of
runtime texts with PHP 8.5.

## iOS

Not yet: the iOS build will write the same asset from the runtime, Composer
and the Swift packages in a later release.
