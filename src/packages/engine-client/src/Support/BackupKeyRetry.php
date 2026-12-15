<?php

namespace PanelAlpha\EngineClient\Support;

use Closure;
use PanelAlpha\EngineClient\Contracts\BackupKeySupplier;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * One more try for a call an Engine refused because it does not hold the
 * backup key a manifest is sealed with (409 `backup_key_mismatch`, with the
 * `key_fingerprint` it needs): when the host's {@see BackupKeySupplier} gives
 * the Engine that key, the call is sent again, once. Without a supplier, a
 * fingerprint or the key, the refusal is the caller's as it was.
 *
 * The Engine refuses before anything is made, so sending the call again
 * repeats nothing.
 *
 * Engine: core/app/Lib/Backup/Stored/StoredBackup.php:95 (assertReadable),
 * core/app/Lib/Backup/Template/TemplateRestore.php:67, core/app/Lib/Backup/Stored/ProjectBackupRestore.php:70.
 */
final class BackupKeyRetry
{
    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    public static function run(EngineClient $engine, Closure $call): mixed
    {
        try {
            return $call();
        } catch (EngineRequestException $e) {
            if (StoredBackupRefusal::code($e) !== StoredBackupRefusal::BACKUP_KEY_MISMATCH) {
                throw $e;
            }
            $fingerprint = StoredBackupRefusal::keyFingerprint($e);
            if ($fingerprint === null || ! self::supply($engine, $fingerprint)) {
                throw $e;
            }

            return $call();
        }
    }

    /** Whether the host gave the Engine the key; false without a host that keeps keys. */
    public static function supply(EngineClient $engine, string $fingerprint): bool
    {
        if (! app()->bound(BackupKeySupplier::class)) {
            return false;
        }

        return app(BackupKeySupplier::class)->supply($engine, $fingerprint);
    }
}
