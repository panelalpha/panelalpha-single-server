<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\ClientArea\Events\ProjectDeletedByUser;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Events\ProjectDomainDeleted;
use PanelAlpha\ClientArea\Hosting\HostGuard;
use PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;
use PanelAlpha\ClientArea\Support\EngineText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DELETE /projects/{id} (Engine DELETE E:, 409 when busy).
 * @see packages/client-area/src/apis/Instances.js (delete)
 * @see Engine core/routes/api.php:155 (DELETE /projects/{username})
 */
class ProjectDeleteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(User $user): Application
    {
        return $this->syncedApplication($user);
    }

    public function test_deletes_the_project_on_the_engine_and_locally(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1']])]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:59
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/projects/site1'));
    }

    /**
     * While one delete of the project runs, another is refused with 409 and
     * reaches no Engine.
     */
    public function test_a_second_delete_while_one_runs_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1']])]);

        $running = \Illuminate\Support\Facades\Cache::lock('client-area:project-delete:'.$application->id, 60);
        $this->assertTrue($running->get());
        Sleep::fake(syncWithCarbon: true);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(409)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonPath('message', sprintf(\PanelAlpha\ClientArea\Http\Controllers\Project\ProjectController::DELETE_RUNNING, 'site1'));

        Http::assertNothingSent();
        $this->assertDatabaseHas('applications', ['id' => $application->id]);

        // Once it is over, a delete runs.
        $running->release();
        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();
    }

    /**
     * A delete the Engine refuses as busy (a first deploy still runs) ends at
     * once, so another delete sent beside it gets the Engine's busy answer,
     * not "is being deleted" for a delete that never ran.
     */
    public function test_a_delete_beside_one_the_engine_refused_gets_the_busy_answer(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy (409 + ProjectBusyException)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => "Project 'site1' is busy: a deploy is running."], 409)]);

        $first = \Illuminate\Support\Facades\Cache::lock('client-area:project-delete:'.$application->id, 60);
        $this->assertTrue($first->get());
        Sleep::fake();
        Sleep::whenFakingSleep(static function () use ($first): void {
            $first->release();
        });

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:556
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(409)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding-flow.ts:1108
            ->assertJsonPath('message', EngineText::SAFE_REFUSAL);

        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    /** A delete that waited for one that went through finds no project left. */
    public function test_a_delete_beside_one_that_went_through_is_404(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake();

        $first = \Illuminate\Support\Facades\Cache::lock('client-area:project-delete:'.$application->id, 60);
        $this->assertTrue($first->get());
        Sleep::fake();
        Sleep::whenFakingSleep(static function () use ($first, $application): void {
            Application::query()->whereKey($application->id)->delete();
            $first->release();
        });

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:556
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertNotFound();

        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
    }

    public function test_deleting_a_project_tells_the_paid_admin_area(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1']])]);
        Event::fake([ProjectDeletedByUser::class]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        // The paid admin area's InstanceDeletedByUser follows this event.
        Event::assertDispatched(ProjectDeletedByUser::class, static fn (ProjectDeletedByUser $event): bool => $event->application->is($application));
    }

    public function test_deleting_a_project_reports_its_main_domain_gone(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['domain' => 'site1.example.com'])->save();

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1']])]);
        Event::fake([ProjectDomainDeleted::class]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        // The paid edition removes the main domain's DNS as the plan says.
        Event::assertDispatched(ProjectDomainDeleted::class, static fn (ProjectDomainDeleted $event): bool => $event->application->is($application)
            && $event->domain === 'site1.example.com'
            && $event->type === ProjectDomainCreated::MAIN);
    }

    public function test_delete_passes_the_long_engine_timeout(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The CA consumes the delete result in this response, so the call stays
        // synchronous but must get the long per-call timeout.
        $spy = $this->spyEngineTimeout($application);
        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1']])]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        $this->assertSame(EngineClient::LONG_TIMEOUT_SECONDS, $spy->requestedTimeout);
        // Pin the literal too, so changing the constant fails here.
        $this->assertSame(1700, EngineClient::LONG_TIMEOUT_SECONDS);
    }

    public function test_a_failed_staging_whose_destination_exists_is_deleted_on_the_engine(): void
    {
        $user = User::factory()->create();
        $parent = $this->application($user);

        // A staging the synchronizer kept after its creation failed.
        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'failed',
            'staging_of_id' => $parent->id,
            'staging_create_failed_at' => now(),
            'engine_payload' => ['details' => ['async_status' => ['staging' => 'failed']]],
        ]);

        // `async_status.staging = failed` does not prove the destination is
        // gone: the Engine marks the failure before it destroys the destination
        // (Jobs/CreateStaging.php:66-87), so the delete must still call the
        // Engine and treat its 404 as "already gone".
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:1310 -> UserController::show
            'engine.example.com/api/projects/site1-staging' => function ($request) {
                // Engine: core/app/Http/Controllers/UserController.php:1310 -> UserController::show
                if ($request->method() === 'GET') {
                    return Http::response(['data' => [
                        'username' => 'site1-staging',
                        'details' => ['async_status' => ['staging' => 'failed']],
                    ]]);
                }

                // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
                return Http::response(null, 404);
            },
        ]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        $this->assertDatabaseMissing('applications', ['id' => $staging->id]);
        $this->assertDatabaseHas('applications', ['id' => $parent->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/projects/site1-staging'));
    }

    public function test_a_failed_staging_whose_destination_is_gone_is_deleted_locally(): void
    {
        $user = User::factory()->create();
        $parent = $this->application($user);

        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'failed',
            'staging_of_id' => $parent->id,
            'staging_create_failed_at' => now(),
        ]);

        // Only a `show` 404 proves the destination is already gone, so the row
        // is dropped without an Engine teardown.
        // Engine: core/app/Http/Controllers/UserController.php:1310 -> UserController::show
        Http::fake(['engine.example.com/api/projects/site1-staging' => Http::response(null, 404)]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        $this->assertDatabaseMissing('applications', ['id' => $staging->id]);
        $this->assertDatabaseHas('applications', ['id' => $parent->id]);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /**
     * A `show` answer that is neither 200 nor 404 does not prove the destination
     * is gone (the Engine's show documents only 200/404); the delete must still
     * reach the Engine DELETE, whose 409 keeps the row.
     *
     * @return array<string, array{int}>
     */
    public static function showStatusesThatDoNotProveGone(): array
    {
        return [
            'forbidden' => [403],
            'conflict' => [409],
        ];
    }

    #[DataProvider('showStatusesThatDoNotProveGone')]
    public function test_a_failed_staging_whose_show_is_not_a_404_still_reaches_the_engine_delete(int $showStatus): void
    {
        $user = User::factory()->create();
        $parent = $this->application($user);

        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'failed',
            'staging_of_id' => $parent->id,
            'staging_create_failed_at' => now(),
        ]);

        Http::fake([
            'engine.example.com/api/projects/site1-staging' => function ($request) use ($showStatus) {
                if ($request->method() === 'GET') {
                    // Defensive (not an Engine shape): UserController::show documents only 200 and 404; a 403/409 is exercised to prove it never stands in for the proving 404.
                    return Http::response(['message' => 'Not allowed.'], $showStatus);
                }

                // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy (409 + ProjectBusyException)
                return Http::response(['message' => 'Project is busy'], 409);
            },
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(409);

        $this->assertDatabaseHas('applications', ['id' => $staging->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/projects/site1-staging'));
    }

    public function test_a_creating_staging_is_deleted_on_the_engine(): void
    {
        $user = User::factory()->create();
        $parent = $this->application($user);

        // A still-running copy has a destination on the Engine, so the delete
        // goes to the Engine; only a row the Engine already dropped is local.
        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'pending',
            'staging_of_id' => $parent->id,
            'staging_creating_at' => now(),
        ]);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1-staging' => Http::response(['data' => ['username' => 'site1-staging']])]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        $this->assertDatabaseMissing('applications', ['id' => $staging->id]);
        $this->assertDatabaseHas('applications', ['id' => $parent->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/projects/site1-staging'));
    }

    public function test_a_staging_whose_cap_ended_is_deleted_on_the_engine(): void
    {
        $user = User::factory()->create();
        $parent = $this->application($user);

        // The watcher's cap ended the creating marker without setting the
        // confirmed-failure marker, so the destination is
        // still on the Engine and the delete must go there.
        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'failed',
            'staging_of_id' => $parent->id,
            'staging_creating_at' => null,
            'staging_create_failed_at' => null,
        ]);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1-staging' => Http::response(['data' => ['username' => 'site1-staging']])]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        $this->assertDatabaseMissing('applications', ['id' => $staging->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/projects/site1-staging'));
    }

    public function test_a_creating_staging_delete_bubbles_the_engine_409(): void
    {
        $user = User::factory()->create();
        $parent = $this->application($user);

        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'pending',
            'staging_of_id' => $parent->id,
            'staging_creating_at' => now(),
        ]);

        // The Engine refuses to delete a project whose copy task is running; the
        // retry/delete menu must keep the row.
        // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
        Http::fake(['engine.example.com/api/projects/site1-staging' => Http::response(['message' => 'The project is busy.'], 409)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(409);

        $this->assertDatabaseHas('applications', ['id' => $staging->id]);
    }

    public function test_delete_removes_the_provider_webhook_too(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', [
            'details' => ['git_repo' => 'https://github.com/acme/site'],
        ]);
        $application->forceFill([
            'git_token' => 'ghp_token',
            'git_provider' => 'github',
            'git_webhook_id' => '555',
        ])->save();

        // The provider client validates the repository host first; fake the
        // guard so the test never resolves a name.
        $this->app->instance(HostGuard::class, new class implements HostGuard
        {
            public function assertAllowed(string $host): void {}

            public function allows(string $host): bool
            {
                return true;
            }

            public function validatedAddresses(string $host): array
            {
                return [$host];
            }
        });

        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
            'engine.example.com/api/projects/site1' => Http::response(null, 204),
            // External: GitHub REST API DELETE /repos/{owner}/{repo}/hooks/{id}
            'api.github.com/*' => Http::response(null, 204),
        ]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        // The provider hook is the panel's to remove.
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'https://api.github.com/repos/acme/site/hooks/555');
    }

    public function test_delete_keeps_the_provider_webhook_when_the_engine_refuses(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', [
            'details' => ['git_repo' => 'https://github.com/acme/site'],
        ]);
        $application->forceFill([
            'git_token' => 'ghp_token',
            'git_provider' => 'github',
            'git_webhook_id' => '555',
        ])->save();

        $this->app->instance(HostGuard::class, new class implements HostGuard
        {
            public function assertAllowed(string $host): void {}

            public function allows(string $host): bool
            {
                return true;
            }

            public function validatedAddresses(string $host): array
            {
                return [$host];
            }
        });

        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
            'engine.example.com/api/projects/site1' => Http::response(['message' => 'busy'], 500),
            // External: GitHub REST API DELETE /repos/{owner}/{repo}/hooks/{id}
            'api.github.com/*' => Http::response(null, 204),
        ]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(502);

        // Persist-after-accept extends to third parties: the provider hook stays
        // until the Engine accepted the delete.
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE'
            && str_contains($request->url(), 'api.github.com'));
        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    public function test_a_project_with_a_staging_is_refused_before_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Application::query()->create([
            'engine_id' => $application->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'active',
            'staging_of_id' => $application->id,
        ]);

        // The Engine would answer 500; the panel answers the old 422 with the
        // old text (messages.php:167).
        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonPath('errors.0.0', 'Cannot remove instance with existing staging instance.');

        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE');
        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    public function test_delete_with_the_final_confirmation_is_accepted(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(null, 204)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['confirm' => true])
            ->assertOk();

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
    }

    /** The dialog's third box is required too: an API client that leaves it out cannot delete a project. */
    public function test_delete_without_the_final_confirmation_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(null, 204)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonValidationErrors('confirm');

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    /** The Delete Staging dialog asks for the same confirmation, so the staging delete needs it. */
    public function test_a_staging_copy_delete_needs_the_final_confirmation(): void
    {
        $user = User::factory()->create();
        $parent = $this->application($user);

        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'active',
            'staging_of_id' => $parent->id,
        ]);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1-staging' => Http::response(null, 204)]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonValidationErrors('confirm');

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
        $this->assertDatabaseHas('applications', ['id' => $staging->id]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        $this->assertDatabaseMissing('applications', ['id' => $staging->id]);
        $this->assertDatabaseHas('applications', ['id' => $parent->id]);
    }

    public function test_engine_409_is_passed_through(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => 'Project is busy'], 409)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(409);

        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    /** A busy delete asked to wait is accepted and left to DeleteProjectJob. */
    public function test_a_busy_delete_asked_to_defer_is_accepted_and_queued(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        Event::fake([ProjectDeletedByUser::class]);
        // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => 'The project is busy.'], 409)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", [
                'remove_data' => true,
                'remove_database' => true,
                'confirm' => true,
                'defer_while_busy' => true,
            ])
            ->assertStatus(202)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:59
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('applications', ['id' => $application->id]);
        Queue::assertPushed(DeleteProjectJob::class, fn (DeleteProjectJob $job): bool => $job->applicationId === $application->id);
        Event::assertNotDispatched(ProjectDeletedByUser::class);
    }

    public function test_the_defer_flag_does_not_change_a_delete_the_engine_accepts(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(null, 204)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", [
                'remove_data' => true,
                'remove_database' => true,
                'confirm' => true,
                'defer_while_busy' => true,
            ])
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:59
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
        Queue::assertNotPushed(DeleteProjectJob::class);
    }

    public function test_the_defer_flag_does_not_queue_a_delete_a_read_only_backup_store_refuses(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        $message = "Backup container 'mirror' is read-only: the project's backups are kept in it. Nothing is written into it or deleted from it until `read_only` is turned off.";
        // Engine: core/app/Exceptions/Handler.php:105 -> readOnlyContainer (409 `backup_container_read_only`), core/app/Http/Controllers/UserController.php:1413
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => $message, 'code' => 'backup_container_read_only', 'problems' => [['field' => 'container', 'code' => 'backup_container_read_only', 'message' => $message]]], 409)]);

        $response = $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", [
                'remove_data' => true,
                'remove_database' => true,
                'confirm' => true,
                'defer_while_busy' => true,
            ]);

        // Waiting does not lift this refusal: it is the answer, not a queued retry.
        $response->assertStatus(409);
        $this->assertStringContainsString('read-only', (string) $response->json('message'));
        $this->assertDatabaseHas('applications', ['id' => $application->id]);
        Queue::assertNotPushed(DeleteProjectJob::class);
    }

    public function test_the_defer_flag_only_defers_a_busy_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => 'boom'], 500)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", [
                'remove_data' => true,
                'remove_database' => true,
                'confirm' => true,
                'defer_while_busy' => true,
            ])
            ->assertStatus(502);

        $this->assertDatabaseHas('applications', ['id' => $application->id]);
        Queue::assertNotPushed(DeleteProjectJob::class);
    }

    /** The final confirmation stays required: the flag only changes the busy answer. */
    public function test_the_defer_flag_does_not_bypass_the_confirmation(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['defer_while_busy' => true])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonValidationErrors(['confirm']);

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
        Queue::assertNotPushed(DeleteProjectJob::class);
        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    public function test_an_unreachable_engine_is_503_and_keeps_the_mirror(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake(['engine.example.com/*' => fn () => throw new ConnectionException('down')]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(503);

        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    /**
     * The Engine went away in the middle of the delete, which may have taken the
     * site and left its files: the delete goes on once the Engine answers.
     */
    public function test_a_delete_the_engine_cut_off_is_finished_later(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // Defensive (not an Engine shape): Guzzle ConnectException handler context, cURL error 52 (the Engine core was killed)
        $dropped = new ConnectException('cURL error 52: Empty reply from server', new PsrRequest('DELETE', 'https://engine.example.com/api/projects/site1'), null, ['errno' => 52]);
        Http::fake(['engine.example.com/*' => fn () => throw new ConnectionException($dropped->getMessage(), 0, $dropped)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(202)
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:577 (a 2xx is the delete done)
            ->assertJson(['success' => true]);

        Queue::assertPushed(DeleteProjectJob::class, static fn (DeleteProjectJob $job): bool => $job->applicationId === $application->id);
        $this->assertTrue(PendingProjectDelete::deferred($application->id));
        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    public function test_engine_404_still_cleans_up_the_mirror(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => 'Not found'], 404)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
    }

    public function test_delete_unknown_project_is_404(): void
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => []])]);

        $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson('/api/projects/999', ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertNotFound();
    }

    public function test_delete_requires_authentication(): void
    {
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
        $this->deleteJson('/api/projects/1', ['remove_data' => true, 'remove_database' => true, 'confirm' => true])->assertUnauthorized();
    }
}
