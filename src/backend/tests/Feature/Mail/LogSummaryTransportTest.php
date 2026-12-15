<?php

namespace Tests\Feature\Mail;

use App\Mail\LogSummaryTransport;
use Illuminate\Support\Facades\Mail;
use Psr\Log\AbstractLogger;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The `log` mailer writes who a message was for and its subject only, never
 * the rendered e-mail.
 */
final class LogSummaryTransportTest extends TestCase
{
    public function test_a_message_is_logged_by_its_recipients_and_subject_only(): void
    {
        $logger = new class extends AbstractLogger
        {
            /** @var list<array{string, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };

        (new LogSummaryTransport($logger))->send((new Email)
            ->from('panel@example.com')
            ->to('ann@example.com', 'bob@example.com')
            ->subject('You are invited')
            ->html('<a href="https://panel.example.com/accept-invite?token=secret-token">Accept</a>'));

        $this->assertSame([['info', 'Mail not sent: no mail server is set up.', ['to' => ['ann@example.com', 'bob@example.com'], 'subject' => 'You are invited']]], $logger->records);
        $this->assertStringNotContainsString('secret-token', (string) json_encode($logger->records));
    }

    public function test_the_log_mailer_summarises_unless_bodies_are_asked_for(): void
    {
        $this->assertSame(LogSummaryTransport::NAME, config('mail.mailers.log.transport'));
        $this->assertInstanceOf(LogSummaryTransport::class, Mail::mailer('log')->getSymfonyTransport());
    }
}
