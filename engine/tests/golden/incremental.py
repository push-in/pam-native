#!/usr/bin/env python3
"""Incremental layout parity: the golden corpus against a full-layout oracle.

usage:
  incremental.py ORACLE_DRIVER DRIVER [--profile desktop] [--jobs N]

ORACLE_DRIVER is the golden driver built with -DPAM_LAYOUT_FULL_ORACLE=1, where
every incremental layout (property patches, structural patches) is a full one.
For each script of the golden corpus (golden.py), the two outputs must be the
same once the text measurer trace is left out: an incremental layout keeps the
measurements of the nodes it did not touch, so it asks the measurer less, but
every batch it emits must be the one a full layout emits.

incremental-known.txt lists the scripts that already differed when this check
was added (they differed before structural patches went incremental on
mobile, too). A script that differs and is not in the list fails the check; a
listed script that no longer differs is reported so it can leave the list.

Run from the engine/ directory (scripts use relative font paths).
"""
import sys
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

import golden

HERE = Path(__file__).resolve().parent
KNOWN = {
    "native": HERE / "incremental-known.txt",
    "desktop": HERE / "desktop" / "incremental-known.txt",
}


def without_measurer_trace(output):
    return b"\n".join(
        line for line in output.split(b"\n")
        if not line.startswith(b"  measure ") and not line.startswith(b"measure_calls ")
    )


def main():
    args = sys.argv[1:]
    profile, jobs = "native", 4
    if "--profile" in args:
        index = args.index("--profile")
        profile = args[index + 1]
        del args[index:index + 2]
    if "--jobs" in args:
        index = args.index("--jobs")
        jobs = int(args[index + 1])
        del args[index:index + 2]
    if len(args) != 2 or profile not in golden.PROFILES:
        print(__doc__, file=sys.stderr)
        return 64
    oracle, driver = args
    known_path = KNOWN[profile]
    known = set()
    if known_path.exists():
        known = {line.strip() for line in known_path.read_text().splitlines()
                 if line.strip() and not line.startswith("#")}

    def differs(item):
        name, script = item
        full = without_measurer_trace(golden.run(oracle, script))
        incremental = without_measurer_trace(golden.run(driver, script))
        return name, full != incremental

    corpus = list(golden.scripts(profile))
    with ThreadPoolExecutor(max_workers=jobs) as pool:
        results = list(pool.map(differs, corpus))
    different = {name for name, diff in results if diff}
    new = sorted(different - known)
    fixed = sorted(known - different)
    for name in new:
        print(f"DIFFERS FROM FULL LAYOUT {name}")
    for name in fixed:
        print(f"now equal to the full layout (remove from {known_path.name}): {name}")
    print(f"incremental ({profile}): {len(corpus) - len(different)}/{len(corpus)} scripts equal to the full layout, "
          f"{len(different & known)} known differences")
    return 1 if new else 0


if __name__ == "__main__":
    sys.exit(main())
