# Releasing Pam Native

## Non-negotiable community first-run gate

No release may be published merely because source tests and package builds are
green. The release graph must create a project in a new temporary directory
through `pam init community-app --template native`, allow the generated Composer project and
native toolchain to install their own declared dependencies, execute `pam dev`,
launch on an Android emulator, inspect process logs for runtime/plugin failures,
and capture a valid PNG. The same contract covers `native-ui`; PAM owns the
equivalent journeys for every other official template. `publish` explicitly
depends on this gate, so a missing Gradle/SDK/runtime, early exit, or runtime
error blocks the release.

Device staging excludes host source/documentation directories from the official
`vendor/pushinbr/pam-native` package. Its PHP SDK and resources, application files,
other packages and development dependencies remain available. The community gate
must work with the generated Composer manifest without a custom `.pamignore`.

Application releases use one fail-closed entry point:

```bash
pam release --platform android
pam release --platform ios
# macOS only; produces both platform packages:
pam release --platform all
# The same gates, without signing or packaging:
pam release --check
```

The repository release workflow also supports a manual rerun against an
existing immutable `v*` tag. Run the workflow from the default branch and enter
the existing tag in `release_tag`; a fail-closed authority job resolves the tag
to its commit before every artifact job checks out and builds that exact tree.
This recovery path never moves a tag or accepts a non-semver ref.

The command runs Native doctor and plugin certification before validating
signing and producing checksummed release artifacts. With `--check` it stops
after those two gates: nothing is signed and nothing is written to `dist`. It never creates signing
credentials or uploads to a store. CI/store adapters consume the resulting
`dist` metadata and retain rollout authority.

## Release gate

Build hygiene is mandatory for every gate. Final deliverables must be copied to
`dist` or uploaded before an unconditional cleanup removes all regenerable
Gradle and Xcode outputs. See [Mandatory build hygiene](build-hygiene.md).

1. Run PHP SDK tests and lint.
2. Run the C engine contracts: `scripts/engine-check.sh` (unit tests and
   the golden corpus) and `scripts/build-performance.sh release --check`.
3. Compile Android unit and instrumented-test sources.
4. Execute Android instrumented tests on API 26 and the current target API.
5. Run Swift Package tests on a current Xcode installation.
6. Exercise denied, blocked and limited permissions on physical devices.
7. Exercise push foreground delivery, background opening and cold-start deep
   links with APNs and FCM.
8. Validate recovery after rotation, backgrounding and process death.
9. Run `python3 scripts/protocol-parity.py` and `git diff --check`. The parity
   gate treats PHP as the identifier authority, requires exact Kotlin
   NodeKind/EventKind/PropKey coverage, exact Swift NodeKind/EventKind coverage,
   and rejects unknown or renamed numeric Swift property constants.
10. Update changelog, versions and migration notes together. The release
    version is `Protocol::SDK_VERSION` in `packages/native/src/Protocol.php`:
    `scripts/composer-package.sh validate-tag vX.Y.Z` refuses a tag that
    differs from it, and `pam init` reads it from a local
    `PAM_NATIVE_PACKAGE_PATH` checkout.

## Compatibility contract

- Protocol additions are append-only.
- Existing positional PHP parameters retain their order.
- Status/type/kind values are sequential integer enums starting at one.
- Optional host integrations fail with actionable errors.
- PHP, the C engine, Android and iOS artifacts ship matching protocol definitions.

The Swift `PamConstants.imageProgressiveRendering` spelling remains as a
deprecated source-compatible alias. New code uses the authority-aligned
`imageProgressiveRenderingEnabled`; both resolve to property ID `200`.

## Publish artifacts

- Composer package.
- C engine sources (compiled with the Android host) and the iOS engine
  xcframework.
- Android host template and plugin API.
- Swift package/XCFramework.
- Checksums, changelog, migration notes and platform support matrix.

The tag workflow builds every published artifact twice before provenance
attestation and requires byte-for-byte equality. iOS is archived directly from
the tagged Git tree with a stable prefix. Android renderer and PHP SDK tarballs
use sorted paths, the tag commit epoch, numeric root ownership and header-free
gzip output. The Android plugin API is preserved, its isolated Gradle target is
cleaned and rebuilt, and the resulting AAR must match the preserved bytes. A
mismatch stops publication before checksums, package budgets or release upload
can bless nondeterministic bytes.

Each successful comparison also emits a bounded schema 1 reproducibility report
with sequential integer artifact/result codes, exact byte count and SHA-256.
The report is provenance-attested beside the artifact. After all jobs upload and
the release job downloads them, the offline verifier re-hashes all four
artifacts and rejects missing, stale, altered, mismatched or wrong-platform
evidence before GitHub Release creation.

The distributable production bootstrap is available at
`packages/native/resources/templates/production-capabilities.php.stub`.

## Concurrent local Android verification

Use `PAM_NATIVE_ANDROID_DEV_PORT=39102 pam dev .` when another project owns
the default host port 39100. Accepted host ports are 1024–65535. Set
`ANDROID_SERIAL` to isolate each project/device pair; the app keeps device
port 39100 and ADB reverses it to the selected host port.
