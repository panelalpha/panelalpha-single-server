<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `rotation` on the automatic backup: how many automatic backups are kept is
 * the plan's or the backup container's limit, never a per-project setting,
 * so a value is refused; the GET answers `rotation: null` and that object still saves.
 */
class AutomaticBackupRotationTest extends TestCase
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

    public function test_a_rotation_value_is_refused_without_an_engine_call(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeEngine();

        foreach ([3, -5, 1000000000, '3'] as $rotation) {
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                    'frequency' => 'daily', 'cron_hour' => '3', 'cron_minute' => '0', 'rotation' => $rotation,
                ])
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:101
                ->assertJsonPath('errors.rotation', ['How many automatic backups are kept is set by the plan, not per project.']);
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/backup-schedule'));
    }

    public function test_the_null_rotation_the_read_answers_still_saves(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->fakeEngine();

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'daily', 'cron_hour' => '4', 'cron_minute' => '15', 'rotation' => null,
            ])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/api/projects/site1/backup-schedule'));
    }
}
