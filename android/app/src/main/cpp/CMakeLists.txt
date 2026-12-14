cmake_minimum_required(VERSION 3.22.1)
project(pam_native_android LANGUAGES C CXX)

set(CMAKE_C_STANDARD 11)
set(CMAKE_CXX_STANDARD 20)
set(CMAKE_POSITION_INDEPENDENT_CODE ON)

# PAM_WEB_ABIS lists the ABIs that only carry the web build of an Android TV
# app (PamWebActivity); every other ABI links the PHP runtime and the engine.
if(DEFINED PAM_WEB_ABIS AND ANDROID_ABI IN_LIST PAM_WEB_ABIS)
    add_library(pam_native_android SHARED pam_web_fallback.c)
    return()
endif()

if(NOT ANDROID_ABI MATCHES "^(arm64-v8a|armeabi-v7a|x86|x86_64)$")
    message(FATAL_ERROR "Pam Native supports arm64-v8a, armeabi-v7a, x86 and x86_64")
endif()
# 32-bit Android: the PHP runtime keeps 64-bit integers (PHP_INT_SIZE 8).

if(NOT DEFINED PAM_NATIVE_ROOT)
    get_filename_component(PAM_NATIVE_ROOT "${CMAKE_CURRENT_LIST_DIR}/../../../../.." ABSOLUTE)
endif()
get_filename_component(PAM_NATIVE_ROOT "${PAM_NATIVE_ROOT}" ABSOLUTE)
# The engine is portable C11 compiled with the app (engine/, see
# docs/rustless-plan.md); it exports the ABI in native/pam_native_engine.h.
file(GLOB PAM_ENGINE_SOURCES CONFIGURE_DEPENDS "${PAM_NATIVE_ROOT}/engine/src/*.c")
if(NOT DEFINED PAM_PHP_RUNTIME_ROOT)
    set(PAM_PHP_RUNTIME_ROOT "${PAM_NATIVE_ROOT}/runtime/android")
endif()
get_filename_component(PAM_PHP_RUNTIME_ROOT "${PAM_PHP_RUNTIME_ROOT}" ABSOLUTE)
set(PAM_PHP_ROOT "${PAM_PHP_RUNTIME_ROOT}/${ANDROID_ABI}")
set(PAM_PHP_LIBRARY "${PAM_PHP_ROOT}/lib/libphp.a")

if(NOT PAM_ENGINE_SOURCES)
    message(FATAL_ERROR
        "Pam Native engine sources are missing under ${PAM_NATIVE_ROOT}/engine/src.")
endif()

if(NOT EXISTS "${PAM_PHP_LIBRARY}")
    message(FATAL_ERROR
        "Verified PHP Android runtime is missing for ${ANDROID_ABI}. "
        "Run `pam mobile runtime install android` first.")
endif()

add_library(pam_native_engine STATIC ${PAM_ENGINE_SOURCES})
target_include_directories(pam_native_engine PRIVATE
    "${PAM_NATIVE_ROOT}/engine/include"
    "${PAM_NATIVE_ROOT}/native"
)
# Always optimized (debug apps get the release engine speed too). No FMA
# contraction or fast math: layout floats must round exactly like the
# reference on every ABI.
target_compile_options(pam_native_engine PRIVATE
    -std=c11
    -ffp-contract=off
    -fno-fast-math
    -O3
    -ffunction-sections
    -fdata-sections
)

add_library(pam_php STATIC IMPORTED)
set_target_properties(pam_php PROPERTIES
    IMPORTED_LOCATION "${PAM_PHP_LIBRARY}")

file(GLOB PAM_PHP_DEPENDENCIES "${PAM_PHP_ROOT}/lib/*.a")
list(REMOVE_ITEM PAM_PHP_DEPENDENCIES "${PAM_PHP_LIBRARY}")

add_library(pam_native_android SHARED
    pam_android_bridge.cpp
    pam_tree_encoder.cpp
)

# Android 7.x (minSdk 24/25): libphp.a needs mblen() and nl_langinfo(), which
# bionic exports only from API 26. Builds for API 26+ keep libc's.
if(ANDROID_PLATFORM_LEVEL LESS 26)
    target_sources(pam_native_android PRIVATE pam_bionic_compat.c)
endif()

target_compile_definitions(pam_native_android PRIVATE
    HAVE_CONFIG_H
    __ANDROID__
    ANDROID
    _GNU_SOURCE
    _FILE_OFFSET_BITS=64
    # Instrumented-test hook (PamEngineLayoutProbe); never in release builds.
    $<$<CONFIG:Debug>:PAM_ENGINE_LAYOUT_PROBE>
)

target_include_directories(pam_native_android PRIVATE
    "${PAM_NATIVE_ROOT}/native"
    "${PAM_PHP_ROOT}/include"
    "${PAM_PHP_ROOT}/include/php"
    "${PAM_PHP_ROOT}/include/php/main"
    "${PAM_PHP_ROOT}/include/php/Zend"
    "${PAM_PHP_ROOT}/include/php/TSRM"
    "${PAM_PHP_ROOT}/include/php/sapi/embed"
)

# 16 KB page size (Google Play requires it for app updates): LOAD segments
# aligned to 16 KB and, with common-page-size, a RELRO that ends on a 16 KB
# boundary, as developer.android.com/guide/practices/page-sizes asks of NDK
# r27 and older. `pam mobile build --release` and `pam mobile package` check
# every library of the APK and App Bundle (PageAlignment in the CLI).
#
# The ~30 000 relative relocations (mostly the PHP runtime's tables) are stored
# packed (APS2, read by Android's loader from API 23; the host floor is 24)
# instead of 24 bytes each: 0.6 MB less arm64 library with a runtime built
# without huge code pages (PAM 2.2.39+); the 2 MiB code alignment of older
# runtimes turns the saving into padding.
# RELR would be smaller still but needs API 28.
target_link_options(pam_native_android PRIVATE
    "-Wl,-z,max-page-size=16384"
    "-Wl,-z,common-page-size=16384"
    "-Wl,--pack-dyn-relocs=android"
    "-Wl,--exclude-libs,ALL"
    "$<$<NOT:$<CONFIG:Debug>>:-Wl,--gc-sections>"
    "$<$<NOT:$<CONFIG:Debug>>:-Wl,--icf=safe>"
)

target_compile_options(pam_native_android PRIVATE
    "$<$<NOT:$<CONFIG:Debug>>:-O3>"
    "$<$<NOT:$<CONFIG:Debug>>:-ffunction-sections>"
    "$<$<NOT:$<CONFIG:Debug>>:-fdata-sections>"
)

target_link_libraries(pam_native_android
    "-Wl,--whole-archive"
    pam_php
    "-Wl,--no-whole-archive"
    pam_native_engine
    "-Wl,--start-group"
    ${PAM_PHP_DEPENDENCIES}
    "-Wl,--end-group"
    android
    log
    dl
    z
)
