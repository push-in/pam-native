- Benchmarks: the Compose reference app's `phpStateStream` and `chatStream`
  tick on the fixed cadence of `Timers::every(8)`, overdue ticks skipped,
  instead of a `delay(8)` loop that fell behind by each wake-up's delay. The
  native side made about 90 changes a second for the 125 asked, fewer than
  PAM Native with `every(8)`, so the two apps no longer did the same work
  (board #1224).
