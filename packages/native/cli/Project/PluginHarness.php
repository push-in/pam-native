<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;

/**
 * `plugin:harness`: a Gradle build and a Swift package that compile plugins
 * with the code that generates an application's hosts (PluginPlans), on the
 * Pam Native SDK at `$nativeHome`. Through `vendor/bin/pam-native`, that SDK
 * is the pushinbr/pam-native release Composer installed. No application, PHP
 * runtime or C engine is involved.
 *
 * - `android/`: the SDK's `:plugin-api` and one `:pam-plugin-N` library per
 *   plugin. Each module adds a debug manifest with the permissions the CLI
 *   merges into the app. On a plugin's own checkout it also adds the JVM
 *   tests, `android/src/test/{java,kotlin,resources}` with JUnit 4, and the
 *   optional `android/harness.gradle.kts`, appended to the module script
 *   (test-only dependencies and options; application builds never use it).
 *   The aggregate tasks are `harnessAssemble`, `harnessTest` and `harnessLint`.
 * - `PamNativeHarness/`: the generated `PamNativePlugins` package, and the
 *   `PamNativeHarness` package, which also compiles the sources of every app
 *   extension. On a plugin's own checkout, the `.swift` files under
 *   `ios/Tests` become the XCTest target `<plugin target>Tests`, linked with
 *   the SDK's runtime shims (the C engine symbols PamNative references, which
 *   only an application links), so `xcodebuild test` runs them.
 */
final class PluginHarness
{
    public const string DIRECTORY = '.pam-native/harness';
    /**
     * The root Swift package. SwiftPM names a local package after its
     * directory, and `PamNativePlugins` depends on the SDK's package in
     * `<sdk>/ios`: a root directory also called `ios` takes that identity, and
     * the plugins' dependency on `PamNative` becomes a cycle through the root.
     */
    public const string IOS_DIRECTORY = 'PamNativeHarness';
    public const string JUNIT = 'junit:junit:4.13.2';
    public const string ANDROID_HOOK = 'android/harness.gradle.kts';
    public const string IOS_TESTS = 'ios/Tests';
    /** The SDK's stand-ins for the C engine, copied into the harness: SwiftPM only shares products across packages. */
    public const string IOS_TEST_SHIMS = 'PamNativeHarnessTestShims';
    private const string SDK_TEST_SHIMS = 'ios/Sources/PamNativeTestRuntimeShims';
    private const array TEST_SOURCES = ['java' => 'android/src/test/java', 'kotlin' => 'android/src/test/kotlin', 'resources' => 'android/src/test/resources'];
    private const array TASKS = [
        'harnessAssemble' => ['assembleDebug', "Compiles every plugin's debug library."],
        'harnessTest' => ['testDebugUnitTest', "Runs every plugin's JVM unit tests."],
        'harnessLint' => ['lintDebug', 'Lints every plugin with the lint options of its generated module.'],
    ];

    /**
     * Replaces `<root>/.pam-native/harness`. `$ownTests` adds the JVM tests,
     * `android/harness.gradle.kts` and the Swift tests of the plugins: only
     * for a plugin's own checkout, never for the packages an application
     * installed, whose build scripts and tests PAM does not execute.
     *
     * @param list<Plugin> $plugins
     * @return list<string> Gradle paths of the plugin modules
     */
    public static function write(array $plugins, string $root, string $iosMinimumVersion, string $nativeHome, bool $ownTests): array
    {
        $directory = Fs::join($root, self::DIRECTORY);
        if (file_exists($directory)) {
            $error = Fs::removeDirAll($directory);
            if ($error !== null) {
                throw new Failure('cannot clean plugin harness ' . Fs::display($directory) . ': ' . $error);
            }
        }
        $modules = self::writeAndroid($plugins, Fs::join($directory, 'android'), $nativeHome, $ownTests);
        self::writeIos($plugins, Fs::join($directory, self::IOS_DIRECTORY), $iosMinimumVersion, $nativeHome, $ownTests);

        return $modules;
    }

