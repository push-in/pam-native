<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Writer;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;

/**
 * What the Composer plugins become in the generated hosts: Gradle library
 * projects, `plugins.lock.json`, the iOS plugin plan and the generated
 * `PamNativePlugins` Swift package (written by the Android flow too).
 */
final class PluginPlans
{
    private const int LOCK_VERSION = 1;
    private const string IOS_FIREBASE_BRIDGE = 'ios/Firebase/PamFirebaseMessaging.swift';
    /** No plugin asks for Firebase Messaging, or `ios.firebaseMessaging: false`: only configures Firebase; push keeps raw APNs tokens. */
    private const string IOS_FIREBASE_CORE_BRIDGE = 'ios/Firebase/PamFirebaseCore.swift';
    private const array IOS_FIREBASE_PACKAGE = [
        'url' => 'https://github.com/firebase/firebase-ios-sdk.git',
        'requirement' => ['kind' => 1, 'value' => '12.17.0'],
        'products' => ['FirebaseCore', 'FirebaseMessaging'],
    ];

    /** `generate_plugin_projects`: one Gradle library per plugin with Android payload. */
    public static function generateAndroidProjects(Project $project, string $workspace): void
    {
        self::writeAndroidProjects($project->plugins, $workspace, $project->manifest);
    }

    /**
     * `<workspace>/pam-plugins/plugin-N` and `<workspace>/pam-plugins.properties`,
     * which the host's settings.gradle.kts (and the plugin harness) include.
     * With `$app`, each plugin option the app enabled that carries an Android
     * manifest fragment becomes one more library, `plugin-N-<option>`, made of
     * that manifest alone: the app's manifest merger adds it (ADR 0022).
     *
     * @param list<Plugin> $plugins
     * @return list<array{0: string, 1: string, 2: Plugin}> Gradle path, directory and plugin of each plugin module
     */
    public static function writeAndroidProjects(array $plugins, string $workspace, ?array $app = null): array
    {
        $directory = Fs::join($workspace, 'pam-plugins');
        if (file_exists($directory)) {
            $error = Fs::removeDirAll($directory);
            if ($error !== null) {
                throw new Failure('cannot clean generated plugin projects ' . Fs::display($directory) . ': ' . $error);
            }
        }
        $error = Fs::makeDirAll($directory);
        if ($error !== null) {
            throw new Failure('cannot create generated plugin projects ' . Fs::display($directory) . ': ' . $error);
        }
        $all = $plugins;
        $plugins = array_values(array_filter($plugins, static fn (Plugin $plugin): bool => self::hasAndroidPayload($plugin->manifest)));
        $repositories = [];
        foreach ($plugins as $plugin) {
            foreach ($plugin->manifest['android']['repositories'] as $repository) {
                $repositories[$repository] = true;
            }
        }
        $repositories = array_map('strval', array_keys($repositories));
        sort($repositories, SORT_STRING);
        $entries = [];
        $modules = [];
        foreach ($plugins as $index => $plugin) {
            $module = ':pam-plugin-' . $index;
            $moduleDirectory = Fs::join($directory, 'plugin-' . $index);
            $error = Fs::makeDirAll(Fs::join($moduleDirectory, 'src/main'));
            if ($error !== null) {
                throw new Failure('cannot create generated project for ' . $plugin->package . ': ' . $error);
            }
            $generatedManifest = Fs::join($moduleDirectory, 'src/main/AndroidManifest.xml');
            Fs::writeAtomic($generatedManifest, "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<manifest />\n");
            $namespace = $plugin->manifest['android']['namespace'] ?? self::generatedNamespace($index, $plugin->package);
            $values = array_values(array_filter($plugin->fieldValues($app), static fn (array $value): bool => $value['resource'] !== null || $value['manifest_placeholder'] !== null));
            $optionResources = self::writeOptionResources($plugin, $moduleDirectory, $values);
            Fs::writeAtomic(Fs::join($moduleDirectory, 'build.gradle.kts'), self::buildScript($plugin, $namespace, $generatedManifest, $values, $optionResources));
            $entries[] = [$module, $moduleDirectory, $plugin->package, null];
            $modules[] = [$module, $moduleDirectory, $plugin];
        }
        foreach ($app === null ? [] : $all as $plugin) {
            foreach ($plugin->enabledOptions($app) as $option) {
                $fragment = $plugin->option($option)['manifest'];
                if ($fragment === null) {
                    continue;
                }
                $index = count($entries);
                $module = ':pam-plugin-option-' . $index;
                $moduleDirectory = Fs::join($directory, 'plugin-option-' . $index);
                $error = Fs::makeDirAll($moduleDirectory);
                if ($error !== null) {
                    throw new Failure('cannot create generated project for ' . $plugin->package . ' option ' . $option . ': ' . $error);
                }
                $namespace = self::generatedNamespace($index, $plugin->package) . '.option.' . $option;
                Fs::writeAtomic(Fs::join($moduleDirectory, 'build.gradle.kts'), self::optionBuildScript($plugin, $namespace, self::canonicalPath($plugin, $fragment)));
                $entries[] = [$module, $moduleDirectory, $plugin->package, $option];
            }
        }
        $properties = 'plugin.count=' . count($entries) . "\nrepository.count=" . count($repositories) . "\n";
        foreach ($repositories as $index => $repository) {
            $properties .= 'repository.' . $index . '=' . self::propertyValue($repository) . "\n";
        }
        foreach ($entries as $index => [$module, $moduleDirectory, $package, $option]) {
            $properties .= "plugin.{$index}.module=" . self::propertyValue($module) . "\nplugin.{$index}.dir=" . self::propertyValue(Rust::lossy($moduleDirectory))
                . "\nplugin.{$index}.package=" . self::propertyValue($package) . "\n"
                . ($option === null ? '' : "plugin.{$index}.option=" . self::propertyValue($option) . "\n");
        }
        Fs::writeAtomic(Fs::join($workspace, 'pam-plugins.properties'), $properties);

        return $modules;
    }

