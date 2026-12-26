- Benchmarks: the Android native baseline records a heapprofd profile of
  each app from launch to the idle point and reports, in `native-heap.md`,
  which libraries and which engine functions hold the `malloc` memory still
  allocated there. PAM's native heap was 2.4 MiB above the Compose app's with
  nothing to say where it went, and the idle memory target has 2 MiB left
  (board #1225).
