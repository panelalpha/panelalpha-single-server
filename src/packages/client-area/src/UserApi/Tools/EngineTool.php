<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Http\Controllers\Project\AppHealthController;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EnginePath;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * A project tool that runs one Engine REST operation the Client Area has no
 * route for (WP-CLI, SSH, the deploy hook, the CDN…), on the project's Engine
 * with the panel's own Engine token, after the router has checked the
 * project, the token and the user's privileges on it as for any panel tool.
 * The tool's name, area and access are declared here, so what a user may do
 * is the panel's decision, not the Engine catalogue's.
 *
 * Each tool names its operation ({@see METHOD}, {@see ENGINE_PATH}) and where
 * each of its arguments goes: a path placeholder ({@see PATH}), the query
 * string ({@see QUERY}) or the JSON body ({@see BODY}), keyed by the
 * Engine's name, with {@see DEFAULTS} sent when an argument is left out. The
 * project fills `{username}`; an argument the definition does not declare
 * is never passed on. The answer is the Engine's JSON, its 4xx a refusal
 * with the Engine's message (redacted as the Client Area does).
 *
 * A tool whose operation answers with a file ({@see RETURNS_FILE}) answers
 * one window of it per call, as the Engine's own tool does: `offset` and
 * `length` (at most {@see EngineFileWindow::MAX_BYTES}) are the tool's own arguments, the
 * window is asked of the Engine as a byte range, and the answer is
 * `{filename, mime_type, size, offset, length, next_offset, more, encoding,
 * content}`, text as UTF-8 and anything else as base64.
 */
abstract class EngineTool extends McpTool
{
    /**
     * The Engine path, `{username}` the project's.
     *
     * @var string
     */
    public const string ENGINE_PATH = '';

    /** @var array<string, string> path placeholder => argument */
    public const array PATH = [];

    /** @var array<string, string> query parameter => argument */
    public const array QUERY = [];

    /** @var array<string, string> body field => argument */
    public const array BODY = [];

    /** @var array<string, mixed> Engine parameter => value sent when its argument is left out */
    public const array DEFAULTS = [];

    /**
     * Whether the operation answers with a file, read one window per call.
     *
     * @var bool
     */
    public const bool RETURNS_FILE = false;

    /**
     * Seconds the Engine call may take, for a tool that runs WP-CLI work or a
     * download. Zero keeps the connection's timeout. It stays under the 60 s
     * nginx limit of the panel's `/api`.
     *
     * @var int
     */
    public const int ENGINE_TIMEOUT_SECONDS = 0;

    /**
     * The largest Engine answer read, for an operation whose output has no
     * bound (a WP-CLI run); a larger one is refused. Zero reads any size.
     *
     * @var int
     */
    public const int MAX_ANSWER_BYTES = 0;

    public function __construct(private readonly EngineResolver $engines) {}

    protected function call(McpToolCall $call): NativeAnswer
    {
        [$engineId, $username] = $this->target($call);

        $options = [];
        $query = $this->fields(static::QUERY, $call->arguments);
        if ($query !== []) {
            $options['query'] = $query;
        }
        $body = $this->fields(static::BODY, $call->arguments);
        if ($body !== [] || in_array(static::METHOD, ['POST', 'PUT'], true)) {
            $options['json'] = (object) $body;
        }

        try {
            $engine = $this->engines->forEngine($engineId);
            if (static::ENGINE_TIMEOUT_SECONDS > 0) {
                $engine = $engine->withTimeout(static::ENGINE_TIMEOUT_SECONDS);
            }
            $path = $this->path($username, $call->arguments);
            if (static::RETURNS_FILE) {
                return new NativeAnswer(EngineFileWindow::read($engine, static::METHOD, $path, $options, $call->arguments), 200, $engineId, $username);
            }
            $response = static::MAX_ANSWER_BYTES > 0
                ? $engine->stream(static::METHOD, $path, $options)
                : $engine->send(static::METHOD, $path, $options);
            // A change made here (env vars, an app action) can change what the cached health probe found.
            if (static::METHOD !== 'GET' && $username !== null && $call->project !== null) {
                Cache::forget(AppHealthController::cacheKey($call->project->id));
            }
        } catch (EngineValidationException $e) {
            throw new UserApiRefusal(422, EngineErrors::message($e));
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 400 && $e->engineStatus < 500) {
                throw UserApiRefusal::fromEngine($e);
            }

            throw $e;
        }