    public static function hasAndroidPayload(array $manifest): bool
    {
        $android = $manifest['android'];

        return $manifest['modules'] !== [] || $manifest['views'] !== [] || $android['permissions'] !== []
            || $android['repositories'] !== [] || $android['dependencies'] !== [] || $android['local_aars'] !== []
            || $android['source_dirs'] !== [] || $android['resource_dirs'] !== [] || $android['asset_dirs'] !== []
            || $android['jni_lib_dirs'] !== [] || $android['manifest'] !== null || $android['consumer_rules'] !== null
            || array_filter($manifest['options']['fields'] ?? [], static fn (array $field): bool => $field[1]['android']['resource'] !== null || $field[1]['android']['manifest_placeholder'] !== null) !== [];
    }

    public static function generatedNamespace(int $index, string $package): string
    {
        return 'dev.pam.generated.plugin' . $index . '.' . preg_replace('/[^A-Za-z0-9]/', '_', $package);
    }

    /**
     * `src/options/res/values/pam_plugin_options.xml` of a plugin module: the
     * option fields the plugin reads as Android resources (`string`, `bool`
     * or `integer`, after the field type). Returns the resource directory, or
     * null when no field writes one.
     *
     * @param list<array{name: string, type: string, value: bool|int|string, resource: ?string, manifest_placeholder: ?string, plist_key: ?string}> $values
     */
    private static function writeOptionResources(Plugin $plugin, string $moduleDirectory, array $values): ?string
    {
        $xml = '';
        foreach ($values as $value) {
            if ($value['resource'] === null) {
                continue;
            }
            $xml .= match ($value['type']) {
                'bool' => '    <bool name="' . $value['resource'] . '">' . ($value['value'] ? 'true' : 'false') . "</bool>\n",
                'int' => '    <integer name="' . $value['resource'] . '">' . $value['value'] . "</integer>\n",
                default => '    <string name="' . $value['resource'] . '" translatable="false" formatted="false">' . self::androidStringResource((string) $value['value']) . "</string>\n",
            };
        }
        if ($xml === '') {
            return null;
        }
        $directory = Fs::join($moduleDirectory, 'src/options/res');
        $error = Fs::makeDirAll(Fs::join($directory, 'values'));
        if ($error !== null) {
            throw new Failure('cannot create option resources for ' . $plugin->package . ': ' . $error);
        }
        Fs::writeAtomic(Fs::join($directory, 'values/pam_plugin_options.xml'), "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated by pam-native prepare from pam-native.json plugins."
            . $plugin->manifest['options']['config_key'] . " -->\n<resources>\n" . $xml . "</resources>\n");

        return $directory;
    }

