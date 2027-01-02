<?php

declare(strict_types=1);

/*
 * Unit tests of the PHP developer CLI (packages/native/cli), ported from the
 * Rust CLI's tests. Run: php tests/cli/unit.php
 */

use Pam\Native\Cli\Application;
use Pam\Native\Cli\Commands\Android;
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
use Pam\Native\Cli\Project\AndroidResources;
use Pam\Native\Cli\Project\AppleHost;
use Pam\Native\Cli\Project\ApplePlist;
use Pam\Native\Cli\Project\Bundle;
use Pam\Native\Cli\Project\BundlePaths;
use Pam\Native\Cli\Project\DevPackages;
use Pam\Native\Cli\Project\Engine;
use Pam\Native\Cli\Project\HostPhp;
use Pam\Native\Cli\Project\Notices;
use Pam\Native\Cli\Project\PageAlignment;
use Pam\Native\Cli\Project\Plugin;
use Pam\Native\Cli\Project\PluginHarness;
use Pam\Native\Cli\Project\PluginPlans;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Routes;
use Pam\Native\Cli\Project\Runtime;
use Pam\Native\Cli\Project\RuntimeInstall;
use Pam\Native\Cli\Project\Schema;
use Pam\Native\Cli\Project\Tools;
use Pam\Native\Cli\Project\Validate;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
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

// doctor_finds_java_like_gradle: JAVA_HOME first, then the PATH (push-in/pam-team#113)
$javaScratch = sys_get_temp_dir() . '/pam-native-java-' . getmypid() . '-' . bin2hex(random_bytes(4));
$fakeJdk = static function (string $directory, string $version) use ($javaScratch): string {
    $home = $javaScratch . '/' . $directory;
    mkdir($home . '/bin', 0777, true);
    // Like the JDK: `-version` on stderr; `--version` (Java 9+) exits 0.
    file_put_contents($home . '/bin/java', "#!/bin/sh\necho 'openjdk version \"" . $version . "\" 2026-11-17 LTS' >&2\necho 'OpenJDK Runtime Environment' >&2\n");
    chmod($home . '/bin/java', 0755);

    return $home;
};
$savedJavaHome = getenv('JAVA_HOME');
$savedPath = getenv('PATH');
$javaRow = static function (?string $javaHome, string $path): array {
    putenv($javaHome === null ? 'JAVA_HOME' : 'JAVA_HOME=' . $javaHome);
    putenv('PATH=' . $path);
    ob_start();
    $ready = Inspect::javaCheck();

    return [$ready, (string) ob_get_clean(), Tools::java()];
};
try {
    $jdk21 = $fakeJdk('jdk-21', '21.0.13');
    $jdk11 = $fakeJdk('jdk-11', '11.0.25');
    $empty = $javaScratch . '/empty';
    mkdir($empty);
    // JAVA_HOME only, nothing on the PATH: the case Gradle builds and the doctor refused.
    [$ready, $out, $java] = $javaRow($jdk21, $empty);
    $assert($ready && $java === ['command' => $jdk21 . '/bin/java', 'source' => 'JAVA_HOME', 'invalid' => null]
        && str_starts_with($out, '[ok] Java 17+') && str_contains($out, 'openjdk version "21.0.13" 2026-11-17 LTS (JAVA_HOME)')
        && substr_count($out, "\n") === 1, 'a JDK in JAVA_HOME alone passes, and the row says so: ' . $out);
    // JAVA_HOME wins over the PATH, as in Gradle: an old JDK there fails even with a new one on the PATH.
    [$ready, $out] = $javaRow($jdk11 . '/', $jdk21 . '/bin');
    $assert(!$ready && str_starts_with($out, '[missing] Java 17+') && str_contains($out, '"11.0.25" 2026-11-17 LTS (JAVA_HOME)'), 'JAVA_HOME is the JDK checked: ' . $out);
    // A JAVA_HOME without bin/java: a warning naming it, then the PATH.
    [$ready, $out, $java] = $javaRow($empty, $jdk21 . '/bin');
    $assert($ready && $java['invalid'] === $empty && $java['source'] === 'PATH'
        && str_contains($out, '[warn] JAVA_HOME') && str_contains($out, $empty . ' has no bin/java')
        && str_contains($out, '[ok] Java 17+') && str_contains($out, '(PATH)'), 'an invalid JAVA_HOME warns and the PATH is used: ' . $out);
    // Neither: missing, with the lookup error as before, no warning.
    [$ready, $out] = $javaRow(null, $empty);
    $assert(!$ready && str_starts_with($out, '[missing] Java 17+') && str_contains($out, 'No such file or directory')
        && !str_contains($out, '(PATH)') && !str_contains($out, '[warn]'), 'no Java anywhere is missing as before: ' . $out);
    [, , $java] = $javaRow('', $empty);
    $assert($java['invalid'] === null && $java['source'] === 'PATH', 'an empty JAVA_HOME counts as unset');
} finally {
    putenv($savedJavaHome === false ? 'JAVA_HOME' : 'JAVA_HOME=' . $savedJavaHome);
    putenv($savedPath === false ? 'PATH' : 'PATH=' . $savedPath);
    Fs::removeDirAll($javaScratch);
}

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
// From the second of the compilation or later, whatever the clock does
// between the touch and the compilation.
touch($directory . '/routes.php', time() + 2);
clearstatcache();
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
// The template runs PHPUnit on tests/ (phpunit.xml), which loads each file and
// needs a TestCase class named like it: a loose script made `pam test` exit 1
// ("Class CheckoutServiceTest cannot be found"). This runs the generated test,
// as PHPUnit would, against the generated service (TestCase stand-in: the
// repository has no PHPUnit).
$featureTest = [];
exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(<<<'PHP'
    namespace PHPUnit\Framework {
        abstract class TestCase
        {
            public static int $assertions = 0;

            public static function assertSame(mixed $expected, mixed $actual): void
            {
                ++self::$assertions;
                if ($expected !== $actual) throw new \RuntimeException('assertSame failed');
            }
        }
    }
    namespace {
        [, $root] = $argv;
        require $root . '/src/Features/Checkout/CheckoutService.php';
        $declared = get_declared_classes();
        require $root . '/tests/Features/CheckoutServiceTest.php';
        $classes = array_values(array_diff(get_declared_classes(), $declared));
        $class = $classes[0] ?? '';
        if (count($classes) !== 1 || substr($class, strrpos($class, '\\') + 1) !== 'CheckoutServiceTest'
            || !is_subclass_of($class, \PHPUnit\Framework\TestCase::class)) {
            fwrite(STDERR, 'not one TestCase named like the file: ' . implode(', ', $classes));
            exit(1);
        }
        $tests = array_filter(get_class_methods($class), static fn (string $method): bool => str_starts_with($method, 'test'));
        foreach ($tests as $test) (new $class())->{$test}();
        echo count($tests), ' ', \PHPUnit\Framework\TestCase::$assertions;
    }
    PHP) . ' ' . escapeshellarg($root) . ' 2>&1', $featureTest, $featureTestStatus);
$assert($featureTestStatus === 0 && $featureTest === ['1 1'], "feature test is a PHPUnit TestCase that passes:\n" . implode("\n", $featureTest));
$assert(str_contains((string) file_get_contents($root . '/src/Features/Checkout/CheckoutScreen.pam'), '<template language="2">'), 'feature screen template');
$assert($generate('make:feature', 'Checkout', $root) !== null, 'feature overwrite refused');
// generators_emit_templates_that_mount_with_the_default_theme: every class in
// the generated templates is a pamLab theme class or a utility, and every
// generated component mounts under it (an unknown class only fails at mount).
$templates = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/generated_templates.php') . ' ' . escapeshellarg($root) . ' 2>&1', $templates, $templatesStatus);
$assert($templatesStatus === 0, "generated templates are formatted and mount with the pamLab theme:\n" . implode("\n", $templates));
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

// doctor: a PHP runtime that is not installed yet does not block, because
// pam mobile build (and doctor --fix) download it before compiling (#157).
$runtimeRoot = $temporary('doctor-runtime');
foreach (['lib/libphp.a', 'include/php/main/php.h', 'include/php/sapi/embed/php_embed.h'] as $file) {
    $write($runtimeRoot . '/arm64-v8a/' . $file, '');
}
$installLater = null;
$rows = $quiet(static function () use ($runtimeRoot, &$installLater): void {
    $installLater = Inspect::androidRuntimeRows($runtimeRoot, '8.5.13');
});
$assert($installLater === ['armeabi-v7a', 'x86', 'x86_64'], 'doctor lists the ABIs whose runtime the build installs: ' . json_encode($installLater));
$assert(
    str_contains($rows, '[ok] PHP 8.5.13 runtime (arm64-v8a)')
        && str_contains($rows, '[auto] PHP 8.5.13 runtime (x86_64)')
        && !str_contains($rows, '[missing]'),
    'doctor shows a runtime the build installs as [auto], not [missing]: ' . $rows,
);
$remove($runtimeRoot);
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

// A plugin iOS minimum above the app's only blocks iOS work; the doctors
// report it with their other checks, and doctor --fix raises it (#785).
$iosPlugins = static function (string $manifest, array $minimums) use ($project, $write): string {
    $root = $project('ios-minimum', $manifest);
    $installed = [];
    foreach ($minimums as $name => $minimum) {
        $installed[] = ['name' => $name, 'version' => '1.0.0', 'install-path' => '../' . $name, 'extra' => ['pam-native' => ['plugin' => 'plugin.json']]];
        $write($root . '/vendor/' . $name . '/plugin.json', json_encode(['version' => 1, 'protocol' => 1, 'pamNative' => ['minimum' => '1.0.0', 'maximumExclusive' => '9.0.0'], 'ios' => ['minimumVersion' => $minimum]]));
    }
    $write($root . '/vendor/composer/installed.json', json_encode(['packages' => $installed]));

    return $root;
};
$appManifest = "{\n  \"applicationId\": \"app.pam.minimum\",\n  \"entry\": \"index.php\",\n  \"ios\": {\n    \"minimumVersion\": \"15.0\"\n  },\n  \"name\": \"Minimum\",\n  \"version\": 1\n}\n";
// The highest minimum wins, not the first plugin found (the 17.0 plugin sorts first).
$root = $iosPlugins($appManifest, ['a/seventeen' => '17.0', 'b/eighteen' => '18.0', 'c/sixteen' => '16.0']);
$loaded = null;
$assert($fails(static function () use ($root, &$loaded): void {
    $loaded = Project::load($root);
}) === null, 'a plugin that needs a higher iOS minimum loads');
$assert($loaded?->iosPluginRequirement() === ['version' => '18.0', 'packages' => ['b/eighteen']], 'highest plugin iOS minimum: ' . json_encode($loaded?->iosPluginRequirement()));
$iosError = (string) $fails(static fn () => AppleHost::prepare(Project::load($root), 'ios'));
$assert(
    str_starts_with($iosError, 'plugin b/eighteen requires iOS 18.0, but the app minimum is 15.0; raise ios.minimumVersion in pam-native.json') && !str_contains($iosError, 'cleanup'),
    'iOS host generation refuses the lower app minimum: ' . $iosError,
);
$assert(str_contains((string) $fails(static fn () => Apple::prepare($root, 'ios')), 'plugin b/eighteen requires iOS 18.0'), 'ios:prepare refuses the lower app minimum');
// Android-side generation (it also writes the iOS plugin package) goes on.
$assert($fails(static fn () => PluginPlans::writeIosPackage(Project::load($root), dirname(__DIR__, 4))) === null, 'plugin package generation ignores the iOS minimum');
$previousHomes = [getenv('PAM_HOME'), getenv('PAM_NATIVE_HOME')];
putenv('PAM_HOME=' . dirname(__DIR__, 4));
putenv('PAM_NATIVE_HOME=' . dirname(__DIR__, 4));
$assert(str_contains((string) $fails(static fn () => Inspect::pluginHarness($root)), 'plugin b/eighteen requires iOS 18.0'), 'the app plugin harness refuses the lower app minimum');
foreach (['doctor' => static fn () => Inspect::doctor($root), 'ios:doctor' => static fn () => Inspect::iosDoctor($root)] as $command => $doctor) {
    $doctorError = null;
    $report = $quiet(static function () use ($doctor, $fails, &$doctorError): void {
        $doctorError = $fails($doctor);
    });
    $assert(
        str_contains($report, '[missing] iOS minimum version          plugin b/eighteen requires iOS 18.0, but the app minimum is 15.0; run `pam mobile doctor --fix` to raise it')
            && str_contains($report, 'Native engine sources') && $doctorError !== null,
        $command . ' reports the iOS minimum with its other checks and fails: ' . $report . $doctorError,
    );
}
$report = $quiet(static function () use ($root, $fails, &$doctorError): void {
    $doctorError = $fails(static fn () => Inspect::doctor($root, false));
});
$assert(
    $doctorError !== 'Pam Native doctor found an iOS minimum below what the installed plugins require' && str_contains($report, '[missing] iOS minimum version'),
    'an Android-only release does not fail on the iOS minimum: ' . $doctorError,
);
$raised = Project::raiseIosMinimum($root);
$assert($raised === 'ios.minimumVersion 15.0 → 18.0 (b/eighteen)', 'doctor --fix names the change: ' . $raised);
$assert(file_get_contents($root . '/pam-native.json') === str_replace('"15.0"', '"18.0"', $appManifest), 'doctor --fix changes only the iOS minimum');
$assert(Project::raiseIosMinimum($root) === null && file_get_contents($root . '/pam-native.json') === str_replace('"15.0"', '"18.0"', $appManifest), 'a second doctor --fix changes nothing');
$report = $quiet(static fn () => $fails(static fn () => Inspect::iosDoctor($root)));
$assert(str_contains($report, '[ok] iOS minimum version          18.0, meets every installed plugin'), 'the raised minimum passes the doctor: ' . $report);
$assert($fails(static fn () => Project::load($root)->requireIosPluginMinimum()) === null, 'iOS host generation accepts the raised minimum');
putenv($previousHomes[0] === false ? 'PAM_HOME' : 'PAM_HOME=' . $previousHomes[0]);
putenv($previousHomes[1] === false ? 'PAM_NATIVE_HOME' : 'PAM_NATIVE_HOME=' . $previousHomes[1]);
$remove($root);
// Never lowered; equal minimums name every plugin.
$root = $iosPlugins(str_replace('"15.0"', '"19.0"', $appManifest), ['b/eighteen' => '18.0']);
$assert(Project::raiseIosMinimum($root) === null && str_contains((string) file_get_contents($root . '/pam-native.json'), '"19.0"'), 'doctor --fix never lowers the iOS minimum');
$remove($root);
$root = $iosPlugins($appManifest, ['a/one' => '18.0', 'b/two' => '18.0']);
$assert(str_starts_with((string) $fails(static fn () => Project::load($root)->requireIosPluginMinimum()), 'plugins a/one, b/two require iOS 18.0'), 'equal minimums name every plugin');
$remove($root);
// Without the key (the template default) the manifest is rewritten with it;
// with odd formatting and an escaped key only the value changes.
$root = $iosPlugins('{"version":1,"applicationId":"app.pam.minimum","name":"Minimum","entry":"index.php"}', ['b/eighteen' => '18.0']);
$assert(Project::raiseIosMinimum($root) !== null && Project::load($root)->manifest['ios']['minimum_version'] === '18.0', 'doctor --fix adds a missing ios.minimumVersion');
$remove($root);
$odd = "{ \"name\" : \"Mini\\\"mum [x]\" , \"version\":1,\"applicationId\":\"app.pam.minimum\",\"entry\":\"index.php\",\"ios\" :{\n\t\"minimum\\u0056ersion\" :\"15.0\" ,\"firebaseMessaging\":false}}";
$root = $iosPlugins($odd, ['b/eighteen' => '18.0']);
$assert(Project::raiseIosMinimum($root) === 'ios.minimumVersion 15.0 → 18.0 (b/eighteen)', 'escaped key and odd formatting');
$assert(file_get_contents($root . '/pam-native.json') === str_replace('"15.0"', '"18.0"', $odd), 'only the iOS minimum value changes');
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

// ADR 0022: plugin options, turned on per app in plugins.<configKey>.
$optionsPlugin = static function (string $options, string $config, array $files = []) use ($project, $write): string {
    $root = $project('options', '{"version":1,"applicationId":"app.pam.options","name":"Options","entry":"index.php","plugins":' . $config . '}');
    $write($root . '/vendor/composer/installed.json', '{"packages":[{"name":"pushinbr/pam-native","version":"1.56.0","install-path":"../pushinbr/pam-native"},{"name":"vendor/audio","version":"1.0.0","install-path":"../vendor/audio","extra":{"pam-native":{"plugin":"plugin.json"}}}]}');
    $write($root . '/vendor/vendor/audio/plugin.json', '{"version":1,"protocol":1,"pamNative":{"minimum":"1.0.0","maximumExclusive":"9.0.0"},"android":{"sourceDirs":["src"]}' . ($options === '' ? '' : ',"options":' . $options) . '}');
    @mkdir($root . '/vendor/vendor/audio/src', 0755, true);
    $files += [
        'android/background.xml' => "<manifest xmlns:android=\"http://schemas.android.com/apk/res/android\">\n    <uses-permission android:name=\"android.permission.FOREGROUND_SERVICE_MEDIA_PLAYBACK\" />\n</manifest>\n",
        'ios/background.plist' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<plist version=\"1.0\"><dict><key>UIBackgroundModes</key><array><string>audio</string></array></dict></plist>\n",
    ];
    foreach ($files as $path => $contents) {
        $write($root . '/vendor/vendor/audio/' . $path, $contents);
    }

    return $root;
};
$background = '{"configKey":"audio","flags":{"backgroundPlayback":{"description":"Keeps playing with the screen off.","android":{"manifest":"android/background.xml"},"ios":{"infoPlist":"ios/background.plist"}},"lockScreenOnly":{"ios":{"infoPlist":"ios/background.plist"}}}}';
$optionsOf = static function (string $options, string $config) use ($optionsPlugin, $remove): array|string {
    $root = $optionsPlugin($options, $config);
    try {
        $loaded = Project::load($root);
        return $loaded->plugins[0]->enabledOptions($loaded->manifest);
    } catch (Failure $failure) {
        return $failure->getMessage();
    } finally {
        $remove($root);
    }
};
$assert($optionsOf($background, '{}') === [], 'options are off unless the app turns them on');
$assert($optionsOf($background, '{"audio":{"backgroundPlayback":true}}') === ['backgroundPlayback'], 'an option the app turns on');
$assert($optionsOf($background, '{"audio":{"lockScreenOnly":true,"backgroundPlayback":true}}') === ['backgroundPlayback', 'lockScreenOnly'], 'options come in declaration order');
$assert($optionsOf($background, '{"audio":{"backgroundPlayback":false}}') === [], 'an option turned off');
$assert($optionsOf($background, '{"audio":{"backgroundPlaybak":true}}')
    === 'pam-native.json plugins.audio.backgroundPlaybak is not an option of plugin vendor/audio; it declares backgroundPlayback, lockScreenOnly', 'unknown option flag');
