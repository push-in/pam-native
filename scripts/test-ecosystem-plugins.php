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

// --check against a fixture of the newest releases: what a plugin release or a plugin
// repository's CI change does to the committed list, with and without --allow-newer-releases.
$source = 'inventory.json';
$released = [
    ['repository' => 'pam-native-auth', 'package' => 'pushinbr/pam-native-auth', 'version' => '0.5.0', 'tag' => 'v0.5.0', 'commit' => 'aaa', 'android' => true, 'ios' => true, 'prCi' => true],
    ['repository' => 'pam-native-charts', 'package' => 'pushinbr/pam-native-charts', 'version' => '0.2.2', 'tag' => 'v0.2.2', 'commit' => 'bbb', 'android' => false, 'ios' => false, 'prCi' => false],
    ['repository' => 'pam-native-media', 'package' => 'pushinbr/pam-native-media', 'version' => '0.7.4', 'tag' => 'v0.7.4', 'commit' => 'ccc', 'android' => true, 'ios' => false, 'prCi' => false],
];
$committedList = ecosystemPluginList($source, $released);
$committedComposer = ecosystemComposerJson("{\n    \"name\": \"pushinbr/certification\",\n    \"require\": {\n        \"php\": \"^8.5\"\n    }\n}\n", '^1.0', $released);
$committedLock = $lock([
    ['pushinbr/pam-native', 'v1.55.1', 'core'],
    ['pushinbr/pam-native-auth', 'v0.5.0', 'aaa'],
    ['pushinbr/pam-native-media', 'v0.7.4', 'ccc'],
]);
$with = static function (array $plugins, string $repository, array $changes): array {
    return array_map(static fn (array $p): array => $p['repository'] === $repository ? [...$p, ...$changes] : $p, $plugins);
};
$run = static fn (array $newest, bool $allow, ?string $list = null, ?string $composer = null, ?array $lockFile = null, string $from = 'inventory.json'): array => ecosystemCheck(
    $list ?? $committedList,
    $composer ?? $committedComposer,
    $lockFile ?? $committedLock,
    $from,
    $newest,
    '^1.0',
    1,
    $allow,
);
$update = '  ' . ECOSYSTEM_UPDATE_COMMAND;
$stale = 'certification/plugins.json and certification/ecosystem/composer.json differ from the inventory and the latest releases; run ' . ECOSYSTEM_UPDATE_COMMAND;

$check('composer.json keeps its other keys', array_keys(json_decode($committedComposer, true)), ['name', 'require']);
$check('composer.json requires the plugins with sources', json_decode($committedComposer, true)['require'], [
    'php' => '^8.5', 'pushinbr/pam-native' => '^1.0', 'pushinbr/pam-native-auth' => '^0.5.0', 'pushinbr/pam-native-media' => '^0.7.4',
]);
foreach ([false, true] as $allow) {
    $flag = $allow ? ' with --allow-newer-releases' : '';
    $check("the committed releases are the newest{$flag}", $run(array_reverse($released), $allow), [
        'status' => 0, 'errors' => [], 'warnings' => [], 'plugins' => json_decode($committedList, true)['plugins'],
    ]);
}

