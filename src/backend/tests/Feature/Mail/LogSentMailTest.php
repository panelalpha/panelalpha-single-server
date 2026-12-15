<?php

namespace Tests\Feature\Mail;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/**
 * Every message a mail server takes logs one `info` line with the mailer, the
 * recipients and the subject, never the body: sent at once or by a queue
 * worker, through any mailer (the Engine relay's too). The `log` mailer keeps
 * its own line and adds none.
 */
final class LogSentMailTest extends TestCase
{
    use RefreshDatabase;

    private AbstractLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = new class extends AbstractLogger
        {
            /** @var list<array{string, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
        $this->app->instance(LoggerInterface::class, $this->logger);

        config([
            'mail.default' => 'smtp-like',
            'mail.mailers.smtp-like' => ['transport' => 'array'],
            'mail.mailers.relay' => ['transport' => 'array'],
            'mail.from' => ['address' => 'panel@example.com', 'name' => 'Panel'],
            'queue.default' => 'sync',
        ]);
    }

    public function test_a_sent_message_logs_its_mailer_recipients_and_subject_only(): void
    {
        Mail::to(['ann@example.com', 'bob@example.com'])->send($this->invitation());

        $this->assertSame([['info', 'Mail sent.', ['mailer' => 'smtp-like', 'to' => ['ann@example.com', 'bob@example.com'], 'subject' => 'You are invited']]], $this->sentLines());
        $this->assertStringNotContainsString('secret-token', (string) json_encode($this->logger->records));
    }

    public function test_a_queued_message_logs_when_the_worker_sends_it(): void
    {
        Mail::to('ann@example.com')->queue(new QueuedTestMail);

        $this->assertSame([['info', 'Mail sent.', ['mailer' => 'smtp-like', 'to' => ['ann@example.com'], 'subject' => 'Your project is over its disk limit']]], $this->sentLines());
    }

    public function test_the_relay_mailer_is_named(): void
    {
        Mail::mailer('relay')->to('ann@example.com')->send($this->invitation());

        $this->assertSame('relay', $this->sentLines()[0][2]['mailer'] ?? null);
    }

    /**
     * The `smtp` mailer as configured (its transport stopped short of the
     * network) logs the reset's recipient and subject, never the link.
     */
    public function test_a_password_reset_through_smtp_logs_one_line(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => 'smtp.example.com', 'port' => 587],
        ]);
        Mail::mailer('smtp')->setSymfonyTransport(new ArrayTransport);
        User::factory()->create(['email' => 'client@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->postJson('/api/forgot-password', ['email' => 'client@example.com'])->assertOk();

        $this->assertSame([['info', 'Mail sent.', ['mailer' => 'smtp', 'to' => ['client@example.com'], 'subject' => 'Reset your password']]], $this->sentLines());
        $this->assertStringNotContainsString('token=', (string) json_encode($this->logger->records));
    }

    public function test_the_log_mailer_adds_no_sent_line(): void
    {
        Mail::mailer('log')->to('ann@example.com')->send($this->invitation());

        $this->assertSame([], $this->sentLines());
    }

    private function invitation(): Mailable
    {
        return new class extends Mailable
        {
            public function envelope(): Envelope
            {
                return new Envelope(subject: 'You are invited');
            }

            public function content(): Content
            {
                return new Content(htmlString: '<a href="https://panel.example.com/accept-invite?token=secret-token">Accept</a>');
            }
        };
    }

    /**
     * @return list<array{string, string, array<mixed>}>
     */
    private function sentLines(): array
    {
        return array_values(array_filter($this->logger->records, static fn (array $record): bool => $record[1] === 'Mail sent.'));
    }
}
