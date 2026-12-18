<?php

declare(strict_types=1);

/*
 * Cases of the CLI parity harness (tests/cli/parity.php). Each case is a
 * scratch layout ($work/app, $work/native, $work/pam, $work/sdk, $work/bin
 * stubs) and the commands to run in it.
 */

const PARITY_RUNTIME = '8.5.12-r1';
const PARITY_ABIS = [
    'arm64-v8a' => 'aarch64-linux-android',
    'armeabi-v7a' => 'armv7-linux-androideabi',
    'x86' => 'i686-linux-android',
    'x86_64' => 'x86_64-linux-android',
];
const PARITY_TOOLS = ['adb', 'java', 'cargo', 'rustc', 'rustup', 'xcodebuild', 'xcrun', 'gradle', 'security', 'sdkmanager', 'pam', 'php', 'cc', 'git', 'curl', 'tar'];

require_once __DIR__ . '/parity_android_cases.php';
require_once __DIR__ . '/parity_build_cases.php';
require_once __DIR__ . '/parity_apple_cases.php';
require_once __DIR__ . '/parity_dev_cases.php';

/**
 * Cases whose Rust reference output changed meaning at the switch (stage
 * 4.9), by the reason they diverge: case name => reason.
 *
 * @return array<string, string>
 */
function parity_switch_divergences(): array
{
    $reasons = [
        'doctor' => 'the doctors check the C engine sources instead of Rust, rustup targets and prebuilt engines',
        'renderer' => 'no prebuilt Android engine archive is downloaded; CMake compiles engine/ with the app',
        'cargo' => 'no cargo/rustup engine build; a missing engine source is reported instead',
        'ios-hint' => 'a mismatched iOS engine names scripts/build-ios-engine.sh instead of cargo',
        'dev-auth' => 'the hot reload server answers only requests signed with the session token (board #112); the Rust reference serves anyone',
    ];
    $cases = [
        'doctor' => [
            'catalog-008', 'read-only-showcase', 'read-only-showcase-ready', 'read-only-tv', 'read-only-tv-ready',
            'read-only-community-plugin-host', 'read-only-community-plugin-host-ready', 'read-only-from-subdirectory',
            'doctor-environments', 'doctor-tools', 'doctor-java-21', 'doctor-missing-tools', 'doctor-java-fails',
            'doctor-engine-markers', 'doctor-engine-no-fingerprint', 'doctor-engine-source-checkout', 'doctor-debug-id',
            'doctor-firebase', 'doctor-fix-ready', 'sdk-packages-0', 'sdk-packages-1', 'sdk-packages-2', 'sdk-packages-3',
            'ios-doctor-runtime', 'ios-doctor-cache', 'ios-doctor-pinned', 'ios-doctor-unpinned', 'ios-doctor-invalid-pins',
            'release-android', 'release-unsigned', 'release-ios', 'release-gradle-fails', 'release-doctor-fails',
            'release-plugin-doctor-fails', 'certify-android', 'certify-tv', 'certify-community-plugin',
        ],
        'renderer' => [
            'runtime-install', 'runtime-install-engines-only', 'runtime-install-mirror', 'runtime-install-http-mirror',
            'runtime-install-empty-mirror', 'runtime-install-checksum-star', 'runtime-install-checksum-upper',
            'runtime-install-renderer-protocol', 'runtime-install-renderer-engine', 'runtime-install-renderer-no-marker',
            'runtime-install-renderer-empty-engine', 'runtime-install-renderer-unsafe', 'runtime-install-renderer-other-root',
            'runtime-install-renderer-no-protocol', 'runtime-install-renderer-missing', 'runtime-install-source-checkout',
            'engine-stale', 'engine-stale-downloads',
        ],
        'cargo' => [
            'engine-checkout', 'engine-checkout-no-protocol', 'engine-checkout-no-linker', 'engine-checkout-missing-target',
            'engine-checkout-rustup-fails', 'engine-checkout-no-rustup', 'engine-checkout-no-cargo', 'engine-checkout-cargo-fails',
            'benchmark-engine-checkout',
        ],
        'ios-hint' => [
            'apple-prepare-stale-engine', 'ios-prepare-engine-download-missing', 'ios-prepare-engine-download-unsafe',
            'ios-prepare-engine-download-stale', 'ios-prepare-engine-download-checksum',
        ],
        'dev-auth' => [
            'dev-serve-session', 'dev-serve-quiet', 'dev-serve-entry', 'dev-serve-pamignore', 'dev-serve-
            serial', 'dev-serve-no-device', 'dev-serve-two-devices', 'dev-serve-foreign-mapping', 'dev-
            serve-own-mapping', 'dev-serve-no-shell', 'dev-serve-symlink', 'dev-serve-large-file', 'dev-
            serve-unsafe-name', 'dev-serve-port-busy', 'dev-serve-errors', 'dev-session', 'dev-session-
            connected-abi', 'dev-options', 'dev-port-invalid', 'dev-no-device', 'dev-foreign-mapping', 'dev-
            reverse-fails', 'dev-install-fails', 'dev-build-fails', 'dev-not-isolated', 'dev-cleanup', 'ios-
            dev', 'ios-dev-no-simulator',
        ],
    ];
    $map = [];
    foreach ($cases as $reason => $names) {
        foreach ($names as $name) {
            $map[$name] = $reasons[$reason];
        }
    }

    return $map;
}