    /**
     * @param list<Plugin> $plugins
     * @return list<string> Gradle paths of the plugin modules
     */
    public static function writeAndroid(array $plugins, string $directory, string $nativeHome, bool $ownTests): array
    {
        $error = Fs::makeDirAll($directory);
        if ($error !== null) {
            throw new Failure('cannot create Android plugin harness ' . Fs::display($directory) . ': ' . $error);
        }
        $modules = PluginPlans::writeAndroidProjects($plugins, $directory);
        $repositories = [];
        $includes = '';
        foreach ($modules as [$module, $moduleDirectory, $plugin]) {
            foreach ($plugin->manifest['android']['repositories'] as $repository) {
                $repositories[$repository] = true;
            }
            $includes .= 'include(' . PluginPlans::kotlinString($module) . ")\nproject(" . PluginPlans::kotlinString($module)
                . ').projectDir = file(' . PluginPlans::kotlinString(Rust::lossy($moduleDirectory)) . ")\n";
            $script = Fs::join($moduleDirectory, 'build.gradle.kts');
            $generated = Fs::readToString($script, $error);
            if ($generated === null) {
                throw new Failure('cannot read ' . Fs::display($script) . ': ' . $error);
            }
            Fs::writeAtomic($script, $generated . self::harnessConfiguration($plugin, $moduleDirectory, $ownTests));
        }
        $repositories = array_map('strval', array_keys($repositories));
        sort($repositories, SORT_STRING);
        $declared = '';
        foreach ($repositories as $index => $repository) {
            $declared .= "        maven {\n            name = " . PluginPlans::kotlinString('pamPluginRepository' . $index)
                . "\n            url = uri(" . PluginPlans::kotlinString($repository) . ")\n        }\n";
        }
        $android = Fs::join($nativeHome, 'android');
        Fs::writeAtomic(Fs::join($directory, 'settings.gradle.kts'), "// Generated by `pam-native plugin:harness`; run it again instead of editing.\n"
            . "pluginManagement {\n    repositories {\n        google()\n        mavenCentral()\n        gradlePluginPortal()\n    }\n}\n\n"
            . "dependencyResolutionManagement {\n    repositoriesMode.set(RepositoriesMode.FAIL_ON_PROJECT_REPOS)\n    repositories {\n        google()\n        mavenCentral()\n"
            . $declared . "    }\n}\n\nrootProject.name = \"PamNativePluginHarness\"\ninclude(\":plugin-api\")\nproject(\":plugin-api\").projectDir = file("
            . PluginPlans::kotlinString(Rust::lossy(Fs::join($android, 'plugin-api'))) . ")\n" . $includes);
        // The SDK's own root build script and properties: the plugin versions
        // and Gradle settings of every application host.
        $build = self::read(Fs::join($android, 'build.gradle.kts'));
        $tasks = '';
        foreach (self::TASKS as $name => [$task, $description]) {
            $dependencies = array_map(static fn (array $module): string => PluginPlans::kotlinString($module[0] . ':' . $task), $modules);
            $tasks .= "\ntasks.register(" . PluginPlans::kotlinString($name) . ") {\n    group = \"verification\"\n    description = "
                . PluginPlans::kotlinString($description) . "\n" . ($dependencies === [] ? '' : '    dependsOn(' . implode(', ', $dependencies) . ")\n") . "}\n";
        }
        Fs::writeAtomic(Fs::join($directory, 'build.gradle.kts'), rtrim($build) . "\n\n// pam-native plugin:harness: builds stay in this directory, never in the SDK\n"
            . "// or in the plugin sources.\nsubprojects {\n    layout.buildDirectory.set(rootProject.layout.buildDirectory.dir(\"subprojects/\$name\"))\n}\n" . $tasks);
        Fs::writeAtomic(Fs::join($directory, 'gradle.properties'), self::read(Fs::join($android, 'gradle.properties')));

        return array_map(static fn (array $module): string => $module[0], $modules);
    }

