<?php

declare(strict_types=1);

/*
 * Unit tests of the PHP developer CLI (packages/native/cli), ported from the
 * Rust CLI's tests. Run: php tests/cli/unit.php
 */

use Pam\Native\Cli\Application;
use Pam\Native\Cli\Commands\AndroidBuild;
use Pam\Native\Cli\Commands\Apple;
use Pam\Native\Cli\Commands\Audit;
use Pam\Native\Cli\Commands\Generators;
use Pam\Native\Cli\Commands\Inspect;
use Pam\Native\Cli\Commands\Release;
use Pam\Native\Cli\Commands\SafeAreaLint;
use Pam\Native\Cli\Dev\AdbReverse;
use Pam\Native\Cli\Dev\AndroidDevAdb;
use Pam\Native\Cli\Dev\DevEvent;
use Pam\Native\Cli\Dev\DevScanner;
use Pam\Native\Cli\Dev\DevServer;
use Pam\Native\Cli\Dev\Manifest;
use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Type;
use Pam\Native\Cli\Json\ValueDeserializer;
use Pam\Native\Cli\Json\Writer;
use Pam\Native\Cli\Project\AndroidHost;
use Pam\Native\Cli\Project\AppleHost;
use Pam\Native\Cli\Project\ApplePlist;
use Pam\Native\Cli\Project\Bundle;
use Pam\Native\Cli\Project\BundlePaths;
use Pam\Native\Cli\Project\Engine;
use Pam\Native\Cli\Project\HostPhp;
use Pam\Native\Cli\Project\Plugin;
use Pam\Native\Cli\Project\PluginHarness;
use Pam\Native\Cli\Project\PluginPlans;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Routes;
use Pam\Native\Cli\Project\RuntimeInstall;
use Pam\Native\Cli\Project\Schema;
use Pam\Native\Cli\Project\Tools;
use Pam\Native\Cli\Project\Validate;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;
use Pam\Native\Protocol;

require dirname(__DIR__, 2) . '/cli/bootstrap.php';

$failures = 0;
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};
$fails = static function (Closure $action): ?string {
    try {
        $action();
    } catch (Failure | JsonError $error) {
        return $error->getMessage();
    }

    return null;
};
$temporary = static function (string $name): string {
    $root = sys_get_temp_dir() . '/pam-cli-' . $name . '-' . getmypid() . '-' . hrtime(true);
    mkdir($root, 0755, true);

    return $root;
};
$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
};
$write = static function (string $path, string $contents): void {
    @mkdir(dirname($path), 0755, true);
    file_put_contents($path, $contents);
};
$quiet = static function (Closure $action): string {
    ob_start();
    try {
        $action();
    } finally {
        $output = (string) ob_get_clean();
    }

    return $output;
};

// Rust text formatting.
$assert(Rust::debug("a\"b\\c\n\t\r\0\u{7f}é\u{200b}") === '"a\\"b\\\\c\\n\\t\\r\\0\\u{7f}é\\u{200b}"', 'Debug escapes strings like Rust');
$assert(Rust::lossy("a\xffb\xe2\x82") === "a\u{FFFD}b\u{FFFD}", 'lossy UTF-8 replaces invalid sequences');
foreach ([[1.0, '1.0'], [0.1, '0.1'], [1e15, '1000000000000000.0'], [1e16, '1e+16'], [1.5e-5, '0.000015'], [1e-6, '1e-6'], [1e-5, '0.00001'], [-0.0, '-0.0'], [1.8446744073709552e19, '1.8446744073709552e+19']] as [$value, $text]) {
    $assert(Rust::f64($value) === $text, "serde_json float {$text}");
}
$assert(Rust::f32(Rust::toF32(0.1)) === '0.1' && Rust::f32(24.0) === '24' && Rust::f32Debug(24.0) === '24.0', 'f32 Display and Debug');
$assert(Rust::padRight('é', 3) === 'é  ', 'padding counts characters');

// serde_json decoding.
$decode = static fn (string $json, array $type): mixed => Deserializer::fromStr($json, $type);
$assert($fails(static fn () => $decode('{"version":1.5}', Schema::manifest())) === 'invalid type: floating point `1.5`, expected u32 at line 1 column 14', 'float for u32');
$assert($fails(static fn () => $decode("{\n \"x\": 1}", Schema::manifest())) === 'unknown field `x`, expected one of `$schema`, `version`, `applicationId`, `name`, `entry`, `runtime`, `versionCode`, `versionName`, `targets`, `android`, `ios`, `web`, `appearance`, `theme`, `devErrorOverlay`, `modules`, `views`, `plugins`, `links`, `routes`, `linking` at line 2 column 4', 'unknown field');
$assert($fails(static fn () => $decode('{"version":1,"applicationId":"a.b"}', Schema::manifest())) === 'missing field `name` at line 1 column 35', 'missing field');
$assert($fails(static fn () => $decode('[1', Type::value())) === 'EOF while parsing a list at line 1 column 2', 'EOF in a list');
$value = $decode('{"b":1,"a":[true,null,-0,1.5e300,18446744073709551615]}', Type::value());
$assert(Writer::compact($value) === '{"a":[true,null,-0.0,1.5e+300,18446744073709551615],"b":1}', 'Value keeps serde_json numbers and sorts keys');
$assert(Writer::pretty($decode('{"a":[],"b":{}}', Type::value())) === "{\n  \"a\": [],\n  \"b\": {}\n}", 'pretty printing');
$assert(Writer::string("\u{1f}\u{7f}é\"") === '"\\u001f' . "\u{7f}é" . '\\""', 'string escaping');

// dev_error_overlay_accepts_flags_and_always
$overlay = static fn (string $value): string => $decode('{"version":1,"applicationId":"dev.pam.errors","name":"Errors","entry":"index.php","devErrorOverlay":' . $value . '}', Schema::manifest())['dev_error_overlay'];
$assert($overlay('true') === 'debug' && $overlay('false') === 'off' && $overlay('"always"') === 'always', 'devErrorOverlay flags');
$assert($fails(static fn () => $overlay('"sometimes"')) !== null, 'devErrorOverlay rejects other text');
$assert($decode('{"version":1,"applicationId":"dev.pam.errors","name":"Errors","entry":"index.php"}', Schema::manifest())['dev_error_overlay'] === 'debug', 'devErrorOverlay default');

// plugins_default_to_the_android_min_sdk_floor
$plugin = $decode('{"version":1,"protocol":1,"pamNative":{"minimum":"1.0.0","maximumExclusive":"2.0.0"},"android":{"namespace":"community.example.plugin"}}', Schema::plugin());
$assert($plugin['android']['min_sdk'] === Project::ANDROID_MIN_SDK_FLOOR && Project::ANDROID_MIN_SDK_FLOOR === 24, 'plugin minSdk defaults to the floor');
$assert($decode('{"version":1,"applicationId":"a.b","name":"n","entry":"i"}', Schema::manifest())['android']['min_sdk'] === 26, 'app minSdk default');

// branch_installs_use_the_cli_release_for_plugin_checks
$cli = Validate::releaseVersion(Protocol::SDK_VERSION);
$assert(Plugin::installedReleaseVersion('dev-feat/ios-build') === $cli && Plugin::installedReleaseVersion('1.x-dev') === $cli, 'branch installs use the CLI release');
$assert(Plugin::installedReleaseVersion('v1.43.2') === [1, 43, 2], 'v-prefixed release');
$assert($fails(static fn () => Plugin::installedReleaseVersion('banana')) === '"banana" is not a semantic release version', 'invalid release');
$assert(Validate::releaseVersion('1.2', $error) === null && $error === '"1.2" must contain major.minor.patch', 'release needs three numbers');

// plugin_capabilities_are_ones_the_php_runtime_accepts
$protocol = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Protocol.php');
foreach (Plugin::CAPABILITIES as $capability) {
    $assert(str_contains($protocol, "'{$capability}'"), "{$capability} is in Protocol::CAPABILITIES");
}

// mobile_audit_classifies_sensitive_native_authority and stable integer contracts
$assert([Audit::INFO, Audit::WARNING, Audit::HIGH, Audit::CRITICAL] === [1, 2, 3, 4], 'audit severities are stable integers');
$assert(Audit::iosUsageSeverity('NSUserTrackingUsageDescription') === Audit::CRITICAL && Audit::iosUsageSeverity('NSFaceIDUsageDescription') === Audit::HIGH
    && Audit::iosUsageSeverity('NFCReaderUsageDescription') === Audit::HIGH && Audit::iosUsageSeverity('NSMotionUsageDescription') === Audit::WARNING, 'iOS usage severities');

// parses_mobile_audit_ci_policy
$options = Audit::parse(['fixture', '--json', '--deny-high']);
$assert($options === ['project' => 'fixture', 'json' => true, 'deny' => Audit::HIGH], 'audit options');
$assert($fails(static fn () => Audit::parse(['--unknown'])) === 'usage: pam mobile audit [project] [--json] [--deny-high]', 'unknown audit option');
$assert($fails(static fn () => Audit::parse(['a', 'b'])) !== null, 'audit takes one project');

// detects_supported_java_major_versions
$assert(Tools::javaMajorVersion('openjdk version "17.0.12"') === 17 && Tools::javaMajorVersion('java version "1.8.0_402"') === 8
    && Tools::javaMajorVersion('openjdk version "21"') === 21 && Tools::javaMajorVersion('not java') === null, 'Java major versions');

// generator_names_are_safe_and_human_readable
$assert(Generators::validName('Checkout') && Generators::validName('HTTPClient2') && !Generators::validName('checkout') && !Generators::validName('../Checkout'), 'generator names');
$assert(Generators::kebabCase('CheckoutForm') === 'checkout-form' && Generators::kebabCase('HTTPClient') === 'http-client' && Generators::kebabCase('MyHTTPClient2') === 'my-http-client2', 'kebab case');
$assert(Validate::mimeType('image/*') && Validate::mimeType('application/vnd.example+json') && !Validate::mimeType('image') && !Validate::mimeType('image/<script>'), 'MIME types');

// ios_plugin_metadata_rejects_unsafe_versions_and_class_names
$assert(Validate::iosVersion('15.0') === [15, 0] && Validate::iosVersion('26.1') !== null && Validate::iosVersion('15') === null
    && Validate::iosVersion('15.0.1') === null && Validate::iosVersion('v15.0') === null, 'iOS versions');
$assert(Validate::swiftClassName('PamFirebase.FirebaseModule') && Validate::swiftClassName('FirebaseModule') && !Validate::swiftClassName('PamFirebase/FirebaseModule')
    && !Validate::swiftClassName('PamFirebase..FirebaseModule') && !Validate::swiftClassName('1FirebaseModule'), 'Swift class names');

// ios_links_validate_bounds_reserved_schemes_and_domain_syntax
$iosDefaults = Type::defaults(Schema::manifest()[2][10][2]);
foreach (['', 'https', 'file', 'pam-native-abcd', 'bad scheme', '1invalid', 'zechat://'] as $scheme) {
    $assert($fails(static fn () => Project::validateIosLinks(['url_schemes' => [$scheme]] + $iosDefaults)) !== null, "rejects scheme {$scheme}");
}
foreach (['example.com', 'applinks:', 'applinks:bad/path', 'applinks:bad?mode=developer', 'applinks:bad..host', 'applinks:host.-bad', 'applinks:*'] as $domain) {
    $assert($fails(static fn () => Project::validateIosLinks(['associated_domains' => [$domain]] + $iosDefaults)) !== null, "rejects domain {$domain}");
}
$assert($fails(static fn () => Project::validateIosLinks(['url_schemes' => ['zechat', 'ZECHAT']] + $iosDefaults)) !== null, 'duplicate schemes');
$assert($fails(static fn () => Project::validateIosLinks(['url_schemes' => array_map(static fn (int $n): string => "app{$n}", range(0, 32))] + $iosDefaults)) !== null, 'at most 32 schemes');

// routes: prefixes, links, merges and manifests.
$routeManifest = $decode('{"version":1,"routes":[
    {"name":"login","path":"/login","linkable":true,"kind":1},
    {"name":"tabs","path":null,"linkable":false,"kind":4},
    {"name":"chats","path":"/chats","linkable":true},
    {"name":"chat","path":"/chat/{id}","linkable":true,"aliases":["/group/{id}"]},
    {"name":"chat-topic","path":"/chat/{id}/topic/{topic}","linkable":true},
    {"name":"home","path":"/","linkable":true},
    {"name":"secret","path":"/secret","linkable":false}
]}', Schema::routeManifest());
$assert(Routes::pathPrefix('/chat/{id}') === '/chat/' && Routes::pathPrefix('/settings') === '/settings' && Routes::pathPrefix('/u/{name}/posts') === '/u/'
    && Routes::pathPrefix('/') === null && Routes::pathPrefix('/{slug}') === null, 'route prefixes');
$links = Routes::deriveLinks(['schemes' => ['example'], 'hosts' => ['app.example.com'], 'auto_verify' => true], $routeManifest);
$custom = array_values(array_filter($links, static fn (array $link): bool => $link['scheme'] === 'example'));
$assert(count($custom) === 1 && $custom[0]['host'] === null && !$custom[0]['auto_verify'], 'one custom-scheme link');
$https = array_values(array_filter($links, static fn (array $link): bool => $link['scheme'] === 'https'));
$assert(array_column($https, 'path_prefix') === ['/chat/', '/chats', '/group/', '/login'], 'one link per prefix');
$assert(Routes::deriveLinks(['schemes' => [], 'hosts' => [], 'auto_verify' => true], $routeManifest) === [], 'no links without configuration');
$assert(Routes::associatedDomains(['hosts' => ['a.example.com', 'b.example.com']]) === ['applinks:a.example.com', 'applinks:b.example.com'], 'associated domains');
$assert(Routes::mergeUnique(['EXAMPLE'], ['example']) === ['EXAMPLE'] && Routes::mergeUnique(['EXAMPLE'], ['other']) === ['EXAMPLE', 'other'], 'merge skips duplicates');

