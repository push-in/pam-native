from __future__ import annotations

import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from typing import Any

sys.path.insert(0, str(Path(__file__).resolve().parent))
import vcpus

CONTRACT = {
    "scenarios": [
        {"id": "coldStartup", "metric": "timeToFullDisplayMs"},
        {"id": "virtualizedListScroll", "metric": "frameOverrunMs"},
        {"id": "phpStateStream", "metrics": ["frameOverrunMs", "frameDurationCpuMs"]},
        {"id": "idleMemory", "metrics": ["memoryRssAnonLastKb"]},
    ],
}


def entry(scenario: str, metrics: dict[str, Any]) -> dict[str, Any]:
    return {"name": f"dev.pam.nativeapp.benchmark.PamNativeBenchmark.{scenario}", "metrics": metrics}


def write_side(directory: Path, launches: list[float], overrun: tuple[float, float], rss_kb: float, per_frame: list[float]) -> None:
    directory.mkdir(parents=True)
    p95, p99 = overrun
    benchmarks = [
        entry("coldStartup", {"PamNative.start.launchMs": {"runs": launches}}),
        entry("coldStartupInstalled", {"PamNative.start.launchMs": {"runs": [value / 2 for value in launches]}}),
        entry("virtualizedListScroll", {"frameOverrunMs": {"P50": 0.0, "P95": p95, "P99": p99, "runs": [[p95, p99]]}}),
        entry(
            "phpStateStream",
            {
                "frameOverrunMs": {"P50": -4.0, "P95": -2.0, "P99": p99, "runs": [[-2.0]]},
                "streamNewStatePerFrame": {"runs": per_frame},
            },
        ),
        entry("idleMemory", {"memoryRssAnonLastKb": {"median": rss_kb, "runs": [rss_kb]}}),
    ]
    (directory / "benchmarkData.json").write_text(json.dumps({"benchmarks": benchmarks}), encoding="utf-8")


def write_run(root: Path, name: str, cpus: int, pam_launch: float, *, native: bool = True) -> Path:
    run = root / name
    write_side(run / "pam", [pam_launch] * 5, (12.0, 20.0), 120 * 1024, [0.9, 0.9, 0.9])
    if native:
        write_side(run / "native", [1000.0] * 5, (10.0, 16.0), 110 * 1024, [1.0, 1.0, 1.0])
    (run / "device.txt").write_text(f"google/sdk_gphone64_x86_64/emu64xa:14\nx86_64\ncpus={cpus}\n", encoding="utf-8")
    return run


