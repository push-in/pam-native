<?php

declare(strict_types=1);

/*
 * CLI parity harness for the Rust-to-PHP port of the developer CLI.
 *
 *   php tests/cli/parity.php --reference=<pam-native-cli binary> [--work=<dir>] [--stage=4.1] [--filter=text] [--self-test] [--keep]
 *
 * Every case builds a scratch project from the examples (or a broken copy),
 * runs `php bin/pam-native <command>` once with PAM_NATIVE_CLI pointing at the
 * Rust binary and once through the PHP CLI, in the same absolute directory,
 * and compares exit code, stdout, stderr, the calls recorded by the tool stubs
 * and the whole output tree (paths, types, modes, bytes, link targets).
 * External tools (adb, java, rustup, xcrun, xcodebuild, gradle, security, ...)
 * are recording stubs: PATH holds only the case's stub directory.
 * `--self-test` runs the reference against itself (the harness must report
 * no difference).
 *
 * Since the switch (stage 4.9) the PHP CLI builds no Rust engine: CMake
 * compiles engine/ with the app, so there is no cargo/rustup step, no
 * prebuilt Android engine download and no Rust lines in the doctors. The
 * cases listed by parity_switch_divergences() differ from the Rust reference
 * by design and are skipped (counted in the summary) unless
 * `--switch-divergences` is given; their parity before the switch is
 * recorded in docs/rustless-plan.md.
 *
 * Frozen: the Rust CLI is gone from CI and, after docs/rust-removal.patch,
 * from the repository. CI runs only tests/cli/unit.php and the engine
 * goldens. The harness stays runnable on demand:
 *
 *   --reference=release   downloads the pinned last Rust release binary
 *                         (PARITY_RELEASE_REFERENCE, sha256 pinned below) into
 *                         $XDG_CACHE_HOME/pam-native/parity-reference once,
 *                         through `curl`. It predates three Rust changes of
 *                         the port (C engine fingerprints, engine/ and cli/
 *                         kept out of bundles), so the cases those reach
 *                         differ from it; see docs/rustless-plan.md §9.
 *   --reference=<binary>  a Rust CLI built from the last commit that has
 *                         crates/ (`cargo build --release -p pam-native-cli`),
 *                         the reference every recorded result used.
 */

const PARITY_RELEASE_REFERENCE = [
    'version' => '1.54.16',
    'url' => 'https://github.com/push-in/pam-native/releases/download/v%1$s/pam-native-cli-%1$s-%2$s',
    'sha256' => [
        'linux-x86_64' => '6d96de63ad7db128d0520d164977e0f249ad3d386c46aacb81962887b2642d74',
        'macos-aarch64' => '5cbd9ee658d4d90ff9f301931dfb593f8c86938e70c3eb2094ac71dc71ac09b3',
        'macos-x86_64' => '92079b87daef73ff0b635d57e5d4fd6c0fc8a030b223c41a0fcf0b858c196bbf',
    ],
];

$options = getopt('', ['reference:', 'work::', 'stage::', 'filter::', 'self-test', 'keep', 'verbose', 'show', 'switch-divergences']);
$reference = $options['reference'] ?? getenv('PAM_NATIVE_CLI_REFERENCE');
$releaseReference = $reference === 'release';
if ($releaseReference) {
    $reference = parity_release_reference();
}
if (!is_string($reference) || !is_file($reference)) {
    fwrite(STDERR, "usage: php tests/cli/parity.php --reference=<pam-native-cli binary>|release [--work=dir] [--stage=4.1] [--filter=text] [--self-test]\n");
    exit(2);
}
$reference = (string) realpath($reference);
$package = dirname(__DIR__, 2);
$repository = dirname($package, 2);
$work = rtrim((string) ($options['work'] ?? sys_get_temp_dir() . '/pam-native-cli-parity'), '/');
$stage = $options['stage'] ?? null;
$filter = $options['filter'] ?? null;
$selfTest = isset($options['self-test']);
$verbose = isset($options['verbose']);

require __DIR__ . '/parity_cases.php';
require __DIR__ . '/parity_dev.php';

