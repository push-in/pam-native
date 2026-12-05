#!/usr/bin/env python3
"""Fail closed when PAM Native protocol identifiers drift between hosts."""

from __future__ import annotations

import argparse
import re
from pathlib import Path
from typing import NamedTuple


ROOT = Path(__file__).resolve().parents[1]


class Entry(NamedTuple):
    name: str
    value: int


def normalized(name: str) -> str:
    return re.sub(r"[^a-z0-9]", "", name.lower())


def numeric_expression(value: str, label: str) -> int:
    factors = [factor.strip().replace("_", "") for factor in value.split("*")]
    if not factors or any(not factor.isdigit() for factor in factors):
        raise ValueError(f"{label} must be a literal integer product")
    result = 1
    for factor in factors:
        result *= int(factor)
    return result


def constant(source: str, pattern: str, label: str) -> int:
    matches = re.findall(pattern, source, re.MULTILINE)
    if len(matches) != 1:
        raise ValueError(f"{label} must be declared exactly once")
    return numeric_expression(matches[0], label)


def entries(pattern: str, source: str, label: str) -> dict[int, Entry]:
    parsed = [
        Entry(name, int(value))
        for name, value in re.findall(pattern, source, re.MULTILINE)
    ]
    if not parsed:
        raise ValueError(f"{label} did not contain protocol entries")
    by_value: dict[int, Entry] = {}
    names: set[str] = set()
    for entry in parsed:
        key = normalized(entry.name)
        if entry.value in by_value:
            raise ValueError(f"{label} duplicates protocol ID {entry.value}")
        if key in names:
            raise ValueError(f"{label} duplicates protocol name {entry.name}")
        by_value[entry.value] = entry
        names.add(key)
    return by_value


def php_entries(source: str, label: str) -> dict[int, Entry]:
    return entries(r"^\s*case\s+(\w+)\s*=\s*(\d+);$", source, label)


def kotlin_entries(source: str, enum_name: str) -> dict[int, Entry]:
    start = source.find(f"enum class {enum_name}")
    if start < 0:
        raise ValueError(f"Kotlin {enum_name} enum is missing")
    end = source.find("\n}", start)
    if end < 0:
        raise ValueError(f"Kotlin {enum_name} enum is unterminated")
    return entries(
        r"^\s*([A-Z][A-Z0-9_]*)\((\d+)\)[,;]$",
        source[start:end],
        f"Kotlin {enum_name}",
    )


def swift_cases(source: str, enum_name: str) -> dict[int, Entry]:
    start = source.find(f"public enum {enum_name}")
    if start < 0:
        raise ValueError(f"Swift {enum_name} enum is missing")
    end = source.find("\n}", start)
    if end < 0:
        raise ValueError(f"Swift {enum_name} enum is unterminated")
    return entries(r"^\s*case\s+(\w+)\s*=\s*(\d+)$", source[start:end], f"Swift {enum_name}")


def swift_properties(source: str) -> dict[int, Entry]:
    start = source.find("public enum PamConstants")
    if start < 0:
        raise ValueError("Swift PamConstants enum is missing")
    end = source.find("\n}", start)
    if end < 0:
        raise ValueError("Swift PamConstants enum is unterminated")
    return entries(
        r"^\s*public static let\s+(\w+)\s*=\s*(\d+)$",
        source[start:end],
        "Swift PamConstants",
    )


def c_native_profile(source: str, label: str) -> str:
    """Lines of a C header as the native engine build sees them.

    Evaluates the conditionals the engine headers use (`#ifdef`, `#ifndef`,
    `#if NAME`, `#if !NAME`, `#else`, `#endif`) with the macros the header
    itself defines, so the PAM_ENGINE_DESKTOP=0 (native) branches are kept.
    Any other conditional fails closed.
    """
    defines: dict[str, str] = {}
    stack: list[tuple[bool, bool]] = []  # (enclosing active, branch taken)
    active = True
    kept: list[str] = []
    for line in source.splitlines():
        directive = re.match(r"^\s*#\s*(\w+)\s*(.*?)\s*(?:/\*.*)?$", line)
        if directive is None:
            if active:
                kept.append(line)
            continue
        name, argument = directive.groups()
        if name in ("if", "ifdef", "ifndef"):
            if name == "ifdef":
                condition = argument in defines
            elif name == "ifndef":
                condition = argument not in defines
            else:
                match = re.fullmatch(r"(!?)\s*([A-Za-z_]\w*)", argument)
                if match is None:
                    raise ValueError(f"{label}: unsupported conditional #if {argument}")
                value = defines.get(match.group(2), "0").strip()
                if not value.isdigit():
                    raise ValueError(f"{label}: #if {argument} is not an integer macro")
                condition = (int(value) != 0) != (match.group(1) == "!")
            stack.append((active, condition))
            active = active and condition
        elif name == "else":
            if not stack:
                raise ValueError(f"{label}: #else without #if")
            enclosing, taken = stack[-1]
            stack[-1] = (enclosing, True)
            active = enclosing and not taken
        elif name == "endif":
            if not stack:
                raise ValueError(f"{label}: #endif without #if")
            active = stack.pop()[0]
        elif name == "elif":
            raise ValueError(f"{label}: unsupported #elif")
        elif active:
            if name == "define":
                match = re.match(r"([A-Za-z_]\w*)(?:\s+(.*))?$", argument)
                if match is not None:
                    defines[match.group(1)] = match.group(2) or ""
            kept.append(line)
    if stack:
        raise ValueError(f"{label}: unterminated conditional")
    return "\n".join(kept) + "\n"


