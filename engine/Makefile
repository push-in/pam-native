# Pam Native engine (portable C11): host build and tests.
#   make            static library build/libpam_native_engine.a
#   make test       unit, protocol and golden tests
#   make asan       the same tests under AddressSanitizer + UBSan (build-asan/)
#   make tools      build/pam-native-layout (layout queries for the PHP CLI)
BUILD ?= build
CC ?= cc
AR ?= ar
OPT ?= -O2
SANITIZE ?=
# -ffp-contract=off: no FMA contraction, every f32 operation rounds like Rust.
CFLAGS_BASE = -std=c11 -Wall -Wextra -Wpedantic -Wshadow -Wdouble-promotion -Wno-unused-parameter \
	-ffp-contract=off -fno-fast-math -fPIC -Iinclude -I../native
CFLAGS_ALL = $(CFLAGS_BASE) $(OPT) $(SANITIZE) $(CFLAGS)
LDFLAGS_ALL = $(SANITIZE) $(LDFLAGS) -lm -lpthread

SOURCES = $(sort $(wildcard src/*.c))
OBJECTS = $(SOURCES:src/%.c=$(BUILD)/obj/%.o)
LIBRARY = $(BUILD)/libpam_native_engine.a
TESTS = $(patsubst tests/%.c,$(BUILD)/%,$(wildcard tests/*_test.c))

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

test: $(TESTS)
	@set -e; for t in $(TESTS); do echo "== $$t"; ./$$t; done

asan:
	$(MAKE) BUILD=build-asan OPT="-O1 -g" \
		SANITIZE="-fsanitize=address,undefined -fno-omit-frame-pointer -fno-sanitize-recover=undefined" test

clean:
	rm -rf build build-asan

.PHONY: all test asan tools clean
