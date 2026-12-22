<?php

namespace PanelAlpha\EngineClient;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Contracts\EngineTransport;
use PanelAlpha\EngineClient\Events\EngineCallFailed;
use PanelAlpha\EngineClient\Events\QuietEngineFailures;
use PanelAlpha\EngineClient\Events\EngineCallFinished;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\EngineWriteRefusedException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use PanelAlpha\EngineClient\Support\CallRedactor;
use PanelAlpha\EngineClient\Support\Payload;
use PanelAlpha\EngineClient\Support\TransportFailure;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * HTTP client for one Engine. Obtain it from EngineResolver, never construct it
 * from settings yourself – that is what keeps the code edition-agnostic.
 *
 * Paths are relative to the Engine API base (no leading /api), e.g.
 * "projects/all" or EngineProject::enginePath('domains').
 *
 * Every non-2xx answer is turned into an exception (see Exceptions/), so a
 * returned Response is always successful.
 */
class EngineClient
{
    /**
     * Per-call HTTP timeout for synchronous Engine operations that can run for
     * minutes (clone, project delete, wp/* writes). The
     * calling job's `$timeout` must sit above it.
     */
    public const int LONG_TIMEOUT_SECONDS = 1700;

    /**
     * Total HTTP timeout of an ordinary call when neither the client
     * (`withTimeout()`) nor its connection sets one.
     */
    public const int DEFAULT_TIMEOUT_SECONDS = 30;

    /**
     * Idle read timeout for the MCP streaming pass-through. An
     * MCP SSE stream stays open while the assistant waits, so it must not carry
     * the 30 s total `engine_timeout`; this matches the `/mcp` nginx
     * `proxy_read_timeout` / `fastcgi_read_timeout` (src/config/nginx.conf).
     */
    public const int MCP_STREAM_READ_TIMEOUT_SECONDS = 1800;

    /**
     * A connect refusal to the Engine's MCP origin must fail fast:
     * the default cURL connect timeout would hold the MCP
     * client for 60 s. The read stays open for the stream; only the connect is
     * bounded.
     */
    public const int MCP_CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * Idle read timeout for the REST API pass-through: the nginx `/api`
     * `proxy_read_timeout` (its 60 s default), so php never waits on an
     * answer nginx has given up on.
     */
    public const int API_PROXY_READ_TIMEOUT_SECONDS = 60;

    /** How many reads {@see getMany()} has open at once: a page's worth, not a burst that holds up the Engine's other callers. */
    public const int PARALLEL_READS = 6;

    /** A failed call log listener is reported once per process, not on every call. */
    private static bool $recordFailureReported = false;

    /**
     * @param  array<string, mixed>  $query  sent with every call made through send()
     */
    final public function __construct(
        private readonly EngineConnection $connection,
        private readonly ?int $timeout = null,
        private readonly array $query = [],
    ) {}

    public function connection(): EngineConnection
    {
        return $this->connection;
    }

    /**
     * A copy of this client with a longer HTTP timeout, for operations that run
     * WP-CLI for a while (WordPress install/update).
     */
    public function withTimeout(int $seconds): static
    {
        return new static($this->connection, max(1, $seconds), $this->query);
    }

