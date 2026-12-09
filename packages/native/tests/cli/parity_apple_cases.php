<?php

declare(strict_types=1);

/*
 * Stage 4.5 cases of the CLI parity harness: `ios:prepare` and
 * `tvos:prepare` (the generated Xcode project, plists, launch assets, icon
 * and plugin app extensions are compared byte for byte), the iOS runtime
 * and engine downloads, the iOS/tvOS build, run and package commands (which
 * stop at the macOS check on Linux), the simulator commands and the web TV
 * targets (`tizen:*`, `webos:*`, `web:build`).
 *
 * `plutil` is parity_plutil.php, `xcrun` answers like a booted simulator
 * (per-case overrides), `tizen` and `ares-*` record their arguments and write
 * the packages they name, and the web compiler is a recording stub.
 */

/** @param Closure $add (stage, name, setup, ...commands) */
function parity_apple_cases(Closure $add, Closure $layout, string $repository): void
{
    $run = static fn (string ...$args): array => ['args' => $args];
    $runIn = static fn (string $cwd, array $env, string ...$args): array => ['args' => $args, 'env' => $env, 'cwd' => $cwd];
    $step = static fn (Closure $change): array => ['step' => $change];
    // The SDK's iOS host, verified runtime slots and engines, plutil and a
    // booted simulator.
    $apple = static fn (array $options = [], array $xcrun = []): Closure => static function (string $work, array &$environment) use ($layout, $repository, $options, $xcrun): void {
        $custom = $options['custom'] ?? null;
        $slots = $options['slots'] ?? ['ios' => 'fresh', 'tvos' => 'fresh'];
        $options['custom'] = static function (string $work) use ($custom, $repository, $slots): void {
            parity_apple_home($work, $repository);
            foreach ($slots as $os => $engine) {
                parity_apple_slot($work . '/pam/runtime/' . $os . '/' . PARITY_RUNTIME, $os, $engine, $work);
            }
            if ($custom !== null) {
                $custom($work);
            }
        };
        $options['tools'] = ($options['tools'] ?? []) + ['xcrun' => parity_xcrun_stub($xcrun), 'curl' => parity_curl_stub()];
        unset($options['slots']);
        $setup = $layout($options);
        $setup($work, $environment);
    };
    $write = static fn (array $files): array => $step(static function (string $work) use ($files): void {
        foreach ($files as $path => $contents) {
            @mkdir(dirname($work . '/' . $path), 0755, true);
            file_put_contents($work . '/' . $path, $contents);
        }
    });

    // ios:prepare and tvos:prepare on the examples.
    $add('4.5', 'ios-prepare-showcase', $apple(), $run('ios:prepare'), $run('mobile', 'ios:prepare', '.'));
    $add('4.5', 'ios-prepare-tv', $apple(['example' => 'tv']), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-community-plugin', $apple(['example' => 'community-plugin-host']), $run('ios:prepare'));
    $add('4.5', 'tvos-prepare-showcase', $apple(), $run('tvos:prepare'), $run('tvos:prepare'));
    $add('4.5', 'tvos-prepare-tv', $apple(['example' => 'tv']), $run('tvos:prepare'), $run('ios:prepare'));
    $add('4.5', 'apple-prepare-options', $apple(), $run('ios:prepare', '.', 'x'), $run('tvos:prepare', 'missing'), $run('ios:prepare', "a\xff"));
    $add('4.5', 'ios-prepare-team', $apple(), $runIn('app', ['PAM_IOS_DEVELOPMENT_TEAM' => 'ABCDE12345'], 'ios:prepare'),
        $runIn('app', ['PAM_IOS_DEVELOPMENT_TEAM' => 'bad"team'], 'ios:prepare'));

    // App options: identifiers, links, privacy strings, orientations,
    // regions, appearance, launch logo, icon, Firebase and the error overlay.
    $features = parity_apple_manifest([
        'name' => 'Café Ação Ünïcødé',
        'ios' => [
            'bundleIdentifier' => 'dev.pam.showcase.ios', 'urlSchemes' => ['pamshowcase', 'pam-demo'], 'associatedDomains' => ['applinks:example.com', 'applinks:*.example.com'],
            'usageDescriptions' => ['NSCameraUsageDescription' => 'Scan codes', 'NSMicrophoneUsageDescription' => 'Record notes'],
            'orientations' => ['portrait', 'landscapeLeft'], 'developmentRegion' => 'pt-BR', 'localizations' => ['en', 'PT-br', 'es'], 'icon' => 'resources/icon.png',
        ],
        'linking' => ['openSchemes' => ['whatsapp', 'tg']],
        'appearance' => [
            'defaultMode' => 'dark', 'firstFrame' => 'window',
            'light' => ['background' => '#fafafa', 'splashBackground' => '#123'], 'dark' => ['background' => '#101820'],
            'splash' => ['logo' => 'resources/logo.png', 'darkLogo' => 'resources/logo-dark.png', 'size' => 120],
        ],
        'devErrorOverlay' => 'always',
    ]);
    $featureFiles = [
        'app/resources/icon.png' => parity_png(1024, 1024), 'app/resources/logo.png' => parity_png(360, 360), 'app/resources/logo-dark.png' => parity_png(150, 150),
        'app/GoogleService-Info.plist' => parity_plist(['BUNDLE_ID' => 'dev.pam.other', 'GCM_SENDER_ID' => '1']),
    ];
    $add('4.5', 'ios-prepare-features', $apple(['manifest' => $features, 'files' => $featureFiles]), $run('ios:prepare'), $run('tvos:prepare'), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-regions', $apple(['manifest' => parity_apple_manifest(['ios' => ['localizations' => ['pt-BR', 'EN', 'fr']], 'devErrorOverlay' => false])]),
        $run('ios:prepare'));
    $add('4.5', 'ios-prepare-all-orientations', $apple(['manifest' => parity_apple_manifest(['ios' => ['orientations' => ['portrait', 'portraitUpsideDown', 'landscapeLeft', 'landscapeRight'], 'developmentRegion' => 'es']])]),
        $run('ios:prepare'));
    $add('4.5', 'ios-prepare-firebase-match', $apple(['files' => ['app/.pam/GoogleService-Info.plist' => parity_plist(['BUNDLE_ID' => 'dev.pam.showcase'])]]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-firebase-unreadable', $apple(['files' => ['app/GoogleService-Info.plist' => "not a plist\n"]]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-webp-splash', $apple(['manifest' => parity_apple_manifest(['appearance' => ['splash' => ['logo' => 'resources/logo.webp']]]), 'files' => ['app/resources/logo.webp' => "RIFF\0\0\0\0WEBP"]]),
        $run('ios:prepare'));
    $add('4.5', 'ios-prepare-splash-scales', $apple(['manifest' => parity_apple_manifest(['appearance' => ['splash' => ['logo' => 'resources/logo.png', 'size' => 24]]]), 'files' => ['app/resources/logo.png' => "not a png"]]),
        $run('ios:prepare'), $write(['app/resources/logo.png' => parity_png(36, 10)]), $run('ios:prepare'), $write(['app/resources/logo.png' => parity_png(2000, 10)]), $run('ios:prepare'));
    foreach ([
        'webp' => ['resources/icon.webp', []],
        'missing' => ['resources/none.png', []],
        'size' => ['resources/icon.png', ['app/resources/icon.png' => parity_png(512, 1024)]],
        'not-png' => ['resources/icon.png', ['app/resources/icon.png' => str_repeat('x', 40)]],
        'parent' => ['../icon.png', []],
    ] as $name => [$icon, $files]) {
        $add('4.5', 'ios-prepare-icon-' . $name, $apple(['manifest' => parity_apple_manifest(['ios' => ['icon' => $icon]]), 'files' => $files]), $run('ios:prepare'));
    }
    $add('4.5', 'ios-prepare-icon-removed', $apple(['manifest' => parity_apple_manifest(['ios' => ['icon' => 'resources/icon.png']]), 'files' => ['app/resources/icon.png' => parity_png(1024, 1024)]]),
        $run('ios:prepare'), $write(['app/pam-native.json' => parity_apple_manifest([])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-invalid-links', $apple(['manifest' => parity_apple_manifest(['ios' => ['urlSchemes' => ['https']]])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-invalid-open-schemes', $apple(['manifest' => parity_apple_manifest(['linking' => ['openSchemes' => ['bad scheme']]])]), $run('ios:prepare'));

    // Plugins: Info.plist, entitlements, privacy strings and app extensions.
    $plugin = parity_apple_plugin();
    // The plugin requires iOS 16.
    $pluginManifest = static fn (array $changes = []): string => parity_apple_manifest(['ios' => ['minimumVersion' => '16.0'] + ($changes['ios'] ?? [])] + $changes);
    $add('4.5', 'ios-prepare-plugin-extensions', $apple(['plugin' => $plugin['descriptor'], 'files' => $plugin['files'], 'manifest' => $pluginManifest([
        'ios' => ['usageDescriptions' => ['NSCameraUsageDescription' => 'App wording'], 'associatedDomains' => ['applinks:example.com']],
        'plugins' => ['shareExtension' => ['accept' => ['text/plain', 'image/*', 'video/*'], 'multiple' => ['image/*']]],
    ])]), $run('ios:prepare'), $run('ios:prepare'), $run('tvos:prepare'));
    $add('4.5', 'ios-prepare-plugin-minimum', $apple(['plugin' => $plugin['descriptor'], 'files' => $plugin['files']]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-plugin-share-any', $apple(['plugin' => $plugin['descriptor'], 'files' => $plugin['files'], 'manifest' => $pluginManifest([
        'plugins' => ['shareExtension' => ['accept' => ['*/*', 'application/x-unknown'], 'multiple' => false]],
    ])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-plugin-share-files', $apple(['plugin' => $plugin['descriptor'], 'files' => $plugin['files'], 'manifest' => $pluginManifest([
        'plugins' => ['shareExtension' => ['accept' => ['application/pdf', 'text/*', 'image/png', 'video/*'], 'multiple' => ['video/*', 'application/pdf']]],
    ])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-plugin-share-unknown', $apple(['plugin' => $plugin['descriptor'], 'files' => $plugin['files'], 'manifest' => $pluginManifest([
        'plugins' => ['shareExtension' => ['accept' => ['application/x-unknown']]],
    ])]), $run('ios:prepare'));
    $conflict = $plugin['files'];
    $conflict['app/vendor/pam-community/example-plugin/ios/Info.plist'] = parity_plist(['NSMicrophoneUsageDescription' => 'Plugin plist wording', 'UIBackgroundModes' => ['audio']]);
    $add('4.5', 'ios-prepare-plugin-conflict', $apple(['plugin' => $plugin['descriptor'], 'files' => $conflict, 'manifest' => $pluginManifest()]), $run('ios:prepare'));
    // Nested conflicts: a plugin Info.plist against the template, then
    // plugin entitlements against ios.associatedDomains.
    $nested = $plugin['files'];
    $nested['app/vendor/pam-community/example-plugin/ios/Info.plist'] = parity_plist(['NSAppTransportSecurity' => ['NSAllowsLocalNetworking' => 'no']]);
    $add('4.5', 'ios-prepare-plugin-nested-conflict', $apple(['plugin' => $plugin['descriptor'], 'files' => $nested, 'manifest' => $pluginManifest([
        'ios' => ['associatedDomains' => ['applinks:example.com']],
    ])]), $run('ios:prepare'), $write(['app/vendor/pam-community/example-plugin/ios/Info.plist' => parity_plist(['NSAppTransportSecurity' => ['NSAllowsArbitraryLoads' => false]]),
        'app/vendor/pam-community/example-plugin/ios/App.entitlements' => parity_plist(['com.apple.developer.associated-domains' => 'applinks:example.com', 'PamLevel' => 1.0])]),
        $run('ios:prepare'), $write(['app/vendor/pam-community/example-plugin/ios/App.entitlements' => parity_plist(['com.apple.developer.associated-domains' => ['applinks:other.dev'], 'PamLevel' => 1.0])]),
        $run('ios:prepare'));
    $symlink = $plugin['files'];
    $add('4.5', 'ios-prepare-plugin-symlink', $apple(['plugin' => $plugin['descriptor'], 'files' => $symlink, 'manifest' => $pluginManifest(), 'custom' => static function (string $work): void {
        symlink('ShareViewController.swift', $work . '/app/vendor/pam-community/example-plugin/ios/Share/Sources/Link.swift');
    }]), $run('ios:prepare'));

    // Runtime and engine resolution.
    $add('4.5', 'tvos-prepare-missing-runtime', $apple(['slots' => ['ios' => 'fresh']]), $run('tvos:prepare'));
    $add('4.5', 'apple-prepare-stale-engine', $apple(['slots' => ['ios' => 'stale', 'tvos' => 'stale']]),
        $run('tvos:prepare'), $run('ios:prepare'), $runIn('app', ['HOME' => ''], 'ios:prepare'));
    $add('4.5', 'tvos-prepare-no-slice', $apple(['slots' => ['ios' => 'fresh', 'tvos' => 'no-slice']]), $run('tvos:prepare'));
    $add('4.5', 'ios-prepare-engine-cache', $apple(['slots' => ['ios' => 'no-engine'], 'custom' => static function (string $work): void {
        parity_apple_framework($work . '/home/.cache/pam-native/engines/ios/' . parity_apple_engine_key($work), 'PamNativeEngine.xcframework', 'ios', parity_engine_marker($work));
    }]), $run('ios:prepare'));
    $downloads = static fn (array $runtime = [], array $engine = []): Closure => static function (string $work) use ($runtime, $engine): void {
        parity_apple_downloads($work, $runtime, $engine);
    };
    $add('4.5', 'ios-prepare-download', $apple(['slots' => [], 'custom' => $downloads()]), $run('ios:prepare'), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-download-pinned', $apple(['slots' => [], 'custom' => $downloads(['pinned' => true])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-download-pinned-mismatch', $apple(['slots' => [], 'custom' => $downloads(['pinned' => str_repeat('ab', 32)])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-download-missing', $apple(['slots' => []]), $run('ios:prepare'), $runIn('app', ['HOME' => ''], 'ios:prepare'));
    $add('4.5', 'ios-prepare-download-bad-checksum', $apple(['slots' => [], 'custom' => $downloads(['checksum' => str_repeat('0', 64) . "  x\n"])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-download-unsafe', $apple(['slots' => [], 'custom' => $downloads(['files' => ['../escape.txt' => "x\n"]])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-download-wrong-id', $apple(['slots' => [], 'custom' => $downloads(['runtimeId' => '8.4.27-r1'])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-download-no-framework', $apple(['slots' => [], 'custom' => $downloads(['framework' => false])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-download-bad-json', $apple(['slots' => [], 'custom' => $downloads(['runtimeJson' => '{"runtimeId":'])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-download-no-curl', $apple(['slots' => [], 'missingTools' => ['curl']]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-engine-download-missing', $apple(['slots' => [], 'custom' => $downloads([], ['missing' => true])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-engine-download-unsafe', $apple(['slots' => [], 'custom' => $downloads([], ['unsafe' => true])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-engine-download-stale', $apple(['slots' => [], 'custom' => $downloads([], ['marker' => "1.0.0\n"])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-engine-download-checksum', $apple(['slots' => [], 'custom' => $downloads([], ['checksum' => str_repeat('0', 64) . '  pam-native-ios-engine.zip'])]), $run('ios:prepare'));
    $add('4.5', 'ios-prepare-engine-mirror', $apple(['slots' => [], 'custom' => $downloads()]),
        $runIn('app', ['PAM_NATIVE_RELEASE_BASE_URL' => 'https://mirror.invalid/engines//', 'PAM_IOS_RUNTIME_BASE_URL' => 'https://mirror.invalid/php/'], 'ios:prepare'));

    // Builds, runs and packages stop at the macOS check on Linux; the run
    // commands look for a booted simulator first, and every command cleans
    // the Xcode build outputs.
    $outputs = $write(['app/.pam-native/ios/App/DerivedData/x.o' => str_repeat('o', 2048), 'app/.pam-native/tvos/App/build/y.o' => 'y', 'app/.pam-native/ios/HotReloadBundle/a.php' => '<?php']);
    $add('4.5', 'apple-build-linux', $apple(),
        $outputs, $run('ios:build'), $outputs, $run('tvos:build'), $outputs, $run('ios:run'), $outputs, $run('tvos:run'), $outputs, $run('ios:package'),
        $run('ios:build', 'missing'), $run('ios:run', '.', 'x'), $run('ios:package', 'missing'));
    $add('4.5', 'apple-run-no-simulator', $apple([], ['simctl list devices booted --json' => "printf '{\"devices\":{\"com.apple.CoreSimulator.SimRuntime.watchOS-11-0\":[{\"udid\":\"W\"}]}}'"]),
        $run('ios:run'), $run('tvos:run'), $run('ios:logs'), $run('ios:screenshot'), $run('ios:devtools'), $run('ios:diagnostics'));
    foreach ([
        'failing' => "printf 'simctl failed\\n' >&2; exit 3",
        'invalid' => "printf '{\"devices\":'",
        'shapes' => "printf '{\"devices\":{\"com.apple.CoreSimulator.SimRuntime.iOS-17-0\":[{\"name\":\"x\"},{\"udid\":7},\"y\"],\"com.apple.CoreSimulator.SimRuntime.iOS-18-0\":{\"udid\":\"N\"},\"com.apple.CoreSimulator.SimRuntime.iOS-18-1\":[{\"udid\":\"SECOND\"}],\"com.apple.CoreSimulator.SimRuntime.iOS-16-0\":[{\"udid\":\"FIRST\"}]}}'",
    ] as $name => $behaviour) {
        $add('4.5', 'ios-simulator-' . $name, $apple([], ['simctl list devices booted --json' => $behaviour]), $run('ios:logs'), $run('ios:devtools'), $run('tvos:run'));
    }
    $add('4.5', 'ios-no-xcrun', $apple(['missingTools' => ['xcrun']]), $run('ios:devices'), $run('ios:logs'), $run('ios:run'));

    // Simulator commands.
    $add('4.5', 'ios-devices', $apple(), $run('ios:devices'), $run('ios:devices', 'missing'), $run('mobile', 'ios:devices', '.', 'x'));
    $add('4.5', 'ios-devices-failing', $apple([], ['simctl list devices available' => 'exit 4']), $run('ios:devices'));
    $add('4.5', 'ios-logs', $apple(['manifest' => parity_apple_manifest(['name' => "Pam \"Quoted\" Café"])]), $run('ios:logs'));
    $add('4.5', 'ios-logs-failing', $apple([], ['simctl\ spawn*' => 'exit 9']), $run('ios:logs'));
    $add('4.5', 'ios-screenshot', $apple(), $run('ios:screenshot'), $run('ios:screenshot'), $run('ios:screenshot', '--force'),
        $run('ios:screenshot', '--output', 'shots/home.png', '.'), $run('ios:screenshot', '--output', '../x.png'), $run('ios:screenshot', '--bogus'), $run('ios:screenshot', '.', 'x'));
    $add('4.5', 'ios-screenshot-failing', $apple([], ['simctl\ io*' => 'exit 2']), $run('ios:screenshot'));
    $add('4.5', 'ios-screenshot-invalid', $apple([], ['simctl\ io*' => 'printf "not a png" > "$5"']), $run('ios:screenshot'));
    $add('4.5', 'ios-screenshot-empty', $apple([], ['simctl\ io*' => ':']), $run('ios:screenshot'));
    $add('4.5', 'ios-devtools', $apple(), $run('ios:devtools'), $run('ios:devtools', 'missing'));
    $add('4.5', 'ios-devtools-bundle-id', $apple(['manifest' => parity_apple_manifest(['ios' => ['bundleIdentifier' => 'dev.pam.other']])]), $run('ios:devtools'));
    $add('4.5', 'ios-devtools-failing', $apple([], ['simctl\ openurl*' => 'exit 5']), $run('ios:devtools'));
    $add('4.5', 'ios-diagnostics', $apple(), $run('ios:diagnostics'), $run('ios:diagnostics', 'missing'));
    foreach ([
        'not-installed' => ['simctl\ get_app_container*' => "printf 'No such app\\n' >&2; exit 2"],
        'relative-container' => ['simctl\ get_app_container*' => "printf 'relative/path\\n'"],
        'missing-container' => ['simctl\ get_app_container*' => "printf '/nonexistent/container\\n'"],
        'non-utf8-container' => ['simctl\ get_app_container*' => "printf '/tmp/\\377\\n'"],
        'too-large' => ['simctl\ openurl*' => parity_xcrun_snapshot(str_repeat(' ', 70000) . '{}')],
        'invalid-json' => ['simctl\ openurl*' => parity_xcrun_snapshot('{"schemaVersion":')],
        'wrong-envelope' => ['simctl\ openurl*' => parity_xcrun_snapshot('{"schemaVersion":1,"surfaceCode":1,"capturedAtUnixMs":1,"timeline":[]}')],
        'wrong-platform' => ['simctl\ openurl*' => parity_xcrun_snapshot('{"schemaVersion":1,"surfaceCode":2,"platformCode":1,"capturedAtUnixMs":1,"timeline":[]}')],
        'directory' => ['simctl\ openurl*' => '/bin/mkdir -p "$PAM_STUB_CONFIG/container/Library/Caches/pam-diagnostics-${4##*/}.json"'],
        'openurl-failing' => ['simctl\ openurl*' => 'exit 6'],
    ] as $name => $xcrun) {
        $add('4.5', 'ios-diagnostics-' . $name, $apple([], $xcrun), $run('ios:diagnostics'));
    }
    $add('4.5', 'ios-diagnostics-not-published', $apple([], ['simctl\ openurl*' => ':']), $run('ios:diagnostics'));

    // Web TV targets.
    $web = static fn (array $options = [], ?string $compiler = null): Closure => $apple($options + [
        'tools' => ['tizen' => parity_tizen_stub(), 'ares-package' => parity_ares_stub(), 'ares-install' => parity_ares_stub(), 'ares-launch' => parity_ares_stub()],
        'custom' => static function (string $work) use ($compiler): void {
            @mkdir($work . '/app/vendor/bin', 0755, true);
            file_put_contents($work . '/app/vendor/bin/pam-native-web', $compiler ?? parity_web_tv_compiler());
        },
    ]);
    $add('4.5', 'web-build', $web(), $run('web:build'), $run('tizen:build'), $run('webos:build', '.', '--out', '{work}/out/webos'), $run('mobile', 'web:build', '.'));
    $add('4.5', 'web-build-tv', $web(['example' => 'tv', 'manifest' => parity_apple_manifest(['targets' => ['android', 'tizen', 'webos']])]), $run('tizen:build'), $run('webos:build'));
    $add('4.5', 'web-options', $web(), $run('web:build', '--out'), $run('web:build', '--bogus'), $run('web:build', '.', '..'), $run('tizen:run', '--device'),
        $run('web:build', 'missing'), $run('web:build', '-x'), $run('webos:package', '--sign'));
    $add('4.5', 'web-compiler-missing', $apple(), $run('web:build'), $run('tizen:package'));
    $add('4.5', 'web-compiler-failing', $web([], "<?php\nfwrite(STDERR, \"compile error\\n\");\nexit(4);\n"), $run('web:build'));
    $add('4.5', 'tizen-package', $web(), $run('tizen:package'), $run('tizen:package', '--sign', 'release-profile'),
        $runIn('app', ['PAM_TIZEN_SIGN' => 'env-profile'], 'tizen:package'), $runIn('app', ['PAM_TIZEN_SIGN' => ''], 'tizen:package'));
    $add('4.5', 'tizen-run', $web(), $run('tizen:run'), $run('tizen:run', '--device', 'tv-1:26101'));
    $add('4.5', 'tizen-failing', $web(['tools' => ['tizen' => "printf 'tizen: failure\\n' >&2; exit 3", 'ares-package' => parity_ares_stub()]]), $run('tizen:package'));
    $add('4.5', 'tizen-no-package', $web(['tools' => ['tizen' => 'exit 0']]), $run('tizen:package'));
    $add('4.5', 'tizen-no-id', $web([], parity_web_tv_compiler(false)), $run('tizen:package'), $run('webos:run'));
    $add('4.5', 'webos-package', $web(), $run('webos:package'), $run('webos:run'), $run('webos:run', '--device', 'lg-tv'));
    $add('4.5', 'web-tv-tools-missing', $web(['tools' => ['xcrun' => 'exit 1']]), $run('tizen:package'), $run('webos:package'), $run('webos:run'));
}

/** The SDK's iOS host template, a minimal `ios/` tree and the shared encoder. */
function parity_apple_home(string $work, string $repository): void
{
    parity_copy($repository . '/ios-host', $work . '/native/ios-host', ['build', 'DerivedData']);
    foreach (['Package.swift', 'include', 'Firebase', 'Sources/PamNative/Bridge'] as $path) {
        @mkdir(dirname($work . '/native/ios/' . $path), 0755, true);
        parity_copy($repository . '/ios/' . $path, $work . '/native/ios/' . $path);
    }
    @mkdir($work . '/native/android/app/src/main/cpp', 0755, true);
    foreach (['pam_tree_encoder.cpp', 'pam_tree_encoder.h'] as $file) {
        copy($repository . '/android/app/src/main/cpp/' . $file, $work . '/native/android/app/src/main/cpp/' . $file);
    }
    // plutil and unzip.
    file_put_contents($work . '/bin/plutil', "#!/bin/sh\n{ printf '%s' \"\${0##*/}\"; for argument in \"\$@\"; do printf ' %s' \"\$argument\"; done; printf '\\n'; } >> \"\$PAM_STUB_LOG\"\n"
        . 'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/parity_plutil.php') . " \"\$@\"\n");
    file_put_contents($work . '/bin/unzip', "#!/bin/sh\n{ printf '%s' \"\${0##*/}\"; for argument in \"\$@\"; do printf ' %s' \"\$argument\"; done; printf '\\n'; } >> \"\$PAM_STUB_LOG\"\n"
        . "PATH=/usr/bin:/bin exec /usr/bin/unzip \"\$@\"\n");
    chmod($work . '/bin/plutil', 0755);
    chmod($work . '/bin/unzip', 0755);
}

/** The engine marker these native sources expect. */
function parity_engine_marker(string $work): string
{
    $protocol = substr(hash('sha256', (string) file_get_contents($work . '/native/engine/include/pam_native_keys.h')), 0, 16);

    return \Pam\Native\Protocol::SDK_VERSION . "\nprotocol={$protocol}\nengine=" . parity_engine_fingerprint($work . '/native') . "\n";
}

/** `<version>-<protocol>-<engine>`: the iOS engine cache key. */
function parity_apple_engine_key(string $work): string
{
    return \Pam\Native\Protocol::SDK_VERSION . '-' . substr(hash('sha256', (string) file_get_contents($work . '/native/engine/include/pam_native_keys.h')), 0, 16) . '-' . parity_engine_fingerprint($work . '/native');
}

/** An xcframework with the slices of `$os` (and a marker for the engine). */
function parity_apple_framework(string $root, string $framework, string $os, ?string $marker, bool $slices = true): void
{
    $directory = $root . '/' . $framework;
    @mkdir($directory, 0755, true);
    $prefix = $os === 'ios' ? 'ios' : 'tvos';
    file_put_contents($directory . '/Info.plist', parity_plist(['AvailableLibraries' => [
        ['LibraryIdentifier' => $prefix . '-arm64', 'SupportedArchitectures' => ['arm64'], 'SupportedPlatform' => $prefix],
        ['LibraryIdentifier' => $prefix . '-arm64_x86_64-simulator', 'SupportedArchitectures' => ['arm64', 'x86_64'], 'SupportedPlatform' => $prefix, 'SupportedPlatformVariant' => 'simulator'],
    ], 'CFBundlePackageType' => 'XFWK']));
    if ($slices) {
        foreach ([$prefix . '-arm64', $prefix . '-arm64_x86_64-simulator'] as $slice) {
            @mkdir($directory . '/' . $slice . '/Headers', 0755, true);
            file_put_contents($directory . '/' . $slice . '/lib' . strtolower(substr($framework, 0, -11)) . '.a', "!<arch>\n");
        }
    }
    if ($marker !== null) {
        file_put_contents($directory . '/pam-native-engine-version', $marker);
    }
}

/** A runtime slot: the PHP framework, runtime.json and the engine (`fresh`, `stale`, `none`, `no-slice`, `no-engine`). */
function parity_apple_slot(string $root, string $os, string $engine, string $work): void
{
    if ($engine === 'none') {
        return;
    }
    parity_apple_framework($root, 'PamPhp.xcframework', $os, null, $engine !== 'no-slice');
    file_put_contents($root . '/runtime.json', '{"runtimeId":"' . PARITY_RUNTIME . "\"}\n");
    if ($engine === 'no-engine') {
        return;
    }
    parity_apple_framework($root, 'PamNativeEngine.xcframework', $os, $engine === 'stale' ? "1.54.16\nprotocol=0000000000000000\n" : parity_engine_marker($work), $engine !== 'no-slice');
}

/** The iOS runtime tarball and engine zip the curl stub serves. */
function parity_apple_downloads(string $work, array $runtime, array $engine): void
{
    $downloads = $work . '/stub/downloads';
    @mkdir($downloads, 0755, true);
    $asset = 'pam-ios-runtime-' . PARITY_RUNTIME . '.tar.gz';
    $files = ($runtime['framework'] ?? true) ? [
        'PamPhp.xcframework/Info.plist' => parity_plist(['CFBundlePackageType' => 'XFWK']),
        'PamPhp.xcframework/ios-arm64/libphp.a' => "!<arch>\n",
    ] : [];
    $files['runtime.json'] = $runtime['runtimeJson'] ?? '{"runtimeId":"' . ($runtime['runtimeId'] ?? PARITY_RUNTIME) . "\",\"php\":\"8.5.12\"}\n";
    $files += $runtime['files'] ?? [];
    parity_tarball($work . '/stub/build/ios-runtime', $files, $downloads . '/' . $asset);
    $sha = hash_file('sha256', $downloads . '/' . $asset);
    file_put_contents($downloads . '/' . $asset . '.sha256', $runtime['checksum'] ?? $sha . '  ' . $asset . "\n");
    if (isset($runtime['pinned'])) {
        file_put_contents($work . '/pam/runtime/ios-runtimes.json', json_encode(['runtimes' => [PARITY_RUNTIME => [
            'url' => 'https://downloads.invalid/pam/' . $asset, 'sha256' => $runtime['pinned'] === true ? strtoupper($sha) : $runtime['pinned'],
        ]]]));
    }
    if ($engine['missing'] ?? false) {
        return;
    }
    $engineAsset = 'pam-native-ios-engine-' . parity_apple_engine_key($work) . '.zip';
    $build = $work . '/stub/build/engine';
    parity_apple_framework($build, 'PamNativeEngine.xcframework', 'ios', $engine['marker'] ?? parity_engine_marker($work));
    if ($engine['unsafe'] ?? false) {
        file_put_contents($build . '/outside.txt', "x\n");
    }
    $zip = new ZipArchive();
    $zip->open($downloads . '/' . $engineAsset, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($build, FilesystemIterator::SKIP_DOTS));
    $entries = [];
    foreach ($iterator as $path => $info) {
        $entries[] = substr((string) $path, strlen($build) + 1);
    }
    sort($entries);
    foreach ($entries as $entry) {
        $zip->addFile($build . '/' . $entry, $entry);
        $zip->setMtimeName($entry, 0);
    }
    $zip->close();
    exec('rm -rf ' . escapeshellarg($work . '/stub/build'));
    file_put_contents($downloads . '/' . $engineAsset . '.sha256', $engine['checksum'] ?? hash_file('sha256', $downloads . '/' . $engineAsset) . '  ' . $engineAsset . "\n");
}

/** The showcase manifest with `$changes` merged in (nested objects replaced key by key). */
function parity_apple_manifest(array $changes): string
{
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/examples/showcase/pam-native.json'), true);
    foreach ($changes as $key => $value) {
        $manifest[$key] = is_array($value) && !array_is_list($value) && is_array($manifest[$key] ?? null) ? array_replace($manifest[$key], $value) : $value;
    }

    return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

/** An XML property list of `$values`. */
function parity_plist(array $values): string
{
    $render = static function (mixed $value, string $indent) use (&$render): string {
        if (is_array($value) && !array_is_list($value)) {
            $xml = $indent . "<dict>\n";
            foreach ($value as $key => $item) {
                $xml .= $indent . "\t<key>" . htmlspecialchars((string) $key, ENT_XML1) . "</key>\n" . $render($item, $indent . "\t");
            }
            return $xml . $indent . "</dict>\n";
        }
        if (is_array($value)) {
            $xml = $indent . "<array>\n";
            foreach ($value as $item) {
                $xml .= $render($item, $indent . "\t");
            }
            return $xml . $indent . "</array>\n";
        }
        return $indent . match (true) {
            is_bool($value) => $value ? '<true/>' : '<false/>',
            is_int($value) => '<integer>' . $value . '</integer>',
            is_float($value) => '<real>' . $value . '</real>',
            default => '<string>' . htmlspecialchars((string) $value, ENT_XML1) . '</string>',
        } . "\n";
    };

    return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<plist version=\"1.0\">\n" . $render($values, '') . "</plist>\n";
}

/** A PNG signature and IHDR chunk of the given size. */
function parity_png(int $width, int $height): string
{
    $header = 'IHDR' . pack('NN', $width, $height) . "\x08\x06\x00\x00\x00";

    return "\x89PNG\r\n\x1a\n" . pack('N', 13) . $header . pack('N', crc32($header)) . "\x00\x00\x00\x00IEND\xaeB`\x82";
}

/** The example plugin with iOS metadata, privacy strings and three app extensions. */
function parity_apple_plugin(): array
{
    $descriptor = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/examples/community-plugin/pam-native.plugin.json'), true);
    $descriptor['ios'] = [
        'minimumVersion' => '16.0',
        'infoPlist' => 'ios/Info.plist',
        'entitlements' => 'ios/App.entitlements',
        'usageDescriptions' => ['NSCameraUsageDescription' => 'Plugin camera wording', 'NSMicrophoneUsageDescription' => 'Plugin microphone wording'],
        'extensions' => [
            ['kind' => 1, 'name' => 'PamShare', 'bundleSuffix' => 'share', 'sourceDirs' => ['ios/Share/Sources'], 'resourceDirs' => ['ios/Share/Resources'],
                'entitlements' => 'ios/Share/Share.entitlements', 'infoPlist' => 'ios/Share/Info.plist'],
            ['kind' => 2, 'name' => 'PamWidget', 'bundleSuffix' => 'widget', 'sourceDirs' => ['ios/Widget']],
            ['kind' => 4, 'name' => 'PamIntents', 'bundleSuffix' => 'intents', 'sourceDirs' => ['ios/Intents'], 'infoPlist' => 'ios/Intents/Info.plist'],
        ],
    ];
    $descriptor['share'] = ['configKey' => 'shareExtension', 'accept' => ['*/*'], 'multiple' => true];
    $root = 'app/vendor/pam-community/example-plugin/';

    return [
        'descriptor' => json_encode($descriptor, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        'files' => [
            $root . 'ios/Info.plist' => parity_plist(['UIBackgroundModes' => ['audio', 'fetch'], 'PamPluginGroup' => 'group.$(PAM_NATIVE_APPLICATION_ID)']),
            $root . 'ios/App.entitlements' => parity_plist(['com.apple.security.application-groups' => ['group.$(PAM_NATIVE_APPLICATION_ID)'], 'aps-environment' => 'development']),
            $root . 'ios/Share/Sources/ShareViewController.swift' => "import UIKit\nfinal class ShareViewController: UIViewController {}\n",
            $root . 'ios/Share/Sources/Bridge/helper.m' => "// helper\n",
            $root . 'ios/Share/Sources/Ignored.plist' => parity_plist(['Ignored' => true]),
            $root . 'ios/Share/Resources/Base.lproj/Localizable.strings' => "\"Share\" = \"Share\";\n",
            $root . 'ios/Share/Resources/config.json' => "{}\n",
            $root . 'ios/Share/Share.entitlements' => parity_plist(['com.apple.security.application-groups' => ['group.$(PAM_NATIVE_APPLICATION_ID)']]),
            $root . 'ios/Share/Info.plist' => parity_plist(['NSExtension' => ['NSExtensionPrincipalClass' => '$(PRODUCT_MODULE_NAME).ShareViewController']]),
            $root . 'ios/Widget/Widget.swift' => "import WidgetKit\n",
            $root . 'ios/Widget/Assets.xcassets/Contents.json' => "{}\n",
            $root . 'ios/Intents/Intents.swift' => "import AppIntents\n",
            $root . 'ios/Intents/native.cpp' => "int intents;\n",
            $root . 'ios/Intents/Info.plist' => parity_plist(['NSExtension' => ['NSExtensionPointIdentifier' => 'old']]),
        ],
    ];
}

/** xcrun stub: a booted iOS and tvOS simulator, with per-case overrides. */
function parity_xcrun_stub(array $overrides = []): string
{
    $cases = '';
    foreach ($overrides as $pattern => $behaviour) {
        $cases .= '  ' . (str_contains($pattern, '*') ? $pattern : '"' . $pattern . '"') . ") {$behaviour};;\n";
    }

    return "case \"\$*\" in\n{$cases}"
        . "  \"simctl list devices booted --json\") printf '{\"devices\":{\"com.apple.CoreSimulator.SimRuntime.tvOS-18-0\":[{\"state\":\"Booted\",\"udid\":\"TV-UDID\"}],\"com.apple.CoreSimulator.SimRuntime.iOS-18-0\":[{\"state\":\"Booted\",\"udid\":\"IOS-UDID\"}]}}\\n';;\n"
        . "  \"simctl list devices available\") printf '== Devices ==\\n-- iOS 18.0 --\\n    iPhone 16 (IOS-UDID) (Booted)\\n';;\n"
        . "  simctl\\ io\\ *) printf '\\211PNG\\r\\n\\032\\n\\000\\000\\000\\015IHDR\\000\\000\\000\\002\\000\\000\\000\\002' > \"\$5\";;\n"
        . "  simctl\\ openurl\\ *diagnostics/*) " . parity_xcrun_snapshot('{"schemaVersion":1,"surfaceCode":2,"platformCode":2,"capturedAtUnixMs":1700000000000,"timeline":[{"kind":1}],"extra":{"b":1,"a":[1.5,true,null]}}') . ";;\n"
        . "  simctl\\ get_app_container*) /bin/mkdir -p \"\$PAM_STUB_CONFIG/container/Library/Caches\"; printf '  %s\\n' \"\$PAM_STUB_CONFIG/container\";;\n"
        . "  simctl\\ spawn*) printf 'Filtering the log data using \"%s\"\\n' \"\$9\";;\n"
        . "  *) ;;\nesac";
}

/** Writes the diagnostics snapshot the openurl request names into the stub container. */
function parity_xcrun_snapshot(string $json): string
{
    return '/bin/mkdir -p "$PAM_STUB_CONFIG/container/Library/Caches"; printf \'%s\' ' . escapeshellarg($json) . ' > "$PAM_STUB_CONFIG/container/Library/Caches/pam-diagnostics-${4##*/}.json"';
}

/** tizen stub: `package` writes `<-o>/Pam App.wgt`. */
function parity_tizen_stub(): string
{
    return 'if [ "$1" = package ]; then out=; while [ $# -gt 0 ]; do [ "$1" = -o ] && out="$2"; shift; done; printf "wgt\n" > "$out/Pam App.wgt"; fi';
}

/** ares-package stub: writes `<-o>/<id>_<version>_all.ipk`. */
function parity_ares_stub(): string
{
    return 'if [ "${0##*/}" = ares-package ]; then printf "ipk\n" > "$2/dev.pam.tv_1.0.0_all.ipk"; fi';
}

/** The web compiler: records its arguments and writes the TV metadata. */
function parity_web_tv_compiler(bool $metadata = true): string
{
    return "<?php\n\$out = \$argv[6];\n@mkdir(\$out, 0755, true);\nfile_put_contents(\$out . '/compiler-arguments.txt', implode(\"\\n\", array_slice(\$argv, 1)) . \"\\n\");\n"
        . "file_put_contents(\$out . '/index.html', \"<!doctype html>\\n\");\necho \"compiled \" . \$argv[4] . \"\\n\";\n"
        . ($metadata
            ? "file_put_contents(\$out . '/config.xml', '<widget><tizen:application id=\"PamApp1234.PamShowcase\" package=\"PamApp1234\"/></widget>');\n"
                . "file_put_contents(\$out . '/appinfo.json', '{\"id\":\"dev.pam.tv\",\"version\":\"1.0.0\"}');\n"
            : "file_put_contents(\$out . '/config.xml', '<widget/>');\nfile_put_contents(\$out . '/appinfo.json', '{\"version\":1}');\n");
}
