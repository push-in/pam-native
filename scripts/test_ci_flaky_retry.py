import json
import os
import subprocess
import sys
import tempfile
import textwrap
import time
import unittest
import xml.etree.ElementTree as ET
from pathlib import Path

ROOT = Path(__file__).resolve().parent
SCRIPT = ROOT / "ci-flaky-retry.py"

RENDER = "dev.pam.nativeapp.render"

# Stands in for connectedDebugAndroidTest. plan.json maps each attempt (1, 2)
# to the outcome of every test: pass, fail or missing (never ran). Like the
# Gradle task it writes one JUnit XML for the tests the class filter selects,
# and exits 1 when one of them failed.
FAKE_GRADLE = textwrap.dedent(
    """
    import json, sys
    from pathlib import Path
    workspace = Path(sys.argv[1])
    arguments = sys.argv[2:]
    plan = json.loads((workspace / "plan.json").read_text())
    calls = workspace / "calls.json"
    history = json.loads(calls.read_text()) if calls.exists() else []
    history.append(arguments)
    calls.write_text(json.dumps(history))
    with open(workspace / "events.log", "a") as events:
        events.write("gradle\\n")
    attempt = plan["attempts"][len(history) - 1]
    print("> Task :app:connectedDebugAndroidTest")
    if attempt.get("output"):
        print(attempt["output"])
    if attempt.get("no_xml"):
        sys.exit(attempt.get("status", 1))
    selected = None
    prefix = "-Pandroid.testInstrumentationRunnerArguments.class="
    for argument in arguments:
        if argument.startswith(prefix):
            selected = argument[len(prefix):].split(",")
    def chosen(test):
        classname, name = test.split("#")
        return selected is None or classname in selected or classname + "#" + name.split("[")[0] in selected
    cases = []
    failed = 0
    for test, outcome in attempt["tests"].items():
        if not chosen(test) or outcome == "missing":
            continue
        classname, name = test.split("#")
        body = '<failure message="boom on attempt %d">java.lang.AssertionError: boom\\n\\tat x</failure>' % len(history) if outcome == "fail" else ""
        failed += outcome == "fail"
        cases.append('<testcase name="%s" classname="%s" time="0.1">%s</testcase>' % (name, classname, body))
    results = workspace / "results" / "debug" / "flavor"
    results.mkdir(parents=True, exist_ok=True)
    (results / "TEST-emulator-5554 - 16-_app-.xml").write_text(
        '<?xml version="1.0" encoding="UTF-8"?><testsuite name="x" tests="%d" failures="%d" errors="0" skipped="0">%s</testsuite>'
        % (len(cases), failed, "".join(cases))
    )
    sys.exit(attempt.get("status", 1 if failed else 0))
    """
)

# Stands in for adb on the PATH: logs each call to events.log (as the fake
# Gradle does, so the order shows) and answers from adb.json: "dead" never
# lets wait-for-device return, "boot_completed" is the getprop answer and
# "fail" lists shell commands that print an error (adb shell exits 0 anyway).
FAKE_ADB = textwrap.dedent(
    """
    import json, sys, time
    from pathlib import Path
    workspace = Path(__file__).resolve().parent.parent
    plan_file = workspace / "adb.json"
    plan = json.loads(plan_file.read_text()) if plan_file.exists() else {}
    arguments = sys.argv[1:]
    with open(workspace / "events.log", "a") as events:
        events.write("adb " + " ".join(arguments) + "\\n")
    if arguments == ["wait-for-device"]:
        if plan.get("dead"):
            time.sleep(30)
        sys.exit(0)
    command = " ".join(arguments[1:])
    if command == "getprop sys.boot_completed":
        print(plan.get("boot_completed", "1"))
    elif command in plan.get("fail", []):
        print("cmd: Can't find service: device_state")
    else:
        print({
            "wm size": "Physical size: 1080x2400",
            "wm density": "Physical density: 420",
            "settings get system font_scale": "null",
        }.get(command, ""))
    """
)