        $data = static::MAX_ANSWER_BYTES > 0 ? self::boundedJson($response, static::MAX_ANSWER_BYTES) : $response->json();

        return new NativeAnswer(Payload::object($data), $response->status(), $engineId, $username);
    }

    /**
     * The streamed answer's JSON, read up to `$max` bytes: the panel holds the
     * body and its decoded copy at once, so a bigger one would exhaust its
     * memory and answer an opaque 500.
     *
     * @throws UserApiRefusal
     */
    private static function boundedJson(Response $response, int $max): mixed
    {
        $body = $response->toPsrResponse()->getBody();
        $json = Utils::copyToString($body, $max + 1);
        if (strlen($json) > $max) {
            // Stops the rest of the download.
            $body->close();
            throw new UserApiRefusal(422, sprintf(
                'The output is larger than %d MB, more than the panel can return. Write it to a file instead and download that file.',
                intdiv($max, 1024 * 1024),
            ));
        }

        return json_decode($json, true);
    }

    /** The project or server, and every path value, before the confirm gate answers. */
    protected function preflight(McpToolCall $call): void
    {
        [, $username] = $this->target($call);
        $this->path($username, $call->arguments);
    }

    /**
     * The Engine the call runs on and the project it fills `{username}` with:
     * the project's.
     *
     * @return array{int, string|null}
     *
     * @throws UserApiRefusal
     */
    protected function target(McpToolCall $call): array
    {
        $project = self::project($call);

        return [$project->engine_id, (string) $project->engine_username];
    }

    protected function engines(): EngineResolver
    {
        return $this->engines;
    }

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @throws UserApiRefusal
     */
    private function path(?string $username, array $arguments): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', static function (array $match) use ($username, $arguments): string {
            if ($match[1] === 'username' && $username !== null) {
                return rawurlencode($username);
            }

            $argument = static::PATH[$match[1]] ?? $match[1];
            $value = $arguments[$argument] ?? null;
            if (! is_scalar($value) || (string) $value === '') {
                throw new UserApiRefusal(422, "Pass `{$argument}` to call ".static::NAME.'.');
            }
            // A value is one path segment: never one that leads to another
            // operation or another project.
            if (! EnginePath::isName((string) $value)) {
                throw new UserApiRefusal(422, "`{$argument}` may not be `.` or `..`, or contain `/`, `\\` or a control character.");
            }

            return rawurlencode((string) $value);
        }, static::ENGINE_PATH);
    }

    /**
     * The Engine's fields of the arguments given, with the defaults of those
     * left out. A null given is sent as null: {@see ToolArguments} has already
     * left out every null the tool's schema does not take, so the ones left
     * are a field's documented "null switches it off".
     *
     * @param  array<string, string>  $map  Engine name => argument
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function fields(array $map, array $arguments): array
    {
        /** @var array<string, mixed> $defaults */
        $defaults = static::DEFAULTS;
        $given = array_intersect_key($arguments, array_flip($map));
        $engineNameOf = array_flip($map);
        $fields = array_combine(array_map(static fn (string $argument): string => $engineNameOf[$argument], array_keys($given)), array_values($given));

        return [...array_intersect_key($defaults, $map), ...$fields];
    }

    /**
     * The definition's input schema with the project's `name` as every panel
     * tool describes it.
     *
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array{type: string, properties: array<string, mixed>|\stdClass, required?: list<string>}
     */
    protected static function input(array $properties, array $required): array
    {
        return [
            'type' => 'object',
            'properties' => ['name' => self::projectName(), ...$properties],
            'required' => array_values(array_unique(['name', ...$required])),
        ];
    }
}
