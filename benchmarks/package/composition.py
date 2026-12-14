#!/usr/bin/env python3
"""Where the bytes of an Android application go.

``apk`` splits one or more APKs into components and reports, per component,
the uncompressed bytes, the bytes inside the APK and a download estimate
(every entry deflated at level 9, because Play compresses for download the
entries an APK stores uncompressed, such as page-aligned native libraries).

``map`` attributes the allocated sections of an lld ``-Map`` of
``libpam_native_android.so`` to the PHP engine, each PHP extension, the
Pam Native C engine, the JNI bridge and the NDK runtime. Objects of
``libphp.a`` are placed by looking their source file up in a PHP source tree.

    python3 benchmarks/package/composition.py apk dist/app.apk baseline.apk
    python3 benchmarks/package/composition.py map pam_native_android.map \\
        --php-source php-8.5.13 --runtime-json runtime/android/8.5.13-r1/arm64-v8a/runtime.json
"""

from __future__ import annotations

import argparse
import collections
import json
import os
import re
import sys
import zipfile
import zlib
from pathlib import Path
from typing import Iterable

# Extensions PHP always builds in, whatever `--disable-all` says.
ALWAYS_BUILT = ("standard", "date", "pcre", "spl", "hash", "random", "json", "reflection", "lexbor", "uri")
EXTENSION_LABELS = {
    "date": "php ext/date (timelib, built-in tz database)",
    "lexbor": "php ext/lexbor (URL, IDNA, encodings)",
    "pcre": "php ext/pcre (PCRE2)",
}
# Output sections that take no bytes in the stripped library.
NOT_IN_FILE = {".bss", ".tbss", ".comment", ".relro_padding", ".symtab", ".strtab", ".shstrtab"}
MAP_COLUMNS = ("text", "rodata", "data", "eh_frame", "other")


def apk_component(name: str) -> str:
    if name.startswith("lib/"):
        return "native libraries (lib/)"
    if name.endswith(".dex"):
        return "DEX (Kotlin/Java code)"
    if name == "assets/pam-bundle.pnb":
        return "PHP code pack (assets/pam-bundle.pnb)"
    if name.startswith("assets/pam/"):
        return "PHP project files outside the pack (assets/pam/)"
    if name.startswith("assets/"):
        return "other assets"
    if name.startswith("res/") or name == "resources.arsc":
        return "resources"
    if name.startswith(("META-INF/", "kotlin/")) or name.endswith(".properties"):
        return "metadata (META-INF/, kotlin/)"
    return "other (manifest, profiles)"


def apk_composition(path: Path) -> dict:
    groups: dict[str, list[int]] = collections.defaultdict(lambda: [0, 0, 0, 0])
    with zipfile.ZipFile(path) as archive:
        for entry in archive.infolist():
            if entry.is_dir():
                continue
            row = groups[apk_component(entry.filename)]
            compressor = zlib.compressobj(9)
            deflated = 0
            with archive.open(entry) as stream:
                while chunk := stream.read(1 << 20):
                    deflated += len(compressor.compress(chunk))
            deflated += len(compressor.flush())
            row[0] += 1
            row[1] += entry.file_size
            row[2] += entry.compress_size
            row[3] += deflated
    components = {
        name: {"files": row[0], "uncompressed": row[1], "inApk": row[2], "download": row[3]}
        for name, row in sorted(groups.items(), key=lambda item: (-item[1][2], item[0]))
    }
    totals = {key: sum(component[key] for component in components.values()) for key in ("files", "uncompressed", "inApk", "download")}
    return {"apk": path.name, "bytes": path.stat().st_size, "components": components, "total": totals}


def apk_markdown(report: dict) -> str:
    lines = [
        f"### {report['apk']}: {report['bytes']:,} bytes",
        "",
        "| Component | Files | Uncompressed | In the APK | Download estimate |",
        "| --- | ---: | ---: | ---: | ---: |",
    ]
    for name, row in report["components"].items():
        lines.append(f"| {name} | {row['files']} | {row['uncompressed']:,} | {row['inApk']:,} | {row['download']:,} |")
    total = report["total"]
    lines.append(f"| **total** | {total['files']} | {total['uncompressed']:,} | {total['inApk']:,} | {total['download']:,} |")
    return "\n".join(lines)


def source_index(php_source: Path, extensions: Iterable[str]) -> dict[str, str]:
    """Object basename -> source directory, limited to what the runtime builds."""
    built = set(ALWAYS_BUILT) | set(extensions)
    index: dict[str, str] = {}
    for directory, _, files in os.walk(php_source):
        relative = Path(directory).relative_to(php_source).parts
        if not relative or relative[0] not in ("Zend", "main", "TSRM", "sapi", "ext"):
            continue
        if relative[0] == "ext" and (len(relative) < 2 or relative[1] not in built):
            continue
        if relative[0] == "sapi" and (len(relative) < 2 or relative[1] != "embed"):
            continue
        for file in sorted(files):
            stem, suffix = os.path.splitext(file)
            # Bison and re2c outputs keep the stem of their grammar.
            if suffix in (".c", ".S", ".y", ".l", ".re"):
                index.setdefault(stem, "/".join(relative))
    return index


