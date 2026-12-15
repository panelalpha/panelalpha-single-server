<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Mcp;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Api\McpApi;
use PanelAlpha\ClientArea\Access\FreeEditionAccounts;
use PanelAlpha\ClientArea\ApiActivity\McpActivityRecorder;
use PanelAlpha\ClientArea\Contracts\McpAvailability;
use PanelAlpha\ClientArea\Http\EngineStream;
use PanelAlpha\ClientArea\Mcp\McpGate;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\McpRouter;
use PanelAlpha\ClientArea\UserApi\UserApiFirewall;
use PanelAlpha\ClientArea\UserApi\UserApiRegistrar;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Connect AI's MCP server (`<panel>/mcp`): each request is streamed to the
 * Engine's own MCP server (`McpApi::mcpUrl()`) with the client's Engine token.
 *
 * Only a token the panel minted for an existing user is forwarded (`McpGate`),
 * to the Engine that holds it; anything else is a 401 with
 * `WWW-Authenticate: Bearer` and no Engine call. While MCP is turned off
 * ({@see McpAvailability}), or the admin's switch or IP allowlists refuse the
 * token ({@see UserApiFirewall}), every request is a 403 JSON-RPC error.
 *
 * A user MCP key (`<id>|<secret>`) and an OAuth connection's key are not
 * proxied: the {@see McpRouter} answers them across the user's servers.
 *
 * Each `tools/call` is logged ({@see McpActivityRecorder}) once the answer has
 * streamed. The body is never buffered, so a streamed chunk reaches the client
 * before the Engine finishes.
 *
 * Engine: `core/app/Mcp/Servers/EngineServer.php:61` (`class EngineServer extends
 * Server`, registered as the `/mcp` server by `core/routes/mcp.php:11`) and
 * `core/app/Http/Controllers/McpTokenController.php:64` (`/mcp/check`).
 */
final class McpProxyController extends Controller
{
    /** Request headers an MCP client sends and the Engine needs upstream. */
    private const FORWARD_REQUEST_HEADERS = [
        'Content-Type',
        'Accept',
        'Mcp-Session-Id',
        'MCP-Protocol-Version',
        'Last-Event-ID',
    ];

    /** Response headers the MCP transport needs back (SSE content type, session id). */
    private const FORWARD_RESPONSE_HEADERS = [
        'Content-Type',
        'Mcp-Session-Id',
        'Cache-Control',
    ];

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly McpGate $gate,
        private readonly McpAvailability $availability,
        private readonly McpActivityRecorder $activity,
        private readonly UserApiFirewall $firewall,
        private readonly Container $container,
    ) {}

    /** `POST /mcp` – JSON-RPC over the Streamable HTTP transport. */
    public function handle(Request $request): Response
    {
        return $this->userRouter($request)?->handle($request) ?? $this->forward($request, 'POST');
    }

    /** `GET /mcp/check` – validate the calling MCP bearer token. */
    public function check(Request $request): Response
    {
        return $this->userRouter($request)?->check($request) ?? $this->forward($request, 'GET', '/check');
    }

    /**
     * The router for a user MCP token or an OAuth connection while MCP is
     * on; resolved only then, so a Connect AI request never builds it.
     */
    private function userRouter(Request $request): ?McpRouter
    {
        if (! $this->availability->enabled()) {
            return null;
        }
        $oauth = McpRouter::oauthToken($request) !== null;
        if (! $oauth && (! UserApiRegistrar::mounted() || UserApiTokens::keyOf($request->bearerToken()) === null)) {
            return null;
        }

        return $this->container->make(McpRouter::class);
    }

    private function forward(Request $request, string $method, string $suffix = ''): Response
    {
        if (! $this->availability->enabled()) {
            return McpTurnedOff::response(request: $request);
        }

        // The Engine that holds the bearer's token: Community and
        // Pro have one; in Multi each token lives on its user's token Engine.
        $token = $this->gate->tokenFor($request->bearerToken());
        if ($token === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }
        $refusal = $this->firewall->connectAi($request, $token, Payload::nullableString($request->attributes->get(McpActivityRecorder::OAUTH_CLIENT)));
        if ($refusal !== null) {
            return McpTurnedOff::response($refusal, $request);
        }
        // A Connect AI token goes straight to the Engine, past the routes' own
        // check of an account a paid edition left behind.
        $inactive = $this->container->make(FreeEditionAccounts::class)->refusal($token->user_id);
        if ($inactive !== null) {
            return McpTurnedOff::response($inactive, $request);
        }

        $calls = $method === 'POST' ? McpActivityRecorder::toolCalls($request) : [];
        $started = hrtime(true);
        $response = $this->api($token->engine_id)->proxyMcp($method, Payload::string($request->bearerToken()), [
            'body' => $request->getContent(),
            'headers' => $this->requestHeaders($request),
        ], $suffix);

        $headers = EngineStream::headers($response, self::FORWARD_RESPONSE_HEADERS);

        // Read the Engine's Guzzle stream lazily and echo each chunk, so the
        // response is passed through rather than held back until the Engine
        // closes.
        $body = $response->toPsrResponse()->getBody();
        $status = $response->status();
        $record = $calls === [] ? null : function (string $answer) use ($request, $token, $calls, $status, $headers, $started): void {
            $this->activity->record($request, $token, $calls, $status, $headers['Content-Type'] ?? '', $answer, intdiv(hrtime(true) - $started, 1000000));
        };

        return response()->stream(static function () use ($body, $record): void {
            $answer = '';
            try {
                while (! $body->eof()) {
                    $chunk = $body->read(8192);
                    if ($chunk === '') {
                        continue;
                    }

                    if ($record !== null && strlen($answer) < McpActivityRecorder::INSPECTED_BYTES) {
                        $answer .= substr($chunk, 0, McpActivityRecorder::INSPECTED_BYTES - strlen($answer));
                    }
                    echo $chunk;
                    // PHP-FPM buffers the script output (`output_buffering = 4096`
                    // in the image), so `flush()` alone still holds an SSE frame
                    // until the whole stream ends. Flush the output buffer first.
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                }
            } catch (GuzzleException|\RuntimeException $e) {
                // The status and `text/event-stream` are already on the wire, so a
                // mid-stream Engine read timeout or a dropped connection must end
                // the stream - never append an error page to the SSE body.
                report($e);
            } finally {
                if ($record !== null) {
                    $record($answer);
                }
            }
        }, $status, $headers);
    }

    /**
     * @return array<string, string>
     */
    private function requestHeaders(Request $request): array
    {
        $headers = [];
        foreach (self::FORWARD_REQUEST_HEADERS as $name) {
            $value = $request->header($name);
            if (is_string($value) && $value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /**
     * The `engine-mcp-url` override names the panel's own Engine's MCP server;
     * another Engine's is derived from its own API URL.
     */
    private function api(int $engineId): McpApi
    {
        $override = $engineId === $this->engines->defaultEngineId() ? Payload::nullableString(config('client-area.mcp_url')) : null;

        return new McpApi($this->engines->forEngine($engineId), $override);
    }
}
