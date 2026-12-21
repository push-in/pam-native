<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;

/**
 * A loaded application: its canonical root, the validated `pam-native.json`
 * (with route-derived links merged in) and the discovered Composer plugins.
 */
final class Project
{
    public const string MANIFEST_NAME = 'pam-native.json';
    public const int ANDROID_MIN_SDK_FLOOR = 24;

    private const array DEFAULT_OPEN_SCHEMES = ['https', 'http', 'mailto', 'tel', 'geo'];
    private const array BLOCKED_OPEN_SCHEMES = [
        'file', 'content', 'intent', 'android-app', 'javascript', 'vbscript', 'data', 'blob', 'about', 'jar',
    ];

    /** @param list<Plugin> $plugins */
    private function __construct(public readonly string $root, public array $manifest, public readonly array $plugins)
    {
    }

    public static function load(string $path): self
    {
        [$root, $manifest] = self::loadManifest($path);
        $manifest = self::applyRouteLinks($root, $manifest);
        self::validate($root, $manifest);
        $plugins = Plugin::discover($root, $manifest);

        return new self($root, $manifest, $plugins);
    }

    /** @return array{0: string, 1: array} */
    public static function loadManifest(string $path): array
    {
        $root = Fs::canonicalize($path, $error);
        if ($root === null) {
            throw new Failure('cannot resolve mobile project ' . Fs::display($path) . ': ' . $error);
        }
        if (!is_dir($root)) {
            throw new Failure('mobile project ' . Fs::display($root) . ' is not a directory');
        }
        $manifestPath = Fs::join($root, self::MANIFEST_NAME);
        $contents = Fs::readToString($manifestPath, $error);
        if ($contents === null) {
            throw new Failure('cannot read ' . Fs::display($manifestPath) . ': ' . $error);
        }
        try {
            $manifest = Deserializer::fromStr($contents, Schema::manifest());
        } catch (JsonError $error) {
            throw new Failure('invalid ' . Fs::display($manifestPath) . ': ' . $error->getMessage());
        }
        if ($manifest['version'] !== 1 || !Validate::applicationId($manifest['application_id'])) {
            throw new Failure('invalid Pam Native project identity');
        }

        return [$root, $manifest];
    }

    private static function applyRouteLinks(string $root, array $manifest): array
    {
        $options = $manifest['routes'] ?? \Pam\Native\Cli\Json\Type::defaults(Schema::routesOptions());
        $routes = Routes::compile($root, $options);

        return $routes === null ? $manifest : self::mergeRouteLinks($manifest, $routes);
    }

    /** Adds the links derived from the route manifest to the Android and iOS options. */
    public static function mergeRouteLinks(array $manifest, array $routes): array
    {
        $links = $manifest['links'];
        if ($links === null) {
            return $manifest;
        }
        foreach (Routes::deriveLinks($links, $routes) as $link) {
            $exists = false;
            foreach ($manifest['android']['deep_links'] as $current) {
                if (strcasecmp($current['scheme'], $link['scheme']) === 0
                    && $current['host'] === $link['host']
                    && $current['path_prefix'] === $link['path_prefix']) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $manifest['android']['deep_links'][] = $link;
            }
        }
        $manifest['ios']['url_schemes'] = Routes::mergeUnique($manifest['ios']['url_schemes'], $links['schemes']);
        $manifest['ios']['associated_domains'] = Routes::mergeUnique(
            $manifest['ios']['associated_domains'],
            Routes::associatedDomains($links),
        );

        return $manifest;
    }

