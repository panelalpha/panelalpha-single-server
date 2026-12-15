<?php

namespace App\Models;

use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Support\Payload;

class Setting extends Model
{
    /**
     * The container key of the settings map read for the current request or
     * queued job.
     */
    public const string VALUES = 'settings.values';

    /**
     * Settings kept encrypted at rest with the app key (persisted in
     * /app/data/app_key, never in the database): the Engine token reaches every
     * project, so a copy of the SQLite file alone must not hand it out. Written
     * and read only through set() and get(); packages add theirs through
     * {@see self::encryptAtRest()}.
     */
    public const array ENCRYPTED = ['engine-api-token'];

    /**
     * The container key of the secret names packages added
     * ({@see self::encryptAtRest()}): kept for the application's lifetime, so a
     * long-running worker keeps them between jobs.
     */
    public const string PACKAGE_SECRETS = 'settings.package-secrets';

    /**
     * The mark of an encrypted value. get() still reads an unmarked plaintext row.
     */
    public const string ENCRYPTED_PREFIX = 'encrypted:';

    protected $fillable = [
        'name',
        'value',
    ];

    public static function get(string $name, ?string $default = null): ?string
    {
        $value = Payload::nullableString(self::values()[$name] ?? null);
        if ($value !== null && self::isSecret($name)) {
            $value = self::reveal($name, $value);
        }

        return $value ?? $default;
    }

    public static function set(string $name, string $value): self
    {
        $setting = static::query()->updateOrCreate(
            ['name' => $name],
            ['value' => self::stored($name, $value)],
        );
        self::forget();

        return $setting;
    }

    /**
     * Drop the map read for this request, so the next `get()` sees a write.
     */
    public static function forget(): void
    {
        Container::getInstance()->forgetInstance(self::VALUES);
    }

    public static function isSecret(string $name): bool
    {
        return in_array($name, self::ENCRYPTED, true) || in_array($name, self::packageSecrets(), true);
    }

    /**
     * Keep a package's settings encrypted at rest like {@see self::ENCRYPTED};
     * called by the package when it boots.
     */
    public static function encryptAtRest(string ...$names): void
    {
        Container::getInstance()->instance(self::PACKAGE_SECRETS, array_values(array_unique([...self::packageSecrets(), ...$names])));
    }

    /**
     * @return list<string>
     */
    private static function packageSecrets(): array
    {
        $container = Container::getInstance();

        return $container->bound(self::PACKAGE_SECRETS) ? Payload::strings($container->make(self::PACKAGE_SECRETS)) : [];
    }

    /**
     * The column value for a setting: a secret is encrypted with the app key
     * and marked, anything else is stored as given.
     */
    public static function stored(string $name, string $value): string
    {
        if (! self::isSecret($name)) {
            return $value;
        }

        return self::ENCRYPTED_PREFIX.Crypt::encryptString($value);
    }

    public static function isEncrypted(string $stored): bool
    {
        return str_starts_with($stored, self::ENCRYPTED_PREFIX);
    }

    /**
     * A secret's plaintext. An unmarked row is read as it is; one sealed with
     * another app key reads as unset, and the entrypoint writes the Engine token
     * again at the next start.
     */
    private static function reveal(string $name, string $stored): ?string
    {
        if (! self::isEncrypted($stored)) {
            return $stored;
        }

        try {
            return Crypt::decryptString(substr($stored, strlen(self::ENCRYPTED_PREFIX)));
        } catch (DecryptException) {
            // The name only, never the value.
            Log::warning('A secret setting cannot be decrypted with the current app key; set it again.', ['setting' => $name]);

            return null;
        }
    }

    /**
     * Every setting, read with one query per request or queued job. The map is
     * a scoped container instance, so a long-running worker never keeps a stale
     * value. The values are the stored ones: get() decrypts a secret.
     *
     * @return array<string, mixed>
     */
    private static function values(): array
    {
        $container = Container::getInstance();
        if (! $container->bound(self::VALUES)) {
            $container->scoped(self::VALUES, static fn (): array => static::query()->pluck('value', 'name')->all());
        }

        return Payload::object($container->make(self::VALUES));
    }
}
