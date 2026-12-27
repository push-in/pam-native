#!/usr/bin/env python3
"""Where a PAM Native cold start spends its time until the first full frame (board #731).

Reads the ``PamNative.start.*`` metrics that ``PamStartupStagesMetric`` adds
to the ``coldStartup`` scenario, the first launch after an install, and to
``coldStartupInstalled``, a cold start of an app that has run before, and to
``coldStartupOtaActive``, the same with an OTA update active (when
each stage started and how long it took, from the start of the platform's ``launching: <package>`` slice, and
that slice's length) and writes a Markdown table of the path to the first
frame.

The path is a chain of boundaries, each one waiting for the one before it:
the launch until the new process runs ``bindApplication``, the Activity's
``onCreate`` until it launches PHP, the launch thread waiting for the
library and the bundle, the runtime start, ``php_embed_init``, the app's
entry script, the first render pass that ends after it, the first batch
waiting for the main thread, its mount, ``reportFullyDrawn()`` and the
window drawing that frame (the end of the launch). A segment is the time
from the latest boundary reached so far to the next one (zero when that
boundary was already behind, e.g. a first render inside the entry script),
so the segments add up to the launch. Each segment is a PAM Native section,
a platform phase (the process start, the bind, the first draw: platform
trace slices bound them) or a gap between two sections. The platform-native reports
give the same platform stages for the baseline app, and each PAM segment is
also given as a share of the gap between the two apps' launches.
"""

from __future__ import annotations

import argparse
import json
import math
import random
from pathlib import Path
from typing import Any, NamedTuple

SCENARIO = "coldStartup"
SCENARIOS = {
    "coldStartup": "the first launch after an install (`pm clear` before every iteration)",
    "coldStartupInstalled": "a cold start of an app that has run before (bundle extracted, opcache file cache warm)",
    "coldStartupOtaActive": "`coldStartupInstalled` with an OTA update active (the host verifies `active.bundle`, then runs its extracted release)",
}
PREFIX = "PamNative.start."
TTFD = "timeToFullDisplayMs"
TTID = "timeToInitialDisplayMs"
LAUNCH = "launch"

# The Google Play Apps Experience Program's criterion for an alternative UI
# toolkit: time to initial display below 400 ms (board ADR 0046 tracks it).
AEP_TTID_MS = 400.0

# The cold-start goal of board #702: PAM Native's launch at most 1.2× the
# platform-native app's.
STARTUP_GOAL = 1.2
# The ratio interval: a percentile bootstrap with a fixed seed, so the same
# reports always give the same interval.
CONFIDENCE = 0.95
RESAMPLES = 2000
MIN_ITERATIONS = 3

# (segment, ends at boundary, thread, kind, what it is). A boundary is
# "<stage>@start" or "<stage>@end" of the first section of that stage, or
# "launch@end".
PATH = (
    ("process", "bindApplication@start", "system", "platform", "launch intent until the new process binds (fork, zygote, ActivityThread.main)"),
    ("bindApplication", "bindApplication@end", "main", "platform", "platform binds the application (providers, Application.onCreate)"),
    ("toActivity", "onCreate@start", "main", "gap", "bindApplication until PamActivity.onCreate"),
    ("onCreate", "awaitBundle@start", "main", "pam", "onCreate until it launches PHP (native views, theme, renderer)"),
    ("awaitBundle", "awaitBundle@end", "launch", "pam", "waits for the engine library and the bundle"),
    ("runtime", "php@start", "launch", "pam", "runtime start: environment, opcache stamp, nativeStart, worker thread"),
    ("php", "php@end", "worker", "pam", "php_embed_init: SAPI, modules, opcache, request startup"),
    ("toEntry", "entry@start", "worker", "gap", "php_embed_init until the entry script runs"),
    ("entry", "entry@end", "worker", "pam", "entry script: Composer autoload, app bootstrap, what it renders"),
    ("firstPass", "decode@end", "worker", "pam", "first render pass after the entry: render, encode, commit, decode"),
    ("batchWait", "mount@start", "main", "pam", "first batch waits for the main thread"),
    ("mount", "mount@end", "main", "pam", "host mounts the first batch"),
    ("fullyDrawn", "reportFullyDrawn@end", "main", "gap", "mount until reportFullyDrawn() returns"),
    ("firstDraw", "launch@end", "main", "platform", "the window draws that frame (end of the launch)"),
)

