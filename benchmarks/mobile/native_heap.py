#!/usr/bin/env python3
"""Who holds the native ``malloc`` memory of the idle screen, PAM Native against native.

Reads one heapprofd trace per app (``heap.pftrace`` in ``--pam`` and
``--native``), recorded by ``scripts/ci-native-baseline-benchmark.sh`` from the
app's launch to the idle point of ``idleMemory`` (5 s after the first frame;
board #1225). An allocation still unreleased when the trace stops is memory
the app holds at the idle point: the ``Native Heap`` row of ``dumpsys
meminfo`` that ``idle_memory.py`` reports as one number.

For each app it writes, into one Markdown report (and ``--json``):

- the unreleased bytes by library: the library of the frame closest to the
  allocation that is not the allocator itself (libc, libc++);
- inside the libraries found under ``--symbols`` (unstripped copies from the
  build, matched by GNU build ID), the unreleased bytes by function, inclusive
  (a function counts every allocation it has on its stack, once), after
  ``llvm-symbolizer`` names the frames the APK's stripped copy leaves unnamed.

The frames the device already named (the engine's exported JNI functions)
check the address convention: the report says how many of them the
symbolizer names the same way.

Sizes are heapprofd's estimates for the sampling interval of the recording,
not exact byte counts.
"""

from __future__ import annotations

import argparse
import csv
import io
import json
import mmap
import struct
import subprocess
from collections import defaultdict
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable, Iterable

KIB = 1024
TRACE_NAME = "heap.pftrace"
# Written by scripts/ci-native-baseline-benchmark.sh when it records no trace.
MISSING_NAME = "missing.txt"
# Frames inside the allocator: the allocation is charged to the first frame
# above them.
ALLOCATOR_LIBRARIES = frozenset(
    {"libc.so", "libc++.so", "libc++_shared.so", "libheapprofd_client.so", "libheapprofd_client_api.so"}
)
TOP_LIBRARIES = 12
TOP_FUNCTIONS = 25

Query = Callable[[str], list[dict[str, str]]]
Symbolize = Callable[[Path, list[int]], dict[int, str]]


@dataclass
class Frame:
    name: str
    mapping: str
    build_id: str
    rel_pc: int
    load_bias: int


@dataclass
class Profile:
    unreleased: dict[int, int]  # callsite id -> unreleased bytes
    allocations: dict[int, int]  # callsite id -> unreleased allocation count
    parents: dict[int, int | None]
    frames_of: dict[int, int]  # callsite id -> frame id
    frames: dict[int, Frame]
    names: dict[int, str] = field(default_factory=dict)  # frame id -> symbolized name
    labels: dict[str, str] = field(default_factory=dict)  # build id -> library name


def unhex(value: str) -> str:
    if value in ("", "[NULL]"):
        return ""
    return bytes.fromhex(value).decode("utf-8", "replace")


def number(value: str) -> int:
    return 0 if value in ("", "[NULL]") else int(float(value))


# Strings come back hex-encoded: trace_processor_shell quotes CSV values but
# does not escape quotes inside them (C++ names can carry both).
SQL_UNRELEASED = """
select callsite_id as callsite, sum(size) as bytes, sum(count) as allocations
from heap_profile_allocation
group by callsite_id
"""
SQL_CALLSITES = "select id, parent_id as parent, frame_id as frame from stack_profile_callsite"
SQL_FRAMES = """
select f.id as id, hex(coalesce(f.deobfuscated_name, f.name, '')) as name,
       hex(coalesce(m.name, '')) as mapping, coalesce(m.build_id, '') as build_id,
       coalesce(f.rel_pc, 0) as rel_pc, coalesce(m.load_bias, 0) as load_bias
from stack_profile_frame f join stack_profile_mapping m on f.mapping = m.id
"""


