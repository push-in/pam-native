#!/usr/bin/env bash
# Tests scripts/ci-certification-pins-pr.sh on throwaway git repositories, with a
# recording gh on PATH.
# Run: bash scripts/test-ci-certification-pins.sh
set -euo pipefail

source_root=$(cd "$(dirname "$0")/.." && pwd)
php_binary=$(command -v php)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
checks=0
failures=0

expect() { # label actual expected
    checks=$((checks + 1))
    if [[ $2 != "$3" ]]; then
        printf 'FAIL %s\n  expected: %s\n  actual:   %s\n' "$1" "$3" "$2" >&2
        failures=$((failures + 1))
    fi
}
expect_contains() { # label haystack needle
    checks=$((checks + 1))
    if [[ $2 != *"$3"* ]]; then
        printf 'FAIL %s\n  missing: %s\n  in: %s\n' "$1" "$3" "$2" >&2
        failures=$((failures + 1))
    fi
}

export GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.invalid GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.invalid
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1

# A repository with the scripts and the committed certification list of this checkout.
new_repository() { # dir
    mkdir -p "$1/scripts/lib" "$1/certification/ecosystem" "$1/certification/app-store"
    cp "$source_root"/scripts/{ecosystem-plugins.php,ci-certification-pins-pr.sh} "$1/scripts/"
    cp "$source_root/scripts/lib/ecosystem-plugins.php" "$1/scripts/lib/"
    cp "$source_root/certification/plugins.json" "$1/certification/"
    cp "$source_root"/certification/ecosystem/composer.{json,lock} "$1/certification/ecosystem/"
    echo '{}' >"$1/certification/app-store/composer.json"
    git -C "$1" init --quiet --initial-branch=main
    git -C "$1" add -A
    git -C "$1" commit --quiet -m base
}

# A plugin release, as php scripts/ecosystem-plugins.php and composer update write it.
release() { # dir version
    # shellcheck disable=SC2016 # PHP code
    "$php_binary" -r '
        $path = $argv[1] . "/certification/plugins.json";
        $list = json_decode(file_get_contents($path), true);
        foreach ($list["plugins"] as &$plugin) {
            if ($plugin["package"] === "pushinbr/pam-native-camera") {
                $plugin["version"] = $argv[2];
                $plugin["tag"] = "v" . $argv[2];
                $plugin["commit"] = str_repeat("c", 40);
            }
        }
        file_put_contents($path, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    ' "$1" "$2"
    printf '\n' >>"$1/certification/ecosystem/composer.lock"
}

bin="$tmp/bin"
mkdir -p "$bin"
cat >"$bin/gh" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$GH_LOG"
case "$1 $2" in
    'pr list') printf '%s\n' "${FAKE_OPEN_PR:-}" ;;
    'pr create') exit "${FAKE_CREATE_STATUS:-0}" ;;
esac
EOF
chmod +x "$bin/gh"

# --- ci-certification-pins-pr.sh --------------------------------------------
origin="$tmp/origin.git"
new_repository "$tmp/seed"
git clone --quiet --bare "$tmp/seed" "$origin"
work="$tmp/pins"
git clone --quiet "$origin" "$work"
export GH_LOG="$tmp/gh.log" GITHUB_REPOSITORY=push-in/pam-native PINS_RUN_URL=https://github.com/push-in/pam-native/actions/runs/1
pins() { (cd "$work" && PATH="$bin:$PATH" bash scripts/ci-certification-pins-pr.sh 2>&1); }
branch_head() { git -C "$origin" rev-parse --quiet --verify refs/heads/automation/certification-pins || true; }
gh_calls() { [[ -f $GH_LOG ]] && cat "$GH_LOG"; rm -f "$GH_LOG"; }
# git push, as the origin sees it: the origin fetches the pushed ref from the clone. Nothing
# leaves this machine, and the script under test runs its own git push command unchanged.
git() {
    if [[ ${1-} == push ]]; then
        command git -C "$PUSH_ORIGIN" fetch --quiet "$PWD" "+${!#}"
        return
    fi
    command git "$@"
}
export -f git
export PUSH_ORIGIN="$origin"