// route_paths_become_android_and_ios_links
$manifest = $decode('{"version":1,"applicationId":"app.pam.routes","name":"Routes","entry":"index.php","android":{"deepLinks":[{"scheme":"routes"}]},"ios":{"urlSchemes":["ROUTES"]},"links":{"schemes":["routes"],"hosts":["app.example.com"]}}', Schema::manifest());
$routes = $decode('{"version":1,"routes":[{"name":"chat","path":"/chat/{id}","linkable":true},{"name":"settings","path":"/settings","linkable":true},{"name":"tabs","path":null,"linkable":false}]}', Schema::routeManifest());
$merged = Project::mergeRouteLinks($manifest, $routes);
$assert(array_map(static fn (array $link): array => [$link['scheme'], $link['host'], $link['path_prefix'], $link['auto_verify']], $merged['android']['deep_links'])
    === [['routes', null, null, false], ['https', 'app.example.com', '/chat/', true], ['https', 'app.example.com', '/settings', true]], 'route links merge');
$assert($merged['ios']['url_schemes'] === ['ROUTES'] && $merged['ios']['associated_domains'] === ['applinks:app.example.com'], 'iOS link merge');
$assert($fails(static fn () => Project::validateIosLinks($merged['ios'])) === null, 'merged iOS links are valid');
$assert(count(Project::mergeRouteLinks($merged, $routes)['android']['deep_links']) === 3, 'merging twice adds nothing');

// manifest_versions_are_checked and apps_without_routes_php_skip_compilation
$directory = $temporary('routes');
$write($directory . '/routes.manifest.json', '{"version":2,"routes":[]}');
$assert(str_contains((string) $fails(static fn () => Routes::readManifest($directory . '/routes.manifest.json')), 'unsupported'), 'route manifest version');
$write($directory . '/routes.manifest.json', '{"version":1,"routes":[{"name":"a","path":"/a","linkable":true}]}');
$assert(count(Routes::readManifest($directory . '/routes.manifest.json')['routes']) === 1, 'route manifest');
$routeOptions = Type::defaults(Schema::routesOptions());
$assert(Routes::compile($directory, $routeOptions) === null, 'no routes.php');
$write($directory . '/routes.php', "<?php\n");
$assert(str_contains((string) $fails(static fn () => Routes::compile($directory, $routeOptions)), 'pam-native-routes is missing'), 'missing route compiler');
$remove($directory);

// route_compilation_is_skipped_while_its_inputs_are_unchanged
$directory = $temporary('route-stamp');
$compilerLog = $directory . '/compiled.log';
$write($directory . '/vendor/bin/pam-native-routes', "<?php\n"
    . "\$options = [];\nforeach (array_slice(\$argv, 3) as \$argument) { [\$key, \$value] = explode('=', substr(\$argument, 2), 2); \$options[\$key] = \$value; }\n"
    . "file_put_contents(" . var_export($compilerLog, true) . ", 'x', FILE_APPEND);\n"
    . "@mkdir(dirname(\$options['manifest']), 0777, true);\n"
    . "file_put_contents(\$options['manifest'], json_encode(['version' => 1, 'routes' => [['name' => 'home', 'path' => '/', 'linkable' => true]]]));\n"
    . "if (getenv('OLD_COMPILER') === false && isset(\$options['deps'])) file_put_contents(\$options['deps'], json_encode([\$argv[1], __FILE__]));\n");
$write($directory . '/routes.php', "<?php\n");
$write($directory . '/src/Screens/Home.php', "<?php\n");
$past = static function () use ($directory): void {
    foreach (['routes.php', 'vendor/bin/pam-native-routes', 'src/Screens/Home.php', 'src/Screens/Extra.php'] as $file) {
        if (is_file($directory . '/' . $file)) {
            touch($directory . '/' . $file, time() - 30);
        }
    }
};
$compiles = static function () use ($compilerLog): int {
    clearstatcache();
    return is_file($compilerLog) ? (int) filesize($compilerLog) : 0;
};
$previousPhp = getenv('PAM_NATIVE_PHP');
putenv('PAM_NATIVE_PHP=' . PHP_BINARY);
putenv('PAM_NATIVE_OPCACHE=0');
$past();
Routes::compile($directory, $routeOptions);
$assert($compiles() === 1 && is_file($directory . '/.pam-native/routes.stamp.json') && !is_file($directory . '/.pam-native/routes.deps.json'), 'first compilation records its stamp');
$assert(Routes::compile($directory, $routeOptions) === Routes::readManifest($directory . '/.pam-native/routes.manifest.json') && $compiles() === 1, 'unchanged inputs reuse the manifest');
$write($directory . '/src/Screens/Home.php', "<?php // edited\n");
$past();
Routes::compile($directory, $routeOptions);
$assert($compiles() === 2, 'an edited source recompiles');
Routes::compile($directory, $routeOptions);
$assert($compiles() === 2, 'then the cache applies again');
$write($directory . '/src/Screens/Extra.php', "<?php\n");
$past();
Routes::compile($directory, $routeOptions);
$assert($compiles() === 3, 'a new source recompiles');
touch($directory . '/routes.php');
Routes::compile($directory, $routeOptions);
Routes::compile($directory, $routeOptions);
$assert($compiles() === 5, 'an input modified in the second of the compilation is never trusted');
$past();
Routes::compile($directory, $routeOptions);
unlink($directory . '/.pam-native/routes.manifest.json');
Routes::compile($directory, $routeOptions);
$assert($compiles() === 7, 'a deleted manifest recompiles');
putenv('PAM_NATIVE_ROUTES_CACHE=0');
Routes::compile($directory, $routeOptions);
$assert($compiles() === 8, 'PAM_NATIVE_ROUTES_CACHE=0 always compiles');
putenv('PAM_NATIVE_ROUTES_CACHE');
putenv('OLD_COMPILER=1');
$write($directory . '/src/Screens/Home.php', "<?php // edited again\n");
$past();
Routes::compile($directory, $routeOptions);
Routes::compile($directory, $routeOptions);
$assert($compiles() === 10 && !is_file($directory . '/.pam-native/routes.stamp.json'), 'a compiler without --deps is never skipped');
putenv('OLD_COMPILER');
putenv('PAM_NATIVE_OPCACHE');
putenv($previousPhp === false ? 'PAM_NATIVE_PHP' : 'PAM_NATIVE_PHP=' . $previousPhp);
$remove($directory);

// build_time_php_gets_the_opcache_file_cache
$cacheHome = $temporary('opcache-home');
$previousCache = getenv('XDG_CACHE_HOME');
$previousScan = getenv('PHP_INI_SCAN_DIR');
putenv('XDG_CACHE_HOME=' . $cacheHome);
putenv('PHP_INI_SCAN_DIR=/etc/php/conf.d');
$environment = HostPhp::compilerEnvironment();
$ini = (string) @file_get_contents($cacheHome . '/pam-native/php.d/90-pam-native-opcache.ini');
$assert(($environment['PHP_INI_SCAN_DIR'] ?? null) === '/etc/php/conf.d' . PATH_SEPARATOR . $cacheHome . '/pam-native/php.d'
    && str_contains($ini, 'opcache.file_cache="' . $cacheHome . '/pam-native/opcache"') && str_contains($ini, 'opcache.validate_timestamps=1')
    && is_dir($cacheHome . '/pam-native/opcache'), 'opcache ini directory is added to the scan path');
putenv('PHP_INI_SCAN_DIR');
$assert((HostPhp::compilerEnvironment()['PHP_INI_SCAN_DIR'] ?? null) === PATH_SEPARATOR . $cacheHome . '/pam-native/php.d', 'an empty entry keeps the default scan directory');
putenv('PAM_NATIVE_OPCACHE=0');
$assert(HostPhp::compilerEnvironment() === HostPhp::environment(), 'PAM_NATIVE_OPCACHE=0 turns it off');
putenv('PAM_NATIVE_OPCACHE');
putenv($previousCache === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $previousCache);
putenv($previousScan === false ? 'PHP_INI_SCAN_DIR' : 'PHP_INI_SCAN_DIR=' . $previousScan);
$remove($cacheHome);

// host_php_gets_its_own_ini_scan_dir_back
$scanDirectory = getenv('PHP_INI_SCAN_DIR');
putenv('PHP_INI_SCAN_DIR=');
$assert(HostPhp::environment() === ['PHP_INI_SCAN_DIR' => null], 'blank scan dir is removed');
putenv('PHP_INI_SCAN_DIR=/etc/php/conf.d');
$assert(HostPhp::environment() === null, 'configured scan dir is kept');
putenv('PHP_INI_SCAN_DIR');
$assert(HostPhp::environment() === null, 'unset scan dir');
if (is_string($scanDirectory)) {
    putenv('PHP_INI_SCAN_DIR=' . $scanDirectory);
}

// ios_runtime_comes_from_the_pinned_manifest_or_its_immutable_release
$home = $temporary('ios-runtime');
mkdir($home . '/runtime');
[$url, $pinned] = Inspect::iosRuntimeSource($home, '8.5.12-r1');
$assert(str_ends_with($url, '/runtime-ios-8.5.12-r1/pam-ios-runtime-8.5.12-r1.tar.gz') && $pinned === null, 'release asset without a manifest');
$write($home . '/runtime/ios-runtimes.json', '{"schemaVersion":1,"runtimes":{"8.5.12-r1":{"url":"https://example.test/x.tar.gz","sha256":"' . str_repeat('A', 64) . '"}}}');
$assert(Inspect::iosRuntimeSource($home, '8.5.12-r1') === ['https://example.test/x.tar.gz', str_repeat('a', 64)], 'pinned runtime');
$assert(str_contains(Inspect::iosRuntimeSource($home, '8.4.27-r1')[0], 'runtime-ios-8.4.27-r1'), 'other runtimes use their release');
$remove($home);

// Engine sources and the marker of prebuilt iOS engines.
$root = $temporary('engine');
$failed = null;
try {
    AndroidBuild::requireEngineSources($root);
} catch (Failure $error) {
    $failed = $error->getMessage();
}
$assert(is_string($failed) && str_contains($failed, 'engine sources are missing under') && str_contains($failed, 'CMake compiles the engine'), 'Android builds need the C engine sources');
$write($root . '/engine/include/pam_native_keys.h', "ListWindowed = 542,\nNext = 543,");
$write($root . '/engine/src/layout.c', 'static float cross_margin(void) { return 0.0f; }');
$write($root . '/native/pam_native_engine.h', '/* abi */');
$fingerprint = (string) Engine::protocolFingerprint($root);
$recorded = Protocol::SDK_VERSION . "\nprotocol={$fingerprint}\nengine=" . Engine::sourceFingerprint($root) . "\n";
$assert(Engine::markerMatches($recorded, $root, true), 'recorded engine fingerprint');
$assert(!Engine::markerMatches(Protocol::SDK_VERSION . "\nprotocol={$fingerprint}\n", $root, true), 'iOS requires the engine line');
$write($root . '/engine/src/layout.c', 'static float cross_margin(void) { return -16.0f; }');
$assert(!Engine::markerMatches($recorded, $root, false) && Engine::markerMatches(Protocol::SDK_VERSION . "\nprotocol={$fingerprint}\n", $root, false), 'engine-only fix invalidates a recorded marker');
AndroidBuild::requireEngineSources($root);
$remove($root);
$root = $temporary('engine-shell');
$listing = '';
foreach (['engine/include/pam_native_keys.h' => 'a', 'engine/src/engine.c' => 'b', 'native/pam_native_engine.h' => 'c'] as $path => $text) {
    $write($root . '/' . $path, $text);
    $listing .= hash('sha256', $text) . '  ' . $path . "\n";
}
$assert(Engine::sourceFingerprint($root) === substr(hash('sha256', $listing), 0, 16), 'fingerprint matches the shell recipe');
$remove($root);

// Projects: generators, debug application ids, plugins and share config.
$project = static function (string $name, string $manifest) use ($temporary, $write): string {
    $root = $temporary($name);
    $write($root . '/vendor/autoload.php', "<?php\n");
    $write($root . '/index.php', "<?php\n");
    $write($root . '/pam-native.json', $manifest);

    return $root;
};

