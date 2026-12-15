<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * With the project's container stopped (or still installing), an older Engine
 * writes the crontab, then answers 503 when the cron reload fails; the change is
 * kept. The panel reads the list once after an Engine 5xx and answers what it
 * shows, so a retry does not duplicate the job.
 */
final class CronWriteEngineFaultTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const JOB = [
        'command' => 'echo lead-A',
        'minute' => '*',
        'hour' => '*',
        'day_of_month' => '*',
        'month' => '*',
        'day_of_week' => '*',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    /**
     * @param  list<array<string, mixed>>  $list  what the Engine's cron list answers
     */
    private function fakeStoppedContainer(array $list, int &$looks): void
    {
        Http::fake(function (HttpRequest $request) use ($list, &$looks) {
            if ($request->method() !== 'GET') {
                // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> store/update/destroy, the reload in the stopped container
                return Http::response(['message' => 'container site1 is not running'], 503);
            }
            $looks++;

            // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> cron-jobs index
            return Http::response(['data' => $list]);
        });
    }

    public function test_a_create_the_engine_kept_answers_the_job(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $looks = 0;
        $this->fakeStoppedContainer([['hash' => 'c09677a4', ...self::JOB]], $looks);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", self::JOB)
            ->assertOk()
            ->assertJsonPath('data.hash', 'c09677a4');
        $this->assertSame(1, $looks);
    }

    public function test_an_edit_the_engine_kept_answers_the_edited_job(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $looks = 0;
        $this->fakeStoppedContainer([['hash' => 'd9b09a35', ...self::JOB, 'command' => 'echo lead-A-edited']], $looks);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51
            ->putJson("/api/server-accounts/{$application->id}/cron-jobs/c09677a4", ['command' => 'echo lead-A-edited'] + self::JOB)
            ->assertOk()
            ->assertJsonPath('data.hash', 'd9b09a35');
    }

    public function test_a_delete_the_engine_kept_answers_success(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $looks = 0;
        $this->fakeStoppedContainer([], $looks);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:56
            ->deleteJson("/api/server-accounts/{$application->id}/cron-jobs/d9b09a35")
            ->assertOk();
        $this->assertSame(1, $looks);
    }

    /** Guard: a change the list does not show keeps the Engine's failure. */
    public function test_a_change_the_list_does_not_show_keeps_the_failure(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $looks = 0;
        $this->fakeStoppedContainer([['hash' => 'other', ...self::JOB, 'command' => 'echo other']], $looks);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", self::JOB)
            ->assertStatus(502);
        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:56
            ->deleteJson("/api/server-accounts/{$application->id}/cron-jobs/other")
            ->assertStatus(502);
    }
}
