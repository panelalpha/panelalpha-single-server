<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use PanelAlpha\ClientArea\Http\RequestActivity;

/**
 * A client's two-factor changes and a password reset through the mailed link,
 * in the Activity Log under the 1.x names. Starting the two-factor setup
 * changes nothing until a code confirms it, so neither the start nor giving it
 * up is logged. No entry carries a code, a secret or a password.
 */
final readonly class AccountSecurityActivity
{
    public function __construct(private RequestActivity $activity) {}

    public static function listen(): void
    {
        Event::listen(TwoFactorAuthenticationConfirmed::class, [self::class, 'confirmed']);
        Event::listen(TwoFactorAuthenticationDisabled::class, [self::class, 'disabled']);
        Event::listen(RecoveryCodesGenerated::class, [self::class, 'recoveryCodesCreated']);
        Event::listen(PasswordReset::class, [self::class, 'passwordReset']);
    }

    public function confirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        $this->record('user.two_factor.confirm', $event->user);
    }

    public function disabled(TwoFactorAuthenticationDisabled $event): void
    {
        if ($event->user instanceof User && ($event->user->getPrevious()['two_factor_confirmed_at'] ?? null) !== null) {
            $this->record('user.two_factor.disable', $event->user);
        }
    }

    public function recoveryCodesCreated(RecoveryCodesGenerated $event): void
    {
        $this->record('user.two_factor.create_recovery_codes', $event->user);
    }

    public function passwordReset(PasswordReset $event): void
    {
        $this->record('user.password.reset', $event->user);
    }

    /** A paid edition's admin has the admin log. */
    private function record(string $action, mixed $user): void
    {
        if ($user instanceof User) {
            $this->activity->record(request(), $action, $user->getAuthIdentifier(), null, null);
        }
    }
}
