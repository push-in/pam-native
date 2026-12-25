#!/usr/bin/env python3
"""Decide which platform areas a pull request or a push to main can break.

macOS runners are shared by the whole organisation. A pull request that only
changes Kotlin, docs or benchmarks cannot break the Swift package or what an
iOS app ships, so ci.yml skips its macOS work on such pull requests (board
#321). A change of docs only runs no emulator and no macOS job at all, on a
pull request or on a push to main (ADR 0042, board #994). Releases through
workflow_call, workflow_dispatch and the daily schedule run every area.

The decision fails open: when the changed files cannot be listed, the push
was forced or main's previous commit is unknown, every area runs.
"""
from __future__ import annotations

import argparse
import os
import subprocess
import sys
from pathlib import Path

AREAS = ("ios", "ios-app", "android")

# Files that cannot change what a CI job builds or tests, wherever they are.
# No test of the iOS package or of the Android renderer reads a Markdown file.
NEUTRAL_PREFIXES = ("docs/", "benchmarks/")
# ci/quarantine.txt only removes tests from the gate: a pull request that
# quarantines a test runs no platform job (ADR 0042).
NEUTRAL_FILES = frozenset({"ci/quarantine.txt", "scripts/ci-native-baseline-benchmark.sh"})
NEUTRAL_SUFFIXES = (".md",)

# What each area's jobs read. ci.yml, this script, the retry and quarantine
# scripts and the accessibility aggregation change every area; so do the C
# engine and its header.
#  - ios: the Swift package contracts. They build ios/ and open two fixture
#    trees, engine/tests/fixtures (fonts) and packages/native/tests/Fixtures
#    (crypto vectors). They never run the PHP SDK or the CLI.
#  - ios-app: the App Store audit of an empty app's IPA (board #734). The
#    CLI generates the host from ios-host/ and the SDK in ios/, builds the
#    engine and bundles the PHP SDK; ios:prepare picks the PHP runtime from
#    runtime/catalog.json; the audit scripts and the empty app count too.
#    The SDK's own tests do not reach the IPA. The native tree encoder lives
#    under android/ but AppleHost stages it next to the iOS bridge, which
#    compiles it into the app.
#  - android: the Android half of the accessibility evidence on Linux: the
#    renderer, the PHP SDK and CLI the instrumented jobs run, the runtime
#    catalog they install and the scripts they call.
SHARED_PREFIXES = ("engine/", "native/")
SHARED_FILES = frozenset({
    ".github/workflows/ci.yml",
    "scripts/accessibility-evidence.py",
    "scripts/ci-changed-areas.py",
    "scripts/ci-flaky-retry.py",
    "scripts/ci-quarantine.py",
    "scripts/cleanup-build-artifacts.sh",
})
AREA_PREFIXES = {
    "ios": ("ios/", "packages/native/tests/Fixtures/"),
    "ios-app": (
        "ios/",
        "ios-host/",
        "packages/native/",
        "certification/app-store/",
        "runtime/",
        "scripts/app-store-audit.",
    ),
    "android": ("android/", "packages/native/", "runtime/", "scripts/android-", "scripts/ci-"),
}
AREA_EXCLUDED_PREFIXES = {
    "ios": (),
    "ios-app": ("packages/native/tests/",),
    "android": (),
}
AREA_FILES = {
    "ios": frozenset(),
    "ios-app": frozenset({
        "scripts/build-ios-engine.sh",
        "android/app/src/main/cpp/pam_tree_encoder.cpp",
        "android/app/src/main/cpp/pam_tree_encoder.h",
    }),
    "android": frozenset({"scripts/prepare-android-runtime.sh"}),
}


def neutral(path: str) -> bool:
    return (
        path.startswith(NEUTRAL_PREFIXES)
        or path in NEUTRAL_FILES
        or path.endswith(NEUTRAL_SUFFIXES)
    )


