<?php

declare(strict_types=1);

/*
 * The one list of official plugins that the Android and iOS ecosystem
 * certifications build: certification/plugins.json, and the certification
 * application that installs them (certification/ecosystem).
 *
 * Source of truth: the ecosystem inventory of push-in/pam
 * (config/ecosystem-packages.json, the catalog of scripts/ecosystem-compatibility.py).
 * For every Native package there, the newest release on Packagist and the
 * pam-native.plugin.json of that release say what is built: `android` when the
 * manifest has Android sources, `ios` when it has iOS sources. `prCi` records
 * whether the plugin's repository builds its Android code on pull requests
 * (`ci.yml` or `android.yml` on its default branch; ADR 0005 of the team board).
 *
 *   php scripts/ecosystem-plugins.php           rewrite plugins.json and the
 *                                               certification's requirements
 *   php scripts/ecosystem-plugins.php --check   fail when either differs, or when the
 *                                               certification's composer.lock does not
 *                                               lock exactly those releases
 *
 * After a rewrite, refresh the lock: composer update --working-dir=certification/ecosystem
 */

require __DIR__ . '/lib/ecosystem-plugins.php';

const INVENTORY = 'https://raw.githubusercontent.com/push-in/pam/main/config/ecosystem-packages.json';
const CORE_CONSTRAINT = '^1.0';
const CORE_MAJOR = 1;
// Distributions and tooling that the inventory lists but no application installs as a plugin.
const NOT_PLUGINS = ['pam-native-php'];

$root = dirname(__DIR__);
$listPath = $root . '/certification/plugins.json';
$composerPath = $root . '/certification/ecosystem/composer.json';
$lockPath = $root . '/certification/ecosystem/composer.lock';
$check = in_array('--check', array_slice($argv, 1), true);

/** Status code of the last request made through the http:// stream wrapper. */
function response_status(): int
{
    $headers = http_get_last_response_headers();
    return isset($headers[0]) && preg_match('/\s(\d{3})\s/', $headers[0], $m) === 1 ? (int) $m[1] : 0;
}

/** @return array<mixed> */
function fetch_json(string $url, bool $optional = false): ?array
{
    $context = stream_context_create(['http' => [
        'header' => "User-Agent: pam-native-ecosystem-plugins\r\n",
        'timeout' => 30,
        'ignore_errors' => true,
    ]]);
    http_clear_last_response_headers();
    $body = @file_get_contents($url, false, $context);
    $status = response_status();
    if ($body === false || $status !== 200) {
        if ($optional && $status === 404) {
            return null;
        }
        fwrite(STDERR, "cannot fetch {$url} (HTTP {$status})\n");
        exit(1);
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        fwrite(STDERR, "{$url} is not JSON\n");
        exit(1);
    }
    return $data;
}

function fetch_text(string $url): ?string
{
    $context = stream_context_create(['http' => ['header' => "User-Agent: pam-native-ecosystem-plugins\r\n", 'timeout' => 30, 'ignore_errors' => true]]);
    http_clear_last_response_headers();
    $body = @file_get_contents($url, false, $context);
    $status = response_status();
    return $body !== false && $status === 200 ? $body : null;
}

$inventory = fetch_json(INVENTORY);
$plugins = [];
foreach ($inventory['packages'] ?? [] as $package) {
    $repository = (string) ($package['repository'] ?? '');
    $name = (string) ($package['composerName'] ?? '');
    if (($package['requiresNative'] ?? false) !== true || in_array($repository, NOT_PLUGINS, true)) {
        continue;
    }
    $releases = fetch_json("https://repo.packagist.org/p2/{$name}.json")['packages'][$name] ?? [];
    $latest = $releases[0] ?? null; // newest first; the first entry is complete
    if (!is_array($latest) || !isset($latest['version'], $latest['source']['reference'])) {
        fwrite(STDERR, "{$name} has no release on Packagist\n");
        exit(1);
    }
    $commit = (string) $latest['source']['reference'];
    $manifest = fetch_json("https://raw.githubusercontent.com/push-in/{$repository}/{$commit}/pam-native.plugin.json", true) ?? [];
    $workflows = array_map(
        static fn (string $file): string => (string) fetch_text("https://raw.githubusercontent.com/push-in/{$repository}/main/.github/workflows/{$file}"),
        ['ci.yml', 'android.yml'],
    );
    $plugins[] = [
        'repository' => $repository,
        'package' => $name,
        'version' => ltrim((string) $latest['version'], 'v'),
        'tag' => (string) $latest['version'],
        'commit' => $commit,
        ...ecosystemPluginPlatforms($manifest),
        'prCi' => array_filter($workflows, ecosystemWorkflowBuildsAndroid(...)) !== [],
    ];
}

$list = ecosystemPluginList(INVENTORY, $plugins);
$plugins = json_decode($list, true)['plugins'];

$composer = json_decode((string) file_get_contents($composerPath), true);
$composer['require'] = ecosystemRequirements((string) ($composer['require']['php'] ?? '^8.5'), CORE_CONSTRAINT, $plugins);
$composerJson = json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

$android = count(array_filter($plugins, static fn (array $p): bool => $p['android']));
$ios = count(array_filter($plugins, static fn (array $p): bool => $p['ios']));
if ($check) {
    $stale = [];
    if ((string) @file_get_contents($listPath) !== $list) {
        $stale[] = 'certification/plugins.json';
    }
    if ((string) file_get_contents($composerPath) !== $composerJson) {
        $stale[] = 'certification/ecosystem/composer.json';
    }
    if ($stale !== []) {
        fwrite(STDERR, implode(' and ', $stale) . " differ from the inventory and the latest releases; run php scripts/ecosystem-plugins.php and composer update --working-dir=certification/ecosystem\n");
        exit(1);
    }
    $lock = json_decode((string) @file_get_contents($lockPath), true);
    $mismatches = ecosystemLockMismatches(is_array($lock) ? $lock : [], $plugins, CORE_MAJOR);
    if ($mismatches !== []) {
        fwrite(STDERR, "certification/ecosystem/composer.lock does not lock the listed releases; run composer update --working-dir=certification/ecosystem\n  " . implode("\n  ", $mismatches) . "\n");
        exit(1);
    }
    echo "plugins.json and the certification's lock match the inventory: " . count($plugins) . " plugins, {$android} with Android sources, {$ios} with iOS sources.\n";
    exit(0);
}
file_put_contents($listPath, $list);
file_put_contents($composerPath, $composerJson);
echo "Wrote certification/plugins.json: " . count($plugins) . " plugins, {$android} with Android sources, {$ios} with iOS sources.\n";
