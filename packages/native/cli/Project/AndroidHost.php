<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Commands\Inspect;
use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * The generated Android project (`.pam-native/android`): the SDK host
 * template synchronized into the app, then configured from
 * `pam-native.json`, the plugins and the runtime (`sync_android_host`,
 * `configure_android`, `generate_modules`, `generate_views`).
 */
final class AndroidHost
{
    /**
     * The SDK platform the host, the plugin modules and the macrobenchmark
     * compile against (`compileSdk = 37`): Android 17, whose SDK package is
     * `platforms;android-37.0`. Apps may target 37 or lower.
     */
    public const int COMPILE_SDK = 37;
    public const string COMPILE_SDK_PLATFORM = 'android-37.0';

    private const array TEMPLATE_IGNORED = ['.gradle', 'build', '.cxx', 'local.properties'];
    private const string MANIFEST = 'app/src/main/AndroidManifest.xml';
    private const string ACTIVITY = "<activity\n            android:name=\".PamActivity\"";
    private const array OPTIONAL_PERMISSIONS = [
        'android.permission.VIBRATE',
        'android.permission.POST_NOTIFICATIONS',
        'android.permission.WAKE_LOCK',
        'android.permission.CAMERA',
        'android.permission.RECORD_AUDIO',
        'android.permission.ACCESS_FINE_LOCATION',
        'android.permission.ACCESS_COARSE_LOCATION',
        'android.permission.READ_CONTACTS',
        'android.permission.READ_EXTERNAL_STORAGE',
        'android.permission.READ_MEDIA_IMAGES',
        'android.permission.READ_MEDIA_VIDEO',
        'android.permission.READ_MEDIA_VISUAL_USER_SELECTED',
    ];
    private const string OPTIONAL_SCREEN_FEATURES = "    <uses-feature android:name=\"android.hardware.screen.portrait\" android:required=\"false\" />\n"
        . "    <uses-feature android:name=\"android.hardware.screen.landscape\" android:required=\"false\" />\n";

    /** Android ABI names (`AndroidAbi::android`) of the 32-bit ABIs. */
    private const array ABIS_32_BIT = ['armeabi-v7a', 'x86'];