    /** The text of an Android `<string>` resource that aapt2 reads back as `$value`. */
    public static function androidStringResource(string $value): string
    {
        $escaped = str_replace(['\\', '"', "'", '&', '<', '>'], ['\\\\', '\\"', "\\'", '&amp;', '&lt;', '&gt;'], $value);
        if ($escaped !== '' && ($escaped[0] === '@' || $escaped[0] === '?')) {
            $escaped = '\\' . $escaped;
        }
        // Quoted, so aapt2 keeps leading, trailing and repeated spaces.
        return '"' . $escaped . '"';
    }

    /** @param list<array{name: string, type: string, value: bool|int|string, resource: ?string, manifest_placeholder: ?string, plist_key: ?string}> $values */
    private static function buildScript(Plugin $plugin, string $namespace, string $generatedManifest, array $values = [], ?string $optionResources = null): string
    {
        $android = $plugin->manifest['android'];
        $manifest = $android['manifest'] !== null ? self::canonicalPath($plugin, $android['manifest']) : $generatedManifest;
        $source = "plugins {\n    id(\"com.android.library\")\n}\n\nandroid {\n    namespace = " . self::kotlinString($namespace)
            . "\n    compileSdk = " . AndroidHost::COMPILE_SDK . "\n\n    defaultConfig {\n        minSdk = " . $android['min_sdk'] . "\n";
        foreach ($values as $value) {
            if ($value['manifest_placeholder'] !== null) {
                $text = is_bool($value['value']) ? ($value['value'] ? 'true' : 'false') : (string) $value['value'];
                $source .= '        manifestPlaceholders[' . self::kotlinString($value['manifest_placeholder']) . '] = ' . self::kotlinString($text) . "\n";
            }
        }
        if ($android['consumer_rules'] !== null) {
            $source .= '        consumerProguardFiles(' . self::kotlinString(Rust::lossy(self::canonicalPath($plugin, $android['consumer_rules']))) . ")\n";
        }
        $source .= "    }\n\n    compileOptions {\n        sourceCompatibility = JavaVersion.VERSION_17\n        targetCompatibility = JavaVersion.VERSION_17\n    }\n\n"
            . "    sourceSets {\n        getByName(\"main\") {\n";
        $source .= '            manifest.srcFile(' . self::kotlinString(Rust::lossy($manifest)) . ")\n";
        foreach (['java' => 'source_dirs', 'res' => 'resource_dirs', 'assets' => 'asset_dirs', 'jniLibs' => 'jni_lib_dirs'] as $kind => $field) {
            $source .= self::sourceDirectories($kind, $plugin, $android[$field]);
        }
        if ($optionResources !== null) {
            $source .= '            res.directories.add(' . self::kotlinString(Rust::lossy($optionResources)) . ")\n";
        }
        if ($android['source_dirs'] !== []) {
            $values = array_map(static fn (string $path): string => self::kotlinString(Rust::lossy(self::canonicalPath($plugin, $path))), $android['source_dirs']);
            $source .= '            kotlin.directories.addAll(listOf(' . implode(', ', $values) . "))\n";
        }
        $source .= "        }\n    }\n\n    lint {\n        abortOnError = true\n        warningsAsErrors = true\n        disable += setOf(\n"
            . "            \"AndroidGradlePluginVersion\",\n            \"GradleDependency\",\n        )\n    }\n}\n\ndependencies {\n    api(project(\":plugin-api\"))\n";
        foreach ($android['dependencies'] as $dependency) {
            $source .= '    implementation(' . self::kotlinString($dependency) . ")\n";
        }
        foreach ($android['local_aars'] as $aar) {
            $resolved = self::canonicalPath($plugin, $aar);
            if (Fs::extension($resolved) !== 'aar' || !is_file($resolved)) {
                throw new Failure('plugin ' . $plugin->package . ' local AAR ' . Fs::display($aar) . ' must point to an .aar file');
            }
            $source .= '    implementation(files(' . self::kotlinString(Rust::lossy($resolved)) . "))\n";
        }

        return $source . "}\n";
    }

