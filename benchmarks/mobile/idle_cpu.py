#!/usr/bin/env python3
"""Which threads use the CPU of an idle screen, PAM Native against native.

Reads the ``idleCpu-<n>-threads.tsv`` files that ``IdleCpuMetric`` saves for
every iteration of ``PamNativeBenchmark.idleCpu`` (board #1076): the CPU time
and the number of times each thread of the app was put on a CPU inside the
idle window. Writes a Markdown report (and ``--json``): the totals per
iteration, then the threads, median of the iterations, PAM next to native.

Thread names that carry a process id (``binder:12345_4``) are grouped
without it, so the same thread lines up across launches.
"""

from __future__ import annotations

import argparse
import json
import re
import statistics
from dataclasses import dataclass
from pathlib import Path
from typing import Any

PATTERN = "idleCpu-*-threads.tsv"
BINDER = re.compile(r"^binder:\d+_")


@dataclass(frozen=True)
class ThreadUse:
    name: str
    main: bool
    cpu_ms: float
    runs: int


@dataclass(frozen=True)
class Iteration:
    index: int
    window_ms: float
    threads: tuple[ThreadUse, ...]

    @property
    def cpu_ms(self) -> float:
        return sum(thread.cpu_ms for thread in self.threads)

    @property
    def runs(self) -> int:
        return sum(thread.runs for thread in self.threads)

    @property
    def main_runs(self) -> int:
        return sum(thread.runs for thread in self.threads if thread.main)


def thread_key(name: str, main: bool) -> str:
    """The main thread is named after the package: one key for every app."""
    return "(main thread)" if main else BINDER.sub("binder:*_", name)


def parse(text: str, index: int) -> Iteration:
    window_ms: float | None = None
    threads: list[ThreadUse] = []
    header_seen = False
    for line in text.splitlines():
        if not line.strip():
            continue
        if line.startswith("# window_ms\t"):
            window_ms = float(line.split("\t", 1)[1])
            continue
        fields = line.split("\t")
        if not header_seen:
            if fields != ["tid", "thread", "main", "cpu_ms", "runs"]:
                raise ValueError(f"idleCpu-{index}: unexpected header {line!r}")
            header_seen = True
            continue
        if len(fields) != 5:
            raise ValueError(f"idleCpu-{index}: expected 5 columns, got {line!r}")
        _, name, main, cpu_ms, runs = fields
        threads.append(ThreadUse(name, main == "1", float(cpu_ms), int(runs)))
    if window_ms is None or window_ms <= 0:
        raise ValueError(f"idleCpu-{index}: no idle window length")
    if not header_seen:
        raise ValueError(f"idleCpu-{index}: no thread table")
    return Iteration(index, window_ms, tuple(threads))


def iterations(root: Path) -> list[Iteration]:
    found: dict[int, Iteration] = {}
    for path in root.rglob(PATTERN):
        match = re.fullmatch(r"idleCpu-(\d+)-threads\.tsv", path.name)
        if not match:
            continue
        index = int(match.group(1))
        if index in found:
            raise ValueError(f"two idleCpu-{index}-threads.tsv under {root}")
        found[index] = parse(path.read_text(encoding="utf-8"), index)
    if not found:
        raise ValueError(f"no {PATTERN} under {root}")
    return [found[index] for index in sorted(found)]


def summarize(runs: list[Iteration]) -> dict[str, Any]:
    keys = sorted({thread_key(t.name, t.main) for run in runs for t in run.threads})
    threads: dict[str, dict[str, float]] = {}
    for key in keys:
        # A thread that did not run in an iteration used 0 ms there.
        cpu = [sum(t.cpu_ms for t in run.threads if thread_key(t.name, t.main) == key) for run in runs]
        woke = [sum(t.runs for t in run.threads if thread_key(t.name, t.main) == key) for run in runs]
        threads[key] = {"cpuMs": statistics.median(cpu), "runs": statistics.median(woke)}
    return {
        "iterations": [
            {
                "index": run.index,
                "windowMs": run.window_ms,
                "cpuMs": run.cpu_ms,
                "cpuPercent": 100 * run.cpu_ms / run.window_ms,
                "wakeupsPerSecond": 1000 * run.runs / run.window_ms,
                "mainThreadWakeupsPerSecond": 1000 * run.main_runs / run.window_ms,
            }
            for run in runs
        ],
        "median": {
            "cpuMs": statistics.median(run.cpu_ms for run in runs),
            "cpuPercent": statistics.median(100 * run.cpu_ms / run.window_ms for run in runs),
            "wakeupsPerSecond": statistics.median(1000 * run.runs / run.window_ms for run in runs),
            "mainThreadWakeupsPerSecond": statistics.median(
                1000 * run.main_runs / run.window_ms for run in runs
            ),
        },
        "threads": threads,
    }


def markdown(pam: dict[str, Any], native: dict[str, Any], top: int = 12) -> str:
    lines = [
        "## Idle CPU (idleCpu, board #1076)",
        "",
        "The launch screen untouched, 8 s after its first frame, over the window",
        "of each iteration. A wakeup is a thread of the app put on a CPU.",
        "",
        "| | PAM Native | Platform native |",
        "| --- | ---: | ---: |",
    ]
    rows = (
        ("CPU time (ms, median)", "cpuMs", "{:.2f}"),
        ("CPU (% of one core, median)", "cpuPercent", "{:.3f}"),
        ("Wakeups per second (median)", "wakeupsPerSecond", "{:.1f}"),
        ("Main thread wakeups per second (median)", "mainThreadWakeupsPerSecond", "{:.1f}"),
    )
    for label, key, form in rows:
        lines.append(f"| {label} | {form.format(pam['median'][key])} | {form.format(native['median'][key])} |")
    lines += [
        "",
        "Per iteration (CPU ms / wakeups per second):",
        "",
        "- PAM Native: " + iteration_list(pam),
        "- Platform native: " + iteration_list(native),
        "",
        "| Thread | PAM CPU ms | PAM wakeups | Native CPU ms | Native wakeups |",
        "| --- | ---: | ---: | ---: | ---: |",
    ]
    names = set(pam["threads"]) | set(native["threads"])
    zero = {"cpuMs": 0.0, "runs": 0.0}

    def weight(name: str) -> float:
        return max(pam["threads"].get(name, zero)["cpuMs"], native["threads"].get(name, zero)["cpuMs"])

    ranked = sorted(names, key=lambda name: (-weight(name), name))
    for name in ranked[:top]:
        p = pam["threads"].get(name, zero)
        n = native["threads"].get(name, zero)
        lines.append(
            f"| `{name}` | {p['cpuMs']:.2f} | {p['runs']:g} | {n['cpuMs']:.2f} | {n['runs']:g} |"
        )
    if len(ranked) > top:
        lines.append(f"| {len(ranked) - top} more threads | | | | |")
    return "\n".join(lines) + "\n"


def iteration_list(summary: dict[str, Any]) -> str:
    return ", ".join(
        f"{run['cpuMs']:.2f} / {run['wakeupsPerSecond']:.1f}" for run in summary["iterations"]
    )


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--pam", required=True, type=Path)
    parser.add_argument("--native", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--json", type=Path)
    options = parser.parse_args()
    pam = summarize(iterations(options.pam))
    native = summarize(iterations(options.native))
    options.output.write_text(markdown(pam, native), encoding="utf-8")
    if options.json:
        options.json.write_text(json.dumps({"pam": pam, "native": native}, indent=2) + "\n", encoding="utf-8")
    print(options.output.read_text(encoding="utf-8"))


if __name__ == "__main__":
    main()