/** @var list<array{name: string, stage: string, setup: Closure, commands: list<array>}> $cases */
$cases = pam_native_parity_cases($repository);
$passed = 0;
$failed = [];
$counts = [];
$divergences = parity_switch_divergences() + ($releaseReference ? parity_release_reference_divergences() : []);
$skipped = [];
foreach ($cases as $case) {
    if (($stage !== null && $case['stage'] !== $stage) || ($filter !== null && !str_contains($case['name'], $filter))) {
        continue;
    }
    if (!$selfTest && !isset($options['switch-divergences']) && isset($divergences[$case['name']])) {
        $skipped[$divergences[$case['name']]] = ($skipped[$divergences[$case['name']]] ?? 0) + 1;
        continue;
    }
    $results = [];
    foreach ([$reference, $selfTest ? $reference : null] as $index => $cli) {
        $results[$index] = run_case($case, $cli, $work, $package, $repository);
    }
    $counts[$case['stage']] ??= [0, 0];
    $counts[$case['stage']][1]++;
    if (isset($options['show'])) {
        foreach ($results[0]['outputs'] as $output) {
            echo "--- {$case['name']}: {$output['args']} => {$output['status']}\n{$output['stdout']}{$output['stderr']}";
        }
    }
    $difference = compare_results($results[0], $results[1]);
    if ($difference === null) {
        $passed++;
        $counts[$case['stage']][0]++;
        if ($verbose) {
            echo "ok   {$case['name']}\n";
        }
    } else {
        $failed[] = $case['name'];
        echo "FAIL {$case['name']}\n{$difference}\n";
    }
}
if (!isset($options['keep'])) {
    remove_tree($work);
    remove_tree($work . '.cache');
}
foreach ($counts as $name => [$ok, $total]) {
    echo "stage {$name}: {$ok}/{$total}\n";
}
foreach ($skipped as $reason => $count) {
    echo 'skipped ' . $count . ' (' . (str_starts_with($reason, 'the pinned') ? '' : 'diverge by design since 4.9: ') . "{$reason})\n";
}
echo ($selfTest ? 'self-test ' : '') . "parity: {$passed}/" . ($passed + count($failed)) . " cases identical\n";
exit($failed === [] ? 0 : 1);

/**
 * Cases where the pinned release differs from the last Rust CLI of the port
 * (and so from the PHP CLI): it predates 4481e845 and aa535bf2, which keep
 * the SDK's engine/ and cli/ out of app bundles, and 1d91b322, which
 * fingerprints the iOS engine from the C sources. Skipped only with
 * --reference=release (and run with --switch-divergences).
 *
 * @return array<string, string> case name => reason
 */
function parity_release_reference_divergences(): array
{
    $bundles = 'the pinned 1.54.16 release bundles the SDK engine/ and cli/ (fixed after it, in both CLIs)';
    $engine = 'the pinned 1.54.16 release fingerprints the Rust engine sources, not the C ones';
    $cases = [];
    foreach ([
        'prepare-showcase', 'prepare-showcase-subdirectory', 'prepare-community-plugin-host', 'prepare-tv',
        'prepare-tv-web', 'prepare-tv-web-fails', 'prepare-tv-web-configured', 'prepare-tv-audits',
        'prepare-features', 'prepare-legacy-min-sdk', 'prepare-entry', 'prepare-entry-quote', 'prepare-runtime-84',
        'prepare-no-sdk-vendor', 'bundle-pamignore', 'bundle-symlink-hidden', 'bundle-file-at-limit',
        'bundle-prebuild', 'bundle-prebuild-lenient', 'bundle-prebuild-fails', 'bundle-prebuild-no-php',
        'bundle-prebuild-skipped', 'workspace-stale', 'template-modes', 'template-no-queries-element',
        'no-android-sdk', 'tv-banner', 'firebase', 'plugin-broken-10', 'plugin-broken-11', 'plugin-broken-12',
        'plugin-broken-13',
        // The second prepare stops at the symlink; on a file system that lists
        // `linked` before `src` (APFS) the first prepare's bundle is left over.
        'workspace-symlink',
    ] as $name) {
        $cases[$name] = $bundles;
    }
    foreach (['ios-prepare-engine-cache', 'ios-prepare-download', 'ios-prepare-download-pinned', 'ios-prepare-engine-mirror'] as $name) {
        $cases[$name] = $engine;
    }

    return $cases;
}

/**
 * The pinned Rust release CLI for this machine, downloaded and checked
 * against its pinned SHA-256 on first use (never in CI).
 */
