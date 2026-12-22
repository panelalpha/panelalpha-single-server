<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\ToolArguments;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\DownEngines;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * `<panel>/mcp` for a user MCP token (`pa_<id>_<secret>`, paid editions) or
 * an OAuth connection's key (every edition, {@see self::OAUTH_TOKEN}): one
 * MCP server over every server the user has projects on. The panel answers
 * the JSON-RPC itself, always `application/json` (allowed by Streamable HTTP)
 * and without a session:
 *
 * - `initialize` negotiates the protocol version (the client's when the
 *   panel speaks it, else the newest) and names the panel; `ping` answers `{}`;
 *   a notification is a 202 with no body; a batch, a message that is not
 *   JSON-RPC or a body that is not JSON is refused, an unknown method is
 *   "Method not found";
 * - `tools/list` is the panel's everyday tools ({@see McpTool::LISTED}) and
 *   the panel's tool search pair ({@see McpToolSearch});
 * - `tools/call` runs a panel tool (a project tool once its `name` is
 *   resolved and checked, {@see runPanelTool()}). Every tool is the panel's:
 *   an Engine's tool is never passed through, and a call by an Engine tool's
 *   name is refused, naming the panel's tool for it where there is one
 *   ({@see McpToolCatalogue::refusal()}). `search_tools` searches every
 *   tool the token reaches; `execute_tools` runs its calls one by one as
 *   calls of their own, each logged, on whichever servers their projects
 *   are, and stops at the first that fails.
 *
 * A call the admin's switch or IP allowlists refuse ({@see UserApiFirewall})
 * is a 403 JSON-RPC error ({@see McpTurnedOff}), as is one of a user MCP is off
 * for. Any other refusal is the tool failing: a result with `isError` and the
 * message, not a JSON-RPC error. Every `tools/call` is logged
 * ({@see UserApiActivity::recordMcp()}).
 */
final class McpRouter
{
    /** The protocol versions the panel speaks, newest first. */
    public const array PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const string SERVER_NAME = 'PanelAlpha';

    /**
     * The request attribute an OAuth connection's key comes in under, once
     * {@see \PanelAlpha\ClientArea\Http\Middleware\McpOAuthBearer} checked
     * the client's Passport token: the call runs as that key.
     */
    public const string OAUTH_TOKEN = 'client-area.mcp.oauth-token';

    /**
     * The request attribute that marks a call from inside the panel (the AI
     * Console, on the signed-in user's behalf) rather than from a client
     * outside it; no client can set it. The key's and the user's checks apply
     * as to any call, but not the API switch or the IP firewall
     * ({@see UserApiFirewall}): they govern what outside clients reach, and
     * the console has its own switch.
     */
    public const string IN_PANEL = 'client-area.mcp.in-panel';

    public const string INSTRUCTIONS = <<<'MARKDOWN'
        Manages your hosting projects on every PanelAlpha server you use.

        A **project** is one hosting account: its container, domains, databases
        and files. Every project tool takes it as `name`: the project's username,
        as `project_list` answers it (`name: "shop"`). The panel sends each call
        to the server the project is on.

        `project_list` lists your projects on every server and `service_list` the
        services you can create one on. `service_domain_create` creates a project
        on a service (`service_id` from `service_list`) and answers its username;
        `project_deploy` deploys a new project from a git repository, in one step
        when it is given no `domain_id`. A tool that starts work answers with a
        task: follow it with `task_get` (`name` and `id`) until it is completed,
        failed or cancelled; `task_list` lists a project's tasks.
        `project_delete` removes a project with its files and databases and
        cannot be undone; ask the user first, as before any other destructive
        call.

        Only the everyday tools are listed. Find any other with `search_tools`
        (domains, databases, FTP, SFTP, SSL, PHP, cron jobs and more) and run it
        with `execute_tools` using the exact name and arguments returned. Its
        calls run in order and stop at the first that fails.
        MARKDOWN;

    private const int PARSE_ERROR = -32700;

    private const int INVALID_REQUEST = -32600;

    private const int METHOD_NOT_FOUND = -32601;

    private const int INVALID_PARAMS = -32602;

    private const int INTERNAL_ERROR = -32603;

    /** The answer to a call the panel failed on (the fault itself is logged). */
    public const string INTERNAL_ERROR_MESSAGE = 'Internal error: the panel could not answer this call. Try again in a moment.';