# The platform-native app has only the platform stages.
NATIVE_PATH = (
    ("process", "bindApplication@start", "launch intent until the new process binds"),
    ("bindApplication", "bindApplication@end", "platform binds the application"),
    ("activity", "launch@end", "bindApplication until the first frame is drawn"),
)

# Off the path or inside a segment above, reported for where the time went.
DETAILS = (
    ("bundleInstall", "asset-install", "embedded bundle extracted and verified (starts with the process)"),
    ("fonts", "font-warm", "default typeface loaded and shaped off the main thread (starts with the process, #1363)"),
    ("library", "startup", "System.loadLibrary of the engine"),
    ("bundleResolve", "startup", "embedded or OTA entry resolved (waits for the install)"),
    ("otaDigest", "startup", "↳ SHA-256 of the active OTA bundle"),
    ("otaSlot", "startup", "↳ completion check of the OTA bundle's extracted release"),
    ("php.flush", "worker", "first render pass"),
    ("php.render", "worker", "↳ render() of the first screen"),
    ("engine.commit", "worker", "↳ C engine commits the first frame"),
)


BUNDLE = "PamNative.bundle."

# Inside bundleInstall (board #798): (step, thread, what). PamStartupStagesMetric
# reports each one's sum over threads, its span (first start to last end) and
# its count.
BUNDLE_STEPS = (
    ("manifest", "asset-install", "reads `pam/manifest.sha256` (the release version)"),
    ("reuse", "asset-install", "checks for a complete extracted release (marker + one stat per file)"),
    ("index", "asset-install", "opens the pack and parses its index"),
    ("backpressure", "asset-install", "waits for the workers to free the 16 MiB in-flight budget"),
    ("read", "asset-install", "reads the compressed chunks from the APK"),
    ("inflate", "workers", "inflates the chunks"),
    ("verify", "workers", "SHA-256 of every file of a chunk against the index"),
    ("write", "workers", "writes the files of a chunk"),
    ("plain", "plain", "copies the plain APK assets (not deferred), each verified"),
    ("drain", "asset-install", "waits for the workers and the plain copy after the last chunk"),
    ("activate", "asset-install", "renames staging to the release: PHP can start (end of `bundleInstall`)"),
    ("inventory", "seal", "after `bundleInstall`: lists the release with sizes (bundles without a pack index; 0 with a pack, #898)"),
    ("syncFiles", "seal + sync", "after `bundleInstall`: fsyncs every file (16 threads)"),
    ("syncDirectories", "seal", "after `bundleInstall`: fsyncs every directory, deepest first"),
    ("seal", "seal", "after `bundleInstall`: writes the completion marker"),
    ("prefetch", "opcache-prefetch", "beside the install, from the process start: reads the OPcache file cache into the page cache (#1191)"),
)


CREATE = "PamNative.create."

# Inside onCreate (board #1198): (step, what), in the order PamActivity.onCreate
# runs them. PamStartupStagesMetric reports each one's duration.
CREATE_STEPS = (
    ("prepare", "starts the library load and the bundle resolution (`PamStartup.prepare`)"),
    ("theme", "content theme and `super.onCreate`"),
    ("appearance", "text processors, night mode, the scheme exported to PHP"),
    ("views", "root host, dev tools overlay and renderer"),
    ("runtime", "creates the runtime, captures the launch intent, launches PHP (API 30+)"),
    ("modules", "native modules (`installModules`)"),
    ("window", "edge to edge, cutout mode, bar colours, view prewarm posted"),
    ("content", "content view and the splash hold"),
    ("callbacks", "viewport, back and dev tools callbacks"),
)

MOUNT = "PamNative.mount."