    /**
     * @param list<Plugin> $plugins
     * @return list<string> the XCTest targets (`$ownTests` and `ios/Tests` only)
     */
    public static function writeIos(array $plugins, string $directory, string $minimumVersion, string $nativeHome, bool $ownTests = false): array
    {
        // Every option flag on, so the harness also compiles the opt-in code
        // that apps only get with plugins.<configKey>.<flag>: true.
        $options = [];
        foreach ($plugins as $plugin) {
            $options[$plugin->package] = array_map(static fn (array $flag): string => $flag[0], $plugin->manifest['options']['flags'] ?? []);
        }
        PluginPlans::writeIosPackageAt($plugins, Fs::join($directory, 'PamNativePlugins'), $minimumVersion, $nativeHome, null, true, $options);
        $targets = '';
        $names = [];
        foreach ($plugins as $plugin) {
            foreach ($plugin->manifest['ios']['extensions'] as $extension) {
                $name = $extension['name'];
                if (in_array($name, $names, true) || $name === 'PamNativeHarness') {
                    throw new Failure('plugin ' . $plugin->package . ' declares the iOS extension ' . $name . ', which another target already uses');
                }
                $sources = Fs::join($directory, 'Sources/' . $name);
                $error = Fs::makeDirAll($sources);
                if ($error !== null) {
                    throw new Failure('cannot create iOS extension target ' . $name . ': ' . $error);
                }
                foreach ($extension['source_dirs'] as $source) {
                    AppleHost::copyExtensionSources(PluginPlans::canonicalPath($plugin, $source), $sources);
                }
                foreach ($extension['resource_dirs'] as $resources) {
                    $error = Fs::makeDirAll(Fs::join($sources, 'Resources'));
                    if ($error !== null) {
                        throw new Failure('cannot create iOS extension resources: ' . $error);
                    }
                    AndroidHost::copyTree(PluginPlans::canonicalPath($plugin, $resources), Fs::join($sources, 'Resources'), []);
                }
                $names[] = $name;
                $targets .= "        .target(\n            name: " . PluginPlans::swiftString($name) . ",\n            path: " . PluginPlans::swiftString('Sources/' . $name)
                    . ($extension['resource_dirs'] === [] ? '' : ",\n            resources: [.process(\"Resources\")]") . "\n        ),\n";
            }
        }
        $error = Fs::makeDirAll(Fs::join($directory, 'Sources/PamNativeHarness'));
        if ($error !== null) {
            throw new Failure('cannot create the iOS plugin harness: ' . $error);
        }
        Fs::writeAtomic(Fs::join($directory, 'Sources/PamNativeHarness/PamNativeHarness.swift'), "import PamNativePlugins\n\npublic enum PamNativeHarness {}\n");
        $dependencies = ['.product(name: "PamNativePlugins", package: "PamNativePlugins")', ...array_map(PluginPlans::swiftString(...), $names)];
        $testTargets = $ownTests ? self::writeIosTests($plugins, $directory, $nativeHome) : [];
        $tests = '';
        if ($testTargets !== []) {
            $tests = "        .target(\n            name: " . PluginPlans::swiftString(self::IOS_TEST_SHIMS) . ",\n            path: " . PluginPlans::swiftString('Sources/' . self::IOS_TEST_SHIMS)
                . ",\n            publicHeadersPath: \"include\"\n        ),\n";
            foreach ($testTargets as $testTarget) {
                $tests .= "        .testTarget(\n            name: " . PluginPlans::swiftString($testTarget) . ",\n            dependencies: [\"PamNativeHarness\", "
                    . PluginPlans::swiftString(self::IOS_TEST_SHIMS) . "],\n            path: " . PluginPlans::swiftString('Tests/' . $testTarget) . "\n        ),\n";
            }
        }
        Fs::writeAtomic(
            Fs::join($directory, 'Package.swift'),
            "// swift-tools-version: 5.9\n// Generated by `pam-native plugin:harness`; run it again instead of editing.\n\nimport PackageDescription\n\nlet package = Package(\n"
            . "    name: \"PamNativeHarness\",\n    platforms: [.iOS(" . PluginPlans::swiftString($minimumVersion) . ")],\n"
            . "    products: [.library(name: \"PamNativeHarness\", targets: [\"PamNativeHarness\"])],\n    dependencies: [.package(path: \"PamNativePlugins\")],\n"
            . "    targets: [\n" . $targets . "        .target(\n            name: \"PamNativeHarness\",\n            dependencies: [" . implode(', ', $dependencies)
            . "],\n            path: \"Sources/PamNativeHarness\"\n        ),\n" . $tests . "    ]\n)\n",
        );

        return $testTargets;
    }

    /**
     * `ios/Tests` of each plugin becomes `Tests/<plugin target>Tests`, named
     * after the target the plugin's sources compile in (the one its tests
     * `@testable import`). Only `.swift` files: SwiftPM builds a target in one
     * language, and the test bundle links the SDK's runtime shims instead of
     * a plugin's own copy.
     *
     * @param list<Plugin> $plugins
     * @return list<string>
     */
    private static function writeIosTests(array $plugins, string $directory, string $nativeHome): array
    {
        $testTargets = [];
        // The index PluginPlans gives each target: plugins without an iOS
        // payload get no target and take no index.
        $iosPlugins = array_values(array_filter($plugins, static fn (Plugin $plugin): bool => PluginPlans::hasIosPayload($plugin->manifest)));
        foreach ($iosPlugins as $index => $plugin) {
            if (!is_dir(Fs::join($plugin->root, self::IOS_TESTS))) {
                continue;
            }
            $testTarget = PluginPlans::swiftTargetName($index, $plugin->package) . 'Tests';
            $copied = self::copySwiftSources(PluginPlans::canonicalPath($plugin, self::IOS_TESTS), Fs::join($directory, 'Tests/' . $testTarget));
            if ($copied > 0) {
                $testTargets[] = $testTarget;
            }
        }
        if ($testTargets !== []) {
            AndroidHost::copyTree(Fs::join($nativeHome, self::SDK_TEST_SHIMS), Fs::join($directory, 'Sources/' . self::IOS_TEST_SHIMS), []);
        }

        return $testTargets;
    }

