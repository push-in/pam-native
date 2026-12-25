from __future__ import annotations

import struct
import tempfile
import unittest
from pathlib import Path

import native_heap

ENGINE_BUILD_ID = "4d89fcea2cc382307a0540491091468e2da05667"
APK = "/data/app/~~abc==/dev.pam.showcase-xyz==/base.apk"


def hexed(text: str) -> str:
    return text.encode("utf-8").hex().upper()


def fake_query(tables: dict[str, list[dict[str, str]]]) -> native_heap.Query:
    def run(sql: str) -> list[dict[str, str]]:
        if "heap_profile_allocation" in sql:
            return tables["allocations"]
        if "stack_profile_frame" in sql:
            return tables["frames"]
        return tables["callsites"]

    return run


def frame(identifier: int, name: str, mapping: str, rel_pc: int, build_id: str = "") -> dict[str, str]:
    return {
        "id": str(identifier),
        "name": hexed(name) if name else "",
        "mapping": hexed(mapping),
        "build_id": build_id,
        "rel_pc": str(rel_pc),
        "load_bias": "0",
    }


# Two stacks of the PAM app, as the tables of a heapprofd trace hold them
# (callsite ids from the root down; the leaf is the allocator):
#   1 JNI entry (named by the device) > 2 0x2000 (stripped) > 3 malloc   (6 KiB, 1 KiB freed)
#   1 JNI entry > 4 0x3000 (stripped) > 5 operator new > 6 malloc       (2 KiB)
#   7 libhwui frame > 8 malloc                                           (3 KiB, all freed)
PAM_TABLES = {
    "allocations": [
        {"callsite": "3", "bytes": str(5 * 1024), "allocations": "5"},
        {"callsite": "6", "bytes": str(2 * 1024), "allocations": "2"},
        {"callsite": "8", "bytes": "0", "allocations": "0"},
    ],
    "callsites": [
        {"id": "1", "parent": "[NULL]", "frame": "10"},
        {"id": "2", "parent": "1", "frame": "11"},
        {"id": "3", "parent": "2", "frame": "12"},
        {"id": "4", "parent": "1", "frame": "13"},
        {"id": "5", "parent": "4", "frame": "14"},
        {"id": "6", "parent": "5", "frame": "12"},
        {"id": "7", "parent": "[NULL]", "frame": "15"},
        {"id": "8", "parent": "7", "frame": "12"},
    ],
    "frames": [
        frame(10, "Java_dev_pam_nativeapp_PamRuntime_start", APK, 0x1000, ENGINE_BUILD_ID),
        frame(11, "", APK, 0x2000, ENGINE_BUILD_ID),
        frame(12, "malloc", "/apex/com.android.runtime/lib64/bionic/libc.so", 0x40),
        frame(13, "", APK, 0x3000, ENGINE_BUILD_ID),
        frame(14, "operator new(unsigned long)", "/system/lib64/libc++.so", 0x80),
        frame(15, "android::uirenderer::Foo", "/system/lib64/libhwui.so", 0x90),
    ],
}

NATIVE_TABLES = {
    "allocations": [{"callsite": "2", "bytes": str(4 * 1024), "allocations": "4"}],
    "callsites": [
        {"id": "1", "parent": "[NULL]", "frame": "20"},
        {"id": "2", "parent": "1", "frame": "21"},
    ],
    "frames": [
        frame(20, "android::uirenderer::Foo", "/system/lib64/libhwui.so", 0x90),
        frame(21, "malloc", "/apex/com.android.runtime/lib64/bionic/libc.so", 0x40),
    ],
}


def symbolizer(names: dict[int, str]) -> native_heap.Symbolize:
    def run(path: Path, addresses: list[int]) -> dict[int, str]:
        return {address: names[address] for address in addresses if address in names}

    return run