# Inside the first mount (board #1198): the renderer's commit sections.
MOUNT_STEPS = (
    ("mutations", "applies the batch's mutations (views created, attached, props)"),
    ("slicedMount", "mounts the subtrees deferred by the mutations"),
    ("lists", "binds the lists' rows"),
    ("layout", "lays the new views out"),
)


def main_thread_steps(flat: list[dict[str, float]]) -> list[str]:
    """Markdown rows of onCreate and the first mount, step by step (empty without the metrics)."""
    lines: list[str] = []
    for stage, prefix, steps in (("onCreate", CREATE, CREATE_STEPS), ("mount", MOUNT, MOUNT_STEPS)):
        with_steps = [it for it in flat if f"{prefix}{steps[0][0]}Ms" in it]
        if not with_steps:
            continue
        whole = [it[f"{PREFIX}{stage}Ms"] for it in with_steps if f"{PREFIX}{stage}Ms" in it]
        total = median(whole) if whole else 0.0
        lines += [
            "",
            f"Inside `{stage}` ({fmt(total)} ms in median), step by step on the main thread (median per iteration;"
            " the range is the lowest and highest iteration):",
            "",
            "| Step | What | Median | Range | Of the stage |",
            "| --- | --- | ---: | ---: | ---: |",
        ]
        for step, what in steps:
            values = [it.get(f"{prefix}{step}Ms", 0.0) for it in with_steps]
            value = median(values)
            share = f"{100 * value / total:.0f}%" if total else "—"
            lines.append(f"| `{step}` | {what} | {fmt(value)} | {fmt(min(values))}–{fmt(max(values))} | {share} |")
    return lines


RENDER = "PamNative.render."


def render_thread(flat: list[dict[str, float]], native_flat: list[dict[str, float]]) -> list[str]:
    """Markdown rows of the render thread's way to the first frame, both apps (empty without the metrics)."""
    mine = [it for it in flat if f"{RENDER}drawAtMs" in it]
    theirs = [it for it in native_flat if f"{RENDER}drawAtMs" in it]
    if not mine:
        return []

    def rows(iterations: list[dict[str, float]]) -> list[float]:
        surface_end = [it[f"{RENDER}setSurfaceAtMs"] + it[f"{RENDER}setSurfaceMs"] for it in iterations]
        return [
            median([it[f"{RENDER}setSurfaceAtMs"] for it in iterations]),
            median([it[f"{RENDER}setSurfaceMs"] for it in iterations]),
            median([it[f"{RENDER}drawAtMs"] - end for it, end in zip(iterations, surface_end)]),
            median([it[f"{RENDER}drawMs"] for it in iterations]),
        ]

    what = (
        ("setSurface", "starts (from the intent): the window's EGL surface and context"),
        ("setSurface", "takes"),
        ("recording", "`setSurface` end until the first `DrawFrames`: the main thread records the frame"),
        ("DrawFrames", "takes: the first frame drawn (shader compilation included)"),
    )
    lines = [
        "",
        "The render thread's way to the first frame (median per iteration):",
        "",
    ]
    if theirs:
        lines += ["| Part | What | PAM Native | Native | Difference |", "| --- | --- | ---: | ---: | ---: |"]
        for (name, text), value, other in zip(what, rows(mine), rows(theirs)):
            lines.append(f"| `{name}` | {text} | {fmt(value)} | {fmt(other)} | {fmt(value - other)} |")
    else:
        lines += ["| Part | What | PAM Native |", "| --- | --- | ---: |"]
        for (name, text), value in zip(what, rows(mine)):
            lines.append(f"| `{name}` | {text} | {fmt(value)} |")
    return lines


BIND = "PamNative.bind."

