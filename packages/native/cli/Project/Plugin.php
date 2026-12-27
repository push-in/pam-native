<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\ValueDeserializer;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;
use Pam\Native\Protocol;

/** A Composer package that ships `pam-native.plugin.json`. */
final class Plugin
{
    public const int PROTOCOL_VERSION = 1;
    public const array CAPABILITIES = [
        'compiler.freeze.v1',
        'plugins.composer.v1',
        'renderer.incremental.v1',
        'runtime.modules.v1',
        'wire.binary.v1',
    ];
    private const int MAX_FILE_BYTES = 8 * 1024 * 1024;
    private const int MANIFEST_MAX_BYTES = 1024 * 1024;
    private const int SHARE_MAX_TYPES = 16;
    private const int MAX_OPTIONS = 32;
    private const int FIELD_MAX_BYTES = 4096;
    /** Types of `options.fields` values (`int` is 32-bit, like an Android integer resource). */
    public const array FIELD_TYPES = ['bool', 'int', 'string', 'url'];

    private function __construct(
        public readonly string $package,
        public readonly string $packageVersion,
        public readonly string $root,
        public readonly string $descriptor,
        public readonly string $descriptorDigest,
        public readonly ?string $idlDigest,
        public readonly array $manifest,
    ) {
    }

    /** @return list<array> Composer packages from installed.json */
    public static function installedPackages(string $path): array
    {
        $contents = Fs::readToString($path, $error);
        if ($contents === null) {
            throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
        }
        try {
            return Deserializer::fromStr($contents, Schema::composerInstalled());
        } catch (JsonError $error) {
            throw new Failure('invalid ' . Fs::display($path) . ': ' . $error->getMessage());
        }
    }

    /** `installed_pam_native_version`. */
    public static function installedPamNativeVersion(string $root): string
    {
        foreach (self::installedPackages(Fs::join($root, 'vendor/composer/installed.json')) as $package) {
            if ($package['name'] === 'pushinbr/pam-native') {
                return $package['version'];
            }
        }

        throw new Failure('Composer package pushinbr/pam-native is not installed');
    }

    /** `installed_release_version`: branch installs check against the CLI release. */
    public static function installedReleaseVersion(string $version): array
    {
        $release = str_starts_with($version, 'v') ? substr($version, 1) : $version;
        if (str_starts_with($release, 'dev-') || str_ends_with($release, '-dev')) {
            $release = Protocol::SDK_VERSION;
        }
        $parsed = Validate::releaseVersion($release, $error);
        if ($parsed === null) {
            throw new Failure((string) $error);
        }

        return $parsed;
    }

    /** @return list<self> */
    public static function discover(string $root, array $app): array
    {
        $composerDirectory = Fs::join($root, 'vendor/composer');
        $installedPath = Fs::join($composerDirectory, 'installed.json');
        clearstatcache();
        if (!is_file($installedPath)) {
            return [];
        }
        $size = @filesize($installedPath);
        if ($size === false) {
            throw new Failure('cannot inspect ' . Fs::display($installedPath) . ': ' . Fs::errorText($installedPath));
        }
        if ($size > self::MAX_FILE_BYTES) {
            throw new Failure('Composer metadata ' . Fs::display($installedPath) . ' exceeds the 8 MiB safety limit');
        }
        $packages = self::installedPackages($installedPath);
        $resolvedComposer = Fs::canonicalize($composerDirectory, $error);
        if ($resolvedComposer === null) {
            throw new Failure('cannot resolve Composer directory ' . Fs::display($composerDirectory) . ': ' . $error);
        }
        $vendor = Fs::canonicalize(Fs::join($root, 'vendor'), $error);
        if ($vendor === null) {
            throw new Failure('cannot resolve Composer vendor directory: ' . $error);
        }
        $currentText = Protocol::SDK_VERSION;
        foreach ($packages as $package) {
            if ($package['name'] === 'pushinbr/pam-native') {
                $currentText = $package['version'];
                break;
            }
        }
        $current = self::installedReleaseVersion($currentText);
        $plugins = [];
        foreach ($packages as $package) {
            $descriptorPath = $package['extra']['pam_native']['plugin'] ?? null;
            if ($descriptorPath === null) {
                continue;
            }
            $name = $package['name'];
            $installPath = $package['install_path'];
            if ($installPath === null) {
                throw new Failure('Pam Native plugin package ' . $name . ' has no Composer install-path');
            }
            if (!Validate::composerPackage($name)) {
                throw new Failure('Pam Native plugin package name ' . Rust::debug($name) . ' is invalid');
            }
            $invalid = Validate::composerInstallPath($installPath) ?? Validate::relativePath($descriptorPath);
            if ($invalid !== null) {
                throw new Failure($invalid);
            }
            $packagePath = Fs::join($resolvedComposer, $installPath);
            $packageRoot = Fs::canonicalize($packagePath, $error);
            if ($packageRoot === null) {
                throw new Failure('cannot resolve Composer package ' . $name . ' at ' . Fs::display($packagePath) . ': ' . $error);
            }
            if (!is_dir($packageRoot)) {
                throw new Failure('Composer package ' . $name . ' install path is not a directory');
            }
            if (!Fs::startsWith($packageRoot, $vendor)) {
                throw new Failure('Composer package ' . $name . ' install path escapes the project vendor directory');
            }
            $plugins[] = self::load($package, $packageRoot, $descriptorPath, $app, $current, $currentText);
        }
        // Rust's sort_by is stable, like usort since PHP 8.0.
        usort($plugins, static fn (self $left, self $right): int => strcmp($left->package, $right->package));
        self::validateBindings($app, $plugins);
        self::validateConfig($app, $plugins);

        return $plugins;
    }

