from __future__ import annotations

import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

import idle_cpu

# What IdleCpuMetric writes. The rows are the scheduler slices of the two apps
# in the 5 s after the first frame of an idleMemory trace of the CI emulator
# (pam-native run 49673881173, iteration 1), read with IdleCpuMetric's query.
PAM = """# window_ms\t5000.256164
tid\tthread\tmain\tcpu_ms\truns
11646\tpool-6-thread-1\t0\t1.550549\t8
11584\tev.pam.showcase\t1\t0.221664\t1
11592\tHeapTaskDaemon\t0\t0.030836\t1
"""

NATIVE = """# window_ms\t5092.842352
tid\tthread\tmain\tcpu_ms\truns
24278\tbinder:24260_4\t0\t17.409291\t15
24326\tpool-2-thread-1\t0\t1.304172\t4
24260\t.bench.contract\t1\t0.274265\t2
24267\tHeapTaskDaemon\t0\t0.055174\t3
"""


class IdleCpuTest(unittest.TestCase):
    def write(self, root: Path, index: int, text: str) -> None:
        # The layout collect() copies out of the emulator.
        directory = root / "benchmark" / "connected" / "emulator-5554 - 14"
        directory.mkdir(parents=True, exist_ok=True)
        (directory / f"idleCpu-{index}-threads.tsv").write_text(text, encoding="utf-8")

    def test_parses_what_the_metric_writes(self) -> None:
        run = idle_cpu.parse(PAM, 0)

        self.assertEqual(5000.256164, run.window_ms)
        self.assertEqual(3, len(run.threads))
        self.assertAlmostEqual(1.803049, run.cpu_ms)
        self.assertEqual(10, run.runs)
        self.assertEqual(1, run.main_runs)

    def test_groups_threads_across_launches(self) -> None:
        self.assertEqual("(main thread)", idle_cpu.thread_key("ev.pam.showcase", True))
        self.assertEqual("(main thread)", idle_cpu.thread_key(".bench.contract", True))
        self.assertEqual("binder:*_4", idle_cpu.thread_key("binder:24260_4", False))
        self.assertEqual("pool-6-thread-1", idle_cpu.thread_key("pool-6-thread-1", False))

    def test_a_thread_missing_from_an_iteration_counts_as_zero(self) -> None:
        quiet = "# window_ms\t5000\ntid\tthread\tmain\tcpu_ms\truns\n1\tapp\t1\t0.2\t1\n"
        summary = idle_cpu.summarize([idle_cpu.parse(PAM, 0), idle_cpu.parse(quiet, 1), idle_cpu.parse(quiet, 2)])

        self.assertEqual(0.0, summary["threads"]["pool-6-thread-1"]["cpuMs"])
        self.assertEqual(1, summary["threads"]["(main thread)"]["runs"])
        self.assertAlmostEqual(100 * 0.2 / 5000, summary["median"]["cpuPercent"])
        self.assertAlmostEqual(0.2, summary["median"]["wakeupsPerSecond"])

    def test_rates_are_per_second_of_the_window(self) -> None:
        summary = idle_cpu.summarize([idle_cpu.parse(NATIVE, 0)])

        self.assertAlmostEqual(1000 * 24 / 5092.842352, summary["median"]["wakeupsPerSecond"])
        self.assertAlmostEqual(1000 * 2 / 5092.842352, summary["median"]["mainThreadWakeupsPerSecond"])

    def test_each_iteration_reports_its_own_rates(self) -> None:
        busy = "# window_ms\t2000\ntid\tthread\tmain\tcpu_ms\truns\n1\tapp\t1\t4\t6\n2\tRenderThread\t0\t1\t2\n"
        summary = idle_cpu.summarize([idle_cpu.parse(busy, 0), idle_cpu.parse(NATIVE, 1)])

        first = summary["iterations"][0]
        self.assertEqual(0, first["index"])
        self.assertAlmostEqual(5.0, first["cpuMs"])
        self.assertAlmostEqual(100 * 5 / 2000, first["cpuPercent"])
        self.assertAlmostEqual(1000 * 8 / 2000, first["wakeupsPerSecond"])
        self.assertAlmostEqual(1000 * 6 / 2000, first["mainThreadWakeupsPerSecond"])
        self.assertIn("5.00 / 4.0, ", idle_cpu.iteration_list(summary))

    def test_refuses_a_window_of_zero_length(self) -> None:
        with self.assertRaisesRegex(ValueError, "no idle window length"):
            idle_cpu.parse("# window_ms\t0\ntid\tthread\tmain\tcpu_ms\truns\n", 3)

    def test_refuses_the_same_iteration_twice(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            self.write(root / "a", 0, PAM)
            self.write(root / "b", 0, NATIVE)
            with self.assertRaisesRegex(ValueError, "two idleCpu-0-threads.tsv"):
                idle_cpu.iterations(root)

    def test_report_puts_the_busiest_threads_of_either_app_first(self) -> None:
        report = idle_cpu.markdown(
            idle_cpu.summarize([idle_cpu.parse(PAM, 0)]),
            idle_cpu.summarize([idle_cpu.parse(NATIVE, 0)]),
            top=2,
        )

        rows = [line for line in report.splitlines() if line.startswith("| `")]
        self.assertEqual(["binder:*_4", "pool-6-thread-1"], [row.split("`")[1] for row in rows])
        self.assertIn("| `binder:*_4` | 0.00 | 0 | 17.41 | 15 |", report)
        self.assertIn("| 3 more threads | | | | |", report)
        self.assertIn("| CPU time (ms, median) | 1.80 | 19.04 |", report)

    def test_refuses_files_without_a_window_or_with_another_layout(self) -> None:
        with self.assertRaisesRegex(ValueError, "no idle window length"):
            idle_cpu.parse("tid\tthread\tmain\tcpu_ms\truns\n", 3)
        with self.assertRaisesRegex(ValueError, "unexpected header"):
            idle_cpu.parse("# window_ms\t10\ntid\tthread\tcpu_ms\n", 3)
        with self.assertRaisesRegex(ValueError, "expected 5 columns"):
            idle_cpu.parse("# window_ms\t10\ntid\tthread\tmain\tcpu_ms\truns\n1\ta\t0\t1\n", 3)

    def test_refuses_a_report_directory_without_the_files(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaisesRegex(ValueError, "no idleCpu-"):
                idle_cpu.iterations(Path(directory))

    def test_command_line_writes_markdown_and_json(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for index in range(3):
                self.write(root / "pam", index, PAM)
                self.write(root / "native", index, NATIVE)
            subprocess.run(
                [
                    sys.executable, "-I", str(Path(idle_cpu.__file__)),
                    "--pam", str(root / "pam"), "--native", str(root / "native"),
                    "--output", str(root / "idle-cpu.md"), "--json", str(root / "idle-cpu.json"),
                ],
                check=True,
                capture_output=True,
            )

            payload = json.loads((root / "idle-cpu.json").read_text(encoding="utf-8"))
            self.assertEqual([0, 1, 2], [run["index"] for run in payload["pam"]["iterations"]])
            self.assertIn("## Idle CPU", (root / "idle-cpu.md").read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
