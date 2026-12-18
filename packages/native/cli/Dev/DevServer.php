<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Dev;

use Pam\Native\Cli\Support\Fs;

/**
 * The development sync server of `pam dev` and `pam ios:dev`
 * (`dev_sync.rs`), on one thread: a `stream_select` loop serves devices and
 * runs the file watcher tick every 100 ms. Protocol (HTTP/1.1 over loopback,
 * `Connection: close`):
 *
 * - `GET /status?version=<v>&wait=1` long-polls up to 20 s for a version
 *   other than `<v>`; the body is the current version. With `&delta=1` and a
 *   retained `<v>`, a new version answers in one round trip:
 *   `PNS1 <new> <delta length>\n`, the delta and a `PNO1` object stream.
 * - `GET /manifest?version=<v>[&base=<b>]`: `PNM1\n` and one
 *   `<sha256> <size> <path>\n` line per file, or a `PNMD1 <b>\n` delta.
 * - `POST /objects` with newline-separated digests streams `PNO1` and, per
 *   digest, `<32-byte digest><u64 LE size><bytes>`.
 * - `POST /reloaded?version=<v>&outcome=<1|2>&ms=<n>&bytes=<n>&files=<n>`
 *   reports the device result for the terminal log.
 *
 * Every request must come from the session's debug app ({@see DevToken}):
 * a `Host` other than a loopback name is refused with 421, any `Origin`
 * or `Sec-Fetch-*` header (a browser) with 403, and a missing, wrong or
 * replayed `X-Pam-Dev-Auth`, or one signed for another method or target,
 * with 401. Answers to signed requests carry
 * `X-Pam-Dev-Proof`, which the app checks before using them.
 */
final class DevServer
{
    public const string OBJECTS_MAGIC = 'PNO1';
    public const string SYNC_MAGIC = 'PNS1 ';
    public const int MAX_REQUEST_HEAD_BYTES = 16 * 1024;
    public const int MAX_REQUEST_BODY_BYTES = 1024 * 1024;
    private const int MAX_REQUESTED_OBJECTS = 10_000;
    private const int MAX_CONNECTIONS = 16;
    private const float LONG_POLL = 20.0;
    private const float READ_TIMEOUT = 5.0;
    private const int RETAINED_VERSIONS = 8;
    private const float TICK = 0.1;

    /** @var list<Manifest> front is the current manifest; older ones serve deltas */
    private array $manifests;
    /** @var array<string, array> raw digest => entry */
    private array $objects = [];
    /** @var array<string, float> version => when its change was detected */
    private array $publishedAt = [];
    private float $lastRequest;
    /** @var array<int, array{stream: resource, buffer: string, deadline: float}> */
    private array $reading = [];
    /** @var array<int, array{stream: resource, request: array, until: float}> */
    private array $parked = [];

    /** @param resource $listener */
    public function __construct(private $listener, Manifest $initial, private readonly string $label, private readonly DevToken $token)
    {
        $this->manifests = [$initial];
        $this->rebuildObjects();
        $this->lastRequest = microtime(true);
        stream_set_blocking($this->listener, false);
    }

    /**
     * Publishes `$next`; parked long polls are answered after the current
     * tick. Returns the changes against the current manifest, or null when
     * nothing changed.
     */
    public function publish(Manifest $next, float $detectedAt): ?array
    {
        $current = $this->manifests[0];
        if ($current->version === $next->version) {
            return null;
        }
        $changes = $next->changesFrom($current);
        // Restoring a file republishes an older version: keep one copy.
        $this->manifests = array_values(array_filter($this->manifests, static fn (Manifest $manifest): bool => $manifest->version !== $next->version));
        $this->publishedAt[$next->version] = $detectedAt;
        array_unshift($this->manifests, $next);
        while (count($this->manifests) > self::RETAINED_VERSIONS) {
            $dropped = array_pop($this->manifests);
            unset($this->publishedAt[$dropped->version]);
        }
        $this->rebuildObjects();

        return $changes;
    }

    /** Seconds since a device last talked to this server. */
    public function idleFor(): float
    {
        return microtime(true) - $this->lastRequest;
    }

