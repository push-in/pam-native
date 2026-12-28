- Android: apps carry their third-party notices (board #534, ADR 0043). The
  build writes a `NOTICES` asset with the license texts of the PHP runtime
  (from the runtime's `THIRD-PARTY-NOTICES`; a runtime from an older PAM
  release prints a warning and still builds), of every Composer package the
  bundle ships and of the Android libraries in the APK, from their POMs
  (Gradle task `pamThirdPartyNotices<Variant>`). An Android library under
  Google's proprietary SDK terms (ML Kit, Play Core, Play Integrity) is
  listed with the link to its terms; one under a license outside the host's
  short table, or without one, is listed with what its POM declares and
  named in a build warning (`-Ppam.notices.strict=true` fails the build
  instead).
  `Licenses::notices($callback, $failure)` reads the asset for an app's
  licenses screen; see `docs/third-party-notices.md`. An app file named
  `NOTICES` at the project root now fails the build. `Files::copyAsset()` and
  `Files::read()` take an optional `$failure` callback.
