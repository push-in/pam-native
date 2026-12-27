from __future__ import annotations

import json
import math
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

import bootstrap
import frames
import startup

HERE = Path(__file__).parent
# Synthetic reports, 2 runs a side and 3 iterations of 10 frames per scenario:
# phpStateStream has identical iterations with PAM 1.20× (run 1) and 1.10×
# (run 2) native, chatStream iterations that differ, and keyboardOpen PAM
# 0.90× native with no frame over its deadline.
FIXTURES = HERE / "fixtures" / "frames"
PAM = [FIXTURES / "pam-run1", FIXTURES / "pam-run2"]
NATIVE = [FIXTURES / "native-run1", FIXTURES / "native-run2"]
CONTRACT = json.loads((HERE / "contract.json").read_text(encoding="utf-8"))


def row(rows: list[dict], scenario: str, metric: str, statistic: str) -> dict:
    return next(r for r in rows if (r["scenario"], r["metric"], r["statistic"]) == (scenario, metric, statistic))


class PercentileTest(unittest.TestCase):
    def test_it_is_the_androidx_percentile_of_every_frame_of_the_run(self) -> None:
        payload = json.loads((FIXTURES / "androidx-percentiles.json").read_text(encoding="utf-8"))
        for metric in ("frameDurationCpuMs", "frameOverrunMs"):
            raw = payload[metric]
            pooled = [value for iteration in raw["runs"] for value in iteration]
            self.assertEqual(len(pooled), 140)
            for percent in (50, 90, 95, 99):
                self.assertAlmostEqual(frames.percentile(pooled, percent), raw[f"P{percent}"], places=9)

    def test_it_interpolates_between_ranks(self) -> None:
        self.assertEqual(frames.percentile([4.0, 1.0, 3.0, 2.0], 50), 2.5)
        self.assertEqual(frames.percentile([1.0, 2.0, 3.0, 4.0, 5.0], 90), 4.6)
        self.assertEqual(frames.percentile([7.0], 99), 7.0)
        with self.assertRaises(ValueError):
            frames.percentile([], 50)


class VerdictTest(unittest.TestCase):
    def interval(self, low: float, high: float) -> bootstrap.RatioInterval:
        return bootstrap.RatioInterval((low + high) / 2, low, high, True)

    def test_the_interval_decides_the_frame_goal(self) -> None:
        self.assertEqual(frames.verdict(self.interval(0.90, 1.05)), "meets")
        self.assertEqual(frames.verdict(self.interval(1.051, 1.20)), "misses")
        self.assertEqual(frames.verdict(self.interval(1.00, 1.06)), "undecided, pool more runs")
        self.assertEqual(frames.verdict(self.interval(1.05, 1.06)), "undecided, pool more runs")
        self.assertEqual(frames.verdict(None), "no interval")

    def test_more_new_states_per_frame_than_native_is_not_a_miss(self) -> None:
        self.assertEqual(frames.floor_verdict(self.interval(0.95, 1.10)), "meets")
        self.assertEqual(frames.floor_verdict(self.interval(0.90, 0.949)), "misses")
        self.assertEqual(frames.floor_verdict(self.interval(0.94, 0.99)), "undecided, pool more runs")
        self.assertEqual(frames.floor_verdict(None), "no interval")


