#!/usr/bin/env python3
"""Where a PAM Native cold start spends its time until the first full frame (board #731).

Reads the ``PamNative.start.*`` metrics that ``PamStartupStagesMetric`` adds
to the ``coldStartup`` scenario (when each stage started and how long it
took, from ``bindApplication``) and the ``timeToFullDisplayMs`` of the same
iterations, and writes a Markdown table of the path to the first frame.

The path is a chain of boundaries, each one waiting for the one before it:
the launch until the process runs ``bindApplication``, the Activity's
``onCreate`` until it launches PHP, the launch thread waiting for the
library and the bundle, the runtime start, ``php_embed_init``, the app's
entry script, the first render pass that ends after it, the first batch
waiting for the main thread, its mount and ``reportFullyDrawn()``. A segment
is the time from the latest boundary reached so far to the next one (zero
when that boundary was already behind, e.g. a first render inside the entry
script), so the segments add up to the time to full display. Segments that
fall inside a traced section are "traced"; the rest is time between
sections. With the platform-native reports, each segment is also given as a
share of the gap between the two apps' medians.
"""

from __future__ import annotations

import argparse
import json
import math
from pathlib import Path
from typing import Any

SCENARIO = "coldStartup"
PREFIX = "PamNative.start."
TTFD = "timeToFullDisplayMs"
TOTAL = "processToFullyDrawn"

# (segment, ends at boundary, thread, traced, what it is). A boundary is
# "<stage>@start" or "<stage>@end" of the first section of that stage.
PATH = (
    ("launch", None, "system", False, "launch intent until the new process runs bindApplication"),
    ("bindApplication", "bindApplication@end", "main", True, "platform binds the application (providers, Application.onCreate)"),
    ("toActivity", "onCreate@start", "main", False, "bindApplication until PamActivity.onCreate"),
    ("onCreate", "awaitBundle@start", "main", True, "onCreate until it launches PHP (native views, theme, renderer)"),
    ("awaitBundle", "awaitBundle@end", "launch", True, "waits for the engine library and the bundle"),
    ("runtime", "php@start", "launch", True, "runtime start: environment, opcache stamp, nativeStart, worker thread"),
    ("php", "php@end", "worker", True, "php_embed_init: SAPI, modules, opcache, request startup"),
    ("toEntry", "entry@start", "worker", False, "php_embed_init until the entry script runs"),
    ("entry", "entry@end", "worker", True, "entry script: Composer autoload, app bootstrap, what it renders"),
    ("firstPass", "decode@end", "worker", True, "first render pass after the entry: render, encode, commit, decode"),
    ("batchWait", "mount@start", "main", True, "first batch waits for the main thread"),
    ("mount", "mount@end", "main", True, "host mounts the first batch"),
    ("fullyDrawn", "reportFullyDrawn@end", "main", False, "mount until reportFullyDrawn() returns"),
)

# Off the path or inside a segment above, reported for where the time went.
DETAILS = (
    ("bundleInstall", "asset-install", "embedded bundle extracted and verified (starts with the process)"),
    ("library", "startup", "System.loadLibrary of the engine"),
    ("bundleResolve", "startup", "embedded or OTA entry resolved (waits for the install)"),
    ("php.flush", "worker", "first render pass"),
    ("php.render", "worker", "↳ render() of the first screen"),
    ("engine.commit", "worker", "↳ C engine commits the first frame"),
)


def arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--pam", required=True, type=Path, nargs="+", help="PAM report directories (runs)")
    parser.add_argument("--native", type=Path, nargs="*", default=[], help="platform-native report directories")
    parser.add_argument("--output", required=True, type=Path)
    return parser.parse_args()


def cold_start(path: Path) -> dict[str, list[float]]:
    """Metric name → per-iteration values of the coldStartup scenario in one run directory."""
    files = sorted(path.rglob("*.json")) if path.is_dir() else [path]
    for file in files:
        payload = json.loads(file.read_text(encoding="utf-8"))
        if not isinstance(payload, dict):
            continue
        for entry in payload.get("benchmarks", []):
            if not isinstance(entry, dict) or str(entry.get("name", "")).split(".")[-1] != SCENARIO:
                continue
            metrics = entry.get("metrics", {})
            return {
                str(name): [float(value) for value in raw.get("runs", []) if isinstance(value, (int, float))]
                for name, raw in metrics.items()
                if isinstance(raw, dict)
            }
    raise ValueError(f"No {SCENARIO} results in {path}")


def iterations(metrics: dict[str, list[float]]) -> list[dict[str, float]]:
    """One {metric: value} per iteration (metrics without a value that iteration are left out)."""
    count = max((len(values) for values in metrics.values()), default=0)
    return [
        {name: values[index] for name, values in metrics.items() if index < len(values)}
        for index in range(count)
    ]


