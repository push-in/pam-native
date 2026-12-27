- Benchmarks: the Android native baseline's `virtualizedListScroll` and
  `listWithImages` wait 3 s after the last swipe on both apps. Waiting only for
  UiAutomator's idle state kept PAM Native's whole fling in the trace, since a
  RecyclerView reports scroll events until its fling ends, and cut the Compose
  app's fling after 1 to 7 frames. Almost all of PAM Native's frames over
  33 ms in those two scenarios came from that fling (board #1304).
