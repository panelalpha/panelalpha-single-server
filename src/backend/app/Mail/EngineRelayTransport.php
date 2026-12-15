<?php

namespace App\Mail;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;

/**
 * The relay's SMTP transport, closed with QUIT after every message. Symfony
 * keeps the session open until the object is destroyed, which in a queue
 * worker is never, so the relay would hold an idle connection until it times out.
 */
final class EngineRelayTransport extends EsmtpTransport
{
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            return parent::send($message, $envelope);
        } finally {
            $this->stop();
        }
    }
}