    /** An option's Android library: no code, only the manifest fragment to merge. */
    private static function optionBuildScript(Plugin $plugin, string $namespace, string $manifest): string
    {
        return "plugins {\n    id(\"com.android.library\")\n}\n\nandroid {\n    namespace = " . self::kotlinString($namespace)
            . "\n    compileSdk = " . AndroidHost::COMPILE_SDK . "\n\n    defaultConfig {\n        minSdk = " . $plugin->manifest['android']['min_sdk'] . "\n    }\n\n"
            . "    sourceSets {\n        getByName(\"main\") {\n            manifest.srcFile(" . self::kotlinString(Rust::lossy($manifest)) . ")\n        }\n    }\n}\n";
    }

    /** @param list<string> $paths */
    private static function sourceDirectories(string $kind, Plugin $plugin, array $paths): string
    {
        if ($paths === []) {
            return '';
        }
        $values = [];
        foreach ($paths as $path) {
            $resolved = self::canonicalPath($plugin, $path);
            if (!is_dir($resolved)) {
                throw new Failure('plugin ' . $plugin->package . ' ' . $kind . ' path ' . Fs::display($path) . ' must be a directory');
            }
            $values[] = self::kotlinString(Rust::lossy($resolved));
        }

        return '            ' . $kind . '.directories.addAll(listOf(' . implode(', ', $values) . "))\n";
    }

    /** `canonical_plugin_path`: resolved inside the plugin's Composer package. */
    public static function canonicalPath(Plugin $plugin, string $path): string
    {
        $resolved = Fs::canonicalize(Fs::join($plugin->root, $path), $error);
        if ($resolved === null) {
            throw new Failure('plugin ' . $plugin->package . ' path ' . Fs::display($path) . ' cannot be resolved: ' . $error);
        }
        if (!Fs::startsWith($resolved, $plugin->root)) {
            throw new Failure('plugin ' . $plugin->package . ' path ' . Fs::display($path) . ' escapes its Composer package');
        }

        return $resolved;
    }

    /** @param list<string> $paths @return list<string> */
    private static function canonicalPaths(Plugin $plugin, array $paths): array
    {
        return array_map(static fn (string $path): string => self::canonicalPath($plugin, $path), $paths);
    }

    public static function kotlinString(string $value): string
    {
        return '"' . str_replace(['\\', '"', '$', "\n", "\r"], ['\\\\', '\\"', '\\$', '\\n', '\\r'], $value) . '"';
    }

    public static function swiftString(string $value): string
    {
        return '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], $value) . '"';
    }

    /** `property_value`: a Java properties value. */
    public static function propertyValue(string $value): string
    {
        return str_replace(['\\', "\n", "\r", '=', ':'], ['\\\\', '\\n', '\\r', '\\=', '\\:'], $value);
    }

    /** `.pam-native/plugins.lock.json`. */
    public static function writeLock(Project $project): void
    {
        $entries = [];
        foreach ($project->plugins as $plugin) {
            $manifest = $plugin->manifest;
            $entries[] = [
                'package' => $plugin->package,
                'packageVersion' => $plugin->packageVersion,
                'descriptorSha256' => $plugin->descriptorDigest,
                'idlSha256' => $plugin->idlDigest,
                'phpProvider' => $manifest['php']['provider'],
                'modules' => array_map(static fn (array $binding): string => $binding['name'], $manifest['modules']),
                'views' => array_map(static fn (array $binding): string => $binding['name'], $manifest['views']),
                'androidDependencies' => $manifest['android']['dependencies'],
                'iosMinimumVersion' => $manifest['ios']['minimum_version'],
                'iosSourceDirectories' => ($manifest['ios']['source_dirs']),
                'iosResourceDirectories' => ($manifest['ios']['resource_dirs']),
                'iosSwiftPackages' => array_map(static fn (array $package): string => $package['url'], $manifest['ios']['swift_packages']),
                'iosFrameworks' => $manifest['ios']['frameworks'],
                'iosExtensions' => array_map(static fn (array $extension): string => $extension['name'], $plugin->iosExtensions($project->manifest)),
            ];
            if ($manifest['options'] !== null) {
                $entries[count($entries) - 1]['enabledOptions'] = $plugin->enabledOptions($project->manifest);
                if ($manifest['options']['fields'] !== []) {
                    // Names only: a value can be an API key the lock must not carry.
                    $entries[count($entries) - 1]['optionFields'] = array_map(static fn (array $value): string => $value['name'], $plugin->fieldValues($project->manifest));
                }
            }
        }
        $lock = [
            'version' => self::LOCK_VERSION,
            'protocol' => Plugin::PROTOCOL_VERSION,
            'pamNative' => Plugin::installedPamNativeVersion($project->root),
            'plugins' => $entries,
        ];
        Fs::writeAtomic(Fs::join($project->root, '.pam-native/plugins.lock.json'), self::pretty($lock, 'plugin lock') . "\n");
    }

