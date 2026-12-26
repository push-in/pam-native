<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Type;
use Pam\Native\Cli\Json\Writer;
use Pam\Native\Cli\Project\AndroidHost;
use Pam\Native\Cli\Project\Bundle;
use Pam\Native\Cli\Project\Notices;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Runtime;
use Pam\Native\Cli\Project\RuntimeInstall;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;

/** `prepare`, `codegen` and `runtime:use`/`runtime:install`/`runtime:update`. */
final class Android
{
    /** `AndroidAbi::parse` spellings => [Android ABI, Rust target]. */
    private const array ABI_NAMES = [
        'arm64-v8a' => 0, 'arm64' => 0, 'aarch64' => 0,
        'x86_64' => 3, 'x64' => 3,
        'armeabi-v7a' => 1, 'armv7' => 1, 'arm' => 1,
        'x86' => 2, 'i686' => 2,
    ];

    /**
     * `parse_options`: `--release` only where `$allowRelease` (build, run,
     * package), else rejected like `prepare` and `dev` do.
     *
     * @return array{project: string, abis: list<array{0: string, 1: string}>, release: bool}
     */
    public static function parseOptions(array $arguments, bool $allowRelease = false): array
    {
        $project = '.';
        $positional = false;
        $release = false;
        $abis = [];
        $arguments = array_values($arguments);
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            $text = Rust::lossy($argument);
            if ($text === '--release') {
                if (!$allowRelease) {
                    throw new Failure('`pam mobile dev` only supports debug builds');
                }
                $release = true;
            } elseif ($text === '--abi') {
                if (!isset($arguments[$index + 1])) {
                    throw new Failure('--abi requires arm64-v8a, armeabi-v7a, x86 or x86_64');
                }
                $abi = self::parseAbi(Rust::lossy($arguments[++$index]));
                if (!in_array($abi, $abis, true)) {
                    $abis[] = $abi;
                }
            } elseif (str_starts_with($text, '-')) {
                throw new Failure('unknown mobile option ' . $text);
            } elseif (!$positional) {
                $project = $argument;
                $positional = true;
            } else {
                throw new Failure('mobile commands accept at most one project directory');
            }
        }