    /**
     * The plugin that a package root ships: its own `composer.json` and
     * descriptor, checked against the pushinbr/pam-native release Composer
     * installed in that package (this SDK when nothing is installed there).
     */
    public static function fromPackage(string $path): self
    {
        $root = Fs::canonicalize($path, $error);
        if ($root === null || !is_dir($root)) {
            throw new Failure('cannot resolve plugin package ' . Fs::display($path) . ($error === null ? '' : ': ' . $error));
        }
        $composerPath = Fs::join($root, 'composer.json');
        $contents = Fs::readToString($composerPath, $error);
        if ($contents === null) {
            throw new Failure('cannot read ' . Fs::display($composerPath) . ': ' . $error);
        }
        try {
            $package = Deserializer::fromStr($contents, Schema::composerPackage());
        } catch (JsonError $error) {
            throw new Failure('invalid ' . Fs::display($composerPath) . ': ' . $error->getMessage());
        }
        $descriptorPath = $package['extra']['pam_native']['plugin'] ?? null;
        if ($descriptorPath === null) {
            throw new Failure(Fs::display($composerPath) . ' declares no Pam Native plugin; set extra.pam-native.plugin to its descriptor');
        }
        if (!Validate::composerPackage($package['name'])) {
            throw new Failure('Pam Native plugin package name ' . Rust::debug($package['name']) . ' is invalid');
        }
        $invalid = Validate::relativePath($descriptorPath);
        if ($invalid !== null) {
            throw new Failure($invalid);
        }
        $currentText = is_file(Fs::join($root, 'vendor/composer/installed.json')) ? self::installedPamNativeVersion($root) : Protocol::SDK_VERSION;
        $plugin = self::load($package, $root, $descriptorPath, null, self::installedReleaseVersion($currentText), $currentText);
        self::validateBindings(['modules' => [], 'views' => []], [$plugin]);

        return $plugin;
    }

    /**
     * Reads, parses and validates the descriptor of a Composer package.
     *
     * @param array $package a ComposerPackage (Schema::composerPackage)
     * @param array|null $app the application manifest; null checks the plugin on its own
     */
    private static function load(array $package, string $packageRoot, string $descriptorPath, ?array $app, array $current, string $currentText): self
    {
        $name = $package['name'];
        $descriptor = Fs::canonicalize(Fs::join($packageRoot, $descriptorPath), $error);
        if ($descriptor === null) {
            throw new Failure('cannot resolve Pam Native plugin descriptor for ' . $name . ': ' . $error);
        }
        if (!Fs::startsWith($descriptor, $packageRoot)) {
            throw new Failure('Pam Native plugin descriptor for ' . $name . ' escapes its Composer package');
        }
        $descriptorSize = @filesize($descriptor);
        if ($descriptorSize === false) {
            throw new Failure('cannot inspect ' . Fs::display($descriptor) . ': ' . Fs::errorText($descriptor));
        }
        if (!is_file($descriptor) || $descriptorSize > self::MANIFEST_MAX_BYTES) {
            throw new Failure('Pam Native plugin descriptor for ' . $name . ' must be a file no larger than 1 MiB');
        }
        $bytes = Fs::read($descriptor, $error);
        if ($bytes === null) {
            throw new Failure('cannot read ' . Fs::display($descriptor) . ': ' . $error);
        }
        try {
            $manifest = Deserializer::fromSlice($bytes, Schema::plugin());
        } catch (JsonError $error) {
            throw new Failure('invalid ' . Fs::display($descriptor) . ': ' . $error->getMessage());
        }
        // A plugin checked on its own (`plugin:harness`) targets its own platform minimums.
        $app ??= ['android' => ['min_sdk' => $manifest['android']['min_sdk']], 'ios' => ['minimum_version' => $manifest['ios']['minimum_version']]];
        self::validateManifest($name, $packageRoot, $manifest, $app, $current, $currentText);
        $coupled = [];
        foreach ($package['require'] as [$dependency]) {
            if (str_starts_with($dependency, 'pushinbr/pam-native-') && $dependency !== 'pushinbr/pam-native') {
                $coupled[] = $dependency;
            }
        }
        if ($coupled !== []) {
            throw new Failure('plugin ' . $name . ' depends on sibling PAM Native plugins: ' . implode(', ', $coupled)
                . '; depend only on pushinbr/pam-native and negotiate public capabilities instead');
        }
        $idlDigest = $manifest['idl'] === null ? null : self::digestIdl($name, $packageRoot, $manifest['idl']);

        return new self($name, $package['version'], $packageRoot, $descriptor, hash('sha256', $bytes), $idlDigest, $manifest);
    }

    private static function digestIdl(string $package, string $root, string $path): string
    {
        $resolved = Fs::canonicalize(Fs::join($root, $path), $error);
        if ($resolved === null) {
            throw new Failure('plugin ' . $package . ' IDL ' . Fs::display($path) . ' cannot be resolved: ' . $error);
        }
        if (!Fs::startsWith($resolved, $root) || !is_file($resolved)) {
            throw new Failure('plugin ' . $package . ' IDL ' . Fs::display($path) . ' must be a package file');
        }
        if ((int) filesize($resolved) > self::MANIFEST_MAX_BYTES) {
            throw new Failure('plugin ' . $package . ' IDL exceeds the one MiB safety limit');
        }
        $bytes = Fs::read($resolved, $error);
        if ($bytes === null) {
            throw new Failure('cannot read plugin ' . $package . ' IDL: ' . $error);
        }

        return hash('sha256', $bytes);
    }

