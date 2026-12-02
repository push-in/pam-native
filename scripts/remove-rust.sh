#!/usr/bin/env bash
# Step 5 of docs/rustless-plan.md: stages the commit that removes the Rust
# crates. Run it only when every item of the checklist in
# docs/rustless-plan.md (§9, "Deletion checklist") is green.
#
#   scripts/remove-rust.sh            stage the removal and check the tree
#   scripts/remove-rust.sh --commit   the same, then commit it
#
# The commit deletes crates/, Cargo.toml, Cargo.lock and the Rust engine
# staticlibs committed under native/target (nothing links them since the C
# engine), applies
# docs/rust-removal.patch (ci.yml without Rust, the workflow contract, docs
# that named the crates) and deletes this script and the patch. It needs no
# Rust toolchain. Nothing under engine/ changes.
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cd "${root}"

fail() {
    printf 'remove-rust: %s\n' "$*" >&2
    exit 1
}

commit=false
case "${1:-}" in
    '') ;;
    --commit) commit=true ;;
    *) fail "usage: $0 [--commit]" ;;
esac

[[ -d crates && -f Cargo.toml && -f Cargo.lock ]] || fail "crates/, Cargo.toml or Cargo.lock is already gone"
[[ -z $(git status --porcelain --untracked-files=no) ]] || fail "commit or stash your changes first"
git apply --check docs/rust-removal.patch || fail "docs/rust-removal.patch does not apply; regenerate it"

git rm -r -q -- crates Cargo.toml Cargo.lock
if [[ -n $(git ls-files -- native/target) ]]; then
    git rm -r -q -- native/target
fi
git apply --index docs/rust-removal.patch
git rm -q -- docs/rust-removal.patch scripts/remove-rust.sh

# Checks that need neither Rust nor a device (the heavy gates are in the
# checklist). They read the staged tree, which is the working tree here.
python3 scripts/protocol-parity.py
python3 -m unittest -q scripts/test_protocol_parity.py scripts/test_sbom.py
php scripts/test-release-workflows.php
sdk_version=$(sed -n "s/.*SDK_VERSION = '\\([^']*\\)'.*/\\1/p" packages/native/src/Protocol.php)
scripts/composer-package.sh validate-tag "v${sdk_version}"
git diff --cached --check

# Nothing outside the port record may still need the crates. The PHP CLI and
# its parity cases cite mobile.rs line numbers as provenance; engine/ cites
# the Rust modules it ports and keeps its fixture generators.
leftovers=$(git grep -I -n -E 'crates/pam-native|Cargo\.lock|cargo (build|run|test)' -- \
    ':!docs/rustless-plan.md' ':!docs/*-20[0-9][0-9]-*' ':!CHANGELOG.md' ':!RELATORIO.md' \
    ':!engine' ':!packages/native/cli' ':!packages/native/tests/cli' ':!benchmarks/engine' \
    ':!.github/workflows/release.yml' ':!scripts/test-release-workflows.php' ':!scripts/test_sbom.py' || true)
[[ -z ${leftovers} ]] || fail "still referenced:"$'\n'"${leftovers}"

message='pam-native: remove the Rust crates

The engine is C (engine/) and the developer CLI PHP (packages/native/cli);
nothing builds, tests or ships crates/ any more. Delete crates/,
Cargo.toml, Cargo.lock and the Rust engine staticlibs under native/target
(unused since CMake compiles engine/src), drop the Rust toolchain and
cargo steps from ci.yml, forbid them in every workflow but the candidate
pam build of release.yml, and point the docs at the C sources.'

if ${commit}; then
    git commit -q -m "${message}"
    git log --oneline -1
else
    printf 'Staged. Review with `git diff --cached --stat`, then commit with:\n\n'
    printf '  git commit -m %q\n' "${message}"
fi
