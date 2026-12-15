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

/** What brings the committed list, requirements and lock up to the newest releases. */
const ECOSYSTEM_UPDATE_COMMAND = 'php scripts/ecosystem-plugins.php && composer update --working-dir=certification/ecosystem';

/**
 * certification/ecosystem/composer.json with its require section for $plugins.
 *
 * @param list<array{package: string, version: string, android: bool, ios: bool}> $plugins
 */
function ecosystemComposerJson(string $composerJson, string $coreConstraint, array $plugins): string
{
    $composer = json_decode($composerJson, true);
    $composer = is_array($composer) ? $composer : [];
    $composer['require'] = ecosystemRequirements((string) ($composer['require']['php'] ?? '^8.5'), $coreConstraint, $plugins);

    return json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

/**
 * What changed outside this repository since the committed list was written, one line per
 * plugin ("package old → new", plus "prCi old → new"), when that is all that separates the
 * committed list from the current one. Two things change there without a commit here: a plugin
 * publishes a newer release (new version, tag and commit), and a plugin repository adds or
 * drops its pull request CI (prCi, read from its default branch). Anything else (the source,
 * a plugin added or removed, its platforms, a version that went back, a tag or commit that
 * changed under the same version) returns null. Equal lists return [].
 *
 * @param array<mixed> $committed decoded certification/plugins.json
 * @param array<mixed> $current decoded list rendered from the inventory and Packagist
 * @return list<string>|null
 */
function ecosystemReleaseDrift(array $committed, array $current): ?array
{
    $plugins = static fn (array $list): mixed => $list['plugins'] ?? null;
    $withoutPlugins = static function (array $list): array {
        unset($list['plugins']);

        return $list;
    };
    $before = $plugins($committed);
    $after = $plugins($current);
    if (!is_array($before) || !is_array($after) || !array_is_list($before) || !array_is_list($after)
        || count($before) !== count($after) || $withoutPlugins($committed) !== $withoutPlugins($current)) {
        return null;
    }
    $external = ['version' => null, 'tag' => null, 'commit' => null, 'prCi' => null];
    $flag = static fn (mixed $value): string => json_encode($value);
    $drift = [];
    foreach ($before as $i => $old) {
        $new = $after[$i];
        if (!is_array($old) || !is_array($new) || array_diff_key($old, $external) !== array_diff_key($new, $external)
            || array_key_exists('prCi', $old) !== array_key_exists('prCi', $new)) {
            return null;
        }
        $changes = [];
        $oldVersion = (string) ($old['version'] ?? '');
        $newVersion = (string) ($new['version'] ?? '');
        if ($oldVersion === $newVersion) {
            if (($old['tag'] ?? null) !== ($new['tag'] ?? null) || ($old['commit'] ?? null) !== ($new['commit'] ?? null)) {
                return null;
            }
        } elseif (version_compare($newVersion, $oldVersion, '>')) {
            $changes[] = "{$oldVersion} → {$newVersion}";
        } else {
            return null;
        }
        if (($old['prCi'] ?? null) !== ($new['prCi'] ?? null)) {
            $changes[] = 'prCi ' . $flag($old['prCi']) . ' → ' . $flag($new['prCi']);
        }
        if ($changes !== []) {
            $drift[] = ($old['package'] ?? $old['repository'] ?? '?') . ' ' . implode(', ', $changes);
        }
    }

    return $drift;
}

/**
 * The --check of scripts/ecosystem-plugins.php, without network access.
 *
 * Without $allowNewerReleases, the committed list and requirements must be the ones rendered
 * from the inventory and the newest releases ($plugins), and the lock must lock those releases.
 * With it, a committed list that only lags behind newer releases of the same plugins, or
 * behind a change of their pull request CI (see ecosystemReleaseDrift), passes with a warning, as long as the committed requirements and the
 * lock match the committed list: the certification then builds what is committed.
 *
 * @param array<mixed> $lock decoded certification/ecosystem/composer.lock
 * @param list<array{repository: string, package: string, version: string, tag: string, commit: string, android: bool, ios: bool}> $plugins
 *        the newest releases
 * @return array{status: int, errors: list<string>, warnings: list<string>, plugins: list<array<string, mixed>>}
 *         plugins is the list the lock was checked against
 */
function ecosystemCheck(
    string $committedList,
    string $committedComposer,
    array $lock,
    string $source,
    array $plugins,
    string $coreConstraint,
    int $coreMajor,
    bool $allowNewerReleases,
): array {
    $list = ecosystemPluginList($source, $plugins);
    $current = json_decode($list, true)['plugins'];
    $result = static function (int $status, array $errors, array $warnings, array $plugins): array {
        return ['status' => $status, 'errors' => $errors, 'warnings' => $warnings, 'plugins' => $plugins];
    };
    $lockErrors = static function (array $plugins) use ($lock, $coreMajor): array {
        $mismatches = ecosystemLockMismatches($lock, $plugins, $coreMajor);

        return $mismatches === [] ? [] : [
            'certification/ecosystem/composer.lock does not lock the listed releases; run composer update --working-dir=certification/ecosystem',
            ...array_map(static fn (string $m): string => "  {$m}", $mismatches),
        ];
    };

    $stale = [];
    if ($committedList !== $list) {
        $stale[] = 'certification/plugins.json';
    }
    if ($committedComposer !== ecosystemComposerJson($committedComposer, $coreConstraint, $current)) {
        $stale[] = 'certification/ecosystem/composer.json';
    }
    if ($stale === []) {
        $errors = $lockErrors($current);

        return $result($errors === [] ? 0 : 1, $errors, [], $current);
    }

    $decoded = json_decode($committedList, true);
    $drift = is_array($decoded) ? ecosystemReleaseDrift($decoded, json_decode($list, true)) : null;
    $driftLines = array_map(static fn (string $line): string => "  {$line}", $drift ?? []);
    if ($allowNewerReleases && $drift !== null && $drift !== []
        && $committedList === ecosystemPluginList($source, $decoded['plugins'])
        && $committedComposer === ecosystemComposerJson($committedComposer, $coreConstraint, $decoded['plugins'])) {
        $errors = $lockErrors($decoded['plugins']);
        if ($errors !== []) {
            return $result(1, $errors, [], $decoded['plugins']);
        }

        return $result(0, [], [
            'Plugins changed since the committed list (newer releases or pull request CI); this run certifies the committed list. Update it in a pull request:',
            ...$driftLines,
            '  ' . ECOSYSTEM_UPDATE_COMMAND,
        ], $decoded['plugins']);
    }

    $errors = [implode(' and ', $stale) . ' differ from the inventory and the latest releases; run ' . ECOSYSTEM_UPDATE_COMMAND];
    if ($drift !== null && $drift !== []) {
        $errors[] = 'Only newer releases or pull request CI changes separate them; --allow-newer-releases (the Android certification CI) accepts that:';
        array_push($errors, ...$driftLines);
    }

    return $result(1, $errors, [], $current);
}

/**
 * One line per plugin that differs between two rendered lists, for the commit and the pull
 * request that update the pins: "package added at 0.1.0", "package removed",
 * "package 0.2.0 → 0.3.0", "prCi false → true", "android true → false". Plugins are matched by
 * package name; unchanged plugins give no line.
 *
 * @param array<mixed> $committed decoded certification/plugins.json
 * @param array<mixed> $current decoded list rendered from the inventory and Packagist
 * @return list<string>
 */
function ecosystemListChanges(array $committed, array $current): array
{
    $byPackage = static function (array $list): array {
        $plugins = [];
        foreach (is_array($list['plugins'] ?? null) ? $list['plugins'] : [] as $plugin) {
            if (is_array($plugin) && isset($plugin['package'])) {
                $plugins[(string) $plugin['package']] = $plugin;
            }
        }
        ksort($plugins);

        return $plugins;
    };
    $before = $byPackage($committed);
    $after = $byPackage($current);
    $flag = static fn (mixed $value): string => json_encode($value);
    $lines = [];
    foreach ($before + $after as $package => $_) {
        $old = $before[$package] ?? null;
        $new = $after[$package] ?? null;
        if ($old === null) {
            $lines[$package] = "{$package} added at " . ($new['version'] ?? '?');
            continue;
        }
        if ($new === null) {
            $lines[$package] = "{$package} removed";
            continue;
        }
        $changes = [];
        if (($old['version'] ?? null) !== ($new['version'] ?? null)) {
            $changes[] = ($old['version'] ?? '?') . ' → ' . ($new['version'] ?? '?');
        } elseif (($old['tag'] ?? null) !== ($new['tag'] ?? null) || ($old['commit'] ?? null) !== ($new['commit'] ?? null)) {
            $changes[] = ($old['version'] ?? '?') . ' retagged (' . ($old['commit'] ?? '?') . ' → ' . ($new['commit'] ?? '?') . ')';
        }
        foreach (['android', 'ios', 'prCi'] as $field) {
            if (($old[$field] ?? null) !== ($new[$field] ?? null)) {
                $changes[] = "{$field} " . $flag($old[$field] ?? null) . ' → ' . $flag($new[$field] ?? null);
            }
        }
        if ($changes !== []) {
            $lines[$package] = "{$package} " . implode(', ', $changes);
        }
    }
    ksort($lines);

    return array_values($lines);
}
