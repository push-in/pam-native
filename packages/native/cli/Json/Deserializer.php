<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Json;

/**
 * A port of serde_json's slice deserializer driven by {@see Type}: the same
 * accepted documents, the same error messages and the same error positions.
 * Every method mirrors the serde_json function of the same name, including
 * which bytes are consumed before an error is positioned.
 */
final class Deserializer
{
    private const string U64_MAX = '18446744073709551615';

    private int $index = 0;
    private readonly int $length;
    private int $remainingDepth = 128;

    private function __construct(private readonly string $input, private readonly bool $validateUtf8)
    {
        $this->length = strlen($input);
    }

    /** `serde_json::from_str` (the input is valid UTF-8). */
    public static function fromStr(string $input, array $type): mixed
    {
        return (new self($input, false))->document($type);
    }

    /** `serde_json::from_slice` (string contents are checked for UTF-8). */
    public static function fromSlice(string $input, array $type): mixed
    {
        return (new self($input, true))->document($type);
    }

    private function document(array $type): mixed
    {
        $value = $this->deserialize($type);
        if ($this->parseWhitespace() !== null) {
            throw $this->peekError('trailing characters');
        }

        return $value;
    }

    // ---- reader -----------------------------------------------------------

    private function peek(): ?string
    {
        return $this->index < $this->length ? $this->input[$this->index] : null;
    }

    private function peekOrNull(): string
    {
        return $this->peek() ?? "\0";
    }

    private function eat(): void
    {
        $this->index++;
    }

    private function next(): ?string
    {
        if ($this->index < $this->length) {
            return $this->input[$this->index++];
        }

        return null;
    }

    /** @return array{int, int} */
    private function positionOf(int $index): array
    {
        $before = substr($this->input, 0, $index);
        $newline = strrpos($before, "\n");
        $start = $newline === false ? 0 : $newline + 1;

        return [1 + substr_count($before, "\n", 0, $start), $index - $start];
    }

    public function error(string $message): JsonError
    {
        [$line, $column] = $this->positionOf($this->index);

        return new JsonError($message, $line, $column);
    }

    private function peekError(string $message): JsonError
    {
        [$line, $column] = $this->positionOf(min($this->length, $this->index + 1));

        return new JsonError($message, $line, $column);
    }

    private function fix(JsonError $error): JsonError
    {
        return $error->errorLine === 0 ? $this->error($error->text) : $error;
    }

    private function parseWhitespace(): ?string
    {
        while (true) {
            $peek = $this->peek();
            if ($peek === ' ' || $peek === "\n" || $peek === "\t" || $peek === "\r") {
                $this->eat();
                continue;
            }

            return $peek;
        }
    }

    private function parseIdent(string $ident): void
    {
        for ($offset = 0, $count = strlen($ident); $offset < $count; $offset++) {
            $next = $this->next();
            if ($next === null) {
                throw $this->error('EOF while parsing a value');
            }
            if ($next !== $ident[$offset]) {
                throw $this->error('expected ident');
            }
        }
    }

    // ---- strings -----------------------------------------------------------

