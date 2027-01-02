<?php

declare(strict_types=1);

namespace Pam\Native\I18n;

use Closure;
use InvalidArgumentException;

/**
 * Message catalogs and `t()`.
 *
 * - Keys are `namespace.key`. A catalog maps namespaces to flat
 *   `key => text` maps.
 * - Only the active locale and the source locale (the fallback) are ever
 *   loaded; a catalog may be an array or a loader closure.
 * - `{name}` placeholders are interpolated. Numbers are grouped for the locale.
 * - A numeric `count` picks `_zero` (only for 0, when present), then `_one` or
 *   `_other`.
 * - A missing key returns the key itself.
 *
 * The active locale is the app's override ({@see self::use()}) when it set
 * one, else the device language the host reports, resolved against the
 * registered catalogs ("pt-BR" → "pt", {@see self::resolve()}), else the
 * source locale. Without an override it follows the device: when the host
 * reports another system language, the next t() uses it, and the runtime
 * renders again.
 */
final class I18n
{
    /** @var array<string, array<string, array<string, string>>|Closure(): array<string, array<string, string>>> */
    private static array $catalogs = [];
    /** @var array<string, array<string, array<string, string>>> */
    private static array $loaded = [];
    /** @var array<string, Closure(float|int): string> */
    private static array $pluralRules = [];
    private static string $source = 'en';
    private static ?string $locale = null;
    /** The tag given to use() ("pt-BR"), before it was resolved to a catalog. */
    private static ?string $preferred = null;
    /** The system language tag the host reported ("pt-BR"), null until it did. */
    private static ?string $device = null;
    /** False until $device was read from the boot metrics or reported. */
    private static bool $deviceKnown = false;
    /** resolve($device), kept until a catalog, the source or the device changes. */
    private static ?string $deviceResolved = null;
    /** IANA time zone override (useTimezone()); null follows the device. */
    private static ?string $timezone = null;
    /** @var array<int, Closure(): void> */
    private static array $listeners = [];
    private static int $nextListener = 1;

    private function __construct()
    {
    }

    /**
     * Registers the catalog of a locale (language subtag, e.g. `pt`).
     *
     * @param array<string, array<string, string>>|Closure(): array<string, array<string, string>> $catalog
     */
    public static function catalog(string $locale, array|Closure $catalog): void
    {
        $locale = self::language($locale);
        self::$catalogs[$locale] = $catalog;
        unset(self::$loaded[$locale]);
        self::$deviceResolved = null;
    }

    /** The locale whose copy is the source of truth and the fallback of every other one. */
    public static function source(string $locale): void
    {
        self::$source = self::language($locale);
        self::$deviceResolved = null;
    }

    public static function sourceLocale(): string
    {
        return self::$source;
    }

    /** @return list<string> registered locales, source first */
    public static function locales(): array
    {
        $locales = array_keys(self::$catalogs);
        usort($locales, static fn (string $a, string $b): int => ($b === self::$source) <=> ($a === self::$source));

        return $locales;
    }

    /**
     * Overrides the language (the app's preference over the system one).
     * `null` removes the override; useLocale() then follows the device again.
     */
    public static function use(?string $locale): void
    {
        $tag = $locale === null ? null : trim($locale);
        if ($tag === '') $tag = null;
        $resolved = $tag === null ? null : self::resolve($tag);
        if ($resolved === self::$locale && $tag === self::$preferred) return;
        self::$locale = $resolved;
        self::$preferred = $tag;
        self::notify();
    }

    /** The tag given to use() ("pt-BR"), or null when no override is set. */
    public static function preferredLocale(): ?string
    {
        return self::$preferred;
    }

    /**
     * Overrides the time zone useTimezone() reports (an IANA name such as
     * "America/Sao_Paulo"); `null` follows the device again.
     */
    public static function useTimezone(?string $timezone): void
    {
        if ($timezone !== null) {
            try {
                $timezone = (new \DateTimeZone($timezone))->getName();
            } catch (\Exception) {
                throw new InvalidArgumentException("Unknown time zone '{$timezone}'.");
            }
        }
        if ($timezone === self::$timezone) return;
        self::$timezone = $timezone;
        self::notify();
    }

