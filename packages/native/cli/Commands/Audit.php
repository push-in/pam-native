<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Writer;
use Pam\Native\Cli\Project\Plugin;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Tools;

/**
 * `audit`: the native authority an application and its plugins declare
 * (permissions, deep links, share targets, entitlements, unpinned
 * dependencies), with stable integer severities for CI.
 */
final class Audit
{
    public const int INFO = 1;
    public const int WARNING = 2;
    public const int HIGH = 3;
    public const int CRITICAL = 4;

    private const array LABELS = [1 => 'info', 2 => 'warning', 3 => 'high', 4 => 'critical'];

    /** @param list<string> $arguments */
    public static function parse(array $arguments): array
    {
        $project = '.';
        $positional = false;
        $json = false;
        $deny = self::CRITICAL;
        foreach ($arguments as $argument) {
            if ($argument === '--json') {
                $json = true;
            } elseif ($argument === '--deny-high') {
                $deny = self::HIGH;
            } elseif (preg_match('//u', $argument) === 1 && !str_starts_with($argument, '-') && !$positional) {
                $project = $argument;
                $positional = true;
            } else {
                throw new Failure('usage: pam mobile audit [project] [--json] [--deny-high]');
            }
        }

        return ['project' => $project, 'json' => $json, 'deny' => $deny];
    }

    public static function run(array $options): int
    {
        $project = Project::load($options['project']);
        $findings = self::findings($project);
        $failed = false;
        foreach ($findings as $finding) {
            $failed = $failed || $finding['severityCode'] >= $options['deny'];
        }
        $counts = ['info' => 0, 'warning' => 0, 'high' => 0, 'critical' => 0];
        foreach ($findings as $finding) {
            $counts[self::LABELS[$finding['severityCode']]]++;
        }
        $report = [
            'schemaVersion' => 1,
            'surfaceCode' => 2,
            'resultCode' => $failed ? 2 : 1,
            'denySeverityCode' => $options['deny'],
            'applicationIdentifier' => $project->manifest['application_id'],
            'counts' => $counts,
            'findings' => $findings,
        ];
        if ($options['json']) {
            echo Writer::pretty($report), "\n";
        } else {
            self::print($report);
        }

        return $failed ? 1 : 0;
    }

    private static function finding(int $severity, string $rule, string $resource, string $message, string $remediation): array
    {
        return [
            'severityCode' => $severity,
            'rule' => $rule,
            'resource' => $resource,
            'message' => $message,
            'remediation' => $remediation,
        ];
    }

    /** @return list<array> sorted by severity (highest first), rule and resource */
    public static function findings(Project $project): array
    {
        $manifest = $project->manifest;
        $findings = [];
        foreach ($manifest['android']['permissions'] as $permission) {
            $findings[] = self::androidPermission('application', $permission);
        }
        foreach ($manifest['android']['deep_links'] as $link) {
            $verified = $link['auto_verify'];
            $findings[] = self::finding(
                $verified ? self::WARNING : self::INFO,
                $verified ? 'android.verified-deep-link' : 'android.deep-link',
                'application:' . $link['scheme'],
                'The application accepts external navigation into a declared route.',
                'Validate every incoming route and parameter, and keep verified domain ownership current.',
            );
        }
        $shareTypes = self::androidShareTypeCount($project);
        if ($shareTypes > 0) {
            $findings[] = self::finding(
                self::WARNING,
                'android.share-target',
                $shareTypes . ' MIME types',
                'Other applications can send content into this application.',
                'Accept only necessary MIME types and validate size, content and provenance before processing.',
            );
        }
        foreach ($project->plugins as $plugin) {
            array_push($findings, ...self::plugin($plugin, $manifest));
        }
        usort($findings, static fn (array $left, array $right): int => ($right['severityCode'] <=> $left['severityCode'])
            ?: strcmp($left['rule'], $right['rule'])
            ?: strcmp($left['resource'], $right['resource']));

        return $findings;
    }

    /** Merged share MIME types, or the app's own count when a plugin config is invalid. */
    private static function androidShareTypeCount(Project $project): int
    {
        $mimes = [];
        foreach ($project->manifest['android']['share_targets'] as $mime) {
            $mimes["\0" . $mime] = true;
        }
        try {
            foreach ($project->plugins as $plugin) {
                foreach ($plugin->shareTypes($project->manifest) ?? [] as $type) {
                    $mimes["\0" . $type['mime']] = true;
                }
            }
        } catch (Failure) {
            return count($project->manifest['android']['share_targets']);
        }

        return count($mimes);
    }

