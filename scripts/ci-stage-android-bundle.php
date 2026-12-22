<?php

declare(strict_types=1);

// usage: php scripts/ci-stage-android-bundle.php <project> [android workspace]
//
// Stages a PAM Native project's bundle (assets/pam and its PNB1 pack) into
// an Android host, the step `pam-native prepare` runs for an app, without
// generating a workspace: CI builds this repository's own host (android/,
// the default) and gitignores its android/app/src/main/assets/pam. An APK
// built from it without this step has no bundle, and the app stops at
// launch on the missing pam/manifest.sha256 (board #1035). The project must
// have its Composer dependencies installed.

require_once dirname(__DIR__) . '/packages/native/cli/bootstrap.php';

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Project\Bundle;
use Pam\Native\Cli\Project\Project;

/** @var list<string> $arguments */
$arguments = array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1);
if ($arguments === [] || count($arguments) > 2) {
    fwrite(STDERR, "usage: php scripts/ci-stage-android-bundle.php <project> [android workspace]\n");
    exit(64);
}

$project = $arguments[0];
$workspace = $arguments[1] ?? dirname(__DIR__) . '/android';
if (!is_dir($workspace . '/app/src/main')) {
    fwrite(STDERR, "{$workspace} is not an Android host (no app/src/main)\n");
    exit(66);
}
if (!is_file($project . '/vendor/autoload.php')) {
    fwrite(STDERR, "{$project} has no vendor/autoload.php: run composer install in it first\n");
    exit(66);
}
if (!is_string(getenv('PAM_NATIVE_PHP')) || getenv('PAM_NATIVE_PHP') === '') {
    putenv('PAM_NATIVE_PHP=' . PHP_BINARY);
}

try {
    // Precompiled like `pam-native prepare`: a release of the same code would be.
    Bundle::stageAndroid(Project::load($project), $workspace, true);
} catch (Failure $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}

$manifest = $workspace . '/app/src/main/assets/pam/manifest.sha256';
$release = trim((string) strtok((string) file_get_contents($manifest), "\n"));
echo "staged {$project} into {$workspace}/app/src/main/assets (release {$release})\n";