def c_define(source: str, name: str, label: str) -> int:
    """Integer value of `#define PAM_<name> <literal product>` (size_t casts allowed)."""
    matches = re.findall(rf"^#define PAM_{name} (.+)$", source, re.MULTILINE)
    if len(matches) != 1:
        raise ValueError(f"{label} PAM_{name} must be defined exactly once")
    expression = matches[0].strip()
    expression = re.sub(r"\(\s*size_t\s*\)", "", expression)
    while expression.startswith("(") and expression.endswith(")"):
        expression = expression[1:-1].strip()
    return numeric_expression(expression, f"{label} PAM_{name}")


def c_enum(source: str, enum_name: str, prefix: str, label: str) -> dict[int, Entry]:
    start = source.find(f"enum {enum_name} {{")
    if start < 0:
        raise ValueError(f"{label} enum {enum_name} is missing")
    end = source.find("\n};", start)
    if end < 0:
        raise ValueError(f"{label} enum {enum_name} is unterminated")
    return entries(rf"^\s*{prefix}(\w+) = (\d+),$", source[start:end], f"{label} {enum_name}")


def c_protocol(root: Path) -> tuple[str, str]:
    """The engine protocol header and the generated keys header (native profile)."""
    include = root / "engine/include"
    protocol = c_native_profile(
        (include / "pam_native_protocol.h").read_text(encoding="utf-8"), "pam_native_protocol.h"
    )
    keys = c_native_profile((include / "pam_native_keys.h").read_text(encoding="utf-8"), "pam_native_keys.h")
    return protocol, keys


def compare(authority: dict[int, Entry], candidate: dict[int, Entry], label: str, *, exact: bool) -> None:
    missing = sorted(set(authority) - set(candidate)) if exact else []
    extra = sorted(set(candidate) - set(authority))
    mismatched = sorted(
        value
        for value in set(authority) & set(candidate)
        if normalized(authority[value].name) != normalized(candidate[value].name)
    )
    problems: list[str] = []
    if missing:
        problems.append(f"missing IDs {missing}")
    if extra:
        problems.append(f"unknown IDs {extra}")
    if mismatched:
        details = [
            f"{value}:{authority[value].name}!={candidate[value].name}"
            for value in mismatched
        ]
        problems.append(f"name mismatches {details}")
    if problems:
        raise ValueError(f"{label} protocol parity failed: {'; '.join(problems)}")


def table_ceilings(values: set[int], core_limit: int, base: int, label: str) -> tuple[int, int]:
    """Validate the closed core table plus the extension table; return their ceilings."""
    core = sorted(value for value in values if value < base)
    extension = sorted(value for value in values if value >= base)
    if core != list(range(1, len(core) + 1)) or (core and core[-1] > core_limit):
        raise ValueError(f"{label} core table must be sequential from 1 and end at or before {core_limit}")
    if extension != list(range(base, base + len(extension))):
        raise ValueError(f"{label} extension table must be sequential from {base}")
    return (core[-1] if core else 0, extension[-1] if extension else base - 1)


