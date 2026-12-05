#!/usr/bin/env python3
"""Seeded random engine scripts for the golden driver.

usage: gen_random.py SEED > script

Each script mounts a random tree (every node kind, every property the
engine reads, valid and invalid values), then mixes property patches,
structural patches, relayouts, remounts, safe-area/keyboard/surface changes,
native-child visibility and text measurer toggles. The same seed always
produces the same script, so goldens only store the output hash.
"""
import random
import re
import struct
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
KEYS = {}
KINDS = {}
for line in (ROOT / "include" / "pam_native_keys.h").read_text().splitlines():
    match = re.match(r"\s+PAM_(PROP|KIND)_([A-Z0-9_]+) = (\d+),", line)
    if match:
        (KEYS if match.group(1) == "PROP" else KINDS)[match.group(2)] = int(match.group(3))

NUMBER_KEYS = """WIDTH HEIGHT FLEX_GROW FLEX_SHRINK FLEX_BASIS FLEX_BASIS_PERCENT PADDING PADDING_HORIZONTAL
PADDING_VERTICAL PADDING_LEFT PADDING_TOP PADDING_RIGHT PADDING_BOTTOM MARGIN MARGIN_HORIZONTAL MARGIN_VERTICAL
MARGIN_LEFT MARGIN_TOP MARGIN_RIGHT MARGIN_BOTTOM GAP MIN_WIDTH MIN_HEIGHT MAX_WIDTH MAX_HEIGHT MIN_WIDTH_PERCENT
MIN_HEIGHT_PERCENT MAX_WIDTH_PERCENT MAX_HEIGHT_PERCENT WIDTH_PERCENT HEIGHT_PERCENT ASPECT_RATIO BORDER_WIDTH
BORDER_LEFT_WIDTH BORDER_TOP_WIDTH BORDER_RIGHT_WIDTH BORDER_BOTTOM_WIDTH LEFT TOP RIGHT BOTTOM LEFT_PERCENT
TOP_PERCENT RIGHT_PERCENT BOTTOM_PERCENT FONT_SIZE LETTER_SPACING LINE_HEIGHT KEYBOARD_VERTICAL_OFFSET DRAWER_WIDTH
DRAWER_PERMANENT_BREAKPOINT LIST_ROW_HEIGHT GRID_MIN_COLUMN_WIDTH GRID_COLUMN_GAP GRID_ROW_GAP
TEXT_MAX_FONT_SIZE_MULTIPLIER TEXT_MINIMUM_FONT_SCALE""".split()
ENUM_KEYS = {
    "ALIGN_ITEMS": 6, "ALIGN_SELF": 6, "ALIGN_CONTENT": 7, "JUSTIFY_CONTENT": 7, "FLEX_DIRECTION": 5,
    "FLEX_WRAP": 4, "POSITION_TYPE": 3, "FONT_STYLE": 3, "TEXT_TRANSFORM": 5, "KEYBOARD_BEHAVIOR": 5,
    "DRAWER_POSITION": 3, "DRAWER_TYPE": 4, "MODAL_PRESENTATION": 5, "NAVIGATION_PRESENTATION": 5,
    "BOTTOM_SHEET_INDEX": 4, "LIST_NUM_COLUMNS": 5, "GRID_COLUMNS": 13, "NUMBER_OF_LINES": 5,
    "TEXT_BREAK_STRATEGY": 4, "TEXT_HYPHENATION_FREQUENCY": 4, "LIST_PLACEHOLDER_ROWS": 6,
    "GRID_SPAN": 13, "GRID_SPAN_SM": 13, "GRID_SPAN_MD": 13, "GRID_SPAN_LG": 13, "GRID_SPAN_XL": 13,
    "GRID_SPAN2XL": 13, "GRID_OFFSET": 6, "GRID_OFFSET_SM": 6, "GRID_OFFSET_MD": 6, "GRID_OFFSET_LG": 6,
    "GRID_OFFSET_XL": 6, "GRID_OFFSET2XL": 6, "GRID_ORDER": 6, "GRID_ORDER_SM": 6, "GRID_ORDER_MD": 6,
    "GRID_ORDER_LG": 6, "GRID_ORDER_XL": 6, "GRID_ORDER2XL": 6,
}
BOOL_KEYS = """FLEX_BASIS_CONTENT LIST_FULL_SPAN LIST_HORIZONTAL MARGIN_LEFT_AUTO MARGIN_TOP_AUTO MARGIN_RIGHT_AUTO
MARGIN_BOTTOM_AUTO MULTILINE SCROLL_HORIZONTAL SCROLL_FILL_VIEWPORT SCROLL_PAGING_ENABLED VISIBLE
INCLUDE_FONT_PADDING KEYBOARD_AVOIDING_ENABLED TEXT_ALLOW_FONT_SCALING TEXT_ADJUSTS_FONT_SIZE_TO_FIT
MODAL_STATUS_BAR_TRANSLUCENT MODAL_NAVIGATION_BAR_TRANSLUCENT SAFE_AREA_LEFT SAFE_AREA_TOP SAFE_AREA_RIGHT
SAFE_AREA_BOTTOM_EDGE LIST_PLACEHOLDER""".split()
TEXTS = ["", "Pam", "Hello world", "Olá, você está aí?", "日本語のテキストです", "emoji 😀🎉 ok",
         "a much longer line of text that has to wrap across several lines in a narrow box",
         "ß straße İstanbul ǅ ﬁ", "UPPER lower Mixed", "line\nbreak\nthree", "x" * 120, "   spaces   ",
         "WWWWWWWWWW iiiiiiiii", "١٢٣ عربى", "tab\there"]
