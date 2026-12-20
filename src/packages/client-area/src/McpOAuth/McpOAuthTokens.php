<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Mcp\McpTokenService;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Throwable;

/**
 * An OAuth connection is a user MCP key ({@see UserApiToken}): the consent
 * page is only an easier way to make one. The client's first call with its
 * Passport token makes the key from what the user allowed (`choose()`: some
 * projects, some tools), named after the client and listed on the user's
 * tokens page beside the keys made by hand; every call then runs as that key
 * on `<panel>/mcp`, checked like any other. The client never sees the key:
 * its Passport token stands for it.
 *
 * The key is the connection's: revoking or deleting it on the tokens page
 * ends the connection on the client's next call (its Passport tokens are
 * revoked and the client has to ask the user again; a revoked key stays
 * listed), and approving the client again replaces it.
 *
 * A connection approved while the panel still minted an Engine token for it
 * ({@see McpOAuthEngineToken}) moves onto a key on its next call, with the
 * same projects and tools; the Engine token is then deleted.
 */
final class McpOAuthTokens
{
    /** How long a first call waits for a concurrent one making the same key. */
    private const int LOCK_SECONDS = 10;

    public function __construct(
        private readonly UserApiTokens $tokens,
        private readonly McpTokenService $engineTokens,
    ) {}

    /**
     * The key a validated Passport access token calls as, made on the
     * connection's first call; null when the connection has ended (the user
     * or the key is gone, or the key is revoked or expired).
     */
    public function for(string $clientId, int $userId): ?UserApiToken
    {
        $user = $this->userOf($userId);
        if ($user === null) {
            return null;
        }

        /** @var UserApiToken|null $token */
        $token = Cache::lock(self::lockKey($clientId, $userId), self::LOCK_SECONDS)
            ->block(self::LOCK_SECONDS, fn (): ?UserApiToken => $this->resolve($clientId, $user, $userId));
        if ($token !== null) {
            $this->tokens->touch($token);
        }

        return $token;
    }

    /**
     * Keep what the user allowed the client on the consent page, for the key
     * the client's first call makes. A connection the client already had ends
     * here (its Passport tokens revoked, its key deleted): the user is
     * approving it again, and the new choice must not be undercut by a key
     * made under the old one.
     *
     * @param  list<string>|null  $projects  null: every project, new ones included
     * @param  list<string>|null  $commands  null: every tool
     * @param  list<string>|null  $areas  the areas picked
     */
    public function choose(string $clientId, int $userId, ?array $projects, ?array $commands, string $access, ?array $areas): void
    {
        $tokenId = $this->grantOf($clientId, $userId)?->user_api_token_id;
        if ($tokenId !== null) {
            UserApiToken::query()->whereKey($tokenId)->delete();
        }
        $this->revokePassportTokens($clientId, $userId);
        $old = McpOAuthEngineToken::query()->where('oauth_client_id', $clientId)->where('user_id', $userId)->first();
        if ($old !== null) {
            $this->dropEngineToken($old);
        }

        McpOAuthGrant::query()->updateOrCreate(
            ['oauth_client_id' => $clientId, 'user_id' => $userId],
            ['projects' => $projects, 'commands' => $commands, 'access' => $access, 'areas' => $areas, 'user_api_token_id' => null],
        );
    }

    /**
     * Forget the choice the user saved for a request they then denied: a
     * choice no connection uses yet. A working connection (its key made, or
     * still on its Engine token) stays.
     */
    public function forgetUnusedChoice(string $clientId, int $userId): void
    {
        $onEngineToken = McpOAuthEngineToken::query()->where('oauth_client_id', $clientId)->where('user_id', $userId)->exists();
        if ($onEngineToken) {
            return;
        }

        McpOAuthGrant::query()
            ->where('oauth_client_id', $clientId)
            ->where('user_id', $userId)
            ->whereNull('user_api_token_id')
            ->delete();
    }

    /** What the user last allowed the client, to start the next consent from. */
    public function grantOf(string $clientId, int $userId): ?McpOAuthGrant
    {
        return McpOAuthGrant::query()->where('oauth_client_id', $clientId)->where('user_id', $userId)->first();
    }

    /**
     * End the connection: the client's Passport tokens are revoked and the
     * choice forgotten, so the client has to ask the user again. The key is
     * left as it is: a revoked key stays listed as revoked.
     */
    public function release(string $clientId, int $userId): void
    {
        $this->revokePassportTokens($clientId, $userId);
        McpOAuthGrant::query()->where('oauth_client_id', $clientId)->where('user_id', $userId)->delete();
    }

