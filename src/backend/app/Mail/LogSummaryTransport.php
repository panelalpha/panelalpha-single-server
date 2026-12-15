<?php

namespace App\Mail;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * The `log` mailer of a panel with no mail server: a line per message with its
 * recipients and subject, never the rendered body (an invitation or a password
 * reset carries a link that signs someone in, and whole e-mails filled the log).
 * `MAIL_LOG_BODIES=true` gives Laravel's own transport, which logs the whole
 * message at debug level, for development.
 */
final class LogSummaryTransport extends AbstractTransport
{
    public const string NAME = 'log-summary';

    public function __construct(private readonly LoggerInterface $logger)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        $subject = '';
        try {
            $subject = (string) MessageConverter::toEmail($original)->getSubject();
        } catch (\Throwable) {
            // not an e-mail: no subject to tell
        }

        $this->logger->info('Mail not sent: no mail server is set up.', [
            'to' => array_map(static fn (Address $address): string => $address->getAddress(), $message->getEnvelope()->getRecipients()),
            'subject' => $subject,
        ]);
    }

    public function __toString(): string
    {
        return self::NAME;
    }
}
