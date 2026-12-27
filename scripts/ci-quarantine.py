#!/usr/bin/env python3
"""Read ci/quarantine.txt: the tests kept out of ci.yml's gate (ADR 0042).

One line per test, fields separated by spaces:

    platform  Class#method  card  since

- platform: android or ios;
- Class#method: the fully qualified test class on Android
  (dev.pam.nativeapp.render.PamModalRemountInstrumentedTest#aModal...), the
  XCTestCase class of the PamNativeTests target on iOS;
- card: the board card that tracks it (#992 or a bug card), as #<number>;
- since: the day it entered, YYYY-MM-DD.

A line whose first non-blank character is # is a comment. A malformed line, a
test that does not exist in the sources, a duplicate or more than MAX_ENTRIES
entries is an error: a typo must not leave a flaky test in the gate. An entry
older than REVIEW_DAYS is a warning, for the techlead to decide on.

Commands:
  check     validate the list (the contracts job runs it)
  outputs   write the gate's and the quarantine job's test arguments as
            GitHub step outputs
  summary   tally the quarantine job's runs (--runs DIR with one run-<n>
            directory of JUnit XML per run): how many each test passed
"""
from __future__ import annotations

import argparse
import datetime as dt
import os
import re
import sys
import xml.etree.ElementTree as ET
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
MAX_ENTRIES = 8
REVIEW_DAYS = 14
PLATFORMS = ("android", "ios")
ANDROID_TESTS = Path("android/app/src/androidTest")
IOS_TARGET = "PamNativeTests"
IOS_TESTS = Path("ios/Tests") / IOS_TARGET
RUNNER_ARGUMENT = "-Pandroid.testInstrumentationRunnerArguments"

IDENTIFIER = r"[A-Za-z_][A-Za-z0-9_]*"
CLASS_PATTERN = {
    "android": re.compile(rf"{IDENTIFIER}(?:\.{IDENTIFIER})+"),
    "ios": re.compile(IDENTIFIER),
}
METHOD_PATTERN = re.compile(IDENTIFIER)
CARD_PATTERN = re.compile(r"#[1-9][0-9]*")


class QuarantineError(ValueError):
    pass


@dataclass(frozen=True)
class Entry:
    platform: str
    test_class: str
    method: str
    card: str
    since: dt.date
    line: int

    @property
    def test(self) -> str:
        return f"{self.test_class}#{self.method}"

    @property
    def xcode_identifier(self) -> str:
        return f"{IOS_TARGET}/{self.test_class}/{self.method}"


def parse(text: str, source: str = "ci/quarantine.txt") -> list[Entry]:
    entries: list[Entry] = []
    errors: list[str] = []
    seen: dict[tuple[str, str], int] = {}
    for number, raw in enumerate(text.splitlines(), start=1):
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        where = f"{source}:{number}"
        fields = line.split()
        if len(fields) != 4:
            errors.append(f"{where}: expected 'platform Class#method card since', got {len(fields)} fields")
            continue
        platform, test, card, since = fields
        if platform not in PLATFORMS:
            errors.append(f"{where}: platform must be android or ios, not {platform!r}")
            continue
        test_class, separator, method = test.partition("#")
        if not separator or not CLASS_PATTERN[platform].fullmatch(test_class) or not METHOD_PATTERN.fullmatch(method):
            shape = "a fully qualified class" if platform == "android" else "an XCTestCase class"
            errors.append(f"{where}: {test!r} is not Class#method with {shape}")
            continue
        if not CARD_PATTERN.fullmatch(card):
            errors.append(f"{where}: card must be #<number>, not {card!r}")
            continue
        try:
            # fromisoformat alone also takes 20261221.
            day = dt.date.fromisoformat(since) if re.fullmatch(r"\d{4}-\d{2}-\d{2}", since) else None
        except ValueError:
            day = None
        if day is None:
            errors.append(f"{where}: since must be a YYYY-MM-DD date, not {since!r}")
            continue
        key = (platform, test)
        if key in seen:
            errors.append(f"{where}: {platform} {test} is already on line {seen[key]}")
            continue
        seen[key] = number
        entries.append(Entry(platform, test_class, method, card, day, number))
    if len(entries) > MAX_ENTRIES:
        errors.append(
            f"{source}: {len(entries)} tests in quarantine, the limit is {MAX_ENTRIES} (ADR 0042): "
            "fix one before adding another"
        )
    if errors:
        raise QuarantineError("\n".join(errors))
    return entries


def _declares(source: str, kind: str, name: str) -> bool:
    return re.search(rf"\b{kind}\s+{re.escape(name)}\b", source) is not None