    /** `.pam-native/ios/plugins.json` (serde_json maps: sorted keys). */
    public static function writeIosPlan(Project $project): void
    {
        $plugins = [];
        foreach ($project->plugins as $plugin) {
            if (!self::hasIosPayload($plugin->manifest) && $plugin->iosExtensions($project->manifest) === []) {
                continue;
            }
            $ios = $plugin->manifest['ios'];
            $sourceDirs = self::canonicalPaths($plugin, $ios['source_dirs']);
            $resourceDirs = self::canonicalPaths($plugin, $ios['resource_dirs']);
            $entitlements = $ios['entitlements'] === null ? null : self::canonicalPath($plugin, $ios['entitlements']);
            $infoPlist = $ios['info_plist'] === null ? null : self::canonicalPath($plugin, $ios['info_plist']);
            $extensions = [];
            foreach ($plugin->iosExtensions($project->manifest) as $extension) {
                $extensionSources = self::canonicalPaths($plugin, $extension['source_dirs']);
                $extensionResources = self::canonicalPaths($plugin, $extension['resource_dirs']);
                $extensions[] = JsonObject::sorted([
                    ['kind', $extension['kind']],
                    ['name', $extension['name']],
                    ['bundleSuffix', $extension['bundle_suffix']],
                    ['sourceDirs', ($extensionSources)],
                    ['resourceDirs', ($extensionResources)],
                    ['entitlements', $extension['entitlements'] === null ? null : (self::canonicalPath($plugin, $extension['entitlements']))],
                    ['infoPlist', $extension['info_plist'] === null ? null : (self::canonicalPath($plugin, $extension['info_plist']))],
                ]);
            }
            $bindings = static function (array $bindings): array {
                $entries = [];
                foreach ($bindings as $binding) {
                    if ($binding['ios_class'] !== null) {
                        $entries[] = JsonObject::sorted([['name', $binding['name']], ['class', $binding['ios_class']]]);
                    }
                }
                return $entries;
            };
            $plugins[] = JsonObject::sorted([
                ['package', $plugin->package],
                ['packageVersion', $plugin->packageVersion],
                ['descriptorSha256', $plugin->descriptorDigest],
                ['minimumVersion', $ios['minimum_version']],
                ['sourceDirs', ($sourceDirs)],
                ['resourceDirs', ($resourceDirs)],
                ['swiftPackages', array_map(static fn (array $package): JsonObject => JsonObject::sorted([
                    ['url', $package['url']],
                    ['requirement', JsonObject::sorted([['kind', $package['requirement']['kind']], ['value', $package['requirement']['value']]])],
                    ['products', $package['products']],
                ]), $ios['swift_packages'])],
                ['frameworks', $ios['frameworks']],
                ['usageDescriptions', new JsonObject($ios['usage_descriptions'])],
                ['entitlements', $entitlements === null ? null : ($entitlements)],
                ['infoPlist', $infoPlist === null ? null : ($infoPlist)],
                ['extensions', $extensions],
                ['modules', $bindings($plugin->manifest['modules'])],
                ['views', $bindings($plugin->manifest['views'])],
            ]);
        }
        $plan = JsonObject::sorted([
            ['version', 1],
            ['protocol', Plugin::PROTOCOL_VERSION],
            ['applicationId', $project->manifest['application_id']],
            ['plugins', $plugins],
        ]);
        Fs::writeAtomic(Fs::join($project->root, '.pam-native/ios/plugins.json'), self::pretty($plan, 'iOS plugin plan') . "\n");
    }

    public static function hasIosPayload(array $manifest): bool
    {
        foreach ([...$manifest['modules'], ...$manifest['views']] as $binding) {
            if ($binding['ios_class'] !== null) {
                return true;
            }
        }
        $ios = $manifest['ios'];

        return $ios['source_dirs'] !== [] || $ios['resource_dirs'] !== [] || $ios['swift_packages'] !== []
            || $ios['frameworks'] !== [] || $ios['usage_descriptions'] !== [] || $ios['entitlements'] !== null
            || $ios['info_plist'] !== null || $ios['extensions'] !== [];
    }

