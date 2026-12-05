<?php

declare(strict_types=1);

/*
 * Stage 4.6 (`dev`, `dev:serve`, `ios:dev`) and 4.7 (`release`,
 * `production:certify`) cases of the CLI parity harness.
 *
 * Sessions run against a fixed free port per case (PAM_NATIVE_ANDROID_DEV_PORT,
 * below the ephemeral range), never the default device ports, and are driven by ParityDevClient
 * (parity_dev.php). adb is a stub that keeps `adb reverse` mappings in a file;
 * `sh` is a pass-through for the teardown watcher (its adb calls go to the
 * stub). Gradle, apksigner, jarsigner and security are recording stubs.
 */

/** @param Closure $add (stage, name, setup, ...commands) */
function parity_dev_cases(Closure $add, Closure $layout, string $repository): void
{
    $run = static fn (string ...$args): array => ['args' => $args];
    $runIn = static fn (string $cwd, array $env, string ...$args): array => ['args' => $args, 'env' => $env, 'cwd' => $cwd];
    // Below the ephemeral range (32768-60999), so no client socket holds them.
    $port = 29_610;
    $session = static function (array $env, Closure $client, string ...$args) use (&$port): array {
        $port++;

        return ['args' => $args, 'env' => $env + ['PAM_NATIVE_ANDROID_DEV_PORT' => (string) $port], 'session' => $client, 'port' => $port];
    };
    $wait = static function (ParityDevClient $client): void {
    };
    // A ready Android layout with the template, stub Gradle, a stateful adb
    // stub and the teardown's shell.
    $device = static fn (array $options = [], array $adb = [], bool $shell = true): Closure => static function (string $work, array &$environment) use ($layout, $options, $adb, $shell): void {
        $custom = $options['custom'] ?? null;
        $options['custom'] = static function (string $work) use ($custom, $shell): void {
            parity_gradlew_stub($work . '/native/android/gradlew');
            if ($shell) {
                file_put_contents($work . '/bin/sh', "#!/bin/sh\nPATH=\"\$PATH:/usr/bin:/bin\" exec /bin/sh \"\$@\"\n");
                chmod($work . '/bin/sh', 0755);
            }
            if ($custom !== null) {
                $custom($work);
            }
        };
        $options['tools'] = ($options['tools'] ?? []) + [
            'adb' => parity_adb_stub($adb + parity_adb_reverse_stub()),
            'cargo' => parity_cargo_stub(),
            'apksigner' => "printf 'apksigner: stubbed\\n'",
            'jarsigner' => "printf 'jarsigner: stubbed\\n'",
        ];
        $setup = $layout(['template' => true, 'ready' => true, 'keystore' => true] + $options);
        $setup($work, $environment);
    };
    $events = ['PAM_DEV_EVENTS' => '1'];
    $mapped = static fn (string $target): array => ['custom' => static function (string $work) use ($target): void {
        // Another session maps dev.pam.showcase.debug's device port elsewhere.
        file_put_contents($work . '/stub/reverses', 'host-9 tcp:' . parity_device_port('dev.pam.showcase.debug') . ' ' . $target . "\n");
    }];

    // dev:serve: a whole session (sync, edits, deltas, protocol errors).
    $add('4.6', 'dev-serve-session', $device(), $session($events, static function (ParityDevClient $client): void {
        $v1 = $client->fullSync();
        $client->write('app/src/ParityEdit.php', "<?php\n// one\n");
        $v2 = $client->followChange($v1, 1);
        // Same size, same second: Rust sees a new mtime, PHP the new bytes.
        $client->write('app/src/ParityEdit.php', "<?php\n// two\n");
        $v3 = $client->followChange($v2, 2);
        $client->remove('app/src/ParityEdit.php');
        $v4 = $client->followChange($v3, 3);
        $client->get('/manifest?version=' . $v4 . '&base=' . $v1);
        $client->get('/manifest?version=' . $v1 . '&base=' . $v4);
        $client->get('/manifest?version=' . $v4 . '&base=unknown');
        $client->get('/manifest?version=' . $v4 . '&base=' . $v4);
        $client->get('/status?version=' . $v1 . '&delta=1');
        // Restoring a file republishes a retained version.
        $client->write('app/src/ParityEdit.php', "<?php\n// two\n");
        $v5 = $client->followChange($v4, 4);
        $client->note($v5 === $v3 ? 'restored version republished' : 'restored version differs');
        // An object whose file changed after publication ends the stream.
        $client->post('/objects', hash('sha256', "<?php\n// one\n") . "\n");
        $client->post('/objects', hash('sha256', "<?php\n// two\n") . "\r\n\r\n" . hash('sha256', "<?php\n// two\n") . "\n");
        $client->waitFor('stdout', ' sync: sent ', 5);
        // Protocol errors.
        $client->raw("BREW / HTTP/1.1\r\n\r\n", 'BREW /');
        $client->raw("GET /status HTTP/2\r\n\r\n", 'GET HTTP/2');
        $client->raw("GET /status HTTP/1.1 extra\r\n\r\n", 'extra field');
        $client->raw("POST /objects HTTP/1.1\r\nContent-Length: 2000000\r\n\r\n", 'large body');
        $client->raw("POST /objects HTTP/1.1\r\nContent-Length: x\r\n\r\n", 'bad length');
        $client->raw("GET /st\xffatus HTTP/1.1\r\n\r\n", 'not UTF-8');
        $client->raw("GET /status?version=a&version=b&&=x HTTP/1.0\r\ncontent-LENGTH: +0\r\n\r\n", 'repeated version');
        $client->get('/nope');
        $client->post('/status');
        $client->post('/manifest');
        $client->get('/objects');
        $client->get('/manifest');
        $client->get('/manifest?version=abc');
        $client->post('/objects', "xyz\n");
        $client->post('/objects', strtoupper(hash('sha256', 'x')) . "\n");
        $client->post('/objects', str_repeat('0', 64) . "\n");
        $client->post('/objects', "\xff\n");
        $client->post('/objects', '');
        $client->post('/reloaded?version=x');
        $client->post('/reloaded?version=' . $v5 . '&outcome=2&ms=+40&files=0&bytes=1');
        $client->post('/reloaded?version=' . $v5 . '&outcome=1&ms=0040&files=2&bytes=5000000');
        $client->post('/reloaded?version=short&outcome=1&ms=1&files=1');
        $client->post('/reloaded?version=' . $v5 . '&outcome=3&ms=1');
        $client->post('/reloaded?version=' . $v5 . '&outcome=1&ms=-1');
        $client->post('/reloaded?version=' . $v5 . '&outcome=1&ms=18446744073709551616');
        $client->post('/reloaded?version=' . $v5 . '&outcome=1&ms=18446744073709551615&files=18446744073709551615&bytes=18446744073709551615');
        // Native configuration changes are reported.
        $client->write('app/composer.json', "{\"name\": \"pam/parity\"}\n");
        $v6 = $client->followChange($v5, 5);
        // A file the bundle cannot carry: the scan fails, the session goes on.
        $client->write('app/src/bad name.php', "<?php\n");
        $client->waitFor('stderr', 'pam mobile dev: ', 1);
        $client->remove('app/src/bad name.php');
        $client->waitFor('stderr', '"eventCode":3,', 7);
        $client->write('app/src/Big.php', str_repeat('x', 3000));
        $client->followChange($v6, 6);
        $client->stop();
    }, 'dev:serve'));
    $add('4.6', 'dev-serve-quiet', $device(), $session(['PAM_NATIVE_DEV_NO_ADB' => '1'], static function (ParityDevClient $client): void {
        $v1 = $client->get('/status');
        $client->write('app/index.php', "<?php\necho 'parity';\n");
        $client->followChange($v1, 0, false);
        $client->stop();
    }, 'dev:serve'));
    $add('4.6', 'dev-serve-entry', $device(['manifest' => parity_manifest(['entry' => 'src/Main.php']), 'files' => ['app/src/Main.php' => "<?php\n"]]), $session($events, static function (ParityDevClient $client): void {
        $client->fullSync();
        $client->stop();
    }, 'dev:serve', '.'));
    $add('4.6', 'dev-serve-pamignore', $device(['files' => ['app/.pamignore' => "src\n# comment\n"]]), $session([], static function (ParityDevClient $client): void {
        $v1 = $client->fullSync();
        $client->write('app/src/Ignored.php', "<?php\n");
        $client->write('app/Kept.php', "<?php\n");
        $client->followChange($v1, 0, false);
        $client->stop();
    }, 'dev:serve'));
    $add('4.6', 'dev-serve-serial', $device(), $session(['ANDROID_SERIAL' => "  device-7\t"] + $events, static function (ParityDevClient $client): void {
        $client->get('/status');
        $client->stop();
    }, 'dev:serve'));
    $add('4.6', 'dev-serve-no-device', $device([], ['devices' => "printf 'List of devices attached\\nZY22\\tunauthorized\\n\\n'"]), $session([], static function (ParityDevClient $client): void {
        $client->stop();
    }, 'dev:serve'));
    $add('4.6', 'dev-serve-two-devices', $device([], ['devices' => "printf 'List of devices attached\\nemulator-5554\\tdevice\\nR58M\\tdevice\\n'"]), $session([], static function (ParityDevClient $client): void {
        $client->stop();
    }, 'dev:serve'));
    $add('4.6', 'dev-serve-foreign-mapping', $device($mapped('tcp:40000')), $session([], static function (ParityDevClient $client): void {
        $client->stop();
    }, 'dev:serve'));
    $add('4.6', 'dev-serve-own-mapping', $device(['custom' => static function (string $work): void {
        file_put_contents($work . '/stub/reverses', 'host-9 tcp:' . parity_device_port('dev.pam.showcase.debug') . " tcp:29700\n");
    }]), ['args' => ['dev:serve'], 'env' => ['PAM_NATIVE_ANDROID_DEV_PORT' => '29700'], 'port' => 29700, 'session' => static function (ParityDevClient $client): void {
        $client->get('/status');
        $client->stop();
    }]);
    $add('4.6', 'dev-serve-no-shell', $device([], [], false), $session([], static function (ParityDevClient $client): void {
        $client->get('/status');
        $client->stop();
    }, 'dev:serve'));
    $add('4.6', 'dev-serve-symlink', $device(['custom' => static function (string $work): void {
        symlink('index.php', $work . '/app/linked.php');
    }]), $session($events, $wait, 'dev:serve'));
    $add('4.6', 'dev-serve-large-file', $device(['files' => ['app/assets/huge.bin' => str_repeat("\0", 8 * 1024 * 1024 + 1)]]), $session([], $wait, 'dev:serve'));
    $add('4.6', 'dev-serve-unsafe-name', $device(['files' => ['app/src/a b.php' => "<?php\n"]]), $session([], $wait, 'dev:serve'));
    $add('4.6', 'dev-serve-port-busy', $device(), ['occupy' => true] + $session($events, $wait, 'dev:serve'));
    $add('4.6', 'dev-serve-errors', $device(),
        $run('dev:serve', '.', 'x'), $run('dev:serve', 'missing'),
        $runIn('app', ['PAM_NATIVE_ANDROID_DEV_PORT' => 'abc'], 'dev:serve'),
        $runIn('app', ['PAM_NATIVE_ANDROID_DEV_PORT' => '1023'], 'dev:serve'),
        $runIn('app', ['PAM_NATIVE_ANDROID_DEV_PORT' => '65536'], 'dev:serve'),
        $runIn('app', ['PAM_NATIVE_ANDROID_DEV_PORT' => "4\xff"], 'dev:serve'));

    // dev: build, mapping, install, launch, session, teardown, cleanup.
    $add('4.6', 'dev-session', $device(), $session($events, static function (ParityDevClient $client): void {
        $v1 = $client->fullSync();
        $client->write('app/src/ParityEdit.php', "<?php\n// dev\n");
        $client->followChange($v1, 1);
        $client->stop();
    }, 'dev', '--abi', 'arm64-v8a'));
    $add('4.6', 'dev-session-connected-abi', $device(['example' => 'tv']), $session([], static function (ParityDevClient $client): void {
        $client->get('/status');
        $client->stop();
    }, 'dev'));
    $add('4.6', 'dev-options', $device(),
        $run('dev', '--release'), $run('dev', '--abi', 'mips'), $run('dev', '.', 'x'), $run('dev', '--bogus'), $run('mobile', 'dev', 'missing', '--abi', 'x86'));
    $add('4.6', 'dev-port-invalid', $device(), $runIn('app', ['PAM_NATIVE_ANDROID_DEV_PORT' => '80'], 'dev', '--abi', 'x86_64'));
    $add('4.6', 'dev-no-device', $device([], ['devices' => "printf 'List of devices attached\\n\\n'"]), $session([], $wait, 'dev', '--abi', 'x86_64'));
    $add('4.6', 'dev-foreign-mapping', $device($mapped('tcp:39999')), $session($events, $wait, 'dev', '--abi', 'arm64-v8a'));
    $add('4.6', 'dev-reverse-fails', $device([], ['reverse --no-rebind*' => "printf 'error: more than one device\\n' >&2; exit 1"]), $session([], $wait, 'dev', '--abi', 'arm64-v8a'));
    $add('4.6', 'dev-install-fails', $device([], ['install*' => "printf 'Failure [INSTALL_FAILED_INVALID_APK]\\n'; exit 1"]), $session([], $wait, 'dev', '--abi', 'arm64-v8a'));
    $add('4.6', 'dev-build-fails', $device(['custom' => static function (string $work): void {
        file_put_contents($work . '/stub/gradlew.sh', "printf 'FAILURE\\n'; exit 1\n");
    }]), $session([], $wait, 'dev', '--abi', 'arm64-v8a'));
    $add('4.6', 'dev-not-isolated', $device(['firebase' => true]), $run('dev', '--abi', 'arm64-v8a'));
    $add('4.6', 'dev-cleanup', $device(['files' => ['app/.pam-native/android/app/build/old.bin' => str_repeat('o', 5000), 'app/.pam-native/gradle-home/daemon/log' => 'daemon']]),
        $session([], static function (ParityDevClient $client): void {
            $client->get('/status');
            $client->stop();
        }, 'dev', '--abi', 'arm64-v8a'));

    // ios:dev on Linux stops at the macOS check of the Xcode build.
    $simulator = static fn (array $xcrun = []): Closure => $layout(['tools' => ['xcrun' => parity_xcrun_stub($xcrun)], 'files' => ['app/.pam-native/ios/HotReloadBundle/index.php' => "<?php\n"]]);
    $add('4.6', 'ios-dev', $simulator(), $runIn('app', $events, 'ios:dev'), $run('ios:dev', '.', 'x'), $run('mobile', 'ios:dev', 'missing'));
    $add('4.6', 'ios-dev-no-simulator', $simulator(['simctl\ list*' => "printf '{\"devices\":{}}'"]), $runIn('app', $events, 'ios:dev'));

    // 4.7: release and production certification (signing tools stubbed).
    $signed = [
        'PAM_ANDROID_KEYSTORE' => '../secrets/release.jks', 'PAM_ANDROID_KEY_ALIAS' => 'upload',
        'PAM_ANDROID_KEYSTORE_PASSWORD' => 'stub', 'PAM_ANDROID_KEY_PASSWORD' => 'stub',
    ];
    $add('4.7', 'release-options', $device(),
        $run('release', '--platform'), $run('release', '--platform', 'mac'), $run('release', '--bogus'), $run('release', '.', 'x'),
        $run('certify', '--platform'), $run('production:certify', '--nope'), $run('certify', '.', 'x'), $run('release', 'missing'),
        $run('certify', 'missing'), $run('release', "--platform\xff"));
    $add('4.7', 'release-android', $device(), $runIn('app', $signed, 'release'), $runIn('app', $signed, 'mobile', 'release', '.', '--platform', 'android'));
    $add('4.7', 'release-unsigned', $device(), $run('release'));
    $add('4.7', 'release-ios', $device(), $runIn('app', $signed, 'release', '--platform', 'ios'), $runIn('app', $signed, 'release', '--platform', 'all'));
    $add('4.7', 'release-gradle-fails', $device(['custom' => static function (string $work): void {
        file_put_contents($work . '/stub/gradlew.sh', "case \"\$1\" in :app:bundleRelease) printf 'FAILURE: bundle\\n'; exit 2;; esac\n");
    }]), $runIn('app', $signed, 'release'));
    $add('4.7', 'release-doctor-fails', $device(['missingTools' => ['java']]), $runIn('app', $signed, 'release'), $runIn('app', $signed, 'certify'));
    $add('4.7', 'release-plugin-doctor-fails', $device(['pluginVersion' => '0.2.0']), $runIn('app', $signed, 'release'), $runIn('app', $signed, 'certify'));
    $add('4.7', 'certify-android', $device(), $run('certify'), $run('production:certify', '.', '--platform', 'android'), $run('certify', '--platform', 'ios'), $run('certify', '--platform', 'all'));
    $add('4.7', 'certify-tv', $device(['example' => 'tv']), $run('certify'));
    $add('4.7', 'certify-community-plugin', $device(['example' => 'community-plugin-host']), $run('certify'));
    $add('4.7', 'certify-audit-high', $device(['manifest' => parity_authority_manifest()]), $run('certify'));
}

