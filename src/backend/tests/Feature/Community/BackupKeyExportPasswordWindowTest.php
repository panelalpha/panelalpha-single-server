<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\BackupKey\FakesBackupKeyEngine;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The recovery file holds every backup key, so its export takes the password
 * confirmation only while `GET /api/user/confirmed-password-status` still
 * reports it as confirmed (`auth.password_confirm_2fa_seconds`), not for the
 * longer `auth.password_timeout` of Laravel's plain confirmation.
 */
final class BackupKeyExportPasswordWindowTest extends TestCase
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

    public function test_a_confirmation_the_panel_reports_as_expired_asks_for_the_password_again(): void
    {
        $window = (int) config('auth.password_confirm_2fa_seconds');
        $this->assertLessThan((int) config('auth.password_timeout'), $window);
        $confirmedAt = time() - $window - 60;

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21 (no direct CA call site)
        $status = $this->actingAs($this->owner)
            ->withSession(['auth.password_confirmed_at' => $confirmedAt])
            ->getJson('/api/user/confirmed-password-status')
            ->assertOk();
        $this->assertFalse($status->json('confirmed'));

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        $export = $this->actingAs($this->owner)
            ->withSession(['auth.password_confirmed_at' => $confirmedAt])
            ->postJson(self::URL.'/export');

        $this->assertSame(423, $export->status());
        $this->assertNull($export->json('data'));
    }

    public function test_a_confirmation_inside_the_window_exports(): void
    {
        $confirmedAt = time() - (int) config('auth.password_confirm_2fa_seconds') + 60;

        // CA: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (new endpoint: the backup key has no legacy caller)
        // CA reads: src/frontend/client-area/src/views/account/settings/backup-key/backup-key.api.ts:135 (`data.current.key`)
        $file = $this->actingAs($this->owner)
            ->withSession(['auth.password_confirmed_at' => $confirmedAt])
            ->postJson(self::URL.'/export')
            ->assertOk();

        $this->assertNotEmpty($file->json('data.current.key'));
    }
}
