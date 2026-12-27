# Pam Native engine (portable C11): host build and tests.
#   make            static library build/libpam_native_engine.a
#   make test       unit, protocol and golden tests
#   make asan       the same tests under AddressSanitizer + UBSan (build-asan/)
#   make tools      build/pam-native-layout (layout queries for the PHP CLI)
#   make driver     the golden driver (tests/golden/driver.c) on this engine
#   make PROFILE=desktop ...   the PAM Desktop profile (-DPAM_ENGINE_DESKTOP=1)
#                   into build-desktop/: libpam_desktop_engine.a and its driver
PROFILE ?= native
ifeq ($(PROFILE),desktop)
BUILD ?= build-desktop
PROFILE_FLAGS = -DPAM_ENGINE_DESKTOP=1
LIBRARY_NAME = libpam_desktop_engine.a
else
BUILD ?= build
PROFILE_FLAGS =
LIBRARY_NAME = libpam_native_engine.a
endif
CC ?= cc
AR ?= ar
OPT ?= -O2
SANITIZE ?=
# -ffp-contract=off: no FMA contraction, every f32 operation rounds like Rust.
CFLAGS_BASE = -std=c11 -Wall -Wextra -Wpedantic -Wshadow -Wdouble-promotion -Wno-unused-parameter \
	-Werror=implicit-function-declaration -Werror=int-conversion \
	-ffp-contract=off -fno-fast-math -fPIC $(PROFILE_FLAGS) -Iinclude -I../native
CFLAGS_ALL = $(CFLAGS_BASE) $(OPT) $(SANITIZE) $(CFLAGS)
LDFLAGS_ALL = $(SANITIZE) $(LDFLAGS) -lm -lpthread

SOURCES = $(sort $(wildcard src/*.c))
OBJECTS = $(SOURCES:src/%.c=$(BUILD)/obj/%.o)
LIBRARY = $(BUILD)/$(LIBRARY_NAME)
# tests/desktop_*_test.c test the desktop profile only.
TEST_SOURCES = $(if $(filter desktop,$(PROFILE)),$(wildcard tests/*_test.c),\
	$(filter-out tests/desktop_%,$(wildcard tests/*_test.c)))
TESTS = $(patsubst tests/%.c,$(BUILD)/%,$(TEST_SOURCES))

all: $(LIBRARY)

$(BUILD)/obj/%.o: src/%.c $(wildcard include/*.h src/*.h ../native/*.h) | $(BUILD)/obj
	$(CC) $(CFLAGS_ALL) -c $< -o $@

$(LIBRARY): $(OBJECTS)
	rm -f $@
	$(AR) rcs $@ $^

$(BUILD)/%_test: tests/%_test.c $(LIBRARY)
	$(CC) $(CFLAGS_ALL) -Isrc $< $(LIBRARY) -o $@ $(LDFLAGS_ALL)

$(BUILD)/obj:
	mkdir -p $@

$(BUILD)/pam-native-layout: tools/pam_native_layout.c $(LIBRARY)
	$(CC) $(CFLAGS_ALL) -Isrc $< $(LIBRARY) -o $@ $(LDFLAGS_ALL)

tools: $(BUILD)/pam-native-layout

$(BUILD)/golden-driver: tests/golden/driver.c $(LIBRARY)
	$(CC) $(CFLAGS_ALL) $< $(LIBRARY) -o $@ $(LDFLAGS_ALL)

driver: $(BUILD)/golden-driver

test: $(TESTS)
	@set -e; for t in $(TESTS); do echo "== $$t"; ./$$t; done

asan:
	$(MAKE) BUILD=build-asan$(if $(filter desktop,$(PROFILE)),-desktop) OPT="-O1 -g" \
		SANITIZE="-fsanitize=address,undefined -fno-omit-frame-pointer -fno-sanitize-recover=undefined" test

clean:
	rm -rf build build-asan build-desktop build-asan-desktop build-oracle build-oracle-desktop

.PHONY: all test asan tools driver clean
