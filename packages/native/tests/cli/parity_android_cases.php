<?php

declare(strict_types=1);

/*
 * Stage 4.3 cases of the CLI parity harness: Android `prepare`, `codegen`
 * and `runtime:use`/`runtime:install`/`runtime:update`. Every case copies
 * the repository's Android host template into the fake native home, so the
 * comparison covers the whole generated Android project (paths, modes,
 * bytes; the bundle pack by what it unpacks to, see parity.php).
 */

/** @param Closure $add (stage, name, setup, ...commands) */
function parity_android_cases(Closure $add, Closure $layout, string $repository): void
{
    $run = static fn (string ...$args): array => ['args' => $args];
    $runIn = static fn (string $cwd, array $env, string ...$args): array => ['args' => $args, 'env' => $env, 'cwd' => $cwd];
    $step = static fn (Closure $change): array => ['step' => $change];
    $android = static fn (array $options = []): Closure => $layout(['template' => true, 'sdkVendor' => true] + $options);
    $write = static fn (array $files): array => $step(static function (string $work) use ($files): void {
        foreach ($files as $path => $contents) {
            if ($contents === null) {
                @unlink($work . '/' . $path);
                continue;
            }
            @mkdir(dirname($work . '/' . $path), 0755, true);
            file_put_contents($work . '/' . $path, $contents);
        }
    });
    $version = parity_sdk_version($repository);

    // The examples.
    $add('4.3', 'prepare-showcase', $android(),
        $run('prepare'), $run('prepare'), $run('prepare', '--abi', 'arm64-v8a'), $run('mobile', 'prepare', '.', '--abi', 'x86', '--abi', 'x86'));
    $add('4.3', 'prepare-showcase-subdirectory', $android(), $runIn('app/src', [], 'prepare', '..', '--abi', 'arm64'), $runIn('.', [], 'prepare', 'app/'));
    $add('4.3', 'prepare-community-plugin-host', $android(['example' => 'community-plugin-host']), $run('prepare'), $run('codegen'));
    $add('4.3', 'prepare-community-plugin', $android(['example' => 'community-plugin']), $run('prepare'), $run('codegen'), $run('runtime:update'));
    $add('4.3', 'prepare-tv', $android(['example' => 'tv']),
        $run('prepare'), $run('prepare', '--abi', 'arm64-v8a'), $run('prepare', '--abi', 'x86_64', '--abi', 'armv7'));
    $add('4.3', 'prepare-tv-web', $android(['example' => 'tv', 'files' => ['app/vendor/bin/pam-native-web' => parity_web_compiler(0)]]),
        $run('prepare', '--abi', 'arm64-v8a'), $run('prepare', '--abi', 'arm64-v8a'), $run('prepare'));
    $add('4.3', 'prepare-tv-web-fails', $android(['example' => 'tv', 'files' => ['app/vendor/bin/pam-native-web' => parity_web_compiler(3)]]),
        $run('prepare', '--abi', 'arm64-v8a', '--abi', 'x86_64'));
    $add('4.3', 'prepare-tv-web-configured', $android(['example' => 'tv', 'files' => ['web/compiler.php' => parity_web_compiler(0)]]),
        $runIn('app', ['PAM_NATIVE_WEB' => '../web/compiler.php'], 'prepare', '--abi', 'arm64-v8a'),
        $runIn('app', ['PAM_NATIVE_WEB' => '../web/missing.php'], 'prepare', '--abi', 'arm64-v8a'));
    $add('4.3', 'prepare-tv-audits', $android(['example' => 'tv', 'autoload' => parity_bundle_autoload()]), $run('prepare'));

    // Arguments.
    $add('4.3', 'prepare-options', $android(),
        $run('prepare', '--release'), $run('prepare', '--abi'), $run('prepare', '--abi', 'mips'), $run('prepare', '--bogus'),
        $run('prepare', '.', '..'), $run('prepare', "--abi\xff"), $run('prepare', 'missing'), $run('codegen', '.', 'extra'),
        $run('codegen', 'missing'), $run('runtime:update', '.', 'x'), $run('runtime:install', '.', 'x'),
        $run('runtime:use'), $run('runtime:use', "8\xff5"), $run('runtime:use', '9.0'), $run('runtime:use', '8.4', '.', 'extra'),
        $run('runtime:use', '8.4', 'missing'));

    // codegen: the typed contract generator, then prepare without staging.
    $add('4.3', 'codegen-showcase', $android(), $run('codegen'));
    $add('4.3', 'codegen-contracts', $android(['files' => ['app/vendor/bin/pam-native-contracts' => "<?php\n"], 'tools' => ['php' => "printf 'contracts generated\\n'"]]),
        $run('codegen'), $run('codegen'), $run('prepare'), $run('codegen'));
    $add('4.3', 'codegen-contracts-fail', $android(['files' => ['app/vendor/bin/pam-native-contracts' => "<?php\n"], 'tools' => ['php' => "printf 'bad contract\\n' >&2; exit 2"]]), $run('codegen'));
    $add('4.3', 'codegen-contracts-no-php', $android(['files' => ['app/vendor/bin/pam-native-contracts' => "<?php\n"], 'missingTools' => ['php']]), $run('codegen'));
    $add('4.3', 'codegen-without-contracts', $android(['files' => ['app/pam-native.contracts.php' => null]]), $run('codegen'), $run('codegen'));

    // Manifest features, then back to the defaults (stale resources go away).
    $features = parity_android_feature_manifest();
    $add('4.3', 'prepare-features', $android(['manifest' => $features, 'files' => parity_android_feature_files()]),
        $run('prepare'), $run('codegen'),
        $write(['app/pam-native.json' => parity_manifest(['android' => ['icon' => ['foreground' => 'art/fg.webp', 'background' => '#123']], 'appearance' => ['splash' => ['logo' => 'art/logo.webp', 'android12Icon' => 'appIcon', 'size' => 288]]])]),
        $run('prepare', '--abi', 'arm64-v8a'),
        $write(['app/pam-native.json' => parity_manifest()]),
        $run('prepare'));
    $add('4.3', 'prepare-legacy-min-sdk', $android(['plugin' => parity_plugin(['android' => ['minSdk' => 24]]), 'manifest' => parity_manifest(['android' => ['minSdk' => 24, 'icon' => ['foreground' => 'art/fg.png', 'background' => 'art/bg.png', 'monochrome' => 'art/mono.png']]]), 'files' => parity_android_feature_files()]),
        $run('prepare'));
    $add('4.3', 'prepare-entry', $android(['manifest' => parity_manifest(['entry' => 'public/main.php']), 'files' => ['app/public/main.php' => "<?php\n"]]), $run('prepare'), $run('prepare'));
    $add('4.3', 'prepare-entry-quote', $android(['manifest' => parity_manifest(['entry' => "it's.php"]), 'files' => ["app/it's.php" => "<?php\n"]]), $run('prepare'));
    $add('4.3', 'prepare-entry-slash', $android(['manifest' => parity_manifest(['entry' => 'index.php/'])]), $run('prepare'));
    $add('4.3', 'prepare-runtime-84', $android(['manifest' => parity_manifest(['runtime' => ['php' => '8.4']]), 'catalog' => parity_catalog(['channels' => ['8.4' => '8.4.27-r1', '8.5' => '8.5.12-r1']])]), $run('prepare'));
    $add('4.3', 'prepare-runtime-missing', $android(['manifest' => parity_manifest(['runtime' => ['php' => '8.4']])]), $run('prepare'), $run('codegen'), $run('runtime:update'));
    $add('4.3', 'prepare-no-sdk-vendor', $android(['sdkVendor' => false]), $run('prepare'));

    // Bundle staging.
    $add('4.3', 'bundle-pamignore', $android(['files' => [
        'app/.pamignore' => "# comment\n\n  resources/native/  \nREADME.md\nsrc/ChatDemo.php\nmissing/dir\n",
        'app/node_modules/x.js' => "x\n", 'app/build/out.txt' => "x\n", 'app/src/__pycache__/m.pyc' => "x", 'app/tool.pyc' => "x",
        'app/src/.hidden/a.php' => "<?php\n", 'app/target/a' => "a", 'app/dist/a' => "a", 'app/lib/vendor/a.php' => "<?php\n",
        'app/a-b/c.php' => "<?php\n", 'app/a/b.php' => "<?php\n", 'app/a.php' => "<?php\n", 'app/a.txt' => "plain\n",
        'app/assets/big.bin' => str_repeat("\x00\x01binary", 70000), 'app/assets/fonts/Inter.ttf' => str_repeat('font', 1000),
        'app/src/Big.php' => "<?php\n" . str_repeat("// line of PHP code that repeats\n", 20000),
        'app/src/Pam/Home.pam' => "<Screen />\n", 'app/pam-files.txt' => "x\n",
    ]]), $run('prepare'), $write(['app/.pam-native/android/app/src/main/assets/pam-files.txt' => "legacy\n"]), $run('prepare'));
    foreach (['*.log', 'a/../b', '/abs', 'a\\b', '!keep', 'c:d', '.', 'a?'] as $index => $line) {
        $add('4.3', 'bundle-pamignore-invalid-' . $index, $android(['files' => ['app/.pamignore' => "ok\n" . $line . "\n"]]), $run('prepare'));
    }
    $add('4.3', 'bundle-pamignore-unreadable', $android(['custom' => static function (string $work): void {
        mkdir($work . '/app/.pamignore');
    }]), $run('prepare'));
    $add('4.3', 'bundle-symlink', $android(['custom' => static function (string $work): void {
        symlink('index.php', $work . '/app/src/link.php');
    }]), $run('prepare'));
    $add('4.3', 'bundle-symlink-hidden', $android(['custom' => static function (string $work): void {
        symlink('index.php', $work . '/app/.link.php');
        symlink('missing', $work . '/app/vendor/pushinbr/pam-native/android/x');
    }]), $run('prepare'));
    $add('4.3', 'bundle-file-too-large', $android(['files' => ['app/assets/huge.bin' => str_repeat('x', 8 * 1024 * 1024 + 1)]]), $run('prepare'));
    $add('4.3', 'bundle-file-at-limit', $android(['files' => ['app/assets/huge.bin' => str_repeat('x', 8 * 1024 * 1024)]]), $run('prepare'));
    $add('4.3', 'bundle-prebuild', $android(['autoload' => parity_bundle_autoload()]), $run('prepare'), $run('prepare'));
    $add('4.3', 'bundle-prebuild-lenient', $android(['autoload' => parity_bundle_autoload(), 'files' => ['app/src/Strict.fail' => "x\n"]]), $run('prepare'));
    $add('4.3', 'bundle-prebuild-fails', $android(['autoload' => parity_bundle_autoload(), 'files' => ['app/src/Strict.fail' => "x\n", 'app/src/Lenient.fail' => "x\n"]]), $run('prepare'));
    $add('4.3', 'bundle-prebuild-no-php', $android(['autoload' => parity_bundle_autoload()]), $runIn('app', ['PAM_NATIVE_PHP' => '/nonexistent/php'], 'prepare'));
    $add('4.3', 'bundle-prebuild-skipped', $android(['autoload' => parity_bundle_autoload(), 'files' => ['app/composer.json' => null]]), $run('prepare'));

    // The generated workspace and the SDK template.
    $add('4.3', 'workspace-stale', $android(), $run('prepare'), $write([
        'app/.pam-native/android/stale.txt' => "old\n", 'app/.pam-native/android/app/old/x.kt' => "old\n",
        'app/.pam-native/android/build/keep.txt' => "kept\n", 'app/.pam-native/android/local.properties' => "sdk.dir=/old\n",
        'app/.pam-native/android/gradle/wrapper/gradle-wrapper.properties' => null,
        'app/.pam-native/android/app/src/main/assets/pam-web/index.html' => "<html>\n",
    ]), $step(static function (string $work): void {
        $workspace = $work . '/app/.pam-native/android';
        // A file where the template has a directory and the reverse.
        parity_remove($workspace . '/plugin-api');
        file_put_contents($workspace . '/plugin-api', "file\n");
        unlink($workspace . '/gradle.properties');
        mkdir($workspace . '/gradle.properties');
        chmod($workspace . '/gradlew', 0600);
    }), $run('prepare'), $run('prepare'));
    $add('4.3', 'workspace-symlink', $android(), $run('prepare'), $step(static function (string $work): void {
        symlink('../app', $work . '/app/.pam-native/android/app/linked');
    }), $run('prepare'));
    $add('4.3', 'template-symlink', $android(['custom' => static function (string $work): void {
        symlink('app', $work . '/native/android/zz-linked');
    }]), $run('prepare'));
    $add('4.3', 'template-modes', $android(['custom' => static function (string $work): void {
        chmod($work . '/native/android/gradlew', 0750);
        chmod($work . '/native/android/build.gradle.kts', 0600);
        mkdir($work . '/native/android/.cxx');
        file_put_contents($work . '/native/android/local.properties', "sdk.dir=/template\n");
        file_put_contents($work . '/native/android/app/.gradle', "ignored by name\n");
    }]), $run('prepare'));
    foreach (parity_android_broken_templates() as $name => $change) {
        $add('4.3', 'template-' . $name, $android(['custom' => $change]), $run('prepare'));
    }
    $add('4.3', 'no-android-sdk', $android(), $runIn('app', ['ANDROID_HOME' => null], 'prepare'), $runIn('app', ['ANDROID_HOME' => null, 'HOME' => '../homesdk'], 'prepare'),
        $runIn('app', ['ANDROID_HOME' => '../missing', 'ANDROID_SDK_ROOT' => '../sdk'], 'prepare'));
    $add('4.3', 'no-native-home', $android(), $runIn('app', ['PAM_NATIVE_HOME' => '../missing'], 'prepare'), $runIn('app', ['PAM_HOME' => '../missing'], 'prepare'),
        $runIn('app', ['PAM_HOME' => '../missing'], 'codegen'));
    $add('4.3', 'tv-banner', $android(['manifest' => parity_manifest(['targets' => ['android', 'android-tv'], 'android' => ['tv' => ['banner' => 'art/banner.png', 'overscan' => false]]]), 'files' => parity_android_feature_files()]),
        $run('prepare'), $run('prepare'));
    foreach (['art/banner.jpg', 'art/missing.png', 'art', 'art/BANNER.PNG'] as $index => $banner) {
        $add('4.3', 'tv-banner-invalid-' . $index, $android(['manifest' => parity_manifest(['targets' => ['android-tv'], 'android' => ['tv' => ['banner' => $banner]]]), 'files' => parity_android_feature_files() + ['app/art/banner.jpg' => 'jpg', 'app/art/BANNER.PNG' => 'png']]), $run('prepare'));
    }
    $add('4.3', 'icon-missing-layer', $android(['manifest' => parity_manifest(['android' => ['icon' => ['foreground' => 'art/missing.png']]])]), $run('prepare'));
    $add('4.3', 'splash-missing-logo', $android(['manifest' => parity_manifest(['appearance' => ['splash' => ['logo' => 'art/missing.png']]])]), $run('prepare'));
    $add('4.3', 'firebase', $android(['firebase' => true, 'files' => ['app/.pam/GoogleService-Info.plist' => "<plist>firebase</plist>\n"]]), $run('prepare'));
    $add('4.3', 'firebase-root', $android(['files' => ['app/GoogleService-Info.plist' => "<plist>root</plist>\n", 'native/ios/Firebase/PamFirebaseMessaging.swift' => null]]), $run('prepare'));

    // Plugins.
    $add('4.3', 'plugin-full', $android(['example' => 'community-plugin-host', 'plugin' => parity_plugin([
        'android' => [
            'minSdk' => 24, 'permissions' => ['android.permission.CAMERA', 'android.permission.BLUETOOTH', 'dev.pam.permission.CUSTOM'],
            'repositories' => ['https://maven.example/b', 'https://maven.example/a', 'https://maven.example/b'],
            'dependencies' => ['com.example:lib:1.0', 'com.example:"q$:2'], 'localAars' => ['libs/x.aar'],
            'resourceDirs' => ['android/res'], 'assetDirs' => ['android/assets'], 'jniLibDirs' => ['android/jni'],
            'manifest' => 'android/AndroidManifest.xml', 'consumerRules' => 'android/rules.pro',
        ],
        'ios' => [
            'minimumVersion' => '16.0', 'sourceDirs' => ['ios/Sources'], 'resourceDirs' => ['ios/Resources'],
            'swiftPackages' => [
                ['url' => 'https://github.com/example/Charts.git', 'requirement' => ['kind' => 2, 'value' => '5.0.0'], 'products' => ['Charts', 'ChartsCore']],
                ['url' => 'https://github.com/example/zed.git', 'requirement' => ['kind' => 5, 'value' => '1.2.0'], 'products' => ['Zed']],
            ],
            'frameworks' => ['AVKit', 'Photos'], 'usageDescriptions' => ['NSPhotoLibraryUsageDescription' => 'Photos', 'NSCameraUsageDescription' => 'Camera'],
            'entitlements' => 'ios/App.entitlements', 'infoPlist' => 'ios/Info.plist',
            'extensions' => [['kind' => 1, 'name' => 'Share', 'bundleSuffix' => 'share', 'sourceDirs' => ['ios/Share'], 'infoPlist' => 'ios/Info.plist']],
        ],
        'modules' => [['name' => 'community.echo', 'class' => 'dev.pam.community.example.EchoModule', 'iosClass' => 'PamCommunity.EchoModule']],
        'views' => [['name' => 'community.badge', 'class' => 'dev.pam.community.example.BadgeViewFactory', 'iosClass' => 'BadgeView']],
        'share' => ['configKey' => 'share', 'accept' => ['text/plain', 'image/*'], 'multiple' => ['image/*']],
    ]), 'manifest' => parity_manifest([
        'android' => ['shareTargets' => ['image/*', 'application/pdf'], 'permissions' => ['android.permission.VIBRATE']],
        'modules' => [['name' => 'app.clock', 'class' => 'dev.pam.showcase.ClockModule']],
        'views' => [['name' => 'app-map', 'class' => 'dev.pam.showcase.MapFactory']],
        'plugins' => ['share' => ['accept' => ['text/plain', 'image/*', 'video/*'], 'multiple' => true]],
    ]), 'files' => parity_plugin_files()]), $run('prepare'), $run('prepare'));
    foreach (parity_android_broken_plugins() as $index => [$plugin, $files]) {
        $add('4.3', sprintf('plugin-broken-%02d', $index), $android(['example' => 'community-plugin-host', 'plugin' => $plugin, 'files' => parity_plugin_files() + $files]), $run('prepare'));
    }
    $add('4.3', 'plugin-path-escapes', $android(['example' => 'community-plugin-host', 'plugin' => parity_plugin(['ios' => ['sourceDirs' => ['ios/escape']]]), 'custom' => static function (string $work): void {
        mkdir($work . '/app/vendor/pam-community/example-plugin/ios');
        symlink('../../../../src', $work . '/app/vendor/pam-community/example-plugin/ios/escape');
    }]), $run('prepare'));
    $add('4.3', 'plugin-no-pam-native', $android(['example' => 'community-plugin-host', 'installed' => parity_installed_without_sdk()]), $run('prepare'));

    // runtime:use / runtime:update.
    $add('4.3', 'runtime-use', $android(['ready' => true, 'catalog' => parity_catalog(['channels' => ['8.4' => '8.4.27-r1', '8.5' => '8.5.12-r1']])]),
        $run('runtime:use', '8.4'), $run('runtime:use', '8.5'), $run('mobile', 'runtime:use', '8.4', '.'), $run('runtime:update'), $run('runtime:info'));
    $add('4.3', 'runtime-use-not-built', $android(['catalog' => parity_catalog(['channels' => ['8.4' => '8.4.27-r1', '8.5' => '8.5.12-r1']])]),
        $run('runtime:use', '8.5'), $run('runtime:use', '8.4'), $runIn('app', ['PAM_HOME' => '../pam/runtime/../'], 'runtime:use', '8.5'));
    $add('4.3', 'runtime-use-no-channel', $android(), $run('runtime:use', '8.4'), $run('runtime:update'));
    $add('4.3', 'runtime-use-rewrites', $android(['manifest' => "{\"version\":1,\"plugins\":{\"z\":[1.5e300,-0.0,1e2,12345678901234567890],\"a\":{}},\"applicationId\":\"dev.pam.showcase\",\"name\":\"Pam \\u00e9\",\"entry\":\"index.php\",\"runtime\":{\"php\":\"8.5\",\"extra\":true},\"runtime\":{\"php\":\"8.5\"}}"]),
        $run('runtime:use', '8.5'));
    $add('4.3', 'runtime-use-invalid-json', $android(['manifest' => "{\"version\":1,"]), $run('runtime:use', '8.5'));
    $add('4.3', 'runtime-use-null-manifest', $android(['manifest' => 'null']), $run('runtime:use', '8.5'));
    $add('4.3', 'runtime-use-readonly', $android(['readonly' => 'app']), $run('runtime:use', '8.5'), $run('runtime:update'));
    $add('4.3', 'runtime-update-broken-catalog', $android(['catalog' => '{"schemaVersion":1}']), $run('runtime:update'), $run('prepare'));

    // runtime:install: downloads through the curl stub (local fixtures).
    $downloads = static fn (array $options = []): Closure => static function (string $work, array &$environment) use ($android, $options, $version): void {
        $setup = $android(($options['layout'] ?? []) + ['tools' => ['curl' => parity_curl_stub()]]);
        $setup($work, $environment);
        parity_download_fixtures($work, $version, $options);
    };
    $add('4.3', 'runtime-install', $downloads(), $run('runtime:install'), $run('runtime:install'), $run('doctor'));
    $add('4.3', 'runtime-install-ready', $android(['ready' => true]), $run('runtime:install'));
    $add('4.3', 'runtime-install-engines-only', $downloads(['layout' => ['ready' => true, 'engine' => 'stale']]), $run('runtime:install'));
    $add('4.3', 'runtime-install-mirror', $downloads(), $runIn('app', ['PAM_RELEASE_BASE_URL' => 'https://mirror.example/pam//'], 'runtime:install'));
    $add('4.3', 'runtime-install-http-mirror', $downloads(), $runIn('app', ['PAM_RELEASE_BASE_URL' => 'http://mirror.example/pam'], 'runtime:install'));
    $add('4.3', 'runtime-install-empty-mirror', $downloads(), $runIn('app', ['PAM_RELEASE_BASE_URL' => ''], 'runtime:install'));
    $add('4.3', 'runtime-install-curl-fails', $android(), $run('runtime:install'));
    $add('4.3', 'runtime-install-no-curl', $android(['missingTools' => ['curl']]), $run('runtime:install'));
    $add('4.3', 'runtime-install-no-tar', $downloads(['layout' => ['missingTools' => ['tar']]]), $run('runtime:install'));
    foreach ([
        'checksum-mismatch' => ['checksum' => str_repeat('0', 64) . "  pam-android-runtime.tar.gz\n"],
        'checksum-name' => ['checksum' => '%s  other.tar.gz' . "\n"],
        'checksum-star' => ['checksum' => '%s *pam-android-runtime.tar.gz' . "\n"],
        'checksum-upper' => ['checksum' => '%S  pam-android-runtime.tar.gz' . "\n"],
        'checksum-extra' => ['checksum' => '%s  pam-android-runtime.tar.gz extra' . "\n"],
        'checksum-short' => ['checksum' => "abc  pam-android-runtime.tar.gz\n"],
        'checksum-large' => ['checksum' => str_repeat(' ', 5000)],
        'checksum-missing' => ['checksum' => null],
        'archive-unsafe' => ['runtimeFiles' => ['runtime/../escape' => 'x']],
        'archive-other-root' => ['runtimeFiles' => ['other/file' => 'x']],
        'archive-missing-abi' => ['abis' => ['arm64-v8a', 'x86_64']],
        'archive-corrupt' => ['runtimeArchive' => "not a tarball\n"],
        'renderer-protocol' => ['protocol' => "#define PAM_KEY 2\n"],
        'renderer-engine' => ['rendererMarker' => "1.54.16\nprotocol=x\nengine=0000000000000000\n"],
        'renderer-no-marker' => ['rendererMarker' => null],
        'renderer-empty-engine' => ['emptyEngine' => true],
        'renderer-unsafe' => ['rendererFiles' => ['pam-native-android-renderer-%v/../x' => 'x']],
        'renderer-other-root' => ['rendererFiles' => ['elsewhere/x' => 'x']],
        'renderer-no-protocol' => ['protocol' => null],
        'renderer-missing' => ['renderer' => false],
    ] as $name => $options) {
        $add('4.3', 'runtime-install-' . $name, $downloads($options), $run('runtime:install'));
    }
    $add('4.3', 'runtime-install-source-checkout', $downloads(['layout' => ['custom' => static function (string $work): void {
        file_put_contents($work . '/native/.git', "gitdir: /nonexistent\n");
    }]]), $run('runtime:install'));
}