out=$(pins)
expect_contains 'pins: nothing newer' "$out" 'main already pins'
expect 'pins: nothing newer calls nobody' "$(gh_calls)" ''
expect 'pins: nothing newer pushes nothing' "$(branch_head)" ''

release "$work" 9.0.0
out=$(pins)
first=$(branch_head)
expect_contains 'pins: lists the release' "$out" '- pushinbr/pam-native-camera '
expect_contains 'pins: lists the new version' "$out" ' → 9.0.0'
calls=$(gh_calls)
expect_contains 'pins: opens the pull request' "$calls" 'pr create --repo push-in/pam-native --base main --head automation/certification-pins --title chore(certification): pin the latest plugin releases'
expect_contains 'pins: certifies the branch on Android' "$calls" 'workflow run ecosystem-android.yml --repo push-in/pam-native --ref automation/certification-pins'
expect_contains 'pins: certifies the branch on iOS' "$calls" 'workflow run ecosystem-ios.yml --repo push-in/pam-native --ref automation/certification-pins'
expect 'pins: one commit on main' "$(git -C "$origin" rev-list --count main..automation/certification-pins)" 1
message=$(git -C "$origin" log -1 --format=%B automation/certification-pins)
expect_contains 'pins: commit subject' "$message" 'chore(certification): pin the latest plugin releases'
expect_contains 'pins: commit lists the release' "$message" ' → 9.0.0'
expect 'pins: commits only the pins' "$(git -C "$origin" diff --name-only main automation/certification-pins | tr '\n' ' ')" 'certification/ecosystem/composer.lock certification/plugins.json '
expect 'pins: commit author' "$(git -C "$origin" log -1 --format=%an automation/certification-pins)" 'github-actions[bot]'

# The next daily run, same releases, the pull request still open: nothing to do.
git -C "$work" reset --quiet --hard origin/main
release "$work" 9.0.0
out=$(FAKE_OPEN_PR=12 pins)
expect_contains 'pins: same pins already proposed' "$out" 'Pull request #12 already proposes these pins'
expect 'pins: same pins keep the branch' "$(branch_head)" "$first"
calls=$(gh_calls)
expect 'pins: same pins start no run' "$(grep -c 'workflow run' <<<"$calls" || true)" 0

# Another release while the pull request is open: the branch and the body move on.
git -C "$work" reset --quiet --hard origin/main
release "$work" 9.1.0
out=$(FAKE_OPEN_PR=12 pins)
expect_contains 'pins: updated pull request' "$out" 'Updated pull request #12'
expect 'pins: newer pins move the branch' "$([[ $(branch_head) != "$first" ]] && echo moved)" moved
calls=$(gh_calls)
expect_contains 'pins: edits the body' "$calls" 'pr edit 12 --repo push-in/pam-native --body-file'
expect 'pins: no second pull request' "$(grep -c 'pr create' <<<"$calls" || true)" 0
expect 'pins: certifies the new branch head' "$(grep -c 'workflow run' <<<"$calls" || true)" 2

# The organization does not let workflows open pull requests: warn with the compare link.
git -C "$work" reset --quiet --hard origin/main
release "$work" 9.2.0
set +e
out=$(FAKE_CREATE_STATUS=1 pins); status=$?
set -e
expect 'pins: a refused pull request does not fail the run' "$status" 0
expect_contains 'pins: compare link' "$out" '::warning title=Certification pins::Pushed automation/certification-pins, but could not open its pull request. Open it from https://github.com/push-in/pam-native/compare/main...automation/certification-pins?expand=1'
expect 'pins: still certifies the branch' "$(gh_calls | grep -c 'workflow run' || true)" 2

if ((failures > 0)); then
    exit 1
fi
echo "ci certification pins: ${checks} checks"