/** @return list<array{name: string, stage: string, setup: Closure, commands: list<array>}> */
function pam_native_parity_cases(string $repository): array
{
    $cases = [];
    $add = static function (string $stage, string $name, Closure $setup, array ...$commands) use (&$cases): void {
        $cases[] = ['stage' => $stage, 'name' => $name, 'setup' => $setup, 'commands' => $commands];
    };
    $run = static fn (string ...$args): array => ['args' => $args];
    $runIn = static fn (string $cwd, array $env, string ...$args): array => ['args' => $args, 'env' => $env, 'cwd' => $cwd];
    $layout = static fn (array $options = []): Closure => static function (string $work, array &$environment) use ($repository, $options): void {
        parity_layout($work, $repository, $options);
    };

    // 4.0: dispatcher, usage and argument errors.
    $add('4.0', 'usage', $layout(), $run(), $run('help'), $run('--help'), $run('-h'), $run('mobile'), $run('mobile', 'help'));
    $add('4.0', 'unknown-command', $layout(), $run('nope'), $run('mobile', 'bogus:command'), $run("we\"ird\tname\u{7f}"), $run("bad\xff"));
    foreach (['sign', 'ios:sign', 'plugin:list', 'plugin:doctor', 'runtime:list', 'runtime:info', 'ios:doctor'] as $command) {
        $add('4.0', 'extra-argument-' . $command, $layout(), $run($command, '.', 'extra'), $run('mobile', $command, '.', "x\xffy"));
    }
    $add('4.0', 'doctor-options', $layout(), $run('doctor', '--bogus'), $run('doctor', '.', '..'), $run('doctor', '-'), $run('doctor', "-\xff"));
    $add('4.0', 'audit-options', $layout(), $run('audit', '--bogus'), $run('audit', '.', '..'), $run('audit', "a\xff"), $run('audit', '--json', '--deny-high', '--json', 'missing'));
    $add('4.0', 'missing-project', $layout(), $run('plugin:list', 'missing'), $run('sign', '/nonexistent/x'), $run('runtime:info', 'pam-native.json'), $run('make:screen', 'Home', 'missing'));
    $add('4.0', 'not-a-project', $layout(['example' => 'community-plugin']), $run('plugin:list'), $run('audit'), $run('make:screen', 'Home'));

    // 4.1: manifest decoding and validation (through plugin:list).
    foreach (parity_broken_manifests() as $index => $manifest) {
        $add('4.1', sprintf('manifest-%03d', $index), $layout(['manifest' => $manifest]), $run('plugin:list'));
    }
    foreach (parity_broken_plugins() as $index => $descriptor) {
        $add('4.1', sprintf('plugin-%03d', $index), $layout(['plugin' => $descriptor]), $run('plugin:list'), $run('plugin:doctor'), $run('audit', '--json'));
    }
    foreach (parity_broken_installed() as $index => $installed) {
        $add('4.1', sprintf('installed-%03d', $index), $layout(['installed' => $installed]), $run('plugin:list'));
    }
    foreach (parity_broken_catalogs() as $index => $catalog) {
        $add('4.1', sprintf('catalog-%03d', $index), $layout(['catalog' => $catalog]), $run('runtime:list'), $run('runtime:info'), $run('doctor'));
    }

    // 4.1: read-only commands on the examples.
    $all = static fn (): array => [
        $run('plugin:list'), $run('plugin:doctor'), $run('runtime:list'), $run('runtime:info'),
        $run('audit'), $run('audit', '--json'), $run('audit', '.', '--deny-high'), $run('mobile', 'audit', '--json', '--deny-high'),
        $run('sign'), $run('ios:sign'), $run('doctor'), $run('ios:doctor'),
    ];
    foreach (['showcase', 'tv', 'community-plugin-host'] as $example) {
        $add('4.1', 'read-only-' . $example, $layout(['example' => $example]), ...$all());
        $add('4.1', 'read-only-' . $example . '-ready', $layout(['example' => $example, 'ready' => true]), ...$all());
    }
    $add('4.1', 'read-only-from-subdirectory', $layout(), $runIn('app/src', [], 'plugin:list', '..'), $runIn('.', [], 'audit', 'app'), $runIn('.', [], 'doctor', './app/'));
    $add('4.1', 'plugin-dev-version', $layout(['pluginVersion' => 'dev-main']), $run('plugin:list'), $run('plugin:doctor'), $run('audit'), $run('audit', '--json', '--deny-high'));
    $add('4.1', 'plugin-unversioned', $layout(['pluginVersion' => '']), $run('plugin:list'), $run('plugin:doctor'), $run('audit'));
    $add('4.1', 'plugin-lock-mismatch', $layout(['lock' => '{"packages":[{"name":"pam-community/example-plugin","version":"0.2.0"}],"packages-dev":[{"name":"x/y","version":"1"}]}']), $run('plugin:doctor'));
    $add('4.1', 'plugin-lock-absent', $layout(['lock' => '{"packages":[]}']), $run('plugin:doctor'));
    $add('4.1', 'plugin-lock-invalid', $layout(['lock' => '{"packages": [1, 2,]}']), $run('plugin:doctor'));
    $add('4.1', 'plugin-lock-missing', $layout(['lock' => null]), $run('plugin:doctor'));
    $add('4.1', 'plugin-lock-not-object', $layout(['lock' => '[{"name":"pam-community/example-plugin"}]']), $run('plugin:doctor'));
    $add('4.1', 'no-plugins', $layout(['installed' => '{"packages": [{"name": "pushinbr/pam-native", "version": "1.0.0"}]}']), $run('plugin:list'), $run('plugin:doctor'), $run('audit'));
    $add('4.1', 'no-composer-metadata', $layout(['installed' => null]), $run('plugin:list'), $run('plugin:doctor'), $run('audit', '--json'));
    $add('4.1', 'audit-authority', $layout(['manifest' => parity_authority_manifest(), 'plugin' => parity_authority_plugin()]), $run('audit'), $run('audit', '--json'), $run('audit', '--deny-high'), $run('plugin:list'));
    $add('4.1', 'audit-routes', $layout(['routes' => true, 'manifest' => parity_manifest(['links' => ['schemes' => ['showcase'], 'hosts' => ['pam.example', 'www.pam.example']]])]), $run('audit'), $run('audit', '--json'));
    $add('4.1', 'audit-routes-failing-compiler', $layout(['routes' => 'fail']), $run('audit'));
    $add('4.1', 'audit-routes-missing-compiler', $layout(['routes' => 'missing']), $run('audit'));
    $add('4.1', 'audit-routes-skipped', $layout(['routes' => true]), $runIn('app', ['PAM_NATIVE_SKIP_ROUTES' => '1'], 'audit'));
    $add('4.1', 'signing-configured', $layout(['keystore' => true]), $runIn('app', [
        'PAM_ANDROID_KEYSTORE' => '../secrets/release.jks', 'PAM_ANDROID_KEY_ALIAS' => 'upload',
        'PAM_ANDROID_KEYSTORE_PASSWORD' => 'stub', 'PAM_ANDROID_KEY_PASSWORD' => 'stub',
        'PAM_IOS_DEVELOPMENT_TEAM' => 'ABCDE12345', 'PAM_IOS_EXPORT_OPTIONS_PLIST' => '../secrets/ExportOptions.plist',
    ], 'sign'), $runIn('app', [
        'PAM_IOS_DEVELOPMENT_TEAM' => 'ABCDE12345', 'PAM_IOS_EXPORT_OPTIONS_PLIST' => '../secrets/ExportOptions.plist',
    ], 'ios:sign'));
    $add('4.1', 'signing-partial', $layout(['keystore' => true]), $runIn('app', [
        'PAM_ANDROID_KEYSTORE' => '../secrets/missing.jks', 'PAM_ANDROID_KEY_ALIAS' => 'upload',
        'PAM_ANDROID_KEYSTORE_PASSWORD' => 'stub', 'PAM_ANDROID_KEY_PASSWORD' => 'stub',
    ], 'sign'), $runIn('app', ['PAM_ANDROID_KEY_ALIAS' => 'upload', 'PAM_ANDROID_KEY_PASSWORD' => ''], 'sign'),
        $runIn('app', ['PAM_IOS_DEVELOPMENT_TEAM' => 'short'], 'ios:sign'),
        $runIn('app', ['PAM_IOS_DEVELOPMENT_TEAM' => 'ABCDE-1234'], 'ios:sign'),
        $runIn('app', ['PAM_IOS_DEVELOPMENT_TEAM' => 'ABCDE12345'], 'ios:sign'),
        $runIn('app', ['PAM_IOS_DEVELOPMENT_TEAM' => 'ABCDE12345', 'PAM_IOS_EXPORT_OPTIONS_PLIST' => ''], 'ios:sign'),
        $runIn('app', ['PAM_IOS_DEVELOPMENT_TEAM' => 'ABCDE12345', 'PAM_IOS_EXPORT_OPTIONS_PLIST' => '../secrets'], 'ios:sign'));
    $add('4.1', 'doctor-environments', $layout(['ready' => true]),
        $runIn('app', ['ANDROID_HOME' => null], 'doctor'),
        $runIn('app', ['ANDROID_HOME' => '/nonexistent', 'ANDROID_SDK_ROOT' => '../sdk'], 'doctor'),
        $runIn('app', ['ANDROID_HOME' => null, 'HOME' => '../homesdk'], 'doctor'),
        $runIn('app', ['ANDROID_HOME' => null, 'HOME' => ''], 'doctor'),
        $runIn('app', ['PAM_NATIVE_HOME' => '../missing'], 'doctor'),
        $runIn('app', ['PAM_HOME' => '../missing'], 'doctor'),
        $runIn('app', ['PAM_HOME' => null], 'runtime:list'),
        $runIn('app', ['PAM_NATIVE_HOME' => null], 'doctor'));
    $add('4.1', 'doctor-tools', $layout(['ready' => true, 'tools' => ['java' => "printf 'java version \"1.8.0_402\"\\n' >&2", 'rustup' => 'exit 3']]), $run('doctor'), $run('ios:doctor'));
    $add('4.1', 'doctor-java-21', $layout(['tools' => ['java' => "printf 'openjdk version \"21.0.4\" 2024-07-16\\nOpenJDK Runtime\\n'", 'rustc' => "printf '  \\n'; printf 'rustc on stderr\\n' >&2"]]), $run('doctor'));
    $add('4.1', 'doctor-missing-tools', $layout(['missingTools' => ['java', 'cargo', 'rustc', 'rustup', 'xcodebuild', 'xcrun']]), $run('doctor'), $run('ios:doctor'));
    $add('4.1', 'doctor-java-fails', $layout(['tools' => ['java' => "printf 'openjdk version \"17\"\\n' >&2; exit 1", 'xcodebuild' => "printf 'Xcode 16.0\\nBuild version 16A242d\\n'", 'xcrun' => "printf '/usr/bin/simctl\\n'"]]), $run('doctor'), $run('ios:doctor'));
    $add('4.1', 'doctor-engine-markers', $layout(['ready' => true, 'engine' => 'stale']), $run('doctor'));
    $add('4.1', 'doctor-engine-no-fingerprint', $layout(['ready' => true, 'engine' => 'version-only']), $run('doctor'));
    $add('4.1', 'doctor-engine-source-checkout', $layout(['ready' => true, 'engine' => 'checkout']), $run('doctor'));
    $add('4.1', 'doctor-debug-id', $layout(['ready' => true, 'manifest' => parity_manifest(['android' => ['debugApplicationIdSuffix' => '.qa']])]), $run('doctor'));
    $add('4.1', 'doctor-firebase', $layout(['ready' => true, 'firebase' => true]), $run('doctor'));
    $add('4.1', 'ios-doctor-runtime', $layout(['iosRuntime' => 'pam']), $run('ios:doctor'));
    $add('4.1', 'ios-doctor-cache', $layout(['iosRuntime' => 'cache']), $run('ios:doctor'), $runIn('app', ['XDG_CACHE_HOME' => '../xdg'], 'ios:doctor'), $runIn('app', ['PAM_NATIVE_ENGINE_CACHE' => '../home/.cache/pam-native/engines'], 'ios:doctor'));
    $add('4.1', 'ios-doctor-pinned', $layout(['iosRuntimes' => '{"runtimes":{"8.5.12-r1":{"url":"https://example.invalid/r.tar.gz","sha256":"' . str_repeat('AB', 32) . '"}}}']), $run('ios:doctor'));
    $add('4.1', 'ios-doctor-unpinned', $layout(['iosRuntimes' => '{"runtimes":{"8.5.12-r1":{"url":"https://example.invalid/r.tar.gz","sha256":"abc"}}}']), $run('ios:doctor'), $runIn('app', ['PAM_IOS_RUNTIME_BASE_URL' => 'https://mirror.invalid/base//'], 'ios:doctor'), $runIn('app', ['HOME' => ''], 'ios:doctor'));
    $add('4.1', 'ios-doctor-invalid-pins', $layout(['iosRuntimes' => '{"runtimes": [}']), $run('ios:doctor'));
    $add('4.1', 'runtime-list-installed', $layout(['ready' => true, 'catalog' => parity_catalog(['channels' => ['8.4' => '8.4.27-r1', '8.5' => '8.5.12-r1']])]), $run('runtime:list'), $run('runtime:info'));

    // 4.2: generators.
    foreach (['showcase', 'tv'] as $example) {
        $add('4.2', 'make-' . $example, $layout(['example' => $example]),
            $run('make:screen', 'Home'), $run('make:screen', 'Home'),
            $run('make:component', 'ProfileCard'), $run('make:component', 'ProfileCard', '.'),
            $run('make:feature', 'MyHTTPClient2'), $run('make:feature', 'MyHTTPClient2'), $run('make:feature', 'Checkout'),
            $run('make:native-view', 'MapPreview'), $run('make:native-view', 'MapPreview'), $run('make:native-view', 'ABTest'),
            $run('plugin:list'));
    }
    $add('4.2', 'make-names', $layout(),
        $run('make:screen'), $run('make:screen', 'home'), $run('make:screen', 'Ho-me'), $run('make:screen', str_repeat('A', 81)),
        $run('make:screen', str_repeat('A', 80)), $run('make:screen', "H\xffome"), $run('make:screen', 'Ünicode'), $run('make:screen', 'A', '.', 'extra'),
        $run('make:component', ''), $run('make:feature', '9Lives'), $run('make:native-view', 'X', 'missing'));
    $add('4.2', 'make-feature-partial', $layout(['files' => ['app/tests/Features/OrdersServiceTest.php' => "<?php\n"]]), $run('make:feature', 'Orders'));
    $add('4.2', 'make-native-view-registered', $layout(['manifest' => parity_manifest(['views' => [['name' => 'map-preview', 'class' => 'dev.pam.Map']]])]), $run('make:native-view', 'MapPreview'));
    $add('4.2', 'make-native-view-class-registered', $layout(['manifest' => parity_manifest(['views' => [['name' => 'other', 'class' => 'dev.pam.showcase.views.MapPreviewFactory']]])]), $run('make:native-view', 'MapPreview'));
    $add('4.2', 'make-native-view-no-views', $layout(['manifest' => parity_manifest([], ['views'])]), $run('make:native-view', 'MapPreview'));
    $add('4.2', 'make-native-view-rewrites', $layout(['manifest' => "{\n\"version\":1,\"name\":\"Pam \\u00e9 \\ud83d\\ude00 \\u001f\\u007f/\",\"applicationId\":\"dev.pam.showcase\",\"entry\":\"index.php\",\"plugins\":{\"z\":{\"n\":[1.5e300,-0,0.1,12345678901234567890,-9223372036854775808,1e2,-1.0e-7,100000000000000000000]},\"a\":null},\"views\":[],\"\$schema\":\"x\"}"]), $run('make:native-view', 'MapPreview'), $run('make:native-view', 'Second'));
    $add('4.2', 'make-native-view-plugin-key', $layout(['manifest' => parity_manifest(['plugins' => ['share' => ['accept' => ['text/plain']]]])]), $run('make:native-view', 'MapPreview'));
    $add('4.2', 'make-readonly-directory', $layout(['readonly' => 'app/src']), $run('make:screen', 'Home'), $run('make:component', 'Card'));

    // 4.8: safe-area-lint on the C engine (frames of the golden corpus and of
    // seeded random scripts, plus option parsing).
    // pam-native-layout is compiled once (the CLI's own build path, with the
    // real toolchain) into a cache the cases share outside the compared tree.
    $lintLayout = static fn (array $frames = []): Closure => static function (string $work, array &$environment) use ($frames): void {
        parity_lint_layout($work, $frames);
        $environment['XDG_CACHE_HOME'] = parity_layout_cache($work . '.cache');
    };
    $add('4.8', 'lint-options', $lintLayout(parity_lint_frame()),
        $runIn('frames', [], 'safe-area-lint'), $runIn('frames', [], 'safe-area-lint', '--json'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', '412'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', 'ax915'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', '412x'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', '412x915x2'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', ' 412x915'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--insets', '0,24,0'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--insets', '0,24,0,48,1'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--insets', '0, 24 ,0,x'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--insets', ''),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--policy', 'modal'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--policy'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--bogus'), $runIn('frames', [], 'safe-area-lint', '--json', 'missing.bin'),
        $runIn('frames', [], 'safe-area-lint', '.'), $runIn('frames', [], 'safe-area-lint', "bad\xff.bin"),
        $runIn('frames', [], 'safe-area-lint', 'empty.bin'), $runIn('frames', [], 'safe-area-lint', 'garbage.bin'),
        $runIn('frames', [], 'safe-area-lint', '0.bin'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--explicit-only'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--explicit-only', '--json'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--explicit-only', '--viewport', '412x915', '--insets', '0,32,0,48', '--insets', '1.5, 0.25 ,1e1,+.5'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--explicit-only', '--insets', '0,24,0,48', '--insets', '0,-1,0,0'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--explicit-only', '--insets', 'inf,0,0,0', '--json'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', '0x915'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', 'NaNx1'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', '1e40x915'), $runIn('frames', [], 'safe-area-lint', '0.bin', '--viewport', '360.x.5'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '--explicit-only', '--insets', '0,1e-7,0,123456789'),
        $runIn('frames', [], 'safe-area-lint', '0.bin', '0.bin', '--explicit-only', '--policy', 'system'),
        $runIn('frames', [], 'mobile', 'safe-area-lint', '0.bin', '--explicit-only', '--policy', 'in-window', '--json'));
    foreach (parity_lint_corpus($repository) as $name => [$frames, $settings]) {
        $commands = [
            $runIn('frames', [], 'safe-area-lint', ...array_keys($frames)),
            $runIn('frames', [], 'safe-area-lint', '--explicit-only', '--json', ...array_keys($frames)),
        ];
        $extra = ['--explicit-only', '--viewport', $settings['viewport'], '--policy', $settings['policy']];
        foreach ($settings['insets'] as $insets) {
            array_push($extra, '--insets', $insets);
        }
        $commands[] = $runIn('frames', [], 'safe-area-lint', ...$extra, ...array_keys($frames));
        $add('4.8', 'lint-' . $name, $lintLayout($frames), ...$commands);
    }

    // 4.3: Android prepare, codegen and runtime commands.
    parity_android_cases($add, $layout, $repository);

    // 4.4: Android builds and device commands (Gradle and adb stubbed).
    parity_build_cases($add, $layout, $repository);
    parity_apple_cases($add, $layout, $repository);

    // 4.6 and 4.7: development sessions, release and certification.
    parity_dev_cases($add, $layout, $repository);

    return $cases;
}

