<?php

namespace PanelAlpha\ClientArea\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKey;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * A user's API key ({@see ApiKey}, a Sanctum token of the panel's user model):
 * made by the user under My Account → API, or by an OAuth approval. A `rest`
 * key signs the user in on the Client Area's own `/api` routes, as the
 * browser is signed in; an `mcp` key reaches `<panel>/mcp`. A key of the user
 * model with neither surface (a Sanctum token an earlier build made) is none.
 *
 * Its limits are its abilities ({@see Abilities}): the REST operations or MCP
 * tools it may call (`permissions`), the projects it may reach (`projects`),
 * and, for a key an OAuth approval made, the client (`oauth:<client id>`, the
 * panel's own entry). The IP allowlist and the revocation are the key's
 * columns, set by the admin and the user, never through its abilities.
 *
 * @property-read int $user_id
 * @property-read string $kind {@see UserApiKind::REST} or {@see UserApiKind::MCP}
 * @property-read list<string>|null $permissions REST operations (`GET /labels`) or MCP tool names; null for every one
 * @property-read list<string>|null $projects the Engine usernames the key may reach; null for every project
 * @property-read string|null $oauth_client_id the OAuth client the key was made for; null when made by hand
 */
class UserApiToken extends ApiKey
{
    /** The panel's own ability of a key an OAuth approval made. */
    public const string OAUTH_PREFIX = 'oauth:';

    /**
     * The one entry of a limit that names nothing a call can be: how a key
     * limited to no operation at all is stored (an empty limit reads as none).
     */
    public const string NOTHING = '-';

    protected static function booted(): void
    {
        static::addGlobalScope('user-api', static function (Builder $query): void {
            $query->where('tokenable_type', self::userMorphClass())
                ->where(static function (Builder $query): void {
                    foreach (UserApiKind::ALL as $kind) {
                        $query->orWhere('abilities', 'like', self::surfacePattern(self::surfaceOf($kind)));
                    }
                });
        });
    }

    /**
     * The user's keys.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfUser(Builder $query, mixed $userId): Builder
    {
        return $query->where('tokenable_id', $userId);
    }

    /**
     * The keys of one kind.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfKind(Builder $query, string $kind): Builder
    {
        return $query->where('abilities', 'like', self::surfacePattern(self::surfaceOf($kind)));
    }

    /**
     * The keys an OAuth approval made, or (false) the ones made by hand.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeMadeByOAuth(Builder $query, bool $oauth = true): Builder
    {
        return $oauth
            ? $query->where('abilities', 'like', '%"'.self::OAUTH_PREFIX.'%')
            : $query->where('abilities', 'not like', '%"'.self::OAUTH_PREFIX.'%');
    }

    /** @return Attribute<int, never> */
    protected function userId(): Attribute
    {
        return Attribute::get(fn (): int => (int) $this->tokenable_id);
    }

    /** @return Attribute<string, never> */
    protected function kind(): Attribute
    {
        return Attribute::get(fn (): string => Abilities::of($this)->onSurface(Abilities::MCP) && ! Abilities::of($this)->onSurface(Abilities::API) ? UserApiKind::MCP : UserApiKind::REST);
    }

    /** @return Attribute<list<string>|null, never> */
    protected function permissions(): Attribute
    {
        return Attribute::get(function (): ?array {
            $limit = $this->kind === UserApiKind::MCP ? Abilities::of($this)->tools() : Abilities::of($this)->operations();

            return $limit === [self::NOTHING] ? [] : $limit;
        });
    }

    /** @return Attribute<list<string>|null, never> */
    protected function projects(): Attribute
    {
        return Attribute::get(fn (): ?array => Abilities::of($this)->projects());
    }

    /** @return Attribute<string|null, never> */
    protected function oauthClientId(): Attribute
    {
        return Attribute::get(fn (): ?string => Abilities::of($this)->entries(self::OAUTH_PREFIX)[0] ?? null);
    }

    /**
     * The surface ({@see Abilities}) of a kind.
     */
    public static function surfaceOf(string $kind): string
    {
        return $kind === UserApiKind::MCP ? Abilities::MCP : Abilities::API;
    }

    /**
     * The panel's user model, as `tokenable_type` names it.
     */
    public static function userMorphClass(): string
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return (new $model)->getMorphClass();
    }
}
