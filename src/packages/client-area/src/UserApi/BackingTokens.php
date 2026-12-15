<?php

namespace PanelAlpha\ClientArea\UserApi;

use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\UserEngineToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\ApiTokensApi;
use PanelAlpha\EngineClient\Api\McpApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Throwable;

/**
 * The Engine tokens the panel once minted behind a user's API token
 * ({@see UserEngineToken}), one per user, Engine and kind. No call uses them
 * any more: every MCP tool and every REST operation of the user API is the
 * panel's own and runs with the panel's Engine token. They are retired
 * ({@see retire()}) from their Engines and the panel, and none is minted.
 */
final class BackingTokens
{
    public function __construct(private readonly EngineResolver $engines) {}

    /**
     * Delete every backing token from its Engine and the panel. A token
     * already gone from its Engine, or on an Engine the panel no longer knows,
     * is only forgotten; one its Engine cannot delete now is tried again on
     * the next run (hourly, until none is left).
     *
     * @return int the tokens retired
     */
    public function retire(): int
    {
        $known = $this->engines->engineIds();
        $retired = 0;
        foreach (UserEngineToken::query()->orderBy('id')->get() as $row) {
            try {
                if (in_array($row->engine_id, $known, true)) {
                    $this->deleteOnEngine($row);
                }
            } catch (Throwable $e) {
                report($e);

                continue;
            }
            $row->delete();
            $retired++;
        }

        return $retired;
    }

    /**
     * Delete every backing token of the user from its Engine and the panel
     * (the user is archived or deleted). A token already gone from its Engine
     * is only forgotten.
     *
     * @throws EngineException when an Engine cannot delete a token
     */
    public function deleteAllOf(PanelUser $user): void
    {
        foreach (UserEngineToken::query()->where('user_id', Payload::int($user->getAuthIdentifier()) ?? 0)->get() as $row) {
            $this->deleteOnEngine($row);
            $row->delete();
        }
    }

    /**
     * @throws EngineException
     */
    private function deleteOnEngine(UserEngineToken $row): void
    {
        $engine = $this->engines->forEngine($row->engine_id);

        try {
            if ($row->kind === UserApiKind::MCP) {
                (new McpApi($engine))->deleteToken($row->engine_token_id);
            } else {
                (new ApiTokensApi($engine))->deleteToken($row->engine_token_id);
            }
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                throw $e;
            }
        }
    }
}
