#!/usr/bin/env python3

from __future__ import annotations

import argparse
import json
import math
import sys
from pathlib import Path
from typing import Any


def arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Compare Android Macrobenchmark JSON reports against PAM Native.",
    )
    parser.add_argument("--pam", required=True, type=Path)
    parser.add_argument("--react-native", type=Path)
    parser.add_argument("--flutter", type=Path)
    parser.add_argument("--native", type=Path)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument(
        "--contract",
        type=Path,
        default=Path(__file__).with_name("contract.json"),
    )
    parser.add_argument(
        "--fail-below-new-state-ratio",
        action="store_true",
        help="with --native: after writing the report, exit with status 3 when a PHP state stream "
        f"shows new states on fewer frames than {MIN_NEW_STATE_RATIO:.2f}× the native app",
    )
    return parser.parse_args()


def reports(path: Path) -> list[dict[str, Any]]:
    files = sorted(path.rglob("*.json")) if path.is_dir() else [path]
    result: list[dict[str, Any]] = []
    for file in files:
        payload = json.loads(file.read_text(encoding="utf-8"))
        candidates = payload.get("benchmarks", []) if isinstance(payload, dict) else []
        result.extend(item for item in candidates if isinstance(item, dict))
    if not result:
        raise ValueError(f"No Macrobenchmark entries found in {path}")
    return result