# Inside bindApplication (board #1096): (metric, what). PamStartupStagesMetric
# reports them for both apps: the main thread's time by scheduler state, and
# the platform's sections in the bind.
BIND_ROWS = (
    ("running", "main thread running"),
    ("runnable", "waiting for a CPU"),
    ("diskWait", "uninterruptible sleep (`D`): disk reads, page faults on the APK and its oat files"),
    ("sleeping", "sleeping (`S`): locks, binder, futex"),
    ("other", "other scheduler states"),
    ("openDex", "`OpenDexFilesFromOat`: opens the dex files from their oat files"),
    ("openDexRunning", "↳ running"),
    ("openDexRunnable", "↳ waiting for a CPU"),
    ("openDexDiskWait", "↳ uninterruptible sleep (`D`)"),
    ("getBestInfo", "↳ `GetBestInfo`: oat file status check"),
    ("startup", "`Startup`: Jetpack App Startup initializers"),
    ("makeApplication", "`makeApplication`: the Application class"),
    ("graphics", "`setupGraphicsSupport`"),
    ("resources", "`ResourcesManager#getResources`"),
)


def bind_breakdown(flat: list[dict[str, float]], native_flat: list[dict[str, float]]) -> list[str]:
    """Markdown rows of where bindApplication's time goes, PAM Native and native side by side (empty without them)."""
    mine = [iteration for iteration in flat if f"{BIND}runningMs" in iteration]
    theirs = [iteration for iteration in native_flat if f"{BIND}runningMs" in iteration]
    if not mine:
        return []
    binds = [it[f"{PREFIX}bindApplicationMs"] for it in mine if f"{PREFIX}bindApplicationMs" in it]
    lines = [
        "",
        f"Inside `bindApplication` ({fmt(median(binds)) if binds else '—'} ms in median), median per iteration: the main"
        " thread by scheduler state (adds up to the bind), then the platform's sections in it.",
        "",
    ]
    if theirs:
        lines += ["| Part | What | PAM Native | Native | Difference |", "| --- | --- | ---: | ---: | ---: |"]
    else:
        lines += ["| Part | What | PAM Native |", "| --- | --- | ---: |"]
    for name, what in BIND_ROWS:
        value = median([it.get(f"{BIND}{name}Ms", 0.0) for it in mine])
        row = f"| `{name}` | {what} | {fmt(value)} |"
        if theirs:
            other = median([it.get(f"{BIND}{name}Ms", 0.0) for it in theirs])
            row += f" {fmt(other)} | {fmt(value - other)} |"
        lines.append(row)
    return lines


def bundle_steps(flat: list[dict[str, float]]) -> list[str]:
    """Markdown rows of the bundle install, step by step (empty without bundle metrics)."""
    with_steps = [iteration for iteration in flat if f"{BUNDLE}manifestWallMs" in iteration]
    if not with_steps:
        return []
    installs = [it[f"{PREFIX}bundleInstallMs"] for it in with_steps if f"{PREFIX}bundleInstallMs" in it]
    install = median(installs) if installs else 0.0
    lines = [
        "",
        f"Inside `bundleInstall` ({fmt(install)} ms in median), step by step: the span is the step's first",
        "start to its last end on the install's timeline; the sum adds up every occurrence on every thread",
        "(chunk steps run on several workers at once, so it can pass the span).",
        "",
        "| Step | Thread | What | Span | Of the install | Sum | Count |",
        "| --- | --- | --- | ---: | ---: | ---: | ---: |",
    ]
    for step, thread, what in BUNDLE_STEPS:
        wall = median([it.get(f"{BUNDLE}{step}WallMs", 0.0) for it in with_steps])
        total = median([it.get(f"{BUNDLE}{step}SumMs", 0.0) for it in with_steps])
        count = median([it.get(f"{BUNDLE}{step}Count", 0.0) for it in with_steps])
        share = f"{100 * wall / install:.0f}%" if install else "—"
        lines.append(f"| `{step}` | {thread} | {what} | {fmt(wall)} | {share} | {fmt(total)} | {count:.0f} |")
    return lines


INSTALL = "PamNative.install."

