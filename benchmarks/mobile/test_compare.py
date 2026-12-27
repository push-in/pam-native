from __future__ import annotations

import hashlib
import json
import os
import struct
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import compare
import evidence
import gate
import ota_bundle
import stages
import startup


class CompareReportsTest(unittest.TestCase):
    def test_evidence_manifest_rejects_changed_results_and_contracts(self) -> None:
        import tempfile

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            benchmark_root = root / "benchmarks" / "mobile"
            results = root / "results"
            benchmark_root.mkdir(parents=True)
            results.mkdir()
            (benchmark_root / "contract.json").write_text('{"version":1}\n')
            (benchmark_root / "budgets.json").write_text('{"version":1}\n')
            (results / "startup.json").write_text('{"median":412}\n')

            original_git_value = evidence.git_value
            evidence.git_value = lambda repository, *arguments: (
                "abc123" if arguments[-1] == "HEAD" else ""
            )
            try:
                manifest = evidence.create(
                    results,
                    evidence.EvidenceSuite.PAM_BASELINE,
                    benchmark_root,
                )
            finally:
                evidence.git_value = original_git_value

            self.assertEqual(manifest["schema_version"], 1)
            self.assertEqual(manifest["suite_id"], 1)
            self.assertEqual(len(manifest["inputs"]), 2)
            self.assertEqual(len(manifest["artifacts"]), 1)
            evidence.verify(
                results,
                evidence.EvidenceSuite.PAM_BASELINE,
                benchmark_root,
            )

            (results / "startup.json").write_text('{"median":999}\n')
            with self.assertRaisesRegex(ValueError, "artifacts do not match"):
                evidence.verify(
                    results,
                    evidence.EvidenceSuite.PAM_BASELINE,
                    benchmark_root,
                )

            (results / "startup.json").write_text('{"median":412}\n')
            (benchmark_root / "budgets.json").write_text('{"version":2}\n')
            with self.assertRaisesRegex(ValueError, "contract inputs do not match"):
                evidence.verify(
                    results,
                    evidence.EvidenceSuite.PAM_BASELINE,
                    benchmark_root,
                )

    def test_reads_scalar_summary_and_sampled_p50_metrics(self) -> None:
        values = compare.metrics(
            [
                {
                    "name": "dev.pam.Benchmark.virtualizedListScroll",
                    "metrics": {"frameCount": {"median": 16}},
                    "sampledMetrics": {
                        "frameOverrunMs": {"P50": 0.835, "P95": 23.48},
                    },
                },
            ],
        )

        self.assertEqual(values[("virtualizedListScroll", "frameCount", "median")], 16)
        self.assertEqual(values[("virtualizedListScroll", "frameOverrunMs", "P50")], 0.835)
        self.assertEqual(values[("virtualizedListScroll", "frameOverrunMs", "P95")], 23.48)

    def test_renders_only_shared_scenario_metrics(self) -> None:
        pam = {
            ("coldStartup", "timeToFullDisplayMs", "median"): 400.0,
            ("propertyPatches", "frameOverrunMs", "P95"): -3.0,
            ("pamOnly", "frameCount", "median"): 1.0,
        }
        react = {
            ("coldStartup", "timeToFullDisplayMs", "median"): 800.0,
            ("propertyPatches", "frameOverrunMs", "P95"): -1.0,
            ("reactOnly", "frameCount", "median"): 1.0,
        }

        report = compare.render(pam, react)

        self.assertIn("2.00×", report)
        self.assertIn("`P95` | -3.000 | -1.000 | —", report)
        self.assertNotIn("pamOnly", report)
        self.assertNotIn("reactOnly", report)

    def test_rejects_reports_that_omit_contract_metrics(self) -> None:
        contract = {
            "scenarios": [
                {
                    "id": "coldStartup",
                    "metric": "timeToFullDisplayMs",
                },
                {
                    "id": "propertyPatches",
                    "metrics": ["frameOverrunMs", "memoryRssAnonLastKb"],
                },
            ],
        }
        pam = {
            ("coldStartup", "timeToFullDisplayMs", "median"): 400.0,
            ("propertyPatches", "frameOverrunMs", "P95"): 1.0,
            ("propertyPatches", "memoryRssAnonLastKb", "median"): 45_000.0,
        }
        react = {
            ("coldStartup", "timeToFullDisplayMs", "median"): 500.0,
            ("propertyPatches", "frameOverrunMs", "P95"): 2.0,
        }

        with self.assertRaisesRegex(
            ValueError,
            "React Native report is missing contract metrics: propertyPatches.memoryRssAnonLastKb",
        ):
            compare.validate_contract(pam, react, contract)

    def test_performance_gate_checks_tail_percentiles_and_missing_metrics(self) -> None:
        entries = [
            {
                "name": "dev.pam.Benchmark.virtualizedListScroll",
                "sampledMetrics": {
                    "frameOverrunMs": {"P50": 1.0, "P95": 24.0, "P99": 70.0},
                },
            },
        ]
        values = gate.measurements(entries)
        contract = {
            "budgets": [
                {
                    "scenario": "virtualizedListScroll",
                    "metric": "frameOverrunMs",
                    "statistic": "P95",
                    "maximum": 35.0,
                },
                {
                    "scenario": "virtualizedListScroll",
                    "metric": "frameOverrunMs",
                    "statistic": "P99",
                    "maximum": 60.0,
                },
                {
                    "scenario": "coldStartup",
                    "metric": "timeToFullDisplayMs",
                    "statistic": "median",
                    "maximum": 550.0,
                },
            ],
        }

        failures = gate.evaluate(values, contract)

        self.assertIn(
            "virtualizedListScroll.frameOverrunMs.P99=70.000 exceeds 60.000",
            failures,
        )
        self.assertIn("missing coldStartup.timeToFullDisplayMs.median", failures)

    def test_renders_a_shared_four_framework_matrix(self) -> None:
        key = ("coldStartup", "timeToFullDisplayMs", "median")
        report = compare.render_matrix(
            {
                "PAM Native": {key: 300.0},
                "React Native": {key: 600.0},
                "Flutter": {key: 450.0},
                "Platform native": {key: 250.0},
            },
        )
        self.assertIn("PAM Native framework matrix", report)
        self.assertIn("300.000 | 600.000 | 450.000 | 250.000", report)

    CONTRACT = Path(__file__).resolve().parent / "contract.json"
    BUDGETS = Path(__file__).resolve().parent / "budgets.json"
    ANDROIDX = Path(__file__).resolve().parent / "fixtures" / "androidx-macrobenchmark-1.4.1.json"

    def contract(self) -> dict:
        import json

        return json.loads(self.CONTRACT.read_text(encoding="utf-8"))

    def full_report(self, *, pam: bool) -> dict[tuple[str, str, str], float]:
        values: dict[tuple[str, str, str], float] = {}
        for scenario, metric in compare.required_metrics(self.contract(), pam=pam):
            values[(scenario, metric, "median")] = 10.0
        if pam:
            for scenario, floors in compare.pam_minimums(self.contract()).items():
                for metric, floor in floors.items():
                    values[(scenario, metric, "median")] = floor
                    values[(scenario, metric, "minimum")] = floor
        return values

    def test_contract_names_match_what_androidx_reports(self) -> None:
        # Real AndroidX 1.4.1 output (CI emulator): the contract used to ask for
        # memoryRssKb and PamNative.decodeMs, which no report ever contains.
        values = compare.metrics(compare.reports(self.ANDROIDX))
        available = {(scenario, metric) for scenario, metric, _ in values}
        measured = {"coldStartup", "propertyPatches", "virtualizedListScroll"}
        required = {
            key for key in compare.required_metrics(self.contract(), pam=True)
            if key[0] in measured
        }

        self.assertTrue(required)
        self.assertEqual(set(), required - available)

    def test_every_budget_names_a_contract_metric(self) -> None:
        import json

        budgets = json.loads(self.BUDGETS.read_text(encoding="utf-8"))["budgets"]
        required = compare.required_metrics(self.contract(), pam=True)

        for budget in budgets:
            self.assertIn((budget["scenario"], budget["metric"]), required)

    def test_contract_lists_the_phase_zero_scenarios(self) -> None:
        self.assertEqual(
            [
                "coldStartup",
                "propertyPatches",
                "virtualizedListScroll",
                "phpStateStream",
                "phpStateStreamBare",
                "listWithImages",
                "keyboardOpen",
                "animation",
                "chatStream",
                "idleMemory",
                "idleCpu",
            ],
            compare.contract_scenarios(self.contract()),
        )

    def test_refuses_a_native_report_without_the_php_state_stream(self) -> None:
        native = {
            key: value for key, value in self.full_report(pam=False).items()
            if key[0] != "phpStateStream"
        }

        with self.assertRaisesRegex(
            ValueError,
            "Platform native report is missing contract scenarios: phpStateStream",
        ):
            compare.validate_report("Platform native", native, self.contract())

    def test_only_pam_reports_must_carry_pam_trace_sections(self) -> None:
        compare.validate_report("Platform native", self.full_report(pam=False), self.contract())

        with self.assertRaisesRegex(ValueError, "PamNative.decodeSumMs"):
            compare.validate_report(
                "Pam Native", self.full_report(pam=False), self.contract(), pam=True,
            )

    def property_patches_report(self, decode: float, mount: float) -> dict[tuple[str, str, str], float]:
        import copy
        import json

        payload = json.loads(self.ANDROIDX.read_text(encoding="utf-8"))
        entries = copy.deepcopy(payload["benchmarks"])
        for entry in entries:
            if entry["name"] == "propertyPatches":
                for metric, value in (("PamNative.decodeCount", decode), ("PamNative.mountCount", mount)):
                    entry["metrics"][metric] = {"minimum": value, "maximum": value + 2, "median": value + 1}
        return compare.metrics(entries)

    def property_patches_contract(self) -> dict:
        return {
            "scenarios": [
                scenario for scenario in self.contract()["scenarios"]
                if scenario["id"] == "propertyPatches"
            ],
        }

    def test_refuses_pam_reports_whose_patches_never_reached_the_screen(self) -> None:
        # The CI emulator report as it was: the counter screen never rendered
        # again, so every iteration decoded and mounted nothing.
        values = compare.metrics(compare.reports(self.ANDROIDX))

        with self.assertRaisesRegex(
            ValueError,
            "iterations without the PHP patches the scenario makes: "
            r"propertyPatches.PamNative.decodeCount=0 \(at least 30\), "
            r"propertyPatches.PamNative.mountCount=0 \(at least 1\)",
        ):
            compare.validate_report("Pam Native", values, self.property_patches_contract(), pam=True)

    def test_refuses_a_single_iteration_with_too_few_decoded_patches(self) -> None:
        with self.assertRaisesRegex(ValueError, r"PamNative.decodeCount=29 \(at least 30\)"):
            compare.validate_report(
                "Pam Native",
                self.property_patches_report(decode=29.0, mount=12.0),
                self.property_patches_contract(),
                pam=True,
            )

    def test_accepts_pam_reports_that_decode_every_patch(self) -> None:
        compare.validate_report(
            "Pam Native",
            self.property_patches_report(decode=30.0, mount=1.0),
            self.property_patches_contract(),
            pam=True,
        )

    def test_count_floors_apply_to_pam_reports_only(self) -> None:
        values = compare.metrics(compare.reports(self.ANDROIDX))
        compare.validate_report("Platform native", values, self.property_patches_contract())

    def test_refuses_count_metrics_without_a_per_iteration_minimum(self) -> None:
        values = {
            key: value for key, value in self.property_patches_report(decode=30.0, mount=1.0).items()
            if not (key[1] == "PamNative.mountCount" and key[2] == "minimum")
        }

        with self.assertRaisesRegex(ValueError, r"PamNative.mountCount=missing \(at least 1\)"):
            compare.validate_report("Pam Native", values, self.property_patches_contract(), pam=True)

    def test_minimum_falls_back_to_the_smallest_run(self) -> None:
        self.assertEqual(3.0, compare.statistic({"runs": [31.0, 3.0, 30.0]}, "minimum"))

    def test_performance_gate_floors_the_trace_section_counts(self) -> None:
        import json

        budgets = json.loads(self.BUDGETS.read_text(encoding="utf-8"))
        failures = gate.evaluate(gate.measurements(compare.reports(self.ANDROIDX)), budgets)

        self.assertIn("propertyPatches.PamNative.decodeCount.minimum=0.000 is below 30.000", failures)
        self.assertIn("propertyPatches.PamNative.mountCount.minimum=0.000 is below 1.000", failures)

    def test_budget_floors_match_the_contract(self) -> None:
        import json

        budgets = json.loads(self.BUDGETS.read_text(encoding="utf-8"))["budgets"]
        floors = {
            (budget["scenario"], budget["metric"]): budget["minimum"]
            for budget in budgets
            if "minimum" in budget
        }
        expected = {
            (scenario, metric): floor
            for scenario, metrics in compare.pam_minimums(self.contract()).items()
            for metric, floor in metrics.items()
        }

        self.assertEqual(expected, floors)
        self.assertTrue(all(budget["statistic"] == "minimum" for budget in budgets if "minimum" in budget))

    def test_janky_frames_count_frames_with_a_positive_overrun(self) -> None:
        values = compare.metrics(
            [
                {
                    "name": "phpStateStream",
                    "sampledMetrics": {
                        "frameOverrunMs": {
                            "P50": -1.0,
                            "runs": [[-4.0, 2.0, -1.0], [0.0, 30.0, -2.0, -3.0, 1.0]],
                        },
                    },
                },
            ],
        )

        self.assertEqual(values[("phpStateStream", "jankyFrames", "percent")], 37.5)

    def test_renders_pam_against_platform_native_in_contract_order(self) -> None:
        pam = self.full_report(pam=True)
        native = self.full_report(pam=False)
        pam[("coldStartup", "timeToFullDisplayMs", "median")] = 900.0
        native[("coldStartup", "timeToFullDisplayMs", "median")] = 300.0
        pam[("phpStateStream", "jankyFrames", "percent")] = 12.5
        native[("phpStateStream", "jankyFrames", "percent")] = 2.5
        pam[("virtualizedListScroll", "frameOverrunMs", "P50")] = 3.0
        native[("virtualizedListScroll", "frameOverrunMs", "P50")] = -2.0
        # Real reports also carry the lowest iteration (for pamMinimums).
        pam[("coldStartup", "timeToFullDisplayMs", "minimum")] = 800.0
        native[("coldStartup", "timeToFullDisplayMs", "minimum")] = 250.0

        report = compare.render_native(pam, native, self.contract())

        self.assertIn("| `coldStartup` | `timeToFullDisplayMs` | `median` | 900.000 | 300.000 | 3.00× |", report)
        self.assertIn("| `phpStateStream` | `jankyFrames` | `percent` | 12.500 | 2.500 | 5.00× |", report)
        self.assertIn("`P50` | 3.000 | -2.000 | — |", report)
        self.assertNotIn("PamNative.decodeSumMs", report)
        self.assertNotIn("`minimum`", report)
        rows = [line.split("`")[1] for line in report.splitlines() if line.startswith("| `")]
        self.assertEqual(rows.index("coldStartup"), 0)
        self.assertLess(rows.index("phpStateStream"), rows.index("idleMemory"))

    def test_optional_metrics_are_compared_only_when_both_reports_have_them(self) -> None:
        contract = {
            "scenarios": [
                {"id": "virtualizedListScroll", "metrics": ["cpuTimeMs"], "optionalMetrics": ["hitchTimeRatioMsPerS"]},
            ],
            "statistics": ["median"],
        }
        pam = {("virtualizedListScroll", "cpuTimeMs", "median"): 200.0}
        native = {("virtualizedListScroll", "cpuTimeMs", "median"): 100.0}
        compare.validate_contract(pam, native, contract)
        self.assertNotIn("hitchTimeRatioMsPerS", compare.render_native(pam, native, contract))

        pam[("virtualizedListScroll", "hitchTimeRatioMsPerS", "median")] = 6.0
        self.assertNotIn("hitchTimeRatioMsPerS", compare.render_native(pam, native, contract))
        native[("virtualizedListScroll", "hitchTimeRatioMsPerS", "median")] = 2.0
        self.assertIn(
            "| `virtualizedListScroll` | `hitchTimeRatioMsPerS` | `median` | 6.000 | 2.000 | 3.00× |",
            compare.render_native(pam, native, contract),
        )

    @staticmethod
    def write_report(directory: Path, values: dict[tuple[str, str, str], object]) -> None:
        entries: dict[str, dict] = {}
        for (scenario, metric, summary), value in values.items():
            entries.setdefault(scenario, {"name": scenario, "metrics": {}})
            entries[scenario]["metrics"].setdefault(metric, {})[summary] = value
        directory.mkdir()
        (directory / "benchmarkData.json").write_text(
            json.dumps({"benchmarks": list(entries.values())}),
        )

    def test_command_line_compares_against_native_without_react_native(self) -> None:
        import json
        import subprocess
        import tempfile

        write = self.write_report

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            write(root / "pam", self.full_report(pam=True))
            write(root / "native", self.full_report(pam=False))
            script = Path(compare.__file__)
            run = subprocess.run(
                [sys.executable, str(script), "--pam", str(root / "pam"),
                 "--native", str(root / "native"), "--output", str(root / "out.md")],
                capture_output=True, text=True, check=False,
            )
            self.assertEqual(run.returncode, 0, run.stderr)
            output = (root / "out.md").read_text()
            self.assertIn("Pam Native vs platform native", output)
            self.assertIn("## `phpStateStream` per iteration", output)
            self.assertIn("## `phpStateStreamBare` per iteration", output)

            (root / "native" / "benchmarkData.json").write_text(json.dumps({"benchmarks": [
                {"name": "coldStartup", "metrics": {"timeToFullDisplayMs": {"median": 1.0}}},
            ]}))
            refused = subprocess.run(
                [sys.executable, str(script), "--pam", str(root / "pam"),
                 "--native", str(root / "native"), "--output", str(root / "refused.md")],
                capture_output=True, text=True, check=False,
            )
            self.assertNotEqual(refused.returncode, 0)
            self.assertIn("missing contract scenarios", refused.stderr)
            self.assertFalse((root / "refused.md").exists())

    def test_stream_section_puts_produced_states_beside_frames_drawn(self) -> None:
        import json
        import tempfile

        # Run 49387488879: the producers' counters exceed what frames showed.
        pam_entries = [{"name": "phpStateStream", "metrics": {
            "frameCount": {"runs": [194.0, 174.0, 175.0, 173.0, 181.0]},
            "PamNative.mountCount": {"runs": [91.0, 95.0, 92.0, 94.0, 95.0]},
        }}]
        native_entries = [{"name": "phpStateStream", "metrics": {
            "frameCount": {"runs": [177.0, 181.0, 182.0, 196.0, 186.0]},
            "PamNative.mountCount": {"runs": [0.0, 0.0, 0.0, 0.0, 0.0]},
        }}]
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            for name, updates in (("pam", [109, 115, 113, 110, 113]), ("native", [374, 372, 397, 395, 406])):
                device = root / name / "benchmark" / "connected" / "emulator-5554 - 14"
                device.mkdir(parents=True)
                (device / "phpStateStream-updates.json").write_text(json.dumps({"updates": updates}))
            (root / "empty").mkdir()

            section = compare.render_stream(root / "pam", root / "native", pam_entries, native_entries)
            missing = compare.render_stream(root / "empty", root / "empty", [], [])

        self.assertIn(
            "| state changes produced (8 ms ticks completed) | 109, 115, 113, 110, 113 | 374, 372, 397, 395, 406 |",
            section,
        )
        self.assertIn("| frames drawn (`frameCount`) | 194, 174, 175, 173, 181 | 177, 181, 182, 196, 186 |", section)
        self.assertIn("| screen patches applied (`PamNative.mountCount`) | 91, 95, 92, 94, 95 | — |", section)
        self.assertNotIn("applied per iteration", section)
        self.assertEqual(missing.count("missing"), 11)
        self.assertNotIn("PAM ÷ native", missing)

    def test_stream_section_compares_the_frames_that_showed_a_new_state(self) -> None:
        import tempfile

        # Board #1057: StreamStateFramesMetric in both apps (run 51049440407
        # for PAM Native, from its traces; the native values are made up).
        pam_entries = [{"name": "phpStateStream", "metrics": {
            "streamFrames": {"runs": [183.0, 182.0, 192.0, 198.0, 196.0]},
            "streamNewStateFrames": {"runs": [172.0, 173.0, 174.0, 187.0, 183.0]},
            "streamNewStatePerFrame": {"runs": [0.93989, 0.95055, 0.90625, 0.94444, 0.93367]},
        }}]
        native_entries = [{"name": "phpStateStream", "metrics": {
            "streamFrames": {"runs": [170.0, 180.0, 175.0, 190.0, 185.0]},
            "streamNewStateFrames": {"runs": [170.0, 179.0, 175.0, 188.0, 185.0]},
            "streamNewStatePerFrame": {"runs": [1.0, 0.99444, 1.0, 0.98947, 1.0]},
        }}]
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            section = compare.render_stream(root, root, pam_entries, native_entries)
            pam_only = compare.render_stream(root, root, pam_entries, [])

        self.assertIn("| frames of the stream (`streamFrames`) | 183, 182, 192, 198, 196 | 170, 180, 175, 190, 185 |", section)
        self.assertIn(
            "| frames with a new state (`streamNewStateFrames`) | 172, 173, 174, 187, 183 | 170, 179, 175, 188, 185 |",
            section,
        )
        self.assertIn(
            "| new state per frame (`streamNewStatePerFrame`) | 0.940, 0.951, 0.906, 0.944, 0.934 "
            "| 1.000, 0.994, 1.000, 0.989, 1.000 |",
            section,
        )
        self.assertIn("New state per frame, median: PAM Native 0.940, native 1.000, PAM ÷ native 0.94×", section)
        self.assertIn("| new state per frame (`streamNewStatePerFrame`) | 0.940, 0.951, 0.906, 0.944, 0.934 | missing |", pam_only)
        self.assertNotIn("PAM ÷ native", pam_only)

    # Board #1313: streamNewStatePerFrame per iteration, 4 vCPUs. After
    # pam-native#462, run 52044129209 (phpStateStreamBare) has the lowest
    # PAM ÷ native of six runs; run 52014277976 (phpStateStream) is the main
    # before it, with the commit deferral of board #1290.
    AFTER_FIX = ([0.989, 0.989, 0.985, 0.990, 0.985], [0.994, 1.0, 1.0, 1.0, 1.0])
    DEFERRED_COMMITS = ([0.902, 0.963, 0.988, 0.969, 0.975], [0.988, 1.0, 0.994, 0.994, 0.994])

    @staticmethod
    def per_frame_entries(scenario: str, runs: list[float]) -> list[dict]:
        return [{"name": scenario, "metrics": {"streamNewStatePerFrame": {"runs": runs}}}]

    def test_new_state_floor_passes_the_streams_after_the_commit_fix(self) -> None:
        pam, native = self.AFTER_FIX

        self.assertEqual(compare.new_state_medians(
            self.per_frame_entries("phpStateStreamBare", pam),
            self.per_frame_entries("phpStateStreamBare", native),
            "phpStateStreamBare",
        ), (0.989, 1.0))
        self.assertEqual([], compare.new_state_failures(
            self.per_frame_entries("phpStateStreamBare", pam),
            self.per_frame_entries("phpStateStreamBare", native),
            ["phpStateStreamBare"],
        ))

    def test_new_state_floor_fails_deferred_commits_and_fewer_new_states(self) -> None:
        pam, native = self.DEFERRED_COMMITS
        deferred = compare.new_state_failures(
            self.per_frame_entries("phpStateStream", pam),
            self.per_frame_entries("phpStateStream", native),
            ["phpStateStream"],
        )
        # Board #1057's PAM Native runs against a native app at 1.00.
        fewer = compare.new_state_failures(
            self.per_frame_entries("phpStateStream", [0.93989, 0.95055, 0.90625, 0.94444, 0.93367]),
            self.per_frame_entries("phpStateStream", [1.0, 0.99444, 1.0, 0.98947, 1.0]),
            ["phpStateStream"],
        )

        self.assertEqual([
            "`phpStateStream`: new state per frame, median, PAM Native 0.969 ÷ native 0.994 = 0.975×, "
            "below the 0.98× floor.",
        ], deferred)
        self.assertEqual(1, len(fewer))
        self.assertIn("= 0.940×", fewer[0])

    def test_new_state_floor_compares_with_the_native_app_not_with_one(self) -> None:
        # Both apps drop on a slow runner: PAM Native 0.960 against 0.970 is 0.990×.
        self.assertEqual([], compare.new_state_failures(
            self.per_frame_entries("phpStateStream", [0.96, 0.96, 0.96]),
            self.per_frame_entries("phpStateStream", [0.97, 0.97, 0.97]),
            ["phpStateStream"],
        ))

    def test_new_state_floor_fails_a_stream_it_cannot_read(self) -> None:
        pam, native = self.AFTER_FIX

        failures = compare.new_state_failures(
            self.per_frame_entries("phpStateStream", pam),
            [{"name": "phpStateStream", "metrics": {"streamFrames": {"runs": [180.0]}}}],
            ["phpStateStream", "phpStateStreamBare"],
        )

        self.assertEqual([
            "`phpStateStream`: no `streamNewStatePerFrame` iterations in both reports to check.",
            "`phpStateStreamBare`: no `streamNewStatePerFrame` iterations in both reports to check.",
        ], failures)

    def test_command_line_writes_the_report_then_fails_below_the_new_state_floor(self) -> None:
        import subprocess
        import tempfile

        def run(root: Path, pam_runs: list[float], native_runs: list[float], *flags: str) -> subprocess.CompletedProcess:
            for name, report, runs in (
                ("pam", self.full_report(pam=True), pam_runs),
                ("native", self.full_report(pam=False), native_runs),
            ):
                for scenario in compare.STREAMS:
                    report[(scenario, "streamNewStatePerFrame", "runs")] = runs
                self.write_report(root / name, report)
            return subprocess.run(
                [sys.executable, str(Path(compare.__file__)), "--pam", str(root / "pam"),
                 "--native", str(root / "native"), "--output", str(root / "out.md"), *flags],
                capture_output=True, text=True, check=False,
            )

        with tempfile.TemporaryDirectory() as first, tempfile.TemporaryDirectory() as second, \
                tempfile.TemporaryDirectory() as third:
            met = run(Path(first), *self.AFTER_FIX, "--fail-below-new-state-ratio")
            missed = run(Path(second), *self.DEFERRED_COMMITS, "--fail-below-new-state-ratio")
            missed_report = (Path(second) / "out.md").read_text()
            reported = run(Path(third), *self.DEFERRED_COMMITS)

        self.assertEqual(met.returncode, 0, met.stderr)
        self.assertIn("at or above 0.98× in phpStateStream, phpStateStreamBare", met.stdout)
        self.assertEqual(missed.returncode, compare.GOAL_MISSED, missed.stderr)
        self.assertIn("- `phpStateStream`: new state per frame, median, PAM Native 0.969", missed.stderr)
        self.assertIn("- `phpStateStreamBare`:", missed.stderr)
        self.assertIn("New state per frame, median: PAM Native 0.969, native 0.994", missed_report)
        self.assertEqual(reported.returncode, 0, reported.stderr)




