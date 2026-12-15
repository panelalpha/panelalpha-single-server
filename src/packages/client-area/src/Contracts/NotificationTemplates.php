<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Mail\Mailable;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;

/**
 * Editable templates for the notifications sent to users: an application
 * notification's in-app text and email (each switchable) and the password
 * reset mail. Without templates every in-app copy keeps its own text and no
 * application email is sent.
 *
 * A user notification not about an application (e.g. a login from a new
 * device) goes through `mailsUser()` / `userMail()`.
 */
interface NotificationTemplates
{
    /**
     * Whether the notification's in-app copy is kept in the user's bell (the
     * `database` channel and the payload's `enabled`). The broadcast that
     * refreshes the open Client Area is sent either way.
     */
    public function storesInApp(ApplicationNotification $notification): bool;

    /**
     * Whether the notification is mailed to `$notifiable` too.
     */
    public function mails(ApplicationNotification $notification, object $notifiable): bool;

    /**
     * The in-app text (`html_text`) from the template, or null for the
     * notification's own text.
     */
    public function inAppText(ApplicationNotification $notification, object $notifiable): ?string;

    /**
     * The notification's email; asked only when `mails()` said yes.
     */
    public function applicationMail(ApplicationNotification $notification, object $notifiable): Mailable;

    /**
     * The password reset mail from the template, or null for the host's own.
     */
    public function passwordResetMail(object $notifiable, string $url): ?Mailable;

    /**
     * Whether the user notification `$type` – one not about an application,
     * such as `user.system.new_device_login` – is mailed to `$notifiable`.
     */
    public function mailsUser(string $type, object $notifiable): bool;

    /**
     * That user notification's email with its own variables; asked only when
     * `mailsUser()` said yes.
     *
     * @param  array<string, mixed>  $variables
     */
    public function userMail(string $type, object $notifiable, array $variables): Mailable;
}
