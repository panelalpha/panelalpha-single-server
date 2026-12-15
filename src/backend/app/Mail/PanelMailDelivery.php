<?php

namespace App\Mail;

use Illuminate\Mail\MailManager;

/**
 * Whether the panel's mail can leave at all.
 *
 * With neither the Engine relay ({@see EngineMailRelay}) nor an edition's email
 * provider, the mailer is `log`, so a screen that promises an e-mail must say it
 * was not sent. The test suite's `array` mailer counts as sending.
 */
final class PanelMailDelivery
{
    /** The mailer that writes messages to the log instead of sending them. */
    private const string LOG_MAILER = 'log';

    public static function possible(): bool
    {
        // Building the manager applies the relay and the edition's provider.
        app(MailManager::class);

        return config('mail.default') !== self::LOG_MAILER;
    }
}
