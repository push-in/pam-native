<?php

declare(strict_types=1);

namespace Pam\Native\Cli;

use Pam\Native\Cli\Commands\Android;
use Pam\Native\Cli\Commands\AndroidBuild;
use Pam\Native\Cli\Commands\Apple;
use Pam\Native\Cli\Commands\Audit;
use Pam\Native\Cli\Commands\Dev;
use Pam\Native\Cli\Commands\Generators;
use Pam\Native\Cli\Commands\Inspect;
use Pam\Native\Cli\Commands\Release;
use Pam\Native\Cli\Commands\SafeAreaLint;
use Pam\Native\Cli\Project\WebTv;
use Pam\Native\Cli\Support\Rust;

/**
 * The PHP developer CLI. bin/pam-native sends the commands listed in
 * `handles()` here and the rest to the native CLI binary until every
 * command is ported.
 */
final class Application
{
    private const string USAGE = "PAM Native commands:\n  doctor, audit, dev, dev:serve, build, run, package, release, production:certify, sign\n  devices, logs, screenshot, devtools, diagnostics\n  prepare, codegen, benchmark, profile, safe-area-lint <frame>... [--insets l,t,r,b] [--viewport WxH] [--json] [--explicit-only]\n  plugin:list, plugin:doctor\n  update:bundle [project] [output]\n  runtime:list, runtime:info, runtime:use, runtime:install, runtime:update\n  make:screen, make:component, make:feature, make:native-view\n  ios:prepare, ios:doctor, ios:dev, ios:build, ios:run, ios:package, ios:sign, ios:devices, ios:logs, ios:screenshot, ios:devtools, ios:diagnostics\n  tvos:prepare, tvos:build, tvos:run\n  tizen:build, tizen:package, tizen:run, webos:build, webos:package, webos:run, web:build";

    private const array COMMANDS = [
        '--help', '-h', 'help', 'doctor', 'audit', 'sign', 'ios:sign', 'ios:doctor',
        'plugin:list', 'plugin:doctor', 'runtime:list', 'runtime:info',
        'make:screen', 'make:component', 'make:feature', 'make:native-view', 'safe-area-lint',
        'prepare', 'codegen', 'runtime:use', 'runtime:install', 'runtime:update',
        'build', 'package', 'run', 'logs', 'devices', 'screenshot', 'devtools', 'diagnostics',
        'android:diagnostics', 'benchmark', 'profile', 'update:bundle',
        'ios:prepare', 'tvos:prepare', 'ios:build', 'tvos:build', 'ios:run', 'tvos:run', 'ios:package',
        'ios:devices', 'ios:logs', 'ios:screenshot', 'ios:devtools', 'ios:diagnostics',
        'tizen:build', 'webos:build', 'web:build', 'tizen:package', 'webos:package', 'tizen:run', 'webos:run',
        'dev', 'ios:dev', 'dev:serve', 'release', 'production:certify', 'certify',
    ];

    /** Whether the PHP CLI runs these arguments (`pam-native` argv without the program). */
    public static function handles(array $arguments): bool
    {
        if (($arguments[0] ?? null) === 'mobile') {
            array_shift($arguments);
        }
        if ($arguments === []) {
            return true;
        }
        $command = Rust::lossy((string) array_shift($arguments));

        return in_array($command, self::COMMANDS, true);
    }

    /** @param list<string> $arguments */
    public static function main(array $arguments): int
    {
        try {
            return self::run($arguments);
        } catch (Failure $failure) {
            fwrite(STDERR, 'pam-native: ' . $failure->getMessage() . "\n");

            return 1;
        }
    }

