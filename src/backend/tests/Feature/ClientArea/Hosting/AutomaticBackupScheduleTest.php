<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The automatic backup's schedule as saved: a schedule sent only as the GET's
 * own `cron_frequency` keeps its time, and a monthly backup runs on a day
 * every month has.
 */
final class AutomaticBackupScheduleTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function fakeEngine(): void
    {
        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:67 -> BackupScheduleController::update
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => []]),
        ]);
    }

    public function test_a_daily_schedule_sent_as_its_cron_keeps_its_time(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeEngine();

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110 (a REST client sends back the GET's fields)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'daily', 'cron_frequency' => '30 2 * * *',
            ])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/api/projects/site1/backup-schedule')
            && $request['cron'] === '30 2 * * *');
    }

    public function test_a_monthly_backup_after_the_28th_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeEngine();

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'monthly', 'cron_hour' => '3', 'cron_minute' => '0', 'cron_day_of_month' => '31',
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:342
            ->assertJsonPath('errors.cron_day_of_month', ['A monthly automatic backup runs on a day from 1 to 28, so that it runs every month. Choose a day from 1 to 28.']);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/backup-schedule'));
    }
}
