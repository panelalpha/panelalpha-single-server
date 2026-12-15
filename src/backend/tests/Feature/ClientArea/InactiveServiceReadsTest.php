<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\ServiceReadGate;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Models\Application;
use Tests\TestCase;

/**
 * `RefuseInactiveServiceWrites` on the reads of the Client Area routes, with a
 * read gate that refuses (Community binds none that does; a paid edition binds
 * the service's status and tests it with its own services).
 *
 * A read that names a project of a refused service answers 403 before the
 * Engine is asked; the project itself (the page reads the service status from
 * it before going back to the list) stays readable, and so does a project
 * whose service the gate does not refuse.
 */
final class InactiveServiceReadsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_read_of_a_project_of_a_suspended_service_is_refused_but_the_project_itself(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => [
                $this->engineProject(10, 'site1'),
                $this->engineProject(11, 'site2'),
            ]]),
        ]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $site = Application::query()->where('engine_username', 'site1')->firstOrFail();
        $other = Application::query()->where('engine_username', 'site2')->firstOrFail();
        $this->app->instance(ServiceReadGate::class, new class([$site->id]) implements ServiceReadGate
        {
            /** @param  list<int>  $projects */
            public function __construct(private readonly array $projects) {}

            public function projectReadRefusal(Application $application): ?string
            {
                return in_array($application->id, $this->projects, true) ? ServiceStatusGate::SUSPENDED : null;
            }
        });
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index (no backups; the project's other reads answer an empty list too)
            'engine.example.com/*' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56-57 (the CA shows the refusal's `message`)
        $this->actingAs($user)->getJson("/api/projects/{$site->id}/wordpress/backups")
            ->assertForbidden()
            ->assertJsonPath('message', ServiceStatusGate::SUSPENDED);
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:159 (opened with `window.open`)
        // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:153-159 (the new tab shows the refusal's `message`)
        $this->actingAs($user)->getJson("/api/projects/{$site->id}/wordpress/backups/5/item/9/download")
            ->assertForbidden()
            ->assertJsonPath('message', ServiceStatusGate::SUSPENDED);
        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:48
        $this->actingAs($user)->getJson("/api/projects/{$site->id}/logs")->assertForbidden();
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/api/projects/site1/'));

        // The project page reads the project to learn its service status, then goes back to the list.
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (the project page reads the project first)
        $this->assertNotSame(403, $this->actingAs($user)->getJson("/api/projects/{$site->id}")->status());
        // A project of another service is read as before.
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        $this->actingAs($user)->getJson("/api/projects/{$other->id}/wordpress/backups")->assertOk();
    }
}
