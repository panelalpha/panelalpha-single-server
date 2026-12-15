<?php

namespace Tests\Feature\Mail;

use App\Models\User;
use App\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The workers try each job once, so a mail or notification that failed on a full disk or an unanswering mail server
 * was gone for good. Queued notifications and mailables carry retries with a backoff of their own; other jobs keep the
 * single try.
 */
final class QueuedNotificationRetriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
    }

    public function test_a_queued_notification_is_tried_again_with_a_backoff(): void
    {
        User::factory()->create()->notify(new ResetPassword('token'));

        $payload = $this->queuedPayloadOf(ResetPassword::class);
        $this->assertSame(5, $payload['maxTries']);
        $this->assertSame('60,300,900,1800', $payload['backoff']);
    }

    public function test_a_queued_mailable_is_tried_again_with_a_backoff(): void
    {
        Mail::to('ann@example.com')->queue(new QueuedTestMail);

        $payload = $this->queuedPayloadOf(QueuedTestMail::class);
        $this->assertSame(5, $payload['maxTries']);
        $this->assertSame('60,300,900,1800', $payload['backoff']);
    }

    public function test_a_notification_naming_its_own_tries_keeps_them(): void
    {
        User::factory()->create()->notify(new NotificationWithItsOwnTries);

        $payload = $this->queuedPayloadOf(NotificationWithItsOwnTries::class);
        $this->assertSame(2, $payload['maxTries']);
        $this->assertSame('7', $payload['backoff']);
    }

    public function test_another_job_keeps_the_single_try_of_its_worker(): void
    {
        JobWithoutTries::dispatch();

        $payload = $this->queuedPayloadOf(JobWithoutTries::class);
        $this->assertNull($payload['maxTries']);
        $this->assertNull($payload['backoff']);
    }

    /**
     * @return array<string, mixed>
     */
    private function queuedPayloadOf(string $displayName): array
    {
        $payloads = DB::table('jobs')->pluck('payload')
            ->map(static fn (string $payload): array => json_decode($payload, true, flags: JSON_THROW_ON_ERROR))
            ->filter(static fn (array $payload): bool => ($payload['displayName'] ?? null) === $displayName)
            ->values();
        $this->assertCount(1, $payloads);

        return $payloads[0];
    }
}

final class NotificationWithItsOwnTries extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 7;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->line('Retried on its own terms');
    }
}

final class JobWithoutTries implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void {}
}