# Inside bundleInstall (board #1107): (role, thread, what). The roles are told
# apart by the sections their threads run.
INSTALL_ROLES = (
    ("installer", "asset-install", "reads the pack, parses the index, renames the release"),
    ("workers", "workers", "inflate, verify and write the chunks"),
    ("plain", "plain", "copies the plain APK assets"),
    ("startup", "startup", "`System.loadLibrary` of the engine, then waits for the install"),
    ("launch", "launch", "waits for `pam-startup`"),
    ("main", "main", "`PamActivity.onCreate`, then the platform"),
)
INSTALL_STATES = ("running", "runnable", "diskWait", "sleeping")


# Groups of the other processes' CPU time in the install window (metric suffix, label).
INSTALL_CPU_GROUPS = (
    ("systemServer", "`system_server`"),
    ("graphics", "graphics (SurfaceFlinger, composer, allocator)"),
    ("tracing", "tracing (perfetto)"),
    ("compiler", "ART compilation (dex2oat, artd, installd)"),
    ("harness", "harness (benchmark, adbd, shell, logcat)"),
    ("kernel", "kernel threads"),
    ("other", "other"),
)


def install_breakdown(flat: list[dict[str, float]]) -> list[str]:
    """Markdown rows of the install's threads by scheduler state and the CPU load (empty without them)."""
    with_states = [iteration for iteration in flat if f"{INSTALL}windowMs" in iteration]
    if not with_states:
        return []

    def value(name: str) -> float:
        return median([it.get(f"{INSTALL}{name}", 0.0) for it in with_states])

    window, cpus = value("windowMs"), value("cpus")
    capacity = window * cpus
    busy, app = value("cpuBusyMs"), value("cpuAppMs")
    lines = [
        "",
        f"Inside `bundleInstall` ({fmt(window)} ms in median), every install thread by scheduler state,"
        " summed per role (median per iteration):",
        "",
        "| Role | Thread | What | Threads | Running | Waiting for a CPU | Disk (`D`) | Sleeping |",
        "| --- | --- | --- | ---: | ---: | ---: | ---: | ---: |",
    ]
    for role, thread, what in INSTALL_ROLES:
        states = " | ".join(fmt(value(f"{role}{state[0].upper()}{state[1:]}Ms")) for state in INSTALL_STATES)
        lines.append(f"| `{role}` | {thread} | {what} | {value(f'{role}Threads'):.0f} | {states} |")
    if capacity:
        lines += [
            "",
            f"CPU in the window: {fmt(busy)} of {fmt(capacity)} ms busy on {cpus:.0f} CPUs"
            f" ({100 * busy / capacity:.0f}%), {fmt(app)} ms of it in the app ({100 * app / capacity:.0f}%),"
            f" {fmt(busy - app)} ms in other processes.",
        ]
        groups = [(label, value(f"cpu{name[0].upper()}{name[1:]}Ms")) for name, label in INSTALL_CPU_GROUPS]
        if any(f"{INSTALL}cpuOtherMs" in iteration for iteration in with_states):
            lines.append(
                "The other processes, by group (median per iteration): "
                + ", ".join(f"{label} {fmt(ms)}" for label, ms in groups) + "."
            )
    return lines


def arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--pam", required=True, type=Path, nargs="+", help="PAM report directories (runs)")
    parser.add_argument("--native", type=Path, nargs="*", default=[], help="platform-native report directories")
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--scenario", choices=sorted(SCENARIOS), default=SCENARIO)
    parser.add_argument(
        "--native-scenario",
        choices=sorted(SCENARIOS),
        help="scenario of the platform-native runs (default: --scenario; it has no OTA, so coldStartupInstalled"
        " stands in for coldStartupOtaActive)",
    )
    return parser.parse_args()


def cold_start(path: Path, scenario: str = SCENARIO) -> dict[str, list[float]]:
    """Metric name → per-iteration values of a cold-start scenario in one run directory."""
    files = sorted(path.rglob("*.json")) if path.is_dir() else [path]
    for file in files:
        payload = json.loads(file.read_text(encoding="utf-8"))
        if not isinstance(payload, dict):
            continue
        for entry in payload.get("benchmarks", []):
            if not isinstance(entry, dict) or str(entry.get("name", "")).split(".")[-1] != scenario:
                continue
            metrics = entry.get("metrics", {})
            return {
                str(name): [float(value) for value in raw.get("runs", []) if isinstance(value, (int, float))]
                for name, raw in metrics.items()
                if isinstance(raw, dict)
            }
    raise ValueError(f"No {scenario} results in {path}")


