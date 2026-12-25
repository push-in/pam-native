- Performance (epic #702): the native tree encoder (Android and iOS) no
  longer walks and encodes the whole tree on every frame. Like the PHP
  `TreeEncoder`, it now caches the encoded subtree of each keyed, DOM or
  reusable element by path, and the patch skips the subtrees the last frame
  emitted. Host build, a timer `Text` changing every tick next to a memoized
  component: 50 µs to 3 µs of encode per tick with 150 unchanged nodes,
  208 µs to 4 µs with 600, 3.4 ms to 43 µs with 6,000. The first frame of a
  tree made of 2,000 keyed rows costs about 7% more. Frames, callbacks and
  errors stay byte-for-byte those of the PHP encoder; the identity collision
  of a DOM id with a node inside an unchanged subtree now reports the same
  path as the PHP encoder.

- Fix: the PHP `TreeEncoder` no longer reuses subtrees encoded under a
  previous `TextScalePolicy`: after `TextScalePolicy::set()` or `reset()`,
  memoized `Text` and `Input` elements get the new font scale cap.
