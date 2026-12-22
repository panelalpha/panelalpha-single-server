<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Normalizer;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ApiKeys\ExpiresIn;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthRelease;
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

    /** The user was archived while the create waited for its turn. */
    public const string USER_INACTIVE = 'This account can no longer make keys.';

    public function __construct(
        private readonly ApiKeys $keys,
        private readonly McpOAuthRelease $oauth,
        private readonly UserApiPolicy $policy,
    ) {}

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
        // A key an OAuth approval makes is not counted, but it waits too: a
        // create must not slip in beside {@see revokeAllOf()}.
        try {
            /** @var array<string, mixed> $key */
            $key = self::createLock($user, $kind)
                ->block(self::CREATE_WAIT_SECONDS, fn (): array => $this->issueCounted($user, $kind, $name, $permissions, $expiresIn, $projects, $oauthClientId));

            return $key;
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['name' => [self::CREATE_BUSY]]);
        }
    }

    /**
     * {@see create()} once it is this create's turn: the user is still
     * active, the count, then the key.
     *
     * @param  list<string>|null  $permissions
     * @param  list<string>|null  $projects
     * @return array<string, mixed>
     */
    private function issueCounted(PanelUser $user, string $kind, string $name, ?array $permissions, ?string $expiresIn, ?array $projects, ?string $oauthClientId): array
    {
        $this->assertStillActive($user);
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
     * A name one of the user's working keys of the kind has, compared as the
     * lists show it ({@see shownAs()}): the name is the only handle the key
     * list, the revoke picker and the activity log show. A key an OAuth
     * client's approval makes is named after the client, so it is not refused.
     *
     * @throws ValidationException
     */
    private static function refuseTakenName(PanelUser $user, string $kind, string $name): void
    {
        $wanted = self::shownAs($name);
        $taken = self::live($user, $kind)->pluck('name')
            ->contains(static fn (mixed $other): bool => self::shownAs(Payload::string($other)) === $wanted);
        if ($taken) {
            throw ValidationException::withMessages(['name' => [Payload::string(__('client-area::general.api_key_name_taken', ['name' => trim($name)]))]]);
        }
    }

    /**
     * Two names that differ only in case, in the width or number of their
     * spaces, or in how an accent is encoded cannot be told apart in a list.
     */
    private static function shownAs(string $name): string
    {
        $spaced = trim(preg_replace('/\p{Z}+/u', ' ', $name) ?? $name);
        $composed = Normalizer::normalize($spaced, Normalizer::FORM_C);

        return mb_strtolower($composed === false ? $spaced : $composed);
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
     * Change the operations or tools a key may call. A key an OAuth client's
     * approval made keeps the access chosen on the consent page, as it keeps
     * its projects ({@see updateProjects()}).
     *
     * @param  list<string>|null  $permissions
     * @return array<string, mixed>
     *
     * @throws ValidationException for a key an OAuth client's approval made
     */
    public function updatePermissions(PanelUser $user, int $id, ?array $permissions): array
    {
        $token = $this->changeable($user, $id);
        if ($token->oauth_client_id !== null) {
            throw ValidationException::withMessages(['permissions' => ['This token belongs to an OAuth connection: choose what it may do when you connect the client again.']]);
        }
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
     * Revoke a key. A key an OAuth client's approval made ends its connection
     * at once ({@see endConnection()}).
     *
     * @return array<string, mixed>
     */
    public function revoke(PanelUser $user, int $id): array
    {
        $token = $this->find($user, $id);
        $this->keys->revoke($token);
        $this->endConnection($token);

        return self::present($token);
    }

    /**
     * Delete a key, ending its OAuth connection as {@see revoke()} does.
     *
     * @return array{id: int}
     */
    public function delete(PanelUser $user, int $id): array
    {
        $token = $this->find($user, $id);
        $token->delete();
        $this->endConnection($token);

        return ['id' => $token->id];
    }

    /**
     * Revoke every key of the user (the user is archived), and end their
     * OAuth connections.
     */
    public function revokeAllOf(PanelUser $user): void
    {
        self::whileNoKeyIsMade($user, static fn () => UserApiToken::query()
            ->ofUser($user->getAuthIdentifier())
            ->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()]));
        $this->oauth->releaseAllOf(Payload::int($user->getAuthIdentifier()) ?? 0);
    }

    /**
     * Delete every key of the user (the user is deleted), and end their
     * OAuth connections.
     */
    public function deleteAllOf(PanelUser $user): void
    {
        UserApiToken::query()->ofUser($user->getAuthIdentifier())->delete();
        $this->oauth->releaseAllOf(Payload::int($user->getAuthIdentifier()) ?? 0);
    }

    /**
     * End the OAuth connection a key stands for: its Passport tokens could
     * otherwise still refresh, and Passport would take the client as still
     * approved and skip the consent page.
     */
    private function endConnection(UserApiToken $token): void
    {
        if ($token->oauth_client_id !== null) {
            $this->oauth->release($token->oauth_client_id, $token->user_id);
        }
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

    /**
     * The lock a user's creates of one kind take turns under ({@see CREATE_LOCK}).
     */
    private static function createLock(PanelUser $user, string $kind): Lock
    {
        return Cache::lock(self::CREATE_LOCK.Payload::string($user->getAuthIdentifier()).':'.$kind, 30);
    }

    /**
     * Run `$step` holding the create locks of every kind, so a create already
     * under way has made its key first. A lock still held after
     * {@see CREATE_WAIT_SECONDS} does not stop the step.
     */
    private static function whileNoKeyIsMade(PanelUser $user, callable $step): void
    {
        $held = [];
        foreach (UserApiKind::ALL as $kind) {
            $lock = self::createLock($user, $kind);
            try {
                $lock->block(self::CREATE_WAIT_SECONDS);
                $held[] = $lock;
            } catch (LockTimeoutException) {
                // The create that holds it checks the user again when it runs.
            }
        }
        try {
            $step();
        } finally {
            foreach ($held as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * A create that waited its turn while the user was archived makes no key:
     * the archive's revoke of every key could not see it.
     */
    private function assertStillActive(PanelUser $user): void
    {
        $current = $user instanceof Model ? $user->newQuery()->find($user->getKey()) : $user;
        if (! $current instanceof PanelUser || ! $this->policy->active($current)) {
            abort(403, self::USER_INACTIVE);
        }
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
