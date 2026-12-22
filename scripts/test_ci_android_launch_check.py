"""Tests for ci-android-launch-check.sh against a fake adb (board #1035).

The script runs as CI runs it, with `adb` and `sleep` replaced on PATH: adb
records its calls and answers `pidof` and `logcat -d` from the test's
fixtures, so each case states exactly what the emulator reported.
"""

import os
import stat
import subprocess
import tempfile
import unittest
import zipfile
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent / "ci-android-launch-check.sh"
PACKAGE = "dev.pam.nativeapp.debug"

FAKE_ADB = """#!/usr/bin/env bash
printf '%s\\n' "$*" >> "$FAKE_ADB_CALLS"
case "$1 $2" in
  "shell pidof") [[ -n "$FAKE_PID" ]] && printf '%s\\r\\n' "$FAKE_PID" || exit 1 ;;
  "logcat -d") cat "$FAKE_LOGCAT" ;;
  "uninstall "*) [[ -n "$FAKE_INSTALLED" ]] || { echo 'Failure [DELETE_FAILED_INTERNAL_ERROR]'; exit 1; } ;;
esac
exit 0
"""


def line(pid: int, level: str, tag: str, message: str) -> str:
    return f"12-22 17:30:24.050  {pid}  {pid + 15} {level} {tag}: {message}"


START = f"12-22 17:30:22.500   612   640 I ActivityManager: Start proc 2885:{PACKAGE}/u0a207 for next-top-activity"
DRAWN = line(2885, "D", "PamNativePerf", "firstFrameMs=1480 mountNs=2210000")


