<?php

namespace Tests\Feature\Mail;

use App\Models\User;
use App\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use PanelAlpha\ClientArea\Contracts\NotificationTemplates;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use Tests\TestCase;

/**
 * While the mail server does not answer, each queued mail holds its worker for
 * the connect timeout. Mails have a queue and a worker of their own, so the
 * other jobs and the notifications' in-app copies do not wait behind them.
 */
final class MailQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database', 'mail.default' => 'array']);
    }

    public function test_only_the_mail_of_a_notification_goes_to_the_mail_queue(): void
    {
        $this->mock(NotificationTemplates::class, static function (MockInterface $templates): void {
            $templates->shouldReceive('storesInApp')->andReturnTrue();
            $templates->shouldReceive('mails')->andReturnTrue();
        });
        $project = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'domain' => 'site1.example.com', 'status' => 'active']);

        User::factory()->create()->notify(new ApplicationNotification($project, 'user.instance.redeploy_finished'));

        $this->assertEquals(['broadcast' => 'default', 'database' => 'default', 'mail' => 'mail'], $this->queuesByChannel());
    }

    public function test_a_queued_mailable_goes_to_the_mail_queue(): void
    {
        Mail::to('ann@example.com')->queue(new QueuedTestMail);
        Mail::to('ann@example.com')->later(60, new QueuedTestMail);

        $this->assertSame(['mail', 'mail'], DB::table('jobs')->pluck('queue')->all());
    }

    public function test_a_mail_that_names_its_queue_keeps_it(): void
    {
        Mail::to('ann@example.com')->queue((new QueuedTestMail)->onQueue('long'));

        $this->assertSame(['long'], DB::table('jobs')->pluck('queue')->all());
    }

    public function test_the_default_worker_leaves_new_mails_and_still_sends_those_queued_before(): void
    {
        $user = User::factory()->create();
        $user->notify(new ResetPassword('token'));

        $this->workDefaultQueue();
        $this->assertSame(1, DB::table('jobs')->count());

        DB::table('jobs')->update(['queue' => 'default']);
        $this->workDefaultQueue();
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertCount(1, app('mail.manager')->mailer('array')->getSymfonyTransport()->messages());
    }

    private function workDefaultQueue(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096])->assertSuccessful();
    }

    /**
     * @return array<string, string>
     */
    private function queuesByChannel(): array
    {
        $queues = [];
        foreach (DB::table('jobs')->get(['queue', 'payload']) as $row) {
            $job = unserialize(json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['data']['command']);
            $this->assertInstanceOf(SendQueuedNotifications::class, $job);
            $queues[implode(',', $job->channels)] = $row->queue;
        }

        return $queues;
    }
}
