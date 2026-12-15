<?php

namespace Tests\Feature\Mail;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The Message-ID is at the panel's own host, whatever the sender: Symfony
 * takes the id's domain from the sender, and an Admin Area template without
 * a sender of its own sends as `noreply@example.com`.
 */
final class PanelMessageIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_panel_message_id_is_at_the_panels_own_host_not_the_senders_domain(): void
    {
        config([
            'app.url' => 'https://panel.host.example',
            'mail.default' => 'smtp-like',
            'mail.mailers.smtp-like' => ['transport' => 'array'],
            'mail.from' => ['address' => 'noreply@example.com', 'name' => 'PanelAlpha'],
        ]);
        $ids = [];
        Event::listen(MessageSent::class, static function (MessageSent $event) use (&$ids): void {
            $ids[] = $event->message->getHeaders()->get('Message-ID')?->getBodyAsString();
        });

        Mail::to('ann@example.com')->send(new class extends Mailable
        {
            public function envelope(): Envelope
            {
                return new Envelope(subject: 'Reset Password Notification');
            }

            public function content(): Content
            {
                return new Content(htmlString: '<p>Reset</p>');
            }
        });

        $this->assertCount(1, $ids);
        $this->assertMatchesRegularExpression('/^<[0-9a-f]{32}@panel\.host\.example>$/', (string) $ids[0]);
    }
}
