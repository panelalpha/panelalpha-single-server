<?php

namespace PanelAlpha\AiConsole\Mcp;

use Illuminate\Http\Request;
use Laravel\Mcp\Client\Contracts\Transport;
use Laravel\Mcp\Client\Contracts\UsesProtocol;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Laravel\Mcp\Client\Exceptions\TransportException;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Enums\RequestHeader;
use Laravel\Mcp\Exceptions\ClientException;
use SensitiveParameter;

/**
 * laravel/mcp's client transport to the panel's own MCP server, in this
 * process ({@see PanelMcpServer}): each message is a `POST <panel>/mcp` with
 * the console's MCP key as its bearer, answered as JSON. A key the panel
 * refuses (revoked, expired, deleted in Connect AI) is an
 * {@see AuthorizationRequiredException}, as over HTTP.
 */
final class PanelMcpTransport implements Transport, UsesProtocol
{
    /** @var list<string> */
    private array $queue = [];

    private ?ProtocolVersion $protocolVersion = null;

    public function __construct(
        private readonly PanelMcpServer $server,
        private readonly string $url,
        #[SensitiveParameter] private readonly string $key,
    ) {}

    public function connect(): void
    {
        $this->queue = [];
    }

    public function disconnect(): void
    {
        $this->queue = [];
    }

    public function setTimeoutSeconds(float $seconds): void
    {
        // In this process: the tools' own calls keep their timeouts.
    }

    public function useProtocol(ProtocolVersion $protocolVersion): void
    {
        $this->protocolVersion = $protocolVersion;
    }

    /**
     * @return array<string, mixed>
     */
    public function recipe(): array
    {
        // The key's digest, never the key: laravel/mcp keys its response cache by the recipe.
        return ['driver' => 'panel', 'url' => $this->url, 'key' => hash('sha256', $this->key)];
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function send(string $message, array $headers = []): void
    {
        $server = [
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->key,
        ];
        if ($this->protocolVersion !== null) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', RequestHeader::PROTOCOL_VERSION->value))] = $this->protocolVersion->value;
        }
        $request = Request::create($this->url, 'POST', [], [], [], $server, $message);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $response = $this->server->handle($request);
        $status = $response->getStatusCode();
        $content = trim((string) $response->getContent());

        if ($status === 401 || $status === 403) {
            throw new AuthorizationRequiredException("The panel refused the AI Console's MCP key (HTTP {$status}).");
        }
        if ($status >= 400) {
            $body = json_decode($content, true);
            if (is_array($body) && ($body['jsonrpc'] ?? null) === '2.0' && is_array($body['error'] ?? null)) {
                $this->queue[] = $content;

                return;
            }

            throw new TransportException("The panel's MCP server answered HTTP {$status}.");
        }
        if ($status === 202 || $content === '') {
            return;
        }

        $this->queue[] = $content;
    }

    public function receive(): string
    {
        $message = array_shift($this->queue);
        if ($message === null) {
            throw new ClientException('No message available from the panel MCP transport.');
        }

        return $message;
    }
}