FAMILIES = ["", "asset://fonts/Inter.ttf", "sans-serif", "asset://fonts/missing.ttf", "asset://../fonts/Inter.ttf",
            "asset:///abs.ttf", "System", "asset://fonts/./Inter.ttf"]
SECTIONS = ["", "a", "b", "c", "header"]
GRID_TEMPLATES = ["0,2,8,8", "0,1,0,0;600,3,12,12", "0,2,4,4;400,4,8,8;900,6,16,16", "0,0,1,1", "1,2,3,3",
                  "0,2,8", "0,2,8,8;0,3,1,1", "0,65,1,1", "0,2,nan,1", "0,2,1e2,1", "0,2,+1,.5", "",
                  "0,2,0x10,1", "0,2,inf,1", "0,2, 1,1", "0,03,1.,1"]
KIND_WEIGHTS = [("VIEW", 30), ("COLUMN", 10), ("ROW", 10), ("TEXT", 25), ("BUTTON", 4), ("INPUT", 5), ("IMAGE", 5),
                ("SCROLL", 5), ("LIST", 3), ("SPACER", 3), ("PRESSABLE", 6), ("ACTIVITY_INDICATOR", 1), ("SWITCH", 2),
                ("MODAL", 2), ("IMAGE_BACKGROUND", 2), ("KEYBOARD_AVOIDING_VIEW", 3), ("SECTION_LIST", 2),
                ("REFRESH_CONTROL", 1), ("STATUS_BAR", 1), ("SAFE_AREA_VIEW", 4), ("DRAWER_LAYOUT", 1),
                ("INPUT_ACCESSORY_VIEW", 1), ("CUSTOM_VIEW", 2), ("NAVIGATION_HOST", 2), ("VIRTUAL_LIST", 2),
                ("WEB_VIEW", 1), ("MEDIA", 1), ("DRAWING_CANVAS", 1), ("TAB_HOST", 1), ("CANVAS", 1), ("SCREEN", 1)]
CONTAINERS = {"VIEW", "COLUMN", "ROW", "SCROLL", "LIST", "PRESSABLE", "MODAL", "IMAGE_BACKGROUND",
              "KEYBOARD_AVOIDING_VIEW", "SECTION_LIST", "SAFE_AREA_VIEW", "DRAWER_LAYOUT", "CUSTOM_VIEW",
              "NAVIGATION_HOST", "VIRTUAL_LIST", "TAB_HOST", "SCREEN", "BUTTON", "INPUT_ACCESSORY_VIEW"}


def f32(value):
    return struct.unpack("<f", struct.pack("<f", value))[0]