    public static function timezone(): ?string
    {
        return self::$timezone;
    }

    /**
     * Called after use() or useTimezone() changes an override (useLocale()
     * and useTimezone() subscribe through one shared listener).
     *
     * @param Closure(): void $listener
     */
    public static function onChange(Closure $listener): int
    {
        $id = self::$nextListener++;
        self::$listeners[$id] = $listener;

        return $id;
    }

    public static function offChange(int $subscription): void
    {
        unset(self::$listeners[$subscription]);
    }

    private static function notify(): void
    {
        foreach (self::$listeners as $listener) $listener();
    }

    public static function locale(): string
    {
        if (self::$locale !== null) return self::$locale;
        if (!self::$deviceKnown) {
            self::$deviceKnown = true;
            self::$device = self::bootLocale();
        }
        if (self::$device === null) return self::$source;

        return self::$deviceResolved ??= self::resolve(self::$device);
    }

    /**
     * @internal The host reported the system language (the boot metrics, a
     * window metrics event or DeviceInfo). Returns true when the active
     * locale changed: no override is set and the new tag resolves to another
     * catalog, so what was rendered is in the old language.
     */
    public static function deviceLocale(?string $tag): bool
    {
        $tag = $tag === null ? null : trim($tag);
        if ($tag === '') $tag = null;
        $before = self::locale();
        if ($tag === self::$device) return false;
        self::$device = $tag;
        self::$deviceResolved = null;

        return self::locale() !== $before;
    }

    /**
     * @internal Forgets the reported system language (tests, hot reload): the
     * next read takes it from the boot metrics again.
     */
    public static function forgetDevice(): void
    {
        self::$device = null;
        self::$deviceKnown = false;
        self::$deviceResolved = null;
    }

    /** The system language tag the host reported ("pt-BR"), or null before it did. */
    public static function deviceLocaleTag(): ?string
    {
        self::locale();

        return self::$device;
    }

    /**
     * Picks a registered locale for a preference or a system language tag
     * ("pt_BR", "pt-PT", "es-419", "fr-CA"): the first registered match of its
     * language subtag, else the source locale.
     */
    public static function resolve(?string ...$tags): string
    {
        foreach ($tags as $tag) {
            $language = self::language((string) $tag);
            if ($language !== '' && isset(self::$catalogs[$language])) {
                return $language;
            }
        }

        return self::$source;
    }

    /**
     * Plural category (`one` | `other`) of a count. Default rule: exactly 1 is
     * `one`; French-style languages register `n < 2`.
     *
     * @param Closure(float|int): string $rule
     */
    public static function pluralRule(string $locale, Closure $rule): void
    {
        self::$pluralRules[self::language($locale)] = $rule;
    }

    public static function pluralCategory(float|int $count, ?string $locale = null): string
    {
        $locale ??= self::locale();
        $rule = self::$pluralRules[$locale] ?? null;
        if ($rule !== null) {
            return $rule($count);
        }
        $n = abs($count);
        if ($locale === 'fr') {
            return $n < 2 ? 'one' : 'other';
        }

        return $n == 1 ? 'one' : 'other';
    }

    /** @param array<string, scalar|null> $params */
    public static function t(string $key, array $params = []): string
    {
        return self::translateIn(self::locale(), $key, $params);
    }

