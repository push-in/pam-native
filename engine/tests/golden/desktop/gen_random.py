#!/usr/bin/env python3
"""Seeded random engine scripts for the desktop golden driver.

usage: gen_random.py SEED > script

The native generator (../gen_random.py) with the desktop profile: the
desktop table (scrollbar gutters, grid tracks, tables, inline formatting
contexts, LengthUnits, MinWidthAuto, CompositedLayer, ScrollBothAxes,
InputSize, MenuListOptions, TextSpanBoxes, VerticalAlign, TextAlign,
TabPosition), node kind 32 (Terminal), whole table and inline subtrees,
desktop window sizes, per-surface window sizes and invalid values.
Run with python3.
"""
import importlib.util
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
_spec = importlib.util.spec_from_file_location("pam_gen_random_native", HERE.parent / "gen_random.py")
base = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(base)

KEYS, KINDS = base.KEYS, base.KINDS
encode_tree, encode_patch, fmt, f32 = base.encode_tree, base.encode_patch, base.fmt, base.f32

NUMBER_KEYS = base.NUMBER_KEYS + ["SCROLLBAR_THICKNESS"]
ENUM_KEYS = dict(base.ENUM_KEYS, SCROLLBAR_GUTTER=4, SCROLLBAR_WIDTH=4, TABLE_DISPLAY=5, TABLE_LAYOUT=3,
                 BORDER_COLLAPSE=3, VERTICAL_ALIGN=7, INLINE_LEVEL=4, TEXT_ALIGN=4, OVERFLOW=3, TAB_POSITION=4)
BOOL_KEYS = base.BOOL_KEYS + ["COMPOSITED_LAYER", "SCROLL_BOTH_AXES", "MIN_WIDTH_AUTO", "TEXT_INLINE_BLOCK"]
GRID_TRACKS = ["0,1.8;300,0.9", "0,1;0,1;0,1", "200,1;0,2", "0,1;0,1", "120,1;0,1;80,0.5;0,3", "", "0,0", "-1,1",
               "0,NaN", "0,inf", "0,1,2", "1e3,1;5,1", " 0,1", "0,1;", ";".join(["0,1"] * 65), "0.5,1;1.5,2"]
SPAN_BOXES = ["", "0,3,2,4,2,4,1,1,1,1,4278190080,3,4294901760,20", "0,2,0,6,0,6,0,0,0,0,0,0,0,0,1",
              "1,4,1,1,1,1,0,0,0,0,0,0,0,18;5,9,2,2,2,2,1,1,1,1,255,2,0,0"]
MENU_OPTIONS = ["Livre\nIndisponível\nOcupada", "", "a\n\nbb", "Option one\nOption two is longer", "x"]
TEXTS = base.TEXTS + ["supercalifragilistic expialidocious", "a b c d e f g h", "nowrap-word-that-is-long"]
KIND_WEIGHTS = base.KIND_WEIGHTS + [("TERMINAL", 1)]
SCROLLS = {"SCROLL", "LIST", "VIRTUAL_LIST", "SECTION_LIST"}


