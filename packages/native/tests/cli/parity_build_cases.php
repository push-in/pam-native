<?php

declare(strict_types=1);

/*
 * Stage 4.4 cases of the CLI parity harness: Android `build`, `package`,
 * `run`, `benchmark`, `profile`, `logs`, `devices`, `screenshot`,
 * `devtools`, `diagnostics`, `update:bundle` and `doctor --fix`.
 *
 * Nothing real runs: `adb`, `cargo`, `rustup` and `sdkmanager` are recording
 * stubs, and the Android host template's `gradlew` is replaced by a stub
 * that logs its arguments, GRADLE_USER_HOME and directory, then writes the
 * APK/AAB the task names. The comparison covers the recorded command lines,
 * the output and the whole tree (dist artifacts, checksums, metadata).
 */

/** @param Closure $add (stage, name, setup, ...commands) */
function parity_build_cases(Closure $add, Closure $layout, string $repository): void
{
    $run = static fn (string ...$args): array => ['args' => $args];
    $runIn = static fn (string $cwd, array $env, string ...$args): array => ['args' => $args, 'env' => $env, 'cwd' => $cwd];
    $step = static fn (Closure $change): array => ['step' => $change];
    $signed = [
        'PAM_ANDROID_KEYSTORE' => '../secrets/release.jks', 'PAM_ANDROID_KEY_ALIAS' => 'upload',
        'PAM_ANDROID_KEYSTORE_PASSWORD' => 'stub', 'PAM_ANDROID_KEY_PASSWORD' => 'stub',
    ];
    // A ready layout (runtimes, SDK packages, engines) with the Android
    // template, a healthy device and a stub Gradle.
    $device = static fn (array $options = [], array $adb = [], ?string $gradle = null): Closure => static function (string $work, array &$environment) use ($layout, $options, $adb, $gradle): void {
        $custom = $options['custom'] ?? null;
        $options['custom'] = static function (string $work) use ($custom, $gradle): void {
            parity_gradlew_stub($work . '/native/android/gradlew');
            if ($gradle !== null) {
                file_put_contents($work . '/stub/gradlew.sh', $gradle);
            }
            if ($custom !== null) {
                $custom($work);
            }
        };
        $options['tools'] = ($options['tools'] ?? []) + ['adb' => parity_adb_stub($adb), 'cargo' => parity_cargo_stub()];
        $setup = $layout(['template' => true, 'ready' => true, 'keystore' => true] + $options);
        $setup($work, $environment);
    };
    $write = static fn (array $files): array => $step(static function (string $work) use ($files): void {
        foreach ($files as $path => $contents) {
            @mkdir(dirname($work . '/' . $path), 0755, true);
            file_put_contents($work . '/' . $path, $contents);
        }
    });

    // build.
    $add('4.4', 'build-showcase', $device(),
        $run('build'), $run('build', '--release'), $run('build', '--benchmark'), $run('mobile', 'build', '.', '--abi', 'x86_64', '--benchmark', '--abi', 'arm64'));
    $add('4.4', 'build-tv', $device(['example' => 'tv']), $run('build', '--abi', 'arm64-v8a'), $run('build', '--release'));
    $add('4.4', 'build-features', $device(['manifest' => parity_android_feature_manifest(), 'files' => parity_android_feature_files()]),
        $run('build', '--abi', 'arm64-v8a'), $run('build', '--benchmark', '--abi', 'arm64-v8a'));
    $add('4.4', 'build-community-plugin', $device(['example' => 'community-plugin-host']), $run('build', '--abi', 'x86_64'));
    $add('4.4', 'build-options', $device(),
        $run('build', '--bogus'), $run('build', '--abi'), $run('build', '--abi', 'mips'), $run('build', '.', '..'), $run('build', 'missing'),
        $run('package', '--bogus'), $run('package', '.', 'x'), $run('run', '--abi', 'mips'), $run('run', '--bogus'),
        $run('build', '--benchmark=1'), $run('build', "--abi\xff"));
    $add('4.4', 'build-debug-not-isolated', $device(['firebase' => true]), $run('build'), $run('build', '--release'));
    $add('4.4', 'build-subdirectory', $device(), $runIn('app/src', [], 'build', '..', '--abi', 'x86'), $runIn('.', [], 'build', 'app/', '--release'));
    $add('4.4', 'build-gradle-fails', $device([], [], "printf 'FAILURE: Build failed\\n' >&2; exit 3\n"), $run('build'), $run('build', '--release'));
    $add('4.4', 'build-gradle-unsigned', $device([], [], parity_gradle_variant('unsigned')), $run('build', '--release'), $run('build'));
    $add('4.4', 'build-gradle-no-apk', $device([], [], parity_gradle_variant('none')), $run('build'));
    $add('4.4', 'build-gradle-output', $device([], [], "printf 'line one\\r\\nno newline' ; printf 'warn\\n' >&2; printf 'bad \\377 line\\nafter\\n' >&2\n"), $run('build'));
    $add('4.4', 'build-gradle-transient', $device([], [], "if [ ! -f \"\$PAM_STUB_CONFIG/retried\" ]; then : > \"\$PAM_STUB_CONFIG/retried\"; printf 'Could not GET x. Received status code 503 from server: Service Unavailable\\n'; exit 1; fi\n"), $run('build'));
    $add('4.4', 'build-gradle-not-executable', $device(['custom' => static function (string $work): void {
        chmod($work . '/native/android/gradlew', 0644);
    }]), $run('build'));
    $add('4.4', 'build-gradle-home', $device(),
        $runIn('app', ['PAM_NATIVE_GRADLE_HOME' => '/opt/gradle-home'], 'build'), $runIn('app', ['GRADLE_USER_HOME' => ''], 'build'),
        $runIn('app', ['XDG_CACHE_HOME' => '../xdg'], 'build'), $runIn('app', ['XDG_CACHE_HOME' => '/xdg/'], 'build'),
        $runIn('app', ['HOME' => ''], 'build'), $runIn('app', ['HOME' => null], 'build'));
    $add('4.4', 'build-cleanup', $device(), $write([
        'app/.pam-native/android/build/old.txt' => str_repeat('x', 3000), 'app/.pam-native/gradle-home/caches/a/b.bin' => str_repeat('y', 2 * 1024 * 1024),
        'app/.pam-native/gradle-home/daemon/log' => 'z', 'app/.pam-native/gradle-home/keep/kept.txt' => 'kept',
    ]), $run('build'), $step(static function (string $work): void {
        symlink('../../../secrets', $work . '/app/.pam-native/gradle-home/workers');
    }), $run('build'));
    $add('4.4', 'build-cleanup-fails', $device([], [], "printf 'FAILURE\\n'; exit 1\n"), $write(['app/.pam-native/gradle-home/notifications' => "a file\n"]), $run('build'),
        $step(static function (string $work): void {
            unlink($work . '/stub/gradlew.sh');
        }), $run('build'));
    $add('4.4', 'build-dist-file', $device(), $write(['app/dist' => "file\n"]), $run('build'));
    $add('4.4', 'build-dist-readonly', $device(['readonly' => 'app/dist']), $run('build'));
    $add('4.4', 'build-runtime-missing', $device(['catalog' => parity_catalog(['channels' => ['8.5' => '8.5.12-r1', '8.4' => '8.4.27-r1']]), 'manifest' => parity_manifest(['runtime' => ['php' => '8.4']])]),
        $run('build', '--abi', 'arm64-v8a'), $run('build', '--abi', 'x86'));
    $add('4.4', 'build-runtime-downloads', static function (string $work, array &$environment) use ($device, $repository): void {
        $setup = $device(['custom' => static function (string $work): void {
            parity_remove($work . '/pam/runtime/android');
        }, 'tools' => ['curl' => parity_curl_stub()]]);
        $setup($work, $environment);
        parity_download_fixtures($work, parity_sdk_version($repository), []);
    }, $run('build', '--abi', 'arm64-v8a'));

    // SDK packages through sdkmanager.
    $sdkmanager = static fn (string $behaviour): string => "#!/bin/sh\n{ printf 'sdkmanager'; for argument in \"\$@\"; do printf ' %s' \"\$argument\"; done; printf ' [ANDROID_SDK_ROOT=%s]\\n' \"\$ANDROID_SDK_ROOT\"; } >> \"\$PAM_STUB_LOG\"\n" . $behaviour . "\n";
    $noNdk = static function (string $work): void {
        parity_remove($work . '/sdk/ndk');
    };
    $add('4.4', 'sdk-packages-no-manager', $device(['custom' => $noNdk]), $run('build'), $run('doctor', '--fix'));
    foreach (['cmdline-tools/latest/bin', 'tools/bin', 'cmdline-tools/9.0/bin', 'cmdline-tools/12.0/bin'] as $index => $directory) {
        $add('4.4', 'sdk-packages-' . $index, $device(['custom' => static function (string $work) use ($noNdk, $directory, $sdkmanager): void {
            $noNdk($work);
            foreach ($directory === 'cmdline-tools/12.0/bin' ? ['cmdline-tools/9.0/bin', $directory] : [$directory] as $path) {
                @mkdir($work . '/sdk/' . $path, 0755, true);
                file_put_contents($work . '/sdk/' . $path . '/sdkmanager', $sdkmanager("printf 'installed by %s\\n' \"\$0\""));
                chmod($work . '/sdk/' . $path . '/sdkmanager', 0755);
            }
        }]), $run('build', '--abi', 'arm64-v8a'), $run('doctor', '--fix'), $run('doctor', '.', '--fix', '--fix'));
    }
    $add('4.4', 'sdk-packages-fail', $device(['custom' => static function (string $work) use ($noNdk, $sdkmanager): void {
        $noNdk($work);
        mkdir($work . '/sdk/cmdline-tools/latest/bin', 0755, true);
        file_put_contents($work . '/sdk/cmdline-tools/latest/bin/sdkmanager', $sdkmanager('case "$1" in --licenses) exit 0;; *) exit 1;; esac'));
        chmod($work . '/sdk/cmdline-tools/latest/bin/sdkmanager', 0755);
    }]), $run('build'), $run('doctor', '--fix'));
    $add('4.4', 'sdk-licenses-rejected', $device(['custom' => static function (string $work) use ($noNdk, $sdkmanager): void {
        $noNdk($work);
        mkdir($work . '/sdk/cmdline-tools/latest/bin', 0755, true);
        file_put_contents($work . '/sdk/cmdline-tools/latest/bin/sdkmanager', $sdkmanager('exit 1'));
        chmod($work . '/sdk/cmdline-tools/latest/bin/sdkmanager', 0755);
    }]), $run('doctor', '--fix'), $run('doctor', '--fix', '--bogus'));
    $add('4.4', 'sdk-manager-not-executable', $device(['custom' => static function (string $work) use ($noNdk): void {
        $noNdk($work);
        mkdir($work . '/sdk/cmdline-tools/latest/bin', 0755, true);
        file_put_contents($work . '/sdk/cmdline-tools/latest/bin/sdkmanager', "#!/bin/sh\n");
    }]), $run('build'), $run('doctor', '--fix'));
    $add('4.4', 'doctor-fix-ready', $device(), $run('doctor', '--fix'), $run('mobile', 'doctor', '--fix', '.'));

    // The engine: prebuilt, stale or a source checkout built with Cargo.
    $checkout = static fn (array $extra = []): array => ['custom' => static function (string $work) use ($extra): void {
        file_put_contents($work . '/native/.git', "gitdir: /nonexistent\n");
        if (!in_array('no-linker', $extra, true)) {
            $bin = $work . '/sdk/ndk/27.1.12297006/toolchains/llvm/prebuilt/linux-x86_64/bin';
            mkdir($bin, 0755, true);
            foreach (['aarch64-linux-android24-clang', 'x86_64-linux-android24-clang', 'armv7a-linux-androideabi24-clang', 'i686-linux-android24-clang'] as $clang) {
                file_put_contents($bin . '/' . $clang, "#!/bin/sh\n");
            }
        }
        if (in_array('no-engine', $extra, true)) {
            parity_remove($work . '/native/target/x86_64-linux-android');
        }
    }];
    $add('4.4', 'engine-checkout', $device($checkout()), $run('build', '--abi', 'arm64-v8a', '--abi', 'x86_64'), $run('build', '--abi', 'armv7'));
    $add('4.4', 'engine-checkout-no-protocol', $device($checkout() + ['tools' => []]), $step(static function (string $work): void {
        unlink($work . '/native/engine/include/pam_native_keys.h');
    }), $run('build', '--abi', 'arm64-v8a'));
    $add('4.4', 'engine-checkout-no-linker', $device($checkout(['no-linker'])), $run('build', '--abi', 'arm64-v8a'));
    $add('4.4', 'engine-checkout-missing-target', $device($checkout()), $run('build', '--abi', 'x86'), $run('build', '--abi', 'armeabi-v7a'));
    $add('4.4', 'engine-checkout-rustup-fails', $device($checkout() + ['tools' => ['rustup' => "printf 'error\\n' >&2; exit 1"]]), $run('build', '--abi', 'arm64-v8a'));
    $add('4.4', 'engine-checkout-no-rustup', $device($checkout() + ['missingTools' => ['rustup']]), $run('build', '--abi', 'arm64-v8a'));
    $add('4.4', 'engine-checkout-no-cargo', $device($checkout() + ['missingTools' => ['cargo']]), $run('build', '--abi', 'arm64-v8a'));
    $add('4.4', 'engine-checkout-cargo-fails', $device($checkout() + ['tools' => ['cargo' => parity_cargo_stub() . "\nexit 101"]]), $run('build', '--abi', 'arm64-v8a'));
    $add('4.4', 'engine-stale', $device(['engine' => 'stale']), $run('build', '--abi', 'arm64-v8a'));
    $add('4.4', 'engine-stale-downloads', static function (string $work, array &$environment) use ($device, $repository): void {
        $setup = $device(['engine' => 'stale', 'tools' => ['curl' => parity_curl_stub()]]);
        $setup($work, $environment);
        parity_download_fixtures($work, parity_sdk_version($repository), []);
    }, $run('build', '--abi', 'arm64-v8a'));

    // package.
    $add('4.4', 'package-unsigned', $device(), $run('package'), $runIn('app', ['PAM_ANDROID_KEYSTORE' => '../secrets/release.jks'], 'package'));
    $add('4.4', 'package-missing-keystore', $device(), $runIn('app', ['PAM_ANDROID_KEYSTORE' => '../secrets/missing.jks'] + $signed, 'package'));
    $add('4.4', 'package-signed', $device(['manifest' => parity_manifest(['name' => 'Pam Ünïcode: App!', 'versionName' => '1.2.3', 'versionCode' => 7])]),
        $runIn('app', $signed, 'package'), $runIn('app', $signed, 'package', '--release', '--abi', 'arm64-v8a'), $runIn('app', $signed, 'mobile', 'package', '.'));
    $add('4.4', 'package-tv', $device(['example' => 'tv']), $runIn('app', $signed, 'package'));
    $add('4.4', 'package-bundle-fails', $device([], [], "case \"\$1\" in :app:bundleRelease) printf 'bundle failed\\n' >&2; exit 2;; esac\n"), $runIn('app', $signed, 'package'));
    $add('4.4', 'package-no-aab', $device([], [], "case \"\$1\" in :app:bundleRelease) exit 0;; esac\n"), $runIn('app', $signed, 'package'));
    $add('4.4', 'package-unsigned-apk', $device([], [], parity_gradle_variant('unsigned')), $runIn('app', $signed, 'package'));

    // run.
    $add('4.4', 'run-debug', $device(), $run('run'), $run('run', '--release'), $run('run', '--abi', 'x86_64'), $run('mobile', 'run', '.', '--release', '--abi', 'x86_64'));
    $add('4.4', 'run-benchmark-suffix', $device(['manifest' => parity_manifest(['android' => ['benchmarkApplicationIdSuffix' => '.bench', 'debugApplicationIdSuffix' => '.qa']])]), $run('run'), $run('run', '--release'));
    $add('4.4', 'run-no-device', $device([], ['shell getprop ro.product.cpu.abi' => "printf 'error: no devices/emulators found\\n' >&2; exit 1"]), $run('run'), $run('benchmark'), $run('profile'));
    $add('4.4', 'run-device-abi', $device([], ['shell getprop ro.product.cpu.abi' => "printf '  x86\\r\\n'"]), $run('run'));
    $add('4.4', 'run-device-unknown-abi', $device([], ['shell getprop ro.product.cpu.abi' => "printf 'mips\\n'"]), $run('run'), $run('benchmark'));
    $add('4.4', 'run-no-adb', $device(['missingTools' => ['adb']]), $run('run'), $run('logs'), $run('devices'), $run('screenshot'), $run('devtools'), $run('diagnostics'), $run('benchmark'));
    $add('4.4', 'run-install-fails', $device([], ['install*' => "printf 'Performing Streamed Install\\n'; printf 'adb: failed to install: Failure [INSTALL_FAILED_UPDATE_INCOMPATIBLE]\\n' >&2; exit 1"]), $run('run'));
    $add('4.4', 'run-install-transient', $device([], ['install -r *' => "printf 'adb: failed: Broken pipe\\n' >&2; exit 1", 'install --no-streaming *' => "printf 'Success\\n'"]), $run('run'));
    $add('4.4', 'run-services-slow', $device([], ['shell service check package' => "if [ -f \"\$PAM_STUB_CONFIG/booted\" ]; then printf 'Service package: found\\n'; else : > \"\$PAM_STUB_CONFIG/booted\"; printf 'Service package: not found\\n'; fi"]), $run('run'));
    $add('4.4', 'run-settings-not-ready', $device([], ['shell settings get global device_provisioned' => "if [ -f \"\$PAM_STUB_CONFIG/provisioned\" ]; then printf '1\\n'; else : > \"\$PAM_STUB_CONFIG/provisioned\"; printf 'null\\n'; printf 'cmd: Failure calling service settings\\n' >&2; fi"]), $run('run'));
    $add('4.4', 'run-launch-fails', $device([], ['shell am start *' => "printf 'Starting: Intent\\n'; printf 'Error: Activity not started, unknown error code -91\\n' >&2; exit 1"]), $run('run'));
    $add('4.4', 'run-launch-transient', $device([], ['shell am start *' => "if [ -f \"\$PAM_STUB_CONFIG/launched\" ]; then printf 'Status: ok\\n'; else : > \"\$PAM_STUB_CONFIG/launched\"; printf 'Error type 3\\nError: Activity class {x} does not exist.\\n'; exit 1; fi"]), $run('run'));
    $add('4.4', 'run-build-fails', $device([], [], "exit 1\n"), $run('run'));

    // logs, devices, screenshot, devtools.
    $add('4.4', 'device-commands', $device(), $run('logs'), $run('devices'), $run('devtools'), $run('mobile', 'logs', '.'), $run('devices', '.', 'x'), $run('logs', 'missing'));
    $add('4.4', 'device-not-running', $device([], ['shell pidof *' => "printf '\\n'; exit 1"]), $run('logs'), $run('devtools'), $run('diagnostics'), $run('android:diagnostics'));
    $add('4.4', 'device-empty-pid', $device([], ['shell pidof *' => "printf ' \\n'"]), $run('logs'), $run('devtools'));
    $add('4.4', 'device-commands-fail', $device([], ['logcat *' => 'exit 130', 'devices -l' => "printf 'adb server failed\\n' >&2; exit 1", 'shell am broadcast *' => 'exit 255']),
        $run('logs'), $run('devices'), $run('devtools'), $run('diagnostics'));
    $add('4.4', 'device-commands-debug-id', $device(['firebase' => true, 'manifest' => parity_manifest(['android' => ['debugApplicationIdSuffix' => '.qa']])]), $run('logs'), $run('devtools'), $run('diagnostics'));
    $add('4.4', 'device-commands-firebase-id', $device(['firebase' => true]), $run('logs'), $run('devtools'), $run('diagnostics'));
    $add('4.4', 'device-commands-invalid-project', $device(['manifest' => parity_manifest(['android' => ['minSdk' => 1]])]), $run('logs'), $run('devtools'), $run('diagnostics'), $run('screenshot'), $run('devices'));
    $png = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00\x01\x00\x00\x00\x01\x00\x08\x06\x00\x00\x00rest";
    $add('4.4', 'screenshot', $device([], ['exec-out screencap -p' => 'cat "$PAM_STUB_CONFIG/screen.png"'], null), $write(['stub/screen.png' => $png]),
        $run('screenshot'), $run('screenshot'), $run('screenshot', '--force'), $run('screenshot', '--output', 'shots/home.png'),
        $run('screenshot', '.', '--output', './a/b/c.png', '--force'), $run('screenshot', '--output', '/abs.png'), $run('screenshot', '--output', '../x.png'),
        $run('screenshot', '--output', 'x.jpg'), $run('screenshot', '--output'), $run('screenshot', '--bogus'), $run('screenshot', '.', '..'),
        $run('mobile', 'screenshot', '--output', 'x.PNG'), $run('screenshot', '--output', 'dir.png'), $step(static function (string $work): void {
            mkdir($work . '/app/artifacts/screenshots/dir.png/', 0755, true);
            symlink('../../secrets', $work . '/app/artifacts/escape');
            symlink('missing.png', $work . '/app/artifacts/dangling.png');
        }), $run('screenshot', '--output', 'artifacts/screenshots/dir.png', '--force'), $run('screenshot', '--output', 'artifacts/escape/x.png'),
        $run('screenshot', '--output', 'artifacts/dangling.png'), $run('screenshot', '--output', 'artifacts/dangling.png', '--force'),
        $run('screenshot', '--output', 'artifacts/screenshots/android.png/x.png'));
    $add('4.4', 'screenshot-invalid', $device([], ['exec-out screencap -p' => "printf 'not a png at all, but long enough'"]), $run('screenshot'));
    $add('4.4', 'screenshot-short', $device([], ['exec-out screencap -p' => "printf '\\211PNG\\r\\n\\032\\n'"]), $run('screenshot'));
    $add('4.4', 'screenshot-fails', $device([], ['exec-out screencap -p' => "printf '  error: device offline \\n' >&2; exit 1"]), $run('screenshot'));
    $add('4.4', 'screenshot-readonly', $device(['readonly' => 'app/artifacts/screenshots'], ['exec-out screencap -p' => 'cat "$PAM_STUB_CONFIG/screen.png"']), $write(['stub/screen.png' => $png]), $run('screenshot'));

    // diagnostics.
    $snapshot = static fn (string $json): array => ['exec-out run-as * cat cache/pam-diagnostics-*.json' => 'printf \'%s\' ' . escapeshellarg($json)];
    $valid = '{"schemaVersion":1,"surfaceCode":2,"capturedAtUnixMs":1767225600000,"timeline":[{"t":1.5,"name":"frame"},{"t":2e-7}],"zeta":"é\u0001","alpha":[1e300,-0.0,18446744073709551615]}';
    $add('4.4', 'diagnostics', $device([], $snapshot($valid)), $run('diagnostics'), $run('android:diagnostics'), $run('diagnostics', '--device', 'emulator-5554'),
        $run('mobile', 'diagnostics', '.', '--device', 'R58M:5555_x.y-z'), $run('android:diagnostics', '--device', 'abc'));
    $add('4.4', 'diagnostics-options', $device([], $snapshot($valid)), $run('diagnostics', '--device'), $run('diagnostics', '--device', ''), $run('diagnostics', '--device', 'bad serial'),
        $run('diagnostics', '--device', str_repeat('a', 129)), $run('diagnostics', '--device', str_repeat('a', 128)), $run('diagnostics', '--device', "\xff"),
        $run('diagnostics', '--device', 'a', '--device', 'b'), $run('diagnostics', '.', '..'), $run('diagnostics', '--json'), $run('diagnostics', "\xff"),
        $run('android:diagnostics', '-'), $run('diagnostics', 'missing'));
    foreach ([
        'invalid-json' => '{"schemaVersion":1,',
        'not-object' => '[1,2]',
        'schema' => '{"schemaVersion":2,"surfaceCode":2,"capturedAtUnixMs":1,"timeline":[]}',
        'schema-float' => '{"schemaVersion":1.0,"surfaceCode":2,"capturedAtUnixMs":1,"timeline":[]}',
        'surface' => '{"schemaVersion":1,"surfaceCode":1,"capturedAtUnixMs":1,"timeline":[]}',
        'captured-negative' => '{"schemaVersion":1,"surfaceCode":2,"capturedAtUnixMs":-1,"timeline":[]}',
        'timeline-long' => '{"schemaVersion":1,"surfaceCode":2,"capturedAtUnixMs":1,"timeline":[1,2,3,4,5,6,7,8,9]}',
        'timeline-object' => '{"schemaVersion":1,"surfaceCode":2,"capturedAtUnixMs":1,"timeline":{}}',
        'timeline-eight' => '{"schemaVersion":1,"surfaceCode":2,"capturedAtUnixMs":18446744073709551615,"timeline":[1,2,3,4,5,6,7,8]}',
        'too-large' => '{"schemaVersion":1,"pad":"' . str_repeat('x', 64 * 1024) . '"}',
        'trailing' => '{"schemaVersion":1,"surfaceCode":2,"capturedAtUnixMs":1,"timeline":[]} x',
    ] as $name => $json) {
        $add('4.4', 'diagnostics-' . $name, $device([], $snapshot($json)), $run('diagnostics'));
    }
    $add('4.4', 'diagnostics-never-published', $device([], ['exec-out run-as *' => 'exit 1']), $run('diagnostics'));
    $add('4.4', 'diagnostics-broadcast-fails', $device([], ['shell am broadcast *' => "printf 'Broadcasting\\n'; exit 1"]), $run('diagnostics', '--device', 'x'));

    // benchmark / profile.
    $add('4.4', 'benchmark', $device(), $run('benchmark'), $run('profile'), $run('mobile', 'benchmark', '.'), $run('profile', '.', 'x'));
    $add('4.4', 'benchmark-fails', $device([], [], "case \"\$1\" in :macrobenchmark:*) printf 'tests failed\\n' >&2; exit 1;; esac\n"), $run('benchmark'), $run('profile'));
    $add('4.4', 'benchmark-device-x86', $device(['manifest' => parity_manifest(['runtime' => ['php' => '8.4']]), 'catalog' => parity_catalog(['channels' => ['8.4' => '8.4.27-r1', '8.5' => '8.5.12-r1']])], ['shell getprop ro.product.cpu.abi' => "printf 'x86\\n'"]), $run('benchmark'));
    $add('4.4', 'benchmark-engine-checkout', $device($checkout(), ['shell getprop ro.product.cpu.abi' => "printf 'x86_64\\n'"]), $run('profile'));

    // update:bundle.
    $add('4.4', 'update-bundle', $device(), $run('update:bundle'), $run('update:bundle'), $run('update:bundle', '.', 'out/update.pna'),
        $runIn('.', [], 'update:bundle', 'app', '{work}/abs.pna'), $run('mobile', 'update:bundle', '.', 'x', 'y'), $run('update:bundle', 'missing'));
    $add('4.4', 'update-bundle-tv', $device(['example' => 'tv']), $run('update:bundle'));
    $add('4.4', 'update-bundle-prebuild', $device(['autoload' => parity_bundle_autoload()]), $run('update:bundle'));
    $add('4.4', 'update-bundle-prebuild-fails', $device(['autoload' => parity_bundle_autoload(), 'files' => ['app/src/Strict.fail' => "x\n"]]), $run('update:bundle'));
    $add('4.4', 'update-bundle-unsafe-name', $device(['manifest' => parity_manifest(['entry' => "it's.php"]), 'files' => ["app/it's.php" => "<?php\n"]]), $run('update:bundle'));
    $add('4.4', 'update-bundle-unsafe-names', $device(['files' => ['app/src/with space.php' => "<?php\n"]]), $run('update:bundle'));
    $add('4.4', 'update-bundle-utf8-name', $device(['files' => ["app/src/caf\u{e9}.php" => "<?php\n"]]), $run('update:bundle'));
    $add('4.4', 'update-bundle-entry', $device(['manifest' => parity_manifest(['entry' => 'public/main.php']), 'files' => ['app/public/main.php' => "<?php\n", 'app/index.php' => null]]), $run('update:bundle'));
    $add('4.4', 'update-bundle-readonly', $device(['readonly' => 'app/artifacts']), $run('update:bundle'));
    $add('4.4', 'update-bundle-output-dir', $device(), $write(['app/artifacts/pam-update.pna/x' => 'x']), $run('update:bundle'));
    $add('4.4', 'update-bundle-large-file', $device(['files' => ['app/assets/big.bin' => str_repeat('b', 8 * 1024 * 1024)]]), $run('update:bundle'));
}