$assert($optionsOf($background, '{"audio":{"backgroundPlayback":"yes"}}') === 'pam-native.json plugins.audio.backgroundPlayback must be true or false', 'option flags are booleans');
$assert($optionsOf($background, '{"audio":true}') === 'pam-native.json plugins.audio must be an object of option flags for plugin vendor/audio', 'option config is an object');
$assert($optionsOf($background, '{"audioPlayer":{"backgroundPlayback":true}}') === 'pam-native.json plugins.audioPlayer is not used by any installed plugin', 'unknown option config key');
foreach ([
    '{"configKey":"Audio","flags":{"a":{"ios":{"infoPlist":"ios/background.plist"}}}}' => 'plugin vendor/audio options configKey "Audio" must be a lowerCamelCase identifier',
    '{"configKey":"audio","flags":{}}' => 'plugin vendor/audio options must declare 1 to 32 flags',
    '{"configKey":"audio","flags":{"Background":{"ios":{"infoPlist":"ios/background.plist"}}}}' => 'plugin vendor/audio option "Background" must be a lowerCamelCase identifier',
    '{"configKey":"audio","flags":{"background":{}}}' => 'plugin vendor/audio option "background" must declare android.manifest, ios.infoPlist, ios.entitlements or ios.extensions',
    '{"configKey":"audio","flags":{"background":{"android":{"manifest":"android"}}}}' => 'plugin vendor/audio option "background" path android must be a file',
    '{"configKey":"audio","flags":{"background":{"android":{"manifest":"../x.xml"}}}}' => null,
    '{"configKey":"audio","flags":{"background":{"description":"two\nlines","ios":{"infoPlist":"ios/background.plist"}}}}' => 'plugin vendor/audio option "background" description must be one line of at most 512 bytes',
    '{"configKey":"audio","flags":{"background":{"ios":{"infoPlist":"ios/background.plist","entitlements":"x"}}}}' => 'plugin vendor/audio path x cannot be resolved: No such file or directory (os error 2)',
] as $options => $message) {
    $error = $optionsOf($options, '{}');
    $assert(is_string($error) && ($message === null || $error === $message), 'invalid options ' . $options . ': ' . (is_string($error) ? $error : 'accepted'));
}

$optionsRoot = $optionsPlugin($background, '{"audio":{"backgroundPlayback":true}}');
$optionsProject = Project::load($optionsRoot);
$workspace = $optionsRoot . '/android-workspace';
$generated = PluginPlans::writeAndroidProjects($optionsProject->plugins, $workspace, $optionsProject->manifest);
$properties = (string) file_get_contents($workspace . '/pam-plugins.properties');
$assert(count($generated) === 1 && str_starts_with($properties, "plugin.count=2\nrepository.count=0\n"), 'one plugin module and one option module: ' . $properties);
$assert(str_contains($properties, "plugin.1.module=\\:pam-plugin-option-1\n") && str_contains($properties, "plugin.1.package=vendor/audio\nplugin.1.option=backgroundPlayback\n"), 'option module properties');
$optionScript = (string) file_get_contents($workspace . '/pam-plugins/plugin-option-1/build.gradle.kts');
$assert(str_contains($optionScript, 'manifest.srcFile("' . realpath($optionsRoot . '/vendor/vendor/audio/android/background.xml') . '")')
    && str_contains($optionScript, 'namespace = "dev.pam.generated.plugin1.vendor_audio.option.backgroundPlayback"')
    && !str_contains($optionScript, 'dependencies'), 'the option module is the manifest fragment alone');
PluginPlans::writeAndroidProjects($optionsProject->plugins, $workspace);
$assert(str_starts_with((string) file_get_contents($workspace . '/pam-plugins.properties'), "plugin.count=1\n") && !is_dir($workspace . '/pam-plugins/plugin-option-1'), 'without the app (plugin harness) no option module');
$offProject = Project::load((static function () use ($optionsRoot, $write): string {
    $write($optionsRoot . '/pam-native.json', '{"version":1,"applicationId":"app.pam.options","name":"Options","entry":"index.php","plugins":{"audio":{"backgroundPlayback":false}}}');
    return $optionsRoot;
})());
PluginPlans::writeAndroidProjects($offProject->plugins, $workspace, $offProject->manifest);
$offProperties = (string) file_get_contents($workspace . '/pam-plugins.properties');
$assert($offProperties === "plugin.count=1\nrepository.count=0\nplugin.0.module=\\:pam-plugin-0\nplugin.0.dir=" . PluginPlans::propertyValue($workspace . '/pam-plugins/plugin-0') . "\nplugin.0.package=vendor/audio\n", 'option off: the properties are what they were before options: ' . $offProperties);
PluginPlans::writeLock($offProject);
$lock = json_decode((string) file_get_contents($optionsRoot . '/.pam-native/plugins.lock.json'), true);
$assert(($lock['plugins'][0]['enabledOptions'] ?? null) === [], 'the lock records the enabled options of a plugin with options');
PluginPlans::writeLock($optionsProject);
$lock = json_decode((string) file_get_contents($optionsRoot . '/.pam-native/plugins.lock.json'), true);
$assert(($lock['plugins'][0]['enabledOptions'] ?? null) === ['backgroundPlayback'], 'the lock lists an option the app turned on');
$noOptionsRoot = $optionsPlugin('', '{}');
PluginPlans::writeLock(Project::load($noOptionsRoot));
$lock = json_decode((string) file_get_contents($noOptionsRoot . '/.pam-native/plugins.lock.json'), true);
$assert(is_array($lock['plugins'][0] ?? null) && !array_key_exists('enabledOptions', $lock['plugins'][0]), 'a plugin without options keeps the lock entry it had before options');
$remove($noOptionsRoot);

// Board #424: option fields, values the app sets in plugins.<configKey>.<field>.
$health = '{"configKey":"health","flags":{"backgroundSync":{"ios":{"infoPlist":"ios/background.plist"}}},"fields":{'
    . '"privacyPolicyUrl":{"type":"url","required":true,"description":"Privacy policy shown by Health Connect.","android":{"resource":"pam_health_privacy_policy_url"},"ios":{"plistKey":"PamHealthPrivacyPolicyURL"}},'
    . '"maxRecords":{"type":"int","default":100,"android":{"resource":"pam_health_max_records"}},'
    . '"debug":{"type":"bool","default":false,"android":{"manifestPlaceholder":"pamHealthDebug","resource":"pam_health_debug"}},'
    . '"label":{"type":"string","ios":{"plistKey":"PamHealthLabel"}}}}';
$fieldsOf = static function (string $options, string $config) use ($optionsPlugin, $remove): array|string {
    $root = $optionsPlugin($options, $config);
    try {
        $loaded = Project::load($root);
        return array_map(static fn (array $value): array => [$value['name'], $value['value']], $loaded->plugins[0]->fieldValues($loaded->manifest));
    } catch (Failure $failure) {
        return $failure->getMessage();
    } finally {
        $remove($root);
    }
};
$assert($fieldsOf($health, '{}') === 'pam-native.json plugins.health.privacyPolicyUrl is required by plugin vendor/audio (Privacy policy shown by Health Connect.)', 'a required field the app leaves out fails prepare with its path');
$assert($fieldsOf($health, '{"health":{"backgroundSync":true}}') === 'pam-native.json plugins.health.privacyPolicyUrl is required by plugin vendor/audio (Privacy policy shown by Health Connect.)', 'flags alone do not satisfy a required field');
$assert($fieldsOf($health, '{"health":{"privacyPolicyUrl":"https://example.com/privacy"}}')
    === [['debug', false], ['maxRecords', 100], ['privacyPolicyUrl', 'https://example.com/privacy']], 'app values and defaults; an optional field without default has no value: ' . json_encode($fieldsOf($health, '{"health":{"privacyPolicyUrl":"https://example.com/privacy"}}')));
$assert($fieldsOf($health, '{"health":{"privacyPolicyUrl":"https://example.com/p","maxRecords":-5,"debug":true,"label":"Steps & sleep","backgroundSync":true}}')
    === [['debug', true], ['label', 'Steps & sleep'], ['maxRecords', -5], ['privacyPolicyUrl', 'https://example.com/p']], 'the app overrides defaults; flags and fields share the object');
foreach ([
    '"privacyPolicyUrl":"http://example.com/privacy"' => 'privacyPolicyUrl must be an https:// URL without user or password, of at most 4096 bytes',
    '"privacyPolicyUrl":"https://user@example.com/"' => 'privacyPolicyUrl must be an https:// URL without user or password, of at most 4096 bytes',
    '"privacyPolicyUrl":"https://example.com/a b"' => 'privacyPolicyUrl must be an https:// URL without user or password, of at most 4096 bytes',
    '"privacyPolicyUrl":true' => 'privacyPolicyUrl must be an https:// URL without user or password, of at most 4096 bytes',
    '"privacyPolicyUrl":"https://e.com","maxRecords":"100"' => 'maxRecords must be an integer from -2147483648 through 2147483647',
    '"privacyPolicyUrl":"https://e.com","maxRecords":2147483648' => 'maxRecords must be an integer from -2147483648 through 2147483647',
    '"privacyPolicyUrl":"https://e.com","maxRecords":1.5' => 'maxRecords must be an integer from -2147483648 through 2147483647',
    '"privacyPolicyUrl":"https://e.com","debug":"yes"' => 'debug must be true or false',
    '"privacyPolicyUrl":"https://e.com","label":""' => 'label must be a non-empty string of at most 4096 bytes without control characters',
    '"privacyPolicyUrl":"https://e.com","label":"two\nlines"' => 'label must be a non-empty string of at most 4096 bytes without control characters',
    '"privacyPolicyUrl":"https://e.com","backgroundSync":"on"' => 'backgroundSync must be true or false',
] as $values => $message) {
    $error = $fieldsOf($health, '{"health":{' . $values . '}}');
    $assert($error === 'pam-native.json plugins.health.' . $message, 'invalid field value ' . $values . ': ' . (is_string($error) ? $error : 'accepted'));
}
$assert($fieldsOf($health, '{"health":{"privacyPolicyUrl":"https://e.com","maxRecord":1}}')
    === 'pam-native.json plugins.health.maxRecord is not an option of plugin vendor/audio; it declares backgroundSync, debug, label, maxRecords, privacyPolicyUrl', 'an unknown key lists the flags and fields');
$assert($fieldsOf($health, '{"health":"https://e.com"}') === 'pam-native.json plugins.health must be an object of option flags and fields for plugin vendor/audio', 'field config is an object');
$assert($fieldsOf($health, '{"health":{"privacyPolicyUrl":"https://e.com"},"healthy":{"privacyPolicyUrl":"https://e.com"}}') === 'pam-native.json plugins.healthy is not used by any installed plugin', 'an unknown config key still fails');
$assert($fieldsOf('{"configKey":"maps","fields":{"apiKey":{"type":"string","required":true,"ios":{"plistKey":"GMSApiKey"}}}}', '{"maps":{"apiKey":"AIza-test"}}') === [['apiKey', 'AIza-test']], 'a plugin may declare fields without flags');
$assert($fieldsOf($background, '{"audio":{"backgroundPlayback":true}}') === [], 'a plugin with flags only has no field values');
foreach ([
    '{"configKey":"health","fields":{"url":{"type":"float","ios":{"plistKey":"A"}}}}' => 'plugin vendor/audio option field "url" type must be one of bool, int, string, url, got "float"',
    '{"configKey":"health","fields":{"url":{"type":"url","required":true,"default":"https://e.com","ios":{"plistKey":"A"}}}}' => 'plugin vendor/audio option field "url" is required, so it cannot have a default',
    '{"configKey":"health","fields":{"count":{"type":"int","default":"1","ios":{"plistKey":"A"}}}}' => 'plugin vendor/audio option field "count" default must be an integer from -2147483648 through 2147483647',
    '{"configKey":"health","fields":{"url":{"type":"url","required":true}}}' => 'plugin vendor/audio option field "url" must declare android.resource, android.manifestPlaceholder or ios.plistKey',
    '{"configKey":"health","fields":{"url":{"type":"url","required":true,"android":{"resource":"Privacy-Url"}}}}' => 'plugin vendor/audio option field "url" android.resource "Privacy-Url" must be a lowercase Android resource name (a-z, 0-9, _)',
    '{"configKey":"health","fields":{"url":{"type":"url","required":true,"android":{"manifestPlaceholder":"a.b"}}}}' => 'plugin vendor/audio option field "url" android.manifestPlaceholder "a.b" must be an identifier of at most 64 characters',
    '{"configKey":"health","fields":{"name":{"type":"string","required":true,"ios":{"plistKey":"CFBundleName"}}}}' => 'plugin vendor/audio option field "name" ios.plistKey "CFBundleName" must be an Info.plist key (letters, digits, _ . -) outside CFBundle*',
    '{"configKey":"health","fields":{"url":{"type":"url","android":{"resource":"pam_url"}}}}' => 'plugin vendor/audio option field "url" writes an Android resource or manifest placeholder, so it must be required or have a default',
    '{"configKey":"health","flags":{"sync":{"ios":{"infoPlist":"ios/background.plist"}}},"fields":{"sync":{"type":"bool","default":true,"ios":{"plistKey":"A"}}}}' => 'plugin vendor/audio option field "sync" has the name of one of its flags',
    '{"configKey":"health","fields":{"a":{"type":"bool","default":true,"ios":{"plistKey":"K"}},"b":{"type":"bool","default":true,"ios":{"plistKey":"K"}}}}' => 'plugin vendor/audio option fields "a" and "b" both use ios.plistKey "K"',
    '{"configKey":"health","fields":{"Url":{"type":"url","required":true,"ios":{"plistKey":"A"}}}}' => 'plugin vendor/audio option field "Url" must be a lowerCamelCase identifier',
    '{"configKey":"health","fields":{"url":{"type":"url","required":true,"description":"","ios":{"plistKey":"A"}}}}' => 'plugin vendor/audio option field "url" description must be one line of at most 512 bytes',
    '{"configKey":"health","fields":{"url":{"type":"url","required":true,"ios":{"plistKey":"A","infoPlist":"x"}}}}' => null,
    '{"configKey":"health"}' => 'plugin vendor/audio options must declare 1 to 32 flags',
] as $options => $message) {
    $error = $fieldsOf($options, '{}');
    $assert(is_string($error) && ($message === null || $error === $message), 'invalid option fields ' . $options . ': ' . (is_string($error) ? $error : 'accepted'));
}

// Board #922: text a target would not keep as is fails prepare (the QA table of #424).
$targets = '{"configKey":"qa","fields":{'
    . '"label":{"type":"string","default":"plain","android":{"manifestPlaceholder":"qaLabel"}},'
    . '"site":{"type":"url","default":"https://e.com/","android":{"manifestPlaceholder":"qaSite"},"ios":{"plistKey":"QaSite"}},'
    . '"title":{"type":"string","ios":{"plistKey":"QaTitle"}},'
    . '"note":{"type":"string","default":"n","android":{"resource":"qa_note"}}}}';
$placeholderText = 'cannot contain "${": the Android manifest merger reads it as a placeholder of android.manifestPlaceholder; text like this needs a field with android.resource';
$referenceText = 'cannot start with "@" or "?", spaces before them included: Android reads it as a resource reference in android.manifestPlaceholder; text like this needs a field with android.resource';
$buildSettingText = 'cannot contain "$(" or "${": Xcode expands them as build settings in ios.plistKey';
foreach ([
    '"label":"a ${x} b"' => 'label ' . $placeholderText,
    '"label":"${x}"' => 'label ' . $placeholderText,
    '"label":"@string/app_name and more"' => 'label ' . $referenceText,
    '"label":"?attr/colorPrimary"' => 'label ' . $referenceText,
    '"label":" @string/app_name"' => 'label ' . $referenceText,
    '"label":"   ?attr/x"' => 'label ' . $referenceText,
    '"site":"https://e.com/${x}"' => 'site ' . $placeholderText,
    '"title":"$(PRODUCT_NAME)"' => 'title ' . $buildSettingText,
    '"title":"Hi ${USER}"' => 'title ' . $buildSettingText,
] as $values => $message) {
    $error = $fieldsOf($targets, '{"qa":{' . $values . '}}');
    $assert($error === 'pam-native.json plugins.qa.' . $message, 'field value its target would change ' . $values . ': ' . (is_string($error) ? $error : 'accepted'));
}
$kept = $fieldsOf($targets, '{"qa":{"label":"0123","title":"costs $5 (now) @home","note":"@string/x ${y} $(Z) ?a"}}');
$assert($kept === [['label', '0123'], ['note', '@string/x ${y} $(Z) ?a'], ['site', 'https://e.com/'], ['title', 'costs $5 (now) @home']], 'a numeric placeholder (aapt2 types it), "$" or "@" inside plist text and any resource text pass: ' . json_encode($kept));
$assert($fieldsOf($targets, '{"qa":{"label":"true","site":"https://e.com/a@b"}}') === [['label', 'true'], ['note', 'n'], ['site', 'https://e.com/a@b']], 'a boolean-looking placeholder and "@" past the start pass');
$assert($fieldsOf('{"configKey":"qa","fields":{"label":{"type":"string","default":"@null","android":{"manifestPlaceholder":"qaLabel"}}}}', '{}')
    === 'plugin vendor/audio option field "label" default ' . $referenceText, 'a plugin default is checked against its targets too');

// Android: fields become resources and manifest placeholders of the plugin's own module.
$assert(PluginPlans::androidStringResource('It\'s "a" <b> & c\\d') === '"It\\\'s \\"a\\" &lt;b&gt; &amp; c\\\\d"'
    && PluginPlans::androidStringResource('@string/x') === '"\\@string/x"' && PluginPlans::androidStringResource('?attr') === '"\\?attr"'
    && PluginPlans::androidStringResource('  50% off  ') === '"  50% off  "', 'Android string resources escape what aapt2 interprets');
$fieldsRoot = $optionsPlugin($health, '{"health":{"privacyPolicyUrl":"https://example.com/privacy?a=1&b=2","debug":true}}');
$fieldsProject = Project::load($fieldsRoot);
$fieldsWorkspace = $fieldsRoot . '/android-workspace';
PluginPlans::writeAndroidProjects($fieldsProject->plugins, $fieldsWorkspace, $fieldsProject->manifest);
$resources = (string) @file_get_contents($fieldsWorkspace . '/pam-plugins/plugin-0/src/options/res/values/pam_plugin_options.xml');
$assert($resources === "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated by pam-native prepare from pam-native.json plugins.health -->\n<resources>\n"
    . "    <bool name=\"pam_health_debug\">true</bool>\n    <integer name=\"pam_health_max_records\">100</integer>\n"
    . "    <string name=\"pam_health_privacy_policy_url\" translatable=\"false\" formatted=\"false\">\"https://example.com/privacy?a=1&amp;b=2\"</string>\n</resources>\n", 'field resources: ' . $resources);
$fieldsScript = (string) file_get_contents($fieldsWorkspace . '/pam-plugins/plugin-0/build.gradle.kts');
$assert(str_contains($fieldsScript, "        manifestPlaceholders[\"pamHealthDebug\"] = \"true\"\n")
    && str_contains($fieldsScript, '            res.directories.add("' . $fieldsWorkspace . '/pam-plugins/plugin-0/src/options/res")' . "\n"), 'field placeholders and the resource directory in the plugin module: ' . $fieldsScript);
PluginPlans::writeAndroidProjects($fieldsProject->plugins, $fieldsWorkspace);
$harnessResources = (string) @file_get_contents($fieldsWorkspace . '/pam-plugins/plugin-0/src/options/res/values/pam_plugin_options.xml');
$assert(str_contains($harnessResources, '<bool name="pam_health_debug">false</bool>') && str_contains($harnessResources, '>"https://example.invalid/"</string>')
    && str_contains((string) file_get_contents($fieldsWorkspace . '/pam-plugins/plugin-0/build.gradle.kts'), 'manifestPlaceholders["pamHealthDebug"] = "false"'), 'without the app (plugin harness) fields get defaults or samples: ' . $harnessResources);