def iterations(metrics: dict[str, list[float]]) -> list[dict[str, float]]:
    """One {metric: value} per iteration (metrics without a value that iteration are left out)."""
    count = max((len(values) for values in metrics.values()), default=0)
    return [
        {name: values[index] for name, values in metrics.items() if index < len(values)}
        for index in range(count)
    ]


def boundary(iteration: dict[str, float], name: str) -> float:
    stage, edge = name.split("@")
    if stage == LAUNCH:
        return iteration[f"{PREFIX}{LAUNCH}Ms"]
    started = iteration.get(f"{PREFIX}{stage}AtMs")
    duration = iteration.get(f"{PREFIX}{stage}Ms")
    if started is None or duration is None:
        raise ValueError(f"Stage {stage} missing in an iteration")
    return started if edge == "start" else started + duration


def segments(iteration: dict[str, float], path: tuple[tuple[Any, ...], ...] = PATH) -> dict[str, float]:
    """Segment → milliseconds on the path to the first full frame, for one iteration."""
    if f"{PREFIX}{LAUNCH}Ms" not in iteration:
        raise ValueError(f"{PREFIX}{LAUNCH}Ms missing in an iteration")
    result = {}
    reached = 0.0
    for name, end, *_ in path:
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


class RatioInterval(NamedTuple):
    estimate: float
    low: float
    high: float
    paired: bool


def ratio_interval(
    pam: list[list[float]],
    native: list[list[float]],
    confidence: float = CONFIDENCE,
    resamples: int = RESAMPLES,
    seed: int = 0,
) -> RatioInterval | None:
    """PAM ÷ native launch ratio with a percentile bootstrap interval.

    With as many PAM runs as native runs, run ``i`` of each side came from the
    same CI job: the ratio is the geometric mean of the per-run ratios of
    medians, so a slow runner does not widen it. Otherwise it is the median of
    every PAM iteration over the median of every native one. Every resample
    draws, with replacement, as many iterations as each run has from that run
    only. None with fewer than ``MIN_ITERATIONS`` iterations in a run.
    """
    if not pam or not native or min(map(len, pam + native)) < MIN_ITERATIONS:
        return None
    paired = len(pam) == len(native)

    def ratio(pam_runs: list[list[float]], native_runs: list[list[float]]) -> float:
        if paired:
            logs = [math.log(median(p) / median(n)) for p, n in zip(pam_runs, native_runs)]
            return math.exp(sum(logs) / len(logs))
        return median([v for run in pam_runs for v in run]) / median([v for run in native_runs for v in run])

    draw = random.Random(seed)

    def resample(runs: list[list[float]]) -> list[list[float]]:
        return [draw.choices(run, k=len(run)) for run in runs]

    ratios = sorted(ratio(resample(pam), resample(native)) for _ in range(resamples))
    tail = (1.0 - confidence) / 2.0
    return RatioInterval(
        ratio(pam, native),
        ratios[int(tail * resamples)],
        ratios[math.ceil((1.0 - tail) * resamples) - 1],
        paired,
    )


def goal_verdict(interval: RatioInterval, goal: float = STARTUP_GOAL) -> str:
    """Whether the interval of the ratio settles the cold-start goal."""
    low, high = interval.low, interval.high
    if high <= goal:
        return f"meets the ≤ {goal:.2f}× cold-start goal of board #702"
    if low > goal:
        return f"misses the ≤ {goal:.2f}× cold-start goal of board #702"
    return (
        f"does not settle the ≤ {goal:.2f}× cold-start goal of board #702 (the interval contains it):"
        " pool more runs of the same code, `--pam <run> <run> … --native <run> <run> …`"
    )