// generators_create_complete_files_and_refuse_overwrites
$root = $project('generators', '{"$schema":"vendor/pam/native/resources/pam-native.schema.json","version":1,"applicationId":"app.pam.generated","name":"Generated","entry":"index.php","modules":[],"views":[]}');
$generate = static fn (string $command, string ...$arguments): ?string => (static function () use ($command, $arguments, $quiet, $fails): ?string {
    $error = null;
    $quiet(static function () use ($command, $arguments, $fails, &$error): void {
        $error = $fails(static fn () => Application::run([$command, ...$arguments]));
    });
    return $error;
})();
$assert($generate('make:screen', 'Orders', $root) === null && is_file($root . '/src/Screens/Orders.pam'), 'screen');
$assert(str_starts_with((string) $generate('make:screen', 'Orders', $root), 'refusing to overwrite existing generated file'), 'screen overwrite refused');
$assert($generate('make:component', 'MetricCard', $root) === null && is_file($root . '/src/Components/MetricCard.pam'), 'component');
$assert($generate('make:feature', 'Checkout', $root) === null, 'feature');
foreach (['CheckoutScreen.pam', 'CheckoutSummary.pam', 'CheckoutService.php', 'CheckoutRoutes.php'] as $file) {
    $assert(is_file($root . '/src/Features/Checkout/' . $file), "feature {$file}");
}
$assert(is_file($root . '/tests/Features/CheckoutServiceTest.php'), 'feature test');
$assert(str_contains((string) file_get_contents($root . '/src/Features/Checkout/CheckoutScreen.pam'), '<template language="2">'), 'feature screen template');
$assert($generate('make:feature', 'Checkout', $root) !== null, 'feature overwrite refused');
// generators_emit_templates_that_mount_with_the_default_theme: every class in
// the generated templates is a pamLab theme class or a utility, and every
// generated component mounts under it (an unknown class only fails at mount).
$templates = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/generated_templates.php') . ' ' . escapeshellarg($root) . ' 2>&1', $templates, $templatesStatus);
$assert($templatesStatus === 0, "generated templates mount with the pamLab theme:\n" . implode("\n", $templates));
$assert($generate('make:native-view', 'CameraPreview', $root) === null, 'native view');
$written = json_decode((string) file_get_contents($root . '/pam-native.json'), true);
$assert(($written['views'][0]['class'] ?? null) === 'app.pam.generated.views.CameraPreviewFactory' && array_key_first($written) === '$schema', 'native view registered, keys sorted');
$assert(is_file($root . '/android/src/main/kotlin/app/pam/generated/views/CameraPreviewFactory.kt'), 'native view factory');
$loaded = Project::load($root);
$assert($loaded->debugApplicationId() === 'app.pam.generated.debug', 'debug application id');
$write($root . '/.pam/google-services.json', '{}');
$assert($loaded->debugApplicationId() === 'app.pam.generated' && $loaded->isolatedDebugApplicationId() === null, 'Firebase debug builds share the production id');
$written['android'] = ['debugApplicationIdSuffix' => '.qa'];
$write($root . '/pam-native.json', json_encode($written));
$loaded = Project::load($root);
$assert($loaded->debugApplicationId() === 'app.pam.generated.qa' && $loaded->isolatedDebugApplicationId() === 'app.pam.generated.qa', 'debug suffix');
$written['android'] = ['debugFirebase' => false];
$write($root . '/pam-native.json', json_encode($written));
$loaded = Project::load($root);
$assert($loaded->manifest['android']['debug_firebase'] === false && $loaded->debugApplicationId() === 'app.pam.generated.debug', 'debugFirebase false');
$assert($loaded->manifest['ios']['firebase_messaging'] === true, 'iOS Firebase Messaging is on by default');
$written['ios'] = ['firebaseMessaging' => false];
$write($root . '/pam-native.json', json_encode($written));
$assert(Project::load($root)->manifest['ios']['firebase_messaging'] === false, 'ios.firebaseMessaging false');
unset($written['ios']);
$written['android'] = ['debugApplicationIdSuffix' => '.bad-suffix'];
$write($root . '/pam-native.json', json_encode($written));
$assert($fails(static fn () => Project::load($root)) !== null, 'invalid debug suffix');
foreach ([[24, true], [25, true], [23, false]] as [$minSdk, $valid]) {
    $written['android'] = ['debugApplicationIdSuffix' => '.qa', 'minSdk' => $minSdk];
    $write($root . '/pam-native.json', json_encode($written));
    $assert(($fails(static fn () => Project::load($root)) === null) === $valid, "minSdk {$minSdk}");
}
$remove($root);

// composer_plugins_are_discovered_locked_and_autolinked (discovery, lock and audit)
$root = $project('plugins', '{"version":1,"applicationId":"app.pam.plugins","name":"Plugins","entry":"index.php","android":{"minSdk":26,"targetSdk":36},"ios":{"minimumVersion":"18.0"},"modules":[],"views":[]}');
$package = $root . '/vendor/community/example';
foreach (['android/src/main/kotlin', 'ios/Sources', 'ios/Resources', 'ios/ShareExtension'] as $directory) {
    mkdir($package . '/' . $directory, 0755, true);
}
$write($package . '/ios/App.entitlements', '<?xml version="1.0"?><plist/>');
$write($package . '/ios/ShareInfo.plist', '<?xml version="1.0"?><plist/>');
$write($package . '/pam-native.idl.json', '{"version":1,"namespace":"Community.Example"}');
$write($root . '/vendor/composer/installed.json', '{"packages":[{"name":"pushinbr/pam-native","version":"v0.6.0"},{"name":"community/example","version":"1.2.3","install-path":"../community/example","extra":{"pam-native":{"plugin":"pam-native.plugin.json"}}}]}');
$write($root . '/composer.lock', '{"packages":[{"name":"community/example","version":"1.2.3"}],"packages-dev":[]}');
$write($package . '/pam-native.plugin.json', '{"version":1,"protocol":1,"pamNative":{"minimum":"0.6.0","maximumExclusive":"0.9.0"},"php":{"provider":"Community\\\\Example\\\\PluginProvider"},
    "android":{"namespace":"community.example.plugin","minSdk":26,"sourceDirs":["android/src/main/kotlin"],"permissions":["android.permission.CAMERA"],"dependencies":["androidx.core:core-ktx:1.17.0"]},
    "ios":{"minimumVersion":"15.0","sourceDirs":["ios/Sources"],"resourceDirs":["ios/Resources"],"swiftPackages":[{"url":"https://github.com/apple/swift-collections.git","requirement":{"kind":1,"value":"1.1.0"},"products":["Collections"]}],
        "frameworks":["AuthenticationServices"],"usageDescriptions":{"NSFaceIDUsageDescription":"Authenticate your account."},"entitlements":"ios/App.entitlements",
        "extensions":[{"kind":1,"name":"CommunityShare","bundleSuffix":"share","sourceDirs":["ios/ShareExtension"],"infoPlist":"ios/ShareInfo.plist"}]},
    "idl":"pam-native.idl.json","modules":[{"name":"community.echo","class":"community.example.EchoModule","iosClass":"CommunityExample.EchoModule"}],
    "views":[{"name":"community.badge","class":"community.example.BadgeFactory","iosClass":"CommunityExample.BadgeFactory"}]}');
$loaded = Project::load($root);
$assert(count($loaded->plugins) === 1 && $loaded->plugins[0]->package === 'community/example', 'plugin discovered');
$assert($loaded->plugins[0]->idlDigest === hash_file('sha256', $package . '/pam-native.idl.json'), 'IDL digest');
$doctor = $quiet(static fn () => Inspect::pluginDoctor($root));
$assert(str_contains($doctor, 'every plugin is pinned by name and exact version'), 'lock certified');
$write($root . '/composer.lock', '{"packages":[{"name":"community/example","version":"1.2.4"}]}');
$doctor = $quiet(static fn () => Inspect::pluginDoctor($root));
$assert(str_contains($doctor, 'community/example installed 1.2.3 but lock pins 1.2.4'), 'lock mismatch');
$findings = Audit::findings($loaded);
$has = static fn (string $rule, string $resource, int $severity): bool => array_filter($findings, static fn (array $finding): bool => $finding['rule'] === $rule
    && $finding['resource'] === $resource && $finding['severityCode'] === $severity) !== [];
$assert($has('android.sensitive-permission', 'community/example:android.permission.CAMERA', Audit::HIGH), 'plugin permission audited');
$assert($has('ios.protected-resource', 'community/example:NSFaceIDUsageDescription', Audit::HIGH), 'plugin usage description audited');
$assert($has('ios.application-entitlements', 'community/example', Audit::HIGH), 'plugin entitlements audited');
$write($root . '/pam-native.json', '{"version":1,"applicationId":"app.pam.plugins","name":"Plugins","entry":"index.php","android":{"minSdk":26,"targetSdk":36},"ios":{"minimumVersion":"18.0"},"modules":[{"name":"community.echo","class":"app.pam.plugins.EchoModule"}],"views":[]}');
$assert(str_contains((string) $fails(static fn () => Project::load($root)), 'duplicate native module name'), 'duplicate plugin binding');
$write($root . '/vendor/composer/installed.json', '{"packages":[{"name":"community/example","version":"1.2.3","install-path":"../community/example","extra":{"pam-native":{"plugin":"../../outside.json"}}}]}');
$assert(str_contains((string) $fails(static fn () => Project::load($root)), 'unsafe project-relative path'), 'descriptor traversal');
$remove($root);

// plugin_capabilities_are_bounded_and_independent, share config resolution.
$sharePlugin = static function (string $capabilities, string $share, string $config) use ($project, $write): string {
    $root = $project('share', '{"version":1,"applicationId":"app.pam.share","name":"Share","entry":"index.php","plugins":' . $config . '}');
    $write($root . '/vendor/composer/installed.json', '{"packages":[{"name":"vendor/share","version":"1.0.0","install-path":"../vendor/share","extra":{"pam-native":{"plugin":"plugin.json"}}}]}');
    $write($root . '/vendor/vendor/share/plugin.json', '{"version":1,"protocol":1,"pamNative":{"minimum":"1.0.0","maximumExclusive":"9.0.0"},"capabilities":{"required":' . $capabilities . '}' . ($share === '' ? '' : ',"share":' . $share) . '}');

    return $root;
};
$capabilityError = static function (string $capabilities) use ($sharePlugin, $fails, $remove): ?string {
    $root = $sharePlugin($capabilities, '', '{}');
    $error = $fails(static fn () => Project::load($root));
    $remove($root);
    return $error;
};
$assert($capabilityError('["runtime.modules.v1","wire.binary.v1"]') === null, 'known capabilities');
$assert($capabilityError('["runtime.modules.v1","runtime.modules.v1"]') === 'plugin vendor/share has an invalid required capability list', 'repeated capability');
$assert($capabilityError('["pushinbr/pam-native-image"]') === 'plugin vendor/share has an invalid required capability', 'package names are not capabilities');
$shareTypes = static function (string $share, string $config) use ($sharePlugin, $remove): array|string {
    $root = $sharePlugin('[]', $share, $config);
    try {
        $loaded = Project::load($root);
        return $loaded->plugins[0]->shareTypes($loaded->manifest) ?? [];
    } catch (Failure $failure) {
        return $failure->getMessage();
    } finally {
        $remove($root);
    }
};
$assert($shareTypes('{"configKey":"shareExtension"}', '{}') === [['mime' => '*/*', 'multiple' => true]], 'share defaults');
$assert($shareTypes('{"configKey":"shareExtension"}', '{"shareExtension":{"accept":["text/plain","image/*","video/*"],"multiple":["image/*","video/*"]}}')
    === [['mime' => 'text/plain', 'multiple' => false], ['mime' => 'image/*', 'multiple' => true], ['mime' => 'video/*', 'multiple' => true]], 'share config overrides');
$assert($shareTypes('{"configKey":"shareExtension"}', '{"shareExtension":{"accept":["image/*"],"multiple":false}}') === [['mime' => 'image/*', 'multiple' => false]], 'single share');
$assert($shareTypes('{"configKey":"shareExtension"}', '{"shareExtension":{"multiple":false}}') === [['mime' => '*/*', 'multiple' => false]], 'only multiple');
foreach (['{"accept":[]}', '{"accept":["image"]}', '{"accept":["Image/*"]}', '{"accept":["image/*","image/*"]}', '{"accept":["image/*"],"multiple":["video/*"]}', '{"accept":["image/*"],"unknown":true}', '["image/*"]'] as $config) {
    $assert(is_string($shareTypes('{"configKey":"shareExtension"}', '{"shareExtension":' . $config . '}')), "invalid share config {$config}");
}
$assert($shareTypes('{"configKey":"shareExtension"}', '{"share":{"accept":["image/*"]}}') === 'pam-native.json plugins.share is not used by any installed plugin', 'unknown plugin config key');
$assert(is_string($shareTypes('{"configKey":"Share-Ext"}', '{}')), 'invalid config key');
$assert(Validate::configKey('shareExtension') && !Validate::configKey('Share') && !Validate::configKey('share-extension') && !Validate::configKey(''), 'config keys');
$assert(ValueDeserializer::deserialize(Schema::shareConfig(), $decode('{"multiple":["a/b"]}', Type::value())) === ['accept' => null, 'multiple' => ['a/b']], 'share config from a value');


// Android build helpers (stage 4.4).
$assert(AndroidBuild::humanBytes(0) === '0 B' && AndroidBuild::humanBytes(1023) === '1023 B' && AndroidBuild::humanBytes(1024) === '1.0 KiB'
    && AndroidBuild::humanBytes(1536) === '1.5 KiB' && AndroidBuild::humanBytes(5 * 1024 * 1024) === '5.0 MiB', 'human byte sizes');
$assert(AndroidBuild::transientRepositoryError('Received status code 429 from server: Too Many Requests')
    && AndroidBuild::transientRepositoryError('status code 502 from server') && AndroidBuild::transientRepositoryError('Read timed out')
    && !AndroidBuild::transientRepositoryError('status code 404 from server') && !AndroidBuild::transientRepositoryError('compilation failed'), 'transient repository errors');
$assert(AndroidBuild::transientInstallFailure("adb: failed\nBROKEN PIPE") && AndroidBuild::transientInstallFailure('InstallLocationUtils StorageManager.getVolumes() on a null object reference')
    && !AndroidBuild::transientInstallFailure('Failure [INSTALL_FAILED_UPDATE_INCOMPATIBLE]'), 'transient adb install failures');
$assert(AndroidBuild::transientLaunchFailure('Error type 3: Activity class {x} does not exist.') && AndroidBuild::transientLaunchFailure('Too early to start activity')
    && !AndroidBuild::transientLaunchFailure('Error: Activity not started, unknown error code -91'), 'transient activity launch failures');
$assert(AndroidBuild::bundlePath('src/Home.php') === 'src/Home.php' && AndroidBuild::bundlePath('a//b_c-1.txt') === 'a/b_c-1.txt', 'update bundle paths');
foreach (['src/with space.php', '../x.php', '/abs.php', '', './a.php', "caf\u{e9}.php"] as $unsafe) {
    try {
        AndroidBuild::bundlePath($unsafe);
        $assert(false, 'unsafe update bundle path ' . $unsafe);
    } catch (Failure) {
        $assert(true, 'unsafe update bundle path');
    }
}
$assert(AndroidBuild::asU64(1) === 1 && AndroidBuild::asU64(-1) === null && AndroidBuild::asU64(1.0) === null, 'Value::as_u64');

// safe-area-lint (crates/pam-native-cli/src/safe_area_lint.rs tests).
$options = SafeAreaLint::parse(['frame.bin', '--viewport', '412x915', '--insets', '0,32,0,48', '--explicit-only']);
$assert($options['frames'] === ['frame.bin'] && $options['width'] === 412.0 && $options['height'] === 915.0
    && $options['insets'] === [[0.0, 32.0, 0.0, 48.0]] && $options['explicit_only'] && !$options['json'] && $options['policy'] === 2, 'lint options');
