#!/usr/bin/env python3
"""Size gate for the empty application (board #702).

The APK of ``certification/app-store/empty`` (the ``pam init --template
native`` screen) is what every PAM Native app ships before it adds a screen
or a plugin. ``app-size.json`` holds two numbers for it:

* ``maximumBytes``, the ceiling: an APK above it fails, so a size regression
  fails the pull request that brings it. The ceiling only goes down: when an
  APK leaves more than ``ratchetSlackBytes`` under it, the gate asks for a
  lower one.
* ``targetBytes``, the goal of #702 (the plain Views build of the same
  screen plus 8 MiB). It is reported, not enforced, until the APK reaches it.

    python3 benchmarks/package/app_size.py android dist/empty-0.1.0-android-benchmark.apk \\
        --summary "$GITHUB_STEP_SUMMARY"
"""

from __future__ import annotations

import argparse
import json
import os
import stat
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import composition  # noqa: E402

MAX_DOCUMENT_BYTES = 65_536
MAX_APK_BYTES = 536_870_912
PLATFORMS = ("android",)
KEYS = {"maximumBytes", "targetBytes", "ratchetSlackBytes", "measures"}


def load_budget(path: Path, platform: str) -> dict:
    if path.is_symlink() or not path.is_file() or not 0 < path.stat().st_size <= MAX_DOCUMENT_BYTES:
        raise ValueError(f"{path} must be a regular file of at most {MAX_DOCUMENT_BYTES} bytes")
    document = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(document, dict) or document.get("schemaVersion") != 1:
        raise ValueError(f"{path} must use schemaVersion 1")
    entry = document.get(platform)
    if not isinstance(entry, dict) or set(entry) != KEYS:
        raise ValueError(f"{path} needs a {platform} entry with exactly {', '.join(sorted(KEYS))}")
    for key in ("maximumBytes", "targetBytes", "ratchetSlackBytes"):
        if type(entry[key]) is not int or not 0 < entry[key] <= MAX_APK_BYTES:
            raise ValueError(f"{platform}.{key} must be a positive byte count")
    if entry["targetBytes"] > entry["maximumBytes"]:
        raise ValueError(f"{platform}.targetBytes cannot be above maximumBytes")
    if not isinstance(entry["measures"], str) or entry["measures"].strip() == "":
        raise ValueError(f"{platform}.measures must say what is measured")
    return entry


def apk_size(path: Path) -> int:
    try:
        metadata = os.lstat(path)
    except OSError as error:
        raise ValueError(f"{path} must be a non-empty regular file") from error
    if not stat.S_ISREG(metadata.st_mode) or metadata.st_size <= 0:
        raise ValueError(f"{path} must be a non-empty regular file")
    if metadata.st_size > MAX_APK_BYTES:
        raise ValueError(f"{path} exceeds the {MAX_APK_BYTES}-byte inspection limit")
    return metadata.st_size


def evaluate(actual: int, budget: dict) -> dict:
    maximum = budget["maximumBytes"]
    target = budget["targetBytes"]
    headroom = maximum - actual
    return {
        "actualBytes": actual,
        "maximumBytes": maximum,
        "targetBytes": target,
        "passed": actual <= maximum,
        "overTargetBytes": max(0, actual - target),
        "lowerCeiling": actual <= maximum and headroom > budget["ratchetSlackBytes"],
        "suggestedMaximumBytes": actual + budget["ratchetSlackBytes"] // 2,
    }


def markdown(result: dict, report: dict, budget: dict) -> str:
    if not result["passed"]:
        verdict = f"**Over the ceiling by {result['actualBytes'] - result['maximumBytes']:,} bytes.**"
    elif result["overTargetBytes"] > 0:
        verdict = f"Within the ceiling; {result['overTargetBytes']:,} bytes over the #702 target."
    else:
        verdict = "Within the ceiling and the #702 target."
    lines = [
        f"## Empty app size: {budget['measures']}",
        "",
        verdict,
        "",
        "| | Bytes |",
        "| --- | ---: |",
        f"| APK | {result['actualBytes']:,} |",
        f"| Ceiling (`maximumBytes`) | {result['maximumBytes']:,} |",
        f"| #702 target (`targetBytes`) | {result['targetBytes']:,} |",
        "",
        composition.apk_markdown(report),
    ]
    if result["lowerCeiling"]:
        lines += [
            "",
            f"The APK is {result['maximumBytes'] - result['actualBytes']:,} bytes under the ceiling: "
            f"lower `maximumBytes` in `benchmarks/package/app-size.json` to {result['suggestedMaximumBytes']:,}.",
        ]
    return "\n".join(lines) + "\n"


def main(arguments: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("platform", choices=PLATFORMS)
    parser.add_argument("apk", type=Path)
    parser.add_argument("--budget", type=Path, default=Path(__file__).with_name("app-size.json"))
    parser.add_argument("--summary", type=Path, help="append the Markdown report here (GITHUB_STEP_SUMMARY)")
    parser.add_argument("--json", type=Path, help="write the result and the composition as JSON here")
    options = parser.parse_args(arguments)
    try:
        budget = load_budget(options.budget, options.platform)
        result = evaluate(apk_size(options.apk), budget)
        report = composition.apk_composition(options.apk)
    except (ValueError, OSError) as error:
        print(f"app-size: {error}", file=sys.stderr)
        return 2
    text = markdown(result, report, budget)
    print(text, end="")
    if options.summary is not None:
        with options.summary.open("a", encoding="utf-8") as handle:
            handle.write(text)
    if options.json is not None:
        options.json.write_text(json.dumps({"result": result, "composition": report}, indent=2) + "\n", encoding="utf-8")
    if not result["passed"]:
        print(
            f"::error title=Empty app size::{options.apk.name} is {result['actualBytes']:,} bytes, "
            f"over the {result['maximumBytes']:,}-byte ceiling in benchmarks/package/app-size.json",
            file=sys.stderr,
        )
        return 1
    if result["lowerCeiling"]:
        print(
            f"::notice title=Empty app size::{result['maximumBytes'] - result['actualBytes']:,} bytes under the ceiling; "
            f"lower maximumBytes in benchmarks/package/app-size.json to {result['suggestedMaximumBytes']:,}",
            file=sys.stderr,
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
