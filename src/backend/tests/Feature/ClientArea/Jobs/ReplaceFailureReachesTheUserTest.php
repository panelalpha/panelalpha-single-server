<?php

namespace Tests\Feature\ClientArea\Jobs;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Jobs\Application\ReplaceClassicOnboardingProjectJob;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use PanelAlpha\ClientArea\Projects\OnboardingDeployService;
use Tests\TestCase;

/**
 * A replace that fails after the classic project's delete still notifies the user,
 * although the next sync drops the row; the job's timeout outlasts the Engine calls.
 */
class ReplaceFailureReachesTheUserTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    private const FAILED = 'user.instance.installation_failed';

    public function test_a_failure_queued_for_a_project_whose_row_is_gone_is_still_delivered(): void
    {
        $user = User::factory()->create();
        $application = $this->bareApplication(['domain' => 'load19.example.com', 'engine_username' => 'load19', 'name' => 'load19']);
        $id = $application->id;

        $queued = serialize(new ApplicationNotification($application, self::FAILED, ['message' => 'The project could not be replaced.'], true));
        // The sync drops the row of the project the Engine no longer lists.
        $application->delete();

        $restored = unserialize($queued);

        $this->assertInstanceOf(ApplicationNotification::class, $restored, 'the queued notification is restored, not lost');
        $this->assertSame($id, $restored->application->id, 'it is about the project the CA showed');
        $this->assertFalse($restored->application->exists);
        $this->assertSame('load19', $restored->application->engine_username);
        $this->assertSame('load19.example.com', $restored->application->domain);
        $this->assertTrue($restored->isError);

        $user->notifyNow($restored, ['database']);

        $stored = $user->notifications()->first();
        $this->assertNotNull($stored, 'the failure is in the bell');
        $this->assertSame(self::FAILED, $stored->type);
        $this->assertSame($id, $stored->data['instance']['id'] ?? null);
        $this->assertStringContainsString('load19', (string) ($stored->data['html_text'] ?? ''));
    }

    public function test_a_notification_whose_row_still_exists_is_about_the_row(): void
    {
        User::factory()->create();
        $application = $this->bareApplication(['domain' => 'load20.example.com', 'engine_username' => 'load20']);

        $queued = serialize(new ApplicationNotification($application, self::FAILED, [], true));
        $application->forceFill(['domain' => 'renamed.example.com'])->save();

        $restored = unserialize($queued);

        $this->assertTrue($restored->application->exists);
        $this->assertSame('renamed.example.com', $restored->application->domain, 'a live row is read fresh, not from the snapshot');
    }

    public function test_the_replace_outlasts_its_delete_and_its_create(): void
    {
        config(['client-area.engine_timeout' => 30]);

        $job = new ReplaceClassicOnboardingProjectJob(1, [], 'finished', self::FAILED);

        $this->assertGreaterThan(2 * 30, $job->timeout, 'the delete and the create each get engine_timeout');
        $this->assertSame(OnboardingDeployService::deployLockSeconds(), $job->timeout);
    }

    public function test_a_long_engine_timeout_stays_below_the_fast_queue_retry(): void
    {
        config(['client-area.engine_timeout' => 300]);

        $job = new ReplaceClassicOnboardingProjectJob(1, [], 'finished', self::FAILED);

        $this->assertSame(ReplaceClassicOnboardingProjectJob::MAX_TIMEOUT_SECONDS, $job->timeout);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), $job->timeout);
    }
}
