<?php

namespace Tests\Feature\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A queued message for {@see LogSentMailTest}: a queue worker sends it. */
final class QueuedTestMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your project is over its disk limit');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Over the limit</p>');
    }
}