class Gen(base.Gen):
    LAYOUT_NAMES = base.Gen.LAYOUT_NAMES + [
        "SCROLLBAR_GUTTER", "SCROLLBAR_WIDTH", "SCROLLBAR_THICKNESS", "SCROLLBAR_COLOR", "GRID_TRACKS",
        "TABLE_DISPLAY", "TABLE_LAYOUT", "BORDER_COLLAPSE", "VERTICAL_ALIGN", "INLINE_LEVEL", "TEXT_ALIGN",
        "OVERFLOW", "TAB_POSITION", "COMPOSITED_LAYER", "SCROLL_BOTH_AXES", "MIN_WIDTH_AUTO", "TEXT_INLINE_BLOCK",
        "LENGTH_UNITS", "MENU_LIST_OPTIONS", "INPUT_SIZE", "TEXT_SPAN_BOXES"]
    COMMON = base.Gen.COMMON + ["INLINE_LEVEL", "MIN_WIDTH_AUTO", "LENGTH_UNITS", "COMPOSITED_LAYER",
                                "VERTICAL_ALIGN", "TEXT_ALIGN"]

    def value_for(self, name):
        r = self.r
        if name in ENUM_KEYS and name not in base.ENUM_KEYS:
            if r.random() < 0.92:
                return ("i", r.randrange(ENUM_KEYS[name] + 1) - (1 if r.random() < 0.05 else 0))
            return r.choice([("f", 1.0), ("f", 2.7), ("b", True), ("i", 1 << 40)])
        if name in BOOL_KEYS and name not in base.BOOL_KEYS:
            return ("b", r.random() < 0.7) if r.random() < 0.95 else r.choice([("i", 1), ("s", "true")])
        if name == "SCROLLBAR_THICKNESS":
            return r.choice([("f", 8.0), ("i", 12), ("f", 0.0), ("f", -3.0), ("f", 100.0), ("f", 6.5)])
        if name in ("SCROLLBAR_COLOR",):
            return r.choice([("i", 4278190080), ("i", 0), ("s", "red")])
        if name == "GRID_TRACKS":
            return ("s", r.choice(GRID_TRACKS[:6])) if r.random() < 0.8 else r.choice(
                [("s", r.choice(GRID_TRACKS)), ("i", 3)])
        if name == "TEXT_SPAN_BOXES":
            return ("s", r.choice(SPAN_BOXES))
        if name == "MENU_LIST_OPTIONS":
            return ("s", r.choice(MENU_OPTIONS)) if r.random() < 0.95 else ("i", 2)
        if name == "INPUT_SIZE":
            return r.choice([("i", 20), ("i", 10), ("i", 0), ("i", -4), ("i", 3), ("f", 5.0)])
        if name == "LENGTH_UNITS":
            pairs = []
            for _ in range(r.choice([1, 1, 2, 3])):
                key = KEYS[r.choice(["WIDTH", "HEIGHT", "PADDING", "GAP", "MARGIN_LEFT", "MIN_WIDTH", "MAX_WIDTH",
                                     "PADDING_LEFT", "LEFT", "FONT_SIZE", "LETTER_SPACING"])]
                unit = r.choice(["ch", "ch", "ch", "em", "px"])
                pairs.append(f"{key}={unit}" if r.random() < 0.9 else f" {key} = {unit} ")
            return ("s", ";".join(pairs)) if r.random() < 0.95 else ("s", "garbage")
        if name in ("TEXT", "ACCESSIBILITY_LABEL", "TEST_ID"):
            return ("s", r.choice(TEXTS))
        return super().value_for(name)

    def props(self, kind):
        r = self.r
        props = super().props(kind)
        if kind in SCROLLS and r.random() < 0.4:
            for name in ("SCROLLBAR_GUTTER", "SCROLLBAR_WIDTH", "SCROLLBAR_THICKNESS", "SCROLLBAR_COLOR",
                         "SCROLL_BOTH_AXES", "GRID_COLUMN_GAP", "GRID_ROW_GAP", "LIST_NUM_COLUMNS", "MAX_HEIGHT"):
                if r.random() < 0.35:
                    props[KEYS[name]] = self.value_for(name)
        if kind == "INPUT" and r.random() < 0.5:
            for name in ("INPUT_SIZE", "FONT_FAMILY", "PADDING_LEFT", "BORDER_WIDTH", "MULTILINE", "WIDTH"):
                if r.random() < 0.4:
                    props[KEYS[name]] = self.value_for(name)
        if kind == "TEXT" and r.random() < 0.15:
            props[KEYS["MENU_LIST_OPTIONS"]] = self.value_for("MENU_LIST_OPTIONS")
        if kind == "TEXT" and r.random() < 0.1:
            props[KEYS["TEXT_SPAN_BOXES"]] = self.value_for("TEXT_SPAN_BOXES")
        if kind == "BUTTON" and r.random() < 0.5:
            for name in ("PADDING_HORIZONTAL", "PADDING_VERTICAL", "PADDING_TOP", "PADDING_LEFT", "BORDER_WIDTH"):
                if r.random() < 0.4:
                    props[KEYS[name]] = self.value_for(name)
        if kind == "TAB_HOST" and r.random() < 0.7:
            props[KEYS["TAB_POSITION"]] = self.value_for("TAB_POSITION")
        if kind in ("VIEW", "COLUMN", "ROW") and r.random() < 0.06:
            props[KEYS["GRID_TRACKS"]] = self.value_for("GRID_TRACKS")
        if r.random() < 0.08:
            props[KEYS["LENGTH_UNITS"]] = self.value_for("LENGTH_UNITS")
            props[KEYS[r.choice(["WIDTH", "PADDING", "GAP", "MIN_WIDTH"])]] = ("f", r.choice([2.0, 10.0, 0.5, 20.0]))
        if r.random() < 0.02:
            props[r.choice(range(2001, 2053))] = ("i", r.randrange(-2, 6))
        return props

    def leaf(self, parent, index, kind, props):
        node_id = self.fresh_id()
        self.nodes[node_id] = [parent, index, kind, props]
        return node_id

    def table(self, parent, index, depth, budget):
        """A CSS table: rows (some in row groups, some in a VirtualList) of cells."""
        r = self.r
        props = {KEYS["TABLE_DISPLAY"]: ("i", 1)}
        for name in ("TABLE_LAYOUT", "BORDER_COLLAPSE", "WIDTH", "BORDER_WIDTH", "PADDING", "WIDTH_PERCENT"):
            if r.random() < 0.4:
                props[KEYS[name]] = self.value_for(name)
        table = self.leaf(parent, index, "VIEW", props)
        columns = r.choice([1, 2, 3, 4])
        position = 0
        for _ in range(r.choice([1, 2, 3])):
            if budget[0] <= 0:
                break
            grouped = r.random() < 0.4
            holder, holder_index = table, position
            if grouped:
                group_props = {KEYS["TABLE_DISPLAY"]: ("i", 2)} if r.random() < 0.7 else {}
                if r.random() < 0.3:
                    group_props[KEYS["MAX_HEIGHT"]] = ("f", r.choice([40.0, 100.0, 1000.0]))
                holder = self.leaf(table, position, r.choice(["VIEW", "VIEW", "VIRTUAL_LIST"]), group_props)
                holder_index = 0
            position += 1
            for row_index in range(r.choice([1, 2, 3]) if grouped else 1):
                budget[0] -= 1
                row_props = {KEYS["TABLE_DISPLAY"]: ("i", 3)}
                for name in ("HEIGHT", "MIN_HEIGHT", "BORDER_WIDTH", "BORDER_TOP_WIDTH", "VISIBLE"):
                    if r.random() < 0.2:
                        row_props[KEYS[name]] = self.value_for(name)
                row = self.leaf(holder, holder_index + row_index, r.choice(["ROW", "VIEW"]), row_props)
                for c in range(columns if r.random() < 0.85 else r.choice([1, columns + 1])):
                    cell_props = {KEYS["TABLE_DISPLAY"]: ("i", 4)}
                    for name in ("WIDTH", "WIDTH_PERCENT", "VERTICAL_ALIGN", "PADDING", "BORDER_WIDTH",
                                 "BORDER_LEFT_WIDTH", "BORDER_BOTTOM_WIDTH", "JUSTIFY_CONTENT", "ALIGN_ITEMS"):
                        if r.random() < 0.25:
                            cell_props[KEYS[name]] = self.value_for(name)
                    cell = self.leaf(row, c, r.choice(["VIEW", "COLUMN", "ROW"]), cell_props)
                    text_props = {KEYS["TEXT"]: ("s", r.choice(TEXTS))}
                    if r.random() < 0.3:
                        text_props[KEYS["NUMBER_OF_LINES"]] = ("i", 1)
                    self.leaf(cell, 0, "TEXT", text_props)
        return table

    def inline(self, parent, index, depth, budget):
        """A container whose children are inline-level (or a mix: anonymous blocks)."""
        r = self.r
        props = {}
        for name in ("FONT_SIZE", "LINE_HEIGHT", "TEXT_ALIGN", "FLEX_DIRECTION", "ALIGN_ITEMS", "JUSTIFY_CONTENT",
                     "PADDING", "GAP", "GRID_COLUMN_GAP", "WIDTH", "HEIGHT", "FONT_FAMILY"):
            if r.random() < 0.3:
                props[KEYS[name]] = self.value_for(name)
        container = self.leaf(parent, index, r.choice(["VIEW", "COLUMN", "ROW", "PRESSABLE"]), props)
        mixed = r.random() < 0.35
        for i in range(r.choice([1, 2, 3, 4, 6])):
            budget[0] -= 1
            if mixed and r.random() < 0.3:
                self.add_subtree(container, i, depth + 1, budget)
                continue
            kind = r.choice(["TEXT", "TEXT", "TEXT", "VIEW", "INPUT", "BUTTON", "ROW"])
            child_props = self.props(kind) if r.random() < 0.3 else {}
            child_props[KEYS["INLINE_LEVEL"]] = ("i", r.choice([1, 1, 2, 2, 3]))
            for name in ("VERTICAL_ALIGN", "MARGIN_LEFT", "MARGIN_TOP", "PADDING", "BORDER_WIDTH", "HEIGHT",
                         "WIDTH", "MIN_WIDTH", "MAX_WIDTH", "MULTILINE", "OVERFLOW", "LINE_HEIGHT"):
                if r.random() < 0.15:
                    child_props[KEYS[name]] = self.value_for(name)
            if kind in ("TEXT", "BUTTON", "INPUT"):
                child_props[KEYS["TEXT"]] = ("s", r.choice(TEXTS))
            node = self.leaf(container, i, kind, child_props)
            if kind in ("VIEW", "ROW") and r.random() < 0.6:
                self.leaf(node, 0, "TEXT", {KEYS["TEXT"]: ("s", r.choice(TEXTS))})
        return container

    def add_subtree(self, parent, index, depth, budget):
        r = self.r
        if depth < 6 and budget[0] > 3:
            choice = r.random()
            if choice < 0.08:
                return self.table(parent, index, depth, budget)
            if choice < 0.16:
                return self.inline(parent, index, depth, budget)
        kinds, weights = zip(*KIND_WEIGHTS)
        kind = r.choices(kinds, weights)[0]
        node_id = self.fresh_id()
        self.nodes[node_id] = [parent, index, kind, self.props(kind)]
        if kind in base.CONTAINERS and depth < 7:
            children = r.choice([0, 1, 1, 2, 2, 3, 4, 6]) if budget[0] > 0 else 0
            for i in range(children):
                if budget[0] <= 0:
                    break
                budget[0] -= 1
                self.add_subtree(node_id, i, depth + 1, budget)
        return node_id

    def structural_patch(self):
        # The base generator draws node kinds from its own table: use ours.
        saved = base.KIND_WEIGHTS
        base.KIND_WEIGHTS = KIND_WEIGHTS
        try:
            return super().structural_patch()
        finally:
            base.KIND_WEIGHTS = saved


