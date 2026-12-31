- iOS: `pam-native build ios` and `scripts/ios-scroll-bench.sh` build with
  code coverage off (`ENABLE_CODE_COVERAGE=NO CLANG_COVERAGE_MAPPING=NO`).
  The host project has no shared scheme, and a `build` with the scheme Xcode
  creates took the coverage of its test action: every Swift module of the
  SDK, the plugins and the app was compiled with `-profile-generate`, so a
  counter ran in each function of the renderer and the binary carried the
  build machine's source paths.

- App Store audit: the iOS run archives the app the way `pam-native package
  ios` does (unsigned), instead of a plain `build`, and a Mach-O with LLVM
  profile counters or coverage mapping (`__llvm_prf_*`, `__llvm_cov*`)
  fails as `coverage-instrumentation`, which no `--allow` lets through.
