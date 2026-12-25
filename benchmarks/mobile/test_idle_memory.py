from __future__ import annotations

import io
import json
import struct
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import idle_memory

FIXTURES = Path(__file__).resolve().parent / "fixtures" / "idle-memory"


def smaps_entry(start: int, size_kb: int, perms: str, name: str, anonymous: int, rss: int | None = None) -> str:
    rss = anonymous if rss is None else rss
    end = start + size_kb * 1024
    return (
        f"{start:x}-{end:x} {perms} 00000000 00:00 0                          {name}\n"
        f"Size:             {size_kb} kB\n"
        f"Rss:              {rss} kB\n"
        f"Pss:              {rss} kB\n"
        f"Private_Dirty:    {anonymous} kB\n"
        f"Anonymous:        {anonymous} kB\n"
        "Swap:                 0 kB\n"
        "VmFlags: rd wr mr mw me ac\n"
    )


class SmapsTest(unittest.TestCase):
    def test_groups_attribute_bss_zend_chunks_and_shared_memory(self) -> None:
        text = "".join(
            [
                smaps_entry(0x7000_0000_0000, 4096, "rw-p", "[anon:dalvik-main space (region space)]", 3000),
                smaps_entry(0x7000_1000_0000, 512, "rw-p", "[anon:dalvik-region space live bitmap]", 64),
                smaps_entry(0x7000_2000_0000, 8192, "rw-p", "[anon:scudo:primary]", 5000),
                smaps_entry(0x7000_3000_0000, 1024, "rw-p", "/data/app/x/lib/x86_64/libpam_native_android.so", 700),
                smaps_entry(0x7000_3010_0000, 256, "rw-p", "[anon:.bss]", 200),
                smaps_entry(0x7000_3100_0000, 64, "rw-p", "/system/lib64/libc.so", 40),
                smaps_entry(0x7000_3101_0000, 32, "rw-p", "[anon:.bss]", 20),
                # Three merged 2 MiB Zend MM chunks, aligned.
                smaps_entry(0x7000_4000_0000, 6144, "rw-p", "", 2500),
                # Unnamed but not chunk-aligned: not the PHP heap.
                smaps_entry(0x7000_5000_1000, 100, "rw-p", "", 90),
                smaps_entry(0x7000_6000_0000, 131072, "rw-s", "/dev/zero (deleted)", 0, rss=9000),
                smaps_entry(0x7000_7000_0000, 1032, "rw-p", "[anon:stack_and_tls:main]", 80),
                # PHP 8.3+ names its mappings.
                smaps_entry(0x7000_9000_1000, 2048, "rw-p", "[anon:zend_alloc]", 1500),
                smaps_entry(0x7000_a000_0000, 16384, "rw-s", "[anon_shmem:opcache_shm]", 0, rss=700),
                smaps_entry(0x7000_8000_0000, 4, "r--p", "/system/fonts/Roboto.ttf", 0, rss=4),
            ]
        )
        totals = idle_memory.group_totals(idle_memory.parse_smaps(text))
        anonymous = {group: values.get("Anonymous", 0) for group, values in totals.items()}

        self.assertEqual(3000, anonymous["Java heap (ART spaces)"])
        self.assertEqual(64, anonymous["ART runtime (other dalvik-*)"])
        self.assertEqual(5000, anonymous["Native malloc (scudo)"])
        self.assertEqual(900, anonymous["PAM engine .so (.data, .bss, relro)"])
        self.assertEqual(60, anonymous["Other .so (.data, .bss, relro)"])
        self.assertEqual(4000, anonymous["Zend MM chunks (PHP heap)"])
        self.assertEqual(90, anonymous["Other unnamed anonymous"])
        self.assertEqual(80, anonymous["Thread stacks"])
        self.assertEqual(0, anonymous["OPcache shared memory"])
        self.assertEqual(9700, totals["OPcache shared memory"]["Shmem"])
        self.assertEqual(4, totals["Other files"]["Rss"])

    def test_libraries_mapped_from_inside_the_apk(self) -> None:
        apk = "/data/app/~~a==/dev.pam.showcase-b==/base.apk"
        text = "".join(
            [
                smaps_entry(0x7000_0000_0000, 2048, "rw-p", "[anon:zend_alloc]", 1500),
                # The engine (extractNativeLibs=false): text, gap, relro, .bss, gap, .data, .bss.
                smaps_entry(0x7000_0020_0000, 8200, "r-xp", apk, 0, rss=3000),
                smaps_entry(0x7000_00a0_2000, 12, "---p", "", 0),
                smaps_entry(0x7000_00a0_5000, 564, "r--p", apk, 564),
                smaps_entry(0x7000_00a9_2000, 8, "r--p", "[anon:.bss]", 0),
                smaps_entry(0x7000_00a9_4000, 4, "---p", "", 0),
                smaps_entry(0x7000_00a9_5000, 720, "rw-p", apk, 16),
                smaps_entry(0x7000_00b4_9000, 128, "rw-p", "[anon:.bss]", 56),
                smaps_entry(0x7000_00b6_9000, 4, "---p", "", 0),
                # Plugins' smaller libraries from the same APK, listed right
                # after: text only, then text and data, then rodata, text, data.
                smaps_entry(0x7000_00c0_0000, 64, "r-xp", apk, 0, rss=5),
                smaps_entry(0x7000_0100_0000, 1024, "r-xp", apk, 0, rss=100),
                smaps_entry(0x7000_0110_0000, 64, "rw-p", apk, 8),
                smaps_entry(0x7000_0111_0000, 16, "rw-p", "[anon:.bss]", 4),
                smaps_entry(0x7000_0120_0000, 16, "r--p", apk, 0, rss=16),
                smaps_entry(0x7000_0120_4000, 512, "r-xp", apk, 0, rss=50),
                smaps_entry(0x7000_0128_4000, 16, "rw-p", apk, 2),
                # The APK's dex and resources, never executable.
                smaps_entry(0x7000_0200_0000, 256, "r--p", apk, 0, rss=200),
                smaps_entry(0x7000_0300_0000, 16, "r--s", apk, 0, rss=16),
                smaps_entry(0x7000_0400_0000, 64, "rw-p", "/system/lib64/libc.so", 40),
            ]
        )
        mappings = idle_memory.parse_smaps(text)

        pam = idle_memory.group_totals(mappings, engine_in_apk=True)
        self.assertEqual(636, pam["PAM engine .so (.data, .bss, relro)"]["Anonymous"])
        self.assertEqual(3000, pam["PAM engine .so (.data, .bss, relro)"]["Rss"] - 564 - 16 - 56)
        self.assertEqual(8 + 4 + 2 + 40, pam["Other .so (.data, .bss, relro)"]["Anonymous"])
        self.assertEqual(216, pam["Dex, OAT, ART files"]["Rss"])
        self.assertEqual(0, pam["Dex, OAT, ART files"]["Anonymous"])
        self.assertEqual(1500, pam["Zend MM chunks (PHP heap)"]["Anonymous"])
        self.assertEqual(0, pam["Other unnamed anonymous"].get("Anonymous", 0))
        self.assertEqual(5 + 100 + 8 + 4 + 16 + 50 + 2 + 40, pam["Other .so (.data, .bss, relro)"]["Rss"])

        # Without PAM in the app, no library from the APK is the engine.
        native = idle_memory.group_totals(mappings)
        self.assertEqual(0, native["PAM engine .so (.data, .bss, relro)"].get("Anonymous", 0))
        self.assertEqual(636 + 8 + 4 + 2 + 40, native["Other .so (.data, .bss, relro)"]["Anonymous"])

    def test_empty_smaps_is_an_error(self) -> None:
        with self.assertRaisesRegex(ValueError, "without root"):
            idle_memory.parse_smaps("cat: /proc/123/smaps: Permission denied\n")