function parity_sdk_version(string $repository): string
{
    require_once $repository . '/packages/native/src/Protocol.php';

    return \Pam\Native\Protocol::SDK_VERSION;
}

/** A fake pam-native-web compiler: writes a small web build, or fails. */
function parity_web_compiler(int $status): string
{
    return "<?php\n\$out = \$argv[array_search('--out', \$argv, true) + 1];\n"
        . "echo 'web compiler: ' . implode(' ', array_slice(\$argv, 1, 1)) . ' ' . \$argv[4] . ' ' . \$argv[5] . \"\\n\";\n"
        . ($status !== 0 ? "fwrite(STDERR, \"web build failed\\n\");\n@mkdir(\$out, 0755, true);\nfile_put_contents(\$out . '/partial.js', 'x');\nexit({$status});\n" : '')
        . "@mkdir(\$out . '/assets', 0755, true);\nfile_put_contents(\$out . '/index.html', \"<!doctype html>\\n\");\n"
        . "file_put_contents(\$out . '/assets/app.js', 'console.log(1);');\n";
}

/** vendor/autoload.php with the SDK's build-time classes (prebuild, audits). */
function parity_bundle_autoload(): string
{
    return <<<'PHP'
        <?php
        namespace Pam\Native\Internal {
            final class PamPhpCompiler
            {
                public static function prebuild(string $root, string $source): int
                {
                    $strict = getenv('PAM_NATIVE_STRICT') === '1';
                    if ($strict && is_file($source . '/Strict.fail')) {
                        fwrite(STDERR, "PAM2104 strict validation failed\n");
                        exit(4);
                    }
                    if (!$strict && is_file($source . '/Lenient.fail')) {
                        fwrite(STDERR, "PAM2105 compile failed\n");
                        exit(5);
                    }
                    @mkdir($root . '/pam-prebuilt/components', 0755, true);
                    file_put_contents($root . '/pam-prebuilt/components/home.php', "<?php return ['strict' => " . var_export($strict, true) . "];\n");
                    file_put_contents($root . '/pam-prebuilt/components/index.json', '{"mode":"' . getenv('PAM_NATIVE_MODE') . '"}');
                    return 2;
                }
            }
        }
        namespace Pam\Native\Tooling {
            final class MobileRuntimeAudit
            {
                public static function run(string $root, string $extensions): int
                {
                    fwrite(STDERR, 'runtime audit [' . $extensions . '] ' . basename(dirname($root)) . "\n");
                    return is_file($root . '/src/Audit.fail') ? 3 : 0;
                }
            }
            final class TvAudit
            {
                public static function run(string $root): int
                {
                    fwrite(STDERR, "tv audit\n");
                    return 1;
                }
            }
        }

        PHP;
}

