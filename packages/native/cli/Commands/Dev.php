<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Dev\AdbReverse;
use Pam\Native\Cli\Dev\AndroidDevAdb;
use Pam\Native\Cli\Dev\DevEvent;
use Pam\Native\Cli\Dev\DevScanner;
use Pam\Native\Cli\Dev\DevServer;
use Pam\Native\Cli\Dev\DevToken;
use Pam\Native\Cli\Dev\Manifest;
use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Runtime;

/**
 * The development loop: `dev` (Android build, install, hot reload),
 * `ios:dev` (simulator build, install, hot reload) and `dev:serve` (the hot
 * reload server alone for an installed debug app). The server indexes the
 * project, serves it to devices by content digest and republishes on every
 * save; it runs until Ctrl+C or until the project can no longer be read.
 */
final class Dev
{
    public const int DEFAULT_PORT = 39_100;
    private const array NATIVE_CONFIGURATION = ['pam-native.json', 'composer.json', 'composer.lock'];
    /** bind(2) errors by message: [Linux errno, macOS errno]. */
    private const array BIND_ERRORS = [
        'Address already in use' => [98, 48],
        'Cannot assign requested address' => [99, 49],
        "Can't assign requested address" => [99, 49],
        'Permission denied' => [13, 13],
    ];

    /** `dev [project] [--abi ...]`. */
    public static function android(array $arguments): int
    {
        $options = Android::parseOptions($arguments, false);
        if ($options['abis'] === Runtime::ABIS) {
            $options['abis'] = [AndroidBuild::connectedAbi()];
        }
        AndroidBuild::cleanDevArtifacts($options['project']);
        DevScanner::collectSeeds();

        return AndroidBuild::withCleanup($options['project'], static fn (): int => self::androidIntermediate($options));
    }

    private static function androidIntermediate(array $options): int
    {
        $apk = AndroidBuild::buildIntermediate($options, true);
        $project = $apk['project'];
        $package = $project->debugApplicationId();
        $devicePort = AndroidDevAdb::devicePort($package);
        $hostPort = AndroidDevAdb::hostPort($devicePort);
        $serial = AndroidDevAdb::resolveSerial();
        $token = DevToken::forSession();
        DevEvent::emit(DevEvent::SESSION_STARTING, DevEvent::SURFACE_ANDROID, $project->root, []);
        // The mapping and its teardown exist before the app starts, so the dev
        // client never connects to a port this session will not clean up.
        $transport = new AdbReverse($serial, $package, $devicePort, $hostPort, $token);
        try {
            $transport->establish();
            AndroidBuild::installAndLaunch($project, $apk['path'], false, $transport->deliverToken(...));

            return self::hotReloadServer($project, $devicePort, $hostPort, $transport, $token);
        } finally {
            $transport->finish();
        }
    }

    /**
     * `dev:serve`: the hot reload server alone, for a debug app that is
     * already installed (no Gradle build, no reinstall). It maps the device
     * port with `adb reverse` unless `PAM_NATIVE_DEV_NO_ADB=1`.
     */
    public static function serve(string $path): int
    {
        $project = Project::load($path);
        $package = $project->debugApplicationId();
        $devicePort = AndroidDevAdb::devicePort($package);
        $hostPort = AndroidDevAdb::hostPort($devicePort);
        $token = DevToken::forSession();
        $transport = null;
        $file = null;
        if (getenv('PAM_NATIVE_DEV_NO_ADB') !== '1') {
            try {
                $serial = AndroidDevAdb::resolveSerial();
            } catch (Failure) {
                $serial = null;
            }
            $transport = new AdbReverse($serial, $package, $devicePort, $hostPort, $token);
            try {
                $transport->establish();
                $transport->deliverToken();
            } catch (Failure $error) {
                echo 'Android sync: ' . $error->getMessage() . "; adb reverse is retried every 3 s\n";
            }
        } else {
            // never printed: terminals and CI logs keep what they show
            $file = sys_get_temp_dir() . '/pam-native-dev-' . getmypid() . '/token';
            $error = $token->writeFile($file);
            if ($error !== null) {
                throw new Failure('cannot write the hot reload session token: ' . $error);
            }
            echo 'Android sync: the app needs this session\'s token (in ' . $file . ', or fixed with PAM_NATIVE_DEV_TOKEN) at '
                . DevToken::ANDROID_FILE . ' in its data directory: `adb shell run-as ' . $package . " sh -c 'umask 077; mkdir -p files/pam-dev; cat > "
                . DevToken::ANDROID_FILE . "' < " . $file . "`\n";
        }
        try {
            return self::hotReloadServer($project, $devicePort, $hostPort, $transport, $token);
        } finally {
            $transport?->finish();
            if ($file !== null) {
                @unlink($file);
                @rmdir(dirname($file));
            }
        }
    }