PluginPlans::writeLock($fieldsProject);
$lock = json_decode((string) file_get_contents($fieldsRoot . '/.pam-native/plugins.lock.json'), true);
$assert(($lock['plugins'][0]['optionFields'] ?? null) === ['debug', 'maxRecords', 'privacyPolicyUrl'] && !str_contains((string) file_get_contents($fieldsRoot . '/.pam-native/plugins.lock.json'), 'example.com'), 'the lock names the fields with a value, never the values');
$remove($fieldsRoot);
$plainRoot = $optionsPlugin($background, '{}');
$plainProject = Project::load($plainRoot);
PluginPlans::writeAndroidProjects($plainProject->plugins, $plainRoot . '/android-workspace', $plainProject->manifest);
$assert(!str_contains((string) file_get_contents($plainRoot . '/android-workspace/pam-plugins/plugin-0/build.gradle.kts'), 'manifestPlaceholders')
    && !is_dir($plainRoot . '/android-workspace/pam-plugins/plugin-0/src/options'), 'a plugin without fields gets the module it had before');
$remove($plainRoot);
$assert(PluginPlans::hasAndroidPayload(['modules' => [], 'views' => [], 'android' => ['permissions' => [], 'repositories' => [], 'dependencies' => [], 'local_aars' => [], 'source_dirs' => [], 'resource_dirs' => [], 'asset_dirs' => [], 'jni_lib_dirs' => [], 'manifest' => null, 'consumer_rules' => null],
    'options' => ['fields' => [['key', ['android' => ['resource' => 'pam_key', 'manifest_placeholder' => null]]]]]]), 'a field with an Android target gives the plugin an Android module');

// Two plugins cannot write the same resource, placeholder or Info.plist key.
$twoRoot = $project('two-fields', '{"version":1,"applicationId":"app.pam.fields","name":"Fields","entry":"index.php"}');
$write($twoRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"pushinbr/pam-native","version":"1.56.0","install-path":"../pushinbr/pam-native"},'
    . '{"name":"vendor/one","version":"1.0.0","install-path":"../vendor/one","extra":{"pam-native":{"plugin":"plugin.json"}}},'
    . '{"name":"vendor/two","version":"1.0.0","install-path":"../vendor/two","extra":{"pam-native":{"plugin":"plugin.json"}}}]}');
foreach (['one', 'two'] as $name) {
    $write($twoRoot . '/vendor/vendor/' . $name . '/plugin.json', '{"version":1,"protocol":1,"pamNative":{"minimum":"1.0.0","maximumExclusive":"9.0.0"},"options":{"configKey":"' . $name . '","fields":{"key":{"type":"string","default":"k","android":{"resource":"maps_api_key"}}}}}');
}
$assert($fails(static fn () => Project::load($twoRoot)) === 'plugins vendor/one and vendor/two both write the Android resource "maps_api_key"', 'two plugins writing one resource');
$remove($twoRoot);

// iOS: the option's Info.plist fragment reaches App/Info.plist only when it is on.
$plutilBin = $temporary('plutil');
$write($plutilBin . '/plutil', "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/parity_plutil.php') . " \"\$@\"\n");
chmod($plutilBin . '/plutil', 0755);
$previousPath = (string) getenv('PATH');
putenv('PATH=' . $plutilBin . ':' . $previousPath);

// An option's iOS app extensions reach only the apps that turn it on, with the plugin's Info.plist values.
$service = '{"configKey":"audio","flags":{"receipts":{"ios":{"extensions":[{"kind":3,"name":"AudioNotificationService","bundleSuffix":"notification-service","sourceDirs":["ios/Service"],"infoPlist":"ios/service.plist"}]}}},'
    . '"fields":{"receiptUrl":{"type":"url","ios":{"plistKey":"AudioReceiptURL"}}}}';
$serviceFiles = [
    'ios/Service/NotificationService.swift' => "import UserNotifications\n",
    'ios/service.plist' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<plist version=\"1.0\"><dict><key>NSExtension</key><dict><key>NSExtensionPrincipalClass</key><string>$(PRODUCT_MODULE_NAME).NotificationService</string></dict></dict></plist>\n",
];
foreach (['{"audio":{"receipts":true,"receiptUrl":"https://api.example.com/delivered"}}' => true, '{"audio":{"receiptUrl":"https://api.example.com/delivered"}}' => false] as $config => $on) {
    $root = $optionsPlugin($service, $config, $serviceFiles);
    $loaded = Project::load($root);
    $names = array_column($loaded->plugins[0]->iosExtensions($loaded->manifest), 'name');
    $assert($names === ($on ? ['AudioNotificationService'] : []), 'option extension ' . ($on ? 'on' : 'off') . ': ' . json_encode($names));
    $assert(array_column($loaded->plugins[0]->iosExtensions(null), 'name') === ['AudioNotificationService'], 'the plugin harness compiles every option extension');
    PluginPlans::writeLock($loaded);
    $lock = json_decode((string) file_get_contents($root . '/.pam-native/plugins.lock.json'), true);
    $assert($lock['plugins'][0]['iosExtensions'] === $names, 'the lock lists the extensions the app gets');
    PluginPlans::writeIosPlan($loaded);
    $plan = json_decode((string) file_get_contents($root . '/.pam-native/ios/plugins.json'), true);
    $assert(array_column($plan['plugins'][0]['extensions'] ?? [], 'name') === $names, 'the iOS plan lists the extensions the app gets');
    $audited = array_filter(Audit::findings($loaded), static fn (array $finding): bool => $finding['resource'] === 'vendor/audio:AudioNotificationService');
    $assert(count($audited) === ($on ? 1 : 0), 'the audit reports the extensions the app gets');

    $iosWorkspace = $root . '/ios-workspace';
    $template = (string) file_get_contents(dirname(__DIR__, 4) . '/ios-host/PamNativeApp.xcodeproj/project.pbxproj');
    $write($iosWorkspace . '/PamNativeApp.xcodeproj/project.pbxproj', $template);
    (new ReflectionMethod(AppleHost::class, 'integrateExtensions'))->invoke(null, $loaded, $iosWorkspace);
    $pbx = (string) file_get_contents($iosWorkspace . '/PamNativeApp.xcodeproj/project.pbxproj');
    if (!$on) {
        $assert($pbx === $template && !is_dir($iosWorkspace . '/Extensions'), 'with the option off the Xcode project is untouched');
        $remove($root);
        continue;
    }
    $assert(str_contains($pbx, 'PRODUCT_BUNDLE_IDENTIFIER = __PAM_APPLICATION_ID__.notification-service;') && str_contains($pbx, 'AudioNotificationService.appex in Embed App Extensions'), 'the option adds the extension target');
    $plist = (string) file_get_contents($iosWorkspace . '/Extensions/AudioNotificationService/Info.plist');
    $assert(str_contains($plist, 'com.apple.usernotifications.service') && str_contains($plist, '$(PRODUCT_MODULE_NAME).NotificationService'), 'notification service Info.plist: ' . $plist);
    $assert(str_contains($plist, '<key>AudioReceiptURL</key>') && str_contains($plist, 'https://api.example.com/delivered'), 'option fields reach the extension Info.plist: ' . $plist);
    $remove($root);
}
// A flag's `requires`: the field is needed only by the apps that turn the flag on.
$needsUrl = str_replace('"receipts":{', '"receipts":{"requires":["receiptUrl"],', $service);
$urlError = 'pam-native.json plugins.audio.receiptUrl must be an https:// URL without user or password, of at most 4096 bytes';
foreach ([
    '{}' => null,
    '{"audio":{"receipts":false}}' => null,
    '{"audio":{"receipts":true,"receiptUrl":"https://api.example.com/delivered"}}' => null,
    '{"audio":{"receipts":true}}' => 'pam-native.json plugins.audio.receiptUrl is required by plugin vendor/audio when receipts is true',
    '{"audio":{"receipts":true,"receiptUrl":"http://api.example.com/delivered"}}' => $urlError,
    '{"audio":{"receipts":true,"receiptUrl":"https://user:secret@api.example.com/delivered"}}' => $urlError,
    '{"audio":{"receipts":true,"receiptUrl":"https://user@api.example.com/delivered"}}' => $urlError,
    '{"audio":{"receipts":true,"receiptUrl":""}}' => $urlError,
] as $config => $message) {
    $root = $optionsPlugin($needsUrl, $config, $serviceFiles);
    $assert($fails(static fn () => Project::load($root)) === $message, 'flag requires a field: ' . $config);
    $remove($root);
}
$root = $optionsPlugin(str_replace('"type":"url",', '"type":"url","default":"https://api.example.com/default",', $needsUrl), '{"audio":{"receipts":true}}', $serviceFiles);
$assert($fails(static fn () => Project::load($root)) === null, 'a default satisfies requires');
$remove($root);
foreach (['["other"]', '["receiptUrl","receiptUrl"]'] as $requires) {
    $root = $optionsPlugin(str_replace('["receiptUrl"]', $requires, $needsUrl), '{}', $serviceFiles);
    $assert($fails(static fn () => Project::load($root)) === 'plugin vendor/audio option "receipts" requires must name fields of the same options, each once', 'invalid requires ' . $requires);
    $remove($root);
}
$duplicate = str_replace('"flags":{', '"flags":{"other":{"ios":{"extensions":[{"kind":3,"name":"AudioNotificationService","bundleSuffix":"other","sourceDirs":["ios/Service"]}]}},', $service);
foreach ([
    'repeated name' => [$duplicate, 'plugin vendor/audio contains an invalid iOS extension declaration'],
    'missing directory' => [str_replace('ios/Service', 'ios/service.plist', $service), 'plugin vendor/audio option "receipts" iOS path ios/service.plist must be a directory'],
    'plist directory' => [str_replace('ios/service.plist', 'ios/Service', $service), 'plugin vendor/audio option "receipts" path ios/Service must be a file'],
] as $case => [$options, $message]) {
    $root = $optionsPlugin($options, '{}', $serviceFiles);
    $assert($fails(static fn () => Project::load($root)) === $message, 'invalid option extension, ' . $case);
    $remove($root);
}

$backgroundModes = static function (string $config) use ($optionsRoot, $write, $remove): mixed {
    $write($optionsRoot . '/pam-native.json', '{"version":1,"applicationId":"app.pam.options","name":"Options","entry":"index.php","plugins":' . $config . '}');
    $iosWorkspace = $optionsRoot . '/ios-workspace';
    $remove($iosWorkspace);
    @mkdir($iosWorkspace . '/App', 0755, true);
    copy(dirname(__DIR__, 4) . '/ios-host/App/Info.plist', $iosWorkspace . '/App/Info.plist');
    (new ReflectionMethod(AppleHost::class, 'mergeAppMetadata'))->invoke(null, Project::load($optionsRoot), $iosWorkspace);
    $info = ApplePlist::read($iosWorkspace . '/App/Info.plist');

    return $info instanceof JsonObject ? $info->get('UIBackgroundModes') : null;
};
// The host declares no background mode: apps get one only from a plugin.
$assert($backgroundModes('{}') === null, 'option off: no background mode');
$onModes = $backgroundModes('{"audio":{"backgroundPlayback":true}}');
$assert($onModes === ['audio'], 'option on: the fragment adds UIBackgroundModes');
$assert($backgroundModes('{"audio":{"backgroundPlayback":true,"lockScreenOnly":true}}') === $onModes, 'two options with the same key merge once');
// Fewer than four orientations keep UIRequiresFullScreen for
// App Store validation and iPadOS before 26, and tell iPadOS 26 and later to
// ignore it (the host locks the scene's orientation there instead).
$orientedInfo = static function (string $ios) use ($optionsRoot, $write, $remove): array {
    $write($optionsRoot . '/pam-native.json', '{"version":1,"applicationId":"app.pam.options","name":"Options","entry":"index.php","ios":' . $ios . ',"plugins":{}}');
    $iosWorkspace = $optionsRoot . '/ios-workspace';
    $remove($iosWorkspace);
    @mkdir($iosWorkspace . '/App', 0755, true);
    copy(dirname(__DIR__, 4) . '/ios-host/App/Info.plist', $iosWorkspace . '/App/Info.plist');
    (new ReflectionMethod(AppleHost::class, 'mergeAppMetadata'))->invoke(null, Project::load($optionsRoot), $iosWorkspace);
    $bytes = (string) file_get_contents($iosWorkspace . '/App/Info.plist');
    $info = ApplePlist::read($iosWorkspace . '/App/Info.plist');
    $remove($iosWorkspace);

    return [$info instanceof JsonObject ? $info->get('UIRequiresFullScreen') : null, $info instanceof JsonObject ? $info->get('UIRequiresFullScreenIgnoredStartingWithVersion') : null, $bytes];
};
[$fullScreen, $ignoredFrom, $portraitBytes] = $orientedInfo('{"orientations":["portrait"]}');
$assert($fullScreen === true && $ignoredFrom === '26', 'portrait only: UIRequiresFullScreen, ignored from iOS 26');
$assert($orientedInfo('{"orientations":["portrait","landscapeLeft","landscapeRight"]}')[1] === '26', 'three orientations: ignored from iOS 26 too');
foreach (['15.0', '18.0', '26.0'] as $minimum) {
    $assert($orientedInfo('{"orientations":["portrait"],"minimumVersion":"' . $minimum . '"}')[2] === $portraitBytes, "portrait only: the same Info.plist with deployment target {$minimum}");
}
[$allFullScreen, $allIgnored] = $orientedInfo('{"orientations":["portrait","portraitUpsideDown","landscapeLeft","landscapeRight"]}');
$assert($allFullScreen === null && $allIgnored === null, 'all four orientations: neither key');
[$hostFullScreen, $hostIgnored] = $orientedInfo('{}');
$assert($hostFullScreen === null && $hostIgnored === null, 'no ios.orientations: the host keeps its orientations and neither key');
// Board #424: an option field with ios.plistKey reaches App/Info.plist.
$plistFields = static function (string $fields, string $config, string $infoPlist = '') use ($optionsPlugin, $remove): mixed {
    $root = $optionsPlugin('{"configKey":"health","fields":' . $fields . '}', $config);
    if ($infoPlist !== '') {
        $manifest = json_decode((string) file_get_contents($root . '/vendor/vendor/audio/plugin.json'), true);
        $manifest['ios'] = ['infoPlist' => $infoPlist];
        file_put_contents($root . '/vendor/vendor/audio/plugin.json', json_encode($manifest));
    }
    try {
        @mkdir($root . '/ios-workspace/App', 0755, true);
        copy(dirname(__DIR__, 4) . '/ios-host/App/Info.plist', $root . '/ios-workspace/App/Info.plist');
        (new ReflectionMethod(AppleHost::class, 'mergeAppMetadata'))->invoke(null, Project::load($root), $root . '/ios-workspace');
        $info = ApplePlist::read($root . '/ios-workspace/App/Info.plist');
        return $info instanceof JsonObject ? [$info->get('PamHealthPrivacyPolicyURL'), $info->get('PamHealthLimit'), $info->get('PamHealthDebug'), $info->has('PamHealthLabel')] : null;
    } catch (Failure $failure) {
        return $failure->getMessage();
    } finally {
        $remove($root);
    }
};
$plistDeclared = '{"url":{"type":"url","required":true,"ios":{"plistKey":"PamHealthPrivacyPolicyURL"}},"limit":{"type":"int","default":7,"ios":{"plistKey":"PamHealthLimit"}},'
    . '"debug":{"type":"bool","default":false,"ios":{"plistKey":"PamHealthDebug"}},"label":{"type":"string","ios":{"plistKey":"PamHealthLabel"}}}';
$assert($plistFields($plistDeclared, '{"health":{"url":"https://example.com/privacy","debug":true}}') === ['https://example.com/privacy', 7, true, false], 'fields reach Info.plist with their type; an unset optional field adds no key');
$assert($plistFields($plistDeclared, '{"health":{"url":"https://example.com/privacy"}}', 'ios/background.plist') === ['https://example.com/privacy', 7, false, false], 'fields merge with the plugin Info.plist');
$assert($plistFields('{"modes":{"type":"string","default":"fetch","ios":{"plistKey":"UIBackgroundModes"}}}', '{}', 'ios/background.plist')
    === 'plugin vendor/audio option field modes conflicts with the existing iOS value for UIBackgroundModes', 'a field cannot replace a different Info.plist value');

// iOS: a device permission's code builds into PamNative only with its usage
// description, or for Photos with a plugin that links it (board #738).
$allPermissions = ['PAM_PERMISSION_BLUETOOTH', 'PAM_PERMISSION_CAMERA', 'PAM_PERMISSION_CONTACTS', 'PAM_PERMISSION_LOCATION', 'PAM_PERMISSION_MICROPHONE', 'PAM_PERMISSION_PHOTOS'];
$permissionsOf = static fn (array $keys, array $plugins = []): array => AppleHost::permissionConditions(ApplePlist::object(array_fill_keys($keys, 'Why')), $plugins);
$hostInfo = ApplePlist::read(dirname(__DIR__, 4) . '/ios-host/App/Info.plist');
$assert($hostInfo instanceof JsonObject && AppleHost::permissionConditions($hostInfo, []) === [], 'the host Info.plist builds no device permission');
$assert($permissionsOf(['NSCameraUsageDescription', 'NSLocationWhenInUseUsageDescription']) === ['PAM_PERMISSION_CAMERA', 'PAM_PERMISSION_LOCATION'], 'each usage description builds its permission');
$assert($permissionsOf(['NSBluetoothAlwaysUsageDescription', 'NSCameraUsageDescription', 'NSContactsUsageDescription', 'NSLocationWhenInUseUsageDescription', 'NSMicrophoneUsageDescription', 'NSPhotoLibraryUsageDescription']) === $allPermissions, 'every usage description builds every permission');
$assert($permissionsOf(['NSPhotoLibraryAddUsageDescription', 'NSLocationAlwaysAndWhenInUseUsageDescription', 'NSFaceIDUsageDescription']) === [], 'add-only photos, always-only location and other keys build nothing (the core asks read-write and when-in-use)');
$galleryRoot = $project('permissions', '{"version":1,"applicationId":"app.pam.permissions","name":"Permissions","entry":"index.php","ios":{"usageDescriptions":{"NSMicrophoneUsageDescription":"Voice notes"}}}');
$write($galleryRoot . '/vendor/composer/installed.json', '{"packages":[{"name":"pushinbr/pam-native","version":"1.58.0","install-path":"../pushinbr/pam-native"},{"name":"vendor/gallery","version":"1.0.0","install-path":"../vendor/gallery","extra":{"pam-native":{"plugin":"plugin.json"}}}]}');
$write($galleryRoot . '/vendor/vendor/gallery/plugin.json', '{"version":1,"protocol":1,"pamNative":{"minimum":"1.0.0","maximumExclusive":"9.0.0"},"ios":{"sourceDirs":["ios"],"frameworks":["Photos","CoreLocation"],"usageDescriptions":{"NSContactsUsageDescription":"Find friends"}}}');
$write($galleryRoot . '/vendor/vendor/gallery/ios/Gallery.swift', "public enum Gallery {}\n");
$galleryProject = Project::load($galleryRoot);
$assert($permissionsOf([], $galleryProject->plugins) === ['PAM_PERMISSION_PHOTOS'], 'a plugin that links Photos builds the photo library (PamPhotoAssetURI); CoreLocation alone builds no location prompt');
@mkdir($galleryRoot . '/ios-workspace/App', 0755, true);
copy(dirname(__DIR__, 4) . '/ios-host/App/Info.plist', $galleryRoot . '/ios-workspace/App/Info.plist');
$mergedInfo = null;
(new ReflectionMethod(AppleHost::class, 'mergeAppMetadata'))->invokeArgs(null, [$galleryProject, $galleryRoot . '/ios-workspace', &$mergedInfo]);
$assert($mergedInfo instanceof JsonObject && AppleHost::permissionConditions($mergedInfo, $galleryProject->plugins) === ['PAM_PERMISSION_CONTACTS', 'PAM_PERMISSION_MICROPHONE', 'PAM_PERMISSION_PHOTOS'], 'the merged Info.plist: app and plugin usage descriptions, plus Photos from the plugin');
$corePackage = (string) file_get_contents(dirname(__DIR__, 4) . '/ios/Package.swift');
$assert(preg_match('/^let pamPermissionConditions: \[String\] = \[(.*)\]$/m', $corePackage, $match) === 1 && $match[1] === '"' . implode('", "', $allPermissions) . '"', 'the PamNative package builds every permission by default');
$stagedPackage = $galleryRoot . '/Package.swift';
$write($stagedPackage, $corePackage);
AppleHost::writePermissionConditions($stagedPackage, ['PAM_PERMISSION_CAMERA', 'PAM_PERMISSION_PHOTOS']);
$staged = (string) file_get_contents($stagedPackage);
$assert(str_contains($staged, "\nlet pamPermissionConditions: [String] = [\"PAM_PERMISSION_CAMERA\", \"PAM_PERMISSION_PHOTOS\"]\n")
    && str_replace('let pamPermissionConditions: [String] = ["PAM_PERMISSION_CAMERA", "PAM_PERMISSION_PHOTOS"]', $match[0], $staged) === $corePackage, 'ios:prepare rewrites only the permission list of the staged package');