    public function __construct(
        private readonly PanelToolRunner $runner,
        private readonly McpToolCatalogue $catalogue,
        private readonly McpToolSearch $search,
        private readonly UserApiAccess $access,
        private readonly UserApiActivity $activity,
        private readonly UserApiFirewall $firewall,
        private readonly ClientAreaApiRoutes $routes,
        private readonly EngineResolver $engines,
    ) {}

    /**
     * `POST /mcp`: one JSON-RPC message. A fault of the panel itself (e.g. a
     * locked SQLite database under parallel calls) answers the JSON-RPC
     * internal error with the message's id, which an MCP client can read.
     * HTTP answers the panel means (401, 403, 404, 429, a field refusal) are
     * left as they are.
     */
    public function handle(Request $request): Response
    {
        try {
            return $this->answer($request);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $message = json_decode($request->getContent(), true);
            $id = is_array($message) && isset($message['id']) && (is_int($message['id']) || is_string($message['id'])) ? $message['id'] : null;

            return self::error($id, self::INTERNAL_ERROR, self::INTERNAL_ERROR_MESSAGE);
        }
    }

    private function answer(Request $request): Response
    {
        $found = $this->caller($request);
        if ($found === null) {
            return $this->refusedCaller($request);
        }
        $turnedOff = $this->turnedOff($request, $found['token'], $found['user'], $request->attributes->get(self::IN_PANEL) !== true);
        if ($turnedOff !== null) {
            return $turnedOff;
        }

        // Decoded without `assoc` first: as arrays, `{}` and `[]` are both an
        // empty list, and an empty object would read as a batch.
        $raw = json_decode($request->getContent());
        if (json_last_error() !== JSON_ERROR_NONE) {
            return self::error(null, self::PARSE_ERROR, 'Parse error: Invalid JSON was received by the server.', 400);
        }
        if (is_array($raw)) {
            return self::error(null, self::INVALID_REQUEST, 'Invalid Request: send one JSON-RPC message per request; batches are not supported.', 400);
        }
        if (! is_object($raw)) {
            return self::error(null, self::INVALID_REQUEST, 'Invalid Request: send a JSON-RPC message object.', 400);
        }

        $message = Payload::object(json_decode($request->getContent(), true));
        $method = Payload::nullableString($message['method'] ?? null);
        $isResponse = $method === null && (array_key_exists('result', $message) || array_key_exists('error', $message));
        if (($method !== null && ! array_key_exists('id', $message)) || $isResponse) {
            return response('', 202);
        }
        $id = array_key_exists('id', $message) && (is_int($message['id']) || is_string($message['id'])) ? $message['id'] : null;
        if ($method === null) {
            // Neither a request nor a response: `{}`, or a message without its method.
            return self::error($id, self::INVALID_REQUEST, 'Invalid Request: name the method.', 400);
        }
        if ($id === null) {
            return self::error(null, self::INVALID_REQUEST, 'Invalid Request: the id must be a string or a number.', 400);
        }
        if (($message['jsonrpc'] ?? null) !== '2.0') {
            return self::error($id, self::INVALID_REQUEST, 'Invalid Request: jsonrpc must be "2.0".', 400);
        }
        // After initialize a client names the negotiated version in this header; one the server never offered is a
        // 400 (MCP transport rules), not a silent answer in another version. Initialize negotiates in its body.
        $version = $request->headers->get('MCP-Protocol-Version');
        if ($method !== 'initialize' && $version !== null && ! in_array($version, self::PROTOCOL_VERSIONS, true)) {
            return self::error($id, self::INVALID_REQUEST, 'Invalid Request: unsupported MCP-Protocol-Version; supported: '.implode(', ', self::PROTOCOL_VERSIONS).'.', 400);
        }

        $params = Payload::object($message['params'] ?? null);

        // JSON-RPC 2.0: `params`, when sent, is structured.
        if (isset($message['params']) && ! is_array($message['params'])) {
            return self::error($id, self::INVALID_REQUEST, 'Invalid Request: params must be an object.', 400);
        }

        return match ($method) {
            'initialize' => self::result($id, self::initialize($params)),
            'ping' => self::result($id, new stdClass),
            'tools/list' => self::result($id, ['tools' => $this->tools($found['token'], $found['user'])]),
            'tools/call' => $this->call($request, $found['token'], $found['user'], $id, $params),
            default => self::error($id, self::METHOD_NOT_FOUND, "Method not found: {$method}"),
        };
    }

