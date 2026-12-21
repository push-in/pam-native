from __future__ import annotations

import copy
import importlib.util
import json
import re
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
SPEC = importlib.util.spec_from_file_location("xcresult_metrics", HERE / "xcresult_metrics.py")
subject = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(subject)

CONTRACT = json.loads((HERE / "contract.json").read_text(encoding="utf-8"))
FIXTURE = json.loads((HERE / "fixtures" / "xcresulttool-metrics.json").read_text(encoding="utf-8"))


def scaled(document, factors):
    """A copy of the fixture with (test, display name) measurements scaled."""
    result = copy.deepcopy(document)
    for test in result:
        method = subject.method(test["testIdentifier"])
        for run in test["testRuns"]:
            for metric in run["metrics"]:
                factor = factors.get((method, metric["displayName"]), 1.0)
                metric["measurements"] = [value * factor for value in metric["measurements"]]
    return result


class ConvertTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.directory = Path(self.temporary.name)

    def tearDown(self):
        self.temporary.cleanup()

    def write(self, name, document):
        path = self.directory / name
        path.write_text(json.dumps(document), encoding="utf-8")
        return path

    def convert(self, *documents):
        files = [self.write(f"r{index}.json", document) for index, document in enumerate(documents)]
        return {entry["name"]: entry["metrics"] for entry in subject.convert(files, CONTRACT)["benchmarks"]}

    def test_maps_tests_to_scenarios_in_contract_units(self):
        report = self.convert(FIXTURE)
        self.assertEqual(
            {
                "ContractBenchmarkTests.coldStartup",
                "ContractBenchmarkTests.idleMemory",
                "ContractBenchmarkTests.propertyPatches",
                "ContractBenchmarkTests.virtualizedListScroll",
            },
            set(report),
        )
        startup = report["ContractBenchmarkTests.coldStartup"]
        # Seconds become milliseconds; the launch-to-content clock is the
        # contract's time to full display.
        self.assertAlmostEqual(408.5, startup["launchDurationMs"]["median"])
        self.assertAlmostEqual(1203.0, startup["timeToFullDisplayMs"]["median"])
        self.assertNotIn("clockMs", startup)
        self.assertAlmostEqual(3050.0, report["ContractBenchmarkTests.propertyPatches"]["clockMs"]["median"])
        self.assertEqual(61002.0, report["ContractBenchmarkTests.idleMemory"]["memoryPeakPhysicalKb"]["median"])
        scroll = report["ContractBenchmarkTests.virtualizedListScroll"]
        self.assertEqual(1.4, scroll["hitchTimeRatioMsPerS"]["median"])
        self.assertEqual(3.9, scroll["hitchTimeRatioMsPerS"]["maximum"])
        self.assertEqual([1.0, 0.0, 1.0, 2.0, 1.0], scroll["hitchCount"]["runs"])

    def test_p90_is_the_nearest_rank(self):
        startup = self.convert(FIXTURE)["ContractBenchmarkTests.coldStartup"]
        # 10 launches: the 9th smallest, not the slowest one.
        self.assertAlmostEqual(431.0, startup["launchDurationMs"]["P90"])
        self.assertAlmostEqual(470.0, startup["launchDurationMs"]["maximum"])
        self.assertEqual(300.0, subject.percentile([100.0, 200.0, 300.0], 0.9))

    def test_rounds_are_merged(self):
        report = self.convert(FIXTURE, FIXTURE)
        runs = report["ContractBenchmarkTests.coldStartup"]["launchDurationMs"]["runs"]
        self.assertEqual(20, len(runs))

    def test_unknown_metrics_are_kept_under_their_own_name(self):
        patches = self.convert(FIXTURE)["ContractBenchmarkTests.propertyPatches"]
        self.assertIn("cpuCyclesKC", patches)

    def test_refuses_a_scenario_that_did_not_run(self):
        document = [test for test in FIXTURE if subject.method(test["testIdentifier"]) != "testIdleMemory"]
        with self.assertRaisesRegex(ValueError, r"idleMemory\.memoryPeakPhysicalKb has 0 of 5 runs"):
            self.convert(document)

    def test_refuses_a_round_with_too_few_runs(self):
        short = copy.deepcopy(FIXTURE)
        short[0]["testRuns"][0]["metrics"][0]["measurements"] = [0.4, 0.4, 0.4]
        # Merged with a full round there are 13 launches: still refused per file.
        with self.assertRaisesRegex(ValueError, r"r1\.json: coldStartup\.launchDurationMs has 3 of 10 runs"):
            self.convert(FIXTURE, short)

    def test_refuses_a_scroll_without_the_frame_probe(self):
        document = copy.deepcopy(FIXTURE)
        for test in document:
            for run in test["testRuns"]:
                run["metrics"] = [m for m in run["metrics"] if "frame probe" not in m["displayName"]]
        with self.assertRaisesRegex(ValueError, "virtualizedListScroll.frameProbeHitchTimeRatioMsPerS has 0 of 5"):
            self.convert(document)

    def test_the_device_hitch_signposts_are_optional(self):
        # A simulator records only the scroll duration of the signposts.
        document = copy.deepcopy(FIXTURE)
        for test in document:
            for run in test["testRuns"]:
                run["metrics"] = [
                    m for m in run["metrics"]
                    if "frame probe" in m["displayName"] or not m["identifier"].startswith("com.apple.dt.XCTMetric_OSSignpost")
                    or m["displayName"].startswith("Duration")
                ]
        scroll = self.convert(document)["ContractBenchmarkTests.virtualizedListScroll"]
        self.assertNotIn("hitchTimeRatioMsPerS", scroll)
        self.assertEqual(2.1, scroll["frameProbeHitchTimeRatioMsPerS"]["median"])

    def test_reads_the_xcode_26_names_of_launch_and_scroll(self):
        # Names and identifiers as Xcode 26.6 recorded them on the CI runner
        # (pam-native#367, run 50432576595).
        cases = [
            ("Duration (ApplicationFirstFramePresentationResponsive)", "s",
             "com.apple.dt.XCTMetric_ApplicationLaunch-ApplicationFirstFramePresentationResponsive.duration",
             ("launchDurationMs", 1000.0)),
            ("Duration (Scroll_DraggingAndDeceleration)", "s",
             "com.apple.dt.XCTMetric_OSSignpost-Scroll_DraggingAndDeceleration.duration",
             ("scrollDurationMs", 1000.0)),
            ("Memory Peak Physical (showcase)", "kB",
             "com.apple.dt.XCTMetric_Memory-dev.pam.showcase.physical_peak", ("memoryPeakPhysicalKb", 1.0)),
            ("CPU Time (contract)", "s", "com.apple.dt.XCTMetric_CPU-dev.pam.bench.contract.time",
             ("cpuTimeMs", 1000.0)),
        ]
        for display, unit, identifier, expected in cases:
            with self.subTest(display=display):
                self.assertEqual(expected, subject.report_name(display, unit, identifier))

    def test_frame_probe_and_signposts_keep_their_own_columns(self):
        scroll = self.convert(FIXTURE)["ContractBenchmarkTests.virtualizedListScroll"]
        self.assertEqual([2.1, 0.0, 4.2, 2.1, 8.3], scroll["frameProbeHitchTimeRatioMsPerS"]["runs"])
        self.assertEqual(5, len(scroll["hitchTimeRatioMsPerS"]["runs"]))
        self.assertEqual([1.0, 0.0, 2.0, 1.0, 3.0], scroll["frameProbeHitchCount"]["runs"])
        self.assertEqual([1.0, 0.0, 1.0, 2.0, 1.0], scroll["hitchCount"]["runs"])
        self.assertEqual(33.3, scroll["frameProbeMaxDelayMs"]["maximum"])
        self.assertEqual(480.0, scroll["frameProbeFrameCount"]["maximum"])

    def per_test_files(self, document, round_name="r1"):
        """The CI layout: one xcresulttool file per test method and round."""
        return [
            self.write(f"pam-{round_name}-{subject.method(test['testIdentifier'])}.json", [test])
            for test in document
        ]

    def test_one_file_per_test_and_round_is_the_ci_layout(self):
        # scripts/ci-ios-native-baseline-benchmark.sh run writes
        # <app>-r<round>-<test>.json: a file only has its own test's metrics.
        files = self.per_test_files(FIXTURE, "r1") + self.per_test_files(FIXTURE, "r2")
        report = {entry["name"]: entry["metrics"] for entry in subject.convert(files, CONTRACT)["benchmarks"]}
        startup = report["ContractBenchmarkTests.coldStartup"]
        self.assertEqual(20, len(startup["launchDurationMs"]["runs"]))
        self.assertEqual(20, len(startup["timeToFullDisplayMs"]["runs"]))
        self.assertEqual(10, len(report["ContractBenchmarkTests.idleMemory"]["memoryPeakPhysicalKb"]["runs"]))

    def test_a_per_test_file_without_its_own_metric_is_refused(self):
        document = copy.deepcopy(FIXTURE)
        startup = next(test for test in document if subject.method(test["testIdentifier"]) == "testColdStartup")
        startup["testRuns"][0]["metrics"][0]["measurements"] = []
        with self.assertRaises(ValueError) as raised:
            subject.convert(self.per_test_files(document), CONTRACT)
        message = str(raised.exception)
        self.assertIn("pam-r1-testColdStartup.json: coldStartup.launchDurationMs has 0 of 10 runs (testColdStartup)", message)
        # Only the short metric: the other files carry their own metrics.
        self.assertEqual(1, message.count(" has "))
        # And what XCTest did record in that file, to read in the CI log.
        self.assertIn("pam-r1-testColdStartup.json: testColdStartup: 'Duration (AppLaunch)' [s]", message)
        self.assertIn("measurements=0 numeric=0", message)

    def test_a_qualified_display_name_keeps_its_contract_column(self):
        document = copy.deepcopy(FIXTURE)
        for test in document:
            for run in test["testRuns"]:
                for metric in run["metrics"]:
                    if metric["displayName"] in ("CPU Time", "Memory Peak Physical", "Duration (AppLaunch)"):
                        metric["displayName"] += " (dev.pam.showcase)"
        report = self.convert(document)
        self.assertAlmostEqual(408.5, report["ContractBenchmarkTests.coldStartup"]["launchDurationMs"]["median"])
        self.assertIn("cpuTimeMs", report["ContractBenchmarkTests.propertyPatches"])
        self.assertEqual(61002.0, report["ContractBenchmarkTests.idleMemory"]["memoryPeakPhysicalKb"]["median"])
        # The peak does not spill into the plain physical memory column.
        self.assertEqual(5, len(report["ContractBenchmarkTests.idleMemory"]["memoryPhysicalDeltaKb"]["runs"]))
        self.assertEqual(5, len(report["ContractBenchmarkTests.idleMemory"]["memoryPeakPhysicalKb"]["runs"]))

    def test_an_unknown_display_name_falls_back_to_the_identifier(self):
        document = copy.deepcopy(FIXTURE)
        for test in document:
            for run in test["testRuns"]:
                for metric in run["metrics"]:
                    if metric["identifier"].endswith("XCTMetric_CPU.time"):
                        metric["displayName"] = "Processor Time"
        self.assertIn("cpuTimeMs", self.convert(document)["ContractBenchmarkTests.propertyPatches"])
        self.assertEqual(("memoryPeakPhysicalKb", 1.0), subject.report_name(
            "Peak Memory", "kB", "com.apple.dt.XCTMetric_Memory-dev.pam.showcase.physical_peak"))
        self.assertEqual(("memoryPhysicalDeltaKb", 1.0), subject.report_name(
            "Memory", "kB", "com.apple.dt.XCTMetric_Memory.physical"))

    def test_booleans_are_not_runs(self):
        document = copy.deepcopy(FIXTURE)
        document[0]["testRuns"][0]["metrics"][0]["measurements"] = [True] * 10
        with self.assertRaisesRegex(ValueError, r"launchDurationMs has 0 of 10 runs"):
            self.convert(document)

    def test_describe_prints_every_recorded_metric(self):
        source = self.write("pam-r1-testIdleMemory.json", [
            test for test in FIXTURE if subject.method(test["testIdentifier"]) == "testIdleMemory"
        ])
        done = subprocess.run(
            [sys.executable, str(HERE / "xcresult_metrics.py"), "--describe", str(source)],
            capture_output=True, text=True,
        )
        self.assertEqual(0, done.returncode, done.stderr)
        lines = done.stdout.splitlines()
        self.assertEqual(2, len(lines))
        self.assertIn("testIdleMemory: 'Memory Peak Physical' [kB] com.apple.dt.XCTMetric_Memory.physical_peak", done.stdout)
        self.assertIn("measurements=5 numeric=5", lines[1])

    def test_refuses_a_known_metric_in_an_unknown_unit(self):
        document = copy.deepcopy(FIXTURE)
        document[0]["testRuns"][0]["metrics"][0]["unitOfMeasurement"] = "min"
        with self.assertRaisesRegex(ValueError, "Duration \\(AppLaunch\\).*'min'"):
            self.convert(document)

    def test_command_line_and_compare_render_the_ios_table(self):
        pam = self.write("pam.json", FIXTURE)
        # The UIKit app: half the launch time, and the patches mutant of the
        # card (usleep(50_000) in the counter handler: +1.5 s per 30 presses).
        native = self.write("native.json", scaled(FIXTURE, {
            ("testColdStartup", "Duration (AppLaunch)"): 0.5,
            ("testPropertyPatches", "Clock Monotonic Time"): 1.5,
        }))
        for name, source in (("pam-report.json", pam), ("native-report.json", native)):
            done = subprocess.run(
                [sys.executable, str(HERE / "xcresult_metrics.py"), str(source), "--output", str(self.directory / name)],
                capture_output=True, text=True,
            )
            self.assertEqual(0, done.returncode, done.stderr)
        output = self.directory / "comparison.md"
        done = subprocess.run(
            [
                sys.executable, str(ROOT / "benchmarks" / "mobile" / "compare.py"),
                "--contract", str(HERE / "contract.json"),
                "--pam", str(self.directory / "pam-report.json"),
                "--native", str(self.directory / "native-report.json"),
                "--output", str(output),
            ],
            capture_output=True, text=True,
        )
        self.assertEqual(0, done.returncode, done.stderr)
        table = output.read_text(encoding="utf-8")
        self.assertIn("| `coldStartup` | `launchDurationMs` | `median` | 408.500 | 204.250 | 2.00× |", table)
        self.assertIn("| `coldStartup` | `launchDurationMs` | `P90` | 431.000 | 215.500 | 2.00× |", table)
        self.assertIn("| `propertyPatches` | `clockMs` | `median` | 3050.000 | 4575.000 | 0.67× |", table)
        self.assertIn("| `idleMemory` | `memoryPeakPhysicalKb` | `median` |", table)
        self.assertIn("| `virtualizedListScroll` | `hitchTimeRatioMsPerS` | `median` |", table)
        # Only the contract's metrics and statistics.
        self.assertNotIn("cpuCyclesKC", table)
        self.assertNotIn("`minimum`", table)

    def test_command_line_fails_on_a_missing_scenario(self):
        document = [test for test in FIXTURE if subject.method(test["testIdentifier"]) != "testVirtualizedListScroll"]
        source = self.write("pam.json", document)
        done = subprocess.run(
            [sys.executable, str(HERE / "xcresult_metrics.py"), str(source), "--output", str(self.directory / "out.json")],
            capture_output=True, text=True,
        )
        self.assertEqual(1, done.returncode)
        self.assertIn("virtualizedListScroll.frameProbeHitchTimeRatioMsPerS has 0 of 5 runs", done.stderr)
        self.assertFalse((self.directory / "out.json").exists())