MEMINFO = """Applications Memory Usage (in Kilobytes):
Uptime: 1 Realtime: 1

** MEMINFO in pid 4321 [dev.pam.showcase] **
                   Pss  Pss  Shared Private  Shared Private     Swap      Rss     Heap     Heap     Heap
                 Total  Clean   Dirty   Dirty   Clean   Clean    Dirty    Total     Size    Alloc     Free
                ------ ------ ------ ------ ------ ------ ------ ------ ------ ------ ------
  Native Heap    20000      0    100  19900      0      0      0  20100    24000  19000   5000
  Dalvik Heap     4000      0    200   3800      0      0      0   4200    11000   5500   5500
 Dalvik Other     1500      0     10   1490      0      0      0   1510
        Stack      100      0      0    100      0      0      0    100
     .so mmap     9000   4000    300   3000   8000   2000      0  13000
  Other mmap     30000     20      0  29980      0      0      0  30000
      Unknown     2000      0      0   2000      0      0      0   2000
        TOTAL    66600   4020    610  60270   8000   2000      0  70910    35000  24500  10500

 Dalvik Details
        .Heap     3000      0      0   3000      0      0      0   3000
         .LOS     1000      0      0   1000      0      0      0   1000

 App Summary
                       Pss(KB)                        Rss(KB)
                        ------                         ------
           Java Heap:     5000                           5200
"""


