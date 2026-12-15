<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The FTP quota takes numbers only: the `integer` rule alone takes a JSON `true` as 1 (MB).
 */
final class FtpQuotaInputTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_boolean_quota_is_refused_and_a_number_still_passes(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/FtpAccountController.php:73 -> ftp-accounts store/update
        Http::fake(['engine.example.com/api/projects/site1/ftp-accounts*' => Http::response(['data' => ['user' => 'site1@site1.example.com']])]);
        $account = ['user' => 'site1', 'domain' => 'site1.example.com', 'password' => 'Secret-Password1!'];

        foreach ([true, false] as $quota) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
                ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", $account + ['quota' => $quota])
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:299
                ->assertJsonValidationErrors('quota');
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
                ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['quota' => $quota])
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:299
                ->assertJsonValidationErrors('quota');
        }
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/ftp-accounts'));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", $account + ['quota' => 100])
            ->assertOk();
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
            ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['quota' => '250'])
            ->assertOk();
    }

    /**
     * The Engine reads 0 and a missing quota as no quota, so a limited account
     * (create or update) needs a quota of at least 1 MB.
     */
    public function test_a_limited_account_without_a_quota_of_at_least_one_mb_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/FtpAccountController.php:73 -> ftp-accounts store/update
        Http::fake(['engine.example.com/api/projects/site1/ftp-accounts*' => Http::response(['data' => ['user' => 'site1@site1.example.com']])]);
        $account = ['user' => 'site1', 'domain' => 'site1.example.com', 'password' => 'Secret-Password1!'];

        foreach ([['quota' => 0], ['quota' => '0'], ['quota' => null], []] as $quota) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
                ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", $account + ['unlimited_quota' => false] + $quota)
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:299
                ->assertJsonValidationErrors('quota');
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
                ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['unlimited_quota' => false] + $quota)
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:299
                ->assertJsonValidationErrors('quota');
        }
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/ftp-accounts'));

        // What the Add FTP Account dialog sends: an unlimited account goes with quota 0, a limited one with its quota.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", $account + ['unlimited_quota' => true, 'quota' => 0])
            ->assertOk();
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", $account + ['unlimited_quota' => false, 'quota' => 1])
            ->assertOk();
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
            ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['unlimited_quota' => false, 'quota' => '250'])
            ->assertOk();
    }

    /**
     * A quota sent without `unlimited_quota` is a limited account as well: the
     * Engine reads 0 and null as no quota.
     */
    public function test_a_quota_below_one_mb_without_unlimited_quota_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/FtpAccountController.php:73 -> ftp-accounts store/update
        Http::fake(['engine.example.com/api/projects/site1/ftp-accounts*' => Http::response(['data' => ['user' => 'site1@site1.example.com']])]);
        $account = ['user' => 'site1', 'domain' => 'site1.example.com', 'password' => 'Secret-Password1!'];

        foreach ([['quota' => 0], ['quota' => '0'], ['quota' => null]] as $quota) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
                ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", $account + $quota)
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:429 (a 422 stays under the field it names)
                ->assertJsonValidationErrors('quota');
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
                ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", $quota)
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:491 (the dialog's alert lists the errors)
                ->assertJsonValidationErrors('quota');
        }
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/ftp-accounts'));

        // Neither key still creates the default (unlimited) account, and a password change sends no quota.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", $account)
            ->assertOk();
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
            ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['password' => 'Other-Password2!'])
            ->assertOk();
    }
}
