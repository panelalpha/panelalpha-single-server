<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;

/**
 * Who may use a panel that runs without an Admin Area (single-user mode): its
 * one owner.
 *
 * A panel moved down from a paid edition keeps the paid edition's client
 * accounts for a move back, but single-user mode would give each of them the
 * whole server, so they are refused at sign-in and on every session, key and
 * MCP call with {@see self::INACTIVE}. The owner is the user marked
 * `config.is_ss_default` in the paid edition's `users.config` column, else
 * the first user by id. Without that column there is nothing to refuse.
 */
final class FreeEditionAccounts
{
    public const string INACTIVE = 'This account is inactive while the panel runs the free edition.';

    /** The paid edition's per-user settings column, holding the default-user mark. */
    private const string PAID_COLUMN = 'config';

    public function __construct(private readonly Container $container) {}

    /**
     * The message a user is refused with, or null when they may go on.
     */
    public function refusal(mixed $userId): ?string
    {
        try {
            if (! SingleUserMode::active($this->container)) {
                return null;
            }
        } catch (SingleUserModeException) {
            // Only a test double replaces some single-user answers and not
            // the others (a real install of that kind fails its boot): that
            // is no single-user mode, and every request asks.
            return null;
        }

        $model = self::userModel();
        if (! self::hasPaidAccounts($model)) {
            return null;
        }

        $owner = self::ownerOf($model);
        $id = self::key($userId);

        return $owner === null || ($id !== null && (string) $owner === (string) $id) ? null : self::INACTIVE;
    }

    /**
     * The key of the panel's one owner, null when there is no user.
     */
    public function ownerId(): int|string|null
    {
        $model = self::userModel();

        return self::hasPaidAccounts($model) ? self::ownerOf($model) : self::firstUser($model);
    }

    private static function userModel(): Model
    {
        /** @var class-string<Model> $class */
        $class = config('auth.providers.users.model');

        return new $class;
    }

    private static function hasPaidAccounts(Model $model): bool
    {
        return $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), self::PAID_COLUMN);
    }

    private static function ownerOf(Model $model): int|string|null
    {
        $key = $model->getKeyName();
        // The mark is read in PHP: SQLite has no JSON-contains query.
        $marked = $model->newQuery()->toBase()
            ->where(self::PAID_COLUMN, 'like', '%is_ss_default%')
            ->orderBy($key)
            ->get([$key, self::PAID_COLUMN]);
        foreach ($marked as $row) {
            $config = $row->{self::PAID_COLUMN};
            $config = is_string($config) ? json_decode($config, true) : null;
            if (is_array($config) && ($config['is_ss_default'] ?? null) === true) {
                return self::key($row->{$key});
            }
        }

        return self::firstUser($model);
    }

    private static function firstUser(Model $model): int|string|null
    {
        return self::key($model->newQuery()->toBase()->min($model->getKeyName()));
    }

    private static function key(mixed $value): int|string|null
    {
        return is_int($value) || is_string($value) ? $value : null;
    }
}
