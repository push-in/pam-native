- iOS: an app with fewer than four `ios.orientations` opened scaled in a
  window on iPadOS 26 and later: `UIRequiresFullScreen`, which `ios:prepare`
  writes for App Store validation, is deprecated there and only scales the
  app when the user resizes it. `ios:prepare` now also writes
  `UIRequiresFullScreenIgnoredStartingWithVersion` = 26, so iPadOS 26.2 and
  later resize the scene like any other, and the host locks the scene's
  orientation with `prefersInterfaceOrientationLocked` while it fills the
  screen. Earlier versions and apps with all four orientations are unchanged
  (push-in/pam-team#931).
