#!/usr/bin/env python3
"""Where the idle memory of PAM Native goes, against the platform-native app.

Reads what ``PamNativeBenchmark.idleMemory`` saves with
``pamIdleMemoryDetail=true`` (board #732), for each app:

- ``idleMemory-<n>-status.txt``: ``/proc/<pid>/status`` (``RssAnon``, the
  number the ``memoryRssAnonLastKb`` metric samples);
- ``idleMemory-<n>-smaps.txt``: ``/proc/<pid>/smaps``, grouped by mapping;
- ``idleMemory-<n>-meminfo.txt``: ``dumpsys meminfo -d``;
- ``idleMemory-heap.hprof``: one Java heap dump of an idle launch;
- the Macrobenchmark JSON, for the ``php*`` metrics (PHP heap and OPcache
  counters of the Android bridge).

and writes a Markdown table (and ``--json``) of the anonymous memory by
mapping group, median of the iterations, PAM minus native.

With ``--fail-above-target`` it exits with an error, after writing the
report, when the ``dumpsys meminfo`` Pss Total of PAM Native is more than
the #702 target above the native app's (``TARGET_PSS_TOTAL_DIFFERENCE_KB``).
Pss Total is what the system charges the app, shared memory included (the
OPcache, which ``RssAnon`` leaves out), and on the emulator it repeats
within about 100 KiB between runs of the same code.
"""

from __future__ import annotations

import argparse
import json
import re
import statistics
import struct
from collections import defaultdict
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, BinaryIO, Iterable

KIB = 1024
# Board #702: idle memory at most native + 15 MB (15,000,000 bytes).
TARGET_PSS_TOTAL_DIFFERENCE_KB = 15_000_000 // KIB
ZEND_CHUNK = 2 * 1024 * 1024

# Groups of smaps mappings, in table order.
GROUPS = (
    "Java heap (ART spaces)",
    "ART runtime (other dalvik-*)",
    "Native malloc (scudo)",
    "Zend MM chunks (PHP heap)",
    "PAM engine .so (.data, .bss, relro)",
    "Other .so (.data, .bss, relro)",
    "Dex, OAT, ART files",
    "Thread stacks",
    "OPcache shared memory",
    "Graphics",
    "Other named anonymous",
    "Other unnamed anonymous",
    "Other files",
)

PAM_LIBRARIES = ("libpam_native_android.so",)


@dataclass
class Mapping:
    start: int
    end: int
    perms: str
    name: str
    fields: dict[str, int] = field(default_factory=dict)
    flags: tuple[str, ...] = ()

    @property
    def size(self) -> int:
        return self.end - self.start


HEADER = re.compile(
    r"^(?P<start>[0-9a-f]+)-(?P<end>[0-9a-f]+)\s+(?P<perms>\S+)\s+\S+\s+\S+\s+\d+\s*(?P<name>.*)$"
)
FIELD = re.compile(r"^(?P<key>[A-Za-z_]+):\s+(?P<value>\d+) kB$")


def parse_smaps(text: str) -> list[Mapping]:
    mappings: list[Mapping] = []
    for line in text.splitlines():
        header = HEADER.match(line)
        if header:
            mappings.append(
                Mapping(
                    int(header["start"], 16),
                    int(header["end"], 16),
                    header["perms"],
                    header["name"].strip(),
                )
            )
            continue
        if not mappings:
            continue
        if line.startswith("VmFlags:"):
            mappings[-1].flags = tuple(line.split()[1:])
            continue
        value = FIELD.match(line)
        if value:
            mappings[-1].fields[value["key"]] = int(value["value"])
    if not mappings:
        raise ValueError("no mapping in smaps (was it read without root?)")
    return mappings