def php_component(member: str, index: dict[str, str]) -> str:
    stem = os.path.splitext(member)[0]
    # libtool prefixes lexbor objects whose basename repeats (array.c, url.c...).
    directory = "ext/lexbor" if re.match(r"lt\d+-", stem) else index.get(stem)
    if directory is None:
        return "php (unattributed object)"
    parts = directory.split("/")
    if parts[0] == "ext":
        extension = parts[1]
        if extension == "opcache" and len(parts) > 2 and parts[2] == "jit":
            return "php ext/opcache JIT"
        return EXTENSION_LABELS.get(extension, f"php ext/{extension}")
    if parts[0] == "Zend":
        return "php Zend engine"
    return "php main, TSRM, embed SAPI"


def input_component(source: str, index: dict[str, str]) -> str:
    archive = re.match(r"(.*)\(([^()]+)\)$", source)
    if archive and archive.group(1).endswith("libphp.a"):
        return php_component(archive.group(2), index)
    name = os.path.basename(archive.group(1) if archive else source)
    if name == "libpam_native_engine.a" or "/engine/src/" in source:
        return "Pam Native engine (C)"
    if "pam_android_bridge" in source or "pam_tree_encoder" in source:
        return "Pam Native JNI bridge (C++)"
    if source == "<internal>":
        return "linker-made (merged strings, relocations, dynamic symbols, PLT)"
    return "NDK runtime (libc++, compiler-rt, crt)"


OUTPUT_SECTION = re.compile(r"^\s*[0-9a-f]+\s+[0-9a-f]+\s+([0-9a-f]+)\s+\d+\s(\.\S+)$")
INPUT_SECTION = re.compile(r"^\s*[0-9a-f]+\s+[0-9a-f]+\s+([0-9a-f]+)\s+\d+\s{9}(\S.*?):\((\S+)\)$")
SYNTHETIC = re.compile(r"^\s*[0-9a-f]+\s+[0-9a-f]+\s+([0-9a-f]+)\s+\d+\s{9}(<internal>)(?::\((\S+)\))?$")


def column(section: str) -> str:
    if section in (".text", ".rodata", ".eh_frame"):
        return section[1:]
    if section in (".data", ".data.rel.ro"):
        return "data"
    return "other"


def map_composition(lines: Iterable[str], index: dict[str, str]) -> dict:
    components: dict[str, collections.Counter] = collections.defaultdict(collections.Counter)
    sections: collections.Counter = collections.Counter()
    current: str | None = None
    for line in lines:
        line = line.rstrip("\n")
        output = OUTPUT_SECTION.match(line)
        if output:
            current = output.group(2)
            if current not in NOT_IN_FILE and not current.startswith(".debug"):
                sections[current] += int(output.group(1), 16)
            continue
        if current is None or current in NOT_IN_FILE or current.startswith(".debug"):
            continue
        entry = INPUT_SECTION.match(line) or SYNTHETIC.match(line)
        if not entry:
            continue
        components[input_component(entry.group(2), index)][column(current)] += int(entry.group(1), 16)
    rows = {
        name: {key: counter[key] for key in MAP_COLUMNS} | {"bytes": sum(counter.values())}
        for name, counter in components.items()
    }
    rows = dict(sorted(rows.items(), key=lambda item: (-item[1]["bytes"], item[0])))
    return {"components": rows, "total": sum(row["bytes"] for row in rows.values()), "sections": dict(sections.most_common())}


def map_markdown(report: dict) -> str:
    total = report["total"] or 1
    lines = [
        "| Component | Bytes | Share | .text | .rodata | .data, .data.rel.ro | .eh_frame | other |",
        "| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |",
    ]
    for name, row in report["components"].items():
        cells = " | ".join(f"{row[key]:,}" for key in MAP_COLUMNS)
        lines.append(f"| {name} | {row['bytes']:,} | {100 * row['bytes'] / total:.1f}% | {cells} |")
    lines.append(f"| **total** | {report['total']:,} | | | | | | |")
    return "\n".join(lines)


def main(arguments: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    commands = parser.add_subparsers(dest="command", required=True)
    apk = commands.add_parser("apk", help="components of one or more APKs")
    apk.add_argument("apks", nargs="+", type=Path)
    apk.add_argument("--json", action="store_true", help="print JSON instead of Markdown")
    linker = commands.add_parser("map", help="components of libpam_native_android.so from an lld -Map")
    linker.add_argument("map", type=Path)
    linker.add_argument("--php-source", type=Path, required=True, help="extracted php-X.Y.Z source tree")
    linker.add_argument("--runtime-json", type=Path, help="runtime.json of the PHP Android runtime (its extensions)")
    linker.add_argument("--json", action="store_true", help="print JSON instead of Markdown")
    options = parser.parse_args(arguments)

    if options.command == "apk":
        reports = [apk_composition(path) for path in options.apks]
        print(json.dumps(reports, indent=2) if options.json else "\n\n".join(apk_markdown(report) for report in reports))
        return 0

    if not (options.php_source / "Zend").is_dir():
        parser.error(f"{options.php_source} is not a PHP source tree (no Zend/)")
    extensions: list[str] = []
    if options.runtime_json is not None:
        extensions = json.loads(options.runtime_json.read_text(encoding="utf-8"))["extensions"]
    index = source_index(options.php_source, extensions)
    with options.map.open(encoding="utf-8", errors="replace") as stream:
        report = map_composition(stream, index)
    print(json.dumps(report, indent=2) if options.json else map_markdown(report))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
