<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\BackupKey\BackupKeys;
use PanelAlpha\ClientArea\Provisioning\CrossServerRefusal;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Support\StoredBackup;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;
use PanelAlpha\EngineClient\Support\TaskOutcome;
use Throwable;

/**
 * What the customer or the admin reads when a project could not be made from
 * a backup another server took (a restore or a copy onto another server): why
 * the store cannot be shared, the Engine's refusal of the backup by its code
 * ({@see StoredBackupRefusal}), or the failure of the restore task by its
 * `details.error_code`. An Engine's own sentence is only used for a failure it
 * gave no code, with the account's paths removed. A backup sealed with a
 * backup key the server lacks (`backup_key_mismatch`) reads with the key's
 * fingerprint ({@see BackupKeys::mismatchMessage()}): it reaches the user only
 * when the panel does not keep that key. A backup with PostgreSQL databases
 * (`restore_into_pgsql_unsupported`) reads {@see EngineText::PGSQL_BACKUP}.
 * Also the note that says what such a restore does not bring back
 * ({@see self::note()}).
 */
final class StoredBackupFailure
{
    /** Each refusal code with its message key in `client-area::general`. */
    private const array CODES = [
        StoredBackupRefusal::STORED_BACKUP_NOT_FOUND => 'stored_backup_not_found',
        StoredBackupRefusal::MANIFEST_INVALID => 'stored_manifest_invalid',
        StoredBackupRefusal::MANIFEST_SCHEMA_UNSUPPORTED => 'stored_manifest_schema_unsupported',
        StoredBackupRefusal::BACKUP_NOT_WHOLE => 'stored_backup_not_whole',
        StoredBackupRefusal::MANIFEST_INCOMPLETE => 'stored_manifest_incomplete',
        StoredBackupRefusal::BACKUP_ITEMS_MISSING => 'stored_backup_items_missing',
        StoredBackupRefusal::SOURCE_BACKUP_INVALID => 'stored_backup_not_found',
        StoredBackupRefusal::CONTAINER_NOT_FOUND => 'stored_store_unreachable',
        StoredBackupRefusal::STORE_UNREACHABLE => 'stored_store_unreachable',
        StoredBackupRefusal::DATABASE_EXISTS => 'stored_database_exists',
        StoredBackupRefusal::PROJECT_NOT_EMPTY => 'stored_project_not_empty',
        StoredBackupRefusal::PROJECT_NOT_ELIGIBLE => 'stored_project_not_empty',
        StoredBackupRefusal::SOURCE_KIND_MISMATCH => 'stored_other_kind',
        StoredBackupRefusal::CHECKSUM_MISMATCH => 'stored_backup_damaged',
        StoredBackupRefusal::ARCHIVE_UNSAFE => 'stored_backup_damaged',
        StoredBackupRefusal::BACKUP_CHANGED => 'stored_backup_changed',
        StoredBackupRefusal::BACKUP_KEY_MISMATCH => 'stored_backup_key_mismatch',
    ];

    /**
     * The refusals worded by a sentence the other flows share
     * ({@see EngineText}): a backup with PostgreSQL databases makes no new
     * project, whichever server took it or keeps it.
     */
    private const array SHARED = [
        StoredBackupRefusal::RESTORE_INTO_PGSQL_UNSUPPORTED => EngineText::PGSQL_BACKUP,
    ];

    /** Whether this class words the code itself. */
    public static function knows(?string $code): bool
    {
        return $code !== null && (isset(self::CODES[$code]) || isset(self::SHARED[$code]));
    }

    /** The message of a code; `$fallback` (an Engine sentence) for one this class does not word. */
    public static function message(?string $code, ?string $fallback = null): string
    {
        $key = $code === null ? null : (self::CODES[$code] ?? null);
        if ($code === StoredBackupRefusal::BACKUP_KEY_MISMATCH) {
            // The Engine's sentence names the key it lacks; the panel could not give it ({@see BackupKeys::supply()}).
            return BackupKeys::mismatchMessage(BackupKeys::fingerprintIn($fallback));
        }
        if ($key !== null) {
            return Payload::string(__('client-area::general.'.$key));
        }
        if ($code !== null && isset(self::SHARED[$code])) {
            return self::SHARED[$code];
        }

        return $fallback !== null && $fallback !== '' ? EngineText::sanitize($fallback) : Payload::string(__('client-area::general.stored_backup_failed'));
    }

