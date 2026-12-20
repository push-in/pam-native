#!/usr/bin/env python3
"""Packs an extracted PAM Native release as an OTA update for the ``coldStartupOtaActive`` benchmark (board #875).

``scripts/ci-native-baseline-benchmark.sh`` pulls the release the benchmark
app extracted (``files/pam/releases/<version>``), packs it with this script
and installs the result as ``files/pam/updates/active.bundle`` plus
``active.json``: the state ``UpdateSlotManager::activate()`` leaves. The
update holds the same PHP as the store bundle, so the launch differs from
``coldStartupInstalled`` only by the OTA path of the host.

The bundle is ``PNA1`` (``AndroidBuild::encodeBundle``, read by
``DevBundle.extract``): the u32 file count, then per file the u16 path
length, the path, the u32 size and the bytes (little-endian). The host's
own markers in the release are left out. The manifest has the fields of
``SignedUpdateManifest::payload()``; the host reads ``version`` and
``bundleSha256``.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import struct
from pathlib import Path

# Written by the host into an extracted release, never part of a bundle.
HOST_MARKERS = {".pam-release", ".assets-ready"}
MAX_FILES = 10_000
MAX_FILE_BYTES = 8 * 1024 * 1024
MAX_BUNDLE_BYTES = 256 * 1024 * 1024
COMPONENT = re.compile(r"[A-Za-z0-9._-]{1,255}")


def files_in(release: Path) -> list[Path]:
    found = []
    for path in sorted(release.rglob("*")):
        relative = path.relative_to(release)
        if path.is_symlink() or not (path.is_file() or path.is_dir()):
            raise ValueError(f"Not a regular file: {relative}")
        if path.is_dir() or (len(relative.parts) == 1 and relative.name in HOST_MARKERS):
            continue
        if not all(COMPONENT.fullmatch(part) and part not in (".", "..") for part in relative.parts):
            raise ValueError(f"Path the host refuses: {relative}")
        found.append(path)
    return found


def encode(release: Path) -> bytes:
    files = files_in(release)
    if not 1 <= len(files) <= MAX_FILES:
        raise ValueError(f"A bundle holds 1 to {MAX_FILES:,} files, not {len(files):,}")
    if not (release / "index.php").is_file():
        raise ValueError("The release has no index.php")
    parts = [b"PNA1", struct.pack("<I", len(files))]
    size = 8
    for path in files:
        name = path.relative_to(release).as_posix().encode()
        contents = path.read_bytes()
        if len(contents) > MAX_FILE_BYTES:
            raise ValueError(f"{name.decode()} exceeds 8 MiB")
        parts += [struct.pack("<H", len(name)), name, struct.pack("<I", len(contents)), contents]
        size += 6 + len(name) + len(contents)
        if size > MAX_BUNDLE_BYTES:
            raise ValueError("The bundle exceeds 256 MiB")
    return b"".join(parts)


def manifest(digest: str) -> str:
    payload = {
        "abiVersion": 1,
        "buildId": digest,
        "bundleSha256": digest,
        "capabilities": [],
        "channel": 1,
        "protocolVersion": 1,
        "rolloutBasisPoints": 10_000,
        "version": 1,
    }
    return json.dumps(payload, separators=(",", ":"))


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("release", type=Path, help="extracted release directory (holds index.php)")
    parser.add_argument("output", type=Path, help="directory for active.bundle and active.json")
    options = parser.parse_args()
    bundle = encode(options.release)
    digest = hashlib.sha256(bundle).hexdigest()
    options.output.mkdir(parents=True, exist_ok=True)
    (options.output / "active.bundle").write_bytes(bundle)
    (options.output / "active.json").write_text(manifest(digest), encoding="utf-8")
    print(f"{digest} {len(bundle)}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