    /** `.pam-native/ios/PamNativePlugins`: the Swift package of the iOS plugin targets. */
    public static function writeIosPackage(Project $project, string $nativeHome): void
    {
        $firebaseConfig = null;
        foreach (['.pam/GoogleService-Info.plist', 'GoogleService-Info.plist'] as $candidate) {
            if (is_file(Fs::join($project->root, $candidate))) {
                $firebaseConfig = Fs::join($project->root, $candidate);
                break;
            }
        }
        self::writeIosPackageAt(
            $project->plugins,
            Fs::join($project->root, '.pam-native/ios/PamNativePlugins'),
            $project->manifest['ios']['minimum_version'],
            $nativeHome,
            $firebaseConfig,
            $project->firebaseMessaging('ios'),
            array_combine(
                array_map(static fn (Plugin $plugin): string => $plugin->package, $project->plugins),
                array_map(static fn (Plugin $plugin): array => $plugin->enabledOptions($project->manifest), $project->plugins),
            ),
        );
    }

    /**
     * The `PamNativePlugins` Swift package at `$packageRoot`, on the PamNative
     * package of `$nativeHome`.
     *
     * Each option flag in `$enabledOptions[<package>]` becomes the Swift
     * compilation condition `PAM_OPTION_<FLAG>` of that plugin's target only,
     * so a plugin keeps opt-in code (and the frameworks it imports) out of the
     * binary of apps that did not turn the flag on (ADR 0022).
     *
     * @param list<Plugin> $plugins
     * @param array<string, list<string>> $enabledOptions
     */
    public static function writeIosPackageAt(array $plugins, string $packageRoot, string $minimumVersion, string $nativeHome, ?string $firebaseConfig, bool $firebaseMessaging = true, array $enabledOptions = []): void
    {
        if (file_exists($packageRoot)) {
            $error = Fs::removeDirAll($packageRoot);
            if ($error !== null) {
                throw new Failure('cannot clean generated iOS plugin package ' . Fs::display($packageRoot) . ': ' . $error);
            }
        }
        $error = Fs::makeDirAll(Fs::join($packageRoot, 'Sources/PamNativePlugins'));
        if ($error !== null) {
            throw new Failure('cannot create generated iOS package: ' . $error);
        }
        $plugins = array_values(array_filter($plugins, static fn (Plugin $plugin): bool => self::hasIosPayload($plugin->manifest)));
        /** @var array<string, array> $dependenciesByUrl */
        $dependenciesByUrl = [];
        $targetNames = [];
        $targets = '';
        $imports = "import PamNative\n";
        $moduleEntries = [];
        $viewEntries = [];
        foreach ($plugins as $index => $plugin) {
            $manifest = $plugin->manifest;
            // Registry entries name each class through its target: two plugins
            // may declare public classes with the same name (camera and media
            // both ship a CameraViewFactory).
            $target = self::swiftTargetName($index, $plugin->package);
            $targetNames[] = $target;
            $imports .= 'import ' . $target . "\n";
            foreach ($manifest['modules'] as $binding) {
                if ($binding['ios_class'] !== null) {
                    $moduleEntries[] = '            ' . self::swiftString($binding['name']) . ': ' . $target . '.' . self::swiftClassReference($binding['ios_class']) . '(),';
                }
            }
            foreach ($manifest['views'] as $binding) {
                if ($binding['ios_class'] !== null) {
                    $viewEntries[] = '            ' . self::swiftString($binding['name']) . ': ' . $target . '.' . self::swiftClassReference($binding['ios_class']) . '(),';
                }
            }
            $targetRoot = Fs::join(Fs::join($packageRoot, 'Sources'), $target);
            $error = Fs::makeDirAll($targetRoot);
            if ($error !== null) {
                throw new Failure('cannot create Swift target ' . $target . ': ' . $error);
            }
            foreach ($manifest['ios']['source_dirs'] as $source) {
                AndroidHost::copyTree(self::canonicalPath($plugin, $source), $targetRoot, []);
            }
            $resourcesRoot = Fs::join($targetRoot, 'Resources');
            foreach ($manifest['ios']['resource_dirs'] as $resources) {
                $error = Fs::makeDirAll($resourcesRoot);
                if ($error !== null) {
                    throw new Failure('cannot create Swift resources: ' . $error);
                }
                AndroidHost::copyTree(self::canonicalPath($plugin, $resources), $resourcesRoot, []);
            }
            if ($manifest['ios']['source_dirs'] === []) {
                Fs::writeAtomic(Fs::join($targetRoot, 'GeneratedPlugin.swift'), 'public enum ' . $target . "Plugin {}\n");
            }
            $dependencies = ['.product(name: "PamNative", package: "ios")'];
            foreach ($manifest['ios']['swift_packages'] as $package) {
                $identity = self::swiftPackageIdentity($package['url']);
                if (isset($dependenciesByUrl[$package['url']])) {
                    $existing = $dependenciesByUrl[$package['url']];
                    if ($existing['requirement']['kind'] !== $package['requirement']['kind'] || $existing['requirement']['value'] !== $package['requirement']['value']) {
                        throw new Failure('Swift package ' . $package['url'] . ' has conflicting requirements across plugins');
                    }
                } else {
                    $dependenciesByUrl[$package['url']] = $package;
                }
                foreach ($package['products'] as $product) {
                    $dependencies[] = '.product(name: ' . self::swiftString($product) . ', package: ' . self::swiftString($identity) . ')';
                }
            }
            $frameworks = array_map(static fn (string $framework): string => '.linkedFramework(' . self::swiftString($framework) . ')', $manifest['ios']['frameworks']);
            $defines = array_map(
                static fn (string $flag): string => '.define(' . self::swiftString(self::swiftOptionCondition($flag)) . ')',
                $enabledOptions[$plugin->package] ?? [],
            );
            $targets .= "        .target(\n            name: " . self::swiftString($target) . ",\n            dependencies: [" . implode(', ', $dependencies)
                . "],\n            path: " . self::swiftString('Sources/' . $target) . ','
                . ($manifest['ios']['resource_dirs'] === [] ? '' : "\n            resources: [.process(\"Resources\")],")
                . ($defines === [] ? '' : "\n            swiftSettings: [" . implode(', ', $defines) . '],')
                . ($frameworks === [] ? '' : "\n            linkerSettings: [" . implode(', ', $frameworks) . '],')
                . "\n        ),\n";
        }
        $aggregate = '.product(name: "PamNative", package: "ios")';
        if ($targetNames !== []) {
            $aggregate .= ', ' . implode(', ', array_map(self::swiftString(...), $targetNames));
        }
        // GoogleService-Info.plist configures Firebase: the aggregate target
        // bundles the plist. Firebase Messaging and its FCM token bridge come
        // only when a plugin asks for them (ADR 0034) and the app did not set
        // `ios.firebaseMessaging: false`; otherwise Firebase is only
        // configured (for SDKs such as Analytics) and push, if any, keeps
        // reporting raw APNs tokens.
        $aggregateResources = '';
        $registryInstall = '';
        if ($firebaseConfig !== null) {
            $firebase = self::IOS_FIREBASE_PACKAGE;
            if (!$firebaseMessaging) {
                $firebase['products'] = ['FirebaseCore'];
            }
            $dependenciesByUrl[$firebase['url']] ??= $firebase;
            $identity = self::swiftPackageIdentity($firebase['url']);
            foreach ($firebase['products'] as $product) {
                $aggregate .= ', .product(name: ' . self::swiftString($product) . ', package: ' . self::swiftString($identity) . ')';
            }
            $sources = Fs::join($packageRoot, 'Sources/PamNativePlugins');
            $error = Fs::copy($firebaseConfig, Fs::join($sources, 'GoogleService-Info.plist'));
            if ($error !== null) {
                throw new Failure('cannot bundle ' . Fs::display($firebaseConfig) . ' for iOS: ' . $error);
            }
            $bridgeName = $firebaseMessaging ? 'PamFirebaseMessaging' : 'PamFirebaseCore';
            $bridge = Fs::join($nativeHome, $firebaseMessaging ? self::IOS_FIREBASE_BRIDGE : self::IOS_FIREBASE_CORE_BRIDGE);
            $error = Fs::copy($bridge, Fs::join($sources, $bridgeName . '.swift'));
            if ($error !== null) {
                throw new Failure('cannot stage ' . Fs::display($bridge) . ': ' . $error);
            }
            $aggregateResources = "\n            resources: [.copy(\"GoogleService-Info.plist\")],";
            $registryInstall = $bridgeName . ".install()\n        return ";
        }
        $dictionary = static fn (array $entries): string => $entries === [] ? '[:]' : "[\n" . implode("\n", $entries) . "\n        ]";
        Fs::writeAtomic(
            Fs::join($packageRoot, 'Sources/PamNativePlugins/PamNativePlugins.swift'),
            $imports . "\npublic enum PamNativePluginRegistry {\n    public static func modules() -> [String: NativeModule] {\n        " . $registryInstall . $dictionary($moduleEntries)
            . "\n    }\n\n    public static func views() -> [String: NativeViewFactory] {\n        " . $dictionary($viewEntries) . "\n    }\n}\n",
        );
        $targets .= "        .target(\n            name: \"PamNativePlugins\",\n            dependencies: [{$aggregate}],\n            path: \"Sources/PamNativePlugins\",{$aggregateResources}\n        ),\n";
        $urls = array_map('strval', array_keys($dependenciesByUrl));
        sort($urls, SORT_STRING);
        $external = array_map(static fn (string $url): string => self::swiftPackageDeclaration($dependenciesByUrl[$url]), $urls);
        Fs::writeAtomic(
            Fs::join($packageRoot, 'Package.swift'),
            "// swift-tools-version: 5.9\n\nimport PackageDescription\n\nlet package = Package(\n    name: \"PamNativePlugins\",\n    platforms: [.iOS("
            . self::swiftString($minimumVersion) . "), .tvOS(\"15.0\")],\n    products: [.library(name: \"PamNativePlugins\", targets: [\"PamNativePlugins\"])],\n"
            . "    dependencies: [\n        .package(path: " . self::swiftString(Rust::lossy(Fs::join($nativeHome, 'ios'))) . '),'
            . ($external === [] ? '' : "\n        " . implode(",\n        ", $external) . ',')
            . "\n    ],\n    targets: [\n" . $targets . "    ]\n)\n",
        );
    }