    /**
     * Serves until `$tick` (called every 100 ms with this server) throws.
     */
    public function run(\Closure $tick): never
    {
        $nextTick = microtime(true) + self::TICK;
        while (true) {
            $now = microtime(true);
            if ($now >= $nextTick) {
                $tick($this);
                $this->answerParked();
                $nextTick = microtime(true) + self::TICK;
                continue;
            }
            $this->expire($now);
            $wake = $nextTick;
            foreach ($this->reading as $connection) {
                $wake = min($wake, $connection['deadline']);
            }
            foreach ($this->parked as $connection) {
                $wake = min($wake, $connection['until']);
            }
            $read = [$this->listener];
            foreach ($this->reading as $connection) {
                $read[] = $connection['stream'];
            }
            $write = null;
            $except = null;
            $wait = max(0.0, $wake - microtime(true));
            $ready = @stream_select($read, $write, $except, (int) $wait, (int) (($wait - floor($wait)) * 1_000_000));
            if ($ready === false || $ready === 0) {
                continue;
            }
            foreach ($read as $stream) {
                if ($stream === $this->listener) {
                    $this->accept();
                } else {
                    $this->receive((int) $stream);
                }
            }
        }
    }

    private function rebuildObjects(): void
    {
        $this->objects = [];
        foreach (array_reverse($this->manifests) as $manifest) {
            foreach ($manifest->entries as $entry) {
                $this->objects[$entry['sha256']] = $entry;
            }
        }
    }

    private function manifest(string $version): ?Manifest
    {
        foreach ($this->manifests as $manifest) {
            if ($manifest->version === $version) {
                return $manifest;
            }
        }

        return null;
    }

    private function accept(): void
    {
        $stream = @stream_socket_accept($this->listener, 0);
        if ($stream === false) {
            return;
        }
        if (count($this->reading) + count($this->parked) >= self::MAX_CONNECTIONS) {
            fclose($stream);
            return;
        }
        stream_set_blocking($stream, false);
        $this->reading[(int) $stream] = ['stream' => $stream, 'buffer' => '', 'deadline' => microtime(true) + self::READ_TIMEOUT];
    }

    private function receive(int $id): void
    {
        $connection = &$this->reading[$id];
        $chunk = fread($connection['stream'], 65536);
        $eof = ($chunk === false || $chunk === '') && feof($connection['stream']);
        if (is_string($chunk) && $chunk !== '') {
            $connection['buffer'] .= $chunk;
            $connection['deadline'] = microtime(true) + self::READ_TIMEOUT;
        }
        $request = self::parseRequest($connection['buffer'], $eof);
        if ($request === null) {
            unset($connection);
            return;
        }
        $stream = $connection['stream'];
        unset($connection, $this->reading[$id]);
        stream_set_blocking($stream, true);
        if (is_string($request)) {
            self::empty($stream, '400 Bad Request');
            return;
        }
        $refusal = $this->refusal($request);
        if ($refusal !== null) {
            self::empty($stream, $refusal);
            return;
        }
        $this->lastRequest = microtime(true);
        $this->handle($stream, $request);
    }

    /**
     * Why `$request` is not served (a status line), or null; on success the
     * request gets the `proof` its answer carries.
     */
    private function refusal(array &$request): ?string
    {
        $hosts = $request['headers']['host'] ?? [];
        if (count($hosts) > 1 || count($request['headers'][DevToken::AUTH_HEADER] ?? []) > 1) {
            return '400 Bad Request';
        }
        if ($hosts !== [] && !self::loopbackHost($hosts[0])) {
            return '421 Misdirected Request';
        }
        if (self::fromBrowser($request['headers'])) {
            return '403 Forbidden';
        }
        $nonce = $this->token->accept($request['headers'][DevToken::AUTH_HEADER][0] ?? null, $request['method'], $request['target']);
        if ($nonce === null) {
            return '401 Unauthorized';
        }
        $request['proof'] = $this->token->proofFor($nonce);

        return null;
    }

    /**
     * Whether a browser sent the request: browsers add `Origin` to
     * cross-origin and non-GET requests and `Sec-Fetch-*` to every request;
     * the debug app sends neither.
     *
     * @param array<string, list<string>> $headers
     */
    public static function fromBrowser(array $headers): bool
    {
        foreach (array_keys($headers) as $name) {
            if ($name === 'origin' || str_starts_with($name, 'sec-fetch-')) {
                return true;
            }
        }

        return false;
    }

        /** `127.0.0.1`, `localhost` or `[::1]`, with any port (adb reverse maps another one). */
    public static function loopbackHost(string $host): bool
    {
        return preg_match('/^(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]{1,5})?$/i', self::trim($host)) === 1;
    }

    /** Read timeouts (400) and long polls that waited 20 s. */
    private function expire(float $now): void
    {
        foreach ($this->reading as $id => $connection) {
            if ($connection['deadline'] <= $now) {
                unset($this->reading[$id]);
                stream_set_blocking($connection['stream'], true);
                self::empty($connection['stream'], '400 Bad Request');
            }
        }
        $this->answerParked();
    }

