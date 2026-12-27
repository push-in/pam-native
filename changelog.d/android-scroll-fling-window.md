- Benchmarks: the Android native baseline's `virtualizedListScroll` and
  `listWithImages` swipe with event times on a fixed grid (12 moves, 33 ms
  apart), injected without waiting for the app, and wait 3 s after the last
  swipe on both apps. UiAutomator's swipe stamped each event when the app let
  it go out, 26 to 79 ms apart on the emulator, and both velocity trackers drop
  samples more than 40 ms apart: the Compose app flung after the last swipe in
  3 of 10 iterations and PAM Native in 9 of 10. Waiting only for UiAutomator's
  idle state also cut the Compose fling out of the trace (board #1304).
