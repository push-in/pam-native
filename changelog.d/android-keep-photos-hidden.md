- Android: a hidden app keeps its decoded photos, as Coil does, and drops them
  when the process goes to the cached list (`TRIM_MEMORY_BACKGROUND` and up) or
  on critical memory pressure. Emptying the photo cache on
  `TRIM_MEMORY_UI_HIDDEN` (or 5 s after `onStop`) made the first scroll back
  from a quick app switch decode and upload every offscreen photo again
  (board #1351).