class StreamStagesTest(unittest.TestCase):
    """benchmarks/mobile/stages.py: the per-update stage table of board #730."""

    FIXTURE = Path(__file__).resolve().parent / "fixtures" / "stream-stages.json"

    def test_pools_the_samples_of_every_iteration_by_stage(self) -> None:
        pooled = stages.collect([self.FIXTURE])

        self.assertEqual(["phpStateStream", "phpStateStreamBare"], sorted(pooled))
        self.assertEqual([10.0, 12.0, 30.0, 11.0, 13.0], pooled["phpStateStream"]["timerMs"])
        self.assertEqual([92.0, 95.0], pooled["phpStateStream"]["php.resultCount"])
        self.assertNotIn("frameOverrunMs", pooled["phpStateStream"])

    def test_pools_the_runs_given(self) -> None:
        pooled = stages.collect([self.FIXTURE, self.FIXTURE])

        self.assertEqual(10, len(pooled["phpStateStream"]["timerMs"]))

    def test_renders_median_p95_and_mean_of_each_stage(self) -> None:
        report = stages.render(stages.collect([self.FIXTURE]))

        self.assertIn(
            "| `timer` | timers | timer armed by PHP until it fires (up to 8 ms asked) | 12.00 | 30.00 | 15.20 | 5 |",
            report,
        )
        self.assertIn("| `queue.result` | worker | timer result waiting for the PHP worker | 24.00 | 40.00 | 26.20 | 5 |", report)
        self.assertIn("| **interval** | — | one handled update to the next | 37.00 | 70.00 | 42.60 | 5 |", report)
        # php.flush 38.00 minus detect 2.20, render 9.80, encode 15.20, commit 3.40, decode 1.20.
        self.assertIn("↳ `php.flush` minus its parts (mean) | — | — | 6.20 |", report)
        self.assertIn("`php.result` 92, `php.flush` 90, `engine.commit` 90, `mount` 60", report)
        self.assertLess(report.index("## `phpStateStream`"), report.index("## `phpStateStreamBare`"))

    def test_tick_loop_stages_add_up_to_the_interval(self) -> None:
        pooled = stages.collect([self.FIXTURE])

        measured, total, ratio = stages.loop_check(pooled["phpStateStream"])
        self.assertAlmostEqual(42.6, measured)
        self.assertAlmostEqual(42.6, total)
        self.assertIn("(1.00×, within ±15%)", stages.render(pooled))

    def test_flags_a_tick_loop_that_does_not_add_up(self) -> None:
        pooled = stages.collect([self.FIXTURE])
        pooled["phpStateStream"]["queue.resultMs"] = [1.0]

        self.assertIn("**outside** ±15%", stages.render(pooled))

    def test_refuses_a_report_without_a_loop_stage(self) -> None:
        pooled = stages.collect([self.FIXTURE])
        del pooled["phpStateStream"]["timerMs"]

        with self.assertRaisesRegex(ValueError, "Stage samples missing: timer"):
            stages.render(pooled)

    def test_refuses_reports_without_stage_metrics(self) -> None:
        # The platform-native app has no PamNative sections.
        with self.assertRaisesRegex(ValueError, "No phpStateStream stage metrics"):
            stages.render(stages.collect([self.FIXTURE.with_name("androidx-macrobenchmark-1.4.1.json")]))

    def test_renders_running_and_runnable_time_of_each_thread(self) -> None:
        report = stages.render(stages.collect([self.FIXTURE]))

        self.assertIn("median 5000 ms per iteration", report)
        self.assertIn("| PHP worker | 900 ms | 1200 ms | 18% | 24% |", report)
        self.assertIn("| RenderThread | 2800 ms | 1400 ms | 56% | 28% |", report)
        self.assertIn("| pam-timers | 40 ms | 5 ms | 1% | 0% |", report)
        self.assertIn("inside `Choreographer#doFrame` for 4250 ms (85%) of the stream", report)

    def test_nearest_rank_percentiles(self) -> None:
        values = [float(value) for value in range(1, 21)]

        self.assertEqual(10.0, stages.percentile(values, 0.5))
        self.assertEqual(19.0, stages.percentile(values, 0.95))
        self.assertEqual(7.0, stages.percentile([7.0], 0.95))


