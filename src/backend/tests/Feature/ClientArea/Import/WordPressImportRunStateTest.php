<?php

namespace Tests\Feature\ClientArea\Import;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Projects\RunState;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A failed WordPress import leaves the Engine's fresh WordPress ("Migrated
 * site") serving, so the project runs with errors and the warning says the import failed.
 */
final class WordPressImportRunStateTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_failed_import_runs_with_errors_and_names_the_failure(): void
    {
        $application = $this->importInto('wpimpfail', WordPressImport::FAILED, "The destination address is not allowed.\nsecond line");

        $this->assertSame('active', (string) $application->status);
        $this->assertSame(RunState::RUNNING_WITH_ERRORS, RunState::displayStatus($application));
        $warnings = RunState::warnings($application);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('The WordPress import failed', $warnings[0]);
        $this->assertStringContainsString('The destination address is not allowed.', $warnings[0]);
        $this->assertStringNotContainsString('second line', $warnings[0]);
    }

    public function test_a_failed_import_without_a_text_says_so(): void
    {
        $application = $this->importInto('wpimpfail2', WordPressImport::FAILED, null);

        $this->assertSame(['The WordPress import failed.'], RunState::warnings($application));
    }

    public function test_an_import_that_runs_or_finished_leaves_the_project_active(): void
    {
        $application = $this->importInto('wpimpok', WordPressImport::RUNNING, null);

        foreach ([WordPressImport::RUNNING, WordPressImport::COMPLETED, WordPressImport::CANCELLED] as $status) {
            WordPressImport::query()->where('application_id', $application->id)->update(['status' => $status]);
            $application = $application->fresh() ?? $application;

            $this->assertSame('active', RunState::displayStatus($application), $status);
            $this->assertSame([], RunState::warnings($application), $status);
        }
    }

    private function importInto(string $username, string $status, ?string $error): Application
    {
        $application = $this->syncedApplication(User::factory()->create(), $username);
        WordPressImport::query()->create([
            'application_id' => $application->id,
            'engine_migration_id' => 7,
            'method' => WordPressImport::METHOD_WP_ADMIN,
            'source_url' => 'https://old.example.org',
            'status' => $status,
            'error' => $error,
        ]);

        return $application->fresh() ?? $application;
    }
}