    /** @param list<self> $plugins */
    private static function validateBindings(array $app, array $plugins): void
    {
        $modules = [];
        foreach ($app['modules'] as $module) {
            $modules["\0" . $module['name']] = true;
        }
        $views = [];
        foreach ($app['views'] as $view) {
            $views["\0" . $view['name']] = true;
        }
        foreach ($plugins as $plugin) {
            foreach ($plugin->manifest['modules'] as $module) {
                if (isset($modules["\0" . $module['name']])) {
                    throw new Failure('duplicate native module name ' . Rust::debug($module['name']) . ' introduced by plugin ' . $plugin->package);
                }
                $modules["\0" . $module['name']] = true;
            }
            foreach ($plugin->manifest['views'] as $view) {
                if (isset($views["\0" . $view['name']])) {
                    throw new Failure('duplicate native view name ' . Rust::debug($view['name']) . ' introduced by plugin ' . $plugin->package);
                }
                $views["\0" . $view['name']] = true;
            }
        }
    }

    /** @param list<self> $plugins */
    private static function validateConfig(array $app, array $plugins): void
    {
        $keys = [];
        $targets = [];
        foreach ($plugins as $plugin) {
            $share = $plugin->manifest['share'];
            if ($share === null) {
                continue;
            }
            if (!Validate::configKey($share['config_key'])) {
                throw new Failure('plugin ' . $plugin->package . ' share configKey ' . Rust::debug($share['config_key']) . ' must be a lowerCamelCase identifier');
            }
            $other = $keys["\0" . $share['config_key']] ?? null;
            if ($other !== null) {
                throw new Failure('plugins ' . $other . ' and ' . $plugin->package . ' both use the configuration key ' . Rust::debug($share['config_key']));
            }
            $keys["\0" . $share['config_key']] = $plugin->package;
            $plugin->shareTypes($app);
        }
        foreach ($plugins as $plugin) {
            $options = $plugin->manifest['options'];
            if ($options === null) {
                continue;
            }
            $other = $keys["\0" . $options['config_key']] ?? null;
            if ($other !== null) {
                throw new Failure('plugins ' . $other . ' and ' . $plugin->package . ' both use the configuration key ' . Rust::debug($options['config_key']));
            }
            $keys["\0" . $options['config_key']] = $plugin->package;
            self::validateOptionConfig($app, $plugin, $options);
            foreach ($options['fields'] as [$name, $field]) {
                foreach ([
                    'Android resource' => $field['android']['resource'],
                    'Android manifest placeholder' => $field['android']['manifest_placeholder'],
                    'Info.plist key' => $field['ios']['plist_key'],
                ] as $kind => $target) {
                    if ($target === null) {
                        continue;
                    }
                    $owner = $targets["\0" . $kind . "\0" . $target] ?? null;
                    if ($owner !== null && $owner !== $plugin->package) {
                        throw new Failure('plugins ' . $owner . ' and ' . $plugin->package . ' both write the ' . $kind . ' ' . Rust::debug($target));
                    }
                    $targets["\0" . $kind . "\0" . $target] = $plugin->package;
                }
            }
        }
        foreach ($app['plugins'] as [$key]) {
            if (!isset($keys["\0" . $key])) {
                throw new Failure(Project::MANIFEST_NAME . ' plugins.' . $key . ' is not used by any installed plugin');
            }
        }
    }

    /**
     * `plugins.<configKey>` of a plugin with options: an object of its
     * declared flags, each true or false, and of its value fields, each of
     * the field's type; every required field must be there.
     */
    private static function validateOptionConfig(array $app, self $plugin, array $options): void
    {
        $label = Project::MANIFEST_NAME . ' plugins.' . $options['config_key'];
        $flags = array_map(static fn (array $flag): string => $flag[0], $options['flags']);
        $fields = [];
        foreach ($options['fields'] as [$name, $field]) {
            $fields[$name] = $field;
        }
        $declared = [...$flags, ...array_map('strval', array_keys($fields))];
        $config = self::appConfig($app, $options['config_key']);
        if ($config !== null && !$config instanceof JsonObject) {
            throw new Failure($label . ' must be an object of option ' . ($fields === [] ? 'flags' : 'flags and fields') . ' for plugin ' . $plugin->package);
        }
        foreach ($config->pairs ?? [] as [$name, $value]) {
            if (in_array($name, $flags, true)) {
                if (!is_bool($value)) {
                    throw new Failure($label . '.' . $name . ' must be true or false');
                }
                continue;
            }
            if (!isset($fields[$name])) {
                throw new Failure($label . '.' . $name . ' is not an option of plugin ' . $plugin->package . '; it declares ' . implode(', ', $declared));
            }
            $error = self::fieldValueError($fields[$name], $value);
            if ($error !== null) {
                throw new Failure($label . '.' . $name . ' ' . $error);
            }
        }
        foreach ($fields as $name => $field) {
            if ($field['required'] && !($config?->has((string) $name) ?? false)) {
                throw new Failure($label . '.' . $name . ' is required by plugin ' . $plugin->package
                    . ($field['description'] === null ? '' : ' (' . $field['description'] . ')'));
            }
        }
        foreach ($options['flags'] as [$flag, $option]) {
            if (($config?->has($flag) ?? false) !== true || $config->get($flag) !== true) {
                continue;
            }
            foreach ($option['requires'] as $name) {
                if (!$config->has($name) && $fields[$name]['default'] === null) {
                    throw new Failure($label . '.' . $name . ' is required by plugin ' . $plugin->package . ' when ' . $flag . ' is true'
                        . ($fields[$name]['description'] === null ? '' : ' (' . $fields[$name]['description'] . ')'));
                }
            }
        }
    }

