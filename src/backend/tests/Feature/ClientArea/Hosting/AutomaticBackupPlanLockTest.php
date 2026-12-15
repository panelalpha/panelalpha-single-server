<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A plan that sets its projects' automatic backups, or turns them off, keeps
 * the schedule out of the user's hands: the Client Area hides the dialog, and
 * the request it would send is refused the same way.
 */
class AutomaticBackupPlanLockTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function planSetsTheSchedule(bool $editable): void
    {
        $real = app(ServiceDirectory::class);
        $this->app->instance(ServiceDirectory::class, new class($real, $editable) implements ServiceDirectory
        {
            public function __construct(private readonly ServiceDirectory $real, private readonly bool $editable) {}

            public function forUser(Authenticatable $user): array
            {
                return $this->real->forUser($user);
            }

            public function findForUser(Authenticatable $user, int $id): ?HostingService
            {
                return $this->real->findForUser($user, $id);
            }

            public function ofApplication(Application $application): HostingService
            {
                return new HostingService(VirtualService::ID, VirtualService::PLAN_NAME, automaticBackupsEditable: $this->editable);
            }

            public function applicationsOf(HostingService $service, array $applications): array
            {
                return $this->real->applicationsOf($service, $applications);
            }
        });
    }

    private function fakeEngine(): void
    {
        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:67 -> BackupScheduleController::update
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => []]),
        ]);
    }

    public function test_a_schedule_change_is_refused_when_the_plan_sets_it(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeEngine();
        $this->planSetsTheSchedule(false);

        $requests = [
            ['frequency' => 'daily', 'cron_hour' => '4', 'cron_minute' => '45'],
            ['frequency' => 'monthly', 'cron_hour' => '6', 'cron_minute' => '10', 'cron_day_of_month' => '5'],
            ['frequency' => 'never'],
        ];
        foreach ($requests as $body) {
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", $body)
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:101
                ->assertJsonPath('message', 'The automatic backups of this project are set by its plan and cannot be changed.');
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/backup-schedule'));
    }

    public function test_a_plan_that_lets_the_user_choose_still_saves_the_schedule(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeEngine();
        $this->planSetsTheSchedule(true);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'daily', 'cron_hour' => '4', 'cron_minute' => '45',
            ])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:303
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/api/projects/site1/backup-schedule'));
    }
}
