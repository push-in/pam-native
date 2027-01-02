#!/usr/bin/env python3
"""Parity goal lines of native baseline runs on emulators with different vCPU counts, side by side.

ADR 0047: the native-parity goals are read on a 4-vCPU emulator; a 2-vCPU pass stays on
the scoreboard as a stress reading, where the emulator's software composition
competes with the app for half of the machine. Each run directory is what
``scripts/ci-native-baseline-benchmark.sh measure`` leaves (``pam/``,
``native/`` and ``device.txt`` with the emulator's ``cpus=N``).

usage: vcpus.py --run <results-dir> --run <results-dir> … --output vcpus.md [--json vcpus.json]
"""
from __future__ import annotations

import argparse
import json
from pathlib import Path
from typing import Any, Callable

import compare
import startup

# The vCPU count the native-parity goals are measured on (ADR 0047).
GOAL_VCPUS = 4

# Parity goals read here.
STARTUP_GOAL = startup.STARTUP_GOAL
RAM_GOAL_MB = 15.0
PER_FRAME_TOLERANCE = 0.05
OVERRUN_TOLERANCE = 0.05

LAUNCH = f"{startup.PREFIX}{startup.LAUNCH}Ms"
COLD_STARTS = ("coldStartup", "coldStartupInstalled")
RAM_SCENARIO = "idleMemory"
RAM_METRIC = "memoryRssAnonLastKb"
OVERRUN = "frameOverrunMs"
TAILS = ("P95", "P99")


class Run:
    """One native baseline run: the emulator's vCPU count and both apps' reports."""

    def __init__(self, path: Path) -> None:
        self.path = path
        self.cpus = device_cpus(path / "device.txt")
        self.pam = side(path / "pam")
        self.native = side(path / "native")

    @property
    def label(self) -> str:
        role = " (goal)" if self.cpus == GOAL_VCPUS else " (stress)" if self.cpus < GOAL_VCPUS else ""
        return f"{self.cpus} vCPUs{role}"


class Side:
    def __init__(self, path: Path, entries: list[dict[str, Any]]) -> None:
        self.path = path
        self.entries = entries
        self.values = compare.metrics(entries)


def device_cpus(path: Path) -> int:
    """The ``cpus=N`` line the measure step reads from the emulator (``nproc``)."""
    if not path.is_file():
        raise ValueError(f"{path} is missing: the run has no emulator description")
    for line in path.read_text(encoding="utf-8").splitlines():
        if line.startswith("cpus="):
            value = line.removeprefix("cpus=").strip()
            if value.isdigit() and int(value) > 0:
                return int(value)
            break
    raise ValueError(f"{path} has no cpus=N line")


def side(path: Path) -> Side | None:
    """One app's Macrobenchmark reports, or None when the run left none (a failed pass)."""
    try:
        return Side(path, compare.reports(path))
    except (OSError, ValueError):
        return None


def contract_frame_scenarios(contract: dict[str, Any]) -> list[str]:
    return [
        str(scenario["id"])
        for scenario in contract.get("scenarios", [])
        if OVERRUN in (scenario.get("metrics") or [scenario.get("metric")])
    ]


def cold_start(run: Run, scenario: str) -> tuple[str, float | None]:
    """PAM ÷ native launch ratio with the bootstrap interval of startup.py."""
    if run.pam is None or run.native is None:
        return "missing", None
    pam = compare.iteration_runs(run.pam.entries, scenario, LAUNCH)
    native = compare.iteration_runs(run.native.entries, scenario, LAUNCH)
    if not pam or not native:
        return "missing", None
    interval = startup.ratio_interval([pam], [native])
    estimate = startup.median(pam) / startup.median(native)
    if interval is None:
        return f"{estimate:.2f}×", estimate
    return f"{estimate:.2f}× ({interval.low:.2f}–{interval.high:.2f})", estimate


def overrun(run: Run, scenario: str, tail: str) -> tuple[str, float | None]:
    """PAM and native frame overrun at one percentile, in ms (negative: the frame met its deadline)."""
    if run.pam is None or run.native is None:
        return "missing", None
    pam = run.pam.values.get((scenario, OVERRUN, tail))
    native = run.native.values.get((scenario, OVERRUN, tail))
    if pam is None or native is None:
        return "missing", None
    ratio = f", {pam / native:.2f}×" if native > 0.0 and pam >= 0.0 else ""
    return f"{pam:.1f} vs {native:.1f}{ratio}", pam - native


def ram(run: Run) -> tuple[str, float | None]:
    """Idle RssAnon of PAM minus native, in MB."""
    if run.pam is None or run.native is None:
        return "missing", None
    pam = run.pam.values.get((RAM_SCENARIO, RAM_METRIC, "median"))
    native = run.native.values.get((RAM_SCENARIO, RAM_METRIC, "median"))
    if pam is None or native is None:
        return "missing", None
    difference = (pam - native) / 1024.0
    return f"{difference:+.1f} MB", difference


