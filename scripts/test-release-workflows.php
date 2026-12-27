<?php

declare(strict_types=1);

$root = dirname(__DIR__);

/** @return never */
function fail(string $message): void
{
    fwrite(STDERR, "release-workflows: {$message}\n");
    exit(1);
}

function workflow(string $root, string $name): string
{
    $path = "{$root}/.github/workflows/{$name}";
    $contents = file_get_contents($path);
    if ($contents === false) {
        fail("cannot read {$name}");
    }

    return $contents;
}

function requireFragments(string $workflow, string $name, array $fragments): void
{
    foreach ($fragments as $fragment) {
        if (!str_contains($workflow, $fragment)) {
            fail("{$name} is missing required contract: {$fragment}");
        }
    }
}

/** @param list<string> $names */
function requireBoundedArtifactRetention(string $root, array $names): void
{
    foreach ($names as $name) {
        $contents = workflow($root, $name);
        preg_match_all(
            '/^\s*- uses: actions\/upload-artifact@[^\n]+\n(?<body>(?:(?!^\s*- (?:uses|name):).*(?:\n|$))*)/m',
            $contents,
            $uploads,
        );
        foreach ($uploads['body'] as $body) {
            if (preg_match('/^\s+retention-days: (\d+)$/m', $body, $retention) !== 1) {
                fail("{$name} contains an artifact without explicit retention");
            }
            $days = (int) $retention[1];
            if ($days < 1 || $days > 30) {
                fail("{$name} artifact retention must be between 1 and 30 days");
            }
            if (str_contains($body, 'prerequisites') && $days !== 1) {
                fail("{$name} transient prerequisites must retain for 1 day");
            }
        }
    }
}

$ci = workflow($root, 'ci.yml');
$android = workflow($root, 'ecosystem-android.yml');
$ios = workflow($root, 'ecosystem-ios.yml');
$release = workflow($root, 'release.yml');
$composerPackage = workflow($root, 'composer-package.yml');
$androidBuild = file_get_contents("{$root}/android/build.gradle.kts");
if ($androidBuild === false) {
    fail('cannot read android/build.gradle.kts');
}

