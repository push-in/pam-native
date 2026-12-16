<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;

/**
 * Android resources generated from `pam-native.json`: the appearance
 * palettes and splash theme (`appearance.rs`), splash logos, the adaptive
 * launcher icon (`app_icon.rs`) and the small value files of
 * `configure_android`.
 */
final class AndroidResources
{
    private const string SPLASH = '<!-- Generated from pam-native.json "appearance.splash" by the PAM Native CLI. -->';
    private const string STARTING_LOGO = 'pam_starting_splash_logo';
    private const string STARTING = '<!-- Generated from pam-native.json "appearance.defaultMode" by the PAM Native CLI. -->';
    private const string ICON = '<!-- Generated from pam-native.json "android.icon" by the PAM Native CLI. -->';
    private const array ICON_LAYERS = ['pam_launcher_foreground', 'pam_launcher_background', 'pam_launcher_monochrome'];
    private const string ADAPTIVE = 'drawable-anydpi/pam_launcher.xml';
    private const string ADAPTIVE_V26 = 'drawable-anydpi-v26/pam_launcher.xml';
    private const int LEGACY_CROP_DP = 12;
    private const string ICON_COLOR = 'values/pam_launcher.xml';

    /** `AppearanceOptions::write_android_resources`. */
    public static function writeAppearance(array $appearance, string $res): void
    {
        $light = Appearance::palette($appearance['light'], 'light');
        Fs::writeAtomic(Fs::join($res, 'values/pam_appearance.xml'), self::palette($light, [$appearance['default_mode'], $appearance['legacy_starting_window']]));
        $dark = Appearance::palette($appearance['dark'], 'dark');
        Fs::writeAtomic(Fs::join($res, 'values-night/pam_appearance.xml'), self::palette($dark, null));
        foreach (self::splash($appearance['splash']) as $name => $contents) {
            Fs::writeAtomic(Fs::join($res, $name), $contents);
        }
        foreach (self::startingWindow($appearance['default_mode'] === 'dark' ? $dark : null, $appearance['splash'], self::startingLogo($appearance)) as $name => $contents) {
            if ($contents === null) {
                self::removeIfPresent(Fs::join($res, $name));
            } else {
                Fs::writeAtomic(Fs::join($res, $name), $contents);
            }
        }
        Fs::writeAtomic(
            Fs::join($res, 'values/pam_launch.xml'),
            "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated from pam-native.json \"appearance.firstFrame\" by the PAM Native CLI. -->\n<resources>\n"
            . '    <bool name="pam_first_frame_waits_for_php">' . ($appearance['first_frame'] === 'php' ? 'true' : 'false') . "</bool>\n</resources>\n",
        );
    }

    /** @param array{0: string, 1: string}|null $defaults default mode and legacy starting window */
    private static function palette(array $palette, ?array $defaults): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated from pam-native.json \"appearance\" by the PAM Native CLI. -->\n<resources>\n";
        if ($defaults !== null) {
            $mode = match ($defaults[0]) {
                'light' => 2,
                'dark' => 3,
                default => 1,
            };
            $xml .= '    <integer name="pam_appearance_default_mode">' . $mode . "</integer>\n"
                . '    <bool name="pam_disable_starting_window">' . ($defaults[1] === 'none' ? 'true' : 'false') . "</bool>\n";
        }
        foreach ([
            'pam_window_background' => $palette['background'],
            'pam_status_bar' => $palette['status_bar'],
            'pam_navigation_bar' => $palette['navigation_bar'],
            'pam_splash_background' => $palette['splash_background'],
        ] as $name => $color) {
            $xml .= sprintf("    <color name=\"%s\">#FF%06X</color>\n", $name, $color);
        }

