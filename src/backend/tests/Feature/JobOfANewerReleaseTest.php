<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * During an in-place update the old release's worker can take a job that the
 * new release queued, of a class the old release does not have.
 */
final class JobOfANewerReleaseTest extends TestCase
{
    use RefreshDatabase;

    private const string UNKNOWN_CLASS = 'PanelAlpha\\NewerRelease\\Jobs\\SweepAddedLater';

    public function test_a_job_of_an_unknown_class_is_handed_back_untried_instead_of_failing(): void
    {
        $this->queueUnknownJob(createdAt: time());

        $this->workOnce();

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $row = DB::table('jobs')->sole();
        $this->assertSame('default', $row->queue);
        $this->assertSame(0, (int) $row->attempts);
        $this->assertNull($row->reserved_at);
        $this->assertGreaterThan(time(), (int) $row->available_at);
        $this->assertSame(self::UNKNOWN_CLASS, json_decode($row->payload, true)['data']['commandName']);
    }

    public function test_a_listener_of_an_unknown_class_is_handed_back_too(): void
    {
        $command = 'O:36:"Illuminate\\Events\\CallQueuedListener":3:{s:5:"class";s:'.strlen(self::UNKNOWN_CLASS).':"'.self::UNKNOWN_CLASS.'";s:6:"method";s:6:"handle";s:4:"data";a:0:{}}';
        $this->queueUnknownJob(createdAt: time(), commandName: 'Illuminate\\Events\\CallQueuedListener', command: $command);

        $this->workOnce();

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_one_still_unknown_long_after_it_was_queued_fails_as_before(): void
    {
        $this->queueUnknownJob(createdAt: time() - 3600);

        $this->workOnce();

        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function queueUnknownJob(int $createdAt, ?string $commandName = null, ?string $command = null): void
    {
        $commandName ??= self::UNKNOWN_CLASS;
        $command ??= 'O:'.strlen(self::UNKNOWN_CLASS).':"'.self::UNKNOWN_CLASS.'":0:{}';

        // Defensive (not an Engine shape): a raw queue payload, not an HTTP stub.
        Queue::connection('database')->pushRaw((string) json_encode([
            'uuid' => (string) Str::uuid(),
            'displayName' => self::UNKNOWN_CLASS,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'maxTries' => null,
            'maxExceptions' => null,
            'failOnTimeout' => false,
            'backoff' => null,
            'timeout' => null,
            'retryUntil' => null,
            'data' => ['commandName' => $commandName, 'command' => $command],
            'createdAt' => $createdAt,
        ]), 'default');
    }

    private function workOnce(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'default',
            '--once' => true,
            '--tries' => 1,
        ]);
    }
}