    /** `ios:dev [project]`. */
    public static function ios(string $path): int
    {
        $project = Project::load($path);

        return Apple::withCleanup($project->root, static function () use ($project): int {
            DevEvent::emit(DevEvent::SESSION_STARTING, DevEvent::SURFACE_IOS, $project->root, []);
            Apple::cleanDevArtifacts($project->root);
            DevScanner::collectSeeds();
            $simulator = Apple::bootedSimulator('ios');
            $app = Apple::buildIntermediate($project->root, false, 'ios');
            $token = DevToken::forSession();
            Apple::installAndLaunch($project, $simulator, $app, static function (string $applicationId) use ($token, $simulator): void {
                $error = $token->deliverToSimulator($simulator, $applicationId);
                if ($error !== null) {
                    throw new Failure('cannot hand the hot reload session token to ' . $applicationId . ': ' . $error);
                }
            });
            echo 'Pam Native iOS hot reload listening on 127.0.0.1:' . self::DEFAULT_PORT . ". Press Ctrl+C to stop.\n";
            $listener = self::bind(self::DEFAULT_PORT, $error);
            if ($listener === null) {
                throw new Failure('cannot bind iOS hot reload server: ' . $error);
            }

            return self::sync($project, $listener, 'iOS', DevEvent::SURFACE_IOS, [['deviceId', $simulator], ['port', self::DEFAULT_PORT]], $token, static function (): void {
            });
        });
    }

    private static function hotReloadServer(Project $project, int $devicePort, int $hostPort, ?AdbReverse $transport, DevToken $token): int
    {
        $listener = self::bind($hostPort, $error);
        if ($listener === null) {
            throw new Failure('cannot bind hot reload server on 127.0.0.1:' . $hostPort . ': ' . $error
                . ' (another `pam dev`? set PAM_NATIVE_ANDROID_DEV_PORT to a free port)');
        }
        echo 'Pam Native hot reload listening on 127.0.0.1:' . $hostPort . ' (device port ' . $devicePort . ' for '
            . $project->debugApplicationId() . "). Press Ctrl+C to stop.\n";

        return self::sync($project, $listener, 'Android', DevEvent::SURFACE_ANDROID, [['port', $hostPort]], $token, static function (DevServer $server) use ($transport): void {
            $transport?->keepAlive($server->idleFor());
        });
    }

    /** `TcpListener::bind(("127.0.0.1", port))`. @return resource|null */
    private static function bind(int $port, ?string &$error = null)
    {
        $errno = 0;
        $message = '';
        $listener = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $message);
        if ($listener === false) {
            // PHP reports the message but not always the errno.
            $errno = $errno !== 0 ? $errno : (self::BIND_ERRORS[$message][PHP_OS_FAMILY === 'Darwin' ? 1 : 0] ?? 0);
            $error = $message . ' (os error ' . $errno . ')';
            return null;
        }

        return $listener;
    }

    /**
     * `run_dev_sync`: indexes the project, serves it to devices and
     * republishes on every save. Devices fetch only the files whose digest
     * they do not hold.
     *
     * @param resource $listener
     * @param list<array{0: string, 1: mixed}> $ready
     */
    private static function sync(Project $project, $listener, string $label, int $surface, array $ready, DevToken $token, \Closure $keepAlive): never
    {
        $started = microtime(true);
        $scanner = new DevScanner();
        $initial = $scanner->manifest($project);
        $total = 0;
        foreach ($initial->entries as $entry) {
            $total += $entry['size'];
        }
        echo $label . ' sync: indexed ' . count($initial->entries) . ' files (' . Manifest::formatBytes($total) . ') in '
            . self::elapsed($started) . " ms; the device fetches only files it does not hold\n";
        $ready[] = ['bundleVersion', $initial->version];
        $server = new DevServer($listener, $initial, $label, $token);
        DevEvent::emit(DevEvent::SESSION_READY, $surface, $project->root, $ready);
        $fingerprint = $scanner->fingerprint($project->root);
        $changedAt = microtime(true);
        $server->run(static function (DevServer $server) use ($project, $scanner, $label, $surface, $keepAlive, &$fingerprint, &$changedAt): void {
            $keepAlive($server);
            $next = $scanner->fingerprint($project->root);
            if ($next === $fingerprint) {
                // Save the index for the next session once saves settle.
                if (microtime(true) - $changedAt > 1.0) {
                    $scanner->persist();
                }
                return;
            }
            $changedAt = microtime(true);
            $fingerprint = $next;
            $detected = microtime(true);
            DevEvent::emit(DevEvent::CHANGE_DETECTED, $surface, $project->root, []);
            try {
                $manifest = $scanner->manifest($project);
            } catch (Failure $error) {
                DevEvent::emit(DevEvent::RELOAD_FAILED, $surface, $project->root, [['message', $error->getMessage()]]);
                fwrite(STDERR, 'pam mobile dev: ' . $error->getMessage() . "\n");
                return;
            }
            $changes = $server->publish($manifest, $detected);
            if ($changes === null) {
                return;
            }
            DevEvent::emit(DevEvent::RELOAD_STARTED, $surface, $project->root, [
                ['bundleVersion', $manifest->version], ['changedFiles', count($changes['changed']) + count($changes['removed'])],
            ]);
            echo $label . ' change ' . $manifest->shortVersion() . ': ' . Manifest::summary($changes) . ', '
                . Manifest::formatBytes($changes['bytes']) . ' to send, indexed in ' . self::elapsed($detected) . " ms\n";
            foreach ([...$changes['changed'], ...$changes['removed']] as $path) {
                if (in_array($path, self::NATIVE_CONFIGURATION, true)) {
                    echo $label . " note: native configuration changed; PHP reloads now, but restart `pam dev` after adding plugins, permissions or native modules\n";
                    break;
                }
            }
            DevEvent::emit(DevEvent::RELOAD_SUCCEEDED, $surface, $project->root, [['bundleVersion', $manifest->version]]);
        });
    }

    private static function elapsed(float $since): int
    {
        return (int) floor((microtime(true) - $since) * 1000);
    }
}
