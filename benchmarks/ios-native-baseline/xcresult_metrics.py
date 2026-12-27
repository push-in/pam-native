#!/usr/bin/env python3
"""Turn XCTest metrics into the report format benchmarks/mobile/compare.py reads.

Input: the JSON of ``xcrun xcresulttool get test-results metrics --path
<result>.xcresult``, one file per result bundle (several rounds of one app
are merged). Output: ``{"benchmarks": [{"name": ..., "metrics": {...}}]}``,
the shape of an AndroidX Macrobenchmark report, with one entry per contract
scenario and, per metric, the median, P90, minimum, maximum and every run.

Every contract metric belongs to one XCTest method (``optionalMetrics`` of a
scenario, such as the device-only hitch signposts, are converted when present
and never required). Each input file that ran
that method must carry at least the scenario's iterations of the metric, and
some file must have run it: a scenario that did not run, or ran short, fails
the conversion instead of producing half a table. The error lists what XCTest
did record, so a renamed or missing metric shows up in the CI log.
"""
from __future__ import annotations

import argparse
import json
import math
import re
import sys
from pathlib import Path
from typing import Any, Iterator

# XCTest test method -> contract scenario.
SCENARIOS = {
    "testColdStartup": "coldStartup",
    "testColdStartupToContent": "coldStartup",
    "testIdleMemory": "idleMemory",
    "testPropertyPatches": "propertyPatches",
    "testVirtualizedListScroll": "virtualizedListScroll",
}

# XCTest metric -> (report name, accepted units and their factor). A metric
# matches on its display name, with or without a trailing qualifier in
# parentheses (XCTest may name the measured app or process there), or else on
# its identifier. None accepts any unit (counts). An unknown unit for a known
# metric fails: a value in another unit must not land in a column it does not
# belong to.
QUALIFIER = r"(?: \([^()]*\))*$"
METRICS: list[tuple[re.Pattern[str], re.Pattern[str], str, dict[str, float] | None]] = [
    # Probe/FrameProbe.m, the simulator's hitch measure (UITests'
    # FrameProbeMetric): matched first, so "Hitch Time Ratio (frame probe)"
    # never lands in the device column of the scroll signposts.
    (re.compile(r"^Hitch Time Ratio \(frame probe\)$"), re.compile(r"^dev\.pam\.bench\.frameProbe\.hitchTimeRatioMsPerS$"),
     "frameProbeHitchTimeRatioMsPerS", {"ms per s": 1.0}),
    (re.compile(r"^Hitches Total Duration \(frame probe\)$"), re.compile(r"^dev\.pam\.bench\.frameProbe\.hitchTimeMs$"),
     "frameProbeHitchesTotalMs", {"ms": 1.0}),
    (re.compile(r"^Number of Hitches \(frame probe\)$"), re.compile(r"^dev\.pam\.bench\.frameProbe\.hitches$"),
     "frameProbeHitchCount", None),
    (re.compile(r"^Frame Count \(frame probe\)$"), re.compile(r"^dev\.pam\.bench\.frameProbe\.frames$"),
     "frameProbeFrameCount", None),
    (re.compile(r"^Longest Frame Delay \(frame probe\)$"), re.compile(r"^dev\.pam\.bench\.frameProbe\.maxDelayMs$"),
     "frameProbeMaxDelayMs", {"ms": 1.0}),
    (re.compile(r"^Scroll Distance \(frame probe\)$"), re.compile(r"^dev\.pam\.bench\.frameProbe\.scrolledPt$"),
     "frameProbeScrollDistancePt", {"pt": 1.0}),
    (re.compile(r"^Duration \(AppLaunch\)" + QUALIFIER), re.compile(r"XCTMetric_ApplicationLaunch\b.*\.duration$"),
     "launchDurationMs", {"s": 1000.0, "ms": 1.0}),
    (re.compile(r"^Clock Monotonic Time" + QUALIFIER), re.compile(r"XCTMetric_Clock\b.*\.time\.monotonic$"),
     "clockMs", {"s": 1000.0, "ms": 1.0}),
    (re.compile(r"^CPU Time" + QUALIFIER), re.compile(r"XCTMetric_CPU\b.*\.time$"),
     "cpuTimeMs", {"s": 1000.0, "ms": 1.0}),
    (re.compile(r"^Memory Peak Physical" + QUALIFIER), re.compile(r"XCTMetric_Memory\b.*\.physical_peak$"),
     "memoryPeakPhysicalKb", {"kB": 1.0}),
    (re.compile(r"^Memory Physical" + QUALIFIER), re.compile(r"XCTMetric_Memory\b.*\.physical$"),
     "memoryPhysicalDeltaKb", {"kB": 1.0}),
    (re.compile(r"^Hitch Time Ratio\b"), re.compile(r"\.hitchTimeRatio$"), "hitchTimeRatioMsPerS", {"ms per s": 1.0}),
    (re.compile(r"^Hitches Total Duration\b"), re.compile(r"\.hitchesTotalDuration$"),
     "hitchesTotalMs", {"ms": 1.0, "s": 1000.0}),
    (re.compile(r"^Number of Hitches\b"), re.compile(r"\.numberOfHitches$"), "hitchCount", None),
    (re.compile(r"^Frame Count\b"), re.compile(r"\.frameCount$"), "frameCount", None),
    (re.compile(r"^Frame Rate\b"), re.compile(r"\.frameRate$"), "frameRateFps", None),
    # UIKit's scroll signpost: "ScrollingAndDeceleration" up to Xcode 16,
    # "Scroll_DraggingAndDeceleration" in Xcode 26.
    (re.compile(r"^Duration \((?:Scrolling|Scroll_Dragging)AndDeceleration\)" + QUALIFIER),
     re.compile(r"(?:Scrolling|Scroll_Dragging)AndDeceleration\b.*\.duration$"), "scrollDurationMs",
     {"s": 1000.0, "ms": 1.0}),
]