/** Builds the scratch layout of one case. */
function parity_layout(string $work, string $repository, array $options): void
{
    $example = $options['example'] ?? 'showcase';
    foreach (['bin', 'home', 'tmp', 'stub', 'native/android', 'pam/runtime', 'sdk'] as $directory) {
        mkdir($work . '/' . $directory, 0755, true);
    }
    // Tool stubs: log the call, then run the configured behaviour.
    $tools = array_merge(parity_default_tools(), $options['tools'] ?? []);
    foreach (array_unique([...PARITY_TOOLS, ...array_keys($options['tools'] ?? [])]) as $tool) {
        if (in_array($tool, $options['missingTools'] ?? [], true)) {
            continue;
        }
        file_put_contents($work . '/bin/' . $tool, "#!/bin/sh\n{ printf '%s' \"\${0##*/}\"; for argument in \"\$@\"; do printf ' %s' \"\$argument\"; done; printf '\\n'; } >> \"\$PAM_STUB_LOG\"\n"
            . ($tools[$tool] ?? "printf '%s: stubbed\\n' \"\${0##*/}\" >&2; exit 1") . "\n");
        chmod($work . '/bin/' . $tool, 0755);
    }
    // Native SDK home.
    file_put_contents($work . '/native/android/settings.gradle.kts', "rootProject.name = \"pam-native\"\n");
    if ($options['template'] ?? false) {
        // The Android host template, as packaged (no build outputs).
        parity_copy($repository . '/android', $work . '/native/android', ['.gradle', 'build', '.cxx', 'local.properties']);
        mkdir($work . '/native/ios/Firebase', 0755, true);
        file_put_contents($work . '/native/ios/Firebase/PamFirebaseMessaging.swift', "enum PamFirebaseMessaging {}\n");
    }
    mkdir($work . '/native/engine/include', 0755, true);
    mkdir($work . '/native/engine/src/layout', 0755, true);
    file_put_contents($work . '/native/engine/include/pam_native_keys.h', "#define PAM_KEY 1\n");
    file_put_contents($work . '/native/engine/src/engine.c', "int engine;\n");
    file_put_contents($work . '/native/engine/src/layout/flex.c', "int flex;\n");
    // PAM home with the runtime catalog.
    file_put_contents($work . '/pam/runtime/catalog.json', array_key_exists('catalog', $options) ? $options['catalog'] : parity_catalog());
    if (isset($options['iosRuntimes'])) {
        file_put_contents($work . '/pam/runtime/ios-runtimes.json', $options['iosRuntimes']);
    }
    if (($options['iosRuntime'] ?? null) !== null) {
        $root = $options['iosRuntime'] === 'pam' ? $work . '/pam/runtime/ios/' . PARITY_RUNTIME : $work . '/home/.cache/pam-native/engines/ios-runtime/' . PARITY_RUNTIME;
        mkdir($root . '/PamPhp.xcframework', 0755, true);
        file_put_contents($root . '/PamPhp.xcframework/Info.plist', "<plist/>\n");
        file_put_contents($root . '/runtime.json', "{}\n");
        if ($options['iosRuntime'] === 'cache') {
            mkdir($work . '/xdg/pam-native/engines/ios-runtime/' . PARITY_RUNTIME . '/PamPhp.xcframework', 0755, true);
        }
    }
    if ($options['ready'] ?? false) {
        // PHP 8.5 is built for every ABI, PHP 8.4 only for arm64-v8a.
        foreach (array_keys(PARITY_ABIS) as $abi) {
            foreach ($abi === 'arm64-v8a' ? ['8.5.12-r1', '8.4.27-r1'] : ['8.5.12-r1'] as $runtime) {
                $root = $work . '/pam/runtime/android/' . $runtime . '/' . $abi;
                foreach (['lib/libphp.a', 'include/php/main/php.h', 'include/php/sapi/embed/php_embed.h'] as $file) {
                    @mkdir(dirname($root . '/' . $file), 0755, true);
                    file_put_contents($root . '/' . $file, "stub\n");
                }
            }
        }
        foreach (['ndk/27.1.12297006', 'platforms/android-36', 'cmake/3.22.1', 'platform-tools'] as $directory) {
            mkdir($work . '/sdk/' . $directory, 0755, true);
        }
        file_put_contents($work . '/sdk/platform-tools/adb', "#!/bin/sh\nexit 1\n");
        mkdir($work . '/homesdk/Android/Sdk/platforms/android-36', 0755, true);
        $engine = $options['engine'] ?? 'fresh';
        foreach (PARITY_ABIS as $target) {
            mkdir($work . '/native/target/' . $target . '/release', 0755, true);
            file_put_contents($work . '/native/target/' . $target . '/release/libpam_native_engine.a', "!<arch>\n");
        }
        $protocol = substr(hash('sha256', (string) file_get_contents($work . '/native/engine/include/pam_native_keys.h')), 0, 16);
        $listing = '';
        foreach (['engine/include/pam_native_keys.h', 'engine/src/engine.c', 'engine/src/layout/flex.c'] as $file) {
            $listing .= hash_file('sha256', $work . '/native/' . $file) . '  ' . $file . "\n";
        }
        $fingerprint = substr(hash('sha256', $listing), 0, 16);
        $marker = match ($engine) {
            'stale' => "1.0.0\nprotocol={$protocol}\n",
            'version-only' => \Pam\Native\Protocol::SDK_VERSION . "\n",
            default => \Pam\Native\Protocol::SDK_VERSION . "\r\nprotocol={$protocol}\n  engine={$fingerprint}  \n",
        };
        file_put_contents($work . '/native/target/pam-native-engine-version', $marker);
        if ($engine === 'checkout') {
            file_put_contents($work . '/native/.git', "gitdir: /nonexistent\n");
            file_put_contents($work . '/native/target/pam-native-engine-version', "0.0.1\n");
        }
    }
    if ($options['keystore'] ?? false) {
        mkdir($work . '/secrets', 0755);
        file_put_contents($work . '/secrets/release.jks', "stub\n");
        file_put_contents($work . '/secrets/ExportOptions.plist', "<plist/>\n");
    }
    // The application.
    $source = $repository . '/examples/' . ($example === 'community-plugin-host' ? 'showcase' : $example);
    parity_copy($source, $work . '/app');
    if (array_key_exists('manifest', $options)) {
        file_put_contents($work . '/app/pam-native.json', $options['manifest']);
    }
    if ($example === 'community-plugin') {
        return;
    }
    @mkdir($work . '/app/vendor/composer', 0755, true);
    file_put_contents($work . '/app/vendor/autoload.php', $options['autoload'] ?? "<?php\n");
    if ($options['sdkVendor'] ?? false) {
        // The SDK package as Composer installs it: PHP runtime code plus host
        // material the bundle leaves out.
        foreach ([
            'composer.json' => "{}\n", 'LICENSE' => "MIT\n", 'README.md' => "# SDK\n", 'Cargo.toml' => "[workspace]\n",
            'packages/native/src/App.php' => "<?php\n", 'packages/native/src/Tooling/TvAudit.php' => "<?php\n",
            'packages/native/cli/Application.php' => "<?php\n", 'packages/native/bin/pam-native' => "#!/usr/bin/env php\n",
            // A path-repository install (packages/native as the package root).
            'cli/Project/Bundle.php' => "<?php\n", 'tests/cli/parity.php' => "<?php\n", 'src/Root.php' => "<?php\n",
            'packages/native/tests/Unit.php' => "<?php\n", 'packages/web/src/Compiler.php' => "<?php\n",
            'engine/src/engine.c' => "int engine;\n", 'engine/include/pam_native_keys.h' => "#define PAM_KEY 1\n",
            'android/app/build.gradle.kts' => "plugins {}\n", 'crates/x/src/lib.rs' => "\n", 'runtime/build.sh' => "#!/bin/sh\n",
        ] as $path => $contents) {
            @mkdir(dirname($work . '/app/vendor/pushinbr/pam-native/' . $path), 0755, true);
            file_put_contents($work . '/app/vendor/pushinbr/pam-native/' . $path, $contents);
        }
        foreach (['src/Lottie.php' => "<?php\n", 'android/Lottie.kt' => "class Lottie\n", 'composer.lock' => "{}\n", 'docs/a.md' => "# a\n", 'engine/Native.php' => "<?php\n"] as $path => $contents) {
            @mkdir(dirname($work . '/app/vendor/pushinbr/pam-native-lottie/' . $path), 0755, true);
            file_put_contents($work . '/app/vendor/pushinbr/pam-native-lottie/' . $path, $contents);
        }
    }
    parity_copy($repository . '/examples/community-plugin', $work . '/app/vendor/pam-community/example-plugin');
    if (array_key_exists('plugin', $options)) {
        file_put_contents($work . '/app/vendor/pam-community/example-plugin/pam-native.plugin.json', $options['plugin']);
    }
    $installed = array_key_exists('installed', $options) ? $options['installed'] : parity_installed($options['pluginVersion'] ?? '0.1.0', $example === 'showcase' || $example === 'community-plugin-host');
    if ($installed !== null) {
        file_put_contents($work . '/app/vendor/composer/installed.json', $installed);
    }
    if (array_key_exists('lock', $options)) {
        @unlink($work . '/app/composer.lock');
        if ($options['lock'] !== null) {
            file_put_contents($work . '/app/composer.lock', $options['lock']);
        }
    } elseif (!is_file($work . '/app/composer.lock') || $example === 'tv') {
        file_put_contents($work . '/app/composer.lock', '{"packages":[{"name":"pam-community/example-plugin","version":"0.1.0"}]}');
    }
    if ($options['firebase'] ?? false) {
        file_put_contents($work . '/app/google-services.json', "{}\n");
    }
    foreach ($options['files'] ?? [] as $path => $contents) {
        if ($contents === null) {
            @unlink($work . '/' . $path);
            continue;
        }
        @mkdir(dirname($work . '/' . $path), 0755, true);
        file_put_contents($work . '/' . $path, $contents);
    }
    $routes = $options['routes'] ?? false;
    if ($routes !== false) {
        file_put_contents($work . '/app/routes.php', "<?php\n// routes\n");
        @mkdir($work . '/app/vendor/bin', 0755, true);
        if ($routes !== 'missing') {
            file_put_contents($work . '/app/vendor/bin/pam-native-routes', $routes === 'fail'
                ? "<?php\necho \"compiling\\n\";\nfwrite(STDERR, \"routes.php:3 unknown screen\\n\");\nexit(3);\n"
                : "<?php\n\$manifest = substr(\$argv[4], strlen('--manifest='));\n@mkdir(dirname(\$manifest), 0755, true);\n"
                . "file_put_contents(\$manifest, json_encode(['version' => 1, 'routes' => [\n"
                . "  ['name' => 'home', 'path' => '/', 'linkable' => true],\n"
                . "  ['name' => 'chat', 'path' => '/chat/{id}', 'linkable' => true, 'aliases' => ['/c/{id}', '/settings']],\n"
                . "  ['name' => 'slug', 'path' => '/{slug}', 'linkable' => true],\n"
                . "  ['name' => 'hidden', 'path' => '/hidden', 'linkable' => false],\n"
                . "  ['name' => 'modal'],\n"
                . "]]));\nfile_put_contents(dirname(\$manifest) . '/compiler-arguments.txt', implode(\"\\n\", array_filter(array_slice(\$argv, 1), static fn (\$a) => !str_starts_with(\$a, '--deps='))));\n");
        }
    }
    if (isset($options['readonly'])) {
        @mkdir($work . '/' . $options['readonly'], 0755, true);
        chmod($work . '/' . $options['readonly'], 0555);
    }
    if (isset($options['custom'])) {
        $options['custom']($work);
    }
}

