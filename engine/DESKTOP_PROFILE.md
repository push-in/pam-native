# Desktop profile of the C engine

`make PROFILE=desktop` builds this engine with `-DPAM_ENGINE_DESKTOP=1` as
`libpam_desktop_engine.a` (ABI: `include/pam_desktop_engine.h`), the C port
of pam-desktop's `crates/pam-desktop-engine`. Without the flag nothing
changes: desktop code is in `src/desktop_*.c` or under `#if PAM_ENGINE_DESKTOP`.

## Proof on Linux

```sh
cd engine
make -j4 test driver
python3 tests/golden/golden.py verify build/golden-driver --jobs 4                      # native 1735/1735
make PROFILE=desktop -j4 test driver
python3 tests/golden/golden.py verify build-desktop/golden-driver --profile desktop --jobs 4  # 1798/1798
make PROFILE=desktop asan
make PROFILE=desktop BUILD=build-asan-desktop OPT="-O1 -g" \
  SANITIZE="-fsanitize=address,undefined -fno-omit-frame-pointer -fno-sanitize-recover=undefined" driver
python3 tests/golden/golden.py verify build-asan-desktop/golden-driver --profile desktop --jobs 4
```

`tests/golden/desktop/goldens.tsv` was recorded on Linux from the Rust engine
(`tools/desktop_reference.patch` builds that reference driver). macOS has
its own constants (`SCROLLBAR_GUTTER_THIN` 11, `BlinkMacSystemFont`), so on
macOS and Windows compare against a Rust driver built there with
`--reference` instead of the recorded hashes.

## macOS (Apple clang, the Mac VM)

```sh
cd pam-native/engine                     # branch norust/engine-desktop
make clean
make -j4 test driver && python3 tests/golden/golden.py verify build/golden-driver --jobs 4
make PROFILE=desktop -j4 test driver
make PROFILE=desktop asan
# Rust reference on the same Mac:
cp -R <pam-desktop>/crates/pam-desktop-engine <pam-desktop>/crates/pam-desktop-wire /tmp/ref/crates/
cp <pam-desktop>/Cargo.toml <pam-desktop>/Cargo.lock /tmp/ref/   # trim members to the two crates
(cd /tmp/ref/crates/pam-desktop-engine && patch -p1 < <engine>/tools/desktop_reference.patch)
(cd /tmp/ref && cargo rustc --release -p pam-desktop-engine --features ffi --crate-type staticlib)
cc -std=c11 -O2 -DPAM_ENGINE_DESKTOP=1 -Iinclude -I../native tests/golden/driver.c \
   /tmp/ref/target/release/libpam_desktop_engine.a -o /tmp/ref/driver-rust-desktop
python3 tests/golden/golden.py verify build-desktop/golden-driver --profile desktop \
   --reference /tmp/ref/driver-rust-desktop --jobs 4          # expect 1798/1798
```

Expected differences from Linux: none in the C code paths beyond
`__APPLE__` constants; `desktop_engine_test` checks the symlink escape under
`$TMPDIR` (`/private/var/...`, canonicalized by `realpath`).

## Windows (MSYS2 CLANG64; or a GitHub windows runner with it)

```sh
pacman -S --needed make python mingw-w64-clang-x86_64-clang mingw-w64-clang-x86_64-rust
cd pam-native/engine
make -j4 CC=clang AR=llvm-ar test driver
python3 tests/golden/golden.py verify build/golden-driver --jobs 4
make PROFILE=desktop -j4 CC=clang AR=llvm-ar test driver
# Rust reference as on macOS, target x86_64-pc-windows-gnullvm, linked with
#   -lws2_32 -luserenv -lntdll -lbcrypt instead of -ldl
python3 tests/golden/golden.py verify build-desktop/golden-driver --profile desktop \
   --reference <ref>/driver-rust-desktop.exe --jobs 4
```

Windows-only code to watch: `src/platform.h` (SRWLOCK, QueryPerformanceCounter),
`src/desktop_platform.c` (`GetFinalPathNameByHandleW`, `GetFileAttributesW`),
the `\`/drive-prefix checks of `src/font_metrics.c`, the Windows variant of the
asset-root test in `tests/desktop_engine_test.c`, `getline` from
`tests/portable_getline.h` and binary stdout in `tests/golden/driver.c`.
Cross-compiling with `zig cc -target x86_64-windows-gnu` / `aarch64-macos`
builds the library, tests and driver without warnings (not run).
MSVC proper (`clang-cl`) needs a Makefile variant: `/std:c11`, no `-lm -lpthread`,
`ssize_t` in the tests.

## Step 7: pam-desktop wraps the vendored C engine (plan, not done)

1. Vendor: copy `engine/` (src, include, Makefile, tests, tools) and
   `native/pam_native_engine.h` to `pam-desktop/engine/`, with `engine/UPSTREAM`
   (pam-native commit) and `scripts/sync-engine.sh` (rsync from a pam-native
   checkout, rewrite UPSTREAM, run the desktop goldens).
2. `crates/pam-desktop-engine/build.rs`: compile `engine/src/*.c` with the
   `cc` crate (`-std=c11 -ffp-contract=off -fno-fast-math -DPAM_ENGINE_DESKTOP=1`,
   `/fp:precise` on MSVC), link `m`/`pthread` on unix.
3. `src/lib.rs` keeps its public API and becomes a safe wrapper:
   - `Engine` owns a `*mut PamDesktopEngineHandle`; `new`, `set_viewport`,
     `set_text_scale`, `set_refresh_rate`, `set_text_measurer` (a trampoline
     over the boxed closure; `PamTextMeasureRequest/Result` keep their
     `#[repr(C)]` layout, already the C header's), `commit_into` and
     `relayout_with_metrics_into` (copy out of the leased `PamDesktopBuffer`,
     then `pam_desktop_buffer_free`), `invalidate_text_measurements`,
     `Drop` → `pam_desktop_engine_free`.
   - Free functions: `set_surface_size` → `pam_desktop_engine_set_surface_size`,
     `set_host_switch_size` → `pam_desktop_engine_set_switch_size`.
   - `font_family::{families, Family, first_asset}` over
     `pam_desktop_font_family_next/_is_generic/_first_asset` (used by the
     AppKit, Win32 and GTK text code).
   - Constants `SCROLLBAR_GUTTER_THIN`, `TAB_BAR_*`, `MEASURE_TEXT_CONTROL`
     stay Rust consts equal to the header's.
4. Delete the Rust engine sources (layout.rs, inline.rs, table.rs, grid_*,
   font_*, surface.rs, text_measure.rs, ...) and `ttf-parser`; keep the
   crate's tests that exercise the public API, move the layout unit tests to
   the goldens (already captured).
5. Green: `cargo test`, `scripts/visual.sh`, `scripts/e2e.sh`, and the
   goldens from `engine/` with the vendored copy.
