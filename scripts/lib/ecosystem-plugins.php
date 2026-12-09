<?php

declare(strict_types=1);

/*
 * Pure parts of scripts/ecosystem-plugins.php: what a plugin builds, the
 * certification's requirements and lock, and the rendered list.
 */

/**
 * @param array<mixed> $manifest pam-native.plugin.json of a release
 * @return array{android: bool, ios: bool} whether the release has sources for each platform
 */
function ecosystemPluginPlatforms(array $manifest): array
{
    $hasSources = static fn (mixed $platform): bool => is_array($platform)
        && is_array($platform['sourceDirs'] ?? null)
        && $platform['sourceDirs'] !== [];

    return ['android' => $hasSources($manifest['android'] ?? null), 'ios' => $hasSources($manifest['ios'] ?? null)];
}

/**
 * Whether a GitHub Actions workflow of a plugin repository builds the plugin's Android code
 * on pull requests: it runs on `pull_request` and runs a Gradle task on the Android sources,
 * directly or through a reusable workflow of push-in/pam-native.
 */
function ecosystemWorkflowBuildsAndroid(string $workflow): bool
{
    if (preg_match('/^\s*pull_request\s*:|^on:\s*(\[[^\]]*)?\bpull_request\b/m', $workflow) !== 1) {
        return false;
    }

    return preg_match('/\b(assembleDebug|compileDebugKotlin|testDebugUnitTest|lintDebug|harnessAssemble|harnessTest|harnessLint)\b/', $workflow) === 1
        || str_contains($workflow, 'push-in/pam-native/.github/workflows/');
}

/**
 * The require section of the certification application: PHP, the core at $coreConstraint
 * and every plugin with Android or iOS sources at its newest release (caret constraint).
 *
 * @param list<array{package: string, version: string, android: bool, ios: bool}> $plugins
 * @return array<string, string>
 */
function ecosystemRequirements(string $php, string $coreConstraint, array $plugins): array
{
    $require = ['php' => $php, 'pushinbr/pam-native' => $coreConstraint];
    foreach ($plugins as $plugin) {
        if ($plugin['android'] || $plugin['ios']) {
            $require[$plugin['package']] = '^' . $plugin['version'];
        }
    }

    return $require;
}

/**
 * certification/plugins.json, sorted by repository so that a rerun with the same releases
 * writes the same bytes.
 *
 * @param list<array{repository: string}> $plugins
 */
function ecosystemPluginList(string $source, array $plugins): string
{
    usort($plugins, static fn (array $a, array $b): int => strcmp($a['repository'], $b['repository']));

    return json_encode([
        'schemaVersion' => 1,
        'source' => $source,
        'generator' => 'scripts/ecosystem-plugins.php',
        'plugins' => $plugins,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

/**
 * What the certification's composer.lock gets wrong against the list: every plugin with
 * Android or iOS sources locked at the listed release commit, no other pam-native plugin,
 * and the core at a release of $coreMajor.
 *
 * @param array<mixed> $lock
 * @param list<array{package: string, tag: string, commit: string, android: bool, ios: bool}> $plugins
 * @return list<string>
 */
function ecosystemLockMismatches(array $lock, array $plugins, int $coreMajor): array
{
    $locked = [];
    foreach ($lock['packages'] ?? [] as $package) {
        $locked[(string) ($package['name'] ?? '')] = [(string) ($package['version'] ?? ''), (string) ($package['source']['reference'] ?? '')];
    }
    $mismatches = [];
    foreach ($plugins as $plugin) {
        if (!$plugin['android'] && !$plugin['ios']) {
            continue;
        }
        [$version, $commit] = $locked[$plugin['package']] ?? ['', ''];
        if ($version !== $plugin['tag'] || $commit !== $plugin['commit']) {
            $mismatches[] = $plugin['package'] . ' is locked at ' . ($version === '' ? 'nothing' : "{$version} ({$commit})")
                . ", the list has {$plugin['tag']} ({$plugin['commit']})";
        }
        unset($locked[$plugin['package']]);
    }
    $core = $locked['pushinbr/pam-native'][0] ?? '';
    if (preg_match('/^v?' . $coreMajor . '\.\d+\.\d+$/', $core) !== 1) {
        $mismatches[] = 'pushinbr/pam-native is locked at ' . ($core === '' ? 'nothing' : $core) . ", not a {$coreMajor}.x release";
    }
    foreach (array_keys($locked) as $name) {
        if (str_starts_with($name, 'pushinbr/pam-native-')) {
            $mismatches[] = "{$name} is locked but has no native sources in the list";
        }
    }

    return $mismatches;
}
