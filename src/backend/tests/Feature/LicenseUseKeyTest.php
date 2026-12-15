<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PanelAlpha\ClientArea\Contracts\LicenceKeyCheck;
use Tests\TestCase;

/**
 * `license:use-key` and the entrypoint block that runs it for
 * PANELALPHA_LICENSE_KEY (`installer.sh --key`), so the licence the value names
 * reaches the panel: a Hub licence key becomes the Admin Area's `licensekey`,
 * an installation id the panel's `app_id`.
 *
 * @see src/entrypoint.sh
 */
final class LicenseUseKeyTest extends TestCase
{
    use RefreshDatabase;

    /** An installation id (a UUID `app_id`). */
    private const string KEY = '7035796c-8895-45c0-bd4b-86edeef7ba7f';

    /** A licence key as the Hub shows it, and as the licence server compares it. */
    private const string LICENCE_KEY = 'abcde-12345-fghij-67890-klmno-12345-pq';

    private const string LICENCE_KEY_NORMALIZED = 'ABCDE12345FGHIJ67890KLMNO12345PQ';

    private const string START = '# --- licence key: start ---';

    private const string END = '# --- licence key: end ---';

    public function test_an_installation_id_becomes_the_app_id_lower_case_and_is_kept_on_a_rerun(): void
    {
        Setting::set('app_id', '0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f');

        $this->artisan('license:use-key', ['key' => strtoupper(self::KEY)])
            ->expectsOutput('installation id set')
            ->assertSuccessful();
        $this->assertSame(self::KEY, Setting::get('app_id'));

        $this->artisan('license:use-key', ['key' => self::KEY])
            ->expectsOutput('installation id kept')
            ->assertSuccessful();
    }

    public function test_a_licence_key_becomes_the_licence_key_setting_and_leaves_the_app_id(): void
    {
        $this->systemSettingsTable();
        Setting::set('app_id', '0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f');
        // The licence server is asked by the licence check, not here: a key is no installation id.
        $this->keyCheck(new \LogicException('an installation id check for a licence key'));

        $this->artisan('license:use-key', ['key' => self::LICENCE_KEY])
            ->expectsOutput('licence key set')
            ->assertSuccessful();
        $this->assertSame(self::LICENCE_KEY_NORMALIZED, $this->systemSetting('licensekey'));
        $this->assertSame('0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f', Setting::get('app_id'));

        $this->artisan('license:use-key', ['key' => self::LICENCE_KEY_NORMALIZED])
            ->expectsOutput('licence key kept')
            ->assertSuccessful();
    }

    public function test_the_same_installer_key_keeps_a_key_the_admin_changed_or_removed(): void
    {
        $this->systemSettingsTable();

        $this->artisan('license:use-key', ['key' => self::LICENCE_KEY])->assertSuccessful();
        DB::table('system_settings')->where('name', 'licensekey')->update(['value' => '']);

        $this->artisan('license:use-key', ['key' => self::LICENCE_KEY])
            ->expectsOutput('licence key kept: it was changed in the Admin Area after the installer set it')
            ->assertSuccessful();
        $this->assertSame('', $this->systemSetting('licensekey'));

        // Another key from the installer is used.
        $this->artisan('license:use-key', ['key' => 'ZYXWV98765UTSRQ43210PONML98765AB'])
            ->expectsOutput('licence key set')
            ->assertSuccessful();
        $this->assertSame('ZYXWV98765UTSRQ43210PONML98765AB', $this->systemSetting('licensekey'));
        $this->assertStringNotContainsString(self::LICENCE_KEY_NORMALIZED, (string) $this->systemSetting('licensekey_installer'));
    }

    public function test_a_licence_key_on_a_panel_without_the_admin_area_changes_nothing(): void
    {
        Setting::set('app_id', '0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f');
        Schema::dropIfExists('system_settings');

        $this->artisan('license:use-key', ['key' => self::LICENCE_KEY])
            ->expectsOutput('This panel keeps no licence key: a Community panel is licensed by its installation id. Nothing was changed.')
            ->assertFailed();
        $this->assertSame('0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f', Setting::get('app_id'));
    }

    /**
     * The Admin Area's table (admin-area-controller), as its migration creates it, where this edition has none.
     */
    private function systemSettingsTable(): void
    {
        if (! Schema::hasTable('system_settings')) {
            Schema::create('system_settings', function (Blueprint $t): void {
                $t->id();
                $t->string('name')->unique();
                $t->text('value');
                $t->timestamps();
            });
        }
    }

    private function systemSetting(string $name): ?string
    {
        $value = DB::table('system_settings')->where('name', $name)->value('value');

        return is_string($value) ? $value : null;
    }

