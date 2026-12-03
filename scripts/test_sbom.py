from __future__ import annotations

import importlib.util
import json
import shutil
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("pam_sbom", ROOT / "scripts" / "sbom.py")
assert SPEC is not None and SPEC.loader is not None
SBOM = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(SBOM)


def copy_sources(target: Path) -> None:
    """The files the SBOM reads, without Cargo.toml, Cargo.lock or crates/."""
    for source in (*SBOM.ENGINE_SOURCES, SBOM.COMPOSER_LOCK):
        path = ROOT / source
        destination = target / source
        destination.parent.mkdir(parents=True, exist_ok=True)
        if path.is_dir():
            shutil.copytree(path, destination)
        else:
            shutil.copy2(path, destination)


class SbomTest(unittest.TestCase):
    def test_builds_spdx_with_unique_packages(self) -> None:
        payload = SBOM.build(ROOT, "0.7.0", "a" * 40, 1_700_000_000)
        self.assertEqual(payload["spdxVersion"], "SPDX-2.3")
        self.assertEqual(payload["documentDescribes"], ["SPDXRef-PAM-Native"])
        packages = payload["packages"]
        identities = [(item["name"], item["versionInfo"]) for item in packages]
        self.assertEqual(len(identities), len(set(identities)))
        self.assertEqual(len(packages), len({item["SPDXID"] for item in packages}))
        self.assertIn(("pam-native", "0.7.0"), identities)
        self.assertIn(("pam-native-engine", "0.7.0"), identities)
        self.assertIn(("ttf-parser", "0.25.1"), identities)
        self.assertEqual(payload["creationInfo"]["created"], "2023-11-14T22:13:20Z")
        known = {item["SPDXID"] for item in packages}
        for relationship in payload["relationships"]:
            self.assertIn(relationship["spdxElementId"], known)
            self.assertIn(relationship["relatedSpdxElement"], known)

    def test_same_inputs_are_byte_for_byte_reproducible(self) -> None:
        first = SBOM.build(ROOT, "0.7.0", "b" * 40, 1_700_000_000)
        second = SBOM.build(ROOT, "0.7.0", "b" * 40, 1_700_000_000)
        self.assertEqual(first, second)

    def test_needs_no_rust_sources_and_tracks_the_engine(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            copy_sources(root)
            payload = SBOM.build(root, "0.7.0", "c" * 40, 1_700_000_000)
            self.assertEqual(payload, SBOM.build(ROOT, "0.7.0", "c" * 40, 1_700_000_000))
            engine = next(item for item in payload["packages"] if item["name"] == "pam-native-engine")
            with (root / "engine/src/engine.c").open("a", encoding="utf-8") as handle:
                handle.write("\n")
            changed = SBOM.build(root, "0.7.0", "c" * 40, 1_700_000_000)
            self.assertNotEqual(
                engine["sourceInfo"],
                next(item for item in changed["packages"] if item["name"] == "pam-native-engine")["sourceInfo"],
            )

    def test_lists_locked_composer_packages(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            copy_sources(root)
            (root / SBOM.COMPOSER_LOCK).write_text(json.dumps({
                "packages": [{
                    "name": "acme/widgets",
                    "version": "v2.1.0",
                    "license": ["MIT"],
                    "dist": {"url": "https://example.com/widgets.zip", "shasum": "0" * 40},
                }],
                "packages-dev": [{"name": "acme/test-tools", "version": "1.0.0"}],
            }), encoding="utf-8")
            payload = SBOM.build(root, "0.7.0", "d" * 40, 1_700_000_000)
            names = [item["name"] for item in payload["packages"]]
            self.assertIn("acme/widgets", names)
            self.assertNotIn("acme/test-tools", names)
            widgets = next(item for item in payload["packages"] if item["name"] == "acme/widgets")
            self.assertEqual("MIT", widgets["licenseDeclared"])
            self.assertEqual("pkg:composer/acme/widgets@v2.1.0", widgets["externalRefs"][0]["referenceLocator"])

    def test_fails_closed_when_a_derived_source_header_changes(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            copy_sources(root)
            (root / "engine/src/ttf.h").write_text("/* A TrueType reader. */\n", encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "ttf-parser"):
                SBOM.build(root, "0.7.0", "e" * 40, 1_700_000_000)


if __name__ == "__main__":
    unittest.main()
