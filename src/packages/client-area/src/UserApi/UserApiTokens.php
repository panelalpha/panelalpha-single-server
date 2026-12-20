<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ApiKeys\ExpiresIn;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The API keys the panel issues to its users ({@see UserApiToken}), on the
 * shared key kit ({@see ApiKeys}): Sanctum tokens whose plain text,
 * `<id>|<secret>`, is answered once at creation and never stored or logged.
 *
 * A presented key: `id`, `kind`, `name`, `permissions` (null: every
 * operation or tool), `projects` (null: every project), `oauth` (whether an
 * OAuth client's approval made it), `expires_at`, `last_used_at`,
 * `revoked_at`, `created_at`.
 */
final class UserApiTokens
{
    /** Live keys a user may hold of one kind. */
    public const int MAX_PER_KIND = 25;

    /**
     * The lock a user's creates of one kind take turns under, from the count
     * to the new key's row, so parallel creates cannot all pass the count
     * (+ user id and kind).
     */
    public const string CREATE_LOCK = 'client-area:user-api-token-create:';

    /** How long a create waits for the user's other create of the kind, in seconds. */
    public const int CREATE_WAIT_SECONDS = 5;

    /** Another create of the same kind still held the lock after {@see CREATE_WAIT_SECONDS}. */
    public const string CREATE_BUSY = 'Another key of this kind is being created. Try again in a moment.';

    public function __construct(private readonly ApiKeys $keys) {}

    /**
     * The user's keys of a kind (null: both), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function of(PanelUser $user, ?string $kind): array
    {
        return array_values(UserApiToken::query()
            ->ofUser($user->getAuthIdentifier())
            ->when($kind !== null, static fn ($query) => $query->ofKind((string) $kind))
            ->orderBy('id')
            ->get()
            ->map(static fn (UserApiToken $token): array => self::present($token))
            ->all());
    }

    /**
     * Issue a key. `$expiresIn` is a number and a unit (`30m`, `12h`, `90d`,
     * `2w`, {@see ExpiresIn}); null never expires. A key an OAuth client's
     * approval makes (`$oauthClientId`) is not counted against the user's
     * {@see MAX_PER_KIND}: the user did not make it by hand, and refusing it
     * would leave the client half connected.
     *
     * @param  list<string>|null  $permissions  REST operations or MCP tools; null for every one
     * @param  list<string>|null  $projects  null: every project the user reaches
     * @return array<string, mixed> the presented key with its `plain_text_token`
     *
     * @throws ValidationException when the user already holds the most keys of the kind, or a working key of that name
     */
    public function create(PanelUser $user, string $kind, string $name, ?array $permissions, ?string $expiresIn, ?array $projects = null, ?string $oauthClientId = null): array
    {
        // A key an OAuth approval makes is not counted, so it need not wait for the count.
        if ($oauthClientId !== null) {
            return $this->issueCounted($user, $kind, $name, $permissions, $expiresIn, $projects, $oauthClientId);
        }

        try {
            /** @var array<string, mixed> $key */
            $key = Cache::lock(self::CREATE_LOCK.Payload::string($user->getAuthIdentifier()).':'.$kind, 30)
                ->block(self::CREATE_WAIT_SECONDS, fn (): array => $this->issueCounted($user, $kind, $name, $permissions, $expiresIn, $projects, null));

            return $key;
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['name' => [self::CREATE_BUSY]]);
        }
    }

    /**
     * {@see create()} once it is this create's turn: the count, then the key.
     *
     * @param  list<string>|null  $permissions
     * @param  list<string>|null  $projects
     * @return array<string, mixed>
     */
    private function issueCounted(PanelUser $user, string $kind, string $name, ?array $permissions, ?string $expiresIn, ?array $projects, ?string $oauthClientId): array
    {
        $live = self::live($user, $kind)->madeByOAuth(false)->count();
        if ($oauthClientId === null && $live >= self::MAX_PER_KIND) {
            throw ValidationException::withMessages(['name' => ['You already have '.self::MAX_PER_KIND.' tokens of this kind; revoke or delete one first.']]);
        }
        if ($oauthClientId === null) {
            self::refuseTakenName($user, $kind, $name);
        }
        if (! $user instanceof Model) {
            throw new \LogicException('A user API key belongs to the panel\'s user model.');
        }

        $abilities = self::limited(Abilities::build([UserApiToken::surfaceOf($kind)]), $kind, $permissions)
            ->withProjects($projects === null ? null : array_values(array_unique($projects)))
            ->withOwn($oauthClientId === null ? [] : [UserApiToken::OAUTH_PREFIX.$oauthClientId]);
        $issued = $this->keys->issue($user, $name, $abilities, ExpiresIn::at($expiresIn));
        /** @var UserApiToken $token */
        $token = UserApiToken::query()->whereKey($issued['key']->getKey())->firstOrFail();

        return [...self::present($token), 'plain_text_token' => $issued['plainText']];
    }

    /**
     * A name one of the user's working keys of the kind has, compared trimmed
     * and in any case: the name is the only handle the key list, the revoke
     * picker and the activity log show. A key an OAuth client's approval
     * makes is named after the client, so it is not refused.
     *
     * @throws ValidationException
     */
    private static function refuseTakenName(PanelUser $user, string $kind, string $name): void
    {
        $wanted = mb_strtolower(trim($name));
        $taken = self::live($user, $kind)->pluck('name')
            ->contains(static fn (mixed $other): bool => mb_strtolower(trim(Payload::string($other))) === $wanted);
        if ($taken) {
            throw ValidationException::withMessages(['name' => [Payload::string(__('client-area::general.api_key_name_taken', ['name' => trim($name)]))]]);
        }
    }

    /**
     * The user's keys of a kind that still work: an expired or revoked key
     * holds no place.
     *
     * @return Builder<UserApiToken>
     */
    private static function live(PanelUser $user, string $kind): Builder
    {
        return UserApiToken::query()->ofUser($user->getAuthIdentifier())->ofKind($kind)->whereNull('revoked_at')
            ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * @param  list<string>|null  $permissions
     * @return array<string, mixed>
     */
    public function updatePermissions(PanelUser $user, int $id, ?array $permissions): array
    {
        $token = $this->changeable($user, $id);
        $this->keys->updateAbilities($token, static fn (Abilities $abilities): Abilities => self::limited($abilities, $token->kind, $permissions));

        return self::present($token->refresh());
    }

    /**
     * Change the projects a key reaches (null: every one, new ones included),
     * for either kind: the same limit {@see create()} sets. A key an OAuth
     * client's approval made keeps the projects chosen on the consent page,
     * which remakes it with them.
     *
     * @param  list<string>|null  $projects  Engine usernames
     * @return array<string, mixed>
     *
     * @throws ValidationException for a key an OAuth client's approval made
     */
    public function updateProjects(PanelUser $user, int $id, ?array $projects): array
    {
        $token = $this->changeable($user, $id);
        if ($token->oauth_client_id !== null) {
            throw ValidationException::withMessages(['projects' => ['This token belongs to an OAuth connection: choose its projects when you connect the client again.']]);
        }
        $this->keys->updateAbilities($token, static fn (Abilities $abilities): Abilities => $abilities->withProjects($projects === null ? null : array_values(array_unique($projects))));

        return self::present($token->refresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function revoke(PanelUser $user, int $id): array
    {
        $token = $this->find($user, $id);
        $this->keys->revoke($token);

        return self::present($token);
    }

    /**
     * @return array{id: int}
     */
    public function delete(PanelUser $user, int $id): array
    {
        $token = $this->find($user, $id);
        $token->delete();

        return ['id' => $token->id];
    }

    /**
     * Revoke every key of the user (the user is archived).
     */
    public function revokeAllOf(PanelUser $user): void
    {
        UserApiToken::query()
            ->ofUser($user->getAuthIdentifier())
            ->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()]);
    }

    /**
     * Delete every key of the user (the user is deleted).
     */
    public function deleteAllOf(PanelUser $user): void
    {
        UserApiToken::query()->ofUser($user->getAuthIdentifier())->delete();
    }

    /**
     * The user key a bearer is, of this kind, when it is usable (the secret
     * matches, not revoked, not expired); null otherwise. A usable key's
     * `last_used_at` is brought up to date.
     */
    public function authenticate(?string $bearer, string $kind): ?UserApiToken
    {
        $token = self::keyOf($bearer);
        if ($token === null || $token->kind !== $kind || ! $token->isUsable()) {
            return null;
        }

        $this->keys->touch($token);

        return $token;
    }

    /**
     * Bring a key's `last_used_at` up to date: it is being used.
     */
    public function touch(UserApiToken $token): void
    {
        $this->keys->touch($token);
    }

    /**
     * The user key a bearer is, whatever its state; null when it is none
     * (another kind of bearer, an admin's key, a made-up secret).
     */
    public static function keyOf(?string $bearer): ?UserApiToken
    {
        if ($bearer === null || preg_match('/^[1-9][0-9]{0,17}\|\S+$/', $bearer) !== 1) {
            return null;
        }
        $token = UserApiToken::findToken($bearer);

        return $token instanceof UserApiToken ? $token : null;
    }

    /**
     * The per-key rate-limit key: the id and a digest of the whole bearer,
     * so the bearer never becomes a cache key and made-up secrets for another
     * key's id get their own bucket. Null for a bearer that names no key id.
     */
    public static function limiterKey(?string $bearer): ?string
    {
        if ($bearer === null || preg_match('/^([1-9][0-9]{0,17})\|/', $bearer, $match) !== 1) {
            return null;
        }

        return 'user-api-token:'.$match[1].':'.hash('sha256', $bearer);
    }

    /**
     * @return array{id: int, kind: string, name: string, permissions: list<string>|null, projects: list<string>|null, oauth: bool, expires_at: string|null, last_used_at: string|null, revoked_at: string|null, created_at: string|null}
     */
    public static function present(UserApiToken $token): array
    {
        return [
            'id' => $token->id,
            'kind' => $token->kind,
            'name' => $token->name,
            'permissions' => $token->permissions,
            'projects' => $token->projects,
            'oauth' => $token->oauth_client_id !== null,
            'expires_at' => $token->expires_at?->toJSON(),
            'last_used_at' => $token->last_used_at?->toJSON(),
            'revoked_at' => $token->revoked_at?->toJSON(),
            'created_at' => $token->created_at?->toJSON(),
        ];
    }

    /**
     * A key's abilities with its kind's limit set.
     *
     * @param  list<string>|null  $permissions
     */
    private static function limited(Abilities $abilities, string $kind, ?array $permissions): Abilities
    {
        $permissions = $permissions === null ? null : array_values(array_unique($permissions));
        if ($permissions === []) {
            // No operation at all: the limit stays, naming nothing a call can be.
            $permissions = [UserApiToken::NOTHING];
        }

        return $kind === UserApiKind::MCP ? $abilities->withTools($permissions) : $abilities->withOperations($permissions);
    }

    private function find(PanelUser $user, int $id): UserApiToken
    {
        return UserApiToken::query()->ofUser($user->getAuthIdentifier())->findOrFail($id);
    }

    /**
     * A key of the user whose tools or projects may still change: a revoked
     * one is refused with 409, as the Engine refuses a change to its revoked
     * MCP token.
     */
    private function changeable(PanelUser $user, int $id): UserApiToken
    {
        $token = $this->find($user, $id);
        if ($token->revoked_at !== null) {
            abort(409, 'This token is revoked: it cannot be changed. Make a new one.');
        }

        return $token;
    }
}
