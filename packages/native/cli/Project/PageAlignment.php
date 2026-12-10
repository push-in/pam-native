<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;

/**
 * 16 KB page-size check of the native libraries of an APK, an App Bundle or a
 * single `.so` (https://developer.android.com/guide/practices/page-sizes).
 *
 * For every 64-bit library (arm64-v8a, x86_64; the page size of 32-bit ABIs
 * stays 4 KB, so they are reported but never fail):
 * - every PT_LOAD segment must be aligned to at least 16 KB;
 * - the GNU_RELRO segment must end on a 16 KB boundary or where its LOAD ends
 *   (the "Check the RELRO security flag" checklist). When it does neither but
 *   no writable data sits between its end and the next 16 KB boundary, the
 *   library still works on a 16 KB device: a warning. Writable data in that
 *   range is made read-only there (SIGSEGV on the first write): a failure;
 * - in an APK, a library stored uncompressed must start on a 16 KB boundary of
 *   the zip (`zipalign -P 16`). App Bundles are aligned when Play builds the
 *   APKs, so only their ELF segments are checked.
 *
 * Only headers are read: a stored library's program headers come straight
 * from the archive, a compressed one is inflated up to them. Archives may come
 * from anywhere (`android:page-size`): entry names are printed with control
 * characters escaped, and inflating stops after the program headers.
 */
final class PageAlignment
{
    public const int PAGE = 0x4000;
    public const string OK = 'ok';
    public const string WARN = 'warn';
    public const string FAIL = 'fail';

    private const int PT_LOAD = 1;
    private const int PT_GNU_RELRO = 0x6474E552;
    private const int PF_W = 2;
    private const array ABIS_32 = ['armeabi-v7a', 'x86'];
    private const int MAX_HEADERS = 1 << 20;
    /**
     * Compressed bytes per inflate call. Deflate expands at most about 1032:1,
     * so one call yields a few MB at most, even for a crafted entry.
     */
    private const int INFLATE_CHUNK = 4096;

    /**
     * The program headers of an ELF image (enough bytes to reach them).
     *
     * @return array{is64: bool, segments: list<array{type: int, flags: int, vaddr: int, memsz: int, align: int}>}|null null when the bytes are not an ELF file
     */
    public static function segments(string $elf): ?array
    {
        if (strlen($elf) < 52 || !str_starts_with($elf, "\x7fELF")) {
            return null;
        }
        $class = ord($elf[4]);
        $little = ord($elf[5]) === 1;
        if (($class !== 1 && $class !== 2) || (!$little && ord($elf[5]) !== 2)) {
            return null;
        }
        $is64 = $class === 2;
        if ($is64 && strlen($elf) < 64) {
            return null;
        }
        $phoff = $is64 ? self::u64($elf, 0x20, $little) : self::u32($elf, 0x1C, $little);
        $phentsize = self::u16($elf, $is64 ? 0x36 : 0x2A, $little);
        $phnum = self::u16($elf, $is64 ? 0x38 : 0x2C, $little);
        if ($phentsize < ($is64 ? 56 : 32) || $phoff + $phnum * $phentsize > strlen($elf)) {
            return null;
        }
        $segments = [];
        for ($index = 0; $index < $phnum; $index++) {
            $offset = $phoff + $index * $phentsize;
            $segments[] = $is64
                ? [
                    'type' => self::u32($elf, $offset, $little),
                    'flags' => self::u32($elf, $offset + 4, $little),
                    'vaddr' => self::u64($elf, $offset + 16, $little),
                    'memsz' => self::u64($elf, $offset + 40, $little),
                    'align' => self::u64($elf, $offset + 48, $little),
                ]
                : [
                    'type' => self::u32($elf, $offset, $little),
                    'flags' => self::u32($elf, $offset + 24, $little),
                    'vaddr' => self::u32($elf, $offset + 8, $little),
                    'memsz' => self::u32($elf, $offset + 20, $little),
                    'align' => self::u32($elf, $offset + 28, $little),
                ];
        }

        return ['is64' => $is64, 'segments' => $segments];
    }

