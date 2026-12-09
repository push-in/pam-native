from __future__ import annotations

import importlib.util
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("pam_release_assets", ROOT / "scripts" / "release-assets.py")
assert SPEC is not None and SPEC.loader is not None
ASSETS = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(ASSETS)

# The 18 assets of the v1.55.0 release, renamed for 1.55.1.
RELEASE = [
    "pam-native-1.55.1.spdx.json",
    "pam-native-accessibility-evidence.json",
    "pam-native-android-1.55.1.package-budget.json",
    "pam-native-android-1.55.1.reproducibility.json",
    "pam-native-android-plugin-api-1.55.1.aar",
    "pam-native-android-plugin-api-1.55.1.aar.sha256",
    "pam-native-android-renderer-1.55.1.tar.gz",
    "pam-native-android-renderer-1.55.1.tar.gz.sha256",
    "pam-native-ios-1.55.1.package-budget.json",
    "pam-native-ios-1.55.1.reproducibility.json",
    "pam-native-ios-1.55.1.zip",
    "pam-native-ios-1.55.1.zip.sha256",
    "pam-native-ios-engine-1.55.1-0dfb93883c1b2dc7-0da0674a710cb566.zip",
    "pam-native-ios-engine-1.55.1-0dfb93883c1b2dc7-0da0674a710cb566.zip.sha256",
    "pam-native-php-1.55.1.package-budget.json",
    "pam-native-php-1.55.1.reproducibility.json",
    "pam-native-php-1.55.1.tar.gz",
    "pam-native-php-1.55.1.tar.gz.sha256",
]


class ReleaseAssetsTest(unittest.TestCase):
    def dist(self, names: list[str]) -> Path:
        directory = Path(tempfile.mkdtemp())
        self.addCleanup(lambda: __import__("shutil").rmtree(directory, ignore_errors=True))
        for name in names:
            (directory / name).write_text("x")
        return directory

    def test_the_release_assets_pass(self) -> None:
        self.assertEqual(ASSETS.check(self.dist(RELEASE), "1.55.1"), [])

    def test_a_test_report_at_the_top_level_fails(self) -> None:
        problems = ASSETS.check(self.dist([*RELEASE, "android-launch-logcat.txt"]), "1.55.1")
        self.assertEqual(len(problems), 1)
        self.assertIn("unexpected file", problems[0])
        self.assertIn("android-launch-logcat.txt", problems[0])

    def test_directories_are_ignored(self) -> None:
        dist = self.dist(RELEASE)
        (dist / "android" / "app").mkdir(parents=True)
        (dist / "android" / "app" / "report.xml").write_text("x")
        self.assertEqual(ASSETS.check(dist, "1.55.1"), [])

    def test_a_missing_asset_fails(self) -> None:
        problems = ASSETS.check(self.dist(RELEASE[1:]), "1.55.1")
        self.assertEqual(len(problems), 1)
        self.assertIn("missing release asset", problems[0])

    def test_an_asset_of_another_version_fails(self) -> None:
        names = [name.replace("pam-native-php-1.55.1.tar.gz.sha256", "pam-native-php-1.55.0.tar.gz.sha256") for name in RELEASE]
        problems = ASSETS.check(self.dist(names), "1.55.1")
        self.assertTrue(any("pam-native-php-1.55.0.tar.gz.sha256" in problem for problem in problems), problems)
        self.assertTrue(any("missing release asset" in problem for problem in problems), problems)

    def test_two_engines_fail(self) -> None:
        extra = "pam-native-ios-engine-1.55.1-1111111111111111-2222222222222222.zip"
        problems = ASSETS.check(self.dist([*RELEASE, extra]), "1.55.1")
        self.assertTrue(any("more than one file" in problem for problem in problems), problems)

    def test_the_version_is_a_release_version(self) -> None:
        self.assertEqual(ASSETS.check(self.dist(RELEASE), "1.55.1; rm -rf /"), ["not a release version: '1.55.1; rm -rf /'"])


if __name__ == "__main__":
    unittest.main()
