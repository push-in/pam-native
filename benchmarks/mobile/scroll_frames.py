#!/usr/bin/env python3
"""What the slow frames of a scroll were spent on, PAM Native against native.

Reads the ``<scenario>-<n>-frames.tsv`` files that ``ScrollFramesMetric``
saves for every iteration of a scroll scenario (``listWithImages``,
``virtualizedListScroll``; board #1138) and splits each app's frames in two:
the tail (frames whose overrun is at or above the iteration's P90, the frames
behind the ``frameOverrunMs`` P95 and P99 of the comparison) and the rest.
For both groups, both apps, it writes a Markdown report (and ``--json``):

- the jank types SurfaceFlinger gave the frames (FrameTimeline);
- the scheduler states of the main thread and the RenderThread inside the
  frame, mean milliseconds per frame;
- the self time of the frame's sections, mean milliseconds per frame, first
  by group, then the sections that weigh the most in the tail.

Digits in section names (frame tokens, buffer numbers, sizes) become ``N``,
so the same section lines up across frames and apps.
"""

from __future__ import annotations

import argparse
import json
import math
import re
import statistics
from collections import defaultdict
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable

DIGITS = re.compile(r"\d+(?:\.\d+)?")
# BLASTBufferQueue sections carry the window name (VRI[PamActivity], VRI[MainActivity]);
# without this, the same section of the two apps lands in two rows.
WINDOW = re.compile(r"VRI\[[^\]]*\]")
TAIL_PERCENTILE = 0.90
STATES = {"Running": "Running", "R": "Runnable", "R+": "Runnable", "S": "Sleeping", "D": "Disk/uninterruptible"}
JANK_TYPES = (
    "App Deadline Missed",
    "Buffer Stuffing",
    "SurfaceFlinger CPU Deadline Missed",
    "SurfaceFlinger GPU Deadline Missed",
    "Display HAL",
    "Prediction Error",
)


@dataclass
class Frame:
    token: int
    overrun_ms: float
    dur_ms: float
    jank_types: frozenset[str]
    sections: dict[tuple[str, str], float] = field(default_factory=dict)
    states: dict[tuple[str, str], float] = field(default_factory=dict)


def section_key(role: str, name: str) -> tuple[str, str]:
    return role, DIGITS.sub("N", WINDOW.sub("VRI[window]", name))


def parse(text: str, label: str) -> list[Frame]:
    frames: dict[int, Frame] = {}
    pending: list[tuple[str, list[str]]] = []
    for number, line in enumerate(text.splitlines(), 1):
        if not line.strip() or line.startswith("#"):
            continue
        fields = line.split("\t")
        kind = fields[0]
        if kind == "F" and len(fields) == 5:
            token = int(fields[1])
            types = frozenset(t.strip() for t in fields[4].split(",") if t.strip())
            frames[token] = Frame(token, float(fields[2]), float(fields[3]), types)
        elif kind in ("S", "T") and len(fields) == 5:
            pending.append((kind, fields))
        else:
            raise ValueError(f"{label}:{number}: unexpected row {line!r}")
    if not frames:
        raise ValueError(f"{label}: no frame rows")
    for kind, fields in pending:
        frame = frames.get(int(fields[1]))
        # A Choreographer#doFrame whose frame SurfaceFlinger never saw (the
        # first frame of the trace, a frame the app dropped) has no F row.
        if frame is None:
            continue
        if kind == "S":
            key = section_key(fields[2], fields[4])
            frame.sections[key] = frame.sections.get(key, 0.0) + float(fields[3])
        else:
            key = (fields[2], STATES.get(fields[3], fields[3]))
            frame.states[key] = frame.states.get(key, 0.0) + float(fields[4])
    return [frames[token] for token in sorted(frames)]


def iterations(root: Path, scenario: str) -> list[list[Frame]]:
    pattern = re.compile(re.escape(scenario) + r"-(\d+)-frames\.tsv")
    found: dict[int, list[Frame]] = {}
    for path in root.rglob(f"{scenario}-*-frames.tsv"):
        match = pattern.fullmatch(path.name)
        if not match:
            continue
        index = int(match.group(1))
        if index in found:
            raise ValueError(f"two {path.name} under {root}")
        found[index] = parse(path.read_text(encoding="utf-8"), path.name)
    if not found:
        raise ValueError(f"no {scenario}-<n>-frames.tsv under {root}")
    return [found[index] for index in sorted(found)]


def nearest_rank(values: list[float], fraction: float) -> float:
    ordered = sorted(values)
    return ordered[max(0, math.ceil(fraction * len(ordered)) - 1)]


def split(runs: list[list[Frame]]) -> tuple[list[Frame], list[Frame]]:
    """Tail and rest, the tail cut per iteration (each launch is its own run)."""
    tail: list[Frame] = []
    rest: list[Frame] = []
    for frames in runs:
        cut = nearest_rank([frame.overrun_ms for frame in frames], TAIL_PERCENTILE)
        for frame in frames:
            (tail if frame.overrun_ms >= cut else rest).append(frame)
    return tail, rest


