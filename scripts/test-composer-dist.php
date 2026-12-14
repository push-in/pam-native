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
 */

const MAX_ARCHIVE_BYTES = 8 * 1024 * 1024;
const MAX_FILE_BYTES = 2 * 1024 * 1024;
const LEFT_OUT = ['.claude/', '.github/', 'benchmarks/baseline/', 'certification/', 'docs/assets/', 'engine/tests/', 'examples/'];
const REQUIRED = [
    'composer.json',
    'packages/native/bin/pam-native',
    'packages/native/src/functions.php',
    'packages/native/cli/',
    'engine/src/',
    'engine/include/',
    'native/pam_native_engine.h',
    'android/app/src/main/cpp/CMakeLists.txt',
    'ios/Sources/',
    'ios-host/',
    'scripts/build-ios-engine.sh',
];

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
$zip->close();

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