def verify_extension_tables(
    root: Path,
    properties: dict[int, Entry],
    events: dict[int, Entry],
    c_source: str,
    kotlin_source: str,
    swift_source: str,
) -> None:
    protocol_source = (root / "packages/native/src/Protocol.php").read_text(encoding="utf-8")
    php = {
        name: constant(protocol_source, rf"^\s*public const int {name} = ([0-9_ *]+);$", f"PHP {name}")
        for name in ("CORE_PROPERTY_LIMIT", "CORE_EVENT_LIMIT", "EXTENSION_BASE")
    }
    engine = {
        name: c_define(c_source, name, "C engine")
        for name in ("CORE_PROPERTY_LIMIT", "CORE_EVENT_LIMIT", "EXTENSION_BASE")
    }
    kotlin = {
        name: constant(kotlin_source, rf"^internal const val PAM_{name} = ([0-9_ *]+)$", f"Kotlin {name}")
        for name in ("CORE_PROPERTY_LIMIT", "CORE_EVENT_LIMIT", "EXTENSION_BASE")
    }
    swift = {
        name: constant(swift_source, rf"^public let PAM_{name} = ([0-9_ *]+)$", f"Swift {name}")
        for name in ("CORE_PROPERTY_LIMIT", "CORE_EVENT_LIMIT", "EXTENSION_BASE")
    }
    if not (php == engine == kotlin == swift):
        raise ValueError(
            f"Extension table constants differ: PHP {php}, C engine {engine}, Kotlin {kotlin}, Swift {swift}"
        )
    base = php["EXTENSION_BASE"]
    if base <= php["CORE_PROPERTY_LIMIT"] or base <= php["CORE_EVENT_LIMIT"]:
        raise ValueError("The extension table must start after both core tables")
    expected = {
        "PROPERTY_CEILING": 0,
        "EXTENSION_PROPERTY_CEILING": 0,
        "EVENT_CEILING": 0,
        "EXTENSION_EVENT_CEILING": 0,
    }
    (
        expected["PROPERTY_CEILING"],
        expected["EXTENSION_PROPERTY_CEILING"],
    ) = table_ceilings(set(properties), php["CORE_PROPERTY_LIMIT"], base, "PropKey")
    (
        expected["EVENT_CEILING"],
        expected["EXTENSION_EVENT_CEILING"],
    ) = table_ceilings(set(events), php["CORE_EVENT_LIMIT"], base, "EventKind")
    declared = {
        name: constant(swift_source, rf"^public let PAM_{name} = ([0-9_ *]+)$", f"Swift PAM_{name}")
        for name in expected
    }
    if declared != expected:
        raise ValueError(f"Swift renderer contract ceilings {declared} differ from the PHP tables {expected}")


