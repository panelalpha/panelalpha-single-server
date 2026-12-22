<?php

namespace Tests\Feature\ClientArea\Import;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob;
use PanelAlpha\ClientArea\Jobs\WordPress\StartWordPressImportJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * "Cancel Migration" while the Engine still creates the import's project, which
 * it refuses to delete until then: the cancel is accepted, the delete follows
 * once the project is free, and the old site is never touched.
 */
final class CancelImportTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private User $user;

    private Application $site;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Notification::fake();
        $this->user = User::factory()->create();
        $this->site = $this->domainStepProject($this->user);
    }

    /**
     * @return array<string, array{string, string|null, int}> the project's status, its import's status, the answer
     */
    public static function projects(): array
    {
        return [
            'an import that waits for its project' => ['pending', WordPressImport::STARTING, 202],
            'an import that runs' => ['active', WordPressImport::RUNNING, 202],
            'the empty project before its import' => ['pending', null, 202],
            'a project whose import ended' => ['active', WordPressImport::COMPLETED, 409],
            'a project with no import' => ['active', null, 409],
        ];
    }

    #[DataProvider('projects')]
    public function test_a_cancel_on_a_busy_project_is_accepted_only_while_it_is_set_up(string $project, ?string $import, int $status): void
    {
        $this->site->update(['status' => $project]);
        if ($import !== null) {
            $this->import($import);
        }
        $this->engineIsBusy();

        $this->actingAs($this->user)
        // CA: src/frontend/client-area/src/entities/project/instance-row-actions.ts:575 (Cancel Migration, Cancel Installation)
            ->deleteJson("/api/projects/{$this->site->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus($status);

        Queue::assertPushed(DeleteProjectJob::class, $status === 202 ? 1 : 0);
        $this->assertSame($status === 202, PendingProjectDelete::deferred($this->site->id));
    }

    public function test_a_cancelled_import_is_not_started_and_sends_no_failure(): void
    {
        $import = $this->import(WordPressImport::STARTING);
        $this->engineIsIdle();
        PendingProjectDelete::defer($this->site->id);

        (new StartWordPressImportJob($this->site->id))->handle();

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
        Notification::assertNothingSent();
        $import->refresh();
        $this->assertSame([WordPressImport::FAILED, StartWordPressImportJob::CANCELLED], [$import->status, $import->error]);
        $this->assertNotNull($import->source, 'a project whose delete is refused after all can retry its import');
    }

    public function test_an_import_whose_project_was_deleted_while_it_waited_is_not_started(): void
    {
        $this->import(WordPressImport::STARTING);
        Http::fake(['engine.example.com/api/tasks*' => function () {
            $this->site->delete();

            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index
            return Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]);
        }]);

        (new StartWordPressImportJob($this->site->id))->handle();

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
        Notification::assertNothingSent();
    }

    private function import(string $status): WordPressImport
    {
        return WordPressImport::query()->create([
            'application_id' => $this->site->id,
            'method' => WordPressImport::METHOD_WP_ADMIN,
            'source_url' => 'https://blog.example.org',
            'status' => $status,
            'source' => ['url' => 'https://blog.example.org', 'method' => 'wp_admin', 'username' => 'admin', 'password' => 'Secret-pass-1'],
        ]);
    }

    private function engineIsBusy(): void
    {
        // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => "Project 'site1' is busy: deploy task 3 is running. Cancel task 3 or wait for it to finish."], 409)]);
    }

    private function engineIsIdle(): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (no queued or running task of the project)
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]])]);
    }
}