    /** `PAM_OPTION_<FLAG>`: the Swift condition of an enabled option flag (`backgroundPlayback` → `PAM_OPTION_BACKGROUND_PLAYBACK`). */
    public static function swiftOptionCondition(string $flag): string
    {
        return 'PAM_OPTION_' . strtoupper((string) preg_replace('/(?<=.)(?=[A-Z])/', '_', $flag));
    }

    public static function swiftTargetName(int $index, string $package): string
    {
        $name = '';
        foreach (preg_split('/[^A-Za-z0-9]/', $package) ?: [] as $part) {
            $name .= ucfirst($part);
        }

        return 'PamPlugin' . $index . $name;
    }

    public static function swiftPackageIdentity(string $url): string
    {
        $slash = strrpos($url, '/');
        $name = $slash === false ? $url : substr($url, $slash + 1);
        if (!str_ends_with($name, '.git') || $name === '.git') {
            throw new Failure('cannot derive Swift package identity from ' . $url);
        }

        return strtolower(substr($name, 0, -4));
    }

    private static function swiftClassReference(string $value): string
    {
        $dot = strrpos($value, '.');

        return $dot === false ? $value : substr($value, $dot + 1);
    }

    private static function swiftPackageDeclaration(array $package): string
    {
        $url = self::swiftString($package['url']);
        $value = self::swiftString($package['requirement']['value']);

        return match ($package['requirement']['kind']) {
            1 => ".package(url: {$url}, exact: {$value})",
            2 => ".package(url: {$url}, from: {$value})",
            3 => ".package(url: {$url}, branch: {$value})",
            4 => ".package(url: {$url}, revision: {$value})",
            default => ".package(url: {$url}, .upToNextMinor(from: {$value}))",
        };
    }

    private static function pretty(mixed $value, string $label): string
    {
        // Only paths can hold bytes that are not UTF-8 (names come from JSON).
        $valid = static function (mixed $value) use (&$valid): bool {
            if (is_string($value)) {
                return preg_match('//u', $value) === 1;
            }
            if ($value instanceof JsonObject) {
                $value = array_column($value->pairs, 1);
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (!$valid($item)) {
                        return false;
                    }
                }
            }

            return true;
        };
        if (!$valid($value)) {
            throw new Failure('cannot encode ' . $label . ': path contains invalid UTF-8 characters');
        }

        return Writer::pretty($value);
    }
}
