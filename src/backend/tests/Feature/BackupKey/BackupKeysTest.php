<?php

namespace Tests\Feature\BackupKey;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PanelAlpha\ClientArea\BackupKey\BackupKey;
use PanelAlpha\ClientArea\BackupKey\BackupKeyRefusal;
use PanelAlpha\ClientArea\BackupKey\BackupKeys;
use PanelAlpha\ClientArea\BackupKey\BackupKeyVault;
use PanelAlpha\ClientArea\Console\SyncBackupKeyCommand;
use PanelAlpha\ClientArea\Jobs\SyncBackupKeyJob;
use PanelAlpha\ClientArea\Models\BackupKeyEngineState;
use PanelAlpha\ClientArea\Projects\StoredBackupFailure;
use PanelAlpha\ClientArea\Projects\TemplateInstallFailure;
use PanelAlpha\ClientArea\Support\DemoModeRefusal;
use PanelAlpha\EngineClient\Api\BackupKeyApi;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Api\StoredBackupsApi;
use PanelAlpha\EngineClient\Contracts\BackupKeySupplier;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Support\BackupKeyState;
use PanelAlpha\EngineClient\Support\StoredBackup;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;
use PanelAlpha\EngineClient\Support\TaskOutcome;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The panel's backup key ({@see BackupKeys}): the key the panel makes, keeps
 * encrypted and gives to its Engine, which seals the secret values of its
 * backup and template manifests with it (Engine 2.5.0, `backup_manifest_key`).
 * Making and storing it, its fingerprint, giving it to the Engine and keeping
 * it there, waiting for an Engine that cannot take it, rotating, importing,
 * exporting, removing an earlier key, the refusal on a demo panel, and the
 * one more try of a restore the Engine refused for lack of the key.
 *
 * Engine (develop-2-5-0): core/routes/api.php:588-590,
 * core/app/Http/Controllers/SystemBackupKeyController.php:39, :84, :118,
 * core/app/Lib/Backup/ManifestKey/ManifestKey.php:22, :40.
 */
final class BackupKeysTest extends TestCase
{
    use EngineFixtures;
    use FakesBackupKeyEngine;
    use RefreshDatabase;

    /** What the Engine answers to `POST projects` and `PUT projects/{u}/source`: null is the 202. */
    private ?string $restoreNeeds = null;