    /** @return int the `.swift` files copied, with their subdirectories */
    private static function copySwiftSources(string $source, string $destination): int
    {
        $names = Fs::readDir($source, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($source) . ': ' . $error);
        }
        $copied = 0;
        foreach ($names as $name) {
            $path = Fs::join($source, $name);
            $type = Fs::entryType($path);
            if ($type === 'link') {
                throw new Failure('refusing symlink in plugin tests: ' . Fs::display($path));
            }
            if ($type === 'dir') {
                $copied += self::copySwiftSources($path, Fs::join($destination, $name));
            } elseif ($type === 'file' && str_ends_with($name, '.swift')) {
                $error = Fs::makeDirAll($destination);
                if ($error === null) {
                    $error = Fs::copy($path, Fs::join($destination, $name));
                }
                if ($error !== null) {
                    throw new Failure('cannot copy plugin test ' . Fs::display($path) . ': ' . $error);
                }
                $copied++;
            }
        }

        return $copied;
    }

    /**
     * After the module PluginPlans generated: a debug manifest with the
     * permissions the CLI merges into the app manifest (lint checks calls
     * against them), and the plugin's JVM tests.
     */
    private static function harnessConfiguration(Plugin $plugin, string $moduleDirectory, bool $ownTests): string
    {
        $sourceSets = '';
        $permissions = $plugin->manifest['android']['permissions'];
        if ($permissions !== []) {
            $manifest = Fs::join($moduleDirectory, 'src/debug/AndroidManifest.xml');
            $error = Fs::makeDirAll(dirname($manifest));
            if ($error !== null) {
                throw new Failure('cannot create the harness manifest of ' . $plugin->package . ': ' . $error);
            }
            $declarations = '';
            foreach ($permissions as $permission) {
                $declarations .= '    <uses-permission android:name="' . htmlspecialchars($permission, ENT_XML1 | ENT_QUOTES) . "\" />\n";
            }
            Fs::writeAtomic($manifest, "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<manifest xmlns:android=\"http://schemas.android.com/apk/res/android\">\n" . $declarations . "</manifest>\n");
            $sourceSets .= "        getByName(\"debug\") {\n            manifest.srcFile(" . PluginPlans::kotlinString(Rust::lossy($manifest)) . ")\n        }\n";
        }
        $tests = '';
        foreach ($ownTests ? self::TEST_SOURCES : [] as $kind => $path) {
            if (is_dir(Fs::join($plugin->root, $path))) {
                $tests .= '            ' . $kind . '.directories.add(' . PluginPlans::kotlinString(Rust::lossy(PluginPlans::canonicalPath($plugin, $path))) . ")\n";
            }
        }
        if ($tests !== '') {
            $sourceSets .= "        getByName(\"test\") {\n" . $tests . "        }\n";
        }
        $hook = $ownTests && is_file(Fs::join($plugin->root, self::ANDROID_HOOK)) ? self::read(PluginPlans::canonicalPath($plugin, self::ANDROID_HOOK)) : null;
        if ($sourceSets === '' && $hook === null) {
            return '';
        }
        $source = "\n// pam-native plugin:harness: the app's permissions and the plugin's JVM tests.\n";
        if ($sourceSets !== '') {
            $source .= "android {\n    sourceSets {\n" . $sourceSets . "    }\n}\n";
        }
        if ($tests !== '') {
            $source .= "\ndependencies {\n    testImplementation(" . PluginPlans::kotlinString(self::JUNIT) . ")\n}\n";
        }
        if ($hook !== null) {
            // Appended, not applied: script plugins cannot see the Android
            // Gradle plugin's types, and this keeps the `android {}` accessors.
            $source .= "\n// " . self::ANDROID_HOOK . " of " . $plugin->package . "\n" . rtrim($hook) . "\n";
        }

        return $source;
    }

    private static function read(string $path): string
    {
        $contents = Fs::readToString($path, $error);
        if ($contents === null) {
            throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
        }

        return $contents;
    }
}
