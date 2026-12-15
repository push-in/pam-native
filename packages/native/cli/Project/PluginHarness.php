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
 *   extension.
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
    private const array TEST_SOURCES = ['java' => 'android/src/test/java', 'kotlin' => 'android/src/test/kotlin', 'resources' => 'android/src/test/resources'];
    private const array TASKS = [
        'harnessAssemble' => ['assembleDebug', "Compiles every plugin's debug library."],
        'harnessTest' => ['testDebugUnitTest', "Runs every plugin's JVM unit tests."],
        'harnessLint' => ['lintDebug', 'Lints every plugin with the lint options of its generated module.'],
    ];

    /**
     * Replaces `<root>/.pam-native/harness`. `$ownTests` adds the JVM tests and
     * `android/harness.gradle.kts` of the plugins: only for a plugin's own
     * checkout, never for the packages an application installed, whose
     * build scripts and tests PAM does not execute.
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
        self::writeIos($plugins, Fs::join($directory, self::IOS_DIRECTORY), $iosMinimumVersion, $nativeHome);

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

    /** @param list<Plugin> $plugins */
    public static function writeIos(array $plugins, string $directory, string $minimumVersion, string $nativeHome): void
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
        Fs::writeAtomic(
            Fs::join($directory, 'Package.swift'),
            "// swift-tools-version: 5.9\n// Generated by `pam-native plugin:harness`; run it again instead of editing.\n\nimport PackageDescription\n\nlet package = Package(\n"
            . "    name: \"PamNativeHarness\",\n    platforms: [.iOS(" . PluginPlans::swiftString($minimumVersion) . ")],\n"
            . "    products: [.library(name: \"PamNativeHarness\", targets: [\"PamNativeHarness\"])],\n    dependencies: [.package(path: \"PamNativePlugins\")],\n"
            . "    targets: [\n" . $targets . "        .target(\n            name: \"PamNativeHarness\",\n            dependencies: [" . implode(', ', $dependencies)
            . "],\n            path: \"Sources/PamNativeHarness\"\n        ),\n    ]\n)\n",
        );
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