def statistic(value: Any, name: str) -> float | None:
    if isinstance(value, (int, float)) and math.isfinite(float(value)):
        return float(value)
    if not isinstance(value, dict):
        return None
    aliases = {
        "median": ("median", "p50", "P50", "minimum"),
        "P50": ("P50", "p50", "median"),
        "P95": ("P95", "p95"),
        "P99": ("P99", "p99"),
        "maximum": ("maximum", "max"),
        "minimum": ("minimum", "min"),
    }
    for key in aliases.get(name, (name,)):
        result = value.get(key)
        if isinstance(result, (int, float)) and math.isfinite(float(result)):
            return float(result)
    runs = value.get("runs")
    if name in ("median", "minimum") and isinstance(runs, list):
        numbers = sorted(float(item) for item in runs if isinstance(item, (int, float)))
        if numbers:
            return numbers[len(numbers) // 2] if name == "median" else numbers[0]
    return None


def metrics(entries: list[dict[str, Any]]) -> dict[tuple[str, str, str], float]:
    result: dict[tuple[str, str, str], float] = {}
    for entry in entries:
        name = str(entry.get("name", "")).split(".")[-1]
        if not name:
            continue
        for group in ("metrics", "sampledMetrics"):
            values = entry.get(group, {})
            if not isinstance(values, dict):
                continue
            for metric, raw in values.items():
                for summary in ("median", "P50", "P90", "P95", "P99", "maximum", "minimum"):
                    value = statistic(raw, summary)
                    if value is not None:
                        result[(name, str(metric), summary)] = value
                if metric == "frameOverrunMs":
                    janky = janky_percent(raw)
                    if janky is not None:
                        result[(name, JANKY_FRAMES, "percent")] = janky
    return result


JANKY_FRAMES = "jankyFrames"


def janky_percent(raw: Any) -> float | None:
    """Share of frames that missed their deadline (frame overrun above zero).

    AndroidX publishes only percentiles of ``frameOverrunMs``; the per-frame
    samples in ``runs`` give the janky-frame rate the Play vitals report.
    """
    if not isinstance(raw, dict) or not isinstance(raw.get("runs"), list):
        return None
    frames = [
        float(value)
        for run in raw["runs"]
        if isinstance(run, list)
        for value in run
        if isinstance(value, (int, float)) and math.isfinite(float(value))
    ]
    if not frames:
        return None
    return 100.0 * sum(1 for value in frames if value > 0.0) / len(frames)


def required_metrics(
    contract: dict[str, Any],
    *,
    pam: bool = False,
) -> set[tuple[str, str]]:
    """Scenario metrics every implementation must report.

    ``pamMetrics`` are PAM Native's own trace sections (PHP batch decode,
    native mount): only the PAM report has to carry them.
    """
    required: set[tuple[str, str]] = set()
    for scenario in contract.get("scenarios", []):
        identifier = str(scenario["id"])
        names = scenario.get("metrics")
        if not isinstance(names, list):
            metric = scenario.get("metric")
            names = [metric] if isinstance(metric, str) else []
        if pam:
            extra = scenario.get("pamMetrics", [])
            names = [*names, *(extra if isinstance(extra, list) else [])]
            names = [*names, *pam_minimums(contract).get(identifier, {})]
        required.update((identifier, str(metric)) for metric in names)
    return required


def optional_metrics(contract: dict[str, Any]) -> set[tuple[str, str]]:
    """Scenario metrics compared only when both reports carry them.

    The iOS contract lists XCTest's scroll hitch signposts here: XCTest
    records them on a physical device, not on a simulator.
    """
    optional: set[tuple[str, str]] = set()
    for scenario in contract.get("scenarios", []):
        names = scenario.get("optionalMetrics", [])
        if isinstance(names, list):
            optional.update((str(scenario["id"]), str(metric)) for metric in names)
    return optional


def pam_minimums(contract: dict[str, Any]) -> dict[str, dict[str, float]]:
    """Per-iteration floors of PAM Native's trace section counts, by scenario.

    A ``propertyPatches`` iteration presses the counter 30 times: each press
    is one PHP batch to decode, and at least one native mount. A count of 0
    means the screen never changed and the decode/mount times measure nothing.
    """
    floors: dict[str, dict[str, float]] = {}
    for scenario in contract.get("scenarios", []):
        values = scenario.get("pamMinimums")
        if isinstance(values, dict):
            floors[str(scenario["id"])] = {str(name): float(value) for name, value in values.items()}
    return floors


def validate_report(
    label: str,
    values: dict[tuple[str, str, str], float],
    contract: dict[str, Any],
    *,
    pam: bool = False,
) -> None:
    available = {(scenario, metric) for scenario, metric, _ in values}
    required = required_metrics(contract, pam=pam)
    scenarios = {scenario for scenario, _ in required}
    absent = sorted(scenarios - {scenario for scenario, _ in available})
    if absent:
        raise ValueError(f"{label} report is missing contract scenarios: {', '.join(absent)}")
    missing = sorted(required - available)
    if missing:
        names = ", ".join(f"{scenario}.{metric}" for scenario, metric in missing)
        raise ValueError(f"{label} report is missing contract metrics: {names}")
    if not pam:
        return
    short: list[str] = []
    for scenario, floors in sorted(pam_minimums(contract).items()):
        for metric, floor in sorted(floors.items()):
            # The smallest iteration: a median hides one that measured nothing.
            lowest = values.get((scenario, metric, "minimum"))
            if lowest is None or lowest < floor:
                shown = "missing" if lowest is None else f"{lowest:g}"
                short.append(f"{scenario}.{metric}={shown} (at least {floor:g})")
    if short:
        raise ValueError(
            f"{label} report has iterations without the PHP patches the scenario makes: "
            + ", ".join(short),
        )


def validate_contract(
    pam: dict[tuple[str, str, str], float],
    baseline: dict[tuple[str, str, str], float],
    contract: dict[str, Any],
    label: str = "React Native",
) -> None:
    validate_report("Pam Native", pam, contract, pam=True)
    validate_report(label, baseline, contract)


def contract_scenarios(contract: dict[str, Any]) -> list[str]:
    return [str(scenario["id"]) for scenario in contract.get("scenarios", [])]


def render(
    pam: dict[tuple[str, str, str], float],
    react: dict[tuple[str, str, str], float],
) -> str:
    shared = sorted(set(pam) & set(react))
    if not shared:
        raise ValueError("Reports do not contain matching scenario and metric names")
    lines = [
        "# Pam Native vs React Native/Nitro",
        "",
        "Lower is better. Values are medians from release-like Android Macrobenchmarks.",
        "",
        "| Scenario | Metric | Statistic | Pam Native | React Native | RN ÷ PAM |",
        "| --- | --- | --- | ---: | ---: | ---: |",
    ]
    for scenario, metric, summary in shared:
        pam_value = pam[(scenario, metric, summary)]
        react_value = react[(scenario, metric, summary)]
        ratio = react_value / pam_value if pam_value > 0.0 and react_value >= 0.0 else None
        ratio_text = f"{ratio:.2f}×" if ratio is not None else "—"
        lines.append(
            f"| `{scenario}` | `{metric}` | `{summary}` | {pam_value:.3f} | "
            f"{react_value:.3f} | {ratio_text} |",
        )
    lines.extend(
        [
            "",
            "The ratio is valid only when both reports follow `contract.json`, use the same",
            "physical device, OS build, thermal state, compilation mode and application payload.",
            "",
        ],
    )
    return "\n".join(lines)


def render_matrix(
    frameworks: dict[str, dict[tuple[str, str, str], float]],
) -> str:
    """Render only measurements shared by every certified framework."""
    if "PAM Native" not in frameworks or len(frameworks) < 2:
        raise ValueError("A framework matrix requires PAM Native and at least one baseline")
    shared = set.intersection(*(set(values) for values in frameworks.values()))
    if not shared:
        raise ValueError("Framework reports do not share any measurements")
    names = list(frameworks)
    lines = [
        "# PAM Native framework matrix",
        "",
        "Lower is better. Every value must come from the same physical-device contract.",
        "",
        "| Scenario | Metric | Statistic | " + " | ".join(names) + " |",
        "| --- | --- | --- | " + " | ".join("---:" for _ in names) + " |",
    ]
    for scenario, metric, summary in sorted(shared):
        values = [frameworks[name][(scenario, metric, summary)] for name in names]
        lines.append(
            f"| `{scenario}` | `{metric}` | `{summary}` | "
            + " | ".join(f"{value:.3f}" for value in values)
            + " |",
        )
    return "\n".join(lines) + "\n"


def render_native(
    pam: dict[tuple[str, str, str], float],
    native: dict[tuple[str, str, str], float],
    contract: dict[str, Any],
) -> str:
    """PAM Native against a platform-native app built from the same contract."""
    order = {name: index for index, name in enumerate(contract_scenarios(contract))}
    required = required_metrics(contract) | optional_metrics(contract) | {
        (scenario, JANKY_FRAMES) for scenario, metric in required_metrics(contract)
        if metric == "frameOverrunMs"
    }
    # "minimum" (the lowest iteration) is read only for the pamMinimums
    # floors; the table compares the statistics in STATISTICS, or the ones
    # the contract lists (the iOS contract asks for P90).
    statistics = tuple(contract.get("statistics", STATISTICS))
    shared = sorted(
        (key for key in set(pam) & set(native) if key[:2] in required and key[2] in statistics),
        key=lambda key: (order.get(key[0], len(order)), key[1], statistics.index(key[2])),
    )
    if not shared:
        raise ValueError("Reports do not contain matching scenario and metric names")
    lines = [
        "# Pam Native vs platform native",
        "",
        "Lower is better. PAM ÷ native above 1.00× means PAM Native is slower or",
        "heavier; overrun ratios are omitted when the native value is not positive.",
        "",
        "| Scenario | Metric | Statistic | Pam Native | Native | PAM ÷ native |",
        "| --- | --- | --- | ---: | ---: | ---: |",
    ]
    for scenario, metric, summary in shared:
        pam_value = pam[(scenario, metric, summary)]
        native_value = native[(scenario, metric, summary)]
        ratio = pam_value / native_value if native_value > 0.0 and pam_value >= 0.0 else None
        ratio_text = f"{ratio:.2f}×" if ratio is not None else "—"
        lines.append(
            f"| `{scenario}` | `{metric}` | `{summary}` | {pam_value:.3f} | "
            f"{native_value:.3f} | {ratio_text} |",
        )
    lines.append("")
    if any(metric == JANKY_FRAMES for _, metric, _ in shared):
        lines.append("`jankyFrames` is the percentage of frames whose overrun is above zero.")
    lines.extend(
        [
            "Compare apps only from the same device or emulator image, OS build,",
            "compilation mode and payload. On an emulator or a simulator, read the",
            "ratio, not the absolute values.",
            "",
        ],
    )
    return "\n".join(lines)


STATISTICS = ("median", "P50", "P95", "P99", "maximum", "percent")

STREAM = "phpStateStream"

# The PHP state streams of the contract: with the 10,000-row list, and without it.
STREAMS = (STREAM, "phpStateStreamBare")


def iteration_runs(entries: list[dict[str, Any]], scenario: str, metric: str) -> list[float] | None:
    """Per-iteration values of one scenario metric, in iteration order."""
    for entry in entries:
        if str(entry.get("name", "")).split(".")[-1] != scenario:
            continue
        raw = entry.get("metrics", {}).get(metric) if isinstance(entry.get("metrics"), dict) else None
        if isinstance(raw, dict) and isinstance(raw.get("runs"), list):
            return [float(value) for value in raw["runs"] if isinstance(value, (int, float))]
    return None


def produced_states(path: Path, scenario: str = STREAM) -> list[int] | None:
    """The ``Done: N updates`` counts the benchmark wrote per iteration.

    N is the producer's counter (PHP ticks, or values the Compose flow wrote
    into its state), not the number of states a frame showed.
    """
    files = sorted(path.rglob(f"{scenario}-updates.json")) if path.is_dir() else []
    if not files:
        return None
    payload = json.loads(files[0].read_text(encoding="utf-8"))
    values = payload.get("updates") if isinstance(payload, dict) else None
    return [int(value) for value in values] if isinstance(values, list) else None


def render_stream(
    pam_path: Path,
    native_path: Path,
    pam_entries: list[dict[str, Any]],
    native_entries: list[dict[str, Any]],
    scenario: str = STREAM,
) -> str:
    """Per-iteration counts of a PHP state stream, side by side.

    A frame shows at most one state, so ``frameCount`` caps what reached the
    screen. ``PamNative.mount`` counts the patches PAM Native applied to its
    views; the native app has no such section. ``streamNewStateFrames`` of
    ``streamFrames`` is measured the same way in both apps
    (``StreamStateFramesMetric``, board #1057): the frames of the stream that
    showed a state the frame before did not.
    """

    def cell(values: list[float] | list[int] | None, digits: int | None = None) -> str:
        if not values:
            return "missing"
        return ", ".join(f"{value:.{digits}f}" if digits is not None else f"{value:g}" for value in values)

    pam_per_frame = iteration_runs(pam_entries, scenario, PER_FRAME)
    native_per_frame = iteration_runs(native_entries, scenario, PER_FRAME)
    medians = new_state_medians(pam_entries, native_entries, scenario)

    rows = [
        (
            "state changes produced (8 ms ticks completed)",
            produced_states(pam_path, scenario),
            cell(produced_states(native_path, scenario)),
        ),
        (
            "frames drawn (`frameCount`)",
            iteration_runs(pam_entries, scenario, "frameCount"),
            cell(iteration_runs(native_entries, scenario, "frameCount")),
        ),
        (
            "screen patches applied (`PamNative.mountCount`)",
            iteration_runs(pam_entries, scenario, "PamNative.mountCount"),
            "—",
        ),
        (
            "frames of the stream (`streamFrames`)",
            iteration_runs(pam_entries, scenario, "streamFrames"),
            cell(iteration_runs(native_entries, scenario, "streamFrames")),
        ),
        (
            "frames with a new state (`streamNewStateFrames`)",
            iteration_runs(pam_entries, scenario, "streamNewStateFrames"),
            cell(iteration_runs(native_entries, scenario, "streamNewStateFrames")),
        ),
    ]
    lines = [
        f"## `{scenario}` per iteration",
        "",
        "| Count | Pam Native | Native |",
        "| --- | --- | --- |",
    ]
    for label, pam_values, native_cell in rows:
        lines.append(f"| {label} | {cell(pam_values)} | {native_cell} |")
    lines.append(
        f"| new state per frame (`{PER_FRAME}`) | {cell(pam_per_frame, 3)} | {cell(native_per_frame, 3)} |",
    )
    lines.extend(
        [
            "",
            "A frame shows at most one state: produced changes above the frame count",
            "were overwritten before any frame drew them. The 5 s stream asks for 625.",
        ],
    )
    if medians is not None:
        pam_median, native_median = medians
        lines.append(
            f"New state per frame, median: PAM Native {pam_median:.3f}, native {native_median:.3f}, "
            f"PAM ÷ native {pam_median / native_median:.2f}× (higher is better; the #702 target is 1.00× ± 5%).",
        )
    lines.append("")
    return "\n".join(lines)


# StreamStateFramesMetric (android/macrobenchmark): frames of the stream that showed a new state.
PER_FRAME = "streamNewStatePerFrame"

# The floor of the baseline gate on PER_FRAME, as PAM ÷ native of the iteration
# medians (board #1313). After pam-native#462, six 4-vCPU runs of both streams
# gave 0.989× to 1.01×; the commit deferral that change fixed (board #1290) gave
# 0.975× to 0.989× and failed no job. A regression like the one board #822
# fixed (0.73 new state per frame) fails by far.
MIN_NEW_STATE_RATIO = 0.98

# Exit status of --fail-below-new-state-ratio when the report was written but a
# stream misses the floor, so the CI tells it from a report that failed.
GOAL_MISSED = 3


def new_state_medians(
    pam_entries: list[dict[str, Any]],
    native_entries: list[dict[str, Any]],
    scenario: str,
) -> tuple[float, float] | None:
    """Medians of the per-iteration ``streamNewStatePerFrame``, PAM Native and native."""
    pam_per_frame = iteration_runs(pam_entries, scenario, PER_FRAME)
    native_per_frame = iteration_runs(native_entries, scenario, PER_FRAME)
    if not pam_per_frame or not native_per_frame:
        return None
    pam_median = statistic({"runs": pam_per_frame}, "median")
    native_median = statistic({"runs": native_per_frame}, "median")
    if pam_median is None or not native_median:
        return None
    return pam_median, native_median


def new_state_failures(
    pam_entries: list[dict[str, Any]],
    native_entries: list[dict[str, Any]],
    scenarios: list[str] | tuple[str, ...],
    minimum: float = MIN_NEW_STATE_RATIO,
) -> list[str]:
    """Streams whose PAM ÷ native new state per frame is below ``minimum``.

    A stream without the metric in either report fails too: the gate cannot
    pass on a number it did not read.
    """
    failures: list[str] = []
    for scenario in scenarios:
        medians = new_state_medians(pam_entries, native_entries, scenario)
        if medians is None:
            failures.append(f"`{scenario}`: no `{PER_FRAME}` iterations in both reports to check.")
            continue
        pam_median, native_median = medians
        ratio = pam_median / native_median
        if ratio < minimum:
            failures.append(
                f"`{scenario}`: new state per frame, median, PAM Native {pam_median:.3f} ÷ native "
                f"{native_median:.3f} = {ratio:.3f}×, below the {minimum:.2f}× floor.",
            )
    return failures


def main() -> None:
    options = arguments()
    contract = json.loads(options.contract.read_text(encoding="utf-8"))
    pam = metrics(reports(options.pam))
    validate_report("Pam Native", pam, contract, pam=True)
    frameworks = {"PAM Native": pam}
    for label, path in (
        ("React Native", options.react_native),
        ("Flutter", options.flutter),
        ("Platform native", options.native),
    ):
        if path is not None:
            values = metrics(reports(path))
            validate_report(label, values, contract)
            frameworks[label] = values
    if len(frameworks) < 2:
        raise SystemExit("compare.py needs --react-native, --flutter or --native")
    if list(frameworks) == ["PAM Native", "React Native"]:
        output = render(pam, frameworks["React Native"])
    elif list(frameworks) == ["PAM Native", "Platform native"]:
        output = render_native(pam, frameworks["Platform native"], contract)
        for scenario in STREAMS:
            if scenario in contract_scenarios(contract):
                output += "\n" + render_stream(
                    options.pam, options.native, reports(options.pam), reports(options.native), scenario,
                )
    else:
        output = render_matrix(frameworks)
    options.output.parent.mkdir(parents=True, exist_ok=True)
    options.output.write_text(output, encoding="utf-8")
    print(options.output)
    if options.fail_below_new_state_ratio:
        if options.native is None:
            raise SystemExit("--fail-below-new-state-ratio needs --native")
        streams = [scenario for scenario in STREAMS if scenario in contract_scenarios(contract)]
        failures = new_state_failures(reports(options.pam), reports(options.native), streams)
        if failures:
            print("The #702 goal of applying every PHP state the frame rate allows is missed:", file=sys.stderr)
            for failure in failures:
                print(f"- {failure}", file=sys.stderr)
            raise SystemExit(GOAL_MISSED)
        print(f"New state per frame: PAM ÷ native at or above {MIN_NEW_STATE_RATIO:.2f}× in {', '.join(streams)}.")


if __name__ == "__main__":
    main()
