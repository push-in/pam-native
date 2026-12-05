#!/usr/bin/env python3
"""Captures real desktop frames from pam-desktop examples as driver scripts.

usage: capture_examples.py PHP PAM_DESKTOP_CHECKOUT OUTPUT_DIR [EXAMPLE...]

Stands in for the host on the worker channel (`u32 length LE · u8 type ·
payload`): starts `PHP packages/desktop/bin/pam-desktop-worker <entry>`,
keeps every Commit frame (PNT1/PNP1) until Ready, asks for one more turn
(Flush → Idle), then presses up to PRESSES nodes that listen to OnPress
(spread over the tree, each followed by Flush → Idle) and shuts the worker
down. Module calls get no answer.
Each example becomes `example-<name>.script`: the frames committed in order
with the desktop measurer on and the window size of its pam-desktop.json,
followed by relayouts at other window sizes and text scales.

The checkout needs `vendor/autoload.php` (composer dump-autoload).
Run with python3, never through a shell.
"""
import json
import os
import struct
import subprocess
import sys
from pathlib import Path

COMMIT, READY, IDLE = 0x01, 0x05, 0x06
EVENT, FLUSH, SHUTDOWN = 0x01, 0x03, 0x05
ON_PRESS, PRESS = 14, 1
PRESSES = 12
# What the Rust host exports (pam-desktop-ui runtime.rs renderer_contract_json).
CONTRACT = '{"abi":1,"events":[80,2011],"properties":[543,2052],"protocol":[1,1]}'


def read_message(stream):
    header = stream.read(5)
    if len(header) < 5:
        return None
    length, kind = struct.unpack("<IB", header)
    payload = stream.read(length - 1) if length > 1 else b""
    return kind, payload


def send(stream, kind, payload=b""):
    stream.write(struct.pack("<IB", len(payload) + 1, kind) + payload)
    stream.flush()


def pressable_nodes(frame):
    """Ids of the nodes of a PNT1 frame that carry OnPress, ascending."""
    if frame[:4] != b"PNT1":
        return []
    offset = 4 + 2 + 8
    (count,) = struct.unpack_from("<I", frame, offset)
    offset += 4
    found = []
    for _ in range(count):
        node_id, _parent, _index, _kind, properties = struct.unpack_from("<QQIBH", frame, offset)
        offset += 23
        for _ in range(properties):
            key, tag = struct.unpack_from("<HB", frame, offset)
            offset += 3
            if tag in (1, 5):
                (length,) = struct.unpack_from("<I", frame, offset)
                offset += 4 + length
            elif tag in (2, 3):
                offset += 8
            elif tag == 4:
                offset += 1
            if key == ON_PRESS:
                found.append(node_id)
    return sorted(set(found))


def until_idle(worker, frames):
    send(worker.stdin, FLUSH)
    while True:
        message = read_message(worker.stdout)
        if message is None:
            return False
        kind, payload = message
        if kind == COMMIT:
            frames.append(payload)
        elif kind == IDLE:
            return True


def capture(php, checkout, example):
    root = checkout / "examples" / example
    entry = root / "index.php"
    if not entry.is_file():
        return None
    width, height = 1024.0, 768.0
    manifest = root / "pam-desktop.json"
    if manifest.is_file():
        try:
            window = json.loads(manifest.read_text()).get("window", {})
            width = float(window.get("width", width))
            height = float(window.get("height", height))
        except (ValueError, AttributeError):
            pass
    env = dict(os.environ, PAM_DESKTOP_DATA_DIR=str(checkout / ".capture-data" / example),
               PAM_RENDERER_CONTRACT=CONTRACT)
    worker = subprocess.Popen([php, str(checkout / "packages/desktop/bin/pam-desktop-worker"), str(entry)],
                              stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                              cwd=root, env=env)
    frames = []
    flushed = False
    try:
        while True:
            message = read_message(worker.stdout)
            if message is None:
                break
            kind, payload = message
            if kind == COMMIT:
                frames.append(payload)
            elif kind == READY and not flushed:
                flushed = True
                send(worker.stdin, FLUSH)
            elif kind == IDLE or (kind == READY and flushed):
                break
        pressable = pressable_nodes(frames[0]) if frames else []
        step = max(1, len(pressable) // PRESSES)
        for node in pressable[::step][:PRESSES]:
            send(worker.stdin, EVENT, struct.pack("<QH", node, PRESS))
            if not until_idle(worker, frames):
                break
        send(worker.stdin, SHUTDOWN)
        worker.stdin.close()
    except BrokenPipeError:
        pass
    try:
        worker.wait(timeout=30)
    except subprocess.TimeoutExpired:
        worker.kill()
        worker.wait()
    if not frames:
        return None
    lines = ["measurer on", f"viewport {width!r} {height!r}", "text_scale 1.0"]
    lines += ["commit " + frame.hex() for frame in frames]
    for w, h, s in ((width, height, 1.25), (800.0, 600.0, 1.0), (1600.0, 1000.0, 1.0), (360.0, 640.0, 1.0),
                    (width, height, 1.0)):
        lines.append(f"relayout_metrics {w!r} {h!r} {s!r}")
    lines += ["remount", "stats"]
    return "\n".join(lines) + "\n"


def main():
    if len(sys.argv) < 4:
        print(__doc__)
        return 2
    php, checkout, output = sys.argv[1], Path(sys.argv[2]).resolve(), Path(sys.argv[3])
    output.mkdir(parents=True, exist_ok=True)
    examples = sys.argv[4:] or sorted(p.name for p in (checkout / "examples").iterdir() if p.is_dir())
    for example in examples:
        script = capture(php, checkout, example)
        if script is None:
            print(f"{example}: no frames")
            continue
        (output / f"example-{example}.script").write_text(script)
        print(f"{example}: {script.count('commit ')} frames")
    return 0


if __name__ == "__main__":
    sys.exit(main())