    /** A refused call (the inspect, the create or the fill). */
    public static function refusal(Throwable $e): string
    {
        $code = StoredBackupRefusal::code($e);
        if ($code === StoredBackupRefusal::BACKUP_KEY_MISMATCH) {
            return BackupKeys::mismatchMessage(StoredBackupRefusal::keyFingerprint($e));
        }

        return self::knows($code) ? self::message($code) : EngineErrors::message($e);
    }

    /**
     * A failed restore task: its `details.error_code`, else, for an Engine
     * that sent none, its sentence matched by its wording, else the sentence.
     *
     * @param  array<string, mixed>  $task
     */
    public static function task(array $task): ?string
    {
        $code = TaskOutcome::errorCode($task);
        $error = TaskOutcome::error($task);
        if ($code === StoredBackupRefusal::BACKUP_KEY_MISMATCH) {
            // The task's own field first, else the fingerprint its sentence names.
            return BackupKeys::mismatchMessage(TaskOutcome::keyFingerprint($task) ?? BackupKeys::fingerprintIn($error));
        }
        if (self::knows($code)) {
            return self::message($code, $error);
        }
        if ($error === null) {
            return null;
        }
        if (stripos($error, 'checksum mismatch') !== false) {
            return self::message(StoredBackupRefusal::CHECKSUM_MISMATCH);
        }
        if (stripos($error, 'changed since this task was queued') !== false) {
            return self::message(StoredBackupRefusal::BACKUP_CHANGED);
        }

        // The error can name the account's home paths, which the customer must not see.
        return EngineText::sanitize($error);
    }

    /** Why the backup's store cannot be read on the other server. */
    public static function crossServer(CrossServerRefusal $e): string
    {
        return match ($e->reason) {
            CrossServerRefusal::ENGINE_OUTDATED => Payload::string(__('client-area::general.other_server_engine_outdated')),
            CrossServerRefusal::STORE_UNREACHABLE => trim(Payload::string(__('client-area::general.other_server_store_unreachable')).' '.EngineText::sanitize((string) $e->detail)),
            default => Payload::string(__('client-area::general.other_server_local')),
        };
    }

    /**
     * What a restore from a store did not bring back, as a sentence for the
     * result: the parts this backup's project really had and the panel did not
     * set again ({@see CrossServerRestore::settle()}), or the general reminder
     * when the manifest could not be read; then what the panel did set again.
     *
     * @param  list<string>  $notRestored  keys of {@see StoredBackup::NOT_RESTORED}
     * @param  array{php_version?: string|null, cron_jobs?: int, extra_domains?: list<string>}|null  $restored  what was set again; null before the restore ran
     */
    public static function note(array $notRestored, ?array $restored = null): string
    {
        $items = [];
        foreach (StoredBackup::NOT_RESTORED as $key) {
            if (in_array($key, $notRestored, true)) {
                $items[] = Payload::string(__('client-area::general.not_restored.'.$key));
            }
        }
        $note = match (true) {
            $items !== [] => Payload::string(__('client-area::general.restored_elsewhere_note', ['items' => implode(', ', $items)])),
            $restored !== null => Payload::string(__('client-area::general.restored_elsewhere_note_complete')),
            default => Payload::string(__('client-area::general.restored_elsewhere_note_general')),
        };

        $again = [];
        $version = $restored['php_version'] ?? null;
        if ($version !== null) {
            $again[] = Payload::string(__('client-area::general.restored_again_items.php_version', ['version' => $version]));
        }
        $jobs = $restored['cron_jobs'] ?? 0;
        if ($jobs > 0) {
            $again[] = Payload::string(__('client-area::general.restored_again_items.cron_jobs', ['count' => $jobs]));
        }
        $domains = $restored['extra_domains'] ?? [];
        if ($domains !== []) {
            $again[] = Payload::string(__('client-area::general.restored_again_items.extra_domains', ['domains' => implode(', ', $domains)]));
        }

        return $again === [] ? $note : $note.' '.Payload::string(__('client-area::general.restored_again', ['items' => implode(', ', $again)]));
    }
}