/**
 * The adb stub: answers like a healthy, booted arm64 device. `$overrides`
 * (shell `case` patterns on the arguments after `-s SERIAL`) come first.
 */
function parity_adb_stub(array $overrides = []): string
{
    $cases = '';
    foreach ($overrides as $pattern => $behaviour) {
        $cases .= '  ' . (str_contains($pattern, '*') ? str_replace(' ', '\\ ', $pattern) : '"' . $pattern . '"') . ") {$behaviour};;\n";
    }

    return "if [ \"\$1\" = -s ]; then shift 2; fi\ncase \"\$*\" in\n{$cases}"
        . "  \"shell getprop ro.product.cpu.abi\") printf 'arm64-v8a\\n';;\n"
        . "  \"shell service check package\") printf 'Service package: found\\n';;\n"
        . "  \"shell settings get global device_provisioned\") printf '1\\n';;\n"
        . "  \"shell sm list-volumes all\") printf 'emulated;0 mounted null\\n';;\n"
        . "  install*) printf 'Performing Streamed Install\\nSuccess\\n';;\n"
        . "  shell\\ am\\ start*) printf 'Starting: Intent { cmp=%s }\\nStatus: ok\\n' \"\$6\";;\n"
        . "  shell\\ pidof*) printf '4242\\n';;\n"
        . "  logcat*) printf 'I/PamNative: frame\\n';;\n"
        . "  \"devices -l\") printf 'List of devices attached\\nemulator-5554 device product:sdk model:sdk\\n\\n';;\n"
        . "  shell\\ am\\ broadcast*) printf 'Broadcasting: Intent\\nBroadcast completed: result=0\\n';;\n"
        . "  exec-out\\ run-as*) printf '{\"schemaVersion\":1,\"surfaceCode\":2,\"capturedAtUnixMs\":1,\"timeline\":[]}';;\n"
        . "  exec-out\\ screencap*) printf '\\211PNG\\r\\n\\032\\n\\000\\000\\000\\015IHDR\\000\\000\\000\\001\\000\\000\\000\\001';;\n"
        . "  *) ;;\nesac";
}

