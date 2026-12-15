<?php

namespace PanelAlpha\EngineClient\Events;

use PanelAlpha\EngineClient\Support\CallRedactor;

/**
 * An Engine API call worth keeping in a call log: every call that may change
 * something (any method but GET) and every call that failed (a non-2xx
 * answer, a connection failure, a timeout). A successful GET – the project
 * sync and every other read – dispatches nothing.
 *
 * Dispatched by `EngineClient::send()`/`stream()` after the answer (or the
 * failure), only when something listens, and never able to break the call: a
 * listener's error is caught and reported once. The pass-throughs with a
 * caller's own token (`proxy()`, `proxyApi()`) are not the panel's calls and
 * dispatch nothing.
 *
 * Everything here is already masked ({@see CallRedactor}): the token of the
 * connection never leaves the client. A multipart upload's body is
 * `[multipart body, N bytes]`; a streamed answer (`stream()`: downloads,
 * NDJSON) is never read for this, its body is `[streamed body, not read]`.
 * The bodies are not shortened here; a listener that stores them decides.
 */
final readonly class EngineCallFinished
{
    public const string STREAMED_BODY = '[streamed body, not read]';

    /**
     * @param  string  $baseUrl  the connection's Engine API base, e.g. https://engine.example.com:2011/api
     * @param  string  $path  relative to the base, with its (masked) query string
     * @param  int|null  $status  null when no answer came (`$error` says why)
     * @param  array<string, list<string>>  $requestHeaders
     * @param  array<string, list<string>>  $responseHeaders
     */
    public function __construct(
        public int $engineId,
        public string $baseUrl,
        public string $method,
        public string $path,
        public ?int $status,
        public int $durationMs,
        public ?string $error,
        public array $requestHeaders,
        public string $requestBody,
        public array $responseHeaders,
        public string $responseBody,
    ) {}

    /** The call did not succeed: a non-2xx answer or no answer at all. */
    public function failed(): bool
    {
        return $this->status === null || $this->status < 200 || $this->status >= 300;
    }

    /**
     * The Engine project the call addressed (`projects/{username}/…` or the
     * legacy `users/{username}/…`), or null for an Engine-wide call.
     */
    public function projectUsername(): ?string
    {
        return EngineCallFailed::usernameIn($this->path);
    }
}