class ColdStartStagesTest(unittest.TestCase):
    """benchmarks/mobile/startup.py: the cold-start path of board #731."""

    # One iteration (ms from the launch intent): (stage, started at, duration).
    ITERATION = (
        ("ActivityThreadMain", 60, 30),
        ("bindApplication", 100, 40),
        ("bundleInstall", 105, 300),
        ("activityStart", 160, 200),
        ("activityResume", 400, 20),
        ("onCreate", 170, 120),
        ("library", 190, 50),
        ("bundleResolve", 240, 170),
        ("awaitBundle", 250, 160),
        ("runtime", 410, 20),
        ("php", 430, 200),
        ("entry", 635, 900),
        ("php.flush", 1500, 30),
        ("php.render", 1505, 20),
        ("engine.commit", 1528, 1),
        ("decode", 1529, 1),
        ("queue.batch", 1530, 60),
        ("mount", 1590, 10),
        ("reportFullyDrawn", 1600, 5),
    )
    LAUNCH = 1705

    def report(
        self,
        root: Path,
        name: str,
        iterations: list[dict[str, float]],
        installed: list[dict[str, float]] | None = None,
        ota: list[dict[str, float]] | None = None,
    ) -> Path:
        directory = root / name
        directory.mkdir()

        def metrics(of: list[dict[str, float]]) -> dict[str, dict[str, list[float]]]:
            result: dict[str, dict[str, list[float]]] = {}
            for iteration in of:
                for metric, value in iteration.items():
                    result.setdefault(metric, {"runs": []})["runs"].append(value)
            return result

        benchmarks = [{"name": "dev.pam.nativeapp.benchmark.PamNativeBenchmark.coldStartup", "metrics": metrics(iterations)}]
        if installed is not None:
            benchmarks.insert(
                0,
                {"name": "dev.pam.nativeapp.benchmark.PamNativeBenchmark.coldStartupInstalled", "metrics": metrics(installed)},
            )
        if ota is not None:
            benchmarks.append(
                {"name": "dev.pam.nativeapp.benchmark.PamNativeBenchmark.coldStartupOtaActive", "metrics": metrics(ota)},
            )
        payload = {"benchmarks": benchmarks}
        (directory / "dev.pam.nativeapp.benchmark-benchmarkData.json").write_text(json.dumps(payload))
        return directory

    def pam_iteration(self, shift: float = 0.0) -> dict[str, float]:
        iteration: dict[str, float] = {}
        for stage, started, duration in self.ITERATION:
            moved = started if stage in ("ActivityThreadMain", "bindApplication") else started + shift
            iteration[f"PamNative.start.{stage}AtMs"] = moved
            iteration[f"PamNative.start.{stage}Ms"] = duration
        iteration["PamNative.start.launchMs"] = self.LAUNCH + shift
        iteration["timeToFullDisplayMs"] = self.LAUNCH + shift + 12
        iteration["timeToInitialDisplayMs"] = self.LAUNCH + shift + 2
        return iteration

    def native_iteration(self, launch: float) -> dict[str, float]:
        return {
            "PamNative.start.ActivityThreadMainAtMs": 50,
            "PamNative.start.ActivityThreadMainMs": 10,
            "PamNative.start.bindApplicationAtMs": 70,
            "PamNative.start.bindApplicationMs": 30,
            "PamNative.start.launchMs": launch,
            "timeToFullDisplayMs": launch + 12,
            "timeToInitialDisplayMs": launch + 2,
        }

    def test_segments_add_up_to_the_launch(self) -> None:
        segments = startup.segments(self.pam_iteration())

        self.assertEqual(
            {
                "process": 100, "bindApplication": 40, "toActivity": 30, "onCreate": 80,
                "awaitBundle": 160, "runtime": 20, "php": 200, "toEntry": 5, "entry": 900,
                # The first pass started inside the entry: only what ends after it.
                "firstPass": 0, "batchWait": 55, "mount": 10, "fullyDrawn": 5, "firstDraw": 100,
            },
            segments,
        )
        self.assertEqual(self.LAUNCH, sum(segments.values()))

    def test_a_render_pass_after_the_entry_is_its_own_segment(self) -> None:
        iteration = self.pam_iteration()
        iteration["PamNative.start.entryMs"] = 800  # ends at 1435, before the pass
        segments = startup.segments(iteration)

        self.assertEqual(800, segments["entry"])
        self.assertEqual(95, segments["firstPass"])  # 1435 → decode end at 1530
        self.assertEqual(self.LAUNCH, sum(segments.values()))

    def test_a_missing_stage_fails_instead_of_shrinking_the_path(self) -> None:
        iteration = self.pam_iteration()
        del iteration["PamNative.start.phpMs"]
        with self.assertRaisesRegex(ValueError, "Stage php missing"):
            startup.segments(iteration)
        del iteration["PamNative.start.launchMs"]
        with self.assertRaisesRegex(ValueError, "launchMs missing"):
            startup.segments(iteration)

    def test_the_native_app_has_only_the_platform_path(self) -> None:
        segments = startup.segments(self.native_iteration(600), startup.NATIVE_PATH)

        self.assertEqual({"process": 70, "bindApplication": 30, "activity": 500}, segments)

    def test_report_gives_medians_run_ranges_and_the_share_of_the_gap(self) -> None:
        import tempfile

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            pam = [
                self.report(root, "pam1", [self.pam_iteration(0), self.pam_iteration(20)]),
                self.report(root, "pam2", [self.pam_iteration(40), self.pam_iteration(60)]),
            ]
            native = [self.report(root, "native", [self.native_iteration(600), self.native_iteration(700)])]
            text = startup.report(pam, native)

        # entry is 900 in every iteration; launch median 1735, native 650, gap 1085.
        self.assertIn("| `entry` | worker |", text)
        self.assertIn("| 900 | 900–900 | 52% | 83% |", text)
        # Everything after bindApplication moves by the shift, so toActivity
        # grows: 30 and 50 in run 1, 70 and 90 in run 2.
        self.assertIn("| `toActivity` | main | bindApplication until PamActivity.onCreate | 60.0 | 40.0–80.0 | 3% | 6% |", text)
        self.assertIn("Segments against the launch: 1,735 against 1,735 ms (1.00×); `timeToFullDisplayMs` 1,747 ms.", text)
        self.assertIn("PAM Native takes 1,085 ms more (2.67×)", text)
        # Gaps: toActivity 60 (median of 30, 50, 70, 90), toEntry 5, fullyDrawn 5.
        self.assertIn("gaps between sections 4.0% of the launch.", text)
        self.assertIn("| `process` | launch intent until the new process binds | 100 | 70.0 | 30.0 |", text)
        self.assertIn("| ↳ `ActivityThreadMain` | in `process`: the new process before it binds | 30.0 | 10.0 | 20.0 |", text)
        self.assertIn("| `bundleInstall` | asset-install |", text)

    def test_report_gives_the_absolute_time_to_initial_display_against_the_aep_criterion(self) -> None:
        import tempfile

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            pam = [
                self.report(root, "pam1", [self.pam_iteration(0), self.pam_iteration(20)]),
                self.report(root, "pam2", [self.pam_iteration(40), self.pam_iteration(60)]),
            ]
            native = [self.report(root, "native", [self.native_iteration(300), self.native_iteration(340)])]
            text = startup.report(pam, native)
            alone = startup.report(pam[:1], [])

        # PAM: 1707, 1727, 1747, 1767 → median 1737, run medians 1717 and 1757;
        # native: 302 and 342 → 322.
        self.assertIn(
            "- `timeToInitialDisplayMs` (first frame of the activity) 1,737 ms in median (4 iterations,"
            " runs 1,717–1,757): above the 400 ms of the Play AEP alternative-toolkit criterion (4.34×);"
            " platform-native app 322 ms (5.39×).",
            text,
        )
        self.assertIn(
            "- `timeToInitialDisplayMs` (first frame of the activity) 1,717 ms in median (2 iterations):"
            " above the 400 ms of the Play AEP alternative-toolkit criterion (4.29×).",
            alone,
        )

    def test_time_to_initial_display_below_the_criterion_and_against_another_native_scenario(self) -> None:
        fast = {"timeToInitialDisplayMs": 350.0}
        lines = startup.time_to_initial_display([[fast, fast]], [[{"timeToInitialDisplayMs": 280.0}]], "coldStartupInstalled")

        self.assertEqual(
            [
                "- `timeToInitialDisplayMs` (first frame of the activity) 350 ms in median (2 iterations):"
                " below the 400 ms of the Play AEP alternative-toolkit criterion (0.88×); platform-native app"
                " 280 ms of `coldStartupInstalled` (1.25×)."
            ],
            lines,
        )

    def test_reports_without_time_to_initial_display_leave_the_line_out(self) -> None:
        import tempfile

        old = self.pam_iteration()
        del old["timeToInitialDisplayMs"]
        with tempfile.TemporaryDirectory() as temporary:
            text = startup.report([self.report(Path(temporary), "pam", [old])], [])

        self.assertNotIn("timeToInitialDisplayMs", text)
        self.assertIn("| **launch** | — | intent to first frame drawn | 1,705 | | 100% |", text)

    def test_report_gives_the_launch_ratio_interval_against_the_startup_goal(self) -> None:
        import tempfile

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            pam = [self.report(root, "pam", [self.pam_iteration(shift) for shift in (0, 20, 40)])]
            native = [self.report(root, "native", [self.native_iteration(launch) for launch in (1000, 1010, 1020)])]
            text = startup.report(pam, native)
            short = startup.report(pam, [self.report(root, "few", [self.native_iteration(1000)] * 2)])

        # 1725 ÷ 1010; every resample stays between 1705 ÷ 1020 and 1745 ÷ 1000.
        line = next(line for line in text.splitlines() if line.startswith("- Launch ratio"))
        self.assertTrue(line.startswith("- Launch ratio 1.71× (medians), 95% interval 1."), line)
        self.assertIn("(bootstrap of the iterations within each run, 2,000 resamples): it misses the", line)
        interval = startup.ratio_interval([[1705, 1725, 1745]], [[1000, 1010, 1020]])
        assert interval is not None
        self.assertGreaterEqual(interval.low, 1705 / 1020)
        self.assertLessEqual(interval.high, 1745 / 1000)
        self.assertIn(f"interval {interval.low:.2f}–{interval.high:.2f}×", line)
        # Two native iterations are too few for an interval: the line is left out.
        self.assertNotIn("Launch ratio", short)

    def test_ratio_interval_is_reproducible_and_brackets_the_estimate(self) -> None:
        pam = [[2277, 2042, 2190, 2060, 1975, 2403, 2444, 2332, 2006, 1977]]
        native = [[1629, 1732, 1354, 1637, 1571, 1514, 1509, 1504, 1450, 1428]]

        interval = startup.ratio_interval(pam, native)
        assert interval is not None
        self.assertEqual(interval, startup.ratio_interval(pam, native))
        self.assertAlmostEqual(2125 / 1511.5, interval.estimate)
        self.assertLess(interval.low, interval.estimate)
        self.assertGreater(interval.high, interval.estimate)
        self.assertNotEqual(interval, startup.ratio_interval(pam, native, seed=1))
        # A wider confidence gives a wider interval from the same draws.
        wider = startup.ratio_interval(pam, native, confidence=0.99)
        assert wider is not None
        self.assertLessEqual(wider.low, interval.low)
        self.assertGreaterEqual(wider.high, interval.high)

    def test_ratio_interval_pairs_runs_so_a_slow_runner_does_not_widen_it(self) -> None:
        # Run 2 ran on a runner 1.5× slower for both apps; PAM is 1.3× in both runs.
        pam = [[1290.0, 1300.0, 1310.0], [1935.0, 1950.0, 1965.0]]
        native = [[990.0, 1000.0, 1010.0], [1485.0, 1500.0, 1515.0]]

        paired = startup.ratio_interval(pam, native)
        unpaired = startup.ratio_interval(pam, [native[0] + native[1]])
        assert paired is not None and unpaired is not None

        self.assertTrue(paired.paired)
        self.assertAlmostEqual(1.3, paired.estimate)
        self.assertGreater(paired.low, 1.25)
        self.assertLess(paired.high, 1.35)
        self.assertFalse(unpaired.paired)
        self.assertAlmostEqual(1622.5 / 1247.5, unpaired.estimate)
        self.assertGreater(unpaired.high - unpaired.low, 5 * (paired.high - paired.low))

    def test_ratio_interval_needs_three_iterations_in_every_run(self) -> None:
        self.assertIsNone(startup.ratio_interval([[1.0, 2.0, 3.0]], [[1.0, 2.0]]))
        self.assertIsNone(startup.ratio_interval([[1.0, 2.0, 3.0], [1.0, 2.0]], [[1.0, 2.0, 3.0]] * 2))
        self.assertIsNone(startup.ratio_interval([], [[1.0, 2.0, 3.0]]))
        same = startup.ratio_interval([[1200.0] * 3], [[1000.0] * 3])
        self.assertEqual(startup.RatioInterval(1.2, 1.2, 1.2, True), same)

    def test_goal_verdict_reads_the_whole_interval(self) -> None:
        def verdict(low: float, high: float) -> str:
            return startup.goal_verdict(startup.RatioInterval((low + high) / 2, low, high, True))

        self.assertEqual("meets the ≤ 1.20× cold-start goal of board #702", verdict(1.05, 1.2))
        self.assertEqual("misses the ≤ 1.20× cold-start goal of board #702", verdict(1.21, 1.4))
        self.assertTrue(verdict(1.13, 1.28).startswith("does not settle the ≤ 1.20× cold-start goal"))
        self.assertIn("pool more runs", verdict(1.2, 1.21))

    def test_report_without_native_runs_has_no_gap_column(self) -> None:
        import tempfile

        with tempfile.TemporaryDirectory() as temporary:
            pam = [self.report(Path(temporary), "pam", [self.pam_iteration()])]
            text = startup.report(pam, [])

        self.assertNotIn("Of the gap", text)
        self.assertNotIn("Platform stages in both apps", text)
        self.assertIn("| **launch** | — | intent to first frame drawn | 1,705 | | 100% |", text)

    def test_each_cold_start_scenario_reads_only_its_own_iterations(self) -> None:
        import tempfile

        with tempfile.TemporaryDirectory() as temporary:
            # The second launch skips most of the bundle wait: 300 ms earlier.
            second = self.pam_iteration()
            second["PamNative.start.awaitBundleMs"] = 10
            for stage, started, _ in self.ITERATION:
                if started > 250:
                    second[f"PamNative.start.{stage}AtMs"] = started - 150
            second["PamNative.start.launchMs"] = self.LAUNCH - 150
            pam = [self.report(Path(temporary), "pam", [self.pam_iteration()], installed=[second])]
            first_launch = startup.report(pam, [])
            installed = startup.report(pam, [], "coldStartupInstalled")
            with self.assertRaisesRegex(ValueError, "No coldStartupInstalled results"):
                startup.report([self.report(Path(temporary), "old", [self.pam_iteration()])], [], "coldStartupInstalled")

        self.assertIn("`coldStartup`, the first launch after an install", first_launch)
        self.assertIn("| **launch** | — | intent to first frame drawn | 1,705 | | 100% |", first_launch)
        self.assertIn("`coldStartupInstalled`, a cold start of an app that has run before", installed)
        self.assertIn("| **launch** | — | intent to first frame drawn | 1,555 | | 100% |", installed)
        self.assertIn("| `awaitBundle` | launch | waits for the engine library and the bundle | 10.0 |", installed)

    def test_report_breaks_the_bind_down_by_thread_state_and_section_in_both_apps(self) -> None:
        import tempfile

        def with_bind(iteration: dict[str, float], disk: float, open_dex: float) -> dict[str, float]:
            parts = {"running": 20, "runnable": 10, "diskWait": disk, "sleeping": 5, "other": 0,
                     "openDex": open_dex, "openDexRunning": 4, "openDexRunnable": 2, "openDexDiskWait": open_dex - 6,
                     "getBestInfo": open_dex / 2, "startup": 3, "makeApplication": 0.5, "graphics": 2, "resources": 1}
            for name, value in parts.items():
                iteration[f"PamNative.bind.{name}Ms"] = value
            return iteration

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            pam = [self.report(root, "pam", [with_bind(self.pam_iteration(), disk, disk - 10) for disk in (200, 300, 400)])]
            native = [self.report(root, "native", [with_bind(self.native_iteration(900), disk, disk - 10) for disk in (90, 100, 110)])]
            text = startup.report(pam, native)
            alone = startup.report(pam, [])
            old = startup.report([self.report(root, "old", [self.pam_iteration()])], [self.report(root, "oldn", [self.native_iteration(900)])])

        # bindApplication is 40 ms in the PAM fixture; the parts are medians of their own.
        self.assertIn("Inside `bindApplication` (40.0 ms in median)", text)
        self.assertIn("| `diskWait` | uninterruptible sleep (`D`): disk reads, page faults on the APK and its oat files | 300 | 100 | 200 |", text)
        self.assertIn("| `openDex` | `OpenDexFilesFromOat`: opens the dex files from their oat files | 290 | 90.0 | 200 |", text)
        self.assertIn("| `openDexDiskWait` | ↳ uninterruptible sleep (`D`) | 284 | 84.0 | 200 |", text)
        self.assertIn("| `getBestInfo` | ↳ `GetBestInfo`: oat file status check | 145 | 45.0 | 100 |", text)
        self.assertIn("| `running` | main thread running | 20.0 | 20.0 | 0.0 |", text)
        # Without native runs, only the PAM column; without the metrics (older runs), no table.
        self.assertIn("| Part | What | PAM Native |\n", alone)
        self.assertIn("| `diskWait` | uninterruptible sleep (`D`): disk reads, page faults on the APK and its oat files | 300 |\n", alone)
        self.assertNotIn("Inside `bindApplication`", old)

    def test_report_lays_the_bundle_install_out_step_by_step(self) -> None:
        import tempfile

        def with_steps(shift: float) -> dict[str, float]:
            iteration = self.pam_iteration()
            steps = {"manifest": (1, 1, 1), "reuse": (2, 2, 1), "inflate": (80 + shift, 200, 12), "syncFiles": (150, 150, 1)}
            for step, *_ in startup.BUNDLE_STEPS:
                wall, total, count = steps.get(step, (0, 0, 0))
                iteration[f"PamNative.bundle.{step}WallMs"] = wall
                iteration[f"PamNative.bundle.{step}SumMs"] = total
                iteration[f"PamNative.bundle.{step}Count"] = count
            return iteration

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            steps = startup.report([self.report(root, "pam", [with_steps(0), with_steps(20), with_steps(40)])], [])
            plain = startup.report([self.report(root, "old", [self.pam_iteration()])], [])

        # bundleInstall is 300 ms: inflate spans 100 (median of 80, 100, 120) on 12 chunks.
        self.assertIn("Inside `bundleInstall` (300 ms in median), step by step", steps)
        self.assertIn("| `inflate` | workers | inflates the chunks | 100 | 33% | 200 | 12 |", steps)
        self.assertIn("| `syncFiles` | seal + sync | after `bundleInstall`: fsyncs every file (16 threads) | 150 | 50% | 150 | 1 |", steps)
        self.assertIn("| `backpressure` | asset-install |", steps)
        self.assertNotIn("Inside `bundleInstall`", plain)

    def test_report_lays_on_create_and_the_first_mount_out_step_by_step(self) -> None:
        import tempfile

        def with_steps(views: float) -> dict[str, float]:
            iteration = self.pam_iteration()
            for step, _ in startup.CREATE_STEPS:
                iteration[f"PamNative.create.{step}Ms"] = {"views": views, "theme": 12}.get(step, 1)
            for step, _ in startup.MOUNT_STEPS:
                iteration[f"PamNative.mount.{step}Ms"] = {"mutations": 9, "slicedMount": 19}.get(step, 0)
            return iteration

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            text = startup.report([self.report(root, "pam", [with_steps(v) for v in (20, 40, 30)])], [])
            old = startup.report([self.report(root, "old", [self.pam_iteration()])], [])

        onCreate, mount = self.pam_iteration()["PamNative.start.onCreateMs"], self.pam_iteration()["PamNative.start.mountMs"]
        self.assertIn(f"Inside `onCreate` ({startup.fmt(onCreate)} ms in median), step by step on the main thread", text)
        self.assertIn(f"| `views` | root host, dev tools overlay and renderer | 30.0 | 20.0–40.0 | {100 * 30 / onCreate:.0f}% |", text)
        self.assertIn("| `theme` | content theme and `super.onCreate` | 12.0 | 12.0–12.0 |", text)
        self.assertIn(f"Inside `mount` ({startup.fmt(mount)} ms in median)", text)
        self.assertIn(f"| `slicedMount` | mounts the subtrees deferred by the mutations | 19.0 | 19.0–19.0 | {100 * 19 / mount:.0f}% |", text)
        self.assertIn("| `lists` | binds the lists' rows | 0.0 | 0.0–0.0 | 0% |", text)
        # Reports from before the steps existed print neither table.
        self.assertNotIn("step by step on the main thread", old)

    def test_report_compares_the_render_threads_way_to_the_first_frame(self) -> None:
        import tempfile

        def with_render(iteration: dict[str, float], surface_at: float, recording: float) -> dict[str, float]:
            iteration["PamNative.render.setSurfaceAtMs"] = surface_at
            iteration["PamNative.render.setSurfaceMs"] = 240
            iteration["PamNative.render.drawAtMs"] = surface_at + 240 + recording
            iteration["PamNative.render.drawMs"] = 520
            return iteration

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            pam = [self.report(root, "pam", [with_render(self.pam_iteration(), 600, r) for r in (80, 96, 120)])]
            native = [self.report(root, "native", [with_render(self.native_iteration(900), 590, r) for r in (6, 8, 30)])]
            text = startup.report(pam, native)
            alone = startup.report(pam, [])
            old = startup.report([self.report(root, "old", [self.pam_iteration()])], [])

        self.assertIn("The render thread's way to the first frame (median per iteration):", text)
        self.assertIn("| `recording` | `setSurface` end until the first `DrawFrames`: the main thread records the frame"
                      " | 96.0 | 8.0 | 88.0 |", text)
        self.assertIn("| `setSurface` | starts (from the intent): the window's EGL surface and context | 600 | 590 | 10.0 |", text)
        self.assertIn("| `recording` | `setSurface` end until the first `DrawFrames`: the main thread records the frame"
                      " | 96.0 |\n", alone)
        self.assertNotIn("The render thread's way", old)

    def test_report_breaks_the_install_down_by_thread_role_and_cpu_load(self) -> None:
        import tempfile

        def with_install(busy: float) -> dict[str, float]:
            iteration = self.pam_iteration()
            values = {"windowMs": 300, "cpus": 2, "cpuBusyMs": busy, "cpuAppMs": 200,
                      "workersThreads": 2, "workersRunningMs": 70, "workersRunnableMs": 150,
                      "workersDiskWaitMs": 1, "workersSleepingMs": 15, "plainThreads": 1, "plainRunnableMs": 60}
            for name, value in values.items():
                iteration[f"PamNative.install.{name}"] = value
            return iteration

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            text = startup.report([self.report(root, "pam", [with_install(b) for b in (500, 540, 580)])], [])
            old = startup.report([self.report(root, "old", [self.pam_iteration()])], [])

        self.assertIn("Inside `bundleInstall` (300 ms in median), every install thread by scheduler state", text)
        self.assertIn("| `workers` | workers | inflate, verify and write the chunks | 2 | 70.0 | 150 | 1.0 | 15.0 |", text)
        self.assertIn("| `plain` | plain | copies the plain APK assets | 1 | 0.0 | 60.0 | 0.0 | 0.0 |", text)
        # A role whose thread never ran in the window reports zeros, not a gap.
        self.assertIn("| `main` | main | `PamActivity.onCreate`, then the platform | 0 | 0.0 | 0.0 | 0.0 | 0.0 |", text)
        self.assertIn("CPU in the window: 540 of 600 ms busy on 2 CPUs (90%), 200 ms of it in the app (33%),"
                      " 340 ms in other processes.", text)
        self.assertNotIn("every install thread by scheduler state", old)
        # Reports from before the groups existed print no group line.
        self.assertNotIn("The other processes, by group", text)

    def test_report_splits_the_other_processes_cpu_by_group(self) -> None:
        import tempfile

        def with_groups(system_server: float) -> dict[str, float]:
            iteration = self.pam_iteration()
            values = {"windowMs": 300, "cpus": 2, "cpuBusyMs": 540, "cpuAppMs": 200,
                      "cpuSystemServerMs": system_server, "cpuGraphicsMs": 40, "cpuTracingMs": 6,
                      "cpuCompilerMs": 0, "cpuHarnessMs": 12, "cpuKernelMs": 17, "cpuOtherMs": 20}
            for name, value in values.items():
                iteration[f"PamNative.install.{name}"] = value
            return iteration

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            text = startup.report([self.report(root, "pam", [with_groups(s) for s in (10, 27, 90)])], [])

        self.assertIn(
            "The other processes, by group (median per iteration): `system_server` 27.0,"
            " graphics (SurfaceFlinger, composer, allocator) 40.0, tracing (perfetto) 6.0,"
            " ART compilation (dex2oat, artd, installd) 0.0, harness (benchmark, adbd, shell, logcat) 12.0,"
            " kernel threads 17.0, other 20.0.",
            text,
        )

    def test_ota_scenario_lists_the_digest_and_compares_with_the_installed_native_launch(self) -> None:
        import tempfile

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            ota = self.pam_iteration()
            ota["PamNative.start.otaDigestAtMs"] = 245
            ota["PamNative.start.otaDigestMs"] = 120
            ota["PamNative.start.otaSlotAtMs"] = 365
            ota["PamNative.start.otaSlotMs"] = 4
            pam = [self.report(root, "pam", [self.pam_iteration()], ota=[ota])]
            native = [self.report(root, "native", [self.native_iteration(900)], installed=[self.native_iteration(600)])]
            text = startup.report(pam, native, "coldStartupOtaActive", "coldStartupInstalled")
            with self.assertRaisesRegex(ValueError, "No coldStartupOtaActive results"):
                startup.report(pam, native, "coldStartupOtaActive")
            embedded = startup.report(pam, [])

        self.assertIn("`coldStartupOtaActive`, `coldStartupInstalled` with an OTA update active", text)
        self.assertIn("| `otaDigest` | startup | ↳ SHA-256 of the active OTA bundle | 120 | 245 |", text)
        self.assertIn("| `otaSlot` | startup | ↳ completion check of the OTA bundle's extracted release | 4.0 | 365 |", text)
        self.assertIn("(1 iterations of `coldStartupInstalled`); PAM Native takes 1,105 ms more (2.84×).", text)
        # Without an active update the host has no OTA sections: no rows.
        self.assertNotIn("otaDigest", embedded)