        return ['project' => $project, 'abis' => $abis === [] ? Runtime::ABIS : $abis, 'release' => $release];
    }

    /** `AndroidAbi::parse`: [Android ABI, Rust target]. @return array{0: string, 1: string} */
    public static function parseAbi(string $value): array
    {
        $abi = self::ABI_NAMES[$value] ?? throw new Failure('unsupported Android ABI ' . Rust::debug($value) . '; expected arm64-v8a, armeabi-v7a, x86 or x86_64');

        return Runtime::ABIS[$abi];
    }

    /** @param list<array{0: string, 1: string}> $abis */
    public static function names(array $abis): array
    {
        return array_map(static fn (array $abi): string => $abi[0], $abis);
    }

    public static function prepare(array $options): int
    {
        $project = Project::load($options['project']);
        self::prepareWorkspace($project, Runtime::nativeHome(), $options['abis']);
        echo 'Prepared ' . $project->manifest['name'] . ' for Android (' . implode(',', self::names($options['abis'])) . ")\n";

        return 0;
    }

    /**
     * `prepare` (mobile.rs): runtime lock, host sync and configuration,
     * bindings and the staged bundle. Returns the Android workspace.
     *
     * @param list<array{0: string, 1: string}> $abis
     */
    public static function prepareWorkspace(Project $project, string $nativeHome, array $abis): string
    {
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        RuntimeInstall::writeLock($project, $runtime);
        $workspace = AndroidHost::sync($project, $nativeHome);
        AndroidHost::configure($project, $nativeHome, $runtime, $workspace, self::names($abis));
        AndroidHost::generateBindings($project, $workspace);
        $notices = [];
        foreach (self::names($abis) as $abi) {
            $notices[] = Fs::join(Fs::join($runtime->root, $abi), Notices::RUNTIME_FILE);
        }
        Bundle::stageAndroid($project, $workspace, true, $notices);

        return $workspace;
    }

    /** `prepare` without the runtime lock and the bundle, after the typed contracts. */
    public static function codegen(string $path): int
    {
        $project = Project::load($path);
        AndroidHost::generateTypedContracts($project);
        $nativeHome = Runtime::nativeHome();
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        $workspace = AndroidHost::sync($project, $nativeHome);
        AndroidHost::configure($project, $nativeHome, $runtime, $workspace, self::names(Runtime::ABIS));
        AndroidHost::generateBindings($project, $workspace);
        echo 'Generated Android bindings for ' . $project->manifest['name'] . "\n";

        return 0;
    }

    /** `runtime:use <8.4|8.5> [project]`. @return array{php: string, project: string} */
    public static function parseRuntimeUse(array $arguments): array
    {
        if (!isset($arguments[0])) {
            throw new Failure('`pam mobile runtime:use` requires 8.4 or 8.5');
        }
        if (preg_match('//u', $arguments[0]) !== 1) {
            throw new Failure('PHP runtime version must be valid UTF-8');
        }
        if (isset($arguments[2])) {
            throw new Failure('unexpected runtime argument ' . Rust::lossy($arguments[2]));
        }

        return ['php' => $arguments[0], 'project' => $arguments[1] ?? '.'];
    }

    public static function runtimeUse(array $options): int
    {
        if ($options['php'] !== '8.4' && $options['php'] !== '8.5') {
            throw new Failure('PHP runtime must be 8.4 or 8.5');
        }
        $root = Fs::canonicalize($options['project'], $error);
        if ($root === null) {
            throw new Failure('cannot resolve mobile project ' . Fs::display($options['project']) . ': ' . $error);
        }
        $path = Fs::join($root, Project::MANIFEST_NAME);
        $contents = Fs::readToString($path, $error);
        if ($contents === null) {
            throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
        }
        try {
            $manifest = Deserializer::fromStr($contents, Type::value());
        } catch (JsonError $error) {
            throw new Failure('invalid ' . Fs::display($path) . ': ' . $error->getMessage());
        }
        $runtime = JsonObject::sorted([['php', $options['php']], ['channel', 'stable']]);
        if ($manifest === null) {
            $manifest = new JsonObject();
        }
        if (!$manifest instanceof JsonObject) {
            // serde_json panics here (IndexMut on a non-object value).
            throw new Failure('cannot access key "runtime" in JSON ' . match (true) {
                is_array($manifest) => 'array',
                is_string($manifest) => 'string',
                is_bool($manifest) => 'boolean',
                default => 'number',
            });
        }
        $manifest->set('runtime', $runtime);
        Fs::writeAtomic($path, Writer::pretty($manifest) . "\n");
        $project = Project::load($root);
        $pamHome = Runtime::pamHome();
        $resolved = Runtime::resolve($project->manifest, $pamHome);
        RuntimeInstall::writeLock($project, $resolved);
        echo 'Selected PHP ' . $resolved->release['php_version'] . ' (' . $resolved->id . ') for ' . $project->manifest['name'] . ".\n";
        foreach (Runtime::ABIS as [$abi]) {
            if (!Runtime::readyAt($resolved->root, $abi)) {
                echo 'The runtime is not installed yet: ' . RuntimeInstall::buildAdvice($pamHome, $project->manifest['runtime']['php'], 'all') . ".\n";
                break;
            }
        }

        return 0;
    }

    public static function runtimeUpdate(string $path): int
    {
        $project = Project::load($path);
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        RuntimeInstall::writeLock($project, $runtime);
        echo 'Locked PHP ' . $project->manifest['runtime']['php'] . ' to ' . $runtime->id . ".\n";

        return 0;
    }

    public static function runtimeInstall(string $path): int
    {
        RuntimeInstall::repairAndroid($path, Runtime::ABIS);
        $project = Project::load($path);
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        echo 'Installed verified PHP ' . $runtime->release['php_version'] . " Android runtime and PAM Native engines.\n";

        return 0;
    }
}