    /**
     * A copy of this client that sends these query parameters with every call,
     * so one API can address one part of a project (e.g. a WordPress install
     * below the document root). A call's own value wins.
     *
     * @param  array<string, mixed>  $query
     */
    public function withQuery(array $query): static
    {
        return new static($this->connection, $this->timeout, $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function get(string $path, array $query = []): Response
    {
        return $this->send('GET', $path, ['query' => $query]);
    }

    /**
     * Several reads of this Engine at once, {@see self::PARALLEL_READS} at a time, for a list the Engine
     * answers one project at a time. Each path has its answer, or the exception {@see get()} would have
     * thrown. An Engine that does not answer one read is not asked the reads after it.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $paths
     * @return array<TKey, Response|EngineException|EngineValidationException>
     */
    public function getMany(array $paths): array
    {
        $answers = [];
        $down = null;
        foreach (array_chunk($paths, self::PARALLEL_READS, true) as $chunk) {
            $read = $down !== null ? array_fill_keys(array_keys($chunk), $down) : $this->readAtOnce($chunk);
            foreach ($read as $key => $answer) {
                $answers[$key] = $answer;
                $down ??= $answer instanceof EngineUnavailableException ? $answer : null;
            }
        }

        return $answers;
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $paths
     * @return array<TKey, Response|EngineException|EngineValidationException>
     */
    private function readAtOnce(array $paths): array
    {
        $sent = array_fill_keys(array_keys($paths), null);
        $started = hrtime(true);
        $raw = [];
        // A server that is not an Engine has its own transport, which makes one call at a time.
        if ($this->connection->transport === null && count($paths) > 1) {
            array_map(EnginePath::checked(...), $paths);
            $raw = Http::pool(function (Pool $pool) use ($paths, &$sent): void {
                foreach ($paths as $key => $path) {
                    $this->configured($pool->as((string) $key), $sent[$key])->send('GET', ltrim($path, '/'), ['query' => $this->query]);
                }
            });
        }

        $answers = [];
        foreach ($paths as $key => $path) {
            try {
                $answer = $raw[$key] ?? null;
                $answers[$key] = match (true) {
                    $answer instanceof Response => $this->answered('GET', $path, ['query' => $this->query], $sent[$key], self::millisecondsSince($started), $answer, false),
                    $answer instanceof ConnectionException => throw $this->noAnswer('GET', $path, ['query' => $this->query], $sent[$key], self::millisecondsSince($started), $answer, false),
                    $answer instanceof Throwable => throw $answer,
                    default => $this->get($path),
                };
            } catch (EngineException|EngineValidationException $e) {
                $answers[$key] = $e;
            }
        }

        return $answers;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function post(string $path, array $data = []): Response
    {
        return $this->send('POST', $path, ['json' => $data]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function put(string $path, array $data = []): Response
    {
        return $this->send('PUT', $path, ['json' => $data]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function delete(string $path, array $data = []): Response
    {
        return $this->send('DELETE', $path, ['json' => $data]);
    }

    /**
     * Every project on this Engine (UserResource items: id, username, domain,
     * name, status, staging_of, staging, details, config, domain_names…).
     *
     * @return list<array<string, mixed>>
     */
    public function listProjects(): array
    {
        $data = $this->get('projects/all', ['with_domain_names' => 1])->json('data');

        if (! is_array($data)) {
            throw new EngineRequestException(200, 'Engine API returned an unexpected projects payload.');
        }

        return Payload::objects($data);
    }

    /**
     * @return array<string, mixed>
     */
    public function project(EngineProject $project): array
    {
        return Payload::object($this->get($project->enginePath())->json('data'));
    }

    /**
     * Poll one Engine task: GET /tasks/{id}. Returns the bare TaskResource
     * (`{data: {...}}` unwrapped) with `status`, `logs`, `details`…
     *
     * @return array<string, mixed>
     */
    public function task(int $taskId, int $afterId = 0): array
    {
        $query = $afterId > 0 ? ['after_id' => $afterId] : [];

        return Payload::object($this->get("tasks/{$taskId}", $query)->json('data'));
    }

    /**
     * Stream one Engine task's log lines until it finishes. `GET
     * /tasks/{id}/logs/stream` answers with chunked NDJSON – one JSON object
     * per line, `{type: heartbeat}` frames (skipped) while idle, and a final
     * `{type: finish, status}` frame. Long-lived; prefer the task-polling job.
     *
     * @param  callable(string, array<string, mixed>): void  $onFrame  line/finish frame
     * @return array<string, mixed>  the finish frame, or [] if the Engine stopped early
     */
    public function streamTaskLogs(int $taskId, callable $onFrame, int $afterId = 0): array
    {
        $query = $afterId > 0 ? ['after_id' => $afterId] : [];

        try {
            $response = $this->stream('GET', "tasks/{$taskId}/logs/stream", ['query' => $query]);
        } catch (EngineRequestException $e) {
            // The Engine answers 503 + `Retry-After: 5` when its task-log stream
            // limiter is full (`TaskController::streamLogs`). That is
            // a retryable "Engine busy" answer, so map it to the documented
            // Engine-down 503 instead of the generic 502.
            if ($e->engineStatus === 503) {
                throw EngineUnavailableException::fromStatus(503, $e);
            }

            throw $e;
        }

        return $this->readNdjson($response->toPsrResponse()->getBody(), $onFrame);
    }

    /**
     * Stream a file from the Engine straight to an output stream, forwarding a
     * Range header so a large log can be tailed. The callback receives the
     * Guzzle stream; nothing is buffered in memory.
     *
     * @param  array<string, mixed>  $query   e.g. ['path' => 'public_html/index.php']
     * @param  callable(StreamInterface, Response): void  $sink  gets the open
     *         response too, so the caller can copy its status and Content-* headers
     */
    public function download(string $path, array $query, callable $sink, ?string $range = null): void
    {
        $options = ['query' => $query];

        if ($range !== null && $range !== '') {
            $options['headers'] = ['Range' => $range];
        }

        $response = $this->stream('GET', $path, $options);
        $sink($response->toPsrResponse()->getBody(), $response);
    }

    /**
     * Multipart upload (file field) – e.g. E:/files/upload. The stream from a
     * Client Area upload is forwarded without being buffered on disk.
     *
     * @param  array<string, mixed>  $fields
     * @param  array{name: string, contents: resource|string, filename?: string, headers?: array<string, string>}  $file
     */
    public function upload(string $path, array $fields, array $file): Response
    {
        $multipart = [];

        foreach (array_keys($fields) as $name) {
            $multipart[] = ['name' => (string) $name, 'contents' => $fields[$name]];
        }

        $multipart[] = [
            'name' => 'file',
            'contents' => $file['contents'],
            'filename' => $file['filename'] ?? 'upload',
            'headers' => $file['headers'] ?? [],
        ];

        return $this->send('POST', $path, ['multipart' => $multipart]);
    }

    /**
     * Like send() but keeps the response body as a stream (no decoding, no
     * whole-file buffering) for downloads and NDJSON endpoints.
     *
     * @param  array<string, mixed>  $options
     */
    public function stream(string $method, string $path, array $options = []): Response
    {
        $options['stream'] = true;

        return $this->perform($method, $path, $options, true);
    }

    /**
     * Pass-through for the Engine's MCP server. The MCP
     * server is not under the Engine `/api` base, so `$url` is absolute (the
     * Engine's `system/info.mcp_url`); `$token` is the **caller's own** Engine
     * MCP token, forwarded instead of the panel's connection token.
     *
     * The raw streamed Response is returned **without** the non-2xx → exception
     * mapping, so the panel copies the Engine's own 401/422/5xx and headers to
     * the MCP client instead of turning them into a panel error. The body stays
     * a stream (`stream => true`); the caller reads it chunk by chunk.
     *
     * The Engine MCP server is **not** the Engine API: a connect failure here
     * never opens the API circuit breaker the fan-out jobs read, because MCP
     * being down says nothing about `/api`.
     *
     * A caller that reads the whole answer at once passes `stream => false`
     * with its own `timeout`: PHP's stream wrapper ignores the connect timeout,
     * so a streamed call waits 60 s on a server that does not answer.
     *
     * @param  array<string, mixed>  $options
     */
    public function proxy(string $method, string $url, string $token, array $options = []): Response
    {
        app(EngineWriteGuard::class)->checkMcp($method, $url, $options['body'] ?? null);
        $options += ['stream' => true];
        if ($this->connection->transport !== null) {
            return $this->connection->transport->handle($method, 'mcp', $options);
        }

        $request = Http::withToken($token)
            ->acceptJson()
            // No total transfer timeout: an idle SSE stream is not a slow
            // request. The idle read timeout is the only panel-side guard, and
            // it matches the nginx `/mcp` read timeout. The MCP
            // server is reached over TLS like the API, so it honours the same
            // pinned certificate.
            ->timeout(0)
            ->withOptions([
                'read_timeout' => self::MCP_STREAM_READ_TIMEOUT_SECONDS,
                'connect_timeout' => self::MCP_CONNECT_TIMEOUT_SECONDS,
                'verify' => $this->verifyOption(),
            ]);

        try {
            return $request->send($method, $url, $options);
        } catch (ConnectionException $e) {
            throw EngineUnavailableException::from($this->connection, $e);
        }
    }

    /**
     * Pass-through for the Engine REST API with the caller's own Engine API
     * token, never the connection's. Like {@see proxy()}: the raw streamed
     * Response without the non-2xx mapping, and no circuit breaker (a caller's
     * request says nothing about the panel's own calls). `$path` is relative to
     * the API base. `stream => false` as in {@see proxy()}.
     *
     * @param  array<string, mixed>  $options
     */
    public function proxyApi(string $method, string $path, string $token, array $options = []): Response
    {
        EnginePath::checked($path);
        $this->guardWrite($method, $path, $options);
        $options += ['stream' => true];
        if ($this->connection->transport !== null) {
            return $this->connection->transport->handle($method, ltrim($path, '/'), $options);
        }

        $request = Http::withToken($token)
            ->timeout(0)
            ->withOptions([
                'read_timeout' => self::API_PROXY_READ_TIMEOUT_SECONDS,
                'connect_timeout' => self::MCP_CONNECT_TIMEOUT_SECONDS,
                'verify' => $this->verifyOption(),
                'allow_redirects' => false,
                'http_errors' => false,
            ]);

        try {
            return $request->send($method, rtrim($this->connection->url, '/').'/'.ltrim($path, '/'), $options);
        } catch (ConnectionException $e) {
            throw EngineUnavailableException::from($this->connection, $e);
        }
    }

    /**
     * A non-2xx answer becomes an exception: 422 a validation error, the 409
     * `project_protected` a protected-project refusal, anything else an Engine
     * request error (one check for send()/stream()).
     */
    private function assertSuccessful(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }

        if ($response->status() === 422) {
            throw EngineValidationException::fromResponse($response);
        }

        // A protected project's refusal is its own type, not the
        // busy 409.
        if (ProjectProtectedException::isRefusal($response)) {
            throw ProjectProtectedException::fromResponse($response);
        }

        throw EngineRequestException::fromResponse($response);
    }

    /**
     * Reads NDJSON frames line by line. `heartbeat` frames are skipped (the
     * Engine sends one every couple of seconds while a task is quiet); the
     * first `finish` frame ends the read and is returned.
     *
     * @param  callable(string, array<string, mixed>): void  $onFrame
     * @return array<string, mixed>
     */
    private function readNdjson(StreamInterface $body, callable $onFrame): array
    {
        $buffer = '';

        while (! $body->eof()) {
            $chunk = $body->read(8192);
            if ($chunk === '') {
                usleep(50_000);
                continue;
            }

            $buffer .= $chunk;

            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newline));
                $buffer = substr($buffer, $newline + 1);

                $frame = $this->decodeFrame($line, $onFrame);
                if ($frame === null) {
                    continue;
                }
                if (($frame['type'] ?? null) === 'finish') {
                    return $frame;
                }
            }
        }

        // A last frame may arrive without a trailing newline.
        $frame = $this->decodeFrame(trim($buffer), $onFrame);

        return is_array($frame) && ($frame['type'] ?? null) === 'finish' ? $frame : [];
    }

    /**
     * @param  callable(string, array<string, mixed>): void  $onFrame
     * @return array<string, mixed>|null
     */
    private function decodeFrame(string $line, callable $onFrame): ?array
    {
        if ($line === '') {
            return null;
        }

        $decoded = json_decode($line, true);
        if (! is_array($decoded)) {
            return null;
        }

        $frame = Payload::object($decoded);
        if (($frame['type'] ?? null) === 'heartbeat') {
            return null;
        }

        $onFrame(Payload::string($frame['type'] ?? 'line'), $frame);

        return $frame;
    }

    /**
     * @param  array<string, mixed>  $options  Guzzle options (query / json / multipart)
     */
    public function send(string $method, string $path, array $options = []): Response
    {
        if ($this->query !== []) {
            $options['query'] = array_replace($this->query, (array) ($options['query'] ?? []));
        }

        return $this->perform($method, $path, $options, false);
    }

    /**
     * One call with the connection's token, for send() and stream(): the path
     * check and the write guard before it, the circuit breaker, the failure
     * event and the call log after it, and a non-2xx answer as an exception.
     *
     * @param  array<string, mixed>  $options  Guzzle options
     * @param  bool  $streamed  the body stays a stream, so the call log never reads it
     */
    private function perform(string $method, string $path, array $options, bool $streamed): Response
    {
        EnginePath::checked($path);
        $this->guardWrite($method, $path, $options);
        $this->refuseHeldToken();
        $this->refuseDownEngine();
        $sent = null;
        $started = hrtime(true);

        try {
            $response = $this->dispatch($method, $path, $options, $sent);
            $durationMs = self::millisecondsSince($started);
        } catch (ConnectionException $e) {
            throw $this->noAnswer($method, $path, $options, $sent, self::millisecondsSince($started), $e, $streamed);
        }

        return $this->answered($method, $path, $options, $sent, $durationMs, $response, $streamed);
    }

    /**
     * What every answer does: the circuit breaker, the failure event, the call log, and a non-2xx as an exception.
     *
     * @param  array<string, mixed>  $options
     */
    private function answered(string $method, string $path, array $options, ?Request $sent, int $durationMs, Response $response, bool $streamed): Response
    {
        $this->noteAnswer($response);
        $this->reportFailedAnswer($method, $path, $response);
        $this->recordCall($method, $path, $options, $sent, $durationMs, $response, null, $streamed);

        return $this->assertSuccessful($response);
    }

    /**
     * A call the Engine did not answer: the circuit breaker opens only when nothing was connected, the failure is
     * reported and logged, and the caller gets the unavailable exception.
     *
     * @param  array<string, mixed>  $options
     */
    private function noAnswer(string $method, string $path, array $options, ?Request $sent, int $durationMs, ConnectionException $e, bool $streamed): EngineUnavailableException
    {
        $waitedOutTimeout = $streamed && $this->waitedOutTimeout($durationMs);
        if ($this->isConnectFailure($e)) {
            app(EngineHealth::class)->open($this->connection->id);
        }
        app(EngineHealth::class)->noAnswer($this->connection->id);

        $this->reportUnreachable($method, $path, $e, $waitedOutTimeout);
        $this->recordCall($method, $path, $options, $sent, $durationMs, null, $e, $streamed);

        return EngineUnavailableException::from($this->connection, $e, $waitedOutTimeout);
    }

    /**
     * Guzzle sends a streamed call through PHP's stream wrapper, which reports a timeout as "Connection refused"
     * without cURL's errno or connect time. A refusal comes at once; a failure only after the whole timeout is the
     * timeout of a call the Engine may still be running (or of an address that never answers, where holding off a
     * retry is safe too).
     */
    private function waitedOutTimeout(int $durationMs): bool
    {
        return $durationMs >= $this->timeoutSeconds() * 1000;
    }

    /**
     * A 2xx/4xx answer proves the Engine is reachable again; a 5xx does not. Only a refusal's body is read, so a
     * streamed download stays unread.
     */
    private function noteAnswer(Response $response): void
    {
        if ($response->status() >= 500) {
            return;
        }

        app(EngineHealth::class)->close($this->connection->id);
        if ($this->connection->transport === null) {
            app(EngineHealth::class)->tokenAnswered($this->connection, $response->status(), $response->status() === 401 ? Payload::nullableString($response->json('message')) : null);
        }
    }

    /**
     * Refuse a request that would change the Engine while the Engines may only
     * be read ({@see EngineWriteGuard}), before anything is sent.
     *
     * @param  array<string, mixed>  $options  Guzzle options: the JSON body is `json`, or a raw `body`
     *
     * @throws EngineWriteRefusedException
     */
    private function guardWrite(string $method, string $path, array $options): void
    {
        $raw = Payload::nullableString($options['body'] ?? null);
        $body = array_key_exists('json', $options)
            ? Payload::object($options['json'])
            : ($raw !== null ? Payload::object(json_decode($raw, true)) : []);

        app(EngineWriteGuard::class)->check($method, $path, $body);
    }

    /**
     * A token the Engine refused is not sent again until it is retried
     * ({@see EngineHealth::heldRefusal()}): each refused call counts towards
     * the Engine banning the panel's address. The caller gets the same 401 the
     * Engine gave.
     *
     * @throws EngineRequestException
     */
    private function refuseHeldToken(): void
    {
        if ($this->connection->transport !== null) {
            return;
        }

        $refusal = app(EngineHealth::class)->heldRefusal($this->connection);
        if ($refusal !== null) {
            throw new EngineRequestException(
                401,
                $refusal !== '' ? $refusal : 'Engine API request failed with HTTP 401.',
                engineMessage: $refusal !== '' ? $refusal : null,
            );
        }
    }

    /**
     * @throws EngineUnavailableException inside {@see DownEngines::failFast()}, while the breaker is open
     */
    private function refuseDownEngine(): void
    {
        if (DownEngines::failFastActive() && app(EngineHealth::class)->isDown($this->connection->id)) {
            throw new EngineUnavailableException("Engine #{$this->connection->id} is down; the call was not sent.", transport: true);
        }
    }

    /**
     * Tell listeners the Engine could not be reached ({@see EngineCallFailed}); a streamed call that waited out its
     * timeout ({@see waitedOutTimeout()}) timed out, whatever the stream wrapper called it.
     */
    private function reportUnreachable(string $method, string $path, ConnectionException $e, bool $waitedOutTimeout): void
    {
        Event::dispatch(new EngineCallFailed(
            $this->connection->id,
            strtoupper($method),
            ltrim($path, '/'),
            null,
            $waitedOutTimeout || TransportFailure::timedOut($e->getPrevious()),
            $this->isConnectFailure($e),
            $e->getMessage(),
            QuietEngineFailures::active(),
        ));
    }

    /**
     * Tell listeners the Engine answered a non-2xx status ({@see EngineCallFailed}).
     */
    private function reportFailedAnswer(string $method, string $path, Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $message = Payload::nullableString($response->json('message'));

        Event::dispatch(new EngineCallFailed(
            $this->connection->id,
            strtoupper($method),
            ltrim($path, '/'),
            $response->status(),
            false,
            false,
            $message === null || $message === '' ? 'Engine API request failed with HTTP '.$response->status().'.' : $message,
            QuietEngineFailures::active(),
        ));
    }

    /**
     * Tell the call log about a call that may have changed something or that
     * failed ({@see EngineCallFinished}); a successful GET is not told. Runs
     * after the answer, only when something listens, and never breaks the
     * call: an error here is reported once and the call goes on.
     *
     * @param  array<string, mixed>  $options  the Guzzle options the call was sent with
     */
    private function recordCall(string $method, string $path, array $options, ?Request $sent, int $durationMs, ?Response $response, ?ConnectionException $failure, bool $streamed): void
    {
        $method = strtoupper($method);
        if ($method === 'GET' && $response !== null && $response->successful()) {
            return;
        }

        try {
            if (! Event::hasListeners(EngineCallFinished::class)) {
                return;
            }

            Event::dispatch(new EngineCallFinished(
                $this->connection->id,
                CallRedactor::text(rtrim($this->connection->url, '/')),
                $method,
                $this->loggedPath($path, $options),
                $response?->status(),
                $durationMs,
                $failure === null ? null : CallRedactor::text($failure->getMessage()),
                CallRedactor::headers($sent?->headers() ?? []),
                $this->loggedRequestBody($options, $sent),
                CallRedactor::headers($response?->headers() ?? []),
                match (true) {
                    $response === null => '',
                    $streamed => EngineCallFinished::STREAMED_BODY,
                    default => CallRedactor::body($response->body()),
                },
            ));
        } catch (Throwable $e) {
            if (! self::$recordFailureReported) {
                self::$recordFailureReported = true;
                report($e);
            }
        }
    }

    /** Whole milliseconds since an `hrtime(true)` reading. */
    private static function millisecondsSince(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function loggedPath(string $path, array $options): string
    {
        $path = ltrim($path, '/');
        if (isset($options['query']) && is_array($options['query']) && $options['query'] !== []) {
            $path .= (str_contains($path, '?') ? '&' : '?').CallRedactor::query($options['query']);
        }

        return CallRedactor::text($path);
    }

    /**
     * The request body as it may be kept: the JSON masked, a raw body masked
     * as text, an upload only by its size (its stream is never read).
     *
     * @param  array<string, mixed>  $options
     */
    private function loggedRequestBody(array $options, ?Request $sent): string
    {
        if (array_key_exists('multipart', $options)) {
            $size = $sent?->toPsrRequest()->getBody()->getSize();

            return $size === null ? '[multipart body]' : "[multipart body, {$size} bytes]";
        }
        if (array_key_exists('json', $options)) {
            return CallRedactor::json($options['json']);
        }
        if (array_key_exists('form_params', $options) && is_array($options['form_params'])) {
            return CallRedactor::query($options['form_params']);
        }
        if (! isset($options['body'])) {
            return '';
        }

        return is_string($options['body']) ? CallRedactor::body($options['body']) : EngineCallFinished::STREAMED_BODY;
    }

    /**
     * Whether a transport failure means the Engine could not be reached. A
     * read timeout on a long call means the Engine accepted the connection
     * but answered too slowly, so it is not proof the Engine is down.
     */
    private function isConnectFailure(ConnectionException $e): bool
    {
        return TransportFailure::neverConnected($e->getPrevious());
    }

    /**
     * One call over HTTP, or to the connection's transport when the server is
     * not an Engine ({@see EngineTransport}); `$sent` stays null then.
     *
     * @param  array<string, mixed>  $options
     */
    private function dispatch(string $method, string $path, array $options, ?Request &$sent): Response
    {
        if ($this->connection->transport !== null) {
            return $this->connection->transport->handle($method, ltrim($path, '/'), $options);
        }

        return $this->request($sent)->send($method, ltrim($path, '/'), $options);
    }

    /**
     * @param  Request|null  $sent  set to the request as it was sent (headers
     *         for the call log; its body is never read here)
     */
    private function request(?Request &$sent = null): PendingRequest
    {
        return $this->configured(Http::createPendingRequest(), $sent);
    }

    private function configured(PendingRequest $request, ?Request &$sent): PendingRequest
    {
        return $request->baseUrl(rtrim($this->connection->url, '/'))
            ->withToken($this->connection->token)
            ->acceptJson()
            ->timeout($this->timeoutSeconds())
            ->when(DownEngines::failFastActive(), static fn (PendingRequest $request): PendingRequest => $request->connectTimeout(self::MCP_CONNECT_TIMEOUT_SECONDS))
            ->withOptions(['verify' => $this->verifyOption()])
            ->beforeSending(static function (Request $request) use (&$sent): void {
                $sent = $request;
            });
    }

    /**
     * The total HTTP timeout of a call: the client's, then the connection's, then the default.
     */
    private function timeoutSeconds(): int
    {
        return $this->timeout ?? $this->connection->timeout ?? self::DEFAULT_TIMEOUT_SECONDS;
    }

    /**
     * Guzzle's `verify` option for this connection: the path of a private copy of
     * the pinned CA certificate, or `true` for the system CA store. There is no
     * `false` – TLS verification is never switched off.
     *
     * Public for a caller that reaches an Engine URL with its own HTTP client
     * (an MCP client), so the pinned CA applies there too.
     */
    public function verifyOption(): string|bool
    {
        $pem = $this->connection->caCertificate;
        if ($pem === null || trim($pem) === '') {
            return true;
        }

        $directory = storage_path('app/private/engine-ca');
        $path = $directory.'/engine-'.$this->connection->id.'.pem';

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create the Engine CA directory [{$directory}].");
        }

        // A changed setting must reach the next call; an unchanged one is left in
        // place so concurrent workers do not rewrite the file on every request.
        $existing = @file_get_contents($path);
        if ($existing !== $pem) {
            $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
            if (@file_put_contents($temporary, $pem) === false) {
                throw new RuntimeException("Unable to write the Engine CA certificate to [{$temporary}].");
            }
            @chmod($temporary, 0600);
            if (! @rename($temporary, $path)) {
                @unlink($temporary);

                throw new RuntimeException("Unable to move the Engine CA certificate to [{$path}].");
            }
        }

        return $path;
    }
}
