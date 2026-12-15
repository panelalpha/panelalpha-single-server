<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use Illuminate\Contracts\Container\Container;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * An Engine operation of the server itself rather than of a project (its
 * system settings, firewall, ModSecurity, IP addresses, vault, metrics…), run
 * on the panel's own Engine with the panel's own token, as an
 * {@see EngineTool} runs a project's: the same arguments, answer and refusals,
 * without a project.
 *
 * The server is the single-user panel's owner's, so only that panel offers
 * these tools: a call is refused anywhere else. A paid edition registers
 * none; its server administrator reaches the same operations in the Admin
 * Area ({@see McpToolCatalogue::ENGINE_REFUSED}).
 *
 * Each has a route of its own under `/api/server/…` ({@see ProjectToolRoutes}),
 * its Engine path with each placeholder named after the argument it fills.
 */
abstract class AccountEngineTool extends EngineTool
{
    public const string SCOPE = self::ACCOUNT;

    public function __construct(EngineResolver $engines, private readonly Container $container)
    {
        parent::__construct($engines);
    }

    protected function target(McpToolCall $call): array
    {
        if (! SingleUserMode::active($this->container)) {
            throw UserApiRefusal::forbidden(McpToolCatalogue::ADMINISTRATOR);
        }

        return [$this->engines()->defaultEngineId(), null];
    }

    /**
     * The definition's input schema: the Engine operation's own arguments, no
     * project.
     *
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array{type: string, properties: array<string, mixed>|\stdClass, required?: list<string>}
     */
    protected static function input(array $properties, array $required): array
    {
        $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass : $properties];
        if ($required !== []) {
            $schema['required'] = array_values(array_unique($required));
        }

        return $schema;
    }
}