    /** `GET /mcp/check`: whether the bearer is a usable user MCP token. */
    public function check(Request $request): Response
    {
        $found = $this->caller($request);
        if ($found === null) {
            return $this->refusedCaller($request);
        }
        $turnedOff = $this->turnedOff($request, $found['token'], $found['user'], true);
        if ($turnedOff !== null) {
            return $turnedOff;
        }

        return response()->json(['valid' => true, 'kind' => UserApiKind::MCP, 'name' => $found['token']->name]);
    }

    /**
     * The 403 of a key the admin's switch or IP allowlists refuse (unless the
     * call comes from inside the panel, `$firewall` false), or whose user MCP
     * is off for; null when the key may go on.
     */
    private function turnedOff(Request $request, UserApiToken $token, PanelUser $user, bool $firewall): ?Response
    {
        $refusal = $firewall ? $this->firewall->userToken($request, $token) : null;
        if ($refusal !== null) {
            return McpTurnedOff::response($refusal, $request);
        }
        try {
            $this->access->assertEnabled($user, UserApiKind::MCP);
        } catch (UserApiRefusal $refused) {
            // A pending password change or forced 2FA says so, as does a suspended service.
            return McpTurnedOff::response($this->access->pendingAction($user) ?? McpTurnedOff::forUser($refused->getMessage()), $request);
        }

        return null;
    }

    /**
     * The key the call runs as: an OAuth connection's, else the bearer's.
     *
     * @return array{token: UserApiToken, user: PanelUser}|null
     */
    private function caller(Request $request): ?array
    {
        $oauth = self::oauthToken($request);

        return $oauth !== null
            ? $this->access->of($oauth)
            : $this->access->authenticate($request->bearerToken(), UserApiKind::MCP);
    }

    /**
     * The 401 of a call with no usable key. A revoked or expired key of the
     * user's own is logged as the REST gate logs it, so its owner sees the call.
     */
    private function refusedCaller(Request $request): JsonResponse
    {
        $key = self::keyOfCall($request);
        if ($key !== null && ! $key->isUsable()) {
            $this->activity->recordMcpRefusal($request, $key, ApiKeyGate::REVOKED);
        }

        return self::unauthenticated();
    }

    /**
     * The user MCP key a call names, whatever its state: an OAuth connection's,
     * else the bearer's when its secret matches; null for any other bearer.
     */
    public static function keyOfCall(Request $request): ?UserApiToken
    {
        $key = self::oauthToken($request) ?? UserApiTokens::keyOf($request->bearerToken());

        return $key?->kind === UserApiKind::MCP ? $key : null;
    }

