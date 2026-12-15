<?php

namespace PanelAlpha\ClientArea\DiskLimits;

use PanelAlpha\ClientArea\Contracts\PanelSettings;

/**
 * The admin's choices for projects over their disk limit: how many days they
 * have to get back under it before the panel suspends them, and whether it
 * suspends at all (off: it only warns). Every edition reads them; the Admin
 * Area changes them.
 */
final class DiskLimitSettings
{
    public const string GRACE_DAYS = 'disk_limit.grace_days';

    public const string AUTO_SUSPEND = 'disk_limit.auto_suspend';

    public const int DEFAULT_GRACE_DAYS = 7;

    public const int MAX_GRACE_DAYS = 365;

    public function __construct(private readonly PanelSettings $settings) {}

    public function graceDays(): int
    {
        $value = $this->settings->get(self::GRACE_DAYS);

        return $value !== null && ctype_digit($value) ? min((int) $value, self::MAX_GRACE_DAYS) : self::DEFAULT_GRACE_DAYS;
    }

    public function autoSuspend(): bool
    {
        return $this->settings->get(self::AUTO_SUSPEND, '1') !== '0';
    }

    /**
     * @return array{grace_days: int, auto_suspend: bool}
     */
    public function toArray(): array
    {
        return ['grace_days' => $this->graceDays(), 'auto_suspend' => $this->autoSuspend()];
    }

    public function update(int $graceDays, bool $autoSuspend): void
    {
        $this->settings->set(self::GRACE_DAYS, (string) max(0, min($graceDays, self::MAX_GRACE_DAYS)));
        $this->settings->set(self::AUTO_SUSPEND, $autoSuspend ? '1' : '0');
    }
}