    /**
     * The verdict of one ELF image.
     *
     * @return array{status: string, is64: bool, note: string}|null null when the bytes are not an ELF file
     */
    public static function analyse(string $elf): ?array
    {
        $parsed = self::segments($elf);
        if ($parsed === null) {
            return null;
        }
        foreach ($parsed['segments'] as $segment) {
            if ($segment['type'] !== self::PT_LOAD && $segment['type'] !== self::PT_GNU_RELRO) {
                continue;
            }
            // No library maps at or above 2^63, where a u64 reads as a
            // negative int; this also keeps every sum below an int.
            if ($segment['vaddr'] < 0 || $segment['memsz'] < 0 || $segment['align'] < 0
                || $segment['vaddr'] > PHP_INT_MAX - self::PAGE - $segment['memsz']
            ) {
                return ['status' => self::FAIL, 'is64' => $parsed['is64'], 'note' => sprintf(
                    'malformed program headers: a %s segment reaches 2^63',
                    $segment['type'] === self::PT_LOAD ? 'LOAD' : 'GNU_RELRO',
                )];
            }
        }
        $loads = array_values(array_filter($parsed['segments'], static fn (array $segment): bool => $segment['type'] === self::PT_LOAD));
        if ($loads === []) {
            return ['status' => self::FAIL, 'is64' => $parsed['is64'], 'note' => 'no PT_LOAD segment'];
        }
        $alignments = array_values(array_unique(array_map(static fn (array $segment): int => $segment['align'], $loads)));
        sort($alignments);
        $alignment = 'LOAD alignment ' . implode(', ', array_map(self::size(...), $alignments));
        if ($alignments[0] < self::PAGE) {
            return ['status' => self::FAIL, 'is64' => $parsed['is64'], 'note' => $alignment . ' (below 16 KB)'];
        }
        $status = self::OK;
        $note = 'no GNU_RELRO';
        foreach ($parsed['segments'] as $relro) {
            if ($relro['type'] !== self::PT_GNU_RELRO) {
                continue;
            }
            $end = $relro['vaddr'] + $relro['memsz'];
            if ($end % self::PAGE === 0) {
                $note = sprintf('RELRO ends on a 16 KB boundary (0x%x)', $end);
                continue;
            }
            $container = null;
            foreach ($loads as $load) {
                if ($load['vaddr'] <= $relro['vaddr'] && $relro['vaddr'] < $load['vaddr'] + $load['memsz']) {
                    $container = $load;
                    break;
                }
            }
            if ($container !== null && $container['vaddr'] + $container['memsz'] === $end) {
                $note = sprintf('RELRO fills its LOAD (ends at 0x%x)', $end);
                continue;
            }
            $guardEnd = intdiv($end + self::PAGE - 1, self::PAGE) * self::PAGE;
            foreach ($loads as $load) {
                if (($load['flags'] & self::PF_W) !== 0 && $load['vaddr'] < $guardEnd && $load['vaddr'] + $load['memsz'] > $end) {
                    return ['status' => self::FAIL, 'is64' => $parsed['is64'], 'note' => sprintf(
                        'RELRO ends at 0x%x: writable data at 0x%x-0x%x becomes read-only up to 0x%x on a 16 KB device',
                        $end,
                        max($load['vaddr'], $end),
                        min($load['vaddr'] + $load['memsz'], $guardEnd),
                        $guardEnd,
                    )];
                }
            }
            $status = self::WARN;
            $note = sprintf('RELRO ends at 0x%x, neither on a 16 KB boundary nor at the end of its LOAD; no writable data before 0x%x', $end, $guardEnd);
        }

        return ['status' => $status, 'is64' => $parsed['is64'], 'note' => $alignment . '; ' . $note];
    }

