<?php

namespace Tests\Feature\ClientArea\Projects;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Http\Controllers\Project\ProjectController;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A write to a project whose delete is under way answers the panel's own 409
 * for a second delete, without an Engine call: the Engine's half-removed
 * project would answer a misleading "has no main domain".
 */
final class WriteDuringDeleteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_project_write_during_its_delete_answers_the_delete_409(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressProject($user);
        PendingProjectDelete::mark($application->id);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => 'h26a-lead-raced'])
            ->assertStatus(409)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/DetailsView.vue:283 (the error message)
            ->assertJsonPath('message', sprintf(ProjectController::DELETE_RUNNING, 'wpsite'));

        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
        $this->assertNotSame('h26a-lead-raced', $application->fresh()?->name);
    }

    /** Guard: once the delete is over (or refused), the write goes through. */
    public function test_a_project_write_without_a_delete_reaches_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressProject($user);
        PendingProjectDelete::mark($application->id);
        PendingProjectDelete::forget($application->id);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:158
            'engine.example.com/api/projects/wpsite/wp/options/blogname*' => Http::response(['data' => ['value' => 'My Shop']]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => 'My Shop'])
            ->assertOk();
    }

    private function wordPressProject(User $user): Application
    {
        Http::preventStrayRequests();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }
}