def write_idle_snapshots(directory: Path, pss_total: int, iterations: int = 3) -> None:
    """Idle snapshots of one app whose dumpsys meminfo TOTAL Pss is ``pss_total``."""
    directory.mkdir(parents=True)
    meminfo = MEMINFO.replace("TOTAL    66600", f"TOTAL    {pss_total}")
    for index in range(iterations):
        (directory / f"idleMemory-{index}-smaps.txt").write_text(
            smaps_entry(0x7000_2000_0000, 16384, "rw-p", "[anon:scudo:primary]", 9000)
        )
        (directory / f"idleMemory-{index}-status.txt").write_text("Name:\tx\nRssAnon:\t9000 kB\nRssShmem:\t12 kB\n")
        (directory / f"idleMemory-{index}-meminfo.txt").write_text(meminfo)


class MeminfoTest(unittest.TestCase):
    def test_rows_by_column(self) -> None:
        rows = idle_memory.parse_meminfo(MEMINFO)

        self.assertEqual(20000, rows["Native Heap"]["Pss Total"])
        self.assertEqual(24000, rows["Native Heap"]["Heap Size"])
        self.assertEqual(30000, rows["Other mmap"]["Rss Total"])
        self.assertEqual(1490, rows["Dalvik Other"]["Private Dirty"])
        self.assertNotIn("Heap Size", rows["Dalvik Other"])
        self.assertEqual(3000, rows[".Heap"]["Pss Total"])
        self.assertNotIn("Java Heap:", rows)
        self.assertEqual(66600, rows["TOTAL"]["Pss Total"])

    def test_output_without_table_is_an_error(self) -> None:
        with self.assertRaisesRegex(ValueError, "no table"):
            idle_memory.parse_meminfo("No process found for: 123\n")


class Hprof:
    """A minimal ART-style hprof with 4-byte ids."""

    def __init__(self) -> None:
        self.records = io.BytesIO()
        self.heap = io.BytesIO()

    def string(self, identifier: int, text: str) -> None:
        body = struct.pack(">I", identifier) + text.encode()
        self.records.write(struct.pack(">BII", 0x01, 0, len(body)) + body)

    def load_class(self, class_id: int, name_id: int) -> None:
        body = struct.pack(">IIII", 1, class_id, 0, name_id)
        self.records.write(struct.pack(">BII", 0x02, 0, len(body)) + body)

    def heap_info(self, name_id: int) -> None:
        self.heap.write(struct.pack(">BII", 0xFE, 0, name_id))

    def class_dump(self, class_id: int) -> None:
        # Stack serial, 6 ids, instance size, no constants, one static int, one field.
        self.heap.write(struct.pack(">BI", 0x20, class_id) + struct.pack(">IIIIIII", 0, 0, 0, 0, 0, 0, 0))
        self.heap.write(struct.pack(">I", 16) + struct.pack(">H", 0))
        self.heap.write(struct.pack(">H", 1) + struct.pack(">IBI", 99, 10, 7))
        self.heap.write(struct.pack(">H", 1) + struct.pack(">IB", 98, 10))

    def instance(self, object_id: int, class_id: int, size: int) -> None:
        self.heap.write(struct.pack(">BIIII", 0x21, object_id, 0, class_id, size) + b"\0" * size)

    def object_array(self, object_id: int, class_id: int, elements: int) -> None:
        self.heap.write(struct.pack(">BIIII", 0x22, object_id, 0, elements, class_id) + b"\0" * (4 * elements))

    def primitive_array(self, object_id: int, kind: int, elements: int, data: bool = True) -> None:
        tag = 0x23 if data else 0xC3
        payload = b"\0" * (elements * idle_memory.PRIMITIVE_SIZES[kind]) if data else b""
        self.heap.write(struct.pack(">BIIIB", tag, object_id, 0, elements, kind) + payload)

    def root(self, object_id: int) -> None:
        self.heap.write(struct.pack(">BI", 0x89, object_id))

    def bytes(self) -> bytes:
        heap = self.heap.getvalue()
        segment = struct.pack(">BII", 0x1C, 0, len(heap)) + heap
        return b"JAVA PROFILE 1.0.3\0" + struct.pack(">IQ", 4, 0) + self.records.getvalue() + segment