def classify(mappings: list[Mapping], engine_in_apk: bool = False) -> list[tuple[str, Mapping]]:
    """The group of each mapping.

    Android names the ``.bss`` of a library ``[anon:.bss]`` right after the
    library's own mappings: it goes with that library. A library the linker
    maps straight from the APK (``extractNativeLibs=false``, AGP's default)
    has no ``.so`` name: its segments carry the APK's path, see
    ``apk_libraries``. Zend MM maps 2 MiB
    chunks aligned to 2 MiB without a name; adjacent chunks merge into one
    mapping, so an unnamed private mapping of whole aligned chunks counts as
    the PHP heap (the ``phpHeapKb`` counter checks it). PHP 8.3+ names
    both on Linux (``zend_mmap_set_name``): ``[anon:zend_alloc]`` and
    ``opcache_shm``; the alignment rule is the fallback for unnamed ones.
    """
    result: list[tuple[str, Mapping]] = []
    in_apk = apk_libraries(mappings, engine_in_apk)
    last_file = ""
    for index, mapping in enumerate(mappings):
        name = mapping.name
        group: str
        if index in in_apk:
            group = in_apk[index]
        elif name.startswith("[anon:zend_alloc"):
            group = "Zend MM chunks (PHP heap)"
        elif "opcache_shm" in name or name.startswith("[anon:opcache"):
            group = "OPcache shared memory"
        elif name in ("[anon:.bss]", "[anon:.bss]:") and last_file:
            group = library_group(last_file)
        elif name.endswith(".so") or ".so (deleted)" in name:
            group = library_group(name)
        elif name.startswith("[anon:dalvik-"):
            space = name.removeprefix("[anon:dalvik-")
            group = (
                "Java heap (ART spaces)"
                if re.match(r"(main|large object|non moving|zygote|free list large object|region|alloc) space", space)
                and not re.search(r"bitmap|mark stack|card table", space)
                else "ART runtime (other dalvik-*)"
            )
        elif name.startswith(("[anon:scudo:", "[anon:libc_malloc", "[anon:GWP-ASan")):
            group = "Native malloc (scudo)"
        elif name.startswith(("[anon:stack_and_tls:", "[stack]", "[anon:thread signal stack")):
            group = "Thread stacks"
        elif re.search(r"\.(art|oat|odex|vdex|dex|jar|apk)$", name) or name.startswith(
            ("/memfd:jit-cache", "/memfd:jit-zygote-cache", "[anon:dalvik-jit")
        ):
            group = "Dex, OAT, ART files"
        elif is_shared_anonymous(mapping):
            group = "OPcache shared memory"
        elif name.startswith(("/dev/kgsl", "/dev/dri", "/dev/mali", "/dmabuf", "[anon:dmabuf", "/dev/goldfish")) or "gralloc" in name:
            group = "Graphics"
        elif name == "" and is_zend_chunk_run(mapping):
            group = "Zend MM chunks (PHP heap)"
        elif name.startswith("["):
            group = "Other named anonymous"
        elif name == "":
            group = "Other unnamed anonymous"
        else:
            group = "Other files"
        if name.startswith("/") and not name.startswith("/dev/"):
            last_file = name
        result.append((group, mapping))
    return result


