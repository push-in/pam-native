<?php

declare(strict_types=1);

/*
 * The Composer dist of pushinbr/pam-native is the GitHub archive of a tag,
 * which `git archive` reproduces (both honour export-ignore). Every new
 * application and every plugin CI downloads it, so it carries what an
 * application uses (the CLI, the Android and iOS hosts, the engine sources)
 * and nothing else:
 *
 *   php scripts/test-composer-dist.php [ref]    (default HEAD)
 *
 * Fails when the archive grows past MAX_ARCHIVE_BYTES, when one file in it is
 * larger than MAX_FILE_BYTES (a committed APK or video), when a path listed in
 * .gitattributes as export-ignore is still in it, or when a path the CLI or the
 * native builds read is missing.
 *
 * It also fails when the archive's two Composer manifests disagree. Packagist
 * publishes the root composer.json, which every application resolves; the
 * repository's own checks (composer validate, the App Store audit's empty app)
 * install the core from packages/native/composer.json. Their `require` and
 * `conflict` must be the same, and neither may require a pushinbr/pam-native-*
 * plugin: a plugin there would be linked into every application, the class
 * of the App Store 2.5.19 rejection, while the checks still saw the core alone.
 */

const MAX_ARCHIVE_BYTES = 8 * 1024 * 1024;
const MAX_FILE_BYTES = 2 * 1024 * 1024;
const LEFT_OUT = ['.claude/', '.github/', 'benchmarks/baseline/', 'certification/', 'ci/', 'docs/assets/', 'engine/tests/', 'examples/'];
const REQUIRED = [
    'composer.json',
    'packages/native/bin/pam-native',
    'packages/native/src/functions.php',
    'packages/native/cli/',
    'engine/src/',
    'engine/include/',
    'native/pam_native_engine.h',
    'android/app/src/main/cpp/CMakeLists.txt',
    // The license texts of the Android libraries in an app's NOTICES (ADR 0043).
    'android/app/licenses/Apache-2.0.txt',
    'ios/Sources/',
    'ios-host/',
    'scripts/build-ios-engine.sh',
];

/** Packagist's manifest first, then the one the repository's checks install. */
const MANIFESTS = ['composer.json', 'packages/native/composer.json'];
/** The manifest fields that decide what an application installs with the core. */
const MANIFEST_LINKS = ['require', 'conflict'];

/** @return never */
function fail(string $message): void
{
    fwrite(STDERR, "composer-dist: {$message}\n");
    exit(1);
}

$root = dirname(__DIR__);
$ref = $argv[1] ?? 'HEAD';
$archive = tempnam(sys_get_temp_dir(), 'pam-native-dist-');
if ($archive === false) {
    fail('cannot create a temporary file');
}
register_shutdown_function(static fn () => @unlink($archive));

$command = sprintf('git -C %s archive --format=zip -o %s %s 2>&1', escapeshellarg($root), escapeshellarg($archive), escapeshellarg($ref));
exec($command, $output, $status);
if ($status !== 0) {
    fail("git archive {$ref} failed: " . implode("\n", $output));
}

clearstatcache();
$bytes = (int) filesize($archive);
$zip = new ZipArchive();
if ($zip->open($archive) !== true) {
    fail('cannot open the archive');
}

$files = 0;
$unpacked = 0;
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $entry = $zip->statIndex($i);
    if ($entry === false) {
        fail("cannot read entry {$i}");
    }
    $name = $entry['name'];
    $names[] = $name;
    if (str_ends_with($name, '/')) {
        continue;
    }
    $files++;
    $unpacked += $entry['size'];
    if ($entry['size'] > MAX_FILE_BYTES) {
        fail(sprintf('%s is %.1f MiB, over the %d MiB per-file limit: keep binaries and media out of the repository, or add them to .gitattributes as export-ignore', $name, $entry['size'] / 1048576, MAX_FILE_BYTES / 1048576));
    }
    foreach (LEFT_OUT as $prefix) {
        if (str_starts_with($name, $prefix)) {
            fail("{$name} is in the archive, but .gitattributes leaves {$prefix} out");
        }
    }
}
$manifests = [];
foreach (MANIFESTS as $path) {
    $contents = $zip->getFromName($path);
    $manifest = is_string($contents) ? json_decode($contents, true) : null;
    if (!is_array($manifest)) {
        fail("{$path} in the archive is missing or is not a JSON object");
    }
    $manifests[$path] = $manifest;
}
$zip->close();
[$published, $package] = array_values($manifests);
foreach (MANIFEST_LINKS as $key) {
    $left = $published[$key] ?? [];
    $right = $package[$key] ?? [];
    if (!is_array($left) || !is_array($right)) {
        fail("`{$key}` of a Composer manifest is not an object");
    }
    ksort($left);
    ksort($right);
    if ($left !== $right) {
        fail(sprintf('`%s` of %s (what Packagist publishes) differs from %s (what the checks install): %s against %s',
            $key, MANIFESTS[0], MANIFESTS[1], json_encode($left, JSON_UNESCAPED_SLASHES), json_encode($right, JSON_UNESCAPED_SLASHES)));
    }
}
foreach ($manifests as $path => $manifest) {
    foreach (array_keys(is_array($manifest['require'] ?? null) ? $manifest['require'] : []) as $name) {
        if (str_starts_with(strtolower((string) $name), 'pushinbr/pam-native-')) {
            fail("{$path} requires the plugin {$name}: every application would link it; an application installs the plugins it uses");
        }
    }
}

foreach (REQUIRED as $path) {
    $found = false;
    foreach ($names as $name) {
        if ($name === $path || (str_ends_with($path, '/') && str_starts_with($name, $path))) {
            $found = true;
            break;
        }
    }
    if (!$found) {
        fail("{$path} is missing from the archive; an application needs it");
    }
}

if ($bytes > MAX_ARCHIVE_BYTES) {
    fail(sprintf('the archive is %.1f MiB, over the %d MiB limit; find what grew with `git archive --format=zip -o dist.zip %s && unzip -l dist.zip`', $bytes / 1048576, MAX_ARCHIVE_BYTES / 1048576, $ref));
}

printf("composer dist: %.1f MiB zip, %.1f MiB unpacked, %d files\n", $bytes / 1048576, $unpacked / 1048576, $files);
