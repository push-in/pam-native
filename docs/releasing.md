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

The command runs Native doctor and plugin certification before validating
signing and producing checksummed release artifacts. With `--check` it stops
after those two gates: nothing is signed and nothing is written to `dist`. It never creates signing
credentials or uploads to a store. CI/store adapters consume the resulting
`dist` metadata and retain rollout authority.

## Publishing a PAM Native release

The `release` workflow never runs on a tag. It builds a commit of `main` into
a **draft** GitHub release, and the tag `vX.Y.Z` is created only when that
draft is published, with every asset already attached. Packagist sees the
version through the tag, so no application can install a release whose iOS
engine (`pam-native-ios-engine-*.zip`, downloaded by `ios:prepare`) is not
there yet.

1. Merge the release commit to `main`: `Protocol::SDK_VERSION` set to
   `X.Y.Z` and a `## X.Y.Z - YYYY-MM-DD` section in `CHANGELOG.md`, written
   by `scripts/changelog-release.py X.Y.Z` from `## Unreleased` and the
   fragments in `changelog.d/` (it deletes the fragments). Run it in a full
   clone: the newest change comes first, and a fragment's age is the commit
   that added it.
2. Start the workflow with the version and the full SHA of that commit:

   ```bash
   gh workflow run release.yml -R push-in/pam-native \
     -f version=X.Y.Z -f commit=$(git rev-parse origin/main)
   ```

   Its first job, `release-ref` (`scripts/release-ref.py`), refuses the run
   unless the commit is on `main`, the tag `vX.Y.Z` does not exist yet,
   `Protocol::SDK_VERSION` and the CHANGELOG name the version, and no
   fragment is left in `changelog.d/`. Every other job checks out that SHA.
3. When every job is green, `publish` creates (or, on a rerun of failed jobs,
   updates) the draft `vX.Y.Z`: the assets, attestations and SBOM, the
   CHANGELOG section as its body, and the commit as its target. A failed or
   queued job only delays the release; nothing is public yet. The packaging
   jobs build with a read-only token and no OIDC, and report the SHA-256 of
   each file they built. Only `attest` can request attestations: it checks
   nothing out, downloads the artifacts by ID, refuses any file whose digest
   differs from the one its producing job reported (the accessibility
   evidence included), and attests only files it checked. A
   build dependency of Gradle or Xcode never runs where it could attest a
   file of its choosing.
4. Check the draft: download its assets and run
   `python3 scripts/release-assets.py <dir> X.Y.Z` (exactly the 18 release
   assets) and `sha256sum --check --strict -- *.sha256`. Names and checksums
   do not prove which commit built the assets: a second dispatch of the same
   version moves the draft's target before it uploads, so an upload that
   fails halfway leaves assets of the first commit under the new target.
   Check the target and the provenance of every attested asset:

   ```bash
   commit=<the full SHA passed to the workflow>
   test "$(gh release view vX.Y.Z -R push-in/pam-native \
     --json targetCommitish -q .targetCommitish)" = "$commit"
   for f in <dir>/*; do
     case "$f" in *.sha256 | *.spdx.json) continue ;; esac
     gh attestation verify "$f" -R push-in/pam-native \
       --signer-workflow push-in/pam-native/.github/workflows/release.yml \
       --source-digest "$commit" || echo "NOT FROM $commit: $f"
   done
   ```

   The provenance records the `main` commit the workflow was dispatched on,
   which is the release commit when step 2 passed `origin/main`. Any
   `NOT FROM` line means: do not publish; dispatch the version again and
   wait for every job to finish.
5. Publish it, which creates the tag on the release commit:

   ```bash
   gh release edit vX.Y.Z -R push-in/pam-native --draft=false
   ```

6. Packagist reads the new tag through its webhook (trigger an update of
   `pushinbr/pam-native` if it does not). Check that version `X.Y.Z` has the
   release commit as its `dist.reference`.

Never push a `v*` tag by hand: the version would reach Composer before its
engine. If it happens anyway, `ios:prepare` stops with a message that names
the unpublished release and how to stay on the previous version
(`pam composer require "pushinbr/pam-native:<X.Y.Z"`).

## Google Play: 16 KB page size

Google Play refuses app updates whose native libraries cannot load on devices
with 16 KB memory pages
([page sizes](https://developer.android.com/guide/practices/page-sizes)). PAM
Native links `libpam_native_android.so` with `-z max-page-size=16384` and
`-z common-page-size=16384`. The CLI checks every library of what it builds,
the app's own and those of plugins and their dependencies:

- `pam mobile build --release` checks the APK, and `pam mobile package` (the
  `package` step of `pam release`) checks the APK and the App Bundle. A
  failing 64-bit library stops the release with its name and the reason.
  Debug builds only print a warning.
- `pam mobile android:page-size <apk|aab|so>...` prints the verdict of every
  library and exits 1 when one fails, for artifacts built elsewhere.

A 64-bit library (arm64-v8a, x86_64) fails when:

- one of its LOAD segments is aligned below 16 KB;
- writable data sits between the end of its GNU_RELRO segment and the next
  16 KB boundary, which a 16 KB device makes read-only;
- in an APK, it is stored uncompressed at a zip offset that is not a multiple
  of 16 KB (`zipalign -P 16`).

A RELRO that ends neither on a 16 KB boundary nor at the end of its LOAD, with
no writable data in that range, is reported as a warning: the library works,
but a literal reading of the RELRO checklist rejects it. Old linkers produce
this layout, for example `androidx.datastore` before 1.2.1. 32-bit ABIs keep
4 KB pages, so their libraries are reported but never fail. To fix a failing
library, rebuild it with NDK r28 or later, or link it with both flags above.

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
    `PAM_NATIVE_PACKAGE_PATH` checkout. In the same version pull request, run
    `scripts/changelog-release.py X.Y.Z`: it turns `## Unreleased` and the
    fragments in `changelog.d/` into the `## X.Y.Z - <date>` section and
    deletes the fragments. `release-ref` refuses a release commit that leaves
    a fragment behind or has no such section, and `validate-tag` refuses such
    a tag.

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

The release workflow builds every published artifact twice before provenance
attestation and requires byte-for-byte equality. iOS is archived directly from
the release commit's Git tree with a stable prefix. Android renderer and PHP SDK tarballs
use sorted paths, the release commit epoch, numeric root ownership and header-free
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

Each app has its own device port (39100-39899, from its debug package name),
and the host port follows it. When another program holds that host port,
`pam dev` picks a free one and `adb reverse` maps the device port to it. Use
`PAM_NATIVE_ANDROID_DEV_PORT=39102 pam dev .` to choose the host port
yourself; accepted host ports are 1024–65535, and a port set this way is
never replaced. Set `ANDROID_SERIAL` to isolate each project/device pair; the
app keeps its device port and ADB reverses it to the host port.
