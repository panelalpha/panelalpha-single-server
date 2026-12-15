<?php

namespace Tests\Feature\EngineClient;

use PanelAlpha\ClientArea\Projects\StoredBackupFailure;
use PanelAlpha\ClientArea\Projects\TemplateInstallFailure;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\PgsqlRefusal;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What an Engine refuses because of PostgreSQL databases (Engine 2.5.0), and
 * the panel's words for it wherever it shows an Engine error.
 *
 * Contract (Engine 2.5.0):
 * - 422 `restore_into_pgsql_unsupported`: a backup holding PostgreSQL
 *   databases makes no new project. On `backup` for restore-into of a live
 *   project's backup or a kept backup, on `source.backup` / `source.name` for
 *   a create or fill from a stored backup or a template, as a stored backup's
 *   inspect `refusal`, and as a stored-backup task's `details.error_code`.
 * - 409 `template_pgsql_unsupported` on `project`: no template of a project
 *   with PostgreSQL databases, at the call and when the task starts.
 * - 422 `copy_pgsql_unsupported` on `source.copy_databases`: no fill with a
 *   copy of such a project unless `copy_databases` is false.
 */
final class PgsqlRefusalsTest extends TestCase
{
    /**
     * Each refusal as the Engine answers it: status, field, code.
     *
     * @return array<string, array{int, string, string, string}>
     */
    public static function refusals(): array
    {
        return [
            // Engine: core/app/System/Project/Backup/PgsqlNotCarried.php:24
            'restore into' => [422, 'backup', PgsqlRefusal::RESTORE_INTO, EngineText::PGSQL_BACKUP],
            // Engine: core/app/Lib/Backup/Template/TemplateCreation.php:83
            'template' => [409, 'project', PgsqlRefusal::TEMPLATE, EngineText::PGSQL_TEMPLATE_SAVE],
            // Engine: core/app/Lib/Project/ProjectFiller.php:102
            'copy' => [422, 'source.copy_databases', PgsqlRefusal::COPY, EngineText::PGSQL_COPY],
        ];
    }

    /** The Engine's refusal as the Engine client raises it: a 422 is a validation error, a 409 a request error. */
    private static function refused(int $status, string $field, string $code): EngineRequestException|EngineValidationException
    {
        $message = "Project 'shop' has PostgreSQL databases (shop_app), which /home/shop cannot carry.";
        $problems = [['field' => $field, 'code' => $code, 'message' => $message]];

        return $status === 422
            ? new EngineValidationException($message, [$field => [$message]], $problems)
            : new EngineRequestException($status, $message, null, null, $problems, $message);
    }

    public function test_the_engine_lists_its_postgresql_routes_as_a_feature(): void
    {
        // Engine: core/app/Lib/Host/ApiFeatures.php:71
        $this->assertSame('pgsql_databases', EngineFeatures::PGSQL_DATABASES);
    }

    #[DataProvider('refusals')]
    public function test_each_code_is_read_from_a_refused_call_and_from_a_failed_task(int $status, string $field, string $code, string $words): void
    {
        $this->assertSame($code, PgsqlRefusal::of(self::refused($status, $field, $code)));
        // Engine: core/app/Lib/Task/FailureCode.php:59-64, core/app/Models/Task.php:303-307 (the refusal's code as `details.error_code`)
        $this->assertSame($code, PgsqlRefusal::ofTask(['status' => 'failed', 'details' => ['error' => 'Refused.', 'error_code' => $code]]));

        $this->assertNull(PgsqlRefusal::of(self::refused(422, 'backup', 'restore_into_database_unsupported')));
        $this->assertNull(PgsqlRefusal::ofTask(['status' => 'failed', 'details' => ['error' => 'Refused.', 'error_code' => 'checksum_mismatch']]));
        $this->assertNull(PgsqlRefusal::ofTask(['status' => 'failed', 'details' => ['error' => 'Refused.']]));
    }

    #[DataProvider('refusals')]
    public function test_every_engine_error_the_panel_shows_reads_in_the_panels_words(int $status, string $field, string $code, string $words): void
    {
        $e = self::refused($status, $field, $code);

        // A REST or MCP tool, an Admin Area form or a job that shows the Engine's error.
        $this->assertSame($words, EngineErrors::message($e));
        $this->assertSame($words, EngineText::pgsql($code));
        if ($e instanceof EngineValidationException) {
            $this->assertSame([$field => [$words]], EngineErrors::validation($e)->errors());
            $this->assertSame($words, EngineErrors::problems($e)[0]['message']);
        }
        $this->assertNull(EngineText::pgsql('restore_into_database_unsupported'));
    }

    public function test_a_backup_with_postgresql_databases_reads_the_same_from_any_server(): void
    {
        $code = StoredBackupRefusal::RESTORE_INTO_PGSQL_UNSUPPORTED;
        $this->assertSame(PgsqlRefusal::RESTORE_INTO, $code);
        $this->assertContains($code, StoredBackupRefusal::ALL);
        $this->assertTrue(StoredBackupRefusal::isOfTheBackup($code));

        // Restore-into of a live or kept backup on its own server, and a stored backup's inspect, create or fill on another.
        $this->assertTrue(StoredBackupFailure::knows($code));
        $this->assertSame(EngineText::PGSQL_BACKUP, StoredBackupFailure::message($code, 'This backup holds PostgreSQL databases (shop_app).'));
        $this->assertSame(EngineText::PGSQL_BACKUP, StoredBackupFailure::refusal(self::refused(422, 'source.backup', $code)));
        // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:208-209 (a stored backup's task fails with the refusal's code)
        $this->assertSame(EngineText::PGSQL_BACKUP, StoredBackupFailure::task(['status' => 'failed', 'details' => ['error' => 'The backup 12 of shop holds PostgreSQL databases (shop_app).', 'error_code' => $code]]));
    }

    public function test_a_template_with_postgresql_databases_reads_as_the_templates(): void
    {
        // A template in the store, at the call and as the task's code.
        $this->assertSame(EngineText::PGSQL_TEMPLATE, TemplateInstallFailure::refusal(self::refused(422, 'source.name', PgsqlRefusal::RESTORE_INTO)));
        $this->assertSame(EngineText::PGSQL_TEMPLATE, TemplateInstallFailure::task("Template 'shop-v2' holds PostgreSQL databases.", PgsqlRefusal::RESTORE_INTO));
        // A template kept as a project copy, filled with a copy of it.
        $this->assertSame(EngineText::PGSQL_TEMPLATE, TemplateInstallFailure::copyRefusal(self::refused(422, 'source.copy_databases', PgsqlRefusal::COPY)));
        // Any other refusal of the copy reads as an Engine error.
        $other = new EngineRequestException(409, "Project 'site1' is not empty.", null, null, [['field' => 'source.type', 'code' => 'project_not_empty', 'message' => "Project 'site1' is not empty."]], "Project 'site1' is not empty.");
        $this->assertSame(EngineErrors::message($other), TemplateInstallFailure::copyRefusal($other));
    }
}
