<?php

namespace PanelAlpha\ApiKeys;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * An API key: a Sanctum personal access token (`personal_access_tokens`,
 * plain text `<id>|<secret>`) of any owner model (`tokenable`).
 *
 * What the key may do is in its Sanctum abilities, read only through
 * {@see Abilities}. Beside Sanctum's columns, two the key's owner never sets:
 *
 * - `revoked_at`: a revoked key is refused everywhere, and kept so its calls
 *   stay readable in the log ({@see ApiKeysServiceProvider} tells Sanctum);
 * - `allowed_ips`: the addresses and ranges the key works from
 *   ({@see IpAllowlist}); null for any. Set by whoever administers the keys,
 *   so it is kept apart from the abilities the key's owner chooses.
 *
 * @property int $id
 * @property string $tokenable_type
 * @property int $tokenable_id
 * @property string $name
 * @property string $token SHA-256 of the secret after `<id>|`
 * @property list<string>|null $abilities
 * @property list<string>|null $allowed_ips
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ApiKey extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    protected $fillable = [
        'name',
        'token',
        'abilities',
        'allowed_ips',
        'expires_at',
        'revoked_at',
    ];

    /** @var list<string> */
    protected $hidden = ['token', 'allowed_ips'];

    protected function casts(): array
    {
        return [
            'tokenable_id' => 'integer',
            'abilities' => 'json',
            'allowed_ips' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => StoredExpiry::class,
            'revoked_at' => 'datetime',
        ];
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && ! $this->expires_at->isFuture();
    }

    /**
     * Neither revoked nor past its expiry.
     */
    public function isUsable(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    /**
     * The keys of one owner.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOwnedBy(Builder $query, Model $owner): Builder
    {
        return $query->where('tokenable_type', $owner->getMorphClass())->where('tokenable_id', $owner->getKey());
    }

    /**
     * The keys of owners of one model.
     *
     * @param  Builder<static>  $query
     * @param  class-string<Model>  $model
     * @return Builder<static>
     */
    public function scopeOwnedByModel(Builder $query, string $model): Builder
    {
        return $query->where('tokenable_type', (new $model)->getMorphClass());
    }

    /**
     * The keys that hold a surface ({@see Abilities::API}, {@see Abilities::MCP}).
     * Matched on the stored JSON, so a limit's own entries (`api:…`) never
     * count as the surface.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOnSurface(Builder $query, string $surface): Builder
    {
        return $query->where('abilities', 'like', self::surfacePattern($surface));
    }

    /**
     * The `like` pattern of the stored abilities that hold a surface: the
     * surface as a JSON string, so `api:GET /labels` never matches `api`.
     */
    public static function surfacePattern(string $surface): string
    {
        return '%"'.$surface.'"%';
    }

    /**
     * Keys neither revoked nor expired.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where(static fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()));
    }
}
