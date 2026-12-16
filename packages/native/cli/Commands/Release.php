<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Project\AndroidHost;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Runtime;
use Pam\Native\Cli\Support\Rust;

/**
 * `release` (doctor, plugin certification, then the signed packages),
 * `release --check` (the same gates, without signing or packaging) and
 * `production:certify` / `certify` (doctor, plugin certification, the
 * security audit, typed contracts and a release build). iOS needs macOS
 * with Xcode; `--platform all` is the default there.
 */
final class Release
{
    public const string ANDROID = 'android';
    public const string IOS = 'ios';
    public const string ALL = 'all';

    /**
     * `[project] [--platform android|ios|all] [--check]`; only `release` takes `--check`.
     *
     * @return array{project: string, platform: string, check: bool}
     */
    public static function parse(array $arguments): array
    {
        $project = '.';
        $positional = false;
        $check = false;
        $platform = PHP_OS_FAMILY === 'Darwin' ? self::ALL : self::ANDROID;
        $arguments = array_values($arguments);
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            $text = Rust::lossy($argument);
            if ($text === '--platform') {
                $value = isset($arguments[$index + 1]) ? Rust::lossy($arguments[++$index]) : null;
                if (!in_array($value, [self::ANDROID, self::IOS, self::ALL], true)) {
                    throw new Failure('--platform requires android, ios, or all');
                }
                $platform = $value;
            } elseif ($text === '--check') {
                // `pam release --check` hands its flag to the package that
                // owns `release`: run every gate, create nothing.
                $check = true;
            } elseif (str_starts_with($text, '-')) {
                throw new Failure('unknown release option ' . $text);
            } elseif (!$positional) {
                $project = $argument;
                $positional = true;
            } else {
                throw new Failure('release accepts at most one project directory');
            }
        }

        return ['project' => $project, 'platform' => $platform, 'check' => $check];
    }

    public static function release(array $options): int
    {
        if (Inspect::doctor($options['project'], $options['platform'] !== self::ANDROID) !== 0) {
            throw new Failure('release stopped because PAM Native doctor failed');
        }
        if (Inspect::pluginDoctor($options['project']) !== 0) {
            throw new Failure('release stopped because plugin certification failed');
        }
        if ($options['check'] ?? false) {
            echo "Release checks passed; no package was created.\n";

            return 0;
        }
        $android = ['project' => $options['project'], 'abis' => Runtime::ABIS, 'release' => true];

        return match ($options['platform']) {
            self::ANDROID => AndroidBuild::packageWith($android),
            self::IOS => Apple::package($options['project']),
            default => (static function () use ($options, $android): int {
                if (PHP_OS_FAMILY !== 'Darwin') {
                    throw new Failure('--platform all requires macOS because iOS packaging uses Xcode');
                }
                AndroidBuild::packageWith($android);

                return Apple::package($options['project']);
            })(),
        };
    }

    public static function certify(array $options): int
    {
        if ($options['check'] ?? false) {
            throw new Failure('unknown certify option --check');
        }
        $project = Project::load($options['project']);
        echo 'PAM Native production certification: ' . $project->manifest['name'] . "\n";
        if (Inspect::doctor($options['project'], $options['platform'] !== self::ANDROID) !== 0) {
            throw new Failure('production certification stopped because PAM Native doctor failed');
        }
        if (Inspect::pluginDoctor($options['project']) !== 0) {
            throw new Failure('production certification stopped because plugin certification failed');
        }
        if (Audit::run(['project' => $options['project'], 'json' => false, 'deny' => Audit::HIGH]) !== 0) {
            throw new Failure('production certification stopped because the security audit found a high-severity issue');
        }
        AndroidHost::generateTypedContracts($project);
        $android = ['project' => $options['project'], 'abis' => Runtime::ABIS, 'release' => true];
        if ($options['platform'] === self::ANDROID) {
            AndroidBuild::buildWith($android, false);
        } elseif ($options['platform'] === self::IOS) {
            Apple::build($options['project'], 'ios', true);
        } else {
            if (PHP_OS_FAMILY !== 'Darwin') {
                throw new Failure('--platform all requires macOS; use --platform android on this host');
            }
            AndroidBuild::buildWith($android, false);
            Apple::build($options['project'], 'ios', true);
        }
        echo "PAM Native production certification passed.\n";

        return 0;
    }
}
