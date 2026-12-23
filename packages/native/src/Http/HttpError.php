<?php

declare(strict_types=1);

namespace Pam\Native\Http;

use RuntimeException;
use Throwable;

/**
 * Rejection reason of an `HttpClient` request: a transport failure (no
 * response: offline, DNS, TLS, timeout) or a response with status >= 400.
 *
 * The message of a status error names the endpoint without its query string
 * or credentials (`HTTP 401 from GET https://api.example.com/me.`), because
 * uncaught error messages reach logs and crash reports. The full URL stays
 * in `$url`.
 */
final class HttpError extends RuntimeException
{
    public readonly int $status;

    /** Full request URL, query string included. */
    public readonly string $url;

    public function __construct(
        string $message,
        public readonly Request $request,
        public readonly ?Response $response = null,
        ?Throwable $previous = null,
    ) {
        $this->status = $response?->status ?? 0;
        $this->url = $request->fullUrl();
        parent::__construct($message, $this->status, $previous);
    }

    /** `HTTP {status} from {method} {endpoint}.`, the endpoint as `redactUrl()` gives it. */
    public static function forStatus(Request $request, Response $response): self
    {
        return new self(
            "HTTP {$response->status} from {$request->method} ".self::redactUrl($request->fullUrl()).'.',
            $request,
            $response,
        );
    }

    /**
     * `scheme://host[:port]/path` of a URL: no userinfo, query string or
     * fragment, which may carry tokens (`?access_token=`, pre-signed URLs).
     * An absolute path (`/feed`) stays as it is; anything else without a
     * readable host may give `[malformed URL]`, as its credentials cannot be
     * told from its path.
     */
    public static function redactUrl(string $url): string
    {
        $end = strcspn($url, '?#');
        $url = substr($url, 0, $end);
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'])) {
            return preg_match('~^(?:/(?!/)[^\\\\]*|[^\\s:@\\\\/][^\\s:@\\\\]*)?$~D', $url) === 1
                ? $url
                : '[malformed URL]';
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $scheme = isset($parts['scheme']) ? $parts['scheme'].':' : '';

        return $scheme.'//'.$parts['host'].$port.($parts['path'] ?? '');
    }

    /** No response arrived (offline, DNS, TLS, timeout or cancelled transport). */
    public function isNetworkError(): bool
    {
        return $this->response === null;
    }

    public function isTimeout(): bool
    {
        return $this->response === null && stripos($this->getMessage(), 'timeout') !== false
            || stripos($this->getMessage(), 'timed out') !== false;
    }

    public function isClientError(): bool
    {
        return $this->status >= 400 && $this->status < 500;
    }

    public function isServerError(): bool
    {
        return $this->status >= 500;
    }

    /** Decoded error body when the server answered with JSON. */
    public function json(?string $key = null, mixed $default = null): mixed
    {
        if ($this->response === null) return $default;
        try {
            return $this->response->json($key, $default);
        } catch (HttpError) {
            return $default;
        }
    }
}
