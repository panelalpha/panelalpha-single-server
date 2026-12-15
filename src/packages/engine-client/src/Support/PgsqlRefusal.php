<?php

namespace PanelAlpha\EngineClient\Support;

use Throwable;

/**
 * What an Engine refuses because a project or a backup holds PostgreSQL
 * databases (Engine 2.5.0, {@see \PanelAlpha\EngineClient\EngineFeatures::PGSQL_DATABASES}).
 * Such a backup is restored only into the project it was taken of, since a
 * new project could not be given the PostgreSQL users that sign in to its
 * databases. Facts only: the caller words them.
 *
 * - {@see self::RESTORE_INTO}, 422 on `backup`, `source.backup` or
 *   `source.name`: every way of making a project from such a backup; also a
 *   stored backup's inspect `refusal` and a task's `details.error_code`.
 * - {@see self::TEMPLATE}, 409 on `project`: such a project is not written as
 *   a template (also a task's `details.error_code`).
 * - {@see self::COPY}, 422 on `source.copy_databases`: an empty project is
 *   not filled with a copy of such a project unless `copy_databases` is false.
 *
 * Engine: core/app/System/Project/Backup/PgsqlNotCarried.php:15-27,
 * core/app/System/Project/Backup/RestoredDatabases.php:35,
 * core/app/Lib/Backup/Stored/StoredBackup.php:76-78,
 * core/app/Lib/Backup/Template/TemplateRestore.php:168-171 (`backup` named as the source's field), :208-209 (the task),
 * core/app/Lib/Backup/Template/TemplateCreation.php:31, :65, :77-85,
 * core/app/Lib/Project/ProjectFiller.php:89-91, :96-104,
 * core/app/Lib/Task/FailureCode.php:59-64 (a refusal's first code as the task's).
 */
final class PgsqlRefusal
{
    /** A backup or template holding PostgreSQL databases makes no new project. */
    public const string RESTORE_INTO = 'restore_into_pgsql_unsupported';

    /** A project with PostgreSQL databases is not saved as a template. */
    public const string TEMPLATE = 'template_pgsql_unsupported';

    /** A project with PostgreSQL databases does not fill another with its databases. */
    public const string COPY = 'copy_pgsql_unsupported';

    /** Every code above. */
    public const array ALL = [self::RESTORE_INTO, self::TEMPLATE, self::COPY];

    /** Whether `$code` is one of these refusals. */
    public static function is(?string $code): bool
    {
        return $code !== null && in_array($code, self::ALL, true);
    }

    /**
     * The code of a refused call when it is one of these: the answer's
     * `code`, else the first of its problems' that is; null for any other.
     */
    public static function of(Throwable $e): ?string
    {
        foreach (RefusalCodes::of($e) as $code) {
            if (self::is($code)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * The code of a failed task (`details.error_code`) when it is one of
     * these; null for any other.
     *
     * @param  array<string, mixed>  $task
     */
    public static function ofTask(array $task): ?string
    {
        $code = TaskOutcome::errorCode($task);

        return self::is($code) ? $code : null;
    }
}