/** @return array<string, string> stub tool => shell behaviour */
function parity_default_tools(): array
{
    return [
        'java' => "printf 'openjdk version \"17.0.12\" 2024-07-16\\nOpenJDK Runtime Environment\\n' >&2",
        'cargo' => "printf 'cargo 1.90.0 (stub)\\n'",
        'rustc' => "printf 'rustc 1.90.0 (stub 2025-09-14)\\n'",
        'rustup' => "printf 'aarch64-linux-android\\nx86_64-linux-android\\naarch64-apple-ios\\n'",
        'xcodebuild' => "printf 'xcode-select: error: tool requires Xcode\\n' >&2; exit 1",
        'xcrun' => "printf 'xcrun: error: unable to find utility \"simctl\"\\n' >&2; exit 72",
        'tar' => 'PATH=/usr/bin:/bin exec /usr/bin/tar "$@"',
    ];
}

function parity_copy(string $source, string $destination, array $skip = ['vendor', 'dist', 'node_modules']): void
{
    if (is_dir($source)) {
        @mkdir($destination, 0755, true);
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && !in_array($entry, $skip, true)) {
                parity_copy($source . '/' . $entry, $destination . '/' . $entry, $skip);
            }
        }
        return;
    }
    copy($source, $destination);
    chmod($destination, fileperms($source) & 0777);
}