class VcpusReportTest(unittest.TestCase):
    """benchmarks/mobile/vcpus.py: the native-parity goal lines of a 4-vCPU and a 2-vCPU pass (ADR 0047)."""

    def test_reads_the_emulator_cpus_the_measure_step_wrote(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            device = Path(temporary) / "device.txt"
            device.write_text("fingerprint\nx86_64\ncpus=4\n", encoding="utf-8")
            self.assertEqual(4, vcpus.device_cpus(device))
            device.write_text("fingerprint\nx86_64\n", encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "no cpus=N line"):
                vcpus.device_cpus(device)
            device.write_text("cpus=\n", encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "no cpus=N line"):
                vcpus.device_cpus(device)
            with self.assertRaisesRegex(ValueError, "is missing"):
                vcpus.device_cpus(Path(temporary) / "absent.txt")

    def test_puts_the_goal_column_first_beside_the_stress_column(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            stress = vcpus.Run(write_run(root, "two", 2, 1300.0))
            goal = vcpus.Run(write_run(root, "four", 4, 1100.0))

            text, data = vcpus.report([stress, goal], CONTRACT)

        lines = text.splitlines()
        self.assertIn("| Goal line | Goal | 4 vCPUs (goal) | 2 vCPUs (stress) |", lines)
        self.assertEqual([4, 2], [run["vcpus"] for run in data["runs"]])
        cold = next(line for line in lines if "`coldStartup` (launch" in line)
        self.assertTrue(cold.startswith("| Cold start, `coldStartup`"))
        self.assertIn("| ≤ 1.20× | 1.10× (1.10–1.10) | 1.30× (1.30–1.30) |", cold)
        installed = next(line for line in lines if "`coldStartupInstalled`" in line)
        self.assertIn("| 1.10× (1.10–1.10) | 1.30× (1.30–1.30) |", installed)
        self.assertIn(
            "| `virtualizedListScroll` frame overrun P95 (ms, PAM vs native) | ≤ 1.05× native "
            "| 12.0 vs 10.0, 1.20× | 12.0 vs 10.0, 1.20× |",
            lines,
        )
        # The native frames met their deadline (negative overrun): no ratio.
        self.assertIn(
            "| `phpStateStream` frame overrun P95 (ms, PAM vs native) | ≤ 1.05× native | -2.0 vs -2.0 | -2.0 vs -2.0 |",
            lines,
        )
        self.assertIn("| Idle RAM, `idleMemory` `memoryRssAnonLastKb` (PAM − native) | ≤ +15 MB | +10.0 MB | +10.0 MB |", lines)
        self.assertIn(
            "| New state per frame, `phpStateStream` (`streamNewStatePerFrame`, PAM ÷ native) | 1.00× ± 5% | 0.90× | 0.90× |",
            lines,
        )
        # Only the scenarios of the contract given.
        self.assertNotIn("listWithImages", text)
        self.assertNotIn("phpStateStreamBare", text)
        startup_row = next(row for row in data["rows"] if row["line"].startswith("Cold start, `coldStartup` "))
        self.assertAlmostEqual(1.1, startup_row["values"]["4"])
        self.assertAlmostEqual(1.3, startup_row["values"]["2"])

    def test_a_failed_pass_leaves_its_column_missing_and_says_why(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            goal = vcpus.Run(write_run(root, "four", 4, 1100.0))
            stress = vcpus.Run(write_run(root, "two", 2, 1300.0, native=False))

            text, data = vcpus.report([goal, stress], CONTRACT)

        cold = next(line for line in text.splitlines() if "`coldStartup` (launch" in line)
        self.assertTrue(cold.endswith("| 1.10× (1.10–1.10) | missing |"))
        self.assertIn("- 2 vCPUs (stress): no native reports in", text)
        self.assertEqual(["native"], data["runs"][1]["missing"])
        self.assertIsNone(data["rows"][0]["values"]["2"])

    def test_refuses_two_runs_with_the_same_vcpus(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            runs = [vcpus.Run(write_run(root, name, 4, 1100.0)) for name in ("a", "b")]
            with self.assertRaisesRegex(ValueError, "More than one run with 4 vCPUs"):
                vcpus.report(runs, CONTRACT)

    def test_a_count_other_than_the_goal_and_above_it_has_no_role(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            runs = [vcpus.Run(write_run(root, name, cpus, 1100.0)) for name, cpus in (("two", 2), ("eight", 8), ("four", 4))]

            text, _ = vcpus.report(runs, CONTRACT)

        self.assertIn("| Goal line | Goal | 4 vCPUs (goal) | 8 vCPUs | 2 vCPUs (stress) |", text.splitlines())

    def test_command_line_writes_the_table_and_the_json(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            four = write_run(root, "four", 4, 1100.0)
            two = write_run(root, "two", 2, 1300.0)
            subprocess.run(
                [
                    sys.executable,
                    str(Path(vcpus.__file__)),
                    "--run", str(two),
                    "--run", str(four),
                    "--output", str(root / "out" / "vcpus.md"),
                    "--json", str(root / "out" / "vcpus.json"),
                ],
                check=True,
                capture_output=True,
            )
            text = (root / "out" / "vcpus.md").read_text(encoding="utf-8")
            data = json.loads((root / "out" / "vcpus.json").read_text(encoding="utf-8"))

        self.assertTrue(text.startswith("# Parity goals by emulator vCPUs\n"))
        self.assertIn("| 4 vCPUs (goal) | 2 vCPUs (stress) |", text)
        self.assertEqual(4, data["goalVcpus"])
        # The real contract: every frame scenario and both PHP state streams.
        lines = [row["line"] for row in data["rows"]]
        self.assertIn("`chatStream` frame overrun P99 (ms, PAM vs native)", lines)
        self.assertIn("New state per frame, `phpStateStreamBare` (`streamNewStatePerFrame`, PAM ÷ native)", lines)


if __name__ == "__main__":
    unittest.main()
