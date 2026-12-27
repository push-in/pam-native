import importlib.util
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent
SCRIPT = ROOT / "ci-changed-areas.py"
SPEC = importlib.util.spec_from_file_location("ci_changed_areas", SCRIPT)
assert SPEC is not None and SPEC.loader is not None
subject = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(subject)


def expected(*areas):
    return {area: area in areas for area in subject.AREAS}


class ClassifyTests(unittest.TestCase):
    def areas(self, *paths):
        return subject.classify(list(paths))

    def test_kotlin_only_skips_every_ios_area(self):
        self.assertEqual(
            expected("android"),
            self.areas(
                "android/app/src/main/java/dev/pam/nativeapp/render/PamRootHost.kt",
                "android/app/src/androidTest/java/dev/pam/nativeapp/PamKeyboardInstrumentedTest.kt",
                "scripts/ci-ime-ready.sh",
                "CHANGELOG.md",
            ),
        )

    def test_swift_package_runs_both_ios_areas(self):
        self.assertEqual(expected("ios", "ios-app"), self.areas("ios/Sources/PamNative/Render/PamRenderer.swift"))
        self.assertEqual(expected("ios", "ios-app"), self.areas("ios/Package.swift"))

    def test_host_engine_build_and_audit_run_the_ipa_only(self):
        for path in (
            "ios-host/App/Info.plist",
            "scripts/build-ios-engine.sh",
            "scripts/app-store-audit.py",
            "scripts/app-store-audit.sh",
            "scripts/test_app_store_audit.py",
            "certification/app-store/empty/pam-native.json",
        ):
            with self.subTest(path=path):
                expected_areas = expected("ios-app")
                if path == "scripts/test_app_store_audit.py":
                    # Unit tests of the audit run on Linux (contracts job).
                    expected_areas = expected()
                self.assertEqual(expected_areas, self.areas(path))

    def test_native_tree_encoder_runs_android_and_the_ipa(self):
        # AppleHost stages the encoder next to the iOS bridge, which compiles it.
        for path in (
            "android/app/src/main/cpp/pam_tree_encoder.cpp",
            "android/app/src/main/cpp/pam_tree_encoder.h",
        ):
            with self.subTest(path=path):
                self.assertEqual(expected("ios-app", "android"), self.areas(path))
        self.assertEqual(expected("android"), self.areas("android/app/src/main/cpp/pam_android_bridge.cpp"))

    def test_engine_and_classifier_run_every_area(self):
        for path in (
            "engine/src/pam_engine.c",
            "engine/tests/fixtures/fonts/Inter.ttf",
            "native/pam_native_engine.h",
            ".github/workflows/ci.yml",
            "scripts/ci-changed-areas.py",
            "scripts/accessibility-evidence.py",
            "scripts/cleanup-build-artifacts.sh",
        ):
            with self.subTest(path=path):
                self.assertEqual(expected(*subject.AREAS), self.areas(path))

    def test_php_sdk_and_cli_reach_the_ipa_not_the_swift_package(self):
        for path in (
            "packages/native/src/Protocol/PropKey.php",
            "packages/native/cli/Platform/AppleHost.php",
            "packages/native/bin/pam-native",
            "packages/native/composer.json",
        ):
            with self.subTest(path=path):
                self.assertEqual(expected("ios-app", "android"), self.areas(path))

    def test_sdk_tests_skip_the_ipa_and_fixtures_reach_the_swift_package(self):
        self.assertEqual(expected("android"), self.areas("packages/native/tests/cli/unit.php"))
        self.assertEqual(
            expected("ios", "android"),
            self.areas("packages/native/tests/Fixtures/crypto-vectors.json"),
        )

    def test_docs_benchmarks_and_markdown_run_no_platform(self):
        self.assertEqual(
            expected(),
            self.areas(
                "docs/performance.md",
                "benchmarks/baseline/REFERENCE.md",
                "benchmarks/baseline/idle_memory.py",
                "benchmarks/mobile/budgets.json",
                "scripts/ci-native-baseline-benchmark.sh",
                "packages/native/README.md",
                "ios/README.md",
                "certification/app-store/README.md",
                "README.md",
            ),
        )

    def test_the_quarantine_list_runs_no_platform(self):
        # ADR 0042: a pull request that quarantines a test runs no emulator
        # and no macOS job; the reader of the list changes every area.
        self.assertEqual(expected(), self.areas("ci/quarantine.txt"))
        for path in ("scripts/ci-quarantine.py", "scripts/ci-flaky-retry.py"):
            with self.subTest(path=path):
                self.assertEqual(expected(*subject.AREAS), self.areas(path))
        # Their unit tests run on Linux (contracts job).
        self.assertEqual(expected(), self.areas("scripts/test_ci_quarantine.py", "scripts/test_ci_flaky_retry.py"))

    def test_paths_other_workflows_own_run_no_platform_job(self):
        # composer-package.yml, ecosystem-*.yml and ios-bench.yml cover these
        # trees; the Linux contract jobs of ci.yml always run.
        self.assertEqual(
            expected(),
            self.areas("examples/showcase/app/Screens/Home.php", "certification/ecosystem/composer.lock", "editors/vscode/extension.js"),
        )

    def test_runtime_catalog_is_android_and_the_ipa(self):
        # ios:prepare resolves the iOS PHP runtime from $PAM_HOME/runtime/catalog.json.
        self.assertEqual(expected("ios-app", "android"), self.areas("runtime/catalog.json"))
        self.assertEqual(expected("android"), self.areas("scripts/prepare-android-runtime.sh"))


class GitRangeTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.repository = Path(self.temporary.name)
        self.git("init", "-q", "-b", "main")
        self.git("config", "user.email", "ci@example.invalid")
        self.git("config", "user.name", "CI")
        self.commit({"ios/Sources/PamNative/A.swift": "a", "android/A.kt": "a", "docs/a.md": "a"}, "base")

    def tearDown(self):
        self.temporary.cleanup()

    def git(self, *arguments):
        return subprocess.run(
            ["git", *arguments], cwd=self.repository, check=True, capture_output=True, text=True
        ).stdout.strip()

    def commit(self, files, message):
        for name, contents in files.items():
            path = self.repository / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(contents, encoding="utf-8")
        self.git("add", "-A")
        self.git("commit", "-q", "-m", message)
        return self.git("rev-parse", "HEAD")

    def run_script(self, *arguments):
        output = self.repository / "github-output"
        output.unlink(missing_ok=True)
        environment = {key: value for key, value in os.environ.items() if key != "GITHUB_OUTPUT"}
        result = subprocess.run(
            [sys.executable, str(SCRIPT), *arguments, "--github-output", str(output)],
            cwd=self.repository,
            capture_output=True,
            text=True,
            env=environment,
        )
        self.assertEqual(0, result.returncode, result.stderr)
        return dict(line.split("=", 1) for line in output.read_text(encoding="utf-8").splitlines()), result

    def test_a_merge_of_main_does_not_bring_main_files_into_the_pull_request(self):
        base = self.git("rev-parse", "HEAD")
        self.git("checkout", "-q", "-b", "feature")
        self.commit({"android/A.kt": "b"}, "kotlin")
        self.git("checkout", "-q", "main")
        main = self.commit({"ios/Sources/PamNative/A.swift": "main"}, "swift on main")
        self.git("checkout", "-q", "feature")
        self.git("merge", "-q", "--no-edit", "main")
        head = self.git("rev-parse", "HEAD")
        outputs, _ = self.run_script("--range", main, head)
        self.assertEqual({"ios": "false", "ios-app": "false", "android": "true"}, outputs)
        # Against the old base the Swift change of main would count.
        outputs, _ = self.run_script("--range", base, head)
        self.assertEqual("true", outputs["ios"])

    def test_a_branch_behind_main_counts_only_its_own_changes(self):
        # GitHub's base SHA is main's tip, which moved after the branch was
        # cut: diffing base..head would list main's Swift change as reverted.
        self.git("checkout", "-q", "-b", "feature")
        head = self.commit({"android/A.kt": "b"}, "kotlin")
        self.git("checkout", "-q", "main")
        main = self.commit({"ios/Sources/PamNative/A.swift": "main"}, "swift on main")
        outputs, _ = self.run_script("--range", main, head)
        self.assertEqual({"ios": "false", "ios-app": "false", "android": "true"}, outputs)

    def test_moving_a_file_out_of_ios_counts_as_an_ios_change(self):
        base = self.git("rev-parse", "HEAD")
        self.git("mv", "ios/Sources/PamNative/A.swift", "docs/A.swift.md")
        head = self.commit({}, "move")
        outputs, _ = self.run_script("--range", base, head)
        self.assertEqual("true", outputs["ios"])

    def test_unknown_commits_and_empty_diffs_run_every_area(self):
        head = self.git("rev-parse", "HEAD")
        outputs, result = self.run_script("--range", "0" * 40, head)
        self.assertEqual({"ios": "true", "ios-app": "true", "android": "true"}, outputs)
        self.assertIn("::warning::cannot list the changed files", result.stdout)
        outputs, _ = self.run_script("--range", head, head)
        self.assertEqual({"ios": "true", "ios-app": "true", "android": "true"}, outputs)

    def test_a_push_of_docs_only_runs_no_platform(self):
        # main went red on b1da51d4 (board #992), a commit of README.md and
        # CHANGELOG.md only, because a push ran every area.
        before = self.git("rev-parse", "HEAD")
        after = self.commit({"README.md": "install", "CHANGELOG.md": "docs"}, "docs")
        outputs, result = self.run_script("--push", before, after)
        self.assertEqual({"ios": "false", "ios-app": "false", "android": "false"}, outputs)
        self.assertIn("android: skipped", result.stderr)

    def test_a_push_counts_every_commit_since_the_previous_tip(self):
        before = self.git("rev-parse", "HEAD")
        self.commit({"android/A.kt": "b"}, "kotlin")
        after = self.commit({"docs/b.md": "b"}, "docs")
        outputs, _ = self.run_script("--push", before, after)
        self.assertEqual({"ios": "false", "ios-app": "false", "android": "true"}, outputs)

    def test_a_merge_pushed_to_main_counts_the_merged_branch(self):
        before = self.git("rev-parse", "HEAD")
        self.git("checkout", "-q", "-b", "feature")
        self.commit({"ios/Sources/PamNative/A.swift": "b"}, "swift")
        self.git("checkout", "-q", "main")
        self.commit({"docs/b.md": "b"}, "docs on main")
        self.git("merge", "-q", "--no-edit", "feature")
        after = self.git("rev-parse", "HEAD")
        outputs, _ = self.run_script("--push", before, after)
        self.assertEqual({"ios": "true", "ios-app": "true", "android": "false"}, outputs)

    def test_a_new_branch_a_forced_push_or_an_unknown_tip_runs_every_area(self):
        everything = {"ios": "true", "ios-app": "true", "android": "true"}
        base = self.git("rev-parse", "HEAD")
        after = self.commit({"README.md": "a"}, "docs")
        outputs, result = self.run_script("--push", "0" * 40, after)
        self.assertEqual(everything, outputs)
        self.assertIn("without a previous commit", result.stderr)
        # A forced push: the old tip is not an ancestor of the new one.
        self.git("checkout", "-q", "-b", "rewritten", base)
        rewritten = self.commit({"docs/c.md": "c"}, "rewritten")
        outputs, result = self.run_script("--push", after, rewritten)
        self.assertEqual(everything, outputs)
        self.assertIn("::warning::", result.stdout)
        self.assertIn("forced push", result.stdout)
        # The checkout does not have the old tip at all.
        outputs, result = self.run_script("--push", "1" * 40, after)
        self.assertEqual(everything, outputs)
        self.assertIn("::warning::cannot list the changed files", result.stdout)

    def test_all_runs_every_area(self):
        outputs, _ = self.run_script("--all")
        self.assertEqual({"ios": "true", "ios-app": "true", "android": "true"}, outputs)

    def test_files_from_classifies_a_list(self):
        listing = self.repository / "files.txt"
        listing.write_text("android/A.kt\nREADME.md\n", encoding="utf-8")
        outputs, result = self.run_script("--files-from", str(listing))
        self.assertEqual({"ios": "false", "ios-app": "false", "android": "true"}, outputs)
        self.assertIn("ios: skipped", result.stderr)
        self.assertIn("android: runs, android/A.kt", result.stderr)


if __name__ == "__main__":
    unittest.main()