function parity_android_feature_manifest(): string
{
    return parity_manifest([
        'name' => 'Pam: Features=1 \\ ok',
        'versionCode' => 42,
        'versionName' => '2.0.0-beta:1',
        'targets' => ['android', 'android-tv', 'ios'],
        'devErrorOverlay' => 'always',
        'android' => [
            'debugApplicationIdSuffix' => '.qa', 'debugFirebase' => false, 'benchmarkApplicationIdSuffix' => '.bench',
            'permissions' => ['android.permission.CAMERA', 'android.permission.READ_EXTERNAL_STORAGE', 'android.permission.WRITE_EXTERNAL_STORAGE', 'android.permission.BLUETOOTH_ADMIN', 'android.permission.ACCESS_NETWORK_STATE', 'android.permission.CAMERA'],
            'deepLinks' => [['scheme' => 'pam', 'host' => 'open'], ['scheme' => 'https', 'host' => 'pam.example', 'pathPrefix' => '/app', 'autoVerify' => true]],
            'shareTargets' => ['text/plain', 'image/*'],
            'orientations' => ['landscapeLeft', 'landscapeRight'],
            'queries' => ['packages' => ['com.whatsapp'], 'intents' => [['action' => 'android.intent.action.SEND', 'mimeType' => 'text/plain'], ['action' => 'android.intent.action.DIAL', 'scheme' => 'tel'], ['action' => 'android.intent.action.MAIN']]],
            'pictureInPicture' => true,
            'safeAreaBottomFallback' => 200,
            'icon' => ['foreground' => 'art/fg.png', 'background' => 'art/bg.png', 'monochrome' => 'art/mono.png'],
            'tv' => ['banner' => 'art/banner.png'],
        ],
        'appearance' => [
            'splash' => ['logo' => 'art/logo.png', 'darkLogo' => 'art/logo-dark.png', 'size' => 120],
            'defaultMode' => 'dark', 'legacyStartingWindow' => 'none', 'firstFrame' => 'window',
            'light' => ['background' => '#FAFAFA', 'statusBar' => '#123'],
            'dark' => ['background' => '#000000', 'navigationBar' => '#EEEEEE', 'splashBackground' => '#1e1e1e'],
        ],
        'links' => ['schemes' => ['features'], 'hosts' => ['features.example']],
        'linking' => ['openSchemes' => ['whatsapp', 'tg']],
        'modules' => [['name' => 'app.clock', 'class' => 'dev.pam.showcase.ClockModule'], ['name' => 'app.weird_name-2', 'class' => 'dev.pam.showcase.Weird']],
        'views' => [['name' => 'app-map', 'class' => 'dev.pam.showcase.MapFactory']],
    ]);
}