def apk_libraries(mappings: list[Mapping], engine_in_apk: bool) -> dict[int, str]:
    """The group of each mapping of an ELF library loaded from inside an APK.

    Such a library is a run of private mappings of the same ``.apk``, one of
    them executable (its text; a dex mapped from the APK never is), with the
    linker's ``---p`` gaps and the library's ``[anon:.bss]`` in between:

        r-xp 01a14000 .../base.apk   text
        ---p 00000000                gap
        r--p 02215000 .../base.apk   relro (relocated: anonymous pages)
        r--p 00000000 [anon:.bss]
        rw-p 022a1000 .../base.apk   .data
        rw-p 00000000 [anon:.bss]

    The mapping names no library. With ``engine_in_apk`` (the PAM Native
    app), the run with the largest text is the engine: the core links only
    ``libpam_native_android.so`` (static STL), 8 MB of text, so a plugin's
    library is smaller. Every other run is an other library.
    """
    runs: list[tuple[int, list[int]]] = []
    index = 0
    while index < len(mappings):
        first = mappings[index]
        if not (first.name.endswith(".apk") and first.perms[3:4] == "p"):
            index += 1
            continue
        members = [index]
        text = 0
        writable = False
        cursor = index
        while cursor < len(mappings):
            mapping = mappings[cursor]
            if mapping.name == first.name and mapping.perms[3:4] == "p":
                # Segments come read-only, text, relro, data: a second text,
                # or a read-only segment after the data, starts the next
                # library of the same APK.
                if cursor != index and (
                    ("x" == mapping.perms[2:3] and text) or (writable and "w" != mapping.perms[1:2])
                ):
                    break
                if "x" == mapping.perms[2:3]:
                    text = mapping.size
                writable = writable or "w" == mapping.perms[1:2]
            elif not (
                (mapping.name == "" and mapping.perms == "---p")
                or mapping.name in ("[anon:.bss]", "[anon:.bss]:")
            ):
                break
            if cursor != index:
                members.append(cursor)
            cursor += 1
        # A trailing gap belongs to whatever follows.
        while members and mappings[members[-1]].name == "" and len(members) > 1:
            members.pop()
        if text:
            runs.append((text, members))
        index = cursor
    engine = max(runs, key=lambda run: run[0], default=None) if engine_in_apk else None
    return {
        member: "PAM engine .so (.data, .bss, relro)" if run is engine else "Other .so (.data, .bss, relro)"
        for run in runs
        for member in run[1]
    }


def library_group(path: str) -> str:
    return (
        "PAM engine .so (.data, .bss, relro)"
        if path.rsplit("/", 1)[-1].split(" ")[0] in PAM_LIBRARIES
        else "Other .so (.data, .bss, relro)"
    )


def is_shared_anonymous(mapping: Mapping) -> bool:
    """OPcache's ``mmap(MAP_SHARED | MAP_ANONYMOUS)`` segment."""
    return "s" == mapping.perms[3:4] and (
        mapping.name.startswith(("/dev/zero", "[anon_shmem", "/SYSV", "/memfd:opcache"))
        or mapping.name == ""
    )


def is_zend_chunk_run(mapping: Mapping) -> bool:
    return (
        mapping.perms.startswith("rw")
        and mapping.perms[3:4] == "p"
        and mapping.start % ZEND_CHUNK == 0
        and mapping.size % ZEND_CHUNK == 0
    )


def group_totals(mappings: list[Mapping], engine_in_apk: bool = False) -> dict[str, dict[str, int]]:
    totals: dict[str, dict[str, int]] = {group: defaultdict(int) for group in GROUPS}
    for group, mapping in classify(mappings, engine_in_apk):
        for key in ("Anonymous", "Rss", "Pss", "Shmem", "Swap", "SwapPss", "Private_Dirty"):
            totals[group][key] += mapping.fields.get(key, 0)
        # A shared anonymous page is Shmem, not Anonymous: smaps has no
        # Shmem line per mapping, its Rss is it.
        if group == "OPcache shared memory":
            totals[group]["Shmem"] += mapping.fields.get("Rss", 0)
    return {group: dict(values) for group, values in totals.items()}


def parse_status(text: str) -> dict[str, int]:
    result: dict[str, int] = {}
    for line in text.splitlines():
        match = re.match(r"^(Rss\w+|VmRSS|VmSwap):\s+(\d+) kB", line)
        if match:
            result[match[1]] = int(match[2])
    if "RssAnon" not in result:
        raise ValueError("no RssAnon in /proc/<pid>/status")
    return result


