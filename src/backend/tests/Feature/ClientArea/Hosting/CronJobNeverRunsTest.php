<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A cron job whose day of the month none of its months has would be stored
 * and never run.
 */
final class CronJobNeverRunsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_cron_job_on_31_february_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $job = ['command' => 'php /home/site1/run.php', 'minute' => '0', 'hour' => '0', 'day_of_month' => '31', 'month' => '2', 'day_of_week' => '*'];
        // Engine: core/app/Http/Controllers/User/CronJobController.php:114 -> store, CronJobResource {data: job}
        Http::fake(['engine.example.com/api/projects/site1/cron-jobs' => Http::response(['data' => ['hash' => 'd3d2d0b5', ...$job]])]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", $job)
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:582
            ->assertJsonPath('errors.day_of_month', ['This schedule never runs: none of the chosen months has that day of the month.']);

        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }
}