function parity_installed(string $pluginVersion, bool $plugin): string
{
    $packages = [['name' => 'pushinbr/pam-native', 'version' => '1.0.0', 'install-path' => '../pushinbr/pam-native', 'extra' => ['branch-alias' => []]]];
    if ($plugin) {
        array_unshift($packages, [
            'name' => 'pam-community/example-plugin',
            'version' => $pluginVersion,
            'version_normalized' => '0.1.0.0',
            'type' => 'pam-native-plugin',
            'install-path' => '../pam-community/example-plugin',
            'require' => ['php' => '^8.5', 'pushinbr/pam-native' => '^1.0'],
            'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']],
        ]);
    }

    return json_encode(['packages' => $packages, 'dev' => true, 'dev-package-names' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

function parity_catalog(array $changes = []): string
{
    $catalog = array_replace([
        'schemaVersion' => 1,
        'default' => '8.5',
        'channels' => ['8.5' => '8.5.12-r1'],
        'releases' => [
            '8.4.27-r1' => [
                'phpVersion' => '8.4.27', 'runtimeRevision' => 1, 'sourceUrl' => 'https://www.php.net/distributions/php-8.4.27.tar.xz',
                'sourceSha256' => str_repeat('d', 64), 'androidApi' => 26, 'ndkVersion' => '27.1.12297006',
                'extensions' => ['ctype', 'filter'],
            ],
            '8.5.12-r1' => [
                'phpVersion' => '8.5.12', 'runtimeRevision' => 2, 'sourceUrl' => 'https://www.php.net/distributions/php-8.5.12.tar.xz',
                'sourceSha256' => str_repeat('0', 64), 'androidApi' => 26, 'ndkVersion' => '27.1.12297006', 'iosMinimumVersion' => '15.0',
                'extensions' => ['ctype', 'filter', 'opcache', 'uri'],
            ],
        ],
    ], $changes);

    return json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

/** The showcase manifest with `$changes` merged in and `$remove` keys removed. */
function parity_manifest(array $changes = [], array $remove = []): string
{
    $manifest = array_replace_recursive([
        'version' => 1,
        'applicationId' => 'dev.pam.showcase',
        'name' => 'Pam Native Showcase',
        'entry' => 'index.php',
        'runtime' => ['php' => '8.5', 'channel' => 'stable'],
        'android' => ['minSdk' => 26, 'targetSdk' => 36],
        'modules' => [],
        'views' => [],
    ], $changes);
    foreach ($remove as $key) {
        unset($manifest[$key]);
    }

    return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function parity_authority_manifest(): string
{
    return parity_manifest([
        'android' => [
            'permissions' => ['android.permission.INTERNET', 'android.permission.CAMERA', 'android.permission.QUERY_ALL_PACKAGES', 'android.permission.VIBRATE', 'android.permission.ACCESS_FINE_LOCATION'],
            'deepLinks' => [['scheme' => 'showcase'], ['scheme' => 'https', 'host' => 'pam.example', 'pathPrefix' => '/a', 'autoVerify' => true]],
            'shareTargets' => ['text/plain', 'image/*'],
        ],
        'plugins' => ['share' => ['accept' => ['text/plain', 'video/*'], 'multiple' => ['video/*']]],
    ]);
}

function parity_authority_plugin(): string
{
    return parity_plugin([
        'android' => [
            'permissions' => ['android.permission.READ_CONTACTS', 'android.permission.POST_NOTIFICATIONS', 'android.permission.SYSTEM_ALERT_WINDOW'],
            'repositories' => ['https://jitpack.io', 'https://maven.example.com/releases'],
            'dependencies' => ['com.example:a:1.+', 'com.example:b:latest.release', 'com.example:c:1.0-SNAPSHOT', 'com.example:d:2.0.0'],
        ],
        'ios' => [
            'usageDescriptions' => ['NSCameraUsageDescription' => 'Scan', 'NSUserTrackingUsageDescription' => 'Used to measure campaign attribution', 'NSMotionUsageDescription' => 'Counts steps while you walk around'],
            'entitlements' => 'android/src/main/kotlin',
            'swiftPackages' => [
                ['url' => 'https://github.com/a/b.git', 'requirement' => ['kind' => 3, 'value' => 'main'], 'products' => ['B']],
                ['url' => 'https://github.com/a/c.git', 'requirement' => ['kind' => 2, 'value' => '1.0.0'], 'products' => ['C']],
                ['url' => 'https://github.com/a/d.git', 'requirement' => ['kind' => 1, 'value' => '1.0.0'], 'products' => ['D']],
                ['url' => 'https://github.com/a/e.git', 'requirement' => ['kind' => 5, 'value' => '1.0.0'], 'products' => ['E']],
            ],
            'extensions' => [
                ['kind' => 3, 'name' => 'Notifications', 'bundleSuffix' => 'notifications', 'sourceDirs' => ['android/src']],
                ['kind' => 1, 'name' => 'Share', 'bundleSuffix' => 'share', 'sourceDirs' => ['android/src']],
            ],
        ],
        'share' => ['configKey' => 'share'],
    ]);
}

/** The community plugin descriptor with `$changes` merged in. */
function parity_plugin(array $changes = [], array $remove = []): string
{
    $plugin = array_replace_recursive([
        '$schema' => 'https://pam.dev/schemas/pam-native-plugin.v1.schema.json',
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '1.0.0', 'maximumExclusive' => '2.0.0'],
        'php' => ['provider' => 'PamCommunity\\Example\\ExamplePluginProvider'],
        'android' => ['namespace' => 'dev.pam.community.example', 'minSdk' => 26, 'sourceDirs' => ['android/src/main/kotlin']],
        'modules' => [['name' => 'community.echo', 'class' => 'dev.pam.community.example.EchoModule']],
        'views' => [['name' => 'community.badge', 'class' => 'dev.pam.community.example.BadgeViewFactory']],
    ], $changes);
    foreach ($remove as $key) {
        unset($plugin[$key]);
    }

    return json_encode($plugin, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

/** @return list<string> */
function parity_broken_manifests(): array
{
    $m = parity_manifest(...);
    $valid = $m();

    return [
        // Malformed JSON.
        '', ' ', '{', '{"version":1', '[', 'null', 'true', '1', '"text"', '{"version":1,}', '{"version":1 "name":"x"}',
        '{"version":01}', '{"version":1e}', '{"version":-}', '{"version":1.}', '{"version":.5}', '{"version":"\\x"}',
        "{\"name\":\"a\tb\"}", '{"name":"\\ud800"}', '{"name":"\\udc00"}', '{"name":"\\ud83d\\u0041"}', '{"name":"\\u12"}',
        "{\"name\":\"\xff\"}", "\xEF\xBB\xBF" . $valid, '// comment' . "\n" . $valid, $valid . 'x', $valid . "\n\n  ", $valid . '{}',
        "{\n  \"version\": 1,\n  \"version\": 1\n}", '{"version":1,"applicationId":"a.b","name":"n","entry":"index.php","entry":"x"}',
        '{"version":true}', '{"version":"1"}', '{"version":1.0}', '{"version":-1}', '{"version":4294967296}', '{"version":18446744073709551616}',
        '{"version":null}', '{"version":[]}', '{"version":{}}', '{"version":1e3}', '{"version":-0}', '{"version":99999999999999999999999}',
        '{"version":1,"applicationId":7}', '{"version":1,"applicationId":"a.b","name":"n","entry":3}',
        '{"version":2,"applicationId":"a.b","name":"n","entry":"index.php"}', '{"version":1,"applicationId":"ab","name":"n","entry":"index.php"}',
        '{"version":1,"applicationId":"a.b"}', '{"version":1,"applicationId":"a.b","name":"n"}', '{}', '[1]', '[1,"a.b","n","index.php"]',
        '[null,1,"a.b","n","index.php"]', '[null,1,"dev.pam.showcase","n","index.php",{"php":"8.5"},1,"1",["android"]]',
        $m(['unknown' => 1]), $m(['android' => ['unknown' => true]]), $m(['android' => ['tv' => ['x' => 1]]]), $m(['ios' => ['minimumVersion' => 15]]),
        $m(['targets' => ['android', 'tv']]), $m(['targets' => 'android']), $m(['targets' => [1]]), $m(['targets' => [['android' => 1]]]),
        $m(['devErrorOverlay' => 'sometimes']), $m(['devErrorOverlay' => 1]), $m(['devErrorOverlay' => 'always']), $m(['devErrorOverlay' => false]),
        $m(['devErrorOverlay' => null]), $m(['devErrorOverlay' => "tab\there"]),
        $m(['runtime' => ['php' => '8.3']]), $m(['runtime' => ['channel' => 'beta']]), $m(['runtime' => ['php' => 8.5]]), $m(['runtime' => []]),
        $m(['runtime' => null]), $m(['runtime' => ['php' => '8.5', 'extra' => 1]]),
        $m(['applicationId' => 'dev.pam.9showcase']), $m(['applicationId' => 'dev..pam']),
        $m(['name' => '   ']), $m(['name' => str_repeat('é', 81)]), $m(['name' => str_repeat('é', 80)]),
        $m(['versionCode' => 0]), $m(['versionName' => '']), $m(['versionName' => "1\n0"]), $m(['versionName' => str_repeat('x', 65)]),
        $m(['android' => ['minSdk' => 23]]), $m(['android' => ['minSdk' => 30, 'targetSdk' => 29]]), $m(['android' => ['targetSdk' => 37]]),
        $m(['android' => ['minSdk' => -1]]), $m(['android' => ['minSdk' => 26.5]]),
        $m(['ios' => ['minimumVersion' => '14.0']]), $m(['ios' => ['minimumVersion' => '15']]), $m(['ios' => ['minimumVersion' => '15.0.1']]),
        $m(['ios' => ['minimumVersion' => '+16.+0']]), $m(['ios' => ['minimumVersion' => '16.a']]),
        $m(['entry' => '../index.php']), $m(['entry' => '/etc/passwd']), $m(['entry' => './index.php']), $m(['entry' => 'missing.php']),
        $m(['entry' => 'src']), $m(['entry' => '']), $m(['entry' => 'src/./Gallery.php']),
        $m(['modules' => [['name' => 'Bad Name', 'class' => 'a.B']]]), $m(['modules' => [['name' => 'ok', 'class' => 'NoPackage']]]),
        $m(['modules' => [['name' => 'ok', 'class' => 'a.B'], ['name' => 'ok', 'class' => 'a.C']]]), $m(['modules' => [['name' => 'ok']]]),
        $m(['modules' => [['name' => 'ok', 'class' => 'a.B', 'iosClass' => 'X', 'extra' => 1]]]),
        $m(['views' => [['name' => 'v', 'class' => '1.B']]]), $m(['views' => [['name' => 'v', 'class' => 'a.B'], ['name' => 'v', 'class' => 'a.B']]]),
        $m(['views' => [['name' => '', 'class' => 'a.B']]]), $m(['modules' => [['name' => 'community.echo', 'class' => 'a.B']]]),
        $m(['views' => [['name' => 'community.badge', 'class' => 'a.B']]]),
        $m(['android' => ['permissions' => ['CAMERA']]]), $m(['android' => ['permissions' => ['android.permission.CAM ERA']]]),
        $m(['android' => ['deepLinks' => [['scheme' => '1x']]]]), $m(['android' => ['deepLinks' => [['scheme' => 'x', 'host' => '-a.b']]]]),
        $m(['android' => ['deepLinks' => [['scheme' => 'x', 'pathPrefix' => 'relative']]]]), $m(['android' => ['deepLinks' => [['scheme' => 'x', 'autoVerify' => true]]]]),
        $m(['android' => ['deepLinks' => [['scheme' => 'https', 'host' => 'a.b', 'pathPrefix' => '/a<b']]]]), $m(['android' => ['deepLinks' => [['host' => 'a.b']]]]),
        $m(['android' => ['shareTargets' => ['text']]]), $m(['android' => ['shareTargets' => ['text/*', '*/plain']]]), $m(['android' => ['shareTargets' => ['image/*', 'Image/PNG']]]),
        $m(['android' => ['orientations' => ['portrait', 'portrait']]]), $m(['android' => ['orientations' => ['sideways']]]),
        $m(['android' => ['queries' => ['packages' => ['com.whatsapp', 'bad']]]]), $m(['android' => ['queries' => ['intents' => [['action' => 'android.intent.action.VIEW', 'scheme' => '-']]]]]),
        $m(['android' => ['queries' => ['intents' => [['action' => 'android.intent.action.VIEW', 'mimeType' => 'x']]]]]), $m(['android' => ['queries' => ['packages' => array_fill(0, 65, 'a.b')]]]),
        $m(['android' => ['queries' => ['intents' => [['action' => 'VIEW']]]]]),
        $m(['android' => ['debugApplicationIdSuffix' => 'qa']]), $m(['android' => ['debugApplicationIdSuffix' => '.9qa']]),
        $m(['android' => ['debugApplicationIdSuffix' => '.qa', 'benchmarkApplicationIdSuffix' => '.qa']]), $m(['android' => ['benchmarkApplicationIdSuffix' => '.bench']]),
        $m(['android' => ['icon' => ['foreground' => 'icon.svg']]]), $m(['android' => ['icon' => ['foreground' => 'icon.png', 'background' => 'red']]]),
        $m(['android' => ['icon' => ['foreground' => 'icon.PNG', 'background' => '#abc', 'monochrome' => '../m.png']]]), $m(['android' => ['icon' => ['background' => '#fff']]]),
        $m(['ios' => ['icon' => 'icon.webp']]), $m(['ios' => ['icon' => 'Icon.PNG']]),
        $m(['ios' => ['bundleIdentifier' => 'dev_pam.app']]), $m(['ios' => ['bundleIdentifier' => 'dev.pam-app']]),
        $m(['ios' => ['usageDescriptions' => ['NSCameraUsageDescription' => ' ']]]), $m(['ios' => ['usageDescriptions' => ['CameraUsageDescription' => 'x']]]),
        $m(['ios' => ['usageDescriptions' => ['NSCameraUsageDescription' => 'Scan', 'NSAppleMusicUsageDescription' => 3]]]),
        $m(['ios' => ['orientations' => ['landscapeLeft', 'landscapeLeft']]]), $m(['ios' => ['developmentRegion' => 'portuguese']]), $m(['ios' => ['developmentRegion' => 'pt-BR']]),
        $m(['ios' => ['localizations' => ['pt-BR', 'PT-br']]]), $m(['ios' => ['localizations' => ['es-419', 'zh-Hans', 'x']]]),
        $m(['ios' => ['urlSchemes' => ['https']]]), $m(['ios' => ['urlSchemes' => ['pam-native-dev']]]), $m(['ios' => ['urlSchemes' => ['app', 'APP']]]),
        $m(['ios' => ['associatedDomains' => ['applinks:example.com', 'applinks:*.example.com']]]), $m(['ios' => ['associatedDomains' => ['webcredentials:example.com']]]),
        $m(['ios' => ['associatedDomains' => ['applinks:' . str_repeat('a', 64) . '.com']]]), $m(['ios' => ['associatedDomains' => ['applinks:a-.com']]]),
        $m(['linking' => ['openSchemes' => ['otpauth', 'whatsapp']]]), $m(['linking' => ['openSchemes' => ['OTP']]]), $m(['linking' => ['openSchemes' => ['javascript']]]),
        $m(['linking' => ['openSchemes' => ['tel']]]), $m(['linking' => ['openSchemes' => ['x', 'x']]]),
        $m(['theme' => ['tokens' => 'missing.css']]), $m(['theme' => ['tokens' => 'index.php']]), $m(['theme' => ['tokens' => '../x.css']]),
        $m(['appearance' => ['light' => ['background' => 'white']]]), $m(['appearance' => ['dark' => ['statusBar' => '#12345']]]),
        $m(['appearance' => ['splash' => ['size' => 10]]]), $m(['appearance' => ['splash' => ['size' => 260, 'android12Icon' => 'appIcon']]]),
        $m(['appearance' => ['splash' => ['size' => 260]]]), $m(['appearance' => ['splash' => ['darkLogo' => 'd.png']]]),
        $m(['appearance' => ['splash' => ['logo' => 'l.png', 'darkLogo' => 'd.webp']]]), $m(['appearance' => ['splash' => ['logo' => 'l.gif']]]),
        $m(['appearance' => ['defaultMode' => 'auto']]), $m(['appearance' => ['firstFrame' => 'window', 'legacyStartingWindow' => 'none']]),
        $m(['appearance' => ['splash' => ['android12Icon' => 'AppIcon']]]),
        $m(['web' => ['icon' => 7]]), $m(['web' => ['tv' => ['overscan' => 'yes']]]),
        $m(['links' => ['schemes' => ['x'], 'extra' => 1]]), $m(['routes' => ['file' => 'routes.php', 'bogus' => 1]]),
        $m(['plugins' => ['share' => ['accept' => ['text/plain']]]]), $m(['plugins' => ['other' => true]]), $m(['plugins' => []]),
        $m(['plugins' => 'none']), $m(['modules' => null]),
        '{"version": 1, "applicationId": "dev.pam.showcase", "name": "\u00e9\u20ac\ud83d\ude00", "entry": "index.php", "android": {"minSdk": 1e1}}',
        '{"version": 1, "applicationId": "dev.pam.showcase", "name": "x", "entry": "index.php", "android": {"minSdk": 26, "targetSdk": 36, "minSdk": 27}}',
        "{\"version\":1,\"applicationId\":\"dev.pam.showcase\",\"name\":\"x\",\"entry\":\"index.php\",\"ios\":{\"usageDescriptions\":{\"NSCameraUsageDescription\":\"a\",\"NSCameraUsageDescription\":\" \"}}}",
        str_repeat('[', 200) . str_repeat(']', 200), '{"plugins":{"a":' . str_repeat('[', 130) . str_repeat(']', 130) . '}}',
        '{"version":1,"applicationId":"dev.pam.showcase","name":"x","entry":"index.php","plugins":{"a":' . str_repeat('[', 126) . str_repeat(']', 126) . '}}',
    ];
}

/** @return list<string> */
function parity_broken_plugins(): array
{
    $p = parity_plugin(...);

    return [
        '', '{', 'null', "\xff", $p(['unknown' => 1]), $p(['version' => 2]), $p(['protocol' => 2]), $p([], ['pamNative']), $p([], ['protocol']),
        $p(['pamNative' => ['minimum' => '1.0']]), $p(['pamNative' => ['minimum' => 'v1.0.0']]), $p(['pamNative' => ['minimum' => '2.0.0']]),
        $p(['pamNative' => ['minimum' => '1.1.0', 'maximumExclusive' => '1.2.0']]), $p(['pamNative' => ['maximumExclusive' => '2.0.0-beta+x']]),
        $p(['pamNative' => ['minimum' => '1.0.0-rc.1']]), $p(['pamNative' => ['extra' => 1]]),
        $p(['capabilities' => ['required' => ['wire.binary.v1', 'runtime.modules.v1']]]), $p(['capabilities' => ['required' => ['future.thing.v9']]]),
        $p(['capabilities' => ['required' => ['Bad']]]), $p(['capabilities' => ['optional' => ['a.b', 'a.b']]]), $p(['capabilities' => ['optional' => ['.a.b']]]),
        $p(['capabilities' => ['optional' => ['a.b.c.d.e.f.g.h.i']]]), $p(['capabilities' => ['optional' => ['nodots']]]),
        $p(['php' => ['provider' => '\\Leading\\Slash']]), $p(['php' => ['provider' => 'Bad-Name']]), $p(['php' => ['components' => 'src/Components']]),
        $p(['android' => ['minSdk' => 23]]), $p(['android' => ['minSdk' => 27]]), $p(['android' => ['namespace' => 'nodot']]),
        $p(['android' => ['permissions' => ['android.permission.camera']]]), $p(['android' => ['permissions' => ['android.permission.hardware.CAMERA']]]),
        $p(['android' => ['repositories' => ['http://maven.example.com']]]), $p(['android' => ['dependencies' => ['com.example:lib']]]),
        $p(['android' => ['dependencies' => ['com.example:lib:1.0:aar:extra']]]), $p(['android' => ['sourceDirs' => ['../escape']]]),
        $p(['android' => ['sourceDirs' => ['missing']]]), $p(['android' => ['manifest' => 'android/src/main/kotlin', 'consumerRules' => 'missing.pro']]),
        $p(['android' => ['localAars' => ['/abs.aar']]]), $p(['android' => ['jniLibDirs' => ['./android']]]),
        $p(['ios' => ['minimumVersion' => '16.0']]), $p(['ios' => ['minimumVersion' => 'sixteen']]), $p(['ios' => ['sourceDirs' => ['composer.json']]]),
        $p(['ios' => ['sourceDirs' => ['android']]]), $p(['ios' => ['swiftPackages' => [['url' => 'http://x.git', 'requirement' => ['kind' => 1, 'value' => '1'], 'products' => ['X']]]]]),
        $p(['ios' => ['swiftPackages' => [['url' => 'https://x.git', 'requirement' => ['kind' => 6, 'value' => '1'], 'products' => ['X']]]]]),
        $p(['ios' => ['swiftPackages' => [['url' => 'https://x.git', 'requirement' => ['kind' => 0, 'value' => '1'], 'products' => ['X']]]]]),
        $p(['ios' => ['swiftPackages' => [['url' => 'https://x.git', 'requirement' => ['kind' => 256, 'value' => '1'], 'products' => ['X']]]]]),
        $p(['ios' => ['swiftPackages' => [['url' => 'https://x.git', 'requirement' => ['kind' => '1', 'value' => '1'], 'products' => ['X']]]]]),
        $p(['ios' => ['swiftPackages' => [['url' => 'https://x.git', 'requirement' => ['kind' => 1, 'value' => ''], 'products' => ['X']]]]]),
        $p(['ios' => ['swiftPackages' => [['url' => 'https://x.git', 'requirement' => ['kind' => 1, 'value' => '1'], 'products' => []]]]]),
        $p(['ios' => ['swiftPackages' => [['url' => 'https://x.git', 'requirement' => ['kind' => 1, 'value' => '1']]]]]),
        $p(['ios' => ['swiftPackages' => [['url' => 'https://x.git', 'requirement' => ['kind' => 1, 'value' => '1'], 'products' => ['X']], ['url' => 'https://x.git', 'requirement' => ['kind' => 1, 'value' => '1'], 'products' => ['X']]]]]),
        $p(['ios' => ['frameworks' => ['UIKit', '1Bad']]]), $p(['ios' => ['usageDescriptions' => ['NSCameraUsageDescription' => '']]]),
        $p(['ios' => ['extensions' => [['kind' => 9, 'name' => 'E', 'bundleSuffix' => 'e', 'sourceDirs' => ['android']]]]]),
        $p(['ios' => ['extensions' => [['kind' => 1, 'name' => 'E', 'bundleSuffix' => 'E', 'sourceDirs' => ['android']]]]]),
        $p(['ios' => ['extensions' => [['kind' => 1, 'name' => 'E', 'bundleSuffix' => 'e', 'sourceDirs' => []]]]]),
        $p(['ios' => ['extensions' => [['kind' => 1, 'name' => 'E', 'bundleSuffix' => 'e', 'sourceDirs' => ['android']], ['kind' => 2, 'name' => 'E', 'bundleSuffix' => 'f', 'sourceDirs' => ['android']]]]]),
        $p(['ios' => ['extensions' => [['kind' => 1, 'name' => 'E', 'bundleSuffix' => 'e', 'sourceDirs' => ['composer.json']]]]]),
        $p(['idl' => 'missing.idl']), $p(['idl' => 'android']), $p(['idl' => 'composer.json']),
        $p(['modules' => [['name' => 'Bad', 'class' => 'a.B']]]), $p(['modules' => [['name' => 'ok', 'class' => 'B']]]),
        $p(['views' => [['name' => 'ok', 'class' => 'a.B', 'iosClass' => '1Bad']]]), $p(['modules' => [['name' => 'community.echo', 'class' => 'a.B'], ['name' => 'community.echo', 'class' => 'a.C']]]),
        $p(['share' => ['configKey' => 'Share']]), $p(['share' => ['configKey' => 'share', 'accept' => []]]), $p(['share' => ['configKey' => 'share', 'accept' => ['TEXT/plain']]]),
        $p(['share' => ['configKey' => 'share', 'accept' => ['text/plain', 'text/plain']]]), $p(['share' => ['configKey' => 'share', 'multiple' => ['image/*']]]),
        $p(['share' => ['configKey' => 'share', 'multiple' => 'yes']]), $p(['share' => ['configKey' => 'share', 'accept' => ['image/*'], 'multiple' => ['image/*']]]),
        $p(['share' => ['accept' => ['image/*']]]), $p(['share' => ['configKey' => 'share', 'extra' => 1]]),
    ];
}

/** @return list<string|null> */
function parity_broken_installed(): array
{
    $plugin = static fn (array $changes = []): array => array_replace([
        'name' => 'pam-community/example-plugin', 'version' => '0.1.0', 'install-path' => '../pam-community/example-plugin',
        'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']],
    ], $changes);
    $encode = static fn (array $packages, bool $list = false): string => json_encode($list ? $packages : ['packages' => $packages], JSON_UNESCAPED_SLASHES);

    return [
        '', '{', '{}', '[]', 'null', '{"packages": null}', '{"packages": {}}', '{"packages": [1]}', '[{"version": "1"}]',
        $encode([$plugin()], true), $encode([$plugin(['install-path' => null])]), $encode([$plugin(['name' => 'Bad/Name'])]),
        $encode([$plugin(['install-path' => '/abs'])]), $encode([$plugin(['install-path' => ''])]), $encode([$plugin(['install-path' => '../../..'])]),
        $encode([$plugin(['install-path' => '../missing'])]), $encode([$plugin(['install-path' => 'installed.json'])]),
        $encode([$plugin(['extra' => ['pam-native' => ['plugin' => '../composer/installed.json']]])]),
        $encode([$plugin(['extra' => ['pam-native' => ['plugin' => 'missing.json']]])]), $encode([$plugin(['extra' => ['pam-native' => ['plugin' => 'src']]])]),
        $encode([$plugin(['extra' => ['pam-native' => []]])]), $encode([$plugin(['extra' => ['pam-native' => null]])]), $encode([$plugin(['extra' => ['pam-native' => 'x']])]),
        $encode([$plugin(['extra' => []])]), $encode([$plugin(['extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json', 'other' => 1]]])]),
        $encode([$plugin(['require' => ['pushinbr/pam-native-camera' => '^1', 'pushinbr/pam-native-maps' => '^1', 'pushinbr/pam-native' => '^1']])]),
        $encode([$plugin(['require' => ['php' => 8]])]), $encode([$plugin(['version' => 5])]),
        $encode([$plugin(), ['name' => 'pushinbr/pam-native', 'version' => '1.54.16']]), $encode([$plugin(), ['name' => 'pushinbr/pam-native', 'version' => 'v1.5.0']]),
        $encode([$plugin(), ['name' => 'pushinbr/pam-native', 'version' => 'dev-main']]), $encode([$plugin(), ['name' => 'pushinbr/pam-native', 'version' => '1.x-dev']]),
        $encode([$plugin(), ['name' => 'pushinbr/pam-native', 'version' => 'latest']]), $encode([$plugin(), ['name' => 'pushinbr/pam-native']]),
        $encode([$plugin(), $plugin(['name' => 'pam-community/another'])]),
        $encode([$plugin(['name' => 'zzz/plugin']), $plugin(['name' => 'aaa/plugin', 'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']]])]),
        $encode([['name' => 'other/package', 'version' => '1.0.0', 'unknown-key' => true], $plugin()]),
    ];
}