def parse_meminfo(text: str) -> dict[str, dict[str, int]]:
    """Rows of the ``dumpsys meminfo -d`` table, by label and column.

    The column names are the two header lines joined (``Pss Total``,
    ``Private Dirty``, ``Rss Total``, ``Heap Size``...). Rows with fewer
    numbers than columns (no heap columns) fill from the left.
    """
    lines = text.splitlines()
    for index, line in enumerate(lines):
        if re.match(r"^\s+-+(\s+-+)+\s*$", line):
            top, bottom = lines[index - 2], lines[index - 1]
            break
    else:
        raise ValueError("no table in dumpsys meminfo output")
    spans = list(re.finditer(r"-+", line))
    if len(top.split()) == len(bottom.split()) == len(spans):
        columns = [f"{a} {b}" for a, b in zip(top.split(), bottom.split())]
    else:
        columns = [
            f"{top[span.start():span.end()].strip()} {bottom[span.start():span.end()].strip()}".strip()
            for span in spans
        ]
    rows: dict[str, dict[str, int]] = {}
    for row in lines[index + 1:]:
        if row.strip().startswith(("App Summary", "Objects", "SQL", "DATABASES")):
            break
        match = re.match(r"^\s*(?P<label>[A-Za-z.][A-Za-z .()/:_-]*?)\s+(?P<numbers>\d+(\s+\d+)*)\s*$", row)
        if match:
            numbers = [int(number) for number in match["numbers"].split()]
            rows[match["label"].strip()] = dict(zip(columns, numbers))
    if "TOTAL" not in rows:
        raise ValueError("no TOTAL row in dumpsys meminfo output")
    return rows


# hprof, as ART writes it (JAVA PROFILE 1.0.3 plus Android heap records).
PRIMITIVE_SIZES = {4: 1, 5: 2, 6: 4, 7: 8, 8: 1, 9: 2, 10: 4, 11: 8}
PRIMITIVE_NAMES = {4: "boolean", 5: "char", 6: "float", 7: "double", 8: "byte", 9: "short", 10: "int", 11: "long"}
# ART's object header (class pointer and lock word), and an array's length.
OBJECT_HEADER = 8
ARRAY_HEADER = 12


def java_heap_classes(stream: BinaryIO, heap: str = "app") -> dict[str, dict[str, int]]:
    """Shallow bytes and object count by class, in one heap of the dump.

    Shallow size is the instance's field bytes (or array elements) plus
    ART's header: what the object itself occupies, not what it keeps alive.
    ``-g`` dumps (``am dumpheap -g``) hold the objects that survived a GC.
    """
    magic = b""
    while (byte := stream.read(1)) not in (b"\0", b""):
        magic += byte
    if not magic.startswith(b"JAVA PROFILE"):
        raise ValueError("not an hprof file")
    (id_size,) = struct.unpack(">I", stream.read(4))
    stream.read(8)
    id_format = {4: ">I", 8: ">Q"}[id_size]

    def identifier(data: bytes, offset: int) -> int:
        return struct.unpack_from(id_format, data, offset)[0]

    strings: dict[int, str] = {}
    class_names: dict[int, str] = {}
    sizes: dict[str, int] = defaultdict(int)
    counts: dict[str, int] = defaultdict(int)
    # A HEAP DUMP INFO record switches the heap (app, image, zygote) of the
    # records after it, across segments.
    state = {"heap": "app"}
    while True:
        record = stream.read(9)
        if len(record) < 9:
            break
        tag, _, length = struct.unpack(">BII", record)
        body = stream.read(length)
        if tag == 0x01:
            strings[identifier(body, 0)] = body[id_size:].decode("utf-8", "replace")
        elif tag == 0x02:
            class_names[identifier(body, 4)] = strings.get(identifier(body, 8 + id_size), "?").replace("/", ".")
        elif tag in (0x0C, 0x1C):
            walk_heap(body, id_size, identifier, strings, class_names, heap, sizes, counts, state)
    return {
        name: {"bytes": sizes[name], "objects": counts[name]}
        for name in sorted(sizes, key=lambda key: (-sizes[key], key))
    }