    public static function validate(string $root, array $manifest): void
    {
        if ($manifest['version'] !== 1) {
            throw new Failure('unsupported Pam Native manifest version ' . $manifest['version'] . '; expected 1');
        }
        self::validateIosAppOptions($manifest['ios']);
        self::validateLinking($manifest['linking']);
        if (!in_array($manifest['runtime']['php'], ['8.4', '8.5'], true)) {
            throw new Failure('runtime.php must be 8.4 or 8.5');
        }
        if ($manifest['runtime']['channel'] !== 'stable') {
            throw new Failure('runtime.channel currently supports only "stable"');
        }
        if (!Validate::applicationId($manifest['application_id'])) {
            throw new Failure('applicationId must be a dot-separated Java package name');
        }
        Appearance::validate($manifest['appearance']);
        $tokens = $manifest['theme']['tokens'];
        if ($tokens !== null) {
            $safe = $tokens !== '' && Fs::extension($tokens) === 'css';
            foreach (Fs::components($tokens) as [$kind]) {
                $safe = $safe && $kind === 'normal';
            }
            if (!$safe || !is_file(Fs::join($root, $tokens))) {
                throw new Failure('theme.tokens must name an existing project-relative .css file, got ' . Rust::debug($tokens));
            }
        }
        if ($manifest['android']['icon'] !== null) {
            Appearance::validateAndroidIcon($manifest['android']['icon']);
        }
        $icon = $manifest['ios']['icon'];
        if ($icon !== null && Appearance::splashExtension($icon) !== 'png') {
            throw new Failure('ios.icon must be a project-relative .png path, got ' . Rust::debug($icon));
        }
        $applicationId = $manifest['application_id'];
        $debugSuffix = $manifest['android']['debug_application_id_suffix'];
        if ($debugSuffix !== null
            && (!str_starts_with($debugSuffix, '.') || !Validate::applicationId($applicationId . $debugSuffix))) {
            throw new Failure('android.debugApplicationIdSuffix must start with a dot and contain valid Java package segments');
        }
        $benchmarkSuffix = $manifest['android']['benchmark_application_id_suffix'];
        if ($benchmarkSuffix !== null
            && (!str_starts_with($benchmarkSuffix, '.')
                || !Validate::applicationId($applicationId . $benchmarkSuffix)
                || $debugSuffix === $benchmarkSuffix)) {
            throw new Failure('android.benchmarkApplicationIdSuffix must start with a dot, contain valid Java package segments and differ from android.debugApplicationIdSuffix');
        }
        $name = $manifest['name'];
        if (Tools::trim($name) === '' || preg_match_all('/./su', $name) > 80) {
            throw new Failure('application name must contain between 1 and 80 characters');
        }
        if ($manifest['version_code'] === 0) {
            throw new Failure('versionCode must be a positive integer');
        }
        $versionName = $manifest['version_name'];
        if ($versionName === '' || strlen($versionName) > 64 || strpbrk($versionName, "\n\r\0") !== false) {
            throw new Failure('versionName must be a safe string no longer than 64 bytes');
        }
        $android = $manifest['android'];
        if ($android['min_sdk'] < self::ANDROID_MIN_SDK_FLOOR || $android['min_sdk'] > $android['target_sdk']) {
            throw new Failure('Android minSdk must be at least ' . self::ANDROID_MIN_SDK_FLOOR . ' and no greater than targetSdk');
        }
        if ($android['target_sdk'] > 36) {
            throw new Failure('this Pam Native release supports targetSdk up to 36');
        }
        $iosVersion = Validate::iosVersion($manifest['ios']['minimum_version']);
        if ($iosVersion === null) {
            throw new Failure('ios.minimumVersion must use major.minor format');
        }
        if ($iosVersion < [15, 0]) {
            throw new Failure('PAM Native requires iOS 15.0 or newer');
        }
        self::validateIosLinks($manifest['ios']);
        $relative = Validate::relativePath($manifest['entry']);
        if ($relative !== null) {
            throw new Failure($relative);
        }
        if (!is_file(Fs::join($root, $manifest['entry']))) {
            throw new Failure('mobile entry ' . Fs::display(Fs::join($root, $manifest['entry'])) . ' does not exist');
        }
        if (!is_file(Fs::join($root, 'vendor/autoload.php'))) {
            throw new Failure('vendor/autoload.php is missing; run `pam composer install` first');
        }
        $names = [];
        foreach ($manifest['modules'] as $module) {
            if (!Validate::moduleName($module['name'])) {
                throw new Failure('native module name ' . Rust::debug($module['name']) . ' must use lowercase letters, digits, dots, _ or -');
            }
            if (!Validate::className($module['class'])) {
                throw new Failure('invalid Kotlin class name ' . Rust::debug($module['class']));
            }
            if (isset($names["\0" . $module['name']])) {
                throw new Failure('duplicate native module name ' . Rust::debug($module['name']));
            }
            $names["\0" . $module['name']] = true;
        }
        $names = [];
        foreach ($manifest['views'] as $view) {
            if (!Validate::moduleName($view['name'])) {
                throw new Failure('native view name ' . Rust::debug($view['name']) . ' must use lowercase letters, digits, dots, _ or -');
            }
            if (!Validate::className($view['class'])) {
                throw new Failure('invalid native view factory class ' . Rust::debug($view['class']));
            }
            if (isset($names["\0" . $view['name']])) {
                throw new Failure('duplicate native view name ' . Rust::debug($view['name']));
            }
            $names["\0" . $view['name']] = true;
        }
        foreach ($android['permissions'] as $permission) {
            if (!str_starts_with($permission, 'android.permission.') || preg_match('/^[A-Za-z0-9_.]*$/D', $permission) !== 1) {
                throw new Failure('invalid Android permission ' . Rust::debug($permission));
            }
        }
        foreach ($android['deep_links'] as $link) {
            if (!Validate::uriScheme($link['scheme'])) {
                throw new Failure('invalid Android deep-link scheme ' . Rust::debug($link['scheme']));
            }
            if ($link['host'] !== null && !Validate::deepLinkHost($link['host'])) {
                throw new Failure('invalid Android deep-link host ' . Rust::debug($link['host']));
            }
            $prefix = $link['path_prefix'];
            if ($prefix !== null && (!str_starts_with($prefix, '/') || strlen($prefix) > 512 || strpbrk($prefix, "\n\r\0\"<>&") !== false)) {
                throw new Failure('Android deep-link pathPrefix ' . Rust::debug($prefix) . ' must be an absolute safe path');
            }
            if ($link['auto_verify'] && ($link['scheme'] !== 'https' || $link['host'] === null)) {
                throw new Failure('Android autoVerify deep links require scheme "https" and a host');
            }
        }
        foreach ($android['share_targets'] as $mimeType) {
            if (!Validate::mimeType($mimeType)) {
                throw new Failure('invalid Android share-target MIME type ' . Rust::debug($mimeType));
            }
        }
        if (count(array_unique($android['orientations'])) !== count($android['orientations'])) {
            throw new Failure('android.orientations must not repeat an orientation');
        }
        self::validateAndroidQueries($android['queries']);
    }