    private int $restoreCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        Http::preventStrayRequests();
    }

    private function keys(): BackupKeys
    {
        return app(BackupKeys::class);
    }

    private function vault(): BackupKeyVault
    {
        return app(BackupKeyVault::class);
    }

    private function client(): EngineClient
    {
        return app(EngineResolver::class)->forEngine(1);
    }

    public function test_a_key_is_32_random_bytes_named_by_the_first_16_hex_characters_of_their_sha256(): void
    {
        $key = BackupKey::generate();
        $other = BackupKey::generate();

        $this->assertSame(44, strlen($key->encoded()));
        $this->assertSame(32, strlen((string) base64_decode($key->encoded(), true)));
        $this->assertNotSame($key->encoded(), $other->encoded());
        $this->assertSame(substr(hash('sha256', (string) base64_decode($key->encoded(), true)), 0, 16), $key->fingerprint());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $key->fingerprint());
        $this->assertSame($key->fingerprint(), BackupKey::fromBase64($key->encoded())->fingerprint());
        // A known vector: 32 bytes 0x00..0x1f.
        $bytes = implode('', array_map('chr', range(0, 31)));
        $this->assertSame(substr(hash('sha256', $bytes), 0, 16), BackupKey::fromBase64(base64_encode($bytes))->fingerprint());
        $this->assertSame('630dcd2966c4336691125448bbb25b4f', substr(hash('sha256', $bytes), 0, 32));
    }

    public function test_only_what_an_engine_takes_is_a_key(): void
    {
        foreach (['', 'short', base64_encode(str_repeat('a', 31)), base64_encode(str_repeat('a', 33)), base64_encode(str_repeat("\x07", 32)), rtrim(base64_encode(random_bytes(32)), '=').'!', ' '.base64_encode(random_bytes(32))] as $bad) {
            try {
                BackupKey::fromBase64($bad);
                $this->fail('Taken as a key: '.strlen($bad).' characters.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue(BackupKey::isFingerprint('3f9a1c0b77d2e4a6'));
        $this->assertFalse(BackupKey::isFingerprint('3F9A1C0B77D2E4A6'));
        $this->assertFalse(BackupKey::isFingerprint("3f9a1c0b77d2e4a6\n"));
    }

    public function test_a_key_shows_its_fingerprint_alone_in_a_dump_and_is_never_serialised(): void
    {
        $key = BackupKey::generate();

        $dump = print_r($key, true).var_export($key->__debugInfo(), true);
        $this->assertStringContainsString($key->fingerprint(), $dump);
        $this->assertStringNotContainsString($key->encoded(), $dump);
        $this->assertStringNotContainsString((string) base64_decode($key->encoded(), true), $dump);
        $this->expectException(\LogicException::class);
        serialize($key);
    }

    public function test_enabling_makes_a_key_keeps_it_encrypted_and_gives_it_to_the_engine(): void
    {
        $this->fakeEngine();
        $this->assertSame(BackupKeys::STATE_OFF, $this->keys()->state());

        $this->keys()->enable();

        $sent = $this->keysSentTo();
        $this->assertCount(1, $sent);
        $key = BackupKey::fromBase64($sent[0]);
        $this->assertSame(BackupKeys::STATE_ACTIVE, $this->keys()->state());
        $this->assertSame($key->fingerprint(), $this->vault()->currentFingerprint());
        $this->assertSame($key->encoded(), $this->vault()->current()?->encoded());

        // At rest the setting is sealed with the app key: the row holds neither the key nor its bytes.
        $row = (string) DB::table('settings')->where('name', BackupKeyVault::SETTING)->value('value');
        $this->assertNotSame('', $row);
        $this->assertStringNotContainsString($key->encoded(), $row);
        $this->assertStringNotContainsString($key->fingerprint(), $row);
        $this->assertStringStartsWith(Setting::ENCRYPTED_PREFIX, $row);
        // The fingerprint beside it is plain, and no key.
        $this->assertSame($key->fingerprint(), DB::table('settings')->where('name', BackupKeyVault::FINGERPRINT_SETTING)->value('value'));

        $state = BackupKeyEngineState::query()->where('engine_id', 1)->firstOrFail();
        $this->assertTrue($state->supported);
        $this->assertSame($key->fingerprint(), $state->fingerprint);
        $this->assertNotNull($state->synced_at);
        $this->assertStringNotContainsString($key->encoded(), (string) json_encode($state->getAttributes()));
    }

    public function test_the_status_names_keys_by_fingerprint_and_never_holds_one(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $this->keys()->rotate();
        $encoded = array_map(static fn (BackupKey $key): string => $key->encoded(), $this->vault()->all());

        $status = $this->keys()->status();
        $json = (string) json_encode($status);

        $this->assertSame(BackupKeys::STATE_ACTIVE, $status['state']);
        $this->assertSame($this->vault()->currentFingerprint(), $status['fingerprint']);
        $this->assertCount(1, $status['earlier']);
        $this->assertSame(2, $status['keys_held']);
        $this->assertSame('backup_manifest_key', $status['engine_feature']);
        $this->assertSame('in_sync', $status['engines'][0]['status']);
        $this->assertSame(['export_needed'], $status['warnings']);
        $this->assertCount(2, $encoded);
        foreach ($encoded as $key) {
            $this->assertStringNotContainsString($key, $json);
        }
    }

    public function test_a_second_enable_is_refused_and_the_key_stays(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $fingerprint = $this->vault()->currentFingerprint();

        try {
            $this->keys()->enable();
            $this->fail('A second key was made.');
        } catch (BackupKeyRefusal $e) {
            $this->assertSame(BackupKeyRefusal::ALREADY_ENABLED, $e->reason);
            $this->assertSame(409, $e->status());
        }
        $this->assertSame($fingerprint, $this->vault()->currentFingerprint());
        $this->assertCount(1, $this->keysSentTo());
    }

    public function test_an_engine_without_the_feature_keeps_the_key_from_being_given_out_until_it_is_updated(): void
    {
        $this->fakeEngine(features: ['backup_templates'], version: '2.4.1');

        $this->keys()->enable();

        $this->assertSame(BackupKeys::STATE_WAITING, $this->keys()->state());
        $this->assertNotNull($this->vault()->currentFingerprint());
        $this->assertSame([], $this->keyCalls, 'No backup key route of an Engine without the feature is called.');
        $status = $this->keys()->status();
        $this->assertSame([1], $status['engines_waiting']);
        $this->assertSame('outdated', $status['engines'][0]['status']);
        $this->assertFalse($status['engines'][0]['supported']);

        // The Engine is updated: the next scheduled check gives it the key.
        $this->engineLists('engine.example.com', 'backup_templates', 'backup_manifest_key');
        $this->assertSame(0, Artisan::call(SyncBackupKeyCommand::NAME));

        $this->assertSame(BackupKeys::STATE_ACTIVE, $this->keys()->state());
        $this->assertSame([$this->vault()->current()?->encoded()], $this->keysSentTo());
        $this->assertSame('in_sync', $this->keys()->status()['engines'][0]['status']);
        $this->assertStringNotContainsString((string) $this->vault()->current()?->encoded(), Artisan::output());
    }

    public function test_the_check_gives_the_key_again_to_an_engine_that_lost_it_or_cannot_read_it(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $encoded = (string) $this->vault()->current()?->encoded();

        // In step: the check only reads.
        $this->keys()->sync();
        $this->assertSame([$encoded], $this->keysSentTo());

        // A reinstalled Engine holds no key.
        $this->engines['engine.example.com'] = ['keys' => [], 'current' => null] + $this->engines['engine.example.com'];
        $this->keys()->sync();
        $this->assertSame([$encoded, $encoded], $this->keysSentTo());

        // Its APP_KEY changed: it holds keys it cannot open, and its backups fail until the key is set again.
        $this->engines['engine.example.com']['unreadable'] = true;
        $this->keys()->sync();
        $this->assertSame([$encoded, $encoded, $encoded], $this->keysSentTo());
        $state = BackupKeyEngineState::query()->where('engine_id', 1)->firstOrFail();
        $this->assertFalse($state->unreadable);
        $this->assertSame(self::fingerprintOf($encoded), $state->fingerprint);

        // Another key was made current on the Engine by hand: the panel's goes back on top, the other stays for reading.
        $foreign = base64_encode(random_bytes(32));
        (new BackupKeyApi($this->client()))->set($foreign);
        $this->keys()->sync();
        $this->assertSame(self::fingerprintOf($encoded), $this->engines['engine.example.com']['current']);
        $status = $this->keys()->status();
        $this->assertSame([self::fingerprintOf($foreign)], $status['engines'][0]['unknown_keys']);
        $this->assertContains('unknown_keys', $status['warnings']);
    }

    public function test_an_engine_that_cannot_be_asked_is_recorded_and_asked_again(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $this->engines['engine.example.com']['down'] = true;
        $this->engines['engine.example.com']['keys'] = [];
        $this->engines['engine.example.com']['current'] = null;

        $this->keys()->sync();

        $status = $this->keys()->status();
        $this->assertSame('error', $status['engines'][0]['status']);
        $this->assertNotNull($status['engines'][0]['error']);
        $this->assertContains('engines_out_of_sync', $status['warnings']);

        $this->engines['engine.example.com']['down'] = false;
        $this->keys()->sync();
        $this->assertSame('in_sync', $this->keys()->status()['engines'][0]['status']);
    }

    public function test_rotating_makes_a_new_current_key_and_keeps_the_earlier_one_everywhere(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $first = (string) $this->vault()->current()?->encoded();

        $this->keys()->rotate();

        $second = (string) $this->vault()->current()?->encoded();
        $this->assertNotSame($first, $second);
        $this->assertSame([$first, $second], $this->keysSentTo());
        $this->assertSame(self::fingerprintOf($second), $this->engines['engine.example.com']['current']);
        $this->assertArrayHasKey(self::fingerprintOf($first), $this->engines['engine.example.com']['keys']);
        $this->assertTrue($this->vault()->holds(self::fingerprintOf($first)));
        $this->assertSame([self::fingerprintOf($first)], array_column($this->keys()->status()['earlier'], 'fingerprint'));

        // A new Engine (or a reinstalled one) is given the earlier key too, and the current one stays its current key.
        $this->engines['engine.example.com'] = ['keys' => [], 'current' => null] + $this->engines['engine.example.com'];
        $this->keyCalls = [];
        $this->keys()->sync();
        $this->assertSame([$second, $first, $second], $this->keysSentTo());
        $this->assertSame(self::fingerprintOf($second), $this->engines['engine.example.com']['current']);
        $this->assertSame('in_sync', $this->keys()->status()['engines'][0]['status']);
    }

    /**
     * Two rotations sent at once: the second waits for the first one's lock,
     * and it read the settings before that, so the key set it changes must be
     * read again under the lock or the first one's new key is lost.
     */
    public function test_a_rotation_that_waited_for_another_keeps_the_key_that_one_made(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $first = (string) $this->vault()->currentFingerprint();
        // What the waiting request read before the other one rotated.
        $readBefore = Setting::query()->pluck('value', 'name')->all();

        $this->keys()->rotate();
        $second = (string) $this->vault()->currentFingerprint();
        app()->instance(Setting::VALUES, $readBefore);
        $this->keys()->rotate();

        Setting::forget();
        $third = (string) $this->vault()->currentFingerprint();
        $this->assertCount(3, array_unique([$first, $second, $third]));
        foreach ([$first, $second, $third] as $fingerprint) {
            $this->assertTrue($this->vault()->holds($fingerprint), "The panel lost key {$fingerprint}.");
        }
        $this->assertEqualsCanonicalizing([$first, $second], array_column($this->keys()->status()['earlier'], 'fingerprint'));
        $this->assertSame($third, $this->engines['engine.example.com']['current']);
    }

    public function test_an_engine_that_takes_a_key_for_reading_is_given_each_earlier_key_in_one_call(): void
    {
        $this->fakeEngine(features: ['backup_manifest_key', 'backup_key_reading_only']);
        $this->keys()->enable();
        $first = (string) $this->vault()->current()?->encoded();
        $this->keys()->rotate();
        $second = (string) $this->vault()->current()?->encoded();
        // A key that becomes current is set as before: no `current` is sent.
        $this->assertSame([[$first, null], [$second, null]], $this->keysSentWithCurrent());

        // A reinstalled Engine: the current key, then the earlier one for reading only, and the current key is not set again.
        $this->engines['engine.example.com'] = ['keys' => [], 'current' => null] + $this->engines['engine.example.com'];
        $this->keyCalls = [];
        $this->keys()->sync();
        $this->assertSame([[$second, null], [$first, false]], $this->keysSentWithCurrent());
        $this->assertSame(self::fingerprintOf($second), $this->engines['engine.example.com']['current']);
        $this->assertArrayHasKey(self::fingerprintOf($first), $this->engines['engine.example.com']['keys']);
        $this->assertSame('in_sync', $this->keys()->status()['engines'][0]['status']);

        // A pasted earlier key: one call, and the Engine still seals with the panel's current key.
        $older = base64_encode(random_bytes(32));
        $this->keyCalls = [];
        $this->assertSame('earlier', $this->keys()->import($older)['role']);
        $this->assertSame([[$older, false]], $this->keysSentWithCurrent());
        $this->assertSame(self::fingerprintOf($second), $this->engines['engine.example.com']['current']);

        // A restore refused for lack of the earlier key: the key is given for reading in one call.
        unset($this->engines['engine.example.com']['keys'][self::fingerprintOf($first)]);
        $this->keyCalls = [];
        $this->assertTrue($this->keys()->supply($this->client(), self::fingerprintOf($first)));
        $this->assertSame([[$first, false]], $this->keysSentWithCurrent());
        $this->assertSame(self::fingerprintOf($second), $this->engines['engine.example.com']['current']);
    }

    public function test_an_engine_without_reading_only_keys_is_never_sent_current_and_gets_its_current_key_back_last(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $first = (string) $this->vault()->current()?->encoded();
        $this->keys()->rotate();
        $second = (string) $this->vault()->current()?->encoded();
        $older = base64_encode(random_bytes(32));
        $this->keys()->import($older);

        // Such an Engine would ignore `current: false` and make the key its current one: it is never sent.
        $this->engines['engine.example.com'] = ['keys' => [], 'current' => null] + $this->engines['engine.example.com'];
        $this->keyCalls = [];
        $this->keys()->sync();
        $sent = $this->keysSentWithCurrent();
        $this->assertCount(4, $sent);
        $this->assertSame([[$second, null], [$second, null]], [$sent[0], $sent[3]]);
        $this->assertEqualsCanonicalizing([[$first, null], [$older, null]], [$sent[1], $sent[2]]);
        $this->assertSame(self::fingerprintOf($second), $this->engines['engine.example.com']['current']);

        unset($this->engines['engine.example.com']['keys'][self::fingerprintOf($first)]);
        $this->keyCalls = [];
        $this->assertTrue($this->keys()->supply($this->client(), self::fingerprintOf($first)));
        $this->assertSame([[$first, null], [$second, null]], $this->keysSentWithCurrent());
        $this->assertSame(self::fingerprintOf($second), $this->engines['engine.example.com']['current']);
    }

    /**
     * A fingerprint is 16 hex characters; about one key in 2 000 has only
     * digits there (no leading zero), and PHP turns such an array key into an
     * integer. It is still a fingerprint.
     */
    public function test_a_key_whose_fingerprint_is_only_digits_is_kept_rotated_and_given_out(): void
    {
        $this->fakeEngine();
        $numeric = self::keyWithDigitsOnlyFingerprint();
        $fingerprint = $numeric->fingerprint();
        $this->assertMatchesRegularExpression('/^[1-9][0-9]{15}$/', $fingerprint);

        $this->vault()->makeCurrent($numeric);
        $this->assertFalse($this->vault()->unreadable());
        $this->assertSame($fingerprint, $this->vault()->currentFingerprint());
        $this->assertSame($numeric->encoded(), $this->vault()->current()?->encoded());
        $this->assertSame([['fingerprint' => $fingerprint, 'current' => true]], array_map(static fn (array $entry): array => ['fingerprint' => $entry['fingerprint'], 'current' => $entry['current']], $this->vault()->described()));
        $this->assertSame([$fingerprint], array_map('strval', array_keys($this->vault()->all())));

        $this->keys()->sync();
        $this->assertSame([$numeric->encoded()], $this->keysSentTo());
        $this->assertSame(BackupKeys::STATE_ACTIVE, $this->keys()->state());
        $this->assertSame('in_sync', $this->keys()->status()['engines'][0]['status']);

        // Rotating keeps it as the earlier key, here and on the Engine.
        $this->keyCalls = [];
        $this->keys()->rotate();
        $this->assertTrue($this->vault()->holds($fingerprint));
        $this->assertNotSame($fingerprint, $this->vault()->currentFingerprint());
        $this->assertSame([$fingerprint], array_column($this->keys()->status()['earlier'], 'fingerprint'));
        $this->assertArrayHasKey($fingerprint, $this->engines['engine.example.com']['keys']);

        // A recovery file that carries it as an earlier key brings it back on a fresh panel.
        $file = $this->keys()->export('admin@example.com');
        $this->assertSame($fingerprint, $file['earlier'][0]['fingerprint']);
        DB::table('settings')->where('name', 'like', 'backup-key.%')->delete();
        Setting::forget();
        BackupKeyEngineState::query()->delete();
        $imported = $this->keys()->import((string) json_encode($file));
        $this->assertContains($fingerprint, $imported['added']);
        $this->assertTrue($this->vault()->holds($fingerprint));
        $this->assertFalse($this->vault()->unreadable());
        $this->assertCount(2, $this->vault()->described());
    }

    private static function keyWithDigitsOnlyFingerprint(): BackupKey
    {
        do {
            $key = BackupKey::fromBase64(base64_encode(random_bytes(BackupKey::BYTES)));
        } while (preg_match('/^[1-9][0-9]{15}$/', $key->fingerprint()) !== 1);

        return $key;
    }

    public function test_rotating_is_refused_without_a_key_and_with_as_many_keys_as_an_engine_holds(): void
    {
        $this->fakeEngine();
        try {
            $this->keys()->rotate();
            $this->fail('Rotated without a key.');
        } catch (BackupKeyRefusal $e) {
            $this->assertSame(BackupKeyRefusal::NOT_ENABLED, $e->reason);
        }

        $this->keys()->enable();
        for ($i = 1; $i < BackupKeyVault::MAX_KEYS; $i++) {
            $this->keys()->rotate();
        }
        $this->assertSame(16, $this->keys()->status()['keys_held']);
        $current = $this->vault()->currentFingerprint();

        try {
            $this->keys()->rotate();
            $this->fail('A seventeenth key was made.');
        } catch (BackupKeyRefusal $e) {
            $this->assertSame(BackupKeyRefusal::KEYS_FULL, $e->reason);
            $this->assertSame(409, $e->status());
        }
        $this->assertSame($current, $this->vault()->currentFingerprint());
        $this->assertCount(16, $this->engines['engine.example.com']['keys']);
    }

    public function test_an_engine_with_no_room_keeps_the_current_key_first_and_says_why_it_is_out_of_step(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $this->keys()->rotate();
        // The Engine is reinstalled and was given 15 keys by hand.
        $this->engines['engine.example.com'] = ['keys' => [], 'current' => null] + $this->engines['engine.example.com'];
        for ($i = 0; $i < 15; $i++) {
            (new BackupKeyApi($this->client()))->set(base64_encode(random_bytes(32)));
        }

        $this->keys()->sync();

        // The current key took the last place; the earlier one found none.
        $this->assertSame($this->vault()->currentFingerprint(), $this->engines['engine.example.com']['current']);
        $status = $this->keys()->status();
        $this->assertSame('error', $status['engines'][0]['status']);
        $this->assertSame('backup_keys_full', $status['engines'][0]['error_code']);
        $this->assertSame(__('client-area::backup_key.engine.backup_keys_full'), $status['engines'][0]['error']);
    }

    public function test_removing_an_earlier_key_takes_it_from_the_panel_and_the_engine_and_the_current_one_stays(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $first = (string) $this->vault()->currentFingerprint();
        $this->keys()->rotate();
        $second = (string) $this->vault()->currentFingerprint();

        try {
            $this->keys()->forget($second);
            $this->fail('The current key was removed.');
        } catch (BackupKeyRefusal $e) {
            $this->assertSame(BackupKeyRefusal::KEY_IS_CURRENT, $e->reason);
        }
        try {
            $this->keys()->forget('0000000000000000');
            $this->fail('An unknown key was removed.');
        } catch (BackupKeyRefusal $e) {
            $this->assertSame(404, $e->status());
        }

        $this->keys()->forget($first);

        $this->assertFalse($this->vault()->holds($first));
        $this->assertSame([$second], array_keys($this->engines['engine.example.com']['keys']));
        $this->assertSame($second, $this->engines['engine.example.com']['current']);
        $this->assertSame([], $this->keys()->status()['earlier']);
    }

    public function test_the_export_is_the_recovery_file_and_a_fresh_panel_takes_it_back(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $this->keys()->rotate();
        $file = $this->keys()->export();

        $this->assertSame('panelalpha-backup-key', $file['format']);
        $this->assertSame($this->vault()->currentFingerprint(), $file['current']['fingerprint']);
        $this->assertSame($this->vault()->current()?->encoded(), $file['current']['key']);
        $this->assertCount(1, $file['earlier']);
        $this->assertSame(self::fingerprintOf($file['earlier'][0]['key']), $file['earlier'][0]['fingerprint']);

        // A fresh panel (its settings are gone), the same Engine still holding both keys.
        DB::table('settings')->where('name', 'like', 'backup-key.%')->delete();
        Setting::forget();
        BackupKeyEngineState::query()->delete();
        $this->assertSame(BackupKeys::STATE_OFF, $this->keys()->state());
        $this->keyCalls = [];

        $imported = $this->keys()->import((string) json_encode($file, JSON_PRETTY_PRINT));

        $this->assertSame('current', $imported['role']);
        $this->assertSame($file['current']['fingerprint'], $imported['fingerprint']);
        $this->assertEqualsCanonicalizing([$file['current']['fingerprint'], $file['earlier'][0]['fingerprint']], $imported['added']);
        // The Engine named the pasted key as its current one before anything was sent: it is the right key.
        $this->assertSame([['engine_id' => 1, 'role' => 'current']], $imported['engines']);
        $this->assertSame($file['current']['key'], $this->vault()->current()?->encoded());
        $this->assertTrue($this->vault()->holds($file['earlier'][0]['fingerprint']));
        $this->assertSame(BackupKeys::STATE_ACTIVE, $this->keys()->state());
        $this->assertSame([], $this->keysSentTo(), 'An Engine that holds every key is sent none.');
        $this->assertSame('in_sync', $this->keys()->status()['engines'][0]['status']);
    }

    public function test_the_panel_reminds_until_the_current_key_was_exported_and_again_after_a_rotation(): void
    {
        $this->fakeEngine();
        $this->assertFalse($this->keys()->status()['export_needed'], 'Nothing to export without a key.');

        $this->keys()->enable();
        $status = $this->keys()->status();
        $this->assertTrue($status['export_needed']);
        $this->assertNull($status['exported_at']);
        $this->assertSame('export_needed', $status['warnings'][0]);

        $this->travelTo('2026-12-01 12:00:00');
        $this->keys()->export('owner@example.com');
        $status = $this->keys()->status();
        $this->assertFalse($status['export_needed']);
        $this->assertSame('2026-12-01T12:00:00Z', $status['exported_at']);
        $this->assertSame('owner@example.com', $status['exported_by']);
        $this->assertNotContains('export_needed', $status['warnings']);
        // The record names the key by its fingerprint and holds no key.
        $record = (string) DB::table('settings')->where('name', BackupKeyVault::EXPORTED_SETTING)->value('value');
        $this->assertStringContainsString((string) $this->vault()->currentFingerprint(), $record);
        $this->assertStringNotContainsString((string) $this->vault()->current()?->encoded(), $record);

        // A new current key was never exported: the reminder is back until it is.
        $this->keys()->rotate();
        $status = $this->keys()->status();
        $this->assertTrue($status['export_needed']);
        $this->assertNull($status['exported_at']);
        $this->keys()->export(null);
        $this->assertFalse($this->keys()->status()['export_needed']);

        // Removing an earlier key changes nothing about it; a key pasted into a fresh panel needs no reminder.
        $this->keys()->forget(array_column($this->keys()->status()['earlier'], 'fingerprint')[0]);
        $this->assertFalse($this->keys()->status()['export_needed']);
        DB::table('settings')->where('name', 'like', 'backup-key.%')->delete();
        Setting::forget();
        $this->keys()->import(base64_encode(random_bytes(32)));
        $this->assertFalse($this->keys()->status()['export_needed']);
    }

    public function test_an_engine_out_of_step_carries_a_notice_of_what_does_not_work_there(): void
    {
        $this->fakeEngine();
        $this->assertNull($this->keys()->engineNotice(1), 'No notice without a key.');
        $this->keys()->enable();
        $this->assertNull($this->keys()->engineNotice(1));
        $this->assertNull($this->keys()->status()['engines'][0]['notice']);

        // The Engine is replaced by an older release: warned about, nothing more.
        $this->engineLists('engine.example.com');
        $this->keys()->sync();

        $notice = $this->keys()->engineNotice(1);
        $this->assertSame('outdated', $notice['status'] ?? null);
        $this->assertSame(__('client-area::backup_key.notice.outdated'), $notice['message'] ?? null);
        $this->assertStringContainsString('cannot be restored', (string) ($notice['message'] ?? ''));
        $this->assertSame($notice['message'] ?? null, $this->keys()->status()['engines'][0]['notice']);
        $this->assertContains('engines_outdated', $this->keys()->status()['warnings']);
    }

    public function test_a_pasted_key_becomes_the_panels_or_is_kept_for_reading(): void
    {
        $this->fakeEngine();
        $pasted = base64_encode(random_bytes(32));

        // No key yet: the pasted one is the panel's, and the Engine is given it.
        $first = $this->keys()->import("  {$pasted}\n");
        $this->assertSame('current', $first['role']);
        $this->assertSame([], $first['engines']);
        $this->assertSame([$pasted], $this->keysSentTo());

        // A key exists: another pasted one is kept for reading, and the current one stays current on the Engine.
        $older = base64_encode(random_bytes(32));
        $second = $this->keys()->import($older);
        $this->assertSame('earlier', $second['role']);
        $this->assertSame(self::fingerprintOf($pasted), $this->vault()->currentFingerprint());
        $this->assertSame(self::fingerprintOf($pasted), $this->engines['engine.example.com']['current']);
        $this->assertArrayHasKey(self::fingerprintOf($older), $this->engines['engine.example.com']['keys']);

        // The same key again changes nothing.
        $this->assertSame('held', $this->keys()->import($older)['role']);
        $this->assertSame(2, $this->keys()->status()['keys_held']);

        foreach (['not a key', '{"format":"something-else","current":{"key":"'.$pasted.'"}}', '{"format":"panelalpha-backup-key","current":{"key":"nope"}}'] as $bad) {
            try {
                $this->keys()->import($bad);
                $this->fail('Taken as a key.');
            } catch (BackupKeyRefusal $e) {
                $this->assertSame(BackupKeyRefusal::KEY_INVALID, $e->reason);
                $this->assertStringNotContainsString($pasted, $e->getMessage());
            }
        }
    }

    public function test_a_panel_that_cannot_open_its_keys_says_so_and_makes_no_new_one(): void
    {
        $this->fakeEngine();
        $this->keys()->enable();
        $file = $this->keys()->export();
        // The app key changed: the sealed setting no longer opens (the host answers it as unset).
        DB::table('settings')->where('name', BackupKeyVault::SETTING)->update(['value' => Setting::ENCRYPTED_PREFIX.'not-openable']);
        Setting::forget();
        Log::spy();

        $this->assertSame(BackupKeys::STATE_UNREADABLE, $this->keys()->state());
        foreach (['enable', 'rotate', 'export'] as $action) {
            try {
                $this->keys()->{$action}();
                $this->fail($action.' went through.');
            } catch (BackupKeyRefusal $e) {
                $this->assertSame(BackupKeyRefusal::KEYS_UNREADABLE, $e->reason);
            }
        }

        $this->keys()->import($file['current']['key']);
        $this->assertSame(BackupKeys::STATE_ACTIVE, $this->keys()->state());
        $this->assertSame($file['current']['fingerprint'], $this->vault()->currentFingerprint());
    }

    public function test_a_demo_panel_refuses_every_action_before_anything_is_stored_or_sent(): void
    {
        $this->fakeEngine();
        config(['client-area.demo_mode' => true]);

        foreach ([fn () => $this->keys()->enable(), fn () => $this->keys()->rotate(), fn () => $this->keys()->import(base64_encode(random_bytes(32))), fn () => $this->keys()->forget('0000000000000000')] as $action) {
            try {
                $action();
                $this->fail('A demo panel changed the backup key.');
            } catch (DemoModeRefusal) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(BackupKeys::STATE_OFF, $this->keys()->state());
        $this->assertNull(DB::table('settings')->where('name', BackupKeyVault::SETTING)->value('value'));
        $this->assertSame([], $this->keyCalls);

        // A key made before the panel became a demo is not sent either, by the check or the job.
        config(['client-area.demo_mode' => false]);
        $this->vault()->makeCurrent(BackupKey::generate());
        config(['client-area.demo_mode' => true]);
        $this->keys()->sync();
        SyncBackupKeyJob::dispatchSync();
        $this->assertFalse($this->keys()->supply($this->client(), (string) $this->vault()->currentFingerprint()));
        $this->assertSame([], $this->keysSentTo());
        $this->assertNull($this->vault()->activatedAt());
    }

    protected function otherEngineAnswer(Request $request, string $host, string $path): mixed
    {
        if ($path === '/api/backup-containers/30/stored-backups/shop/12') {
            $held = $this->restoreNeeds === null || isset($this->engines[$host]['keys'][$this->restoreNeeds]);

            // Engine: core/app/Lib/Backup/Stored/StoredBackup.php:122 -> toArray, `encryption` from core/app/Lib/Backup/Stored/StoredManifest.php:121, `refusal` from core/app/Lib/Backup/Stored/StoredBackup.php:59
            return Http::response(['data' => [
                'project' => 'shop', 'backup' => 12, 'container_id' => 30, 'size_bytes' => 4096, 'created_at' => '2026-12-01T08:00:00Z',
                'kind' => 'manual', 'contents' => ['files' => true, 'databases' => true], 'runtime' => 'php_hosting',
                'encryption' => $this->restoreNeeds === null ? null : ['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $this->restoreNeeds, 'readable' => $held],
                'manifest' => ['schema_version' => $this->restoreNeeds === null ? 1 : 2, 'project' => ['runtime' => 'php_hosting'], 'access' => ['site_password' => ['enabled' => true, 'hash' => $this->restoreNeeds === null ? ['hidden' => true] : ['encrypted' => true]]]],
                'items_present' => ['home.tar.gz'], 'missing' => [],
                'restorable' => $held,
                'refusal' => $held ? null : ['code' => 'backup_key_mismatch', 'message' => "The backup 12 of shop has its secret values sealed with the backup key {$this->restoreNeeds}, which this engine does not hold. Set that key on this engine to restore it."],
            ]]);
        }
        if (! in_array($path, ['/api/projects', '/api/projects/empty1/source'], true)) {
            return parent::otherEngineAnswer($request, $host, $path);
        }
        $this->restoreCalls++;
        if ($this->restoreNeeds !== null && ! isset($this->engines[$host]['keys'][$this->restoreNeeds])) {
            $message = "The backup 12 of shop has its secret values sealed with the backup key {$this->restoreNeeds}, which this engine does not hold. Set that key on this engine to restore it.";

            // Engine: core/app/Lib/Backup/Stored/StoredBackup.php:95 -> assertReadable (409, the problem carries `key_fingerprint`)
            return Http::response(['message' => $message, 'errors' => ['source.backup' => [$message]], 'problems' => [['field' => 'source.backup', 'code' => 'backup_key_mismatch', 'message' => $message, 'key_fingerprint' => $this->restoreNeeds]]], 409);
        }

        // Engine: core/app/Lib/Backup/Stored/ProjectBackupRestore.php:46 -> queueProject (202 with the task)
        return Http::response(['data' => ['id' => 77, 'status' => 'pending', 'details' => ['action' => 'create_from_backup']]], 202);
    }

    public function test_a_restore_refused_for_lack_of_a_key_the_panel_keeps_is_sent_once_more_after_the_engine_was_given_it(): void
    {
        $this->fakeEngine(features: ['backup_manifest_key', 'backup_source_stored', 'backup_templates']);
        $this->keys()->enable();
        $old = (string) $this->vault()->currentFingerprint();
        $this->keys()->rotate();
        $current = (string) $this->vault()->currentFingerprint();
        // A reinstalled Engine was given the current key only; the backup is sealed with the earlier one.
        $this->engines['engine.example.com']['keys'] = [$current => '2026-12-01T10:00:00Z'];
        $this->restoreNeeds = $old;
        $this->keyCalls = [];
        $projects = new ProjectsApi($this->client());

        $response = $projects->createFromStoredBackup(StoredBackupsApi::source(30, 'shop', 12), ['name' => 'shop2']);

        $this->assertSame(202, $response->status());
        $this->assertSame(2, $this->restoreCalls, 'Refused once, then sent once more.');
        // The Engine was given the earlier key, then the current one again so it still seals with it.
        $this->assertSame([$old, $current], array_map(self::fingerprintOf(...), $this->keysSentTo()));
        $this->assertSame($current, $this->engines['engine.example.com']['current']);

        // The same for a fill, of a backup and of a template.
        foreach (['attachStoredBackup', 'attachTemplate'] as $fill) {
            unset($this->engines['engine.example.com']['keys'][$old]);
            $this->restoreCalls = 0;
            $source = $fill === 'attachTemplate' ? ['type' => 'template', 'container' => 30, 'name' => 'shop-v1'] : StoredBackupsApi::source(30, 'shop', 12);
            $this->assertSame(202, $projects->{$fill}(new EngineProject(1, 'empty1'), $source)->status());
            $this->assertSame(2, $this->restoreCalls, $fill);
        }

        // And the inspect: read once more, now readable.
        unset($this->engines['engine.example.com']['keys'][$old]);
        $inspected = (new StoredBackupsApi($this->client()))->inspect(30, 'shop', 12);
        $this->assertTrue($inspected->restorable);
        $this->assertSame(['cipher' => 'xchacha20-poly1305-ietf', 'key_fingerprint' => $old, 'readable' => true], $inspected->encryption);
        $this->assertNull($inspected->missingKey());
    }

    public function test_a_restore_that_needs_a_key_the_panel_does_not_keep_is_refused_once_with_the_fingerprint(): void
    {
        $this->fakeEngine(features: ['backup_manifest_key', 'backup_source_stored']);
        $this->keys()->enable();
        $this->restoreNeeds = '3f9a1c0b77d2e4a6';
        $this->keyCalls = [];

        try {
            (new ProjectsApi($this->client()))->createFromStoredBackup(StoredBackupsApi::source(30, 'shop', 12));
            $this->fail('The Engine lacks the key.');
        } catch (EngineRequestException $e) {
            $this->assertSame(1, $this->restoreCalls, 'Asked once: the panel has no key to give.');
            $this->assertSame([], $this->keysSentTo());
            $this->assertSame(409, $e->engineStatus);
            $this->assertSame(StoredBackupRefusal::BACKUP_KEY_MISMATCH, StoredBackupRefusal::code($e));
            $this->assertSame('3f9a1c0b77d2e4a6', StoredBackupRefusal::keyFingerprint($e));
            // The customer and the administrator read which key is needed and what to do, never the Engine's sentence.
            $this->assertSame(__('client-area::backup_key.mismatch', ['fingerprint' => '3f9a1c0b77d2e4a6']), StoredBackupFailure::refusal($e));
            $this->assertSame(__('client-area::backup_key.mismatch', ['fingerprint' => '3f9a1c0b77d2e4a6']), TemplateInstallFailure::refusal($e));
            $this->assertStringContainsString('3f9a1c0b77d2e4a6', BackupKeys::mismatchMessage('3f9a1c0b77d2e4a6', true));
            $this->assertStringContainsString('Import', BackupKeys::mismatchMessage('3f9a1c0b77d2e4a6', true));
        }

        // The inspect of such a backup: not restorable, by its code, with the key's fingerprint in the words.
        $inspected = (new StoredBackupsApi($this->client()))->inspect(30, 'shop', 12);
        $this->assertFalse($inspected->restorable);
        $this->assertTrue($inspected->isEncrypted());
        $this->assertSame('3f9a1c0b77d2e4a6', $inspected->missingKey());
        $this->assertSame(StoredBackupRefusal::BACKUP_KEY_MISMATCH, $inspected->refusalCode);
        $this->assertSame(__('client-area::backup_key.mismatch', ['fingerprint' => '3f9a1c0b77d2e4a6']), StoredBackupFailure::message($inspected->refusalCode, $inspected->refusalMessage));
        // The placeholders the Engine shows for secret values are read as "the project had one", never as a value.
        $this->assertContains('site_password', $inspected->notRestored());

        // A failed task carries the code and the Engine's sentence.
        $task = ['status' => 'failed', 'details' => ['error_code' => 'backup_key_mismatch', 'error' => 'The backup 12 of shop has its secret values sealed with the backup key 3f9a1c0b77d2e4a6, which this engine does not hold.']];
        $this->assertSame(__('client-area::backup_key.mismatch', ['fingerprint' => '3f9a1c0b77d2e4a6']), StoredBackupFailure::task($task));
        $this->assertSame(__('client-area::backup_key.mismatch', ['fingerprint' => '3f9a1c0b77d2e4a6']), TemplateInstallFailure::task($task['details']['error'], 'backup_key_mismatch'));
        $this->assertSame(__('client-area::backup_key.mismatch_unknown'), TemplateInstallFailure::task(null, 'backup_key_mismatch'));
        // An Engine that names the key in the task itself is read there first.
        $named = ['status' => 'failed', 'details' => ['error_code' => 'backup_key_mismatch', 'key_fingerprint' => 'aaaaaaaaaaaaaaaa', 'error' => $task['details']['error']]];
        $this->assertSame('aaaaaaaaaaaaaaaa', TaskOutcome::keyFingerprint($named));
        $this->assertNull(TaskOutcome::keyFingerprint($task));
        $this->assertNull(TaskOutcome::keyFingerprint(['details' => ['key_fingerprint' => 'not-a-fingerprint']]));
        $this->assertSame(__('client-area::backup_key.mismatch', ['fingerprint' => 'aaaaaaaaaaaaaaaa']), StoredBackupFailure::task($named));
        $this->assertSame(__('client-area::backup_key.mismatch', ['fingerprint' => 'aaaaaaaaaaaaaaaa']), TemplateInstallFailure::task($named['details']['error'], 'backup_key_mismatch', TaskOutcome::keyFingerprint($named)));
    }

    public function test_no_engine_is_given_a_key_on_demand_while_the_panel_waits_or_without_a_supplier(): void
    {
        $this->fakeEngine(features: ['backup_source_stored']);
        $this->keys()->enable();
        $this->assertSame(BackupKeys::STATE_WAITING, $this->keys()->state());
        $this->assertInstanceOf(BackupKeys::class, app(BackupKeySupplier::class));

        $this->assertFalse($this->keys()->supply($this->client(), (string) $this->vault()->currentFingerprint()));
        $this->assertSame([], $this->keyCalls);
    }

    public function test_the_engine_answer_is_read_as_fingerprints_and_its_refusals_by_code(): void
    {
        $state = BackupKeyState::fromEngine(['set' => true, 'fingerprint' => 'aaaaaaaaaaaaaaaa', 'set_at' => '2026-12-01T10:00:00Z', 'cipher' => 'xchacha20-poly1305-ietf', 'earlier' => [['fingerprint' => 'bbbbbbbbbbbbbbbb', 'set_at' => null], ['nonsense' => 1]], 'unreadable' => false]);
        $this->assertTrue($state->set);
        $this->assertSame(['aaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbb'], $state->fingerprints());
        $this->assertTrue($state->holds('bbbbbbbbbbbbbbbb'));
        $this->assertFalse($state->holds('cccccccccccccccc'));
        $none = BackupKeyState::fromEngine([]);
        $this->assertFalse($none->set);
        $this->assertSame([], $none->fingerprints());
        $this->assertTrue(BackupKeyState::fromEngine(['unreadable' => true])->unreadable);

        $this->assertNull(StoredBackup::encryptionOf(['encryption' => null]));
        $this->assertNull(StoredBackup::encryptionOf([]));
        $this->assertSame(['cipher' => null, 'key_fingerprint' => 'aaaaaaaaaaaaaaaa', 'readable' => false], StoredBackup::encryptionOf(['encryption' => ['key_fingerprint' => 'aaaaaaaaaaaaaaaa']]));

        $this->fakeEngine();
        $api = new BackupKeyApi($this->client());
        $this->assertTrue($api->available());
        try {
            $api->forget('0000000000000000');
            $this->fail('The Engine holds no such key.');
        } catch (EngineRequestException $e) {
            $this->assertTrue(BackupKeyApi::isUnknown($e));
            $this->assertFalse(BackupKeyApi::isFull($e));
        }
        $this->fakeEngine(features: []);
        $this->assertFalse((new BackupKeyApi($this->client()))->available());
        $this->assertContains(EngineFeatures::BACKUP_MANIFEST_KEY, ['backup_manifest_key']);
    }

    public function test_the_check_is_scheduled_and_skipped_on_a_demo_panel(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, SyncBackupKeyCommand::NAME));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        config(['client-area.demo_mode' => true]);
        $this->assertFalse($event->filtersPass($this->app));
        config(['client-area.demo_mode' => false]);
        $this->assertTrue($event->filtersPass($this->app));
    }
}