def walk_heap(
    body: bytes,
    id_size: int,
    identifier: Any,
    strings: dict[int, str],
    class_names: dict[int, str],
    heap: str,
    sizes: dict[str, int],
    counts: dict[str, int],
    state: dict[str, str],
) -> None:
    fixed = {
        0xFF: id_size, 0x01: 2 * id_size, 0x02: id_size + 8, 0x03: id_size + 8,
        0x04: id_size + 4, 0x05: id_size, 0x06: id_size + 4, 0x07: id_size,
        0x08: id_size + 8, 0x89: id_size, 0x8A: id_size, 0x8B: id_size,
        0x8C: id_size, 0x8D: id_size, 0x8E: id_size + 8, 0x90: id_size,
    }
    offset = 0
    while offset < len(body):
        tag = body[offset]
        offset += 1
        if tag in fixed:
            offset += fixed[tag]
        elif tag == 0xFE:
            state["heap"] = strings.get(identifier(body, offset + 4), "?")
            offset += 4 + id_size
        elif tag == 0x20:
            offset += 7 * id_size + 8
            (constants,) = struct.unpack_from(">H", body, offset)
            offset += 2
            for _ in range(constants):
                kind = body[offset + 2]
                offset += 3 + value_size(kind, id_size)
            (statics,) = struct.unpack_from(">H", body, offset)
            offset += 2
            for _ in range(statics):
                kind = body[offset + id_size]
                offset += id_size + 1 + value_size(kind, id_size)
            (fields,) = struct.unpack_from(">H", body, offset)
            offset += 2 + fields * (id_size + 1)
        elif tag == 0x21:
            class_id = identifier(body, offset + id_size + 4)
            (length,) = struct.unpack_from(">I", body, offset + 2 * id_size + 4)
            offset += 2 * id_size + 8 + length
            if state["heap"] == heap:
                name = class_names.get(class_id, f"class@{class_id:x}")
                sizes[name] += OBJECT_HEADER + length
                counts[name] += 1
        elif tag == 0x22:
            (elements,) = struct.unpack_from(">I", body, offset + id_size + 4)
            class_id = identifier(body, offset + id_size + 8)
            offset += 2 * id_size + 8 + elements * id_size
            if state["heap"] == heap:
                name = class_names.get(class_id, f"class@{class_id:x}")
                # ART references are 4 bytes whatever the dump's id size.
                sizes[name] += ARRAY_HEADER + elements * 4
                counts[name] += 1
        elif tag in (0x23, 0xC3):
            elements, kind = struct.unpack_from(">IB", body, offset + id_size + 4)
            offset += id_size + 9
            if tag == 0x23:
                offset += elements * PRIMITIVE_SIZES[kind]
            if state["heap"] == heap:
                name = PRIMITIVE_NAMES[kind] + "[]"
                sizes[name] += ARRAY_HEADER + elements * PRIMITIVE_SIZES[kind]
                counts[name] += 1
        else:
            raise ValueError(f"unknown hprof heap record 0x{tag:02x} at {offset - 1}")


def value_size(kind: int, id_size: int) -> int:
    return id_size if kind == 2 else PRIMITIVE_SIZES[kind]


# The whole report.


def php_metrics(root: Path) -> dict[str, float]:
    """Median of each ``php*`` metric of the ``idleMemory`` test."""
    result: dict[str, float] = {}
    for file in sorted(root.rglob("*.json")):
        try:
            payload = json.loads(file.read_text(encoding="utf-8"))
        except (ValueError, UnicodeDecodeError):
            continue
        for entry in payload.get("benchmarks", []) if isinstance(payload, dict) else []:
            if entry.get("name") != "idleMemory":
                continue
            for name, values in entry.get("metrics", {}).items():
                if name.startswith(("php", "memory")) and isinstance(values, dict):
                    result[name] = float(values.get("median", values.get("minimum", 0.0)))
    return result


def iterations(root: Path, engine_in_apk: bool = False) -> list[dict[str, Any]]:
    result = []
    for status in sorted(root.rglob("idleMemory-*-status.txt"), key=lambda path: iteration_index(path)):
        prefix = status.name.removesuffix("-status.txt")
        smaps = status.with_name(f"{prefix}-smaps.txt")
        meminfo = status.with_name(f"{prefix}-meminfo.txt")
        result.append(
            {
                "status": parse_status(status.read_text(encoding="utf-8")),
                "groups": group_totals(parse_smaps(smaps.read_text(encoding="utf-8")), engine_in_apk),
                "meminfo": parse_meminfo(meminfo.read_text(encoding="utf-8")),
            }
        )
    if not result:
        raise ValueError(f"no idleMemory-<n>-status.txt under {root}")
    return result


