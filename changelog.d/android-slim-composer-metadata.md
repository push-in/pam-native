- Android: release and benchmark APKs carry less Composer metadata. The
  `installed.json` drops `extra.pam` (the commands of the `pam` CLI, which
  the device never runs), and each `composer.json` of the SDK and of the
  PAM Native plugins becomes a marker with only the package name: on the
  device these files only bound a package, and nothing reads their content.
  The empty app's APK is 3,152 bytes smaller (board #1421). The app's own
  `composer.json`, other packages' manifests and iOS bundles are unchanged.