    /** The OAuth connection's key the request comes in with ({@see self::OAUTH_TOKEN}), or null. */
    public static function oauthToken(Request $request): ?UserApiToken
    {
        /** @var mixed $token */
        $token = $request->attributes->get(self::OAUTH_TOKEN);

        return $token instanceof UserApiToken ? $token : null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function initialize(array $params): array
    {
        $requested = Payload::nullableString($params['protocolVersion'] ?? null);

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => self::SERVER_NAME, 'version' => Payload::nullableString(config('system.version')) ?? '1.0.0'],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    /**
     * @return list<array<string, mixed>|stdClass>
     */
    private function tools(UserApiToken $token, PanelUser $user): array
    {
        $permitted = $this->permittedPanelTools($token, $user);
        $listed = [];
        foreach ($permitted as $class) {
            if ($class::LISTED) {
                $listed[] = $class::described();
            }
        }

        return [
            ...$listed,
            ...McpToolSearch::definitions(array_map(static fn (string $class): string => Payload::string($class::NAME), $permitted)),
        ];
    }

    /**
     * Every tool the token reaches, for `search_tools`.
     *
     * @return list<array<string, mixed>>
     */
    private function searchable(UserApiToken $token, PanelUser $user): array
    {
        return array_map(static fn (string $class): array => $class::described(), $this->permittedPanelTools($token, $user));
    }

    /**
     * @return list<class-string<McpTool>>
     */
    private function permittedPanelTools(UserApiToken $token, PanelUser $user): array
    {
        // A Reseller Area tool answers a bare "Not found" to anyone but a reseller, so it is offered to resellers
        // only, as the REST catalogue offers those operations ({@see ClientAreaApiRoutes::all()}).
        $reseller = $this->routes->reachesResellerArea($user);
        // A token limited to some projects runs no account tool but the project list
        // ({@see PanelToolRunner::LIMITED_ACCOUNT_TOOLS}), so it is not offered the others.
        $limited = $token->projects !== null;

        return array_values(array_filter(
            $this->catalogue->classes(),
            fn (string $class): bool => $this->access->permits($token, Payload::string($class::NAME))
                && ($reseller || ! $this->routes->isResellerRoute(McpToolCatalogue::routeOf($class)))
                && (! $limited || $class::SCOPE === McpTool::PROJECT || in_array(Payload::string($class::NAME), PanelToolRunner::LIMITED_ACCOUNT_TOOLS, true)),
        ));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function call(Request $request, UserApiToken $token, PanelUser $user, int|string $id, array $params): Response
    {
        $tool = Payload::nullableString($params['name'] ?? null);
        if ($tool === null || $tool === '') {
            return self::error($id, self::INVALID_PARAMS, 'Invalid params: name the tool.');
        }
        // `arguments` is an object; an empty `arguments: []` is no arguments, as
        // `{}` is, since that is how PHP's json_encode() writes an empty map.
        if (! ToolArguments::isObject($params['arguments'] ?? null)) {
            return self::error($id, self::INVALID_PARAMS, 'Invalid params: `arguments` must be an object.');
        }
        $arguments = Payload::object($params['arguments'] ?? null);

        $started = hrtime(true);
        $outcome = match ($tool) {
            'search_tools' => $this->searched($token, $user, $arguments),
            'execute_tools' => $this->execute($request, $token, $user, $arguments),
            default => $this->outcome($token, $user, $tool, $arguments),
        };
        $this->record($request, $token, $tool, $outcome, $started);

        return self::result($id, $outcome->result);
    }

    /**
     * A panel tool, or the refusal of a name the panel has no tool of
     * ({@see McpToolCatalogue::refusal()}).
     *
     * @param  array<string, mixed>  $arguments
     */
    private function outcome(UserApiToken $token, PanelUser $user, string $tool, array $arguments): McpToolOutcome
    {
        try {
            $class = $this->catalogue->classOf($tool) ?? throw $this->catalogue->refusal($tool);

            return $this->runPanelTool($token, $user, $class, $arguments);
        } catch (UserApiRefusal $refusal) {
            return McpToolOutcome::refused($refusal, 0, Payload::nullableString($arguments['name'] ?? null));
        }
    }

    /**
     * A panel tool: the token must name it, then the {@see PanelToolRunner}
     * checks and runs it.
     *
     * @param  class-string<McpTool>  $class
     * @param  array<string, mixed>  $arguments
     *
     * @throws UserApiRefusal
     */
    private function runPanelTool(UserApiToken $token, PanelUser $user, string $class, array $arguments): McpToolOutcome
    {
        $this->access->assertPermitted($token, Payload::string($class::NAME));
        $run = fn (): NativeAnswer => $this->runner->answer($token, $user, $class, $arguments, UserApiKind::MCP);
        $answer = $this->sharesWorkersAcrossServers() ? DownEngines::failFast($run) : $run();

        return McpToolOutcome::json(['status' => $answer->status, 'data' => $answer->data], $answer->status >= 400, $answer->engineId, $answer->project);
    }

    /**
     * `/mcp` has a few workers of its own for every server, so calls to one that
     * is down must not hold up another's. With one server there is no other.
     */
    private function sharesWorkersAcrossServers(): bool
    {
        return count($this->engines->engineIds()) > 1;
    }

    /**
     * `search_tools`: one page of the tools the token reaches.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function searched(UserApiToken $token, PanelUser $user, array $arguments): McpToolOutcome
    {
        try {
            return McpToolOutcome::json($this->search->search($this->searchable($token, $user), $arguments), false, 0, null);
        } catch (UserApiRefusal $refusal) {
            return McpToolOutcome::refused($refusal, 0, null);
        }
    }

    /**
     * `execute_tools`: each call runs in order as a call of its own (checked,
     * sent to its project's server and logged under its own name); the first
     * that fails ends the run. `{ok, results: [{name, content, isError}]}`, as
     * the Engine's own `execute_tools` answers, with one result for every
     * call: a call after the failing one is answered as not run.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function execute(Request $request, UserApiToken $token, PanelUser $user, array $arguments): McpToolOutcome
    {
        /** @var mixed $calls */
        $calls = $arguments['calls'] ?? null;
        if (! is_array($calls) || $calls === [] || ! array_is_list($calls)) {
            return McpToolOutcome::refused(new UserApiRefusal(422, 'Pass the tools to run as `calls`: [{"name": …, "arguments": {…}}].'), 0, null);
        }
        if (count($calls) > McpToolSearch::MAX_CALLS) {
            return McpToolOutcome::refused(new UserApiRefusal(422, 'Pass at most '.McpToolSearch::MAX_CALLS.' calls to execute_tools.'), 0, null);
        }

        $results = [];
        $engineIds = [];
        $projects = [];
        $failure = null;
        foreach ($calls as $index => $call) {
            $position = $index + 1;
            $call = is_array($call) ? $call : null;
            $name = Payload::nullableString($call['name'] ?? null) ?? '';
            if ($failure !== null) {
                $results[] = ['name' => $name, 'content' => [['type' => 'text', 'text' => "Not run: call {$failure['position']} ({$failure['name']}) failed first."]], 'isError' => true];

                continue;
            }
            $started = hrtime(true);
            $outcome = match (true) {
                $call === null => McpToolOutcome::refused(new UserApiRefusal(422, "Call {$position} must be an object: {\"name\": …, \"arguments\": {…}}."), 0, null),
                $name === '' => McpToolOutcome::refused(new UserApiRefusal(422, "Call {$position} names no tool: pass it as `name`".(array_key_exists('tool', $call) ? ', not `tool`.' : '.')), 0, null),
                McpToolSearch::isSearchPair($name) => McpToolOutcome::refused(UserApiRefusal::forbidden("Call {$name} directly, not through execute_tools."), 0, null),
                // The published schema closes a call (`additionalProperties: false`).
                self::unknownMembers($call) !== [] => McpToolOutcome::refused(new UserApiRefusal(422, "A call of execute_tools takes only `name` and `arguments`; {$name} also has `".implode('`, `', self::unknownMembers($call)).'`.'), 0, null),
                ! ToolArguments::isObject($call['arguments'] ?? null) => McpToolOutcome::refused(new UserApiRefusal(422, "The `arguments` of {$name} must be an object."), 0, null),
                default => $this->outcome($token, $user, $name, Payload::object($call['arguments'] ?? null)),
            };
            if ($name !== '') {
                $this->record($request, $token, $name, $outcome, $started);
            }

            $results[] = ['name' => $name, ...self::callResult($outcome)];
            $engineIds[$outcome->engineId] = true;
            $projects[(string) $outcome->project] = true;
            if ($outcome->failed) {
                $failure = ['position' => $position, 'name' => $name === '' ? 'no tool' : $name, 'message' => ($name === '' ? "call {$position}" : $name).': '.($outcome->message ?? 'the call failed.')];
            }
        }

        $engineId = count($engineIds) === 1 ? (int) array_key_first($engineIds) : 0;
        $project = count($projects) === 1 ? (string) array_key_first($projects) : '';
        $answer = McpToolOutcome::json(['ok' => $failure === null, 'results' => $results], $failure !== null, $engineId, $project === '' ? null : $project);

        return new McpToolOutcome($answer->result, $answer->failed, $failure['message'] ?? null, $answer->engineId, $answer->project);
    }

    /**
     * The members of one `calls[]` item other than `name` and `arguments`.
     *
     * @param  array<string, mixed>  $call
     * @return list<string>
     */
    private static function unknownMembers(array $call): array
    {
        return array_values(array_map(strval(...), array_diff(array_keys($call), ['name', 'arguments'])));
    }

    /**
     * One `tools/call` in the activity log, `$started` its {@see hrtime()}.
     */
    private function record(Request $request, UserApiToken $token, string $tool, McpToolOutcome $outcome, int $started): void
    {
        $this->activity->recordMcp($request, $token, $outcome->engineId, $outcome->project, $tool, $outcome->message, $outcome->failed, intdiv(hrtime(true) - $started, 1000000));
    }

    /**
     * One call's tool result, as `tools/call` answers it.
     *
     * @return array<string, mixed>
     */
    private static function callResult(McpToolOutcome $outcome): array
    {
        return Payload::object(json_decode((string) json_encode($outcome->result), true));
    }

    /**
     * @param  array<string, mixed>|stdClass  $result
     */
    private static function result(int|string $id, array|stdClass $result): JsonResponse
    {
        return self::json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private static function error(int|string|null $id, int $code, string $message, int $status = 200): JsonResponse
    {
        return self::json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function unauthenticated(): JsonResponse
    {
        return response()->json(['message' => 'Unauthenticated.'], 401, ['WWW-Authenticate' => 'Bearer']);
    }
}