def load_profile(query: Query) -> Profile:
    unreleased: dict[int, int] = {}
    allocations: dict[int, int] = {}
    for row in query(SQL_UNRELEASED):
        unreleased[number(row["callsite"])] = number(row["bytes"])
        allocations[number(row["callsite"])] = number(row["allocations"])
    parents: dict[int, int | None] = {}
    frames_of: dict[int, int] = {}
    for row in query(SQL_CALLSITES):
        callsite = number(row["id"])
        parents[callsite] = None if row["parent"] in ("", "[NULL]") else number(row["parent"])
        frames_of[callsite] = number(row["frame"])
    frames = {
        number(row["id"]): Frame(
            name=unhex(row["name"]),
            mapping=unhex(row["mapping"]),
            build_id=row["build_id"].lower(),
            rel_pc=number(row["rel_pc"]),
            load_bias=number(row["load_bias"]),
        )
        for row in query(SQL_FRAMES)
    }
    return Profile(unreleased, allocations, parents, frames_of, frames)


def trace_query(trace_processor: Path, trace: Path) -> Query:
    def run(sql: str) -> list[dict[str, str]]:
        result = subprocess.run(
            [str(trace_processor), "-Q", " ".join(sql.split()), str(trace)],
            check=True,
            capture_output=True,
            text=True,
        )
        text = result.stdout.strip()
        if not text:
            return []
        return list(csv.DictReader(io.StringIO(text)))

    return run


def stack(profile: Profile, callsite: int) -> list[int]:
    """Frame ids of a callsite, from the allocation (leaf) to the root."""
    frames: list[int] = []
    seen: set[int] = set()
    current: int | None = callsite
    while current is not None and current not in seen:
        seen.add(current)
        if current in profile.frames_of:
            frames.append(profile.frames_of[current])
        current = profile.parents.get(current)
    return frames


def basename(mapping: str) -> str:
    # Libraries loaded straight from the APK: ".../base.apk!libfoo.so" or ".../base.apk".
    return mapping.rsplit("!", 1)[-1].rsplit("/", 1)[-1] or "(unknown)"


def library(profile: Profile, frame_id: int) -> str:
    frame = profile.frames[frame_id]
    return profile.labels.get(frame.build_id) or basename(frame.mapping)


def function(profile: Profile, frame_id: int) -> str:
    return profile.names.get(frame_id) or profile.frames[frame_id].name


def charged_library(profile: Profile, frames: list[int]) -> str:
    for frame_id in frames:
        name = library(profile, frame_id)
        if name not in ALLOCATOR_LIBRARIES:
            return name
    return library(profile, frames[0]) if frames else "(no stack)"


def live_callsites(profile: Profile) -> Iterable[tuple[int, int]]:
    for callsite, size in profile.unreleased.items():
        if size > 0:
            yield callsite, size


def by_library(profile: Profile) -> dict[str, int]:
    totals: dict[str, int] = defaultdict(int)
    for callsite, size in live_callsites(profile):
        totals[charged_library(profile, stack(profile, callsite))] += size
    return dict(totals)


def by_function(profile: Profile, libraries: set[str]) -> dict[tuple[str, str], int]:
    """Inclusive unreleased bytes per (library, function) inside ``libraries``."""
    totals: dict[tuple[str, str], int] = defaultdict(int)
    for callsite, size in live_callsites(profile):
        counted: set[tuple[str, str]] = set()
        for frame_id in stack(profile, callsite):
            name = library(profile, frame_id)
            if name not in libraries:
                continue
            key = (name, function(profile, frame_id) or f"0x{profile.frames[frame_id].rel_pc:x}")
            if key not in counted:
                counted.add(key)
                totals[key] += size
    return dict(totals)


def read_build_id(path: Path) -> str | None:
    """GNU build ID of an ELF file, from its section headers or program headers."""
    with path.open("rb") as file, mmap.mmap(file.fileno(), 0, access=mmap.ACCESS_READ) as data:
        return _build_id(data)