def time_to_initial_display(
    runs: list[list[dict[str, float]]],
    native_runs: list[list[dict[str, float]]],
    native_scenario: str | None = None,
) -> list[str]:
    """The absolute time to initial display, against the AEP criterion and the platform-native app.

    Empty when the PAM runs carry no ``timeToInitialDisplayMs``.
    """
    per_run = [[it[TTID] for it in run if TTID in it] for run in runs]
    values = [value for run in per_run for value in run]
    if not values:
        return []
    value = median(values)
    run_medians = [median(run) for run in per_run if run]
    spread = f", runs {fmt(min(run_medians))}–{fmt(max(run_medians))}" if len(run_medians) > 1 else ""
    verdict = "below" if value < AEP_TTID_MS else "above"
    line = (
        f"- `{TTID}` (first frame of the activity) {fmt(value)} ms in median ({len(values)} iterations{spread}):"
        f" {verdict} the {AEP_TTID_MS:.0f} ms of the Play AEP alternative-toolkit criterion"
        f" ({value / AEP_TTID_MS:.2f}×)"
    )
    theirs = [it[TTID] for run in native_runs for it in run if TTID in it]
    if theirs:
        against = f" of `{native_scenario}`" if native_scenario else ""
        line += f"; platform-native app {fmt(median(theirs))} ms{against} ({value / median(theirs):.2f}×)"
    return [line + "."]