class HprofTest(unittest.TestCase):
    def test_shallow_size_by_class_in_the_app_heap_only(self) -> None:
        dump = Hprof()
        for identifier, text in ((1, "app"), (2, "zygote"), (3, "dev.pam.Node"), (4, "java.lang.Object[]")):
            dump.string(identifier, text)
        dump.load_class(100, 3)
        dump.load_class(101, 4)
        dump.heap_info(2)
        dump.class_dump(100)
        dump.instance(500, 100, 16)
        dump.primitive_array(501, 8, 1000)
        dump.heap_info(1)
        dump.root(600)
        dump.instance(601, 100, 16)
        dump.instance(602, 100, 16)
        dump.object_array(603, 101, 10)
        dump.primitive_array(604, 8, 100)
        dump.primitive_array(605, 10, 50, data=False)

        classes = idle_memory.java_heap_classes(io.BytesIO(dump.bytes()))

        self.assertEqual({"bytes": 2 * (8 + 16), "objects": 2}, classes["dev.pam.Node"])
        self.assertEqual({"bytes": 12 + 40, "objects": 1}, classes["java.lang.Object[]"])
        self.assertEqual({"bytes": 12 + 100, "objects": 1}, classes["byte[]"])
        self.assertEqual({"bytes": 12 + 200, "objects": 1}, classes["int[]"])
        self.assertEqual("int[]", next(iter(classes)))

    def test_not_an_hprof(self) -> None:
        with self.assertRaisesRegex(ValueError, "not an hprof"):
            idle_memory.java_heap_classes(io.BytesIO(b"PK\3\4\0"))


