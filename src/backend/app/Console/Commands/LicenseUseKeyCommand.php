<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PanelAlpha\ClientArea\Contracts\LicenceKeyCheck;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * Applies PANELALPHA_LICENSE_KEY (`installer.sh --key`) at every start. It holds:
 *
 *  - a Hub licence key (32 letters and digits, in groups of five): stored as the
 *    Admin Area's `licensekey` setting; the licence check binds it to this
 *    panel's `app_id`, so the key must not become the `app_id`;
 *  - an installation id (UUID-like): becomes the `app_id`, lower-case. A paid
 *    build checks it first ({@see LicenceKeyCheck}) so the panel does not
 *    silently run as Community; an unreachable server only warns.
 *
 * A key is set once per value, so an Admin Area change survives the next start.
 */
final class LicenseUseKeyCommand extends Command
{
    /** The licence server's rule for the installation id it binds a licence to. */
    public const string PATTERN = '/^[A-Za-z0-9-]{16,64}$/';

    /** The length of a licence key without its dashes. */
    public const int LICENCE_KEY_LENGTH = 32;

    /** The Admin Area's licence key setting (admin-area-controller `LicenceClient::LICENCE_KEY`). */
    public const string LICENCE_KEY_SETTING = 'licensekey';

    /** A hash of the licence key this command last set, so a later Admin Area change is kept. */
    public const string INSTALLER_KEY_SETTING = 'licensekey_installer';

    protected $signature = 'license:use-key {key : The licence key from the PanelAlpha Hub, or the installation id}';

    protected $description = 'Use the given licence key (or installation id) on this panel';

    public function handle(LicenceKeyCheck $check): int
    {
        $input = trim(Payload::string($this->argument('key')));

        $licenceKey = self::licenceKey($input);
        if ($licenceKey !== null) {
            return $this->useLicenceKey($licenceKey);
        }

        return $this->useInstallationId(strtolower($input), $check);
    }

    /**
     * The key as the licence server compares it (upper-case, no dashes), or
     * null when `$input` is not a licence key: 32 letters and digits, written
     * without dashes or in groups of five. A UUID never matches (8-4-4-4-12).
     */
    public static function licenceKey(string $input): ?string
    {
        $raw = strtoupper(trim($input));
        $key = str_replace('-', '', $raw);
        if (preg_match('/^[A-Z0-9]{'.self::LICENCE_KEY_LENGTH.'}$/', $key) !== 1) {
            return null;
        }

        return $raw === $key || $raw === implode('-', str_split($key, 5)) ? $key : null;
    }

    private function useLicenceKey(string $key): int
    {
        // The table is the Admin Area's (admin-area-controller): a Community panel has none.
        if (! Schema::hasTable('system_settings')) {
            $this->error('This panel keeps no licence key: a Community panel is licensed by its installation id. Nothing was changed.');

            return self::FAILURE;
        }

        $stored = strtoupper(str_replace('-', '', trim(Payload::string(self::systemSetting(self::LICENCE_KEY_SETTING)))));
        if ($stored === $key) {
            $this->line('licence key kept');

            return self::SUCCESS;
        }

        $fingerprint = hash('sha256', $key);
        if (self::systemSetting(self::INSTALLER_KEY_SETTING) === $fingerprint) {
            $this->line('licence key kept: it was changed in the Admin Area after the installer set it');

            return self::SUCCESS;
        }

        self::setSystemSetting(self::LICENCE_KEY_SETTING, $key);
        self::setSystemSetting(self::INSTALLER_KEY_SETTING, $fingerprint);
        $this->line('licence key set');
        $this->line('The licence server checks it at the next licence check (php artisan license:verify).');

        return self::SUCCESS;
    }

    private function useInstallationId(string $id, LicenceKeyCheck $check): int
    {
        if (preg_match(self::PATTERN, $id) !== 1) {
            $this->error('This is neither a licence key (32 letters and digits, in groups of five) nor an installation id (16-64 letters, digits or dashes).');

            return self::FAILURE;
        }

        if (Setting::get('app_id') === $id) {
            $this->line('installation id kept');

            return self::SUCCESS;
        }

        try {
            $answer = $check->check($id);
        } catch (Throwable $e) {
            Log::warning('license:use-key: the licence server could not be asked', ['exception' => $e::class]);
            $answer = ['refusal' => null, 'warning' => 'The licence server could not be asked about this installation id now; run license:verify later.'];
        }
        if ($answer['refusal'] !== null) {
            $this->error($answer['refusal'].' Nothing was changed.');

            return self::FAILURE;
        }

        Setting::set('app_id', $id);
        $this->line('installation id set');
        if ($answer['warning'] !== null) {
            $this->warn($answer['warning']);
        }

        return self::SUCCESS;
    }

    private static function systemSetting(string $name): ?string
    {
        return Payload::nullableString(DB::table('system_settings')->where('name', $name)->value('value'));
    }

    private static function setSystemSetting(string $name, string $value): void
    {
        $now = Carbon::now();
        if (DB::table('system_settings')->where('name', $name)->exists()) {
            DB::table('system_settings')->where('name', $name)->update(['value' => $value, 'updated_at' => $now]);

            return;
        }
        DB::table('system_settings')->insert(['name' => $name, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
    }
}