function parity_release_reference(): string
{
    $machine = php_uname('m');
    $platform = match ([PHP_OS_FAMILY, $machine]) {
        ['Linux', 'x86_64'] => 'linux-x86_64',
        ['Darwin', 'arm64'], ['Darwin', 'aarch64'] => 'macos-aarch64',
        ['Darwin', 'x86_64'] => 'macos-x86_64',
        default => null,
    };
    if ($platform === null) {
        fwrite(STDERR, 'parity: no pinned reference CLI for ' . PHP_OS_FAMILY . " {$machine}\n");
        exit(2);
    }
    $version = PARITY_RELEASE_REFERENCE['version'];
    $expected = PARITY_RELEASE_REFERENCE['sha256'][$platform];
    $cacheRoot = getenv('XDG_CACHE_HOME') ?: ((getenv('HOME') ?: sys_get_temp_dir()) . '/.cache');
    $directory = $cacheRoot . '/pam-native/parity-reference';
    $binary = "{$directory}/pam-native-cli-{$version}-{$platform}";
    if (is_file($binary) && hash_file('sha256', $binary) === $expected) {
        return $binary;
    }
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        fwrite(STDERR, "parity: cannot create {$directory}\n");
        exit(2);
    }
    $url = sprintf(PARITY_RELEASE_REFERENCE['url'], $version, $platform);
    $partial = $binary . '.part';
    fwrite(STDERR, "parity: downloading {$url}\n");
    $command = 'curl --proto =https --tlsv1.2 -fsSL --retry 3 --max-time 300 --max-filesize 67108864 -o '
        . escapeshellarg($partial) . ' ' . escapeshellarg($url);
    exec($command, $output, $status);
    if ($status !== 0 || !is_file($partial) || hash_file('sha256', $partial) !== $expected) {
        @unlink($partial);
        fwrite(STDERR, "parity: {$url} failed to download or does not match sha256 {$expected}\n");
        exit(2);
    }
    chmod($partial, 0755);
    rename($partial, $binary);

    return $binary;
}

/**
 * Builds the case in a fresh `$work` and runs its commands with one CLI
 * (`$cli` = Rust binary, null = PHP).
 */
function run_case(array $case, ?string $cli, string $work, string $package, string $repository): array
{
    remove_tree($work);
    mkdir($work, 0755, true);
    $environment = base_environment($work, $repository);
    // Commands the PHP CLI does not handle fall back to the cached binary;
    // seeding the cache keeps the wrapper from downloading a release.
    $version = (static function () use ($package): string {
        require_once $package . '/src/Protocol.php';
        return \Pam\Native\Protocol::SDK_VERSION;
    })();
    $cache = $work . '/pam/native/' . $version;
    mkdir($cache, 0755, true);
    symlink($reference = (string) ($GLOBALS['reference'] ?? ''), $cache . '/pam-native-cli-' . $version . '-linux-x86_64');
    file_put_contents($cache . '/pam-native-cli-' . $version . '-linux-x86_64.sha256', hash_file('sha256', $reference) . "\n");
    $case['setup']($work, $environment);
    $outputs = [];
    foreach ($case['commands'] as $command) {
        if (isset($command['step'])) {
            // A change between two commands (same for both CLIs).
            $command['step']($work);
            continue;
        }
        $env = array_merge($environment, $command['env'] ?? []);
        unset($env['PAM_NATIVE_CLI']);
        if ($cli !== null) {
            $env['PAM_NATIVE_CLI'] = $cli;
        }
        $env = array_filter($env, static fn ($value): bool => $value !== null);
        assert_stubbed_tools($env, $work);
        $arguments = array_map(static fn (string $argument): string => str_replace('{work}', $work, $argument), $command['args']);
        if (isset($command['session'])) {
            // A development session: the CLI in the background, driven by
            // the scripted device client (parity_dev.php).
            $session = parity_run_session($command, $env, $arguments, $work, $package, $work . '/' . ($command['cwd'] ?? 'app'));
            $outputs[] = [
                'args' => implode(' ', $command['args']),
                'status' => $session['status'],
                'stdout' => parity_normalize_dev(normalize_transient((string) file_get_contents($work . '/.stdout'))),
                'stderr' => parity_normalize_dev(normalize_transient((string) file_get_contents($work . '/.stderr'))),
            ];
            $outputs[] = ['args' => 'device client', 'status' => 0, 'stdout' => $session['transcript'], 'stderr' => ''];
            unlink($work . '/.stdout');
            unlink($work . '/.stderr');
            continue;
        }
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-n', $package . '/bin/pam-native', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $work . '/.stdout', 'w'], 2 => ['file', $work . '/.stderr', 'w']],
            $pipes,
            $work . '/' . ($command['cwd'] ?? 'app'),
            $env,
        );
        // A command that never ends (a server started by mistake) is stopped
        // after 10 minutes instead of blocking the run.
        $status = is_resource($process) ? parity_wait_process($process, 600.0) : -1;
        $outputs[] = [
            'args' => implode(' ', $command['args']),
            'status' => $status,
            'stdout' => normalize_transient((string) file_get_contents($work . '/.stdout')),
            'stderr' => normalize_transient((string) file_get_contents($work . '/.stderr')),
        ];
        unlink($work . '/.stdout');
        unlink($work . '/.stderr');
    }

    $stub = is_file($work . '/stub.log') ? parity_normalize_adb_log(normalize_transient((string) file_get_contents($work . '/stub.log'))) : '';

    return ['outputs' => $outputs, 'tree' => snapshot($work), 'stub' => $stub];
}

