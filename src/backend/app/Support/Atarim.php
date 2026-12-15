<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Atarim collaboration links. The old panel kept the referral link in its
 * `integrations` table; here it lives in the host's `settings` table, bound as
 * the controller's `AtarimSettings`.
 */
final class Atarim
{
    public static function isEnabled(): bool
    {
        return filter_var(Setting::get('atarim-enabled', '0'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The configured referral link (`atarim-link`), '' when unset.
     */
    public static function referralLink(): string
    {
        return (string) Setting::get('atarim-link', '');
    }
}