# The launch-to-content clock is the contract's time to full display.
RENAMES = {("testColdStartupToContent", "clockMs"): "timeToFullDisplayMs"}

# Contract metrics of a scenario measured by more than one test method: the
# method that records each. Every other metric belongs to the scenario's only
# method.
OWNERS = {
    ("coldStartup", "launchDurationMs"): "testColdStartup",
    ("coldStartup", "timeToFullDisplayMs"): "testColdStartupToContent",
}


def owner(scenario: str, metric: str) -> str:
    """The XCTest method that records a contract metric."""
    if (scenario, metric) in OWNERS:
        return OWNERS[(scenario, metric)]
    methods = [test for test, mapped in SCENARIOS.items() if mapped == scenario]
    if len(methods) != 1:
        raise ValueError(f"{scenario}.{metric}: no single XCTest method records it; add it to OWNERS")
    return methods[0]


def tests_with_metrics(payload: Any) -> Iterator[tuple[str, list[dict[str, Any]]]]:
    """(test identifier, metric objects) for every test in the document."""
    if isinstance(payload, dict):
        identifier = payload.get("testIdentifier")
        if isinstance(identifier, str):
            yield identifier, list(metric_objects(payload))
            return
        for value in payload.values():
            yield from tests_with_metrics(value)
    elif isinstance(payload, list):
        for value in payload:
            yield from tests_with_metrics(value)


def metric_objects(payload: Any) -> Iterator[dict[str, Any]]:
    if isinstance(payload, dict):
        if isinstance(payload.get("displayName"), str) and isinstance(payload.get("measurements"), list):
            yield payload
            return
        for value in payload.values():
            yield from metric_objects(value)
    elif isinstance(payload, list):
        for value in payload:
            yield from metric_objects(value)


def method(identifier: str) -> str:
    """``ContractBenchmarkTests/testColdStartup()`` -> ``testColdStartup``."""
    return identifier.rsplit("/", 1)[-1].split("(", 1)[0]


def camel(text: str) -> str:
    words = re.findall(r"[A-Za-z0-9]+", text)
    return words[0].lower() + "".join(word[:1].upper() + word[1:] for word in words[1:]) if words else "metric"


def report_name(display: str, unit: str, identifier: str = "") -> tuple[str, float]:
    for by_display, by_identifier, name, units in METRICS:
        if by_display.search(display) or (identifier and by_identifier.search(identifier)):
            if units is None:
                return name, 1.0
            if unit not in units:
                raise ValueError(f"{display!r} is in {unit!r}, expected one of {sorted(units)}")
            return name, units[unit]
    # Kept under its own name, so nothing XCTest measured is dropped.
    return camel(f"{display} {unit}"), 1.0


def percentile(values: list[float], fraction: float) -> float:
    """Nearest-rank percentile (P90 of 10 runs is the 9th smallest)."""
    ordered = sorted(values)
    return ordered[max(0, math.ceil(fraction * len(ordered)) - 1)]


def median(values: list[float]) -> float:
    ordered = sorted(values)
    middle = len(ordered) // 2
    return ordered[middle] if len(ordered) % 2 else (ordered[middle - 1] + ordered[middle]) / 2


# Per file: test method -> report name -> runs found.
Counts = dict[str, dict[str, int]]


def numeric(measurements: Any) -> list[float]:
    if not isinstance(measurements, list):
        return []
    return [
        float(value)
        for value in measurements
        if isinstance(value, (int, float)) and not isinstance(value, bool) and math.isfinite(float(value))
    ]


