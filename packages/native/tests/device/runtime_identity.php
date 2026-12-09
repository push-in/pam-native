<?php

declare(strict_types=1);

/*
 * Runs inside PAM's Android PHP runtime (scripts/android-php-runtime-test.sh
 * packages/native/tests/device/runtime_identity.php): the libphp.a linked for
 * the device ABI must be the PHP release its runtime.json declares, with every
 * extension it lists. A stale or mismatched runtime bundle (an old runtime id
 * left in the archive, a rebuilt catalog pointing at the wrong files) fails
 * here instead of shipping. The runner pushes the runtime.json it linked
 * against next to the SDK sources; the last line is the device's `php -v`.
 */

$manifestPath = dirname(__DIR__, 4).'/runtime.json';
$manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
if (!is_array($manifest)) {
    echo "PAM_RUNTIME_IDENTITY_FAILED no runtime.json next to the pushed packages ({$manifestPath})".PHP_EOL;
    exit(1);
}

$runtimeId = $manifest['runtimeId'] ?? null;
$phpVersion = $manifest['phpVersion'] ?? null;
$declared = $manifest['extensions'] ?? null;
$extensions = is_array($declared) ? array_values(array_filter($declared, is_string(...))) : [];
if (!is_string($runtimeId) || !is_string($phpVersion) || !is_array($declared) || count($extensions) !== count($declared)) {
    echo 'PAM_RUNTIME_IDENTITY_FAILED runtime.json lacks runtimeId, phpVersion or a list of extension names'.PHP_EOL;
    exit(1);
}

$failures = [];

if (PHP_VERSION !== $phpVersion) {
    $failures[] = 'PHP '.PHP_VERSION." runs, runtime.json declares {$phpVersion}";
}
if (!str_starts_with($runtimeId, $phpVersion.'-r')) {
    $failures[] = "runtime id {$runtimeId} does not name PHP {$phpVersion}";
}
foreach ($extensions as $extension) {
    // OPcache registers itself as a Zend extension named "Zend OPcache".
    $module = $extension === 'opcache' ? 'Zend OPcache' : $extension;
    if (!extension_loaded($module)) {
        $failures[] = "runtime.json lists {$extension}, which is not loaded";
    }
}

if ($failures !== []) {
    echo 'PAM_RUNTIME_IDENTITY_FAILED '.implode('; ', $failures).PHP_EOL;
    exit(1);
}
echo 'PAM_RUNTIME_IDENTITY_OK PHP '.PHP_VERSION." (runtime {$runtimeId}, ".php_uname('m').', '.PHP_INT_SIZE * 8
    .'-bit integers): '.implode(' ', $extensions).PHP_EOL;