    /** @return list<array> */
    private static function plugin(Plugin $plugin, array $app): array
    {
        $findings = [];
        $package = $plugin->package;
        $version = Tools::trim($plugin->packageVersion);
        if ($version === '' || str_starts_with($version, 'dev-') || str_ends_with($version, '-dev')) {
            $findings[] = self::finding(
                $version === '' ? self::CRITICAL : self::HIGH,
                $version === '' ? 'plugin.unversioned' : 'plugin.development-version',
                $package,
                'The native plugin does not use an immutable release version.',
                'Release from a reviewed immutable package version and retain Composer lock metadata.',
            );
        }
        $android = $plugin->manifest['android'];
        foreach ($android['permissions'] as $permission) {
            $findings[] = self::androidPermission($package, $permission);
        }
        foreach ($android['repositories'] as $repository) {
            $findings[] = self::finding(
                self::WARNING,
                'android.external-repository',
                $package,
                'The plugin adds an external Maven repository to dependency resolution.',
                'Prefer Maven Central or Google, and pin repository content through the release lock and CI provenance.',
            );
            if (str_contains($repository, 'jitpack.io')) {
                $findings[] = self::finding(
                    self::HIGH,
                    'android.source-build-repository',
                    $package,
                    'The plugin resolves Android artifacts from a source-build repository.',
                    'Publish reviewed immutable artifacts to a controlled repository before release.',
                );
            }
        }
        foreach ($android['dependencies'] as $dependency) {
            if (str_contains($dependency, '+') || str_contains(strtolower($dependency), 'latest') || str_contains(strtoupper($dependency), 'SNAPSHOT')) {
                $findings[] = self::finding(
                    self::CRITICAL,
                    'android.dependency-unpinned',
                    $package . ':' . $dependency,
                    'The Maven dependency can resolve to different code without a manifest change.',
                    'Use one immutable release version and refresh it only through a reviewed dependency update.',
                );
            }
        }
        $ios = $plugin->manifest['ios'];
        foreach ($ios['usage_descriptions'] as [$key, $value]) {
            $findings[] = self::finding(
                self::iosUsageSeverity($key),
                $key === 'NSUserTrackingUsageDescription' ? 'ios.tracking' : 'ios.protected-resource',
                $package . ':' . $key,
                'The plugin requests access to an iOS protected resource.',
                strlen(Tools::trim($value)) < 24
                    ? 'Use a specific, user-facing purpose string and request access only at the feature boundary.'
                    : 'Request access only from an explicit feature action and disclose how the data is used.',
            );
        }
        if ($ios['entitlements'] !== null) {
            $findings[] = self::finding(
                self::HIGH,
                'ios.application-entitlements',
                $package,
                'The plugin merges entitlements into the signed application identity.',
                'Review the entitlement plist during every plugin update and keep only required production grants.',
            );
        }
        foreach ($plugin->iosExtensions($app) as $extension) {
            // Kind 3 is NotificationService.
            $findings[] = self::finding(
                $extension['entitlements'] !== null || $extension['kind'] === 3 ? self::HIGH : self::WARNING,
                'ios.extension',
                $package . ':' . $extension['name'],
                'The plugin adds a separately executing iOS extension to the application bundle.',
                'Review its activation rules, data sharing, entitlements and bounded execution behavior.',
            );
        }
        foreach ($ios['swift_packages'] as $swiftPackage) {
            // Kinds: 1 exact, 2 from, 3 branch, 4 revision, 5 up to next minor.
            $severity = match ($swiftPackage['requirement']['kind']) {
                3 => self::CRITICAL,
                2, 5 => self::HIGH,
                default => null,
            };
            if ($severity === null) {
                continue;
            }
            $findings[] = self::finding(
                $severity,
                'ios.dependency-unpinned',
                $package . ':' . $swiftPackage['url'],
                'The Swift package requirement can select different source without a plugin descriptor change.',
                'Use an exact release or immutable revision and review lockfile changes in CI.',
            );
        }

        return $findings;
    }

    private static function androidPermission(string $owner, string $permission): array
    {
        $name = str_starts_with($permission, 'android.permission.') ? substr($permission, strlen('android.permission.')) : $permission;
        $sensitive = false;
        foreach (['LOCATION', 'CONTACTS', 'CALENDAR', 'SMS', 'CALL', 'HEALTH', 'BODY_SENSORS', 'READ_MEDIA', 'PHONE'] as $fragment) {
            $sensitive = $sensitive || str_contains($name, $fragment);
        }
        [$severity, $rule] = match (true) {
            in_array($name, ['MANAGE_EXTERNAL_STORAGE', 'REQUEST_INSTALL_PACKAGES', 'QUERY_ALL_PACKAGES', 'SYSTEM_ALERT_WINDOW'], true)
                => [self::CRITICAL, 'android.broad-permission'],
            $sensitive || in_array($name, ['CAMERA', 'RECORD_AUDIO', 'BLUETOOTH_SCAN', 'BLUETOOTH_CONNECT', 'NEARBY_WIFI_DEVICES'], true)
                => [self::HIGH, 'android.sensitive-permission'],
            in_array($name, ['INTERNET', 'ACCESS_NETWORK_STATE'], true) => [self::INFO, 'android.network-permission'],
            default => [self::WARNING, 'android.permission'],
        };

        return self::finding(
            $severity,
            $rule,
            $owner . ':' . $permission,
            'The application package declares an Android platform permission.',
            'Keep the permission only when a shipped feature requires it and request runtime access at a clear user action.',
        );
    }

    public static function iosUsageSeverity(string $key): int
    {
        if ($key === 'NSUserTrackingUsageDescription') {
            return self::CRITICAL;
        }
        foreach (['Camera', 'Microphone', 'Location', 'Contacts', 'Calendars', 'PhotoLibrary', 'Health', 'FaceID', 'Bluetooth'] as $fragment) {
            if (str_contains($key, $fragment)) {
                return self::HIGH;
            }
        }

        return str_starts_with($key, 'NFC') ? self::HIGH : self::WARNING;
    }

    private static function print(array $report): void
    {
        $counts = $report['counts'];
        echo 'PAM Native release audit · ' . $report['applicationIdentifier'] . "\n";
        echo 'Critical ' . $counts['critical'] . ' · High ' . $counts['high'] . ' · Warning ' . $counts['warning'] . ' · Info ' . $counts['info'] . "\n\n";
        if ($report['findings'] === []) {
            echo "No declared native authority requires review.\n";
        } else {
            foreach ($report['findings'] as $finding) {
                echo '[' . self::LABELS[$finding['severityCode']] . '] ' . $finding['rule'] . ' · ' . $finding['resource']
                    . "\n  " . $finding['message'] . "\n  Next: " . $finding['remediation'] . "\n";
            }
        }
        echo "\nResult: " . ($report['resultCode'] === 1 ? 'pass' : 'fail') . ' (deny severity ' . $report['denySeverityCode'] . " or higher)\n";
    }
}
