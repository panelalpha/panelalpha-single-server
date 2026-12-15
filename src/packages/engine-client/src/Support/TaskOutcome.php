<?php

namespace PanelAlpha\EngineClient\Support;

/**
 * What an Engine task (`GET /tasks/{id}`) says of how it ended, beside its
 * `status`: a failed task carries the reason as the sentence `details.error`
 * and, when the failure has a stable code, as `details.error_code` (Engine
 * 2.5.0; `checksum_mismatch`, `template_changed`, `backup_changed`,
 * `stored_backup_not_found`…). Match the code, never the sentence; a failure
 * without a code, and every failure of an older Engine, has none. The task of
 * a create or a fill from a template or a stored backup also carries
 * `details.domain`, the project's domain, allocated when none was sent.
 *
 * Engine: core/app/Models/Task.php:298 (markFailed), core/app/Lib/Task/FailureCode.php:12,
 * core/app/Lib/Backup/Template/TemplateRestore.php:233 (`domain`).
 */
final class TaskOutcome
{
    /**
     * @param  array<string, mixed>  $task
     */
    public static function errorCode(array $task): ?string
    {
        return self::detail($task, 'error_code');
    }

    /**
     * @param  array<string, mixed>  $task
     */
    public static function error(array $task): ?string
    {
        return self::detail($task, 'error');
    }

    /**
     * The fingerprint of the backup key a task that failed with
     * `backup_key_mismatch` needs (`details.key_fingerprint`); null on an
     * Engine that does not send it, whose sentence names the key instead.
     *
     * @param  array<string, mixed>  $task
     */
    public static function keyFingerprint(array $task): ?string
    {
        $fingerprint = self::detail($task, 'key_fingerprint');

        return $fingerprint !== null && preg_match('/^[0-9a-f]{16}$/D', $fingerprint) === 1 ? $fingerprint : null;
    }

    /**
     * @param  array<string, mixed>  $task
     */
    public static function domain(array $task): ?string
    {
        return self::detail($task, 'domain');
    }

    /**
     * A string in the task's `details`; null when it is missing, not a string or empty.
     *
     * @param  array<string, mixed>  $task
     */
    private static function detail(array $task, string $key): ?string
    {
        $value = Payload::nullableString(Payload::object($task['details'] ?? null)[$key] ?? null);

        return $value === '' ? null : $value;
    }
}
