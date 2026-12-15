<?php

namespace PanelAlpha\ClientArea\Mcp;

use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\BackingTokens;
use PanelAlpha\ClientArea\UserApi\McpToolSearch;
use PanelAlpha\ClientArea\UserApi\UserApiCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PanelAlpha\EngineClient\Api\McpApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineHealth;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Connect AI tokens per user. A token made now is a user MCP key
 * ({@see UserApiToken}): the panel's own, run on its MCP server and checked
 * like any key ({@see mint()}). The user's keys are listed here too, those an
 * OAuth approval made included, without an `engine_id`; a call that names no
 * Engine is about a key.
 *
 * A token made before is an Engine MCP token: the Engine minted it for its
 * root admin and the panel recorded which user owns it (`McpToken`). Those
 * keep working, passed on to their Engine, and are listed, revoked and deleted
 * with their `engine_id`. A token without a row is not a Connect AI token.
 *
 * The response bodies keep the Engine's token objects' shape (the CA
 * reads them like the Engine's: `McpTokensSection.vue:231`,
 * `McpTokenCreateModal.vue:144`). The plain-text token in the create answer is
 * handed to the user once and never stored or logged (only its SHA-256
 * digest).
 *
 * Multi: an Engine token reaches one Engine. The list reads every Engine
 * the user has a recorded token on and names each token's Engine
 * (`engine_id`); an Engine token is found by its Engine and its id there
 * ({@see find()}): the Engines number their tokens apart, so the id alone may
 * be another Engine's token of the same user.
 */
final class McpTokenService
{
    /** Name prefix of the panel's own Engine API token (`system:api-access`). */
    public const PANEL_TOKEN_PREFIX = 'api-access:';