$newer = $with($with($released, 'pam-native-media', ['version' => '0.8.0', 'tag' => 'v0.8.0', 'commit' => 'ddd', 'prCi' => true]), 'pam-native-auth', ['version' => '0.5.1', 'tag' => 'v0.5.1', 'commit' => 'eee']);
$check('newer releases fail a pull request', $run($newer, false), [
    'status' => 1,
    'errors' => [$stale, 'Only newer releases or pull request CI changes separate them; --allow-newer-releases (the Android certification CI) accepts that:',
        '  pushinbr/pam-native-auth 0.5.0 → 0.5.1', '  pushinbr/pam-native-media 0.7.4 → 0.8.0, prCi false → true'],
    'warnings' => [],
    'plugins' => json_decode(ecosystemPluginList($source, $newer), true)['plugins'],
]);
$check('newer releases warn on main and certify the committed list', $run($newer, true), [
    'status' => 0,
    'errors' => [],
    'warnings' => [
        'Plugins changed since the committed list (newer releases or pull request CI); this run certifies the committed list. Update it in a pull request:',
        '  pushinbr/pam-native-auth 0.5.0 → 0.5.1',
        '  pushinbr/pam-native-media 0.7.4 → 0.8.0, prCi false → true',
        $update,
    ],
    'plugins' => json_decode($committedList, true)['plugins'],
]);
$check('a release of a plugin without native sources warns too', $run($with($released, 'pam-native-charts', ['version' => '0.3.0', 'tag' => 'v0.3.0', 'commit' => 'fff']), true)['warnings'][1] ?? null, '  pushinbr/pam-native-charts 0.2.2 → 0.3.0');
$check('a plugin repository that adds pull request CI warns on main', $run($with($released, 'pam-native-media', ['prCi' => true]), true)['warnings'][1] ?? null, '  pushinbr/pam-native-media prCi false → true');
$check('... and fails a pull request', $run($with($released, 'pam-native-media', ['prCi' => true]), false)['status'], 1);

$divergent = [
    'a plugin added to the inventory' => [...$released, ['repository' => 'pam-native-nfc', 'package' => 'pushinbr/pam-native-nfc', 'version' => '0.2.2', 'tag' => 'v0.2.2', 'commit' => 'ggg', 'android' => true, 'ios' => true, 'prCi' => true]],
    'a plugin removed from the inventory' => array_slice($released, 0, 2),
    'a plugin replaced by another' => $with($released, 'pam-native-charts', ['repository' => 'pam-native-chat', 'package' => 'pushinbr/pam-native-chat']),
    'a newer release that adds iOS sources' => $with($released, 'pam-native-media', ['version' => '0.8.0', 'tag' => 'v0.8.0', 'commit' => 'ddd', 'ios' => true]),
    'a newer release that drops Android sources' => $with($released, 'pam-native-auth', ['version' => '0.6.0', 'tag' => 'v0.6.0', 'commit' => 'ddd', 'android' => false]),
    'an older release (a newer one was withdrawn)' => $with($released, 'pam-native-auth', ['version' => '0.4.9', 'tag' => 'v0.4.9', 'commit' => 'ddd']),
    'the same version at another commit' => $with($released, 'pam-native-auth', ['commit' => 'ddd']),
    'the same version under another tag' => $with($released, 'pam-native-auth', ['tag' => '0.5.0']),
];
foreach ($divergent as $label => $newest) {
    foreach ([false, true] as $allow) {
        $result = $run($newest, $allow);
        $check($label . ($allow ? ' with --allow-newer-releases' : ''), [$result['status'], $result['warnings'], count($result['errors'])], [1, [], 1]);
    }
}
// QA #431: a divergence next to a newer release of another plugin still fails with the option.
$newerMedia = ['version' => '0.8.0', 'tag' => 'v0.8.0', 'commit' => 'ddd'];
foreach ([
    'a plugin added last in the inventory, next to a newer release' => [...$with($released, 'pam-native-media', $newerMedia), ['repository' => 'pam-native-zz', 'package' => 'pushinbr/pam-native-zz', 'version' => '0.1.0', 'tag' => 'v0.1.0', 'commit' => 'zzz', 'android' => true, 'ios' => true, 'prCi' => true]],
    'the same version at another commit, next to a newer release' => $with($with($released, 'pam-native-media', $newerMedia), 'pam-native-auth', ['commit' => 'ddd']),
] as $label => $newest) {
    $result = $run($newest, true);
    $check($label . ' with --allow-newer-releases', [$result['status'], $result['warnings']], [1, []]);
}
$check('another inventory with --allow-newer-releases', $run($newer, true, from: 'other.json')['status'], 1);