    /** True when the key (or one of its plural forms) exists in the active or source catalog. */
    public static function has(string $key): bool
    {
        foreach ([self::locale(), self::$source] as $locale) {
            if (self::lookup($locale, $key) !== null || self::lookup($locale, $key.'_other') !== null) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, scalar|null> $params */
    public static function translateIn(string $locale, string $key, array $params = []): string
    {
        $locale = self::language($locale);
        $text = self::find($locale, $key, $params);
        if ($text === null && $locale !== self::$source) {
            $text = self::find(self::$source, $key, $params);
        }

        return $text === null ? $key : self::interpolate($text, $params, $locale);
    }

    /** Pipe-separated list entries (month names, weekday initials…). @return list<string> */
    public static function list(string $key): array
    {
        return explode('|', self::t($key));
    }

    /** Locale grouping: pt "1.234", en "1,234", es "1234" / "12.345", fr "1 234". */
    public static function formatNumber(float|int $value, ?string $locale = null, int $decimals = 0): string
    {
        $locale ??= self::locale();
        [$thousands, $decimal, $minimumGroup] = match ($locale) {
            'pt', 'de', 'it', 'nl' => ['.', ',', 4],
            'es' => ['.', ',', 5],
            'fr' => ["\u{202F}", ',', 4],
            default => [',', '.', 4],
        };
        $negative = $value < 0;
        $formatted = number_format(abs($value), $decimals, $decimal, '');
        [$integer, $fraction] = array_pad(explode($decimal, $formatted, 2), 2, null);
        if (strlen($integer) >= $minimumGroup) {
            $integer = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', $thousands, $integer);
        }

        return ($negative ? '-' : '').$integer.($fraction === null ? '' : $decimal.$fraction);
    }

    /** @internal Tests and hot reload. */
    public static function reset(): void
    {
        self::$catalogs = [];
        self::$loaded = [];
        self::$pluralRules = [];
        self::$source = 'en';
        $changed = self::$locale !== null || self::$preferred !== null || self::$timezone !== null;
        self::$locale = null;
        self::$preferred = null;
        self::$timezone = null;
        self::$device = null;
        self::$deviceKnown = false;
        self::$deviceResolved = null;
        if ($changed) self::notify();
    }

    /**
     * The system language the host exported before PHP started
     * (`locale` in `PAM_BOOT_METRICS`), so the first frame is already in it.
     */
    private static function bootLocale(): ?string
    {
        $raw = getenv('PAM_BOOT_METRICS');
        $values = is_string($raw) && $raw !== '' && strlen($raw) < 4_096 ? json_decode($raw, true) : null;
        $tag = is_array($values) ? ($values['locale'] ?? null) : null;
        if (!is_string($tag)) return null;
        $tag = trim($tag);

        return $tag === '' || strlen($tag) > 64 ? null : $tag;
    }

    /** @param array<string, scalar|null> $params */
    private static function find(string $locale, string $key, array $params): ?string
    {
        $count = $params['count'] ?? null;
        if (is_int($count) || is_float($count)) {
            if ($count == 0 && ($zero = self::lookup($locale, $key.'_zero')) !== null) {
                return $zero;
            }
            $plural = self::lookup($locale, $key.'_'.self::pluralCategory($count, $locale)) ?? self::lookup($locale, $key.'_other');
            if ($plural !== null) {
                return $plural;
            }
        }

        return self::lookup($locale, $key);
    }

    private static function lookup(string $locale, string $key): ?string
    {
        $dot = strpos($key, '.');
        if ($dot === false || $dot === 0) {
            return null;
        }
        $messages = self::messages($locale);
        $value = $messages[substr($key, 0, $dot)][substr($key, $dot + 1)] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @return array<string, array<string, string>> */
    private static function messages(string $locale): array
    {
        if (isset(self::$loaded[$locale])) {
            return self::$loaded[$locale];
        }
        $catalog = self::$catalogs[$locale] ?? [];
        if ($catalog instanceof Closure) {
            $catalog = $catalog();
            if (!is_array($catalog)) {
                throw new InvalidArgumentException("The {$locale} catalog loader must return an array.");
            }
        }

        return self::$loaded[$locale] = $catalog;
    }

    /** @param array<string, scalar|null> $params */
    private static function interpolate(string $text, array $params, string $locale): string
    {
        if ($params === [] || !str_contains($text, '{')) {
            return $text;
        }

        return (string) preg_replace_callback('/\{(\w+)\}/', static function (array $match) use ($params, $locale): string {
            $value = $params[$match[1]] ?? null;
            if ($value === null) {
                return $match[0];
            }
            if (is_int($value) || (is_float($value) && floor($value) === $value)) {
                return self::formatNumber($value, $locale);
            }
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }

            return (string) $value;
        }, $text);
    }

    /** @internal Language subtag of a tag ("pt-BR" -> "pt"). */
    public static function language(string $tag): string
    {
        $parts = preg_split('/[-_@.]/', strtolower(trim($tag))) ?: [''];

        return $parts[0];
    }
}
