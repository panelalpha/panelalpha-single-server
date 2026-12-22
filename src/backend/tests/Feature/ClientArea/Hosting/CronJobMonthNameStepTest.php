<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A month name before a step (JAN-MAR/2) is refused on the month field:
 * crond refuses it, and the next-run check would answer a server error.
 */
final class CronJobMonthNameStepTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const JOB = [
        'command' => 'echo hi',
        'minute' => '*',
        'hour' => '*',
        'day_of_month' => '*',
        'month' => '*',
        'day_of_week' => '*',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function monthNamesWithAStep(): array
    {
        return [
            'JAN-MAR/2' => ['JAN-MAR/2'],
            'JAN-DEC/3' => ['JAN-DEC/3'],
            'FEB/2' => ['FEB/2'],
            'lower case' => ['jan-mar/2'],
            'in a list' => ['1,JAN-MAR/2'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function stepsCrondTakes(): array
    {
        return [
            'month 1-3/2' => ['month', '1-3/2'],
            'weekday 1-5/2' => ['day_of_week', '1-5/2'],
            'weekday names MON-FRI/2' => ['day_of_week', 'MON-FRI/2'],
        ];
    }

    #[DataProvider('monthNamesWithAStep')]
    public function test_a_new_job_with_a_month_name_before_a_step_is_refused_on_the_month(string $month): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $this->fakeEngineWrites(['month' => $month] + self::JOB);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", ['month' => $month] + self::JOB)
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:582
            ->assertOnlyJsonValidationErrors('month');

        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    #[DataProvider('monthNamesWithAStep')]
    public function test_an_edit_with_a_month_name_before_a_step_is_refused_on_the_month(string $month): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $this->fakeEngineWrites(['month' => $month] + self::JOB);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51
            ->putJson("/api/server-accounts/{$application->id}/cron-jobs/c09677a4", ['month' => $month] + self::JOB)
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:582
            ->assertOnlyJsonValidationErrors('month');

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    /** Guard: a step after numbers, or after weekday names, still reaches the Engine as typed. */
    #[DataProvider('stepsCrondTakes')]
    public function test_a_step_crond_takes_is_sent_to_the_engine(string $field, string $value): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $job = [$field => $value] + self::JOB;
        $this->fakeEngineWrites($job);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", $job)
            ->assertOk();
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51
            ->putJson("/api/server-accounts/{$application->id}/cron-jobs/c09677a4", $job)
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request[$field] === $value);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request[$field] === $value);
    }

    /**
     * @param  array<string, string>  $job
     */
    private function fakeEngineWrites(array $job): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/CronJobController.php:114 -> store, CronJobResource {data: job}
            'engine.example.com/api/projects/site1/cron-jobs' => Http::response(['data' => ['hash' => 'd3d2d0b5', ...$job]]),
            // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> update, CronJobResource {data: job}
            'engine.example.com/api/projects/site1/cron-jobs/c09677a4' => Http::response(['data' => ['hash' => 'e4a1f0c2', ...$job]]),
        ]);
    }
}