        return $xml . '    <bool name="pam_light_status_bar">' . (self::wantsDarkIcons($palette['status_bar']) ? 'true' : 'false') . "</bool>\n"
            . '    <bool name="pam_light_navigation_bar">' . (self::wantsDarkIcons($palette['navigation_bar']) ? 'true' : 'false') . "</bool>\n</resources>\n";
    }

    /** WCAG relative luminance; dark icons on surfaces lighter than mid grey. */
    public static function wantsDarkIcons(int $rgb): bool
    {
        $channel = static function (int $shift) use ($rgb): float {
            $value = (float) (($rgb >> $shift) & 0xFF) / 255.0;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel(16) + 0.7152 * $channel(8) + 0.0722 * $channel(0) > 0.179;
    }

    /**
     * Theme/drawable resources for the splash logo. Without a logo the
     * bundled defaults are restored.
     *
     * @return array<string, string>
     */
    private static function splash(array $splash): array
    {
        $size = $splash['size'];
        $header = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n" . self::SPLASH . "\n";
        $style = static fn (string $items): string => $header . "<resources>\n    <style name=\"Theme.PamNative.Splash\" parent=\"Theme.PamNative.Base\">\n" . $items . "    </style>\n</resources>\n";
        $colorBackground = "        <item name=\"android:windowBackground\">@color/pam_window_background</item>\n";
        if ($splash['logo'] === null) {
            return [
                'values/pam_splash.xml' => $style($colorBackground),
                'values-v31/pam_splash.xml' => $style($colorBackground),
                'drawable/pam_window_background.xml' => $header . "<color xmlns:android=\"http://schemas.android.com/apk/res/android\"\n    android:color=\"@color/pam_window_background\" />\n",
                'drawable/pam_splash_icon.xml' => $header . "<shape xmlns:android=\"http://schemas.android.com/apk/res/android\">\n    <solid android:color=\"@android:color/transparent\" />\n    <size android:width=\"240dp\" android:height=\"240dp\" />\n</shape>\n",
            ];
        }
        $logo = "    <item\n        android:width=\"{$size}dp\"\n        android:height=\"{$size}dp\"\n        android:gravity=\"center\"\n        android:drawable=\"@drawable/pam_splash_logo\" />\n";

        return [
            'values/pam_splash.xml' => $style("        <item name=\"android:windowBackground\">@drawable/pam_window_background</item>\n"),
            'values-v31/pam_splash.xml' => $style($splash['android12_icon'] === 'logo'
                ? $colorBackground . "        <item name=\"android:windowSplashScreenAnimatedIcon\">@drawable/pam_splash_icon</item>\n"
                // The system splash keeps drawing the launcher icon.
                : $colorBackground),
            'drawable/pam_window_background.xml' => $header . "<layer-list xmlns:android=\"http://schemas.android.com/apk/res/android\">\n    <item android:drawable=\"@color/pam_splash_background\" />\n" . $logo . "</layer-list>\n",
            'drawable/pam_splash_icon.xml' => $header . "<layer-list xmlns:android=\"http://schemas.android.com/apk/res/android\">\n    <item>\n        <shape>\n            <solid android:color=\"@android:color/transparent\" />\n            <size android:width=\"240dp\" android:height=\"240dp\" />\n        </shape>\n    </item>\n" . $logo . "</layer-list>\n",
        ];
    }

    /**
     * `Theme.PamNative.Starting`, the theme of the system starting window
     * (PamActivity's manifest theme). It follows the DayNight resources, like
     * `Theme.PamNative`, except with `defaultMode` `dark`: the system draws
     * that window before the app sets its per-app night mode (the first launch
     * on Android 12+, every launch on 8-11), so on a light system it would be
     * light. Then it carries the dark palette in every configuration; Android
     * 13+ switches back to `Theme.PamNative` when the user picks another mode
     * (`PamAppearance.applyStartingWindowTheme`).
     *
     * @param array{background: int, status_bar: int, navigation_bar: int, splash_background: int}|null $dark
     * @param string|null $logoDrawable startingLogo()
     *
     * @return array<string, string|null> contents by resource path, null to remove
     */
    private static function startingWindow(?array $dark, array $splash, ?string $logoDrawable): array
    {
        $header = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n" . self::STARTING . "\n";
        if ($dark === null) {
            return [
                'values/pam_starting_theme.xml' => $header . "<resources>\n    <style name=\"Theme.PamNative.Starting\" parent=\"Theme.PamNative\" />\n</resources>\n",
                'values-v31/pam_starting_theme.xml' => null,
                'drawable/pam_starting_window_background.xml' => null,
                'drawable/pam_starting_splash_icon.xml' => null,
            ];
        }
        $logo = $logoDrawable !== null;
        $colors = '';
        foreach ([
            'pam_starting_window_background' => $dark['background'],
            'pam_starting_status_bar' => $dark['status_bar'],
            'pam_starting_navigation_bar' => $dark['navigation_bar'],
            'pam_starting_splash_background' => $dark['splash_background'],
        ] as $name => $color) {
            $colors .= sprintf("    <color name=\"%s\">#FF%06X</color>\n", $name, $color);
        }
        $style = static fn (string $windowBackground, string $extra): string => $header
            . "<resources xmlns:tools=\"http://schemas.android.com/tools\">\n" . $colors
            . "    <style name=\"Theme.PamNative.Starting\" parent=\"Theme.PamNative\">\n"
            . "        <item name=\"android:windowBackground\">{$windowBackground}</item>\n"
            . "        <item name=\"android:colorBackground\">@color/pam_starting_window_background</item>\n"
            . "        <item name=\"android:statusBarColor\">@color/pam_starting_status_bar</item>\n"
            . "        <item name=\"android:navigationBarColor\">@color/pam_starting_navigation_bar</item>\n"
            . '        <item name="android:windowLightStatusBar">' . (self::wantsDarkIcons($dark['status_bar']) ? 'true' : 'false') . "</item>\n"
            . '        <item name="android:windowLightNavigationBar" tools:targetApi="27">' . (self::wantsDarkIcons($dark['navigation_bar']) ? 'true' : 'false') . "</item>\n"
            . "        <item name=\"android:windowSplashScreenBackground\" tools:targetApi=\"31\">@color/pam_starting_splash_background</item>\n"
            . $extra . "    </style>\n</resources>\n";
        $animatedIcon = $logo && $splash['android12_icon'] === 'logo';
        $box = "    <item\n        android:width=\"{$splash['size']}dp\"\n        android:height=\"{$splash['size']}dp\"\n        android:gravity=\"center\"\n        android:drawable=\"@drawable/{$logoDrawable}\" />\n";

        return [
            'values/pam_starting_theme.xml' => $style($logo ? '@drawable/pam_starting_window_background' : '@color/pam_starting_window_background', ''),
            // Android 12+ paints windowSplashScreenBackground and the icon,
            // like Theme.PamNative.Splash in values-v31.
            'values-v31/pam_starting_theme.xml' => $style('@color/pam_starting_window_background', $animatedIcon
                ? "        <item name=\"android:windowSplashScreenAnimatedIcon\">@drawable/pam_starting_splash_icon</item>\n"
                : ''),
            'drawable/pam_starting_window_background.xml' => $logo
                ? $header . "<layer-list xmlns:android=\"http://schemas.android.com/apk/res/android\">\n    <item android:drawable=\"@color/pam_starting_splash_background\" />\n" . $box . "</layer-list>\n"
                : null,
            'drawable/pam_starting_splash_icon.xml' => $animatedIcon
                ? $header . "<layer-list xmlns:android=\"http://schemas.android.com/apk/res/android\">\n    <item>\n        <shape>\n            <solid android:color=\"@android:color/transparent\" />\n            <size android:width=\"240dp\" android:height=\"240dp\" />\n        </shape>\n    </item>\n" . $box . "</layer-list>\n"
                : null,
        ];
    }

    /**
     * `sync_splash_logos`: copies `appearance.splash` logos into the host
     * resources (`-nodpi`) and removes stale ones.
     */
    public static function syncSplashLogos(Project $project, string $res): void
    {
        $appearance = $project->manifest['appearance'];
        $splash = $appearance['splash'];
        // The dark starting window (startingWindow()) shows the dark logo in
        // every configuration: the image is stored once, unqualified, and the
        // night pam_splash_logo becomes an alias of it.
        $starting = self::startingLogo($appearance) === self::STARTING_LOGO;
        foreach ([
            ['drawable-nodpi', 'pam_splash_logo', $splash['logo']],
            ['drawable-night-nodpi', 'pam_splash_logo', $starting ? null : $splash['dark_logo']],
            ['drawable-nodpi', self::STARTING_LOGO, $starting ? $splash['dark_logo'] : null],
        ] as [$directory, $name, $source]) {
            $targetDirectory = Fs::join($res, $directory);
            foreach (['png', 'webp'] as $extension) {
                $stale = Fs::join($targetDirectory, $name . '.' . $extension);
                if (is_file($stale) && ($source === null ? null : Appearance::splashExtension($source)) !== $extension) {
                    $error = Fs::removeFile($stale);
                    if ($error !== null) {
                        throw new Failure('Cannot remove ' . Fs::display($stale) . ': ' . $error);
                    }
                }
            }
            if ($source === null) {
                continue;
            }
            $extension = Appearance::splashExtension($source) ?? throw new Failure('Invalid splash logo path ' . $source);
            $bytes = Fs::read(Fs::join($project->root, $source), $error);
            if ($bytes === null) {
                throw new Failure('Cannot read appearance.splash logo ' . $source . ': ' . $error);
            }
            $error = Fs::makeDirAll($targetDirectory);
            if ($error !== null) {
                throw new Failure('Cannot create ' . Fs::display($targetDirectory) . ': ' . $error);
            }
            Fs::writeAtomic(Fs::join($targetDirectory, $name . '.' . $extension), $bytes);
        }
        // A values alias: a drawable XML named like the PNG trips lint's IconXmlAndPng.
        $alias = Fs::join($res, 'values-night/pam_splash_logo.xml');
        if ($starting) {
            Fs::writeAtomic($alias, "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n" . self::SPLASH . "\n<resources>\n    <drawable name=\"pam_splash_logo\">@drawable/" . self::STARTING_LOGO . "</drawable>\n</resources>\n");
        } else {
            self::removeIfPresent($alias);
        }
    }

    /** Drawable the starting window draws as its logo, null without one. */
    private static function startingLogo(array $appearance): ?string
    {
        $splash = $appearance['splash'];
        if ($splash['logo'] === null) {
            return null;
        }

        return $appearance['default_mode'] === 'dark' && $splash['dark_logo'] !== null ? self::STARTING_LOGO : 'pam_splash_logo';
    }

    /**
     * `sync_android_icon`: writes (or removes) the adaptive launcher icon.
     * Below minSdk 26 the adaptive icon is qualified `-v26` and Android 7.x
     * gets a square layer-list of the same layers.
     */
    public static function syncIcon(?array $icon, int $minSdk, string $projectRoot, string $res): void
    {
        foreach (self::ICON_LAYERS as $layer) {
            foreach (['png', 'webp'] as $extension) {
                self::removeIfPresent(Fs::join($res, 'drawable-nodpi/' . $layer . '.' . $extension));
            }
        }
        self::removeIfPresent(Fs::join($res, self::ADAPTIVE));
        self::removeIfPresent(Fs::join($res, self::ADAPTIVE_V26));
        self::removeIfPresent(Fs::join($res, self::ICON_COLOR));
        if ($icon === null) {
            return;
        }
        Appearance::validateAndroidIcon($icon);
        $copyLayer = static function (string $source, string $layer) use ($projectRoot, $res): void {
            $extension = Appearance::splashExtension($source) ?? throw new Failure('Invalid android.icon image path ' . $source);
            $bytes = Fs::read(Fs::join($projectRoot, $source), $error);
            if ($bytes === null) {
                throw new Failure('Cannot read android.icon image ' . $source . ': ' . $error);
            }
            Fs::writeAtomic(Fs::join($res, 'drawable-nodpi/' . $layer . '.' . $extension), $bytes);
        };
        $copyLayer($icon['foreground'], 'pam_launcher_foreground');
        $background = $icon['background'];
        if ($background !== null && Appearance::splashExtension($background) !== null) {
            $copyLayer($background, 'pam_launcher_background');
            $background = '@drawable/pam_launcher_background';
        } else {
            $color = ($background === null ? null : Appearance::parseColor($background)) ?? 0xFFFFFF;
            Fs::writeAtomic(Fs::join($res, self::ICON_COLOR), sprintf(
                "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n%s\n<resources>\n    <color name=\"pam_launcher_background\">#FF%06X</color>\n</resources>\n",
                self::ICON,
                $color,
            ));
            $background = '@color/pam_launcher_background';
        }
        $monochrome = '';
        if ($icon['monochrome'] !== null) {
            $copyLayer($icon['monochrome'], 'pam_launcher_monochrome');
            $monochrome = "\n    <monochrome android:drawable=\"@drawable/pam_launcher_monochrome\" />";
        }
        $adaptive = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n" . self::ICON . "\n<adaptive-icon xmlns:android=\"http://schemas.android.com/apk/res/android\">\n"
            . "    <background android:drawable=\"{$background}\" />\n    <foreground android:drawable=\"@drawable/pam_launcher_foreground\" />{$monochrome}\n</adaptive-icon>\n";
        if ($minSdk >= 26) {
            Fs::writeAtomic(Fs::join($res, self::ADAPTIVE), $adaptive);
            return;
        }
        Fs::writeAtomic(Fs::join($res, self::ADAPTIVE_V26), $adaptive);
        $crop = self::LEGACY_CROP_DP;
        Fs::writeAtomic(
            Fs::join($res, self::ADAPTIVE),
            "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n" . self::ICON . "\n<!-- Android 7.x: no adaptive icons; the same layers as a square icon. -->\n"
            . "<layer-list xmlns:android=\"http://schemas.android.com/apk/res/android\">\n    <item android:drawable=\"{$background}\" />\n    <item\n"
            . "        android:drawable=\"@drawable/pam_launcher_foreground\"\n        android:bottom=\"-{$crop}dp\"\n        android:left=\"-{$crop}dp\"\n"
            . "        android:right=\"-{$crop}dp\"\n        android:top=\"-{$crop}dp\" />\n</layer-list>\n",
        );
    }

    private static function removeIfPresent(string $path): void
    {
        clearstatcache();
        if (is_file($path)) {
            $error = Fs::removeFile($path);
            if ($error !== null) {
                throw new Failure('Cannot remove ' . Fs::display($path) . ': ' . $error);
            }
        }
    }

    /** `res/values/pam_safe_area.xml`. */
    public static function safeArea(int $bottomFallback): string
    {
        return "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated from pam-native.json \"android.safeAreaBottomFallback\" by the PAM Native CLI. -->\n<resources>\n"
            . '    <integer name="pam_safe_area_bottom_fallback_dp">' . min($bottomFallback, 96) . "</integer>\n</resources>\n";
    }

    /** `res/values/pam_error_overlay.xml`. */
    public static function errorOverlay(string $mode): string
    {
        $value = match ($mode) {
            'off' => 0,
            'always' => 2,
            default => 1,
        };

        return "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated from pam-native.json \"devErrorOverlay\" by the PAM Native CLI. -->\n<resources>\n"
            . '    <integer name="pam_dev_error_overlay">' . $value . "</integer>\n</resources>\n";
    }

    /** `linking.openSchemes` as the string array SystemModule accepts. */
    public static function linking(array $schemes): string
    {
        $items = '';
        foreach ($schemes as $scheme) {
            $items .= '        <item>' . $scheme . "</item>\n";
        }

        return "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated from pam-native.json \"linking.openSchemes\" by the PAM Native CLI. -->\n<resources>\n"
            . "    <string-array name=\"pam_open_url_schemes\" translatable=\"false\">\n" . $items . "    </string-array>\n</resources>\n";
    }
}