$assert(SafeAreaLint::parse(['frame.bin'])['insets'] === [[0.0, 24.0, 0.0, 48.0], [0.0, 24.0, 0.0, 24.0]], 'default lint insets');
foreach ([[], ['--viewport', '412'], ['f', '--insets', '0,1,2'], ['f', '--insets', '0,x,1,2'], ['f', '--policy', 'modal'], ['f', '--nope']] as $arguments) {
    try {
        SafeAreaLint::parse($arguments);
        $assert(false, 'lint rejects ' . implode(' ', $arguments));
    } catch (Failure) {
        $assert(true, 'lint rejects');
    }
}
$assert(SafeAreaLint::parseF32(' 1') === null && SafeAreaLint::parseF32('.') === null && SafeAreaLint::parseF32('+.5') === 0.5
    && SafeAreaLint::parseF32('1e40') === INF && SafeAreaLint::parseF32('-Infinity') === -INF && is_nan((float) SafeAreaLint::parseF32('NaN'))
    && SafeAreaLint::parseF32('0.1') === Rust::toF32(0.1) && SafeAreaLint::parseF32('1.') === 1.0, 'Rust f32 parsing');
if (getenv('PAM_NATIVE_SKIP_LAYOUT') === false) {
    require_once __DIR__ . '/parity_cases.php';
    $scratch = sys_get_temp_dir() . '/pam-native-cli-unit-' . getmypid();
    mkdir($scratch, 0700, true);
    $cache = getenv('XDG_CACHE_HOME');
    putenv('XDG_CACHE_HOME=' . $scratch . '/cache');
    try {
        file_put_contents($scratch . '/frame.bin', parity_lint_test_frame());
        foreach ([[0.0, 24.0, 0.0, 48.0], [0.0, 24.0, 0.0, 24.0]] as $insets) {
            $lint = static fn (bool $explicit): array => SafeAreaLint::lint(
                \Pam\Native\Cli\Project\LayoutHelper::path(),
                [$scratch . '/frame.bin'],
                ['width' => 360.0, 'height' => 780.0, 'policy' => 2, 'explicit_only' => $explicit],
                $insets,
            );
            $explicit = $lint(true);
            $assert(count($explicit) === 1 && $explicit[0]['test_id'] === 'send' && $explicit[0]['edge'] === 3
                && abs($explicit[0]['intrusion'] - $insets[3]) < 0.01 && $explicit[0]['node_kind'] === 'Button', 'explicit-only reports the button behind the bar');
            $assert($lint(false) === [], 'the engine clears the button');
        }
    } finally {
        putenv($cache === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $cache);
        exec('rm -rf ' . escapeshellarg($scratch));
    }
}

// Stage 4.3: Android host, bundle, runtime install (ports of mobile.rs,
// bundle_paths.rs, appearance.rs and app_icon.rs tests).
{
    $template = (string) file_get_contents(dirname(__DIR__, 4) . '/android/app/src/main/AndroidManifest.xml');
    $scratch = $temporary('android43');
    try {
        // bundle_paths.rs: SDK host material never reaches the app bundle.
        foreach ([
            'vendor/pushinbr/pam-native/engine/src/engine.c',
            'vendor/pushinbr/pam-native/engine/CMakeLists.txt',
            'vendor/pushinbr/pam-native/packages/native/cli/Application.php',
            'vendor/pushinbr/pam-native/packages/native/cli/Support/Fs.php',
            'vendor/pushinbr/pam-native/cli/Project/Bundle.php',
            'vendor/pushinbr/pam-native/tests/cli/parity.php',
        ] as $path) {
            $assert(BundlePaths::isSdkHostMaterial($path), "{$path} is SDK host material");
        }
        foreach (['vendor/pushinbr/pam-native/packages/native/src/Engine/Layout.php', 'vendor/pushinbr/pam-native-lottie/engine/Lottie.php',
            'vendor/pushinbr/pam-native/src/App.php', 'vendor/pushinbr/pam-native/bin/pam-native', 'vendor/pushinbr/pam-native-lottie/cli/Command.php'] as $path) {
            $assert(!BundlePaths::isSdkHostMaterial($path), "{$path} stays in the bundle");
        }

        // android_bundle_ignores_hidden_paths_at_every_depth
        foreach (['.env', '.pam-native/android', 'vendor/package/.build/cache.php', 'vendor/package/resources/.generated/value.php',
            'node_modules/package/index.js', 'target/release/pam', 'vendor/package/android/build/intermediates/classes.jar',
            'vendor/package/examples/demo/vendor/autoload.php', 'tools/__pycache__/audit.cpython-313.pyc', 'tools/audit.pyc', 'tools/audit.pyo'] as $path) {
            $assert(Bundle::ignored($path), "{$path} is ignored");
        }
        foreach (['vendor/package/src/View.php', 'vendor/composer/autoload.php', 'resources/icons/pam-ui.svg'] as $path) {
            $assert(!Bundle::ignored($path), "{$path} is bundled");
        }

        // excludes_reference_directories_with_spaces_and_exact_files / rejects_escape_paths
        $rules = Bundle::parseExclusions("# references\nBASE LAYOUT/\nconfig/local.php\n");
        $matches = static fn (string $path): bool => array_filter($rules, static fn (string $rule): bool => Fs::startsWith($path, $rule)) !== [];
        $assert($matches('BASE LAYOUT/Fintech App/manifest.json') && $matches('config/local.php'), '.pamignore excludes directories and exact files');
        $assert(!$matches('config/local.php.bak') && !$matches('src/Welcome.pam'), '.pamignore matches whole components');
        foreach (['../secret', '/etc', '*', '!src', 'C:/files', './', 'foo/../bar'] as $input) {
            $assert($fails(static fn () => Bundle::parseExclusions($input)) !== null, ".pamignore rejects {$input}");
        }

        // android_bundle_pack_moves_php_code_into_one_indexed_asset
        $root = $scratch . '/assets/pam';
        foreach (['src/Screens', 'pam-prebuilt/components', 'assets'] as $directory) {
            mkdir($root . '/' . $directory, 0755, true);
        }
        file_put_contents($root . '/index.php', "<?php require 'src/App.php';");
        file_put_contents($root . '/src/Screens/Inbox.pam', '<template />');
        file_put_contents($root . '/pam-prebuilt/components/a.json', '{}');
        file_put_contents($root . '/assets/logo.svg', '<svg/>');
        file_put_contents($root . '/manifest.sha256', "abc\n");
        Bundle::writePack($root, $scratch . '/assets/' . Bundle::ANDROID_PACK);
        $pack = (string) file_get_contents($scratch . '/assets/' . Bundle::ANDROID_PACK);
        $length = unpack('V', substr($pack, 4, 4))[1];
        $lines = explode("\n", rtrim(substr($pack, 8, $length), "\n"));
        $shape = array_map(static function (string $line): string {
            $parts = explode(' ', $line, 4);
            return $parts[0] === 'c' ? 'c' : $parts[2] . ' ' . $parts[3];
        }, $lines);
        $assert(str_starts_with($pack, 'PNB1') && $shape === ['a assets/logo.svg', 'a manifest.sha256', 'c', 'p index.php', 'p pam-prebuilt/components/a.json', 'p src/Screens/Inbox.pam'], 'pack index lists assets, one chunk and packed files');
        $chunk = explode(' ', $lines[2]);
        $data = substr($pack, 8 + $length);
        $assert(strlen($data) === (int) $chunk[1] && gzinflate($data) === "<?php require 'src/App.php';{}<template />", 'pack chunk is raw deflate of the packed files');
        $assert(str_starts_with($lines[0], hash('sha256', '<svg/>') . ' 6 a assets/logo.svg'), 'pack index records hashes and sizes');
        $assert(is_file($root . '/assets/logo.svg') && is_file($root . '/manifest.sha256') && !file_exists($root . '/index.php')
            && !file_exists($root . '/src') && !file_exists($root . '/pam-prebuilt'), 'packed files leave the asset tree');

        // Manifest editors (tv markers, orientation, share targets, permissions).
        $manifest = $scratch . '/AndroidManifest.xml';
        file_put_contents($manifest, $template);
        $start = '            <!-- pam-native:tv-launcher:start -->';
        $end = '            <!-- pam-native:tv-launcher:end -->';
        $filter = "            <intent-filter>\n                <category android:name=\"android.intent.category.LEANBACK_LAUNCHER\" />\n            </intent-filter>\n";
        AndroidHost::replaceBetweenMarkers($manifest, $start, $end, $filter);
        AndroidHost::replaceBetweenMarkers($manifest, $start, $end, $filter);
        $assert(substr_count((string) file_get_contents($manifest), 'LEANBACK_LAUNCHER') === 1, 'tv launcher markers are idempotent');
        AndroidHost::replaceBetweenMarkers($manifest, $start, $end, '');
        $assert(file_get_contents($manifest) === $template, 'empty tv markers restore the template');

        $assert(AndroidHost::screenOrientation([]) === null && AndroidHost::screenOrientation(['portrait']) === 'portrait'
            && AndroidHost::screenOrientation(['portraitUpsideDown', 'portrait']) === 'sensorPortrait'
            && AndroidHost::screenOrientation(['landscapeRight']) === 'landscape' && AndroidHost::screenOrientation(['landscapeLeft']) === 'reverseLandscape'
            && AndroidHost::screenOrientation(['landscapeLeft', 'landscapeRight']) === 'sensorLandscape'
            && AndroidHost::screenOrientation(['portrait', 'landscapeLeft']) === null, 'iOS orientations map to Android screen orientations');
        AndroidHost::setScreenOrientation($manifest, 'portrait');
        AndroidHost::setScreenOrientation($manifest, 'sensorPortrait');
        $generated = (string) file_get_contents($manifest);
        $assert(substr_count($generated, 'android:screenOrientation=') === 1
            && substr_count($generated, 'android.hardware.screen.portrait" android:required="false"') === 1, 'orientation lock is idempotent');
        AndroidHost::setActivityAttribute($manifest, 'supportsPictureInPicture', 'true');
        $assert(str_contains((string) file_get_contents($manifest), "android:name=\".PamActivity\"\n            android:supportsPictureInPicture=\"true\"\n            android:screenOrientation=\"sensorPortrait\"\n"), 'PamActivity attributes go first');
        AndroidHost::setScreenOrientation($manifest, null);
        AndroidHost::setActivityAttribute($manifest, 'supportsPictureInPicture', null);
        $assert(file_get_contents($manifest) === $template, 'clearing attributes restores the template');

        $types = [['mime' => 'text/plain', 'multiple' => false], ['mime' => 'image/*', 'multiple' => true]];
        AndroidHost::addShareTargets($manifest, $types);
        AndroidHost::addShareTargets($manifest, $types);
        $generated = (string) file_get_contents($manifest);
        $assert(substr_count($generated, 'android.intent.action.SEND"') === 2 && substr_count($generated, 'SEND_MULTIPLE') === 1
            && strpos($generated, 'SEND_MULTIPLE') > strpos($generated, 'text/plain'), 'share targets render SEND_MULTIPLE only where allowed');

        file_put_contents($manifest, $template);
        AndroidHost::syncPermissions($manifest, ['android.permission.CAMERA', 'android.permission.POST_NOTIFICATIONS', 'android.permission.WRITE_EXTERNAL_STORAGE']);
        $generated = (string) file_get_contents($manifest);
        $assert(str_contains($generated, 'android.permission.INTERNET') && str_contains($generated, 'android.permission.CAMERA')
            && !str_contains($generated, 'android.permission.RECORD_AUDIO') && !str_contains($generated, 'android.permission.READ_CONTACTS'), 'only selected optional permissions remain');
        $assert(str_contains($generated, "android:name=\"android.permission.WRITE_EXTERNAL_STORAGE\"\n        android:maxSdkVersion=\"28\" />"), 'legacy storage permission is capped');

        // Runtime archives stay inside their install root.
        $assert(RuntimeInstall::safeRuntimePath('runtime/catalog.json') && RuntimeInstall::safeRuntimePath('runtime/android/8.5.12-r1/x86_64/lib/libphp.a')
            && RuntimeInstall::safeRuntimePath('native/target/x86_64-linux-android/release/libpam_native_engine.a'), 'runtime archive paths are accepted');
        $assert(!RuntimeInstall::safeRuntimePath('../runtime/android/libphp.a') && !RuntimeInstall::safeRuntimePath('/runtime/android/libphp.a')
            && !RuntimeInstall::safeRuntimePath('native/Cargo.toml'), 'runtime archive escapes are refused');

        // Plugin naming helpers.
        $assert(PluginPlans::swiftPackageIdentity('https://github.com/Owner/Some-Package.git') === 'some-package', 'swift package identity is the lowercased last URL component');
        $assert(PluginPlans::propertyValue("a\\b:c=d\n") === PluginPlans::propertyValue("a\\b:c=d\n") && !str_contains(PluginPlans::propertyValue("x\ny"), "\n"), 'property values stay on one line');
    } finally {
        $remove($scratch);
    }
}

// Stage 4.5: iOS/tvOS host generation (ports of mobile.rs, plugin_share.rs
// and app_icon.rs tests) and the macOS-only xcodebuild command lines.
foreach (['PAM Native', 'My App 2', "Buck's Shop!", 'a_b-c'] as $name) {
    $assert(AppleHost::productName($name, 'com.example.app') === $name, "ASCII product name {$name} is kept");
}
$assert(AppleHost::productName('Zé Chat', 'app.pam.zechat') === 'Ze Chat' && AppleHost::productName("Ze\u{301} Chat", 'app.pam.zechat') === 'Ze Chat', 'accented product names (NFC and NFD)');
$assert(AppleHost::productName('Ação Çedilha ãõ', 'com.example.app') === 'Acao Cedilha ao', 'Latin-1 transliteration');
$assert(AppleHost::productName('Straße Œuvre Łódź Ærø', 'com.example.app') === 'Strasse OEuvre Lodz AEro', 'two-letter spellings and Latin Extended-A');
$assert(AppleHost::productName('Café ☕ & Co', 'com.example.app') === 'Cafe Co', 'symbols are dropped');
$assert(AppleHost::productName('日本語', 'com.example.my-shop') === 'my-shop' && AppleHost::productName('☕', '☕') === 'PamNativeApp', 'product name fallbacks');
$scheme = AppleHost::diagnosticsScheme('app.pam.first');
$assert($scheme === AppleHost::diagnosticsScheme('app.pam.first') && $scheme !== AppleHost::diagnosticsScheme('app.pam.second')
    && strlen($scheme) === 23 && preg_match('/^pam-native-[0-9a-f]{12}$/', $scheme) === 1, 'iOS diagnostics schemes are stable and application scoped');