AppleHost::writePermissionConditions($stagedPackage, []);
$assert(str_contains((string) file_get_contents($stagedPackage), "\nlet pamPermissionConditions: [String] = []\n"), 'an app without usage descriptions builds no device permission');
$write($stagedPackage, str_replace($match[0], '', $corePackage));
try {
    AppleHost::writePermissionConditions($stagedPackage, []);
    $assert(false, 'a package without the permission list is refused');
} catch (Failure $failure) {
    $assert(str_contains($failure->getMessage(), 'must declare `pamPermissionConditions` once on one line'), 'a package without the permission list is refused');
}
$remove($galleryRoot);
putenv('PATH=' . $previousPath);
$remove($plutilBin);
$remove($optionsRoot);

// iOS: an enabled option is a Swift compilation condition of that plugin's
// target only, so opt-in code stays out of the binary of other apps (#734).
$assert(PluginPlans::swiftOptionCondition('conversation') === 'PAM_OPTION_CONVERSATION'
    && PluginPlans::swiftOptionCondition('backgroundPlayback') === 'PAM_OPTION_BACKGROUND_PLAYBACK'
    && PluginPlans::swiftOptionCondition('aBC') === 'PAM_OPTION_A_B_C' && PluginPlans::swiftOptionCondition('aBc') === 'PAM_OPTION_A_BC'
    && PluginPlans::swiftOptionCondition('http2Push') === 'PAM_OPTION_HTTP2_PUSH', 'option flags map one-to-one to Swift conditions');
$swiftOptions = static function (string $config) use ($optionsPlugin, $background, $write, $remove): string {
    $root = $optionsPlugin($background, $config, ['ios/Sources/Audio.swift' => "#if PAM_OPTION_BACKGROUND_PLAYBACK\nimport AVFoundation\n#endif\n"]);
    $manifest = json_decode((string) file_get_contents($root . '/vendor/vendor/audio/plugin.json'), true);
    $manifest['ios'] = ['sourceDirs' => ['ios/Sources']];
    $write($root . '/vendor/vendor/audio/plugin.json', json_encode($manifest));
    try {
        PluginPlans::writeIosPackage(Project::load($root), dirname(__DIR__, 4));
        return (string) file_get_contents($root . '/.pam-native/ios/PamNativePlugins/Package.swift');
    } finally {
        $remove($root);
    }
};
$offPackage = $swiftOptions('{}');
$assert(str_contains($offPackage, 'name: "PamPlugin0VendorAudio"') && !str_contains($offPackage, 'swiftSettings'), 'option off: the plugin target has no Swift condition');
$onPackage = $swiftOptions('{"audio":{"lockScreenOnly":true,"backgroundPlayback":true}}');
$assert(str_contains($onPackage, "path: \"Sources/PamPlugin0VendorAudio\",\n            swiftSettings: [.define(\"PAM_OPTION_BACKGROUND_PLAYBACK\"), .define(\"PAM_OPTION_LOCK_SCREEN_ONLY\")],\n        ),")
    && substr_count($onPackage, 'swiftSettings') === 1, 'options on: their conditions apply to the plugin target alone: ' . $onPackage);
// The host template declares no messaging capability (App Store 2.5.19,
// "hidden features"): a plugin option adds NSUserActivityTypes when an app needs it.
$hostInfo = (string) file_get_contents(dirname(__DIR__, 4) . '/ios-host/App/Info.plist');
$assert(str_contains($hostInfo, '<key>UILaunchScreen</key>') && !str_contains($hostInfo, 'NSUserActivityTypes') && !str_contains($hostInfo, 'Intent')
    && !str_contains($hostInfo, 'UIBackgroundModes'), 'the iOS host declares no intents and no background modes');


// build: the `Built` line comes after the cleanup that removes Gradle's own
// output, and names the dist/ copy with the digest of its .sha256 (board #129).
$root = $project('deliver', '{"version":1,"applicationId":"app.pam.deliver","name":"Deliver App","entry":"index.php","modules":[],"views":[]}');
$canonical = (string) realpath($root);
$gradleApk = $canonical . '/.pam-native/android/app/build/outputs/apk/debug/app-debug.apk';
$deliver = static function (string $from) use ($root, $canonical, $gradleApk, $write, $quiet): string {
    $write($gradleApk, 'apk bytes ' . $from);
    $directory = (string) getcwd();
    chdir($from);
    try {
        return $quiet(static fn () => AndroidBuild::deliver($root, static fn (): array => [
            'project' => Project::load($canonical), 'path' => $gradleApk, 'release' => false, 'installable' => true,
        ]));
    } finally {
        chdir($directory);
    }
};
$output = $deliver($canonical);
$lines = explode("\n", rtrim($output, "\n"));
$builtLine = (string) end($lines);
$matched = preg_match('/^Built (dist\/deliver-app-[^ ]+-android-debug\.apk) \(sha256 ([0-9a-f]{64})\)$/D', $builtLine, $built) === 1;
$assert($matched, "build ends with the dist/ APK and its digest:\n{$output}");
if ($matched) {
    $artifact = $canonical . '/' . $built[1];
    $assert(is_file($artifact) && file_get_contents($artifact) === 'apk bytes ' . $canonical, 'the Built path exists after the cleanup');
    $assert($built[2] === hash_file('sha256', $artifact)
        && file_get_contents($artifact . '.sha256') === $built[2] . '  ' . basename($artifact) . "\n", 'the Built digest is the one in the .sha256');
}
$assert(!file_exists($gradleApk) && !is_dir($canonical . '/.pam-native/android/app/build'), "Gradle's output is cleaned");
$assert(str_starts_with($output, 'Cleaned ') && count($lines) === 2 && !str_contains($output, '.pam-native'), "the only lines are Cleaned, then Built:\n{$output}");
// Outside the project, the path is absolute.
$outside = $temporary('deliver-outside');
$output = $deliver($outside);
$assert(str_ends_with(rtrim($output, "\n"), ')') && str_contains($output, "\nBuilt {$canonical}/dist/deliver-app-"), "Built is absolute from another directory:\n{$output}");
$remove($outside);
$remove($root);

// Android build helpers (stage 4.4).
$assert(AndroidBuild::humanBytes(0) === '0 B' && AndroidBuild::humanBytes(1023) === '1023 B' && AndroidBuild::humanBytes(1024) === '1.0 KiB'
    && AndroidBuild::humanBytes(1536) === '1.5 KiB' && AndroidBuild::humanBytes(5 * 1024 * 1024) === '5.0 MiB', 'human byte sizes');
// Board #285: the project's path reaches Gradle as a property that the app
// build reads at configuration time, so a `cp -a` copy does not reuse the
// original's configuration cache entry (Gradle fingerprints only the Gradle
// properties a build reads; an unread -P changes nothing).
$assert(AndroidBuild::gradleArguments([':app:assembleDebug', '--stacktrace'], '/work/app b')
    === [':app:assembleDebug', '--stacktrace', '-Ppam.projectRoot=/work/app b'], 'Gradle builds get the project path as pam.projectRoot');
$appGradle = (string) file_get_contents(dirname(__DIR__, 4) . '/android/app/build.gradle.kts');
$assert(preg_match('/val pamProjectRoot = providers\.gradleProperty\("pam\.projectRoot"\)\s*\n\s*\.orElse\(pamProperties\.getProperty\("projectRoot", ""\)\)/', $appGradle) === 1,
    'the app build reads pam.projectRoot at configuration time');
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
        // The app's own uncapped declarations win the merge over a plugin
        // library's maxSdkVersion (pam-native-bluetooth caps FINE at API 30);
        // plugin-only permissions and the CLI's own caps stay as they are.
        file_put_contents($manifest, $template);
        AndroidHost::syncPermissions(
            $manifest,
            ['android.permission.ACCESS_FINE_LOCATION', 'android.permission.BLUETOOTH', 'android.permission.BLUETOOTH_SCAN', 'android.permission.CAMERA', 'android.permission.RECORD_AUDIO'],
            ['android.permission.ACCESS_FINE_LOCATION', 'android.permission.BLUETOOTH', 'android.permission.CAMERA'],
        );
        $generated = (string) file_get_contents($manifest);
        $wins = static fn (string $permission): string => "    <uses-permission\n        android:name=\"{$permission}\"\n        tools:remove=\"android:maxSdkVersion\" />\n";
        $assert(substr_count($generated, $wins('android.permission.ACCESS_FINE_LOCATION')) === 1, 'the app FINE declaration removes a library maxSdkVersion');
        $assert(substr_count($generated, $wins('android.permission.CAMERA')) === 1 && !str_contains($generated, '<uses-permission android:name="android.permission.CAMERA" />'),
            'an app permission already in the template wins the merge too');
        $assert(str_contains($generated, '<uses-permission android:name="android.permission.BLUETOOTH_SCAN" />')
            && str_contains($generated, '<uses-permission android:name="android.permission.RECORD_AUDIO" />'), 'permissions the app does not declare merge as before');
        $assert(str_contains($generated, "android:name=\"android.permission.BLUETOOTH\"\n        android:maxSdkVersion=\"30\" />") && !str_contains($generated, $wins('android.permission.BLUETOOTH')),
            'a permission the CLI caps itself keeps its cap');
        $assert(substr_count($generated, 'android.permission.ACCESS_FINE_LOCATION"') === 1, 'FINE is declared once');
        $parsed = new DOMDocument();
        $assert($parsed->loadXML($generated) && $parsed->documentElement->lookupNamespaceURI('tools') === 'http://schemas.android.com/tools', 'the manifest stays well-formed with the tools namespace');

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
// (pam-native-notifications 0.2.0+). The plist adds it only with Firebase
// Messaging, which a plugin asks for (`ios.firebaseMessaging`, ADR 0034) and the
// app can still turn off. An option's entitlements reach only the apps that
// enable it. Linux has no plutil: the parity harness stand-in replaces it.
$pushRoot = $temporary('ios-push');
$write($pushRoot . '/bin/plutil', "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/parity_plutil.php') . " \"\$@\"\n");
chmod($pushRoot . '/bin/plutil', 0755);
$pushPath = (string) getenv('PATH');
putenv('PATH=' . $pushRoot . '/bin:' . $pushPath);
$plistXml = static fn (string $key, string $value): string => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<plist version=\"1.0\">\n<dict>\n\t<key>{$key}</key>\n\t<string>{$value}</string>\n</dict>\n</plist>\n";
$pushEntitlements = static function (bool $plugin, bool $plist, ?bool $messaging, bool $fcmPlugin = false, ?bool $signIn = null) use ($pushRoot, $project, $write, $remove, $plistXml): ?array {
    $manifest = ['version' => 1, 'applicationId' => 'app.pam.push', 'name' => 'Push', 'entry' => 'index.php'] + ($messaging === null ? [] : ['ios' => ['firebaseMessaging' => $messaging]])
        + ($signIn === null ? [] : ['plugins' => ['account' => ['signIn' => $signIn]]]);
    $root = $project('ios-push-app', (string) json_encode($manifest));
    $packages = [['name' => 'pushinbr/pam-native', 'version' => 'v' . Protocol::SDK_VERSION]];
    $descriptor = static fn (array $extra): string => (string) json_encode(['version' => 1, 'protocol' => 1, 'pamNative' => ['minimum' => '1.0.0', 'maximumExclusive' => '9.0.0']] + $extra, JSON_UNESCAPED_SLASHES);
    $plugins = [];
    if ($plugin) {
        $plugins['acme/push'] = $descriptor(['ios' => ['entitlements' => 'ios/Push.entitlements']]);
        $write($root . '/vendor/acme/push/ios/Push.entitlements', $plistXml('aps-environment', 'development'));
    }
    if ($fcmPlugin) {
        $plugins['acme/fcm'] = $descriptor(['android' => ['firebaseMessaging' => true], 'ios' => ['firebaseMessaging' => true]]);
    }
    if ($signIn !== null) {
        $plugins['acme/account'] = $descriptor(['options' => ['configKey' => 'account', 'flags' => ['signIn' => ['ios' => ['entitlements' => 'ios/signIn/App.entitlements']]]]]);
        $write($root . '/vendor/acme/account/ios/signIn/App.entitlements', $plistXml('com.apple.developer.applesignin', 'Default'));
    }
    foreach ($plugins as $name => $json) {
        $packages[] = ['name' => $name, 'version' => '1.0.0', 'install-path' => '../' . $name, 'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']]];
        $write($root . '/vendor/' . $name . '/pam-native.plugin.json', $json);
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
$assert($pushEntitlements(false, true, null) === null, 'GoogleService-Info.plist alone (Analytics, Remote Config) adds no push entitlement');
$assert($pushEntitlements(false, true, null, true) === $aps, 'a plugin asking for Firebase Messaging adds aps-environment with GoogleService-Info.plist');
$assert($pushEntitlements(false, false, null, true) === null, 'Firebase Messaging needs GoogleService-Info.plist');
$assert($pushEntitlements(false, true, false, true) === null, 'the app turns Firebase Messaging off over the plugin');
$assert($pushEntitlements(true, true, false, true) === $aps, 'firebaseMessaging false keeps a plugin aps-environment for raw APNs tokens');
$signInEntitlement = ['com.apple.developer.applesignin' => 'Default'];
$assert($pushEntitlements(false, false, null, false, false) === null, 'an option off adds none of its entitlements');
$assert($pushEntitlements(false, false, null, false, true) === $signInEntitlement, 'an option on merges its entitlements into the app');
$assert($pushEntitlements(true, false, null, false, true) === $aps + $signInEntitlement, 'option and plugin entitlements merge');
putenv('PATH=' . $pushPath);
$remove($pushRoot);
// Project::firebaseMessaging: each platform follows the plugins that ask for
// FCM there; only iOS has the app-level off switch. Android is read from the
// firebaseMessaging= line of pam-native.properties, the only thing Gradle sees.
$fcmProject = static function (array $android, array $ios, ?bool $appIos) use ($project, $write, $remove): array {
    $manifest = ['version' => 1, 'applicationId' => 'app.pam.fcm', 'name' => 'Fcm', 'entry' => 'index.php'] + ($appIos === null ? [] : ['ios' => ['firebaseMessaging' => $appIos]]);
    $root = $project('fcm-app', (string) json_encode($manifest));
    $descriptor = ['version' => 1, 'protocol' => 1, 'pamNative' => ['minimum' => '1.0.0', 'maximumExclusive' => '9.0.0']]
        + ($android === [] ? [] : ['android' => $android]) + ($ios === [] ? [] : ['ios' => $ios]);
    $write($root . '/vendor/acme/fcm/pam-native.plugin.json', (string) json_encode($descriptor, JSON_UNESCAPED_SLASHES));
    $write($root . '/vendor/composer/installed.json', (string) json_encode(['packages' => [
        ['name' => 'pushinbr/pam-native', 'version' => 'v' . Protocol::SDK_VERSION],
        ['name' => 'acme/fcm', 'version' => '1.0.0', 'install-path' => '../acme/fcm', 'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']]],
    ]], JSON_UNESCAPED_SLASHES));
    try {
        $loaded = Project::load($root);
        // The Gradle build sees only the properties line, not Project.
        $properties = AndroidHost::nativeProperties($loaded, '/native', '/runtime', 'arm64-v8a', '');
        $androidFcm = preg_match('/^firebaseMessaging=(true|false)$/m', $properties, $match) === 1 ? $match[1] === 'true' : null;

        return [$androidFcm, $loaded->firebaseMessaging('ios')];
    } finally {
        $remove($root);
    }
};
$assert($fcmProject(['minSdk' => 24], [], null) === [false, false], 'a plugin that does not ask for FCM leaves it off');
$assert($fcmProject(['firebaseMessaging' => true], [], null) === [true, false], 'android.firebaseMessaging asks only for Android FCM');
$assert($fcmProject(['firebaseMessaging' => true], ['firebaseMessaging' => true], null) === [true, true], 'a plugin asks for FCM on both platforms');
$assert($fcmProject(['firebaseMessaging' => true], ['firebaseMessaging' => true], false) === [true, false], 'ios.firebaseMessaging false in the app wins on iOS');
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
// `pam dev` when another program holds the device port on the host (39100-
// 39899 lies inside the Linux ephemeral range): dev:serve against a fake adb
// listens on a port the OS picks and maps the device port to it; a port set
// through PAM_NATIVE_ANDROID_DEV_PORT, or a session without adb, keeps the
// error.
$portRoot = $temporary('dev-port');
mkdir($portRoot . '/app/vendor/composer', 0755, true);
mkdir($portRoot . '/bin');
file_put_contents($portRoot . '/app/pam-native.json', json_encode(['version' => 1, 'applicationId' => 'dev.pam.portfallback', 'name' => 'Port fallback',
    'entry' => 'index.php', 'runtime' => ['php' => '8.5', 'channel' => 'stable'], 'android' => ['minSdk' => 26, 'targetSdk' => 36], 'modules' => [], 'views' => []]));
file_put_contents($portRoot . '/app/index.php', "<?php\n");
file_put_contents($portRoot . '/app/vendor/autoload.php', "<?php\n");
file_put_contents($portRoot . '/app/vendor/composer/installed.json', '{"packages": []}');
// A stateful adb: `reverse --no-rebind` adds to a file that `reverse --list` prints.
file_put_contents($portRoot . '/bin/adb', "#!/bin/sh\necho \"\$*\" >> '{$portRoot}/adb.log'\ncase \"\$*\" in\n"
    . "  *'reverse --list'*) cat '{$portRoot}/reverses' 2>/dev/null ;;\n"
    . "  *'reverse --no-rebind'*) echo \"\$2 \$5 \$6\" >> '{$portRoot}/reverses' ;;\n"
    . "  *'reverse --remove'*) grep -v \" \$5 \" '{$portRoot}/reverses' > '{$portRoot}/reverses.new'; mv '{$portRoot}/reverses.new' '{$portRoot}/reverses' ;;\nesac\n");