/**
 * adb stub behaviours that keep `adb reverse` mappings in
 * `$PAM_STUB_CONFIG/reverses` (`<transport> <remote> <local>` lines).
 *
 * @return array<string, string>
 */
function parity_adb_reverse_stub(): array
{
    $file = '"$PAM_STUB_CONFIG/reverses"';

    return [
        'devices' => "printf 'List of devices attached\\nemulator-5554\\tdevice\\n\\n'",
        'reverse --list' => "if [ -f {$file} ]; then while IFS= read -r line; do printf '%s\\n' \"\$line\"; done < {$file}; fi",
        'reverse --no-rebind*' => "printf 'host-17 %s %s\\n' \"\$3\" \"\$4\" >> {$file}",
        'reverse --remove*' => "kept=; if [ -f {$file} ]; then while read -r t r l; do if [ \"\$r\" != \"\$3\" ]; then kept=\"\$kept\$t \$r \$l\n\"; fi; done < {$file}; fi; printf '%s' \"\$kept\" > {$file}",
    ];
}

/** `android_dev_port::device_port`. */
function parity_device_port(string $package): int
{
    $hash = 0x811c9dc5;
    foreach (str_split($package) as $character) {
        $hash = (($hash ^ ord($character)) * 0x01000193) & 0xffffffff;
    }

    return 39_100 + $hash % 800;
}