$assert(AppleHost::pbxId('extension:PamShare:target') === strtoupper(substr(hash('sha256', 'extension:PamShare:target'), 0, 24)) && strlen(AppleHost::pbxId('x')) === 24, 'pbx ids are derived from their labels');
$assert(AppleHost::splashScale('', 96) === 3 && AppleHost::splashScale(parity_unit_png(288), 96) === 3 && AppleHost::splashScale(parity_unit_png(150), 96) === 2
    && AppleHost::splashScale(parity_unit_png(10), 96) === 1 && AppleHost::splashScale(parity_unit_png(1000), 96) === 3 && AppleHost::splashScale(parity_unit_png(144), 96) === 2, 'launch logo scales');
$assert(str_contains(AppleHost::colorSet(0x123456, 0xABCDEF), "\"blue\" : \"0x56\",\n          \"green\" : \"0x34\",\n          \"red\" : \"0x12\"")
    && substr_count(AppleHost::colorSet(0, 0), '"luminosity"') === 1, 'colour sets have a dark variant');
$ios = ['development_region' => null, 'localizations' => []];
$template = "developmentRegion = en;\nknownRegions = (en, Base);\n";
$assert(AppleHost::applyProjectRegions($template, $ios) === $template, 'no regions keep the template');
$assert(AppleHost::applyProjectRegions($template, ['development_region' => null, 'localizations' => ['pt-BR', 'EN']]) === "developmentRegion = en;\nknownRegions = (\"en\", \"pt-BR\", \"Base\");\n", 'localizations join en');
$assert(AppleHost::applyProjectRegions($template, ['development_region' => 'pt-BR', 'localizations' => ['en', 'PT-br', 'es']]) === "developmentRegion = \"pt-BR\";\nknownRegions = (\"pt-BR\", \"en\", \"es\", \"Base\");\n", 'development region leads the known regions');
$assert(AppleHost::effectiveLocalizations(['development_region' => 'pt-BR', 'localizations' => ['PT-BR', 'en']]) === ['pt-BR', 'en'], 'localizations are deduplicated ignoring ASCII case');
$entitlements = new JsonObject();
$assert(!AppleHost::applyPushEntitlement($entitlements, false) && $entitlements->pairs === [], 'no push entitlement without Firebase');
$entitlements = JsonObject::sorted([['aps-environment', 'development']]);
$assert(AppleHost::applyPushEntitlement($entitlements, false) && $entitlements->get('aps-environment') === '$(PAM_APS_ENVIRONMENT)', 'a plugin aps-environment follows the build configuration');
// GoogleService-Info.plist turns on Firebase Messaging; `ios.firebaseMessaging:
// false` links only FirebaseCore and configures Firebase without the FCM token bridge.
$firebaseRoot = $temporary('ios-firebase');
$write($firebaseRoot . '/GoogleService-Info.plist', "<plist>firebase</plist>\n");
foreach ([true, false] as $messaging) {
    PluginPlans::writeIosPackageAt([], $firebaseRoot . '/package', '15.0', dirname(__DIR__, 4), $firebaseRoot . '/GoogleService-Info.plist', $messaging);
    $sources = $firebaseRoot . '/package/Sources/PamNativePlugins';
    $package = (string) file_get_contents($firebaseRoot . '/package/Package.swift');
    $registry = (string) file_get_contents($sources . '/PamNativePlugins.swift');
    $products = '.product(name: "FirebaseCore", package: "firebase-ios-sdk")' . ($messaging ? ', .product(name: "FirebaseMessaging", package: "firebase-ios-sdk")' : '');
    $bridge = $messaging ? 'PamFirebaseMessaging' : 'PamFirebaseCore';
    $other = $messaging ? 'PamFirebaseCore' : 'PamFirebaseMessaging';
    $assert(str_contains($package, 'dependencies: [.product(name: "PamNative", package: "ios"), ' . $products . '],')
        && str_contains($package, 'resources: [.copy("GoogleService-Info.plist")],')
        && str_contains($package, '.package(url: "https://github.com/firebase/firebase-ios-sdk.git", exact: "12.17.0"),')
        && is_file($sources . '/GoogleService-Info.plist') && is_file($sources . '/' . $bridge . '.swift') && !file_exists($sources . '/' . $other . '.swift')
        && str_contains($registry, $bridge . ".install()\n        return ") && !str_contains($registry, $other . '.install()'),
        $messaging ? 'GoogleService-Info.plist compiles the FCM token bridge' : 'firebaseMessaging false only configures Firebase');
}
$coreBridge = (string) file_get_contents(dirname(__DIR__, 4) . '/ios/Firebase/PamFirebaseCore.swift');
$assert(str_contains($coreBridge, 'FirebaseApp.configure(options: options)') && !str_contains($coreBridge, 'import FirebaseMessaging')
    && !str_contains($coreBridge, 'PamPushNotifications.tokenProvider'), 'the core bridge leaves push on APNs');
$remove($firebaseRoot);
// merge_ios_app_metadata: iOS refuses APNs registration without `aps-environment`.
// A plugin that declares it gives it to an app without GoogleService-Info.plist
// (pam-native-notifications 0.2.0+), and the plist keeps it with or without
// Firebase Messaging. Linux has no plutil: the parity harness stand-in replaces it.
$pushRoot = $temporary('ios-push');
$write($pushRoot . '/bin/plutil', "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/parity_plutil.php') . " \"\$@\"\n");
chmod($pushRoot . '/bin/plutil', 0755);
$pushPath = (string) getenv('PATH');
putenv('PATH=' . $pushRoot . '/bin:' . $pushPath);
$plistXml = static fn (string $key, string $value): string => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<plist version=\"1.0\">\n<dict>\n\t<key>{$key}</key>\n\t<string>{$value}</string>\n</dict>\n</plist>\n";
$pushEntitlements = static function (bool $plugin, bool $plist, ?bool $messaging) use ($pushRoot, $project, $write, $remove, $plistXml): ?array {
    $manifest = ['version' => 1, 'applicationId' => 'app.pam.push', 'name' => 'Push', 'entry' => 'index.php'] + ($messaging === null ? [] : ['ios' => ['firebaseMessaging' => $messaging]]);
    $root = $project('ios-push-app', (string) json_encode($manifest));
    $packages = [['name' => 'pushinbr/pam-native', 'version' => 'v' . Protocol::SDK_VERSION]];
    if ($plugin) {
        $packages[] = ['name' => 'acme/push', 'version' => '1.0.0', 'install-path' => '../acme/push', 'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']]];
        $write($root . '/vendor/acme/push/pam-native.plugin.json', '{"version":1,"protocol":1,"pamNative":{"minimum":"1.0.0","maximumExclusive":"9.0.0"},"ios":{"entitlements":"ios/Push.entitlements"}}');
        $write($root . '/vendor/acme/push/ios/Push.entitlements', $plistXml('aps-environment', 'development'));
    }
    $write($root . '/vendor/composer/installed.json', (string) json_encode(['packages' => $packages], JSON_UNESCAPED_SLASHES));
    if ($plist) {
        $write($root . '/.pam/GoogleService-Info.plist', $plistXml('BUNDLE_ID', 'app.pam.push'));
    }
    $workspace = $pushRoot . '/workspace';
    $remove($workspace);
    $write($workspace . '/App/Info.plist', (string) file_get_contents(dirname(__DIR__, 4) . '/ios-host/App/Info.plist'));
    try {
        $merge = new ReflectionMethod(AppleHost::class, 'mergeAppMetadata');
        $has = $merge->invoke(null, Project::load($root), $workspace);
        $path = $workspace . '/App/PamNativeApp.entitlements';

        if (!$has || !is_file($path)) {
            return $has || is_file($path) ? ['inconsistent' => true] : null;
        }
        $value = ApplePlist::read($path);

        return $value instanceof JsonObject ? array_column($value->pairs, 1, 0) : ['not a dictionary' => true];
    } finally {
        $remove($root);
    }
};
$aps = ['aps-environment' => '$(PAM_APS_ENVIRONMENT)'];
$assert($pushEntitlements(true, false, null) === $aps, 'a plugin aps-environment reaches an app without GoogleService-Info.plist');
$assert($pushEntitlements(false, false, null) === null, 'no plist and no plugin: no entitlements file');
$assert($pushEntitlements(false, true, null) === $aps, 'GoogleService-Info.plist adds aps-environment');
$assert($pushEntitlements(false, true, false) === $aps, 'firebaseMessaging false keeps aps-environment for raw APNs tokens');
putenv('PATH=' . $pushPath);
$remove($pushRoot);
$rule = AppleHost::activationRule([['mime' => 'text/plain', 'multiple' => false], ['mime' => 'image/*', 'multiple' => true]]);
$assert($rule instanceof JsonObject && $rule->keys() === ['NSExtensionActivationSupportsImageWithMaxCount', 'NSExtensionActivationSupportsText', 'NSExtensionActivationSupportsWebURLWithMaxCount']
    && $rule->get('NSExtensionActivationSupportsImageWithMaxCount') === 32 && $rule->get('NSExtensionActivationSupportsWebURLWithMaxCount') === 1, 'share activation dictionary');
$predicate = AppleHost::activationRule([['mime' => 'application/pdf', 'multiple' => true], ['mime' => 'text/*', 'multiple' => false]]);
$assert(is_string($predicate) && str_contains($predicate, '@count <= 32 AND') && str_contains($predicate, 'UTI-CONFORMS-TO "com.adobe.pdf" OR ANY $attachment.registeredTypeIdentifiers UTI-CONFORMS-TO "public.text"'), 'specific share types use a SUBQUERY predicate');
$assert(AppleHost::activationRule([['mime' => '*/*', 'multiple' => false], ['mime' => 'application/x-unknown', 'multiple' => true]]) instanceof JsonObject, '*/* accepts types iOS cannot name');
try {
    AppleHost::activationRule([['mime' => 'application/x-unknown', 'multiple' => true]]);
    $assert(false, 'unknown share types are refused');
} catch (Failure $error) {
    $assert(str_contains($error->getMessage(), 'has no known iOS type identifier'), 'unknown share types are refused');
}
$info = JsonObject::sorted([['UIBackgroundModes', ['audio']], ['Nested', JsonObject::sorted([['Value', 1]])]]);
ApplePlist::merge($info, JsonObject::sorted([['UIBackgroundModes', ['audio', 'fetch']], ['Extra', true]]), 'plugin');
$assert($info->keys() === ['Extra', 'Nested', 'UIBackgroundModes'] && $info->get('UIBackgroundModes') === ['audio', 'fetch'], 'property lists merge without losing values');
try {
    ApplePlist::merge($info, JsonObject::sorted([['Nested', JsonObject::sorted([['Value', 1.0]])]]), 'plugin x');
    $assert(false, 'integer and real values conflict');
} catch (Failure $error) {
    $assert($error->getMessage() === 'conflicting Apple property-list values from plugin x at Value at Nested', 'conflicts name their key path');
}
$assert(ApplePlist::replaceApplicationId(['group.$(PAM_NATIVE_APPLICATION_ID)', JsonObject::sorted([['k', '$(PAM_NATIVE_APPLICATION_ID).x']])], 'dev.pam')[1]->get('k') === 'dev.pam.x', 'application ids are substituted everywhere');
$assert(Apple::xcodebuildArguments('ios', 'Debug', '/w/DerivedData', 'ARCHS=arm64 x86_64') === ['-project', 'PamNativeApp.xcodeproj', '-scheme', 'PamNativeApp', '-configuration', 'Debug',
    '-destination', 'generic/platform=iOS Simulator', '-derivedDataPath', '/w/DerivedData', 'ARCHS=arm64 x86_64', 'CODE_SIGNING_ALLOWED=NO', 'build'], 'iOS simulator build command line');
$assert(Apple::xcodebuildArguments('tvos', 'Release', '/w/DerivedData', null) === ['-project', 'PamNativeApp.xcodeproj', '-scheme', 'PamNativeApp', '-configuration', 'Release',
    '-destination', 'generic/platform=tvOS Simulator', '-derivedDataPath', '/w/DerivedData', 'CODE_SIGNING_ALLOWED=NO', 'build'], 'tvOS simulator build command line');
$assert(Apple::packageArguments('/w/build/PamNativeApp.xcarchive', '/w/build/export', 'ABCDE12345', '/s/ExportOptions.plist') === [
    ['-project', 'PamNativeApp.xcodeproj', '-scheme', 'PamNativeApp', '-configuration', 'Release', '-destination', 'generic/platform=iOS', '-archivePath', '/w/build/PamNativeApp.xcarchive',
        'DEVELOPMENT_TEAM=ABCDE12345', '-allowProvisioningUpdates', 'archive'],
    ['-exportArchive', '-archivePath', '/w/build/PamNativeApp.xcarchive', '-exportPath', '/w/build/export', '-exportOptionsPlist', '/s/ExportOptions.plist', '-allowProvisioningUpdates'],
], 'iOS archive and export command lines');

// dev_event.rs, dev_sync.rs, android_dev_port.rs and android_dev_adb.rs.
$envelope = DevEvent::envelope(DevEvent::RELOAD_SUCCEEDED, DevEvent::SURFACE_DESKTOP, '/tmp/app', [['reloadCode', 2]], 7);
$assert($envelope->get('schemaVersion') === 1 && $envelope->get('eventCode') === 5 && $envelope->get('surfaceCode') === 4
    && $envelope->get('sequence') === 7 && $envelope->get('data')->get('reloadCode') === 2, 'event envelopes use versioned integer codes');