    /** The application's `plugins.<key>` value, or null when it sets none. */
    private static function appConfig(array $app, string $key): mixed
    {
        $config = null;
        foreach ($app['plugins'] as [$name, $value]) {
            if ($name === $key) {
                $config = $value;
            }
        }

        return $config;
    }

    /**
     * The value of each option field that has one, in declaration order: the
     * application's, else the field's default. Without an application (the
     * plugin harness) every field gets its default or a sample of its type,
     * so the plugin builds with all its resources and placeholders.
     *
     * @return list<array{name: string, type: string, value: bool|int|string, resource: ?string, manifest_placeholder: ?string, plist_key: ?string}>
     */
    public function fieldValues(?array $app): array
    {
        $options = $this->manifest['options'];
        if ($options === null) {
            return [];
        }
        $config = $app === null ? null : self::appConfig($app, $options['config_key']);
        $values = [];
        foreach ($options['fields'] as [$name, $field]) {
            $value = $config instanceof JsonObject && $config->has($name) ? $config->get($name) : $field['default'];
            if ($value === null && $app === null) {
                $value = match ($field['type']) {
                    'bool' => false,
                    'int' => 0,
                    'string' => 'harness',
                    'url' => 'https://example.invalid/',
                };
            }
            if ($value === null) {
                continue;
            }
            $values[] = [
                'name' => $name,
                'type' => $field['type'],
                'value' => $value,
                'resource' => $field['android']['resource'],
                'manifest_placeholder' => $field['android']['manifest_placeholder'],
                'plist_key' => $field['ios']['plist_key'],
            ];
        }

        return $values;
    }

