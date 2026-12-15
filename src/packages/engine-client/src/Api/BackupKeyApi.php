<?php

namespace PanelAlpha\EngineClient\Api;

use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Support\BackupKeyState;
use PanelAlpha\EngineClient\Support\Payload;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;
use SensitiveParameter;
use Throwable;

/**
 * The key an Engine seals the secret values of its backup and template
 * manifests with (Engine 2.5.0, {@see EngineFeatures::BACKUP_MANIFEST_KEY}).
 * The key is 32 random bytes in standard base64; it is named by its
 * fingerprint, the first 16 hex characters of the SHA-256 of those bytes. The
 * Engine never returns a key, so whoever sets it keeps it.
 *
 * Engines that read each other's backups or templates need the same key. An
 * Engine without the feature refuses a sealed manifest, so set a key only
 * where {@see available()}. Unscoped tokens only (403 otherwise).
 *
 * Engine: core/routes/api.php:588-590, core/app/Http/Controllers/SystemBackupKeyController.php:39 (show),
 * :84 (update), :118 (destroy).
 */
final class BackupKeyApi
{
    /** `PUT`: the Engine already holds 16 keys, the current one and the earlier ones together (409). */
    public const string KEYS_FULL = 'backup_keys_full';

    /** `DELETE`: the Engine holds no key with that fingerprint (404). */
    public const string KEY_NOT_FOUND = 'backup_key_not_found';

    /** How many keys an Engine holds at most. Engine: core/app/Lib/Backup/ManifestKey/ManifestKeyring.php:16 */
    public const int MAX_KEYS = 16;

    public function __construct(private readonly EngineClient $engine) {}

    /** Whether this Engine has the backup key routes and reads sealed manifests. */
    public function available(): bool
    {
        return EngineFeatures::supports($this->engine, EngineFeatures::BACKUP_MANIFEST_KEY);
    }

    /**
     * Which keys the Engine holds (`GET /system/backup-key`): `set`,
     * `fingerprint`, `set_at`, `cipher`, `earlier [{fingerprint, set_at}]`,
     * `unreadable`.
     *
     * Engine: core/app/Http/Controllers/SystemBackupKeyController.php:39 -> show.
     */
    public function show(): BackupKeyState
    {
        return BackupKeyState::fromEngine(Payload::object($this->engine->get('system/backup-key')->json('data')));
    }

    /**
     * Make a key the Engine's current one (`PUT /system/backup-key
     * {encryption_key}`): new manifests are sealed with it, the key it replaces
     * is kept for reading, and a key the Engine already holds becomes current
     * again. Answers the keys held.
     *
     * Refusals: 422 on `encryption_key` for anything but 32 bytes in standard
     * base64, 409 {@see KEYS_FULL}.
     *
     * Engine: core/app/Http/Controllers/SystemBackupKeyController.php:84 -> update,
     * core/app/Lib/Backup/ManifestKey/ManifestKey.php:22 (fromBase64),
     * core/app/Lib/Backup/ManifestKey/ManifestKeyring.php:37 (set).
     */
    public function set(#[SensitiveParameter] string $encodedKey): BackupKeyState
    {
        return BackupKeyState::fromEngine(Payload::object($this->engine->put('system/backup-key', ['encryption_key' => $encodedKey])->json('data')));
    }

    /**
     * Whether this Engine takes a key for reading only ({@see keep()},
     * {@see EngineFeatures::BACKUP_KEY_READING_ONLY}). Where it does not, an
     * earlier key reaches it only by {@see set()}, which makes it current:
     * the caller sets its current key again afterwards.
     */
    public function keepsForReading(): bool
    {
        return EngineFeatures::supports($this->engine, EngineFeatures::BACKUP_KEY_READING_ONLY);
    }

    /**
     * Give the Engine a key for reading only (`PUT /system/backup-key
     * {encryption_key, current: false}`): it joins the earlier keys and the
     * current key stays as it is (with no current key, manifests stay plain).
     * A key the Engine already holds is left as it is (200). Answers the keys held.
     *
     * Call it only where {@see keepsForReading()}: an Engine without the
     * feature ignores `current` and makes the key its current one.
     *
     * Refusals: 409 {@see KEYS_FULL} for a new key when 16 are held, 422 on
     * `encryption_key` as {@see set()}.
     *
     * Engine: core/app/Http/Controllers/SystemBackupKeyController.php:87 (becomesCurrent ? set : keep),
     * core/app/Http/Requests/BackupKeySetRequest.php:43 (`current`: sometimes, boolean), :48 (becomesCurrent),
     * core/app/Lib/Backup/ManifestKey/ManifestKeyring.php:53 (keep).
     */
    public function keep(#[SensitiveParameter] string $encodedKey): BackupKeyState
    {
        return BackupKeyState::fromEngine(Payload::object($this->engine->put('system/backup-key', ['encryption_key' => $encodedKey, 'current' => false])->json('data')));
    }

    /**
     * Remove a key from the Engine by its fingerprint (`DELETE
     * /system/backup-key/{fingerprint}`): manifests sealed with it become
     * unreadable there, and removing the current key leaves new manifests
     * plain. Answers the keys still held.
     *
     * Refusal: 404 {@see KEY_NOT_FOUND}.
     *
     * Engine: core/app/Http/Controllers/SystemBackupKeyController.php:118 -> destroy.
     */
    public function forget(string $fingerprint): BackupKeyState
    {
        return BackupKeyState::fromEngine(Payload::object($this->engine->delete('system/backup-key/'.rawurlencode($fingerprint))->json('data')));
    }

    /** Whether a refused {@see set()} says the Engine holds as many keys as it takes. */
    public static function isFull(Throwable $e): bool
    {
        return $e instanceof EngineRequestException && $e->engineStatus === 409 && StoredBackupRefusal::code($e) === self::KEYS_FULL;
    }

    /** Whether a refused {@see forget()} says the Engine does not hold that key (it is gone already). */
    public static function isUnknown(Throwable $e): bool
    {
        return $e instanceof EngineRequestException && $e->engineStatus === 404 && StoredBackupRefusal::code($e) === self::KEY_NOT_FOUND;
    }
}