chmod($portRoot . '/bin/adb', 0755);
$portDevice = AndroidDevAdb::devicePort('dev.pam.portfallback.debug');
$occupier = @stream_socket_server('tcp://127.0.0.1:' . $portDevice, $errno, $message);
$assert(is_resource($occupier), "the test occupies device port {$portDevice}: {$message}");
// Runs dev:serve until it is ready (or exits); returns [exit status or null, output].
$serve = static function (array $environment, ?Closure $whileReady = null) use ($portRoot): array {
    $environment += ['PATH' => $portRoot . '/bin:' . getenv('PATH'), 'HOME' => (string) getenv('HOME'), 'ANDROID_SERIAL' => 'S'];
    $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/pam-native', 'dev:serve', $portRoot . '/app'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
    $output = '';
    $deadline = microtime(true) + 60;
    while (microtime(true) < $deadline && !str_contains($output, 'sync: indexed') && ($line = fgets($pipes[1])) !== false) {
        $output .= $line;
    }
    if (str_contains($output, 'sync: indexed')) {
        $whileReady?->__invoke($output);
        proc_terminate($process);
    } else {
        $output .= stream_get_contents($pipes[1]);
    }
    fclose($pipes[1]);
    $status = proc_close($process);
    $exit = str_contains($output, 'sync: indexed') ? null : $status;

    return [$exit, $output];
};
$fallbackStatus = null;
[$exit, $output] = $serve([], static function (string $output) use (&$fallbackStatus): void {
    if (preg_match('/listening on 127\.0\.0\.1:(\d+) /', $output, $match) === 1) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $match[1], $errno, $error, 5);
        if (is_resource($socket)) {
            fwrite($socket, "GET /status HTTP/1.1\r\n\r\n");
            $fallbackStatus = strtok((string) stream_get_contents($socket), "\r\n");
            fclose($socket);
        }
    }
});
$fallbackPort = preg_match('/listening on 127\.0\.0\.1:(\d+) \(device port ' . $portDevice . ' /', $output, $match) === 1 ? (int) $match[1] : 0;
$assert($exit === null && $fallbackPort !== 0 && $fallbackPort !== $portDevice
    && str_contains($output, 'host port ' . $portDevice . ' is taken by another program; using ' . $fallbackPort), "a busy device port falls back to a port the OS picks:\n" . $output);
$assert($fallbackStatus === 'HTTP/1.1 200 OK', 'the session serves on the port it reports');
$assert(str_contains((string) @file_get_contents($portRoot . '/adb.log'), '-s S reverse --no-rebind tcp:' . $portDevice . ' tcp:' . $fallbackPort . "\n"),
    "adb reverse maps the device port to the fallback port:\n" . @file_get_contents($portRoot . '/adb.log'));
// The teardown watcher removes the mapping once dev:serve ends.
for ($wait = 0; $wait < 100 && trim((string) @file_get_contents($portRoot . '/reverses')) !== ''; $wait++) {
    usleep(100_000);
}
$assert(trim((string) @file_get_contents($portRoot . '/reverses')) === '', 'the teardown removes the fallback mapping');
[$exit, $output] = $serve(['PAM_NATIVE_ANDROID_DEV_PORT' => (string) $portDevice]);
$assert($exit === 1 && str_contains($output, 'cannot bind hot reload server on 127.0.0.1:' . $portDevice . ': Address already in use')
    && str_contains($output, 'PAM_NATIVE_ANDROID_DEV_PORT=' . $portDevice . ' is taken by another program') && !str_contains($output, 'another `pam dev`'),
    "a busy port set through PAM_NATIVE_ANDROID_DEV_PORT is never replaced:\n" . $output);
[$exit, $output] = $serve(['PAM_NATIVE_DEV_NO_ADB' => '1']);
$assert($exit === 1 && str_contains($output, 'cannot bind hot reload server on 127.0.0.1:' . $portDevice . ': Address already in use')
    && str_contains($output, 'without adb the device reaches only this port'), "without adb nothing maps a fallback port:\n" . $output);
fclose($occupier);
$remove($portRoot);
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
$assert(Release::parse([]) === ['project' => '.', 'platform' => PHP_OS_FAMILY === 'Darwin' ? 'all' : 'android', 'check' => false] && Release::parse(['app', '--platform', 'ios'])['platform'] === 'ios', 'release options');
$assert($fails(static fn () => Release::parse(['--platform'])) === '--platform requires android, ios, or all' && $fails(static fn () => Release::parse(['-x'])) === 'unknown release option -x'
    && $fails(static fn () => Release::parse(['a', 'b'])) === 'release accepts at most one project directory', 'release option errors');

// release_check_runs_the_gates_without_packaging: `pam release --check` hands
// `--check` to the package that owns `release`; it used to stop with
// "unknown release option --check" in every PAM Native project.
$assert(Release::parse(['--check']) === ['project' => '.', 'platform' => PHP_OS_FAMILY === 'Darwin' ? 'all' : 'android', 'check' => true]
    && Release::parse(['app', '--platform', 'android', '--check']) === ['project' => 'app', 'platform' => 'android', 'check' => true], 'release --check');
$assert($fails(static fn () => Release::certify(['project' => '.', 'platform' => 'android', 'check' => true])) === 'unknown certify option --check', 'certify rejects --check');

// format_without_paths_checks_the_project_sources: `pam format` and `pam lint`
// call an overriding package formatter with the user's arguments only, so
// `pam-native-format --check` without a path must find the sources itself,
// in the order of `Quality::defaultSources()` in push-in/pam.
require_once dirname(__DIR__, 2) . '/src/Tooling/FormatSources.php';
$sources = $temporary('format-sources');
mkdir($sources . '/src');
mkdir($sources . '/tests');
mkdir($sources . '/vendor/acme/lib', 0755, true);
$write($sources . '/composer.json', json_encode([
    'autoload' => ['psr-4' => ['App\\' => 'src/', 'Gone\\' => 'missing/', 'Vendor\\' => 'vendor/acme/lib', 'Out\\' => '../outside']],
    'autoload-dev' => ['psr-4' => ['Tests\\' => ['tests', 'src']]],
]));
$assert(Pam\Native\Tooling\FormatSources::forProject($sources) === ['src', 'tests'], 'format sources: existing PSR-4 directories, without vendor, missing or outside paths');
$write($sources . '/pam.json', json_encode(['sources' => ['ui/', '/etc', 'a/../b', 7, 'ui']]));
$assert(Pam\Native\Tooling\FormatSources::forProject($sources) === ['ui'], 'format sources: pam.json sources win, relative paths only');
$write($sources . '/pam.json', json_encode(['sources' => []]));
unlink($sources . '/composer.json');
$assert(Pam\Native\Tooling\FormatSources::forProject($sources) === ['src'], 'format sources: src/ when nothing is declared');
$remove($sources . '/src');
$remove($sources . '/tests');
$assert(Pam\Native\Tooling\FormatSources::forProject($sources) === [], 'format sources: none');
$remove($sources);

$formatter = dirname(__DIR__, 2) . '/bin/pam-native-format';
$runFormatter = static function (string $directory, string ...$arguments) use ($formatter): array {
    $process = proc_open([PHP_BINARY, $formatter, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
    $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

    return [proc_close($process), $output];
};
$unformatted = "<?php\ndeclare(strict_types=1);\nfinal class Hello {}\n?>\n<template language=\"2\"><Column   class=\"card\"><Text>Hi</Text></Column></template>\n";
$app = $temporary('format-app');
$write($app . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));
$write($app . '/src/Hello.pam', $unformatted);
$write($app . '/vendor/acme/ui/src/Theirs.pam', $unformatted);
[$status, $output] = $runFormatter($app, '--check');
$assert($status === 1 && str_contains($output, 'Needs formatting: src/Hello.pam') && !str_contains($output, 'Usage'), 'pam-native-format --check without paths checks src/ and fails on an unformatted component');
[$status, $output] = $runFormatter($app);
[$checkStatus, $checkOutput] = $runFormatter($app, '--check');
$assert($status === 0 && str_contains($output, 'Formatted: src/Hello.pam') && $checkStatus === 0 && str_contains($checkOutput, 'PAM components checked: 1; changed: 0.'), 'pam-native-format without paths formats the project sources');
$assert(file_get_contents($app . '/vendor/acme/ui/src/Theirs.pam') === $unformatted, 'pam-native-format without paths leaves vendor alone');
$write($app . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => '']]]));
[$status, $output] = $runFormatter($app);
$assert($status === 0 && str_contains($output, 'PAM components checked: 1;') && file_get_contents($app . '/vendor/acme/ui/src/Theirs.pam') === $unformatted, 'a PSR-4 path at the project root skips vendor');
$remove($app . '/src');
$remove($app . '/vendor');
unlink($app . '/composer.json');
[$status, $output] = $runFormatter($app, '--check');
$assert($status === 0 && str_contains($output, 'PAM components checked: 0; changed: 0.'), 'pam-native-format --check passes in a project without sources');
[$status, $output] = $runFormatter($app, '--check', 'missing');
$assert($status === 2 && str_contains($output, 'Path does not exist: missing'), 'explicit paths are still checked as given');
$remove($app);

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

// 16 KB page size (PageAlignment): the four examples of "Check the RELRO
// security flag" (developer.android.com/guide/practices/page-sizes), the old
// LLD layout of androidx.datastore 1.1.7, and 4 KB LOAD alignment.
$pageLoad = 1;
$pageRelro = 0x6474E552;
$pageCases = [
    'doc example 1: RELRO shares its LOAD with .data' => [[[$pageLoad, 5, 0x0, 0xcfaf0, 0x4000], [$pageLoad, 6, 0xdfaf0, 0x4510, 0x4000], [$pageRelro, 4, 0xdfaf0, 0x1510, 1]], PageAlignment::FAIL],
    'doc example 2: RELRO ends on a 16 KB boundary' => [[[$pageLoad, 5, 0x0, 0xcfaf0, 0x4000], [$pageLoad, 6, 0xdfaf0, 0x3510, 0x4000], [$pageRelro, 4, 0xdfaf0, 0x510, 1]], PageAlignment::OK],
    'doc example 3: no GNU_RELRO' => [[[$pageLoad, 5, 0x0, 0x680, 0x4000], [$pageLoad, 6, 0x4680, 0x1d8, 0x4000]], PageAlignment::OK],
    'doc example 4: RELRO fills its LOAD' => [[[$pageLoad, 5, 0x0, 0x680, 0x4000], [$pageLoad, 6, 0x4680, 0x980, 0x4000], [$pageRelro, 4, 0x4680, 0x980, 1]], PageAlignment::OK],
    'old LLD: RELRO past its LOAD, .bss on the next 16 KB page' => [[[$pageLoad, 5, 0x0, 0x11c0, 0x4000], [$pageLoad, 6, 0x51c0, 0x268, 0x4000], [$pageLoad, 6, 0x9428, 0x1, 0x4000], [$pageRelro, 4, 0x51c0, 0xe40, 1]], PageAlignment::WARN],
    'old LLD: writable LOAD inside the protected page' => [[[$pageLoad, 5, 0x0, 0x11c0, 0x4000], [$pageLoad, 6, 0x51c0, 0x268, 0x4000], [$pageLoad, 6, 0x7010, 0x20, 0x4000], [$pageRelro, 4, 0x51c0, 0xe40, 1]], PageAlignment::FAIL],
    'LOAD aligned to 4 KB' => [[[$pageLoad, 5, 0x0, 0x680, 0x1000], [$pageLoad, 6, 0x1680, 0x1d8, 0x1000]], PageAlignment::FAIL],
];
foreach ($pageCases as $name => [$segments, $expected]) {
    $verdict = PageAlignment::analyse(unit_elf64($segments));
    $assert(($verdict['status'] ?? null) === $expected && ($verdict['is64'] ?? null) === true, "16 KB page size, {$name}: " . json_encode($verdict));
}
$assert(str_contains((string) (PageAlignment::analyse(unit_elf64($pageCases['LOAD aligned to 4 KB'][0]))['note'] ?? ''), 'LOAD alignment 4 KB (below 16 KB)'), '16 KB page size names the LOAD alignment');
$assert(str_contains((string) (PageAlignment::analyse(unit_elf64($pageCases['old LLD: writable LOAD inside the protected page'][0]))['note'] ?? ''), 'writable data at 0x7010-0x7030 becomes read-only up to 0x8000'), '16 KB page size names the writable range');
$assert(PageAlignment::analyse("\x7fELF") === null && PageAlignment::analyse(str_repeat("\0", 64)) === null, '16 KB page size: not an ELF image');
$assert(PageAlignment::analyse(substr(unit_elf64($pageCases['doc example 3: no GNU_RELRO'][0]), 0, 100)) === null, '16 KB page size: truncated program headers');
$assert((PageAlignment::analyse(unit_elf32([[$pageLoad, 5, 0x0, 0x680, 0x1000]]))['is64'] ?? null) === false, '16 KB page size reads ELF32');
// No library maps at or above 2^63: a u64 there reads as a negative int, and
// a segment ending past PHP_INT_MAX made the sums floats (a TypeError in
// intdiv(), a wrong verdict with a warning). Such headers fail, quietly.
foreach ([
    'RELRO ending just below PHP_INT_MAX' => [[$pageLoad, 6, 0x7fffffffffff0000, 0x8000, 0x4000], [$pageRelro, 4, 0x7fffffffffff0000, 0xfff0, 1]],
    'RELRO ending past 2^63' => [[$pageLoad, 6, 0x7fffffffffff0000, 0x10000, 0x4000], [$pageRelro, 4, 0x7fffffffffff0000, 0x10010, 1]],
    'LOAD at 2^63' => [[$pageLoad, 6, PHP_INT_MIN, 0x8000, 0x4000], [$pageRelro, 4, PHP_INT_MIN, 0x2010, 1]],
    'LOAD alignment of 2^63' => [[$pageLoad, 5, 0x0, 0x680, PHP_INT_MIN]],
] as $name => $segments) {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });
    try {
        $verdict = PageAlignment::analyse(unit_elf64($segments));
    } catch (Throwable $error) {
        $verdict = $error::class . ': ' . $error->getMessage();
    } finally {
        restore_error_handler();
    }
    $assert(
        is_array($verdict) && $verdict['status'] === PageAlignment::FAIL && str_contains($verdict['note'], 'malformed program headers') && $warnings === [],
        "16 KB page size, {$name}: " . json_encode([$verdict, $warnings]),
    );
}

$pageRoot = $temporary('page-size');
$good = unit_elf64($pageCases['doc example 4: RELRO fills its LOAD'][0]);
$fourKb = unit_elf64($pageCases['LOAD aligned to 4 KB'][0]);
$warned = unit_elf64($pageCases['old LLD: RELRO past its LOAD, .bss on the next 16 KB page'][0]);
$write($pageRoot . '/good.apk', unit_zip([
    ['AndroidManifest.xml', 'manifest', 8, 0],
    ['lib/arm64-v8a/libpam.so', $good, 0, 0x4000],
    ['lib/x86_64/libpam.so', $good . str_repeat("\0", 70000), 8, 0],
    ['lib/x86_64/libdatastore.so', $warned, 0, 0x4000],
    ['lib/armeabi-v7a/libpam.so', $fourKb, 0, 0x1000],
    ['assets/lib/x86_64/libasset.so', $fourKb, 0, 0],
]));
$reports = PageAlignment::inspect($pageRoot . '/good.apk');
$byLibrary = array_column($reports, null, 'library');
$assert(array_keys($byLibrary) === ['lib/arm64-v8a/libpam.so', 'lib/armeabi-v7a/libpam.so', 'lib/x86_64/libdatastore.so', 'lib/x86_64/libpam.so'], '16 KB page size lists only lib/<abi>/*.so: ' . implode(', ', array_keys($byLibrary)));
$assert(($byLibrary['lib/arm64-v8a/libpam.so']['status'] ?? null) === PageAlignment::OK && ($byLibrary['lib/x86_64/libpam.so']['status'] ?? null) === PageAlignment::OK, '16 KB page size: aligned stored and compressed libraries pass');
$assert(($byLibrary['lib/x86_64/libdatastore.so']['status'] ?? null) === PageAlignment::WARN, '16 KB page size: the RELRO checklist warning');
$assert(($byLibrary['lib/armeabi-v7a/libpam.so']['status'] ?? null) === PageAlignment::OK
    && str_contains((string) ($byLibrary['lib/armeabi-v7a/libpam.so']['note'] ?? ''), '32-bit ABI, 4 KB pages; as 64-bit: fail'), '16 KB page size: 32-bit ABIs never fail');
$output = $quiet(static function () use ($pageRoot, &$failuresFound): void {
    $failuresFound = PageAlignment::check($pageRoot . '/good.apk');
});
$assert($failuresFound === [] && str_contains($output, 'good.apk: 4 native libraries, 0 failing, 1 with a RELRO warning')
    && str_contains($output, '16 KB page size: lib/x86_64/libdatastore.so warn (') && !str_contains($output, 'libpam.so'), '16 KB page size summary: ' . $output);

$write($pageRoot . '/bad.apk', unit_zip([
    ['AndroidManifest.xml', 'manifest', 8, 0],
    ['lib/arm64-v8a/libpam.so', $good, 0, 0],
    ['lib/x86_64/libold.so', $fourKb, 0, 0x4000],
]));
$output = $quiet(static function () use ($pageRoot, &$failuresFound): void {
    $failuresFound = PageAlignment::check($pageRoot . '/bad.apk');
});
$assert(count($failuresFound) === 2 && str_contains($failuresFound[0], 'lib/arm64-v8a/libpam.so: ') && str_contains($failuresFound[0], 'not on a 16 KB boundary (zipalign -P 16)')
    && str_contains($failuresFound[1], 'lib/x86_64/libold.so: LOAD alignment 4 KB (below 16 KB)'), '16 KB page size failures: ' . json_encode($failuresFound));
$message = '';
$quiet(static function () use ($pageRoot, $fails, &$message): void {
    $message = (string) $fails(static fn () => AndroidBuild::verifyPageAlignment($pageRoot . '/bad.apk', true));
});
$assert(str_contains($message, 'bad.apk has 2 native libraries that 16 KB page-size devices cannot load')
    && str_contains($message, 'NDK r28 or later') && str_contains($message, 'lib/x86_64/libold.so'), 'a release with a 4 KB library stops: ' . $message);
$output = $quiet(static fn () => AndroidBuild::verifyPageAlignment($pageRoot . '/bad.apk', false));
$assert(str_contains($output, 'warning: ') && str_contains($output, 'bad.apk has 2 native libraries'), 'a debug build only warns');
$passed = false;
$quiet(static function () use ($pageRoot, $fails, &$passed): void {
    $passed = $fails(static fn () => AndroidBuild::verifyPageAlignment($pageRoot . '/good.apk', true)) === null;
});
$assert($passed, 'a 16 KB release passes');

// App Bundle: Play aligns the zip when it builds the APKs, so only ELF
// segments count; libraries live under <module>/lib/<abi>/.
$write($pageRoot . '/app.aab', unit_zip([
    ['BundleConfig.pb', 'config', 8, 0],
    ['base/lib/arm64-v8a/libpam.so', $good, 0, 0],
    ['base/lib/x86_64/libold.so', $fourKb, 8, 0],
    ['base/assets/lib/x86_64/libasset.so', $fourKb, 0, 0],
]));
$byLibrary = array_column(PageAlignment::inspect($pageRoot . '/app.aab'), null, 'library');
$assert(array_keys($byLibrary) === ['base/lib/arm64-v8a/libpam.so', 'base/lib/x86_64/libold.so']
    && ($byLibrary['base/lib/arm64-v8a/libpam.so']['status'] ?? null) === PageAlignment::OK
    && ($byLibrary['base/lib/x86_64/libold.so']['status'] ?? null) === PageAlignment::FAIL, '16 KB page size of an App Bundle: ' . json_encode($byLibrary));

$write($pageRoot . '/libold.so', $fourKb);
$write($pageRoot . '/lib32.so', unit_elf32([[$pageLoad, 5, 0x0, 0x680, 0x1000]]));
$output = $quiet(static function () use ($pageRoot, &$pageStatus): void {
    $pageStatus = AndroidBuild::pageSize([$pageRoot . '/good.apk', $pageRoot . '/lib32.so', $pageRoot . '/libold.so']);
});
$assert($pageStatus === 1 && str_contains($output, '16 KB page size: lib/arm64-v8a/libpam.so ok (LOAD alignment 16 KB; RELRO fills its LOAD (ends at 0x5000))')
    && str_contains($output, '16 KB page size: lib32.so ok (32-bit ABI, 4 KB pages') && str_contains($output, 'libold.so has 1 native library that 16 KB'), 'android:page-size: ' . $output);