/** Image layers and logos (bytes only matter: they are copied). */
function parity_android_feature_files(): array
{
    $png = static fn (string $tag): string => "\x89PNG\r\n\x1a\n" . str_repeat($tag, 64);

    return [
        'app/art/fg.png' => $png('fg'), 'app/art/bg.png' => $png('bg'), 'app/art/mono.png' => $png('mono'),
        'app/art/fg.webp' => 'RIFFwebpfg', 'app/art/logo.png' => $png('logo'), 'app/art/logo-dark.png' => $png('dark'),
        'app/art/logo.webp' => 'RIFFwebplogo', 'app/art/banner.png' => $png('banner'),
    ];
}

function parity_plugin_files(): array
{
    $root = 'app/vendor/pam-community/example-plugin/';

    return [
        $root . 'libs/x.aar' => "aar\n", $root . 'android/res/values/strings.xml' => "<resources />\n",
        $root . 'android/assets/data.txt' => "data\n", $root . 'android/jni/arm64-v8a/libx.so' => "so\n",
        $root . 'android/AndroidManifest.xml' => "<manifest />\n", $root . 'android/rules.pro' => "-keep class x\n",
        $root . 'ios/Sources/Echo.swift' => "struct Echo {}\n", $root . 'ios/Sources/Nested/Badge.swift' => "struct Badge {}\n",
        $root . 'ios/Resources/strings.json' => "{}\n", $root . 'ios/App.entitlements' => "<plist/>\n",
        $root . 'ios/Info.plist' => "<plist/>\n", $root . 'ios/Share/Share.swift' => "struct Share {}\n",
    ];
}