/** @return list<string> */
function parity_broken_catalogs(): array
{
    $c = parity_catalog(...);

    return [
        '', '{"schemaVersion": 2, "default": "8.5", "channels": {}, "releases": {}}', '{"schemaVersion": 1, "default": "8.4", "channels": {"8.5": "x"}, "releases": {}}',
        '{"schemaVersion": 1, "default": "8.5", "channels": {"8.5": "missing"}, "releases": {}}', $c(['channels' => ['8.4' => '8.4.27-r1']]),
        $c(['unknown' => 1]), $c(['releases' => ['8.5.12-r1' => ['phpVersion' => '8.5.12']]]), '{"schemaVersion": 1}',
        $c(['channels' => ['8.5' => '8.5.12-r1', '8.6' => 'gone']]),
    ];
}

/** A minimal layout for safe-area-lint: stubs and the frame files. */
function parity_lint_layout(string $work, array $frames): void
{
    foreach (['bin', 'home', 'tmp', 'frames'] as $directory) {
        mkdir($work . '/' . $directory, 0755, true);
    }
    foreach (PARITY_TOOLS as $tool) {
        file_put_contents($work . '/bin/' . $tool, "#!/bin/sh\nprintf '%s\\n' \"\${0##*/} \$*\" >> \"\$PAM_STUB_LOG\"\nexit 1\n");
        chmod($work . '/bin/' . $tool, 0755);
    }
    foreach ($frames as $name => $frame) {
        file_put_contents($work . '/frames/' . $name, $frame);
    }
    file_put_contents($work . '/frames/empty.bin', '');
    file_put_contents($work . '/frames/garbage.bin', "PAMT\x01garbage");
}

