"""scripts/composer-package.sh validate-tag: the tag, the SDK version and the CHANGELOG agree."""

import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

PROTOCOL = """<?php

final class Protocol
{
    public const string SDK_VERSION = '1.56.0';
}
"""

RELEASED = """# Changelog

## 1.56.0 - 2026-12-11

- A fix.

## 1.55.1 - 2026-12-09

- Released before.
"""


class ValidateTagTest(unittest.TestCase):
    def setUp(self) -> None:
        self.root = Path(tempfile.mkdtemp(prefix="pam-native-tag-"))
        self.addCleanup(shutil.rmtree, self.root)
        (self.root / "scripts").mkdir()
        shutil.copy2(ROOT / "scripts/composer-package.sh", self.root / "scripts/composer-package.sh")
        protocol = self.root / "packages/native/src/Protocol.php"
        protocol.parent.mkdir(parents=True)
        protocol.write_text(PROTOCOL, encoding="utf-8")
        (self.root / "CHANGELOG.md").write_text(RELEASED, encoding="utf-8")
        (self.root / "changelog.d").mkdir()
        (self.root / "changelog.d/README.md").write_text("# Changelog fragments\n", encoding="utf-8")

    def validate(self, tag: str = "v1.56.0") -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            ["bash", str(self.root / "scripts/composer-package.sh"), "validate-tag", tag],
            capture_output=True,
            text=True,
        )

    def test_a_folded_release_passes(self) -> None:
        result = self.validate()
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_the_fragments_folder_is_optional(self) -> None:
        shutil.rmtree(self.root / "changelog.d")
        result = self.validate()
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_a_tag_other_than_the_sdk_version_fails(self) -> None:
        result = self.validate("v1.56.1")
        self.assertEqual(result.returncode, 1)
        self.assertIn("v1.56.1 does not match PHP SDK 1.56.0", result.stderr)

    def test_a_fragment_left_in_changelog_d_fails(self) -> None:
        (self.root / "changelog.d/android-ime.md").write_text("- Forgotten.\n", encoding="utf-8")
        result = self.validate()
        self.assertEqual(result.returncode, 1)
        self.assertIn("changelog.d/android-ime.md is not in CHANGELOG.md", result.stderr)
        self.assertIn("scripts/changelog-release.py 1.56.0", result.stderr)

    def test_a_changelog_without_the_version_fails(self) -> None:
        (self.root / "CHANGELOG.md").write_text(
            RELEASED.replace("## 1.56.0 - 2026-12-11", "## Unreleased"), encoding="utf-8"
        )
        result = self.validate()
        self.assertEqual(result.returncode, 1)
        self.assertIn("CHANGELOG.md has no '## 1.56.0 - <date>' section", result.stderr)

    def test_a_version_that_only_matches_as_a_pattern_fails(self) -> None:
        (self.root / "CHANGELOG.md").write_text(
            RELEASED.replace("## 1.56.0 - 2026-12-11", "## 1x56x0 - 2026-12-11"), encoding="utf-8"
        )
        self.assertEqual(self.validate().returncode, 1)

    def test_the_folded_fragments_pass_after_changelog_release(self) -> None:
        (self.root / "CHANGELOG.md").write_text(
            RELEASED.replace("## 1.56.0 - 2026-12-11\n\n- A fix.\n\n", "## Unreleased\n\n"), encoding="utf-8"
        )
        (self.root / "changelog.d/a-fix.md").write_text("- A fix.\n", encoding="utf-8")
        self.assertEqual(self.validate().returncode, 1)
        folded = subprocess.run(
            ["python3", str(ROOT / "scripts/changelog-release.py"), "1.56.0", "--dir", str(self.root), "--date", "2026-12-11"],
            capture_output=True,
            text=True,
        )
        self.assertEqual(folded.returncode, 0, folded.stderr)
        self.assertEqual((self.root / "CHANGELOG.md").read_text(encoding="utf-8"), RELEASED)
        result = self.validate()
        self.assertEqual(result.returncode, 0, result.stderr)


if __name__ == "__main__":
    unittest.main()
