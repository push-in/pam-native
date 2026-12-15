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
 *   ... --check --allow-newer-releases          also pass, with a warning, when the only
 *                                               difference is newer releases of the listed
 *                                               plugins and the lock matches the committed
 *                                               list (the Android certification CI: a
 *                                               plugin release must not change the
 *                                               result of a run)
 *   ... --changes-from=OLD.json                 print what changed from OLD.json to the
 *                                               committed plugins.json, one "- " line per
 *                                               plugin (no network; for the pins pull request)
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
$options = array_slice($argv, 1);
const USAGE = "usage: php scripts/ecosystem-plugins.php [--check [--allow-newer-releases] | --changes-from=OLD.json]\n";
if (count($options) === 1 && str_starts_with($options[0], '--changes-from=')) {
    $read = static function (string $path): array {
        $list = json_decode((string) @file_get_contents($path), true);
        if (!is_array($list)) {
            fwrite(STDERR, "{$path} is not a plugin list\n");
            exit(2);
        }

        return $list;
    };
    foreach (ecosystemListChanges($read(substr($options[0], strlen('--changes-from='))), $read($listPath)) as $line) {
        echo "- {$line}\n";
    }
    exit(0);
}
$unknown = array_diff($options, ['--check', '--allow-newer-releases']);
if ($unknown !== []) {
    fwrite(STDERR, 'unknown option ' . implode(', ', $unknown) . "\n" . USAGE);
    exit(2);
}
$check = in_array('--check', $options, true);
$allowNewerReleases = in_array('--allow-newer-releases', $options, true);
if ($allowNewerReleases && !$check) {
    fwrite(STDERR, "--allow-newer-releases only applies to --check\n");
    exit(2);
}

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

if ($check) {
    $result = ecosystemCheck(
        (string) @file_get_contents($listPath),
        (string) file_get_contents($composerPath),
        (array) json_decode((string) @file_get_contents($lockPath), true),
        INVENTORY,
        $plugins,
        CORE_CONSTRAINT,
        CORE_MAJOR,
        $allowNewerReleases,
    );
    if ($result['status'] !== 0) {
        fwrite(STDERR, implode("\n", $result['errors']) . "\n");
        exit($result['status']);
    }
    if ($result['warnings'] !== []) {
        echo implode("\n", $result['warnings']) . "\n";
        if (getenv('GITHUB_ACTIONS') === 'true') {
            // One annotation: a workflow command escapes % and takes %0A as a line break.
            $lines = array_map(static fn (string $line): string => str_replace('%', '%25', trim($line)), $result['warnings']);
            echo '::warning title=Plugins changed since the certified list::' . implode('%0A', $lines) . "\n";
        }
    }
    $certified = $result['plugins'];
    $android = count(array_filter($certified, static fn (array $p): bool => $p['android']));
    $ios = count(array_filter($certified, static fn (array $p): bool => $p['ios']));
    echo "plugins.json and the certification's lock match " . ($result['warnings'] === [] ? 'the inventory' : 'the committed list')
        . ': ' . count($certified) . " plugins, {$android} with Android sources, {$ios} with iOS sources.\n";
    exit(0);
}

$list = ecosystemPluginList(INVENTORY, $plugins);
$plugins = json_decode($list, true)['plugins'];
$android = count(array_filter($plugins, static fn (array $p): bool => $p['android']));
$ios = count(array_filter($plugins, static fn (array $p): bool => $p['ios']));
file_put_contents($listPath, $list);
file_put_contents($composerPath, ecosystemComposerJson((string) file_get_contents($composerPath), CORE_CONSTRAINT, $plugins));
echo "Wrote certification/plugins.json: " . count($plugins) . " plugins, {$android} with Android sources, {$ios} with iOS sources.\n";