def per_frame(run: Run, scenario: str) -> tuple[str, float | None]:
    """PAM ÷ native median of the frames of the stream that showed a new state."""
    if run.pam is None or run.native is None:
        return "missing", None
    pam = compare.iteration_runs(run.pam.entries, scenario, compare.PER_FRAME)
    native = compare.iteration_runs(run.native.entries, scenario, compare.PER_FRAME)
    if not pam or not native or startup.median(native) <= 0.0:
        return "missing", None
    ratio = startup.median(pam) / startup.median(native)
    return f"{ratio:.2f}×", ratio


Row = tuple[str, str, Callable[[Run], tuple[str, float | None]]]


def rows(contract: dict[str, Any]) -> list[Row]:
    result: list[Row] = [
        (
            f"Cold start, `{scenario}` (launch, PAM ÷ native, 95% interval)",
            f"≤ {STARTUP_GOAL:.2f}×",
            lambda run, scenario=scenario: cold_start(run, scenario),
        )
        for scenario in COLD_STARTS
    ]
    for scenario in contract_frame_scenarios(contract):
        for tail in TAILS:
            result.append(
                (
                    f"`{scenario}` frame overrun {tail} (ms, PAM vs native)",
                    f"≤ {1 + OVERRUN_TOLERANCE:.2f}× native",
                    lambda run, scenario=scenario, tail=tail: overrun(run, scenario, tail),
                )
            )
    result.append(
        (
            f"Idle RAM, `{RAM_SCENARIO}` `{RAM_METRIC}` (PAM − native)",
            f"≤ +{RAM_GOAL_MB:.0f} MB",
            ram,
        )
    )
    for scenario in compare.STREAMS:
        if scenario in compare.contract_scenarios(contract):
            result.append(
                (
                    f"New state per frame, `{scenario}` (`{compare.PER_FRAME}`, PAM ÷ native)",
                    f"1.00× ± {100 * PER_FRAME_TOLERANCE:.0f}%",
                    lambda run, scenario=scenario: per_frame(run, scenario),
                )
            )
    return result


def ordered(runs: list[Run]) -> list[Run]:
    """The goal column first, then the others from the most vCPUs to the fewest."""
    counts = [run.cpus for run in runs]
    duplicates = sorted({count for count in counts if counts.count(count) > 1})
    if duplicates:
        raise ValueError(f"More than one run with {', '.join(map(str, duplicates))} vCPUs")
    return sorted(runs, key=lambda run: (run.cpus != GOAL_VCPUS, -run.cpus))


def report(runs: list[Run], contract: dict[str, Any]) -> tuple[str, dict[str, Any]]:
    runs = ordered(runs)
    lines = [
        "# Parity goals by emulator vCPUs",
        "",
        f"The goals are read on {GOAL_VCPUS} vCPUs (ADR 0047). With fewer, the emulator's software composition",
        "competes with the app for the CPU: that column is a stress reading, where a change of more than 5%",
        "without an explanation is a regression to look into. Same emulator image, same build of both apps.",
        "",
        "| Goal line | Goal | " + " | ".join(run.label for run in runs) + " |",
        "| --- | --- | " + " | ".join("---:" for _ in runs) + " |",
    ]
    data: dict[str, Any] = {"goalVcpus": GOAL_VCPUS, "runs": [], "rows": []}
    for run in runs:
        failed = [name for name, value in (("pam", run.pam), ("native", run.native)) if value is None]
        data["runs"].append({"vcpus": run.cpus, "label": run.label, "path": str(run.path), "missing": failed})
    for name, goal, read in rows(contract):
        cells = [read(run) for run in runs]
        lines.append(f"| {name} | {goal} | " + " | ".join(text for text, _ in cells) + " |")
        data["rows"].append(
            {
                "line": name,
                "goal": goal,
                "values": {str(run.cpus): value for run, (_, value) in zip(runs, cells)},
            }
        )
    lines += [
        "",
        "Frame overrun is in milliseconds past the frame's deadline (negative: the frame was early); the",
        "ratio is left out when the native value is not positive. The cold-start interval is the bootstrap",
        "of `startup.py` over the run's iterations. Per-run details are in each run's reports.",
    ]
    for run, described in zip(runs, data["runs"]):
        if described["missing"]:
            sides = " and ".join(described["missing"])
            lines.append(f"- {run.label}: no {sides} reports in `{run.path}` (the pass failed before them).")
    return "\n".join(lines) + "\n", data


def arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--run", required=True, type=Path, action="append", help="results directory of one pass")
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--json", type=Path)
    parser.add_argument("--contract", type=Path, default=Path(__file__).with_name("contract.json"))
    return parser.parse_args()


def main() -> int:
    options = arguments()
    contract = json.loads(options.contract.read_text(encoding="utf-8"))
    text, data = report([Run(path) for path in options.run], contract)
    options.output.parent.mkdir(parents=True, exist_ok=True)
    options.output.write_text(text, encoding="utf-8")
    if options.json is not None:
        options.json.write_text(json.dumps(data, indent=2) + "\n", encoding="utf-8")
    print(options.output)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