class Gen:
    def __init__(self, seed):
        self.r = random.Random(seed)
        self.next_id = 1
        self.nodes = {}  # id -> [parent, index, kind, props]

    def number(self, signed=False):
        r = self.r
        choice = r.random()
        if choice < 0.4:
            value = r.choice([0, 1, 4, 8, 12, 16, 20, 24, 32, 44, 48, 56, 64, 100, 120, 200, 320, 390, 1000])
            return ("i", -value if signed and r.random() < 0.3 else value)
        if choice < 0.9:
            value = f32(r.choice([0.5, 1.5, 0.25, 33.333, 12.75, 0.1, 2.0 / 3.0, 99.9, 1e-3, 4.5]) *
                        r.choice([1, 1, 2, 10, 50]))
            return ("f", -value if signed and r.random() < 0.3 else value)
        if choice < 0.93:
            return ("f", r.choice([0.0, -0.0, 1e-45, 1e7]))
        if choice < 0.95:
            return ("f", r.choice([1e30, -1e30, 3.4e38 * 10, -8.0]))
        return r.choice([("b", True), ("s", "12"), ("y", b"\x01")])

    def value_for(self, name):
        r = self.r
        if name in NUMBER_KEYS:
            if name.endswith("PERCENT"):
                return ("f", f32(r.choice([0, 10, 25, 33.3, 50, 66.6, 100, 120]))) if r.random() < 0.95 else self.number()
            if name in ("FLEX_GROW", "FLEX_SHRINK"):
                return r.choice([("i", 0), ("i", 1), ("i", 2), ("f", 0.5), ("f", 1.5), ("i", -1)])
            if name == "ASPECT_RATIO":
                return r.choice([("f", 1.0), ("f", f32(16 / 9)), ("f", 0.75), ("i", 2), ("f", 0.0), ("f", 1.25)])
            if name in ("TEXT_MAX_FONT_SIZE_MULTIPLIER", "TEXT_MINIMUM_FONT_SCALE"):
                return r.choice([("f", 0.5), ("f", 1.0), ("f", 1.5), ("f", 2.0), ("f", 0.0), ("i", 3)])
            signed = name.startswith("MARGIN") or name in ("LEFT", "TOP", "RIGHT", "BOTTOM", "LETTER_SPACING",
                                                           "KEYBOARD_VERTICAL_OFFSET")
            return self.number(signed)
        if name in ENUM_KEYS:
            if r.random() < 0.9:
                return ("i", r.randrange(ENUM_KEYS[name] + 1) - (1 if r.random() < 0.05 else 0))
            return r.choice([("f", 1.0), ("f", 2.7), ("b", True), ("i", 1 << 40)])
        if name in BOOL_KEYS:
            return ("b", r.random() < 0.6) if r.random() < 0.93 else r.choice([("i", 1), ("i", 0), ("s", "true")])
        if name == "FONT_WEIGHT":
            return r.choice([("i", 100), ("i", 400), ("i", 700), ("i", 900), ("f", 550.0), ("i", 0), ("i", 5000)])
        if name in ("TEXT", "ACCESSIBILITY_LABEL", "TEST_ID"):
            return ("s", r.choice(TEXTS))
        if name == "TEXT_SPANS":
            return ("s", r.choice(["", "[]", '[{"text":"a","fontWeight":700}]', "bold:1"]))
        if name == "FONT_FAMILY":
            return ("s", r.choice(FAMILIES))
        if name == "FONT_FEATURE_SETTINGS":
            return ("s", r.choice(["", "tnum", "'liga' 0"]))
        if name in ("LIST_SECTION", "LIST_ACTIVE_SECTION"):
            return ("s", r.choice(SECTIONS)) if r.random() < 0.9 else ("i", 1)
        if name == "HOST_NAME":
            return ("s", r.choice(["pam.mobile_ui.grid", "map", ""]))
        if name == "GRID_TEMPLATE":
            if r.random() < 0.8:
                return ("s", r.choice(GRID_TEMPLATES[:3]))
            return ("s", r.choice(GRID_TEMPLATES)) if r.random() < 0.9 else ("i", 3)
        if name == "BOTTOM_SHEET_SNAP_POINTS":
            count = r.choice([0, 1, 2, 3, 17])
            points = [r.choice([0.25, 0.5, 0.9, 1.0, 0.01, 2.0, 0.5, float("nan"), -0.0]) for _ in range(min(count, 4))]
            data = struct.pack("<H", count) + b"".join(struct.pack("<d", p) for p in points)
            return ("y", data if r.random() < 0.9 else data[:-1])
        return self.number()

    LAYOUT_NAMES = NUMBER_KEYS + list(ENUM_KEYS) + BOOL_KEYS + ["FONT_WEIGHT", "TEXT", "TEXT_SPANS", "FONT_FAMILY",
                   "FONT_FEATURE_SETTINGS", "LIST_SECTION", "LIST_ACTIVE_SECTION", "HOST_NAME", "GRID_TEMPLATE",
                   "BOTTOM_SHEET_SNAP_POINTS", "ACCESSIBILITY_LABEL", "TEST_ID"]
    COMMON = ["WIDTH", "HEIGHT", "FLEX_GROW", "PADDING", "MARGIN", "GAP", "FLEX_DIRECTION", "ALIGN_ITEMS",
              "JUSTIFY_CONTENT", "POSITION_TYPE", "TOP", "LEFT", "WIDTH_PERCENT", "FLEX_SHRINK", "PADDING_TOP",
              "PADDING_BOTTOM", "VISIBLE", "FLEX_WRAP", "ALIGN_SELF", "MIN_HEIGHT", "MAX_WIDTH", "BOTTOM", "RIGHT"]

    def props(self, kind):
        r = self.r
        props = {}
        count = r.choice([0, 0, 1, 2, 3, 4, 5, 7])
        for _ in range(count):
            name = r.choice(self.COMMON) if r.random() < 0.5 else r.choice(self.LAYOUT_NAMES)
            props[KEYS[name]] = self.value_for(name)
        if kind in ("TEXT", "BUTTON", "INPUT") and r.random() < 0.9:
            props[KEYS["TEXT"]] = ("s", r.choice(TEXTS))
            for name in ("FONT_SIZE", "FONT_WEIGHT", "FONT_FAMILY", "LINE_HEIGHT", "NUMBER_OF_LINES",
                         "LETTER_SPACING", "TEXT_TRANSFORM", "INCLUDE_FONT_PADDING", "FONT_STYLE"):
                if r.random() < 0.3:
                    props[KEYS[name]] = self.value_for(name)
        if kind == "GRID" or (kind == "VIEW" and r.random() < 0.05):
            props[KEYS["GRID_TEMPLATE" if r.random() < 0.5 else "GRID_COLUMNS"]] = self.value_for(
                "GRID_TEMPLATE" if r.random() < 0.5 else "GRID_COLUMNS")
        if r.random() < 0.03:
            props[r.choice(range(1, 544))] = ("i", r.randrange(-5, 400))
        return props

    def add_subtree(self, parent, index, depth, budget):
        r = self.r
        kinds, weights = zip(*KIND_WEIGHTS)
        kind = r.choices(kinds, weights)[0]
        node_id = self.fresh_id()
        self.nodes[node_id] = [parent, index, kind, self.props(kind)]
        if kind in CONTAINERS and depth < 7:
            children = r.choice([0, 1, 1, 2, 2, 3, 4, 6]) if budget[0] > 0 else 0
            for i in range(children):
                if budget[0] <= 0:
                    break
                budget[0] -= 1
                self.add_subtree(node_id, i, depth + 1, budget)
        return node_id

    def fresh_id(self):
        r = self.r
        if r.random() < 0.15:
            candidate = r.randrange(1, 1 << 63)
        else:
            candidate = self.next_id
            self.next_id += r.choice([1, 1, 1, 2, 7])
        while candidate in self.nodes or candidate == 0:
            candidate += 1
        return candidate

    def tree(self):
        r = self.r
        self.nodes = {}
        root = self.fresh_id()
        self.nodes[root] = [0, 0, r.choice(["SCREEN", "SCREEN", "VIEW", "NAVIGATION_HOST", "SAFE_AREA_VIEW"]),
                            self.props("SCREEN") if r.random() < 0.3 else {}]
        budget = [r.choice([3, 8, 15, 25, 40, 60])]
        for i in range(r.choice([1, 1, 2, 3])):
            budget[0] -= 1
            self.add_subtree(root, i, 1, budget)
        self.root = root
        return encode_tree(root, self.nodes, r)

    def property_patch(self):
        r = self.r
        ops = []
        seen = set()
        ids = list(self.nodes) or [1]
        for _ in range(r.choice([1, 1, 2, 3, 5, 8])):
            node_id = r.choice(ids) if r.random() < 0.97 else 987654321
            if r.random() < 0.6:
                name = r.choice(self.COMMON)
            else:
                name = r.choice(self.LAYOUT_NAMES + ["TEXT"] * 6)
            key = KEYS[name] if r.random() < 0.95 else r.choice([KEYS["BACKGROUND_COLOR"], KEYS["OPACITY"], KEYS["ON_PRESS"]])
            if (node_id, key) in seen:
                continue
            seen.add((node_id, key))
            if r.random() < 0.2:
                value = None
            elif r.random() < 0.15 and node_id in self.nodes and key in self.nodes[node_id][3]:
                value = self.nodes[node_id][3][key]  # unchanged value: no mutation
            else:
                value = self.value_for(name)
            ops.append(("U", node_id, key, value))
            if node_id in self.nodes:
                if value is None:
                    self.nodes[node_id][3].pop(key, None)
                else:
                    self.nodes[node_id][3][key] = value
        return encode_patch(ops)

    def structural_patch(self):
        r = self.r
        ops = []
        for _ in range(r.choice([1, 2, 3, 4])):
            choice = r.random()
            containers = [i for i, n in self.nodes.items() if n[2] in CONTAINERS]
            if choice < 0.4 and containers:
                parent = r.choice(containers)
                used = {n[1] for n in self.nodes.values() if n[0] == parent}
                index = max(used, default=-1) + 1 if r.random() < 0.9 else 0
                kinds, weights = zip(*KIND_WEIGHTS)
                kind = r.choices(kinds, weights)[0]
                node_id = self.fresh_id()
                props = self.props(kind)
                self.nodes[node_id] = [parent, index, kind, props]
                ops.append(("C", node_id, parent, index, kind, props))
            elif choice < 0.7:
                leaves = [i for i in self.nodes if i != self.root and not any(n[0] == i for n in self.nodes.values())]
                if leaves:
                    victim = r.choice(leaves) if r.random() < 0.95 else r.choice(list(self.nodes))
                    ops.append(("R", victim))
                    self.nodes.pop(victim, None)
            elif choice < 0.85:
                movable = [i for i in self.nodes if i != self.root]
                if movable and containers:
                    node_id = r.choice(movable)
                    parent = r.choice(containers)
                    used = {n[1] for i, n in self.nodes.items() if n[0] == parent and i != node_id}
                    index = max(used, default=-1) + 1
                    ops.append(("M", node_id, parent, index))
                    self.nodes[node_id][0] = parent
                    self.nodes[node_id][1] = index
            elif choice < 0.95:
                if not self.nodes:
                    continue
                node_id = r.choice(list(self.nodes))
                name = r.choice(self.COMMON)
                value = self.value_for(name)
                if all(not (op[0] == "U" and op[1] == node_id and op[2] == KEYS[name]) for op in ops):
                    ops.append(("U", node_id, KEYS[name], value))
                    self.nodes[node_id][3][KEYS[name]] = value
            else:
                ops.append(("S", self.root if r.random() < 0.8 or not self.nodes else r.choice(list(self.nodes))))
        return encode_patch(ops)


