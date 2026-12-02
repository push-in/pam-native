<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * The web build 32-bit Android TVs run (PamWebActivity), compiled with
 * `pushinbr/pam-native-web` into the APK assets (`web_tv.rs`).
 */
final class WebTv
{
    /** `android_fallback`: false when the project has no web compiler. */
    public static function androidFallback(string $project, string $assets): bool
    {
        self::removeAndroidFallback($assets);
        $out = Fs::join($assets, 'pam-web');
        $compiler = self::compiler($project);
        if ($compiler === null) {
            fwrite(STDERR, "PAM Native: 32-bit Android TVs (armeabi-v7a) need the web build; add it with `pam composer require --dev pushinbr/pam-native-web`\n");
            return false;
        }
        $error = self::compile($compiler, $project, 'web', $out);
        if ($error !== null) {
            // The native APK still builds; only 32-bit TVs are left out.
            fwrite(STDERR, 'PAM Native warning: no 32-bit Android TV build (' . $error . "); the APK is 64-bit only\n");
            self::removeAndroidFallback($assets);
            return false;
        }

        return true;
    }

    public static function removeAndroidFallback(string $assets): void
    {
        $out = Fs::join($assets, 'pam-web');
        if (file_exists($out)) {
            $error = Fs::removeDirAll($out);
            if ($error !== null) {
                throw new Failure('cannot remove ' . Fs::display($out) . ': ' . $error);
            }
        }
    }

    /** The compiler's error, or null when it built `$out`. */
    private static function compile(string $compiler, string $project, string $target, string $out): ?string
    {
        $status = Process::status(HostPhp::program(), [$compiler, 'build', $project, '--target', $target, '--out', $out], false, null, HostPhp::environment());
        if (is_string($status)) {
            return 'cannot start the web compiler: ' . $status;
        }

        return $status === 0 ? null : 'the web compiler exited with ' . Rust::exitStatus($status);
    }

    /** PAM_NATIVE_WEB, the project's `vendor/bin/pam-native-web`, else the SDK copy. */
    private static function compiler(string $project): ?string
    {
        $candidates = [Fs::join($project, 'vendor/bin/pam-native-web')];
        $configured = getenv('PAM_NATIVE_WEB');
        if (is_string($configured)) {
            array_unshift($candidates, $configured);
        }
        $sdk = dirname(__DIR__, 3) . '/web';
        if (is_file($sdk . '/vendor/autoload.php')) {
            $candidates[] = $sdk . '/bin/pam-native-web';
        }
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
