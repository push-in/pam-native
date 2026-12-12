<?php

declare(strict_types=1);

$assert ??= static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Every file the Composer metadata names exists relative to that
// composer.json: the root one is the pushinbr/pam-native package installed
// in applications, and its extra.pam-native schema paths once named a
// resources/ directory the package root never had (board #651).
$repository = dirname(__DIR__, 3);
foreach ([$repository, $repository.'/packages/native'] as $packageRoot) {
    $metadata = json_decode((string) file_get_contents($packageRoot.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $paths = [];
    foreach ($metadata['extra']['pam-native'] ?? [] as $key => $value) {
        if (is_string($value)) {
            $paths["extra.pam-native.{$key}"] = $value;
        }
    }
    foreach ($metadata['extra']['pam']['commands'] ?? [] as $name => $command) {
        foreach (['bin', 'script'] as $kind) {
            if (isset($command[$kind])) {
                $paths["extra.pam.commands.{$name}.{$kind}"] = $command[$kind];
            }
        }
    }
    $assert(isset($paths['extra.pam-native.manifest-schema']), "{$packageRoot}/composer.json declares no manifest schema");
    foreach ($paths as $key => $path) {
        $assert(is_file($packageRoot.'/'.$path), "{$packageRoot}/composer.json {$key}: {$path} does not exist");
    }
}
