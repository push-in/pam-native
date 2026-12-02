<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;

/** `appearance` and `android.icon` checks of `pam-native.json`. */
final class Appearance
{
    private const int LIGHT_BACKGROUND = 0xFFFFFF;
    private const int DARK_BACKGROUND = 0x121212;

    /** Lowercase image extension of a safe project-relative path (`png`/`webp`). */
    public static function splashExtension(string $path): ?string
    {
        if ($path === '' || str_starts_with($path, '/')) {
            return null;
        }
        foreach (Fs::components($path) as [$kind]) {
            if ($kind !== 'normal') {
                return null;
            }
        }
        $lower = strtolower($path);

        return str_ends_with($lower, '.png') ? 'png' : (str_ends_with($lower, '.webp') ? 'webp' : null);
    }

    public static function parseColor(string $value): ?int
    {
        if (!str_starts_with($value, '#')) {
            return null;
        }
        $hex = substr($value, 1);
        if (preg_match('/^[0-9A-Fa-f]*$/D', $hex) !== 1) {
            return null;
        }

        return match (strlen($hex)) {
            3 => (int) hexdec($hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2]),
            6 => (int) hexdec($hex),
            default => null,
        };
    }

    /** @return array{background: int, status_bar: int, navigation_bar: int, splash_background: int} */
    public static function palette(array $palette, string $scheme): array
    {
        $color = static function (?string $value, string $field, int $default) use ($scheme): int {
            if ($value === null) {
                return $default;
            }
            $parsed = self::parseColor($value);
            if ($parsed === null) {
                throw new Failure('appearance.' . $scheme . '.' . $field . ' must be an opaque #RGB or #RRGGBB colour, got ' . Rust::debug($value));
            }

            return $parsed;
        };
        $background = $color($palette['background'], 'background', $scheme === 'light' ? self::LIGHT_BACKGROUND : self::DARK_BACKGROUND);

        return [
            'background' => $background,
            'status_bar' => $color($palette['status_bar'], 'statusBar', $background),
            'navigation_bar' => $color($palette['navigation_bar'], 'navigationBar', $background),
            'splash_background' => $color($palette['splash_background'], 'splashBackground', $background),
        ];
    }

    public static function validate(array $appearance): void
    {
        self::palette($appearance['light'], 'light');
        self::palette($appearance['dark'], 'dark');
        $splash = $appearance['splash'];
        $maximum = $splash['android12_icon'] === 'appIcon' ? 288 : 240;
        if ($splash['size'] < 24 || $splash['size'] > $maximum) {
            throw new Failure('appearance.splash.size must be between 24 and ' . $maximum . ' dp');
        }
        if ($splash['dark_logo'] !== null && $splash['logo'] === null) {
            throw new Failure('appearance.splash.darkLogo requires appearance.splash.logo');
        }
        foreach (['logo' => $splash['logo'], 'darkLogo' => $splash['dark_logo']] as $field => $path) {
            if ($path !== null && self::splashExtension($path) === null) {
                throw new Failure('appearance.splash.' . $field . ' must be a project-relative .png or .webp path, got ' . Rust::debug($path));
            }
        }
        if ($splash['logo'] !== null && $splash['dark_logo'] !== null
            && self::splashExtension($splash['logo']) !== self::splashExtension($splash['dark_logo'])) {
            throw new Failure('appearance.splash.logo and darkLogo must use the same image format');
        }
    }

    public static function validateAndroidIcon(array $icon): void
    {
        if (self::splashExtension($icon['foreground']) === null) {
            throw new Failure('android.icon.foreground must be a project-relative .png or .webp path, got ' . Rust::debug($icon['foreground']));
        }
        $background = $icon['background'];
        if ($background !== null && self::parseColor($background) === null && self::splashExtension($background) === null) {
            throw new Failure('android.icon.background must be #RGB/#RRGGBB or a project-relative .png/.webp path, got ' . Rust::debug($background));
        }
        $monochrome = $icon['monochrome'];
        if ($monochrome !== null && self::splashExtension($monochrome) === null) {
            throw new Failure('android.icon.monochrome must be a project-relative .png or .webp path, got ' . Rust::debug($monochrome));
        }
    }
}
