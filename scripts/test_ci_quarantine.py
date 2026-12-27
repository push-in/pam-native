import datetime as dt
import importlib.util
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent
SCRIPT = ROOT / "ci-quarantine.py"
SPEC = importlib.util.spec_from_file_location("ci_quarantine", SCRIPT)
assert SPEC is not None and SPEC.loader is not None
subject = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = subject
SPEC.loader.exec_module(subject)

ANDROID = "android dev.pam.nativeapp.render.PamModalRemountInstrumentedTest#aModal #992 2026-12-21"
IOS = "ios PamLiftedModalTests#testLift #936 2026-12-20"


class ParseTests(unittest.TestCase):
    def test_entries_comments_and_blank_lines(self):
        entries = subject.parse(f"# comment\n\n   # indented comment\n{ANDROID}\n{IOS}\n")
        self.assertEqual(
            [
                ("android", "dev.pam.nativeapp.render.PamModalRemountInstrumentedTest", "aModal", "#992", dt.date(2026, 12, 21), 4),
                ("ios", "PamLiftedModalTests", "testLift", "#936", dt.date(2026, 12, 20), 5),
            ],
            [(e.platform, e.test_class, e.method, e.card, e.since, e.line) for e in entries],
        )

    def test_malformed_lines_are_errors_not_skipped(self):
        for line, message in (
            ("android a.B#c #1", "got 3 fields"),
            ("android a.B#c #1 2026-12-21 extra", "got 5 fields"),
            ("windows a.B#c #1 2026-12-21", "platform"),
            ("android B#c #1 2026-12-21", "fully qualified"),
            ("android a.B #1 2026-12-21", "Class#method"),
            ("android a.B#c.d #1 2026-12-21", "Class#method"),
            ("ios Pam.Lifted#testLift #1 2026-12-21", "XCTestCase"),
            ("android a.B#c 992 2026-12-21", "card"),
            ("android a.B#c #0 2026-12-21", "card"),
            ("android a.B#c #1 21/12/2026", "YYYY-MM-DD"),
            ("android a.B#c #1 20261221", "YYYY-MM-DD"),
            ("android a.B#c #1 2026-02-30", "YYYY-MM-DD"),
        ):
            with self.subTest(line=line):
                with self.assertRaisesRegex(subject.QuarantineError, message):
                    subject.parse(line)

    def test_duplicates_and_more_than_eight_are_errors(self):
        with self.assertRaisesRegex(subject.QuarantineError, "already on line 1"):
            subject.parse(f"{ANDROID}\n{ANDROID}\n")
        eight = "".join(f"android a.B#test{n} #992 2026-12-21\n" for n in range(8))
        self.assertEqual(8, len(subject.parse(eight)))
        with self.assertRaisesRegex(subject.QuarantineError, "9 tests in quarantine, the limit is 8"):
            subject.parse(eight + "ios A#testNine #992 2026-12-21\n")

    def test_the_same_name_on_both_platforms_is_two_entries(self):
        self.assertEqual(2, len(subject.parse("android a.B#c #1 2026-12-21\nios B#c #1 2026-12-21\n")))

    def test_arguments_for_the_gate_and_the_quarantine_job(self):
        entries = subject.parse(f"{ANDROID}\nandroid a.B#c #1 2026-12-21\n{IOS}\n")
        self.assertEqual(
            {
                "android-exclude": "-Pandroid.testInstrumentationRunnerArguments.notClass="
                "dev.pam.nativeapp.render.PamModalRemountInstrumentedTest#aModal,a.B#c",
                "android-only": "-Pandroid.testInstrumentationRunnerArguments.class="
                "dev.pam.nativeapp.render.PamModalRemountInstrumentedTest#aModal,a.B#c",
                "android-count": "2",
                "ios-skip": "-skip-testing:PamNativeTests/PamLiftedModalTests/testLift",
                "ios-only": "-only-testing:PamNativeTests/PamLiftedModalTests/testLift",
                "ios-count": "1",
            },
            subject.arguments(entries),
        )
        self.assertEqual(
            {"android-exclude": "", "android-only": "", "android-count": "0", "ios-skip": "", "ios-only": "", "ios-count": "0"},
            subject.arguments([]),
        )

    def test_entries_from_fourteen_days_on_go_back_to_the_techlead(self):
        entries = subject.parse(f"{ANDROID}\n{IOS}\n")
        self.assertEqual([], subject.stale(entries, dt.date(2027, 1, 2)))
        self.assertEqual(["ios"], [e.platform for e in subject.stale(entries, dt.date(2027, 1, 3))])


class CommandTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.root = Path(self.temporary.name)
        android = self.root / "android/app/src/androidTest/java/dev/pam/nativeapp/render"
        android.mkdir(parents=True)
        (android / "PamModalRemountInstrumentedTest.kt").write_text(
            "class PamModalRemountInstrumentedTest {\n    @Test\n    fun aModal() {}\n}\n", encoding="utf-8"
        )
        ios = self.root / "ios/Tests/PamNativeTests"
        ios.mkdir(parents=True)
        (ios / "PamLiftedModalTests.swift").write_text(
            "final class PamLiftedModalTests: XCTestCase {\n    func testLift() throws {}\n}\n", encoding="utf-8"
        )
        self.list = self.root / "quarantine.txt"

    def tearDown(self):
        self.temporary.cleanup()

    def run_script(self, command, text, *extra):
        self.list.write_text(text, encoding="utf-8")
        return subprocess.run(
            [sys.executable, str(SCRIPT), command, "--file", str(self.list), "--root", str(self.root),
             "--today", "2026-12-21", "--github-output", str(self.root / "output"), *extra],
            capture_output=True, text=True,
        )

    def test_check_accepts_tests_that_exist(self):
        result = self.run_script("check", f"{ANDROID}\n{IOS}\n")
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertIn("2 of 8 tests in quarantine", result.stdout)
        self.assertNotIn("::warning", result.stdout)

    def test_check_rejects_a_typo_that_would_leave_the_test_in_the_gate(self):
        for text in (
            "android dev.pam.nativeapp.render.PamModalRemountInstrumentedTest#aModel #992 2026-12-21\n",
            "android dev.pam.nativeapp.PamModalRemountInstrumentedTest#aModal #992 2026-12-21\n",
            "ios PamLiftedModalTests#testLifted #936 2026-12-20\n",
            "ios PamLiftModalTests#testLift #936 2026-12-20\n",
        ):
            with self.subTest(text=text):
                result = self.run_script("check", text)
                self.assertEqual(1, result.returncode)
                self.assertIn("::error::ci/quarantine.txt:1: no ", result.stdout.replace(str(self.list), "ci/quarantine.txt"))

    def test_check_rejects_a_future_date_and_warns_on_an_old_one(self):
        result = self.run_script("check", "ios PamLiftedModalTests#testLift #936 2026-12-22\n")
        self.assertEqual(1, result.returncode)
        self.assertIn("after 2026-12-21", result.stdout)
        result = self.run_script("check", "ios PamLiftedModalTests#testLift #936 2026-12-07\n")
        self.assertEqual(0, result.returncode)
        self.assertIn("::warning::ios PamLiftedModalTests#testLift is in quarantine since 2026-12-07 (14 days)", result.stdout)

    def test_a_malformed_list_fails_both_commands(self):
        for command in ("check", "outputs"):
            with self.subTest(command=command):
                result = self.run_script(command, "android oops\n")
                self.assertEqual(1, result.returncode)
                self.assertIn("::error::", result.stdout)
                self.assertFalse((self.root / "output").exists())

    def test_outputs_go_to_the_step(self):
        result = self.run_script("outputs", f"{IOS}\n")
        self.assertEqual(0, result.returncode, result.stdout)
        output = dict(line.split("=", 1) for line in (self.root / "output").read_text().splitlines())
        self.assertEqual("", output["android-exclude"])
        self.assertEqual("-skip-testing:PamNativeTests/PamLiftedModalTests/testLift", output["ios-skip"])

    def test_the_repository_list_is_valid(self):
        result = subprocess.run([sys.executable, str(SCRIPT), "check"], capture_output=True, text=True)
        self.assertEqual(0, result.returncode, result.stdout)


