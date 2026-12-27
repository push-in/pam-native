- CI: the iOS jobs test the same PHP runtime as the Android ones, PHP 8.5.13
  and 8.4.28 from PAM v2.2.30. `runtime/catalog.json` still named 8.5.12-r1,
  an iOS runtime without shared memory, so OPcache ran in file-cache mode and
  the iOS benchmarks measured a configuration no app gets (board #1258).
  `scripts/prepare-android-runtime.sh` now fails when the repository's
  catalog differs from the pinned PAM release's, so a new runtime tag moves
  both platforms.
