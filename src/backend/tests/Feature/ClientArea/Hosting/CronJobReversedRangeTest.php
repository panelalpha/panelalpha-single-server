<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A schedule field with a range that runs backwards (5-2) is refused on that
 * field: the next-run check cannot read it and would answer a server error.
 */
final class CronJobReversedRangeTest extends TestCase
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
     * @return array<string, array{string, string}>
     */
    public static function reversedRanges(): array
    {
        return [
            'minute 5-2' => ['minute', '5-2'],
            'minute 10-5' => ['minute', '10-5'],
            'hour 23-1' => ['hour', '23-1'],
            'minute 5-2/1' => ['minute', '5-2/1'],
            'day of month in a list' => ['day_of_month', '1,20-3'],
            'month by name' => ['month', 'NOV-FEB'],
            'weekday' => ['day_of_week', '5-1'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forwardRanges(): array
    {
        return [
            'minute 1-5' => ['minute', '1-5'],
            'minute */5' => ['minute', '*/5'],
            'weekday 1-5' => ['day_of_week', '1-5'],
            'weekday ending on Sunday 0' => ['day_of_week', '5-0'],
        ];
    }

    #[DataProvider('reversedRanges')]
    public function test_a_new_job_with_a_reversed_range_is_refused_on_its_field(string $field, string $value): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $this->fakeEngineWrites([$field => $value] + self::JOB);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", [$field => $value] + self::JOB)
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:582
            ->assertOnlyJsonValidationErrors($field);

        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    #[DataProvider('reversedRanges')]
    public function test_an_edit_with_a_reversed_range_is_refused_on_its_field(string $field, string $value): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $this->fakeEngineWrites([$field => $value] + self::JOB);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51
            ->putJson("/api/server-accounts/{$application->id}/cron-jobs/c09677a4", [$field => $value] + self::JOB)
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:582
            ->assertOnlyJsonValidationErrors($field);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    /** Guard: a range written lower value first still reaches the Engine. */
    #[DataProvider('forwardRanges')]
    public function test_a_range_in_order_is_sent_to_the_engine(string $field, string $value): void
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