    /**
     * End the connections of clients that can no longer refresh: every
     * Passport token of the client and user is revoked or past its refresh
     * lifetime (`passport:purge` then drops the Passport rows). Their keys
     * are deleted: nothing can call with them any more.
     */
    public function prune(): void
    {
        McpOAuthGrant::query()->whereNotNull('user_api_token_id')->each(function (McpOAuthGrant $grant): void {
            if (! $this->canRefresh($grant->oauth_client_id, $grant->user_id)) {
                UserApiToken::query()->whereKey($grant->user_api_token_id)->delete();
                $this->release($grant->oauth_client_id, $grant->user_id);
            }
        });

        McpOAuthEngineToken::query()->each(function (McpOAuthEngineToken $row): void {
            if (! $this->canRefresh($row->oauth_client_id, $row->user_id)) {
                $this->release($row->oauth_client_id, $row->user_id);
                $this->dropEngineToken($row);
            }
        });

        // A choice whose approval never got as far as a first call.
        McpOAuthGrant::query()->whereNull('user_api_token_id')->where('updated_at', '<', Carbon::now()->subDay())->each(static function (McpOAuthGrant $grant): void {
            $waiting = McpOAuthEngineToken::query()
                ->where('oauth_client_id', $grant->oauth_client_id)
                ->where('user_id', $grant->user_id)
                ->exists();
            if (! $waiting) {
                $grant->delete();
            }
        });
    }

    /** The panel user an OAuth connection acts for; null when the user is gone. */
    public function userOf(int $id): ?PanelUser
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');
        $user = $model::query()->find($id);

        return $user instanceof PanelUser ? $user : null;
    }

    private function resolve(string $clientId, PanelUser $user, int $userId): ?UserApiToken
    {
        $grant = $this->grantOf($clientId, $userId);
        $tokenId = $grant?->user_api_token_id;
        if ($tokenId !== null) {
            $token = UserApiToken::query()->whereKey($tokenId)->ofUser($userId)->first();
            if ($token !== null && $token->kind === UserApiKind::MCP && $token->isUsable()) {
                return $token;
            }

            // Revoked, expired or deleted on the tokens page.
            $this->release($clientId, $userId);

            return null;
        }

        $old = McpOAuthEngineToken::query()->with('mcpToken')->where('oauth_client_id', $clientId)->where('user_id', $userId)->first();
        if ($old !== null) {
            $mcpToken = $old->mcpToken;
            if ($mcpToken === null) {
                // The user deleted its token on the Connect AI page.
                $this->release($clientId, $userId);
                $old->delete();

                return null;
            }

            // The same reach as the Engine token had.
            $token = $this->make($clientId, $user, $grant, $mcpToken->projects ?? $grant?->projects);
            $this->dropEngineToken($old);

            return $token;
        }

        // No choice saved for this client (an approve the consent page did not
        // send): no key, never one for every project and tool. The client
        // has to ask the user again.
        if ($grant === null) {
            return null;
        }

        return $this->make($clientId, $user, $grant, $grant->projects);
    }

    /**
     * @param  list<string>|null  $projects
     */
    private function make(string $clientId, PanelUser $user, ?McpOAuthGrant $grant, ?array $projects): ?UserApiToken
    {
        $client = Passport::client()->newQuery()->find($clientId);
        if (! $client instanceof Client) {
            return null;
        }

        $name = Payload::nullableString($client->getAttribute('name')) ?? 'MCP client';
        // No choice (approved before the consent page offered one): everything.
        // Never widened: an empty tool list stays empty and reaches nothing.
        $made = $this->tokens->create($user, UserApiKind::MCP, Str::limit($name, 200, '').' (OAuth)', $grant?->commands, null, $projects, $clientId);
        $token = UserApiToken::query()->whereKey($made['id'])->first();
        if ($token === null) {
            return null;
        }

        McpOAuthGrant::query()->updateOrCreate(
            ['oauth_client_id' => $clientId, 'user_id' => $token->user_id],
            $grant === null
                ? ['projects' => null, 'commands' => null, 'access' => McpOAuthPermissions::FULL, 'areas' => null, 'user_api_token_id' => $token->id]
                : ['user_api_token_id' => $token->id],
        );

        return $token;
    }

    private function canRefresh(string $clientId, int $userId): bool
    {
        $accessTokens = Passport::token()->newQuery()
            ->select('id')
            ->where('client_id', $clientId)
            ->where('user_id', $userId);

        return Passport::refreshToken()->newQuery()
            ->whereIn('access_token_id', $accessTokens)
            ->where('revoked', false)
            ->where('expires_at', '>', Carbon::now())
            ->exists();
    }

    private function revokePassportTokens(string $clientId, int $userId): void
    {
        $tokenIds = Passport::token()->newQuery()
            ->where('client_id', $clientId)
            ->where('user_id', $userId)
            ->pluck('id');
        Passport::token()->newQuery()->whereKey($tokenIds)->update(['revoked' => true]);
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
    }

    /** Forget an Engine token a connection had before it became a key, and delete it on its Engine. */
    private function dropEngineToken(McpOAuthEngineToken $row): void
    {
        $user = $this->userOf($row->user_id);
        $mcpToken = McpToken::query()->find($row->mcp_token_id);
        $row->delete();
        if ($user === null || $mcpToken === null) {
            return;
        }

        try {
            $this->engineTokens->delete($user, $mcpToken->engine_token_id, $mcpToken->engine_id);
        } catch (Throwable $e) {
            // The panel no longer uses it either way; the Connect AI page still lists it.
            report($e);
        }
    }

    private static function lockKey(string $clientId, int $userId): string
    {
        return 'mcp-oauth-key:'.$clientId.':'.$userId;
    }
}
