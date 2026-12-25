#!/usr/bin/env python3
"""Where one PHP state update of the stream spends its time (board #730).

Reads the ``PamNative.*`` stage metrics that ``PamUpdateStagesMetric`` adds
to the ``phpStateStream`` and ``phpStateStreamBare`` scenarios of PAM
Native's Macrobenchmark reports (one or more runs, pooled) and writes a
Markdown table: median, P95 and mean of each stage, the updates PHP handled
against the commits the host mounted, and whether the stages on the tick
loop add up to the interval between two updates.

The tick loop of the stream: PHP handles a timer result
(``php.result``, which arms the next tick of the 8 ms ``Timers::every``
timer for what is left until it is due), the timer waits on its
own thread (``timer``: arm to fire, ``pam-timers``), and its result waits for the PHP
worker (``queue.result``). Their means add up to the mean interval between
two handled results (``resultInterval``) when no stage is missing.
"""

from __future__ import annotations

import argparse
import json
import math
from pathlib import Path
from typing import Any

SCENARIOS = ("phpStateStream", "phpStateStreamBare")
PREFIX = "PamNative."

# (stage, where it runs, what it is), in the order an update goes through.
STAGES = (
    ("timer", "timers", "timer armed by PHP until it fires (up to 8 ms asked)"),
    ("queue.result", "worker", "timer result waiting for the PHP worker"),
    ("php.result", "worker", "PHP handles the tick (state change, arms the next timer)"),
    ("php.flush", "worker", "render pass: the rows below, plus lifecycle and cycles"),
    ("php.detect", "worker", "↳ component state compared with its snapshot"),
    ("php.render", "worker", "↳ render() to an element tree"),
    ("php.theme", "worker", "↳ app theme applied to the tree (apps with a theme)"),
    ("php.encode", "worker", "↳ diff against the last frame and encode"),
    ("engine.commit", "worker", "↳ C engine applies the frame, lays out, builds the batch"),
    ("decode", "worker", "↳ host decodes the batch"),
    ("queue.batch", "main", "batch waiting for the frame that mounts it"),
    ("mount", "main", "host applies the batch to the views"),
)
LOOP = ("php.result", "timer", "queue.result")
FLUSH_PARTS = ("php.detect", "php.render", "php.theme", "php.encode", "engine.commit", "decode")
COUNTS = ("php.result", "php.flush", "engine.commit", "mount")
THREADS = (
    ("worker", "PHP worker"),
    ("main", "main"),
    ("renderThread", "RenderThread"),
    ("timers", "pam-timers"),
)
TOLERANCE = 0.15


def arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--pam", required=True, type=Path, nargs="+", help="PAM report directories (runs)")
    parser.add_argument("--output", required=True, type=Path)
    return parser.parse_args()


def entries(paths: list[Path]) -> list[dict[str, Any]]:
    result: list[dict[str, Any]] = []
    for path in paths:
        files = sorted(path.rglob("*.json")) if path.is_dir() else [path]
        for file in files:
            payload = json.loads(file.read_text(encoding="utf-8"))
            if isinstance(payload, dict):
                result.extend(item for item in payload.get("benchmarks", []) if isinstance(item, dict))
    return result


def numbers(values: Any) -> list[float]:
    """Finite numbers of a ``runs`` value, flattening per-iteration lists."""
    if isinstance(values, (int, float)) and not isinstance(values, bool):
        return [float(values)] if math.isfinite(float(values)) else []
    if isinstance(values, list):
        return [number for item in values for number in numbers(item)]
    return []


def collect(paths: list[Path]) -> dict[str, dict[str, list[float]]]:
    """Scenario → metric → every sample (sampled) or iteration value (single)."""
    pooled: dict[str, dict[str, list[float]]] = {}
    for entry in entries(paths):
        scenario = str(entry.get("name", "")).split(".")[-1]
        if scenario not in SCENARIOS:
            continue
        target = pooled.setdefault(scenario, {})
        for group in ("metrics", "sampledMetrics"):
            values = entry.get(group, {})
            if not isinstance(values, dict):
                continue
            for metric, raw in values.items():
                if str(metric).startswith(PREFIX) and isinstance(raw, dict):
                    target.setdefault(str(metric)[len(PREFIX):], []).extend(numbers(raw.get("runs")))
    return pooled


def percentile(values: list[float], fraction: float) -> float:
    """Nearest-rank percentile (P50 is the median of an odd count)."""
    ordered = sorted(values)
    rank = max(1, math.ceil(fraction * len(ordered)))
    return ordered[rank - 1]


def mean(values: list[float]) -> float:
    return sum(values) / len(values)


def samples(metrics: dict[str, list[float]], stage: str) -> list[float]:
    return metrics.get(f"{stage}Ms", [])


def loop_check(metrics: dict[str, list[float]]) -> tuple[float, float, float]:
    """Mean interval between two updates, the sum of the loop stages' means, and their ratio."""
    interval = samples(metrics, "resultInterval")
    parts = [samples(metrics, stage) for stage in LOOP]
    if not interval or not all(parts):
        missing = [stage for stage, values in zip(("resultInterval", *LOOP), (interval, *parts)) if not values]
        raise ValueError(f"Stage samples missing: {', '.join(missing)}")
    total = sum(mean(values) for values in parts)
    measured = mean(interval)
    return measured, total, total / measured


