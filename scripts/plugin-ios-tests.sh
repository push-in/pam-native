#!/usr/bin/env bash
# Runs the Swift tests (`ios/Tests`) of pam-native-* plugins in the plugin
# harness of this checkout's SDK, one plugin after another on one iOS
# Simulator, so every plugin fits in one macOS job (board #825).
#
#   scripts/plugin-ios-tests.sh                # every official plugin
#   scripts/plugin-ios-tests.sh media          # push-in/pam-native-media, default branch
#   scripts/plugin-ios-tests.sh media pam-team/825-media-test-imports
#
# The official plugins are the ones certification/ecosystem installs, plus
# EXTRA_PLUGINS (published, not in that app yet). A plugin without `.swift`
# files under ios/Tests is skipped. The job fails when a plugin's harness,
# build or tests fail; the summary lists each plugin's test files and the
# XCTest suites that ran.
set -euo pipefail

EXTRA_PLUGINS=(media-editor)

root=$(cd "$(dirname "$0")/.." && pwd)
work="${RUNNER_TEMP:-${TMPDIR:-/tmp}}/plugin-ios-tests"
summary="${GITHUB_STEP_SUMMARY:-/dev/stdout}"
only="${1:-}"
ref="${2:-}"

# Both come from workflow_dispatch inputs: names and refs only, never options.
if [[ -n "$only" && ! "$only" =~ ^[a-z0-9]+(-[a-z0-9]+)*$ ]]; then
  echo "invalid plugin name: $only" >&2
  exit 2
fi
if [[ -n "$ref" && ( ! "$ref" =~ ^[A-Za-z0-9][A-Za-z0-9._/-]*$ || "$ref" == *..* ) ]]; then
  echo "invalid ref: $ref" >&2
  exit 2
fi
# Only a branch or a tag of the push-in repository: never a commit id or
# refs/pull/<n>/head, which GitHub also serves for pull requests from forks.
# This job runs with the cache scope and runtime token of the SDK branch it
# was dispatched on; an external pull request runs here only after its head
# was reviewed and pushed to a push-in branch.
if [[ "$ref" == refs/* && "$ref" != refs/heads/* && "$ref" != refs/tags/* ]] \
    || [[ "$ref" =~ ^[0-9a-fA-F]{7,64}$ ]]; then
  echo "invalid ref: $ref (a branch or a tag of the plugin repository)" >&2
  exit 2
fi
if [[ -n "$ref" && -z "$only" ]]; then
  echo "a ref needs a plugin" >&2
  exit 2
fi

if [[ -n "$only" ]]; then
  plugins=("$only")
else
  # shellcheck disable=SC2016 # PHP code, expanded by PHP
  mapfile -t plugins < <(
    php -r '
      $composer = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
      foreach (array_keys($composer["require"] ?? []) as $package) {
          if (str_starts_with($package, "pushinbr/pam-native-")) {
              echo substr($package, strlen("pushinbr/pam-native-")), "\n";
          }
      }
    ' "$root/certification/ecosystem/composer.json"
  )
  plugins+=("${EXTRA_PLUGINS[@]}")
  mapfile -t plugins < <(printf '%s\n' "${plugins[@]}" | sort -u)
fi

udid=$(xcrun simctl list devices available | awk -F '[()]' '/iPhone/ { print $2; exit }')
if [[ -z "$udid" ]]; then
  echo "no iPhone simulator is installed" >&2
  exit 1
fi

rm -rf "$work"
mkdir -p "$work/results"
failed=()
tested=0
{
  echo "## Plugin Swift tests"
  echo
  echo "SDK: \`$(git -C "$root" rev-parse HEAD)\`, simulator \`$udid\`"
  echo
} >> "$summary"

for plugin in "${plugins[@]}"; do
  source="$work/src/$plugin"
  log="$work/results/$plugin.log"
  mkdir -p "$source"
  git -C "$source" init -q
  url="https://github.com/push-in/pam-native-$plugin"
  fetch=HEAD
  if [[ -n "$ref" ]]; then
    # Fully qualified, so `pull/<n>/head` cannot resolve to refs/pull/<n>/head.
    fetch=$(git ls-remote "$url" "refs/heads/${ref#refs/heads/}" "refs/tags/${ref#refs/tags/}" | awk 'NR == 1 { print $2 }')
    fetch=${fetch:-refs/heads/${ref#refs/heads/}}
  fi
  if ! git -C "$source" fetch -q --depth 1 "$url" "$fetch" \
      || ! git -C "$source" -c advice.detachedHead=false checkout -q FETCH_HEAD; then
    echo "- **pam-native-$plugin**: cannot fetch \`${ref:-HEAD}\`" >> "$summary"
    failed+=("$plugin")
    continue
  fi
  commit=$(git -C "$source" rev-parse --short HEAD)
  mapfile -t files < <(cd "$source" && find ios/Tests -name '*.swift' -type f 2>/dev/null | sort)
  if [[ ${#files[@]} -eq 0 ]]; then
    echo "pam-native-$plugin@$commit: no Swift tests"
    rm -rf "$source"
    continue
  fi
  tested=$((tested + 1))
  echo "::group::pam-native-$plugin@$commit (${#files[@]} test files)"
  status=0
  (
    PAM_NATIVE_HOME="$root" php "$root/packages/native/bin/pam-native" plugin:harness "$source" &&
      cd "$source/.pam-native/harness/PamNativeHarness" &&
      xcodebuild \
        -scheme PamNativeHarness \
        -destination "platform=iOS Simulator,id=$udid" \
        -derivedDataPath "$work/DerivedData/$plugin" \
        -clonedSourcePackagesDirPath "$work/SourcePackages" \
        -resultBundlePath "$work/results/$plugin.xcresult" \
        CODE_SIGNING_ALLOWED=NO \
        test
  ) > "$log" 2>&1 || status=$?
  grep -E "^Test Suite '|^Test Case '.*' failed|error: |Executed [0-9]+ tests?" "$log" || true
  echo "::endgroup::"
  if [[ $status -eq 0 ]]; then
    outcome="passed"
  else
    outcome="**failed** (exit $status)"
    failed+=("$plugin")
    tail -n 80 "$log"
  fi
  executed=$(grep -E "Executed [0-9]+ tests?" "$log" | tail -n 1 | sed -E 's/^[[:space:]]+//' || true)
  {
    echo "- **pam-native-$plugin** \`$commit\`: $outcome${executed:+, $executed}"
    # shellcheck disable=SC2016 # Markdown backticks
    printf '  - file: `%s`\n' "${files[@]}"
    grep -oE "^Test Suite '[A-Za-z0-9_]+' (passed|failed)" "$log" \
      | grep -vE "'(All tests|Selected tests|[A-Za-z0-9_]+\.xctest)'" \
      | sort -u | sed -E "s/^Test Suite '([^']+)' (.*)$/  - suite: \`\1\` \2/" || true
  } >> "$summary"
  # Each plugin builds PamNative again: keep the disk of the runner.
  rm -rf "$work/DerivedData/$plugin" "$source/.pam-native"
done

{
  echo
  echo "$tested plugin(s) with Swift tests; failed: ${failed[*]:-none}"
} >> "$summary"
[[ ${#failed[@]} -eq 0 ]]