def decode_pna1(bundle: bytes) -> dict[str, bytes]:
    """What DevBundle.extract reads, with its checks."""
    assert bundle[:4] == b"PNA1"
    (count,) = struct.unpack_from("<I", bundle, 4)
    offset, files = 8, {}
    for _ in range(count):
        (length,) = struct.unpack_from("<H", bundle, offset)
        name = bundle[offset + 2 : offset + 2 + length].decode()
        offset += 2 + length
        (size,) = struct.unpack_from("<I", bundle, offset)
        files[name] = bundle[offset + 4 : offset + 4 + size]
        offset += 4 + size
    assert offset == len(bundle), "trailing bytes"
    return files


class OtaBundleTest(unittest.TestCase):
    """benchmarks/mobile/ota_bundle.py: the OTA update of the coldStartupOtaActive benchmark (board #875)."""

    def release(self, root: Path) -> Path:
        release = root / "release"
        (release / "src").mkdir(parents=True)
        (release / "vendor" / "composer").mkdir(parents=True)
        (release / "index.php").write_text("<?php require 'src/App.php';\n")
        (release / "src" / "App.php").write_text("<?php // app\n")
        (release / "vendor" / "composer" / "autoload_real.php").write_bytes(b"\x00\x01binary")
        (release / ".pam-release").write_text("marker")
        (release / ".assets-ready").write_text("")
        return release

    def test_round_trips_every_release_file_without_the_host_markers(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            bundle = ota_bundle.encode(self.release(Path(temporary)))

        self.assertEqual(
            {
                "index.php": b"<?php require 'src/App.php';\n",
                "src/App.php": b"<?php // app\n",
                "vendor/composer/autoload_real.php": b"\x00\x01binary",
            },
            decode_pna1(bundle),
        )

    def test_a_marker_name_below_the_root_is_an_ordinary_file(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            release = self.release(Path(temporary))
            (release / "src" / ".pam-release").write_text("app data")
            self.assertIn("src/.pam-release", decode_pna1(ota_bundle.encode(release)))

    def test_refuses_what_the_host_would_refuse(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            release = self.release(Path(temporary))
            os.symlink(release / "index.php", release / "link.php")
            with self.assertRaisesRegex(ValueError, "Not a regular file: link.php"):
                ota_bundle.encode(release)
            (release / "link.php").unlink()
            (release / "src" / "with space.php").write_text("")
            with self.assertRaisesRegex(ValueError, "Path the host refuses"):
                ota_bundle.encode(release)
            (release / "src" / "with space.php").unlink()
            (release / "index.php").unlink()
            with self.assertRaisesRegex(ValueError, "no index.php"):
                ota_bundle.encode(release)

    def test_command_writes_the_bundle_and_a_manifest_with_its_digest(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            release = self.release(root)
            printed = subprocess.run(
                [sys.executable, "-I", str(Path(__file__).with_name("ota_bundle.py")), str(release), str(root / "out")],
                check=True, capture_output=True, text=True,
            ).stdout.split()
            bundle = (root / "out" / "active.bundle").read_bytes()
            metadata = json.loads((root / "out" / "active.json").read_text())

        digest = hashlib.sha256(bundle).hexdigest()
        self.assertEqual([digest, str(len(bundle))], printed)
        self.assertEqual(1, metadata["version"])
        self.assertEqual(digest, metadata["bundleSha256"])
        # The keys of SignedUpdateManifest::payload(), sorted as fromPayload() checks them.
        self.assertEqual(
            ["abiVersion", "buildId", "bundleSha256", "capabilities", "channel", "protocolVersion", "rolloutBasisPoints", "version"],
            sorted(metadata),
        )



if __name__ == "__main__":
    unittest.main()
