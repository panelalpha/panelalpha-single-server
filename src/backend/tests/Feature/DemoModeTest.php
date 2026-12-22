<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectFromBackupService;
use PanelAlpha\ClientArea\Provisioning\BackupSource;
use PanelAlpha\ClientArea\Provisioning\ProvisionRequest;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\DemoModeRefusal;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\UserApi\Tools\BackupRestorableListTool;
use PanelAlpha\ClientArea\UserApi\Tools\CronJobListTool;
use PanelAlpha\ClientArea\UserApi\Tools\LabelCreateTool;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectCreateFromBackupTool;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectRebuildTool;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineWriteGuard;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A demo panel (`DEMO_MODE`) is reset by reloading the panel, so what stays in
 * the panel's database may change, while nothing a reload would not undo
 * happens: no request that changes an Engine is sent (the Engine client
 * refuses it, for the browser, a REST key, an MCP key and the queue alike), a
 * new project and a one-click login are refused up front, a queued job that
 * changes something outside the panel ends unrun, the scheduled Engine
 * changes are skipped and no e-mail goes out. The shared demo account's
 * password, e-mail and two-factor stay as they are (a password reset
 * included), while signing in, with the two-factor challenge, still works.
 * Every refusal is a 403 `{message: "Not available in the demo."}`. The
 * device list shows a random address for every device.
 *
 * @see packages/api/app/Http/Middleware/DemoModeBlockRoutes.php (the old global guard, which refused every write)
 * @see packages/api/app/Http/Resources/User/DeviceResource.php:21 (the old random device address)
 */
