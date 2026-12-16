# PAM TV

A streaming-catalog app for Android TV written in PHP, driven by the remote. It
shows how one PAM Native project targets phones and TVs (`"targets":
["android", "android-tv"]` and `android.tv.overscan` in `pam-native.json`) and
how the framework moves the focus with the D-pad.

- `src/Screens/Home.pam.php`: a side menu, a hero that follows the focused
  poster, rails of posters, and a player that answers the arrows, OK and the
  media keys (play/pause, seek). Back closes the player and puts the focus back
  on the poster it was opened from.
- `src/Catalog.php`: the static catalog behind the rails.
- `tests/ApplicationTest.php`: renders the home screen and drives focus and the
  player with key events, without a device.
- `tests/e2e.json`: the same journey as 25 steps (keys, expected focus and text)
  for `scripts/web-e2e.py`, on a 32-bit Android TV emulator and on the Tizen and
  webOS builds.

## Run it

From this directory (its `composer.json` uses this checkout's
`packages/native` through a path repository):

```bash
pam composer install
pam test
pam dev .
```

`pam dev .` builds and opens the app on the connected device or emulator; use
an Android TV emulator to try the remote. The [TV guide](../../docs/tv.md)
covers the TV target, focus, media keys, 32-bit TVs, Apple TV, and the Samsung
(Tizen) and LG (webOS) builds, including how to run `tests/e2e.json` on each.