/** Column > [View flex 1, Button height 48 testId "send"], the Rust lint test frame. */
function parity_lint_frame(): array
{
    return ['0.bin' => parity_lint_test_frame()];
}

/**
 * Frames of every golden engine script and of 40 seeded random scripts, with
 * the viewport, insets and surface policy each script first sets.
 *
 * @return array<string, array{0: array<string, string>, 1: array{viewport: string, insets: list<string>, policy: string}}>
 */
function parity_lint_corpus(string $repository): array
{
    static $corpus = null;
    if ($corpus !== null) {
        return $corpus;
    }
    $scripts = [];
    foreach (glob($repository . '/engine/tests/golden/captured/*.script') ?: [] as $path) {
        $scripts[basename($path, '.script')] = (string) file_get_contents($path);
    }
    for ($seed = 1; $seed <= 40; $seed++) {
        $scripts['random-' . $seed] = (string) shell_exec('python3 ' . escapeshellarg($repository . '/engine/tests/golden/gen_random.py') . ' ' . $seed);
    }
    $scripts['lint-test'] = 'commit ' . bin2hex(parity_lint_test_frame()) . "\n";
    $corpus = [];
    $policies = ['in-window', 'system', 'edge-to-edge'];
    foreach ($scripts as $name => $script) {
        $frames = [];
        $settings = ['viewport' => '360x780', 'insets' => [], 'policy' => 'edge-to-edge'];
        $seen = [];
        foreach (explode("\n", $script) as $line) {
            $fields = explode(' ', trim($line));
            switch ($fields[0]) {
                case 'commit':
                    $frames[count($frames) . '.bin'] = (string) hex2bin($fields[1] ?? '');
                    break;
                case 'viewport':
                    if (!isset($seen['viewport']) && isset($fields[2])) {
                        $settings['viewport'] = $fields[1] . 'x' . $fields[2];
                        $seen['viewport'] = true;
                    }
                    break;
                case 'insets':
                    if (count($settings['insets']) < 2 && isset($fields[4])) {
                        $settings['insets'][] = implode(',', array_slice($fields, 1, 4));
                    }
                    break;
                case 'policy':
                    if (!isset($seen['policy'])) {
                        $settings['policy'] = $policies[(int) ($fields[1] ?? 2)] ?? 'edge-to-edge';
                        $seen['policy'] = true;
                    }
                    break;
            }
        }
        if ($frames !== []) {
            if ($settings['insets'] === []) {
                $settings['insets'] = ['0,24,0,48'];
            }
            $corpus[$name] = [$frames, $settings];
        }
    }

    return $corpus;
}