    public const string ENGINE_TOKEN_PROJECTS = 'This token was made before tokens could be limited to some projects, so its projects cannot be changed. Make a new token with the projects you want, then delete this one.';

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly McpProjectScope $scope,
        private readonly EngineHealth $health,
        private readonly UserApiTokens $userTokens,
        private readonly BackingTokens $backing,
        private readonly Container $container,
    ) {}

    /**
     * Make a Connect AI token: a user MCP key of the user, limited to those of
     * the user's projects (null: every one, new ones included) and to those
     * MCP tools (null: every tool a key reaches, new ones included), expiring
     * after `$expiresIn` (`90d`; null: never). Every name in `$commands` must
     * be a tool a key reaches ({@see UserApiCatalogue::mcp()}).
     *
     * @param  list<string>|null  $projects
     * @param  list<string>|null  $commands
     * @return array<string, mixed> the token as Connect AI lists it, `plain_text_token` included
     *
     * @throws ValidationException when no tool goes by one of the names, or the user holds the most keys
     */
    public function mint(PanelUser $user, string $name, ?array $projects = null, ?array $commands = null, ?string $expiresIn = null): array
    {
        $this->assertKeyTools($user, $commands);
        $made = $this->userTokens->create($user, UserApiKind::MCP, $name, $commands, $expiresIn, $projects);
        $key = UserApiToken::query()->whereKey($made['id'])->firstOrFail();

        return [...self::presentKey($key), 'plain_text_token' => $made['plain_text_token']];
    }

    /**
     * The user's tokens: the Engine MCP tokens first, in the Engine's order
     * (Engine by Engine in Multi), each the Engine's token object with the
     * Engine it is on (`engine_id`), then the user's MCP keys
     * ({@see presentKey()}). The Engine list is read once per Engine, and not
     * at all for a user with no Engine token; a row whose Engine token no
     * longer exists is soft-deleted (its calls stay in the user's activity
     * log).
     *
     * Multi: every Engine the user has live tokens on, and the
     * token Engine. With more than one, an Engine whose breaker is open or whose
     * list fails is left out (its rows are kept); only when none answers is the
     * first failure raised.
     *
     * @return list<array<string, mixed>>
     */
    public function tokensOf(PanelUser $user): array
    {
        return [...$this->engineTokensOf($user), ...array_map(self::presentKey(...), $this->keysOf($user))];
    }

    /**
     * The user's Engine MCP tokens; no Engine is asked when the user has none.
     *
     * @return list<array<string, mixed>>
     */
    private function engineTokensOf(PanelUser $user): array
    {
        if (! McpToken::query()->where('user_id', $user->getAuthIdentifier())->exists()) {
            return [];
        }

        $engineIds = $this->tokenEngines($user);
        if (count($engineIds) === 1) {
            return $this->tokensOn($user, $engineIds[0]);
        }

        $tokens = [];
        $failure = null;
        $answered = false;
        foreach ($engineIds as $engineId) {
            if ($this->health->isDown($engineId)) {
                $failure ??= new EngineUnavailableException("Engine #{$engineId} is down; its Connect AI tokens are left out.");
                continue;
            }

            try {
                $tokens = [...$tokens, ...$this->tokensOn($user, $engineId)];
                $answered = true;
            } catch (EngineException $e) {
                report($e);
                $failure ??= $e;
            }
        }

        if (! $answered && $failure !== null) {
            throw $failure;
        }

        return $tokens;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tokensOn(PanelUser $user, int $engineId): array
    {
        $tokens = $this->api($engineId)->tokens();

        $existing = [];
        foreach ($tokens as $token) {
            $id = Payload::int($token['id'] ?? null);
            if ($id !== null) {
                $existing[] = $id;
            }
        }

        $this->owned($user, $engineId)->whereNotIn('engine_token_id', $existing)->delete();

        $owned = array_map(
            static fn (mixed $id): ?int => Payload::int($id),
            $this->owned($user, $engineId)->pluck('engine_token_id')->all(),
        );

        return array_values(array_map(
            static fn (array $token): array => [...$token, 'engine_id' => $engineId],
            array_filter($tokens, static fn (array $token): bool => in_array(Payload::int($token['id'] ?? null), $owned, true)),
        ));
    }

    /**
     * The Engines whose tokens the user's list shows: every known Engine the
     * user has a recorded token on, in id order.
     *
     * @return list<int>
     */
    private function tokenEngines(PanelUser $user): array
    {
        $known = $this->engines->engineIds();
        $engineIds = [];
        foreach (McpToken::query()->where('user_id', $user->getAuthIdentifier())->distinct()->pluck('engine_id') as $engineId) {
            $engineId = Payload::int($engineId);
            if ($engineId !== null && in_array($engineId, $known, true)) {
                $engineIds[] = $engineId;
            }
        }
        $engineIds = array_values(array_unique($engineIds));
        sort($engineIds);

        return $engineIds;
    }

    /**
     * Replace the MCP tools a token of the user may call, each one a tool the
     * token's Engine offers; null: every tool. `$engineId` names the token's
     * Engine ({@see find()}).
     *
     * @param  list<string>|null  $commands
     * @return array<string, mixed> the Engine's token object, with its `engine_id`
     *
     * @throws ValidationException when the Engine offers no tool by one of the names
     */
    public function updateCommands(PanelUser $user, int $tokenId, ?array $commands, ?int $engineId = null): array
    {
        $key = $engineId === null ? $this->keyOf($user, $tokenId) : null;
        if ($key !== null) {
            $this->assertKeyTools($user, $commands);
            $this->userTokens->updatePermissions($user, $key->id, $commands);

            return self::presentKey($key->refresh());
        }

        $row = $this->find($user, $tokenId, $engineId);
        $api = $this->api($row->engine_id);
        self::assertOffered($api, $commands);

        return [...$api->setTokenCommands($tokenId, $commands), 'engine_id' => $row->engine_id];
    }

    /**
     * Change the projects a token of the user reaches (null: every one, new
     * ones included), with the rules of {@see mint()}: the projects are
     * checked by the request, and a key limited to some projects reaches no
     * server tool ({@see UserApiTokens::updateProjects()}). An Engine MCP
     * token made before keeps the reach the scope sync gives it: its Engine
     * holds the scope, and a choice of projects on another server would leave
     * it reaching nothing.
     *
     * @param  list<string>|null  $projects  Engine usernames
     * @return array<string, mixed> the token as Connect AI lists it
     *
     * @throws ValidationException for an Engine MCP token or a key an OAuth client's approval made
     */
    public function updateProjects(PanelUser $user, int $tokenId, ?array $projects, ?int $engineId = null): array
    {
        $key = $engineId === null ? $this->keyOf($user, $tokenId) : null;
        if ($key !== null) {
            $this->userTokens->updateProjects($user, $key->id, $projects);

            return self::presentKey($key->refresh());
        }

        // A token the user does not own is a 404, as for the other changes.
        $this->find($user, $tokenId, $engineId);

        throw ValidationException::withMessages(['projects' => [self::ENGINE_TOKEN_PROJECTS]]);
    }

    /**
     * An Engine that cannot limit a token's tools lists none; minting then
     * refuses the limit itself.
     *
     * @param  list<string>|null  $commands
     *
     * @throws ValidationException when the Engine offers no tool by one of the names
     */
    private static function assertOffered(McpApi $api, ?array $commands): void
    {
        if ($commands === null) {
            return;
        }

        $catalogue = $api->commandCatalogue();
        if ($catalogue === null) {
            return;
        }

        $unknown = array_values(array_unique(array_diff($commands, Payload::strings(array_column($catalogue, 'name')))));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['commands' => [
                'The server offers no such MCP tool: '.implode(', ', array_slice($unknown, 0, 10)).(count($unknown) > 10 ? ', …' : '').'.',
            ]]);
        }
    }

    /**
     * `$engineId` names the token's Engine ({@see find()}).
     *
     * @return array<string, mixed> the Engine's revoked token object, with its `engine_id`
     */
    public function revoke(PanelUser $user, int $tokenId, ?int $engineId = null): array
    {
        $key = $engineId === null ? $this->keyOf($user, $tokenId) : null;
        if ($key !== null) {
            $this->userTokens->revoke($user, $key->id);

            return self::presentKey($key->refresh());
        }

        // A token the user does not own is a 404 before any Engine call; the
        // token's own Engine answers.
        $row = $this->find($user, $tokenId, $engineId);

        return [...$this->api($row->engine_id)->revokeToken($tokenId), 'engine_id' => $row->engine_id];
    }

    /**
     * `$engineId` names the token's Engine ({@see find()}).
     *
     * @return array<string, mixed> the Engine's `{id}`
     */
    public function delete(PanelUser $user, int $tokenId, ?int $engineId = null): array
    {
        $key = $engineId === null ? $this->keyOf($user, $tokenId) : null;
        if ($key !== null) {
            return $this->userTokens->delete($user, $key->id);
        }

        // A token the user does not own is a 404 before any Engine call; the
        // token's own Engine answers.
        $row = $this->find($user, $tokenId, $engineId);

        $deleted = $this->api($row->engine_id)->deleteToken($tokenId);
        // Soft delete: the Engine keeps the deleted token's id on its calls,
        // so the user's activity log still shows them.
        $row->delete();

        return $deleted;
    }

    /**
     * Revoke every token the user owns, on every Engine – for a user who may no
     * longer reach any project (the Admin Area's archive). Revoking, not only
     * narrowing the scope to no project (which the Engine accepts):
     * an archived user's assistant must stop working at all. The rows stay, so
     * {@see deleteAllOf()} finds them; a token already gone from the Engine is
     * skipped. The user's own API tokens are revoked too, and any backing
     * Engine token left of them deleted.
     *
     * @throws EngineException when an Engine cannot revoke a token
     */
    public function revokeAllOf(PanelUser $user): void
    {
        $this->userTokens->revokeAllOf($user);
        $this->backing->deleteAllOf($user);

        foreach (McpToken::query()->where('user_id', $user->getAuthIdentifier())->get() as $row) {
            try {
                $this->api($row->engine_id)->revokeToken($row->engine_token_id);
            } catch (EngineRequestException $e) {
                if ($e->engineStatus !== 404) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Delete every token the user owns from its Engine and the panel, before
     * the user row goes (the rows would cascade, the Engine tokens would not):
     * the Connect AI tokens, the user's own API tokens and the backing Engine
     * tokens behind them.
     *
     * @throws EngineException when an Engine cannot delete a token
     */
    public function deleteAllOf(PanelUser $user): void
    {
        $this->backing->deleteAllOf($user);
        $this->userTokens->deleteAllOf($user);

        foreach (McpToken::query()->where('user_id', $user->getAuthIdentifier())->get() as $row) {
            try {
                $this->api($row->engine_id)->deleteToken($row->engine_token_id);
            } catch (EngineRequestException $e) {
                if ($e->engineStatus !== 404) {
                    throw $e;
                }
            }
            // The user row goes next: nothing is left to show the calls to.
            $row->forceDelete();
        }
    }

    /**
     * Adopt an Engine MCP token minted before tokens were per user: rescope it
     * to the user's projects, then record the ownership. Never automatic – an
     * unowned token may be the Engine operator's own server-wide token, and
     * rescoping it would break that assistant – so only the operator's command
     * calls this.
     *
     * The scope is pushed first: a recorded but still unscoped token would pass
     * the `/mcp` gatekeeper with every project in reach. If the Engine refuses the
     * scope, nothing is recorded.
     *
     * The token is on `$engineId` (default: the default Engine; Multi names
     * the Engine).
     *
     * @return array<string, mixed> the Engine's rescoped token object
     *
     * @throws McpTokenAdoptionRefused
     * @throws EngineException when the Engine cannot be read or refuses the scope
     * @throws EngineValidationException when the Engine refuses the scope (a project it no longer has)
     */
    public function adopt(PanelUser $user, int $tokenId, ?int $engineId = null): array
    {
        $engineId ??= $this->engines->defaultEngineId();

        if (McpToken::query()->where('engine_id', $engineId)->where('engine_token_id', $tokenId)->exists()) {
            throw new McpTokenAdoptionRefused("Engine MCP token {$tokenId} is already a Connect AI token.");
        }

        $api = $this->api($engineId);
        $token = null;
        foreach ($api->tokens() as $candidate) {
            if (Payload::int($candidate['id'] ?? null) === $tokenId) {
                $token = $candidate;
                break;
            }
        }
        if ($token === null) {
            throw new McpTokenAdoptionRefused("Engine MCP token {$tokenId} does not exist.");
        }

        // The panel's own Engine API token is never a Connect AI token.
        $name = Payload::string($token['name'] ?? '');
        if (str_starts_with($name, self::PANEL_TOKEN_PREFIX)) {
            throw new McpTokenAdoptionRefused("Engine MCP token {$tokenId} is the panel's own API token.");
        }

        $rescoped = $api->setTokenProjects($tokenId, $this->scope->for($user, $engineId));

        McpToken::query()->create([
            'user_id' => $user->getAuthIdentifier(),
            'engine_id' => $engineId,
            'engine_token_id' => $tokenId,
            'name' => $name,
        ]);

        return $rescoped;
    }

    /**
     * A user MCP key as Connect AI lists a token: its tools as `commands`,
     * and no `engine_id` (a key is the panel's, not an Engine's).
     *
     * @return array{id: int, name: string, projects: list<string>|null, commands: list<string>|null, legacy: false, oauth: bool, expires_at: string|null, last_used_at: string|null, revoked_at: string|null, created_at: string|null}
     */
    public static function presentKey(UserApiToken $key): array
    {
        $presented = UserApiTokens::present($key);

        return [
            'id' => $presented['id'],
            'name' => $presented['name'],
            'projects' => $presented['projects'],
            'commands' => $presented['permissions'],
            'legacy' => false,
            'oauth' => $presented['oauth'],
            'expires_at' => $presented['expires_at'],
            'last_used_at' => $presented['last_used_at'],
            'revoked_at' => $presented['revoked_at'],
            'created_at' => $presented['created_at'],
        ];
    }

    /**
     * The user's MCP keys, oldest first.
     *
     * @return list<UserApiToken>
     */
    private function keysOf(PanelUser $user): array
    {
        return array_values(UserApiToken::query()
            ->ofUser($user->getAuthIdentifier())
            ->ofKind(UserApiKind::MCP)
            ->orderBy('id')
            ->get()
            ->all());
    }

    private function keyOf(PanelUser $user, int $id): ?UserApiToken
    {
        return UserApiToken::query()->whereKey($id)->ofUser($user->getAuthIdentifier())->ofKind(UserApiKind::MCP)->first();
    }

    /**
     * Every name must be a tool a key of the user reaches, or one of the
     * search pair `tools/list` always lists with them ({@see McpToolSearch}):
     * the pair reaches only the tools the key names, so naming it is allowed
     * and grants nothing more.
     *
     * @param  list<string>|null  $commands
     *
     * @throws ValidationException when no tool a key of the user reaches goes by one of the names
     */
    private function assertKeyTools(PanelUser $user, ?array $commands): void
    {
        if ($commands === null) {
            return;
        }

        $offered = [...array_column($this->container->make(UserApiCatalogue::class)->mcp(), 'name'), ...McpToolSearch::NAMES];
        $unknown = array_values(array_unique(array_diff($commands, $offered)));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['commands' => [
                'There is no such MCP tool: '.implode(', ', array_slice($unknown, 0, 10)).(count($unknown) > 10 ? ', …' : '').'.',
            ]]);
        }
    }

    /**
     * @return Builder<McpToken>
     */
    private function owned(PanelUser $user, int $engineId): Builder
    {
        return McpToken::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('engine_id', $engineId);
    }

    /**
     * The user's live token with this id on `$engineId`, a known Engine; null
     * names no Engine, which is enough while only one of the user's Engines
     * has a token by that id (always in Community and Pro). Two Engines that
     * do (Multi) are a 422 that asks for the Engine: never the other one's
     * token.
     *
     * @throws ModelNotFoundException<McpToken> when the user has no such token
     * @throws ValidationException when the id is the user's token on more than one Engine
     */
    private function find(PanelUser $user, int $tokenId, ?int $engineId = null): McpToken
    {
        $known = $this->engines->engineIds();
        $rows = McpToken::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('engine_id', $engineId === null ? $known : array_values(array_intersect([$engineId], $known)))
            ->where('engine_token_id', $tokenId)
            ->orderByDesc('id')
            ->get();

        $row = $rows->first();
        if (! $row instanceof McpToken) {
            throw (new ModelNotFoundException)->setModel(McpToken::class, [$tokenId]);
        }
        if ($rows->pluck('engine_id')->unique()->count() > 1) {
            throw ValidationException::withMessages(['engine_id' => [
                'You have a token with this id on more than one server: name its server (engine_id, as the token list has it).',
            ]]);
        }

        return $row;
    }

    private function api(int $engineId): McpApi
    {
        return new McpApi($this->engines->forEngine($engineId));
    }
}
