<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\BackupKey\BackupKeys;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use PanelAlpha\EngineClient\Support\PgsqlRefusal;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;

/**
 * What the customer reads when a site could not be made from a template in
 * the template store: the Engine's refusal of the call (by its code), or the
 * error of the restore task, by its `details.error_code` where the Engine sends
 * one. A template that lost its manifest is refused at the call
 * (`template_not_found`); one with bad checksums or a lost file only shows as
 * a failed restore task. Both read as a damaged template. A template with
 * PostgreSQL databases reads {@see EngineText::PGSQL_TEMPLATE}.
 */
final class TemplateInstallFailure
{
    /** The Engine's refusal codes this class words itself, with their message key. */
    private const array CODES = [
        'template_not_found' => 'template_missing',
        'manifest_invalid' => 'template_damaged',
        'manifest_schema_unsupported' => 'template_schema_unsupported',
        'template_name_invalid' => 'template_missing',
        'container_not_found' => 'template_store_unreachable',
        'store_unreachable' => 'template_store_unreachable',
        'source_kind_mismatch' => 'template_other_kind',
        'project_not_empty' => 'template_project_not_empty',
        'project_not_eligible' => 'template_project_not_empty',
    ];

    /**
     * The Engine's code of a refusal: the answer's `code`, else its first
     * problem's.
     */
    public static function code(EngineException|EngineValidationException|ProjectProtectedException $e): ?string
    {
        if ($e instanceof EngineRequestException && $e->engineCode !== null) {
            return $e->engineCode;
        }
        if ($e instanceof EngineRequestException || $e instanceof EngineValidationException) {
            return Payload::nullableString(Payload::object($e->problems[0] ?? null)['code'] ?? null);
        }

        return null;
    }

    /** Whether the Engine could not read the template store just now. */
    public static function storeUnreachable(EngineException|EngineValidationException|ProjectProtectedException $e): bool
    {
        return self::code($e) === 'store_unreachable';
    }

    /** A refused call. */
    public static function refusal(EngineException|EngineValidationException|ProjectProtectedException $e): string
    {
        if (PgsqlRefusal::of($e) !== null) {
            return EngineText::PGSQL_TEMPLATE;
        }
        if (self::code($e) === StoredBackupRefusal::BACKUP_KEY_MISMATCH) {
            // Sealed with a backup key the server lacks and the panel could not give it.
            return BackupKeys::mismatchMessage(StoredBackupRefusal::keyFingerprint($e));
        }
        $key = self::CODES[self::code($e) ?? ''] ?? null;

        return $key === null ? EngineErrors::message($e) : Payload::string(__('client-area::general.'.$key));
    }

    /**
     * A refused fill with a copy of the template's project (a template kept
     * as a project copy, not in the store): a copy with PostgreSQL databases
     * (`copy_pgsql_unsupported`) reads as the template's; any other refusal
     * as the Client Area words an Engine error.
     */
    public static function copyRefusal(EngineException|EngineValidationException|ProjectProtectedException $e): string
    {
        return PgsqlRefusal::of($e) !== null ? EngineText::PGSQL_TEMPLATE : EngineErrors::message($e);
    }

    /** A failed task's `details.error_code` with its message key; the codes of a refused call are in {@see self::CODES}. */
    private const array TASK_CODES = [
        'checksum_mismatch' => 'template_damaged',
        'archive_unsafe' => 'template_damaged',
        'backup_items_missing' => 'template_damaged',
        'template_changed' => 'template_changed',
    ];

    /**
     * A failed restore task: its stable `details.error_code` (Engine 2.5.0),
     * else, for a failure or an Engine without one, its sentence
     * `details.error`, matched by its wording where the panel has words of
     * its own.
     */
    public static function task(?string $error, ?string $code = null, ?string $keyFingerprint = null): ?string
    {
        if ($code === StoredBackupRefusal::BACKUP_KEY_MISMATCH) {
            // The task's `details.key_fingerprint` where the Engine sends it, else the one its sentence names.
            return BackupKeys::mismatchMessage($keyFingerprint ?? BackupKeys::fingerprintIn($error));
        }
        if (PgsqlRefusal::is($code)) {
            return EngineText::PGSQL_TEMPLATE;
        }
        $key = $code === null ? null : (self::TASK_CODES[$code] ?? self::CODES[$code] ?? null);
        if ($key !== null) {
            return Payload::string(__('client-area::general.'.$key));
        }
        if ($error === null || $error === '') {
            return null;
        }
        if (stripos($error, 'checksum mismatch') !== false || stripos($error, 'backup object not found') !== false) {
            return Payload::string(__('client-area::general.template_damaged'));
        }
        if (stripos($error, 'changed since this task was queued') !== false) {
            return Payload::string(__('client-area::general.template_changed'));
        }

        // The error can name the account's home paths, which the customer must not see.
        return EngineText::sanitize($error);
    }
}
