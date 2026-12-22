<?php

namespace App\Support;

use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\QueueRoutes;

/**
 * Queued mails (the notifications' `mail` channel and queued mailables) run on
 * a queue with a worker of their own (src/config/supervisord.conf,
 * `queue-worker-mail`): with an unreachable mail server each one waits out the
 * connect timeout, and no other job waits with it. Each channel of a
 * notification is a job of its own, so its bell row and broadcast stay on the
 * queue they had. A mail that names a queue keeps it.
 */
final class MailQueueRoutes extends QueueRoutes
{
    public const string NAME = 'mail';

    /**
     * @param  object  $queueable
     * @return array<mixed>|string|null
     */
    public function getRoute($queueable)
    {
        return parent::getRoute($queueable) ?? (self::sendsMail($queueable) ? self::NAME : null);
    }

    private static function sendsMail(object $queueable): bool
    {
        return $queueable instanceof Mailable
            || $queueable instanceof SendQueuedMailable
            || ($queueable instanceof SendQueuedNotifications && in_array('mail', (array) $queueable->channels, true));
    }
}