    /**
     * Every native library of an APK, an App Bundle or a single `.so`.
     *
     * @return list<array{library: string, abi: string|null, status: string, note: string}> status is `ok`, `warn` or `fail` for 64-bit libraries; 32-bit ones are always `ok` with the 64-bit verdict in their note
     */
    public static function inspect(string $path): array
    {
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            throw new Failure('cannot read ' . Fs::display($path) . ': ' . (is_file($path) ? Fs::lastError($path) : 'no such file'));
        }
        try {
            if (self::readAt($file, 0, 4) === "\x7fELF") {
                $headers = self::readAt($file, 0, self::headersEnd(self::readAt($file, 0, 64)));

                return [self::report(self::printable((string) Fs::fileName($path)), null, $headers, null)];
            }
            $entries = self::entries($file, $path);
            // An App Bundle keeps each module's libraries under <module>/lib/<abi>/.
            $bundle = isset($entries['BundleConfig.pb']);
            $pattern = $bundle ? '#^[^/]+/lib/([^/]+)/[^/]+\.so$#D' : '#^lib/([^/]+)/[^/]+\.so$#D';
            $reports = [];
            foreach ($entries as $name => $entry) {
                // A numeric entry name ("0") comes back as an int key.
                $name = (string) $name;
                if (preg_match($pattern, $name, $match) !== 1) {
                    continue;
                }
                $library = self::printable($name);
                [$headers, $dataOffset] = self::headers($file, $path, $library, $entry);
                $zipNote = null;
                if (!$bundle && $entry['method'] === 0 && $dataOffset % self::PAGE !== 0) {
                    $zipNote = sprintf('stored uncompressed at zip offset 0x%x, not on a 16 KB boundary (zipalign -P 16)', $dataOffset);
                }
                $reports[] = self::report($library, $match[1], $headers, $zipNote);
            }
        } finally {
            fclose($file);
        }
        usort($reports, static fn (array $left, array $right): int => strcmp($left['library'], $right['library']));