STATE = ["adb shell wm size", "adb shell wm density", "adb shell settings get system font_scale"]
RESTORE = [
    "adb wait-for-device",
    "adb shell getprop sys.boot_completed",
    "adb shell wm size reset",
    "adb shell wm density reset",
    "adb shell settings put system font_scale 1.0",
    "adb shell cmd device_state state reset",
    "adb shell input keyevent KEYCODE_WAKEUP",
    "adb shell wm dismiss-keyguard",
    "adb shell input keyevent KEYCODE_HOME",
]


class AndroidRetryTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.workspace = Path(self.temporary.name)
        (self.workspace / "gradle.py").write_text(FAKE_GRADLE, encoding="utf-8")
        bin_directory = self.workspace / "bin"
        bin_directory.mkdir()
        fake_adb = bin_directory / "adb"
        fake_adb.write_text(f"#!{sys.executable}\n{FAKE_ADB}", encoding="utf-8")
        fake_adb.chmod(0o755)
        self.path = f"{bin_directory}{os.pathsep}{os.environ.get('PATH', '')}"
        self.summary = self.workspace / "summary.md"

    def tearDown(self):
        self.temporary.cleanup()

    def run_retry(self, attempts, *extra, adb=None, options=()):
        (self.workspace / "plan.json").write_text(json.dumps({"attempts": attempts}), encoding="utf-8")
        if adb is not None:
            (self.workspace / "adb.json").write_text(json.dumps(adb), encoding="utf-8")
        environment = {**os.environ, "GITHUB_STEP_SUMMARY": str(self.summary), "PATH": self.path}
        result = subprocess.run(
            [
                sys.executable, str(SCRIPT),
                "--report-dir", str(self.workspace / "report"),
                "--label", "API 36",
                "android", "--results", str(self.workspace / "results"), *options,
                "--", sys.executable, str(self.workspace / "gradle.py"), str(self.workspace),
                ":app:connectedDebugAndroidTest", *extra,
            ],
            capture_output=True, text=True, env=environment,
        )
        calls_file = self.workspace / "calls.json"
        calls = json.loads(calls_file.read_text()) if calls_file.exists() else []
        return result, calls

    def events(self):
        path = self.workspace / "events.log"
        return path.read_text(encoding="utf-8").splitlines() if path.exists() else []

    def results(self):
        files = sorted((self.workspace / "results").rglob("*.xml"))
        self.assertEqual(1, len(files), files)
        root = ET.parse(files[0]).getroot()
        return root, {
            f"{case.attrib['classname']}#{case.attrib['name']}": "fail" if case.find("failure") is not None else "pass"
            for case in root.iter("testcase")
        }

    def flaky_lines(self):
        path = self.workspace / "report" / "flaky-retried.txt"
        return path.read_text(encoding="utf-8").splitlines() if path.exists() else []

    def test_a_green_run_is_not_retried_or_reported(self):
        tests = {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "pass"}
        result, calls = self.run_retry([{"tests": tests}])
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual(1, len(calls))
        self.assertEqual([], self.flaky_lines())
        self.assertFalse(self.summary.exists())
        self.assertNotIn("::warning", result.stdout)

    def test_a_test_that_passes_on_the_retry_leaves_the_job_green_and_reported(self):
        first = {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "fail", f"{RENDER}.C#three": "pass"}
        second = {**first, f"{RENDER}.B#two": "pass"}
        result, calls = self.run_retry(
            [{"tests": first}, {"tests": second}],
            # The API 30 entry and the large screens already pass a class
            # filter: the retry replaces it, and keeps notClass.
            f"-Pandroid.testInstrumentationRunnerArguments.class={RENDER}.A,{RENDER}.B,{RENDER}.C",
            "-Pandroid.testInstrumentationRunnerArguments.notClass=x.Q#q",
        )
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual(2, len(calls))
        self.assertEqual(
            [
                ":app:connectedDebugAndroidTest",
                "-Pandroid.testInstrumentationRunnerArguments.notClass=x.Q#q",
                f"-Pandroid.testInstrumentationRunnerArguments.class={RENDER}.B#two",
            ],
            calls[1],
        )
        root, outcomes = self.results()
        # One result per test: the evidence job needs each check exactly once.
        self.assertEqual({test: "pass" for test in first}, outcomes)
        self.assertEqual(("3", "0", "0"), (root.get("tests"), root.get("failures"), root.get("errors")))
        # The first attempt's failure message goes with the name.
        self.assertEqual([f"flaky-retried android API 36 {RENDER}.B#two: boom on attempt 1"], self.flaky_lines())
        self.assertIn(f"flaky-retried android API 36 {RENDER}.B#two", self.summary.read_text())
        self.assertIn(f"::warning title=flaky-retried::{RENDER}.B#two (API 36)", result.stdout)

    def test_a_test_that_fails_both_attempts_fails_the_job(self):
        first = {f"{RENDER}.A#one": "fail", f"{RENDER}.B#two": "fail", f"{RENDER}.C#three": "pass"}
        second = {**first, f"{RENDER}.A#one": "pass"}
        result, calls = self.run_retry([{"tests": first}, {"tests": second}])
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(2, len(calls))
        self.assertIn(f"::error::{RENDER}.B#two (API 36) failed on both attempts", result.stdout)
        _, outcomes = self.results()
        self.assertEqual(
            {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "fail", f"{RENDER}.C#three": "pass"}, outcomes
        )
        # The one that did pass on the retry still counts toward quarantine.
        self.assertEqual(1, len(self.flaky_lines()))
        self.assertIn(f"{RENDER}.A#one", self.flaky_lines()[0])

    def test_never_more_than_one_retry(self):
        tests = {f"{RENDER}.A#one": "fail"}
        result, calls = self.run_retry([{"tests": tests}, {"tests": tests}, {"tests": {f"{RENDER}.A#one": "pass"}}])
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(2, len(calls))

    def test_a_retry_without_results_fails(self):
        result, calls = self.run_retry([{"tests": {f"{RENDER}.A#one": "fail"}}, {"no_xml": True, "status": 1}])
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(2, len(calls))
        self.assertIn("failed on both attempts", result.stdout)

    def test_a_retry_whose_command_fails_after_green_tests_fails(self):
        result, calls = self.run_retry(
            [{"tests": {f"{RENDER}.A#one": "fail"}}, {"tests": {f"{RENDER}.A#one": "pass"}, "status": 2}]
        )
        self.assertEqual(2, result.returncode)
        self.assertIn("the retry exited with 2 although its tests passed", result.stdout)

    def test_a_failure_without_results_is_not_retried(self):
        result, calls = self.run_retry([{"no_xml": True, "status": 3}])
        self.assertEqual(3, result.returncode)
        self.assertEqual(1, len(calls))
        self.assertIn("no test results", result.stdout)

    def test_a_failure_the_results_do_not_show_is_not_retried(self):
        result, calls = self.run_retry([{"tests": {f"{RENDER}.A#one": "pass"}, "status": 1}])
        self.assertEqual(1, result.returncode)
        self.assertEqual(1, len(calls))
        self.assertIn("not a test failure", result.stdout)

    def test_a_run_that_stopped_early_runs_whole_once_more(self):
        first = {f"{RENDER}.A#one": "fail", f"{RENDER}.B#two": "missing"}
        result, calls = self.run_retry(
            [
                {"tests": first, "output": "Test run failed to complete. Instrumentation run failed due to Process crashed."},
                {"tests": {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "pass"}},
            ],
            f"-Pandroid.testInstrumentationRunnerArguments.class={RENDER}.A,{RENDER}.B",
        )
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual(calls[0], calls[1])
        _, outcomes = self.results()
        self.assertEqual({f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "pass"}, outcomes)
        self.assertEqual(1, len(self.flaky_lines()))

    def test_a_crash_with_no_failed_result_is_still_reported(self):
        result, _ = self.run_retry(
            [
                {"tests": {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "missing"}, "status": 1,
                 "output": "Test run failed to complete. Expected 2 tests, received 1"},
                {"tests": {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "pass"}},
            ]
        )
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual(["flaky-retried android API 36 instrumentation: stopped before the last test"], self.flaky_lines())

    def test_a_green_run_prints_the_device_and_does_not_reset_it(self):
        result, _ = self.run_retry([{"tests": {f"{RENDER}.A#one": "pass"}}])
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual([*STATE, "gradle"], self.events())
        self.assertIn(
            "device before attempt 1: wm size: Physical size: 1080x2400 | wm density: Physical density: 420"
            " | settings get system font_scale: null",
            result.stdout,
        )

    def test_the_device_is_restored_before_the_failed_tests_run_again(self):
        result, _ = self.run_retry(
            [{"tests": {f"{RENDER}.A#one": "fail"}}, {"tests": {f"{RENDER}.A#one": "pass"}}]
        )
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual([*STATE, "gradle", *RESTORE, *STATE, "gradle"], self.events())
        self.assertIn("device before attempt 2:", result.stdout)

    def test_the_device_is_restored_before_a_stopped_run_runs_again(self):
        # A test that changed wm size and crashed before its @After must not
        # leave the whole second run on a tablet-sized screen.
        result, calls = self.run_retry(
            [
                {"tests": {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "missing"}, "status": 1,
                 "output": "Test run failed to complete. Instrumentation run failed due to Process crashed."},
                {"tests": {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "pass"}},
            ]
        )
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual(2, len(calls))
        self.assertEqual([*STATE, "gradle", *RESTORE, *STATE, "gradle"], self.events())

    def test_an_emulator_that_does_not_come_back_gets_no_second_attempt(self):
        started = time.monotonic()
        result, calls = self.run_retry(
            [{"tests": {f"{RENDER}.A#one": "fail"}}, {"tests": {f"{RENDER}.A#one": "pass"}}],
            adb={"dead": True}, options=("--device-timeout", "1"),
        )
        self.assertLess(time.monotonic() - started, 20)
        self.assertEqual(1, result.returncode)
        self.assertEqual(1, len(calls))
        self.assertIn(
            f"::error::the emulator did not come back after {RENDER}.A#one within 1 s: no second attempt", result.stdout
        )
        self.assertEqual([*STATE, "gradle", "adb wait-for-device"], self.events())
        self.assertEqual([], self.flaky_lines())
        # The job fails with the first attempt's results still where the upload and report steps read them.
        _, cases = self.results()
        self.assertEqual({f"{RENDER}.A#one": "fail"}, cases)

    def test_an_emulator_that_does_not_finish_booting_gets_no_second_attempt(self):
        result, calls = self.run_retry(
            [
                {"tests": {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "missing"}, "status": 1,
                 "output": "Test run failed to complete. Expected 2 tests, received 1"},
                {"tests": {f"{RENDER}.A#one": "pass", f"{RENDER}.B#two": "pass"}},
            ],
            adb={"boot_completed": "0"}, options=("--device-timeout", "1"),
        )
        self.assertEqual(1, result.returncode)
        self.assertEqual(1, len(calls))
        self.assertIn("the emulator did not come back after the instrumentation stopped within 1 s", result.stdout)
        self.assertNotIn("adb shell wm size reset", self.events())
        _, cases = self.results()
        self.assertEqual({f"{RENDER}.A#one": "pass"}, cases)

    def test_a_reset_command_that_fails_is_logged_and_the_retry_goes_on(self):
        result, calls = self.run_retry(
            [{"tests": {f"{RENDER}.A#one": "fail"}}, {"tests": {f"{RENDER}.A#one": "pass"}}],
            adb={"fail": ["cmd device_state state reset"]},
        )
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual(2, len(calls))
        self.assertIn(
            "::warning::device reset `cmd device_state state reset` failed (cmd: Can't find service: device_state):"
            " continuing",
            result.stdout,
        )
        self.assertEqual(1, result.stdout.count("::warning::device reset"))
        self.assertEqual([*STATE, "gradle", *RESTORE, *STATE, "gradle"], self.events())

    def test_a_parameterised_method_is_retried_by_method(self):
        first = {f"{RENDER}.P#case[0]": "pass", f"{RENDER}.P#case[1]": "fail"}
        second = {f"{RENDER}.P#case[0]": "pass", f"{RENDER}.P#case[1]": "pass"}
        result, calls = self.run_retry([{"tests": first}, {"tests": second}])
        self.assertEqual(0, result.returncode, result.stdout)
        self.assertEqual(f"-Pandroid.testInstrumentationRunnerArguments.class={RENDER}.P#case", calls[1][-1])
        _, outcomes = self.results()
        self.assertEqual({f"{RENDER}.P#case[0]": "pass", f"{RENDER}.P#case[1]": "pass"}, outcomes)