def encode_value(value):
    tag, payload = value
    if tag == "s":
        data = payload.encode()
        return b"\x01" + struct.pack("<I", len(data)) + data
    if tag == "i":
        return b"\x02" + struct.pack("<q", max(min(payload, (1 << 63) - 1), -(1 << 63)))
    if tag == "f":
        if payload != payload or payload in (float("inf"), float("-inf")):
            payload = 0.0
        return b"\x03" + struct.pack("<d", payload)
    if tag == "b":
        return b"\x04" + (b"\x01" if payload else b"\x00")
    return b"\x05" + struct.pack("<I", len(payload)) + payload


def encode_node(node_id, parent, index, kind, props):
    out = struct.pack("<QQIBH", node_id, parent, index, KINDS[kind], len(props))
    for key in props:
        out += struct.pack("<H", key) + encode_value(props[key])
    return out


def encode_tree(root, nodes, r):
    ids = list(nodes)
    r.shuffle(ids)
    out = b"PNT1" + struct.pack("<HQI", 1, root, len(ids))
    for node_id in ids:
        parent, index, kind, props = nodes[node_id]
        out += encode_node(node_id, parent, index, kind, props)
    return out


def encode_patch(ops):
    out = b"PNP1" + struct.pack("<HI", 1, len(ops))
    for op in ops:
        if op[0] == "C":
            out += b"\x01" + encode_node(op[1], op[2], op[3], op[4], op[5])
        elif op[0] == "R":
            out += b"\x02" + struct.pack("<Q", op[1])
        elif op[0] == "U":
            out += b"\x03" + struct.pack("<QH", op[1], op[2])
            out += b"\x02" if op[3] is None else b"\x01" + encode_value(op[3])
        elif op[0] == "M":
            out += b"\x04" + struct.pack("<QQI", op[1], op[2], op[3])
        else:
            out += b"\x05" + struct.pack("<Q", op[1])
    return out