/**
 * Device and build tools must never be reachable for real: PATH may only
 * hold the case's stub directory, and every adb, emulator, gradle or
 * sdkmanager found on it or in the fake SDK must be a recording stub.
 */
function assert_stubbed_tools(array $env, string $work): void
{
    $directories = explode(':', (string) ($env['PATH'] ?? ''));
    foreach ($directories as $directory) {
        if ($directory === '' || !str_starts_with($directory . '/', $work . '/')) {
            fwrite(STDERR, "parity: PATH entry {$directory} is outside the case directory; refusing to run\n");
            exit(3);
        }
    }
    $sdk = (string) ($env['ANDROID_HOME'] ?? $env['ANDROID_SDK_ROOT'] ?? '');
    $candidates = [];
    foreach ($directories as $directory) {
        foreach (['adb', 'emulator', 'gradle', 'sdkmanager', 'avdmanager'] as $tool) {
            $candidates[] = $directory . '/' . $tool;
        }
    }
    if ($sdk !== '') {
        array_push($candidates, $sdk . '/platform-tools/adb', $sdk . '/emulator/emulator');
    }
    foreach ($candidates as $candidate) {
        if (!is_file($candidate)) {
            continue;
        }
        $real = (string) realpath($candidate);
        $contents = (string) file_get_contents($candidate, false, null, 0, 4096);
        if (!str_starts_with($real, $work . '/') || !str_starts_with($contents, '#!/bin/sh')) {
            fwrite(STDERR, "parity: {$candidate} is not a stub; refusing to run\n");
            exit(3);
        }
    }
}

/** @return array<string, string|null> */
function base_environment(string $work, string $repository): array
{
    return [
        'PATH' => $work . '/bin',
        'HOME' => $work . '/home',
        'LC_ALL' => 'C',
        'PAM_HOME' => $work . '/pam',
        'PAM_NATIVE_HOME' => $work . '/native',
        'ANDROID_HOME' => $work . '/sdk',
        'PAM_STUB_LOG' => $work . '/stub.log',
        'PAM_STUB_CONFIG' => $work . '/stub',
        'PAM_NATIVE_PHP' => PHP_BINARY,
        'TMPDIR' => $work . '/tmp',
        // Nothing may reach the network: downloads go through the curl stub,
        // and a proxy on a closed local port catches anything else.
        'http_proxy' => 'http://127.0.0.1:9',
        'https_proxy' => 'http://127.0.0.1:9',
        'HTTP_PROXY' => 'http://127.0.0.1:9',
        'HTTPS_PROXY' => 'http://127.0.0.1:9',
        'ALL_PROXY' => 'http://127.0.0.1:9',
        'no_proxy' => '',
    ];
}

/**
 * Temporary download directories are named after the process id and the
 * clock (`pam-android-runtime-<pid>-<nanos>`) and atomic writes after the
 * process id (`.<name>.pam-tmp-<pid>`); both CLIs name them alike.
 */
function normalize_transient(string $text): string
{
    $text = (string) preg_replace('/\b(pam-android-runtime|pam-native-renderer|pam-native-update)-\d+-\d+/', '$1-PID-NANOS', $text);
    // Diagnostics request ids hash the process id and the clock.
    $text = (string) preg_replace('/\b(pam-diagnostics-|requestId |diagnostics\/)[0-9a-f]{32}\b/', '$1REQUEST', $text);
    // iOS screenshots and Apple downloads are staged under the process id.
    $text = (string) preg_replace('/\b(capture)-\d+\.png\b/', '$1-PID.png', $text);
    $text = (string) preg_replace('/\.download-\d+-\d+\b/', '.download-PID-NANOS', $text);
    // Development events carry the clock and a session id (pid-ms).
    $text = (string) preg_replace('/"occurredAtUnixMs":\d+/', '"occurredAtUnixMs":0', $text);
    $text = (string) preg_replace('/"sessionId":"\d+-\d+"/', '"sessionId":"PID-MS"', $text);

    return (string) preg_replace('/\.(pam-tmp|a\.tmp)-\d+\b/', '.$1-PID', $text);
}