def ios_case(name, *results, message="XCTAssertEqual failed"):
    children = []
    for index, result in enumerate(results, start=1):
        repetition = {"nodeType": "Repetition", "name": f"Repetition {index}", "result": result}
        if result == "Failed":
            repetition["children"] = [{"nodeType": "Failure Message", "name": f"{message}\nmore", "result": "Failed"}]
        children.append(repetition)
    case = {
        "nodeType": "Test Case",
        "name": f"{name.split('/')[-1]}()",
        "nodeIdentifier": name,
        "result": "Failed" if results and results[-1] == "Failed" else "Passed",
    }
    if len(results) > 1:
        case["children"] = children
    return case


class IosReportTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.workspace = Path(self.temporary.name)

    def tearDown(self):
        self.temporary.cleanup()

    def document(self, *cases):
        return {
            "devices": [],
            "testNodes": [{
                "nodeType": "Test Plan",
                "name": "PamNative",
                "children": [{
                    "nodeType": "Unit test bundle",
                    "name": "PamNativeTests",
                    "children": [{"nodeType": "Test Suite", "name": "Suite", "children": list(cases)}],
                }],
            }],
        }

    def report(self, document):
        tests = self.workspace / "tests.json"
        tests.write_text(document if isinstance(document, str) else json.dumps(document), encoding="utf-8")
        result = subprocess.run(
            [sys.executable, str(SCRIPT), "--report-dir", str(self.workspace / "report"), "--label", "UIKit",
             "ios-report", str(tests)],
            capture_output=True, text=True, env={k: v for k, v in os.environ.items() if k != "GITHUB_STEP_SUMMARY"},
        )
        report = self.workspace / "report" / "flaky-retried.txt"
        return result, report.read_text(encoding="utf-8").splitlines() if report.exists() else []

    def test_a_test_that_failed_then_passed_is_reported(self):
        result, lines = self.report(self.document(
            ios_case("PamLiftedModalTests/testLift()", "Failed", "Passed", message="timed out"),
            ios_case("PamVisibleAutoplayTests/testPlay()", "Passed"),
            ios_case("PamHotReloadTests/testReload()", "Failed", "Failed"),
        ))
        self.assertEqual(0, result.returncode)
        self.assertEqual(["flaky-retried ios UIKit PamLiftedModalTests/testLift(): timed out"], lines)
        self.assertIn("::warning title=flaky-retried::PamLiftedModalTests/testLift() (UIKit)", result.stdout)

    def test_repetitions_under_a_device_node_count(self):
        case = ios_case("A/testB()", "Passed")
        case["children"] = [{"nodeType": "Device", "name": "iPhone", "children": [
            {"nodeType": "Repetition", "name": "Repetition 1", "result": "Failed"},
            {"nodeType": "Repetition", "name": "Repetition 2", "result": "Passed"},
        ]}]
        _, lines = self.report(self.document(case))
        self.assertEqual(["flaky-retried ios UIKit A/testB(): no failure message"], lines)

    def test_a_report_it_cannot_read_warns_without_failing_the_job(self):
        for document in ("not json", {"devices": []}):
            with self.subTest(document=document):
                result, lines = self.report(document)
                self.assertEqual(0, result.returncode)
                self.assertEqual([], lines)
                self.assertIn("::warning title=flaky-retried::", result.stdout)


if __name__ == "__main__":
    unittest.main()
