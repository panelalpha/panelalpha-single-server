<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\BackupKey\BackupKeyVault;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\BackupKey\FakesBackupKeyEngine;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The recovery file of a single-user panel (`POST /api/community/backup-key/export`)
 * for an owner with two-factor authentication: after the password
 * confirmation (423 until then), the export also takes the authenticator's
 * current code as `code`, checked as the sign-in checks it. Without it, or with
 * a wrong one, the answer is 422 on `code` and holds no key; every attempt
 * counts against the export's throttle. An owner without two-factor
 * authentication sends no code.
 */
final class BackupKeyExportTwoFactorTest extends TestCase
{
    use EngineFixtures;
    use FakesBackupKeyEngine;
    use RefreshDatabase;

    private const string URL = '/api/community/backup-key';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        Http::preventStrayRequests();
        $this->fakeEngine();
        $this->owner = User::factory()->create();
        // A stateful origin, so Sanctum starts the session the password confirmation reads.
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:99 (new endpoint: the backup key has no legacy caller)
        $this->actingAs($this->owner)->postJson(self::URL)->assertOk();
    }

    public function test_an_owner_without_two_factor_exports_with_the_password_alone(): void
    {
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $file = $this->confirmed()->postJson(self::URL.'/export')->assertOk();

        $this->assertSame($this->keptKeys(), [$file->json('data.current.key')]);
    }

    public function test_an_owner_with_two_factor_needs_the_current_code(): void
    {
        $secret = $this->withTwoFactor();
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        // The password still comes first, whatever the code.
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $unconfirmed = $this->actingAs($this->owner)->postJson(self::URL.'/export', ['code' => $code]);
        $this->assertSame(423, $unconfirmed->status());
        $this->assertHoldsNoKey((string) $unconfirmed->getContent());

        foreach ([[], ['code' => ''], ['code' => '   ']] as $body) {
            // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
            $missing = $this->confirmed()->postJson(self::URL.'/export', $body);
            $this->assertSame(422, $missing->status());
            $this->assertSame([__('client-area::backup_key.export_code_required')], $missing->json('errors.code'));
            $this->assertHoldsNoKey((string) $missing->getContent());
        }

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $wrong = $this->confirmed()->postJson(self::URL.'/export', ['code' => self::otherThan($code)]);
        $this->assertSame(422, $wrong->status());
        $this->assertSame(['The entered code is invalid.'], $wrong->json('errors.code'));
        $this->assertHoldsNoKey((string) $wrong->getContent());
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:93 (new endpoint: the backup key has no legacy caller)
        $this->assertTrue($this->actingAs($this->owner)->getJson(self::URL)->assertOk()->json('data.export_needed'));

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $file = $this->confirmed()->postJson(self::URL.'/export', ['code' => $code])->assertOk();
        $this->assertSame($this->keptKeys(), [$file->json('data.current.key')]);
        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:93 (new endpoint: the backup key has no legacy caller)
        $this->assertFalse($this->actingAs($this->owner)->getJson(self::URL)->assertOk()->json('data.export_needed'));
    }

    public function test_wrong_codes_count_against_the_export_throttle(): void
    {
        $secret = $this->withTwoFactor();
        $wrong = self::otherThan(app(Google2FA::class)->getCurrentOtp($secret));

        // `secrets-reveal`: ten a minute per user.
        for ($i = 0; $i < 10; $i++) {
            // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
            $this->assertSame(422, $this->confirmed()->postJson(self::URL.'/export', ['code' => $wrong])->status());
        }

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $throttled = $this->confirmed()->postJson(self::URL.'/export', ['code' => app(Google2FA::class)->getCurrentOtp($secret)]);
        $this->assertSame(429, $throttled->status());
        $this->assertHoldsNoKey((string) $throttled->getContent());
    }

    private function confirmed(): self
    {
        return $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /** Turns two-factor authentication on for the owner and answers its secret. */
    private function withTwoFactor(): string
    {
        $secret = app(Google2FA::class)->generateSecretKey();
        $this->owner->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();

        return $secret;
    }

    /** A six-digit code that is not `$code` (nor one of its neighbours a window accepts, but for a 1-in-a-million chance). */
    private static function otherThan(string $code): string
    {
        return str_pad((string) (((int) $code + 500000) % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** @return list<string> every key the panel keeps, as an Engine takes it */
    private function keptKeys(): array
    {
        return array_values(array_map(static fn ($key): string => $key->encoded(), app(BackupKeyVault::class)->all()));
    }

    private function assertHoldsNoKey(string $body): void
    {
        $kept = $this->keptKeys();
        $this->assertNotSame([], $kept);
        foreach ($kept as $key) {
            $this->assertStringNotContainsString($key, $body);
        }
    }
}
