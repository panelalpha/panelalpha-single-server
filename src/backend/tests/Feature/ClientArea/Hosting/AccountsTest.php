<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\Setting;
use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Hosting\SftpAccessTypes;
use PanelAlpha\ClientArea\Hosting\ServerAddress;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SshPublicKey;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\Exceptions\EngineNotConfiguredException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * FTP, SFTP and cron hosting pages for a server account.
 * @see packages/client-area/src/views/hosting/Ftp.vue, Sftp.vue:259, Cron.vue:559 – the CA call sites
 * @see Engine core/routes/api.php:196-229 (ftp-accounts, sftp-accounts, mysql, cron-jobs)
 *
 * Server-info contract (`ftp-accounts/server-info`, `sftp-accounts/server-info`):
 * CA call sites packages/client-area/src/views/hosting/Ftp.vue:410 and
 * Sftp.vue:394, which read `data.host` and `data.port` (Ftp.vue:434-435,
 * Sftp.vue:429,433). Old values: the FTP host was the project domain
 * (packages/api/app/Lib/Integrations/HostingServers/PanelAlpha/Account/FtpAccounts.php:55-61),
 * the SFTP host the Engine API host (…/Account/SftpAccounts.php:96-102); ports 21 and 2222.
 * v1 shows the server's IPv4 for every domain: the mirror's address, else the
 * project's own Engine `GET system/info` (core/routes/api.php:519 ->
 * SystemController::info, `{data:{default_ipv4, ipv4_nat_mode, ipv4_nat_maps}}`,
 * cached 300 s), else the domain.
 */
class AccountsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const ED25519 = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIP3QxPVdr6PFJJLrHFArwsK7aL+X0LIqY5OJlb0QorOf alice@example.com';

    private const RSA_1024 = 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAAAgQDIwmp7rNNDDVPDEf8r6SBVQxDMTsn1KpuA1VHbLUxArpZWaUFIVmerWBO10DYhYuZkioEYAMW/47PJojKnY6pjc3A+rAt9Q8E5+Gv6WGeCr4VjsDaJbV4uut4Ml8KzgFZLk27uFUVOjgRGum8V3llsY/S2S3sNuxsF3enYXyxu+Q== weak';

    private const RSA_2048 = 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQC9r8wjJrGI4RkX8tah6w0xYAKFbBNttagbYEQpVIXDRuYSO+2Nfam1jQW5CcRQSymQ7Ozo3eUNgqAuMtb6sarvJDVjIEr9qDOyXIq2ah8g0PWOaaLw3hbPDuT9uNzihy1g6P92yRpCzHcZ5scnIrmdNzvEVh3WBcv3VgNZTSfVwb2CEJ24QQiPQnmNqET9yK8s0+JvQI2f/BCG8Bfsu+DWx0dstlCHw3cntSY6jkeoJFLuxieSv0Y3GOo1B5J8SAmrAnG1ngDCyuT+B5eRZWus4Yf8XPMy/lYUKFAvJ9vWnckg/LI0UhqbJaNKOCDGhaZR99rNYjarIjWbW+3jm3Ft ok';

    private const ECDSA = 'ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBKkualXfbOH+PZGODJT3WWjeLpnA/SdlDVfX5KFdlp6jkWVmcSJCbiyDK+ocZy/D5Ez9X6KDH3+UKvAhPKHFJEs= ec';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * @param  array<string, mixed>  $project  overrides for the Engine project
     */
    private function application(User $user, array $project = []): Application
    {
        return $this->syncedApplication($user, 'site1', $project);
    }

    public function test_ftp_accounts_list_maps_quota_and_usage_meta(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/FtpAccountController.php:31 -> ftp-accounts index
        Http::fake(['engine.example.com/api/projects/site1/ftp-accounts' => Http::response(['data' => [
            ['user' => 'site1@site1.example.com', 'directory' => '/', 'disk_usage_mb' => 12, 'details' => ['unlimited_quota' => false, 'quota' => 100]],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:25
            ->getJson("/api/server-accounts/{$application->id}/ftp-accounts")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:397
            ->assertJsonPath('data.0.user', 'site1@site1.example.com')
// CA reads: src/frontend/client-area/src/views/hosting/ftp/ftp-accounts.ts:32
            ->assertJsonPath('data.0.diskused', 12)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/ftp-accounts.ts:26
            ->assertJsonPath('data.0.diskquota', 100)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:324
            ->assertJsonPath('data.0.actions.0', 'edit_password')
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:294
            ->assertJsonPath('meta.usage', true);
    }

    public function test_create_update_and_delete_ftp_account(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/FtpAccountController.php:73 -> ftp-accounts store/update/destroy
        Http::fake(['engine.example.com/api/projects/site1/ftp-accounts*' => Http::response(['data' => ['user' => 'site1@site1.example.com']])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'domain' => 'site1.example.com',
                'password' => 'Secret-Password1!',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->assertJson(['success' => true]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
            ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['password' => 'New-Password1!'])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:62
            ->deleteJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com")
            ->assertOk();
    }

    public function test_an_ftp_account_delete_holds_the_accounts_lock_while_the_engine_deletes(): void
    {
        // A second delete of one account waits for the first; the Engine answers 500 to parallel deletes.
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $key = ServerAccountService::ftpDeleteLockKey($application->id, 'Site1@site1.example.com');
        $heldDuring = null;
        Http::fake(function (HttpRequest $request) use ($key, &$heldDuring) {
            if ($request->method() === 'DELETE' && str_contains($request->url(), '/ftp-accounts/')) {
                $heldDuring = ! Cache::lock($key, 5)->get();

                // Engine: core/app/Http/Controllers/User/FtpAccountController.php:236 -> FtpAccountController::destroy
                return Http::response(['success' => true]);
            }

            return null;
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:62
            ->deleteJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com")
            ->assertOk();

        $this->assertTrue($heldDuring);
        $this->assertTrue(Cache::lock($key, 5)->get(), 'The lock is released after the delete.');
    }

    public function test_an_ftp_account_update_holds_the_delete_lock_and_a_vanished_account_is_a_404(): void
    {
        // A password change waits for the account's own delete; the Engine answers 500 for a removed login.
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $key = ServerAccountService::ftpDeleteLockKey($application->id, 'site1@site1.example.com');
        $heldDuring = null;
        $gone = false;
        Http::fake(function (HttpRequest $request) use ($key, &$heldDuring, &$gone) {
            if ($request->method() === 'PUT' && str_contains($request->url(), '/ftp-accounts/')) {
                $heldDuring = ! Cache::lock($key, 5)->get();

                if ($gone) {
                    // Engine: core/app/Http/Controllers/User/FtpAccountController.php:210 -> FtpAccountController::update (`ftpAccountOr404` once the delete ran)
                    return Http::response(['message' => "FTP account 'site1@site1.example.com' not found."], 404);
                }

                // Engine: core/app/Http/Controllers/User/FtpAccountController.php:210 -> FtpAccountController::update
                return Http::response(['success' => true]);
            }

            return null;
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
            ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['password' => 'New-Password1!'])
            ->assertOk();

        $this->assertTrue($heldDuring, 'The update runs under the account\'s delete lock.');
        $this->assertTrue(Cache::lock($key, 5)->get(), 'The lock is released after the update.');
        Cache::lock($key)->forceRelease();

        $gone = true;
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
            ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", ['password' => 'New-Password1!'])
            ->assertNotFound()
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:491 (the dialog's alert shows the refusal's message)
            ->assertJsonPath('message', "FTP account 'site1@site1.example.com' not found.");
    }

    public function test_an_ftp_account_update_with_only_an_empty_password_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        Http::fake();

        foreach ([['password' => ''], ['password' => null], []] as $body) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:57
                ->putJson("/api/server-accounts/{$application->id}/ftp-accounts/site1@site1.example.com", $body)
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:299 (the field errors under the field)
                ->assertJsonPath('errors.password.0', 'Enter a new password.');
        }

        Http::assertNothingSent();
    }

    /** The Engine took the call and did not answer in time (cURL 28 after connecting). */
    private static function answeredTooSlowly(HttpRequest $request): RejectedPromise
    {
        return new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 40001 milliseconds', new Psr7Request($request->method(), $request->url()), null, ['errno' => 28, 'connect_time' => 0.002, 'primary_ip' => TestNetwork::PRIVATE_10]));
    }

    /**
     * The Engine's `docker exec` into its ftp service can outlast the panel's
     * timeout on a busy host; a create that answers too late is a success once
     * the account is in the Engine's list.
     */
    public function test_an_ftp_create_the_engine_finishes_after_the_timeout_succeeds(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $timeouts = [];
        $lists = 0;
        Http::fake(function (HttpRequest $request, array $options) use (&$timeouts, &$lists) {
            if ($request->method() === 'POST') {
                $timeouts[] = $options['timeout'] ?? null;

                return self::answeredTooSlowly($request);
            }
            $lists++;

            // Engine: core/app/Http/Controllers/User/FtpAccountController.php:33 -> ftp-accounts index; the create lands on the second look
            return Http::response(['data' => $lists < 2 ? [] : [['user' => 'site1@site1.example.com', 'directory' => '/']]]);
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'domain' => 'site1.example.com',
                'password' => 'Secret-Password1!',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->assertExactJson(['success' => true]);

        $this->assertSame([ServerAccountService::ACCOUNT_CREATE_TIMEOUT_SECONDS], $timeouts);
        $this->assertGreaterThan(30, ServerAccountService::ACCOUNT_CREATE_TIMEOUT_SECONDS);
        $this->assertSame(2, $lists);
        Sleep::assertSleptTimes(1);
    }

    /**
     * Still not in the list after every look: the Engine is still working on
     * it, so the create is pending (202, no error) rather than a failure the
     * user retries into "User already exists.".
     */
    public function test_an_ftp_create_the_engine_has_not_finished_after_the_lookups_is_pending(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $lists = 0;
        Http::fake(function (HttpRequest $request) use (&$lists) {
            if ($request->method() === 'POST') {
                return self::answeredTooSlowly($request);
            }
            $lists++;

            // The first look is as slow as the create; the others find nothing yet.
            // Engine: core/app/Http/Controllers/User/FtpAccountController.php:33 -> ftp-accounts index
            return $lists === 1 ? self::answeredTooSlowly($request) : Http::response(['data' => [['user' => 'other@site1.example.com']]]);
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52 (any 2xx closes the dialog and reloads the list)
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'domain' => 'site1.example.com',
                'password' => 'Secret-Password1!',
            ])
            ->assertStatus(202)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:124 (`success`; any 2xx closes the dialog and reloads the list)
            ->assertExactJson(['success' => true, 'pending' => true, 'message' => ServerAccountService::ACCOUNT_CREATE_PENDING]);

        $this->assertSame(ServerAccountService::ACCOUNT_LOOKUPS, $lists);
        Sleep::assertSleptTimes(ServerAccountService::ACCOUNT_LOOKUPS - 1);
        $this->assertLessThan(60, ServerAccountService::ACCOUNT_CREATE_TIMEOUT_SECONDS
            + ServerAccountService::ACCOUNT_LOOKUPS * ServerAccountService::ACCOUNT_LOOKUP_TIMEOUT_SECONDS
            + (ServerAccountService::ACCOUNT_LOOKUPS - 1) * ServerAccountService::ACCOUNT_LOOKUP_PAUSE_SECONDS, "nginx answers the /api request 504 after 60 s");
    }

    public function test_an_ftp_create_on_an_engine_that_cannot_be_reached_still_fails(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Nothing connected (cURL 7): the Engine is down, not slow, so nothing was created.
        Http::fake(fn (HttpRequest $request) => new RejectedPromise(new ConnectException('cURL error 7: Failed to connect', new Psr7Request('POST', $request->url()), null, ['errno' => 7, 'connect_time' => 0.0])));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'domain' => 'site1.example.com',
                'password' => 'Secret-Password1!',
            ])
            ->assertStatus(503);

        Http::assertSentCount(1);
    }

    /**
     * The Add FTP Account dialog sends no domain when the project has exactly one
     * (src/views/hosting/ftp/FtpView.vue submit); the panel uses the project's main
     * domain. A given domain is sent as is, with no domain read.
     */
    public function test_an_ftp_create_without_a_domain_uses_the_main_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Resources/DomainResource.php:21 -> domains index (DomainController::index), `type` main|addon|sub
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 2, 'domain' => 'blog.example.com', 'type' => 'addon'],
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main'],
            ]]),
            // Engine: core/app/Http/Controllers/User/FtpAccountController.php:74 -> ftp-accounts store
            'engine.example.com/api/projects/site1/ftp-accounts*' => Http::response(['data' => ['user' => 'site1@site1.example.com']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
// The body has no `domain`: an intended difference (legacy always sent it); the new client-area call site is src/views/hosting/ftp/FtpView.vue submitAdd.
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'password' => 'Secret-Password1!',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->assertExactJson(['success' => true]);

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'GET'
            && str_ends_with($request->url(), '/api/projects/site1/domains'));
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects/site1/ftp-accounts')
            && $request['domain'] === 'site1.example.com'
            && $request['user'] === 'site1');
    }

    public function test_an_ftp_create_without_a_domain_and_without_a_main_domain_is_422(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Resources/DomainResource.php:21 -> domains index (DomainController::index), no `main` entry
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 2, 'domain' => 'blog.example.com', 'type' => 'addon'],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
// The body has no `domain`: an intended difference (legacy always sent it); the new client-area call site is src/views/hosting/ftp/FtpView.vue submitAdd.
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'password' => 'Secret-Password1!',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/ftp/FtpView.vue:299 (the message, shown as the dialog error)
            ->assertJsonValidationErrors(['domain' => 'This project has no main domain. Add one before you create an FTP account.']);

        Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'POST');
    }

    /** @return array<string, array{Closure, int}> */
    public static function ftpDomainReadHiccups(): array
    {
        return [
            'connection error' => [static fn (HttpRequest $request) => new RejectedPromise(new ConnectException('cURL error 7: Failed to connect', new Psr7Request('GET', $request->url()), null, ['errno' => 7, 'connect_time' => 0.0])), 503],
            // Defensive (not an Engine shape): any Engine 5xx on the domain read; the body is not read
            'engine 5xx' => [static fn (HttpRequest $request) => Http::response(['message' => 'Server Error'], 500), 502],
        ];
    }

    #[DataProvider('ftpDomainReadHiccups')]
    public function test_an_ftp_create_without_a_domain_bubbles_the_engine_failure_when_the_domain_read_fails(\Closure $answer, int $status): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:53 -> the domain read answers with the failure the data provider gives
        Http::fake(fn (HttpRequest $request) => $answer($request));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
// The body has no `domain`: an intended difference (legacy always sent it); the new client-area call site is src/views/hosting/ftp/FtpView.vue submitAdd.
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'password' => 'Secret-Password1!',
            ])
            ->assertStatus($status);

        Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'POST');
    }

    public function test_an_ftp_create_with_a_domain_reads_no_domains(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/FtpAccountController.php:74 -> ftp-accounts store
        Http::fake(['engine.example.com/api/projects/site1/ftp-accounts*' => Http::response(['data' => ['user' => 'site1@blog.example.com']])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->postJson("/api/server-accounts/{$application->id}/ftp-accounts", [
                'user' => 'site1',
                'domain' => 'blog.example.com',
                'password' => 'Secret-Password1!',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
            ->assertExactJson(['success' => true]);

        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/domains'));
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request['domain'] === 'blog.example.com');
    }

    public function test_an_sftp_create_the_engine_finishes_after_the_timeout_succeeds(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $timeouts = [];
        Http::fake(function (HttpRequest $request, array $options) use (&$timeouts) {
            if ($request->method() === 'POST') {
                $timeouts[] = $options['timeout'] ?? null;

                return self::answeredTooSlowly($request);
            }

            // Engine: core/app/Http/Controllers/User/SftpAccountController.php:34 -> sftp-accounts index, the prefixed login
            return Http::response(['data' => [['username' => 'site1_qa', 'auth_method' => 'password']]]);
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'qa',
                'type' => 'password',
                'password' => 'QaSftpPass!2345',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:404 (any 2xx: the account is added)
            ->assertExactJson(['success' => true]);

        $this->assertSame([ServerAccountService::ACCOUNT_CREATE_TIMEOUT_SECONDS], $timeouts);
        Sleep::assertNeverSlept();
    }

    public function test_sftp_accounts_list_reports_sftp_access_type(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:34 -> sftp-accounts index
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts' => Http::response(['data' => [
            ['username' => 'site1_deploy', 'auth_method' => 'password'],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:23
            ->getJson("/api/server-accounts/{$application->id}/sftp-accounts")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:448
            ->assertJsonPath('data.0.user', 'site1_deploy')
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:326
            ->assertJsonPath('meta.access_type', 'sftp')
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:324
            ->assertJsonPath('meta.actions.0', 'edit_password');
    }

    public function test_disconnect_all_ends_the_project_sftp_sessions(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:269 -> sftp-accounts/kill-sessions, {data:{killed}}
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts/kill-sessions' => Http::response(['data' => ['killed' => 2]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:55
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts/disconnect-all")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:404 (`addAlert` success; the body is ignored)
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/projects/site1/sftp-accounts/kill-sessions'));
    }

    public function test_set_access_type_stays_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Defensive (not an Engine shape): the access type has no Engine endpoint
        // yet and calls nothing on the Engine.
        Http::fake(['engine.example.com/*' => Http::response(['data' => []])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:60
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts/set-access-type", ['access_type' => 'ssh'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonPath('errors.0.0', SftpAccessTypes::ENGINE_REFUSAL);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/sftp-accounts/'));
    }

    public function test_set_access_type_still_validates_the_value(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The old SftpAccountController::setAccessType rule; an invalid value is
        // a field error, not the gap refusal.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:60
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts/set-access-type", ['access_type' => 'shell'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonValidationErrors(['access_type']);
    }

    public function test_cron_jobs_list_create_update_delete(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> cron-jobs index/create/update/delete
        Http::fake(['engine.example.com/api/projects/site1/cron-jobs*' => Http::response(['data' => [
            ['hash' => 'abc123', 'command' => '/usr/bin/php cron.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:40
            ->getJson("/api/server-accounts/{$application->id}/cron-jobs")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:570
            ->assertJsonPath('data.0.line', 'abc123')
// CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:156
            ->assertJsonPath('data.0.command', '/usr/bin/php cron.php');

        $payload = [
            'command' => '/usr/bin/php cron.php',
            'minute' => '0',
            'hour' => '*',
            'day_of_month' => '*',
            'month' => '*',
            'day_of_week' => '*',
        ];

// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
        $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/cron-jobs", $payload)->assertOk();
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51
        $this->actingAs($user)->putJson("/api/server-accounts/{$application->id}/cron-jobs/abc123", $payload)->assertOk();
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:56
        $this->actingAs($user)->deleteJson("/api/server-accounts/{$application->id}/cron-jobs/abc123")->assertOk();
    }

    /**
     * The Admin Area's activity list names the account or the job next to the
     * project: the entry carries the login or the schedule and command, never
     * a password.
     */
    public function test_account_and_cron_entries_name_the_account_and_the_job(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/SftpAccountController.php:83 -> store, SftpAccountResource {data: account}
            'engine.example.com/api/projects/site1/sftp-accounts' => Http::response(['data' => ['id' => 7, 'user_id' => 3, 'username' => 'site1_qa', 'auth_method' => 'password', 'created_at' => '2026-12-14T10:00:00.000000Z', 'updated_at' => '2026-12-14T10:00:00.000000Z']]),
            // Engine: core/app/Http/Controllers/User/SftpAccountController.php:298 -> destroy answers the removed account the same way
            'engine.example.com/api/projects/site1/sftp-accounts/site1_qa' => Http::response(['data' => ['id' => 7, 'user_id' => 3, 'username' => 'site1_qa', 'auth_method' => 'password', 'created_at' => '2026-12-14T10:00:00.000000Z', 'updated_at' => '2026-12-14T10:00:00.000000Z']]),
            // Engine: core/app/Http/Controllers/User/CronJobController.php:114 -> store, CronJobResource {data: job}
            'engine.example.com/api/projects/site1/cron-jobs' => Http::response(['data' => ['hash' => 'abc123', 'command' => 'php cron.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", ['username' => 'qa', 'type' => 'password', 'password' => 'QaSftpPass!2345'])
            ->assertOk();
        $created = ActivityLog::query()->where('action', 'user.hosting.sftp_account.create')->sole();
        $this->assertSame(['username' => 'qa'], $created->payload);
        $this->assertSame($application->id, $created->application_id);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:50
            ->deleteJson("/api/server-accounts/{$application->id}/sftp-accounts/site1_qa")
            ->assertOk();
        $this->assertSame(['username' => 'site1_qa'], ActivityLog::query()->where('action', 'user.hosting.sftp_account.delete')->sole()->payload);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", ['command' => 'php cron.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'])
            ->assertOk();
        $this->assertSame(
            ['command' => 'php cron.php', 'schedule' => '0 * * * *'],
            ActivityLog::query()->where('action', 'user.hosting.cron_job.create')->sole()->payload,
        );
    }

    /**
     * The Engine's `hash` is the md5 of the job's line, so an update gives the
     * job a new one: create and update answer the job as it is now, and a
     * client deletes it by the hash it was given.
     */
    public function test_cron_create_and_update_answer_the_jobs_current_hash(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $job = static fn (string $hash, string $command): array => ['hash' => $hash, 'command' => $command, 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'];
        Http::fake([
            // Engine: core/app/Http/Controllers/User/CronJobController.php:114 -> store, CronJobResource {data: job}
            'engine.example.com/api/projects/site1/cron-jobs' => Http::response(['data' => $job('58cf3210', 'php a.php')]),
            // Engine: core/app/Http/Controllers/User/CronJobController.php:182 -> update, CronJobResource {data: job} with the new line's hash
            'engine.example.com/api/projects/site1/cron-jobs/58cf3210' => Http::response(['data' => $job('c41a409a', 'php b.php')]),
            // Engine: core/app/Http/Controllers/User/CronJobController.php:182 -> destroy answers the deleted job as update does, a CronJobResource
            'engine.example.com/api/projects/site1/cron-jobs/c41a409a' => Http::response(['data' => $job('c41a409a', 'php b.php')]),
        ]);
        $payload = ['command' => 'php a.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'];

// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
        $created = $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/cron-jobs", $payload)
// CA reads: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46 (new: `success` as before, plus the job for an API client)
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.hash', '58cf3210')->assertJsonPath('data.line', '58cf3210');

// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51
        $updated = $this->actingAs($user)->putJson("/api/server-accounts/{$application->id}/cron-jobs/".$created->json('data.hash'), ['command' => 'php b.php'] + $payload)
// CA reads: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51 (new: the job's new hash)
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.hash', 'c41a409a')->assertJsonPath('data.command', 'php b.php');

// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:56
        $this->actingAs($user)->deleteJson("/api/server-accounts/{$application->id}/cron-jobs/".$updated->json('data.hash'))->assertOk();
        Http::assertSent(static fn ($request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/cron-jobs/c41a409a'));
    }

    /**
     * A PHP hosting job names no service: `service` is null in the list,
     * `meta.services` is null (no containers call), and a null `service` the
     * dialog sends is not forwarded, as the Engine refuses the field there.
     */
    public function test_php_hosting_cron_jobs_name_no_service(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> index/store (`service` null on PHP hosting)
        Http::fake(['engine.example.com/api/projects/site1/cron-jobs*' => Http::response(['data' => [
            ['hash' => 'abc123', 'command' => '/usr/bin/php cron.php', 'service' => null, 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:40 (same route; `meta.services` is read only by client-area-next)
            ->getJson("/api/server-accounts/{$application->id}/cron-jobs")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:150 (the job row; `service` is client-area-next's)
            ->assertJsonPath('data.0.service', null)
            ->assertJsonPath('meta.services', null);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46 (same route; `service` is sent only by client-area-next)
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", [
                'command' => '/usr/bin/php cron.php', 'service' => null,
                'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*',
            ])
            ->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && ! array_key_exists('service', $request->data()));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/containers'));
    }

    /**
     * A container project's job runs in one Compose service (Engine 2.3.0):
     * the list carries each job's `service` and `meta.services` (the
     * project's services once each, from `GET E:/containers`), and create and
     * update forward the chosen one.
     */
    public function test_container_project_cron_jobs_run_in_a_service(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> index/store/update (`service` on a container project)
            'engine.example.com/api/projects/site1/cron-jobs*' => Http::response(['data' => [
                ['hash' => 'abc123', 'command' => 'php artisan schedule:run', 'service' => 'app', 'minute' => '*', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'],
            ]]),
            // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index (one row per container, `service` per compose service)
            'engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
                ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'site1-app', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
                ['name' => 'site1-worker-1', 'service' => 'worker', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'site1-worker', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
                ['name' => 'site1-worker-2', 'service' => 'worker', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'site1-worker', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
                ['name' => 'site1-db-1', 'service' => 'db', 'status' => 'exited', 'status_text' => 'Exited (0) 5 minutes ago', 'health' => null, 'image' => 'mariadb:11', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:40 (same route; `meta.services` is read only by client-area-next)
            ->getJson("/api/server-accounts/{$application->id}/cron-jobs")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:150 (the job row; `service` is client-area-next's)
            ->assertJsonPath('data.0.service', 'app')
            ->assertJsonPath('meta.services', ['app', 'worker', 'db']);

        $payload = [
            'command' => 'php artisan schedule:run',
            'service' => 'worker',
            'minute' => '*',
            'hour' => '*',
            'day_of_month' => '*',
            'month' => '*',
            'day_of_week' => '*',
        ];

// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46 (same route; `service` is sent only by client-area-next)
        $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/cron-jobs", $payload)->assertOk();
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:51 (same route; `service` is sent only by client-area-next)
        $this->actingAs($user)->putJson("/api/server-accounts/{$application->id}/cron-jobs/abc123", $payload)->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/cron-jobs') && $request['service'] === 'worker');
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/cron-jobs/abc123') && $request['service'] === 'worker');
    }

    public function test_cron_job_service_must_be_a_compose_service_name(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46 (same route; `service` is sent only by client-area-next)
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", [
                'command' => 'true', 'service' => 'app; rm -rf /',
                'minute' => '*', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:328
            ->assertJsonValidationErrors(['service']);

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/cron-jobs'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function cronWrites(): array
    {
        return [
            'create' => ['POST', '/cron-jobs'],
            'update' => ['PUT', '/cron-jobs/abc123'],
            'delete' => ['DELETE', '/cron-jobs/abc123'],
        ];
    }

    /**
     * The Engine rewrites the whole crontab for each change, so parallel creates
     * would lose jobs; the panel makes the project's cron changes take turns: the lock is held while the Engine
     * writes and released once it answered.
     */
    #[DataProvider('cronWrites')]
    public function test_a_cron_change_holds_the_projects_crontab_lock_during_the_engine_call(string $method, string $path): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $lock = 'client-area:crontab:'.$application->id;
        $job = ['hash' => 'abc123', 'command' => 'php a.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'];
        $heldDuringWrite = null;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/CronJobController.php:72 -> store/update/destroy, each answers a CronJobResource
            'engine.example.com/api/projects/site1/cron-jobs*' => function () use (&$heldDuringWrite, $lock, $job) {
                $heldDuringWrite = ! Cache::lock($lock, 5)->get();

                // Engine: core/app/Http/Controllers/User/CronJobController.php:72 -> store/update/destroy, each answers a CronJobResource
                return Http::response(['data' => $job]);
            },
        ]);
        $payload = ['command' => 'php a.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'];

// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46-56 (create 46, update 51, delete 56)
        $this->actingAs($user)->json($method, "/api/server-accounts/{$application->id}".$path, $method === 'DELETE' ? [] : $payload)
            ->assertOk();

        $this->assertTrue($heldDuringWrite);
        $this->assertTrue(Cache::lock($lock, 5)->get());
        Cache::lock($lock)->forceRelease();
    }

    /** A change still waiting for the one before it when its time runs out is refused before the Engine is called. */
    public function test_a_cron_change_that_waits_too_long_for_the_one_before_answers_409(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Sleep::fake(syncWithCarbon: true);
        // Engine: core/app/Http/Controllers/User/CronJobController.php:72 -> store, CronJobResource {data: job}
        Http::fake(['engine.example.com/api/projects/site1/cron-jobs' => Http::response(['data' => [
            'hash' => 'abc123', 'command' => 'php a.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*',
        ]])]);
        $before = Cache::lock('client-area:crontab:'.$application->id, 120);
        $this->assertTrue($before->get());

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->postJson("/api/server-accounts/{$application->id}/cron-jobs", ['command' => 'php a.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'])
            ->assertStatus(409)
// CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:598 (`getErrorMessage(error)` in the toast)
            ->assertJsonPath('message', "Another change of this project's cron jobs is still being saved. Try again in a moment.");

        Http::assertNothingSent();
        $before->release();
    }

    /**
     * The Add SFTP Account dialog (client-area-next `views/hosting/sftp/SftpView.vue`
     * `submitAdd`) posts its form as it is: the username with the shown
     * `{engine_username}_` prefix typed in, the unused `public_key: null`, and the
     * password untouched. The Engine must get the same body as for a bare API
     * call (prefix added, no `public_key`), and the password byte for byte:
     * no trimming, symbols kept.
     */
    public function test_the_dialog_and_a_bare_api_call_create_the_same_sftp_account(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:83 -> sftp-accounts store
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts' => Http::response(['data' => []])]);

        // The dialog's body (client-area-next views/hosting/sftp/SftpView.vue submitAdd, `{ ...formValues }`).
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'site1_qa',
                'type' => 'password',
                'password' => ' QaSftpPass!2345 ',
                'public_key' => null,
            ])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'qa',
                'type' => 'password',
                'password' => ' QaSftpPass!2345 ',
            ])
            ->assertOk();

        $bodies = Http::recorded(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/sftp-accounts'))
            ->map(fn (array $pair): array => $pair[0]->data())
            ->all();

        $expected = ['auth_method' => 'password', 'password' => ' QaSftpPass!2345 ', 'username' => 'site1_qa'];
        $this->assertCount(2, $bodies);
        $this->assertEquals($expected, $bodies[0]);
        $this->assertEquals($expected, $bodies[1]);
    }

    public function test_create_sftp_account_requires_the_chosen_credential(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA: `views/hosting/Sftp.vue:363` posts the form; the auth `type`
        // selects the credential field (Sftp.vue:219,341). Engine:
        // core/app/Http/Requests/SftpAccountStoreRequest.php:31-33. Password policy
        // (letters + mixed case + numbers + symbols).
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'alice',
                'type' => 'password',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonValidationErrors('password');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'alice',
                'type' => 'public_key',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonValidationErrors('public_key');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'alice',
                'type' => 'password',
                'password' => 'password123',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonValidationErrors('password');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sftp-accounts'));
    }

    /**
     * The password policy (`Password::defaults()`) names each thing a password
     * lacks, under `errors.password`: a long lowercase-only password gets the
     * mixed-case, symbol and number messages and nothing else. The messages name the field themselves, so client-area-next
     * shows them without a `password:` prefix.
     */
    public function test_sftp_password_errors_name_what_the_password_lacks(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'alice',
                'type' => 'password',
                'password' => 'lowercaseonly',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonPath('errors.password', [
                'The password field must contain at least one uppercase and one lowercase letter.',
                'The password field must contain at least one symbol.',
                'The password field must contain at least one number.',
            ]);

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sftp-accounts'));
    }

    public function test_create_sftp_account_sends_only_the_chosen_credential(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:83 -> sftp-accounts store
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts' => Http::response(['data' => []])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'alice',
                'type' => 'public_key',
                // A stale weak password must not be validated when the key is
                // the credential in use (old request nulled it).
                'password' => '123',
                'public_key' => self::ED25519,
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:404
            ->assertJsonPath('success', true);

        // Engine: SftpAccountStoreRequest auth_method + the chosen credential
        // (core/app/Http/Requests/SftpAccountStoreRequest.php:31-33).
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sftp-accounts')
            && $request['auth_method'] === 'public_key'
            && $request['public_key'] === self::ED25519
            && ($request['password'] ?? null) === null);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function publicKeys(): array
    {
        return [
            'ed25519' => [self::ED25519, true],
            'ecdsa p-256' => [self::ECDSA, true],
            'rsa 2048' => [self::RSA_2048, true],
            'rsa 1024' => [self::RSA_1024, false],
            'not a key' => ['hello world', false],
            'a type the blob does not hold' => ['ssh-rsa '.explode(' ', self::ED25519)[1], false],
            'bad base64' => ['ssh-ed25519 !!!notbase64', false],
            'two lines' => [self::ED25519."\n".self::ED25519, false],
            'an unsupported type' => ['ssh-dss '.explode(' ', self::ED25519)[1], false],
        ];
    }

    #[DataProvider('publicKeys')]
    public function test_create_sftp_account_checks_the_public_key(string $key, bool $accepted): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:83 -> sftp-accounts store
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts' => Http::response(['data' => []])]);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'alice',
                'type' => 'public_key',
                'public_key' => $key,
            ]);

        if ($accepted) {
            $response->assertOk();

            return;
        }
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332 (errors group loop)
        $response->assertStatus(422)->assertJsonValidationErrors(['public_key' => SshPublicKey::MESSAGE]);
        Http::assertNothingSent();
    }

    public function test_create_sftp_account_ignores_the_unused_public_key(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:83 -> sftp-accounts store
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts' => Http::response(['data' => []])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:40
            ->postJson("/api/server-accounts/{$application->id}/sftp-accounts", [
                'username' => 'alice',
                'type' => 'password',
                'password' => 'Str0ng!Passw0rd',
                // Over the `public_key` max:4096 rule but ignored because the
                // chosen type is `password` (exclude_unless:type,public_key).
                'public_key' => str_repeat('x', 5000),
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:404
            ->assertJsonPath('success', true);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sftp-accounts')
            && $request['auth_method'] === 'password'
            && ($request['public_key'] ?? null) === null);
    }

    public function test_update_sftp_account_requires_the_chosen_credential(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Requests/SftpAccountUpdateRequest.php:21-23.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:45
            ->putJson("/api/server-accounts/{$application->id}/sftp-accounts/alice@site1.example.com", [
                'type' => 'password',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonValidationErrors('password');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:45
            ->putJson("/api/server-accounts/{$application->id}/sftp-accounts/alice@site1.example.com", [
                'type' => 'public_key',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonValidationErrors('public_key');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sftp-accounts/alice@site1.example.com'));
    }

    public function test_update_sftp_account_ignores_the_unused_credential_and_enforces_the_chosen_one(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:157 -> sftp-accounts update
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts/*' => Http::response(['data' => []])]);

        // A stale weak password on a public_key update is ignored, exactly as
        // the old request nulled it.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:45
            ->putJson("/api/server-accounts/{$application->id}/sftp-accounts/alice@site1.example.com", [
                'type' => 'public_key',
                'password' => '123',
                'public_key' => self::ED25519,
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:404
            ->assertJsonPath('success', true);

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/sftp-accounts/')
            && $request['auth_method'] === 'public_key'
            && ($request['password'] ?? null) === null
            && $request['public_key'] === self::ED25519);

        // The credential actually in use still follows the password policy.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:45
            ->putJson("/api/server-accounts/{$application->id}/sftp-accounts/alice@site1.example.com", [
                'type' => 'password',
                'password' => 'password123',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:332
            ->assertJsonValidationErrors('password');
    }

    public function test_update_sftp_account_ignores_the_unused_public_key(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:157 -> sftp-accounts update
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts/*' => Http::response(['data' => []])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:45
            ->putJson("/api/server-accounts/{$application->id}/sftp-accounts/alice@site1.example.com", [
                'type' => 'password',
                'password' => 'Str0ng!Passw0rd',
                // Over max:4096, ignored for a password update
                // (exclude_unless:type,public_key).
                'public_key' => str_repeat('x', 5000),
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:404
            ->assertJsonPath('success', true);

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/sftp-accounts/')
            && $request['auth_method'] === 'password'
            && ($request['public_key'] ?? null) === null);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function serverInfoRoutes(): array
    {
        return [
            'ftp' => ['ftp-accounts', 21],
            'sftp' => ['sftp-accounts', 2222],
        ];
    }

    /**
     * The CA call site and the host key it reads, per route.
     */
    private function serverInfo(User $user, Application $application, string $route): TestResponse
    {
        return $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:41
            ->getJson("/api/server-accounts/{$application->id}/{$route}/server-info");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fakeSystemInfo(array $data): void
    {
        // Engine: core/app/Http/Controllers/SystemController.php:67 -> system/info `{data:{default_ipv4,…}}`
        Http::fake(['engine.example.com/api/system/info' => Http::response(['data' => $data])]);
    }

    #[DataProvider('serverInfoRoutes')]
    public function test_server_info_reports_the_mirror_address_without_an_engine_call(string $route, int $port): void
    {
        $user = User::factory()->create();
        $application = $this->application($user, [
            'config' => ['ip_addresses' => ['ipv4' => [TestNetwork::public(7)]]],
        ]);
        $this->configureEngine();

        // Panel-side constant port, as the old Account/FtpAccounts.php:55 and
        // SftpAccounts.php:96 serverInfo (the Engine reports no FTP/SFTP port).
        $this->serverInfo($user, $application, $route)
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(7))
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.port', $port);

        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'system/info'));
    }

    #[DataProvider('serverInfoRoutes')]
    public function test_server_info_names_the_address_for_a_proxy_served_domain(string $route, int $port): void
    {
        $user = User::factory()->create();
        $application = $this->application($user, [
            'domain' => 'site1.panelalpha.online',
            'domain_names' => ['site1.panelalpha.online'],
            'config' => ['ip_addresses' => ['ipv4' => [TestNetwork::public(7)]]],
        ]);
        $this->configureEngine();

        $this->serverInfo($user, $application, $route)
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(7))
            ->assertJsonPath('data.port', $port);
    }

    #[DataProvider('serverInfoRoutes')]
    public function test_server_info_names_the_address_for_a_domain_the_server_serves_itself(string $route, int $port): void
    {
        $user = User::factory()->create();
        $domain = 'site1.'.str_replace('.', '-', TestNetwork::public(7)).'.panelalpha.direct';
        $application = $this->application($user, [
            'domain' => $domain,
            'domain_names' => [$domain],
            'config' => ['ip_addresses' => ['ipv4' => [TestNetwork::public(7)]]],
        ]);
        $this->configureEngine();

        $this->serverInfo($user, $application, $route)
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(7))
            ->assertJsonPath('data.port', $port);
    }

    #[DataProvider('serverInfoRoutes')]
    public function test_server_info_shows_a_private_mirror_address_as_it_is(string $route, int $port): void
    {
        $user = User::factory()->create();
        $application = $this->application($user, [
            'config' => ['ip_addresses' => ['ipv4' => [TestNetwork::PRIVATE_10]]],
        ]);
        $this->configureEngine();

        $this->serverInfo($user, $application, $route)
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::PRIVATE_10)
            ->assertJsonPath('data.port', $port);
    }

    public function test_sftp_server_info_is_the_host_and_port_a_server_reports_and_ftp_keeps_its_address(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Defensive (not an Engine shape): a server whose accounts sign in to SFTP elsewhere (a WP Cloud server of the Multi edition) adds `sftp: {host, port}` to system/info.
        Http::fake(['engine.example.com/api/system/info' => Http::response(['data' => [
            'default_ipv4' => TestNetwork::public(9),
            'sftp' => ['host' => 'sftp.example.net', 'port' => 22],
        ]])]);

        $this->serverInfo($user, $application, 'sftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', 'sftp.example.net')
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.port', 22);
        $this->serverInfo($user, $application, 'ftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(9))
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.port', 21);

        // Both read the one cached answer.
        $this->assertSame(1, $this->systemInfoRequests());
    }

    public function test_sftp_server_info_of_a_site_with_its_own_address_on_another_server_type_is_what_the_server_reports(): void
    {
        $user = User::factory()->create();
        // A WP Cloud site carries its own address, yet its accounts sign in at the host the server reports.
        $application = $this->application($user, [
            'config' => ['ip_addresses' => ['ipv4' => [TestNetwork::public(7)]]],
        ]);
        $this->configureEngine();
        $this->app->instance(ServerTypes::class, new class implements ServerTypes
        {
            public function ofServer(?int $serverId): string
            {
                return self::WP_CLOUD;
            }

            public function offersControlPanelSso(?int $serverId): bool
            {
                return false;
            }

            public function changesSftpAccessType(?int $serverId): bool
            {
                return false;
            }

            public function newProjectEntries(?int $serverId): array
            {
                return [self::ENGINE_PLACEHOLDER];
            }

            public function controlPanelSsoUrl(Application $application): string
            {
                return '';
            }
        });
        // Defensive (not an Engine shape): see test_sftp_server_info_is_the_host_and_port_a_server_reports_and_ftp_keeps_its_address.
        Http::fake(['engine.example.com/api/system/info' => Http::response(['data' => [
            'default_ipv4' => TestNetwork::public(9),
            'sftp' => ['host' => 'sftp.example.net', 'port' => 22],
        ]])]);

        $this->serverInfo($user, $application, 'sftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', 'sftp.example.net')
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.port', 22);
        $this->serverInfo($user, $application, 'ftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(7))
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.port', 21);
    }

    #[DataProvider('serverInfoRoutes')]
    public function test_server_info_reads_the_engine_once_when_the_mirror_has_no_address(string $route, int $port): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSystemInfo(['default_ipv4' => TestNetwork::public(9), 'ipv4_nat_mode' => false, 'ipv4_nat_maps' => []]);

        $this->serverInfo($user, $application, $route)
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(9))
            ->assertJsonPath('data.port', $port);
        $this->serverInfo($user, $application, $route)
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(9));

        $this->assertSame(1, $this->systemInfoRequests());
    }

    public function test_server_info_uses_the_nat_mapped_address_of_the_default_ipv4(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSystemInfo([
            'default_ipv4' => TestNetwork::PRIVATE_10,
            'ipv4_nat_mode' => true,
            'ipv4_nat_maps' => [
                ['local_ip' => TestNetwork::PRIVATE_192, 'public_ip' => TestNetwork::public(2)],
                ['local_ip' => TestNetwork::PRIVATE_10, 'public_ip' => TestNetwork::public(3)],
            ],
        ]);

        $this->serverInfo($user, $application, 'sftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(3));
    }

    public function test_server_info_keeps_the_default_ipv4_when_nat_mode_has_no_row_for_it(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSystemInfo([
            'default_ipv4' => TestNetwork::PRIVATE_10,
            'ipv4_nat_mode' => true,
            'ipv4_nat_maps' => [['local_ip' => TestNetwork::PRIVATE_192, 'public_ip' => TestNetwork::public(2)]],
        ]);

        $this->serverInfo($user, $application, 'ftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::PRIVATE_10);
    }

    public function test_server_info_ignores_the_nat_rows_while_nat_mode_is_off(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSystemInfo([
            'default_ipv4' => TestNetwork::public(9),
            'ipv4_nat_mode' => false,
            'ipv4_nat_maps' => [['local_ip' => TestNetwork::public(9), 'public_ip' => TestNetwork::public(2)]],
        ]);

        $this->serverInfo($user, $application, 'ftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(9));
    }

    #[DataProvider('serverInfoRoutes')]
    public function test_server_info_falls_back_to_the_domain_and_caches_that_answer(string $route, int $port): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Defensive (not an Engine shape): a system/info without a usable default_ipv4
        $this->fakeSystemInfo(['default_ipv4' => 'not-an-ip']);

        foreach ([1, 2] as $_) {
            $this->serverInfo($user, $application, $route)
                ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
                ->assertJsonPath('data.host', 'site1.example.com')
                ->assertJsonPath('data.port', $port);
        }

        $this->assertSame(1, $this->systemInfoRequests());
    }

    /**
     * @return array<string, array{callable(): mixed, class-string<\Throwable>}>
     */
    public static function engineFailures(): array
    {
        return [
            // Engine: core/app/Http/Controllers/SystemController.php:67 (system/info unreachable)
            'connection error' => [static fn () => Http::fake(fn (HttpRequest $request) => new RejectedPromise(new ConnectException('cURL error 7: Failed to connect', new Psr7Request('GET', $request->url()), null, ['errno' => 7, 'connect_time' => 0.0]))), EngineUnavailableException::class],
            // Engine: core/app/Http/Controllers/SystemController.php:67 (a failing system/info)
            'Engine 5xx' => [static fn () => Http::fake(['engine.example.com/api/system/info' => Http::response(['message' => 'Server error'], 500)]), EngineRequestException::class],
            // Defensive (not an Engine shape): system/info takes no input, so the Engine never answers 422 here; the client maps a 422 to EngineValidationException, which is not an EngineException
            'Engine 422' => [static fn () => Http::fake(['engine.example.com/api/system/info' => Http::response(['message' => 'The given data was invalid.', 'errors' => ['x' => ['invalid']]], 422)]), EngineValidationException::class],
        ];
    }

    #[DataProvider('engineFailures')]
    public function test_server_info_falls_back_to_the_domain_reports_the_failure_and_does_not_cache_it(callable $fail, string $reported): void
    {
        Exceptions::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $fail();

        $this->serverInfo($user, $application, 'sftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', 'site1.example.com')
            ->assertJsonPath('data.port', 2222);
        Exceptions::assertReported($reported);

        $this->serverInfo($user, $application, 'sftp-accounts')->assertOk();

        $this->assertSame(2, $this->systemInfoRequests());
    }

    public function test_server_info_does_not_share_the_cached_answer_between_engines(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSystemInfo(['default_ipv4' => TestNetwork::public(9)]);

        $this->serverInfo($user, $application, 'ftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(9));

        // The same project on an Engine at another URL: the cache key holds the connection.
        Setting::set('engine-api-url', 'https://engine2.example.com/api');
        $this->rememberNoSelfProject();
        // Engine: core/app/Http/Controllers/SystemController.php:67 -> system/info `{data:{default_ipv4,…}}`
        Http::fake(['engine2.example.com/api/system/info' => Http::response(['data' => ['default_ipv4' => TestNetwork::public(11)]])]);

        $this->serverInfo($user, $application, 'ftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', TestNetwork::public(11));
    }

    public function test_server_info_falls_back_to_the_domain_when_the_engine_is_not_configured(): void
    {
        Exceptions::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // The Engine connection binding throws when the credentials are gone
        // (AppServiceProvider: EngineConnection), after the project was mirrored.
        Setting::set('engine-api-token', '');

        $this->serverInfo($user, $application, 'sftp-accounts')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.types.ts:157
            ->assertJsonPath('data.host', 'site1.example.com')
            ->assertJsonPath('data.port', 2222);
        Exceptions::assertReported(EngineNotConfiguredException::class);
    }

    public function test_server_info_keeps_the_engine_answer_for_300_seconds(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSystemInfo(['default_ipv4' => TestNetwork::public(9)]);

        $this->serverInfo($user, $application, 'ftp-accounts')->assertOk();
        $this->assertSame(300, ServerAddress::TTL_SECONDS);

        $this->travel(299)->seconds();
        $this->serverInfo($user, $application, 'ftp-accounts')->assertOk();
        $this->assertSame(1, $this->systemInfoRequests());

        $this->travel(2)->seconds();
        $this->serverInfo($user, $application, 'ftp-accounts')->assertOk();
        $this->assertSame(2, $this->systemInfoRequests());
    }

    private function systemInfoRequests(): int
    {
        return Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), 'system/info'))->count();
    }

    public function test_delete_sftp_account_calls_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/SftpAccountController.php:203 -> sftp-accounts destroy
        Http::fake(['engine.example.com/api/projects/site1/sftp-accounts/*' => Http::response(['data' => []])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:50
            ->deleteJson("/api/server-accounts/{$application->id}/sftp-accounts/alice@site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/sftp/SftpView.vue:404
            ->assertJsonPath('success', true);

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/sftp-accounts/alice%40site1.example.com'));
    }

    public function test_cron_jobs_require_authentication(): void
    {
// CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:40
        $this->getJson('/api/server-accounts/1/cron-jobs')->assertUnauthorized();
// CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:25
        $this->getJson('/api/server-accounts/1/ftp-accounts')->assertUnauthorized();
// CA: src/frontend/client-area/src/views/hosting/sftp/sftp.api.ts:23
        $this->getJson('/api/server-accounts/1/sftp-accounts')->assertUnauthorized();
    }
}