class ReportTest(unittest.TestCase):
    def setUp(self) -> None:
        self.markdown, self.payload = frames.report(PAM, NATIVE, CONTRACT)

    def test_paired_runs_give_the_geometric_mean_of_the_per_run_ratios(self) -> None:
        cpu = row(self.payload["frames"], "phpStateStream", "frameDurationCpuMs", "P99")
        self.assertEqual([round(value, 9) for value in cpu["ratios"]], [1.2, 1.1])
        self.assertAlmostEqual(cpu["ratio"], math.sqrt(1.2 * 1.1), places=12)
        # Identical iterations: every resample is the run itself.
        self.assertAlmostEqual(cpu["low"], cpu["ratio"], places=12)
        self.assertAlmostEqual(cpu["high"], cpu["ratio"], places=12)
        self.assertEqual(cpu["verdict"], "misses")
        self.assertTrue(self.payload["paired"])
        self.assertIn("| `phpStateStream` | `frameDurationCpuMs` | P99 | 1.20× | 1.10× | 1.15× | 1.15–1.15× | misses |", self.markdown)

    def test_a_run_is_compared_on_its_percentile_of_all_frames(self) -> None:
        # Run 1, P90 of 3 × [10 … 19]: rank 0.9 × 29 = 26.1 → 18.1; PAM is 1.2× that.
        p90 = row(self.payload["frames"], "phpStateStream", "frameDurationCpuMs", "P90")
        self.assertAlmostEqual(p90["native"][0], 18.1, places=9)
        self.assertAlmostEqual(p90["pam"][0], 21.72, places=9)

    def test_the_interval_is_the_same_on_every_run_of_the_report(self) -> None:
        chat = row(self.payload["frames"], "chatStream", "frameDurationCpuMs", "P99")
        # Pinned with the fixed seed: a change here changes every published interval.
        self.assertEqual(round(chat["ratio"], 4), 1.05)
        self.assertEqual(round(chat["low"], 4), 0.9469)
        self.assertEqual(round(chat["high"], 4), 1.102)
        self.assertLess(chat["low"], chat["ratio"])
        self.assertGreater(chat["high"], chat["ratio"])
        self.assertEqual(chat["verdict"], "undecided, pool more runs")
        self.assertEqual(frames.report(PAM, NATIVE, CONTRACT), (self.markdown, self.payload))

    def test_meets_when_the_whole_interval_is_within_five_percent(self) -> None:
        for statistic in ("P50", "P90", "P99"):
            keyboard = row(self.payload["frames"], "keyboardOpen", "frameDurationCpuMs", statistic)
            self.assertAlmostEqual(keyboard["ratio"], 0.9, places=9)
            self.assertEqual(keyboard["verdict"], "meets")

    def test_an_overrun_tail_on_time_has_no_ratio(self) -> None:
        overrun = row(self.payload["frames"], "keyboardOpen", "frameOverrunMs", "P99")
        self.assertEqual(overrun["ratios"], [None, None])
        self.assertIsNone(overrun["ratio"])
        self.assertEqual(overrun["verdict"], "no interval")
        self.assertIn("| `keyboardOpen` | `frameOverrunMs` | P99 | — | — | — | — | no interval |", self.markdown)

    def test_scenarios_missing_from_the_reports_are_left_out(self) -> None:
        scenarios = {r["scenario"] for r in self.payload["frames"]}
        self.assertEqual(scenarios, {"phpStateStream", "chatStream", "keyboardOpen"})
        order = [r["scenario"] for r in self.payload["frames"]]
        self.assertEqual(order, sorted(order, key=frames.SCENARIOS.index))

    def test_new_state_per_frame_is_pooled_too(self) -> None:
        (stream,) = self.payload["newStatePerFrame"]
        self.assertEqual(stream["scenario"], "phpStateStream")
        self.assertEqual(stream["pam"], [0.98, 0.98])
        self.assertEqual(stream["native"], [1.0, 1.0])
        self.assertAlmostEqual(stream["ratio"], 0.98, places=12)
        self.assertEqual(stream["verdict"], "meets")
        self.assertIn("| `phpStateStream` | 0.980 / 1.000 | 0.980 / 1.000 | 0.980× | 0.980–0.980× | meets |", self.markdown)

    def test_different_run_counts_pool_the_iterations(self) -> None:
        markdown, payload = frames.report(PAM, NATIVE[:1], CONTRACT)
        self.assertFalse(payload["paired"])
        cpu = row(payload["frames"], "phpStateStream", "frameDurationCpuMs", "P99")
        self.assertEqual(cpu["ratios"], [])
        self.assertIn("pooled iterations", markdown)
        self.assertNotIn("| r1 |", markdown)

    def test_reports_without_a_shared_frame_scenario_are_refused(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            empty = Path(temporary) / "benchmarkData.json"
            empty.write_text(json.dumps({"benchmarks": [{"name": "x.coldStartup", "metrics": {}}]}), encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "share no frame scenario"):
                frames.report([empty], [empty], CONTRACT)
            nothing = Path(temporary) / "nothing"
            nothing.mkdir()
            with self.assertRaisesRegex(ValueError, "No Macrobenchmark entries"):
                frames.load_run(nothing)

    def test_the_scenarios_are_frame_scenarios_of_the_contract(self) -> None:
        contract = {str(s["id"]): s for s in CONTRACT["scenarios"]}
        for scenario in frames.SCENARIOS:
            names = contract[scenario].get("metrics") or [contract[scenario]["metric"]]
            self.assertIn("frameOverrunMs", names)
        with self.assertRaisesRegex(ValueError, "no scenario"):
            frames.report(PAM, NATIVE, {"scenarios": [{"id": "phpStateStream"}]})


class CommandTest(unittest.TestCase):
    def test_it_writes_markdown_and_json(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            output = Path(temporary) / "out"
            command = [sys.executable, str(HERE / "frames.py"), "--output", str(output), "--pam", *map(str, PAM)]
            subprocess.run([*command, "--native", *map(str, NATIVE)], check=True, capture_output=True)
            markdown = (output / "frames.md").read_text(encoding="utf-8")
            payload = json.loads((output / "frames.json").read_text(encoding="utf-8"))
        self.assertTrue(markdown.startswith("# Frames: PAM Native ÷ platform native across runs"))
        self.assertEqual(payload["resamples"], 2000)
        self.assertEqual(len(payload["frames"]), 12)


class SharedBootstrapTest(unittest.TestCase):
    def test_startup_uses_the_shared_bootstrap(self) -> None:
        self.assertIs(startup.ratio_interval, bootstrap.ratio_interval)
        self.assertIs(startup.median, bootstrap.median)

    def test_a_statistic_that_is_not_positive_gives_no_interval(self) -> None:
        runs = [[[-1.0], [-2.0], [-3.0]]]
        self.assertIsNone(bootstrap.ratio_interval(runs, runs, statistic=lambda its: max(v for it in its for v in it)))

    def test_the_statistic_reads_whole_iterations(self) -> None:
        pam = [[[2.0, 4.0], [2.0, 4.0], [2.0, 4.0]]]
        native = [[[1.0, 2.0], [1.0, 2.0], [1.0, 2.0]]]
        interval = bootstrap.ratio_interval(pam, native, statistic=lambda its: max(v for it in its for v in it))
        self.assertEqual(interval, bootstrap.RatioInterval(2.0, 2.0, 2.0, True))


if __name__ == "__main__":
    unittest.main()