class ContractTests(unittest.TestCase):
    """The iOS contract, the UI tests and the script say the same thing."""

    swift = (HERE / "UITests" / "ContractBenchmarkTests.swift").read_text(encoding="utf-8")

    def constant(self, name):
        match = re.search(rf"static let {name}(?:: TimeInterval)? = ([0-9_]+)", self.swift)
        self.assertIsNotNone(match, name)
        return int(match.group(1).replace("_", ""))

    def test_scenarios_keep_the_mobile_contract_parameters(self):
        mobile = {
            scenario["id"]: scenario
            for scenario in json.loads((ROOT / "benchmarks" / "mobile" / "contract.json").read_text(encoding="utf-8"))["scenarios"]
        }
        for scenario in CONTRACT["scenarios"]:
            self.assertIn(scenario["id"], mobile)
            for key in ("iterations", "items", "operationsPerIteration", "idleAfterFirstFrameMs"):
                if key in scenario or key in mobile[scenario["id"]]:
                    self.assertEqual(mobile[scenario["id"]].get(key), scenario.get(key), f"{scenario['id']}.{key}")

    def test_ui_tests_run_the_contract_parameters(self):
        scenarios = {scenario["id"]: scenario for scenario in CONTRACT["scenarios"]}
        self.assertEqual(scenarios["coldStartup"]["iterations"], self.constant("startupIterations"))
        self.assertEqual(scenarios["propertyPatches"]["iterations"], self.constant("interactionIterations"))
        self.assertEqual(scenarios["virtualizedListScroll"]["iterations"], self.constant("interactionIterations"))
        self.assertEqual(scenarios["idleMemory"]["iterations"], self.constant("interactionIterations"))
        self.assertEqual(scenarios["propertyPatches"]["operationsPerIteration"], self.constant("patchesPerIteration"))
        self.assertEqual(scenarios["virtualizedListScroll"]["operationsPerIteration"], self.constant("scrollsPerIteration"))
        self.assertEqual(scenarios["idleMemory"]["idleAfterFirstFrameMs"], 1000 * self.constant("idleAfterFirstFrame"))

    def test_every_ui_test_is_a_contract_scenario_and_run_by_the_script(self):
        methods = set(re.findall(r"func (test\w+)\(\)", self.swift))
        self.assertEqual(set(subject.SCENARIOS), methods)
        self.assertEqual({scenario["id"] for scenario in CONTRACT["scenarios"]}, set(subject.SCENARIOS.values()))
        script = (ROOT / "scripts" / "ci-ios-native-baseline-benchmark.sh").read_text(encoding="utf-8")
        listed = re.search(r"^tests=\(([^)]*)\)$", script, re.M)
        self.assertIsNotNone(listed)
        self.assertEqual(sorted(methods), sorted(listed.group(1).split()))

    def test_targets_are_the_mobile_contract_targets(self):
        mobile = json.loads((ROOT / "benchmarks" / "mobile" / "contract.json").read_text(encoding="utf-8"))
        for key, value in CONTRACT["accessibilityTargets"].items():
            self.assertEqual(mobile["accessibilityTargets"][key], value)
            self.assertIn(f'"{value}"', self.swift)
        app = (HERE / "App" / "ContractApp.swift").read_text(encoding="utf-8")
        for value in [*CONTRACT["accessibilityTargets"].values(), "Open the technical lab"]:
            self.assertIn(f'accessibilityLabel = "{value}"', app)

    def test_frame_probe_measurements_map_to_their_columns(self):
        # FrameProbeMetric reports value(key, name, unit); the converter must
        # file each one under its frameProbe column, never a signpost one.
        reported = re.findall(r'value\("(\w+)", "([^"]+)", "([^"]+)"\)', self.swift)
        self.assertEqual(6, len(reported))
        probe = (HERE / "Probe" / "FrameProbe.m").read_text(encoding="utf-8")
        for key, name, unit in reported:
            self.assertIn(f'@"{key}"', probe)
            column, factor = subject.report_name(f"{name} (frame probe)", unit, f"dev.pam.bench.frameProbe.{key}")
            self.assertTrue(column.startswith("frameProbe"), column)
            self.assertEqual(1.0, factor)
        self.assertIn("frameProbeHitchTimeRatioMsPerS", {subject.report_name(f"{n} (frame probe)", u)[0] for _, n, u in reported})
        # The scroll test follows the list, so a swipe that missed it fails.
        self.assertIn('@"PAM_BENCH_FRAME_PROBE_SCROLL_LABEL"', probe)
        self.assertIn('"PAM_BENCH_FRAME_PROBE_SCROLL_LABEL"', self.swift)
        self.assertIn("FrameProbeMetric(app: app, scrolling: Self.largeList)", self.swift)
        for name in ("dev.pam.bench.frames.start", "dev.pam.bench.frames.stop"):
            self.assertIn(f'"{name}"', self.swift)
            self.assertIn(f'@"{name}"', probe)
        # Each iteration is a numbered window: the test names it in
        # "<output>.next", the probe answers in "<output>.<n>", and the test
        # waits for that answer when it stops, so no window spans two.
        self.assertIn('output.path + ".next"', self.swift)
        self.assertIn('[self.output stringByAppendingString:@".next"]', probe)
        self.assertIn("_ = Self.wait(for: result(number))", self.swift)
        self.assertIn('@"%@.%@", self.output, self.iteration', probe)
        # The flings drag between coordinates resolved before the measure:
        # an element query inside it snapshots the app's accessibility tree
        # on the app's main thread, in the measured window.
        scroll = self.swift[self.swift.index("func testVirtualizedListScroll"):self.swift.index("private func measureOptions")]
        block = scroll[scroll.index("measure("):]
        self.assertIn("from.press(forDuration:", block)
        self.assertNotIn("require(", block)
        self.assertNotIn("swipeUp", scroll)

    def test_counter_presses_tap_a_coordinate_resolved_before_the_measure(self):
        # Like the flings: an element tap resolves its query on every press,
        # in the measured window, so the patches tap a resolved coordinate.
        patches = self.swift[self.swift.index("func testPropertyPatches"):self.swift.index("func testVirtualizedListScroll")]
        block = patches[patches.index("measure("):]
        self.assertIn("center.tap()", block)
        self.assertNotIn("require(", block)
        self.assertNotIn("counter.tap()", patches)

    def test_the_script_injects_the_probe_only_through_the_ui_tests(self):
        script = (ROOT / "scripts" / "ci-ios-native-baseline-benchmark.sh").read_text(encoding="utf-8")
        self.assertIn("Probe/FrameProbe.m", script)
        for variable in ("TEST_RUNNER_PAM_BENCH_FRAME_PROBE_DYLIB", "TEST_RUNNER_PAM_BENCH_FRAME_PROBE_DIR"):
            self.assertIn(variable, script)
            self.assertIn(f'"{variable.removeprefix("TEST_RUNNER_")}"', self.swift)
        # Neither app's sources nor project know the probe.
        app = (HERE / "App" / "ContractApp.swift").read_text(encoding="utf-8")
        project = (HERE / "ContractBaseline.xcodeproj" / "project.pbxproj").read_text(encoding="utf-8")
        self.assertNotIn("FrameProbe", app + project)

    def test_the_native_app_does_not_import_pam(self):
        app = (HERE / "App" / "ContractApp.swift").read_text(encoding="utf-8")
        self.assertEqual(["UIKit"], re.findall(r"^import (\w+)", app, re.M))
        project = (HERE / "ContractBaseline.xcodeproj" / "project.pbxproj").read_text(encoding="utf-8")
        self.assertNotRegex(project, r"(?i)packageReferences|xcframework|PamNative")


if __name__ == "__main__":
    unittest.main()
