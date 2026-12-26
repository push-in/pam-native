# PAM TV

An Android TV app written in PHP and driven by the remote. The same APK also
installs on phones.

It has one screen, [`src/Screens/Home.pam.php`](src/Screens/Home.pam.php):

- a side menu, hidden on phones with `useFormFactor()`;
- a hero that shows the poster in focus;
- three rails of posters. Each rail is a `focusGroup`, so the D-pad comes back
  to the poster it left;
- a player that takes the focus and handles the arrows, OK, Back and the media
  keys with `@keyDown` and `captureKeys`. Closing it puts the focus back on the
  poster it was opened from.

The shows come from [`src/Catalog.php`](src/Catalog.php). No video is played:
the seek keys only move a progress bar.

## Run it

From this directory, with an Android TV device or emulator connected:

```bash
pam composer install
pam doctor .
pam dev .
```

`composer.json` takes `pushinbr/pam-native` from `packages/native` in this
repository. Set `ANDROID_SERIAL` when more than one device is connected.

## Test it

The PHPUnit tests in `tests/` mount the screen without a device:

```bash
pam test . --phpunit -c phpunit.xml
```

`tests/e2e.json` presses the keys of the remote in the installed app and checks
the texts and the focus. From the root of the repository:

```bash
ANDROID_SERIAL=emulator-5554 scripts/android-e2e.py examples/tv/tests/e2e.json --package dev.pam.tv.debug
```

See [TV apps](../../docs/tv.md) for the emulator image, the focus attributes and
the builds for Apple TV, Samsung and LG.
