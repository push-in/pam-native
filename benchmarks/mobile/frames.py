#!/usr/bin/env python3
"""Frame percentiles of PAM Native ÷ platform native across runs, with a 95% interval (board #1315).

One run of ``android-native-baseline`` does not settle the "frame P99 within
±5% of native" goal of board #702: on the same commit, the
``phpStateStream`` CPU P99 ratio was 1.13×, 1.29× and 1.01× in three runs.
This report reads N runs of each app (the Macrobenchmark report directories
``compare.py`` reads, one per run) and, for every frame scenario and
percentile, gives the PAM ÷ native ratio of each run, their geometric mean
and a 95% interval from the bootstrap ``startup.py`` uses.

A percentile here is the AndroidX one: linear interpolation over every frame
of every iteration of the run, so a run's ratio is the one ``compare.py``
prints. Frames of one iteration share a scroll or a stream and are not
independent, so the bootstrap resamples iterations within each run, not
frames.
"""

from __future__ import annotations

import argparse
import json
import math
from collections.abc import Sequence
from pathlib import Path
from typing import Any

from bootstrap import CONFIDENCE, RESAMPLES, RatioInterval, median, ratio_interval

# The frame scenarios of contract.json, in its order.
SCENARIOS = (
    "phpStateStream",
    "phpStateStreamBare",
    "chatStream",
    "keyboardOpen",
    "animation",
    "listWithImages",
    "virtualizedListScroll",
)
# (metric, percentile). An overrun below zero is a frame on time, so only the
# tail of frameOverrunMs has a ratio.
METRICS = (
    ("frameDurationCpuMs", 50),
    ("frameDurationCpuMs", 90),
    ("frameDurationCpuMs", 99),
    ("frameOverrunMs", 99),
)
# The frame goal of board #702: PAM Native within 5% of the native app.
GOAL = 1.05
# StreamStateFramesMetric (android/macrobenchmark, board #1057): per
# iteration, the share of the stream's frames that showed a new state.
PER_FRAME = "streamNewStatePerFrame"
# Its goal is 1.00× ± 5%; more new states per frame than native is not a miss.
PER_FRAME_FLOOR = 0.95

Run = dict[str, dict[str, Any]]


def arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--pam", required=True, type=Path, nargs="+", help="PAM report directories, one per run")
    parser.add_argument(
        "--native",
        required=True,
        type=Path,
        nargs="+",
        help="platform-native report directories, one per run, in the order of --pam",
    )
    parser.add_argument("--output", required=True, type=Path, help="directory for frames.md and frames.json")
    parser.add_argument(
        "--contract",
        type=Path,
        default=Path(__file__).with_name("contract.json"),
    )
    return parser.parse_args()


def load_run(path: Path) -> Run:
    """Scenario → its Macrobenchmark entry, from one run's report directory."""
    files = sorted(path.rglob("*.json")) if path.is_dir() else [path]
    entries: Run = {}
    for file in files:
        payload = json.loads(file.read_text(encoding="utf-8"))
        if not isinstance(payload, dict):
            continue
        for entry in payload.get("benchmarks", []):
            if isinstance(entry, dict):
                entries[str(entry.get("name", "")).split(".")[-1]] = entry
    if not entries:
        raise ValueError(f"No Macrobenchmark entries found in {path}")
    return entries


def percentile(values: Sequence[float], percent: float) -> float:
    """AndroidX MetricResult's percentile: linear interpolation between ranks."""
    ordered = sorted(values)
    if not ordered:
        raise ValueError("No frames")
    index = percent / 100.0 * (len(ordered) - 1)
    low = math.floor(index)
    if low + 1 >= len(ordered):
        return ordered[-1]
    return ordered[low] + (ordered[low + 1] - ordered[low]) * (index - low)


def frames(run: Run, scenario: str, metric: str) -> list[list[float]] | None:
    """Per-iteration frame values of a sampled frame metric."""
    entry = run.get(scenario)
    raw = entry.get("sampledMetrics", {}).get(metric) if entry else None
    if not isinstance(raw, dict) or not isinstance(raw.get("runs"), list):
        return None
    # Sorted: a percentile ignores the frame order, and the bootstrap sorts
    # the concatenation of sorted iterations much faster (Timsort merges runs).
    result = [
        sorted(float(value) for value in iteration if isinstance(value, (int, float)) and math.isfinite(float(value)))
        for iteration in raw["runs"]
        if isinstance(iteration, list)
    ]
    result = [iteration for iteration in result if iteration]
    return result or None