requireFragments($ci, 'ci.yml', [
    "  workflow_call:\n",
    "php scripts/test-hot-reload-evidence.php\n",
    "python3 -m unittest benchmarks/package/test_reproducibility.py\n",
    "python3 -m json.tool benchmarks/package/reproducibility.schema.json >/dev/null\n",
    // The C engine contract: unit tests, the golden corpus and the benchmark
    // budgets (the former Rust example's scenarios) run without Rust.
    "          scripts/engine-check.sh\n",
    "          scripts/build-performance.sh release --check\n",
    "          php packages/native/tests/cli/unit.php\n",
    "python3 -m unittest scripts/test_changelog_release.py\n",
    "python3 -m unittest scripts/test_composer_package_tag.py\n",
    // Pull requests write changelog.d/ fragments, never on top of ## Unreleased.
    "        run: python3 scripts/changelog-release.py --check\n",
    "        if: github.event_name == 'pull_request'\n        run: python3 scripts/changelog-release.py --no-new-entries HEAD^1\n",
    "            runtime/catalog.json \\\n",
    "if [ \"\${{ matrix.api-level }}\" = \"36\" ]; then PAM_HOME=\"\$GITHUB_WORKSPACE\" PAM_NATIVE_HOME=\"\$GITHUB_WORKSPACE\" php packages/native/bin/pam-native prepare examples/showcase; fi\n",
    "if [ \"\${{ matrix.api-level }}\" = \"36\" ]; then ./examples/showcase/.pam-native/android/gradlew -p examples/showcase/.pam-native/android -Pandroid.testInstrumentationRunnerArguments.androidx.benchmark.suppressErrors=EMULATOR :macrobenchmark:connectedBenchmarkAndroidTest; fi\n",
]);
foreach (['ci.yml' => $ci, 'release.yml' => $release, 'ecosystem-android.yml' => $android, 'ecosystem-ios.yml' => $ios] as $name => $contents) {
    // The Native CLI is PHP and the engine C: no workflow installs Rust,
    // builds with cargo, downloads the Rust CLI or ships prebuilt engine
    // archives (release.yml's community first run uses the released pam).
    // The CLI parity harness is frozen: it needs a Rust reference binary and
    // never runs in CI.
    $forbiddenHere = ['pam-native-cli', '-p pam-native-engine', 'rust-cache', 'rust-toolchain', 'rustup', 'cargo ', 'PAM_NATIVE_CLI', 'libpam_native_engine.a', 'crates/', ' Cargo.toml', 'Cargo.lock', 'tests/cli/parity'];
    foreach ($forbiddenHere as $forbidden) {
        if (str_contains($contents, $forbidden)) {
            fail("{$name} must not use {$forbidden}");
        }
    }
}
// A release builds and attests from a clean runner: a cache written by any
// main job (and so by any action a main job runs) must never reach the
// artifacts it signs or the job that holds the publishing secrets.
foreach (['release.yml' => $release, 'composer-package.yml' => $composerPackage] as $name => $contents) {
    if (preg_match('/^\s+cache(?:-dependency-path)?:\s/m', $contents) === 1 || str_contains($contents, 'actions/cache')) {
        fail("{$name} must not restore a cache");
    }
}
if (!str_contains($release, "find engine/include engine/src native/pam_native_engine.h -type f | LC_ALL=C sort | xargs sha256sum | sha256sum | cut -c1-16")) {
    fail('release.yml must fingerprint the C engine sources as the CLI does');
}
// publish merges every pam-native-* artifact into dist/ and attaches dist/*:
// only the release assets of the version may be there when it does (#229).
$attach = strpos($release, 'softprops/action-gh-release@');
$check = strpos($release, 'python3 scripts/release-assets.py dist "${PAM_RELEASE_TAG#v}"');
if ($check === false || $attach === false || $check > $attach) {
    fail('release.yml must run scripts/release-assets.py on dist/ right before it attaches dist/*');
}
// Nothing may run between the check and the upload (a step there could add a file).
$nextStep = strpos($release, "\n      - ", $check);
if ($nextStep === false || !str_starts_with(substr($release, $nextStep), "\n      - uses: softprops/action-gh-release@")) {
    fail('the step right after scripts/release-assets.py must be the one that attaches dist/*');
}
// publish downloads the release artifacts by the IDs their packaging jobs
// reported, never by name or pattern: any job of the run can upload an
// artifact with a release artifact's name, or overwrite one (#229).
if (preg_match('/^\s+pattern: pam-native-\*$/m', $release) === 1) {
    fail('release.yml must not download pam-native-* by pattern; download the release artifacts by ID');
}
requireFragments($release, 'release.yml', [
    "      artifact-id: \${{ steps.upload.outputs.artifact-id }}\n",
    "          artifact-ids: \${{ needs.ios.outputs.artifact-id }},\${{ needs.android.outputs.artifact-id }},\${{ needs.php-sdk.outputs.artifact-id }},\${{ needs.source-contracts.outputs.accessibility-evidence-artifact-id }}\n",
    "              ''|*[!0-9]*) echo \"::error::a packaging job did not report the ID of its artifact\"; exit 1 ;;\n",
    "        run: sha256sum --check --strict -- *.sha256\n",
]);
if (substr_count($release, "      - id: upload\n        uses: actions/upload-artifact@") !== 3) {
    fail('the iOS, Android and PHP packaging jobs must each expose the ID of the artifact they upload');
}
$guard = strpos($release, 'did not report the ID of its artifact');
$download = strpos($release, 'artifact-ids: ');
if ($guard === false || $download === false || $guard > $download) {
    fail('release.yml must refuse empty artifact IDs before it downloads (an empty list downloads every artifact)');
}
requireFragments($ci, 'ci.yml', [
    "      accessibility-evidence-artifact-id:\n",
    "        value: \${{ jobs.accessibility-evidence.outputs.artifact-id }}\n",
    "      artifact-id: \${{ steps.upload.outputs.artifact-id }}\n",
]);
// Pull requests and pushes to main skip the platform work by changed area
// (board #321, ADR 0042). Only ci.yml's own pull_request and push triggers
// may classify: a release (workflow_call), a forced push, a manual run and
// the schedule take --all. A failed classification runs everything
// (!= 'false'). The Linux contract jobs always run.
requireFragments($ci, 'ci.yml', [
    "  schedule:\n    - cron: '47 6 * * *'\n",
    "          OWN_PULL_REQUEST: \${{ github.event_name == 'pull_request' && startsWith(github.workflow_ref, format('{0}/.github/workflows/ci.yml@', github.repository)) }}\n",
    "          OWN_PUSH: \${{ github.event_name == 'push' && startsWith(github.workflow_ref, format('{0}/.github/workflows/ci.yml@', github.repository)) }}\n",
    "          if [ \"\${OWN_PULL_REQUEST}\" = true ]; then\n            python3 scripts/ci-changed-areas.py --range \"\${BASE_SHA}\" \"\${HEAD_SHA}\"\n          elif [ \"\${OWN_PUSH}\" = true ] && [ \"\${FORCED}\" != true ]; then\n            python3 scripts/ci-changed-areas.py --push \"\${BEFORE_SHA}\" \"\${GITHUB_SHA}\"\n          else\n            python3 scripts/ci-changed-areas.py --all\n          fi\n",
    "    if: \${{ !cancelled() && (needs.changes.outputs.android != 'false' || needs.changes.outputs.ios != 'false' || needs.changes.outputs.ios-app != 'false') }}\n",
    "    name: Swift and UIKit contracts\n    needs: changes\n",
    "    if: \${{ !cancelled() && (needs.changes.outputs.ios != 'false' || needs.changes.outputs.ios-app != 'false') }}\n",
    "    runs-on: \${{ needs.changes.outputs.ios != 'false' && 'macos-26' || 'ubuntu-24.04' }}\n",
    "      - id: upload\n        if: needs.changes.outputs.ios != 'false'\n",
    "python3 -m unittest scripts/test_ci_changed_areas.py\n",
]);
preg_match_all('/^  ([a-z][a-z0-9-]*):\n(.*?)(?=^  [a-z][a-z0-9-]*:\n|\z)/ms', substr($ci, (int) strpos($ci, "\njobs:\n")), $ciJobs, PREG_SET_ORDER);
foreach ($ciJobs as [, $job, $body]) {
    // The quarantine outputs (ci/quarantine.txt) are not areas.
    $areas = preg_replace('/needs\.changes\.outputs\.quarantine[a-z-]*/', '', $body);
    if (str_contains($areas, 'needs.changes.') && !in_array($job, ['android', 'ios', 'quarantine-ios', 'accessibility-evidence'], true)) {
        fail("ci.yml job {$job} must not depend on the changed areas");
    }
}
// The emulator jobs follow the Android build, which skips a change of docs
// only, and still run when the changes job failed (it is in needs for the
// quarantine arguments).
foreach (['android-instrumented', 'android-large-screen'] as $emulatorJob) {
    foreach ($ciJobs as [, $job, $body]) {
        if ($job === $emulatorJob && !str_contains($body, "    if: \${{ !cancelled() && needs.android.result == 'success' }}\n")) {
            fail("ci.yml job {$job} must run when the Android build succeeded, whatever the changes job did");
        }
    }
}
// ADR 0042: the instrumented tests get one more attempt for the methods that
// failed, reported, and leave out the tests of ci/quarantine.txt. Every
// connectedDebugAndroidTest of the gate goes through the retry script.
requireFragments($ci, 'ci.yml', [
    "          python3 scripts/ci-quarantine.py check\n",
    "          python3 -m unittest scripts/test_ci_flaky_retry.py\n",
    "          python3 -m unittest scripts/test_ci_quarantine.py\n",
    "            -retry-tests-on-failure \\\n            -test-iterations 2 \\\n            \${QUARANTINE_SKIP} \\\n",
    "          python3 scripts/ci-flaky-retry.py --report-dir \"\${RUNNER_TEMP}/flaky-retried\" --label Swift ios-report \"\${RUNNER_TEMP}/PamNative-tests.json\"\n",
]);
foreach ($ciJobs as [, $job, $body]) {
    if (!in_array($job, ['android-instrumented', 'android-large-screen'], true)) {
        continue;
    }
    preg_match_all('/^.*:app:connectedDebugAndroidTest(?! --dry-run).*$/m', $body, $runs);
    if ($runs[0] === []) {
        fail("ci.yml job {$job} must run the instrumented tests");
    }
    foreach ($runs[0] as $line) {
        if (!str_contains($line, 'python3 scripts/ci-flaky-retry.py ') || !str_contains($line, ' android --results android/app/build/outputs/androidTest-results/connected -- ') || !str_ends_with(rtrim($line, '; fi'), '${{ needs.changes.outputs.quarantine-android-exclude }}')) {
            fail("ci.yml job {$job} must run connectedDebugAndroidTest through scripts/ci-flaky-retry.py, without the quarantined tests");
        }
    }
    if (!str_contains($body, "            android/app/build/outputs/flaky-retried/\n")) {
        fail("ci.yml job {$job} must upload flaky-retried.txt");
    }
}
// The quarantine jobs never block and never run on a pull request.
foreach (['quarantine-android', 'quarantine-ios'] as $quarantineJob) {
    $found = false;
    foreach ($ciJobs as [, $job, $body]) {
        if ($job !== $quarantineJob) {
            continue;
        }
        $found = true;
        if (!str_contains($body, "    continue-on-error: true\n") || !str_contains($body, "needs.changes.outputs.quarantine == 'true'")) {
            fail("ci.yml job {$job} must not block and must run only on a push to main or the schedule");
        }
    }
    if (!$found) {
        fail("ci.yml must have the {$quarantineJob} job");
    }
}
// Each half of the iOS job runs on its own area: the Swift contracts on ios,
// the IPA audit of board #734 on ios-app. A step's area comes from what it
// runs, so a step gated on the other half's output is caught.
$iosJob = null;
foreach ($ciJobs as [, $job, $body]) {
    if ($job === 'ios') {
        $iosJob = $body;
    }
}
if ($iosJob === null || !str_contains($iosJob, "\n    steps:\n")) {
    fail('ci.yml job ios could not be read');
}
$halves = ['ios' => 0, 'ios-app' => 0];
foreach (array_slice(explode("\n      - ", substr($iosJob, (int) strpos($iosJob, "\n    steps:\n"))), 1) as $step) {
    $area = match (true) {
        str_contains($step, 'app-store-audit') || str_contains($step, 'shivammathur/setup-php@') => 'ios-app',
        str_contains($step, 'xcodebuild') || str_contains($step, 'pam-native-ios-tests') || str_contains($step, 'flaky-retried') => 'ios',
        default => null,
    };
    preg_match_all('/needs\.changes\.outputs\.(?!quarantine)([a-z-]+)/', $step, $read);
    $label = strtok($step, "\n");
    if ($area === null) {
        if ($read[1] !== []) {
            fail("ci.yml ios step '{$label}' runs for both halves and must not read the changed areas");
        }
        continue;
    }
    if (preg_match("/^        if: (?:always\\(\\) && )?needs\\.changes\\.outputs\\.{$area} != 'false'\n/m", $step) !== 1 || $read[1] !== [$area]) {
        fail("ci.yml ios step '{$label}' must run on if: needs.changes.outputs.{$area} != 'false'");
    }
    $halves[$area]++;
}
if ($halves['ios'] < 3 || $halves['ios-app'] < 3) {
    fail('ci.yml ios job must keep the Swift contracts (ios) and the App Store audit of the IPA (ios-app)');
}
// The evidence job runs the Android half on Linux when the Swift contracts
// were skipped, and the cross-platform evidence on macOS otherwise.
requireFragments($ci, 'ci.yml', [
    "    if: >-\n      \${{ !cancelled()\n      && needs.android-instrumented.result == 'success'\n      && ((needs.changes.outputs.ios != 'false' && needs.ios.result == 'success')\n      || (needs.changes.outputs.ios == 'false' && needs.changes.outputs.android == 'true')) }}\n",
    "      - name: Check the Android accessibility results\n        if: needs.changes.outputs.ios == 'false'\n        run: |\n          python3 scripts/accessibility-evidence.py --android-only \\\n",
    "      - name: Export and aggregate accessibility results\n        if: needs.changes.outputs.ios != 'false'\n",
]);
if (preg_match("/outputs\\.ios(?:-app)? == 'true'/", $ci) === 1) {
    fail("ci.yml must fail open on the iOS areas: compare them with != 'false'");
}
if (count($ciJobs) < 7) {
    fail('ci.yml jobs could not be read');
}
if (!str_contains($ci, "python3 -m unittest scripts/test_release_assets.py\n")) {
    fail('ci.yml must run scripts/test_release_assets.py');
}
if (str_contains($ci, 'if [[')) {
    fail('ci.yml emulator scripts must remain POSIX sh compatible');
}
requireFragments($android, 'ecosystem-android.yml', [
    "  workflow_call:\n",
    "      - android/**\n",
    "      - engine/**\n",
    "      - native/**\n",
    "      - packages/native/**\n",
]);
requireFragments($ios, 'ecosystem-ios.yml', [
    "  workflow_call:\n",
    "      - ios/**\n",
    "      - packages/native/**\n",
]);
requireFragments($release, 'release.yml', [
    "  source-contracts:\n",
    "    uses: ./.github/workflows/ci.yml\n",
    "  ecosystem-android:\n",
    "      native_ref: \${{ inputs.commit }}\n",
    "    uses: ./.github/workflows/ecosystem-android.yml\n",
    "  ecosystem-ios:\n",
    "    uses: ./.github/workflows/ecosystem-ios.yml\n",
    "      - source-contracts\n",
    "      - ecosystem-compatibility\n",
    "      - ecosystem-android\n",
    "      - ecosystem-ios\n",
    "  community-first-run:\n",
    "          pam_launcher=\$(readlink -f \"\${HOME}/.local/bin/pam\")\n",
    "          pam_home=\"\${pam_install_root}/share/pam\"\n",
    "          test -f \"\${pam_home}/runtime/catalog.json\"\n",
    "          printf 'PAM_HOME=%s\\n' \"\${pam_home}\" >>\"\${GITHUB_ENV}\"\n",
    "          PAM_HOME: \${{ env.PAM_HOME }}\n",
    "          script: pam-cli/scripts/community-experience-gate.sh all\n",
    "      - community-first-run\n",
    "              --mtime=\"@\${source_date_epoch}\" \\\n",
    "            gzip -n \"\${output%.gz}\"\n",
    "          cmp \"dist/\${artifact}\" \"\${RUNNER_TEMP}/\${artifact}\"\n",
    "            :plugin-api:clean \\\n",
    "          cmp \"\${artifact}\" android/plugin-api/build/outputs/aar/plugin-api-release.aar\n",
    "            --output \"dist/pam-native-ios-\${version}.reproducibility.json\"\n",
    "          python3 scripts/deterministic-zip.py --tree HEAD:ios \\\n",
    "            --output \"dist/pam-native-android-\${version}.reproducibility.json\"\n",
    "            --output \"dist/pam-native-php-\${version}.reproducibility.json\"\n",
    "      - name: Reverify downloaded reproducibility evidence\n",
    "      - name: Generate SPDX 2.3 software bill of materials\n",
    "        run: rm -f dist/Info.plist dist/pam-native-android-prerequisites.tar.gz\n",
    "            sha256sum \"\${artifact}\" > \"\${artifact}.sha256\"\n",
    "            --created-epoch \"$(git log -1 --format=%ct)\" \\\n",
    "        uses: actions/attest-sbom@",
]);
// A release builds a validated commit of main into a draft; the tag only
// exists once the draft is published with every asset (ADR 0035, #759).
// A tag trigger would let Packagist offer the version before its iOS engine.
$triggers = substr($release, 0, (int) strpos($release, "\npermissions:"));
if (preg_match('/^\s+(push|tags|release|create):/m', $triggers) === 1 || !str_contains($triggers, "on:\n  workflow_dispatch:\n")) {
    fail('release.yml must run only by workflow_dispatch: no push, tags, release or create trigger');
}
requireFragments($release, 'release.yml', [
    "      version:\n",
    "      commit:\n",
    "  PAM_RELEASE_TAG: v\${{ inputs.version }}\n",
    "  PAM_RELEASE_COMMIT: \${{ inputs.commit }}\n",
    "          git fetch --no-tags origin +refs/heads/main:refs/remotes/origin/main\n",
    "          python3 scripts/release-ref.py \\\n",
    "            --main-ref origin/main \\\n",
    "          draft: true\n",
    "          target_commitish: \${{ env.PAM_RELEASE_COMMIT }}\n",
    "          body_path: \${{ runner.temp }}/release-notes.md\n",
    "          generate_release_notes: false\n",
]);
// Every job builds the validated commit: never a tag (it does not exist
// yet) and never the dispatching branch.
if (preg_match_all('/^\s+ref: (.+)$/m', $release, $refs) < 1) {
    fail('release.yml must check out the release commit');
}
foreach ($refs[1] as $ref) {
    if (!in_array($ref, ['${{ env.PAM_RELEASE_COMMIT }}', "\${{ env.PAM_CLI_RELEASE || 'main' }}"], true)) {
        fail("release.yml checks out {$ref}; every job must check out \${{ env.PAM_RELEASE_COMMIT }}");
    }
}
foreach (['release_tag', 'github.ref_name', 'github.ref }}', 'draft: false', 'make_latest:'] as $forbidden) {
    if (str_contains($release, $forbidden)) {
        fail("release.yml must not use {$forbidden}: the draft is built from inputs.commit and published by hand");
    }
}
if (substr_count($release, "      checkout_ref: \${{ inputs.commit }}\n") !== 3) {
    fail('release.yml must certify inputs.commit in ci.yml, ecosystem-android.yml and ecosystem-ios.yml');
}
// Nothing is built before release-ref accepted the commit.
preg_match_all('/^  ([a-z0-9-]+):\n((?:(?!^  [a-z0-9-]+:\n).*\n?)*)/m', substr($release, (int) strpos($release, "\njobs:\n")), $jobs, PREG_SET_ORDER);
$needs = [];
foreach ($jobs as [, $job, $body]) {
    preg_match_all('/(?:needs: \[?|^      - )([a-z0-9-]+)/m', (string) preg_replace('/^    steps:\n(?s:.*)/m', '', $body), $direct);
    $needs[$job] = $direct[1];
}
$validated = static function (string $job) use (&$validated, $needs): bool {
    return in_array('release-ref', $needs[$job] ?? [], true)
        || array_filter($needs[$job] ?? [], static fn (string $need): bool => isset($needs[$need]) && $validated($need)) !== [];
};
foreach (array_keys($needs) as $job) {
    if ($job !== 'release-ref' && !$validated($job)) {
        fail("release.yml job {$job} must need release-ref, directly or through another job");
    }
}
// Only attest gets OIDC and attestations (#217). In a job with id-token:
// write every step can request an attestation of this repository, and the
// packaging jobs run xcodebuild, Gradle and its Maven dependencies: they hash
// what they built, attest checks the downloaded artifacts against those
// digests and attests them, with no checkout and no code but GitHub's
// download and attestation actions.
$jobBodies = [];
foreach ($jobs as [, $job, $body]) {
    $jobBodies[$job] = $body;
}
if (preg_match('/^permissions:\n  contents: read\n(?!  )/m', $release) !== 1) {
    fail('release.yml default permissions must be contents: read and nothing else');
}
foreach ($jobBodies as $job => $body) {
    if ($job !== 'attest' && (str_contains($body, 'id-token:') || str_contains($body, 'attestations:') || str_contains($body, 'actions/attest'))) {
        fail("release.yml job {$job} must not get OIDC or attestations or attest: only the attest job does");
    }
}
$attest = $jobBodies['attest'] ?? '';
requireFragments($attest, 'release.yml attest job', [
    "    permissions:\n      contents: read\n      id-token: write\n      attestations: write\n    env:\n",
    "      - ios\n      - android\n      - php-sdk\n      - source-contracts\n",
    "              ''|*[!0-9]*) echo \"::error::a packaging job did not report the ID of its artifact\"; exit 1 ;;\n",
    "grep -Evq '^[0-9a-f]{64}  pam-native-[0-9A-Za-z._-]+\$' <<<\"\${subjects}\"",
    "          artifact-ids: \${{ needs.ios.outputs.artifact-id }},\${{ needs.android.outputs.artifact-id }},\${{ needs.php-sdk.outputs.artifact-id }},\${{ needs.source-contracts.outputs.accessibility-evidence-artifact-id }}\n",
    "      EVIDENCE_SUBJECT: \${{ needs.source-contracts.outputs.accessibility-evidence-subject }}\n",
    "grep -Eqx '[0-9a-f]{64}  pam-native-accessibility-evidence\\.json' <<<\"\${EVIDENCE_SUBJECT}\"",
    "          (cd dist && sha256sum --check --strict -- \"\${RUNNER_TEMP}/subjects.sha256\" \"\${RUNNER_TEMP}/sbom.sha256\" \"\${RUNNER_TEMP}/evidence.sha256\")\n",
    "        uses: actions/attest-build-provenance@",
    "          subject-path: \${{ steps.subjects.outputs.paths }}\n",
    "          subject-path: \${{ steps.subjects.outputs.evidence }}\n",
    "        uses: actions/attest-sbom@",
    "          sbom-path: \${{ steps.subjects.outputs.sbom }}\n",
]);
// Every attested file comes out of the step that checked it against a digest
// its producing job reported: the artifacts share dist/, so a literal path
// could be a file another job's artifact put there.
if (preg_match_all('/^\s+(?:subject|sbom)-path: (.*)$/m', $attest, $paths) < 4) {
    fail('release.yml attest job could not read its subject paths');
}
foreach ($paths[1] as $path) {
    if (preg_match('/^\$\{\{ steps\.subjects\.outputs\.[a-z]+ \}\}$/', $path) !== 1) {
        fail("release.yml attest job must attest only digest-checked files, not {$path}");
    }
}
if (!str_contains($ci, "      accessibility-evidence-subject:\n") || !str_contains($ci, "      subject: \${{ steps.subject.outputs.sha256 }}\n") || !str_contains($ci, "        run: echo \"sha256=\$(shasum -a 256 -- pam-native-accessibility-evidence.json)\" >>\"\${GITHUB_OUTPUT}\"\n")) {
    fail('ci.yml must report the digest of the accessibility evidence release.yml attests');
}
$attestSteps = array_slice(explode("\n      - ", substr($attest, (int) strpos($attest, "\n    steps:\n"))), 1);
foreach ($attestSteps as $step) {
    $label = strtok($step, "\n");
    if (preg_match('/^(?:\s*)uses: ([^@\s]+)@[0-9a-f]{40} /m', $step, $action) === 1) {
        if (!in_array($action[1], ['actions/download-artifact', 'actions/attest-build-provenance', 'actions/attest-sbom'], true)) {
            fail("release.yml attest job must not run {$action[1]}: only the download and attestation actions");
        }
        continue;
    }
    if (preg_match('/^\s*uses: /m', $step) === 1) {
        fail("release.yml attest step '{$label}' must pin its action by full commit SHA");
    }
    foreach (['scripts/', 'python', 'php ', 'git ', 'npm', 'curl', 'gh ', './'] as $forbidden) {
        if (str_contains($step, $forbidden)) {
            fail("release.yml attest step '{$label}' must not run {$forbidden}: the job runs no code of the repository");
        }
    }
}
if (count($attestSteps) < 5) {
    fail('release.yml attest job could not be read');
}
foreach (['ios', 'android', 'php-sdk'] as $job) {
    $body = $jobBodies[$job] ?? '';
    if (!str_contains($body, "      subjects: \${{ steps.subjects.outputs.sha256 }}\n") || !str_contains($body, "      - name: Record the digests of the files to attest\n        id: subjects\n        working-directory: dist\n")) {
        fail("release.yml job {$job} must report the digests of the files attest attests");
    }
}
if (!str_contains($jobBodies['php-sdk'] ?? '', "      - name: Generate SPDX 2.3 software bill of materials\n") || !str_contains($jobBodies['php-sdk'] ?? '', "      sbom: \${{ steps.subjects.outputs.sbom }}\n")) {
    fail('release.yml must generate the SBOM in php-sdk, without OIDC, and report its digest');
}
if (!in_array('attest', $needs['publish'] ?? [], true)) {
    fail('release.yml publish must need attest: no draft without the attestations');
}
if (!str_contains($ci, "python3 -m unittest scripts/test_release_ref.py\n")) {
    fail('ci.yml must run scripts/test_release_ref.py');
}
requireFragments($composerPackage, 'composer-package.yml', [
    "  ecosystem-compatibility:\n",
    "      native_ref: \${{ inputs.release_tag }}\n",
]);
if (substr_count($release, 'cmp "dist/${artifact}" "${RUNNER_TEMP}/${artifact}"') !== 3) {
    fail('release.yml must verify iOS, Android renderer, and PHP SDK archives byte for byte');
}
$pluginRebuild = strpos($release, ':plugin-api:clean');
$pluginChecksum = strpos($release, 'sha256sum "pam-native-android-plugin-api');
if ($pluginRebuild === false || $pluginChecksum === false || $pluginRebuild > $pluginChecksum) {
    fail('release.yml must prove plugin API reproducibility before writing its checksum');
}
requireFragments($androidBuild, 'android/build.gradle.kts', [
    "tasks.withType<AbstractArchiveTask>().configureEach {\n",
    "        isPreserveFileTimestamps = false\n",
    "        isReproducibleFileOrder = true\n",
]);
requireBoundedArtifactRetention($root, ['ci.yml', 'release.yml']);

echo "PAM Native release workflow contracts passed.\n";