# Stands in for scripts/ci-gradle-retry.sh in a copy of the repository: run n
# of the quarantine job reads its outcome for each test from plan.txt.
FAKE_GRADLE_RETRY = """#!/usr/bin/env bash
count_file=calls.txt
run=$(( $(cat "$count_file" 2>/dev/null || echo 0) + 1 ))
echo "$run" > "$count_file"
echo "$@" > "arguments-$run.txt"
outcome=$(sed -n "${run}p" plan.txt)
[ "$outcome" = none ] && exit 1
mkdir -p android/app/build/outputs/androidTest-results/connected/debug
body=""
[ "$outcome" = fail ] && body='<failure message="boom">boom</failure>'
printf '<testsuite><testcase classname="a.B" name="c">%s</testcase><testcase classname="a.B" name="d"/></testsuite>' "$body" \
  > android/app/build/outputs/androidTest-results/connected/debug/TEST.xml
[ "$outcome" = pass ]
"""


class QuarantineRunTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.root = Path(self.temporary.name)
        (self.root / "scripts").mkdir()
        for name in ("ci-android-quarantine.sh", "ci-quarantine.py"):
            shutil.copy2(ROOT / name, self.root / "scripts" / name)
        fake = self.root / "scripts" / "ci-gradle-retry.sh"
        fake.write_text(FAKE_GRADLE_RETRY, encoding="utf-8")
        fake.chmod(0o755)
        self.summary = self.root / "summary.md"

    def tearDown(self):
        self.temporary.cleanup()

    def run_job(self, *outcomes):
        (self.root / "plan.txt").write_text("\n".join(outcomes) + "\n", encoding="utf-8")
        environment = {**os.environ, "GITHUB_WORKSPACE": str(self.root), "GITHUB_STEP_SUMMARY": str(self.summary)}
        return subprocess.run(
            ["bash", "scripts/ci-android-quarantine.sh", str(len(outcomes)),
             "-Pandroid.testInstrumentationRunnerArguments.class=a.B#c,a.B#d"],
            cwd=self.root, capture_output=True, text=True, env=environment,
        )

    def test_every_run_green(self):
        result = self.run_job("pass", "pass", "pass")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("- `a.B#c`: passed 3 of 3", self.summary.read_text())
        self.assertEqual(
            ":app:connectedDebugAndroidTest -Pandroid.testInstrumentationRunnerArguments.class=a.B#c,a.B#d",
            (self.root / "arguments-1.txt").read_text().split(" ", 4)[-1].strip(),
        )
        runs = sorted(p.name for p in (self.root / "android/app/build/outputs/quarantine").iterdir())
        self.assertEqual(["run-1", "run-2", "run-3"], runs)

    def test_a_failed_or_missing_run_keeps_going_and_fails_the_job(self):
        result = self.run_job("pass", "fail", "none", "pass", "pass")
        self.assertEqual(1, result.returncode)
        self.assertEqual("5", (self.root / "calls.txt").read_text().strip())
        text = self.summary.read_text()
        # Run 3 produced no XML: it counts as a run nobody passed.
        self.assertIn("- `a.B#c`: passed 3 of 5", text)
        self.assertIn("- `a.B#d`: passed 4 of 5", text)

    def test_no_result_at_all_fails(self):
        result = self.run_job("none", "none")
        self.assertEqual(1, result.returncode)
        self.assertIn("no test result", self.summary.read_text())


if __name__ == "__main__":
    unittest.main()