def touches(area: str, path: str) -> bool:
    if neutral(path):
        return False
    if path in SHARED_FILES or path.startswith(SHARED_PREFIXES):
        return True
    if path.startswith(AREA_EXCLUDED_PREFIXES[area]):
        return False
    return path in AREA_FILES[area] or path.startswith(AREA_PREFIXES[area])


def classify(paths: list[str]) -> dict[str, bool]:
    return {area: any(touches(area, path) for path in paths) for area in AREAS}


def git(*args: str) -> str:
    return subprocess.run(
        ["git", *args], check=True, capture_output=True, text=True
    ).stdout


def changed_files(base: str, head: str) -> list[str]:
    # Only what the pull request itself changes: a merge of main into the
    # branch brings files main already tested. --no-renames lists both sides
    # of a move, so moving a file out of ios/ still counts as an iOS change.
    merge_base = git("merge-base", base, head).strip()
    output = git("diff", "--name-only", "--no-renames", "-z", merge_base, head)
    return [path for path in output.split("\0") if path]


def pushed_files(before: str, head: str) -> list[str] | None:
    """Files a push to main changed, or None when every area must run.

    A new branch has no previous commit (all zeros). After a forced push the
    previous commit is not an ancestor of the new one, so before..head would
    not be what main gained.
    """
    if not before.strip("0"):
        print("push without a previous commit: running every area", file=sys.stderr)
        return None
    ancestor = subprocess.run(
        ["git", "merge-base", "--is-ancestor", before, head], capture_output=True, text=True
    )
    if ancestor.returncode == 1:
        print(f"::warning::{before} is not an ancestor of {head} (forced push), running every area")
        return None
    if ancestor.returncode != 0:
        raise subprocess.CalledProcessError(ancestor.returncode, ancestor.args, stderr=ancestor.stderr)
    output = git("diff", "--name-only", "--no-renames", "-z", before, head)
    return [path for path in output.split("\0") if path]


def write_outputs(areas: dict[str, bool], destination: str | None) -> None:
    lines = "".join(f"{area}={'true' if value else 'false'}\n" for area, value in areas.items())
    if destination:
        with open(destination, "a", encoding="utf-8") as handle:
            handle.write(lines)
    sys.stdout.write(lines)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    source = parser.add_mutually_exclusive_group(required=True)
    source.add_argument("--all", action="store_true", help="run every area (not a pull request)")
    source.add_argument("--range", nargs=2, metavar=("BASE", "HEAD"), help="pull request base and head commits")
    source.add_argument("--push", nargs=2, metavar=("BEFORE", "AFTER"), help="main's commit before and after a push")
    source.add_argument("--files-from", type=Path, help="newline-separated changed paths")
    parser.add_argument("--github-output", default=os.environ.get("GITHUB_OUTPUT"))
    options = parser.parse_args()

    if options.all:
        write_outputs({area: True for area in AREAS}, options.github_output)
        return 0
    try:
        if options.range:
            paths = changed_files(*options.range)
        elif options.push:
            pushed = pushed_files(*options.push)
            if pushed is None:
                write_outputs({area: True for area in AREAS}, options.github_output)
                return 0
            paths = pushed
        else:
            paths = [line for line in options.files_from.read_text(encoding="utf-8").splitlines() if line]
    except (OSError, subprocess.CalledProcessError) as error:
        detail = getattr(error, "stderr", "") or str(error)
        print(f"::warning::cannot list the changed files, running every area: {detail.strip()}")
        write_outputs({area: True for area in AREAS}, options.github_output)
        return 0
    if not paths:
        # An empty diff (a branch identical to its base) proves nothing.
        write_outputs({area: True for area in AREAS}, options.github_output)
        return 0

    areas = classify(paths)
    for area in AREAS:
        hits = [path for path in paths if touches(area, path)]
        reason = ", ".join(hits[:5]) + (f" and {len(hits) - 5} more" if len(hits) > 5 else "")
        print(f"{area}: {'runs, ' + reason if hits else 'skipped, no file of this area changed'}", file=sys.stderr)
    write_outputs(areas, options.github_output)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