class ReportTest(unittest.TestCase):
    def test_report_from_the_benchmark_output_of_both_apps(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            for app, scudo, chunks, rss_anon in (("pam", 9000, 6000, 20000), ("native", 5000, 0, 10000)):
                directory = root / app
                directory.mkdir()
                for index in range(3):
                    smaps = smaps_entry(0x7000_2000_0000, 16384, "rw-p", "[anon:scudo:primary]", scudo + index)
                    if chunks:
                        smaps += smaps_entry(0x7000_4000_0000, 8192, "rw-p", "", chunks)
                    (directory / f"idleMemory-{index}-smaps.txt").write_text(smaps)
                    (directory / f"idleMemory-{index}-status.txt").write_text(
                        f"Name:\tx\nVmRSS:\t{rss_anon + 1000} kB\nRssAnon:\t{rss_anon} kB\nRssShmem:\t12 kB\n"
                    )
                    (directory / f"idleMemory-{index}-meminfo.txt").write_text(MEMINFO)
                metrics = {"memoryRssAnonLastKb": {"median": rss_anon}}
                if app == "pam":
                    metrics["phpHeapKb"] = {"minimum": 4096, "median": 6144, "maximum": 6144}
                (directory / "benchmarkData.json").write_text(
                    json.dumps({"benchmarks": [{"name": "idleMemory", "metrics": metrics}]})
                )

            pam = idle_memory.summarize(root / "pam")
            native = idle_memory.summarize(root / "native")
            report = idle_memory.markdown(pam, native)

        self.assertEqual(3, pam["iterations"])
        self.assertEqual(9001, pam["groups"]["Native malloc (scudo)"]["Anonymous"])
        self.assertEqual(6144, pam["php"]["phpHeapKb"])
        self.assertEqual({}, {k: v for k, v in native["php"].items() if k.startswith("php")})
        self.assertIn("| Zend MM chunks (PHP heap) | 6,000 | 0 | +6,000 |", report)
        self.assertIn("| **RssAnon (/proc status)** | 20,000 | 10,000 | +10,000 |", report)
        self.assertIn("Named groups explain +10,000 of the +10,000 KiB (100%).", report)
        self.assertIn("- `phpHeapKb`: 6,144", report)

    def test_report_from_real_emulator_snapshots(self) -> None:
        # One idle launch of each app (run 49388698495, API 34 emulator), smaps
        # trimmed to the mappings with resident memory: the groups must still
        # add up to /proc/<pid>/status and name where PAM's extra memory goes.
        # The engine is mapped from base.apk (extractNativeLibs=false).
        pam = idle_memory.summarize(FIXTURES / "pam", engine_in_apk=True)
        native = idle_memory.summarize(FIXTURES / "native")
        report = idle_memory.markdown(pam, native)

        self.assertIn("| Native malloc (scudo) | 16,652 | 14,192 | +2,460 |", report)
        self.assertIn("| Zend MM chunks (PHP heap) | 2,468 | 0 | +2,468 |", report)
        self.assertIn("| PAM engine .so (.data, .bss, relro) | 636 | 0 | +636 |", report)
        self.assertIn("| Other .so (.data, .bss, relro) | 2,120 | 2,088 | +32 |", report)
        self.assertIn("| Dex, OAT, ART files | 24 | 12 | +12 |", report)
        self.assertIn("| **RssAnon (/proc status)** | 47,448 | 42,128 | +5,320 |", report)
        self.assertIn("OPcache shared memory resident 8,728 KiB", report)
        # Pss counts the OPcache shared memory (Other dev) that RssAnon leaves out.
        self.assertIn("| Other dev | 8,746 | 14 | +8,732 |", report)
        self.assertIn("| TOTAL | 53,148 | 32,419 | +20,729 |", report)
        self.assertIn("PAM − native +20,729 KiB (+20.24 MiB)", report)
        for summary in (pam, native):
            # The trimmed smaps keeps every anonymous page: its total is the
            # one of the full file, within 2% of RssAnon (which /proc samples
            # a moment earlier).
            self.assertEqual(summary["smapsAnonymousKb"], sum(values.get("Anonymous", 0) for values in summary["groups"].values()))
            self.assertLess(abs(summary["smapsAnonymousKb"] - summary["rssAnonKb"]), summary["rssAnonKb"] * 0.02)
        self.assertEqual(47956, pam["smapsAnonymousKb"])
        self.assertEqual(42308, native["smapsAnonymousKb"])

    def test_missing_snapshots_fail(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            with self.assertRaisesRegex(ValueError, "no idleMemory"):
                idle_memory.summarize(Path(temporary))


class TargetTest(unittest.TestCase):
    SCRIPT = Path(__file__).resolve().parent / "idle_memory.py"

    def run_script(self, pam: Path, native: Path, output: Path) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [sys.executable, str(self.SCRIPT), "--pam", str(pam), "--native", str(native), "--output", str(output), "--fail-above-target"],
            capture_output=True,
            text=True,
            check=False,
        )

    def test_target_is_native_plus_15_mb(self) -> None:
        self.assertEqual(14648, idle_memory.TARGET_PSS_TOTAL_DIFFERENCE_KB)

    def test_pss_total_at_the_target_passes_and_one_kib_above_fails(self) -> None:
        target = idle_memory.TARGET_PSS_TOTAL_DIFFERENCE_KB
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            write_idle_snapshots(root / "native", 36000)
            write_idle_snapshots(root / "at", 36000 + target)
            write_idle_snapshots(root / "above", 36000 + target + 1)
            native = idle_memory.summarize(root / "native")
            at = idle_memory.summarize(root / "at", engine_in_apk=True)
            above = idle_memory.summarize(root / "above", engine_in_apk=True)

        self.assertEqual(target, idle_memory.pss_total_difference(at, native))
        self.assertIsNone(idle_memory.target_failure(at, native))
        self.assertEqual(
            "idle memory target missed: Pss Total PAM − native +14,649 KiB exceeds +14,648 KiB (native + 15 MB, board #702)",
            idle_memory.target_failure(above, native),
        )

    def test_missing_pss_total_fails_the_target(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            write_idle_snapshots(root / "native", 36000)
            native = idle_memory.summarize(root / "native")
        pam = {"meminfo": {"TOTAL": {"Pss Total": 0}}}

        self.assertIsNone(idle_memory.pss_total_difference(pam, native))
        self.assertIn("no Pss Total", idle_memory.target_failure(pam, native))

    def test_real_snapshots_above_the_target_fail_after_writing_the_report(self) -> None:
        # Run 49388698495 predates the interned strings buffer and OPcache
        # changes: Pss Total PAM − native +20,729 KiB, over the target.
        with tempfile.TemporaryDirectory() as temporary:
            output = Path(temporary) / "idle-memory.md"
            result = self.run_script(FIXTURES / "pam", FIXTURES / "native", output)
            report = output.read_text(encoding="utf-8")

        self.assertEqual(1, result.returncode)
        self.assertIn("exceeds +14,648 KiB", result.stderr)
        self.assertIn("| TOTAL | 53,148 | 32,419 | +20,729 |", report)
        self.assertIn("The #702 target for idle memory is native + 15 MB (+14,648 KiB).", report)

    def test_snapshots_within_the_target_pass(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            write_idle_snapshots(root / "pam", 48536)
            write_idle_snapshots(root / "native", 36330)
            result = self.run_script(root / "pam", root / "native", root / "idle-memory.md")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("Idle memory target met: Pss Total PAM − native +12,206 KiB.", result.stdout)


if __name__ == "__main__":
    unittest.main()