def iteration_index(path: Path) -> int:
    match = re.search(r"idleMemory-(\d+)-", path.name)
    return int(match[1]) if match else -1


def median(values: Iterable[float]) -> float:
    numbers = list(values)
    return float(statistics.median(numbers)) if numbers else 0.0


def summarize(root: Path, engine_in_apk: bool = False) -> dict[str, Any]:
    """``engine_in_apk``: the app is PAM Native (see ``apk_libraries``)."""
    runs = iterations(root, engine_in_apk)
    groups = {
        group: {
            key: median(run["groups"][group].get(key, 0) for run in runs)
            for key in ("Anonymous", "Rss", "Pss", "Shmem", "Swap")
        }
        for group in GROUPS
    }
    meminfo_rows = sorted({label for run in runs for label in run["meminfo"]})
    meminfo = {
        label: {
            column: median(run["meminfo"].get(label, {}).get(column, 0) for run in runs)
            for column in ("Pss Total", "Private Dirty", "Rss Total")
        }
        for label in meminfo_rows
    }
    heap = None
    dumps = sorted(root.rglob("idleMemory-heap.hprof"))
    if dumps:
        with dumps[0].open("rb") as stream:
            heap = java_heap_classes(stream)
    return {
        "iterations": len(runs),
        "rssAnonKb": median(run["status"]["RssAnon"] for run in runs),
        "rssShmemKb": median(run["status"].get("RssShmem", 0) for run in runs),
        "smapsAnonymousKb": median(sum(run["groups"][g].get("Anonymous", 0) for g in GROUPS) for run in runs),
        "groups": groups,
        "meminfo": meminfo,
        "php": php_metrics(root),
        "javaClasses": heap,
    }


def number(value: float) -> str:
    return f"{value:,.0f}"


def signed(value: float) -> str:
    return f"{value:+,.0f}"


def pss_total_difference(pam: dict[str, Any], native: dict[str, Any]) -> float | None:
    """Median ``dumpsys meminfo`` Pss Total of PAM Native minus the native app's, in KiB."""
    total_pam = pam["meminfo"].get("TOTAL", {}).get("Pss Total", 0)
    total_native = native["meminfo"].get("TOTAL", {}).get("Pss Total", 0)
    if not total_pam or not total_native:
        return None
    return total_pam - total_native


def target_failure(pam: dict[str, Any], native: dict[str, Any]) -> str | None:
    """Why the idle memory misses the #702 target, or None when it meets it."""
    difference = pss_total_difference(pam, native)
    if difference is None:
        return "idle memory target: no Pss Total in the dumpsys meminfo snapshots of both apps"
    if difference > TARGET_PSS_TOTAL_DIFFERENCE_KB:
        return (
            f"idle memory target missed: Pss Total PAM − native {signed(difference)} KiB"
            f" exceeds {signed(TARGET_PSS_TOTAL_DIFFERENCE_KB)} KiB (native + 15 MB, board #702)"
        )
    return None


