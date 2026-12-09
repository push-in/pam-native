#!/usr/bin/env python3
"""The files a PAM Native release attaches, and nothing else.

The publish job of release.yml downloads every ``pam-native-*`` artifact into
``dist/`` (``merge-multiple``) and attaches ``dist/*``: a test report that an
artifact carries at its top level would become a release asset, outside the
checksums, the attestations and the SBOM. This check runs right before the
upload and fails on any top-level file of ``dist/`` that is not a release
asset of this version, and on any release asset that is missing.
Directories (test reports nested in artifacts) are never attached and are
ignored.

    python3 scripts/release-assets.py dist 1.55.1
"""

from __future__ import annotations

import re
import sys
from pathlib import Path

HEX16 = "[0-9a-f]{16}"


def patterns(version: str) -> dict[str, bool]:
    """Release asset name patterns, and whether each must be present."""
    v = re.escape(version)
    return {
        rf"pam-native-{v}\.spdx\.json": True,
        r"pam-native-accessibility-evidence\.json": True,
        rf"pam-native-android-{v}\.package-budget\.json": True,
        rf"pam-native-android-{v}\.reproducibility\.json": True,
        rf"pam-native-android-plugin-api-{v}\.aar": True,
        rf"pam-native-android-plugin-api-{v}\.aar\.sha256": True,
        rf"pam-native-android-renderer-{v}\.tar\.gz": True,
        rf"pam-native-android-renderer-{v}\.tar\.gz\.sha256": True,
        rf"pam-native-ios-{v}\.package-budget\.json": True,
        rf"pam-native-ios-{v}\.reproducibility\.json": True,
        rf"pam-native-ios-{v}\.zip": True,
        rf"pam-native-ios-{v}\.zip\.sha256": True,
        rf"pam-native-ios-engine-{v}-{HEX16}-{HEX16}\.zip": True,
        rf"pam-native-ios-engine-{v}-{HEX16}-{HEX16}\.zip\.sha256": True,
        rf"pam-native-php-{v}\.package-budget\.json": True,
        rf"pam-native-php-{v}\.reproducibility\.json": True,
        rf"pam-native-php-{v}\.tar\.gz": True,
        rf"pam-native-php-{v}\.tar\.gz\.sha256": True,
    }


def check(dist: Path, version: str) -> list[str]:
    """Problems with the top-level files of ``dist`` for ``version``; empty when it can be released."""
    if not re.fullmatch(r"\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?", version):
        return [f"not a release version: {version!r}"]
    files = sorted(p.name for p in dist.iterdir() if p.is_file() or p.is_symlink())
    expected = patterns(version)
    problems: list[str] = []
    for name in files:
        if not any(re.fullmatch(pattern, name) for pattern in expected):
            problems.append(f"unexpected file in {dist}/: {name} (not a release asset of {version})")
    for pattern, required in expected.items():
        matches = [name for name in files if re.fullmatch(pattern, name)]
        if required and not matches:
            problems.append(f"missing release asset: {pattern}")
        if len(matches) > 1:
            problems.append(f"more than one file matches {pattern}: {', '.join(matches)}")
    return problems


def main(argv: list[str]) -> int:
    if len(argv) != 3:
        print("usage: release-assets.py <dist directory> <version>", file=sys.stderr)
        return 2
    dist, version = Path(argv[1]), argv[2]
    if not dist.is_dir():
        print(f"release-assets: {dist} is not a directory", file=sys.stderr)
        return 2
    problems = check(dist, version)
    for problem in problems:
        print(f"release-assets: {problem}", file=sys.stderr)
    if problems:
        return 1
    print(f"release-assets: {dist}/ holds exactly the {len(patterns(version))} release assets of {version}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