    /**
     * MIME types this plugin receives through share sheets after the app's
     * `plugins.<configKey>` configuration (`plugin_share::resolve`).
     *
     * @return list<array{mime: string, multiple: bool}>|null
     */
    public function shareTypes(array $app): ?array
    {
        $share = $this->manifest['share'];
        if ($share === null) {
            return null;
        }
        $label = 'plugins.' . $share['config_key'];
        $config = null;
        foreach ($app['plugins'] as [$key, $value]) {
            if ($key === $share['config_key']) {
                try {
                    $config = ValueDeserializer::deserialize(Schema::shareConfig(), $value);
                } catch (JsonError $error) {
                    throw new Failure('invalid pam-native.json ' . $label . ' for plugin ' . $this->package . ': ' . $error->getMessage());
                }
            }
        }
        $accept = $config['accept'] ?? $share['accept'];
        $multiple = $config['multiple'] ?? $share['multiple'];
        if ($accept === [] || count($accept) > self::SHARE_MAX_TYPES) {
            throw new Failure($label . ' accept for plugin ' . $this->package . ' must list 1 to ' . self::SHARE_MAX_TYPES . ' MIME types');
        }
        $types = [];
        foreach ($accept as $mime) {
            if (!Validate::mimeType($mime) || $mime !== strtolower($mime)) {
                throw new Failure($label . ' accept for plugin ' . $this->package . ' has invalid MIME type ' . Rust::debug($mime) . '; use lowercase type/subtype');
            }
            foreach ($types as $existing) {
                if ($existing['mime'] === $mime) {
                    throw new Failure($label . ' accept for plugin ' . $this->package . ' lists ' . Rust::debug($mime) . ' twice');
                }
            }
            $types[] = ['mime' => $mime, 'multiple' => false];
        }
        if (is_bool($multiple)) {
            foreach ($types as $index => $type) {
                $types[$index]['multiple'] = $multiple;
            }
        } else {
            foreach ($multiple as $mime) {
                $found = false;
                foreach ($types as $index => $type) {
                    if ($type['mime'] === $mime) {
                        $types[$index]['multiple'] = true;
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    throw new Failure($label . ' multiple for plugin ' . $this->package . ' lists ' . Rust::debug($mime) . ', which is not in accept');
                }
            }
        }

        return $types;
    }

    /** @param array{0: int, 1: int, 2: int} $current */
    public static function validateManifest(string $package, string $root, array $manifest, array $app, array $current, string $currentText): void
    {
        if ($manifest['version'] !== 1) {
            throw new Failure('plugin ' . $package . ' uses unsupported manifest version ' . $manifest['version'] . '; expected 1');
        }
        if ($manifest['protocol'] !== self::PROTOCOL_VERSION) {
            throw new Failure('plugin ' . $package . ' requires protocol ' . $manifest['protocol'] . ', but this SDK implements ' . self::PROTOCOL_VERSION);
        }
        self::validateCapabilities($package, 'required', $manifest['capabilities']['required']);
        self::validateCapabilities($package, 'optional', $manifest['capabilities']['optional']);
        $missing = array_values(array_filter(
            $manifest['capabilities']['required'],
            static fn (string $capability): bool => !in_array($capability, self::CAPABILITIES, true),
        ));
        if ($missing !== []) {
            throw new Failure('plugin ' . $package . ' requires unavailable capabilities: ' . implode(', ', $missing));
        }
        $minimum = Validate::releaseVersion($manifest['pam_native']['minimum'], $error);
        if ($minimum === null) {
            throw new Failure('plugin ' . $package . ' has invalid pamNative.minimum: ' . $error);
        }
        $maximum = Validate::releaseVersion($manifest['pam_native']['maximum_exclusive'], $error);
        if ($maximum === null) {
            throw new Failure('plugin ' . $package . ' has invalid pamNative.maximumExclusive: ' . $error);
        }
        if ($minimum >= $maximum) {
            throw new Failure('plugin ' . $package . ' compatibility minimum must be lower than maximumExclusive');
        }
        if ($current < $minimum || $current >= $maximum) {
            throw new Failure('plugin ' . $package . ' supports Pam Native ' . $manifest['pam_native']['minimum'] . ' through '
                . $manifest['pam_native']['maximum_exclusive'] . ', exclusive; installed SDK is ' . $currentText);
        }
        $provider = $manifest['php']['provider'];
        if ($provider !== null && !Validate::phpClassName($provider)) {
            throw new Failure('plugin ' . $package . ' has invalid PHP provider ' . Rust::debug($provider));
        }
        $android = $manifest['android'];
        if ($android['min_sdk'] < Project::ANDROID_MIN_SDK_FLOOR || $android['min_sdk'] > $app['android']['min_sdk']) {
            throw new Failure('plugin ' . $package . ' requires Android minSdk ' . $android['min_sdk'] . ', but the app uses '
                . $app['android']['min_sdk'] . '; plugin minSdk must be between ' . Project::ANDROID_MIN_SDK_FLOOR . ' and the app minSdk');
        }
        if ($android['namespace'] !== null && !Validate::applicationId($android['namespace'])) {
            throw new Failure('plugin ' . $package . ' has invalid Android namespace ' . Rust::debug($android['namespace']));
        }
        foreach ($android['permissions'] as $permission) {
            if (!Validate::androidPermission($permission)) {
                throw new Failure('plugin ' . $package . ' has invalid Android permission ' . Rust::debug($permission));
            }
        }
        foreach ($android['repositories'] as $repository) {
            if (!str_starts_with($repository, 'https://') || strpbrk($repository, "\n\r\0\"") !== false || strlen($repository) > 2048) {
                throw new Failure('plugin ' . $package . ' repository URLs must use HTTPS and contain no control characters');
            }
        }
        foreach ($android['dependencies'] as $dependency) {
            if (!Validate::mavenCoordinate($dependency)) {
                throw new Failure('plugin ' . $package . ' has invalid Maven dependency ' . Rust::debug($dependency));
            }
        }
        foreach (self::androidPaths($android) as $path) {
            self::validatePath($package, $root, $path);
        }
        $ios = $manifest['ios'];
        $pluginIos = Validate::iosVersion($ios['minimum_version']);
        if ($pluginIos === null) {
            throw new Failure('plugin ' . $package . ' has invalid iOS minimumVersion ' . Rust::debug($ios['minimum_version']) . '; expected major.minor');
        }
        // An iOS minimum above the app's only blocks iOS work (Project::requireIosPluginMinimum):
        // Android builds and the doctors go on, and `doctor --fix` raises it (#785).
        $directories = [...$ios['source_dirs'], ...$ios['resource_dirs']];
        foreach ($ios['extensions'] as $extension) {
            array_push($directories, ...$extension['source_dirs'], ...$extension['resource_dirs']);
        }
        foreach (self::iosPaths($ios) as $path) {
            self::validatePath($package, $root, $path);
            $expectsDirectory = false;
            foreach ($directories as $directory) {
                $expectsDirectory = $expectsDirectory || Fs::same($directory, $path);
            }
            if ($expectsDirectory && !is_dir(Fs::join($root, $path))) {
                throw new Failure('plugin ' . $package . ' iOS path ' . Fs::display($path) . ' must be a directory');
            }
        }
        self::validateIosIntegration($package, $ios);
        self::validateIosExtensions($package, self::declaredIosExtensions($manifest));
        if ($manifest['idl'] !== null) {
            self::validatePath($package, $root, $manifest['idl']);
            if (!is_file(Fs::join($root, $manifest['idl']))) {
                throw new Failure('plugin ' . $package . ' IDL ' . Fs::display($manifest['idl']) . ' must be a file');
            }
        }
        foreach (['module' => $manifest['modules'], 'view' => $manifest['views']] as $kind => $bindings) {
            foreach ($bindings as $binding) {
                if (!Validate::moduleName($binding['name'])) {
                    throw new Failure('plugin ' . $package . ' ' . $kind . ' name ' . Rust::debug($binding['name']) . ' must use lowercase letters, digits, dots, _ or -');
                }
                if (!Validate::className($binding['class'])) {
                    throw new Failure('plugin ' . $package . ' has invalid Kotlin ' . $kind . ' class ' . Rust::debug($binding['class']));
                }
                if ($binding['ios_class'] !== null && !Validate::swiftClassName($binding['ios_class'])) {
                    throw new Failure('plugin ' . $package . ' has invalid Swift ' . $kind . ' class ' . Rust::debug($binding['ios_class']));
                }
            }
        }
        self::validateOptions($package, $root, $manifest['options']);
    }

    /**
     * `options`: capabilities an app turns on in `plugins.<configKey>`, each
     * one an Android manifest fragment, an Info.plist fragment, an
     * entitlements fragment and/or iOS app extensions that only the apps
     * enabling it receive (ADR 0022, entitlements: ADR 0034).
     */
    private static function validateOptions(string $package, string $root, ?array $options): void
    {
        if ($options === null) {
            return;
        }
        if (!Validate::configKey($options['config_key'])) {
            throw new Failure('plugin ' . $package . ' options configKey ' . Rust::debug($options['config_key']) . ' must be a lowerCamelCase identifier');
        }
        if (($options['flags'] === [] && $options['fields'] === []) || count($options['flags']) > self::MAX_OPTIONS || count($options['fields']) > self::MAX_OPTIONS) {
            throw new Failure('plugin ' . $package . ' options must declare 1 to ' . self::MAX_OPTIONS . ' flags'
                . ($options['fields'] === [] ? '' : ' and at most ' . self::MAX_OPTIONS . ' fields'));
        }
        foreach ($options['flags'] as [$name, $option]) {
            $label = 'plugin ' . $package . ' option ' . Rust::debug($name);
            if (!Validate::configKey($name)) {
                throw new Failure($label . ' must be a lowerCamelCase identifier');
            }
            $description = $option['description'];
            if ($description !== null && ($description === '' || strlen($description) > 512 || strpbrk($description, "\n\r\0") !== false)) {
                throw new Failure($label . ' description must be one line of at most 512 bytes');
            }
            $fields = array_map(static fn (array $field): string => $field[0], $options['fields']);
            if (array_diff($option['requires'], $fields) !== [] || array_unique($option['requires']) !== $option['requires']) {
                throw new Failure($label . ' requires must name fields of the same options, each once');
            }
            $manifest = $option['android']['manifest'];
            $infoPlist = $option['ios']['info_plist'];
            $entitlements = $option['ios']['entitlements'];
            $extensions = $option['ios']['extensions'];
            if ($manifest === null && $infoPlist === null && $entitlements === null && $extensions === []) {
                throw new Failure($label . ' must declare android.manifest, ios.infoPlist, ios.entitlements or ios.extensions');
            }
            foreach ($extensions as $extension) {
                foreach ([...$extension['source_dirs'], ...$extension['resource_dirs']] as $path) {
                    self::validatePath($package, $root, $path);
                    if (!is_dir(Fs::join($root, $path))) {
                        throw new Failure($label . ' iOS path ' . Fs::display($path) . ' must be a directory');
                    }
                }
                foreach ([$extension['entitlements'], $extension['info_plist']] as $path) {
                    if ($path === null) {
                        continue;
                    }
                    self::validatePath($package, $root, $path);
                    if (!is_file(Fs::join($root, $path))) {
                        throw new Failure($label . ' path ' . Fs::display($path) . ' must be a file');
                    }
                }
            }
            foreach ([$manifest, $infoPlist, $entitlements] as $path) {
                if ($path === null) {
                    continue;
                }
                self::validatePath($package, $root, $path);
                if (!is_file(Fs::join($root, $path))) {
                    throw new Failure($label . ' path ' . Fs::display($path) . ' must be a file');
                }
            }
        }
        $flags = array_map(static fn (array $flag): string => $flag[0], $options['flags']);
        $targets = [];
        foreach ($options['fields'] as [$name, $field]) {
            self::validateField($package, $name, $field, $flags);
            foreach (['android.resource' => $field['android']['resource'], 'android.manifestPlaceholder' => $field['android']['manifest_placeholder'], 'ios.plistKey' => $field['ios']['plist_key']] as $kind => $target) {
                if ($target !== null && isset($targets[$kind . "\0" . $target])) {
                    throw new Failure('plugin ' . $package . ' option fields ' . Rust::debug($targets[$kind . "\0" . $target]) . ' and ' . Rust::debug($name) . ' both use ' . $kind . ' ' . Rust::debug($target));
                }
                if ($target !== null) {
                    $targets[$kind . "\0" . $target] = $name;
                }
            }
        }
    }

    /** A value field of `options.fields`: its type, default and where prepare writes it. */
    private static function validateField(string $package, string $name, array $field, array $flags): void
    {
        $label = 'plugin ' . $package . ' option field ' . Rust::debug($name);
        if (!Validate::configKey($name)) {
            throw new Failure($label . ' must be a lowerCamelCase identifier');
        }
        if (in_array($name, $flags, true)) {
            throw new Failure($label . ' has the name of one of its flags');
        }
        if (!in_array($field['type'], self::FIELD_TYPES, true)) {
            throw new Failure($label . ' type must be one of ' . implode(', ', self::FIELD_TYPES) . ', got ' . Rust::debug($field['type']));
        }
        $description = $field['description'];
        if ($description !== null && ($description === '' || strlen($description) > 512 || strpbrk($description, "\n\r\0") !== false)) {
            throw new Failure($label . ' description must be one line of at most 512 bytes');
        }
        if ($field['required'] && $field['default'] !== null) {
            throw new Failure($label . ' is required, so it cannot have a default');
        }
        if ($field['default'] !== null) {
            $error = self::fieldValueError($field, $field['default']);
            if ($error !== null) {
                throw new Failure($label . ' default ' . $error);
            }
        }
        $resource = $field['android']['resource'];
        $placeholder = $field['android']['manifest_placeholder'];
        $plistKey = $field['ios']['plist_key'];
        if ($resource === null && $placeholder === null && $plistKey === null) {
            throw new Failure($label . ' must declare android.resource, android.manifestPlaceholder or ios.plistKey');
        }
        if ($resource !== null && preg_match('/^[a-z][a-z0-9_]{0,127}$/D', $resource) !== 1) {
            throw new Failure($label . ' android.resource ' . Rust::debug($resource) . ' must be a lowercase Android resource name (a-z, 0-9, _)');
        }
        if ($placeholder !== null && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $placeholder) !== 1) {
            throw new Failure($label . ' android.manifestPlaceholder ' . Rust::debug($placeholder) . ' must be an identifier of at most 64 characters');
        }
        if ($plistKey !== null && (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,127}$/D', $plistKey) !== 1 || str_starts_with($plistKey, 'CFBundle'))) {
            throw new Failure($label . ' ios.plistKey ' . Rust::debug($plistKey) . ' must be an Info.plist key (letters, digits, _ . -) outside CFBundle*');
        }
        // An Android resource or placeholder the plugin's code and manifest
        // reference must always exist, or the app does not compile.
        if (!$field['required'] && $field['default'] === null && ($resource !== null || $placeholder !== null)) {
            throw new Failure($label . ' writes an Android resource or manifest placeholder, so it must be required or have a default');
        }
    }

