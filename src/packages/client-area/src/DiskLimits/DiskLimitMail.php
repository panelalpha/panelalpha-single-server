<?php

namespace PanelAlpha\ClientArea\DiskLimits;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The e-mail a project's users get at each step of a disk-limit episode, in
 * every edition: the use, the limit and, while it is over, when the project
 * is suspended.
 */
final class DiskLimitMail extends Notification implements ShouldQueue
{
    use Queueable;

    public const string EXCEEDED = 'exceeded';

    public const string SUSPENDED = 'suspended';

    public const string CLEARED = 'cleared';

    public function __construct(
        public readonly Application $application,
        public readonly string $step,
        public readonly ?int $usageBytes = null,
        public readonly ?int $limitBytes = null,
        public readonly ?CarbonInterface $suspendAt = null,
        public readonly bool $unsuspended = false,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = (string) ($this->application->name ?: $this->application->domain ?: $this->application->engine_username);
        $lines = [
            'project' => $name,
            'usage' => self::size($this->usageBytes),
            'limit' => self::size($this->limitBytes),
            'date' => $this->suspendAt?->toDayDateTimeString() ?? '',
        ];
        $mail = (new MailMessage)->subject((string) __('client-area::notifications.disk_limit_mail.'.$this->step.'.subject', $lines));
        foreach (['intro', 'when', 'help'] as $part) {
            $key = 'client-area::notifications.disk_limit_mail.'.$this->step.'.'.$part;
            if ($part === 'when' && ($this->step !== self::EXCEEDED)) {
                continue;
            }
            if ($part === 'when' && $this->suspendAt === null) {
                $key = 'client-area::notifications.disk_limit_mail.exceeded.warn_only';
            }
            if ($this->step === self::CLEARED && $part === 'help') {
                $key = 'client-area::notifications.disk_limit_mail.cleared.'.($this->unsuspended ? 'unsuspended' : 'help');
            }
            $text = __($key, $lines);
            if (is_string($text) && $text !== $key) {
                $mail->line($text);
            }
        }

        return $mail;
    }

    /** Bytes as the Client Area shows a size: one decimal, in the largest unit that keeps it at least 1. */
    public static function size(?int $bytes): string
    {
        if ($bytes === null) {
            return '-';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) (int) $value : number_format($value, 1, '.', '')).' '.$units[$unit];
    }
}