/** @return list<array{0: string, 1: array<string, string>}> plugin descriptor and extra files */
function parity_android_broken_plugins(): array
{
    return [
        [parity_plugin(['android' => ['localAars' => ['libs/x.jar']]]), ['app/vendor/pam-community/example-plugin/libs/x.jar' => 'jar']],
        [parity_plugin(['android' => ['localAars' => ['libs/missing.aar']]]), []],
        [parity_plugin(['android' => ['resourceDirs' => ['android/rules.pro']]]), []],
        [parity_plugin(['android' => ['sourceDirs' => ['android/missing']]]), []],
        [parity_plugin(['android' => ['manifest' => 'android/missing.xml']]), []],
        [parity_plugin(['android' => ['consumerRules' => 'android/missing.pro']]), []],
        [parity_plugin(['ios' => ['sourceDirs' => ['ios/missing']]]), []],
        [parity_plugin(['ios' => ['entitlements' => 'ios/missing.entitlements']]), []],
        [parity_plugin(['ios' => ['swiftPackages' => [
            ['url' => 'https://github.com/example/Charts.git', 'requirement' => ['kind' => 1, 'value' => '5.0.0'], 'products' => ['Charts']],
            ['url' => 'https://github.com/example/Charts.git', 'requirement' => ['kind' => 2, 'value' => '5.0.0'], 'products' => ['Charts']],
        ]]]), []],
        [parity_plugin(['ios' => ['swiftPackages' => [['url' => 'https://github.com/example/Charts', 'requirement' => ['kind' => 3, 'value' => 'main'], 'products' => ['Charts']]]]]), []],
        [parity_plugin(['ios' => ['swiftPackages' => [
            ['url' => 'https://github.com/example/Same.git', 'requirement' => ['kind' => 4, 'value' => 'abc'], 'products' => ['Same']],
            ['url' => 'https://github.com/example/Other.git', 'requirement' => ['kind' => 3, 'value' => 'main'], 'products' => ['Other', 'OtherKit']],
        ], 'resourceDirs' => ['ios/Resources']]]), []],
        [parity_plugin(['ios' => ['sourceDirs' => ['ios/Sources', 'ios/Sources/Nested']]]), []],
        [parity_plugin([], ['android', 'modules', 'views']), []],
        [parity_plugin(['android' => ['namespace' => null], 'modules' => [], 'views' => []], ['php']), []],
    ];
}