    /**
     * Why `$value` cannot be a value of `$field`, or null: not of its type, or
     * text its targets would not keep as is (push-in/pam-team#922). The
     * Android manifest merger expands `${name}` again in the value a library
     * placeholder put in the manifest, and aapt2 reads an attribute starting
     * with `@` or `?`, after any white space, as a resource reference; Xcode
     * expands `$(NAME)` and `${NAME}` in Info.plist strings. An Android
     * resource keeps any text (`androidStringResource` escapes it).
     */
    private static function fieldValueError(array $field, mixed $value): ?string
    {
        $error = self::fieldTypeError($field['type'], $value);
        if ($error !== null || !is_string($value)) {
            return $error;
        }
        if ($field['android']['manifest_placeholder'] !== null) {
            if (str_contains($value, '${')) {
                return 'cannot contain "${": the Android manifest merger reads it as a placeholder of android.manifestPlaceholder; text like this needs a field with android.resource';
            }
            // aapt2 trims white space before it looks for a reference
            $start = ltrim($value, " \t\n\r\v\f");
            if (str_starts_with($start, '@') || str_starts_with($start, '?')) {
                return 'cannot start with "@" or "?", spaces before them included: Android reads it as a resource reference in android.manifestPlaceholder; text like this needs a field with android.resource';
            }
        }
        if ($field['ios']['plist_key'] !== null && (str_contains($value, '${') || str_contains($value, '$('))) {
            return 'cannot contain "$(" or "${": Xcode expands them as build settings in ios.plistKey';
        }

        return null;
    }