def _build_id(data: mmap.mmap) -> str | None:
    if data[:4] != b"\x7fELF":
        return None
    is64 = data[4] == 2
    endian = "<" if data[5] == 1 else ">"

    def notes(offset: int, size: int) -> str | None:
        end = offset + size
        while offset + 12 <= end:
            namesz, descsz, kind = struct.unpack_from(endian + "III", data, offset)
            name_start = offset + 12
            desc_start = name_start + ((namesz + 3) & ~3)
            if kind == 3 and data[name_start : name_start + namesz].rstrip(b"\0") == b"GNU":
                return data[desc_start : desc_start + descsz].hex()
            offset = desc_start + ((descsz + 3) & ~3)
        return None

    if is64:
        phoff, shoff = struct.unpack_from(endian + "QQ", data, 0x20)
        phentsize, phnum, shentsize, shnum = struct.unpack_from(endian + "HHHH", data, 0x36)
    else:
        phoff, shoff = struct.unpack_from(endian + "II", data, 0x1C)
        phentsize, phnum, shentsize, shnum = struct.unpack_from(endian + "HHHH", data, 0x2A)
    for index in range(shnum):
        header = shoff + index * shentsize
        if is64:
            kind, = struct.unpack_from(endian + "I", data, header + 4)
            offset, size = struct.unpack_from(endian + "QQ", data, header + 0x18)
        else:
            kind, = struct.unpack_from(endian + "I", data, header + 4)
            offset, size = struct.unpack_from(endian + "II", data, header + 0x10)
        if kind == 7:  # SHT_NOTE
            found = notes(offset, size)
            if found:
                return found
    for index in range(phnum):
        header = phoff + index * phentsize
        kind, = struct.unpack_from(endian + "I", data, header)
        if kind != 4:  # PT_NOTE
            continue
        if is64:
            offset, = struct.unpack_from(endian + "Q", data, header + 8)
            size, = struct.unpack_from(endian + "Q", data, header + 0x20)
        else:
            offset, = struct.unpack_from(endian + "I", data, header + 4)
            size, = struct.unpack_from(endian + "I", data, header + 0x10)
        found = notes(offset, size)
        if found:
            return found
    return None


def has_symtab(path: Path) -> bool:
    with path.open("rb") as file, mmap.mmap(file.fileno(), 0, access=mmap.ACCESS_READ) as data:
        return _has_symtab(data)


def _has_symtab(data: mmap.mmap) -> bool:
    if data[:4] != b"\x7fELF":
        return False
    endian = "<" if data[5] == 1 else ">"
    if data[4] == 2:
        shoff, = struct.unpack_from(endian + "Q", data, 0x28)
        shentsize, shnum = struct.unpack_from(endian + "HH", data, 0x3A)
    else:
        shoff, = struct.unpack_from(endian + "I", data, 0x20)
        shentsize, shnum = struct.unpack_from(endian + "HH", data, 0x2E)
    return any(
        struct.unpack_from(endian + "I", data, shoff + index * shentsize + 4)[0] == 2  # SHT_SYMTAB
        for index in range(shnum)
    )


def symbol_files(roots: Iterable[Path]) -> dict[str, Path]:
    """Build ID -> the unstripped copy (with ``.symtab``) of each ``.so`` under ``roots``."""
    found: dict[str, Path] = {}
    for root in roots:
        for path in sorted(root.rglob("*.so")):
            if not path.is_file() or path.stat().st_size < 64:
                continue
            build_id = read_build_id(path)
            if build_id and (build_id not in found or (has_symtab(path) and not has_symtab(found[build_id]))):
                found[build_id] = path
    return {build_id: path for build_id, path in found.items() if has_symtab(path)}


def llvm_symbolizer(binary: Path) -> Symbolize:
    def run(path: Path, addresses: list[int]) -> dict[int, str]:
        if not addresses:
            return {}
        result = subprocess.run(
            [str(binary), "--obj", str(path), "--output-style=JSON", "--no-inlines", "--demangle"],
            input="".join(f"0x{address:x}\n" for address in addresses),
            check=True,
            capture_output=True,
            text=True,
        )
        names: dict[int, str] = {}
        for line in result.stdout.splitlines():
            if not line.strip():
                continue
            entry = json.loads(line)
            symbols = entry.get("Symbol") or []
            name = symbols[0].get("FunctionName", "") if symbols else ""
            if name and name != "??":
                names[int(entry["Address"], 16)] = name
        return names

    return run


def same_function(device: str, symbolized: str) -> bool:
    # The device may name a frame without the parameter list llvm-symbolizer
    # adds to demangled C++ names.
    return device == symbolized or symbolized.startswith(device + "(")


