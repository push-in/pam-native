# Android package composition

Where the bytes of an empty Pam Native application go, compared with the same
screen written as a plain Android application. This is the size baseline of
the "native performance" work: the target is an empty APK of at most the
native one plus 8 MiB.

## Measured applications

All three show the `pam init --template native` screen: a title and a button
that counts taps, on a dark background. They share `minSdk 26`,
`targetSdk 36`, R8 with resource shrinking, and one ABI (`arm64-v8a`).

| Application | How it is built |
| --- | --- |
| Pam Native | `pam init app --template native`, then `pam mobile build . --benchmark --abi arm64-v8a` (release-optimized, debug-signed) |
| Views | `benchmarks/baseline/android/views`: Kotlin and framework Views, no AndroidX |
| Compose | `benchmarks/baseline/android/compose`: Kotlin, Jetpack Compose and Material 3 |

Build the native baselines with the host's Gradle wrapper:

```bash
android/gradlew --no-daemon -p benchmarks/baseline/android \
  :views:assembleRelease :compose:assembleRelease
```

Split any APK into components:

```bash
python3 benchmarks/package/composition.py apk dist/app-android-benchmark.apk \
  benchmarks/baseline/android/views/build/outputs/apk/release/views-release.apk \
  benchmarks/baseline/android/compose/build/outputs/apk/release/compose-release.apk
```

"In the APK" is what the file takes on the device. Native libraries are
stored uncompressed, because the loader maps them straight from the APK at
16 KiB alignment. "Download estimate" deflates every entry at level 9, which
approximates what Play sends over the network.

## Baseline (2026-12-14)

Pam Native 1.57.0, PHP Android runtime `8.5.13-r1`, pam 2.2.33, AGP 9.2.0, NDK
27.1.12297006.

| | Pam Native | Views | Compose |
| --- | ---: | ---: | ---: |
| APK on the device | 11,988,325 | 20,858 | 757,195 |
| Download estimate | 5,377,113 | 14,815 | 661,904 |
| Difference from Compose, on the device | +11.23 MB | | |
| Difference from Compose, download | +4.72 MB | | |

Against the 8 MiB target (8,388,608 bytes), the empty APK is **2.84 MB over**
next to Compose and 3.58 MB over next to Views. The download already fits.

The device also holds the unpacked PHP project. On first start the host
unpacks `assets/pam-bundle.pnb` and the plain files of `assets/pam/` to
`files/pam/releases/<version>`, which takes 3,205,552 more bytes. The opcache
file cache comes on top of that and needs a device to measure.

Pam Native APK by component:

| Component | Files | Uncompressed | In the APK | Download estimate |
| --- | ---: | ---: | ---: | ---: |
| native libraries (lib/) | 1 | 9,708,368 | 9,708,368 | 3,210,780 |
| DEX (Kotlin/Java code) | 1 | 2,650,616 | 1,391,382 | 1,388,794 |
| PHP code pack (assets/pam-bundle.pnb) | 1 | 685,291 | 685,291 | 625,008 |
| PHP project files outside the pack (assets/pam/) | 27 | 344,486 | 54,024 | 53,270 |
| other assets | 3 | 138,758 | 48,505 | 48,505 |
| resources | 31 | 51,978 | 44,517 | 30,581 |
| metadata (META-INF/, kotlin/) | 45 | 62,375 | 16,610 | 16,820 |
| other (manifest, profiles) | 2 | 11,182 | 3,343 | 3,355 |
| **total** | 111 | 13,653,054 | 11,952,040 | 5,377,113 |

### `libpam_native_android.so` (9,708,368 bytes)

One library holds the PHP runtime (`libphp.a`, linked whole), the C engine,
the JNI bridge and the NDK C++ runtime. Add
`-Wl,-Map=<file>` to the link options of
`.pam-native/android/app/src/main/cpp/CMakeLists.txt` and attribute the map:

```bash
python3 benchmarks/package/composition.py map pam_native_android.map \
  --php-source php-8.5.13 \
  --runtime-json "$PAM_HOME/runtime/android/8.5.13-r1/arm64-v8a/runtime.json"
```

| Component | Bytes | Share |
| --- | ---: | ---: |
| php ext/lexbor (URL, IDNA, encodings) | 1,875,044 | 20.7% |
| php Zend engine | 1,685,544 | 18.6% |
| linker-made (merged strings, relocations, dynamic symbols, PLT) | 1,117,596 | 12.3% |
| php ext/standard | 880,879 | 9.7% |
| php ext/opcache JIT | 818,566 | 9.0% |
| php ext/date (timelib, built-in tz database) | 630,096 | 6.9% |
| php ext/pcre (PCRE2) | 305,324 | 3.4% |
| Pam Native engine (C) | 242,158 | 2.7% |
| php ext/spl | 191,020 | 2.1% |
| NDK runtime (libc++, compiler-rt, crt) | 189,760 | 2.1% |
| php ext/hash | 181,168 | 2.0% |
| php ext/phar | 177,832 | 2.0% |
| Pam Native JNI bridge (C++) | 142,927 | 1.6% |
| php main, TSRM, embed SAPI | 139,343 | 1.5% |
| php ext/reflection | 139,232 | 1.5% |
| php ext/opcache | 130,461 | 1.4% |
| php ext/uri, session, json, random, filter, ctype, tokenizer | 231,397 | 2.5% |
| **sections, total** | 9,078,511 | |
| alignment padding before `.remap_stub` | 626,648 | |

