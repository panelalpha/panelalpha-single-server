<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The Engine writes one crontab change at a time, so a parallel create can
 * finish after the panel's call timeout; a create its list then shows has succeeded.
 */
final class CronCreateTimeoutTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const JOB = [
        'command' => 'echo h22c-load2-37 >> /tmp/h22c-load.log',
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

    /** The Engine took the call and did not answer in time (cURL 28 after connecting). */
    private static function answeredTooSlowly(HttpRequest $request): RejectedPromise
    {
        return new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Psr7Request($request->method(), $request->url()), null, ['errno' => 28, 'connect_time' => 0.002, 'primary_ip' => TestNetwork::PRIVATE_10]));
    }

    /**
     * @param  list<list<array<string, mixed>>>  $lists  what each look at the Engine's list answers
     */
    private function fakeSlowCreate(array $lists, int &$looks): void
    {
        Http::fake(function (HttpRequest $request) use ($lists, &$looks) {
            if ($request->method() === 'POST') {
                return self::answeredTooSlowly($request);
            }
            $answer = $lists[min($looks, count($lists) - 1)];
            $looks++;

            // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> cron-jobs index
            return Http::response(['data' => $answer]);
        });
    }

    public function test_a_cron_create_the_engine_finished_after_the_timeout_answers_the_job(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $looks = 0;
        $this->fakeSlowCreate([[], [['hash' => 'd3d2d0b5', ...self::JOB]]], $looks);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", self::JOB)
            ->assertOk()
            ->assertJsonPath('data.hash', 'd3d2d0b5');

        $this->assertSame(2, $looks);
        Sleep::assertSleptTimes(1);
    }

    public function test_a_cron_create_the_list_never_shows_keeps_the_timeout_answer(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $looks = 0;
        // Another job with the same schedule is not this one.
        $this->fakeSlowCreate([[['hash' => 'other', ...self::JOB, 'command' => 'echo other']]], $looks);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", self::JOB)
            ->assertStatus(503);

        $this->assertSame(ServerAccountService::ACCOUNT_LOOKUPS, $looks);
    }
}