    /** Long polls whose version changed or that waited 20 s. */
    private function answerParked(): void
    {
        $now = microtime(true);
        foreach ($this->parked as $id => $connection) {
            $known = (string) self::parameter($connection['request'], 'version');
            if ($this->manifests[0]->version !== $known || $connection['until'] <= $now) {
                unset($this->parked[$id]);
                $this->answerStatus($connection['stream'], $connection['request']);
            }
        }
    }

    /** @param resource $stream */
    private function handle($stream, array $request): void
    {
        $route = [$request['method'], $request['path']];
        match (true) {
            $route === ['GET', '/status'] => $this->status($stream, $request),
            $route === ['GET', '/manifest'] => $this->manifestResponse($stream, $request),
            $route === ['POST', '/objects'] => $this->objects($stream, $request),
            $route === ['POST', '/reloaded'] => $this->reloaded($stream, $request),
            in_array($request['path'], ['/status', '/manifest', '/objects', '/reloaded'], true) => self::empty($stream, '405 Method Not Allowed', $request['proof']),
            default => self::empty($stream, '404 Not Found', $request['proof']),
        };
    }

    /** @param resource $stream */
    private function status($stream, array $request): void
    {
        $known = (string) self::parameter($request, 'version');
        if (self::parameter($request, 'wait') === '1' && $this->manifests[0]->version === $known) {
            $this->parked[(int) $stream] = ['stream' => $stream, 'request' => $request, 'until' => microtime(true) + self::LONG_POLL];
            return;
        }
        $this->answerStatus($stream, $request);
    }

    /** @param resource $stream */
    private function answerStatus($stream, array $request): void
    {
        $known = (string) self::parameter($request, 'version');
        $current = $this->manifests[0];
        $base = self::parameter($request, 'delta') === '1' && $current->version !== $known ? $this->manifest($known) : null;
        if ($base === null) {
            self::respond($stream, 'text/plain', $current->version, $request['proof']);
            return;
        }
        // One round trip: version, delta and the edited files.
        $started = microtime(true);
        $delta = $current->deltaFrom($base);
        $added = $current->addedFrom($base);
        $header = self::SYNC_MAGIC . $current->version . ' ' . strlen($delta) . "\n";
        $length = strlen($header) + strlen($delta) + strlen(self::OBJECTS_MAGIC);
        foreach ($added as $entry) {
            $length += 40 + $entry['size'];
        }
        if (!self::send($stream, self::head($length, $request['proof']) . $header . $delta)) {
            fclose($stream);
            return;
        }
        $sent = self::writeObjects($stream, $added);
        fclose($stream);
        if ($sent !== null) {
            $this->logSent(count($added), $sent, $started);
        }
    }

    /** @param resource $stream */
    private function manifestResponse($stream, array $request): void
    {
        $version = self::parameter($request, 'version');
        if ($version === null) {
            self::empty($stream, '400 Bad Request', $request['proof']);
            return;
        }
        $manifest = $this->manifest($version);
        if ($manifest === null) {
            self::empty($stream, '409 Conflict', $request['proof']);
            return;
        }
        $baseVersion = self::parameter($request, 'base');
        $base = $baseVersion === null ? null : $this->manifest($baseVersion);
        self::respond($stream, 'text/plain', $base !== null && $base->version !== $manifest->version ? $manifest->deltaFrom($base) : $manifest->text, $request['proof']);
    }

    /** @param resource $stream */
    private function objects($stream, array $request): void
    {
        $started = microtime(true);
        if (preg_match('//u', $request['body']) !== 1) {
            self::empty($stream, '400 Bad Request', $request['proof']);
            return;
        }
        $digests = [];
        foreach (self::lines($request['body']) as $line) {
            if ($line === '') {
                continue;
            }
            $digest = self::parseDigest($line);
            if ($digest === null) {
                self::empty($stream, '400 Bad Request', $request['proof']);
                return;
            }
            $digests[] = $digest;
            if (count($digests) > self::MAX_REQUESTED_OBJECTS) {
                self::empty($stream, '400 Bad Request', $request['proof']);
                return;
            }
        }
        $sources = [];
        foreach ($digests as $digest) {
            if (!isset($this->objects[$digest])) {
                self::empty($stream, '409 Conflict', $request['proof']);
                return;
            }
            $sources[] = ['sha256' => $digest] + $this->objects[$digest];
        }
        $length = strlen(self::OBJECTS_MAGIC);
        foreach ($sources as $source) {
            $length += 40 + $source['size'];
        }
        if (!self::send($stream, self::head($length, $request['proof']))) {
            fclose($stream);
            return;
        }
        $sent = self::writeObjects($stream, $sources);
        fclose($stream);
        if ($sent !== null) {
            $this->logSent(count($sources), $sent, $started);
        }
    }