def markdown(pam: dict[str, Any], native: dict[str, Any], top: int = 12) -> str:
    difference = pam["rssAnonKb"] - native["rssAnonKb"]
    lines = [
        "## Idle memory, where the difference goes",
        "",
        f"Medians of {pam['iterations']} (PAM) and {native['iterations']} (native) idle launches,"
        " 5 s after the first frame. KiB of anonymous memory (`Anonymous` of smaps,"
        " close to `RssAnon`, a few pages above it).",
        "",
        "| Group | PAM Native | Native | PAM − native |",
        "| --- | ---: | ---: | ---: |",
    ]
    explained = 0.0
    for group in GROUPS:
        a = pam["groups"][group]["Anonymous"]
        b = native["groups"][group]["Anonymous"]
        if a == 0 and b == 0:
            continue
        lines.append(f"| {group} | {number(a)} | {number(b)} | {signed(a - b)} |")
        if group not in ("Other unnamed anonymous", "Other named anonymous"):
            explained += a - b
    lines += [
        f"| **smaps Anonymous, total** | {number(pam['smapsAnonymousKb'])} | {number(native['smapsAnonymousKb'])}"
        f" | {signed(pam['smapsAnonymousKb'] - native['smapsAnonymousKb'])} |",
        f"| **RssAnon (/proc status)** | {number(pam['rssAnonKb'])} | {number(native['rssAnonKb'])} | {signed(difference)} |",
        "",
        f"Named groups explain {signed(explained)} of the {signed(difference)} KiB"
        f" ({100 * explained / difference:.0f}%)." if difference else "No difference.",
        "",
        "Not in RssAnon: shared memory (RssShmem), PAM "
        f"{number(pam['rssShmemKb'])} KiB, native {number(native['rssShmemKb'])} KiB;"
        f" OPcache shared memory resident {number(pam['groups']['OPcache shared memory']['Rss'])} KiB.",
    ]
    if pam["php"]:
        lines += ["", "PHP counters at the idle point (median):", ""]
        lines += [f"- `{name}`: {number(value)}" for name, value in sorted(pam["php"].items()) if name.startswith("php")]
    lines += [
        "",
        "`dumpsys meminfo -d`, Pss Total (KiB):",
        "",
        "| Row | PAM Native | Native | PAM − native |",
        "| --- | ---: | ---: | ---: |",
    ]
    for label in sorted(set(pam["meminfo"]) | set(native["meminfo"]), key=lambda key: (key == "TOTAL", key)):
        a = pam["meminfo"].get(label, {}).get("Pss Total", 0)
        b = native["meminfo"].get(label, {}).get("Pss Total", 0)
        if a or b:
            lines.append(f"| {label} | {number(a)} | {number(b)} | {signed(a - b)} |")
    pss_difference = pss_total_difference(pam, native)
    if pss_difference is not None:
        lines += [
            "",
            f"Pss Total, which counts the shared memory RssAnon leaves out: PAM − native"
            f" {signed(pss_difference)} KiB ({pss_difference / KIB:+.2f} MiB)."
            f" The #702 target for idle memory is native + 15 MB ({signed(TARGET_PSS_TOTAL_DIFFERENCE_KB)} KiB).",
        ]
    for title, report in (("PAM Native", pam), ("Native", native)):
        classes = report.get("javaClasses")
        if not classes:
            continue
        total = sum(item["bytes"] for item in classes.values())
        lines += [
            "",
            f"{title}, Java app heap after GC: {number(total / KIB)} KiB shallow; largest classes:",
            "",
            "| Class | Objects | KiB |",
            "| --- | ---: | ---: |",
        ]
        for name, item in list(classes.items())[:top]:
            lines.append(f"| `{name}` | {number(item['objects'])} | {item['bytes'] / KIB:,.1f} |")
    return "\n".join(lines) + "\n"


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--pam", required=True, type=Path)
    parser.add_argument("--native", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--json", type=Path)
    parser.add_argument(
        "--fail-above-target",
        action="store_true",
        help="exit with an error when the Pss Total difference misses the #702 target",
    )
    options = parser.parse_args()
    pam = summarize(options.pam, engine_in_apk=True)
    native = summarize(options.native)
    options.output.write_text(markdown(pam, native), encoding="utf-8")
    if options.json:
        options.json.write_text(json.dumps({"pam": pam, "native": native}, indent=2) + "\n", encoding="utf-8")
    print(options.output.read_text(encoding="utf-8"))
    if options.fail_above_target:
        failure = target_failure(pam, native)
        if failure:
            raise SystemExit(failure)
        print(f"Idle memory target met: Pss Total PAM − native {signed(pss_total_difference(pam, native))} KiB.")


if __name__ == "__main__":
    main()
