<?php

namespace App\Models;

use App\Auth\PasswordResetLinks;
use App\Notifications\ResetPassword;
use Database\Factories\UserFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\Contracts\HasApiTokens as HasApiTokensContract;
use Laravel\Sanctum\HasApiTokens;
use PanelAlpha\ClientArea\Contracts\PanelUser;

#[Fillable(['name', 'first_name', 'last_name', 'company_name', 'email', 'password', 'language', 'dark_mode', 'new_device_detection'])]
#[ObservedBy(PasswordResetLinks::class)]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'social_auth'])]
class User extends Authenticatable implements HasApiTokensContract, PanelUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'dark_mode' => 'boolean',
            'password_change_required' => 'boolean',
            'password_generated' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_required_at' => 'datetime',
            'forced_two_factor_pending' => 'boolean',
            'social_auth' => 'array',
        ];
    }

    /**
     * Send the password reset mail with the Client Area reset URL, not
     * Fortify's default web route.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPassword($token));
    }

    /**
     * The admin-forced 2FA deadline has passed and 2FA is still off.
     */
    public function twoFactorAuthRequired(): bool
    {
        /** @var mixed $deadline the `datetime` cast answers a Carbon or null */
        $deadline = $this->getAttribute('two_factor_required_at');

        return ! $this->hasEnabledTwoFactorAuthentication()
            && $deadline instanceof DateTimeInterface
            && Carbon::now()->greaterThan($deadline);
    }

    /**
     * Archived in a paid edition's Admin Area; Community's table has no such column.
     */
    public function isArchived(): bool
    {
        return $this->getAttribute('deleted_at') !== null;
    }

    public function gravatarHash(): string
    {
        return md5(strtolower(trim($this->email)));
    }

    /**
     * Private channel the Client Area listens on: the CA
     * subscribes to `private-user.{gravatar_hash}` for notifications and events.
     */
    public function receivesBroadcastNotificationsOn(): string
    {
        return 'user.'.$this->gravatarHash();
    }
}
