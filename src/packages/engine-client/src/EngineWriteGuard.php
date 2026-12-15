<?php

namespace PanelAlpha\EngineClient;

use Closure;
use PanelAlpha\EngineClient\Exceptions\EngineWriteRefusedException;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * The read-only switch of every Engine client: while it is on, a request that
 * would change an Engine is refused before it is sent
 * ({@see EngineWriteRefusedException}), and every read goes through.
 * {@see EngineClient} asks it before each call, the panel's own and the
 * pass-throughs alike, so no caller has to remember it.
 *
 * The host decides when it is on by binding an instance with its own check
 * (a panel in demo mode); unbound, the container makes one that never refuses.
 * The client reads no panel setting itself.
 *
 * A request changes the Engine unless it is a GET or HEAD, or one of the few
 * POSTs that only answer a question ({@see READ_POSTS}, and a certificate
 * request with `dry_run`). A token for a one-click login (WordPress, phpMyAdmin,
 * an app's admin) is a POST and so a change: it is refused like any other.
 */
final class EngineWriteGuard
{
    /**
     * The POSTs that change nothing on the Engine, as path patterns: a git
     * source's inspection and its branches, a Lighthouse report, a backup
     * storage's connection test and a WordPress import source's test.
     *
     * @var list<string>
     */
    public const array READ_POSTS = [
        '#^source/inspect$#',
        '#^source/refs$#',
        '#^lighthouse/generate-report$#',
        '#^backup-containers/[^/]+/test$#',
        '#^wordpress/migrations/test$#',
    ];

    /** A certificate request that with `dry_run` only answers its plan. */
    private const string CERTIFICATE_REQUEST = '#^projects/[^/]+/domains/[^/]+/request-ssl-cert$#';

    /**
     * The Engine MCP server's JSON-RPC methods that change nothing: the
     * handshake, the listings and their notifications. A `tools/call` can do
     * anything, and the client cannot tell from the request which.
     *
     * @var list<string>
     */
    public const array MCP_READ_METHODS = [
        'initialize',
        'ping',
        'tools/list',
        'prompts/list',
        'prompts/get',
        'resources/list',
        'resources/read',
        'resources/templates/list',
        'completion/complete',
    ];

    /**
     * @param  (Closure(): bool)|null  $readOnly  whether the Engines may only be read now
     */
    public function __construct(private readonly ?Closure $readOnly = null) {}

    public function isReadOnly(): bool
    {
        return $this->readOnly !== null && ($this->readOnly)() === true;
    }

    /**
     * Refuse a request that would change the Engine while the switch is on.
     *
     * @param  array<string, mixed>  $body  the JSON body, when it has one
     *
     * @throws EngineWriteRefusedException
     */
    public function check(string $method, string $path, array $body = []): void
    {
        if ($this->isReadOnly() && self::changes($method, $path, $body)) {
            throw EngineWriteRefusedException::for($method, $path);
        }
    }

    /**
     * Refuse one request to an Engine MCP server while the switch is on: every
     * JSON-RPC message in it must be a read ({@see MCP_READ_METHODS}) or a
     * notification; a body that is not JSON-RPC is refused.
     *
     * @throws EngineWriteRefusedException
     */
    public function checkMcp(string $method, string $url, mixed $body): void
    {
        if (! $this->isReadOnly() || in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            return;
        }

        $methods = self::rpcMethods(is_string($body) ? json_decode($body, true) : null);
        if ($methods === []) {
            throw EngineWriteRefusedException::for($method, $url);
        }
        foreach ($methods as $rpc) {
            if ($rpc === null || (! in_array($rpc, self::MCP_READ_METHODS, true) && ! str_starts_with($rpc, 'notifications/'))) {
                throw EngineWriteRefusedException::for($method, $url);
            }
        }
    }

    /**
     * The JSON-RPC method of each message in a decoded body (one message or a
     * batch), null for one that names none.
     *
     * @return list<?string>
     */
    private static function rpcMethods(mixed $decoded): array
    {
        $messages = is_array($decoded) && array_is_list($decoded) ? $decoded : [$decoded];

        return array_map(
            static fn (mixed $message): ?string => is_array($message) ? Payload::nullableString($message['method'] ?? null) : null,
            $messages,
        );
    }

    /**
     * Whether a request changes the Engine.
     *
     * @param  array<string, mixed>  $body
     */
    public static function changes(string $method, string $path, array $body = []): bool
    {
        $method = strtoupper($method);
        if (in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }
        if ($method !== 'POST') {
            return true;
        }

        $route = trim(explode('?', $path, 2)[0], '/');
        foreach (self::READ_POSTS as $pattern) {
            if (preg_match($pattern, $route) === 1) {
                return false;
            }
        }

        return ! (preg_match(self::CERTIFICATE_REQUEST, $route) === 1 && ($body['dry_run'] ?? null) === true);
    }
}