def group(key: tuple[str, str]) -> str:
    role, name = key
    if role == "main":
        if name == "postAndWait":
            return "main thread: waiting for the RenderThread (`postAndWait`)"
        return "main thread: input, animation, layout, record (everything else)"
    if name.endswith(" encode") or name.startswith("rc"):
        return "RenderThread: GL calls sent to the emulator's host GPU (`* encode`, `rc*`)"
    if name.startswith(("dequeueBuffer", "queueBuffer", "acquireNextBuffer", "acquireBuffer", "eglSwapBuffers")):
        return "RenderThread: buffer queue and swap"
    return "RenderThread: draw, prepare, Skia ops (everything else)"


def mean(frames: list[Frame], value: Callable[[Frame], float]) -> float:
    return sum(value(frame) for frame in frames) / len(frames) if frames else 0.0


def summarize_group(frames: list[Frame]) -> dict[str, Any]:
    sections: dict[tuple[str, str], float] = defaultdict(float)
    states: dict[tuple[str, str], float] = defaultdict(float)
    groups: dict[str, float] = defaultdict(float)
    for frame in frames:
        for key, value in frame.sections.items():
            sections[key] += value
            groups[group(key)] += value
        for key, value in frame.states.items():
            states[key] += value
    count = len(frames) or 1
    return {
        "frames": len(frames),
        "overrunMsMedian": statistics.median(f.overrun_ms for f in frames) if frames else 0.0,
        "durationMsMedian": statistics.median(f.dur_ms for f in frames) if frames else 0.0,
        "jankTypesPercent": {
            name: 100 * sum(name in f.jank_types for f in frames) / count for name in JANK_TYPES
        },
        "statesMs": {f"{role}|{state}": value / count for (role, state), value in sorted(states.items())},
        "groupsMs": {name: value / count for name, value in sorted(groups.items())},
        "sectionsMs": {f"{role}|{name}": value / count for (role, name), value in sections.items()},
    }


def summarize(runs: list[list[Frame]]) -> dict[str, Any]:
    tail, rest = split(runs)
    return {"iterations": len(runs), "tail": summarize_group(tail), "rest": summarize_group(rest)}


def cell(value: float, digits: int = 2) -> str:
    return f"{value:,.{digits}f}"


def markdown(scenario: str, pam: dict[str, Any], native: dict[str, Any], top: int = 12) -> str:
    columns = [(pam, "tail"), (pam, "rest"), (native, "tail"), (native, "rest")]
    header = "| | PAM tail | PAM rest | Native tail | Native rest |\n| --- | ---: | ---: | ---: | ---: |"

    def row(label: str, read: Callable[[dict[str, Any]], float], digits: int = 2) -> str:
        return f"| {label} | " + " | ".join(cell(read(app[part]), digits) for app, part in columns) + " |"

    def keys(name: str) -> list[str]:
        return sorted({key for app, part in columns for key in app[part][name]})

    lines = [
        f"## Scroll frames: `{scenario}`",
        "",
        "Where the slow frames of the scroll went (board #1138). Tail = the frames "
        f"whose overrun is at or above the P{int(TAIL_PERCENTILE * 100)} of their iteration "
        f"({pam['iterations']} PAM and {native['iterations']} native iterations); rest = the other frames. "
        "Milliseconds are means per frame. The emulator draws on the CPU and sends every GL call to "
        "the host: compare the apps with each other, not with a device.",
        "",
        header,
        row("frames", lambda g: g["frames"], 0),
        row("overrun, median (ms)", lambda g: g["overrunMsMedian"]),
        row("frame duration, median (ms)", lambda g: g["durationMsMedian"]),
    ]
    for name in JANK_TYPES:
        if any(app[part]["jankTypesPercent"][name] for app, part in columns):
            lines.append(row(f"% {name}", lambda g, n=name: g["jankTypesPercent"][n], 0))
    lines += ["", "**Threads inside the frame (ms)**", "", header]
    for key in keys("statesMs"):
        role, state = key.split("|", 1)
        thread = "main thread" if role == "main" else "RenderThread"
        lines.append(row(f"{thread}: {state}", lambda g, k=key: g["statesMs"].get(k, 0.0)))
    lines += ["", "**Self time of the frame's sections, by group (ms)**", "", header]
    for name in keys("groupsMs"):
        lines.append(row(name, lambda g, n=name: g["groupsMs"].get(n, 0.0)))
    heaviest = sorted(
        keys("sectionsMs"),
        key=lambda k: -max(pam["tail"]["sectionsMs"].get(k, 0.0), native["tail"]["sectionsMs"].get(k, 0.0)),
    )[:top]
    lines += ["", f"**Sections that weigh the most in the tail (self time, ms; top {top})**", "", header]
    for key in heaviest:
        role, name = key.split("|", 1)
        thread = "main" if role == "main" else "RT"
        label = f"{thread}: `{name[:70]}`"
        lines.append(row(label, lambda g, k=key: g["sectionsMs"].get(k, 0.0)))
    return "\n".join(lines) + "\n"


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--scenario", required=True)
    parser.add_argument("--pam", required=True, type=Path)
    parser.add_argument("--native", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--json", type=Path)
    options = parser.parse_args()
    pam = summarize(iterations(options.pam, options.scenario))
    native = summarize(iterations(options.native, options.scenario))
    options.output.write_text(markdown(options.scenario, pam, native), encoding="utf-8")
    if options.json:
        options.json.write_text(json.dumps({"pam": pam, "native": native}, indent=2) + "\n", encoding="utf-8")
    print(options.output.read_text(encoding="utf-8"))


if __name__ == "__main__":
    main()