    /** @param list<string> $arguments */
    public static function run(array $arguments): int
    {
        if (($arguments[0] ?? null) === 'mobile') {
            array_shift($arguments);
        }
        if ($arguments === []) {
            fwrite(STDERR, self::USAGE . "\n");

            return 0;
        }
        $command = Rust::lossy((string) array_shift($arguments));

        return match ($command) {
            '--help', '-h', 'help' => (static function (): int {
                fwrite(STDERR, self::USAGE . "\n");
                return 0;
            })(),
            'doctor' => (static function (array $options): int {
                if ($options[1]) {
                    AndroidBuild::repairEnvironment($options[0]);
                }
                return Inspect::doctor($options[0]);
            })(self::doctorOptions($arguments)),
            'audit' => Audit::run(Audit::parse($arguments)),
            'ios:doctor' => Inspect::iosDoctor(self::projectOnly($arguments)),
            'ios:sign' => Inspect::iosSign(self::projectOnly($arguments)),
            'sign' => Inspect::sign(self::projectOnly($arguments)),
            'plugin:list' => Inspect::pluginList(self::projectOnly($arguments)),
            'plugin:doctor' => Inspect::pluginDoctor(self::projectOnly($arguments)),
            'runtime:list' => Inspect::runtimeList(self::projectOnly($arguments)),
            'runtime:info' => Inspect::runtimeInfo(self::projectOnly($arguments)),
            'make:screen' => Generators::screen(Generators::parse($arguments)),
            'make:component' => Generators::component(Generators::parse($arguments)),
            'make:feature' => Generators::feature(Generators::parse($arguments)),
            'make:native-view' => Generators::nativeView(Generators::parse($arguments)),
            'safe-area-lint' => SafeAreaLint::run(SafeAreaLint::parse($arguments)),
            'prepare' => Android::prepare(Android::parseOptions($arguments)),
            'codegen' => Android::codegen(self::projectOnly($arguments)),
            'runtime:use' => Android::runtimeUse(Android::parseRuntimeUse($arguments)),
            'runtime:install' => Android::runtimeInstall(self::projectOnly($arguments)),
            'runtime:update' => Android::runtimeUpdate(self::projectOnly($arguments)),
            'build' => AndroidBuild::build($arguments),
            'package' => AndroidBuild::package($arguments),
            'run' => AndroidBuild::run($arguments),
            'benchmark' => AndroidBuild::benchmark(self::projectOnly($arguments)),
            'profile' => AndroidBuild::profile(self::projectOnly($arguments)),
            'devtools' => AndroidBuild::devtools(self::projectOnly($arguments)),
            'diagnostics' => AndroidBuild::diagnostics(AndroidBuild::parseDiagnostics($arguments)),
            'android:diagnostics' => AndroidBuild::androidDiagnostics(AndroidBuild::parseDiagnostics($arguments)),
            'logs' => AndroidBuild::logs(self::projectOnly($arguments)),
            'devices' => AndroidBuild::devices(self::projectOnly($arguments)),
            'screenshot' => AndroidBuild::screenshot(AndroidBuild::parseScreenshot($arguments, 'android.png')),
            'update:bundle' => AndroidBuild::updateBundle(AndroidBuild::parseUpdateBundle($arguments)),
            'ios:prepare' => Apple::prepare(self::projectOnly($arguments), 'ios'),
            'tvos:prepare' => Apple::prepare(self::projectOnly($arguments), 'tvos'),
            'ios:build' => Apple::build(self::projectOnly($arguments), 'ios'),
            'tvos:build' => Apple::build(self::projectOnly($arguments), 'tvos'),
            'ios:run' => Apple::run(self::projectOnly($arguments), 'ios'),
            'tvos:run' => Apple::run(self::projectOnly($arguments), 'tvos'),
            'ios:package' => Apple::package(self::projectOnly($arguments)),
            'ios:devices' => Apple::devices(self::projectOnly($arguments)),
            'ios:logs' => Apple::logs(self::projectOnly($arguments)),
            'ios:screenshot' => Apple::screenshot(AndroidBuild::parseScreenshot($arguments, 'ios.png')),
            'ios:devtools' => Apple::devtools(self::projectOnly($arguments)),
            'ios:diagnostics' => Apple::diagnostics(self::projectOnly($arguments)),
            'tizen:build', 'webos:build', 'web:build', 'tizen:package', 'webos:package', 'tizen:run', 'webos:run' => WebTv::run($command, $arguments),
            'dev' => Dev::android($arguments),
            'ios:dev' => Dev::ios(self::projectOnly($arguments)),
            'dev:serve' => Dev::serve(self::projectOnly($arguments)),
            'release' => Release::release(Release::parse($arguments)),
            'production:certify', 'certify' => Release::certify(Release::parse($arguments)),
            default => throw new Failure('unknown mobile command ' . Rust::debug($command) . '; run `pam mobile --help`'),
        };
    }

    /** `[project]`, defaulting to the current directory. */
    public static function projectOnly(array $arguments): string
    {
        if (isset($arguments[1])) {
            throw new Failure('unexpected mobile argument ' . Rust::lossy($arguments[1]));
        }

        return $arguments[0] ?? '.';
    }

    /** `doctor [project] [--fix]`. @return array{0: string, 1: bool} */
    private static function doctorOptions(array $arguments): array
    {
        $project = null;
        $fix = false;
        foreach ($arguments as $argument) {
            if ($argument === '--fix') {
                $fix = true;
                continue;
            }
            if (str_starts_with(Rust::lossy($argument), '-')) {
                throw new Failure('unknown doctor option ' . Rust::lossy($argument));
            }
            if ($project !== null) {
                throw new Failure('doctor accepts at most one project path');
            }
            $project = $argument;
        }

        return [$project ?? '.', $fix];
    }
}