def symbolize(profile: Profile, files: dict[str, Path], symbolizer: Symbolize) -> dict[str, Any]:
    """Names the frames of libraries with an unstripped copy.

    The address handed to the symbolizer is ``rel_pc`` (an ELF virtual address
    in unwindstack's convention); ``rel_pc`` plus or minus the mapping's load
    bias are tried too, and the convention that names the most device-named
    frames the same way wins. Returns the check for the report.
    """
    check: dict[str, Any] = {"libraries": {}, "agree": 0, "named": 0, "convention": "rel_pc"}
    by_build: dict[str, list[int]] = defaultdict(list)
    for frame_id, frame in profile.frames.items():
        if frame.build_id in files:
            by_build[frame.build_id].append(frame_id)
    for build_id, frame_ids in by_build.items():
        path = files[build_id]
        profile.labels[build_id] = path.name
        biases = {profile.frames[frame_id].load_bias for frame_id in frame_ids}
        conventions = {"rel_pc": 0}
        for bias in biases - {0}:
            conventions[f"rel_pc + load_bias ({bias:#x})"] = bias
            conventions[f"rel_pc - load_bias ({bias:#x})"] = -bias
        best: tuple[int, str, dict[int, str]] | None = None
        named = [frame_id for frame_id in frame_ids if profile.frames[frame_id].name]
        for label, shift in conventions.items():
            addresses = sorted({max(profile.frames[frame_id].rel_pc + shift, 0) for frame_id in frame_ids})
            names = symbolizer(path, addresses)
            agree = sum(
                1
                for frame_id in named
                if same_function(
                    profile.frames[frame_id].name,
                    names.get(max(profile.frames[frame_id].rel_pc + shift, 0), ""),
                )
            )
            if best is None or agree > best[0]:
                best = (agree, label, {
                    frame_id: names[address]
                    for frame_id in frame_ids
                    if (address := max(profile.frames[frame_id].rel_pc + shift, 0)) in names
                })
            if not named:
                break
        assert best is not None
        agree, label, names_by_frame = best
        for frame_id, name in names_by_frame.items():
            if not profile.frames[frame_id].name or not same_function(profile.frames[frame_id].name, name):
                profile.names[frame_id] = name
        check["libraries"][path.name] = {
            "buildId": build_id,
            "file": str(path),
            "frames": len(frame_ids),
            "symbolized": len(names_by_frame),
            "deviceNamed": len(named),
            "agree": agree,
            "convention": label,
        }
        check["agree"] += agree
        check["named"] += len(named)
        check["convention"] = label
    return check


def summarize(directory: Path, query_for: Callable[[Path], Query], files: dict[str, Path],
              symbolizer: Symbolize | None) -> dict[str, Any] | None:
    trace = directory / TRACE_NAME
    if not trace.is_file():
        return None
    profile = load_profile(query_for(trace))
    check = symbolize(profile, files, symbolizer) if symbolizer and files else {"libraries": {}}
    libraries = by_library(profile)
    own = set(check["libraries"])
    functions = by_function(profile, own) if own else {}
    total = sum(size for _, size in live_callsites(profile))
    return {
        "unreleasedBytes": total,
        "unreleasedAllocations": sum(
            profile.allocations.get(callsite, 0) for callsite, _ in live_callsites(profile)
        ),
        "byLibrary": dict(sorted(libraries.items(), key=lambda item: -item[1])),
        "byFunction": [
            {"library": name, "function": func, "bytes": size}
            for (name, func), size in sorted(functions.items(), key=lambda item: -item[1])[:TOP_FUNCTIONS]
        ],
        "symbolization": check,
    }


def missing_reason(directory: Path) -> str | None:
    """Why the recording script left no trace in ``directory``, if it said."""
    note = directory / MISSING_NAME
    if not note.is_file():
        return None
    return " ".join(note.read_text(encoding="utf-8").split()) or None


def kib(size: int) -> str:
    return f"{size / KIB:,.0f}"


def signed_kib(size: int) -> str:
    value = round(size / KIB)
    return f"+{value:,}" if value > 0 else f"{value:,}".replace("-", "−")


