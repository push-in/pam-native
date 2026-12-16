- Android: the host, the plugin API, the macrobenchmark and the generated
  plugin modules compile against Android 17 (`compileSdk 37`, SDK package
  `platforms;android-37.0`), and `pam-native.json` accepts `android.targetSdk`
  up to 37 (38 is refused with `this Pam Native release supports targetSdk up
  to 37 (Android 17)`). The default stays 36, so apps that do not set it keep
  the Android 16 behavior; Google Play requires 37 for updates from August
  2027. `pam mobile doctor` checks, and `pam mobile build` / `doctor --fix`
  install, the compile platform instead of `platforms;android-<targetSdk>`.