def fmt(value):
    return float(f32(value)).hex()


def main():
    seed = int(sys.argv[1])
    g = Gen(seed)
    r = g.r
    lines = []
    width = r.choice([320, 360, 390, 412, 768, 1024, 1280, 393.5, 600])
    height = r.choice([568, 640, 800, 844, 915, 1024, 720])
    lines.append(f"switch {fmt(r.choice([0, 0, 51, 63]))} {fmt(r.choice([0, 0, 31, 28]))}")
    lines.append(f"viewport {fmt(width)} {fmt(height)}")
    if r.random() < 0.6:
        lines.append("measurer on")
    if r.random() < 0.5:
        lines.append("asset_root tests/fixtures")
    if r.random() < 0.7:
        lines.append(f"insets {fmt(r.choice([0, 0, 12]))} {fmt(r.choice([0, 24, 47, 59]))} "
                     f"{fmt(r.choice([0, 0, 12]))} {fmt(r.choice([0, 16, 34, 48]))}")
    if r.random() < 0.4:
        lines.append(f"policy {r.choice([0, 1, 2, 3])}")
    if r.random() < 0.3:
        lines.append(f"text_scale {fmt(r.choice([0.85, 1.0, 1.3, 2.0]))}")
    if r.random() < 0.2:
        lines.append(f"keyboard {fmt(r.choice([0, 280, 336.5]))}")
    lines.append("commit " + g.tree().hex())
    for _ in range(r.choice([2, 4, 6, 10])):
        choice = r.random()
        if choice < 0.4:
            lines.append("commit " + g.property_patch().hex())
        elif choice < 0.55:
            lines.append("commit " + g.structural_patch().hex())
        elif choice < 0.6:
            lines.append("commit " + g.tree().hex())
        elif choice < 0.67:
            lines.append(f"relayout {fmt(r.choice([width, height, 500, 320]))} {fmt(r.choice([height, width, 700]))}")
        elif choice < 0.71:
            lines.append(f"relayout_metrics {fmt(width)} {fmt(height)} {fmt(r.choice([1.0, 1.5, 0.0]))}")
        elif choice < 0.75:
            lines.append("remount")
        elif choice < 0.8:
            lines.append(f"keyboard {fmt(r.choice([0, 280, 336.5, -1]))}")
        elif choice < 0.85:
            modals = [i for i, n in g.nodes.items() if n[2] in ("MODAL",)] or [1]
            lines.append(f"surface_keyboard {r.choice(modals)} {fmt(r.choice([0, 300, 260.25]))}")
        elif choice < 0.88:
            lines.append(f"insets {fmt(0)} {fmt(r.choice([0, 44]))} {fmt(0)} {fmt(r.choice([0, 34]))}")
        elif choice < 0.91:
            lines.append(f"policy {r.choice([0, 1, 2])}")
        elif choice < 0.94:
            customs = [i for i, n in g.nodes.items() if n[2] == "CUSTOM_VIEW"]
            owner = r.choice(customs) if customs else r.choice(list(g.nodes) or [1])
            kids = [i for i, n in g.nodes.items() if n[0] == owner] or [owner]
            lines.append(f"child {owner} {r.choice(kids)} {r.choice([0, 1, 1, 2])}")
        elif choice < 0.96:
            lines.append("invalidate")
        elif choice < 0.98:
            lines.append(f"measurer {r.choice(['on', 'off'])}")
        else:
            lines.append(f"text_scale {fmt(r.choice([1.0, 1.2, -1.0]))}")
    lines.append("stats")
    print("\n".join(lines))


if __name__ == "__main__":
    main()
