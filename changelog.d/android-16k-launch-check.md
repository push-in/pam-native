- CI: the Android 16 KB launch check now proves PHP ran (board #1035). The
  APK it opened embedded no PAM bundle (`assets/pam` is staged only by
  `pam-native prepare` and is not in git), so the app always stopped on the
  missing `pam/manifest.sha256`, and the check passed or failed on whether
  the system killed the error screen within 15 s. The job now stages the
  empty App Store audit app into the APK
  (`scripts/ci-stage-android-bundle.php`), and
  `scripts/ci-android-launch-check.sh` refuses an APK without a bundle,
  uninstalls the package before a fresh install, and fails unless the app
  logs its first PAM frame (`PamNativePerf: firstFrameMs=`) with no
  `PamNativeErrors` line, naming an ANR when the process died.
