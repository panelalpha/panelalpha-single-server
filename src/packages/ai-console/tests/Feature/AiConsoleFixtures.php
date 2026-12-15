<?php

namespace Tests\AiConsole\Feature;

use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Broadcast;
use PanelAlpha\AiConsole\Mcp\PanelMcpServer;
use PanelAlpha\ClientArea\UserApi\McpRouter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The AI Console's test setup: a configured model, the panel's MCP server the
 * console calls, and a broadcaster that records the pushes.
 */
trait AiConsoleFixtures
{
    /** @var list<array{channels: list<string>, event: string, payload: array<string, mixed>}> */
    protected array $broadcasts = [];

    /** @var list<array<string, mixed>> */
    protected array $mcpCalls = [];

    protected function configureConsole(): void
    {
        config([
            'ai-console.provider.driver' => 'openai-compatible',
            'ai-console.provider.url' => 'https://llm.example.com/v1',
            'ai-console.provider.key' => 'sk-test',
            'ai-console.provider.model' => 'test-model',
        ]);
    }

    protected function spyBroadcasts(): void
    {
        $spy = new class($this->broadcasts) implements Broadcaster
        {
            /** @param  list<array<string, mixed>>  $log */
            public function __construct(private array &$log) {}

            public function auth($request)
            {
                return true;
            }

            public function validAuthenticationResponse($request, $result)
            {
                return $result;
            }

            public function broadcast(array $channels, $event, array $payload = [])
            {
                $this->log[] = ['channels' => array_map('strval', $channels), 'event' => $event, 'payload' => $payload];
            }
        };

        Broadcast::extend('ai-console-spy', static fn () => $spy);
        config(['broadcasting.connections.ai-console-spy' => ['driver' => 'ai-console-spy'], 'broadcasting.default' => 'ai-console-spy']);
    }

    /**
     * The console's own events for a conversation (`ai_console.<type>`), by type.
     *
     * @return list<array<string, mixed>>
     */
    protected function consoleEvents(string $conversationId, ?string $type = null): array
    {
        $events = [];
        foreach ($this->broadcasts as $broadcast) {
            if (str_starts_with($broadcast['event'], 'ai_console.') && ($broadcast['payload']['conversation_id'] ?? null) === $conversationId
                && ($type === null || $broadcast['event'] === 'ai_console.'.$type)) {
                $events[] = $broadcast['payload'];
            }
        }

        return $events;
    }

    /**
     * laravel/ai's stream events of a turn, as `BroadcastAgent` sent them (named by their type).
     *
     * @return list<string>
     */
    protected function streamEventNames(string $invocationId): array
    {
        $names = [];
        foreach ($this->broadcasts as $broadcast) {
            if (! str_starts_with($broadcast['event'], 'ai_console.') && ($broadcast['payload']['invocation_id'] ?? null) === $invocationId) {
                $names[] = $broadcast['event'];
            }
        }

        return $names;
    }

    /**
     * The panel's MCP server as the console reaches it ({@see PanelMcpServer}):
     * it answers the handshake, the tool list and the calls, and records each
     * message with the bearer it came with. The console's key is minted for
     * real (`McpTokenService::mint`).
     *
     * @param  list<array<string, mixed>>  $tools
     * @param  array<string, string>  $results  tool name => the text a `tools/call` answers
     */
    protected function fakePanelMcp(array $tools = [], array $results = []): void
    {
        $answer = function (HttpRequest $request) use ($tools, $results): Response {
            $call = json_decode($request->getContent(), true);
            $call = is_array($call) ? $call : [];
            $this->mcpCalls[] = $call + ['authorization' => $request->headers->get('Authorization')];
            $method = $call['method'] ?? null;
            $id = $call['id'] ?? null;

            if ($id === null) {
                return new Response('', 202);
            }

            // As `McpRouter::handle()` answers: JSON-RPC 2.0, one message per request.
            return new JsonResponse(match ($method) {
                'initialize' => ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                    'protocolVersion' => $call['params']['protocolVersion'] ?? McpRouter::PROTOCOL_VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => McpRouter::SERVER_NAME, 'version' => '1.0.0'],
                    'instructions' => 'Manages your hosting projects.',
                ]],
                'tools/list' => ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $tools]],
                'tools/call' => ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                    'content' => [['type' => 'text', 'text' => $results[$call['params']['name'] ?? ''] ?? 'ok']],
                    'isError' => false,
                ]],
                default => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']],
            });
        };

        $this->app->instance(PanelMcpServer::class, new class($answer) extends PanelMcpServer
        {
            /** @param  \Closure(HttpRequest): Response  $answer */
            public function __construct(private readonly \Closure $answer) {}

            public function handle(HttpRequest $request): Response
            {
                return ($this->answer)($request);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function mcpTool(string $name, bool $destructive = false): array
    {
        return [
            'name' => $name,
            'description' => 'Tool '.$name,
            'inputSchema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            'annotations' => $destructive ? ['destructiveHint' => true] : ['readOnlyHint' => true],
        ];
    }
}
