<?php

namespace App\Console\Commands;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\User;
use Illuminate\Console\Command;
use PanelAlpha\ClientArea\Support\Payload;
use Illuminate\Support\Facades\Validator;

class UsersUpdateCommand extends Command
{
    use PasswordValidationRules;

    protected $signature = 'users:update
                            {email : Current account email}
                            {--email= : New email address}
                            {--password= : New plain password}
                            {--disable-two-factor : Turn two-factor authentication off (its secret cannot be read after an application key change)}';

    protected $description = 'Update a user account email and/or password, or turn its two-factor authentication off';

    /**
     * `--disable-two-factor` is the way back in for a user whose two-factor
     * secret the application key cannot decrypt, on a panel with no Admin Area.
     */
    public function handle(): int
    {
        $currentEmail = strtolower(trim(Payload::string($this->argument('email'))));
        $data = $this->requestedChanges();
        $disableTwoFactor = (bool) $this->option('disable-two-factor');

        if ($data === [] && ! $disableTwoFactor) {
            $this->showUsage();

            return self::SUCCESS;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$currentEmail])->first();
        if (! $user) {
            $this->error("User not found: {$currentEmail}");

            return self::FAILURE;
        }

        if (! $this->valid($data, $user)) {
            return self::FAILURE;
        }

        $this->apply($user, $data, $currentEmail, $disableTwoFactor);
        $this->info('User updated: '.$currentEmail.' ('.implode(', ', self::changeSummary($data, $disableTwoFactor)).')');

        return self::SUCCESS;
    }

    /**
     * @return array{email?: string, password?: string}
     */
    private function requestedChanges(): array
    {
        $newEmail = $this->option('email');
        $password = $this->option('password');
        $data = [];
        if ($newEmail !== null && $newEmail !== '') {
            $data['email'] = strtolower(trim(Payload::string($newEmail)));
        }
        if ($password !== null && $password !== '') {
            $data['password'] = Payload::string($password);
        }

        return $data;
    }

    private function showUsage(): void
    {
        $this->line($this->getSynopsis());
        $this->newLine();
        $this->comment('Examples:');
        $this->line('  php artisan users:update user@example.com --email=new@example.com');
        $this->line('  php artisan users:update user@example.com --password=secret123');
        $this->line('  php artisan users:update user@example.com --email=new@example.com --password=secret123');
        $this->line('  php artisan users:update user@example.com --disable-two-factor');
    }

    /**
     * @param  array{email?: string, password?: string}  $data
     */
    private function valid(array $data, User $user): bool
    {
        $rules = [];
        if (array_key_exists('email', $data)) {
            $rules['email'] = ['required', 'email', 'max:255', 'unique:users,email,'.$user->id];
        }
        if (array_key_exists('password', $data)) {
            $rules['password'] = $this->passwordPolicy();
        }

        $validator = Validator::make($data, $rules);
        if (! $validator->fails()) {
            return true;
        }
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }

        return false;
    }

    /**
     * @param  array{email?: string, password?: string}  $data
     */
    private function apply(User $user, array $data, string $currentEmail, bool $disableTwoFactor): void
    {
        if (array_key_exists('email', $data)) {
            self::changeEmail($user, $data['email'], $currentEmail);
        }
        if (array_key_exists('password', $data)) {
            $user->password = $data['password'];
            $user->password_generated = false;
        }
        if ($disableTwoFactor) {
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_required_at' => null,
            ]);
        }
        $user->save();
    }

    /** A name that was the old address (or its local part) follows the new address. */
    private static function changeEmail(User $user, string $email, string $currentEmail): void
    {
        $user->email = $email;
        if ($user->name === strstr($currentEmail, '@', true) || $user->name === $currentEmail) {
            $local = strstr($email, '@', true);
            $user->name = $local === false || $local === '' ? $email : $local;
        }
    }

    /**
     * @param  array{email?: string, password?: string}  $data
     * @return list<string>
     */
    private static function changeSummary(array $data, bool $disableTwoFactor): array
    {
        $changes = [];
        if (array_key_exists('email', $data)) {
            $changes[] = "email={$data['email']}";
        }
        if (array_key_exists('password', $data)) {
            $changes[] = 'password=***';
        }
        if ($disableTwoFactor) {
            $changes[] = 'two-factor=off';
        }

        return $changes;
    }
}