    /** Why `$value` is not a value of field type `$type`, or null. */
    private static function fieldTypeError(string $type, mixed $value): ?string
    {
        return match ($type) {
            'bool' => is_bool($value) ? null : 'must be true or false',
            'int' => is_int($value) && $value >= -2147483648 && $value <= 2147483647 ? null : 'must be an integer from -2147483648 through 2147483647',
            'string' => is_string($value) && $value !== '' && strlen($value) <= self::FIELD_MAX_BYTES && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1
                ? null : 'must be a non-empty string of at most ' . self::FIELD_MAX_BYTES . ' bytes without control characters',
            'url' => is_string($value) && strlen($value) <= self::FIELD_MAX_BYTES && preg_match('~^https://[^\s/?#@]+(?:[/?#][^\s]*)?$~D', $value) === 1
                && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1 ? null : 'must be an https:// URL without user or password, of at most ' . self::FIELD_MAX_BYTES . ' bytes',
        };
    }

    /**
     * The option flags the app turned on for this plugin, in declaration
     * order. `validateConfig` already refused unknown flags and non-booleans.
     *
     * @return list<string>
     */
    public function enabledOptions(array $app): array
    {
        $options = $this->manifest['options'];
        if ($options === null) {
            return [];
        }
        $config = null;
        foreach ($app['plugins'] as [$key, $value]) {
            if ($key === $options['config_key']) {
                $config = $value;
            }
        }
        $enabled = [];
        foreach ($options['flags'] as [$name]) {
            if ($config instanceof JsonObject && $config->get($name) === true) {
                $enabled[] = $name;
            }
        }

        return $enabled;
    }

    /**
     * The iOS app extensions this plugin adds: its own (`ios.extensions`) and
     * those of the options the app turned on (`options.flags.<flag>.ios.extensions`),
     * so an application gets a new target, bundle identifier and provisioning
     * profile only when it asked for the feature. Without an application (the
     * plugin harness) every option counts.
     *
     * @return list<array<string, mixed>>
     */
    public function iosExtensions(?array $app): array
    {
        return self::declaredIosExtensions($this->manifest, $app === null ? null : $this->enabledOptions($app));
    }

    /** @param list<string>|null $enabled null for every option @return list<array<string, mixed>> */
    private static function declaredIosExtensions(array $manifest, ?array $enabled = null): array
    {
        $extensions = $manifest['ios']['extensions'];
        foreach ($manifest['options']['flags'] ?? [] as [$flag, $option]) {
            if ($enabled === null || in_array($flag, $enabled, true)) {
                array_push($extensions, ...$option['ios']['extensions']);
            }
        }

        return $extensions;
    }

