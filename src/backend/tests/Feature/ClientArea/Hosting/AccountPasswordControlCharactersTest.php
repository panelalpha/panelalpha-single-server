<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A control character in an FTP or SFTP password is a field error before the
 * Engine is called: the Engine fails on a newline and stores a tab or CR the
 * account could never log in with.
 */
class AccountPasswordControlCharactersTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function controlCharacters(): array
    {
        return [
            'newline' => ["abcdefg\nh"],
            'tab' => ["abcdefg\th"],
            'carriage return' => ["abcdefg\rh"],
            'escape' => ["abcdefg\x1bh"],
        ];
    }

    #[DataProvider('controlCharacters')]
    public function test_a_new_ftp_account_refuses_the_password(string $password): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'domain' => 'site1.example.com',
                'password' => $password,
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:299
            ->assertJsonValidationErrors('password');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ftp-accounts'));
    }

    #[DataProvider('controlCharacters')]
    public function test_an_ftp_password_change_refuses_the_password(string $password): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
            ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['password' => $password])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:299
            ->assertJsonValidationErrors('password');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ftp-accounts'));
    }

    #[DataProvider('controlCharacters')]
    public function test_a_new_sftp_account_refuses_the_password(string $password): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'qa',
                'type' => 'password',
                'password' => 'QaSftpPass!23'.$password,
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonValidationErrors('password');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ftp-accounts'));
    }

    public function test_a_password_without_control_characters_still_reaches_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/FtpAccountController.php:73 -> ftp-accounts store/update/destroy
        Http::fake(['engine.example.com/api/projects/site1/ftp-accounts*' => Http::response(['data' => ['user' => 'site1@site1.example.com']])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
            ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['password' => 'Secret Pass\\word 1!'])
            ->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/ftp-accounts'));
    }
}