def flush_other(metrics: dict[str, list[float]]) -> float | None:
    """Mean time of a render pass outside its traced parts (lifecycle, cycles, glue)."""
    flush = samples(metrics, "php.flush")
    if not flush:
        return None
    parts = 0.0
    for stage in FLUSH_PARTS:
        values = samples(metrics, stage)
        if values:
            # Parts may run fewer times than the pass (an unchanged tree skips the encode).
            parts += sum(values) / len(flush)
    return mean(flush) - parts


def thread_rows(metrics: dict[str, list[float]]) -> list[str]:
    """Median per iteration of each thread's running and runnable time over the stream."""
    window = metrics.get("streamWindowMs", [])
    if not window:
        return []
    span = percentile(window, 0.5)
    rows = [
        "",
        f"Threads over the stream (first to last update, median {span:.0f} ms per iteration;",
        "runnable = ready but waiting for a CPU):",
        "",
        "| Thread | Running | Runnable | Running share | Runnable share |",
        "| --- | ---: | ---: | ---: | ---: |",
    ]
    for role, label in THREADS:
        running = metrics.get(f"thread.{role}RunningMs", [])
        runnable = metrics.get(f"thread.{role}RunnableMs", [])
        if not running or not runnable:
            continue
        run, wait = percentile(running, 0.5), percentile(runnable, 0.5)
        rows.append(
            f"| {label} | {run:.0f} ms | {wait:.0f} ms | {run / span:.0%} | {wait / span:.0%} |",
        )
    in_frame = metrics.get("thread.mainInFrameMs", [])
    if in_frame:
        busy = percentile(in_frame, 0.5)
        rows += [
            "",
            f"The main thread was inside `Choreographer#doFrame` for {busy:.0f} ms ({busy / span:.0%}) of the stream: "
            "a timer or a batch posted to it waits for the frame to end.",
        ]
    return rows


def render(pooled: dict[str, dict[str, list[float]]]) -> str:
    present = [scenario for scenario in SCENARIOS if scenario in pooled]
    if not present:
        raise ValueError("No phpStateStream stage metrics (PamNative.*) in the reports")
    lines = [
        "# PHP state stream: time per update, by stage",
        "",
        "Every `PamNative.*` trace section of the stream, all iterations and runs pooled",
        "(milliseconds; `↳` rows run inside the render pass above them).",
        "",
    ]
    for scenario in present:
        metrics = pooled[scenario]
        lines += [
            f"## `{scenario}`",
            "",
            "| Stage | Thread | What | Median | P95 | Mean | Sections |",
            "| --- | --- | --- | ---: | ---: | ---: | ---: |",
        ]
        for stage, thread, what in STAGES:
            values = samples(metrics, stage)
            if not values:
                lines.append(f"| `{stage}` | {thread} | {what} | — | — | — | 0 |")
                continue
            lines.append(
                f"| `{stage}` | {thread} | {what} | {percentile(values, 0.5):.2f} | "
                f"{percentile(values, 0.95):.2f} | {mean(values):.2f} | {len(values)} |",
            )
        other = flush_other(metrics)
        if other is not None:
            lines.append(f"| render pass, untraced | worker | ↳ `php.flush` minus its parts (mean) | — | — | {other:.2f} | — |")
        interval = samples(metrics, "resultInterval")
        if interval:
            lines.append(
                f"| **interval** | — | one handled update to the next | {percentile(interval, 0.5):.2f} | "
                f"{percentile(interval, 0.95):.2f} | {mean(interval):.2f} | {len(interval)} |",
            )
        measured, total, ratio = loop_check(metrics)
        verdict = "within" if abs(ratio - 1.0) <= TOLERANCE else "**outside**"
        counts = []
        for stage in COUNTS:
            per_iteration = metrics.get(f"{stage}Count", [])
            if per_iteration:
                counts.append(f"`{stage}` {percentile(per_iteration, 0.5):g}")
        lines += [
            "",
            f"- Tick loop: `php.result` + `timer` + `queue.result` = {total:.2f} ms against a mean interval of "
            f"{measured:.2f} ms ({ratio:.2f}×, {verdict} ±{TOLERANCE:.0%}).",
            "- Median per iteration: " + ", ".join(counts) + " (updates PHP handled, render passes, "
            "frames committed, host mounts).",
        ]
        frame = metrics.get("frameBytes", [])
        batch = metrics.get("batchBytes", [])
        if frame and batch:
            lines.append(
                f"- Bytes per commit (median): PHP frame {percentile(frame, 0.5):g}, host batch {percentile(batch, 0.5):g}.",
            )
        lines += thread_rows(metrics)
        lines.append("")
    return "\n".join(lines)


def main() -> None:
    options = arguments()
    output = render(collect(options.pam))
    options.output.parent.mkdir(parents=True, exist_ok=True)
    options.output.write_text(output, encoding="utf-8")
    print(options.output)


if __name__ == "__main__":
    main()