def markdown(pam: dict[str, Any] | None, native: dict[str, Any] | None,
             reasons: dict[str, str | None] | None = None) -> str:
    lines = ["# Native heap at the idle point, PAM Native vs native", ""]
    reasons = reasons or {}
    for name, report in (("PAM Native", pam), ("native", native)):
        if report is None:
            reason = reasons.get(name)
            lines.append(
                f"No heapprofd trace for {name} (`{TRACE_NAME}`): "
                + (f"{reason}." if reason else "see the `measure` log.")
            )
    if pam is None or native is None:
        lines.append("")
        if pam is None and native is None:
            return "\n".join(lines)
    lines += [
        "Unreleased `malloc` memory 5 s after the first frame, from a heapprofd",
        "recording of one launch per app (heapprofd estimates for its sampling",
        "interval). Each allocation is charged to the library of the first frame",
        "above the allocator (libc, libc++).",
        "",
        "| Library | PAM Native (KiB) | Native (KiB) | PAM − native (KiB) |",
        "| --- | ---: | ---: | ---: |",
    ]
    pam_libraries = pam["byLibrary"] if pam else {}
    native_libraries = native["byLibrary"] if native else {}
    names = sorted(
        set(pam_libraries) | set(native_libraries),
        key=lambda name: -max(pam_libraries.get(name, 0), native_libraries.get(name, 0)),
    )
    shown, rest = names[:TOP_LIBRARIES], names[TOP_LIBRARIES:]
    for name in shown:
        left, right = pam_libraries.get(name, 0), native_libraries.get(name, 0)
        lines.append(f"| `{name}` | {kib(left)} | {kib(right)} | {signed_kib(left - right)} |")
    if rest:
        left = sum(pam_libraries.get(name, 0) for name in rest)
        right = sum(native_libraries.get(name, 0) for name in rest)
        lines.append(f"| {len(rest)} other libraries | {kib(left)} | {kib(right)} | {signed_kib(left - right)} |")
    left = pam["unreleasedBytes"] if pam else 0
    right = native["unreleasedBytes"] if native else 0
    lines.append(f"| **Total** | {kib(left)} | {kib(right)} | {signed_kib(left - right)} |")
    if pam and pam["byFunction"]:
        own = ", ".join(f"`{name}`" for name in pam["symbolization"]["libraries"])
        lines += [
            "",
            f"**PAM Native, unreleased memory by function in {own}** (inclusive: a",
            "function counts every unreleased allocation with it on the stack, once)",
            "",
            "| Function | KiB | Share of PAM's total |",
            "| --- | ---: | ---: |",
        ]
        for entry in pam["byFunction"]:
            share = entry["bytes"] / pam["unreleasedBytes"] if pam["unreleasedBytes"] else 0
            lines.append(f"| `{entry['function']}` | {kib(entry['bytes'])} | {share:.0%} |")
    if pam:
        lines.append("")
        libraries = pam["symbolization"]["libraries"]
        if not libraries:
            lines.append("No unstripped library of the build matched a frame of the PAM trace (by build ID).")
        for name, entry in libraries.items():
            check = (
                f"{entry['agree']} of {entry['deviceNamed']} frames the device named get the same name"
                if entry["deviceNamed"]
                else "no frame the device named to check against"
            )
            lines.append(
                f"Symbolization of `{name}` (build ID `{entry['buildId'][:16]}…`): "
                f"{entry['symbolized']} of {entry['frames']} frames named, address `{entry['convention']}`; {check}."
            )
    lines.append("")
    return "\n".join(lines)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--pam", required=True, type=Path)
    parser.add_argument("--native", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--json", type=Path)
    parser.add_argument("--trace-processor", required=True, type=Path)
    parser.add_argument("--symbolizer", type=Path, help="llvm-symbolizer, for the frames of --symbols")
    parser.add_argument(
        "--symbols",
        type=Path,
        action="append",
        default=[],
        help="directory searched for unstripped .so files (repeatable)",
    )
    options = parser.parse_args()
    files = symbol_files(options.symbols)
    symbolizer = llvm_symbolizer(options.symbolizer) if options.symbolizer else None
    query_for = lambda trace: trace_query(options.trace_processor, trace)  # noqa: E731
    pam = summarize(options.pam, query_for, files, symbolizer)
    native = summarize(options.native, query_for, {}, None)
    reasons = {"PAM Native": missing_reason(options.pam), "native": missing_reason(options.native)}
    options.output.write_text(markdown(pam, native, reasons), encoding="utf-8")
    if options.json:
        options.json.write_text(json.dumps({"pam": pam, "native": native}, indent=2) + "\n", encoding="utf-8")


if __name__ == "__main__":
    main()
