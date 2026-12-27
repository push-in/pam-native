"""PAM ÷ native ratio of runs with a percentile bootstrap interval.

Shared by ``startup.py`` (cold-start launches) and ``frames.py`` (frame
percentiles). Only the standard library: the interval must come out the same
on any runner, so the resampling uses a fixed seed.
"""

from __future__ import annotations

import math
import random
from collections.abc import Callable, Sequence
from typing import Any, NamedTuple

# The ratio interval: a percentile bootstrap with a fixed seed, so the same
# reports always give the same interval.
CONFIDENCE = 0.95
RESAMPLES = 2000
MIN_ITERATIONS = 3


def median(values: Sequence[float]) -> float:
    ordered = sorted(values)
    middle = len(ordered) // 2
    return ordered[middle] if len(ordered) % 2 else (ordered[middle - 1] + ordered[middle]) / 2


class RatioInterval(NamedTuple):
    estimate: float
    low: float
    high: float
    paired: bool


class _Undefined(Exception):
    """A statistic that is not positive: the ratio has no meaning."""


def ratio_interval(
    pam: Sequence[Sequence[Any]],
    native: Sequence[Sequence[Any]],
    confidence: float = CONFIDENCE,
    resamples: int = RESAMPLES,
    seed: int = 0,
    statistic: Callable[[Sequence[Any]], float] = median,
) -> RatioInterval | None:
    """PAM ÷ native ratio of ``statistic`` with a percentile bootstrap interval.

    Each run is a list of iterations; ``statistic`` turns the iterations of a
    run (or of several runs pooled) into one positive number, the median of
    the launch times by default. With as many PAM runs as native runs, run
    ``i`` of each side came from the same CI job: the ratio is the geometric
    mean of the per-run ratios, so a slow runner does not widen it. Otherwise
    it is the statistic of every PAM iteration over that of every native one.
    Every resample draws, with replacement, as many iterations as each run
    has from that run only. None with fewer than ``MIN_ITERATIONS``
    iterations in a run, or when a statistic is not positive.
    """
    if not pam or not native or min(map(len, [*pam, *native])) < MIN_ITERATIONS:
        return None
    paired = len(pam) == len(native)

    def positive(iterations: Sequence[Any]) -> float:
        value = statistic(iterations)
        if not value > 0.0:
            raise _Undefined
        return value

    def ratio(pam_runs: Sequence[Sequence[Any]], native_runs: Sequence[Sequence[Any]]) -> float:
        if paired:
            logs = [math.log(positive(p) / positive(n)) for p, n in zip(pam_runs, native_runs)]
            return math.exp(sum(logs) / len(logs))
        return positive([v for run in pam_runs for v in run]) / positive([v for run in native_runs for v in run])

    draw = random.Random(seed)

    def resample(runs: Sequence[Sequence[Any]]) -> list[list[Any]]:
        return [draw.choices(run, k=len(run)) for run in runs]

    try:
        estimate = ratio(pam, native)
        ratios = sorted(ratio(resample(pam), resample(native)) for _ in range(resamples))
    except _Undefined:
        return None
    tail = (1.0 - confidence) / 2.0
    return RatioInterval(
        estimate,
        ratios[int(tail * resamples)],
        ratios[math.ceil((1.0 - tail) * resamples) - 1],
        paired,
    )
