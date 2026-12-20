<?php

namespace PanelAlpha\ApiKeys;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Issues, finds and revokes API keys ({@see ApiKey}) of any owner, as
 * Sanctum's `createToken()` does: the plain text `<id>|<secret>` is answered
 * once and never stored; the key keeps the SHA-256 of the secret.
 */
final class ApiKeys
{
    private const string ABILITIES_LOCK = 'api-keys:abilities:';

    private const int ABILITIES_LOCK_SECONDS = 10;

    private const int ABILITIES_WAIT_SECONDS = 5;

    /**
     * A new key of the owner. The plain text is the answer's `plainText`.
     *
     * @param  list<string>|null  $allowedIps  null for any address
     * @return array{key: ApiKey, plainText: string}
     */
    public function issue(Model $owner, string $name, Abilities $abilities, ?Carbon $expiresAt = null, ?array $allowedIps = null): array
    {
        $secret = Str::random(40);
        $secret .= hash('crc32b', $secret);

        $key = self::newModel();
        $key->forceFill([
            'tokenable_type' => $owner->getMorphClass(),
            'tokenable_id' => $owner->getKey(),
            'name' => $name,
            'token' => hash('sha256', $secret),
            'abilities' => $abilities->list(),
            'allowed_ips' => $allowedIps,
            'expires_at' => $expiresAt,
        ])->save();

        return ['key' => $key, 'plainText' => $key->id.'|'.$secret];
    }

    /**
     * The key a bearer is, whatever its state; null for none.
     */
    public function find(?string $bearer): ?ApiKey
    {
        if ($bearer === null || $bearer === '') {
            return null;
        }

        $class = self::modelClass();
        $key = $class::findToken($bearer);

        return $key instanceof ApiKey ? $key : null;
    }

    public function revoke(ApiKey $key): void
    {
        if ($key->revoked_at === null) {
            $key->forceFill(['revoked_at' => Carbon::now()])->save();
        }
    }

    public function changeAbilities(ApiKey $key, Abilities $abilities): void
    {
        $key->forceFill(['abilities' => $abilities->list()])->save();
    }

    /**
     * Change a part of a key's abilities (its tools, its projects) from the
     * abilities stored now, one change of the key at a time: two changes at
     * once both stay, the later one does not undo the earlier.
     *
     * @param  Closure(Abilities): Abilities  $change
     *
     * @throws ConflictHttpException another change kept the key too long
     */
    public function updateAbilities(ApiKey $key, Closure $change): void
    {
        try {
            Cache::lock(self::ABILITIES_LOCK.$key->id, self::ABILITIES_LOCK_SECONDS)
                ->block(self::ABILITIES_WAIT_SECONDS, function () use ($key, $change): void {
                    $key->refresh();
                    $this->changeAbilities($key, $change(Abilities::of($key)));
                });
        } catch (LockTimeoutException) {
            throw new ConflictHttpException('The key is being changed by another request. Try again.');
        }
    }

    /**
     * @param  list<string>|null  $allowedIps  null for any address
     */
    public function changeAllowedIps(ApiKey $key, ?array $allowedIps): void
    {
        $key->forceFill(['allowed_ips' => $allowedIps === [] ? null : $allowedIps])->save();
    }

    /**
     * Bring a key's `last_used_at` up to date, at most once a minute
     * (`api-keys.last_used_granularity_seconds`).
     */
    public function touch(ApiKey $key): void
    {
        $granularity = config()->integer('api-keys.last_used_granularity_seconds', 60);
        if ($key->last_used_at === null || $key->last_used_at->lt(Carbon::now()->subSeconds($granularity))) {
            $key->forceFill(['last_used_at' => Carbon::now()])->saveQuietly();
        }
    }

    /**
     * @return class-string<ApiKey>
     */
    public static function modelClass(): string
    {
        $class = config()->string('api-keys.model', ApiKey::class);

        return is_a($class, ApiKey::class, true) ? $class : ApiKey::class;
    }

    private static function newModel(): ApiKey
    {
        $class = self::modelClass();

        return new $class;
    }
}
