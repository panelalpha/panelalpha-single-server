<?php

namespace PanelAlpha\EngineClient\Support;

use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Throwable;

/**
 * The stable codes an Engine refuses a restore from a backup store with: at
 * the call (`ProjectsApi::createFromStoredBackup()`,
 * `attachStoredBackup()`, `StoredBackupsApi`), in an inspect answer's
 * `refusal`, and as a failed task's `details.error_code`
 * ({@see TaskOutcome::errorCode()}). Facts only: the caller words them.
 *
 * Engine: core/app/Lib/Backup/Stored/StoredBackup.php:61 (refusal), :111-117 (the key's 409),
 * core/app/Lib/Backup/Stored/StoredBackups.php:97-128, :150 (store_unreachable),
 * core/app/Lib/Task/FailureCode.php:12, core/app/Lib/Backup/Template/TemplateRestore.php:198-212 (current).
 */
final class StoredBackupRefusal
{
    /** The folder has no manifest: deleted, or written before manifests existed (before Engine 2.5.0). */
    public const string STORED_BACKUP_NOT_FOUND = 'stored_backup_not_found';

    /** The manifest is not one the Engine takes, or describes another project or backup. */
    public const string MANIFEST_INVALID = 'manifest_invalid';

    /** A later Engine wrote the manifest in a schema this one does not know. */
    public const string MANIFEST_SCHEMA_UNSUPPORTED = 'manifest_schema_unsupported';

    /** The backup holds the files alone, or the databases alone. */
    public const string BACKUP_NOT_WHOLE = 'backup_not_whole';

    /** The writing Engine could not describe a part a restore reads. */
    public const string MANIFEST_INCOMPLETE = 'manifest_incomplete';

    /** An item the manifest lists is not in the folder, or not at its size. */
    public const string BACKUP_ITEMS_MISSING = 'backup_items_missing';

    /**
     * The backup holds PostgreSQL databases, so it is restored only into the
     * project it was taken of ({@see PgsqlRefusal::RESTORE_INTO}).
     */
    public const string RESTORE_INTO_PGSQL_UNSUPPORTED = PgsqlRefusal::RESTORE_INTO;

    /** `source.project` is not a project name, or `source.backup` not a backup id. */
    public const string SOURCE_BACKUP_INVALID = 'source_backup_invalid';

    /** The container named is not one of this Engine's. */
    public const string CONTAINER_NOT_FOUND = 'container_not_found';

    /** The Engine could not read the store. */
    public const string STORE_UNREACHABLE = 'store_unreachable';

    /** A database or MySQL user the new project needs already exists on the server. */
    public const string DATABASE_EXISTS = 'database_exists';

    /** A fill's project is not empty (any more). */
    public const string PROJECT_NOT_EMPTY = 'project_not_empty';

    /** A fill's project cannot take a source. */
    public const string PROJECT_NOT_ELIGIBLE = 'project_not_eligible';

    /** A fill's project is of the other runtime than the backup. */
    public const string SOURCE_KIND_MISMATCH = 'source_kind_mismatch';

    /** Task only: an item does not match the sha256 its manifest lists. */
    public const string CHECKSUM_MISMATCH = 'checksum_mismatch';

    /** Task only: an archive holds what no account may be given. */
    public const string ARCHIVE_UNSAFE = 'archive_unsafe';

    /** Task only: the manifest changed between the call and the task. */
    public const string BACKUP_CHANGED = 'backup_changed';

    /**
     * The manifest's secret values are sealed with a backup key this Engine
     * does not hold (409, with the `key_fingerprint` it needs:
     * {@see self::keyFingerprint()}). Set that key on the Engine
     * ({@see \PanelAlpha\EngineClient\Api\BackupKeyApi}) and ask again.
     *
     * Engine: core/app/Lib/Backup/Stored/StoredBackup.php:89 (keyRefusal), :111 (assertReadable).
     */
    public const string BACKUP_KEY_MISMATCH = 'backup_key_mismatch';

    /** Every code above. */
    public const array ALL = [
        self::STORED_BACKUP_NOT_FOUND,
        self::MANIFEST_INVALID,
        self::MANIFEST_SCHEMA_UNSUPPORTED,
        self::BACKUP_NOT_WHOLE,
        self::MANIFEST_INCOMPLETE,
        self::BACKUP_ITEMS_MISSING,
        self::RESTORE_INTO_PGSQL_UNSUPPORTED,
        self::SOURCE_BACKUP_INVALID,
        self::CONTAINER_NOT_FOUND,
        self::STORE_UNREACHABLE,
        self::DATABASE_EXISTS,
        self::PROJECT_NOT_EMPTY,
        self::PROJECT_NOT_ELIGIBLE,
        self::SOURCE_KIND_MISMATCH,
        self::CHECKSUM_MISMATCH,
        self::ARCHIVE_UNSAFE,
        self::BACKUP_CHANGED,
        self::BACKUP_KEY_MISMATCH,
    ];

    /**
     * The code of a refused call: the answer's `code`, else its first
     * problem's; null for a failure the Engine gave no code.
     */
    public static function code(Throwable $e): ?string
    {
        return RefusalCodes::of($e)[0] ?? null;
    }

    /**
     * The fingerprint of the backup key a refused call needs
     * ({@see self::BACKUP_KEY_MISMATCH}: `problems[].key_fingerprint`); null
     * for any other refusal, or one that names none. A failed task carries
     * the code alone.
     *
     * Engine: core/app/Lib/Backup/Stored/StoredBackup.php:117.
     */
    public static function keyFingerprint(Throwable $e): ?string
    {
        if (! $e instanceof EngineRequestException && ! $e instanceof EngineValidationException) {
            return null;
        }
        foreach ($e->problems as $problem) {
            $fingerprint = Payload::nullableString($problem['key_fingerprint'] ?? null);
            if (($problem['code'] ?? null) === self::BACKUP_KEY_MISMATCH && $fingerprint !== null && preg_match('/^[0-9a-f]{16}$/D', $fingerprint) === 1) {
                return $fingerprint;
            }
        }

        return null;
    }

    /**
     * Whether the backup itself can never be restored from the store as it
     * is, so asking again will not help; the others are the store, the
     * Engine or the target's.
     */
    public static function isOfTheBackup(?string $code): bool
    {
        return in_array($code, [
            self::STORED_BACKUP_NOT_FOUND,
            self::MANIFEST_INVALID,
            self::BACKUP_NOT_WHOLE,
            self::MANIFEST_INCOMPLETE,
            self::BACKUP_ITEMS_MISSING,
            self::RESTORE_INTO_PGSQL_UNSUPPORTED,
            self::CHECKSUM_MISMATCH,
            self::ARCHIVE_UNSAFE,
        ], true);
    }
}