def read(files: list[Path]) -> tuple[dict[str, dict[str, list[float]]], list[Counts]]:
    """Runs per scenario and metric, merged; and the run counts per file."""
    merged: dict[str, dict[str, list[float]]] = {}
    counts: list[Counts] = []
    for file in files:
        payload = json.loads(file.read_text(encoding="utf-8"))
        per_file: Counts = {}
        for identifier, objects in tests_with_metrics(payload):
            test = method(identifier)
            scenario = SCENARIOS.get(test)
            if scenario is None:
                continue
            per_test = per_file.setdefault(test, {})
            for metric in objects:
                name, factor = report_name(
                    str(metric["displayName"]),
                    str(metric.get("unitOfMeasurement", "")),
                    str(metric.get("identifier", "")),
                )
                name = RENAMES.get((test, name), name)
                values = [value * factor for value in numeric(metric["measurements"])]
                merged.setdefault(scenario, {}).setdefault(name, []).extend(values)
                per_test[name] = per_test.get(name, 0) + len(values)
        counts.append(per_file)
    return merged, counts


def describe(file: Path, only: set[str] | None = None) -> list[str]:
    """What XCTest recorded in one file: one line per test and metric."""
    try:
        payload = json.loads(file.read_text(encoding="utf-8"))
    except (OSError, ValueError) as error:
        return [f"{file.name}: unreadable ({error})"]
    lines = []
    for identifier, objects in tests_with_metrics(payload):
        test = method(identifier)
        if only is not None and test not in only:
            continue
        if not objects:
            lines.append(f"{file.name}: {test}: no metrics")
        for metric in objects:
            raw = metric.get("measurements")
            total = len(raw) if isinstance(raw, list) else 0
            sample = raw[:3] if isinstance(raw, list) else raw
            lines.append(
                f"{file.name}: {test}: {metric.get('displayName')!r} [{metric.get('unitOfMeasurement', '')}]"
                f" {metric.get('identifier', '')} measurements={total} numeric={len(numeric(raw))}"
                f" first={json.dumps(sample)[:120]}"
            )
    return lines or [f"{file.name}: no test results with a testIdentifier"]


def check(files: list[Path], counts: list[Counts], contract: dict[str, Any]) -> None:
    short: list[str] = []
    suspects: dict[Path, set[str]] = {}
    for scenario in contract["scenarios"]:
        identifier, iterations = str(scenario["id"]), int(scenario["iterations"])
        for metric in scenario["metrics"]:
            test = owner(identifier, metric)
            ran = [(file, per_file[test]) for file, per_file in zip(files, counts) if test in per_file]
            if not ran:
                short.append(f"{identifier}.{metric} has 0 of {iterations} runs: no file has {test}")
            for file, per_test in ran:
                found = per_test.get(metric, 0)
                if found < iterations:
                    short.append(f"{file.name}: {identifier}.{metric} has {found} of {iterations} runs ({test})")
                    suspects.setdefault(file, set()).add(test)
    if short:
        recorded = [line for file, tests in suspects.items() for line in describe(file, tests)]
        message = "XCTest results are missing contract runs:\n  " + "\n  ".join(short)
        if recorded:
            message += "\nWhat XCTest recorded there:\n  " + "\n  ".join(recorded)
        raise ValueError(message)


def convert(files: list[Path], contract: dict[str, Any]) -> dict[str, Any]:
    if not files:
        raise ValueError("no xcresulttool metrics files given")
    merged, counts = read(files)
    check(files, counts, contract)
    benchmarks = []
    for scenario in sorted(merged):
        metrics = {
            name: {
                "minimum": min(runs),
                "maximum": max(runs),
                "median": median(runs),
                "P90": percentile(runs, 0.9),
                "runs": runs,
            }
            for name, runs in sorted(merged[scenario].items())
            if runs
        }
        benchmarks.append({"name": f"ContractBenchmarkTests.{scenario}", "metrics": metrics})
    return {"benchmarks": benchmarks}


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("files", nargs="+", type=Path, help="xcresulttool metrics JSON files of one app")
    parser.add_argument("--output", type=Path)
    parser.add_argument("--contract", type=Path, default=Path(__file__).with_name("contract.json"))
    parser.add_argument("--describe", action="store_true", help="print what XCTest recorded in each file and exit")
    options = parser.parse_args()
    if options.describe:
        for file in options.files:
            print("\n".join(describe(file)))
        return 0
    if options.output is None:
        parser.error("--output is required")
    contract = json.loads(options.contract.read_text(encoding="utf-8"))
    try:
        report = convert(options.files, contract)
    except ValueError as error:
        print(f"xcresult_metrics: {error}", file=sys.stderr)
        return 1
    options.output.parent.mkdir(parents=True, exist_ok=True)
    options.output.write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")
    print(options.output)
    return 0


if __name__ == "__main__":
    sys.exit(main())
