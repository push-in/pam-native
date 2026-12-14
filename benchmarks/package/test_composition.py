from __future__ import annotations

import io
import json
import subprocess
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path


ROOT = Path(__file__).resolve().parent
SCRIPT = ROOT / "composition.py"
sys.path.insert(0, str(ROOT))
import composition  # noqa: E402

ARCHIVE = "/sdk/runtime/android/8.5.13-r1/arm64-v8a/lib/libphp.a"
# Excerpt of an lld -Map of libpam_native_android.so (sizes in hex).
MAP = f"""\
             VMA              LMA     Size Align Out     In      Symbol
             2f8              2f8     1d10     8 .dynsym
             2f8              2f8     1d10     8         <internal>:(.dynsym)
            31a8             31a8    b1900     8 .rela.dyn
            31a8             31a8    b1900     8         <internal>:(.rela.dyn)
           b8140            b8140      3e8    16 .rodata
           b8140            b8140      100     4         {ARCHIVE}(unicode.o):(.rodata.lxb_unicode_table)
           b8140            b8140      100     1                 lxb_unicode_table
           b8240            b8240       c8     4         {ARCHIVE}(parse_tz.o):(.rodata.timelib_timezone_db_data_builtin)
           b8308            b8308       20     1         <internal>:(.rodata)
           b8328            b8328      200     8         libpam_native_engine.a(layout.c.o):(.rodata.table)
          31fa10           31fa10      560     16 .text
          31fa10           31fa10      400     4         {ARCHIVE}(zend_execute.o):(.text.execute_ex)
          31fe10           31fe10       80     4         {ARCHIVE}(zend_jit.o):(.text.zend_jit)
          31fe90           31fe90       40     4         {ARCHIVE}(lt19-array.o):(.text.lexbor_array_push)
          31fed0           31fed0       60     4         CMakeFiles/pam_native_android.dir/pam_android_bridge.cpp.o:(.text.JNI_OnLoad)
          31ff30           31ff30       20     4         {ARCHIVE}(mystery.o):(.text.unknown)
          31ff50           31ff50       20     4         /ndk/sysroot/usr/lib/aarch64-linux-android/26/crtbegin_so.o:(.text)
          805390           805390       30     8 .data.rel.ro
          805390           805390       30     8         {ARCHIVE}(multi.o):(.data.rel.ro.lxb_encoding_multi_big5_map)
          8966b8           8966b8       10     8 .data
          8966b8           8966b8       10     8         {ARCHIVE}(basic_functions.o):(.data.basic_functions_module)
          949a50           949a50     1000    16 .bss
          949a50           949a50     1000    16         {ARCHIVE}(zend_alloc.o):(.bss.heap)
               0                0      400     1 .debug_info
               0                0      400     1         {ARCHIVE}(zend_execute.o):(.debug_info)
               0                0      100     1 .symtab
               0                0      100     1         <internal>:(.symtab)
"""


def php_tree(root: Path) -> Path:
    files = [
        "Zend/zend_execute.c",
        "ext/opcache/jit/zend_jit.c",
        "ext/lexbor/lexbor/unicode/unicode.c",
        "ext/lexbor/lexbor/encoding/multi.c",
        # The same basename in an extension the runtime does not build.
        "ext/curl/multi.c",
        "ext/date/lib/parse_tz.c",
        "ext/standard/basic_functions.c",
        "sapi/cli/zend_execute.c",
    ]
    for file in files:
        path = root / "php" / file
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("", encoding="utf-8")
    return root / "php"