    /** @param resource $stream */
    private function reloaded($stream, array $request): void
    {
        $version = self::parameter($request, 'version');
        $outcome = self::number($request, 'outcome');
        $milliseconds = self::number($request, 'ms');
        if ($version === null || !in_array($outcome, ['1', '2'], true) || $milliseconds === null) {
            self::empty($stream, '400 Bad Request', $request['proof']);
            return;
        }
        // Once per published change; a later report (app restart) has no meaningful total.
        $since = null;
        if (isset($this->publishedAt[$version])) {
            $since = (int) floor((microtime(true) - $this->publishedAt[$version]) * 1000);
            unset($this->publishedAt[$version]);
        }
        $cut = min(12, strlen($version));
        if ($cut < strlen($version) && (ord($version[$cut]) & 0xC0) === 0x80) {
            // Rust panics slicing inside a character: the connection drops.
            fclose($stream);
            return;
        }
        $short = substr($version, 0, $cut);
        $files = self::number($request, 'files');
        $bytes = self::number($request, 'bytes');
        $transfer = $files !== null && $bytes !== null && $files !== '0'
            ? ', ' . $files . ' file' . ($files === '1' ? '' : 's') . ' (' . Manifest::formatBytes($bytes) . ') applied'
            : '';
        $total = $since === null ? '' : '; change to screen ' . $since . ' ms';
        echo $outcome === '1'
            ? $this->label . ' reload ' . $short . ': screen updated in ' . $milliseconds . ' ms' . $transfer . $total . "\n"
            : $this->label . ' reload ' . $short . ': failed after ' . $milliseconds . ' ms' . $transfer . '; the error overlay is open on the device and clears on the next good save' . "\n";
        self::empty($stream, '204 No Content', $request['proof']);
    }

    private function logSent(int $files, int $bytes, float $started): void
    {
        if ($files > 0) {
            echo $this->label . ' sync: sent ' . $files . ' file' . ($files === 1 ? '' : 's') . ' (' . Manifest::formatBytes($bytes)
                . ') in ' . (int) floor((microtime(true) - $started) * 1000) . " ms\n";
        }
    }

    /**
     * Writes `PNO1` and each object, re-verifying file contents against the
     * published digest. Returns the content bytes written, or null when the
     * stream broke or a file changed after it was published (the device
     * retries against the newer version).
     *
     * @param resource $stream
     */
    private static function writeObjects($stream, array $entries): ?int
    {
        if (!self::send($stream, self::OBJECTS_MAGIC)) {
            return null;
        }
        $sent = 0;
        foreach ($entries as $entry) {
            $bytes = $entry['memory'] ?? Fs::read((string) $entry['file']);
            if ($bytes === null || strlen($bytes) !== $entry['size'] || hash('sha256', $bytes, true) !== $entry['sha256']) {
                return null;
            }
            if (!self::send($stream, $entry['sha256'] . pack('P', $entry['size']) . $bytes)) {
                return null;
            }
            $sent += $entry['size'];
        }

        return $sent;
    }

    private static function head(int $length, string $proof): string
    {
        return "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nContent-Length: {$length}\r\n" . self::proofLine($proof)
            . "Cache-Control: no-store\r\nX-Content-Type-Options: nosniff\r\nConnection: close\r\n\r\n";
    }

    /** @param resource $stream */
    private static function respond($stream, string $contentType, string $body, string $proof): void
    {
        self::send($stream, "HTTP/1.1 200 OK\r\nContent-Type: {$contentType}\r\nContent-Length: " . strlen($body) . "\r\n" . self::proofLine($proof)
            . "Cache-Control: no-store\r\nX-Content-Type-Options: nosniff\r\nConnection: close\r\n\r\n" . $body);
        fclose($stream);
    }

    /**
     * An answer without a body; the `$proof` of a signed request, none for
     * requests that were refused before their signature was checked.
     *
     * @param resource $stream
     */
    private static function empty($stream, string $status, string $proof = ''): void
    {
        self::send($stream, "HTTP/1.1 {$status}\r\nContent-Length: 0\r\n" . self::proofLine($proof)
            . "Cache-Control: no-store\r\nX-Content-Type-Options: nosniff\r\nConnection: close\r\n\r\n");
        fclose($stream);
    }

    private static function proofLine(string $proof): string
    {
        return $proof === '' ? '' : DevToken::PROOF_HEADER . ': ' . $proof . "\r\n";
    }

