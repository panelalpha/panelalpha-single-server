<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A schedule field whose step is not one whole number above 0 is refused on that
 * field, for a cron job and for a custom automatic backup: the cron library
 * calls some of them valid and then fails on them with a server error.
 */
final class CronJobMalformedStepTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const array JOB = [
        'command' => 'echo hi',
        'minute' => '*',
        'hour' => '*',
        'day_of_month' => '*',
        'month' => '*',
        'day_of_week' => '*',
    ];

    #[DataProvider('malformedSteps')]
    public function test_a_cron_job_with_a_malformed_step_is_refused_on_its_field(string $field, string $value): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $job = [$field => $value] + self::JOB;

        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
        $created = $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/cron-jobs", $job);
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51
        $edited = $this->actingAs($user)->putJson("/api/server-accounts/{$application->id}/cron-jobs/c09677a4", $job);

        foreach ([$created, $edited] as $response) {
            $response->assertStatus(422)
                // CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:582
                ->assertOnlyJsonValidationErrors([$field => 'A step is one whole number above 0']);
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/cron-jobs'));
    }

    #[DataProvider('malformedSteps')]
    public function test_a_custom_automatic_backup_with_a_malformed_step_is_refused(string $field, string $value): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $fields = [$field => $value] + self::JOB;

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'custom',
                'cron_frequency' => implode(' ', [$fields['minute'], $fields['hour'], $fields['day_of_month'], $fields['month'], $fields['day_of_week']]),
            ])
            ->assertStatus(422);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/backup-schedule'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function malformedSteps(): array
    {
        return [
            'two steps' => ['minute', '*/2/3'],
            'two steps after a range' => ['minute', '1-2/3/4'],
            'three steps' => ['hour', '*/2/3/4'],
            'a negative step' => ['minute', '*/-2'],
            'a negative step after a range' => ['hour', '1-5/-2'],
            'a second step of zero' => ['day_of_month', '*/2/0'],
            'a second step that is a star' => ['month', '*/2/*'],
            'in a list' => ['day_of_week', '1,*/2/3'],
        ];
    }
}
