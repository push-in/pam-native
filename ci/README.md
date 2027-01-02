# Flaky tests in CI

`ci.yml` follows one rule for an unstable instrumented or simulator test
(ADR 0042 of the PAM team).

## One more attempt, never silent

- **Android:** `scripts/ci-flaky-retry.py android` runs
  `connectedDebugAndroidTest`. When it fails, the script reads the JUnit XML
  and runs only the methods that failed once more, on the same emulator. When
  the instrumentation stopped before the last test (a crashed process), the
  whole command runs once more. A failure with no failed test in the XML (a
  build error) is not retried.
- **iOS:** `xcodebuild -retry-tests-on-failure -test-iterations 2`, and
  `scripts/ci-flaky-retry.py ios-report` reads the result bundle afterwards.
- A test that passes only on the second attempt leaves the job green, with a
  `flaky-retried` warning, a line in the job summary and a line in
  `flaky-retried.txt` (in the job's test artifact on Android,
  `ci-ios-flaky-retried` on iOS). A test that fails both attempts fails the
  job. There is never a third attempt, and unit tests (JVM, PHP, C) get none.

## Quarantine

`ci/quarantine.txt` lists the tests the gate leaves out, one per line:

```
# Why the test is here (triaged YYYY-MM-DD).
android dev.pam.nativeapp.render.SomeInstrumentedTest#someMethod 2026-12-21
ios     PamSomethingTests#testSomething                         2026-12-21
```

- On Android the class is fully qualified; on iOS it is the `XCTestCase`
  class of `PamNativeTests`. The comment above an entry says why it is there.
- `python3 scripts/ci-quarantine.py check` (run by the contracts job)
  rejects a malformed line, a test the sources do not declare, a duplicate,
  a date in the future and more than 8 entries, and warns about an entry
  older than 14 days.
- The `quarantine-android` and `quarantine-ios` jobs run the listed tests
  five times on a push to `main` and on the daily schedule. They never block,
  and the Android job's summary says how many runs each test passed.
- **Adding a test:** after a 15-minute triage found no product bug, open a
  pull request that changes only this file, with a comment above the entry
  that says why. It runs no emulator and no macOS job.
- **Removing a test:** with its fix merged and 20 green runs of the test.
