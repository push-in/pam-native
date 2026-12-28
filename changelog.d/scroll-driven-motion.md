- Scroll-driven motion: `->scrollDriven(ScrollDriver)` binds opacity,
  translation, scale or rotation of a view to the scroll offset of the
  `Scroll` or list whose `nativeRef` it names, on the UI thread, with no PHP
  event while the user scrolls (a header that fades and lifts, parallax, a bar
  that appears after the first screen). Each track is a worklet whose input is
  the offset in dp/pt; `ScrollAxis::Horizontal` reads a pager's x offset. A
  driven view follows the closest scroll view of that name, so the same screen
  pushed twice keeps its headers apart. New extension property
  `ScrollDriver` (1043); a renderer that predates it leaves the view static.
  Android and iOS; see "Scroll-driven motion" in docs/animations.md
  (board #1067).
