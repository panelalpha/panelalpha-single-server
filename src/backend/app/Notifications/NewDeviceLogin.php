<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use PanelAlpha\ClientArea\Contracts\NotificationTemplates;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * A login from a device the user's `new_device_detection` signals do not know.
 *
 * Broadcast on the user's private `user.{gravatar_hash}` channel and kept in
 * the bell, so every other open session sees the sign-in; the paid edition
 * also mails the "Login from New Device" template. The bell's text is the
 * Client Area's own (the template has no in-app message).
 *
 * The device is kept as plain values so the queued notification describes
 * the login request.
 */
final class NewDeviceLogin extends Notification implements ShouldQueue
{
    use Queueable;

    public const string TYPE = 'user.system.new_device_login';

    /** The 1.x labels of a user agent the parser does not know. */
    private const string UNKNOWN_BROWSER = 'unknown browser';

    private const string UNKNOWN_DEVICE = 'unknown device';

    public function __construct(
        public readonly string $ipAddress,
        public readonly ?string $browser,
        public readonly ?string $device,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['broadcast', 'database'];
        if (app(NotificationTemplates::class)->mailsUser(self::TYPE, $notifiable)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): Mailable
    {
        return app(NotificationTemplates::class)->userMail(self::TYPE, $notifiable, $this->variables());
    }

    public function broadcastType(): string
    {
        return self::TYPE;
    }

    /**
     * The database channel's `type` column: the CA type, not the class name.
     */
    public function databaseType(object $notifiable): string
    {
        return self::TYPE;
    }

    /**
     * The bell's row and the websocket copy: the shape of every Client Area
     * notification (`type`, `is_error`, `enabled`, `html_text`) plus the
     * device. The CA renders `html_text` with v-html, so the user-agent
     * labels are escaped.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $variables = $this->variables();

        return [
            'type' => self::TYPE,
            'is_error' => false,
            'enabled' => true,
            'html_text' => Payload::string(trans('client-area::notifications.'.self::TYPE, [
                'browser' => e(Payload::string($variables['browser'])),
                'device' => e(Payload::string($variables['device'])),
                'ip' => e($this->ipAddress),
            ])),
            'device' => [
                'ip_address' => $this->ipAddress,
                'browser' => $variables['browser'],
                'device' => $variables['device'],
            ],
        ];
    }

    /**
     * The template's own variables (as in 1.x): the Client Area's password reset
     * and device list pages. `location` stays empty, as 1.x had no IP lookup.
     *
     * @return array<string, string>
     */
    public function variables(): array
    {
        $base = app(PanelUrl::class)->base();

        return [
            'ip_address' => $this->ipAddress,
            'browser' => $this->browser ?? self::UNKNOWN_BROWSER,
            'device' => $this->device ?? self::UNKNOWN_DEVICE,
            // The reset page needs a mailed token; My Account changes the password after sign-in.
            'reset_password_url' => $base.'/my-account?change_password_required=true',
            'devices_list_url' => $base.'/my-account',
        ];
    }
}
