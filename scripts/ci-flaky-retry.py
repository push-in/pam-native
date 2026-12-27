#!/usr/bin/env python3
"""One more attempt for the tests that failed, never silent (ADR 0042).

android -- <command...>
    Runs the instrumented tests command (connectedDebugAndroidTest). When it
    fails, reads the JUnit XML results and runs the command once more with
    only the methods that failed. A run that did not complete (the
    instrumentation process crashed) is run once more in full, since the
    tests after the crash have no result. A failure the XML does not show
    (a build error) or a missing XML is not retried. Afterwards the results
    directory holds one result per test: the first attempt's, with each
    retried test replaced by its second attempt.

    Before the second attempt the emulator is restored: the script waits for
    it (`adb wait-for-device` and `sys.boot_completed`, up to
    --device-timeout seconds, with no second attempt on a device that does
    not come back) and resets what the configuration tests change and put
    back in their @After, which a crash skips: `wm size`, `wm density`,
    `font_scale`, the fold state, the lock screen and the foreground app.
    A reset command that fails is logged and the retry goes on. The size,
    density and font scale are printed before each attempt.

ios-report <tests.json>
    Reads `xcrun xcresulttool get test-results tests` after an xcodebuild
    run with -retry-tests-on-failure and reports the tests that failed and
    then passed.

A test that passes only on the second attempt leaves the job green, and is
reported three ways: a ::warning::, a "flaky-retried" line in the job
summary and a line in <report-dir>/flaky-retried.txt, which the job uploads.
A test that fails both attempts fails the job.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import xml.etree.ElementTree as ET
from dataclasses import dataclass
from pathlib import Path

RUNNER_CLASS = "-Pandroid.testInstrumentationRunnerArguments.class="
# ddmlib's messages when the instrumentation stops before the last test.
INCOMPLETE_RUN = re.compile(r"Test run failed to complete|Instrumentation run failed")
PARAMETERS = re.compile(r"\[[^\]]*\]$")
# What the configuration tests change and restore in @After (wm size/density,
# font_scale, device_state), in the order a person would undo it. The fold
# state needs API 31+: on older images the command fails and is skipped.
DEVICE_RESET = (
    ("wm", "size", "reset"),
    ("wm", "density", "reset"),
    ("settings", "put", "system", "font_scale", "1.0"),
    ("cmd", "device_state", "state", "reset"),
    ("input", "keyevent", "KEYCODE_WAKEUP"),
    ("wm", "dismiss-keyguard"),
    ("input", "keyevent", "KEYCODE_HOME"),
)
DEVICE_STATE = (("wm", "size"), ("wm", "density"), ("settings", "get", "system", "font_scale"))
ADB_COMMAND_SECONDS = 15


@dataclass(frozen=True)
class Failure:
    test: str
    message: str


def first_line(text: str | None) -> str:
    for line in (text or "").splitlines():
        if line.strip():
            return line.strip()[:240]
    return "no failure message"


def record(platform: str, label: str, flaky: list[Failure], report_dir: Path) -> None:
    if not flaky:
        return
    report_dir.mkdir(parents=True, exist_ok=True)
    lines = [f"flaky-retried {platform} {label} {failure.test}: {failure.message}" for failure in flaky]
    with open(report_dir / "flaky-retried.txt", "a", encoding="utf-8") as handle:
        handle.write("".join(f"{line}\n" for line in lines))
    summary = os.environ.get("GITHUB_STEP_SUMMARY")
    if summary:
        with open(summary, "a", encoding="utf-8") as handle:
            handle.write("".join(f"- `{line}`\n" for line in lines))
    for failure in flaky:
        print(
            f"::warning title=flaky-retried::{failure.test} ({label}) failed and then passed on the retry: "
            f"{failure.message}. It counts toward ci/quarantine.txt (ADR 0042)."
        )


# Android ---------------------------------------------------------------------


def test_name(case: ET.Element) -> str:
    # A parameterised method reports name[0]; the runner filters by method.
    return f"{case.attrib.get('classname', '')}#{PARAMETERS.sub('', case.attrib.get('name', ''))}"


def problem(case: ET.Element) -> ET.Element | None:
    found = case.find("failure")
    return found if found is not None else case.find("error")


def read_results(directory: Path) -> dict[Path, ET.ElementTree]:
    if not directory.is_dir():
        return {}
    trees: dict[Path, ET.ElementTree] = {}
    for path in sorted(directory.rglob("*.xml")):
        trees[path.relative_to(directory)] = ET.parse(path)
    return trees


def failures(trees: dict[Path, ET.ElementTree]) -> list[Failure]:
    found: dict[str, Failure] = {}
    for tree in trees.values():
        for case in tree.getroot().iter("testcase"):
            element = problem(case)
            if element is not None:
                name = test_name(case)
                found.setdefault(name, Failure(name, first_line(element.attrib.get("message") or element.text)))
    return list(found.values())


def recount(tree: ET.ElementTree) -> None:
    root = tree.getroot()
    suites = [root] if root.tag == "testsuite" else list(root.iter("testsuite"))
    for suite in suites:
        cases = suite.findall("testcase")
        suite.set("tests", str(len(cases)))
        suite.set("failures", str(sum(case.find("failure") is not None for case in cases)))
        suite.set("errors", str(sum(case.find("failure") is None and case.find("error") is not None for case in cases)))
        suite.set("skipped", str(sum(case.find("skipped") is not None for case in cases)))


def merge(first: dict[Path, ET.ElementTree], retry: dict[Path, ET.ElementTree]) -> list[str]:
    """Replaces each failed case of the first attempt with its retry; returns
    the tests that still fail."""
    retried: dict[str, list[ET.Element]] = {}
    for tree in retry.values():
        for case in tree.getroot().iter("testcase"):
            retried.setdefault(test_name(case), []).append(case)
    still_failing: list[str] = []
    for tree in first.values():
        suites = [element for element in tree.getroot().iter() if element.find("testcase") is not None]
        for suite in suites:
            for index, case in enumerate(list(suite)):
                if case.tag != "testcase" or problem(case) is None:
                    continue
                name = test_name(case)
                # A parameterised method reruns every parameter: pick the same one.
                second = next(
                    (other for other in retried.get(name, []) if other.attrib.get("name") == case.attrib.get("name")),
                    None,
                )
                if second is None:
                    still_failing.append(name)
                    continue
                suite.remove(case)
                suite.insert(index, second)
                if problem(second) is not None:
                    still_failing.append(name)
        recount(tree)
    return sorted(set(still_failing))


def run(command: list[str]) -> tuple[int, bool]:
    """Runs a command, echoing its output; returns its status and whether the
    instrumentation stopped before the last test."""
    process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, errors="replace")
    assert process.stdout is not None
    incomplete = False
    for line in process.stdout:
        sys.stdout.write(line)
        sys.stdout.flush()
        incomplete = incomplete or INCOMPLETE_RUN.search(line) is not None
    return process.wait(), incomplete


def adb(arguments: tuple[str, ...], timeout: float) -> tuple[int, str]:
    """Runs adb; raises FileNotFoundError without adb and TimeoutExpired."""
    completed = subprocess.run(
        ["adb", *arguments], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, errors="replace",
        timeout=timeout,
    )
    return completed.returncode, completed.stdout.strip()


def print_device_state(attempt: int) -> None:
    """Logs the size, density and font scale the attempt starts with."""
    values: list[str] = []
    for command in DEVICE_STATE:
        try:
            status, output = adb(("shell", *command), ADB_COMMAND_SECONDS)
        except FileNotFoundError:
            print(f"device before attempt {attempt}: adb is not on the PATH", flush=True)
            return
        except subprocess.TimeoutExpired:
            status, output = 1, "timed out"
        shown = "; ".join(line.strip() for line in output.splitlines() if line.strip()) or "(empty)"
        values.append(f"{' '.join(command)}: {shown}" + ("" if status == 0 else f" (exit {status})"))
    print(f"device before attempt {attempt}: " + " | ".join(values), flush=True)


def restore_device(after: str, timeout: float) -> bool:
    """Waits for the emulator and undoes what a crashed test left changed.
    False when the emulator does not come back within `timeout` seconds."""
    deadline = time.monotonic() + timeout
    dead = f"::error::the emulator did not come back after {after} within {timeout:g} s: no second attempt"
    try:
        adb(("wait-for-device",), timeout)
        while True:
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                print(dead)
                return False
            status, output = adb(("shell", "getprop", "sys.boot_completed"), min(remaining, ADB_COMMAND_SECONDS))
            if status == 0 and output == "1":
                break
            time.sleep(min(1.0, max(deadline - time.monotonic(), 0)))
    except FileNotFoundError:
        print("::warning::adb is not on the PATH: the device is not restored before the second attempt")
        return True
    except subprocess.TimeoutExpired:
        print(dead)
        return False
    print("Restoring the device before the second attempt", flush=True)
    for command in DEVICE_RESET:
        try:
            status, output = adb(("shell", *command), ADB_COMMAND_SECONDS)
        except subprocess.TimeoutExpired:
            status, output = 1, f"timed out after {ADB_COMMAND_SECONDS} s"
        # `adb shell` exits 0 on old images even when the command fails: the output tells.
        if status != 0 or re.search(r"(?i)error|exception|unknown command|not found|can't find", output):
            print(f"::warning::device reset `{' '.join(command)}` failed ({first_line(output)}): continuing")
    return True


def retry_command(command: list[str], tests: list[str]) -> list[str]:
    kept = [argument for argument in command if not argument.startswith(RUNNER_CLASS)]
    return [*kept, RUNNER_CLASS + ",".join(tests)]


def write_results(directory: Path, trees: dict[Path, ET.ElementTree]) -> None:
    if directory.exists():
        shutil.rmtree(directory)
    for relative, tree in trees.items():
        destination = directory / relative
        destination.parent.mkdir(parents=True, exist_ok=True)
        tree.write(destination, encoding="UTF-8", xml_declaration=True)


def android(results: Path, report_dir: Path, label: str, command: list[str], device_timeout: float = 60) -> int:
    print_device_state(1)
    status, incomplete = run(command)
    if status == 0:
        return 0
    try:
        first = read_results(results)
    except ET.ParseError as error:
        print(f"::error::cannot read the test results in {results}: {error}; no retry")
        return status
    if not first:
        print(f"::error::the command failed with no test results in {results}: not a test failure, no retry")
        return status
    failed = failures(first)
    if not failed and not incomplete:
        print("::error::the command failed but every test result passed: not a test failure, no retry")
        return status

    # Before the first attempt's results move away: with no second attempt they
    # stay where the upload and report steps read them.
    after = failed[0].test if failed else "the instrumentation stopped"
    if not restore_device(after, device_timeout):
        return status
    print_device_state(2)
    with tempfile.TemporaryDirectory() as keep:
        # The retry's results must not mix with the first attempt's.
        saved = Path(keep) / "first-attempt"
        shutil.move(results, saved)
        if incomplete:
            print("::warning::the instrumentation stopped before the last test: running the whole command once more")
            second_status, second_incomplete = run(command)
            if second_status == 0 and not second_incomplete:
                record("android", label, failed or [Failure("instrumentation", "stopped before the last test")], report_dir)
                return 0
            print("::error::the second attempt failed too")
            return second_status or 1

        names = [failure.test for failure in failed]
        print(f"Retrying {len(names)} failed test(s) once: {', '.join(names)}", flush=True)
        second_status, _ = run(retry_command(command, names))
        try:
            second = read_results(results)
        except ET.ParseError as error:
            print(f"::error::cannot read the retry's test results: {error}")
            second = {}
        first = read_results(saved)
        still_failing = merge(first, second)
        write_results(results, first)

    flaky = [failure for failure in failed if failure.test not in still_failing]
    if second_status == 0 and not still_failing:
        record("android", label, flaky, report_dir)
        return 0
    for test in still_failing:
        print(f"::error::{test} ({label}) failed on both attempts")
    if not still_failing:
        print(f"::error::the retry exited with {second_status} although its tests passed")
    record("android", label, flaky, report_dir)
    return second_status or 1


# iOS -------------------------------------------------------------------------


def ios_flaky(document: object) -> list[Failure]:
    """Test cases whose repetitions include a failure and end with a pass."""
    found: list[Failure] = []

    def repetitions(node: dict) -> list[dict]:
        nested: list[dict] = []
        for child in node.get("children") or []:
            if not isinstance(child, dict):
                continue
            if child.get("nodeType") == "Repetition":
                nested.append(child)
            elif child.get("nodeType") in ("Device", "Test Plan Configuration", "Arguments"):
                nested.extend(repetitions(child))
        return nested

    def message(node: dict) -> str:
        for child in node.get("children") or []:
            if isinstance(child, dict) and child.get("nodeType") == "Failure Message":
                return first_line(child.get("name"))
        return "no failure message"

    def walk(node: object) -> None:
        if isinstance(node, list):
            for child in node:
                walk(child)
            return
        if not isinstance(node, dict):
            return
        if node.get("nodeType") == "Test Case":
            runs = repetitions(node)
            failed = [run for run in runs if run.get("result") == "Failed"]
            if failed and runs[-1].get("result") == "Passed":
                identifier = node.get("nodeIdentifier") or node.get("name") or "unknown test"
                found.append(Failure(str(identifier), message(failed[0])))
            return
        walk(node.get("children"))

    walk(document.get("testNodes") if isinstance(document, dict) else None)
    return found


def ios_report(path: Path, report_dir: Path, label: str) -> int:
    try:
        document = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as error:
        print(f"::warning title=flaky-retried::cannot read {path} ({error}): the retried iOS tests are not listed")
        return 0
    if not isinstance(document, dict) or not isinstance(document.get("testNodes"), list):
        print(f"::warning title=flaky-retried::{path} has no testNodes: the retried iOS tests are not listed")
        return 0
    record("ios", label, ios_flaky(document), report_dir)
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--report-dir", type=Path, required=True, help="where flaky-retried.txt goes")
    parser.add_argument("--label", required=True, help="the job, in the reports (API 36, pixel_fold...)")
    commands = parser.add_subparsers(dest="platform", required=True)
    android_parser = commands.add_parser("android")
    android_parser.add_argument("--results", type=Path, required=True, help="androidTest-results/connected")
    android_parser.add_argument(
        "--device-timeout", type=float, default=60, help="seconds the emulator has to come back before the retry",
    )
    android_parser.add_argument("command", nargs=argparse.REMAINDER)
    ios_parser = commands.add_parser("ios-report")
    ios_parser.add_argument("tests", type=Path)
    options = parser.parse_args(argv)

    if options.platform == "android":
        command = options.command[1:] if options.command[:1] == ["--"] else options.command
        if not command:
            parser.error("android needs the test command after --")
        return android(options.results, options.report_dir, options.label, command, options.device_timeout)
    return ios_report(options.tests, options.report_dir, options.label)


if __name__ == "__main__":
    raise SystemExit(main())
