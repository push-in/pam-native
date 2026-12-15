#!/usr/bin/env python3
"""Turn XCTest metrics into the report format benchmarks/mobile/compare.py reads.

Input: the JSON of ``xcrun xcresulttool get test-results metrics --path
<result>.xcresult``, one file per result bundle (several rounds of one app
are merged). Output: ``{"benchmarks": [{"name": ..., "metrics": {...}}]}``,
the shape of an AndroidX Macrobenchmark report, with one entry per contract
scenario and, per metric, the median, P90, minimum, maximum and every run.

Every contract metric must carry at least the scenario's iterations in every
input file: a scenario that did not run, or ran short, fails the conversion
instead of producing half a table.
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

# XCTest display name -> (report name, accepted units and their factor).
# None accepts any unit (counts). An unknown unit for a known metric fails:
# a value in another unit must not land in a column it does not belong to.
METRICS: list[tuple[re.Pattern[str], str, dict[str, float] | None]] = [
    (re.compile(r"^Duration \(AppLaunch\)$"), "launchDurationMs", {"s": 1000.0, "ms": 1.0}),
    (re.compile(r"^Clock Monotonic Time$"), "clockMs", {"s": 1000.0, "ms": 1.0}),
    (re.compile(r"^CPU Time$"), "cpuTimeMs", {"s": 1000.0, "ms": 1.0}),
    (re.compile(r"^Memory Peak Physical$"), "memoryPeakPhysicalKb", {"kB": 1.0}),
    (re.compile(r"^Memory Physical$"), "memoryPhysicalDeltaKb", {"kB": 1.0}),
    (re.compile(r"^Hitch Time Ratio\b"), "hitchTimeRatioMsPerS", {"ms per s": 1.0}),
    (re.compile(r"^Hitches Total Duration\b"), "hitchesTotalMs", {"ms": 1.0, "s": 1000.0}),
    (re.compile(r"^Number of Hitches\b"), "hitchCount", None),
    (re.compile(r"^Frame Count\b"), "frameCount", None),
    (re.compile(r"^Frame Rate\b"), "frameRateFps", None),
    (re.compile(r"^Duration \(ScrollingAndDeceleration\)$"), "scrollDurationMs", {"s": 1000.0, "ms": 1.0}),
]

# The launch-to-content clock is the contract's time to full display.
RENAMES = {("testColdStartupToContent", "clockMs"): "timeToFullDisplayMs"}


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


def report_name(display: str, unit: str) -> tuple[str, float]:
    for pattern, name, units in METRICS:
        if pattern.search(display):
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


def read(files: list[Path]) -> tuple[dict[str, dict[str, list[float]]], list[dict[str, dict[str, int]]]]:
    """Runs per scenario and metric, merged; and the run counts per file."""
    merged: dict[str, dict[str, list[float]]] = {}
    counts: list[dict[str, dict[str, int]]] = []
    for file in files:
        payload = json.loads(file.read_text(encoding="utf-8"))
        per_file: dict[str, dict[str, int]] = {}
        for identifier, objects in tests_with_metrics(payload):
            test = method(identifier)
            scenario = SCENARIOS.get(test)
            if scenario is None:
                continue
            for metric in objects:
                name, factor = report_name(str(metric["displayName"]), str(metric.get("unitOfMeasurement", "")))
                name = RENAMES.get((test, name), name)
                values = [
                    float(value) * factor
                    for value in metric["measurements"]
                    if isinstance(value, (int, float)) and math.isfinite(float(value))
                ]
                merged.setdefault(scenario, {}).setdefault(name, []).extend(values)
                per_file.setdefault(scenario, {})[name] = per_file.get(scenario, {}).get(name, 0) + len(values)
        counts.append(per_file)
    return merged, counts


def check(files: list[Path], counts: list[dict[str, dict[str, int]]], contract: dict[str, Any]) -> None:
    short: list[str] = []
    for scenario in contract["scenarios"]:
        identifier, iterations = str(scenario["id"]), int(scenario["iterations"])
        for metric in scenario["metrics"]:
            for file, per_file in zip(files, counts):
                found = per_file.get(identifier, {}).get(metric, 0)
                if found < iterations:
                    short.append(f"{file.name}: {identifier}.{metric} has {found} of {iterations} runs")
    if short:
        raise ValueError("XCTest results are missing contract runs:\n  " + "\n  ".join(short))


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
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--contract", type=Path, default=Path(__file__).with_name("contract.json"))
    options = parser.parse_args()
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