$assert($envelope->keys() === ['data', 'eventCode', 'occurredAtUnixMs', 'projectRoot', 'schemaVersion', 'sequence', 'sessionId', 'surfaceCode'], 'event keys are sorted like serde_json maps');
$assert(DevEvent::SESSION_STARTING === 1 && DevEvent::SESSION_STOPPED === 8 && DevEvent::SURFACE_SERVER === 1 && DevEvent::SURFACE_DESKTOP === 4, 'public event codes are sequential');
$devEntry = static fn (string $path, string $contents): array => Manifest::memoryEntry($path, $contents);
$devManifest = static fn (array $files): Manifest => Manifest::create(array_map($devEntry, array_keys($files), array_values($files)));
$first = $devManifest(['src/B.php' => 'b', 'index.php' => '<?php']);
$second = $devManifest(['index.php' => '<?php', 'src/B.php' => 'b']);
$assert($first->version === $second->version && $first->version === hash('sha256', $first->text), 'the manifest version is the digest of its sorted text');
$assert(str_starts_with($first->text, Manifest::MANIFEST_MAGIC) && str_ends_with($first->text, " 1 src/B.php\n") && str_contains($first->text, " 5 index.php\n"), 'manifest lines are sorted by path');
$assert($fails(static fn () => Manifest::create([$devEntry('src/A.php', 'a')])) === 'hot reload bundle must contain index.php', 'a manifest needs index.php');
$assert($fails(static fn () => Manifest::create([$devEntry('index.php', 'a'), $devEntry('index.php', 'b')])) === 'duplicate hot reload path index.php', 'paths are unique');
$base = $devManifest(['index.php' => '<?php', 'src/A.php' => 'a', 'src/Old.php' => 'o']);
$next = $devManifest(['index.php' => '<?php', 'src/A.php' => 'a2', 'src/New.php' => 'n']);
$changes = $next->changesFrom($base);
$assert($changes === ['changed' => ['src/A.php', 'src/New.php'], 'removed' => ['src/Old.php'], 'bytes' => 3], 'changes name edited, added and removed files');
$assert(Manifest::summary($changes) === '3 files changed (src/A.php, src/New.php, src/Old.php)', 'change summaries name the first paths');
$assert(Manifest::summary(['changed' => ['a', 'b', 'c', 'd'], 'removed' => ['e'], 'bytes' => 0]) === '5 files changed (a, b, c and 2 more)'
    && Manifest::summary(['changed' => ['a'], 'removed' => [], 'bytes' => 0]) === '1 file changed (a)', 'long summaries are shortened');
$delta = explode("\n", rtrim($next->deltaFrom($base), "\n"));
$assert(count($delta) === 4 && $delta[0] === 'PNMD1 ' . $base->version && str_starts_with($delta[1], '+ ') && str_ends_with($delta[1], ' 2 src/A.php')
    && str_ends_with($delta[2], ' 1 src/New.php') && $delta[3] === '- src/Old.php', 'deltas list added, edited and removed files');
$assert($next->changesFrom($next)['changed'] === [] && count($next->changesFrom(null)['changed']) === 3, 'no changes against itself, all against nothing');
$assert(count($devManifest(['index.php' => 'x', 'a' => 'same', 'b' => 'same'])->addedFrom($devManifest(['index.php' => 'x']))) === 1, 'identical contents are sent once');
$assert(Manifest::formatBytes(1023) === '1023 B' && Manifest::formatBytes(1536) === '1.5 KiB' && Manifest::formatBytes(5 * 1024 * 1024) === '5.0 MiB'
    && Manifest::formatBytes('18446744073709551615') === '17592186044416.0 MiB', 'byte counts are formatted like Rust');
$request = DevServer::parseRequest("POST /objects?version=ab&wait=1 HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n\r\nhello", false);
$assert(is_array($request) && $request['method'] === 'POST' && $request['path'] === '/objects' && DevServer::parameter($request, 'version') === 'ab' && $request['body'] === 'hello', 'requests parse bodies');
$assert(DevServer::parameter(DevServer::parseRequest("GET /status?version=a&version=b HTTP/1.1\r\n\r\n", false), 'version') === null, 'repeated parameters are refused');
$assert(DevServer::parseRequest("GET /status HTTP/2\r\n\r\n", false) === 'malformed request line', 'only HTTP/1.x is served');
$assert(DevServer::parseRequest("POST /objects HTTP/1.1\r\nContent-Length: " . (DevServer::MAX_REQUEST_BODY_BYTES + 1) . "\r\n\r\n", false) === 'request body is too large', 'bodies are bounded');
$assert(DevServer::parseRequest("GET /status HTTP/1.1\r\n", false) === null && DevServer::parseRequest("GET /status HTTP/1.1\r\n", true) === 'connection closed before the request head'
    && DevServer::parseRequest(str_repeat('x', DevServer::MAX_REQUEST_HEAD_BYTES + 1), false) === 'request head is too large', 'incomplete heads wait, closed or huge ones fail');
$assert(DevServer::parseRequest("POST / HTTP/1.1\r\nContent-Length: 4\r\n\r\nab", false) === null && DevServer::parseRequest("POST / HTTP/1.1\r\nContent-Length: 4\r\n\r\nab", true) === 'connection closed before the request body', 'bodies are read to their length');
$assert(DevServer::parseUnsigned('+007') === '7' && DevServer::parseUnsigned('18446744073709551616') === null && DevServer::parseUnsigned('-1') === null && DevServer::parseUnsigned('') === null, 'u64 parameters parse like Rust');
$assert(AndroidDevAdb::devicePort('dev.pam.biotest.debug') === AndroidDevAdb::devicePort('dev.pam.biotest.debug')
    && AndroidDevAdb::devicePort('dev.pam.biotest.debug') !== AndroidDevAdb::devicePort('com.pushin.pushinpay.pam.debug'), 'device ports are stable per package and differ between apps');
foreach (['a', 'dev.pam.nativeapp', 'com.example.app.debug'] as $package) {
    $devicePort = AndroidDevAdb::devicePort($package);
    $assert($devicePort >= 39_100 && $devicePort < 39_900, 'device ports stay in 39100-39899');
}
$fnv = array_reduce(str_split('dev.pam.nativeapp'), static fn (int $hash, string $byte): int => (($hash ^ ord($byte)) * 0x01000193) & 0xffffffff, 0x811c9dc5);
$assert(AndroidDevAdb::devicePort('dev.pam.nativeapp') === 39_100 + $fnv % 800, 'device ports are an FNV-1a hash of the package');
$assert(AndroidDevAdb::parsePort('39102') === 39102 && AndroidDevAdb::parsePort('1024') === 1024 && AndroidDevAdb::parsePort('65535') === 65535 && AndroidDevAdb::parsePort('+2000') === 2000, 'alternate host ports are accepted');
foreach (['', '0', '1023', '65536', '-1', '39102.5', 'abc'] as $value) {
    $assert(AndroidDevAdb::parsePort($value) === null, "host port {$value} is rejected");
}
$assert(AndroidDevAdb::parseDevices("List of devices attached\nemulator-5554\tdevice\nadb-RQ8N-x._adb-tls-connect._tcp\tdevice\nZY22\tunauthorized\nZY23\toffline\n\n")
    === ['emulator-5554', 'adb-RQ8N-x._adb-tls-connect._tcp'] && AndroidDevAdb::parseDevices("List of devices attached\n\n") === [], 'only devices in the device state are candidates');
$listing = "UsbFfs tcp:39100 tcp:39102\nhost-19 tcp:8081 tcp:8081\n";
$assert(AndroidDevAdb::reverseState($listing, 39_100, 39_102) === AndroidDevAdb::OURS && AndroidDevAdb::reverseState($listing, 39_100, 39_100) === 'tcp:39102'
    && AndroidDevAdb::reverseState($listing, 39_573, 39_573) === AndroidDevAdb::ABSENT && AndroidDevAdb::reverseState('', 39_573, 39_573) === AndroidDevAdb::ABSENT
    && AndroidDevAdb::reverseState("x tcp:3957 tcp:3957\n", 39_573, 39_573) === AndroidDevAdb::ABSENT, 'a device port mapped elsewhere belongs to another session');
$assert(AndroidDevAdb::reverseAddArgs('emulator-5554', 39_573, 40_000) === ['-s', 'emulator-5554', 'reverse', '--no-rebind', 'tcp:39573', 'tcp:40000'], 'adding the mapping names the device and never rebinds');
foreach (['--remove-all', 'disconnect', 'reconnect', 'kill-server', 'start-server', 'tcpip', ' usb', 'reboot', ' root', 'settings', 'svc '] as $forbidden) {
    $assert(!str_contains(AndroidDevAdb::TEARDOWN_SCRIPT, $forbidden), "the teardown never runs {$forbidden}");
}
foreach (explode("\n", AndroidDevAdb::TEARDOWN_SCRIPT) as $line) {
    if (str_contains($line, 'adb ')) {
        $assert(str_contains($line, 'adb -s "$serial"'), 'every teardown adb call names the device');
    }
}
// The real watcher against a fake adb: nothing while pam dev runs, then
// force-stop, then the removal of this session's mapping only.
$teardownRoot = sys_get_temp_dir() . '/pam-dev-teardown-' . getmypid() . '-' . hrtime(true);
mkdir($teardownRoot);
foreach (['S tcp:39573 tcp:39573\nS tcp:39100 tcp:39100\n' => true, 'S tcp:39573 tcp:40001\n' => false] as $reverses => $removes) {
    @unlink($teardownRoot . '/adb.log');
    file_put_contents($teardownRoot . '/adb', "#!/bin/sh\necho \"\$*\" >> '{$teardownRoot}/adb.log'\ncase \"\$*\" in\n  *'reverse --list'*) printf '{$reverses}' ;;\nesac\n");
    chmod($teardownRoot . '/adb', 0755);
    $previousPath = (string) getenv('PATH');
    putenv('PATH=' . $teardownRoot . ':' . $previousPath);
    $transport = new AdbReverse('S', 'dev.pam.app.debug', 39573, 39573);
    $arm = new ReflectionMethod(AdbReverse::class, 'arm');
    $arm->invoke($transport, 'S');
    usleep(300_000);
    $assert(!is_file($teardownRoot . '/adb.log'), 'the watcher does not call adb while pam dev is running');
    $transport->finish();
    putenv('PATH=' . $previousPath);
    $calls = explode("\n", trim((string) @file_get_contents($teardownRoot . '/adb.log')));
    $assert($calls === ($removes
        ? ['-s S shell am force-stop dev.pam.app.debug', '-s S reverse --list', '-s S reverse --remove tcp:39573']
        : ['-s S shell am force-stop dev.pam.app.debug', '-s S reverse --list']), 'the watcher stops the app first and removes only its own mapping');
}
array_map('unlink', glob($teardownRoot . '/*') ?: []);
rmdir($teardownRoot);
// The server in a child PHP: long poll woken with a delta, manifests,
// objects, reports, method errors and a file edited after publication.
$serverRoot = sys_get_temp_dir() . '/pam-dev-sync-' . getmypid() . '-' . hrtime(true);
mkdir($serverRoot);
file_put_contents($serverRoot . '/A.php', 'one');
$serverScript = '<?php require ' . var_export(dirname(__DIR__, 2) . '/cli/bootstrap.php', true) . ';
use Pam\Native\Cli\Dev\DevServer; use Pam\Native\Cli\Dev\Manifest;
$root = $argv[1];
$listener = stream_socket_server("tcp://127.0.0.1:0");
$entry = ["path" => "src/A.php", "sha256" => hash("sha256", "one", true), "size" => 3, "file" => $root . "/A.php", "memory" => null];
$server = new DevServer($listener, Manifest::create([$entry, Manifest::memoryEntry("index.php", "<?php")]), "Test");
echo stream_socket_get_name($listener, false), "\n";
$server->run(static function (DevServer $server) use ($root): void {
    if (is_file($root . "/publish")) {
        unlink($root . "/publish");
        $server->publish(Manifest::create([Manifest::memoryEntry("index.php", "<?php"), Manifest::memoryEntry("src/A.php", "edited")]), microtime(true));
    }
    if (is_file($root . "/stop")) {
        throw new RuntimeException("stopped");
    }
});';
file_put_contents($serverRoot . '/server.php', $serverScript);
$serverPipes = [];
$serverProcess = proc_open([PHP_BINARY, '-n', $serverRoot . '/server.php', $serverRoot], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $serverRoot . '/stderr', 'w']], $serverPipes);
$address = trim((string) fgets($serverPipes[1]));
$call = static function (string $request) use ($address): array {
    $socket = stream_socket_client('tcp://' . $address, $errno, $error, 5);
    fwrite($socket, $request);
    $response = (string) stream_get_contents($socket);
    fclose($socket);
    [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];

    return [strtok($head, "\r\n"), $body];
};
[$status, $firstVersion] = $call("GET /status HTTP/1.1\r\n\r\n");
$assert($status === 'HTTP/1.1 200 OK' && strlen($firstVersion) === 64, 'the server reports its version');
$waiting = stream_socket_client('tcp://' . $address, $errno, $error, 5);
fwrite($waiting, "GET /status?version={$firstVersion}&wait=1&delta=1 HTTP/1.1\r\n\r\n");
usleep(150_000);
touch($serverRoot . '/publish');
$sync = (string) stream_get_contents($waiting);
fclose($waiting);
$sync = explode("\r\n\r\n", $sync, 2)[1] ?? '';
$headerEnd = strpos($sync, "\n") + 1;
$fields = explode(' ', rtrim(substr($sync, 0, $headerEnd)));
$deltaText = substr($sync, $headerEnd, (int) ($fields[2] ?? 0));
$objects = substr($sync, $headerEnd + (int) ($fields[2] ?? 0));
$assert($fields[0] === 'PNS1' && str_starts_with($deltaText, 'PNMD1 ' . $firstVersion . "\n+ ") && substr($objects, 0, 4) === 'PNO1' && substr($objects, 44) === 'edited',
    'a parked long poll answers with the delta and the edited file in one round trip');