    /** `parse_str` after the opening quote. */
    private function parseStr(): string
    {
        $scratch = '';
        $start = $this->index;
        while (true) {
            $span = strcspn($this->input, "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
                . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f", $this->index);
            $this->index += $span;
            if ($this->index >= $this->length) {
                $this->index = $this->length;
                throw $this->error('EOF while parsing a string');
            }
            $byte = $this->input[$this->index];
            if ($byte === '"') {
                $scratch .= substr($this->input, $start, $this->index - $start);
                $this->index++;
                if ($this->validateUtf8 && preg_match('//u', $scratch) !== 1) {
                    throw $this->error('invalid unicode code point');
                }

                return $scratch;
            }
            if ($byte === '\\') {
                $scratch .= substr($this->input, $start, $this->index - $start);
                $this->index++;
                $scratch .= $this->parseEscape();
                $start = $this->index;
                continue;
            }
            $this->index++;
            throw $this->error('control character (\\u0000-\\u001F) found while parsing a string');
        }
    }

    private function parseEscape(): string
    {
        $character = $this->next();
        if ($character === null) {
            throw $this->error('EOF while parsing a string');
        }

        return match ($character) {
            '"' => '"',
            '\\' => '\\',
            '/' => '/',
            'b' => "\x08",
            'f' => "\x0c",
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'u' => $this->parseUnicodeEscape(),
            default => throw $this->error('invalid escape'),
        };
    }

    private function decodeHexEscape(): int
    {
        if ($this->length - $this->index < 4) {
            $this->index = $this->length;
            throw $this->error('EOF while parsing a string');
        }
        $digits = substr($this->input, $this->index, 4);
        $this->index += 4;
        if (strspn($digits, '0123456789abcdefABCDEF') !== 4) {
            throw $this->error('invalid escape');
        }

        return (int) hexdec($digits);
    }

    private function parseUnicodeEscape(): string
    {
        $code = $this->decodeHexEscape();
        if ($code >= 0xDC00 && $code <= 0xDFFF) {
            throw $this->error('lone leading surrogate in hex escape');
        }
        if ($code < 0xD800 || $code > 0xDBFF) {
            return self::utf8($code);
        }
        $peek = $this->peek();
        if ($peek === null) {
            throw $this->error('EOF while parsing a string');
        }
        $this->eat();
        if ($peek !== '\\') {
            throw $this->error('unexpected end of hex escape');
        }
        $peek = $this->peek();
        if ($peek === null) {
            throw $this->error('EOF while parsing a string');
        }
        $this->eat();
        if ($peek !== 'u') {
            throw $this->error('unexpected end of hex escape');
        }
        $low = $this->decodeHexEscape();
        if ($low < 0xDC00 || $low > 0xDFFF) {
            throw $this->error('lone leading surrogate in hex escape');
        }

        return self::utf8(((($code - 0xD800) << 10) | ($low - 0xDC00)) + 0x10000);
    }

    private static function utf8(int $code): string
    {
        return match (true) {
            $code < 0x80 => chr($code),
            $code < 0x800 => chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F)),
            $code < 0x10000 => chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F)),
            default => chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F))
                . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F)),
        };
    }

    private function ignoreStr(): void
    {
        while (true) {
            $span = strcspn($this->input, "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
                . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f", $this->index);
            $this->index += $span;
            if ($this->index >= $this->length) {
                $this->index = $this->length;
                throw $this->error('EOF while parsing a string');
            }
            $byte = $this->input[$this->index];
            if ($byte === '"') {
                $this->index++;
                return;
            }
            if ($byte === '\\') {
                $this->index++;
                $character = $this->next();
                if ($character === null) {
                    throw $this->error('EOF while parsing a string');
                }
                if ($character === 'u') {
                    $this->decodeHexEscape();
                } elseif (!str_contains('"\\/bfnrt', $character)) {
                    throw $this->error('invalid escape');
                }
                continue;
            }
            throw $this->error('control character (\\u0000-\\u001F) found while parsing a string');
        }
    }

    // ---- numbers ------------------------------------------------------------

    /**
     * `parse_integer`: an unsigned value (int or {@see U64}), a negative int,
     * or a float.
     */
    private function parseInteger(bool $positive): int|float|U64
    {
        $next = $this->next();
        if ($next === null) {
            throw $this->error('EOF while parsing a value');
        }
        if ($next === '0') {
            $peek = $this->peekOrNull();
            if ($peek >= '0' && $peek <= '9') {
                throw $this->peekError('invalid number');
            }

            return $this->parseNumber($positive, '0');
        }
        if ($next < '1' || $next > '9') {
            throw $this->error('invalid number');
        }
        $significand = $next;
        while (true) {
            $peek = $this->peekOrNull();
            if ($peek < '0' || $peek > '9') {
                return $this->parseNumber($positive, $significand);
            }
            if (self::overflows($significand . $peek)) {
                return $this->parseLongInteger($positive, $significand);
            }
            $this->eat();
            $significand .= $peek;
        }
    }

    private static function overflows(string $digits): bool
    {
        $digits = ltrim($digits, '0');

        return strlen($digits) > 20 || (strlen($digits) === 20 && strcmp($digits, self::U64_MAX) > 0);
    }

    private static function unsignedValue(string $digits): int|U64
    {
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return 0;
        }
        if (strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, (string) PHP_INT_MAX) <= 0)) {
            return (int) $digits;
        }

        return new U64($digits);
    }

    private function parseNumber(bool $positive, string $significand): int|float|U64
    {
        $peek = $this->peekOrNull();
        if ($peek === '.') {
            return $this->parseDecimal($positive, $significand, 0);
        }
        if ($peek === 'e' || $peek === 'E') {
            return $this->parseExponent($positive, $significand, 0);
        }
        if ($positive) {
            return self::unsignedValue($significand);
        }
        $value = self::unsignedValue($significand);
        // `(significand as i64).wrapping_neg()`: zero and anything below
        // i64::MIN become a float.
        if ($value === 0) {
            return -0.0;
        }
        if (is_int($value)) {
            return -$value;
        }
        if ($value->digits === '9223372036854775808') {
            return PHP_INT_MIN;
        }

        return -(float) $value->digits;
    }

    private function parseDecimal(bool $positive, string $significand, int $exponentBefore): float
    {
        $this->eat();
        $after = 0;
        while (true) {
            $peek = $this->peekOrNull();
            if ($peek < '0' || $peek > '9') {
                break;
            }
            if (self::overflows($significand . $peek)) {
                return $this->parseDecimalOverflow($positive, $significand, $exponentBefore + $after);
            }
            $this->eat();
            $significand .= $peek;
            $after--;
        }
        if ($after === 0) {
            throw $this->peek() !== null ? $this->peekError('invalid number') : $this->peekError('EOF while parsing a value');
        }
        $exponent = $exponentBefore + $after;
        $peek = $this->peekOrNull();
        if ($peek === 'e' || $peek === 'E') {
            return $this->parseExponent($positive, $significand, $exponent);
        }

        return $this->f64FromParts($positive, $significand, $exponent);
    }

    private function parseExponent(bool $positive, string $significand, int $startingExponent): float
    {
        $this->eat();
        $positiveExponent = true;
        $peek = $this->peekOrNull();
        if ($peek === '+') {
            $this->eat();
        } elseif ($peek === '-') {
            $this->eat();
            $positiveExponent = false;
        }
        $next = $this->next();
        if ($next === null) {
            throw $this->error('EOF while parsing a value');
        }
        if ($next < '0' || $next > '9') {
            throw $this->error('invalid number');
        }
        $exponent = (int) $next;
        while (true) {
            $peek = $this->peekOrNull();
            if ($peek < '0' || $peek > '9') {
                break;
            }
            $this->eat();
            $digit = (int) $peek;
            if ($exponent >= intdiv(2147483647, 10) && ($exponent > intdiv(2147483647, 10) || $digit > 2147483647 % 10)) {
                return $this->parseExponentOverflow($positive, ltrim($significand, '0') === '', $positiveExponent);
            }
            $exponent = $exponent * 10 + $digit;
        }
        $final = $positiveExponent ? $startingExponent + $exponent : $startingExponent - $exponent;
        $final = max(-2147483648, min(2147483647, $final));

        return $this->f64FromParts($positive, $significand, $final);
    }

    private function parseLongInteger(bool $positive, string $significand): float
    {
        $exponent = 0;
        while (true) {
            $peek = $this->peekOrNull();
            if ($peek >= '0' && $peek <= '9') {
                $this->eat();
                $exponent++;
                continue;
            }
            if ($peek === '.') {
                return $this->parseDecimal($positive, $significand, $exponent);
            }
            if ($peek === 'e' || $peek === 'E') {
                return $this->parseExponent($positive, $significand, $exponent);
            }

            return $this->f64FromParts($positive, $significand, $exponent);
        }
    }

    private function parseDecimalOverflow(bool $positive, string $significand, int $exponent): float
    {
        while (($peek = $this->peekOrNull()) >= '0' && $peek <= '9') {
            $this->eat();
        }
        $peek = $this->peekOrNull();
        if ($peek === 'e' || $peek === 'E') {
            return $this->parseExponent($positive, $significand, $exponent);
        }

        return $this->f64FromParts($positive, $significand, $exponent);
    }

    private function parseExponentOverflow(bool $positive, bool $zeroSignificand, bool $positiveExponent): float
    {
        if (!$zeroSignificand && $positiveExponent) {
            throw $this->error('number out of range');
        }
        while (($peek = $this->peekOrNull()) >= '0' && $peek <= '9') {
            $this->eat();
        }

        return $positive ? 0.0 : -0.0;
    }

    /** serde_json's `f64_from_parts` without `float_roundtrip` (POW10 scaling). */
    private function f64FromParts(bool $positive, string $significand, int $exponent): float
    {
        $value = (float) (ltrim($significand, '0') === '' ? '0' : ltrim($significand, '0'));
        while (true) {
            $magnitude = abs($exponent);
            if ($magnitude <= 308) {
                $power = (float) ('1e' . $magnitude);
                if ($exponent >= 0) {
                    $value *= $power;
                    if (is_infinite($value)) {
                        throw $this->error('number out of range');
                    }
                } else {
                    $value /= $power;
                }
                break;
            }
            if ($value === 0.0) {
                break;
            }
            if ($exponent >= 0) {
                throw $this->error('number out of range');
            }
            $value /= 1e308;
            $exponent += 308;
        }

        return $positive ? $value : -$value;
    }

    private function parseAnyNumber(bool $positive): int|float|U64
    {
        return $this->parseInteger($positive);
    }

    private function ignoreInteger(): void
    {
        $next = $this->next() ?? "\0";
        if ($next === '0') {
            $peek = $this->peekOrNull();
            if ($peek >= '0' && $peek <= '9') {
                throw $this->peekError('invalid number');
            }
        } elseif ($next >= '1' && $next <= '9') {
            while (($peek = $this->peekOrNull()) >= '0' && $peek <= '9') {
                $this->eat();
            }
        } else {
            throw $this->error('invalid number');
        }
        $peek = $this->peekOrNull();
        if ($peek === '.') {
            $this->ignoreDecimal();
        } elseif ($peek === 'e' || $peek === 'E') {
            $this->ignoreExponent();
        }
    }

    private function ignoreDecimal(): void
    {
        $this->eat();
        $digits = false;
        while (($peek = $this->peekOrNull()) >= '0' && $peek <= '9') {
            $this->eat();
            $digits = true;
        }
        if (!$digits) {
            throw $this->peekError('invalid number');
        }
        $peek = $this->peekOrNull();
        if ($peek === 'e' || $peek === 'E') {
            $this->ignoreExponent();
        }
    }

    private function ignoreExponent(): void
    {
        $this->eat();
        $peek = $this->peekOrNull();
        if ($peek === '+' || $peek === '-') {
            $this->eat();
        }
        $next = $this->next() ?? "\0";
        if ($next < '0' || $next > '9') {
            throw $this->error('invalid number');
        }
        while (($peek = $this->peekOrNull()) >= '0' && $peek <= '9') {
            $this->eat();
        }
    }

    // ---- structure ----------------------------------------------------------

    private function parseObjectColon(): void
    {
        $peek = $this->parseWhitespace();
        if ($peek === ':') {
            $this->eat();
            return;
        }
        throw $peek !== null ? $this->peekError('expected `:`') : $this->peekError('EOF while parsing an object');
    }

    private function endSeq(): ?JsonError
    {
        $peek = $this->parseWhitespace();
        if ($peek === ']') {
            $this->eat();
            return null;
        }
        if ($peek === ',') {
            $this->eat();
            return $this->parseWhitespace() === ']' ? $this->peekError('trailing comma') : $this->peekError('trailing characters');
        }

        return $peek !== null ? $this->peekError('trailing characters') : $this->peekError('EOF while parsing a list');
    }

    private function endMap(): ?JsonError
    {
        $peek = $this->parseWhitespace();
        if ($peek === '}') {
            $this->eat();
            return null;
        }
        if ($peek === ',') {
            return $this->peekError('trailing comma');
        }

        return $peek !== null ? $this->peekError('trailing characters') : $this->peekError('EOF while parsing an object');
    }

    private function enterNested(): void
    {
        $this->remainingDepth--;
        if ($this->remainingDepth === 0) {
            throw $this->peekError('recursion limit exceeded');
        }
    }

    /**
     * `visitor.visit_seq` / `visit_map` inside `check_recursion!`, then
     * `end_seq` / `end_map`, which always runs: the visitor error wins.
     */
    private function nested(string $open, \Closure $visit): mixed
    {
        $this->enterNested();
        $this->eat();
        $error = null;
        $value = null;
        try {
            $value = $visit();
        } catch (JsonError $caught) {
            $error = $caught;
        }
        $this->remainingDepth++;
        $end = $open === '[' ? $this->endSeq() : $this->endMap();
        if ($error !== null) {
            throw $error;
        }
        if ($end !== null) {
            throw $end;
        }

        return $value;
    }

    private function hasNextElement(bool &$first): bool
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing a list');
        }
        if ($peek === ']') {
            return false;
        }
        if ($first) {
            $first = false;
            return true;
        }
        if ($peek === ',') {
            $this->eat();
            $peek = $this->parseWhitespace();
            if ($peek === ']') {
                throw $this->peekError('trailing comma');
            }
            if ($peek === null) {
                throw $this->peekError('EOF while parsing a value');
            }

            return true;
        }
        throw $this->peekError('expected `,` or `]`');
    }

    private function hasNextKey(bool &$first): bool
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing an object');
        }
        if ($peek === '}') {
            return false;
        }
        if ($first) {
            $first = false;
            if ($peek === '"') {
                return true;
            }
            throw $this->peekError('key must be a string');
        }
        if ($peek === ',') {
            $this->eat();
            $peek = $this->parseWhitespace();
            if ($peek === '"') {
                return true;
            }
            if ($peek === '}') {
                throw $this->peekError('trailing comma');
            }
            if ($peek === null) {
                throw $this->peekError('EOF while parsing a value');
            }
            throw $this->peekError('key must be a string');
        }
        throw $this->peekError('expected `,` or `}`');
    }

    /** A map key (`MapKey`): the opening quote is next. */
    private function mapKey(): string
    {
        $this->eat();

        return $this->parseStr();
    }

    /** `peek_invalid_type`. */
    private function peekInvalidType(string $expected): JsonError
    {
        $peek = $this->peekOrNull();
        try {
            $unexpected = match (true) {
                $peek === 'n' => (function (): string {
                    $this->eat();
                    $this->parseIdent('ull');
                    return 'null';
                })(),
                $peek === 't' => (function (): string {
                    $this->eat();
                    $this->parseIdent('rue');
                    return 'boolean `true`';
                })(),
                $peek === 'f' => (function (): string {
                    $this->eat();
                    $this->parseIdent('alse');
                    return 'boolean `false`';
                })(),
                $peek === '-' => (function (): string {
                    $this->eat();
                    return Type::unexpected($this->parseAnyNumber(false));
                })(),
                $peek >= '0' && $peek <= '9' => Type::unexpected($this->parseAnyNumber(true)),
                $peek === '"' => (function (): string {
                    $this->eat();
                    return Type::unexpected($this->parseStr());
                })(),
                $peek === '[' => 'sequence',
                $peek === '{' => 'map',
                default => null,
            };
        } catch (JsonError $error) {
            return $error;
        }
        if ($unexpected === null) {
            return $this->peekError('expected value');
        }

        return $this->fix(new JsonError('invalid type: ' . $unexpected . ', expected ' . $expected));
    }

    // ---- typed decoding -------------------------------------------------------

    public function deserialize(array $type): mixed
    {
        return match ($type[0]) {
            'unsigned' => $this->deserializeUnsigned($type[1]),
            'bool' => $this->deserializeBool(),
            'string' => $this->deserializeString($type[1]),
            'option' => $this->deserializeOption($type[1]),
            'vec' => $this->deserializeSeq($type),
            'map' => $this->deserializeMap($type),
            'struct' => $this->deserializeStruct($type),
            'enum' => $this->deserializeEnum($type),
            'value' => $this->deserializeAny(false),
            'untagged' => $this->deserializeUntagged($type),
            'then' => $this->deserializeThen($type),
        };
    }

    private function deserializeUnsigned(int $bits): int
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing a value');
        }
        try {
            if ($peek === '-') {
                $this->eat();
                $number = $this->parseInteger(false);
            } elseif ($peek >= '0' && $peek <= '9') {
                $number = $this->parseInteger(true);
            } else {
                throw $this->peekInvalidType('u' . $bits);
            }

            return ValueDeserializer::unsigned($number, $bits);
        } catch (JsonError $error) {
            throw $this->fix($error);
        }
    }

    private function deserializeBool(): bool
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing a value');
        }
        if ($peek === 't') {
            $this->eat();
            $this->parseIdent('rue');
            return true;
        }
        if ($peek === 'f') {
            $this->eat();
            $this->parseIdent('alse');
            return false;
        }
        throw $this->fix($this->peekInvalidType('a boolean'));
    }

    private function deserializeString(string $expected): string
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing a value');
        }
        if ($peek === '"') {
            $this->eat();
            return $this->parseStr();
        }
        throw $this->fix($this->peekInvalidType($expected));
    }

    private function deserializeOption(array $inner): mixed
    {
        if ($this->parseWhitespace() === 'n') {
            $this->eat();
            $this->parseIdent('ull');
            return null;
        }

        return $this->deserialize($inner);
    }

    private function deserializeSeq(array $type): array
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing a value');
        }
        if ($peek !== '[') {
            throw $this->fix($this->peekInvalidType('a sequence'));
        }
        try {
            return $this->nested('[', function () use ($type): array {
                $values = [];
                $first = true;
                while ($this->hasNextElement($first)) {
                    $values[] = $this->deserialize($type[1]);
                }

                return $values;
            });
        } catch (JsonError $error) {
            throw $this->fix($error);
        }
    }

    /** @return list<array{0: string, 1: mixed}> */
    private function deserializeMap(array $type): array
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing a value');
        }
        if ($peek !== '{') {
            throw $this->fix($this->peekInvalidType('a map'));
        }
        try {
            return $this->nested('{', function () use ($type): array {
                $pairs = [];
                $first = true;
                while ($this->hasNextKey($first)) {
                    $key = $this->mapKey();
                    $this->parseObjectColon();
                    $pairs[] = [$key, $this->deserialize($type[1])];
                }

                return JsonObject::sorted($pairs)->pairs;
            });
        } catch (JsonError $error) {
            throw $this->fix($error);
        }
    }

    private function deserializeStruct(array $type): array
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing a value');
        }
        try {
            if ($peek === '[') {
                return $this->nested('[', function () use ($type): array {
                    $values = [];
                    $first = true;
                    $index = 0;
                    $count = count($type[2]);
                    foreach ($type[2] as $field) {
                        if ($this->hasNextElement($first)) {
                            $values[$field[1]] = $this->deserialize($field[2]);
                        } elseif ($field[3] !== Type::REQUIRED) {
                            $values[$field[1]] = Type::missing($field);
                        } else {
                            throw new JsonError('invalid length ' . $index . ', expected struct ' . $type[1]
                                . ' with ' . $count . ($count === 1 ? ' element' : ' elements'));
                        }
                        $index++;
                    }

                    return $values;
                });
            }
            if ($peek === '{') {
                return $this->nested('{', fn (): array => $this->visitStructMap($type));
            }
            throw $this->peekInvalidType('struct ' . $type[1]);
        } catch (JsonError $error) {
            throw $this->fix($error);
        }
    }

    private function visitStructMap(array $type): array
    {
        $fields = [];
        foreach ($type[2] as $field) {
            $fields[$field[0]] = $field;
        }
        $values = [];
        $first = true;
        while ($this->hasNextKey($first)) {
            $key = $this->mapKey();
            $field = $fields[$key] ?? null;
            if ($field === null) {
                if ($type[3]) {
                    throw Type::unknownField($key, $type[2]);
                }
                $this->parseObjectColon();
                $this->ignoreValue();
                continue;
            }
            if (array_key_exists($field[1], $values)) {
                throw new JsonError('duplicate field `' . $key . '`');
            }
            $this->parseObjectColon();
            $values[$field[1]] = $this->deserialize($field[2]);
        }
        $result = [];
        foreach ($type[2] as $field) {
            $result[$field[1]] = array_key_exists($field[1], $values) ? $values[$field[1]] : Type::missing($field);
        }

        return $result;
    }

    private function deserializeEnum(array $type): mixed
    {
        $peek = $this->parseWhitespace();
        if ($peek === '"') {
            $this->eat();
            try {
                $name = $this->parseStr();
                if (!array_key_exists($name, $type[2])) {
                    throw Type::unknownVariant($name, $type[2]);
                }
            } catch (JsonError $error) {
                throw $this->fix($error);
            }

            return $type[2][$name];
        }
        if ($peek === '{') {
            $this->enterNested();
            $this->eat();
            $peek = $this->parseWhitespace();
            if ($peek !== '"') {
                throw match ($peek) {
                    '}' => $this->peekError('expected value'),
                    null => $this->peekError('EOF while parsing an object'),
                    default => $this->peekError('key must be a string'),
                };
            }
            try {
                $name = $this->mapKey();
                if (!array_key_exists($name, $type[2])) {
                    throw Type::unknownVariant($name, $type[2]);
                }
            } catch (JsonError $error) {
                throw $this->fix($error);
            }
            $this->parseObjectColon();
            // unit_variant(): `()` from the value.
            $peek = $this->parseWhitespace();
            if ($peek === null) {
                throw $this->peekError('EOF while parsing a value');
            }
            if ($peek === 'n') {
                $this->eat();
                $this->parseIdent('ull');
            } else {
                throw $this->fix($this->peekInvalidType('unit'));
            }
            $this->remainingDepth++;
            $peek = $this->parseWhitespace();
            if ($peek === '}') {
                $this->eat();
                return $type[2][$name];
            }
            throw $peek !== null ? $this->error('expected value') : $this->error('EOF while parsing an object');
        }
        throw $peek !== null ? $this->peekError('expected value') : $this->peekError('EOF while parsing a value');
    }

    private function deserializeThen(array $type): mixed
    {
        return ($type[2])($this->deserialize($type[1]));
    }

    private function deserializeUntagged(array $type): mixed
    {
        $content = $this->deserializeAny(true);
        foreach ($type[2] as $index => $variant) {
            try {
                $value = ValueDeserializer::deserialize($variant, $content);
            } catch (JsonError) {
                continue;
            }

            return ($type[3])($index, $value);
        }
        throw new JsonError('data did not match any variant of untagged enum ' . $type[1]);
    }

    /**
     * `deserialize_any` into a JSON value: objects as serde_json maps, or in
     * `$content` mode (serde's buffered `Content`) in document order.
     */
    public function deserializeAny(bool $content): mixed
    {
        $peek = $this->parseWhitespace();
        if ($peek === null) {
            throw $this->peekError('EOF while parsing a value');
        }
        try {
            switch (true) {
                case $peek === 'n':
                    $this->eat();
                    $this->parseIdent('ull');
                    return null;
                case $peek === 't':
                    $this->eat();
                    $this->parseIdent('rue');
                    return true;
                case $peek === 'f':
                    $this->eat();
                    $this->parseIdent('alse');
                    return false;
                case $peek === '-':
                    $this->eat();
                    return $this->parseAnyNumber(false);
                case $peek >= '0' && $peek <= '9':
                    return $this->parseAnyNumber(true);
                case $peek === '"':
                    $this->eat();
                    return $this->parseStr();
                case $peek === '[':
                    return $this->nested('[', function () use ($content): array {
                        $values = [];
                        $first = true;
                        while ($this->hasNextElement($first)) {
                            $values[] = $this->deserializeAny($content);
                        }

                        return $values;
                    });
                case $peek === '{':
                    return $this->nested('{', function () use ($content): JsonObject {
                        $pairs = [];
                        $first = true;
                        while ($this->hasNextKey($first)) {
                            $key = $this->mapKey();
                            $this->parseObjectColon();
                            $pairs[] = [$key, $this->deserializeAny($content)];
                        }

                        return $content ? new JsonObject($pairs) : JsonObject::sorted($pairs);
                    });
                default:
                    throw $this->peekError('expected value');
            }
        } catch (JsonError $error) {
            throw $this->fix($error);
        }
    }

    /** `ignore_value` (an unknown field of a struct that allows them). */
    private function ignoreValue(): void
    {
        $stack = [];
        $enclosing = null;
        while (true) {
            $peek = $this->parseWhitespace();
            if ($peek === null) {
                throw $this->peekError('EOF while parsing a value');
            }
            $frame = null;
            if ($peek === 'n') {
                $this->eat();
                $this->parseIdent('ull');
            } elseif ($peek === 't') {
                $this->eat();
                $this->parseIdent('rue');
            } elseif ($peek === 'f') {
                $this->eat();
                $this->parseIdent('alse');
            } elseif ($peek === '-') {
                $this->eat();
                $this->ignoreInteger();
            } elseif ($peek >= '0' && $peek <= '9') {
                $this->ignoreInteger();
            } elseif ($peek === '"') {
                $this->eat();
                $this->ignoreStr();
            } elseif ($peek === '[' || $peek === '{') {
                if ($enclosing !== null) {
                    $stack[] = $enclosing;
                    $enclosing = null;
                }
                $this->eat();
                $frame = $peek;
            } else {
                throw $this->peekError('expected value');
            }

            if ($frame !== null) {
                $acceptComma = false;
            } elseif ($enclosing !== null) {
                $acceptComma = true;
                $frame = $enclosing;
                $enclosing = null;
            } elseif ($stack !== []) {
                $acceptComma = true;
                $frame = array_pop($stack);
            } else {
                return;
            }

            while (true) {
                $peek = $this->parseWhitespace();
                if ($peek === ',' && $acceptComma) {
                    $this->eat();
                    break;
                }
                if (($peek === ']' && $frame === '[') || ($peek === '}' && $frame === '{')) {
                    $this->eat();
                    if ($stack === []) {
                        return;
                    }
                    $frame = array_pop($stack);
                    $acceptComma = true;
                    continue;
                }
                if ($peek !== null) {
                    if ($acceptComma) {
                        throw $this->peekError($frame === '[' ? 'expected `,` or `]`' : 'expected `,` or `}`');
                    }
                    break;
                }
                throw $this->peekError($frame === '[' ? 'EOF while parsing a list' : 'EOF while parsing an object');
            }

            if ($frame === '{') {
                $peek = $this->parseWhitespace();
                if ($peek === '"') {
                    $this->eat();
                } elseif ($peek !== null) {
                    throw $this->peekError('key must be a string');
                } else {
                    throw $this->peekError('EOF while parsing an object');
                }
                $this->ignoreStr();
                $peek = $this->parseWhitespace();
                if ($peek === ':') {
                    $this->eat();
                } elseif ($peek !== null) {
                    throw $this->peekError('expected `:`');
                } else {
                    throw $this->peekError('EOF while parsing an object');
                }
            }
            $enclosing = $frame;
        }
    }
}
