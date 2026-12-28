- Fixed (Android): an app with `appearance.defaultMode: dark` showed a light
  starting window on a light system on its first launch after install or
  `pm clear` (every launch on Android 8–11), then switched to dark, and the
  system animated the gesture handle between the two. PamActivity now starts
  with `Theme.PamNative.Starting`, which the build generates with the dark
  palette and `darkLogo` in every configuration; Android 13+ goes back to the
  DayNight starting window once the user picks Light or System. The dark logo
  is still stored once in the APK. `light`, `system` and no `defaultMode`
  generate the same resources as before. See `docs/appearance.md`
  (board #834).
