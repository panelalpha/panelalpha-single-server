<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\Application\FollowDomainCreateJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Engine rolls a failed create of the plain domain step's project back,
 * and the sync then drops the row: the client is told why, unless something
 * started on the project reports its own end.
 */
final class FollowDomainCreateJobTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string DOCKER_ERROR = "Container shop Creating\nContainer shop Starting\nError response from daemon: bind-mount /proc/156278/ns/net -> /var/run/docker/netns/897630ba24c7: no such file or directory";

    public function test_the_plain_domain_step_follows_its_create_task_on_the_worker(): void
    {
        Queue::fake();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll; :300 -> projects storeAsync
        Http::fake([
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'shop']], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:149
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'shop.example.com'])
            ->assertStatus(202);

        $application = Application::query()->where('engine_username', 'shop')->sole();
        Queue::assertPushed(FollowDomainCreateJob::class, fn (FollowDomainCreateJob $job): bool => $job->applicationId === $application->id
            && $job->taskId === 55
            && $job->connection === 'database');
    }

    public function test_a_failed_create_of_a_project_nothing_started_on_tells_the_client_why(): void
    {
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'shop');
        Notification::fake();
        $this->failedTask(55);

        (new FollowDomainCreateJob($application->id, 55))->handle();

        Notification::assertSentTo($user, ApplicationNotification::class, function (ApplicationNotification $notification): bool {
            $message = (string) ($notification->payload['message'] ?? '');

            return $notification->type === 'user.instance.installation_failed'
                && $notification->isError
                && str_contains($message, 'bind-mount')
                && ! str_contains($message, '/proc/');
        });
    }

    /** Guard: an install started on the project tells its own end. */
    public function test_a_failed_create_under_an_install_is_left_to_the_install(): void
    {
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'shop');
        WordPressInstall::query()->create(['application_id' => $application->id, 'status' => WordPressInstall::IN_PROGRESS, 'params' => []]);
        Notification::fake();
        $this->failedTask(55);

        (new FollowDomainCreateJob($application->id, 55))->handle();

        Notification::assertNothingSent();
    }

    /** Guard: an import started on the project tells its own end. */
    public function test_a_failed_create_under_an_import_is_left_to_the_import(): void
    {
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'shop');
        WordPressImport::query()->create(['application_id' => $application->id, 'method' => WordPressImport::METHOD_WP_ADMIN, 'source_url' => 'https://blog.example.com', 'status' => WordPressImport::STARTING]);
        Notification::fake();
        $this->failedTask(55);

        (new FollowDomainCreateJob($application->id, 55))->handle();

        Notification::assertNothingSent();
    }

    /** Guard: a create cancelled (by the project's delete) is no failure. */
    public function test_a_cancelled_create_tells_nothing(): void
    {
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'shop');
        Notification::fake();
        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        Http::fake(['engine.example.com/api/tasks/55' => Http::response(['data' => ['id' => 55, 'status' => 'cancelled', 'details' => []]])]);

        (new FollowDomainCreateJob($application->id, 55))->handle();

        Notification::assertNothingSent();
    }

    /** Guard: a create still running is polled again, on the worker. */
    public function test_a_running_create_is_polled_again(): void
    {
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'shop');
        Queue::fake();
        Notification::fake();
        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        Http::fake(['engine.example.com/api/tasks/55' => Http::response(['data' => ['id' => 55, 'status' => 'running', 'details' => []]])]);

        (new FollowDomainCreateJob($application->id, 55))->handle();

        Queue::assertPushed(FollowDomainCreateJob::class, fn (FollowDomainCreateJob $job): bool => $job->taskId === 55 && $job->startedAt > 0);
        Notification::assertNothingSent();
    }

    private function failedTask(int $taskId): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        Http::fake(['engine.example.com/api/tasks/'.$taskId => Http::response(['data' => [
            'id' => $taskId,
            'status' => 'failed',
            'details' => ['error' => self::DOCKER_ERROR],
        ]])]);
    }
}