def elf(build_id: bytes, symtab: bool) -> bytes:
    """A minimal ELF64 little-endian file: a GNU build-ID note section and, optionally, a symtab."""
    note = struct.pack("<III", 4, len(build_id), 3) + b"GNU\0" + build_id
    header_size, section_size = 64, 64
    note_offset = header_size
    sections = [b"\0" * section_size]
    sections.append(struct.pack("<IIQQQQIIQQ", 0, 7, 0, 0, note_offset, len(note), 0, 0, 4, 0))
    if symtab:
        sections.append(struct.pack("<IIQQQQIIQQ", 0, 2, 0, 0, note_offset, 0, 0, 0, 8, 24))
    shoff = note_offset + len(note)
    header = b"\x7fELF" + bytes([2, 1, 1]) + b"\0" * 9
    header += struct.pack("<HHIQQQIHHHHHH", 3, 62, 1, 0, 0, shoff, 0, 64, 56, 0, section_size, len(sections), 0)
    return header + note + b"".join(sections)


class NativeHeapTest(unittest.TestCase):
    def profile(self, tables: dict[str, list[dict[str, str]]]) -> native_heap.Profile:
        return native_heap.load_profile(fake_query(tables))

    def test_charges_the_first_frame_above_the_allocator(self) -> None:
        profile = self.profile(PAM_TABLES)
        self.assertEqual({"base.apk": 7 * 1024}, native_heap.by_library(profile))

    def test_freed_callsites_do_not_count(self) -> None:
        profile = self.profile(PAM_TABLES)
        self.assertEqual([3, 6], sorted(callsite for callsite, _ in native_heap.live_callsites(profile)))

    def test_symbolizes_stripped_frames_and_checks_the_device_names(self) -> None:
        profile = self.profile(PAM_TABLES)
        names = {
            0x1000: "Java_dev_pam_nativeapp_PamRuntime_start",
            0x2000: "zend_startup_module_ex",
            0x3000: "pam_tree_encoder_new(unsigned long)",
        }
        files = {ENGINE_BUILD_ID: Path("/build/obj/x86_64/libpam_native_android.so")}
        check = native_heap.symbolize(profile, files, symbolizer(names))
        entry = check["libraries"]["libpam_native_android.so"]
        self.assertEqual((1, 1, 3, "rel_pc"), (entry["agree"], entry["deviceNamed"], entry["symbolized"], entry["convention"]))
        self.assertEqual({"libpam_native_android.so": 7 * 1024}, native_heap.by_library(profile))
        functions = native_heap.by_function(profile, {"libpam_native_android.so"})
        self.assertEqual(7 * 1024, functions[("libpam_native_android.so", "Java_dev_pam_nativeapp_PamRuntime_start")])
        self.assertEqual(5 * 1024, functions[("libpam_native_android.so", "zend_startup_module_ex")])
        self.assertEqual(2 * 1024, functions[("libpam_native_android.so", "pam_tree_encoder_new(unsigned long)")])

    def test_picks_the_load_bias_convention_the_device_names_confirm(self) -> None:
        tables = {**PAM_TABLES, "frames": [dict(row) for row in PAM_TABLES["frames"]]}
        for row in tables["frames"]:
            if row["build_id"]:
                row["load_bias"] = str(0x100)
        profile = self.profile(tables)
        names = {0x1100: "Java_dev_pam_nativeapp_PamRuntime_start", 0x2100: "zend_startup_module_ex"}
        files = {ENGINE_BUILD_ID: Path("/build/libpam_native_android.so")}
        check = native_heap.symbolize(profile, files, symbolizer(names))
        self.assertEqual("rel_pc + load_bias (0x100)", check["libraries"]["libpam_native_android.so"]["convention"])
        functions = native_heap.by_function(profile, {"libpam_native_android.so"})
        self.assertEqual(5 * 1024, functions[("libpam_native_android.so", "zend_startup_module_ex")])

    def test_device_name_matches_a_demangled_name_with_parameters(self) -> None:
        self.assertTrue(native_heap.same_function("pam::Bridge::start", "pam::Bridge::start(_JNIEnv*)"))
        self.assertFalse(native_heap.same_function("pam::Bridge::start", "pam::Bridge::stop(_JNIEnv*)"))

    def test_reads_the_build_id_and_prefers_the_copy_with_a_symtab(self) -> None:
        build_id = bytes.fromhex(ENGINE_BUILD_ID)
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "stripped").mkdir()
            (root / "obj").mkdir()
            (root / "stripped" / "libpam_native_android.so").write_bytes(elf(build_id, symtab=False))
            (root / "obj" / "libpam_native_android.so").write_bytes(elf(build_id, symtab=True))
            (root / "obj" / "libother.so").write_bytes(elf(b"\x01\x02", symtab=False))
            self.assertEqual(ENGINE_BUILD_ID, native_heap.read_build_id(root / "stripped" / "libpam_native_android.so"))
            self.assertEqual(
                {ENGINE_BUILD_ID: root / "obj" / "libpam_native_android.so"},
                native_heap.symbol_files([root]),
            )

    def test_report_compares_libraries_and_lists_engine_functions(self) -> None:
        names = {0x1000: "Java_dev_pam_nativeapp_PamRuntime_start", 0x2000: "zend_startup_module_ex"}
        files = {ENGINE_BUILD_ID: Path("/build/libpam_native_android.so")}
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for app in ("pam", "native"):
                (root / app).mkdir()
                (root / app / native_heap.TRACE_NAME).write_bytes(b"")
            queries = {root / "pam" / native_heap.TRACE_NAME: PAM_TABLES, root / "native" / native_heap.TRACE_NAME: NATIVE_TABLES}
            query_for = lambda trace: fake_query(queries[trace])  # noqa: E731
            pam = native_heap.summarize(root / "pam", query_for, files, symbolizer(names))
            native = native_heap.summarize(root / "native", query_for, {}, None)
        assert pam is not None and native is not None
        self.assertEqual(7 * 1024, pam["unreleasedBytes"])
        self.assertEqual(7, pam["unreleasedAllocations"])
        report = native_heap.markdown(pam, native)
        self.assertIn("| `libpam_native_android.so` | 7 | 0 | +7 |", report)
        self.assertIn("| `libhwui.so` | 0 | 4 | −4 |", report)
        self.assertIn("| **Total** | 7 | 4 | +3 |", report)
        self.assertIn("| `zend_startup_module_ex` | 5 | 71% |", report)
        # The frame at 0x3000 has no name: it is listed by address.
        self.assertIn("| `0x3000` | 2 | 29% |", report)
        self.assertIn("1 of 1 frames the device named get the same name", report)

    def test_report_says_when_a_trace_is_missing(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            report = native_heap.markdown(None, None)
            self.assertIsNone(native_heap.summarize(Path(directory), lambda _: fake_query(NATIVE_TABLES), {}, None))
            self.assertIsNone(native_heap.missing_reason(Path(directory)))
            (Path(directory) / native_heap.MISSING_NAME).write_text("adb install of app-benchmark.apk failed\n")
            reason = native_heap.missing_reason(Path(directory))
        self.assertIn("No heapprofd trace for PAM Native (`heap.pftrace`): see the `measure` log.", report)
        self.assertIn("No heapprofd trace for native (`heap.pftrace`): see the `measure` log.", report)
        self.assertEqual("adb install of app-benchmark.apk failed", reason)
        named = native_heap.markdown(None, None, {"PAM Native": reason, "native": None})
        self.assertIn("No heapprofd trace for PAM Native (`heap.pftrace`): adb install of app-benchmark.apk failed.", named)
        self.assertIn("No heapprofd trace for native (`heap.pftrace`): see the `measure` log.", named)


if __name__ == "__main__":
    unittest.main()