    private static function validateAndroidQueries(array $queries): void
    {
        if (count($queries['packages']) > 64 || count($queries['intents']) > 32) {
            throw new Failure('android.queries is limited to 64 packages and 32 intents');
        }
        foreach ($queries['packages'] as $package) {
            if (!Validate::className($package)) {
                throw new Failure('invalid android.queries package ' . Rust::debug($package));
            }
        }
        foreach ($queries['intents'] as $intent) {
            if (!Validate::className($intent['action'])) {
                throw new Failure('invalid android.queries intent action ' . Rust::debug($intent['action']));
            }
            if ($intent['scheme'] !== null && !Validate::uriScheme($intent['scheme'])) {
                throw new Failure('invalid android.queries intent scheme ' . Rust::debug($intent['scheme']));
            }
            if ($intent['mime_type'] !== null && !Validate::mimeType($intent['mime_type'])) {
                throw new Failure('invalid android.queries intent MIME type ' . Rust::debug($intent['mime_type']));
            }
        }
    }

    public static function validateLinking(array $linking): void
    {
        $seen = [];
        foreach ($linking['open_schemes'] as $scheme) {
            if (!Validate::uriScheme($scheme) || strtolower($scheme) !== $scheme) {
                throw new Failure('invalid linking.openSchemes entry ' . Rust::debug($scheme) . '; expected a lower-case URI scheme such as otpauth');
            }
            if (in_array($scheme, self::BLOCKED_OPEN_SCHEMES, true)) {
                throw new Failure('linking.openSchemes cannot include ' . Rust::debug($scheme) . ': it reaches local files, app components or script');
            }
            if (in_array($scheme, self::DEFAULT_OPEN_SCHEMES, true) || isset($seen["\0" . $scheme])) {
                throw new Failure('linking.openSchemes entry ' . Rust::debug($scheme) . ' is a default or repeated scheme');
            }
            $seen["\0" . $scheme] = true;
        }
    }

    private static function validateIosAppOptions(array $ios): void
    {
        $bundle = $ios['bundle_identifier'];
        if ($bundle !== null && !Validate::bundleIdentifier($bundle)) {
            throw new Failure('ios.bundleIdentifier ' . Rust::debug($bundle) . " must be a reverse-DNS identifier (letters, digits, '-' and '.')");
        }
        if (count($ios['usage_descriptions']) > 64) {
            throw new Failure('ios.usageDescriptions is limited to 64 entries');
        }
        foreach ($ios['usage_descriptions'] as [$key, $value]) {
            if (!self::validUsageDescription($key, $value)) {
                throw new Failure('invalid ios.usageDescriptions entry ' . Rust::debug($key));
            }
        }
        if (count(array_unique($ios['orientations'])) !== count($ios['orientations'])) {
            throw new Failure('ios.orientations must not repeat an orientation');
        }
        $region = $ios['development_region'];
        if ($region !== null && !Validate::languageTag($region)) {
            throw new Failure('ios.developmentRegion ' . Rust::debug($region) . ' must be a language tag such as "pt-BR"');
        }
        if (count($ios['localizations']) > 64) {
            throw new Failure('ios.localizations is limited to 64 entries');
        }
        $languages = [];
        foreach ($ios['localizations'] as $language) {
            $lower = "\0" . strtolower($language);
            if (!Validate::languageTag($language) || isset($languages[$lower])) {
                throw new Failure('invalid or duplicate ios.localizations entry ' . Rust::debug($language));
            }
            $languages[$lower] = true;
        }
    }