final class DemoModeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const ORIGIN = 'http://'.TestNetwork::LOOPBACK.':9080';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['client-area.demo_mode' => true]);
        $this->user = User::factory()->create(['email' => 'demo@example.com', 'password' => 'password123']);
    }

    /**
     * No request that changes an Engine left the panel.
     */
    private function assertNoEngineChangeSent(): void
    {
        Http::assertNotSent(static fn (ClientRequest $request): bool => EngineWriteGuard::changes(
            $request->method(),
            preg_replace('#^/api/#', '', (string) parse_url($request->url(), PHP_URL_PATH)) ?? '',
            (array) $request->data(),
        ));
    }

    private function project(): Application
    {
        // CA: src/frontend/client-area/src/views/projects/instances.api.ts:69 (the project list the CA loads first)
        return $this->syncedApplication($this->user);
    }

    public function test_the_refusal_is_the_translated_demo_message(): void
    {
        $this->assertSame('Not available in the demo.', DemoMode::message());
        $this->assertTrue(app(EngineWriteGuard::class)->isReadOnly());

        config(['client-area.demo_mode' => false]);
        $this->assertFalse(app(EngineWriteGuard::class)->isReadOnly());
    }

    public function test_a_change_in_the_panels_own_database_is_saved(): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($this->user)->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/labels', ['title' => 'Prod', 'color' => '#ff0000'])
            ->assertOk();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($this->user)->withHeader('Origin', self::ORIGIN)
            ->putJson('/api/user/edit', ['first_name' => 'Ada', 'last_name' => 'Lovelace'])
            ->assertOk();

        $this->assertDatabaseCount('labels', 1);
        $this->assertSame('Ada', $this->user->fresh()?->first_name);
        Http::assertNothingSent();
    }

    /**
     * The changes of how the shared demo account signs in.
     *
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function signInChanges(): array
    {
        return [
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
            'the password' => ['PUT', '/api/user/password', ['current_password' => 'password123', 'password' => 'An0ther!Passw0rd', 'password_confirmation' => 'An0ther!Passw0rd']],
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
            'the e-mail' => ['PUT', '/api/user/edit/email', ['email' => 'visitor@example.com', 'password' => 'password123']],
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
            'enabling two-factor' => ['POST', '/api/user/two-factor-authentication', []],
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:33
            'confirming two-factor' => ['POST', '/api/user/confirmed-two-factor-authentication', ['code' => '123456']],
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:61
            'disabling two-factor' => ['DELETE', '/api/user/two-factor-authentication', []],
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:243
            'new recovery codes' => ['POST', '/api/user/two-factor-recovery-codes', []],
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:253
            'save the pending recovery codes' => ['POST', '/api/user/two-factor-recovery-codes/pending', []],
        ];
    }

    /**
     * The account has two-factor on, so each change would matter; the demo
     * answers before the password confirmation the two-factor routes ask for
     * (a 423).
     *
     * @param  array<string, mixed>  $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('signInChanges')]
    public function test_a_change_of_how_the_shared_account_signs_in_is_refused(string $method, string $uri, array $body): void
    {
        $this->withTwoFactor();
        $before = $this->signIn();

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13 (each account dialog sends its route)
        $this->actingAs($this->user)->withHeader('Origin', self::ORIGIN)
            ->json($method, $uri, $body)
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/views/account/profile/account-modals.ts:135 (`message`)
            ->assertExactJson(['message' => DemoMode::message()]);

        $this->assertSame($before, $this->signIn());
    }

    /**
     * How the demo account signs in, as stored.
     *
     * @return array<string, mixed>
     */
    private function signIn(): array
    {
        return Arr::only((array) DB::table('users')->where('id', $this->user->id)->first(), ['email', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
    }

    public function test_a_password_reset_is_refused_even_with_a_valid_token(): void
    {
        $token = Password::broker()->createToken($this->user);
        $hash = $this->user->password;

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/forgot-password', ['email' => 'demo@example.com'])
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (`message`)
            ->assertExactJson(['message' => DemoMode::message()]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/reset-password', ['token' => $token, 'email' => 'demo@example.com', 'password' => 'An0ther!Passw0rd', 'password_confirmation' => 'An0ther!Passw0rd'])
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/shared/ui/language/LanguageSwitcher.vue:188 (`response.data.message`)
            ->assertExactJson(['message' => DemoMode::message()]);

        $this->assertSame($hash, $this->user->fresh()?->password);
    }

    /**
     * Turns two-factor on for the demo account and answers its secret.
     */
    private function withTwoFactor(): string
    {
        $secret = app(Google2FA::class)->generateSecretKey();
        $this->user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
        app(GenerateNewRecoveryCodes::class)($this->user);

        return $secret;
    }

    public function test_a_two_factor_account_still_signs_in_with_its_code(): void
    {
        $secret = $this->withTwoFactor();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/login', ['email' => 'demo@example.com', 'password' => 'password123'])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:27 (`response.data.two_factor === true`)
            ->assertJson(['two_factor' => true]);
        $this->assertGuest();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertNoContent();

        $this->assertAuthenticatedAs($this->user->fresh());
    }

    public function test_the_browser_reads_the_engine_but_no_change_reaches_it(): void
    {
        $this->configureEngine();
        $project = $this->project();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> index, {data: [CronJob]}
            'engine.example.com/api/projects/site1/cron-jobs' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:40
        $this->actingAs($this->user)->getJson("/api/server-accounts/{$project->id}/cron-jobs")->assertOk();
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
        $this->actingAs($this->user)
            ->postJson("/api/server-accounts/{$project->id}/cron-jobs", ['command' => '/usr/bin/php cron.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'])
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
            ->assertExactJson(['message' => 'Not available in the demo.']);

        Http::assertSent(static fn (ClientRequest $request): bool => $request->method() === 'GET' && str_ends_with($request->url(), '/cron-jobs'));
        $this->assertNoEngineChangeSent();
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function oneClickLogins(): array
    {
        return [
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:113
            'the WordPress admin' => ['POST', 'projects/{id}/sso-url', ['user' => 1]],
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:119
            'the WordPress admin through the preview' => ['POST', 'projects/{id}/sso-preview-url', ['user' => 1]],
            // CA: src/frontend/client-area/src/entities/sso/phpmyadmin-sso.api.ts:21
            'phpMyAdmin' => ['POST', 'server-accounts/{id}/mysql/phpmyadmin-sso-url', []],
            // CA: src/frontend/client-area/src/entities/sso/phpmyadmin-sso.api.ts:21
            'phpMyAdmin through the preview' => ['POST', 'server-accounts/{id}/mysql/phpmyadmin-preview-sso-url', []],
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:131
            'an app\'s admin' => ['POST', 'projects/{id}/users/2/sso-url', []],
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:137 (the preview variant)
            'an app\'s admin through the preview' => ['POST', 'projects/{id}/users/2/sso-preview-url', []],
            // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
            'the database password' => ['POST', 'projects/{id}/secrets/reveal', ['secret' => 'DB_PASSWORD']],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('oneClickLogins')]
    public function test_a_one_click_login_is_refused_before_the_engine_is_asked(string $method, string $uri, array $body): void
    {
        $this->configureEngine();
        $project = $this->project();
        $project->update(['type' => Application::TYPE_WORDPRESS]);
        $sent = count(Http::recorded());

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:113 (each login dialog posts its route)
        $this->actingAs($this->user)
            ->json($method, '/api/'.str_replace('{id}', (string) $project->id, $uri), $body)
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/entities/project/ui/WpAdminSsoModal.vue:337 (`message`)
            ->assertExactJson(['message' => DemoMode::message()]);

        $this->assertCount($sent, Http::recorded(), 'The Engine was asked.');
    }

    public function test_a_new_project_and_a_project_removal_are_refused_before_anything_is_made(): void
    {
        $this->configureEngine();
        $project = $this->project();
        $before = Application::query()->count();
        $sent = count(Http::recorded());

        $requests = [
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150 (the domain step makes the project)
            ['POST', '/api/services/'.VirtualService::ID.'/domains', ['domain' => 'shop.example.com']],
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
            ['POST', '/api/projects/deploy', ['service_id' => VirtualService::ID, 'source_type' => 'git', 'repo_url' => 'https://github.com/acme/site', 'domain' => 'shop.example.com']],
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
            ['POST', '/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $project->id]],
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:160
            ['POST', "/api/projects/{$project->id}/staging", ['domain' => 'staging.example.com']],
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
            ['POST', "/api/projects/{$project->id}/copy", ['service_id' => VirtualService::ID, 'domain' => 'copy.example.com']],
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557 (the project's delete action)
            ['DELETE', "/api/projects/{$project->id}", []],
        ];

        foreach ($requests as [$method, $uri, $body]) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150 (each create, staging, copy and delete posts its route)
            $response = $this->actingAs($this->user)->json($method, $uri, $body);
            $this->assertSame(403, $response->status(), "{$method} {$uri} was not refused.");
            $this->assertSame(DemoMode::message(), $response->json('message'), "{$method} {$uri} answered another refusal.");
        }

        $this->assertCount($sent, Http::recorded(), 'The Engine was asked.');
        $this->assertSame($before, Application::query()->count());
        $this->assertDatabaseHas('applications', ['id' => $project->id]);
    }

    /**
     * A container project with a full backup (`id` 5) a new project could be
     * made from, and the Engine answers the wizard would read and post.
     */
    private function projectWithABackup(): Application
    {
        $source = $this->syncedApplication($this->user, 'site1', ['details' => ['template' => 'dind', 'mysql_prefix' => 'site1_']]);
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> BackupResource::toArray
        $backup = [
            'id' => 5,
            'username' => 'site1',
            'container_id' => 1,
            'kind' => 'manual',
            'note' => null,
            'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed', 'source' => 'api'],
            'error' => null,
            'size_bytes' => 3072,
            'created_at' => '2026-11-20T10:00:00+00:00',
            'updated_at' => '2026-11-20T10:05:00+00:00',
            'items' => [
                // Engine: core/app/Http/Resources/BackupItemResource.php:12 -> BackupItemResource::toArray
                ['id' => 9, 'remote_path' => 'backups/site1/5/files.tar.gz', 'size_bytes' => 2048, 'details' => ['type' => 'files', 'name' => 'files']],
                ['id' => 10, 'remote_path' => 'backups/site1/5/database-site1_app.sql.gz', 'size_bytes' => 1024, 'details' => ['type' => 'database', 'name' => 'site1_app']],
            ],
        ];
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:49 -> BackupController::index
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => [$backup]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $backup]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:264 -> BackupController::restoreInto (202, UserResource + task_id)
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::response(['data' => $this->engineProject(12, 'shop'), 'task_id' => 77], 202),
        ]);

        return $source;
    }

    private function assertNoEngineWriteSent(): void
    {
        Http::assertNotSent(static fn (ClientRequest $request): bool => $request->method() !== 'GET');
        $this->assertNoEngineChangeSent();
    }

    public function test_a_project_from_a_backup_is_refused_while_the_backups_are_listed(): void
    {
        $source = $this->projectWithABackup();
        $before = Application::query()->count();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197 (new: the wizard's backup list, `GET /backups/restorable` in the new CA's onboarding.api.ts:188; the closest legacy call reads a project's backups)
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153
        $this->actingAs($this->user)->getJson('/api/backups/restorable')
            ->assertOk()
            ->assertJsonPath('data.0.id', 5)
            ->assertJsonPath('data.0.instance_id', $source->id);
        $sent = count(Http::recorded());

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (new: `POST /projects/from-backup` in the new CA's onboarding.api.ts:203; the closest legacy call is the wizard's install)
        $this->actingAs($this->user)
            ->postJson('/api/projects/from-backup', ['service_id' => VirtualService::ID, 'instance_id' => $source->id, 'backup_id' => 5, 'domain' => 'shop.example.org'])
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
            ->assertExactJson(['message' => DemoMode::message()]);

        $this->assertCount($sent, Http::recorded(), 'The Engine was asked.');
        // The route refuses it before the service is reached; the list is no change.
        $this->assertContains('refuse-in-demo', Route::getRoutes()->getByName('client-area.projects.from_backup')?->gatherMiddleware() ?? []);
        $this->assertNotContains('refuse-in-demo', Route::getRoutes()->getByName('client-area.backups.restorable')?->gatherMiddleware() ?? []);
        $this->assertSame($before, Application::query()->count());
        $this->assertDatabaseMissing('applications', ['engine_username' => 'shop']);
        Http::assertSent(static fn (ClientRequest $request): bool => $request->method() === 'GET' && str_ends_with($request->url(), '/projects/site1/backups'));
        $this->assertNoEngineWriteSent();
    }

    public function test_behind_the_route_the_service_and_the_provisioner_refuse_a_project_from_a_backup(): void
    {
        $source = $this->projectWithABackup();
        $before = Application::query()->count();

        foreach ([
            'the service' => fn () => app(ProjectFromBackupService::class)->create($this->user, ['service_id' => VirtualService::ID, 'instance_id' => $source->id, 'backup_id' => 5, 'domain' => 'shop.example.org']),
            'the provisioner' => fn () => app(ApplicationProvisioner::class)->provision($this->user, new ProvisionRequest(domain: 'shop.example.org', username: 'shop', serviceId: VirtualService::ID, restoreFrom: new BackupSource($source, 5))),
        ] as $caller => $create) {
            $sent = count(Http::recorded());
            try {
                $create();
                $this->fail("{$caller} made the project.");
            } catch (DemoModeRefusal $refusal) {
                $this->assertSame(DemoMode::message(), $refusal->getMessage());
            }
            $this->assertCount($sent, Http::recorded(), "{$caller} asked the Engine.");
        }

        $this->assertSame($before, Application::query()->count());
        $this->assertNoEngineWriteSent();
    }

    public function test_an_mcp_key_lists_the_backups_but_cannot_create_a_project_from_one(): void
    {
        config(['sanctum.stateful' => []]);
        $source = $this->projectWithABackup();
        $before = Application::query()->count();
        $key = (string) app(UserApiTokens::class)->create($this->user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

        $listed = $this->toolCall($key, BackupRestorableListTool::NAME, []);
        $this->assertFalse($listed['isError']);
        $this->assertSame(5, json_decode((string) ($listed['content'][0]['text'] ?? ''), true)['data']['data'][0]['id'] ?? null);

        $sent = count(Http::recorded());
        $refused = $this->toolCall($key, ProjectCreateFromBackupTool::NAME, ['service_id' => VirtualService::ID, 'instance_id' => $source->id, 'backup_id' => 5, 'domain' => 'shop.example.org']);
        $this->assertTrue($refused['isError'], ProjectCreateFromBackupTool::NAME.' ran.');
        $this->assertStringContainsString(DemoMode::message(), (string) ($refused['content'][0]['text'] ?? ''));
        $this->assertCount($sent, Http::recorded(), 'The Engine was asked.');

        $this->assertSame($before, Application::query()->count());
        $this->assertNoEngineWriteSent();
    }

    public function test_a_rest_key_reads_and_saves_to_the_panel_but_changes_no_engine(): void
    {
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $project = $this->project();
        $plain = (string) app(UserApiTokens::class)->create($this->user, UserApiKind::REST, 'CI', null, null)['plain_text_token'];
        // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> index
        Http::fake(['engine.example.com/api/projects/site1/cron-jobs' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26 (a REST client given `<panel>/api` posts the same route with its key)
        $this->postJson('/api/labels', ['title' => 'Prod', 'color' => '#ff0000'], ['Authorization' => 'Bearer '.$plain])->assertOk();
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:40 (a REST client reads the cron jobs with its key)
        $this->getJson("/api/server-accounts/{$project->id}/cron-jobs", ['Authorization' => 'Bearer '.$plain])->assertOk();
        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46 (a REST client adds one with its key)
        $this->postJson("/api/server-accounts/{$project->id}/cron-jobs", ['command' => 'php cron.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'], ['Authorization' => 'Bearer '.$plain])
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/views/hosting/cron/CronView.vue:328 (the message)
            ->assertExactJson(['message' => DemoMode::message()]);

        $this->assertDatabaseCount('labels', 1);
        $this->assertNoEngineChangeSent();
    }

    public function test_an_mcp_key_runs_reads_and_panel_writes_but_no_engine_change_or_login(): void
    {
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->project();
        $key = (string) app(UserApiTokens::class)->create($this->user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
        // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> index
        Http::fake(['engine.example.com/api/projects/site1/cron-jobs' => Http::response(['data' => []])]);

        $this->assertFalse($this->toolCall($key, LabelCreateTool::NAME, ['title' => 'Prod', 'color' => '#ff0000'])['isError']);
        $this->assertFalse($this->toolCall($key, CronJobListTool::NAME, ['name' => 'site1'])['isError']);

        // An Engine operation that changes the site, a login and a project
        // tool's change: each answers the demo's refusal.
        foreach ([
            ['wp_cli_run', ['name' => 'site1', 'args' => ['plugin', 'list']]],
            ['ssh_run', ['name' => 'site1', 'command' => 'ls']],
            ['app_credentials_get', ['name' => 'site1']],
            ['wp_user_sso_create', ['name' => 'site1', 'user' => 1]],
            ['cron_job_create', ['name' => 'site1', 'command' => 'php cron.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*']],
        ] as [$tool, $arguments]) {
            $refused = $this->toolCall($key, $tool, $arguments);
            $this->assertTrue($refused['isError'], "{$tool} ran.");
            $this->assertStringContainsString(DemoMode::message(), (string) ($refused['content'][0]['text'] ?? ''), "{$tool} answered another refusal.");
        }

        $this->assertDatabaseCount('labels', 1);
        $this->assertNoEngineChangeSent();
        Http::assertNotSent(static fn (ClientRequest $request): bool => str_contains($request->url(), 'app-credentials'));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function archiveModes(): array
    {
        return ['none asked' => [null], 'overwrite' => ['overwrite'], 'replace' => ['replace']];
    }

    /**
     * Upload new version, on an Engine whose archive deploy takes `mode`: the
     * upload and the redeploy, whichever way the files are to be written, are
     * refused before the Engine is changed, from the browser and an MCP key.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('archiveModes')]
    public function test_upload_new_version_is_refused_whatever_the_mode(?string $mode): void
    {
        config(['sanctum.stateful' => []]);
        $project = $this->syncedApplication($this->user, 'site1', ['details' => ['template' => 'dind']]);
        // Engine: core/app/Http/Controllers/SystemController.php:60 -> info `version` (2.4.1 takes `mode` on an archive deploy)
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), ['version' => '2.4.1', 'features' => []]);
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (nothing runs)
        Http::fake(['engine.example.com/api/projects/site1/deploys' => Http::response(['data' => []])]);
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index (no active task)
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]])]);
        $key = (string) app(UserApiTokens::class)->create($this->user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
        $body = array_filter(['remote_filepath' => 'project/.panelalpha-upload/site.zip', 'mode' => $mode], static fn (?string $value): bool => $value !== null);

        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7 (the archive is uploaded first)
        $this->actingAs($this->user)
            ->call('POST', "/api/projects/{$project->id}/deploy/upload?filename=site.zip", [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_ACCEPT' => 'application/json',
            ], 'PK-zip-bytes')
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55 (`message`)
            ->assertExactJson(['message' => DemoMode::message()]);

        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16 (`remote_filepath`, `mode: fileMode`)
        $this->actingAs($this->user)
            ->postJson("/api/projects/{$project->id}/redeploy", $body)
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55 (the refusal's message)
            ->assertExactJson(['message' => DemoMode::message()]);

        $refused = $this->toolCall($key, ProjectRebuildTool::NAME, ['name' => 'site1'] + $body);
        $this->assertTrue($refused['isError'], ProjectRebuildTool::NAME.' ran.');
        $this->assertStringContainsString(DemoMode::message(), (string) ($refused['content'][0]['text'] ?? ''));

        Http::assertNotSent(static fn (ClientRequest $request): bool => str_ends_with($request->url(), '/rebuild') || str_contains($request->url(), '/files/'));
        $this->assertNoEngineChangeSent();
    }

    public function test_an_engine_token_lists_the_engines_mcp_tools_but_calls_none(): void
    {
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->ownedMcpBearer(6, $this->user, 'client-engine-token');
        // Engine: core/app/Http/Controllers/McpTokenController.php:161 -> check()
        // Engine: core/app/Mcp/Servers/EngineServer.php:61 -> class EngineServer extends Server
        Http::fake([
            'engine.example.com/mcp/check' => Http::response(['valid' => true]),
            'engine.example.com/mcp' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => []]]),
        ]);
        $headers = ['Authorization' => 'Bearer 6|client-engine-token', 'Accept' => 'application/json, text/event-stream'];

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)->assertOk();
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (an assistant calls a tool)
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'project_delete', 'arguments' => ['name' => 'site1', 'confirm' => true]]], $headers)
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (the assistant shows the message)
            ->assertJsonPath('message', DemoMode::message());

        Http::assertNotSent(static fn (ClientRequest $request): bool => ($request->data()['method'] ?? null) === 'tools/call');
    }

    public function test_a_queued_job_that_changes_the_engine_ends_unrun(): void
    {
        $this->configureEngine();
        // Defensive (not an Engine shape): the job's change, which must never be sent on a demo panel.
        Http::fake(['engine.example.com/*' => Http::response(['data' => []])]);

        // Run at once and through a worker alike.
        DemoEngineChangeJob::dispatchSync();
        config(['queue.default' => 'database']);
        DemoEngineChangeJob::dispatch();
        $this->assertSame(1, DB::table('jobs')->count());
        $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        Http::assertNothingSent();

        // A panel that is no demo runs it.
        config(['client-area.demo_mode' => false]);
        DemoEngineChangeJob::dispatchSync();
        Http::assertSent(static fn (ClientRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/projects/site1/cron-jobs'));
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function jobsThatChangeAnEngine(): array
    {
        return [
            'attach a git source' => [\PanelAlpha\ClientArea\Jobs\Application\AttachGitSourceJob::class],
            'delete a project' => [\PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob::class],
            'replace an onboarding project' => [\PanelAlpha\ClientArea\Jobs\Application\ReplaceClassicOnboardingProjectJob::class],
            'install WordPress' => [\PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob::class],
            'install from a template' => [\PanelAlpha\ClientArea\Jobs\WordPress\InstallFromTemplateJob::class],
            'start a WordPress import' => [\PanelAlpha\ClientArea\Jobs\WordPress\StartWordPressImportJob::class],
            'point WordPress at a renamed database' => [\PanelAlpha\ClientArea\Jobs\WordPress\PointWordPressAtRenamedDatabaseJob::class],
            'a WordPress plugin, theme or core change' => [\PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob::class],
            'the WordPress MCP connector' => [\PanelAlpha\ClientArea\Jobs\WordPress\WordPressMcpJob::class],
            'an MCP token\'s projects' => [\PanelAlpha\ClientArea\Jobs\Mcp\SyncMcpScopeJob::class],
            'a new project\'s backup schedule' => [\PanelAlpha\Community\Jobs\ApplyNewProjectBackupSchedules::class],
            'an unused backup store' => [\PanelAlpha\Community\Jobs\DiscardUnusedBackupStores::class],
        ];
    }

    /**
     * @param  class-string  $job
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('jobsThatChangeAnEngine')]
    public function test_every_job_that_changes_an_engine_is_one_a_demo_does_not_run(string $job): void
    {
        $this->assertTrue(is_a($job, ChangesOutsideThePanel::class, true), "{$job} would run on a demo panel.");
    }

    public function test_the_scheduled_engine_changes_are_skipped(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy(static fn (ScheduledEvent $event): string => (string) $event->description);

        foreach (['community:retire-engine-api-tokens', 'user-api-retire-backing-tokens'] as $name) {
            $this->assertArrayHasKey($name, $events->all());
            $this->assertFalse($events[$name]->filtersPass($this->app), "{$name} runs on a demo panel.");
        }
        // A read (the Engine sync) still runs.
        $this->assertTrue($events['sync-engines']->filtersPass($this->app));

        config(['client-area.demo_mode' => false]);
        $this->assertTrue($events['user-api-retire-backing-tokens']->filtersPass($this->app));
    }

    public function test_no_email_is_sent(): void
    {
        Mail::raw('Hello', static fn ($message) => $message->to('someone@example.com')->subject('Hi'));
        $this->assertCount(0, app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());

        config(['client-area.demo_mode' => false]);
        Mail::raw('Hello', static fn ($message) => $message->to('someone@example.com')->subject('Hi'));
        $this->assertCount(1, app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_the_client_area_learns_it_is_a_demo(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (`Api.get('/home')` before sign-in)
        $this->withHeader('Origin', self::ORIGIN)->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:134 (new: `app.demo_mode`)
            ->assertJsonPath('app.demo_mode', true);
    }

    public function test_signing_in_and_out_still_work(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/login', ['email' => 'demo@example.com'])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/auth/login/login-steps.ts:21 (`response.data.use_password === true`)
            ->assertJson(['use_password' => true]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:266
        $this->actingAs($this->user)->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/logout')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:613 (the CA clears local state on success)
            ->assertJson(['success' => true]);
    }

    public function test_the_device_list_hides_every_address(): void
    {
        DB::table('sessions')->insert([
            'id' => 'session-1',
            'user_id' => $this->user->id,
            'ip_address' => TestNetwork::public(5),
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:79
        $response = $this->actingAs($this->user)->withHeader('Origin', self::ORIGIN)->getJson('/api/user/devices')->assertOk();

        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:48 (`item.ip_address`)
        $address = (string) $response->json('data.0.ip_address');
        $this->assertNotSame(TestNetwork::public(5), $address);
        $this->assertNotFalse(filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4));
        $this->assertSame('session-1', $response->json('data.0.session_id'));
    }

    public function test_a_panel_that_is_no_demo_changes_the_engine_as_before(): void
    {
        config(['client-area.demo_mode' => false]);
        $this->configureEngine();
        $project = $this->project();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/CronJobController.php:35 -> index/store
            'engine.example.com/api/projects/site1/cron-jobs*' => Http::response(['data' => [
                ['hash' => 'abc123', 'command' => '/usr/bin/php cron.php', 'service' => null, 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:46
        $this->actingAs($this->user)
            ->postJson("/api/server-accounts/{$project->id}/cron-jobs", ['command' => '/usr/bin/php cron.php', 'minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*']);

        Http::assertSent(static fn (ClientRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/cron-jobs'));
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array $arguments): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }
}

/**
 * A queued job that changes an Engine: it adds a cron job to `site1`.
 */
final class DemoEngineChangeJob implements ChangesOutsideThePanel, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(EngineResolver $engines): void
    {
        $engines->forEngine($engines->defaultEngineId())->post('projects/site1/cron-jobs', ['command' => 'php cron.php']);
    }
}