    public function test_an_installation_id_the_licence_server_refuses_changes_nothing(): void
    {
        Setting::set('app_id', '0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f');
        $this->keyCheck(['refusal' => 'The licence server has no paid licence for this key: the panel would run as Community.', 'warning' => null]);

        $this->artisan('license:use-key', ['key' => self::KEY])
            ->expectsOutput('The licence server has no paid licence for this key: the panel would run as Community. Nothing was changed.')
            ->doesntExpectOutput('installation id set')
            ->assertFailed();
        $this->assertSame('0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f', Setting::get('app_id'));
    }

    public function test_an_installation_id_is_used_with_the_checks_warning_or_when_the_server_cannot_be_asked(): void
    {
        Setting::set('app_id', '0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f');
        $this->keyCheck(['refusal' => null, 'warning' => 'The licence for this key is single-server-pro.']);

        $this->artisan('license:use-key', ['key' => self::KEY])
            ->expectsOutput('installation id set')
            ->expectsOutput('The licence for this key is single-server-pro.')
            ->assertSuccessful();
        $this->assertSame(self::KEY, Setting::get('app_id'));

        Setting::set('app_id', '0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f');
        $this->keyCheck(new \RuntimeException('cURL error 7'));
        $this->artisan('license:use-key', ['key' => self::KEY])
            ->expectsOutput('installation id set')
            ->expectsOutput('The licence server could not be asked about this installation id now; run license:verify later.')
            ->assertSuccessful();
        $this->assertSame(self::KEY, Setting::get('app_id'));
    }

    /**
     * @param  array{refusal: string|null, warning: string|null}|\Throwable  $answer
     */
    private function keyCheck(array|\Throwable $answer): void
    {
        $this->app->instance(LicenceKeyCheck::class, new class($answer) implements LicenceKeyCheck
        {
            /** @param  array{refusal: string|null, warning: string|null}|\Throwable  $answer */
            public function __construct(private readonly array|\Throwable $answer) {}

            public function check(string $key): array
            {
                if ($this->answer instanceof \Throwable) {
                    throw $this->answer;
                }

                return $this->answer;
            }
        });
    }

    public function test_a_malformed_key_is_refused_and_the_panel_keeps_its_own(): void
    {
        Setting::set('app_id', '0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f');

        foreach (['short', str_repeat('a', 65), 'bad id with spaces', 'x;rm -rf /'] as $bad) {
            $this->artisan('license:use-key', ['key' => $bad])->assertFailed();
        }
        $this->assertSame('0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f', Setting::get('app_id'));
    }

    public function test_the_entrypoint_uses_it_after_the_migrations_and_before_the_hub_code(): void
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));
        $block = (int) strpos($script, self::START);

        $this->assertGreaterThan((int) strpos($script, 'php artisan migrate --force --no-interaction'), $block);
        $this->assertLessThan((int) strpos($script, '# --- hub install code: start ---'), $block);

        $run = $this->runBlock(self::KEY);
        $this->assertSame(0, $run['code']);
        $this->assertSame(['artisan license:use-key '.self::KEY.' --no-interaction'], $run['calls']);
        $this->assertStringContainsString('[bootstrap] licence key stub', $run['output']);

        $this->assertSame([], $this->runBlock('')['calls']);

        $failed = $this->runBlock(self::KEY, fail: true);
        $this->assertSame(0, $failed['code']);
        $this->assertStringContainsString('PANELALPHA_LICENSE_KEY was not used', $failed['output']);
    }

    /**
     * The block run with a stub `php` that logs its arguments.
     *
     * @return array{code: int, output: string, calls: list<string>}
     */
    private function runBlock(string $key, bool $fail = false): array
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));
        $this->assertSame(1, preg_match('/'.preg_quote(self::START, '/').'(.*?)'.preg_quote(self::END, '/').'/s', $script, $matches));

        $root = sys_get_temp_dir().'/panelalpha-licence-key-'.bin2hex(random_bytes(6));
        mkdir($root.'/bin', 0777, true);
        $calls = $root.'/calls.log';
        file_put_contents($root.'/bin/php', <<<'SH'
#!/bin/bash
printf '%s\n' "$*" >> "$PANELALPHA_TEST_CALLS"
[[ "$PANELALPHA_TEST_FAIL" == "1" ]] && { echo "refused"; exit 1; }
echo "licence key stub"
SH);
        chmod($root.'/bin/php', 0755);
        file_put_contents($root.'/fragment.sh', "#!/bin/bash\nset -e\nBACKEND_ROOT=\"{$root}\"\n".$matches[1]);

        $inherited = getenv();
        $environment = array_merge(is_array($inherited) ? $inherited : [], [
            'PATH' => $root.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
            'PANELALPHA_TEST_CALLS' => $calls,
            'PANELALPHA_TEST_FAIL' => $fail ? '1' : '0',
            'PANELALPHA_LICENSE_KEY' => $key,
        ]);

        $pipes = [];
        $process = proc_open(['bash', $root.'/fragment.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $logged = is_file($calls) ? (string) file_get_contents($calls) : '';

        return ['code' => $code, 'output' => $output, 'calls' => array_values(array_filter(explode("\n", $logged)))];
    }
}
