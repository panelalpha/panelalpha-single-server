<?php

namespace App\Mail;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Illuminate\Mail\MailManager;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * The panel's own mail through the Engine's relay (`PA_SMTP_HOST`/`PA_SMTP_PORT`).
 * No auth and no TLS: the hop never leaves the server and the relay's
 * certificate is its own. Sent from `no-reply@` at the panel's host, named as
 * the server name in Settings > General. Without the relay address the
 * mailer is left as it is.
 *
 * Paid editions send through it until an email provider is set up; an
 * admin-set sender wins ({@see PANEL_FROM}). Applied when the mail manager
 * resolves a mailer, not at boot, so an install that sends no mail reads no settings.
 */
final class EngineMailRelay
{
    /** The mailer `config/mail.php` configures for the Engine's relay. */
    public const string MAILER = 'relay';

    /** The transport of that mailer. */
    public const string TRANSPORT = 'engine-relay';

    /**
     * Set to true with `mail.from` by an edition that addressed the panel's
     * mail itself (the Admin Area's sender); the relay's own sender then stays out.
     */
    public const string PANEL_FROM = 'mail.from_set_by_panel';

    /** Settings > General's name until the owner sets one (`SettingsController`). */
    private const string DEFAULT_NAME = 'My Server';

    public static function register(MailManager $manager): void
    {
        $manager->extend(self::TRANSPORT, static fn (array $config): TransportInterface => self::transport($config));
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function transport(array $config): EngineRelayTransport
    {
        $transport = new EngineRelayTransport(
            Payload::string($config['host'] ?? ''),
            (int) Payload::string($config['port'] ?? ''),
            false,
        );
        // `false` above only drops implicit TLS; the relay advertises STARTTLS
        // with a certificate for its own name, which must not be tried.
        $transport->setAutoTls(false);

        $domain = Payload::string($config['local_domain'] ?? '');
        if ($domain !== '') {
            $transport->setLocalDomain($domain);
        }

        return $transport;
    }

    public static function apply(Application $app): void
    {
        $config = $app->make(Repository::class);
        if ($config->get('mail.default') !== self::MAILER || $config->get(self::PANEL_FROM) === true) {
            return;
        }

        $config->set('mail.from', [
            'address' => 'no-reply@'.self::panelHost(),
            'name' => self::serverName($app),
        ]);
    }

    /**
     * Whether the Engine handed the relay's address (`PA_SMTP_HOST`).
     */
    public static function available(): bool
    {
        return Payload::string(config('mail.mailers.'.self::MAILER.'.host')) !== '';
    }

    /**
     * Settings > General's server name. A fresh install's first boot has no
     * settings table yet, and the mailer must not stop the migration that creates it.
     */
    private static function serverName(Application $app): string
    {
        try {
            return Payload::string($app->make(PanelSettings::class)->get('userapp.name')) ?: self::DEFAULT_NAME;
        } catch (QueryException) {
            return self::DEFAULT_NAME;
        }
    }

    /**
     * The panel's own host, the one APP_URL names.
     */
    public static function panelHost(): string
    {
        $host = parse_url(Payload::string(config('app.url')), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'localhost';
    }
}
