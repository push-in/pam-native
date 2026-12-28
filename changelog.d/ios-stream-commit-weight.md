- iOS: small batches of a PHP state stream that pile up during one long
  frame are committed in that frame's tick again, as on Android. The
  heavy-commit rule (32 or more mutations wait for the commit after Core
  Animation's) counted every update of every pending batch; an update now
  counts once per node and property, and a layout once per node, across the
  pending batches (board #1290).
