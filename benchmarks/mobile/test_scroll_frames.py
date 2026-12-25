from __future__ import annotations

import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

import scroll_frames

# What ScrollFramesMetric writes, cut down: the slowest frame and a median one
# of a listWithImages iteration of the CI emulator (pam-native run
# 49673881173, iteration 0), read with the metric's queries; only the sections
# of 0.4 ms or more are kept.
PAM = """# F\ttoken\toverrun_ms\tdur_ms\tjank_type
# S\ttoken\trole\tself_ms\tsection
# T\ttoken\trole\tstate\tms
F\t105190\t31.5318\t22.5294\tApp Deadline Missed, Buffer Stuffing
F\t104863\t-0.1952\t15.9835\tNone
S\t104863\tmain\t3.5284\tpostAndWait
S\t104863\trender\t1.0551\tglBufferDataSyncAEMU encode
S\t104863\trender\t6.4911\trcCreateSyncKHR encode
S\t105190\tmain\t0.8533\tRecord View#draw()
S\t105190\tmain\t0.5257\tpostAndWait
S\t105190\trender\t0.5469\tDrawFrames 105190
S\t105190\trender\t0.4023\tDrawing  0.00  0.00 1080.00 2400.00
S\t105190\trender\t3.1161\tacquireNextBufferLocked - VRI[PamActivity]#0(f:0,a:1)frame=93
S\t105190\trender\t1.5387\tglBufferDataSyncAEMU encode
S\t105190\trender\t6.0015\tglBufferSubData encode
S\t105190\trender\t7.9570\trcCreateSyncKHR encode
T\t104863\tmain\tR\t0.1297
T\t104863\tmain\tR+\t0.2780
T\t104863\tmain\tRunning\t0.6693
T\t104863\tmain\tS\t14.9066
T\t104863\trender\tRunning\t8.2173
T\t105190\tmain\tRunning\t1.7309
T\t105190\tmain\tS\t19.0299
T\t105190\trender\tR\t1.7426
T\t105190\trender\tR+\t3.8901
T\t105190\trender\tRunning\t16.7260
"""

NATIVE = """# F\ttoken\toverrun_ms\tdur_ms\tjank_type
F\t225699\t113.8674\t73.1002\tSurfaceFlinger CPU Deadline Missed, App Deadline Missed, Buffer Stuffing
F\t226595\t23.5719\t39.7902\tSurfaceFlinger CPU Deadline Missed, App Deadline Missed, Buffer Stuffing
S\t225699\tmain\t34.0023\tpostAndWait
S\t225699\trender\t0.8225\tDrawFrames 225699
S\t225699\trender\t4.7389\tglBufferDataSyncAEMU encode
S\t225699\trender\t27.0939\trcCreateSyncKHR encode
S\t226595\tmain\t6.8653\tpostAndWait
S\t226595\trender\t5.7296\tdequeueBuffer
S\t226595\trender\t25.7885\trcCreateSyncKHR encode
T\t225699\tmain\tS\t71.6187
T\t225699\trender\tRunning\t67.7051
T\t226595\tmain\tS\t36.6979
T\t226595\trender\tRunning\t20.8404
"""


def frame(token: int, overrun: float) -> scroll_frames.Frame:
    return scroll_frames.Frame(token, overrun, 16.0, frozenset())