$secondVersion = $fields[1] ?? '';
[, $plain] = $call("GET /status?version=unknown&delta=1 HTTP/1.1\r\n\r\n");
$assert($plain === $secondVersion, 'unknown bases fall back to the plain version');
[, $deltaBody] = $call("GET /manifest?version={$secondVersion}&base={$firstVersion} HTTP/1.1\r\n\r\n");
[, $full] = $call("GET /manifest?version={$secondVersion}&base=unknown HTTP/1.1\r\n\r\n");
[$stale] = $call("GET /manifest?version=abc HTTP/1.1\r\n\r\n");
$assert(str_starts_with($deltaBody, 'PNMD1 ' . $firstVersion . "\n+ ") && hash('sha256', $full) === $secondVersion && $stale === 'HTTP/1.1 409 Conflict', 'manifests are served whole or as deltas');
$digest = hash('sha256', 'edited');
[$status, $objects] = $call("POST /objects HTTP/1.1\r\nContent-Length: 65\r\n\r\n{$digest}\n");
$assert($status === 'HTTP/1.1 200 OK' && substr($objects, 0, 4) === 'PNO1' && bin2hex(substr($objects, 4, 32)) === $digest
    && unpack('P', substr($objects, 36, 8))[1] === 6 && substr($objects, 44) === 'edited', 'objects stream with digest and size');
[$missing] = $call("POST /objects HTTP/1.1\r\nContent-Length: 65\r\n\r\n" . str_repeat('0', 64) . "\n");
[$reported] = $call("POST /reloaded?version={$secondVersion}&outcome=1&ms=120&bytes=6&files=1 HTTP/1.1\r\nContent-Length: 0\r\n\r\n");
[$method] = $call("POST /status HTTP/1.1\r\nContent-Length: 0\r\n\r\n");
$assert($missing === 'HTTP/1.1 409 Conflict' && $reported === 'HTTP/1.1 204 No Content' && $method === 'HTTP/1.1 405 Method Not Allowed', 'unknown objects, reports and wrong methods');
// A file edited after publication is not served under the old digest.
file_put_contents($serverRoot . '/A.php', 'two');
[$status, $objects] = $call("POST /objects HTTP/1.1\r\nContent-Length: 65\r\n\r\n" . hash('sha256', 'one') . "\n");
$assert($status === 'HTTP/1.1 200 OK' && !str_ends_with($objects, 'one'), 'served files are re-verified against the published digest');
touch($serverRoot . '/stop');
$log = (string) stream_get_contents($serverPipes[1]);
fclose($serverPipes[1]);
proc_close($serverProcess);
$assert(str_contains($log, 'Test sync: sent 1 file (6 B) in ') && str_contains($log, 'Test reload ' . substr($secondVersion, 0, 12) . ': screen updated in 120 ms, 1 file (6 B) applied; change to screen '), 'the server logs transfers and reloads');
array_map('unlink', glob($serverRoot . '/*') ?: []);
rmdir($serverRoot);
$scannerRoot = sys_get_temp_dir() . '/pam-dev-scan-' . getmypid() . '-' . hrtime(true);
mkdir($scannerRoot . '/src', 0755, true);
file_put_contents($scannerRoot . '/index.php', '<?php');
file_put_contents($scannerRoot . '/src/A.php', 'one');
$scanner = new DevScanner();
$before = $scanner->fingerprint($scannerRoot);
$firstScan = $scanner->manifestAt($scannerRoot, 'index.php');
file_put_contents($scannerRoot . '/src/A.php', 'two');
$assert($scanner->fingerprint($scannerRoot) !== $before, 'a same-size edit within the second changes the fingerprint');
$assert($scanner->manifestAt($scannerRoot, 'index.php')->version !== $firstScan->version, 'a same-size edit within the second is indexed again');
$shim = $scanner->manifestAt($scannerRoot, 'src/A.php');
$assert(str_contains($shim->text, ' ' . strlen("<?php\n\ndeclare(strict_types=1);\n\nrequire __DIR__.'/src/A.php';\n") . ' index.php') && count($shim->entries) === 2, 'another entry gets an index.php shim');
$assert($fails(static fn () => $scanner->manifestAt($scannerRoot, "it's.php")) === 'mobile entry cannot contain a single quote', 'entries with quotes are refused');
// Bundle::ignoredChild matches Bundle::ignored under every non-ignored parent.
$ignorePieces = ['vendor', 'pushinbr', 'pam-native', 'plugin', 'packages', 'native', 'cli', 'web', 'tests', 'engine', 'src', 'android', 'docs', 'node_modules', 'build', '.git', '__pycache__', 'a.pyc', 'LICENSE', 'x.md', 'Cargo.toml', 'A.php', "\xff"];
$ignoreMismatches = 0;
$ignoreWalk = static function (string $parent, array $parts, int $valid, int $depth) use (&$ignoreWalk, &$ignoreMismatches, $ignorePieces): void {
    foreach ($ignorePieces as $name) {
        $relative = $parent === '' ? $name : $parent . '/' . $name;
        $ignored = Bundle::ignored($relative);
        if (Bundle::ignoredChild($parts, $valid, $name) !== $ignored) {
            $ignoreMismatches++;
        }
        if (!$ignored && $depth < 4) {
            $utf8 = preg_match('//u', $name) === 1;
            $ignoreWalk($relative, [...$parts, $utf8 ? $name : ''], $valid + ($utf8 ? 1 : 0), $depth + 1);
        }
    }
};
$ignoreWalk('', [], 0, 0);
$assert($ignoreMismatches === 0, 'ignoredChild agrees with ignored for every child of a non-ignored directory');
// The dev index is kept between sessions in the user cache, and a file
// rewritten with its old size and mtime is still hashed again (ctime).
$cacheHome = sys_get_temp_dir() . '/pam-dev-cache-' . getmypid() . '-' . hrtime(true);
$previousCacheHome = getenv('XDG_CACHE_HOME');
putenv('XDG_CACHE_HOME=' . $cacheHome);
file_put_contents($scannerRoot . '/index.php', '<?php');
file_put_contents($scannerRoot . '/src/A.php', 'one');
sleep(1);
$cachedScanner = new DevScanner();
$cachedFirst = $cachedScanner->manifestAt($scannerRoot, 'index.php');
$cachedScanner->persist();
$cacheFiles = glob($cacheHome . '/pam-native/dev-index/*.cache') ?: [];
$assert(count($cacheFiles) === 1, 'the dev index is saved in the user cache');
$assert((new DevScanner())->manifestAt($scannerRoot, 'index.php')->version === $cachedFirst->version, 'a new session indexes the same manifest from the saved index');
$mtime = (int) filemtime($scannerRoot . '/src/A.php');
file_put_contents($scannerRoot . '/src/A.php', 'two');
touch($scannerRoot . '/src/A.php', $mtime);
clearstatcache();
$assert((new DevScanner())->manifestAt($scannerRoot, 'index.php')->version !== $cachedFirst->version, 'a rewrite that restores size and mtime is hashed again');
file_put_contents($cacheFiles[0], 'not a cache');
$assert((new DevScanner())->manifestAt($scannerRoot, 'index.php')->entries !== [], 'a damaged saved index is ignored');
// Digests seeded by a build's bundle staging are trusted under the same
// rule (a marker digest shows which one the scan used).
$seedFile = $scannerRoot . '/src/A.php';
clearstatcache();
$seedStat = [(int) filesize($seedFile), (int) filemtime($seedFile), (int) filectime($seedFile)];
$seedMarker = str_repeat("\x01", 32);
DevScanner::seed($scannerRoot, ['src/A.php' => [$seedStat[0], $seedStat[1], $seedMarker, max($seedStat[1], $seedStat[2]) + 1, $seedStat[2]]]);
$seeded = (new DevScanner())->manifestAt($scannerRoot, 'index.php');
$assert(in_array($seedMarker, array_column($seeded->entries, 'sha256'), true), 'a digest seeded by a build is reused by the next session');
DevScanner::seed($scannerRoot, ['src/A.php' => [$seedStat[0], $seedStat[1], $seedMarker, max($seedStat[1], $seedStat[2]), $seedStat[2]]]);
$assert(!in_array($seedMarker, array_column((new DevScanner())->manifestAt($scannerRoot, 'index.php')->entries, 'sha256'), true), 'a seeded digest from the second the file changed is hashed again');
putenv('PAM_NATIVE_DEV_INDEX_CACHE=0');
$disabled = new DevScanner();
$disabled->manifestAt($scannerRoot, 'index.php');
unlink($cacheFiles[0]);
$disabled->persist();
$assert((glob($cacheHome . '/pam-native/dev-index/*.cache') ?: []) === [], 'PAM_NATIVE_DEV_INDEX_CACHE=0 keeps no index');
putenv('PAM_NATIVE_DEV_INDEX_CACHE');
putenv($previousCacheHome === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $previousCacheHome);
array_map('unlink', glob($cacheHome . '/pam-native/dev-index/*') ?: []);
rmdir($cacheHome . '/pam-native/dev-index');
rmdir($cacheHome . '/pam-native');
rmdir($cacheHome);
unlink($scannerRoot . '/src/A.php');
unlink($scannerRoot . '/index.php');
rmdir($scannerRoot . '/src');
rmdir($scannerRoot);
$assert(Release::parse([]) === ['project' => '.', 'platform' => PHP_OS_FAMILY === 'Darwin' ? 'all' : 'android'] && Release::parse(['app', '--platform', 'ios'])['platform'] === 'ios', 'release options');
$assert($fails(static fn () => Release::parse(['--platform'])) === '--platform requires android, ios, or all' && $fails(static fn () => Release::parse(['-x'])) === 'unknown release option -x'
    && $fails(static fn () => Release::parse(['a', 'b'])) === 'release accepts at most one project directory', 'release option errors');

// ios_host_bundles_a_privacy_manifest_for_the_runtime_apis: App Store Connect
// rejects binaries that call required-reason APIs without a privacy manifest
// (UserDefaults, file timestamps, elapsed time, free disk space).
$iosHost = dirname(__DIR__, 4) . '/ios-host';
$privacy = (string) file_get_contents($iosHost . '/App/PrivacyInfo.xcprivacy');
foreach (["<key>NSPrivacyTracking</key>\n    <false/>", "<key>NSPrivacyTrackingDomains</key>\n    <array/>", "<key>NSPrivacyCollectedDataTypes</key>\n    <array/>"] as $expected) {
    $assert(str_contains($privacy, $expected), "privacy manifest: {$expected}");
}
foreach (['UserDefaults' => 'CA92.1', 'FileTimestamp' => 'C617.1', 'SystemBootTime' => '35F9.1', 'DiskSpace' => 'E174.1'] as $category => $reason) {
    $assert(str_contains($privacy, "<string>NSPrivacyAccessedAPICategory{$category}</string>\n            <key>NSPrivacyAccessedAPITypeReasons</key>\n            <array>\n                <string>{$reason}</string>"), "privacy manifest: {$category} {$reason}");
}
$pbx = (string) file_get_contents($iosHost . '/PamNativeApp.xcodeproj/project.pbxproj');
foreach ([
    '200000000000000000000008 /* PrivacyInfo.xcprivacy */ = {isa = PBXFileReference; lastKnownFileType = text.xml; path = PrivacyInfo.xcprivacy; sourceTree = "<group>"; };',
    '100000000000000000000009 /* PrivacyInfo.xcprivacy in Resources */ = {isa = PBXBuildFile; fileRef = 200000000000000000000008 /* PrivacyInfo.xcprivacy */; };',
    'children = (200000000000000000000001, 200000000000000000000007, 200000000000000000000008); path = App;',
    '300000000000000000000002 = {isa = PBXResourcesBuildPhase; buildActionMask = 2147483647; files = (100000000000000000000003, 100000000000000000000008, 100000000000000000000009);',
] as $expected) {
    $assert(str_contains($pbx, $expected), "privacy manifest in the Xcode project: {$expected}");
}

