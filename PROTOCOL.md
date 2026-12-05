# Pam Native protocol v1

Pam Native uses one versioned, bounded, little-endian binary protocol between
the persistent PHP runtime, the C layout/diff engine and the Android/iOS UI
renderers.

## Compatibility

| SDK | Protocol | PHP | Android | iOS |
| --- | ---: | --- | --- | --- |
| `pushinbr/pam-native 0.6.x` | `1` | `8.4.x`, `8.5.x` | API 26–36 | current supported Xcode/iOS toolchain |

All four peers must support the exact protocol version. A mismatched version is
rejected before any node or mutation is applied. Protocol identifiers are
sequential integers beginning at `1`; existing identifiers are never renamed,
reused or renumbered.

New optional properties, node kinds, event kinds and native operations may only
be appended. A change to an existing field's representation or meaning requires
a new protocol version and an explicit compatibility adapter.

Protocol v1 currently appends properties through ID `451` and events through
ID `65`. Property `450` carries a bounded JSON list of custom accessibility
actions, property `451` marks its event handler, and event `65` returns the
selected stable action name. Android and iOS independently reject malformed,
duplicate, oversized, or more than eight action definitions.

Windowed lists append properties `541` (`ListPlaceholder`, a
childless placeholder), `542` (`ListWindowed`, on a `VirtualList` whose rows
are materialized by window) and `543` (`ListPlaceholderRows`, integer), and
event `80` (`ListWindow`). In a single-column list each run of rows outside
the window is one `View` placeholder at the index of its first row, carrying
`ListPlaceholderRows` when it stands for more than one row; the engine sizes
it rows x the list estimate. Multi-column lists keep one placeholder per
cell (the row root without its children). The host sends
`"@<first row>,<last row>"` (row indexes, including rows inside a run) of
the rows on screen when a placeholder is near them; `"<first id>,<last id>"`
(node ids of materialized rows) is still accepted for lists without
`windowSize`. The event is consumed by the runtime, never by application
callbacks. A list with `windowSize` sends no runs: every row outside its
window is its own placeholder, keyed like the row, with the row's measured
`Height` (and margins); hosts report the same `@first,last` rows.
The core tables are closed at property `543` and event `80`. New
identifiers go to the extension table, which starts at `1001` and uses the
same `u16` property field, so no frame bytes change. Each host exports a
renderer contract (`PAM_RENDERER_CONTRACT`) with its ABI, protocol range and
highest core and extension IDs. PHP refuses an incompatible renderer at boot
and never sends an extension ID the renderer did not declare; it throws
`ProtocolMismatchException` before the frame is built. See
[docs/protocol-extension-table.md](docs/protocol-extension-table.md).

## Frames

Every integer and floating-point value is little-endian.

| Frame | Magic | Producer | Consumer |
| --- | --- | --- | --- |
| complete tree | `PNT1` | PHP | engine |
| incremental patch | `PNP1` | PHP | engine |
| UI mutation batch | `PNB1` | engine | Android / iOS |

Each frame starts with its four-byte magic, a `u16` protocol version and bounded
payload counts. Strings and opaque values use a `u32` byte length. Node IDs are
non-zero `u64` values. The implementation rejects duplicate IDs/properties,
cycles, disconnected trees, invalid enum values, trailing bytes and payloads
over their published limits. Text is strict UTF-8: the PHP producer and the
engine, Android and iOS decoders reject malformed sequences instead of replacing
bytes or silently producing empty strings. Opaque tag-`5` values remain binary.
Floating-point properties and module-map decimals must be finite; `NaN` and
positive/negative infinity are rejected by producers and consumers.
Layout frames (`PNB1` mutation `5`) carry `x`, `y`, `width` and `height` as
`f32` points. The origin may be any finite value, negative included: CSS
offsets and negative margins place a box outside its parent (`top: -200px`).
Width and height must be finite and non-negative. The layout engine
never emits anything else, the engine encoder refuses it and the engine,
Android and iOS decoders reject it. A host that rejects a batch (or fails part-way
through mounting one) clears its tree and asks the engine for a full remount
of the retained tree, so later patches never target nodes it never created.
Wire maps encode portable ASCII keys in ascending byte order. PHP, Kotlin and
Swift pin the same all-value-type golden bytes, so insertion order cannot alter
payload hashes or snapshots; decoders remain compatible with valid legacy maps
in any order.

Patch application is transactional. A rejected `PNP1` frame leaves the
retained tree untouched; the PHP encoder then resynchronizes with a complete
`PNT1` frame while keeping component and element identities stable. Native
bridges expose the exact failure through `pam_native_engine_last_error`.

The canonical enum tables live in:

- PHP: `NodeKind`, `PropKey`, `EventKind`, `NativeOperation`;
- C engine: `engine/include/pam_native_protocol.h`, the generated
  `engine/include/pam_native_keys.h` and `engine/src/protocol.c`;
- Android: `PamProtocol.kt`, `PamRenderer.kt`, `NativeModuleRegistry.kt`.
- iOS: `PamProtocol.swift`, `PamRenderer.swift`, `NativeModuleRegistry.swift`.

## Golden compatibility gates

C engine tests (`engine/tests/protocol_test.c`) pin byte-for-byte v1 tree,
patch and batch frames. PHP tests pin
sequential integer enums and deterministic full/patch encoding. Android and iOS
always check `PAM_PROTOCOL_VERSION` before decoding a mutation batch.
`python3 scripts/protocol-parity.py` additionally proves PHP/C engine/Kotlin/Swift
version and safety-limit equality, including the one-MiB total WireMap envelope,
exact host enum coverage where required, and rejects duplicate, unknown or
renamed numeric identifiers.

Release CI must run all three gates. Changing a golden frame under protocol v1
is a release blocker, not a snapshot update.

## Runtime limits

| Resource | Limit |
| --- | ---: |
| frame | 16 MiB |
| nodes | 100,000 |
| tree depth | 512 |
| properties per node | 128 |
| string/opaque property | 1 MiB |
| complete packed list or section collection | 1 MiB |
| packed list items / section entries | 100,000 |
| packed sections | 10,000 |
| complete native module WireMap | 1 MiB |
| queued native event payload | 1 MiB |

These limits are part of protocol v1 and protect both memory use and decoder
complexity. C engine, PHP, Android and iOS boundary tests accept their exact limits,
reject the next unit, and validate declared lengths before copying payloads.
WireMap's one-MiB limit covers the complete encoded envelope rather than each
field independently, so the SDK cannot produce a call that only fails at the
platform host. Packed list titles and items use strict UTF-8, and their limit
likewise covers the complete collection envelope. Section headers count toward
the 100,000-entry aggregate; the SDK and both hosts reject oversized declared
counts before allocating their index tables.