$output = $quiet(static function () use ($pageRoot, &$pageStatus): void {
    $pageStatus = AndroidBuild::pageSize([$pageRoot . '/good.apk']);
});
$assert($pageStatus === 0, 'android:page-size exits 0 for a 16 KB archive');
$assert($fails(static fn () => AndroidBuild::pageSize([])) === 'android:page-size requires an APK, an App Bundle or a .so', 'android:page-size needs a file');
$write($pageRoot . '/notes.txt', 'not a zip');
$assert(str_contains((string) $fails(static fn () => PageAlignment::inspect($pageRoot . '/notes.txt')), 'notes.txt is not a zip archive (APK or App Bundle)'), '16 KB page size rejects other files');
$assert(str_contains((string) $fails(static fn () => PageAlignment::inspect($pageRoot . '/missing.apk')), 'missing.apk: no such file'), '16 KB page size: missing file');
$output = $quiet(static fn () => AndroidBuild::verifyPageAlignment($pageRoot . '/notes.txt', false));
$assert(str_contains($output, 'warning: 16 KB page size not checked: ') && str_contains($output, 'notes.txt is not a zip archive'), 'a debug build warns when the check cannot read its APK: ' . $output);
$assert(str_contains((string) $fails(static fn () => AndroidBuild::verifyPageAlignment($pageRoot . '/notes.txt', true)), 'notes.txt is not a zip archive'), 'a release stops when the check cannot read its APK');

// android:page-size reads archives from anywhere: an entry name cannot drive
// the terminal (C0, DEL and C1 controls are escaped, invalid UTF-8 replaced).
$write($pageRoot . '/names.apk', unit_zip([
    ['lib/x86_64/lib' . "\x1b[2K\r" . 'ok' . "\xc2\x9b" . '.so', $fourKb, 0, 0x4000],
    ['lib/arm64-v8a/lib' . "\xff" . '.so', $good, 0, 0x4000],
]));
$output = $quiet(static function () use ($pageRoot, &$failuresFound): void {
    $failuresFound = PageAlignment::check($pageRoot . '/names.apk', true);
});
$assert(!str_contains($output, "\x1b") && !str_contains($output, "\r") && !str_contains($output, "\xc2\x9b") && preg_match('//u', $output) === 1
    && str_contains($output, '16 KB page size: lib/x86_64/lib\u{1b}[2K\u{d}ok\u{9b}.so fail (') && str_contains($output, "16 KB page size: lib/arm64-v8a/lib\u{fffd}.so ok (")
    && count($failuresFound) === 1 && str_starts_with($failuresFound[0], 'lib/x86_64/lib\u{1b}[2K\u{d}ok\u{9b}.so: '), '16 KB page size escapes entry names: ' . json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE));
$write($pageRoot . '/method.apk', unit_zip([['lib/x86_64/lib' . "\x1b[1m" . '.so', $good, 12, 0]]));
$message = (string) $fails(static fn () => PageAlignment::inspect($pageRoot . '/method.apk'));
$assert(str_contains($message, 'lib/x86_64/lib\u{1b}[1m.so uses zip compression method 12') && !str_contains($message, "\x1b"), '16 KB page size escapes entry names in errors: ' . json_encode($message));
$write($pageRoot . '/numeric.apk', unit_zip([['0', 'zero', 8, 0], ['lib/arm64-v8a/libpam.so', $good, 0, 0x4000]]));
try {
    $names = array_column(PageAlignment::inspect($pageRoot . '/numeric.apk'), 'library');
} catch (Throwable $error) {
    $names = [$error::class . ': ' . $error->getMessage()];
}
$assert($names === ['lib/arm64-v8a/libpam.so'], '16 KB page size reads archives with numeric entry names: ' . implode(', ', $names));

// The zip directory promises more compressed bytes than the archive holds
// (directory first, the entry last, cut inside a stored deflate block): the
// check stops at the end of the file. The time limit turns a regression into
// a failure instead of a hang.
$cut = 'lib/x86_64/libcut.so';
$stored = "\x00\xff\xff\x00\x00" . '0123456789';
$directory = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, 0, 0, 0, 0x7fffffff, 0x7fffffff, strlen($cut), 0, 0, 0, 0, 0, 46 + strlen($cut) + 22) . $cut;
$write($pageRoot . '/cut.apk', $directory . pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($directory), 0, 0)
    . pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, 0, 0, 0, strlen($stored), 0, strlen($cut), 0) . $cut . $stored);
set_time_limit(20);
$message = (string) $fails(static fn () => PageAlignment::inspect($pageRoot . '/cut.apk'));
set_time_limit(0);
$assert(str_contains($message, 'lib/x86_64/libcut.so is truncated (the zip directory promises 2147483647 compressed bytes, the archive ends after 15)'), '16 KB page size stops at the end of a truncated entry: ' . $message);

// A compressed library is inflated in small steps up to its program headers:
// an entry that expands about 1000:1 costs a few MB, not its full size.
$padded = $good . str_repeat("\0", 24 << 20);
$write($pageRoot . '/inflate.apk', unit_zip([['lib/arm64-v8a/libpadded.so', $padded, 8, 0]]));
unset($padded);
memory_reset_peak_usage();
$baseline = memory_get_usage();
$reports = PageAlignment::inspect($pageRoot . '/inflate.apk');
$peak = memory_get_peak_usage() - $baseline;
$assert(($reports[0]['status'] ?? null) === PageAlignment::OK && $peak < (16 << 20), '16 KB page size inflates only up to the program headers: ' . $peak . ' bytes at peak');
$remove($pageRoot);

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

// release_bundles_leave_the_require_dev_packages_out (#195): a real Composer
// install from local path repositories, staged for release and for debug.
$devRoot = $temporary('dev-packages');
try {
    $packages = $devRoot . '/packages';
    $write($packages . '/lib/composer.json', json_encode(['name' => 'acme/lib', 'version' => '1.0.0', 'description' => 'A runtime library.',
        'bin' => ['bin/lib-tool'], 'extra' => ['acme' => ['channel' => 'stable']],
        'autoload' => ['psr-4' => ['Acme\\Lib\\' => 'src/']]]));
    $write($packages . '/lib/bin/lib-tool', "#!/usr/bin/env php\n<?php\n");
    $write($packages . '/lib/src/Thing.php', "<?php\nnamespace Acme\\Lib;\nfinal class Thing {}\n");
    $write($packages . '/devtool/composer.json', json_encode(['name' => 'acme/devtool', 'version' => '1.0.0', 'bin' => ['bin/devtool'],
        'autoload' => ['psr-4' => ['Acme\\DevTool\\' => 'src/']]]));
    $write($packages . '/devtool/src/Tool.php', "<?php\nnamespace Acme\\DevTool;\nfinal class Tool {}\n");
    // A PAM Native package (extra.pam-native), laid out as the SDK on Packagist: a nested package manifest beside its sources.
    $widgetsComposer = ['name' => 'pam-community/widgets', 'version' => '1.0.0', 'description' => 'PAM Native widgets.',
        'extra' => ['pam' => ['commands' => ['widgets' => ['bin' => 'bin/widgets', 'description' => 'A pam CLI command']]],
            'pam-native' => ['protocol' => 1]],
        'autoload' => ['psr-4' => ['Community\\Widgets\\' => 'packages/native/src/']]];
    $write($packages . '/widgets/composer.json', json_encode($widgetsComposer, JSON_UNESCAPED_SLASHES));
    $write($packages . '/widgets/packages/native/composer.json', json_encode(['name' => 'pam-community/widgets', 'scripts' => ['test' => 'phpunit']]));
    $write($packages . '/widgets/bin/widgets', "#!/usr/bin/env php\n<?php\n");
    $write($packages . '/widgets/packages/native/src/Widget.php', "<?php\nnamespace Community\\Widgets;\nfinal class Widget {}\n");
    $write($packages . '/devtool/bin/devtool', "#!/usr/bin/env php\n<?php\n");
    $app = $project('dev-packages-app', '{"version":1,"applicationId":"app.pam.devpackages","name":"DevPackages","entry":"index.php"}');
    $write($app . '/composer.json', json_encode([
        'name' => 'acme/app',
        'version' => '1.0.0',
        'repositories' => [['packagist.org' => false], ['type' => 'path', 'url' => $packages . '/*', 'options' => ['symlink' => false]]],
        'require' => ['acme/lib' => '1.0.0', 'pam-community/widgets' => '1.0.0'],
        'require-dev' => ['acme/devtool' => '1.0.0'],
        'autoload' => ['psr-4' => ['App\\' => 'src/']],
        'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']],
    ], JSON_UNESCAPED_SLASHES));
    $write($app . '/src/Main.php', "<?php\nnamespace App;\nfinal class Main {}\n");
    $write($app . '/tests/MainTest.php', "<?php\nnamespace App\\Tests;\nfinal class MainTest {}\n");
    // A suite only PHPUnit names (no autoload-dev), as in the pam init native template.
    $write($app . '/integration/FlowTest.php', "<?php\nfinal class FlowTest {}\n");
    // The agent guides pam init writes at the root, and a docs/ guide of the app that stays.
    $write($app . '/AGENTS.md', "# Agent guide\n");
    $write($app . '/CLAUDE.md', "@AGENTS.md\n");
    $write($app . '/docs/AGENTS.md', "# App notes\n");
    $write($app . '/phpunit.xml', '<phpunit><testsuites><testsuite name="app"><directory>tests</directory>'
        . '<directory>./integration/</directory><directory>src</directory><directory>../outside</directory></testsuite></testsuites></phpunit>');
    $composer = Tools::commandExists('composer') ? ['composer'] : (Tools::commandExists('pam') ? ['pam', 'composer'] : null);
    $assert($composer !== null, 'composer or pam is on the PATH for the release bundle checks');
    if ($composer !== null) {
        $installed = Process::status($composer[0], [...array_slice($composer, 1), 'install', '--no-interaction', '--no-progress', '--quiet'], true, $app);
        $assert($installed === 0, 'composer installs the fixture app (' . (is_int($installed) ? 'exit ' . $installed : $installed) . ')');
        // The SDK as the Packagist package lays it out: CLI launchers beside the PHP SDK.
        $write($app . '/vendor/pushinbr/pam-native/packages/native/bin/pam-native', "#!/usr/bin/env php\n<?php\n");
        $write($app . '/vendor/pushinbr/pam-native/packages/native/src/Sdk.php', "<?php\n");
        $vendorDigest = Bundle::directoryDigest($app . '/vendor');
        $assert(DevPackages::exclusions($app) === ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml', 'composer.lock', 'AGENTS.md', 'CLAUDE.md', 'vendor/bin',
            'vendor/pushinbr/pam-native/packages/native/resources', 'vendor/pushinbr/pam-native/resources', 'tests', 'integration', 'vendor/acme/devtool'],
            'the dev package, the bin proxies, the lock file, the agent guides, the PHPUnit configuration and its test suites are excluded ('
            . implode(', ', DevPackages::exclusions($app)) . ')');
        $loaded = Project::load($app);
        $classes = static function (string $bundle): string {
            $probe = 'require $argv[1] . "/vendor/autoload.php"; foreach (["Acme\\\\Lib\\\\Thing", "App\\\\Main", "Acme\\\\DevTool\\\\Tool", "App\\\\Tests\\\\MainTest"] as $class) '
                . '{ echo class_exists($class) ? 1 : 0; }';
            return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($probe) . ' ' . escapeshellarg($bundle));
        };
        // `pam composer` resolves its command through the SDK launchers of a PAM Native
        // project (PAM-E005 without them): the staged copy must still have them while
        // the release autoloader is written.
        $guard = $devRoot . '/composer-needs-launchers';
        $write($guard, "#!/bin/sh\n[ -f vendor/pushinbr/pam-native/packages/native/bin/pam-native ] "
            . "|| { echo 'SDK launcher missing during the dump' >&2; exit 70; }\nexec "
            . implode(' ', array_map('escapeshellarg', $composer)) . " \"\$@\"\n");
        chmod($guard, 0755);
        $previousComposer = getenv('PAM_NATIVE_COMPOSER');
        putenv('PAM_NATIVE_COMPOSER=' . $guard);
        try {
            Bundle::$releaseStaging = true;
            Bundle::stageAt($loaded, $devRoot . '/release', false);
        } finally {
            Bundle::$releaseStaging = false;
            putenv($previousComposer === false ? 'PAM_NATIVE_COMPOSER' : 'PAM_NATIVE_COMPOSER=' . $previousComposer);
        }
        Bundle::stageAt($loaded, $devRoot . '/debug', false);
        $release = $devRoot . '/release';
        $assert(!file_exists($release . '/vendor/acme/devtool') && !file_exists($release . '/vendor/bin/devtool') && !file_exists($release . '/phpunit.xml')
            && is_file($release . '/vendor/acme/lib/src/Thing.php') && is_file($release . '/src/Main.php'), 'the release bundle keeps the app and its runtime packages only');
        $autoload = '';
        foreach (glob($release . '/vendor/composer/autoload_*.php') ?: [] as $file) {
            $autoload .= (string) file_get_contents($file);
        }
        $assert($autoload !== '' && !str_contains($autoload, 'devtool') && !str_contains($autoload, 'DevTool') && !str_contains($autoload, 'Tests'),
            'the release autoloader names no dev package and no autoload-dev namespace');
        $assert($classes($release) === '1100', 'release: runtime classes load, dev and autoload-dev classes do not (' . $classes($release) . ')');
        $assert(!file_exists($release . '/tests') && !file_exists($release . '/integration') && !file_exists($release . '/composer.lock')
            && !file_exists($release . '/vendor/bin') && is_file($release . '/vendor/acme/lib/bin/lib-tool'),
            'the release bundle leaves the test suites, composer.lock and vendor/bin out (#708)');
        $assert(!file_exists($release . '/AGENTS.md') && !file_exists($release . '/CLAUDE.md') && is_file($release . '/docs/AGENTS.md')
            && !file_exists($release . '/vendor/pushinbr/pam-native/packages/native/bin')
            && is_file($release . '/vendor/pushinbr/pam-native/packages/native/src/Sdk.php'),
            'the release bundle leaves the root agent guides and the SDK launchers out, and keeps the SDK and docs/');
        $slim = json_decode((string) file_get_contents($release . '/vendor/composer/installed.json'), true);
        $assert(is_array($slim) && array_column($slim['packages'], 'name') === ['acme/lib', 'pam-community/widgets'] && $slim['dev-package-names'] === []
            && $slim['packages'][0]['extra'] === ['acme' => ['channel' => 'stable']]
            && is_string($slim['packages'][0]['install-path']) && !isset($slim['packages'][0]['description'])
            && !isset($slim['packages'][0]['dist']) && !isset($slim['packages'][0]['bin']),
            'the release installed.json keeps the runtime packages with name, install-path and extra only');
        $assert(filesize($release . '/vendor/composer/installed.json') < filesize($app . '/vendor/composer/installed.json'),
            'the release installed.json is smaller than the project one');
        // iOS and update bundles (stageAt without android) keep the pam CLI commands and the PAM Native manifests whole.
        $assert($slim['packages'][1]['extra'] === $widgetsComposer['extra']
            && (string) file_get_contents($release . '/vendor/pam-community/widgets/composer.json') === (string) file_get_contents($app . '/vendor/pam-community/widgets/composer.json')
            && (string) file_get_contents($release . '/vendor/pam-community/widgets/packages/native/composer.json') === (string) file_get_contents($packages . '/widgets/packages/native/composer.json'),
            'a release bundle that is not for Android keeps extra.pam and the PAM Native package manifests');
        try {
            Bundle::$releaseStaging = true;
            Bundle::stageAt($loaded, $devRoot . '/release-android', false, android: true);
        } finally {
            Bundle::$releaseStaging = false;
        }
        $androidRelease = $devRoot . '/release-android';
        $androidSlim = json_decode((string) file_get_contents($androidRelease . '/vendor/composer/installed.json'), true);
        $assert(is_array($androidSlim) && array_column($androidSlim['packages'], 'name') === ['acme/lib', 'pam-community/widgets']
            && $androidSlim['packages'][0]['extra'] === ['acme' => ['channel' => 'stable']]
            && $androidSlim['packages'][1]['extra'] === ['pam-native' => ['protocol' => 1]]
            && $androidSlim['packages'][1]['install-path'] === $slim['packages'][1]['install-path'],
            'an Android release installed.json drops extra.pam (the pam CLI commands) and keeps every other extra');
        $assert((string) file_get_contents($androidRelease . '/vendor/pam-community/widgets/composer.json') === "{\"name\":\"pam-community/widgets\"}\n"
            && (string) file_get_contents($androidRelease . '/vendor/pam-community/widgets/packages/native/composer.json') === "{\"name\":\"pam-community/widgets\"}\n"
            && (string) file_get_contents($androidRelease . '/vendor/acme/lib/composer.json') === (string) file_get_contents($app . '/vendor/acme/lib/composer.json')
            && (string) file_get_contents($androidRelease . '/composer.json') === (string) file_get_contents($app . '/composer.json'),
            'an Android release keeps each PAM Native package manifest as a name-only marker, and the app and other packages manifests whole');
        $assert(trim((string) file_get_contents($androidRelease . '/manifest.sha256')) === Bundle::directoryDigest($androidRelease),
            'the Android release digest covers the slimmed metadata');
        $version = 'require $argv[1] . "/vendor/autoload.php"; echo \\Composer\\InstalledVersions::getVersion("acme/lib"), " ", '
            . '\\Composer\\InstalledVersions::isInstalled("acme/devtool", false) ? "dev" : "nodev";';
        $answer = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($version) . ' ' . escapeshellarg($release) . ' 2>&1'));
        $assert($answer === '1.0.0.0 nodev', 'Composer\\InstalledVersions answers from the release bundle (installed.php): ' . $answer);
        $assert(is_dir($devRoot . '/debug/vendor/acme/devtool') && is_file($devRoot . '/debug/phpunit.xml') && $classes($devRoot . '/debug') === '1111',
            'the debug bundle is unchanged: dev packages and autoload-dev load');
        $assert(is_file($devRoot . '/debug/tests/MainTest.php') && is_file($devRoot . '/debug/integration/FlowTest.php')
            && is_file($devRoot . '/debug/composer.lock') && is_file($devRoot . '/debug/vendor/bin/lib-tool')
            && (string) file_get_contents($devRoot . '/debug/vendor/composer/installed.json') === (string) file_get_contents($app . '/vendor/composer/installed.json'),
            'the debug bundle keeps tests, composer.lock, vendor/bin and the full installed.json');
        $assert(is_file($devRoot . '/debug/AGENTS.md') && is_file($devRoot . '/debug/CLAUDE.md')
            && is_file($devRoot . '/debug/vendor/pushinbr/pam-native/packages/native/bin/pam-native'),
            'the debug bundle keeps the agent guides and the SDK launchers (pam dev)');
        // A .pamignore that leaves composer.json, installed.json or installed.php out of the bundle:
        // the dump still writes an autoloader without the dev packages (otherwise a `files` autoload
        // of a dev package would be required at boot and be gone), and the ignored files stay out.
        foreach (['composer.json', 'vendor/composer/installed.json', 'vendor/composer/installed.php', "composer.json\nvendor/composer/installed.json"] as $ignored) {
            $write($app . '/.pamignore', $ignored . "\n");
            $ignoredRelease = $devRoot . '/release-ignored';
            try {
                Bundle::$releaseStaging = true;
                Bundle::stageAt(Project::load($app), $ignoredRelease, false);
            } finally {
                Bundle::$releaseStaging = false;
                unlink($app . '/.pamignore');
            }
            $label = str_replace("\n", ' and ', $ignored);
            $staleAutoload = '';
            foreach (glob($ignoredRelease . '/vendor/composer/autoload_*.php') ?: [] as $file) {
                $staleAutoload .= (string) file_get_contents($file);
            }
            $assert(!file_exists($ignoredRelease . '/vendor/acme/devtool') && $staleAutoload !== '' && !str_contains($staleAutoload, 'devtool')
                && $classes($ignoredRelease) === '1100', 'a release whose .pamignore leaves ' . $label . ' out loads without the dev package (' . $classes($ignoredRelease) . ')');
            $assert(array_filter(explode("\n", $ignored), static fn (string $path): bool => file_exists($ignoredRelease . '/' . $path)) === [],
                'a release whose .pamignore leaves ' . $label . ' out does not bundle it');
            $assert(is_file($ignoredRelease . '/manifest.sha256') && trim((string) file_get_contents($ignoredRelease . '/manifest.sha256')) === Bundle::directoryDigest($ignoredRelease),
                'the manifest of a release whose .pamignore leaves ' . $label . ' out matches its files');
            $remove($ignoredRelease);
        }
        // installed.json without composer.json: the autoloader cannot be rewritten, so the release fails.
        rename($app . '/composer.json', $app . '/composer.json.away');
        $failure = '';
        try {
            Bundle::$releaseStaging = true;
            Bundle::stageAt(Project::load($app), $devRoot . '/release-orphan', false);
        } catch (Failure $error) {
            $failure = $error->getMessage();
        } finally {
            Bundle::$releaseStaging = false;
            rename($app . '/composer.json.away', $app . '/composer.json');
            $remove($devRoot . '/release-orphan');
        }
        $assert(str_contains($failure, 'no composer.json'), 'a release of a project with installed.json and no composer.json fails (' . $failure . ')');
        $assert(Bundle::directoryDigest($app . '/vendor') === $vendorDigest, "staging leaves the project's vendor/ as it was");
        $assert(Bundle::directoryDigest($release) !== '' && is_file($release . '/manifest.sha256')
            && trim((string) file_get_contents($release . '/manifest.sha256')) === Bundle::directoryDigest($release), 'the release manifest covers the regenerated autoloader');
    }

    // Paths outside vendor/, Composer's own directories and Composer 1 files are never excluded.
    $write($app . '/vendor/composer/installed.json', json_encode(['packages' => [
        ['name' => 'acme/escape', 'install-path' => '../../../outside'],
        ['name' => 'acme/local', 'install-path' => '../../packages/local'],
        ['name' => 'acme/composer', 'install-path' => '../composer'],
        ['name' => 'acme/default'],
    ], 'dev-package-names' => ['acme/escape', 'acme/local', 'acme/composer', 'acme/default']]));
    $common = ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml', 'composer.lock', 'AGENTS.md', 'CLAUDE.md', 'vendor/bin',
        'vendor/pushinbr/pam-native/packages/native/resources', 'vendor/pushinbr/pam-native/resources', 'tests', 'integration'];
    $assert(DevPackages::exclusions($app) === [...$common, 'vendor/acme/default'],
        'only dev package directories inside vendor/ are excluded');
    $write($app . '/vendor/composer/installed.json', json_encode([['name' => 'acme/devtool', 'install-path' => '../acme/devtool']]));
    $assert(DevPackages::exclusions($app) === $common, 'a Composer 1 installed.json excludes no package');
    // autoload-dev paths that hold or sit in production code, vendor/ or the entry stay.
    $write($app . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']],
        'autoload-dev' => ['psr-4' => ['App\\' => ['src/', 'tests/'], 'Shared\\' => 'src/Testing'], 'classmap' => ['./', 'vendor/acme', 'index.php', '/abs', 'fixtures/*'],
        'files' => ['tests/helpers.php']]]));
    unlink($app . '/phpunit.xml');
    $assert(DevPackages::testPaths($app) === ['tests', 'tests/helpers.php'], 'only test paths apart from production code are excluded ('
        . implode(', ', DevPackages::testPaths($app)) . ')');
} finally {
    $remove($devRoot);
}