def main():
    seed = int(sys.argv[1])
    g = Gen(seed)
    r = g.r
    lines = []
    width = r.choice([360, 640, 800, 1024, 1280, 1440, 900.5, 1920])
    height = r.choice([480, 600, 720, 800, 900, 1080])
    lines.append(f"switch {fmt(r.choice([0, 0, 0, 51, 40]))} {fmt(r.choice([0, 0, 0, 31, 24]))}")
    lines.append(f"viewport {fmt(width)} {fmt(height)}")
    if r.random() < 0.85:
        lines.append("measurer on")
    if r.random() < 0.4:
        lines.append("asset_root tests/fixtures")
    if r.random() < 0.3:
        lines.append(f"insets {fmt(0)} {fmt(r.choice([0, 28]))} {fmt(0)} {fmt(r.choice([0, 0, 16]))}")
    if r.random() < 0.3:
        lines.append(f"policy {r.choice([0, 1, 2])}")
    if r.random() < 0.3:
        lines.append(f"text_scale {fmt(r.choice([0.9, 1.0, 1.25, 2.0]))}")
    lines.append("commit " + g.tree().hex())
    for _ in range(r.choice([2, 4, 6, 10])):
        choice = r.random()
        if choice < 0.38:
            lines.append("commit " + g.property_patch().hex())
        elif choice < 0.55:
            lines.append("commit " + g.structural_patch().hex())
        elif choice < 0.6:
            lines.append("commit " + g.tree().hex())
        elif choice < 0.68:
            lines.append(f"relayout {fmt(r.choice([width, 800, 1280, 500]))} {fmt(r.choice([height, 600, 700]))}")
        elif choice < 0.72:
            lines.append(f"relayout_metrics {fmt(width)} {fmt(height)} {fmt(r.choice([1.0, 1.5, 0.0]))}")
        elif choice < 0.76:
            lines.append("remount")
        elif choice < 0.82:
            modals = [i for i, n in g.nodes.items() if n[2] == "MODAL"] or [1]
            size = r.choice([(480, 360), (0, 0), (640.5, 480), (-1, 5)])
            lines.append(f"surface_size {r.choice(modals)} {fmt(size[0])} {fmt(size[1])}")
        elif choice < 0.85:
            modals = [i for i, n in g.nodes.items() if n[2] == "MODAL"] or [1]
            lines.append(f"surface_keyboard {r.choice(modals)} {fmt(r.choice([0, 300]))}")
        elif choice < 0.88:
            lines.append(f"keyboard {fmt(r.choice([0, 280]))}")
        elif choice < 0.91:
            customs = [i for i, n in g.nodes.items() if n[2] == "CUSTOM_VIEW"]
            owner = r.choice(customs) if customs else r.choice(list(g.nodes) or [1])
            kids = [i for i, n in g.nodes.items() if n[0] == owner] or [owner]
            lines.append(f"child {owner} {r.choice(kids)} {r.choice([0, 1])}")
        elif choice < 0.94:
            lines.append("invalidate")
        elif choice < 0.97:
            lines.append(f"measurer {r.choice(['on', 'on', 'off'])}")
        else:
            lines.append(f"text_scale {fmt(r.choice([1.0, 1.2, -1.0]))}")
    # Surface sizes are process wide in the driver: leave none behind.
    lines.append("stats")
    print("\n".join(lines))


if __name__ == "__main__":
    main()
