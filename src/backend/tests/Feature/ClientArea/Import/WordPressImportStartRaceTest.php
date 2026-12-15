<?php

namespace Tests\Feature\ClientArea\Import;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Projects\WordPressImportService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Parallel import starts on one project that all pass the "no import yet"
 * check: the one that loses on the table's unique index gets the 422, not a 500.
 */
class WordPressImportStartRaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_start_whose_import_another_start_recorded_first_is_the_already_importing_422(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $service = app(WordPressImportService::class);
        $source = $service->adminSource('https://blog.example.org', 'admin', 'secret');

        $service->record($application, 'https://blog.example.org', $source);

        try {
            // The second start passed its check before the first insert: it reaches the insert itself.
            $service->record($application->fresh(), 'https://blog.example.org', $source);
            $this->fail('The second start was recorded.');
        } catch (QueryException $e) {
            $this->fail('The second start ended in a database error: '.$e->getMessage());
        } catch (ValidationException $e) {
            $this->assertSame(['A site is already imported or being imported into this project.'], array_merge(...array_values($e->errors())));
        }

        $this->assertSame(1, WordPressImport::query()->where('application_id', $application->id)->count());
    }
}