/** cargo stub that also records the linker variables and the directory. */
function parity_cargo_stub(): string
{
    return "for name in CARGO_TARGET_AARCH64_LINUX_ANDROID_LINKER CARGO_TARGET_X86_64_LINUX_ANDROID_LINKER CARGO_TARGET_ARMV7_LINUX_ANDROIDEABI_LINKER CARGO_TARGET_I686_LINUX_ANDROID_LINKER; do\n"
        . "  eval \"value=\\\${\$name:-}\"; if [ -n \"\$value\" ]; then printf '  %s=%s\\n' \"\$name\" \"\$value\" >> \"\$PAM_STUB_LOG\"; fi\ndone\n"
        . "printf '  cwd=%s\\n' \"\$(pwd -P)\" >> \"\$PAM_STUB_LOG\"\nprintf '   Compiling pam-native-engine (stub)\\n' >&2";
}

/** Replaces the template's gradlew with a recording stub that writes the task's outputs. */
function parity_gradlew_stub(string $path): void
{
    file_put_contents($path, <<<'SH'
        #!/bin/sh
        { printf 'gradlew'; for argument in "$@"; do printf ' %s' "$argument"; done; printf ' [GRADLE_USER_HOME=%s] [cwd=%s]\n' "${GRADLE_USER_HOME-unset}" "$(pwd -P)"; } >> "$PAM_STUB_LOG"
        variant=default
        if [ -f "$PAM_STUB_CONFIG/gradlew.sh" ]; then . "$PAM_STUB_CONFIG/gradlew.sh"; fi
        printf '> Task %s\n' "$1"
        case "$1" in
          :app:assembleDebug) name=debug;;
          :app:assembleRelease) name=release;;
          :app:assembleBenchmark) name=benchmark;;
          :app:bundleRelease) /usr/bin/mkdir -p app/build/outputs/bundle/release; printf 'aab release\n' > app/build/outputs/bundle/release/app-release.aab; name=;;
          *) name=;;
        esac
        if [ -n "$name" ] && [ "$variant" != none ]; then
          /usr/bin/mkdir -p "app/build/outputs/apk/$name"
          suffix=; if [ "$variant" = unsigned ] && [ "$name" = release ]; then suffix=-unsigned; fi
          printf 'apk %s %s\n' "$name" "$suffix" > "app/build/outputs/apk/$name/app-$name$suffix.apk"
          /usr/bin/chmod 0640 "app/build/outputs/apk/$name/app-$name$suffix.apk"
        fi
        printf 'BUILD SUCCESSFUL in 1s\n'

        SH);
    chmod($path, 0755);
}

function parity_gradle_variant(string $variant): string
{
    return 'variant=' . $variant . "\n";
}