function parity_installed_without_sdk(): string
{
    $installed = json_decode(parity_installed('0.1.0', true), true);
    array_pop($installed['packages']);

    return json_encode($installed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

/** @return array<string, Closure> broken Android host templates */
function parity_android_broken_templates(): array
{
    $edit = static fn (string $file, string $search, string $replace): Closure => static function (string $work) use ($file, $search, $replace): void {
        $path = $work . '/native/android/' . $file;
        file_put_contents($path, str_replace($search, $replace, (string) file_get_contents($path)));
    };
    $manifest = 'app/src/main/AndroidManifest.xml';

    return [
        'no-queries-marker' => $edit($manifest, '<!-- pam-native:queries:start -->', ''),
        'no-queries-end' => $edit($manifest, '<!-- pam-native:queries:end -->', ''),
        'no-tv-marker' => $edit($manifest, '<!-- pam-native:tv-features:end -->', ''),
        'no-share-marker' => $edit($manifest, '<!-- pam-native:share-targets:start -->', ''),
        'no-share-end' => $edit($manifest, '<!-- pam-native:share-targets:end -->', ''),
        'no-application' => $edit($manifest, '    <application', '  <application'),
        'no-activity' => $edit($manifest, 'android:name=".PamActivity"', 'android:name=".Other"'),
        'no-queries-element' => $edit($manifest, '    </queries>', '  </queries>'),
        'no-manifest' => static function (string $work) use ($manifest): void {
            unlink($work . '/native/android/' . $manifest);
        },
        'invalid-utf8' => $edit($manifest, '<!-- pam-native:queries:start -->', "<!-- pam-native:queries:start -->\xff"),
        'template-missing' => static function (string $work): void {
            parity_remove($work . '/native/android/app');
        },
    ];
}

function parity_remove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            parity_remove($path . '/' . $entry);
        }
    }
    rmdir($path);
}

