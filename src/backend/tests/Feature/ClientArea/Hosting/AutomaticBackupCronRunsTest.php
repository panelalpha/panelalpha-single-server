<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The cron library checks each side of a range alone, so a custom schedule
 * whose range runs backwards, or that never runs, passes its syntax check. It
 * is refused with the route's 422 and never sent to the Engine.
 */
final class AutomaticBackupCronRunsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function schedulesThatCannotRun(): array
    {
        return [
            'a reversed minute range' => ['5-2 * * * *'],
            'a reversed hour range' => ['0 23-1 * * *'],
            'a reversed range with a step' => ['0 0 5-2/1 * *'],
            'a reversed month range' => ['0 0 1 DEC-JAN *'],
            'a reversed weekday range' => ['0 0 * * FRI-MON'],
            'a day no chosen month has' => ['0 0 31 2 *'],
        ];
    }

    #[DataProvider('schedulesThatCannotRun')]
    public function test_a_custom_schedule_that_cannot_run_is_refused_before_the_engine(string $cron): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $this->fakeSchedule();

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:101
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", ['frequency' => 'custom', 'cron_frequency' => $cron])
            ->assertStatus(422)
            ->assertJsonPath('message', BackupService::INVALID_FREQUENCY);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    public function test_a_range_ending_on_sunday_as_zero_still_runs(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $this->fakeSchedule();

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", ['frequency' => 'custom', 'cron_frequency' => '0 3 * * 5-0'])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['cron'] === '0 3 * * 5-0');
    }

    private function fakeSchedule(): void
    {
        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:67 -> BackupScheduleController::update
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => []]),
        ]);
    }
}