def missing_tests(entries: list[Entry], root: Path = ROOT) -> list[str]:
    """Entries whose class or method the test sources do not declare."""
    missing: list[str] = []
    for entry in entries:
        if entry.platform == "android":
            relative = Path(*entry.test_class.split("."))
            candidates = [root / ANDROID_TESTS / language / relative.with_suffix(suffix)
                          for language, suffix in (("java", ".kt"), ("kotlin", ".kt"), ("java", ".java"))]
            sources = [path.read_text(encoding="utf-8") for path in candidates if path.is_file()]
            found = any(
                _declares(text, "class", relative.name)
                and (_declares(text, "fun", entry.method) or _declares(text, "void", entry.method))
                for text in sources
            )
        else:
            found = any(
                _declares(text, "class", entry.test_class) and _declares(text, "func", entry.method)
                for path in sorted((root / IOS_TESTS).rglob("*.swift"))
                if (text := path.read_text(encoding="utf-8"))
            )
        if not found:
            missing.append(f"ci/quarantine.txt:{entry.line}: no {entry.platform} test {entry.test} in the sources")
    return missing


def stale(entries: list[Entry], today: dt.date) -> list[Entry]:
    return [entry for entry in entries if (today - entry.since).days >= REVIEW_DAYS]


def arguments(entries: list[Entry]) -> dict[str, str]:
    android = [entry.test for entry in entries if entry.platform == "android"]
    ios = [entry.xcode_identifier for entry in entries if entry.platform == "ios"]
    return {
        # AndroidJUnitRunner applies notClass on top of a class filter.
        "android-exclude": f"{RUNNER_ARGUMENT}.notClass={','.join(android)}" if android else "",
        "android-only": f"{RUNNER_ARGUMENT}.class={','.join(android)}" if android else "",
        "android-count": str(len(android)),
        "ios-skip": " ".join(f"-skip-testing:{test}" for test in ios),
        "ios-only": " ".join(f"-only-testing:{test}" for test in ios),
        "ios-count": str(len(ios)),
    }


def tally(runs: Path) -> tuple[int, dict[str, int]]:
    """Number of runs, and how many of them each test passed in."""
    directories = sorted(path for path in runs.glob("run-*") if path.is_dir())
    passed: dict[str, int] = {}
    for directory in directories:
        for path in sorted(directory.rglob("*.xml")):
            for case in ET.parse(path).getroot().iter("testcase"):
                test = f"{case.attrib.get('classname', '')}#{case.attrib.get('name', '')}"
                ok = all(case.find(tag) is None for tag in ("failure", "error", "skipped"))
                passed[test] = passed.get(test, 0) + int(ok)
    return len(directories), passed


def summary(runs: Path, expected: int) -> int:
    count, passed = tally(runs)
    lines = [f"### Quarantined tests, {count} of {expected} runs", ""]
    lines += [f"- `{test}`: passed {times} of {count}" for test, times in sorted(passed.items())]
    if not passed:
        lines.append("- no test result: the runs did not get to the tests")
    text = "\n".join(lines) + "\n"
    sys.stdout.write(text)
    destination = os.environ.get("GITHUB_STEP_SUMMARY")
    if destination:
        with open(destination, "a", encoding="utf-8") as handle:
            handle.write(text)
    return 0 if passed and count == expected and all(times == count for times in passed.values()) else 1


def load(path: Path) -> list[Entry]:
    if not path.is_file():
        raise QuarantineError(f"{path}: not found")
    try:
        label = path.resolve().relative_to(ROOT).as_posix()
    except ValueError:
        label = str(path)
    return parse(path.read_text(encoding="utf-8"), label)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("command", choices=("check", "outputs", "summary"))
    parser.add_argument("--runs", type=Path, help="summary: the directory with run-<n> results")
    parser.add_argument("--expected-runs", type=int, default=5)
    parser.add_argument("--file", type=Path, default=ROOT / "ci" / "quarantine.txt")
    parser.add_argument("--root", type=Path, default=ROOT, help="checkout whose test sources the entries name")
    parser.add_argument("--today", type=dt.date.fromisoformat, default=dt.datetime.now(dt.timezone.utc).date())
    parser.add_argument("--github-output", default=os.environ.get("GITHUB_OUTPUT"))
    options = parser.parse_args(argv)

    if options.command == "summary":
        if options.runs is None:
            parser.error("summary needs --runs")
        return summary(options.runs, options.expected_runs)

    try:
        entries = load(options.file)
        if options.command == "check":
            missing = missing_tests(entries, options.root)
            if missing:
                raise QuarantineError("\n".join(missing))
            future = [entry for entry in entries if entry.since > options.today]
            if future:
                raise QuarantineError("\n".join(
                    f"ci/quarantine.txt:{entry.line}: since {entry.since} is after {options.today}" for entry in future
                ))
    except QuarantineError as error:
        for message in str(error).splitlines():
            print(f"::error::{message}")
        return 1

    if options.command == "check":
        for entry in entries:
            print(f"{entry.platform} {entry.test} {entry.card} since {entry.since}")
        for entry in stale(entries, options.today):
            print(
                f"::warning::{entry.platform} {entry.test} is in quarantine since {entry.since} "
                f"({(options.today - entry.since).days} days): back to the techlead (ADR 0042)"
            )
        print(f"{len(entries)} of {MAX_ENTRIES} tests in quarantine")
        return 0

    lines = "".join(f"{key}={value}\n" for key, value in arguments(entries).items())
    if options.github_output:
        with open(options.github_output, "a", encoding="utf-8") as handle:
            handle.write(lines)
    sys.stdout.write(lines)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