    /** @param list<array<string, mixed>> $extensions names and bundle suffixes are unique in the plugin */
    private static function validateIosExtensions(string $package, array $extensions): void
    {
        $names = [];
        $suffixes = [];
        foreach ($extensions as $extension) {
            if (!Validate::appleIdentifier($extension['name'])
                || !Validate::bundleSuffix($extension['bundle_suffix'])
                || isset($names["\0" . $extension['name']])
                || isset($suffixes["\0" . $extension['bundle_suffix']])
                || $extension['source_dirs'] === []) {
                throw new Failure('plugin ' . $package . ' contains an invalid iOS extension declaration');
            }
            $names["\0" . $extension['name']] = true;
            $suffixes["\0" . $extension['bundle_suffix']] = true;
        }
    }

    /** @return array{manifest: ?string, info_plist: ?string, description: ?string} one declared option */
    public function option(string $name): array
    {
        foreach ($this->manifest['options']['flags'] ?? [] as [$flag, $option]) {
            if ($flag === $name) {
                return [
                    'manifest' => $option['android']['manifest'],
                    'info_plist' => $option['ios']['info_plist'],
                    'entitlements' => $option['ios']['entitlements'],
                    'description' => $option['description'],
                ];
            }
        }
        throw new Failure('plugin ' . $this->package . ' has no option ' . Rust::debug($name));
    }

    /** @param list<string> $capabilities */
    private static function validateCapabilities(string $package, string $kind, array $capabilities): void
    {
        if (count($capabilities) > 64 || count(array_unique($capabilities)) !== count($capabilities)) {
            throw new Failure('plugin ' . $package . ' has an invalid ' . $kind . ' capability list');
        }
        foreach ($capabilities as $capability) {
            $parts = count(preg_split('/[._-]/', $capability) ?: []);
            if (strlen($capability) > 96 || $parts < 2 || $parts > 8
                || ($capability !== '' && preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $capability) !== 1)) {
                throw new Failure('plugin ' . $package . ' has an invalid ' . $kind . ' capability');
            }
        }
    }

    /** @return list<string> */
    public static function androidPaths(array $android): array
    {
        return [
            ...$android['local_aars'],
            ...$android['source_dirs'],
            ...$android['resource_dirs'],
            ...$android['asset_dirs'],
            ...$android['jni_lib_dirs'],
            ...($android['manifest'] === null ? [] : [$android['manifest']]),
            ...($android['consumer_rules'] === null ? [] : [$android['consumer_rules']]),
        ];
    }

    /** @return list<string> */
    public static function iosPaths(array $ios): array
    {
        $paths = [...$ios['source_dirs'], ...$ios['resource_dirs']];
        foreach (['entitlements', 'info_plist'] as $key) {
            if ($ios[$key] !== null) {
                $paths[] = $ios[$key];
            }
        }
        foreach ($ios['extensions'] as $extension) {
            array_push($paths, ...$extension['source_dirs'], ...$extension['resource_dirs']);
            foreach (['entitlements', 'info_plist'] as $key) {
                if ($extension[$key] !== null) {
                    $paths[] = $extension[$key];
                }
            }
        }

        return $paths;
    }

    private static function validatePath(string $package, string $root, string $path): void
    {
        $invalid = Validate::relativePath($path);
        if ($invalid !== null) {
            throw new Failure('plugin ' . $package . ' path ' . Fs::display($path) . ': ' . $invalid);
        }
        $resolved = Fs::canonicalize(Fs::join($root, $path), $error);
        if ($resolved === null) {
            throw new Failure('plugin ' . $package . ' path ' . Fs::display($path) . ' cannot be resolved: ' . $error);
        }
        if (!Fs::startsWith($resolved, $root)) {
            throw new Failure('plugin ' . $package . ' path ' . Fs::display($path) . ' escapes its Composer package');
        }
    }

    private static function validateIosIntegration(string $package, array $ios): void
    {
        $urls = [];
        foreach ($ios['swift_packages'] as $dependency) {
            $url = $dependency['url'];
            if (!str_starts_with($url, 'https://') || !str_ends_with($url, '.git') || strlen($url) > 2048 || strpbrk($url, "\n\r\0\"") !== false) {
                throw new Failure('plugin ' . $package . ' Swift package URL must be a safe HTTPS .git URL');
            }
            if (isset($urls["\0" . $url])) {
                throw new Failure('plugin ' . $package . ' declares Swift package ' . $url . ' more than once');
            }
            $urls["\0" . $url] = true;
            $value = $dependency['requirement']['value'];
            if ($value === '' || strlen($value) > 160 || strpbrk($value, "\n\r\0\"") !== false) {
                throw new Failure('plugin ' . $package . ' Swift package requirement value is invalid');
            }
            $products = $dependency['products'];
            $invalid = $products === [];
            foreach ($products as $product) {
                $invalid = $invalid || !Validate::appleIdentifier($product);
            }
            if ($invalid) {
                throw new Failure('plugin ' . $package . ' Swift package products must be non-empty safe identifiers');
            }
        }
        foreach ($ios['frameworks'] as $framework) {
            if (!Validate::appleIdentifier($framework)) {
                throw new Failure('plugin ' . $package . ' contains an invalid Apple framework name');
            }
        }
        foreach ($ios['usage_descriptions'] as [$key, $value]) {
            if (!Project::validUsageDescription($key, $value)) {
                throw new Failure('plugin ' . $package . ' contains an invalid iOS usage description');
            }
        }
    }
}