// ios_prepare_names_an_unpublished_engine_release (#759): the version is on
// Composer but its GitHub release (and so the engine asset) is not published.
$engineServerRoot = $temporary('engine-404');
// A one-file HTTP server run by this PHP (php or pam): it binds a free
// port, prints it, and answers 500 under /broken/ and 404 everywhere else.
$engineServerScript = $engineServerRoot . '/server.php';
file_put_contents($engineServerScript, <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $message) ?: exit(1);
echo substr((string) stream_socket_get_name($server, false), strlen('127.0.0.1:')), "\n";
while ($client = @stream_socket_accept($server, -1)) {
    $request = (string) fgets($client);
    while (($line = fgets($client)) !== false && trim($line) !== '') {
    }
    $status = str_contains($request, '/broken/') ? '500 Internal Server Error' : '404 Not Found';
    fwrite($client, "HTTP/1.1 {$status}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($client);
}
PHP);
$engineServer = proc_open([PHP_BINARY, $engineServerScript], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $enginePipes);
$enginePort = (int) trim((string) fgets($enginePipes[1]));
$previousEngineEnvironment = [];
foreach (['PAM_NATIVE_ENGINE_CACHE', 'PAM_NATIVE_RELEASE_BASE_URL', 'PAM_RELEASE_BASE_URL'] as $name) {
    $previousEngineEnvironment[$name] = getenv($name);
}
try {
    $assert($enginePort > 0, 'the local release server starts');
    putenv('PAM_NATIVE_ENGINE_CACHE=' . $engineServerRoot . '/cache');
    // A plain-HTTP mirror is only accepted with PAM_RELEASE_BASE_URL set.
    putenv('PAM_RELEASE_BASE_URL=http://127.0.0.1:' . $enginePort . '/pam');
    $resolveEngine = new ReflectionMethod(AppleHost::class, 'resolveEngine');
    $nativeHome = dirname(__DIR__, 4);
    mkdir($engineServerRoot . '/runtime');

    putenv('PAM_NATIVE_RELEASE_BASE_URL=http://127.0.0.1:' . $enginePort . '/releases/download/v' . Protocol::SDK_VERSION . '/');
    $missing = $fails(static fn () => $resolveEngine->invoke(null, $engineServerRoot . '/runtime', $nativeHome, 'ios'));
    $assert(
        $missing !== null
            && str_contains($missing, 'the prebuilt iOS engine of pam-native ' . Protocol::SDK_VERSION . ' is not published yet')
            && str_contains($missing, 'http://127.0.0.1:' . $enginePort . '/releases/download/v' . Protocol::SDK_VERSION . '/pam-native-ios-engine-' . Protocol::SDK_VERSION . '-')
            && str_contains($missing, 'answered 404')
            && str_contains($missing, 'https://github.com/push-in/pam-native/releases/tag/v' . Protocol::SDK_VERSION)
            && str_contains($missing, 'pam composer require "pushinbr/pam-native:<' . Protocol::SDK_VERSION . '"'),
        'a 404 for the engine asset names the version, the release and how to stay on the previous one (' . $missing . ')',
    );
    $assert(array_diff((array) scandir($engineServerRoot . '/cache/ios'), ['.', '..']) === [], 'a missing engine leaves nothing in the cache');

    putenv('PAM_NATIVE_RELEASE_BASE_URL=http://127.0.0.1:' . $enginePort . '/broken');
    $broken = $fails(static fn () => $resolveEngine->invoke(null, $engineServerRoot . '/runtime', $nativeHome, 'ios'));
    $assert(
        $broken !== null && str_contains($broken, 'no prebuilt iOS engine for pam-native ' . Protocol::SDK_VERSION . ' could be used')
            && !str_contains($broken, 'not published yet'),
        'any other download failure keeps the generic message (' . $broken . ')',
    );

    $status = -1;
    $download = $fails(static function () use (&$status, $enginePort, $engineServerRoot): void {
        RuntimeInstall::download('http://127.0.0.1:' . $enginePort . '/asset.zip', $engineServerRoot . '/asset.zip', 1024, $status);
    });
    $assert($download !== null && $status === 404, 'download reports the HTTP status of a failed response (' . $status . ')');
} finally {
    fclose($enginePipes[1]);
    proc_terminate($engineServer);
    proc_close($engineServer);
    foreach ($previousEngineEnvironment as $name => $value) {
        putenv($value === false ? $name : $name . '=' . $value);
    }
    $remove($engineServerRoot);
}

// runtime_install_refuses_a_runtime_of_another_pam_release (#939): the
// download comes from the latest PAM release, whose catalog can pin another
// build of the PHP series than the catalog of the PAM that runs the CLI.
$runtimeInstallRoot = $temporary('runtime-install');
$catalogTemplate = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/runtime/catalog.json'), true);
$runtimeCatalog = static function (string $pinned, string ...$others) use ($catalogTemplate): string {
    $template = $catalogTemplate['releases'][$catalogTemplate['channels']['8.5']];
    $releases = [];
    foreach ([$pinned, ...$others] as $id) {
        $releases[$id] = ['phpVersion' => strstr($id, '-r', true), 'runtimeRevision' => (int) substr(strstr($id, '-r'), 2)] + $template;
    }

    return (string) json_encode(['schemaVersion' => 1, 'default' => '8.5', 'channels' => ['8.5' => $pinned], 'releases' => $releases]);
};
$runtimeFiles = static function (string $directory, string $id, array $abis = ['arm64-v8a', 'armeabi-v7a', 'x86', 'x86_64']) use ($write): void {
    foreach ($abis as $abi) {
        foreach (['lib/libphp.a', 'include/php/main/php.h', 'include/php/sapi/embed/php_embed.h'] as $file) {
            $write($directory . '/runtime/android/' . $id . '/' . $abi . '/' . $file, $id . ' ' . $abi . "\n");
        }
    }
};
// The release the curl stub serves: catalog pinning $offered, runtime trees for $ids.
$runtimeRelease = static function (string $offered, array $ids) use ($runtimeInstallRoot, $runtimeCatalog, $runtimeFiles, $write, $remove): void {
    $remove($runtimeInstallRoot . '/release');
    $tree = $runtimeInstallRoot . '/release/tree';
    $write($tree . '/runtime/catalog.json', $runtimeCatalog($offered, ...array_values(array_diff($ids, [$offered]))));
    foreach ($ids as $id) {
        $runtimeFiles($tree, $id);
    }
    $archive = $runtimeInstallRoot . '/release/pam-android-runtime.tar.gz';
    exec('tar -czf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($tree) . ' runtime', $ignored, $status);
    file_put_contents($archive . '.sha256', hash_file('sha256', $archive) . "  pam-android-runtime.tar.gz\n");
};
$write($runtimeInstallRoot . '/bin/curl', "#!/bin/sh\n"
    . "while [ \$# -gt 1 ]; do [ \"\$1\" = --output ] && output=\$2; shift; done\n"
    . 'cp "' . $runtimeInstallRoot . "/release/\$(basename \"\$1\")\" \"\$output\" || { printf 404; exit 22; }\nprintf 200\n");
chmod($runtimeInstallRoot . '/bin/curl', 0755);
$runtimeApp = $project('runtime-install-app', '{"version":1,"applicationId":"app.pam.runtime","name":"Runtime","entry":"index.php"}');
$runtimeHome = $runtimeInstallRoot . '/pam/share/pam';
$previousRuntimeEnvironment = [];
foreach (['PAM_HOME', 'PAM_RELEASE_BASE_URL', 'PATH'] as $name) {
    $previousRuntimeEnvironment[$name] = getenv($name);
}
try {
    putenv('PAM_HOME=' . $runtimeHome);
    putenv('PAM_RELEASE_BASE_URL=http://127.0.0.1:9/pam');
    putenv('PATH=' . $runtimeInstallRoot . '/bin:' . $previousRuntimeEnvironment['PATH']);
    $write($runtimeHome . '/runtime/catalog.json', $runtimeCatalog('8.5.13-r1'));
    $install = static function () use ($quiet, $fails, $runtimeApp): array {
        $error = null;
        $output = $quiet(static function () use ($fails, $runtimeApp, &$error): void {
            $error = $fails(static fn () => Android::runtimeInstall($runtimeApp));
        });

        return [$output, $error];
    };

    // pam 2.2.40 (8.5.13-r1) against a newer release (8.5.14-r1).
    $runtimeRelease('8.5.14-r1', ['8.4.29-r1', '8.5.14-r1']);
    [$output, $error] = $install();
    $assert(
        $error !== null && str_contains($error, 'pins PHP 8.5.13 (8.5.13-r1)') && str_contains($error, 'ships PHP 8.5.14 (8.5.14-r1)')
            && str_contains($error, 'run `pam self-update` to get the PAM that ships PHP 8.5.14 (8.5.14-r1), then `pam mobile runtime:install`')
            && !str_contains($error, 'build.sh'),
        'runtime:install names the pinned and the downloaded runtime and points to pam self-update (' . $error . ')',
    );
    $assert($output === '' && !str_contains($output, 'Installed'), 'a runtime of another release is not reported as installed (' . $output . ')');
    $assert(!is_dir($runtimeHome . '/runtime/android'), 'a runtime of another release is not copied into the PAM home');
    $assert(!is_file($runtimeApp . '/.pam-native/runtime.lock.json'), 'a refused runtime is not locked');

    // A PAM newer than the release it downloads from (a checkout or a pre-release).
    $runtimeRelease('8.5.12-r1', ['8.5.12-r1']);
    [, $error] = $install();
    $assert(
        $error !== null && str_contains($error, 'ships PHP 8.5.12 (8.5.12-r1)') && str_contains($error, 'set PAM_RELEASE_BASE_URL to the release of this PAM')
            && !str_contains($error, 'build.sh'),
        'an older release points to the release of this PAM, not to pam self-update (' . $error . ')',
    );
    $write($runtimeHome . '/runtime-builder/android/build.sh', "#!/bin/sh\n");
    [, $error] = $install();
    $assert(
        $error !== null && str_contains($error, 'build it with `' . Fs::display($runtimeHome . '/runtime-builder/android/build.sh') . ' --php 8.5.13 all`'),
        'in a PAM checkout the advice names its runtime builder (' . $error . ')',
    );
    $remove($runtimeHome . '/runtime-builder');

    // runtime:use without the runtime: build.sh only where it exists.
    $selected = $quiet(static fn () => Android::runtimeUse(['project' => $runtimeApp, 'php' => '8.5']));
    $assert(
        str_contains($selected, 'Selected PHP 8.5.13 (8.5.13-r1)') && !str_contains($selected, 'build.sh')
            && str_contains($selected, 'run `pam self-update`, then `pam mobile runtime:install`'),
        'runtime:use in an installed PAM does not send to runtime-builder (' . $selected . ')',
    );
    $write($runtimeHome . '/runtime-builder/android/build.sh', "#!/bin/sh\n");
    $selected = $quiet(static fn () => Android::runtimeUse(['project' => $runtimeApp, 'php' => '8.5']));
    $assert(str_contains($selected, Fs::display($runtimeHome . '/runtime-builder/android/build.sh') . ' --php 8.5 all'), 'runtime:use in a PAM checkout names its runtime builder (' . $selected . ')');
    $remove($runtimeHome . '/runtime-builder');

    // The release holds the pinned build beside its own: installed as before.
    $runtimeRelease('8.5.14-r1', ['8.5.13-r1', '8.5.14-r1']);
    [$output, $error] = $install();
    $assert($error === null && $output === "Installed verified PHP 8.5.13 Android runtime and PAM Native engines.\n", 'a release that holds the pinned runtime installs it (' . $error . $output . ')');
    $assert(Runtime::readyAt($runtimeHome . '/runtime/android/8.5.13-r1', 'x86_64') && is_file($runtimeApp . '/.pam-native/runtime.lock.json'), 'the pinned runtime is installed and locked');

    // The same release as the PAM: the happy path, and a second run downloads nothing.
    $remove($runtimeHome . '/runtime/android');
    $runtimeRelease('8.5.13-r1', ['8.4.28-r1', '8.5.13-r1']);
    [$output, $error] = $install();
    $assert($error === null && $output === "Installed verified PHP 8.5.13 Android runtime and PAM Native engines.\n", 'runtime:install of the release of this PAM succeeds (' . $error . $output . ')');
    $remove($runtimeInstallRoot . '/release');
    [$output, $error] = $install();
    $assert($error === null && str_starts_with($output, 'Installed verified PHP 8.5.13'), 'an installed runtime needs no download');

    // doctor: an earlier Pam Native left the newer release's build behind.
    $otherBuild = new ReflectionMethod(Inspect::class, 'otherBuildOfSeries');
    $pinned = Runtime::resolve(Project::load($runtimeApp)->manifest, $runtimeHome);
    $remove($runtimeHome . '/runtime/android');
    $runtimeFiles($runtimeHome, '8.4.29-r1');
    $runtimeFiles($runtimeHome, '8.5.12-r1');
    $assert($otherBuild->invoke(null, $pinned, ['arm64-v8a']) === null, 'doctor ignores other series and older builds');
    $runtimeFiles($runtimeHome, '8.5.14-r1', ['arm64-v8a']);
    $runtimeFiles($runtimeHome, '8.5.9-r2');
    $assert($otherBuild->invoke(null, $pinned, ['arm64-v8a']) === '8.5.14-r1', 'doctor finds the newer build of the pinned series');
    $assert($otherBuild->invoke(null, $pinned, ['arm64-v8a', 'x86_64']) === null, 'doctor needs the newer build ready for every missing ABI');
    $runtimeFiles($runtimeHome, '8.5.13-r2');
    $assert($otherBuild->invoke(null, $pinned, ['x86_64']) === '8.5.13-r2', 'a newer revision of the same PHP counts');
} finally {
    foreach ($previousRuntimeEnvironment as $name => $value) {
        putenv($value === false ? $name : $name . '=' . $value);
    }
    $remove($runtimeInstallRoot);
    $remove($runtimeApp);
}

/** A PNG signature and IHDR of the given width. */
// Third-party notices (#534): the runtime's sections once across ABIs, then
// one section per Composer package the staged bundle holds.
(static function () use ($assert, $fails, $temporary, $remove): void {
    $root = $temporary('notices');
    $rule = str_repeat('=', 78);
    $runtimeFile = static fn (string $extra): string => "THIRD-PARTY NOTICES\n\nThis PAM archive includes third-party software.\n\n"
        . "This product includes PHP software, freely available from\n<http://www.php.net/software/>.\n\n"
        . "{$rule}\nPHP 8.5.13\nLicense: PHP-3.01 AND BSD-3-Clause\n{$rule}\n\nThe PHP License, version 3.01\n\n3. pcre2lib (ext/pcre)\nPCRE2 LICENCE\n\n"
        . "{$rule}\nuriparser (PHP ext/uri)\nLicense: BSD-3-Clause\n{$rule}\n\nuriparser text\n" . $extra;
    mkdir($root . '/runtime/arm64-v8a', 0755, true);
    mkdir($root . '/runtime/x86_64', 0755, true);
    file_put_contents($root . '/runtime/arm64-v8a/THIRD-PARTY-NOTICES', $runtimeFile(''));
    file_put_contents($root . '/runtime/x86_64/THIRD-PARTY-NOTICES', str_replace("\n", "\r\n", $runtimeFile("\n{$rule}\nBoost.Context assembly (PHP fibers)\nLicense: BSL-1.0\n{$rule}\n\nBoost text\n")));
    $runtime = Notices::runtimeSections([$root . '/runtime/arm64-v8a/THIRD-PARTY-NOTICES', $root . '/runtime/x86_64/THIRD-PARTY-NOTICES']);
    $assert(array_column($runtime, 'title') === ['PHP 8.5.13', 'uriparser (PHP ext/uri)', 'Boost.Context assembly (PHP fibers)'],
        'every runtime section appears once, a section of one ABI only included (' . implode(', ', array_column($runtime, 'title')) . ')');
    $assert($runtime[0]['license'] === 'PHP-3.01 AND BSD-3-Clause' && str_contains($runtime[0]['text'], 'PCRE2 LICENCE')
        && !str_contains($runtime[0]['text'], $rule), 'the PHP section keeps its license expression and text (PCRE2 included)');
    file_put_contents($root . '/runtime/empty', "THIRD-PARTY NOTICES\n");
    $error = $fails(static fn () => Notices::runtimeSections([$root . '/runtime/empty']));
    $assert($error !== null && str_contains($error, 'holds no notice section'), 'a runtime notices file without a section fails (' . $error . ')');

    $app = $root . '/app';
    $staged = $root . '/staged';
    foreach (['acme/lib', 'acme/bare', 'acme/devtool'] as $name) {
        mkdir($app . '/vendor/' . $name, 0755, true);
    }
    mkdir($app . '/vendor/composer', 0755, true);
    file_put_contents($app . '/vendor/composer/installed.json', json_encode(['packages' => [
        ['name' => 'acme/lib', 'version' => '1.2.0.0', 'pretty_version' => 'v1.2.0', 'license' => ['MIT', 'Apache-2.0'], 'install-path' => '../acme/lib'],
        ['name' => 'acme/bare', 'version' => 'dev-main', 'install-path' => '../acme/bare'],
        ['name' => 'acme/devtool', 'version' => '3.0.0', 'license' => ['MIT'], 'install-path' => '../acme/devtool'],
        ['name' => 'acme/outside', 'version' => '1.0.0', 'license' => ['MIT'], 'install-path' => '../../../outside'],
    ], 'dev' => true, 'dev-package-names' => ['acme/devtool']]));
    mkdir($staged . '/vendor/acme/lib/src', 0755, true);
    mkdir($app . '/vendor/acme/lib/src', 0755, true);
    // Staging prunes what does not run; the license comes from the installed package.
    file_put_contents($staged . '/vendor/acme/lib/src/Lib.php', "<?php\n");
    mkdir($staged . '/vendor/acme/bare', 0755, true);
    file_put_contents($app . '/vendor/acme/lib/LICENSE', "MIT License\r\n\r\nCopyright Acme\r\n");
    file_put_contents($app . '/vendor/acme/lib/NOTICE.md', "Acme notice\n");
    file_put_contents($app . '/vendor/acme/lib/README.md', "not a license\n");
    file_put_contents($app . '/vendor/acme/lib/src/LICENSE', "nested, not the package's\n");
    $packages = Notices::composerSections($app, $staged);
    $assert(array_column($packages, 'title') === ['acme/lib v1.2.0', 'acme/bare dev-main'],
        'only the packages the staged bundle holds get a section, with their pretty version (' . implode(', ', array_column($packages, 'title')) . ')');
    $assert($packages[0]['license'] === 'MIT OR Apache-2.0' && $packages[0]['text'] === "MIT License\n\nCopyright Acme\n\nAcme notice",
        'a package section carries its declared licenses and the license files at the top of the installed package, even when staging left them out (' . json_encode($packages[0]) . ')');
    $assert($packages[1]['license'] === 'not declared by the package' && $packages[1]['text'] === 'The package ships no license file.',
        'a package without a license field or file says so');
    $assert(Notices::composerSections($root . '/no-vendor', $staged) === [], 'a project without installed.json has no package section');
    file_put_contents($app . '/vendor/acme/bare/COPYING', str_repeat('x', 1024 * 1024 + 1));
    $error = $fails(static fn () => Notices::composerSections($app, $staged));
    $assert($error !== null && str_contains($error, 'larger than 1 MiB'), 'an oversized license file fails instead of vanishing (' . $error . ')');

    $text = Notices::render($runtime, array_slice($packages, 0, 1));
    $assert(str_starts_with($text, "THIRD-PARTY NOTICES\n\nThis application includes") && substr_count($text, "\n{$rule}\n") === 8
        && str_contains($text, "<http://www.php.net/software/>.\n\n{$rule}\nPHP 8.5.13\nLicense: PHP-3.01 AND BSD-3-Clause\n{$rule}\n\nThe PHP License")
        && str_ends_with($text, "{$rule}\nacme/lib v1.2.0\nLicense: MIT OR Apache-2.0\n{$rule}\n\nMIT License\n\nCopyright Acme\n\nAcme notice\n"),
        "the notices carry PHP's acknowledgment, then the runtime and package sections in PAM's layout");
    $assert(!str_contains(Notices::render([], $packages), 'php.net'), 'without a runtime section there is no PHP acknowledgment');

    // The Android input the host's Gradle build turns into the pam/NOTICES asset (ADR 0043).
    unlink($app . '/vendor/acme/bare/COPYING');
    file_put_contents($app . '/pam-native.json', json_encode(['version' => 1, 'applicationId' => 'dev.pam.notices', 'name' => 'Notices', 'entry' => 'index.php', 'runtime' => ['php' => '8.5']]));
    file_put_contents($app . '/index.php', "<?php\n");
    file_put_contents($app . '/vendor/autoload.php', "<?php\n");
    $project = Project::load($app);
    $input = $root . '/workspace/' . Notices::ANDROID_INPUT;
    $runtimeFiles = [$root . '/runtime/arm64-v8a/THIRD-PARTY-NOTICES', $root . '/runtime/x86_64/THIRD-PARTY-NOTICES'];
    Notices::writeAndroidInput($project, $staged, $runtimeFiles, $input);
    $assert((string) @file_get_contents($input) === Notices::render($runtime, $packages),
        'the Android input holds the runtime sections of every ABI, then the staged packages');
    $child = static function (array $files) use ($app, $staged, $input): array {
        $script = 'require ' . var_export(dirname(__DIR__, 2) . '/cli/bootstrap.php', true) . ';'
            . ' Pam\\Native\\Cli\\Project\\Notices::writeAndroidInput(Pam\\Native\\Cli\\Project\\Project::load(' . var_export($app, true) . '), '
            . var_export($staged, true) . ', ' . var_export($files, true) . ', ' . var_export($input, true) . ');';
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    };
    [$status, $stdout, $stderr] = $child([$root . '/runtime/old/THIRD-PARTY-NOTICES']);
    $text = (string) @file_get_contents($input);
    $assert($status === 0 && $stdout === '' && str_contains($stderr, 'PAM Native warning: the PHP runtime in ' . $root . '/runtime ships no THIRD-PARTY-NOTICES for old;'),
        "a runtime without notices warns and still builds ({$status}: {$stderr})");
    $assert(str_contains($text, "{$rule}\nPHP 8.5\nLicense: PHP-3.01, with the licenses of the libraries PHP bundles\n{$rule}\n\nThe PHP runtime this app was built with does not include its license texts.")
        && str_contains($text, '<http://www.php.net/software/>') && str_contains($text, "\nacme/lib v1.2.0\n"),
        'without runtime notices the PHP section says the texts are missing, and the packages are still listed');
    [$status, , $stderr] = $child([$runtimeFiles[0], $root . '/runtime/x86/THIRD-PARTY-NOTICES']);
    $assert($status === 0 && str_contains($stderr, ' for x86;') && !str_contains($stderr, 'arm64-v8a')
        && str_contains((string) @file_get_contents($input), "\nuriparser (PHP ext/uri)\n"), 'an ABI without notices warns by name; the others still contribute');
    file_put_contents($staged . '/NOTICES', "the app's own file\n");
    $error = $fails(static fn () => Notices::writeAndroidInput($project, $staged, $runtimeFiles, $input));
    $assert($error !== null && str_contains($error, 'ships a file named NOTICES at its root'), 'an app file named NOTICES at the bundle root fails instead of colliding with the asset (' . $error . ')');
    $remove($root);
})();

function parity_unit_png(int $width): string
{
    return "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR" . pack('NN', $width, $width);
}

/**
 * A little-endian ELF64 header and program headers.
 *
 * @param list<array{0: int, 1: int, 2: int, 3: int, 4: int}> $segments [type, flags, vaddr, memsz, align]
 */
function unit_elf64(array $segments): string
{
    $elf = "\x7fELF\x02\x01\x01" . str_repeat("\0", 9) . pack('vvVPPPVvvvvvv', 3, 183, 1, 0, 64, 0, 0, 64, 56, count($segments), 0, 0, 0);
    foreach ($segments as [$type, $flags, $vaddr, $memsz, $align]) {
        $elf .= pack('VVPPPPPP', $type, $flags, 0, $vaddr, $vaddr, $memsz, $memsz, $align);
    }

    return $elf;
}

/**
 * A little-endian ELF32 header and program headers.
 *
 * @param list<array{0: int, 1: int, 2: int, 3: int, 4: int}> $segments [type, flags, vaddr, memsz, align]
 */
function unit_elf32(array $segments): string
{
    $elf = "\x7fELF\x01\x01\x01" . str_repeat("\0", 9) . pack('vvVVVVVvvvvvv', 3, 40, 1, 0, 52, 0, 0, 52, 32, count($segments), 0, 0, 0);
    foreach ($segments as [$type, $flags, $vaddr, $memsz, $align]) {
        $elf .= pack('VVVVVVVV', $type, 0, $vaddr, $vaddr, $memsz, $memsz, $flags, $align);
    }

    return $elf;
}

/**
 * A zip archive of [name, bytes, method (0 stored, 8 deflated), data
 * alignment] entries; the padding goes into the local extra field, as
 * zipalign does.
 *
 * @param list<array{0: string, 1: string, 2: int, 3: int}> $entries
 */
function unit_zip(array $entries): string
{
    $zip = '';
    $directory = '';
    foreach ($entries as [$name, $bytes, $method, $alignment]) {
        $data = $method === 8 ? (string) gzdeflate($bytes) : $bytes;
        $crc = crc32($bytes);
        $offset = strlen($zip);
        $padding = $alignment > 0 ? ($alignment - ($offset + 30 + strlen($name)) % $alignment) % $alignment : 0;
        $zip .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, 0, 0, $crc, strlen($data), strlen($bytes), strlen($name), $padding)
            . $name . str_repeat("\0", $padding) . $data;
        $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, 0, 0, $crc, strlen($data), strlen($bytes), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
    }

    return $zip . $directory . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($directory), strlen($zip), 0);
}

