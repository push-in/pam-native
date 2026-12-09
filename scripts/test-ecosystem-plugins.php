<?php

declare(strict_types=1);

// The pure parts of scripts/ecosystem-plugins.php, without network access.
// Run: php scripts/test-ecosystem-plugins.php
require __DIR__ . '/lib/ecosystem-plugins.php';

$failures = 0;
$checks = 0;
$check = static function (string $label, mixed $actual, mixed $expected) use (&$failures, &$checks): void {
    $checks++;
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        $failures++;
    }
};

$check('both platforms', ecosystemPluginPlatforms([
    'android' => ['namespace' => 'com.example', 'sourceDirs' => ['android/src/main/kotlin']],
    'ios' => ['sourceDirs' => ['ios/Sources']],
]), ['android' => true, 'ios' => true]);
$check('a platform without sources does not count', ecosystemPluginPlatforms([
    'android' => ['dependencies' => ['androidx.core:core:1.13.1'], 'sourceDirs' => []],
    'ios' => ['frameworks' => ['UIKit']],
]), ['android' => false, 'ios' => false]);
$check('a PHP-only package', ecosystemPluginPlatforms(['php' => ['autoload' => 'src']]), ['android' => false, 'ios' => false]);
$check('a malformed manifest', ecosystemPluginPlatforms(['android' => 'yes', 'ios' => ['sourceDirs' => 'ios']]), ['android' => false, 'ios' => false]);

$check('a pull request workflow that tests the Android module', ecosystemWorkflowBuildsAndroid("on:\n  push:\n  pull_request:\njobs:\n  android:\n    steps:\n      - run: ./gradlew -p android testDebugUnitTest lintDebug\n"), true);
$check('a pull request workflow that compiles and lints', ecosystemWorkflowBuildsAndroid("on: [push, pull_request]\njobs:\n  a:\n    steps:\n      - run: gradlew assembleDebug lintDebug\n"), true);
$check('a pull request workflow on the core harness', ecosystemWorkflowBuildsAndroid("on:\n  pull_request:\njobs:\n  android:\n    uses: push-in/pam-native/.github/workflows/plugin.yml@0123abc\n"), true);
$check('a workflow on pull requests only', ecosystemWorkflowBuildsAndroid("on: pull_request\njobs:\n  a:\n    steps:\n      - run: gradlew -p android testDebugUnitTest\n"), true);
$check('a workflow without pull requests', ecosystemWorkflowBuildsAndroid("on:\n  push:\njobs:\n  a:\n    steps:\n      - run: gradlew assembleDebug\n"), false);
$check('the PHP-only publication check', ecosystemWorkflowBuildsAndroid("on:\n  pull_request:\njobs:\n  compatibility:\n    uses: push-in/pam/.github/workflows/ecosystem-compatibility.yml@main\n"), false);
$check('a missing workflow', ecosystemWorkflowBuildsAndroid(''), false);

$plugins = [
    ['repository' => 'pam-native-webrtc', 'package' => 'pushinbr/pam-native-webrtc', 'version' => '0.3.4', 'android' => true, 'ios' => true],
    ['repository' => 'pam-native-charts', 'package' => 'pushinbr/pam-native-charts', 'version' => '0.2.2', 'android' => false, 'ios' => false],
    ['repository' => 'pam-native-auth', 'package' => 'pushinbr/pam-native-auth', 'version' => '0.5.0', 'android' => true, 'ios' => false],
    ['repository' => 'pam-native-widgets', 'package' => 'pushinbr/pam-native-widgets', 'version' => '0.2.1', 'android' => false, 'ios' => true],
];
$check('requirements', ecosystemRequirements('^8.5', '^1.0', $plugins), [
    'php' => '^8.5',
    'pushinbr/pam-native' => '^1.0',
    'pushinbr/pam-native-webrtc' => '^0.3.4',
    'pushinbr/pam-native-auth' => '^0.5.0',
    'pushinbr/pam-native-widgets' => '^0.2.1',
]);

$list = ecosystemPluginList('inventory.json', $plugins);
$check('the list is sorted by repository', array_column(json_decode($list, true)['plugins'], 'repository'), [
    'pam-native-auth', 'pam-native-charts', 'pam-native-webrtc', 'pam-native-widgets',
]);
$check('the list does not depend on input order', ecosystemPluginList('inventory.json', array_reverse($plugins)), $list);
$check('the list ends with a newline', str_ends_with($list, "}\n"), true);

$listed = [
    ['package' => 'pushinbr/pam-native-auth', 'tag' => 'v0.5.0', 'commit' => 'aaa', 'android' => true, 'ios' => true],
    ['package' => 'pushinbr/pam-native-charts', 'tag' => 'v0.2.2', 'commit' => 'bbb', 'android' => false, 'ios' => false],
];
$lock = static fn (array $packages): array => ['packages' => array_map(
    static fn (array $package): array => ['name' => $package[0], 'version' => $package[1], 'source' => ['reference' => $package[2]]],
    $packages,
)];
$check('a lock of the listed releases', ecosystemLockMismatches($lock([
    ['pushinbr/pam-native', 'v1.55.0', 'ccc'],
    ['pushinbr/pam-native-auth', 'v0.5.0', 'aaa'],
    ['symfony/polyfill-mbstring', 'v1.33.0', 'ddd'],
]), $listed, 1), []);
$check('a stale lock', ecosystemLockMismatches($lock([
    ['pushinbr/pam-native', 'v0.8.0', 'ccc'],
    ['pushinbr/pam-native-auth', 'v0.2.0', 'eee'],
    ['pushinbr/pam-native-charts', 'v0.2.2', 'bbb'],
]), $listed, 1), [
    'pushinbr/pam-native-auth is locked at v0.2.0 (eee), the list has v0.5.0 (aaa)',
    'pushinbr/pam-native is locked at v0.8.0, not a 1.x release',
    'pushinbr/pam-native-charts is locked but has no native sources in the list',
]);
$check('a lock without the plugin or the core', ecosystemLockMismatches(['packages' => []], $listed, 1), [
    'pushinbr/pam-native-auth is locked at nothing, the list has v0.5.0 (aaa)',
    'pushinbr/pam-native is locked at nothing, not a 1.x release',
]);

if ($failures > 0) {
    exit(1);
}
echo "ecosystem plugins: {$checks} checks\n";