def boundary(iteration: dict[str, float], name: str) -> float:
    stage, edge = name.split("@")
    started = iteration.get(f"{PREFIX}{stage}AtMs")
    duration = iteration.get(f"{PREFIX}{stage}Ms")
    if started is None or duration is None:
        raise ValueError(f"Stage {stage} missing in an iteration")
    return started if edge == "start" else started + duration


def segments(iteration: dict[str, float]) -> dict[str, float]:
    """Segment → milliseconds on the path to the first full frame, for one iteration."""
    total = iteration.get(f"{PREFIX}{TOTAL}Ms")
    ttfd = iteration.get(TTFD)
    if total is None or ttfd is None:
        raise ValueError(f"{PREFIX}{TOTAL}Ms or {TTFD} missing in an iteration")
    result = {"launch": max(0.0, ttfd - total)}
    reached = 0.0
    for name, end, _, _, _ in PATH[1:]:
        at = boundary(iteration, end)
        result[name] = max(0.0, at - reached)
        reached = max(reached, at)
    return result


def median(values: list[float]) -> float:
    ordered = sorted(values)
    middle = len(ordered) // 2
    return ordered[middle] if len(ordered) % 2 else (ordered[middle - 1] + ordered[middle]) / 2


def fmt(value: float) -> str:
    return f"{value:,.0f}" if abs(value) >= 100 else f"{value:.1f}"


def report(pam: list[Path], native: list[Path]) -> str:
    runs = [iterations(cold_start(path)) for path in pam]
    if not all(runs):
        raise ValueError("A PAM run has no coldStartup iterations")
    per_run = [[segments(iteration) for iteration in run] for run in runs]
    pooled = [segment for run in per_run for segment in run]
    ttfd = [iteration[TTFD] for run in runs for iteration in run]
    ttfd_median = median(ttfd)
    native_ttfd = [value for path in native for value in cold_start(path).get(TTFD, [])]
    gap = ttfd_median - median(native_ttfd) if native_ttfd else None

    lines = [
        "# PAM Native cold start: the path to the first full frame",
        "",
        f"`{SCENARIO}`, {len(pooled)} iterations in {len(runs)} runs (milliseconds; the range is the",
        "lowest and highest median of a run). Segments add up to the time to full display.",
        "",
    ]
    header = "| Segment | Thread | What | Median | Range | Share |"
    rule = "| --- | --- | --- | ---: | ---: | ---: |"
    if gap is not None:
        header += " Of the gap |"
        rule += " ---: |"
    lines += [header, rule]
    traced = 0.0
    for name, _, thread, is_traced, what in PATH:
        values = [segment[name] for segment in pooled]
        value = median(values)
        run_medians = [median([segment[name] for segment in run]) for run in per_run]
        row = (
            f"| `{name}` | {thread} | {what} | {fmt(value)} | {fmt(min(run_medians))}–{fmt(max(run_medians))} "
            f"| {100 * value / ttfd_median:.0f}% |"
        )
        if gap is not None:
            row += f" {100 * value / gap:.0f}% |"
        lines.append(row)
        traced += sum(values) if is_traced else 0.0
    summed = [sum(segment.values()) for segment in pooled]
    row = f"| **time to full display** | — | `{TTFD}` | {fmt(ttfd_median)} | | 100% |"
    if gap is not None:
        row += " |"
    lines.append(row)
    lines += [
        "",
        f"- Segments against the time to full display: {fmt(median(summed))} against {fmt(ttfd_median)} ms"
        f" ({median(summed) / ttfd_median:.2f}×).",
        f"- Inside a traced section: {100 * traced / sum(summed):.0f}% of the time to full display"
        " (the rest is the launch before the process and the gaps between sections).",
    ]
    if gap is not None:
        lines.append(
            f"- Platform-native app: {fmt(median(native_ttfd))} ms in median ({len(native_ttfd)} iterations);"
            f" PAM Native takes {fmt(gap)} ms more ({ttfd_median / median(native_ttfd):.2f}×)."
        )
    lines += ["", "Where else the time went (median duration; off the path or inside a segment above):", ""]
    lines += ["| Stage | Thread | What | Median | Started at |", "| --- | --- | --- | ---: | ---: |"]
    flat = [iteration for run in runs for iteration in run]
    for stage, thread, what in DETAILS:
        durations = [it[f"{PREFIX}{stage}Ms"] for it in flat if f"{PREFIX}{stage}Ms" in it]
        starts = [it[f"{PREFIX}{stage}AtMs"] for it in flat if f"{PREFIX}{stage}AtMs" in it]
        if durations:
            lines.append(f"| `{stage}` | {thread} | {what} | {fmt(median(durations))} | {fmt(median(starts))} |")
    return "\n".join(lines) + "\n"


def main() -> int:
    options = arguments()
    options.output.write_text(report(options.pam, options.native), encoding="utf-8")
    print(options.output)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