class MapCompositionTests(unittest.TestCase):
    def report(self) -> dict:
        with tempfile.TemporaryDirectory() as directory:
            index = composition.source_index(php_tree(Path(directory)), ["opcache"])
        return composition.map_composition(io.StringIO(MAP), index)

    def test_attributes_each_object_to_its_component_and_column(self) -> None:
        rows = self.report()["components"]
        self.assertEqual(rows["php Zend engine"]["text"], 0x400)
        self.assertEqual(rows["php ext/opcache JIT"]["text"], 0x80)
        lexbor = rows["php ext/lexbor (URL, IDNA, encodings)"]
        # multi.o is lexbor's, not ext/curl's: curl is not built.
        self.assertEqual((lexbor["rodata"], lexbor["data"], lexbor["text"]), (0x100, 0x30, 0x40))
        self.assertEqual(rows["php ext/date (timelib, built-in tz database)"]["rodata"], 0xC8)
        self.assertEqual(rows["php ext/standard"]["data"], 0x10)
        self.assertEqual(rows["Pam Native engine (C)"]["rodata"], 0x200)
        self.assertEqual(rows["Pam Native JNI bridge (C++)"]["text"], 0x60)
        self.assertEqual(rows["NDK runtime (libc++, compiler-rt, crt)"]["text"], 0x20)
        self.assertEqual(rows["php (unattributed object)"]["text"], 0x20)
        linker = rows["linker-made (merged strings, relocations, dynamic symbols, PLT)"]
        self.assertEqual((linker["rodata"], linker["other"]), (0x20, 0x1D10 + 0xB1900))

    def test_skips_sections_that_take_no_file_bytes(self) -> None:
        report = self.report()
        self.assertNotIn(".bss", report["sections"])
        self.assertNotIn(".debug_info", report["sections"])
        self.assertNotIn(".symtab", report["sections"])
        self.assertEqual(report["total"], sum(report["sections"].values()))
        self.assertEqual(report["sections"][".rela.dyn"], 0xB1900)

    def test_components_are_sorted_by_size(self) -> None:
        sizes = [row["bytes"] for row in self.report()["components"].values()]
        self.assertEqual(sizes, sorted(sizes, reverse=True))

    def test_cli_refuses_a_directory_that_is_not_php_source(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            map_file = Path(directory) / "lib.map"
            map_file.write_text(MAP, encoding="utf-8")
            result = subprocess.run(
                [sys.executable, str(SCRIPT), "map", str(map_file), "--php-source", directory],
                text=True,
                capture_output=True,
                check=False,
            )
        self.assertEqual(result.returncode, 2)
        self.assertIn("is not a PHP source tree", result.stderr)

    def test_cli_reads_the_runtime_extensions(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = php_tree(root)
            map_file = root / "lib.map"
            map_file.write_text(MAP, encoding="utf-8")
            runtime = root / "runtime.json"
            runtime.write_text(json.dumps({"extensions": ["ctype"]}), encoding="utf-8")
            result = subprocess.run(
                [sys.executable, str(SCRIPT), "map", str(map_file), "--php-source", str(source), "--runtime-json", str(runtime), "--json"],
                text=True,
                capture_output=True,
                check=False,
            )
        self.assertEqual(result.returncode, 0, result.stderr)
        rows = json.loads(result.stdout)["components"]
        # opcache is not in that runtime, so zend_jit.o stays unattributed.
        self.assertNotIn("php ext/opcache JIT", rows)
        self.assertEqual(rows["php (unattributed object)"]["text"], 0x80 + 0x20)


class ApkCompositionTests(unittest.TestCase):
    def test_splits_an_apk_and_estimates_the_download(self) -> None:
        library = bytes(4096) + b"code" * 256
        with tempfile.TemporaryDirectory() as directory:
            apk = Path(directory) / "app.apk"
            with zipfile.ZipFile(apk, "w") as archive:
                archive.writestr(zipfile.ZipInfo("lib/arm64-v8a/libpam_native_android.so"), library)
                archive.writestr("classes.dex", b"dex\n" * 512, compress_type=zipfile.ZIP_DEFLATED)
                archive.writestr("assets/pam-bundle.pnb", b"PNB1")
                archive.writestr("assets/pam/composer.lock", b"{}")
                archive.writestr("res/layout/a.xml", b"<a/>")
                archive.writestr("resources.arsc", b"arsc")
                archive.writestr("META-INF/MANIFEST.MF", b"m")
                archive.writestr("AndroidManifest.xml", b"x")
            report = composition.apk_composition(apk)
            markdown = subprocess.run(
                [sys.executable, str(SCRIPT), "apk", str(apk)], text=True, capture_output=True, check=True
            ).stdout
        rows = report["components"]
        native = rows["native libraries (lib/)"]
        self.assertEqual((native["uncompressed"], native["inApk"]), (len(library), len(library)))
        self.assertLess(native["download"], len(library) // 4)
        self.assertEqual(rows["resources"]["files"], 2)
        self.assertEqual(rows["PHP code pack (assets/pam-bundle.pnb)"]["uncompressed"], 4)
        self.assertEqual(rows["PHP project files outside the pack (assets/pam/)"]["files"], 1)
        self.assertEqual(report["total"]["files"], 8)
        self.assertEqual(list(rows)[0], "native libraries (lib/)")
        self.assertIn("| **total** | 8 |", markdown)


if __name__ == "__main__":
    unittest.main()
