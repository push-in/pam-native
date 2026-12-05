#!/usr/bin/env python3
"""Create the bounded SPDX 2.3 SBOM of a Pam Native release.

Components: the Pam Native package itself, the portable C engine compiled
into the Android and Apple hosts (engine/include, engine/src and
native/pam_native_engine.h, identified by a SHA-256 over those sources), the
third-party code the engine sources derive from (named in their file headers,
checked here so the SBOM fails closed when a header changes) and the runtime
Composer packages locked in packages/native/composer.lock. Run with python3.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
from datetime import datetime, timezone
from pathlib import Path

ENGINE_SOURCES = ("engine/include", "engine/src", "native/pam_native_engine.h")
ENGINE_SUFFIXES = {".c", ".h", ".inc"}
COMPOSER_LOCK = "packages/native/composer.lock"

# Third-party code the C engine is derived from. `pattern` must match the
# header of `path` and capture the version; the SBOM refuses to build otherwise.
DERIVED_SOURCES = (
    {
        "name": "ttf-parser",
        "path": "engine/src/ttf.h",
        "pattern": r"the subset of ttf-parser (\d+\.\d+\.\d+)",
        "downloadLocation": "https://github.com/harfbuzz/ttf-parser",
        "license": "MIT OR Apache-2.0",
        "relationship": "DESCENDANT_OF",
        "purl": "pkg:cargo/ttf-parser@{version}",
        "comment": "Ported to C in engine/src/ttf.c (the reader of hmtx, cmap, fvar, avar and HVAR).",
    },
    {
        "name": "rust-std-unicode-tables",
        "path": "engine/src/unicode_tables.inc",
        "pattern": r"Generated from Rust (\d+\.\d+(?:\.\d+)?) std",
        "downloadLocation": "https://github.com/rust-lang/rust",
        "license": "(MIT OR Apache-2.0) AND Unicode-3.0",
        "relationship": "GENERATED_FROM",
        "purl": None,
        "comment": "Case mapping tables in engine/src/unicode_tables.inc, generated from the Rust standard library.",
    },
)


def spdx_id(*parts: str) -> str:
    return "SPDXRef-Package-" + hashlib.sha256("@".join(parts).encode()).hexdigest()[:16]


def engine_files(root: Path) -> list[Path]:
    files: list[Path] = []
    for source in ENGINE_SOURCES:
        path = root / source
        if path.is_file():
            files.append(path)
        elif path.is_dir():
            files.extend(item for item in path.rglob("*") if item.is_file() and item.suffix in ENGINE_SUFFIXES)
        else:
            raise ValueError(f"engine source {source} is missing")
    files.sort(key=lambda item: item.relative_to(root).as_posix())
    if not any(item.suffix == ".c" for item in files):
        raise ValueError("engine sources contain no C files")
    return files


def engine_digest(root: Path) -> str:
    digest = hashlib.sha256()
    for path in engine_files(root):
        relative = path.relative_to(root).as_posix().encode()
        content = path.read_bytes()
        digest.update(len(relative).to_bytes(8, "little") + relative)
        digest.update(len(content).to_bytes(8, "little") + content)
    return digest.hexdigest()


def derived_packages(root: Path) -> list[tuple[dict[str, object], str]]:
    packages = []
    for source in DERIVED_SOURCES:
        header = (root / str(source["path"])).read_text(encoding="utf-8")[:2048]
        match = re.search(str(source["pattern"]), header)
        if match is None:
            raise ValueError(f"{source['path']} no longer names the {source['name']} version it derives from")
        version = match.group(1)
        entry: dict[str, object] = {
            "SPDXID": spdx_id(str(source["name"]), version),
            "name": source["name"],
            "versionInfo": version,
            "downloadLocation": source["downloadLocation"],
            "filesAnalyzed": False,
            "licenseConcluded": "NOASSERTION",
            "licenseDeclared": source["license"],
            "copyrightText": "NOASSERTION",
            "comment": source["comment"],
        }
        if source["purl"]:
            entry["externalRefs"] = [{
                "referenceCategory": "PACKAGE-MANAGER",
                "referenceType": "purl",
                "referenceLocator": str(source["purl"]).format(version=version),
            }]
        packages.append((entry, str(source["relationship"])))
    return packages


def composer_packages(root: Path) -> list[dict[str, object]]:
    lock_path = root / COMPOSER_LOCK
    if not lock_path.is_file():
        return []
    lock = json.loads(lock_path.read_text(encoding="utf-8"))
    packages: list[dict[str, object]] = []
    seen: set[tuple[str, str]] = set()
    for package in sorted(lock.get("packages", []), key=lambda item: (item["name"], item["version"])):
        identity = (str(package["name"]), str(package["version"]))
        if identity in seen:
            continue
        seen.add(identity)
        licenses = package.get("license") or []
        dist = package.get("dist") or {}
        entry: dict[str, object] = {
            "SPDXID": spdx_id(*identity),
            "name": identity[0],
            "versionInfo": identity[1],
            "downloadLocation": dist.get("url") or "NOASSERTION",
            "filesAnalyzed": False,
            "licenseConcluded": "NOASSERTION",
            "licenseDeclared": " OR ".join(licenses) if licenses else "NOASSERTION",
            "copyrightText": "NOASSERTION",
            "externalRefs": [{
                "referenceCategory": "PACKAGE-MANAGER",
                "referenceType": "purl",
                "referenceLocator": f"pkg:composer/{identity[0]}@{identity[1]}",
            }],
        }
        if isinstance(dist.get("shasum"), str) and dist["shasum"]:
            entry["checksums"] = [{"algorithm": "SHA1", "checksumValue": dist["shasum"]}]
        packages.append(entry)
    return packages


def build(root: Path, version: str, commit: str, created_epoch: int) -> dict[str, object]:
    engine_id = "SPDXRef-PAM-Native-Engine"
    derived = derived_packages(root)
    composer = composer_packages(root)
    relationships = [
        {"spdxElementId": "SPDXRef-PAM-Native", "relationshipType": "CONTAINS", "relatedSpdxElement": engine_id},
        *(
            {"spdxElementId": engine_id, "relationshipType": kind, "relatedSpdxElement": entry["SPDXID"]}
            for entry, kind in derived
        ),
        *(
            {"spdxElementId": "SPDXRef-PAM-Native", "relationshipType": "DEPENDS_ON", "relatedSpdxElement": entry["SPDXID"]}
            for entry in composer
        ),
    ]
    namespace_hash = hashlib.sha256(f"{version}:{commit}".encode()).hexdigest()
    return {
        "spdxVersion": "SPDX-2.3",
        "dataLicense": "CC0-1.0",
        "SPDXID": "SPDXRef-DOCUMENT",
        "name": f"pam-native-{version}",
        "documentNamespace": f"https://github.com/push-in/pam-native/sbom/{namespace_hash}",
        "creationInfo": {
            "created": datetime.fromtimestamp(created_epoch, timezone.utc).isoformat().replace("+00:00", "Z"),
            "creators": ["Tool: pam-native-sbom/2"],
        },
        "documentDescribes": ["SPDXRef-PAM-Native"],
        "packages": [
            {
                "SPDXID": "SPDXRef-PAM-Native",
                "name": "pam-native",
                "versionInfo": version,
                "downloadLocation": f"https://github.com/push-in/pam-native/tree/{commit}",
                "filesAnalyzed": False,
                "licenseConcluded": "Apache-2.0",
                "licenseDeclared": "Apache-2.0",
                "copyrightText": "NOASSERTION",
            },
            {
                "SPDXID": engine_id,
                "name": "pam-native-engine",
                "versionInfo": version,
                "downloadLocation": f"https://github.com/push-in/pam-native/tree/{commit}/engine",
                "filesAnalyzed": False,
                "licenseConcluded": "Apache-2.0",
                "licenseDeclared": "Apache-2.0",
                "copyrightText": "NOASSERTION",
                "primaryPackagePurpose": "SOURCE",
                "sourceInfo": "Portable C11 engine sources: SHA-256 over "
                + ", ".join(ENGINE_SOURCES)
                + f" (sorted paths, length-prefixed path and content) = {engine_digest(root)}",
            },
            *(entry for entry, _ in derived),
            *composer,
        ],
        "relationships": relationships,
    }


def main() -> None:
    parser = argparse.ArgumentParser(description="Create the bounded PAM Native SPDX SBOM")
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[1])
    parser.add_argument("--version", required=True)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--created-epoch", required=True, type=int)
    parser.add_argument("--output", type=Path, required=True)
    options = parser.parse_args()
    payload = build(options.root.resolve(), options.version, options.commit, options.created_epoch)
    options.output.parent.mkdir(parents=True, exist_ok=True)
    options.output.write_text(json.dumps(payload, indent=2, sort_keys=True) + "\n", encoding="utf-8")


if __name__ == "__main__":
    main()
