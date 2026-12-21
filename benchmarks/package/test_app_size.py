from __future__ import annotations

import json
import os
import subprocess
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path


ROOT = Path(__file__).resolve().parent
SCRIPT = ROOT / "app_size.py"


def budget(maximum: int, target: int, slack: int = 1_000) -> dict:
    return {
        "schemaVersion": 1,
        "android": {
            "measures": "test APK",
            "maximumBytes": maximum,
            "targetBytes": target,
            "ratchetSlackBytes": slack,
        },
    }


class AppSizeGateTests(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = tempfile.TemporaryDirectory()
        self.root = Path(self.directory.name)
        self.apk = self.root / "empty-0.1.0-android-benchmark.apk"
        with zipfile.ZipFile(self.apk, "w") as archive:
            archive.writestr(zipfile.ZipInfo("lib/arm64-v8a/libpam_native_android.so"), b"\0" * 4096)
            archive.writestr("classes.dex", b"dex\n035" * 64)
            archive.writestr("assets/pam-bundle.pnb", b"php" * 100)
        self.size = self.apk.stat().st_size

    def tearDown(self) -> None:
        self.directory.cleanup()

    def run_gate(self, document: dict, *extra: str) -> subprocess.CompletedProcess[str]:
        path = self.root / "app-size.json"
        path.write_text(json.dumps(document), encoding="utf-8")
        return subprocess.run(
            [sys.executable, str(SCRIPT), "android", str(self.apk), "--budget", str(path), *extra],
            text=True,
            capture_output=True,
            check=False,
        )

    def test_passes_within_the_ceiling_and_reports_the_target_and_composition(self) -> None:
        summary = self.root / "summary.md"
        summary.write_text("before\n", encoding="utf-8")
        result = self.run_gate(budget(self.size + 10, self.size - 5), "--summary", str(summary), "--json", str(self.root / "r.json"))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("5 bytes over the #702 target", result.stdout)
        self.assertIn("| native libraries (lib/) | 1 |", result.stdout)
        self.assertIn("| PHP code pack (assets/pam-bundle.pnb) | 1 |", result.stdout)
        self.assertNotIn("::", result.stderr)
        self.assertTrue(summary.read_text(encoding="utf-8").startswith("before\n## Empty app size: test APK"))
        persisted = json.loads((self.root / "r.json").read_text(encoding="utf-8"))
        self.assertEqual(persisted["result"]["actualBytes"], self.size)
        self.assertTrue(persisted["result"]["passed"])
        self.assertEqual(persisted["composition"]["bytes"], self.size)

    def test_the_ceiling_itself_passes(self) -> None:
        result = self.run_gate(budget(self.size, self.size))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("Within the ceiling and the #702 target.", result.stdout)

    def test_fails_one_byte_over_the_ceiling(self) -> None:
        result = self.run_gate(budget(self.size - 1, self.size - 1))
        self.assertEqual(result.returncode, 1)
        self.assertIn("**Over the ceiling by 1 bytes.**", result.stdout)
        self.assertIn("::error title=Empty app size::", result.stderr)
        self.assertIn("benchmarks/package/app-size.json", result.stderr)

    def test_asks_for_a_lower_ceiling_only_past_the_slack(self) -> None:
        at_slack = self.run_gate(budget(self.size + 1_000, self.size, slack=1_000))
        self.assertEqual(at_slack.returncode, 0, at_slack.stderr)
        self.assertNotIn("lower `maximumBytes`", at_slack.stdout)
        past = self.run_gate(budget(self.size + 1_001, self.size, slack=1_000))
        self.assertEqual(past.returncode, 0, past.stderr)
        self.assertIn(f"lower `maximumBytes` in `benchmarks/package/app-size.json` to {self.size + 500:,}", past.stdout)
        self.assertIn("::notice title=Empty app size::", past.stderr)

    def test_rejects_malformed_budgets(self) -> None:
        cases = {
            "schema": {**budget(10, 5), "schemaVersion": 2},
            "missing platform": {"schemaVersion": 1},
            "extra key": {"schemaVersion": 1, "android": {**budget(10, 5)["android"], "minimumBytes": 1}},
            "bool bytes": {"schemaVersion": 1, "android": {**budget(10, 5)["android"], "maximumBytes": True}},
            "zero": budget(0, 0),
            "target above ceiling": budget(10, 11),
            "blank measures": {"schemaVersion": 1, "android": {**budget(10, 5)["android"], "measures": " "}},
        }
        for name, document in cases.items():
            with self.subTest(name):
                result = self.run_gate(document)
                self.assertEqual(result.returncode, 2, result.stdout)
                self.assertIn("app-size:", result.stderr)

    def test_refuses_a_symlinked_or_missing_apk(self) -> None:
        link = self.root / "link.apk"
        os.symlink(self.apk, link)
        for path in (link, self.root / "missing.apk"):
            with self.subTest(path.name):
                document = self.root / "app-size.json"
                document.write_text(json.dumps(budget(self.size * 2, self.size)), encoding="utf-8")
                result = subprocess.run(
                    [sys.executable, str(SCRIPT), "android", str(path), "--budget", str(document)],
                    text=True,
                    capture_output=True,
                    check=False,
                )
                self.assertEqual(result.returncode, 2)
                self.assertIn("must be a non-empty regular file", result.stderr)

    def test_the_repository_budget_is_valid_and_points_at_702(self) -> None:
        sys.path.insert(0, str(ROOT))
        import app_size

        entry = app_size.load_budget(ROOT / "app-size.json", "android")
        # The #702 goal: the plain Views build of the same screen plus 8 MiB
        # (android-composition.md).
        self.assertEqual(entry["targetBytes"], 20_858 + 8 * 1024 * 1024)


if __name__ == "__main__":
    unittest.main()