// android_starting_window_follows_default_mode (#834): with defaultMode dark
// the starting window theme carries the dark palette in every configuration;
// light, system and no mode keep the DayNight theme of the host template.
(static function () use ($assert, $temporary, $remove, $write): void {
    $root = $temporary('starting-window');
    $png = static fn (string $tag): string => "\x89PNG\r\n\x1a\n" . str_repeat($tag, 16);
    $write($root . '/art/logo.png', $png('light'));
    $write($root . '/art/logo-dark.png', $png('dark'));
    $write($root . '/index.php', "<?php\n");
    $write($root . '/vendor/autoload.php', "<?php\n");
    // The host template's own resources, so a generated name that collides
    // with a template file shows up as a changed or missing file.
    $templateRes = dirname(__DIR__, 4) . '/android/app/src/main/res';
    $res = $root . '/res';
    $seed = static function () use ($templateRes, $res, $write): void {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($templateRes, FilesystemIterator::SKIP_DOTS)) as $file) {
            $write($res . substr((string) $file, strlen($templateRes)), (string) file_get_contents((string) $file));
        }
    };
    $seed();
    $generate = static function (array $appearance) use ($root, $res, $write): Project {
        $write($root . '/pam-native.json', (string) json_encode(['version' => 1, 'applicationId' => 'app.pam.starting', 'name' => 'Starting', 'entry' => 'index.php', 'appearance' => $appearance]));
        $project = Project::load($root);
        AndroidResources::writeAppearance($project->manifest['appearance'], $res);
        AndroidResources::syncSplashLogos($project, $res);

        return $project;
    };
    $read = static fn (string $path): ?string => is_file($res . '/' . $path) ? (string) file_get_contents($res . '/' . $path) : null;
    $wellFormed = static function () use ($res): bool {
        foreach (glob($res . '/*/pam_starting_*.xml') ?: [] as $file) {
            if (!(new DOMDocument())->loadXML((string) file_get_contents($file))) {
                return false;
            }
        }

        return true;
    };
    $template = (string) file_get_contents(dirname(__DIR__, 4) . '/android/app/src/main/res/values/pam_starting_theme.xml');
    $optional = ['values-v31/pam_starting_theme.xml', 'drawable/pam_starting_window_background.xml', 'drawable/pam_starting_splash_icon.xml', 'drawable-nodpi/pam_starting_splash_logo.png', 'values-night/pam_splash_logo.xml'];
    $absent = static fn (): bool => array_filter($optional, static fn (string $path): bool => $read($path) !== null) === [];

    $generate([]);
    $assert($read('values/pam_starting_theme.xml') === $template && $absent(), 'no defaultMode: the starting window is the template DayNight theme');
    $baseline = [$read('values/pam_appearance.xml'), $read('values-night/pam_appearance.xml'), $read('values/pam_splash.xml'), $read('values-v31/pam_splash.xml')];

    $generate(['defaultMode' => 'dark', 'dark' => ['background' => '#101418', 'navigationBar' => '#EEEEEE', 'splashBackground' => '#1e1e1e']]);
    $legacy = (string) $read('values/pam_starting_theme.xml');
    $v31 = (string) $read('values-v31/pam_starting_theme.xml');
    $assert(str_contains($legacy, '<style name="Theme.PamNative.Starting" parent="Theme.PamNative">')
        && str_contains($legacy, '<color name="pam_starting_window_background">#FF101418</color>')
        && str_contains($legacy, '<color name="pam_starting_status_bar">#FF101418</color>')
        && str_contains($legacy, '<color name="pam_starting_navigation_bar">#FFEEEEEE</color>')
        && str_contains($legacy, '<color name="pam_starting_splash_background">#FF1E1E1E</color>')
        && str_contains($legacy, '<item name="android:windowBackground">@color/pam_starting_window_background</item>')
        && str_contains($legacy, '<item name="android:windowLightStatusBar">false</item>')
        && str_contains($legacy, '<item name="android:windowLightNavigationBar" tools:targetApi="27">true</item>')
        && str_contains($legacy, '<item name="android:windowSplashScreenBackground" tools:targetApi="31">@color/pam_starting_splash_background</item>'),
        'defaultMode dark: the starting window carries the dark palette and bar icon contrast');
    $assert($v31 === $legacy && $read('drawable/pam_starting_window_background.xml') === null && $read('drawable/pam_starting_splash_icon.xml') === null,
        'dark without a logo: one colour window, no starting drawables');
    $assert(str_contains((string) $read('values-night/pam_appearance.xml'), '<color name="pam_window_background">#FF101418</color>')
        && str_contains((string) $read('values/pam_appearance.xml'), '<color name="pam_window_background">#FFFFFFFF</color>')
        && $read('values/pam_splash.xml') === $baseline[2],
        'the DayNight palettes keep their qualifiers (PamAppearance.color resolves by scheme)');

    $generate(['defaultMode' => 'dark', 'splash' => ['logo' => 'art/logo.png', 'darkLogo' => 'art/logo-dark.png', 'size' => 120]]);
    $legacy = (string) $read('values/pam_starting_theme.xml');
    $v31 = (string) $read('values-v31/pam_starting_theme.xml');
    $assert(str_contains($legacy, '<item name="android:windowBackground">@drawable/pam_starting_window_background</item>') && !str_contains($legacy, 'windowSplashScreenAnimatedIcon')
        && str_contains($v31, '<item name="android:windowBackground">@color/pam_starting_window_background</item>')
        && str_contains($v31, '<item name="android:windowSplashScreenAnimatedIcon">@drawable/pam_starting_splash_icon</item>'),
        'dark with a logo: API 26-30 draw the logo window, Android 12+ the animated icon');
    $assert(str_contains((string) $read('drawable/pam_starting_window_background.xml'), '<item android:drawable="@color/pam_starting_splash_background" />')
        && substr_count((string) $read('drawable/pam_starting_window_background.xml') . $read('drawable/pam_starting_splash_icon.xml'), 'android:width="120dp"') === 2
        && substr_count((string) $read('drawable/pam_starting_window_background.xml') . $read('drawable/pam_starting_splash_icon.xml'), '@drawable/pam_starting_splash_logo') === 2,
        'the starting drawables use the dark splash background and the starting logo');
    $assert($read('drawable-nodpi/pam_starting_splash_logo.png') === $png('dark') && $read('drawable-nodpi/pam_splash_logo.png') === $png('light')
        && $read('drawable-night-nodpi/pam_splash_logo.png') === null
        && str_contains((string) $read('values-night/pam_splash_logo.xml'), '<drawable name="pam_splash_logo">@drawable/pam_starting_splash_logo</drawable>'),
        'darkLogo is stored once, unqualified; the night logo is an alias of it');
    $assert((new DOMDocument())->loadXML((string) $read('values-night/pam_splash_logo.xml')), 'the night logo alias is well-formed XML');
    $assert($wellFormed(), 'generated starting window resources are well-formed XML');

    $generate(['defaultMode' => 'dark', 'splash' => ['logo' => 'art/logo.png', 'android12Icon' => 'appIcon']]);
    $assert($read('drawable-nodpi/pam_starting_splash_logo.png') === null && $read('values-night/pam_splash_logo.xml') === null && $read('drawable/pam_starting_splash_icon.xml') === null
        && !str_contains((string) $read('values-v31/pam_starting_theme.xml'), 'windowSplashScreenAnimatedIcon')
        && str_contains((string) $read('drawable/pam_starting_window_background.xml'), 'android:drawable="@drawable/pam_splash_logo"'),
        'dark with android12Icon appIcon and no darkLogo: Android 12+ keeps the launcher icon, the legacy window draws splash.logo');

    $tree = static function () use ($res): array {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($res, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[substr((string) $file, strlen($res) + 1)] = (string) file_get_contents((string) $file);
        }
        ksort($files);

        return $files;
    };
    foreach (['light', 'system'] as $mode) {
        $appearance = ['defaultMode' => $mode, 'splash' => ['logo' => 'art/logo.png', 'darkLogo' => 'art/logo-dark.png']];
        $remove($res);
        $seed();
        $generate($appearance);
        $fresh = $tree();
        $generate(['defaultMode' => 'dark', 'splash' => ['logo' => 'art/logo.png', 'darkLogo' => 'art/logo-dark.png']]);
        $generate($appearance);
        $assert($read('values/pam_starting_theme.xml') === $template && $absent() && $read('drawable-night-nodpi/pam_splash_logo.png') === $png('dark'),
            "defaultMode {$mode}: template theme, stale dark resources removed, darkLogo back in drawable-night-nodpi");
        $assert($tree() === $fresh, "defaultMode {$mode} after dark: the same resources as a fresh build");
    }
    $remove($res);
    $seed();
    $before = $tree();
    $generate([]);
    $changed = array_keys(array_diff_assoc($before, $tree()) + array_diff_key($tree(), $before));
    sort($changed);
    $assert($changed === [], 'no defaultMode on the host template changes nothing: ' . implode(', ', $changed));
    $generate(['defaultMode' => 'dark', 'legacyStartingWindow' => 'none', 'splash' => ['logo' => 'art/logo.png', 'darkLogo' => 'art/logo-dark.png']]);
    $assert($read('values-v31/pam_starting_window.xml') === $before['values-v31/pam_starting_window.xml']
        && str_contains((string) $read('values/pam_appearance.xml'), '<bool name="pam_disable_starting_window">true</bool>'),
        'defaultMode dark keeps the Android 12+ starting window enabled with legacyStartingWindow none');
    $remove($root);

    $manifest = (string) file_get_contents(dirname(__DIR__, 4) . '/android/app/src/main/AndroidManifest.xml');
    $assert(preg_match('~<activity\s+android:name="\.PamActivity"[^>]*android:theme="@style/Theme\.PamNative\.Starting"~', $manifest) === 1,
        'PamActivity starts with Theme.PamNative.Starting');
})();

echo $failures === 0 ? "CLI unit tests passed ({$checks} checks)\n" : "CLI unit tests: {$failures} of {$checks} checks failed\n";
exit($failures === 0 ? 0 : 1);
