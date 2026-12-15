<?php

namespace App\Mail;

use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Every panel message gets a Message-ID at the panel's own host (APP_URL).
 * Symfony takes the domain from the sender, and a template whose sender is
 * not set falls back to `noreply@example.com`, a reserved domain nobody controls.
 */
final class PanelMessageId
{
    public function handle(MessageSending $event): void
    {
        $headers = $event->message->getHeaders();
        if ($headers->has('Message-ID')) {
            return;
        }

        try {
            $headers->addIdHeader('Message-ID', bin2hex(random_bytes(16)).'@'.EngineMailRelay::panelHost());
        } catch (RfcComplianceException) {
            // A host that is no valid id domain (an IPv6 literal): Symfony's own id from the sender.
        }
    }
}