def verify(root: Path = ROOT) -> None:
    php = root / "packages/native/src"
    kotlin_source = (root / "android/app/src/main/java/dev/pam/nativeapp/protocol/PamProtocol.kt").read_text(encoding="utf-8")
    kotlin_wire_source = (root / "android/plugin-api/src/main/java/dev/pam/nativeapp/protocol/WireMap.kt").read_text(encoding="utf-8")
    swift_source = (root / "ios/Sources/PamNative/Protocol/PamProtocol.swift").read_text(encoding="utf-8")
    swift_wire_source = (root / "ios/Sources/PamNative/Protocol/Wire.swift").read_text(encoding="utf-8")

    for enum_name in ("NodeKind", "EventKind"):
        authority = php_entries((php / f"{enum_name}.php").read_text(encoding="utf-8"), f"PHP {enum_name}")
        compare(authority, kotlin_entries(kotlin_source, enum_name), f"Kotlin {enum_name}", exact=True)
        swift = swift_cases(swift_source, enum_name)
        if enum_name == "NodeKind" and 14 in swift:
            swift[14] = Entry("Switch", 14)
        compare(authority, swift, f"Swift {enum_name}", exact=True)

    properties = php_entries((php / "PropKey.php").read_text(encoding="utf-8"), "PHP PropKey")
    compare(properties, kotlin_entries(kotlin_source, "PropKey"), "Kotlin PropKey", exact=True)
    compare(properties, swift_properties(swift_source), "Swift PamConstants", exact=False)

    c_source, c_keys = c_protocol(root)
    compare(
        php_entries((php / "NodeKind.php").read_text(encoding="utf-8"), "PHP NodeKind"),
        c_enum(c_keys, "pam_node_kind", "PAM_KIND_", "C engine"),
        "C engine NodeKind",
        exact=True,
    )
    compare(properties, c_enum(c_keys, "pam_prop_key", "PAM_PROP_", "C engine"), "C engine PropKey", exact=True)
    verify_extension_tables(
        root,
        properties,
        php_entries((php / "EventKind.php").read_text(encoding="utf-8"), "PHP EventKind"),
        c_source,
        kotlin_source,
        swift_source,
    )
    protocol_source = (php / "Protocol.php").read_text(encoding="utf-8")
    wire_source = (php / "Internal/Wire.php").read_text(encoding="utf-8")
    engine = {
        name: c_define(c_source, name, "C engine")
        for name in (
            "PROTOCOL_VERSION",
            "MAX_FRAME_BYTES",
            "MAX_NODES",
            "MAX_PROPERTIES_PER_NODE",
            "MAX_VALUE_BYTES",
        )
    }
    kotlin = {
        name: constant(
            kotlin_source,
            rf"^(?:internal |private )?const val {name} = ([0-9_ *]+)$",
            f"Kotlin {name}",
        )
        for name in (
            "PAM_PROTOCOL_VERSION",
            "MAX_FRAME_BYTES",
            "MAX_MUTATIONS",
            "MAX_PROPERTIES",
            "MAX_VALUE_BYTES",
        )
    }
    swift = {
        name: constant(
            swift_source,
            rf"^(?:public |private )let {name} = ([0-9_ *]+)$",
            f"Swift {name}",
        )
        for name in (
            "PAM_PROTOCOL_VERSION",
            "MAX_FRAME_BYTES",
            "MAX_MUTATIONS",
            "MAX_PROPERTIES",
            "MAX_VALUE_BYTES",
        )
    }
    expected = {
        "PAM_PROTOCOL_VERSION": engine["PROTOCOL_VERSION"],
        "MAX_FRAME_BYTES": engine["MAX_FRAME_BYTES"],
        "MAX_MUTATIONS": engine["MAX_NODES"] * 8,
        "MAX_PROPERTIES": engine["MAX_PROPERTIES_PER_NODE"],
        "MAX_VALUE_BYTES": engine["MAX_VALUE_BYTES"],
    }
    if kotlin != expected:
        raise ValueError(
            f"Kotlin protocol limits differ: expected {expected}, received {kotlin}"
        )
    if swift != expected:
        raise ValueError(
            f"Swift protocol limits differ: expected {expected}, received {swift}"
        )
    php_version = constant(
        protocol_source,
        r"^\s*public const int VERSION = ([0-9_ *]+);$",
        "PHP protocol version",
    )
    php_value_bytes = constant(
        wire_source,
        r"^\s*public const MAX_VALUE_BYTES = ([0-9_ *]+);$",
        "PHP MAX_VALUE_BYTES",
    )
    if php_version != expected["PAM_PROTOCOL_VERSION"]:
        raise ValueError("PHP protocol version differs from the native hosts")
    if php_value_bytes != expected["MAX_VALUE_BYTES"]:
        raise ValueError("PHP MAX_VALUE_BYTES differs from the native hosts")
    kotlin_wire_bytes = constant(
        kotlin_wire_source,
        r"^private const val MAX_WIRE_BYTES = ([0-9_ *]+)$",
        "Kotlin WireMap byte limit",
    )
    swift_wire_bytes = constant(
        swift_wire_source,
        r"^\s*public static let maxBytes = ([0-9_ *]+)$",
        "Swift WireMap byte limit",
    )
    if kotlin_wire_bytes != expected["MAX_VALUE_BYTES"]:
        raise ValueError("Kotlin WireMap byte limit differs from the protocol")
    if swift_wire_bytes != expected["MAX_VALUE_BYTES"]:
        raise ValueError("Swift WireMap byte limit differs from the protocol")
    collection_limits = {
        "MAX_PACKED_LIST_ITEMS": "MAX_LIST_ITEMS",
        "MAX_PACKED_SECTIONS": "MAX_SECTIONS",
        "MAX_PACKED_SECTION_ENTRIES": "MAX_SECTION_ENTRIES",
    }
    for host_name, php_name in collection_limits.items():
        php_limit = constant(
            wire_source,
            rf"^\s*public const {php_name} = ([0-9_ *]+);$",
            f"PHP {php_name}",
        )
        kotlin_limit = constant(
            kotlin_source,
            rf"^private const val {host_name} = ([0-9_ *]+)$",
            f"Kotlin {host_name}",
        )
        swift_limit = constant(
            swift_source,
            rf"^private let {host_name} = ([0-9_ *]+)$",
            f"Swift {host_name}",
        )
        if kotlin_limit != php_limit or swift_limit != php_limit:
            raise ValueError(
                f"Packed collection limit {php_name} differs: "
                f"PHP {php_limit}, Kotlin {kotlin_limit}, Swift {swift_limit}"
            )


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=ROOT)
    args = parser.parse_args()
    verify(args.root.resolve())
    print("PAM Native protocol parity passed.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