class ScrollFramesTest(unittest.TestCase):
    def write(self, root: Path, scenario: str, index: int, text: str) -> None:
        # The layout collect() copies out of the emulator.
        directory = root / "benchmark" / "connected" / "emulator-5554 - 14"
        directory.mkdir(parents=True, exist_ok=True)
        (directory / f"{scenario}-{index}-frames.tsv").write_text(text, encoding="utf-8")

    def test_parses_what_the_metric_writes(self) -> None:
        frames = scroll_frames.parse(PAM, "pam")
        self.assertEqual([f.token for f in frames], [104863, 105190])
        slow = frames[1]
        self.assertAlmostEqual(slow.overrun_ms, 31.5318)
        self.assertEqual(slow.jank_types, {"App Deadline Missed", "Buffer Stuffing"})
        # Digits become N: the frame's own DrawFrames lines up with every other.
        self.assertAlmostEqual(slow.sections[("render", "DrawFrames N")], 0.5469)
        self.assertIn(("render", "Drawing  N  N N N"), slow.sections)
        # R and R+ are both waiting for a CPU.
        self.assertAlmostEqual(slow.states[("render", "Runnable")], 1.7426 + 3.8901)
        self.assertAlmostEqual(frames[0].states[("main", "Runnable")], 0.1297 + 0.2780)

    def test_sections_of_a_frame_surfaceflinger_did_not_see_are_dropped(self) -> None:
        frames = scroll_frames.parse(PAM + "S\t999\tmain\t5.0\tpostAndWait\n", "pam")
        self.assertEqual(len(frames), 2)
        self.assertAlmostEqual(frames[0].sections[("main", "postAndWait")], 3.5284)

    def test_rejects_an_unexpected_row(self) -> None:
        with self.assertRaisesRegex(ValueError, "pam:2: unexpected row"):
            scroll_frames.parse("F\t1\t2.0\t3.0\tNone\nX\t1\n", "pam")
        with self.assertRaisesRegex(ValueError, "no frame rows"):
            scroll_frames.parse("S\t1\tmain\t1.0\tdraw\n", "pam")

    def test_the_tail_is_cut_in_each_iteration(self) -> None:
        # Nearest-rank P90 of 1..10 is 9: frames 9 and 10 of the first launch.
        # The second launch is slower overall; its own P90 decides its tail.
        first = [frame(i, float(i)) for i in range(1, 11)]
        second = [frame(100 + i, 50.0 + i) for i in range(1, 11)]
        tail, rest = scroll_frames.split([first, second])
        self.assertEqual(sorted(f.token for f in tail), [9, 10, 109, 110])
        self.assertEqual(len(rest), 16)

    def test_section_names_of_the_two_apps_meet(self) -> None:
        pam = scroll_frames.section_key("RT", "acquireNextBufferLocked - VRI[PamActivity]#12(f:0,a:1)frame=40")
        native = scroll_frames.section_key("RT", "acquireNextBufferLocked - VRI[MainActivity]#3(f:0,a:2)frame=7")
        self.assertEqual(pam, native)
        self.assertEqual(("RT", "acquireNextBufferLocked - VRI[window]#N(f:N,a:N)frame=N"), pam)

    def test_groups(self) -> None:
        self.assertIn("postAndWait", scroll_frames.group(("main", "postAndWait")))
        self.assertIn("everything else", scroll_frames.group(("main", "RV OnBindView")))
        self.assertIn("host GPU", scroll_frames.group(("render", "rcCreateSyncKHR encode")))
        self.assertIn("host GPU", scroll_frames.group(("render", "glBufferSubData encode")))
        self.assertIn("buffer queue", scroll_frames.group(("render", "dequeueBuffer - VRI[PamActivity]#N")))
        self.assertIn("buffer queue", scroll_frames.group(("render", "eglSwapBuffersWithDamageKHR")))
        self.assertIn("Skia", scroll_frames.group(("render", "DrawFrames N")))

    def test_summary_means_per_frame(self) -> None:
        summary = scroll_frames.summarize([scroll_frames.parse(PAM, "pam")])
        tail, rest = summary["tail"], summary["rest"]
        self.assertEqual((tail["frames"], rest["frames"]), (1, 1))
        self.assertEqual(tail["jankTypesPercent"]["Buffer Stuffing"], 100)
        self.assertEqual(rest["jankTypesPercent"]["Buffer Stuffing"], 0)
        self.assertAlmostEqual(tail["sectionsMs"]["render|rcCreateSyncKHR encode"], 7.9570)
        host = "RenderThread: GL calls sent to the emulator's host GPU (`* encode`, `rc*`)"
        self.assertAlmostEqual(tail["groupsMs"][host], 7.9570 + 6.0015 + 1.5387)
        self.assertAlmostEqual(rest["groupsMs"][host], 6.4911 + 1.0551)

    def test_report_from_the_collected_layout(self) -> None:
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            self.write(root / "pam", "listWithImages", 0, PAM)
            self.write(root / "pam", "listWithImages", 1, PAM)
            self.write(root / "native", "listWithImages", 0, NATIVE)
            # Another scenario's files under the same directory stay out.
            self.write(root / "pam", "virtualizedListScroll", 0, NATIVE)
            output, data = root / "scroll.md", root / "scroll.json"
            subprocess.run(
                [
                    sys.executable,
                    str(Path(scroll_frames.__file__)),
                    "--scenario", "listWithImages",
                    "--pam", str(root / "pam"),
                    "--native", str(root / "native"),
                    "--output", str(output),
                    "--json", str(data),
                ],
                check=True,
                capture_output=True,
            )
            report = output.read_text(encoding="utf-8")
            self.assertIn("## Scroll frames: `listWithImages`", report)
            self.assertIn("(2 PAM and 1 native iterations)", report)
            self.assertIn("| frames | 2 | 2 | 1 | 1 |", report)
            self.assertIn("| % Buffer Stuffing | 100 | 0 | 100 | 100 |", report)
            self.assertIn("| main: `postAndWait` | 0.53 | 3.53 | 34.00 | 6.87 |", report)
            self.assertNotIn("Display HAL", report)
            summary = json.loads(data.read_text(encoding="utf-8"))
            self.assertEqual(summary["native"]["tail"]["frames"], 1)

    def test_missing_files(self) -> None:
        with tempfile.TemporaryDirectory() as temp:
            with self.assertRaisesRegex(ValueError, "no listWithImages-<n>-frames.tsv"):
                scroll_frames.iterations(Path(temp), "listWithImages")


if __name__ == "__main__":
    unittest.main()
