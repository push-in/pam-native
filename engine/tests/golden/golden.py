#!/usr/bin/env python3
"""Golden parity check for the engine ABI.

usage:
  golden.py record DRIVER            write goldens.tsv from DRIVER's output
  golden.py verify DRIVER [--reference REF_DRIVER] [--only NAME]

Scripts: tests/golden/captured/*.script (trees and engine call sequences
captured from the reference engine's own unit tests) and the seeded random
scripts of gen_random.py (seeds 1..RANDOM_SEEDS). goldens.tsv stores the
SHA-256 of each script's driver output, recorded from the reference engine.
With --reference, a mismatch prints the first differing output line.
Run from the engine/ directory (scripts use relative font paths).
"""
import hashlib
import subprocess
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ENGINE = HERE.parents[1]
RANDOM_SEEDS = 1500
GOLDENS = HERE / "goldens.tsv"


def scripts():
    for path in sorted((HERE / "captured").glob("*.script")):
        yield path.stem, path.read_bytes()
    for seed in range(1, RANDOM_SEEDS + 1):
        script = subprocess.run([sys.executable, str(HERE / "gen_random.py"), str(seed)], check=True,
                                capture_output=True).stdout
        yield f"random-{seed}", script


def run(driver, script):
    result = subprocess.run([driver], input=script, capture_output=True, cwd=ENGINE, timeout=120)
    if result.returncode != 0:
        return b"driver exit %d\n" % result.returncode + result.stdout + result.stderr
    return result.stdout


def main():
    if len(sys.argv) < 3 or sys.argv[1] not in ("record", "verify"):
        print(__doc__)
        return 2
    mode, driver = sys.argv[1], sys.argv[2]
    reference = None
    only = None
    args = sys.argv[3:]
    while args:
        if args[0] == "--reference":
            reference = args[1]
            args = args[2:]
        elif args[0] == "--only":
            only = args[1]
            args = args[2:]
        else:
            print(f"unknown argument {args[0]}")
            return 2
    if mode == "record":
        with GOLDENS.open("w") as out:
            for name, script in scripts():
                out.write(f"{name}\t{hashlib.sha256(run(driver, script)).hexdigest()}\n")
        print(f"recorded {GOLDENS}")
        return 0
    expected = dict(line.split("\t") for line in GOLDENS.read_text().splitlines())
    total = failed = 0
    for name, script in scripts():
        if only and name != only:
            continue
        total += 1
        output = run(driver, script)
        if hashlib.sha256(output).hexdigest() == expected.get(name):
            continue
        failed += 1
        if failed <= 10:
            print(f"MISMATCH {name}")
            if reference:
                want = run(reference, script).splitlines()
                got = output.splitlines()
                for index in range(max(len(want), len(got))):
                    a = want[index] if index < len(want) else b"<missing>"
                    b = got[index] if index < len(got) else b"<missing>"
                    if a != b:
                        print(f"  line {index + 1}\n  expected: {a[:400].decode(errors='replace')}"
                              f"\n  actual:   {b[:400].decode(errors='replace')}")
                        break
    print(f"golden: {total - failed}/{total} scripts match")
    return 0 if failed == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