        return $reports;
    }

    /**
     * Prints a line per failing or warning library (every library when
     * verbose) and a summary; returns the 64-bit failures, empty when the
     * archive is 16 KB compatible.
     *
     * @return list<string>
     */
    public static function check(string $path, bool $verbose = false): array
    {
        $reports = self::inspect($path);
        $failures = [];
        $warnings = 0;
        foreach ($reports as $report) {
            if ($verbose || $report['status'] !== self::OK) {
                echo '16 KB page size: ' . $report['library'] . ' ' . $report['status'] . ' (' . $report['note'] . ")\n";
            }
            if ($report['status'] === self::FAIL) {
                $failures[] = $report['library'] . ': ' . $report['note'];
            } elseif ($report['status'] === self::WARN) {
                $warnings++;
            }
        }
        echo '16 KB page size: ' . Fs::display($path) . ': ' . count($reports) . ' native ' . (count($reports) === 1 ? 'library' : 'libraries')
            . ', ' . count($failures) . ' failing, ' . $warnings . " with a RELRO warning\n";

        return $failures;
    }

    /**
     * The message of a release that ships libraries a 16 KB device cannot load.
     *
     * @param list<string> $failures
     */
    public static function failureMessage(string $path, array $failures): string
    {
        return Fs::display($path) . ' has ' . count($failures) . ' native ' . (count($failures) === 1 ? 'library' : 'libraries')
            . ' that 16 KB page-size devices cannot load, and Google Play rejects app updates without 16 KB support: '
            . implode('; ', $failures)
            . '. Rebuild them with NDK r28 or later, or link with -Wl,-z,max-page-size=16384 -Wl,-z,common-page-size=16384'
            . ' (https://developer.android.com/guide/practices/page-sizes).';
    }

    /**
     * @return array{library: string, abi: string|null, status: string, note: string}
     */
    private static function report(string $library, ?string $abi, string $headers, ?string $zipNote): array
    {
        $verdict = self::analyse($headers);
        if ($verdict === null) {
            return ['library' => $library, 'abi' => $abi, 'status' => self::FAIL, 'note' => 'not an ELF shared library'];
        }
        $status = $zipNote === null ? $verdict['status'] : self::FAIL;
        $note = $zipNote === null ? $verdict['note'] : $verdict['note'] . '; ' . $zipNote;
        $is64 = $abi !== null && in_array($abi, self::ABIS_32, true) ? false : $verdict['is64'];
        if (!$is64) {
            return ['library' => $library, 'abi' => $abi, 'status' => self::OK, 'note' => '32-bit ABI, 4 KB pages; as 64-bit: ' . $status . ', ' . $note];
        }

        return ['library' => $library, 'abi' => $abi, 'status' => $status, 'note' => $note];
    }

    /**
     * The central directory: name => method, sizes and local header offset.
     *
     * @param resource $archive
     * @return array<string, array{method: int, compressed: int, size: int, local: int}>
     */
    private static function entries($archive, string $path): array
    {
        $stat = fstat($archive);
        $size = $stat === false ? 0 : $stat['size'];
        $tailLength = min($size, 22 + 0xFFFF);
        $tail = self::readAt($archive, $size - $tailLength, $tailLength);
        $eocd = strrpos($tail, "PK\x05\x06");
        if ($eocd === false || $eocd + 22 > strlen($tail)) {
            throw new Failure(Fs::display($path) . ' is not a zip archive (APK or App Bundle)');
        }
        $count = self::u16($tail, $eocd + 10, true);
        $directorySize = self::u32($tail, $eocd + 12, true);
        $directoryOffset = self::u32($tail, $eocd + 16, true);
        if ($count === 0xFFFF || $directorySize === 0xFFFFFFFF || $directoryOffset === 0xFFFFFFFF) {
            $locator = $eocd - 20;
            if ($locator < 0 || substr($tail, $locator, 4) !== "PK\x06\x07") {
                throw new Failure(Fs::display($path) . ': zip64 end of central directory locator is missing');
            }
            $record = self::readAt($archive, self::u64($tail, $locator + 8, true), 56);
            if (!str_starts_with($record, "PK\x06\x06")) {
                throw new Failure(Fs::display($path) . ': zip64 end of central directory record is missing');
            }
            $count = self::u64($record, 32, true);
            $directorySize = self::u64($record, 40, true);
            $directoryOffset = self::u64($record, 48, true);
        }
        if ($directoryOffset + $directorySize > $size) {
            throw new Failure(Fs::display($path) . ': the zip central directory lies outside the file');
        }
        $directory = self::readAt($archive, $directoryOffset, $directorySize);
        $entries = [];
        $offset = 0;
        for ($index = 0; $index < $count; $index++) {
            if (substr($directory, $offset, 4) !== "PK\x01\x02" || $offset + 46 > strlen($directory)) {
                throw new Failure(Fs::display($path) . ': corrupt zip central directory');
            }
            $nameLength = self::u16($directory, $offset + 28, true);
            $extraLength = self::u16($directory, $offset + 30, true);
            $commentLength = self::u16($directory, $offset + 32, true);
            $entry = [
                'method' => self::u16($directory, $offset + 10, true),
                'compressed' => self::u32($directory, $offset + 20, true),
                'size' => self::u32($directory, $offset + 24, true),
                'local' => self::u32($directory, $offset + 42, true),
            ];
            $name = substr($directory, $offset + 46, $nameLength);
            $extra = substr($directory, $offset + 46 + $nameLength, $extraLength);
            for ($at = 0; $at + 4 <= strlen($extra);) {
                $id = self::u16($extra, $at, true);
                $length = self::u16($extra, $at + 2, true);
                if ($id === 0x0001) {
                    $field = $at + 4;
                    foreach (['size', 'compressed', 'local'] as $key) {
                        if ($entry[$key] === 0xFFFFFFFF && $field + 8 <= $at + 4 + $length) {
                            $entry[$key] = self::u64($extra, $field, true);
                            $field += 8;
                        }
                    }
                }
                $at += 4 + $length;
            }
            $entries[$name] = $entry;
            $offset += 46 + $nameLength + $extraLength + $commentLength;
        }

        return $entries;
    }

    /**
     * The bytes from the start of an entry up to its program headers, and the
     * offset of its data in the archive.
     *
     * @param resource $archive
     * @param string $name the entry's printable name, for messages
     * @param array{method: int, compressed: int, size: int, local: int} $entry
     * @return array{0: string, 1: int}
     */
    private static function headers($archive, string $path, string $name, array $entry): array
    {
        $local = self::readAt($archive, $entry['local'], 30);
        if (!str_starts_with($local, "PK\x03\x04")) {
            throw new Failure(Fs::display($path) . ': corrupt zip entry ' . $name);
        }
        $dataOffset = $entry['local'] + 30 + self::u16($local, 26, true) + self::u16($local, 28, true);
        if ($entry['method'] === 0) {
            $head = self::readAt($archive, $dataOffset, min($entry['size'], 64));
            $needed = self::headersEnd($head);

            return [self::readAt($archive, $dataOffset, min($entry['size'], max($needed, 64))), $dataOffset];
        }
        if ($entry['method'] !== 8) {
            throw new Failure(Fs::display($path) . ': ' . $name . ' uses zip compression method ' . $entry['method']);
        }
        if (!function_exists('inflate_init')) {
            throw new Failure('checking the compressed library ' . $name . ' needs the PHP zlib extension');
        }
        $inflater = inflate_init(ZLIB_ENCODING_RAW);
        if ($inflater === false) {
            throw new Failure('cannot start zlib to read ' . $name);
        }
        $output = '';
        $read = 0;
        $needed = 64;
        while (strlen($output) < $needed && $read < $entry['compressed']) {
            $chunk = self::readAt($archive, $dataOffset + $read, min(self::INFLATE_CHUNK, $entry['compressed'] - $read));
            if ($chunk === '') {
                throw new Failure(Fs::display($path) . ': ' . $name . ' is truncated (the zip directory promises '
                    . $entry['compressed'] . ' compressed bytes, the archive ends after ' . $read . ')');
            }
            $read += strlen($chunk);
            $inflated = @inflate_add($inflater, $chunk, $read >= $entry['compressed'] ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
            if ($inflated === false) {
                throw new Failure(Fs::display($path) . ': cannot inflate ' . $name);
            }
            $output .= $inflated;
            if (strlen($output) >= 64) {
                $needed = self::headersEnd($output);
            }
        }

        return [$output, $dataOffset];
    }

    /** How many bytes of an ELF image hold its header and program headers. */
    private static function headersEnd(string $head): int
    {
        if (strlen($head) < 64 || !str_starts_with($head, "\x7fELF")) {
            return 64;
        }
        $is64 = ord($head[4]) === 2;
        $little = ord($head[5]) === 1;
        $phoff = $is64 ? self::u64($head, 0x20, $little) : self::u32($head, 0x1C, $little);
        $end = $phoff + self::u16($head, $is64 ? 0x36 : 0x2A, $little) * self::u16($head, $is64 ? 0x38 : 0x2C, $little);

        return max(64, min($end, self::MAX_HEADERS));
    }

    /** @param resource $archive */
    private static function readAt($archive, int $offset, int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        if (fseek($archive, $offset) !== 0) {
            return '';
        }
        $bytes = '';
        while (strlen($bytes) < $length) {
            $chunk = fread($archive, max(1, $length - strlen($bytes)));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /**
     * A name from an archive as printed: invalid UTF-8 becomes U+FFFD, and C0,
     * DEL and C1 control characters are escaped (`\u{1b}`), so an entry name
     * cannot move the cursor or rewrite the lines printed before it.
     */
    private static function printable(string $name): string
    {
        return (string) preg_replace_callback(
            '/[\x{0}-\x{1f}\x{7f}-\x{9f}]/u',
            // U+0000-U+009F is one byte, or 0xC2 and the code point's byte.
            static fn (array $match): string => sprintf('\\u{%x}', ord($match[0][strlen($match[0]) - 1])),
            Rust::lossy($name),
        );
    }

    private static function size(int $bytes): string
    {
        return $bytes % 1024 === 0 && $bytes >= 1024 ? ($bytes / 1024) . ' KB' : (string) $bytes;
    }

    private static function u16(string $bytes, int $offset, bool $little): int
    {
        if ($offset < 0 || $offset + 2 > strlen($bytes)) {
            return 0;
        }
        $value = unpack($little ? 'v' : 'n', $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }

    private static function u32(string $bytes, int $offset, bool $little): int
    {
        if ($offset < 0 || $offset + 4 > strlen($bytes)) {
            return 0;
        }
        $value = unpack($little ? 'V' : 'N', $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }

    private static function u64(string $bytes, int $offset, bool $little): int
    {
        if ($offset < 0 || $offset + 8 > strlen($bytes)) {
            return 0;
        }
        $value = unpack($little ? 'P' : 'J', $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }
}
