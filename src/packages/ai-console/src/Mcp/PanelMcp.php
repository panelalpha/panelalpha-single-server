<?php

namespace PanelAlpha\AiConsole\Mcp;

use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Primitives\Tool as McpToolPrimitive;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Models\ConsoleToken;
use PanelAlpha\AiConsole\Support\ToolGrants;
use PanelAlpha\ClientArea\Contracts\PanelUser;

/**
 * The panel's own MCP server as the user's own assistant reaches it
 * (`<panel>/mcp`), called in this process with the user's console key
 * ({@see PanelMcpTransport}). The agent gets the tools that key offers: the
 * panel's tools on the user's projects, with the user's privileges.
 */
final class PanelMcp
{
    public function __construct(
        private readonly ConsoleTokens $tokens,
        private readonly ConsoleFiles $files,
        private readonly PanelMcpServer $server,
    ) {}

    public function client(PanelUser $user): Client
    {
        return $this->clientFor($this->tokens->for($user));
    }

    public function clientFor(ConsoleToken $token): Client
    {
        return new Client(new PanelMcpTransport($this->server, url('/mcp'), $token->token));
    }

    /**
     * The user's MCP tools, each wrapped with the console's approval policy
     * and the conversation's grants; images they answer with are kept with the
     * conversation.
     *
     * @return list<ConsoleMcpTool|TaskWaitTool>
     */
    public function tools(Client $client, ?string $conversationId = null): array
    {
        $keepImage = $conversationId === null ? null
            : fn (string $base64, string $mime): ?string => $this->files->storeToolImage($conversationId, $base64, $mime);
        $grants = $conversationId === null ? null : new ToolGrants($conversationId);

        $loaded = array_values($client->tools()
            ->filter(static fn (mixed $tool): bool => $tool instanceof McpToolPrimitive)
            ->all());
        $innerTools = new InnerTools($loaded);

        $tools = array_map(static fn (McpToolPrimitive $tool): ConsoleMcpTool => new ConsoleMcpTool($tool, $keepImage, $grants, $innerTools), $loaded);
        $wait = TaskWaitTool::over($loaded);

        return $wait === null ? $tools : [...$tools, $wait];
    }
}