/**
 * The Rust safe_area_lint test tree encoded with the PAM wire format:
 * Column(1, FlexGrow 1) > [View(2, FlexGrow 1), Button(3, Height 48, TestId "send")].
 */
function parity_lint_test_frame(): string
{
    $keys = (string) file_get_contents(dirname(__DIR__, 4) . '/engine/include/pam_native_keys.h');
    $code = static function (string $kind, string $name) use ($keys): int {
        preg_match('/PAM_' . $kind . '_' . $name . ' = (\d+),/', $keys, $match);
        return (int) ($match[1] ?? 0);
    };
    return parity_encode_tree(1, [
        [1, 0, 0, $code('KIND', 'COLUMN'), [[$code('PROP', 'FLEX_GROW'), 'float', 1.0]]],
        [2, 1, 0, $code('KIND', 'VIEW'), [[$code('PROP', 'FLEX_GROW'), 'float', 1.0]]],
        [3, 1, 1, $code('KIND', 'BUTTON'), [[$code('PROP', 'HEIGHT'), 'float', 48.0], [$code('PROP', 'TEST_ID'), 'string', 'send']]],
    ]);
}

/**
 * A PNT1 tree frame (protocol version 1, little endian).
 *
 * @param list<array{0: int, 1: int, 2: int, 3: int, 4: list<array{0: int, 1: string, 2: mixed}>}> $nodes
 */
function parity_encode_tree(int $root, array $nodes): string
{
    $frame = 'PNT1' . pack('vPV', 1, $root, count($nodes));
    usort($nodes, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
    foreach ($nodes as [$id, $parent, $index, $kind, $properties]) {
        usort($properties, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $frame .= pack('PPVCv', $id, $parent, $index, $kind, count($properties));
        foreach ($properties as [$key, $type, $value]) {
            $frame .= pack('v', $key) . match ($type) {
                'string' => "\x01" . pack('V', strlen($value)) . $value,
                'float' => "\x03" . pack('e', $value),
                'bool' => "\x04" . ($value ? "\x01" : "\x00"),
            };
        }
    }

    return $frame;
}

/** Builds the PHP CLI's pam-native-layout into `$cache` once per run. */
function parity_layout_cache(string $cache): string
{
    static $built = [];
    if (!isset($built[$cache])) {
        require_once dirname(__DIR__, 2) . '/cli/bootstrap.php';
        $previous = getenv('XDG_CACHE_HOME');
        putenv('XDG_CACHE_HOME=' . $cache);
        try {
            \Pam\Native\Cli\Project\LayoutHelper::path();
        } finally {
            putenv($previous === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $previous);
        }
        $built[$cache] = true;
    }

    return $cache;
}