    public static function validUsageDescription(string $key, string $value): bool
    {
        return (str_starts_with($key, 'NS') || $key === 'NFCReaderUsageDescription')
            && str_ends_with($key, 'UsageDescription')
            && Validate::appleIdentifier($key)
            && Tools::trim($value) !== ''
            && strlen($value) <= 1000
            && !str_contains($value, "\0");
    }

    public static function validateIosLinks(array $ios): void
    {
        if (count($ios['url_schemes']) > 32 || count($ios['associated_domains']) > 32) {
            throw new Failure('iOS URL schemes and associated domains are limited to 32 entries each');
        }
        $schemes = [];
        foreach ($ios['url_schemes'] as $scheme) {
            $lower = strtolower($scheme);
            if (!Validate::uriScheme($scheme) || in_array($lower, ['http', 'https', 'file'], true)
                || str_starts_with($lower, 'pam-native-') || isset($schemes["\0" . $lower])) {
                throw new Failure('invalid or duplicate ios.urlSchemes entry ' . Rust::debug($scheme));
            }
            $schemes["\0" . $lower] = true;
        }
        $domains = [];
        foreach ($ios['associated_domains'] as $domain) {
            $host = str_starts_with($domain, 'applinks:') ? substr($domain, strlen('applinks:')) : '';
            if (str_starts_with($host, '*.')) {
                $host = substr($host, 2);
            }
            $labels = true;
            foreach (explode('.', $host) as $part) {
                $labels = $labels && $part !== '' && strlen($part) <= 63 && !str_starts_with($part, '-') && !str_ends_with($part, '-');
            }
            $lower = "\0" . strtolower($domain);
            if (!Validate::deepLinkHost($host) || !$labels || isset($domains[$lower])) {
                throw new Failure('invalid or duplicate ios.associatedDomains entry ' . Rust::debug($domain) . '; expected applinks:example.com');
            }
            $domains[$lower] = true;
        }
    }

    /**
     * Whether Firebase Cloud Messaging goes into the `android` or `ios` host:
     * an installed plugin asks for it (`<platform>.firebaseMessaging`, ADR
     * 0034), and on iOS the app has not turned it off
     * (`ios.firebaseMessaging: false`). The Firebase config file alone only
     * configures Firebase; whether it exists is checked where it is used.
     */
    public function firebaseMessaging(string $platform): bool
    {
        if ($platform === 'ios' && !$this->manifest['ios']['firebase_messaging']) {
            return false;
        }
        foreach ($this->plugins as $plugin) {
            if ($plugin->manifest[$platform]['firebase_messaging']) {
                return true;
            }
        }

        return false;
    }

    /** The debug application id (`debug_application_id_for`). */
    public function debugApplicationId(): string
    {
        return self::debugApplicationIdFor($this->root, $this->manifest);
    }

    /** `debug_application_id_for` (an unvalidated manifest from {@see loadManifest}). */
    public static function debugApplicationIdFor(string $root, array $manifest): string
    {
        $suffix = $manifest['android']['debug_application_id_suffix'];
        if ($suffix !== null) {
            return $manifest['application_id'] . $suffix;
        }
        $firebase = $manifest['android']['debug_firebase']
            && (is_file(Fs::join($root, '.pam/google-services.json')) || is_file(Fs::join($root, 'google-services.json')));

        return $firebase ? $manifest['application_id'] : $manifest['application_id'] . '.debug';
    }

    /** `ensure_isolated_debug_application_id`: the id, or the error. */
    public function isolatedDebugApplicationId(?string &$error = null): ?string
    {
        $debug = $this->debugApplicationId();
        if ($debug === $this->manifest['application_id']) {
            $error = 'debug application ID ' . $debug . ' matches the production ID; set android.debugApplicationIdSuffix in pam-native.json (for example .pamqa) and add the matching Android client to google-services.json before building a debug app';
            return null;
        }

        return $debug;
    }
}
