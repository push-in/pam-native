- iOS: `PushEventHandler` gains an optional
  `presentationOptions(for:)` hook. The host's `willPresent` uses its answer
  for a push that arrives while the app is in the foreground, so a plugin
  can hide an APNs alert that one of its rules suppresses (`[]`). Handlers
  without the hook, or that return `nil`, keep banner, list, sound and badge
  (board #1044).
