<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use PanelAlpha\ClientArea\Projects\ProjectService;
use Tests\TestCase;

/**
 * While a deferred delete of a project is pending (the Engine said
 * busy, the Client Area got its 202 and DeleteProjectJob finishes it), the
 * install that delete ends sends no "Installation of X failed": no bell row
 * and no broadcast to the user's other tabs. Every other notification of the
 * project is delivered.
 */
class PendingDeleteNotificationTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string OTHER_TYPE = 'user.instance.redeploy_failed';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Notification::fake();
    }

    public function test_an_install_failure_of_a_project_whose_delete_is_pending_is_not_delivered(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->deferDelete($user, $application);

        ClientAreaNotificationRequested::dispatch($application->refresh(), InstallWordPressJob::FAILED_TYPE, message: 'The install was stopped.', isError: true);

        Notification::assertNotSentTo($user, ApplicationNotification::class);
    }

    public function test_other_notifications_of_a_project_whose_delete_is_pending_are_delivered(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->deferDelete($user, $application);

        ClientAreaNotificationRequested::dispatch($application->refresh(), self::OTHER_TYPE, message: 'boom', isError: true);

        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $n): bool => $n->type === self::OTHER_TYPE);
    }

    public function test_an_install_failure_without_a_pending_delete_is_delivered(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        ClientAreaNotificationRequested::dispatch($application, InstallWordPressJob::FAILED_TYPE, message: 'The install failed.', isError: true);

        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $n): bool => $n->type === InstallWordPressJob::FAILED_TYPE);
    }

    public function test_a_delete_the_engine_refuses_for_good_delivers_install_failures_again(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->deferDelete($user, $application);

        // The tail ends on a refusal waiting does not lift: the project stays.
        $this->engineRefusesForGood = true;
        (new DeleteProjectJob($application->id))->handle(app(ProjectService::class));
        $this->assertDatabaseHas('applications', ['id' => $application->id]);

        ClientAreaNotificationRequested::dispatch($application->refresh(), InstallWordPressJob::FAILED_TYPE, message: 'The install failed.', isError: true);

        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $n): bool => $n->type === InstallWordPressJob::FAILED_TYPE);
    }

    /**
     * The Client Area's Cancel Installation deletes the project at
     * once; the install still running fails while the Engine tears the project
     * down ("Project not found"), before the delete answers. That failure is
     * not delivered either.
     */
    public function test_an_install_failure_while_the_engine_deletes_the_project_is_not_delivered(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        Http::fake(['engine.example.com/api/projects/site1' => function () use ($application) {
            ClientAreaNotificationRequested::dispatch($application, InstallWordPressJob::FAILED_TYPE, message: 'Project not found', isError: true);

            // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject
            return Http::response(null, 204);
        }]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", [
                'remove_data' => true,
                'remove_database' => true,
                'confirm' => true,
            ])
            ->assertOk();

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
        Notification::assertNotSentTo($user, ApplicationNotification::class);
    }

    public function test_a_delete_the_engine_refuses_at_once_delivers_install_failures_again(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => 'The project is busy with another operation. Please try again later.'], 409)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", [
                'remove_data' => true,
                'remove_database' => true,
                'confirm' => true,
            ])
            ->assertStatus(409);
        $this->assertDatabaseHas('applications', ['id' => $application->id]);

        ClientAreaNotificationRequested::dispatch($application->refresh(), InstallWordPressJob::FAILED_TYPE, message: 'The install failed.', isError: true);

        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $n): bool => $n->type === InstallWordPressJob::FAILED_TYPE);
    }

    /** The Engine's DELETE answers busy until a test makes it refuse for good. */
    private bool $engineRefusesForGood = false;

    private function deferDelete(User $user, Application $application): void
    {
        Http::fake(['engine.example.com/api/projects/site1' => function () {
            if (! $this->engineRefusesForGood) {
                // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
                return Http::response(['message' => 'The project is busy.'], 409);
            }
            $message = "Backup container 'mirror' is read-only: the project's backups are kept in it. Nothing is written into it or deleted from it until `read_only` is turned off.";

            // Engine: core/app/Exceptions/Handler.php:105 -> readOnlyContainer (409 `backup_container_read_only`), core/app/Http/Controllers/UserController.php:1413
            return Http::response(['message' => $message, 'code' => 'backup_container_read_only', 'problems' => [['field' => 'container', 'code' => 'backup_container_read_only', 'message' => $message]]], 409);
        }]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", [
                'remove_data' => true,
                'remove_database' => true,
                'confirm' => true,
                'defer_while_busy' => true,
            ])
            ->assertStatus(202);

        Queue::assertPushed(DeleteProjectJob::class, fn (DeleteProjectJob $job): bool => $job->applicationId === $application->id);
    }
}