$check('newer releases with a lock that is not the committed one', $run($newer, true, lockFile: $lock([
    ['pushinbr/pam-native', 'v1.55.1', 'core'],
    ['pushinbr/pam-native-auth', 'v0.5.1', 'eee'],
    ['pushinbr/pam-native-media', 'v0.7.4', 'ccc'],
])), [
    'status' => 1,
    'errors' => [
        'certification/ecosystem/composer.lock does not lock the listed releases; run composer update --working-dir=certification/ecosystem',
        '  pushinbr/pam-native-auth is locked at v0.5.1 (eee), the list has v0.5.0 (aaa)',
    ],
    'warnings' => [],
    'plugins' => json_decode($committedList, true)['plugins'],
]);
$check('newer releases with requirements that are not the committed list\'s', $run($newer, true, composer: ecosystemComposerJson($committedComposer, '^1.0', $newer))['status'], 1);
$check('newer releases with a hand-edited list', $run($newer, true, list: str_replace('    ', "\t", $committedList))['status'], 1);
$check('newer releases with a list that is not JSON', $run($newer, true, list: '')['status'], 1);

$check('drift of equal lists', ecosystemReleaseDrift(json_decode($committedList, true), json_decode($committedList, true)), []);
$check('drift without plugins', ecosystemReleaseDrift([], json_decode($committedList, true)), null);

// What the pull request that updates the pins lists.
$entry = static fn (string $name, string $version, array $extra = []): array => [
    'repository' => "pam-native-{$name}", 'package' => "pushinbr/pam-native-{$name}", 'version' => $version,
    'tag' => "v{$version}", 'commit' => str_repeat(substr($version, -1), 40), 'android' => true, 'ios' => true, 'prCi' => true, ...$extra,
];
$changesBefore = ['plugins' => [$entry('camera', '0.1.2', ['prCi' => false]), $entry('calls', '0.2.4'), $entry('gpu', '0.1.2'), $entry('nfc', '0.2.3')]];
$changesAfter = ['plugins' => [$entry('auth-session', '0.1.0'), $entry('camera', '0.1.3'), $entry('calls', '0.2.4'), $entry('gpu', '0.1.2', ['ios' => false])]];
$check('list changes: added, newer, platform, removed, sorted by package', ecosystemListChanges($changesBefore, $changesAfter), [
    'pushinbr/pam-native-auth-session added at 0.1.0',
    'pushinbr/pam-native-camera 0.1.2 → 0.1.3, prCi false → true',
    'pushinbr/pam-native-gpu ios true → false',
    'pushinbr/pam-native-nfc removed',
]);
$check('list changes: a release retagged under the same version', ecosystemListChanges(
    ['plugins' => [$entry('calls', '0.2.4')]],
    ['plugins' => [$entry('calls', '0.2.4', ['commit' => str_repeat('a', 40)])]],
), ['pushinbr/pam-native-calls 0.2.4 retagged (' . str_repeat('4', 40) . ' → ' . str_repeat('a', 40) . ')']);
$check('list changes: equal lists', ecosystemListChanges($changesBefore, $changesBefore), []);
$check('list changes: from a malformed file', ecosystemListChanges([], ['plugins' => [$entry('calls', '0.2.4')]]), ['pushinbr/pam-native-calls added at 0.2.4']);

// The options, which the script reads before any network access.
$script = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/ecosystem-plugins.php');
foreach (['--allow-newer-releases' => 2, '--check --newer' => 2] as $options => $expected) {
    exec("{$script} {$options} 2>&1", $output, $status);
    $check("php scripts/ecosystem-plugins.php {$options}", $status, $expected);
}
$output = [];
exec("{$script} --changes-from=" . escapeshellarg(dirname(__DIR__) . '/certification/plugins.json') . ' 2>&1', $output, $status);
$check('--changes-from the committed list itself', [$status, $output], [0, []]);
$output = [];
exec("{$script} --changes-from=" . escapeshellarg(__DIR__ . '/missing-plugins.json') . ' 2>&1', $output, $status);
$check('--changes-from a missing file', $status, 2);

if ($failures > 0) {
    exit(1);
}
echo "ecosystem plugins: {$checks} checks\n";