class LaunchCheckTests(unittest.TestCase):
    def setUp(self):
        self.work = Path(tempfile.mkdtemp())
        bin_dir = self.work / "bin"
        bin_dir.mkdir()
        for name, body in (("adb", FAKE_ADB), ("sleep", "#!/bin/sh\nexit 0\n")):
            path = bin_dir / name
            path.write_text(body)
            path.chmod(path.stat().st_mode | stat.S_IXUSR)
        self.calls = self.work / "adb-calls.txt"
        self.calls.touch()
        self.env = {
            **os.environ,
            "PATH": f"{bin_dir}{os.pathsep}{os.environ['PATH']}",
            "FAKE_ADB_CALLS": str(self.calls),
            "FAKE_LOGCAT": str(self.work / "logcat.txt"),
            "FAKE_PID": "2885",
            "FAKE_INSTALLED": "",
        }

    def tearDown(self):
        subprocess.run(["rm", "-rf", str(self.work)], check=True)

    def apk(self, with_bundle: bool) -> Path:
        path = self.work / ("bundled.apk" if with_bundle else "bare.apk")
        with zipfile.ZipFile(path, "w") as apk:
            apk.writestr("AndroidManifest.xml", "")
            apk.writestr("lib/x86_64/libpam_native.so", "")
            if with_bundle:
                apk.writestr("assets/pam-bundle.pnb", "PNB1")
                apk.writestr("assets/pam/manifest.sha256", "0" * 64 + "\n")
                # Only the exact entry counts, not a name that contains it.
                apk.writestr("assets/pam/manifest.sha256.bak", "")
        return path

    def run_check(self, apk: Path, *logcat: str):
        (self.work / "logcat.txt").write_text("\n".join(logcat) + "\n")
        result = subprocess.run(
            ["bash", str(SCRIPT), str(apk), PACKAGE, str(self.work / "out" / "logcat.txt")],
            env=self.env,
            capture_output=True,
            text=True,
            timeout=60,
        )
        return result, self.calls.read_text().splitlines()

    def test_an_apk_without_the_bundle_fails_before_anything_is_installed(self):
        result, calls = self.run_check(self.apk(with_bundle=False), START, DRAWN)
        self.assertEqual(1, result.returncode)
        self.assertIn("embeds no PAM bundle (no assets/pam/manifest.sha256)", result.stderr)
        self.assertEqual([], calls)

    def test_a_manifest_under_another_name_is_not_a_bundle(self):
        apk = self.work / "renamed.apk"
        with zipfile.ZipFile(apk, "w") as archive:
            archive.writestr("assets/pam/manifest.sha256.bak", "")
            archive.writestr("assets/other/pam/manifest.sha256", "")
        result, calls = self.run_check(apk, START, DRAWN)
        self.assertEqual(1, result.returncode)
        self.assertEqual([], calls)

    def test_a_drawn_app_passes_after_a_clean_install(self):
        result, calls = self.run_check(self.apk(with_bundle=True), START, DRAWN)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("drew its first frame (firstFrameMs=1480", result.stdout)
        self.assertEqual(f"uninstall {PACKAGE}", calls[0])
        install = next(call for call in calls if call.startswith("install "))
        self.assertNotIn("-r", install.split(), "a reinstall keeps the app's data")
        self.assertLess(calls.index(f"uninstall {PACKAGE}"), calls.index(install))
        self.assertTrue((self.work / "out" / "logcat.txt").is_file())

    def test_the_missing_manifest_fatal_fails_even_while_the_error_screen_stays_up(self):
        # pn#410 run 51121634752: the process was still alive in most runs.
        fatal = line(2885, "E", "PamNativeErrors", "NativeRuntimeError: pam/manifest.sha256")
        result, _ = self.run_check(self.apk(with_bundle=True), START, fatal)
        self.assertEqual(1, result.returncode)
        self.assertIn("NativeRuntimeError: pam/manifest.sha256", result.stderr)
        self.assertIn("drew no PAM frame in 15 s", result.stderr)

    def test_a_runtime_error_after_the_first_frame_fails(self):
        error = line(2885, "E", "PamNativeErrors", "PhpError: Call to undefined function App\\missing()")
        result, _ = self.run_check(self.apk(with_bundle=True), START, DRAWN, error)
        self.assertEqual(1, result.returncode)
        self.assertIn("reported failures", result.stderr)

    def test_a_process_that_died_says_whether_it_was_not_responding(self):
        self.env["FAKE_PID"] = ""
        anr = "12-22 17:30:29.000   612   650 E ActivityManager: ANR in " + PACKAGE + " (dev.pam.nativeapp.debug/dev.pam.nativeapp.PamActivity)"
        result, _ = self.run_check(self.apk(with_bundle=True), START, DRAWN, anr)
        self.assertEqual(1, result.returncode)
        self.assertIn("is not running 15 s after it was opened", result.stderr)
        self.assertIn("not responding", result.stderr)
        self.assertIn("ANR in " + PACKAGE, result.stderr)

    def test_lines_of_other_processes_do_not_count(self):
        other = line(900, "E", "PamNativeErrors", "NativeRuntimeError: not this app")
        crash = line(901, "F", "libc", "Fatal signal 11 (SIGSEGV)")
        result, _ = self.run_check(self.apk(with_bundle=True), START, other, crash, DRAWN)
        self.assertEqual(0, result.returncode, result.stderr)

    def test_a_first_frame_of_another_process_is_no_proof(self):
        result, _ = self.run_check(
            self.apk(with_bundle=True), START, line(900, "D", "PamNativePerf", "firstFrameMs=10 mountNs=1")
        )
        self.assertEqual(1, result.returncode)
        self.assertIn("drew no PAM frame", result.stderr)

    def test_a_native_load_failure_still_fails(self):
        failure = line(2885, "E", "AndroidRuntime", "java.lang.UnsatisfiedLinkError: dlopen failed: libphp.so")
        result, _ = self.run_check(self.apk(with_bundle=True), START, failure, DRAWN)
        self.assertEqual(1, result.returncode)
        self.assertIn("UnsatisfiedLinkError", result.stderr)


if __name__ == "__main__":
    unittest.main()