/** curl stub: serves `$PAM_STUB_CONFIG/downloads/<URL basename>` to `--output`. */
function parity_curl_stub(): string
{
    return 'out=; url=; while [ $# -gt 0 ]; do case "$1" in --output|--max-filesize|--proto) [ "$1" = --output ] && out="$2"; shift 2;; -*) shift;; *) url="$1"; shift;; esac; done'
        . "\n" . 'source="$PAM_STUB_CONFIG/downloads/${url##*/}"'
        . "\n" . 'if [ ! -f "$source" ]; then printf \'curl: (22) The requested URL returned error: 404\n\' >&2; exit 22; fi'
        . "\n" . '/bin/cp "$source" "$out"';
}

/** Runtime and renderer release archives the curl stub serves. */
function parity_download_fixtures(string $work, string $version, array $options): void
{
    $downloads = $work . '/stub/downloads';
    @mkdir($downloads, 0755, true);
    $build = $work . '/stub/build';
    // Runtime bundle.
    $files = ['runtime/catalog.json' => parity_catalog()];
    foreach ($options['abis'] ?? array_keys(PARITY_ABIS) as $abi) {
        foreach (['lib/libphp.a', 'include/php/main/php.h', 'include/php/sapi/embed/php_embed.h'] as $file) {
            $files['runtime/android/' . PARITY_RUNTIME . '/' . $abi . '/' . $file] = "downloaded {$abi} {$file}\n";
        }
    }
    $files += $options['runtimeFiles'] ?? [];
    $archive = $downloads . '/pam-android-runtime.tar.gz';
    if (isset($options['runtimeArchive'])) {
        file_put_contents($archive, $options['runtimeArchive']);
    } else {
        parity_tarball($build . '/runtime', $files, $archive);
    }
    $sha = hash_file('sha256', $archive);
    if (!array_key_exists('checksum', $options)) {
        file_put_contents($archive . '.sha256', $sha . "  pam-android-runtime.tar.gz\n");
    } elseif ($options['checksum'] !== null) {
        file_put_contents($archive . '.sha256', str_replace(['%s', '%S'], [$sha, strtoupper($sha)], $options['checksum']));
    }
    // Renderer bundle.
    if (($options['renderer'] ?? true) === false) {
        return;
    }
    $root = 'pam-native-android-renderer-' . $version;
    $protocolSource = array_key_exists('protocol', $options) ? $options['protocol'] : (string) file_get_contents($work . '/native/engine/include/pam_native_keys.h');
    $files = [];
    foreach (PARITY_ABIS as $target) {
        $files[$root . '/target/' . $target . '/release/libpam_native_engine.a'] = ($options['emptyEngine'] ?? false) && $target === 'i686-linux-android' ? '' : "!<arch>\ndownloaded {$target}\n";
    }
    if ($protocolSource !== null) {
        $files[$root . '/engine/include/pam_native_keys.h'] = $protocolSource;
    }
    $marker = array_key_exists('rendererMarker', $options) ? $options['rendererMarker'] : $version . "\nprotocol=x\nengine=" . parity_engine_fingerprint($work . '/native') . "\n";
    if ($marker !== null) {
        $files[$root . '/target/pam-native-engine-version'] = $marker;
    }
    foreach ($options['rendererFiles'] ?? [] as $path => $contents) {
        $files[str_replace('%v', $version, $path)] = $contents;
    }
    $archive = $downloads . '/' . $root . '.tar.gz';
    parity_tarball($build . '/renderer', $files, $archive);
    file_put_contents($archive . '.sha256', hash_file('sha256', $archive) . '  ' . $root . ".tar.gz\n");
}

