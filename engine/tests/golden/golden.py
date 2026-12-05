#!/usr/bin/env python3
"""Golden parity check for the engine ABI.

usage:
  golden.py record DRIVER [--profile desktop] [--jobs N]
  golden.py verify DRIVER [--profile desktop] [--reference REF_DRIVER] [--only NAME] [--jobs N]

Scripts: tests/golden/captured/*.script (trees and engine call sequences
captured from the reference engine's own unit tests) and the seeded random
scripts of gen_random.py (seeds 1..RANDOM_SEEDS). goldens.tsv stores the
SHA-256 of each script's driver output, recorded from the reference engine.
With --reference, a mismatch prints the first differing output line.
Run from the engine/ directory (scripts use relative font paths).

--profile desktop uses tests/golden/desktop/ (captured/*.script: the desktop
engine's unit tests and the pam-desktop example frames; gen_random.py with
the desktop table; goldens.tsv recorded from the Rust pam-desktop-engine) and
a driver built with -DPAM_ENGINE_DESKTOP=1.
"""
import hashlib
import subprocess
from concurrent.futures import ThreadPoolExecutor
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ENGINE = HERE.parents[1]
RANDOM_SEEDS = 1500
GOLDENS = HERE / "goldens.tsv"


PROFILES = {
    "native": (HERE, RANDOM_SEEDS),
    "desktop": (HERE / "desktop", 1500),
}


def scripts(profile="native"):
    directory, seeds = PROFILES[profile]
    for path in sorted((directory / "captured").glob("*.script")):
        yield path.stem, path.read_bytes()
    for seed in range(1, seeds + 1):
        script = subprocess.run([sys.executable, str(directory / "gen_random.py"), str(seed)], check=True,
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
    profile = "native"
    jobs = 1
    args = sys.argv[3:]
    while args:
        if args[0] == "--profile" and len(args) > 1 and args[1] in PROFILES:
            profile = args[1]
            args = args[2:]
        elif args[0] == "--jobs":
            jobs = max(1, int(args[1]))
            args = args[2:]
        elif args[0] == "--reference":
            reference = args[1]
            args = args[2:]
        elif args[0] == "--only":
            only = args[1]
            args = args[2:]
        else:
            print(f"unknown argument {args[0]}")
            return 2
    goldens = PROFILES[profile][0] / "goldens.tsv"
    selected = [(name, script) for name, script in scripts(profile) if not only or name == only]
    with ThreadPoolExecutor(jobs) as pool:
        digests = pool.map(lambda item: hashlib.sha256(run(driver, item[1])).hexdigest(), selected)
        results = [(name, script, digest) for (name, script), digest in zip(selected, digests)]
    if mode == "record":
        with goldens.open("w") as out:
            for name, _script, digest in results:
                out.write(f"{name}\t{digest}\n")
        print(f"recorded {goldens}")
        return 0
    expected = dict(line.split("\t") for line in goldens.read_text().splitlines())
    total = failed = 0
    for name, script, digest in results:
        total += 1
        if digest == expected.get(name):
            continue
        failed += 1
        print(f"MISMATCH {name}")
        if failed <= 10:
            if reference:
                want = run(reference, script).splitlines()
                got = run(driver, script).splitlines()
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