    /** `sync_android_host`: the SDK template mirrored into `.pam-native/android`. */
    public static function sync(Project $project, string $nativeHome): string
    {
        $source = Fs::join($nativeHome, 'android');
        $destination = Fs::join($project->root, '.pam-native/android');
        $error = Fs::makeDirAll($destination);
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($destination) . ': ' . $error);
        }
        self::pruneTree($source, $destination, self::TEMPLATE_IGNORED);
        self::copyTree($source, $destination, self::TEMPLATE_IGNORED);

        return $destination;
    }

    /** Removes what the template no longer has (directory order, like `fs::read_dir`). */
    public static function pruneTree(string $source, string $destination, array $ignored): void
    {
        $names = Fs::readDir($destination, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($destination) . ': ' . $error);
        }
        foreach ($names as $name) {
            if (in_array($name, $ignored, true)) {
                continue;
            }
            $target = Fs::join($destination, $name);
            $expected = Fs::join($source, $name);
            $type = Fs::entryType($target);
            if ($type === 'link') {
                throw new Failure('refusing symlink in generated Android workspace: ' . Fs::display($target));
            }
            clearstatcache();
            if (!file_exists($expected)) {
                $error = $type === 'dir' ? Fs::removeDirAll($target) : Fs::removeFile($target);
                if ($error !== null) {
                    throw new Failure('cannot prune ' . Fs::display($target) . ': ' . $error);
                }
                continue;
            }
            $expectedDirectory = is_dir($expected);
            if ($type === 'dir' && $expectedDirectory) {
                self::pruneTree($expected, $target, $ignored);
            } elseif (($type === 'dir') !== $expectedDirectory) {
                $error = $type === 'dir' ? Fs::removeDirAll($target) : Fs::removeFile($target);
                if ($error !== null) {
                    throw new Failure('cannot replace ' . Fs::display($target) . ': ' . $error);
                }
            }
        }
    }

    /** `copy_tree`: copies files (with their permission bits), refusing symlinks. */
    public static function copyTree(string $source, string $destination, array $ignored): void
    {
        $names = Fs::readDir($source, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($source) . ': ' . $error);
        }
        foreach ($names as $name) {
            if (in_array($name, $ignored, true)) {
                continue;
            }
            $path = Fs::join($source, $name);
            $type = Fs::entryType($path);
            if ($type === 'link') {
                throw new Failure('refusing symlink in Pam Native SDK template: ' . Fs::display($path));
            }
            $target = Fs::join($destination, $name);
            if ($type === 'dir') {
                $error = Fs::makeDirAll($target);
                if ($error !== null) {
                    throw new Failure('cannot create ' . Fs::display($target) . ': ' . $error);
                }
                self::copyTree($path, $target, $ignored);
            } elseif ($type === 'file') {
                $error = Fs::makeDirAll(dirname($target));
                if ($error !== null) {
                    throw new Failure('cannot create parent for ' . Fs::display($target) . ': ' . $error);
                }
                $error = Fs::copyChanged($path, $target);
                if ($error !== null) {
                    throw new Failure('cannot copy ' . Fs::display($path) . ': ' . $error);
                }
            }
        }
    }

    /**
     * `pam-native.properties`, what the Gradle build reads from the CLI: paths,
     * identity, SDK levels, ABIs and the switches that gate optional native
     * code (`firebaseMessaging` compiles the FCM service in only when a
     * plugin asks for it, ADR 0034).
     */
    public static function nativeProperties(Project $project, string $nativeHome, string $runtimeRoot, string $gradleAbis, string $webAbis): string
    {
        $manifest = $project->manifest;
        $android = $manifest['android'];
        $value = PluginPlans::propertyValue(...);

        return 'nativeHome=' . $value(Rust::lossy($nativeHome))
            . "\nruntimeHome=" . $value(Rust::lossy($runtimeRoot))
            . "\nprojectRoot=" . $value(Rust::lossy($project->root))
            . "\napplicationId=" . $manifest['application_id']
            . "\ndebugApplicationIdSuffix=" . ($android['debug_application_id_suffix'] ?? '')
            . "\ndebugFirebase=" . ($android['debug_firebase'] ? 'true' : 'false')
            . "\nfirebaseMessaging=" . ($project->firebaseMessaging('android') ? 'true' : 'false')
            . "\nbenchmarkApplicationIdSuffix=" . ($android['benchmark_application_id_suffix'] ?? '')
            . "\napplicationName=" . $value($manifest['name'])
            . "\nminSdk=" . $android['min_sdk']
            . "\ntargetSdk=" . $android['target_sdk']
            . "\nversionCode=" . $manifest['version_code']
            . "\nversionName=" . $value($manifest['version_name'])
            . "\nabis=" . $gradleAbis
            . "\nwebAbis=" . $webAbis . "\n";
    }

    /** `configure_android`. @param list<string> $abis Android ABI names */
    public static function configure(Project $project, string $nativeHome, Runtime $runtime, string $workspace, array $abis): void
    {
        $sdk = Inspect::androidSdk($error) ?? throw new Failure((string) $error);
        $manifest = $project->manifest;
        $android = $manifest['android'];
        $assets = Fs::join($workspace, 'app/src/main/assets');
        // 32-bit Android runs the native app when the build has a 32-bit ABI.
        // A TV build without one still reaches 32-bit TVs through the web
        // build (PamWebActivity), carried as armeabi-v7a and x86.
        $native32Bit = array_intersect($abis, self::ABIS_32_BIT) !== [];
        if (in_array('android-tv', $manifest['targets'], true) && !$native32Bit) {
            $webFallback = WebTv::androidFallback($project->root, $assets);
        } else {
            WebTv::removeAndroidFallback($assets);
            $webFallback = false;
        }
        $webAbis = $webFallback ? implode(',', self::ABIS_32_BIT) : '';
        $gradleAbis = implode(',', $abis) . ($webAbis === '' ? '' : ',' . $webAbis);
        $value = PluginPlans::propertyValue(...);
        Fs::writeAtomic(Fs::join($workspace, 'local.properties'), 'sdk.dir=' . $value(Rust::lossy($sdk)) . "\n");
        Fs::writeAtomic(Fs::join($workspace, 'pam-native.properties'), self::nativeProperties($project, $nativeHome, $runtime->root, $gradleAbis, $webAbis));
        $res = Fs::join($workspace, 'app/src/main/res');
        AndroidResources::writeAppearance($manifest['appearance'], $res);
        AndroidResources::syncSplashLogos($project, $res);
        AndroidResources::syncIcon($android['icon'], $android['min_sdk'], $project->root, $res);
        Fs::writeAtomic(Fs::join($res, 'values/pam_safe_area.xml'), AndroidResources::safeArea($android['safe_area_bottom_fallback']));
        Fs::writeAtomic(Fs::join($res, 'values/pam_error_overlay.xml'), AndroidResources::errorOverlay($manifest['dev_error_overlay']));
        PluginPlans::generateAndroidProjects($project, $workspace);
        PluginPlans::writeLock($project);
        PluginPlans::writeIosPlan($project);
        PluginPlans::writeIosPackage($project, $nativeHome);
        $permissions = [];
        foreach ($project->plugins as $plugin) {
            foreach ($plugin->manifest['android']['permissions'] as $permission) {
                $permissions[$permission] = true;
            }
        }
        foreach ($android['permissions'] as $permission) {
            $permissions[$permission] = true;
        }
        $permissions = array_map('strval', array_keys($permissions));
        sort($permissions, SORT_STRING);
        $androidManifest = Fs::join($workspace, self::MANIFEST);
        self::syncPermissions($androidManifest, $permissions, $android['permissions']);
        self::addDeepLinks($androidManifest, $android['deep_links']);
        self::addShareTargets($androidManifest, self::shareTypes($project));
        self::addQueries($androidManifest, $android['queries']);
        self::setScreenOrientation($androidManifest, self::screenOrientation($android['orientations']));
        self::setActivityAttribute($androidManifest, 'supportsPictureInPicture', $android['picture_in_picture'] ? 'true' : null);
        self::addOpenSchemeQueries($androidManifest, $manifest['linking']['open_schemes']);
        Fs::writeAtomic(Fs::join($res, 'values/pam_linking.xml'), AndroidResources::linking($manifest['linking']['open_schemes']));
        self::configureTv($project, $workspace);
    }

    /**
     * `android_share_types`: the app's `android.shareTargets` and each
     * plugin's `share`, merged by MIME type.
     *
     * @return list<array{mime: string, multiple: bool}>
     */
    public static function shareTypes(Project $project): array
    {
        $types = array_map(static fn (string $mime): array => ['mime' => $mime, 'multiple' => true], $project->manifest['android']['share_targets']);
        foreach ($project->plugins as $plugin) {
            array_push($types, ...($plugin->shareTypes($project->manifest) ?? []));
        }
        $merged = [];
        foreach ($types as $type) {
            foreach ($merged as $index => $existing) {
                if ($existing['mime'] === $type['mime']) {
                    $merged[$index]['multiple'] = $existing['multiple'] || $type['multiple'];
                    continue 2;
                }
            }
            $merged[] = $type;
        }

        return $merged;
    }

    private static function read(string $path): string
    {
        $contents = Fs::readToString($path, $error);
        if ($contents === null) {
            throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
        }

        return $contents;
    }

    /** Removes the block between two marker lines, markers and trailing newline included. */
    private static function removeBlock(string $contents, string $start, string $end): string
    {
        $from = strpos($contents, $start);
        if ($from === false) {
            return $contents;
        }
        $offset = strpos($contents, $end, $from);
        if ($offset === false) {
            return $contents;
        }
        $to = $offset + strlen($end);
        if (($contents[$to] ?? '') === "\n") {
            $to++;
        }

        return substr_replace($contents, '', $from, $to - $from);
    }

    /** One `<queries>` VIEW intent per `linking.openSchemes` entry. */
    public static function addOpenSchemeQueries(string $manifest, array $schemes): void
    {
        $start = '        <!-- pam-native:open-schemes:start -->';
        $end = '        <!-- pam-native:open-schemes:end -->';
        $contents = self::removeBlock(self::read($manifest), $start, $end);
        if ($schemes !== []) {
            $close = strpos($contents, '    </queries>');
            if ($close === false) {
                throw new Failure('Android manifest has no queries element');
            }
            $block = $start . "\n";
            foreach ($schemes as $scheme) {
                $block .= "        <intent>\n            <action android:name=\"android.intent.action.VIEW\" />\n            <data android:scheme=\"{$scheme}\" />\n        </intent>\n";
            }
            $contents = substr_replace($contents, $block . $end . "\n", $close, 0);
        }
        Fs::writeAtomic($manifest, $contents);
    }

    /**
     * `targets: ["android-tv"]`: the TV launcher entry (LEANBACK_LAUNCHER), a
     * banner, and features that let TVs without a touch screen install it.
     */
    private static function configureTv(Project $project, string $workspace): void
    {
        $tv = $project->manifest['android']['tv'];
        Fs::writeAtomic(
            Fs::join($workspace, 'app/src/main/res/values/pam_tv.xml'),
            "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<resources>\n    <bool name=\"pam_tv_overscan\">" . ($tv['overscan'] ? 'true' : 'false') . "</bool>\n</resources>\n",
        );
        $enabled = in_array('android-tv', $project->manifest['targets'], true);
        $manifest = Fs::join($workspace, self::MANIFEST);
        self::replaceBetweenMarkers(
            $manifest,
            '    <!-- pam-native:tv-features:start -->',
            '    <!-- pam-native:tv-features:end -->',
            $enabled ? "    <uses-feature android:name=\"android.software.leanback\" android:required=\"false\" />\n    <uses-feature android:name=\"android.hardware.touchscreen\" android:required=\"false\" />\n" : '',
        );
        self::replaceBetweenMarkers(
            $manifest,
            '            <!-- pam-native:tv-launcher:start -->',
            '            <!-- pam-native:tv-launcher:end -->',
            $enabled ? "            <intent-filter>\n                <action android:name=\"android.intent.action.MAIN\" />\n                <category android:name=\"android.intent.category.LEANBACK_LAUNCHER\" />\n            </intent-filter>\n" : '',
        );
        if ($tv['banner'] === null) {
            return;
        }
        $source = Fs::join($project->root, $tv['banner']);
        if (Fs::extension($source) !== 'png' || !is_file($source)) {
            throw new Failure('android.tv.banner must be a PNG file inside the project: ' . Fs::display($source));
        }
        $resources = Fs::join($workspace, 'app/src/main/res');
        $default = Fs::join($resources, 'drawable/pam_tv_banner.xml');
        if (file_exists($default)) {
            $error = Fs::removeFile($default);
            if ($error !== null) {
                throw new Failure('cannot replace ' . Fs::display($default) . ': ' . $error);
            }
        }
        $destination = Fs::join($resources, 'drawable-xhdpi/pam_tv_banner.png');
        $error = Fs::makeDirAll(dirname($destination));
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($destination) . ': ' . $error);
        }
        $error = Fs::copy($source, $destination);
        if ($error !== null) {
            throw new Failure('cannot copy ' . Fs::display($source) . ': ' . $error);
        }
    }

    /** Replaces what lies between two marker lines (kept) with `$body`. */
    public static function replaceBetweenMarkers(string $path, string $start, string $end, string $body): void
    {
        $contents = self::read($path);
        $from = strpos($contents, $start);
        if ($from === false) {
            throw new Failure(Fs::display($path) . ' has no marker ' . Tools::trim($start));
        }
        $from += strlen($start);
        $to = strpos($contents, $end, $from);
        if ($to === false) {
            throw new Failure(Fs::display($path) . ' has no marker ' . Tools::trim($end));
        }
        Fs::writeAtomic($path, substr_replace($contents, "\n" . $body, $from, $to - $from));
    }

    /**
     * @param list<string> $permissions sorted, unique
     * @param list<string> $appPermissions the app's own `android.permissions`:
     *     its uncapped declarations win the manifest merge over a plugin
     *     library's `android:maxSdkVersion` (pam-native-bluetooth caps
     *     ACCESS_FINE_LOCATION at API 30 for its legacy scans, which used
     *     to cap the app's own precise location too)
     */
    public static function syncPermissions(string $manifest, array $permissions, array $appPermissions = []): void
    {
        $contents = self::read($manifest);
        foreach (self::OPTIONAL_PERMISSIONS as $permission) {
            if (!in_array($permission, $permissions, true)) {
                $contents = str_replace('    <uses-permission android:name="' . $permission . "\" />\n", '', $contents);
            }
        }
        if (!in_array('android.permission.READ_EXTERNAL_STORAGE', $permissions, true)) {
            $contents = str_replace("    <uses-permission\n        android:name=\"android.permission.READ_EXTERNAL_STORAGE\"\n        android:maxSdkVersion=\"32\" />\n", '', $contents);
        }
        $position = strpos($contents, '    <application');
        if ($position === false) {
            throw new Failure('Android manifest has no application element');
        }
        $declarations = '';
        foreach ($permissions as $permission) {
            if (!str_contains($contents, 'android:name="' . $permission . '"')) {
                $declarations .= self::permissionDeclaration($permission);
            }
        }
        $contents = substr_replace($contents, $declarations, $position, 0);
        foreach ($appPermissions as $permission) {
            $plain = '    <uses-permission android:name="' . $permission . "\" />\n";
            if (self::permissionDeclaration($permission) === $plain) {
                $contents = str_replace(
                    $plain,
                    "    <uses-permission\n        android:name=\"{$permission}\"\n        tools:remove=\"android:maxSdkVersion\" />\n",
                    $contents,
                );
            }
        }
        Fs::writeAtomic($manifest, $contents);
    }

    /** Legacy storage and Bluetooth permissions are capped to the releases that enforce them. */
    private static function permissionDeclaration(string $permission): string
    {
        $maxSdk = match ($permission) {
            'android.permission.WRITE_EXTERNAL_STORAGE' => 28,
            'android.permission.BLUETOOTH', 'android.permission.BLUETOOTH_ADMIN' => 30,
            default => null,
        };

        return $maxSdk === null
            ? '    <uses-permission android:name="' . $permission . "\" />\n"
            : "    <uses-permission\n        android:name=\"{$permission}\"\n        android:maxSdkVersion=\"{$maxSdk}\" />\n";
    }

    public static function addDeepLinks(string $manifest, array $links): void
    {
        $start = '            <!-- pam-native:deep-links:start -->';
        $end = '            <!-- pam-native:deep-links:end -->';
        $contents = self::removeBlock(self::read($manifest), $start, $end);
        if ($links === []) {
            Fs::writeAtomic($manifest, $contents);
            return;
        }
        $activity = strpos($contents, self::ACTIVITY);
        if ($activity === false) {
            throw new Failure('Android manifest has no PamActivity element');
        }
        $close = strpos($contents, '        </activity>', $activity);
        if ($close === false) {
            throw new Failure('PamActivity element is not closed');
        }
        $filters = $start . "\n";
        foreach ($links as $link) {
            $filters .= '            <intent-filter' . ($link['auto_verify'] ? ' android:autoVerify="true"' : '') . ">\n"
                . "                <action android:name=\"android.intent.action.VIEW\" />\n"
                . "                <category android:name=\"android.intent.category.DEFAULT\" />\n"
                . "                <category android:name=\"android.intent.category.BROWSABLE\" />\n"
                . '                <data android:scheme="' . $link['scheme'] . '"'
                . ($link['host'] !== null ? ' android:host="' . $link['host'] . '"' : '')
                . ($link['path_prefix'] !== null ? ' android:pathPrefix="' . $link['path_prefix'] . '"' : '')
                . " />\n            </intent-filter>\n";
        }
        Fs::writeAtomic($manifest, substr_replace($contents, $filters . $end . "\n", $close, 0));
    }

    /** @param list<array{mime: string, multiple: bool}> $types */
    public static function addShareTargets(string $manifest, array $types): void
    {
        $start = '            <!-- pam-native:share-targets:start -->';
        $end = '            <!-- pam-native:share-targets:end -->';
        $contents = self::read($manifest);
        $from = strpos($contents, $start);
        if ($from === false) {
            throw new Failure('Android manifest has no share-target start marker');
        }
        $to = strpos($contents, $end, $from);
        if ($to === false) {
            throw new Failure('Android manifest has no share-target end marker');
        }
        $to += strlen($end);
        $filters = $start . "\n";
        $indent = '            ';
        foreach ($types as $type) {
            $filters .= $indent . "<intent-filter>\n" . $indent . "    <action android:name=\"android.intent.action.SEND\" />\n"
                . ($type['multiple'] ? $indent . "    <action android:name=\"android.intent.action.SEND_MULTIPLE\" />\n" : '')
                . $indent . "    <category android:name=\"android.intent.category.DEFAULT\" />\n"
                . $indent . '    <data android:mimeType="' . $type['mime'] . "\" />\n" . $indent . "</intent-filter>\n";
        }
        Fs::writeAtomic($manifest, substr_replace($contents, $filters . $end, $from, $to - $from));
    }

    /** `android.queries` between the `<queries>` markers. */
    public static function addQueries(string $manifest, array $queries): void
    {
        $body = '';
        foreach ($queries['packages'] as $package) {
            $body .= '        <package android:name="' . $package . "\" />\n";
        }
        foreach ($queries['intents'] as $intent) {
            $body .= "        <intent>\n            <action android:name=\"" . $intent['action'] . "\" />\n";
            if ($intent['scheme'] !== null || $intent['mime_type'] !== null) {
                $body .= '            <data'
                    . ($intent['scheme'] !== null ? ' android:scheme="' . $intent['scheme'] . '"' : '')
                    . ($intent['mime_type'] !== null ? ' android:mimeType="' . $intent['mime_type'] . '"' : '')
                    . " />\n";
            }
            $body .= "        </intent>\n";
        }
        self::replaceBetweenMarkers($manifest, '        <!-- pam-native:queries:start -->', '        <!-- pam-native:queries:end -->', $body);
    }

    /** `android_screen_orientation` from the iOS orientation names. */
    public static function screenOrientation(array $orientations): ?string
    {
        $has = static fn (string $value): bool => in_array($value, $orientations, true);
        // iOS landscapeRight is Android's natural landscape (ROTATION_90).
        $key = ($has('portrait') ? '1' : '0') . ($has('portraitUpsideDown') ? '1' : '0') . ($has('landscapeRight') ? '1' : '0') . ($has('landscapeLeft') ? '1' : '0');

        return match ($key) {
            '1000' => 'portrait',
            '0100' => 'reversePortrait',
            '1100' => 'sensorPortrait',
            '0010' => 'landscape',
            '0001' => 'reverseLandscape',
            '0011' => 'sensorLandscape',
            default => null,
        };
    }

    /** Sets (or clears) `android:screenOrientation` and the optional screen features. */
    public static function setScreenOrientation(string $manifest, ?string $orientation): void
    {
        self::setActivityAttribute($manifest, 'screenOrientation', $orientation);
        $contents = self::read($manifest);
        $declared = str_contains($contents, self::OPTIONAL_SCREEN_FEATURES);
        if ($orientation !== null && !$declared) {
            $application = strpos($contents, '    <application');
            if ($application === false) {
                throw new Failure('Android manifest has no application element');
            }
            $contents = substr_replace($contents, self::OPTIONAL_SCREEN_FEATURES, $application, 0);
        } elseif ($orientation === null && $declared) {
            $position = (int) strpos($contents, self::OPTIONAL_SCREEN_FEATURES);
            $contents = substr_replace($contents, '', $position, strlen(self::OPTIONAL_SCREEN_FEATURES));
        } else {
            return;
        }
        Fs::writeAtomic($manifest, $contents);
    }

    /** Sets (or clears, with null) one `android:` attribute of PamActivity. */
    public static function setActivityAttribute(string $manifest, string $name, ?string $value): void
    {
        $contents = self::read($manifest);
        $activity = strpos($contents, self::ACTIVITY . "\n");
        if ($activity === false) {
            throw new Failure('Android manifest has no PamActivity element');
        }
        $activity += strlen(self::ACTIVITY . "\n");
        $openEnd = strpos($contents, '>', $activity);
        if ($openEnd === false) {
            throw new Failure('PamActivity element is not closed');
        }
        $prefix = '            android:' . $name . '="';
        $start = strpos(substr($contents, $activity, $openEnd - $activity), $prefix);
        if ($start !== false) {
            $start += $activity;
            $end = strpos($contents, "\n", $start);
            if ($end === false) {
                throw new Failure('PamActivity element is not closed');
            }
            $contents = substr_replace($contents, '', $start, $end + 1 - $start);
        }
        if ($value !== null) {
            $contents = substr_replace($contents, $prefix . $value . "\"\n", $activity, 0);
        }
        Fs::writeAtomic($manifest, $contents);
    }

    /** `generate_modules` / `generate_views`: the native bindings registries. */
    public static function generateBindings(Project $project, string $workspace): void
    {
        foreach (['modules', 'views'] as $kind) {
            $entries = '';
            $empty = true;
            foreach ([$project->manifest[$kind], ...array_map(static fn (Plugin $plugin): array => $plugin->manifest[$kind], $project->plugins)] as $bindings) {
                foreach ($bindings as $binding) {
                    $empty = false;
                    $entries .= '        put(' . Rust::debug($binding['name']) . ', ' . $binding['class'] . "(context))\n";
                }
            }
            if ($empty) {
                $entries .= "        context.applicationContext\n";
            }
            if ($kind === 'modules') {
                $source = "package dev.pam.nativeapp.modules\n\nimport android.content.Context\n\n/** Generated by `pam mobile codegen`. */\nobject GeneratedPamModules {\n"
                    . "    // Only constructs plugin modules; opt-in APIs (media3 UnstableApi) stay inside each plugin.\n"
                    . "    @android.annotation.SuppressLint(\"UnsafeOptInUsageError\")\n"
                    . "    fun create(context: Context): Map<String, NativeModule> = buildMap {\n";
                $target = 'app/src/main/java/dev/pam/nativeapp/modules/GeneratedPamModules.kt';
            } else {
                $source = "package dev.pam.nativeapp.views\n\nimport android.content.Context\n\n/** Generated by `pam mobile codegen`. */\nobject GeneratedPamViews {\n"
                    . "    fun create(context: Context): Map<String, NativeViewFactory> = buildMap {\n";
                $target = 'app/src/main/java/dev/pam/nativeapp/views/GeneratedPamViews.kt';
            }
            Fs::writeAtomic(Fs::join($workspace, $target), $source . $entries . "    }\n}\n");
        }
    }

    /** `generate_typed_contracts`: runs `vendor/bin/pam-native-contracts` when configured. */
    public static function generateTypedContracts(Project $project): void
    {
        $configuration = Fs::join($project->root, 'pam-native.contracts.php');
        if (!is_file($configuration)) {
            return;
        }
        $generator = Fs::join($project->root, 'vendor/bin/pam-native-contracts');
        if (!is_file($generator)) {
            throw new Failure(Fs::display($configuration) . ' exists but ' . Fs::display($generator) . ' is missing; run `pam composer install`');
        }
        $status = Process::status('php', [$generator], false, $project->root);
        if (is_string($status)) {
            throw new Failure('cannot start typed contract generator: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('typed contract generator exited with ' . Rust::exitStatus($status));
        }
    }
}
