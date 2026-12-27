- iOS: the `[PamNativePerf] php` boot line logs `opcache=on|off`, the OPcache
  setting the host asks for, instead of a fixed `opcache=file-cache` that read
  as the storage mode even with shared memory. The mode stays on the bridge's
  first batch line (`opcache=shm|file-only|off`) (board #1289).
