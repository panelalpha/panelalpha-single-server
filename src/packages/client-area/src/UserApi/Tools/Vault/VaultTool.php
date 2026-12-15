<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Vault;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Api\VaultApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * A tool on one project's entries in its Engine's secret vault, under the
 * Engine tool's name. The Engine's vault is one per server and knows no
 * panel user, so every vault tool takes the project as `name` and reaches
 * only the entries the Engine says belong to it: `scope: project` and
 * `project` the project's username. A global entry, one no project has
 * claimed yet, or one of another project is the same "unknown" as none at
 * all, so a key never learns what other customers keep on the server.
 *
 * A secret never passes through the panel: the customer pastes it into the
 * Engine's own form (the one-hour `url` vault_secret_create answers), and the
 * Engine never answers it back. The panel logs only the tool and the project
 * ({@see \PanelAlpha\ClientArea\UserApi\UserApiActivity}), never an argument
 * or an answer.
 *
 * The vault is the project owner's: its entries are the credentials the
 * project's source, settings and integrations are deployed with, an area
 * {@see \PanelAlpha\ClientArea\UserApi\ApiPrivilegeMap} gives to no share.
 */
abstract class VaultTool extends McpTool
{
    public const string TOOLSET = 'secretvault';

    public const string UNKNOWN = 'This project has no vault entry by that reference.';

    /** What a reference looks like: `vault:` and the Engine's random key. */
    private const string REF = '/^vault:[A-Za-z0-9_-]{1,128}$/D';

    public function __construct(private readonly EngineResolver $engines) {}

    /**
     * The `ref` argument every tool on one entry takes.
     *
     * @return array{type: string, maxLength: int, description: string}
     */
    protected static function refArgument(): array
    {
        return ['type' => 'string', 'maxLength' => 134, 'description' => 'The entry\'s reference, `vault:<key>`, as vault_secret_create or vault_secret_list answers it.'];
    }

    /**
     * The project the router resolved for this project tool.
     */
    protected static function project(McpToolCall $call): Application
    {
        return $call->project ?? throw new \LogicException(static::NAME.' is a project tool and runs only with its project.');
    }

    protected function vault(Application $project): VaultApi
    {
        return new VaultApi($this->engines->forEngine($project->engine_id));
    }

    /**
     * Whether an Engine vault row belongs to the project.
     *
     * @param  array<string, mixed>  $entry
     */
    protected static function belongs(array $entry, Application $project): bool
    {
        return Payload::nullableString($entry['scope'] ?? null) === 'project'
            && Payload::nullableString($entry['project'] ?? null) === (string) $project->engine_username;
    }

    /**
     * The project's entry the call's `ref` names.
     *
     * @return array<string, mixed>
     *
     * @throws UserApiRefusal
     */
    protected function entry(McpToolCall $call, Application $project): array
    {
        $ref = Payload::nullableString($call->arguments['ref'] ?? null) ?? '';
        if (preg_match(self::REF, $ref) !== 1) {
            throw new UserApiRefusal(422, 'Pass the entry\'s reference as `ref`, `vault:<key>`.');
        }

        try {
            $entry = $this->engine(fn (): array => $this->vault($project)->secret($ref));
        } catch (UserApiRefusal $refusal) {
            throw $refusal->status === 404 ? UserApiRefusal::notFound(self::UNKNOWN) : $refusal;
        }

        if (! self::belongs($entry, $project)) {
            throw UserApiRefusal::notFound(self::UNKNOWN);
        }

        return $entry;
    }

    /**
     * Run an Engine vault call; its 4xx is the tool's refusal with the
     * Engine's message, as an Engine tool's is.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     *
     * @throws UserApiRefusal
     */
    protected function engine(callable $call): mixed
    {
        try {
            return $call();
        } catch (EngineValidationException $e) {
            throw new UserApiRefusal(422, EngineErrors::message($e));
        } catch (EngineRequestException $e) {
            if ($e->engineStatus >= 400 && $e->engineStatus < 500) {
                throw UserApiRefusal::fromEngine($e);
            }

            throw $e;
        }
    }
}