    /** @param resource $stream */
    private static function send($stream, string $bytes): bool
    {
        while ($bytes !== '') {
            $written = @fwrite($stream, $bytes);
            if ($written === false || $written === 0) {
                return false;
            }
            $bytes = substr($bytes, $written);
        }

        return true;
    }

    /**
     * `read_request` over the bytes received so far: the request, an error
     * text, or null while more bytes are needed.
     *
     * @return array{method: string, target: string, path: string, query: list<array{0: string, 1: string}>, headers: array<string, list<string>>, body: string}|string|null
     */
    public static function parseRequest(string $data, bool $eof): array|string|null
    {
        $end = strpos($data, "\r\n\r\n");
        if ($end === false) {
            if (strlen($data) > self::MAX_REQUEST_HEAD_BYTES) {
                return 'request head is too large';
            }
            return $eof ? 'connection closed before the request head' : null;
        }
        $headerEnd = $end + 4;
        $head = substr($data, 0, $headerEnd);
        if (preg_match('//u', $head) !== 1) {
            return 'request head is not UTF-8';
        }
        $lines = explode("\r\n", $head);
        $fields = preg_split('/[ \t\n\x0c\r]+/', (string) array_shift($lines), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $method = $fields[0] ?? '';
        $target = $fields[1] ?? '';
        $protocol = $fields[2] ?? '';
        if (isset($fields[3]) || !in_array($protocol, ['HTTP/1.0', 'HTTP/1.1'], true)) {
            return 'malformed request line';
        }
        $contentLength = 0;
        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $headers[strtolower(self::trim(substr($line, 0, $colon)))][] = self::trim(substr($line, $colon + 1));
            if (strcasecmp(self::trim(substr($line, 0, $colon)), 'content-length') === 0) {
                $value = self::trim(substr($line, $colon + 1));
                $parsed = self::parseUnsigned($value);
                if ($parsed === null) {
                    return 'invalid Content-Length';
                }
                $contentLength = strlen($parsed) > 18 ? PHP_INT_MAX : (int) $parsed;
            }
        }
        if ($contentLength > self::MAX_REQUEST_BODY_BYTES) {
            return 'request body is too large';
        }
        $body = substr($data, $headerEnd);
        if (strlen($body) < $contentLength) {
            return $eof ? 'connection closed before the request body' : null;
        }
        $body = substr($body, 0, $contentLength);
        $question = strpos($target, '?');
        $path = $question === false ? $target : substr($target, 0, $question);
        $query = [];
        foreach (explode('&', $question === false ? '' : substr($target, $question + 1)) as $pair) {
            if ($pair === '') {
                continue;
            }
            $equals = strpos($pair, '=');
            $query[] = $equals === false ? [$pair, ''] : [substr($pair, 0, $equals), substr($pair, $equals + 1)];
        }

        return ['method' => $method, 'target' => $target, 'path' => $path, 'query' => $query, 'headers' => $headers, 'body' => $body];
    }

    /** A query parameter; repeated parameters are ambiguous and refused (null). */
    public static function parameter(array $request, string $name): ?string
    {
        $found = null;
        foreach ($request['query'] as [$key, $value]) {
            if ($key === $name) {
                if ($found !== null) {
                    return null;
                }
                $found = $value;
            }
        }

        return $found;
    }

    /** A u64 query parameter as its decimal digits. */
    private static function number(array $request, string $name): ?string
    {
        $value = self::parameter($request, $name);

        return $value === null ? null : self::parseUnsigned($value);
    }

    /** Rust `u64::from_str`: an optional `+` and digits, at most u64::MAX. */
    public static function parseUnsigned(string $value): ?string
    {
        if (preg_match('/^\+?([0-9]+)$/D', $value, $match) !== 1) {
            return null;
        }
        $digits = ltrim($match[1], '0');
        $digits = $digits === '' ? '0' : $digits;
        if (strlen($digits) > 20 || (strlen($digits) === 20 && strcmp($digits, '18446744073709551615') > 0)) {
            return null;
        }

        return $digits;
    }

    private static function parseDigest(string $text): ?string
    {
        return preg_match('/^[0-9a-f]{64}$/D', $text) === 1 ? (string) hex2bin($text) : null;
    }

    /** `str::lines`: `\n` or `\r\n` separated, no final empty line. @return list<string> */
    private static function lines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }

        return array_map(static fn (string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);
    }

    /** `str::trim` (Unicode White_Space). */
    private static function trim(string $text): string
    {
        return (string) preg_replace('/^[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+|[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+$/Du', '', $text);
    }
}