def per_iteration(run: Run, scenario: str, metric: str) -> list[float] | None:
    """Per-iteration values of a single-value metric (one number per iteration)."""
    entry = run.get(scenario)
    raw = entry.get("metrics", {}).get(metric) if entry else None
    if not isinstance(raw, dict) or not isinstance(raw.get("runs"), list):
        return None
    values = [float(value) for value in raw["runs"] if isinstance(value, (int, float))]
    return values or None


def verdict(interval: RatioInterval | None, goal: float = GOAL) -> str:
    """Whether the interval settles "at most ``goal``× native"."""
    if interval is None:
        return "no interval"
    if interval.high <= goal:
        return "meets"
    if interval.low > goal:
        return "misses"
    return "undecided, pool more runs"


def floor_verdict(interval: RatioInterval | None, floor: float = PER_FRAME_FLOOR) -> str:
    """Whether the interval settles "at least ``floor``× native" (higher is better)."""
    if interval is None:
        return "no interval"
    if interval.low >= floor:
        return "meets"
    if interval.high < floor:
        return "misses"
    return "undecided, pool more runs"


def run_ratios(pam: list[float], native: list[float]) -> list[float | None]:
    """PAM ÷ native per run, when both runs line up (None where native is not positive)."""
    if len(pam) != len(native):
        return []
    return [mine / theirs if theirs > 0.0 and mine >= 0.0 else None for mine, theirs in zip(pam, native)]


def frame_rows(pam_runs: list[Run], native_runs: list[Run]) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    for scenario in SCENARIOS:
        for metric, percent in METRICS:
            pam = [frames(run, scenario, metric) for run in pam_runs]
            native = [frames(run, scenario, metric) for run in native_runs]
            if any(value is None for value in [*pam, *native]):
                continue
            pam_values = [percentile([v for it in run for v in it], percent) for run in pam]
            native_values = [percentile([v for it in run for v in it], percent) for run in native]

            def statistic(iterations: Sequence[list[float]], percent: float = percent) -> float:
                return percentile([value for iteration in iterations for value in iteration], percent)

            interval = ratio_interval(pam, native, statistic=statistic)
            rows.append(
                {
                    "scenario": scenario,
                    "metric": metric,
                    "statistic": f"P{percent}",
                    "pam": pam_values,
                    "native": native_values,
                    "ratios": run_ratios(pam_values, native_values),
                    "interval": interval,
                    "verdict": verdict(interval),
                },
            )
    return rows


def per_frame_rows(pam_runs: list[Run], native_runs: list[Run]) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    for scenario in SCENARIOS:
        pam = [per_iteration(run, scenario, PER_FRAME) for run in pam_runs]
        native = [per_iteration(run, scenario, PER_FRAME) for run in native_runs]
        if any(value is None for value in [*pam, *native]):
            continue
        pam_values = [median(run) for run in pam]
        native_values = [median(run) for run in native]
        interval = ratio_interval(pam, native)
        rows.append(
            {
                "scenario": scenario,
                "metric": PER_FRAME,
                "statistic": "median",
                "pam": pam_values,
                "native": native_values,
                "ratios": run_ratios(pam_values, native_values),
                "interval": interval,
                "verdict": floor_verdict(interval),
            },
        )
    return rows


def ratio_text(value: float | None) -> str:
    return f"{value:.2f}×" if value is not None else "—"