/** A reproducible .tar.gz of `$files` (paths may be unsafe: tar keeps them). */
function parity_tarball(string $directory, array $files, string $archive): void
{
    @mkdir($directory, 0755, true);
    $names = [];
    foreach ($files as $path => $contents) {
        $target = $directory . '/' . $path;
        @mkdir(dirname($target), 0755, true);
        file_put_contents($target, $contents);
        touch($target, 0);
        $names[] = $path;
    }
    $list = $directory . '.list';
    file_put_contents($list, implode("\n", $names) . "\n");
    // The list holds files only, so both tars write them in list order. macOS
    // ships bsdtar (no --sort/--mtime/--owner): the files carry mtime 0 above.
    $gnu = str_contains((string) shell_exec('/usr/bin/tar --version 2>/dev/null'), 'GNU tar');
    $command = sprintf(
        $gnu
            ? '/usr/bin/tar -P --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner --format=gnu -C %s -cf - -T %s | gzip -n -9 > %s'
            : '/usr/bin/tar -P --uid 0 --gid 0 --numeric-owner --format=gnutar -C %s -cf - -T %s | gzip -n -9 > %s',
        escapeshellarg($directory),
        escapeshellarg($list),
        escapeshellarg($archive),
    ) . ' 2>/dev/null';
    exec($command, $output, $status);
    if ($status !== 0) {
        throw new RuntimeException('cannot build ' . $archive);
    }
    unlink($list);
    exec('rm -rf ' . escapeshellarg($directory));
}

function parity_engine_fingerprint(string $nativeHome): string
{
    $listing = '';
    foreach (['engine/include/pam_native_keys.h', 'engine/src/engine.c', 'engine/src/layout/flex.c'] as $file) {
        $listing .= hash_file('sha256', $nativeHome . '/' . $file) . '  ' . $file . "\n";
    }

    return substr(hash('sha256', $listing), 0, 16);
}