PHP itself takes 7.39 MB of the library. Pam Native's own native code (engine
and bridge) takes 385 KB.

### DEX (2,141,550 bytes of classes)

`apkanalyzer dex packages --defined-only --proguard-mappings mapping.txt`
on the benchmark APK, grouped by library:

| Library | Bytes | Share |
| --- | ---: | ---: |
| Media3 ExoPlayer and HLS | 793,856 | 37.1% |
| Pam Native host (`dev.pam.*`) | 710,625 | 33.2% |
| OkHttp and Okio | 162,208 | 7.6% |
| AndroidX RecyclerView | 114,326 | 5.3% |
| other AndroidX | 108,050 | 5.0% |
| Kotlin standard library | 104,971 | 4.9% |
| AndroidX Fragment | 61,716 | 2.9% |
| Guava (Media3 dependency) | 49,980 | 2.3% |
| AndroidX ExifInterface and SwipeRefreshLayout | 34,495 | 1.6% |

R8 keeps Media3 because `PamMediaView` creates `PamExoPlayback` for a
`MediaPlayer` with `preloadSeconds`, and every application registers
`PamMediaView`.

### PHP code (`assets/pam-bundle.pnb` and `assets/pam/`)

The pack holds 2,861,066 bytes of PHP. Of that, 2,808,393 bytes are the 591
files of `pushinbr/pam-native`'s `packages/native/src`. The application's own
code is 1,680 bytes, and its `tests/` directory ships too. Outside the pack,
the APK carries development files the device never runs: `composer.lock`
(86,402), `vendor/composer/installed.json` (90,345), the JSON schemas and
editor data of `resources/` (67,631), and the CLI scripts of `vendor/bin` and
`packages/native/bin`, including the language server (63,869).

## Levers, measured

Each runtime row was built with `runtime-builder/android/build.sh --php 8.5
arm64-v8a` from push-in/pam `main` (`8272465c`). That build reproduces the
published `libphp.a` byte for byte in size (19,879,530) and the library above
exactly (9,708,368). The variant adds the configure options named in the row.
Every row links the same objects with the same flags as the Gradle build.

| Change | Library | Saved | Download saved |
| --- | ---: | ---: | ---: |
| none (published runtime) | 9,708,368 | | |
| PHP configured with `--disable-opcache-jit --disable-huge-code-pages` | 8,213,568 | 1,494,800 | 402,102 |
| and the library linked with `-Wl,--pack-dyn-relocs=android` | 7,605,760 | 2,102,608 | 452,700 |

- **The opcache JIT is dead code on Android.** The bridge sets
  `opcache.jit=disable` and `opcache.jit_buffer_size=0`
  (`pam_android_bridge.cpp`), but 64-bit runtimes still build the JIT
  (818,566 bytes). Only 32-bit ABIs pass `--disable-opcache-jit` today.
- **`--disable-huge-code-pages` removes 626,648 bytes of zeros.** Opcache puts
  `accel_remap_huge_pages()` in a `.remap_stub` section aligned to 2 MiB, so
  the linker pads the executable segment up to the next 2 MiB boundary. The
  remap only runs with `opcache.huge_code_pages=1`, which is off by default and
  which the bridge never sets.
- **Packed relocations** turn 30,288 `R_AARCH64_RELATIVE` entries (727,296
  bytes of `.rela.dyn`) into 108,239 bytes. The Android format is supported
  from API 23, below the host's `minSdk`. Without the 2 MiB stub the space is
  actually saved; with the stub, the padding grows by the same amount.

Together that brings the empty APK to about 9.89 MB, 0.74 MB over the
target next to Compose. The runtime change belongs to push-in/pam
(`runtime-builder/android/build.sh`) and the link option to the host
`CMakeLists.txt`. Both need a device run before they ship: the build links,
but nothing here executes it.

## Levers, estimated (not built)

| Lever | Estimated saving | Where |
| --- | ---: | --- |
| Keep Media3 out of applications without buffered video (plugin or build-time opt-in) | 844 KB of DEX, about 440 KB of download | host and CLI |
| Leave lexbor's legacy encodings out: `ext/uri` parses UTF-8 only, but lexbor's URL parser reaches `lxb_encoding_res_map`, which points at every Big5, EUC, Shift_JIS and single-byte table (`multi.o` 723,758, `single.o` 162,192, codecs about 56,000) | about 940 KB of library | upstream lexbor or PHP, or a runtime patch |
| Stop staging development files (`composer.lock`, `installed.json`, schemas, `vendor/bin`, the app's `tests/`) | up to 343 KB on the device, 53 KB of download | CLI `Bundle` |
| Read time zones from Android's tzdata instead of timelib's built-in database (`parse_tz.o`) | about 360 KB of library | runtime patch |
| Build PHP without unwind tables (`.eh_frame` of PHP objects) | about 400 KB of library | runtime; costs native crash backtraces |
| Ship only the `pushinbr/pam-native` classes an application loads | up to 2.8 MB unpacked, 0.6 MB in the APK | CLI; needs a reachability analysis that PHP's dynamic loading makes hard |

Fluidity, cold start and memory need a device or an emulator with KVM, which
this measurement did not use.