def report(pam: list[Path], native: list[Path], scenario: str = SCENARIO, native_scenario: str | None = None) -> str:
    runs = [iterations(cold_start(path, scenario)) for path in pam]
    if not all(runs):
        raise ValueError(f"A PAM run has no {scenario} iterations")
    per_run = [[segments(iteration) for iteration in run] for run in runs]
    pooled = [segment for run in per_run for segment in run]
    flat = [iteration for run in runs for iteration in run]
    launch = median([iteration[f"{PREFIX}{LAUNCH}Ms"] for iteration in flat])
    ttfd = median([iteration[TTFD] for iteration in flat if TTFD in iteration])
    native_scenario = native_scenario or scenario
    native_runs = [iterations(cold_start(path, native_scenario)) for path in native]
    native_flat = [iteration for run in native_runs for iteration in run]
    native_launches = [it[f"{PREFIX}{LAUNCH}Ms"] for it in native_flat if f"{PREFIX}{LAUNCH}Ms" in it]
    gap = launch - median(native_launches) if native_launches else None

    lines = [
        "# PAM Native cold start: the path to the first full frame",
        "",
        f"`{scenario}`, {SCENARIOS[scenario]}: {len(pooled)} iterations in {len(runs)} runs (milliseconds; the range is the",
        "lowest and highest median of a run). The segments add up to the launch, from the intent to the",
        "first frame drawn.",
        "",
    ]
    header = "| Segment | Thread | What | Median | Range | Share |"
    rule = "| --- | --- | --- | ---: | ---: | ---: |"
    if gap is not None:
        header += " Of the gap |"
        rule += " ---: |"
    lines += [header, rule]
    by_kind = {"pam": 0.0, "platform": 0.0, "gap": 0.0}
    for name, _, thread, kind, what in PATH:
        values = [segment[name] for segment in pooled]
        value = median(values)
        run_medians = [median([segment[name] for segment in run]) for run in per_run]
        row = (
            f"| `{name}` | {thread} | {what} | {fmt(value)} | {fmt(min(run_medians))}–{fmt(max(run_medians))} "
            f"| {100 * value / launch:.0f}% |"
        )
        if gap is not None:
            row += f" {100 * value / gap:.0f}% |"
        lines.append(row)
        by_kind[kind] += sum(values)
    summed = [sum(segment.values()) for segment in pooled]
    row = f"| **launch** | — | intent to first frame drawn | {fmt(launch)} | | 100% |"
    if gap is not None:
        row += " |"
    lines.append(row)
    lines += [
        "",
        f"- Segments against the launch: {fmt(median(summed))} against {fmt(launch)} ms"
        f" ({median(summed) / launch:.2f}×); `{TTFD}` {fmt(ttfd)} ms.",
        f"- PAM Native sections {100 * by_kind['pam'] / sum(summed):.0f}%, platform phases"
        f" {100 * by_kind['platform'] / sum(summed):.0f}% (process start, bind, first draw), gaps between"
        f" sections {100 * by_kind['gap'] / sum(summed):.1f}% of the launch.",
    ]
    lines += time_to_initial_display(runs, native_runs, native_scenario if native_scenario != scenario else None)
    if gap is not None:
        native_segments = [segments(iteration, NATIVE_PATH) for iteration in native_flat]
        against = "" if native_scenario == scenario else f" of `{native_scenario}`"
        lines.append(
            f"- Platform-native app: {fmt(median(native_launches))} ms in median ({len(native_launches)} iterations{against});"
            f" PAM Native takes {fmt(gap)} ms more ({launch / median(native_launches):.2f}×)."
        )
        interval = ratio_interval(
            [[it[f"{PREFIX}{LAUNCH}Ms"] for it in run] for run in runs],
            [[it[f"{PREFIX}{LAUNCH}Ms"] for it in run if f"{PREFIX}{LAUNCH}Ms" in it] for run in native_runs],
        )
        if interval is not None:
            how = (
                "geometric mean of the per-run ratios, PAM run i against native run i"
                if interval.paired and len(runs) > 1
                else "medians of the pooled iterations" if len(runs) + len(native_runs) > 2 else "medians"
            )
            lines.append(
                f"- Launch ratio {interval.estimate:.2f}× ({how}), {100 * CONFIDENCE:.0f}% interval"
                f" {interval.low:.2f}–{interval.high:.2f}× (bootstrap of the iterations within each run,"
                f" {RESAMPLES:,} resamples): it {goal_verdict(interval)}."
            )
        lines += [
            "",
            "Platform stages in both apps (median):",
            "",
            "| Stage | What | PAM Native | Native | Difference |",
            "| --- | --- | ---: | ---: | ---: |",
        ]
        pam_platform = [segments(iteration, NATIVE_PATH) for iteration in flat]
        for name, _, what in NATIVE_PATH:
            mine = median([segment[name] for segment in pam_platform])
            theirs = median([segment[name] for segment in native_segments])
            lines.append(f"| `{name}` | {what} | {fmt(mine)} | {fmt(theirs)} | {fmt(mine - theirs)} |")
        for stage in ("ActivityThreadMain",):
            mine_values = [it[f"{PREFIX}{stage}Ms"] for it in flat if f"{PREFIX}{stage}Ms" in it]
            theirs_values = [it[f"{PREFIX}{stage}Ms"] for it in native_flat if f"{PREFIX}{stage}Ms" in it]
            if mine_values and theirs_values:
                mine, theirs = median(mine_values), median(theirs_values)
                lines.append(
                    f"| ↳ `{stage}` | in `process`: the new process before it binds | {fmt(mine)} | {fmt(theirs)}"
                    f" | {fmt(mine - theirs)} |"
                )
    lines += bind_breakdown(flat, native_flat)
    lines += render_thread(flat, native_flat)
    lines += main_thread_steps(flat)
    lines += ["", "Where else the time went (median duration; off the path or inside a segment above):", ""]
    lines += ["| Stage | Thread | What | Median | Started at |", "| --- | --- | --- | ---: | ---: |"]
    for stage, thread, what in DETAILS:
        durations = [it[f"{PREFIX}{stage}Ms"] for it in flat if f"{PREFIX}{stage}Ms" in it]
        starts = [it[f"{PREFIX}{stage}AtMs"] for it in flat if f"{PREFIX}{stage}AtMs" in it]
        if durations:
            lines.append(f"| `{stage}` | {thread} | {what} | {fmt(median(durations))} | {fmt(median(starts))} |")
    lines += bundle_steps(flat)
    lines += install_breakdown(flat)
    return "\n".join(lines) + "\n"


def main() -> int:
    options = arguments()
    options.output.write_text(report(options.pam, options.native, options.scenario, options.native_scenario), encoding="utf-8")
    print(options.output)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
