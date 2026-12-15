<?php

namespace App\Mail;

use Illuminate\Mail\Events\MessageSent;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;

/**
 * One `info` line for every message a mail server took: mailer, recipients and
 * subject, never the body (it may carry a sign-in link). The `log` mailer has
 * its own "Mail not sent" line ({@see LogSummaryTransport}), so it is left out.
 */
final class LogSentMail
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function handle(MessageSent $event): void
    {
        $mailer = is_string($event->data['mailer'] ?? null) ? $event->data['mailer'] : (string) config('mail.default');
        $transport = config("mail.mailers.{$mailer}.transport");
        if ($transport === 'log' || $transport === LogSummaryTransport::NAME) {
            return;
        }

        $subject = '';
        try {
            $subject = (string) MessageConverter::toEmail($event->sent->getOriginalMessage())->getSubject();
        } catch (\Throwable) {
            // not an e-mail: no subject to tell
        }

        $this->logger->info('Mail sent.', [
            'mailer' => $mailer,
            'to' => array_map(static fn (Address $address): string => $address->getAddress(), $event->sent->getEnvelope()->getRecipients()),
            'subject' => $subject,
        ]);
    }
}