/**
 * `pam-bundle.pnb` (PNB1): the index with the compressed chunk sizes masked
 * and the inflated chunk data. The PHP CLI deflates with zlib and the Rust
 * CLI with miniz_oxide: both are raw deflate streams of the same bytes, but
 * the compressed bytes differ, so packs are compared by what they unpack to.
 */
function describe_pack(string $path): string
{
    $pack = (string) file_get_contents($path);
    if (strlen($pack) < 8 || !str_starts_with($pack, 'PNB1')) {
        return 'invalid ' . hash('sha256', $pack);
    }
    $length = unpack('V', substr($pack, 4, 4))[1];
    $index = substr($pack, 8, $length);
    $offset = 8 + $length;
    $data = '';
    $lines = [];
    foreach (explode("\n", $index) as $line) {
        if (preg_match('/^c (\d+) (\d+)$/', $line, $match) === 1) {
            $chunk = @gzinflate(substr($pack, $offset, (int) $match[1]));
            $offset += (int) $match[1];
            if ($chunk === false || strlen($chunk) !== (int) $match[2]) {
                return 'invalid chunk ' . hash('sha256', $pack);
            }
            $data .= $chunk;
            $line = 'c ? ' . $match[2];
        }
        $lines[] = $line;
    }
    if ($offset !== strlen($pack)) {
        return 'trailing data ' . hash('sha256', $pack);
    }

    return hash('sha256', implode("\n", $lines) . "\0" . $data);
}

/** Path => description of everything under `$root` (sorted). */
function snapshot(string $root): array
{
    $entries = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $path => $info) {
        $relative = substr((string) $path, strlen($root) + 1);
        // The PHP CLI's per-user OPcache settings for its build-time PHP runs.
        if ($relative === 'home/.cache' || str_starts_with($relative, 'home/.cache/pam-native')) {
            continue;
        }
        $key = normalize_transient($relative);
        $mode = sprintf('%o', (is_link((string) $path) ? 0 : fileperms((string) $path)) & 07777);
        if (is_link((string) $path)) {
            $entries[$key] = 'link ' . readlink((string) $path);
        } elseif (is_dir((string) $path)) {
            $entries[$key] = 'dir ' . $mode;
        } elseif ($relative === 'stub.log') {
            $entries[$key] = 'file ' . $mode . ' ' . hash('sha256', parity_normalize_adb_log(normalize_transient((string) file_get_contents((string) $path))));
        } elseif (str_ends_with($relative, '.pnb')) {
            $entries[$key] = 'pack ' . $mode . ' ' . describe_pack((string) $path);
        } else {
            $entries[$key] = 'file ' . $mode . ' ' . hash_file('sha256', (string) $path);
        }
    }
    ksort($entries, SORT_STRING);

    return $entries;
}

function compare_results(array $expected, array $actual): ?string
{
    $report = [];
    foreach ($expected['outputs'] as $index => $output) {
        $other = $actual['outputs'][$index];
        foreach (['status', 'stdout', 'stderr'] as $field) {
            if ($output[$field] !== $other[$field]) {
                $report[] = "  [{$output['args']}] {$field} differs\n" . diff_text((string) $output[$field], (string) $other[$field]);
            }
        }
    }
    $paths = array_unique([...array_keys($expected['tree']), ...array_keys($actual['tree'])]);
    sort($paths, SORT_STRING);
    foreach ($paths as $path) {
        $left = $expected['tree'][$path] ?? '(absent)';
        $right = $actual['tree'][$path] ?? '(absent)';
        if ($left !== $right) {
            $report[] = "  tree {$path}: rust={$left} php={$right}";
            if ($path === 'stub.log') {
                $report[] = diff_text($expected['stub'], $actual['stub']);
            }
        }
    }

    return $report === [] ? null : implode("\n", $report);
}

function diff_text(string $expected, string $actual): string
{
    $left = explode("\n", $expected);
    $right = explode("\n", $actual);
    $lines = [];
    for ($index = 0; $index < max(count($left), count($right)); $index++) {
        $a = $left[$index] ?? '(eof)';
        $b = $right[$index] ?? '(eof)';
        if ($a !== $b) {
            $lines[] = "    rust: " . var_export($a, true) . "\n    php:  " . var_export($b, true);
            if (count($lines) >= 4) {
                break;
            }
        }
    }

    return implode("\n", $lines);
}

function remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    chmod($path, 0755);
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            remove_tree($path . '/' . $entry);
        }
    }
    rmdir($path);
}