// plugin:harness builds a plugin with the module the app hosts generate, on
// the SDK at PAM_NATIVE_HOME, plus the plugin's JVM tests and app extensions.
$harnessRoot = $temporary('plugin-harness');
$harnessSdk = dirname(__DIR__, 4);
$harnessPlugin = $harnessRoot . '/plugin';
$harnessComposer = ['name' => 'pam-community/harness-plugin', 'type' => 'pam-native-plugin', 'require' => ['pushinbr/pam-native' => '^1.0'], 'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']]];
$harnessManifest = [
    'version' => 1,
    'protocol' => 1,
    'pamNative' => ['minimum' => '1.0.0', 'maximumExclusive' => '2.0.0'],
    'android' => ['namespace' => 'dev.pam.harness', 'minSdk' => 26, 'permissions' => ['android.permission.CAMERA'], 'sourceDirs' => ['android/src/main/kotlin'], 'repositories' => ['https://maven.example.test/releases'], 'dependencies' => ['androidx.core:core-ktx:1.17.0']],
    'ios' => [
        'minimumVersion' => '17.0',
        'sourceDirs' => ['ios/Sources'],
        'swiftPackages' => [['url' => 'https://github.com/example/Kit.git', 'requirement' => ['kind' => 1, 'value' => '1.2.3'], 'products' => ['Kit']]],
        'frameworks' => ['UIKit'],
        'extensions' => [['kind' => 2, 'name' => 'PamHarnessWidget', 'bundleSuffix' => 'widget', 'sourceDirs' => ['ios/WidgetExtension', 'ios/Shared'], 'infoPlist' => 'ios/WidgetExtension/Info.plist']],
    ],
    'modules' => [['name' => 'harness.echo', 'class' => 'dev.pam.harness.EchoModule', 'iosClass' => 'EchoModule']],
    'views' => [],
];
$write($harnessPlugin . '/composer.json', json_encode($harnessComposer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$write($harnessPlugin . '/pam-native.plugin.json', json_encode($harnessManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$write($harnessPlugin . '/android/src/main/kotlin/dev/pam/harness/EchoModule.kt', "package dev.pam.harness\n");
$write($harnessPlugin . '/android/src/test/kotlin/dev/pam/harness/EchoModuleTest.kt', "package dev.pam.harness\n");
$write($harnessPlugin . '/android/harness.gradle.kts', "android {\n    testOptions.unitTests.isReturnDefaultValues = true\n}\n\n");
$write($harnessPlugin . '/ios/Sources/EchoModule.swift', "public final class EchoModule {}\n");
$write($harnessPlugin . '/ios/WidgetExtension/Widget.swift', "struct HarnessWidget {}\n");
$write($harnessPlugin . '/ios/WidgetExtension/Info.plist', "<plist/>\n");
$write($harnessPlugin . '/ios/Shared/Shared.swift', "struct Shared {}\n");
try {
    $plugin = Plugin::fromPackage($harnessPlugin);
    $assert($plugin->package === 'pam-community/harness-plugin' && $plugin->root === realpath($harnessPlugin), 'a plugin package loads its own descriptor');
    $harness = $harnessPlugin . '/' . PluginHarness::DIRECTORY;
    $write($harness . '/android/stale.txt', "old\n");
    $assert(PluginHarness::write([$plugin], $plugin->root, '17.0', $harnessSdk, true) === [':pam-plugin-0'], 'the harness has one module per plugin with an Android payload');
    $assert(!file_exists($harness . '/android/stale.txt'), 'the harness is rewritten from scratch');
    $module = (string) file_get_contents($harness . '/android/pam-plugins/plugin-0/build.gradle.kts');
    $assert(file_get_contents($harness . '/android/pam-plugins/plugin-0/src/debug/AndroidManifest.xml') === "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n"
        . "<manifest xmlns:android=\"http://schemas.android.com/apk/res/android\">\n    <uses-permission android:name=\"android.permission.CAMERA\" />\n</manifest>\n", 'lint sees the plugin permissions in a debug manifest');
    PluginPlans::writeAndroidProjects([$plugin], $harness . '/android');
    $appModule = (string) file_get_contents($harness . '/android/pam-plugins/plugin-0/build.gradle.kts');
    $tests = substr($module, strlen($appModule));
    $assert(str_starts_with($module, $appModule) && str_contains($appModule, 'implementation("androidx.core:core-ktx:1.17.0")'), 'the module is the one app hosts generate');
    $assert(str_contains($tests, 'kotlin.directories.add("' . $plugin->root . '/android/src/test/kotlin")') && !str_contains($tests, 'src/test/java')
        && str_contains($tests, 'testImplementation("' . PluginHarness::JUNIT . '")')
        && str_ends_with($tests, "\n// android/harness.gradle.kts of pam-community/harness-plugin\nandroid {\n    testOptions.unitTests.isReturnDefaultValues = true\n}\n"), 'the module adds the plugin tests and its harness script');
    $debugManifest = realpath($harness) . '/android/pam-plugins/plugin-0/src/debug/AndroidManifest.xml';
    $assert(str_contains($tests, "getByName(\"debug\") {\n            manifest.srcFile(\"{$debugManifest}\")"), 'the debug variant declares the permissions the app gets');

    $settings = (string) file_get_contents($harness . '/android/settings.gradle.kts');
    $assert(str_contains($settings, 'project(":plugin-api").projectDir = file("' . $harnessSdk . '/android/plugin-api")')
        && str_contains($settings, 'url = uri("https://maven.example.test/releases")')
        && str_contains($settings, 'project(":pam-plugin-0").projectDir = file("' . realpath($harness) . '/android/pam-plugins/plugin-0")'), 'settings use the SDK plugin-api and the plugin repositories');
    $build = (string) file_get_contents($harness . '/android/build.gradle.kts');
    $assert(str_starts_with($build, rtrim((string) file_get_contents($harnessSdk . '/android/build.gradle.kts')))
        && str_contains($build, "tasks.register(\"harnessTest\") {\n    group = \"verification\"\n    description = \"Runs every plugin's JVM unit tests.\"\n    dependsOn(\":pam-plugin-0:testDebugUnitTest\")\n}")
        && str_contains($build, 'layout.buildDirectory.set(rootProject.layout.buildDirectory.dir("subprojects/$name"))'), 'the root build is the SDK one plus the harness tasks');
    $assert(file_get_contents($harness . '/android/gradle.properties') === file_get_contents($harnessSdk . '/android/gradle.properties'), 'the harness uses the SDK Gradle properties');
    $iosPlugins = (string) file_get_contents($harness . '/' . PluginHarness::IOS_DIRECTORY . '/PamNativePlugins/Package.swift');
    $assert(str_contains($iosPlugins, '.package(path: "' . $harnessSdk . '/ios"),') && str_contains($iosPlugins, '.package(url: "https://github.com/example/Kit.git", exact: "1.2.3"),')
        && str_contains($iosPlugins, 'platforms: [.iOS("17.0"), .tvOS("15.0")]') && is_file($harness . '/' . PluginHarness::IOS_DIRECTORY . '/PamNativePlugins/Sources/PamPlugin0PamCommunityHarnessPlugin/EchoModule.swift'), 'the iOS plugin package is the one app hosts generate');
    // Two plugins may declare public classes with the same name (camera and
    // media both ship a CameraViewFactory): the registry names each class
    // through its plugin target, or Swift rejects the ambiguous reference.
    $twin = $harnessRoot . '/twin';
    AndroidHost::copyTree($harnessPlugin, $twin, ['.pam-native']);
    $write($twin . '/composer.json', json_encode(['name' => 'pam-community/harness-twin'] + $harnessComposer));
    $twinManifest = $harnessManifest;
    $twinManifest['modules'] = [['name' => 'harness.twin', 'class' => 'dev.pam.harness.EchoModule', 'iosClass' => 'EchoModule']];
    $twinManifest['ios']['extensions'] = [];
    $write($twin . '/pam-native.plugin.json', json_encode($twinManifest));
    PluginPlans::writeIosPackageAt([$plugin, Plugin::fromPackage($twin)], $harnessRoot . '/registry', '17.0', $harnessSdk, null);
    $registry = (string) file_get_contents($harnessRoot . '/registry/Sources/PamNativePlugins/PamNativePlugins.swift');
    $assert(str_contains($registry, '"harness.echo": PamPlugin0PamCommunityHarnessPlugin.EchoModule(),')
        && str_contains($registry, '"harness.twin": PamPlugin1PamCommunityHarnessTwin.EchoModule(),'), 'the iOS registry names each class through its plugin target');
    $iosHarness = (string) file_get_contents($harness . '/' . PluginHarness::IOS_DIRECTORY . '/Package.swift');
    $assert(str_contains($iosHarness, ".target(\n            name: \"PamHarnessWidget\",\n            path: \"Sources/PamHarnessWidget\"\n        ),")
        && str_contains($iosHarness, 'dependencies: [.product(name: "PamNativePlugins", package: "PamNativePlugins"), "PamHarnessWidget"],')
        && str_contains($iosHarness, 'platforms: [.iOS("17.0")]'), 'the iOS harness compiles the app extensions beside the plugins');
    $assert(is_file($harness . '/' . PluginHarness::IOS_DIRECTORY . '/Sources/PamHarnessWidget/Widget.swift') && is_file($harness . '/' . PluginHarness::IOS_DIRECTORY . '/Sources/PamHarnessWidget/Shared.swift')
        && !file_exists($harness . '/' . PluginHarness::IOS_DIRECTORY . '/Sources/PamHarnessWidget/Info.plist'), 'extension targets get their sources without property lists');
    // SwiftPM names a local package after its directory: two local packages
    // with one name resolve to one, and a root in `harness/ios` turned the
    // plugins' dependency on the SDK's `ios` package into a cycle (#144).
    $iosRoot = (string) realpath($harness . '/' . PluginHarness::IOS_DIRECTORY);
    $swiftPackages = [strtolower(basename($iosRoot)) => $iosRoot];
    $distinctPackages = $iosRoot !== '';
    foreach ([$iosRoot => $iosHarness, $iosRoot . '/PamNativePlugins' => $iosPlugins] as $packageDirectory => $packageManifest) {
        preg_match_all('/\.package\(path: "([^"]+)"\)/', $packageManifest, $packagePaths);
        foreach ($packagePaths[1] as $packagePath) {
            $resolved = realpath(str_starts_with($packagePath, '/') ? $packagePath : $packageDirectory . '/' . $packagePath);
            $identity = strtolower(basename($packagePath));
            $distinctPackages = $distinctPackages && $resolved !== false && ($swiftPackages[$identity] ?? $resolved) === $resolved;
            $swiftPackages[$identity] = (string) $resolved;
        }
    }
    $assert($distinctPackages && count($swiftPackages) === 3, 'the iOS harness, its plugin package and the SDK package have distinct SwiftPM identities');
    $assert($fails(static fn () => PluginHarness::writeIos([$plugin, $plugin], $harnessRoot . '/twice', '17.0', $harnessSdk))
        === 'plugin pam-community/harness-plugin declares the iOS extension PamHarnessWidget, which another target already uses', 'two extensions cannot share a target');

    // An application's harness compiles what it installed, without the
    // packages' build scripts or tests.
    $harnessApp = $harnessRoot . '/app';
    $write($harnessApp . '/pam-native.json', json_encode(['version' => 1, 'applicationId' => 'dev.pam.harness', 'name' => 'Harness App', 'entry' => 'index.php', 'ios' => ['minimumVersion' => '18.0']]));
    $write($harnessApp . '/index.php', "<?php\n");
    $write($harnessApp . '/vendor/autoload.php', "<?php\n");
    $write($harnessApp . '/vendor/composer/installed.json', json_encode(['packages' => [
        ['name' => 'pushinbr/pam-native', 'version' => 'v' . Protocol::SDK_VERSION, 'install-path' => '../pushinbr/pam-native'],
        $harnessComposer + ['version' => 'v0.1.0', 'install-path' => '../pam-community/harness-plugin'],
    ]]));
    AndroidHost::copyTree($harnessPlugin, $harnessApp . '/vendor/pam-community/harness-plugin', ['.pam-native']);
    $previousNativeHome = getenv('PAM_NATIVE_HOME');
    putenv('PAM_NATIVE_HOME=' . $harnessSdk);
    try {
        $output = $quiet(static fn () => Inspect::pluginHarness($harnessPlugin));
        $appOutput = $quiet(static fn () => Inspect::pluginHarness($harnessApp));
    } finally {
        putenv($previousNativeHome === false ? 'PAM_NATIVE_HOME' : 'PAM_NATIVE_HOME=' . $previousNativeHome);
    }
    $assert(str_starts_with($output, "Pam Native plugin harness for pam-community/harness-plugin\n  SDK: " . $harnessSdk . " (pushinbr/pam-native not installed by Composer)\n  Android: :pam-plugin-0\n")
        && str_contains($output, ' -p ' . realpath($harness) . '/android harnessAssemble harnessTest harnessLint'), 'plugin:harness reports the SDK and the Gradle command');
    $installedModule = (string) file_get_contents($harnessApp . '/.pam-native/harness/android/pam-plugins/plugin-0/build.gradle.kts');
    $assert(str_starts_with($appOutput, "Pam Native plugin harness for Harness App\n  SDK: " . $harnessSdk . ' (pushinbr/pam-native v' . Protocol::SDK_VERSION . ")\n")
        && str_contains($installedModule, 'getByName("debug")') && !str_contains($installedModule, 'src/test') && !str_contains($installedModule, 'harness.gradle.kts')
        && !str_contains($installedModule, 'testImplementation'), 'an application harness runs no build script or test of its packages');

    $remove($harnessPlugin . '/android/src/test');
    $remove($harnessPlugin . '/android/harness.gradle.kts');
    $withoutPermissions = $harnessManifest;
    $withoutPermissions['android']['permissions'] = [];
    $write($harnessPlugin . '/pam-native.plugin.json', json_encode($withoutPermissions));
    PluginHarness::write([Plugin::fromPackage($harnessPlugin)], $plugin->root, '17.0', $harnessSdk, true);
    $assert(file_get_contents($harness . '/android/pam-plugins/plugin-0/build.gradle.kts') === $appModule
        && !file_exists($harness . '/android/pam-plugins/plugin-0/src/debug'), 'a plugin without permissions or JVM tests gets the app module unchanged');

    $failing = static function (array $composer, array $manifest) use ($harnessPlugin, $write, $fails): ?string {
        $write($harnessPlugin . '/composer.json', json_encode($composer));
        $write($harnessPlugin . '/pam-native.plugin.json', json_encode($manifest));

        return $fails(static fn () => Plugin::fromPackage($harnessPlugin));
    };
    $assert($failing(['name' => 'pam-community/harness-plugin'], $harnessManifest) === realpath($harnessPlugin) . '/composer.json declares no Pam Native plugin; set extra.pam-native.plugin to its descriptor', 'a package without a descriptor is not a plugin');
    $assert($failing(['require' => ['pushinbr/pam-native-other' => '^1.0']] + $harnessComposer, $harnessManifest) === 'plugin pam-community/harness-plugin depends on sibling PAM Native plugins: pushinbr/pam-native-other; depend only on pushinbr/pam-native and negotiate public capabilities instead', 'a plugin package is held to the sibling rule');
    $assert($failing($harnessComposer, ['pamNative' => ['minimum' => '9.0.0', 'maximumExclusive' => '10.0.0']] + $harnessManifest) === 'plugin pam-community/harness-plugin supports Pam Native 9.0.0 through 10.0.0, exclusive; installed SDK is ' . Protocol::SDK_VERSION, 'a plugin package is checked against the SDK');
} finally {
    $remove($harnessRoot);
}

/** A PNG signature and IHDR of the given width. */
function parity_unit_png(int $width): string
{
    return "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR" . pack('NN', $width, $width);
}

echo $failures === 0 ? "CLI unit tests passed ({$checks} checks)\n" : "CLI unit tests: {$failures} of {$checks} checks failed\n";
exit($failures === 0 ? 0 : 1);