def render(frame: list[dict[str, Any]], per_frame: list[dict[str, Any]], runs: int, paired: bool) -> str:
    heads = [f"r{index}" for index in range(1, runs + 1)] if paired else []
    how = (
        "the geometric mean of the per-run ratios (PAM run i against native run i)"
        if paired and runs > 1
        else "the ratio of the run" if paired else "the percentiles of the pooled iterations (different run counts)"
    )
    lines = [
        "# Frames: PAM Native ÷ platform native across runs",
        "",
        f"{runs} PAM run(s). The ratio is {how}; the {100 * CONFIDENCE:.0f}% interval is a percentile",
        f"bootstrap ({RESAMPLES:,} resamples, fixed seed) of the iterations within each run. Lower is better.",
        f"Goal (board #702): at most {GOAL:.2f}× native. It meets the goal when the whole interval is at or",
        "below it, misses it when the whole interval is above, and is undecided otherwise.",
        "",
        "| Scenario | Metric | Statistic | " + "".join(f"{head} | " for head in heads) + "Ratio | 95% interval | ≤ 1.05× |",
        "| --- | --- | --- | " + "".join("---: | " for _ in heads) + "---: | --- | --- |",
    ]
    for row in frame:
        interval = row["interval"]
        cells = "".join(f"{ratio_text(value)} | " for value in row["ratios"]) if heads else ""
        estimate = ratio_text(interval.estimate) if interval else "—"
        span = f"{interval.low:.2f}–{interval.high:.2f}×" if interval else "—"
        lines.append(
            f"| `{row['scenario']}` | `{row['metric']}` | {row['statistic']} | {cells}{estimate} | {span} | {row['verdict']} |",
        )
    if per_frame:
        lines += [
            "",
            f"## New state per frame (`{PER_FRAME}`)",
            "",
            "Median of each run's iterations, PAM / native, and the PAM ÷ native ratio of the medians. Higher is",
            f"better; the goal is 1.00× ± 5%, so it meets the goal when the whole interval is at or above {PER_FRAME_FLOOR:.2f}×.",
            "",
            "| Scenario | " + "".join(f"{head} PAM / native | " for head in heads) + "Ratio | 95% interval | ≥ 0.95× |",
            "| --- | " + "".join("---: | " for _ in heads) + "---: | --- | --- |",
        ]
        for row in per_frame:
            interval = row["interval"]
            cells = (
                "".join(f"{mine:.3f} / {theirs:.3f} | " for mine, theirs in zip(row["pam"], row["native"]))
                if heads
                else ""
            )
            estimate = f"{interval.estimate:.3f}×" if interval else "—"
            span = f"{interval.low:.3f}–{interval.high:.3f}×" if interval else "—"
            lines.append(f"| `{row['scenario']}` | {cells}{estimate} | {span} | {row['verdict']} |")
    lines += [
        "",
        "Pool only runs of the same code, measured on the same emulator image and vCPU count.",
        "",
    ]
    return "\n".join(lines)


def as_json(rows: list[dict[str, Any]]) -> list[dict[str, Any]]:
    result = []
    for row in rows:
        interval: RatioInterval | None = row["interval"]
        result.append(
            {
                **{key: value for key, value in row.items() if key != "interval"},
                "ratio": interval.estimate if interval else None,
                "low": interval.low if interval else None,
                "high": interval.high if interval else None,
            },
        )
    return result


def report(pam: list[Path], native: list[Path], contract: dict[str, Any]) -> tuple[str, dict[str, Any]]:
    known = {str(scenario["id"]) for scenario in contract.get("scenarios", [])}
    absent = [scenario for scenario in SCENARIOS if scenario not in known]
    if absent:
        raise ValueError(f"contract.json has no scenario {', '.join(absent)}")
    pam_runs = [load_run(path) for path in pam]
    native_runs = [load_run(path) for path in native]
    frame = frame_rows(pam_runs, native_runs)
    if not frame:
        raise ValueError("The reports share no frame scenario")
    per_frame = per_frame_rows(pam_runs, native_runs)
    paired = len(pam_runs) == len(native_runs)
    payload = {
        "pamRuns": [str(path) for path in pam],
        "nativeRuns": [str(path) for path in native],
        "paired": paired,
        "confidence": CONFIDENCE,
        "resamples": RESAMPLES,
        "goal": GOAL,
        "frames": as_json(frame),
        "newStatePerFrame": as_json(per_frame),
    }
    return render(frame, per_frame, len(pam_runs), paired), payload


def main() -> int:
    options = arguments()
    contract = json.loads(options.contract.read_text(encoding="utf-8"))
    markdown, payload = report(options.pam, options.native, contract)
    options.output.mkdir(parents=True, exist_ok=True)
    (options.output / "frames.md").write_text(markdown, encoding="utf-8")
    (options.output / "frames.json").write_text(json.dumps(payload, indent=2) + "\n", encoding="utf-8")
    print(options.output / "frames.md")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
