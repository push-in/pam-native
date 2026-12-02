<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Support;

/**
 * Text formatting that matches the Rust CLI byte for byte: `{:?}` of
 * strings and floats, float `Display`, lossy UTF-8 and padding by
 * characters.
 */
final class Rust
{
    /** `format!("{:?}", text)`. */
    public static function debug(string $text): string
    {
        $text = self::lossy($text);
        $result = '"';
        $length = strlen($text);
        for ($offset = 0; $offset < $length;) {
            $byte = ord($text[$offset]);
            $size = $byte < 0x80 ? 1 : ($byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4));
            $character = substr($text, $offset, $size);
            $offset += $size;
            $result .= match ($character) {
                "\0" => '\\0',
                "\t" => '\\t',
                "\r" => '\\r',
                "\n" => '\\n',
                '\\' => '\\\\',
                '"' => '\\"',
                default => self::printable($character) ? $character : sprintf('\\u{%x}', self::codePoint($character)),
            };
        }

        return $result . '"';
    }

    private static function printable(string $character): bool
    {
        if (strlen($character) === 1) {
            $code = ord($character);

            return $code >= 0x20 && $code < 0x7F;
        }

        // Rust escapes control, format, separator, private-use and
        // unassigned characters and grapheme extenders.
        return preg_match('/^[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\p{Zs}\p{Co}\p{Cn}\p{Mn}\p{Me}]$/u', $character) !== 1;
    }

    /** Code point of one UTF-8 character. */
    public static function codePoint(string $character): int
    {
        $bytes = array_values(unpack('C*', $character) ?: []);

        return match (count($bytes)) {
            1 => $bytes[0],
            2 => (($bytes[0] & 0x1F) << 6) | ($bytes[1] & 0x3F),
            3 => (($bytes[0] & 0x0F) << 12) | (($bytes[1] & 0x3F) << 6) | ($bytes[2] & 0x3F),
            default => (($bytes[0] & 0x07) << 18) | (($bytes[1] & 0x3F) << 12) | (($bytes[2] & 0x3F) << 6) | ($bytes[3] & 0x3F),
        };
    }

    /** `String::from_utf8_lossy`: each invalid sequence becomes U+FFFD. */
    public static function lossy(string $bytes): string
    {
        if (preg_match('//u', $bytes) === 1) {
            return $bytes;
        }
        $result = '';
        $length = strlen($bytes);
        for ($offset = 0; $offset < $length;) {
            $byte = ord($bytes[$offset]);
            if ($byte < 0x80) {
                $result .= $bytes[$offset++];
                continue;
            }
            [$size, $low, $high] = match (true) {
                $byte >= 0xC2 && $byte <= 0xDF => [2, 0x80, 0xBF],
                $byte === 0xE0 => [3, 0xA0, 0xBF],
                $byte >= 0xE1 && $byte <= 0xEC, $byte === 0xEE, $byte === 0xEF => [3, 0x80, 0xBF],
                $byte === 0xED => [3, 0x80, 0x9F],
                $byte === 0xF0 => [4, 0x90, 0xBF],
                $byte >= 0xF1 && $byte <= 0xF3 => [4, 0x80, 0xBF],
                $byte === 0xF4 => [4, 0x80, 0x8F],
                default => [0, 0, 0],
            };
            if ($size === 0) {
                $result .= "\u{FFFD}";
                $offset++;
                continue;
            }
            $valid = 1;
            for ($index = 1; $index < $size; $index++) {
                $next = $offset + $index < $length ? ord($bytes[$offset + $index]) : -1;
                [$minimum, $maximum] = $index === 1 ? [$low, $high] : [0x80, 0xBF];
                if ($next < $minimum || $next > $maximum) {
                    break;
                }
                $valid++;
            }
            if ($valid === $size) {
                $result .= substr($bytes, $offset, $size);
            } else {
                $result .= "\u{FFFD}";
            }
            $offset += $valid;
        }

        return $result;
    }

    /** `format!("{:<width$}", text)`: pads by characters. */
    public static function padRight(string $text, int $width): string
    {
        $characters = preg_match_all('/./su', $text);
        $count = $characters === false ? strlen($text) : $characters;

        return $count >= $width ? $text : $text . str_repeat(' ', $width - $count);
    }

    /**
     * Shortest decimal digits that round-trip, and the exponent of the first
     * digit (`d.ddd × 10^exponent`).
     *
     * @return array{0: string, 1: int}
     */
    private static function shortest(float $value, bool $single): array
    {
        $value = abs($value);
        if ($value === 0.0) {
            return ['0', 0];
        }
        for ($precision = 0; $precision < 17; $precision++) {
            $text = sprintf('%.' . $precision . 'e', $value);
            $parsed = (float) $text;
            if ($single ? self::toF32($parsed) === $value : $parsed === $value) {
                break;
            }
        }
        [$mantissa, $exponent] = explode('e', $text);
        $digits = rtrim(str_replace('.', '', $mantissa), '0');

        return [$digits === '' ? '0' : $digits, (int) $exponent];
    }

    public static function toF32(float $value): float
    {
        $unpacked = unpack('g', pack('g', $value));

        return (float) $unpacked[1];
    }

    /** Plain decimal text of shortest digits (`Display`, no exponent). */
    private static function decimal(string $digits, int $exponent, bool $forceFraction): string
    {
        $count = strlen($digits);
        if ($exponent >= $count - 1) {
            $text = $digits . str_repeat('0', $exponent - $count + 1);

            return $forceFraction ? $text . '.0' : $text;
        }
        if ($exponent >= 0) {
            return substr($digits, 0, $exponent + 1) . '.' . substr($digits, $exponent + 1);
        }

        return '0.' . str_repeat('0', -$exponent - 1) . $digits;
    }

    /** Rust `Display` of an `f32` (`{}`). */
    public static function f32(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'inf' : '-inf';
        }
        [$digits, $exponent] = self::shortest($value, true);

        return ($value < 0 || ($value === 0.0 && fdiv(1, $value) < 0) ? '-' : '') . self::decimal($digits, $exponent, false);
    }

    /** Rust `Debug` of an `f32` (`{:?}`). */
    public static function f32Debug(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'inf' : '-inf';
        }
        $sign = $value < 0 || ($value === 0.0 && fdiv(1, $value) < 0) ? '-' : '';
        [$digits, $exponent] = self::shortest($value, true);
        $magnitude = abs($value);
        if ($magnitude !== 0.0 && ($magnitude < 1e-4 || $magnitude >= 1e16)) {
            $mantissa = strlen($digits) > 1 ? $digits[0] . '.' . substr($digits, 1) : $digits;

            return $sign . $mantissa . 'e' . $exponent;
        }

        return $sign . self::decimal($digits, $exponent, true);
    }

    /** `format!("{:.N}", value)`: exact decimal rounding, ties to even. */
    public static function fixed(float $value, int $decimals): string
    {
        return sprintf('%.' . $decimals . 'F', $value);
    }

    /** serde_json's float text (zmij): shortest digits, `1e+20` style exponents. */
    public static function f64(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'inf' : '-inf';
        }
        $sign = $value < 0 || ($value === 0.0 && fdiv(1, $value) < 0) ? '-' : '';
        [$digits, $exponent] = self::shortest($value, false);
        if ($exponent >= -5 && $exponent <= 15) {
            return $sign . self::decimal($digits, $exponent, true);
        }
        $mantissa = strlen($digits) > 1 ? $digits[0] . '.' . substr($digits, 1) : $digits;

        return $sign . $mantissa . 'e' . ($exponent >= 0 ? '+' : '-') . abs($exponent);
    }

    /** `ExitStatus` Display on Unix. */
    public static function exitStatus(int $code): string
    {
        return 'exit status: ' . $code;
    }
}
