<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Contracts\ProjectSharing;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\AppCredentialsDismissal;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\AppCredentials;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use Tests\TestCase;

/**
 * "Access details": the login an app's recipe had the Engine generate (e.g. SilverBullet's admin user),
 * shown in a popup until the user ticks "Do not show again". The project payload carries only a
 * pointer from the mirror; the values are read from the Engine on each request and never logged or stored.
 */
final class AppCredentialsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const CREDENTIALS = 'engine.example.com/api/projects/site1/app-credentials';

    private const PASSWORD = 'k3Q9-generated-Secret-77';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * The project resource's pointer for SilverBullet's recipe (`login_path:
     * /.dashboard/login`, an admin user and its password).
     *
     * @return array<string, mixed>
     */
    private static function pointer(): array
    {
        return [
            'available' => true,
            'fields' => [
                ['name' => 'PA_SB_ADMIN_USER', 'kind' => 'username'],
                ['name' => 'PA_SB_ADMIN_PASSWORD', 'kind' => 'password'],
            ],
            'login_url' => 'https://site1.example.com/.dashboard/login',
            'endpoint' => '/api/projects/site1/app-credentials',
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function revealed(array $overrides = []): array
    {
        return array_merge([
            'available' => true,
            'login_url' => 'https://site1.example.com/.dashboard/login',
            'created_at' => '2026-12-01T10:00:00+00:00',
            'fields' => [
                ['name' => 'PA_SB_ADMIN_USER', 'kind' => 'username', 'value' => 'admin'],
                ['name' => 'PA_SB_ADMIN_PASSWORD', 'kind' => 'password', 'value' => self::PASSWORD],
            ],
            'note' => null,
        ], $overrides);
    }

    private function project(User $user): Application
    {
        // Engine: core/app/Http/Resources/UserResource.php:62 -> appCredentials() (the pointer, never a value)
        return $this->syncedApplication($user, 'site1', ['app_credentials' => self::pointer()]);
    }

    /**
     * A user the project is shared with (the paid editions' sharing).
     */
    private function sharedWithTheUser(): void
    {
        $this->app->instance(ProjectSharing::class, new class implements ProjectSharing
        {
            public function describe(Application $application, Authenticatable $user): array
            {
                return ['owned' => false, 'owner' => ['name' => 'Owner', 'email' => 'owner@example.com'], 'shared_access' => []];
            }
        });
    }

    public function test_the_owner_reads_the_login_and_the_reveal_is_logged_without_a_value(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        // Engine: core/app/Http/Controllers/User/AppCredentialsController.php:54 -> show
        Http::fake([self::CREDENTIALS => Http::response(['data' => self::revealed()])]);

        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read, the app-health one; the access details are new)
        // CA reads: src/frontend/client-area/src/entities/project/ui/app-credentials/AppAccessDetails.vue:60 (closest legacy reveal; new)
        $this->actingAs($user)
            ->getJson('/api/projects/'.$application->id.'/app-credentials')
            ->assertOk()
            ->assertExactJson(['data' => [
                'available' => true,
                'login_url' => 'https://site1.example.com/.dashboard/login',
                'created_at' => '2026-12-01T10:00:00+00:00',
                'fields' => [
                    ['kind' => 'username', 'name' => 'PA_SB_ADMIN_USER', 'value' => 'admin'],
                    ['kind' => 'password', 'name' => 'PA_SB_ADMIN_PASSWORD', 'value' => self::PASSWORD],
                ],
                'note' => null,
            ]]);

        $entry = ActivityLog::query()->where('action', AppCredentials::ACTION)->sole();
        $this->assertSame($application->id, $entry->application_id);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('GET', $entry->request_method);
        $this->assertSame(['username', 'password'], $entry->payload['fields'] ?? null);
        $this->assertSame($application->id, $entry->payload['App\\Models\\Application:'.$application->id]['id'] ?? null);
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode($entry->getAttributes()));

        // Nothing logged carries the value, and the panel kept it nowhere.
        foreach ($logged as $line) {
            $this->assertStringNotContainsString(self::PASSWORD, $line);
        }
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode(Application::query()->findOrFail($application->id)->getAttributes()));

        // Each reveal reads the Engine again and is logged again.
        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')->assertOk();
        $this->assertCount(2, Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/app-credentials')));
        $this->assertSame(2, ActivityLog::query()->where('action', AppCredentials::ACTION)->count());
    }

    public function test_the_project_payload_points_at_the_login_without_a_value(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        $expected = [
            'available' => true,
            'login_url' => 'https://site1.example.com/.dashboard/login',
            'fields' => [['kind' => 'username'], ['kind' => 'password']],
            'revealable' => true,
            'dismissed' => false,
        ];

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $list = $this->actingAs($user)->getJson('/api/projects')->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:575 (the list item; the key icon is new)
        $list->assertJsonPath('data.0.app_credentials', $expected);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $show = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:258 (the project; the access details card is new)
        $show->assertJsonPath('data.app_credentials', $expected);

        // The finished notification's slim instance (the new-project success screen) carries it too.
        $this->assertSame($expected, app(ProjectPresenter::class)->presentSlim($application, $user)['app_credentials']);

        // No field name or value and no Engine call: the pointer is the mirror's.
        $this->assertStringNotContainsString('PA_SB_ADMIN', (string) $show->getContent());
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/app-credentials'));
    }

    public function test_an_older_engine_shows_no_login(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Defensive (not an Engine shape): an Engine before app credentials has no such route and answers Laravel's 404.
        Http::fake([self::CREDENTIALS => Http::response(['message' => 'Not Found'], 404)]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:258 (the project; the access details card is new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.app_credentials', ['available' => false, 'login_url' => null, 'fields' => [], 'revealable' => true, 'dismissed' => false]);

        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        // CA reads: src/frontend/client-area/src/entities/project/ui/app-credentials/AppAccessDetails.vue:60 (closest legacy reveal; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')
            ->assertOk()
            ->assertExactJson(['data' => ['available' => false, 'login_url' => null, 'fields' => [], 'created_at' => null, 'note' => null]]);

        $this->assertSame(0, ActivityLog::query()->where('action', AppCredentials::ACTION)->count());
    }

    public function test_an_app_without_a_generated_login_shows_none(): void
    {
        $user = User::factory()->create();
        // Engine: core/app/Lib/Deploy/Credentials/AppCredentials.php:370 -> pointer (no fields: not available)
        $application = $this->syncedApplication($user, 'site1', ['app_credentials' => ['available' => false, 'fields' => [], 'login_url' => null, 'endpoint' => '/api/projects/site1/app-credentials']]);
        // Engine: core/app/Lib/Deploy/Credentials/AppCredentials.php:403 -> reveal (nothing declared)
        Http::fake([self::CREDENTIALS => Http::response(['data' => ['available' => false, 'login_url' => null, 'created_at' => null, 'fields' => [], 'note' => null]])]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:214 (the project; the access details card is new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.app_credentials.available', false);

        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        // CA reads: src/frontend/client-area/src/entities/project/ui/app-credentials/AppAccessDetails.vue:52 (closest legacy reveal; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')
            ->assertOk()
            ->assertJsonPath('data.available', false);

        $this->assertSame(0, ActivityLog::query()->where('action', AppCredentials::ACTION)->count());
    }

    public function test_a_password_the_app_may_not_have_taken_is_left_out_with_the_engines_note(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        $note = 'This app was installed before the engine set its login: use the password you set when you first opened it.';
        // Engine: core/app/Lib/Deploy/Credentials/AppCredentials.php:393 -> reveal (an unconfirmed password left out, `note` set)
        Http::fake([self::CREDENTIALS => Http::response(['data' => self::revealed([
            'fields' => [['name' => 'PA_SB_ADMIN_USER', 'kind' => 'username', 'value' => 'admin']],
            'note' => $note,
        ])])]);

        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        // CA reads: src/frontend/client-area/src/entities/project/ui/app-credentials/AppAccessDetails.vue:118 (closest legacy reveal; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')
            ->assertOk()
            ->assertJsonPath('data.fields', [['kind' => 'username', 'name' => 'PA_SB_ADMIN_USER', 'value' => 'admin']])
            ->assertJsonPath('data.note', $note);

        $this->assertSame(['username'], ActivityLog::query()->where('action', AppCredentials::ACTION)->sole()->payload['fields'] ?? null);
    }

    public function test_the_owner_reads_it_even_when_the_plan_takes_the_env_file_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        $this->denyPrivilege(AppCredentials::PRIVILEGE);
        // Engine: core/app/Http/Controllers/User/AppCredentialsController.php:54 -> show
        Http::fake([self::CREDENTIALS => Http::response(['data' => self::revealed()])]);

        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        // CA reads: src/frontend/client-area/src/entities/project/ui/app-credentials/AppAccessDetails.vue:118 (closest legacy reveal; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')
            ->assertOk()
            ->assertJsonPath('data.fields.1.value', self::PASSWORD);
    }

    public function test_a_share_needs_the_env_file_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        $this->sharedWithTheUser();
        // Engine: core/app/Http/Controllers/User/AppCredentialsController.php:54 -> show
        Http::fake([self::CREDENTIALS => Http::response(['data' => self::revealed()])]);

        // With the privilege (Community grants every one).
        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        // CA reads: src/frontend/client-area/src/entities/project/ui/app-credentials/AppAccessDetails.vue:118 (closest legacy reveal; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')
            ->assertOk()
            ->assertJsonPath('data.fields.0.value', 'admin');

        // Without it: refused before the Engine is asked, and the card is not offered.
        $this->denyPrivilege(AppCredentials::PRIVILEGE);
        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')->assertForbidden();
        $this->assertCount(1, Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/app-credentials')));
        $this->assertSame(1, ActivityLog::query()->where('action', AppCredentials::ACTION)->count());

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:214 (the project; the access details card is new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.app_credentials.available', true)
            ->assertJsonPath('data.app_credentials.revealable', false);
    }

    public function test_a_demo_panel_refuses_the_login(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        config(['client-area.demo_mode' => true]);

        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        // CA reads: src/frontend/client-area/src/entities/project/ui/app-credentials/AppAccessDetails.vue:129 (closest legacy reveal; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')
            ->assertForbidden()
            ->assertJsonPath('message', DemoMode::message());

        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/app-credentials'));
        $this->assertSame(0, ActivityLog::query()->where('action', AppCredentials::ACTION)->count());
    }

    private function dismiss(User $user, Application $application): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:89 (closest legacy project call; the popup's "Do not show again" is new)
        return $this->actingAs($user)->postJson('/api/projects/'.$application->id.'/app-credentials/dismiss');
    }

    public function test_the_owner_dismisses_the_popup_once_and_the_pointer_says_so(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);

        // CA reads: src/frontend/client-area/src/entities/project/app-credentials.api.ts:68 (closest legacy secret action; new)
        $this->dismiss($user, $application)->assertOk()->assertExactJson(['data' => ['dismissed' => true]]);
        // Idempotent: a second call changes nothing.
        $this->dismiss($user, $application)->assertOk();

        $row = AppCredentialsDismissal::query()->sole();
        $this->assertSame([$user->id, $application->id], [$row->user_id, $row->application_id]);
        $entry = ActivityLog::query()->where('action', AppCredentials::DISMISS_ACTION)->firstOrFail();
        $this->assertSame([$user->id, $application->id, 'POST'], [$entry->user_id, $entry->application_id, $entry->request_method]);

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $list = $this->actingAs($user)->getJson('/api/projects')->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/app-credentials.api.ts:68 (the list item; the popup is new)
        $list->assertJsonPath('data.0.app_credentials.dismissed', true);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $show = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:258 (the project; the popup is new)
        $show->assertJsonPath('data.app_credentials.dismissed', true)
            ->assertJsonPath('data.app_credentials.available', true);
        $this->assertTrue(app(ProjectPresenter::class)->presentSlim($application, $user)['app_credentials']['dismissed']);

        // Only the popup stops: the login is still read on request.
        // Engine: core/app/Http/Controllers/User/AppCredentialsController.php:54 -> show
        Http::fake([self::CREDENTIALS => Http::response(['data' => self::revealed()])]);
        // CA: src/frontend/client-area/src/entities/project/app-credentials.api.ts:76 (closest legacy read; new)
        // CA reads: src/frontend/client-area/src/entities/project/ui/app-credentials/AppAccessDetails.vue:118 (closest legacy reveal; new)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-credentials')
            ->assertOk()
            ->assertJsonPath('data.fields.0.value', 'admin');
    }

    public function test_a_dismissal_is_the_users_own(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $application = $this->project($user);

        $this->dismiss($user, $application)->assertOk();

        $presenter = app(ProjectPresenter::class);
        $this->assertTrue($presenter->present($application, $user)['app_credentials']['dismissed']);
        $this->assertFalse($presenter->present($application, $other)['app_credentials']['dismissed']);
        $this->assertFalse($presenter->presentSlim($application, $other)['app_credentials']['dismissed']);
    }

    public function test_an_app_without_a_login_is_never_dismissed(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        AppCredentialsDismissal::query()->create(['user_id' => $user->id, 'application_id' => $application->id]);

        $this->assertFalse(app(ProjectPresenter::class)->present($application, $user)['app_credentials']['dismissed']);
    }

    public function test_a_share_dismisses_only_with_the_env_file_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        $this->sharedWithTheUser();

        $this->denyPrivilege(AppCredentials::PRIVILEGE);
        $this->dismiss($user, $application)->assertForbidden();
        $this->assertSame(0, AppCredentialsDismissal::query()->count());
        $this->assertSame(0, ActivityLog::query()->where('action', AppCredentials::DISMISS_ACTION)->count());
    }

    public function test_a_share_with_the_env_file_privilege_dismisses_it(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        $this->sharedWithTheUser();

        $this->dismiss($user, $application)->assertOk();
        $this->assertSame(1, AppCredentialsDismissal::query()->where('user_id', $user->id)->count());
    }

    public function test_a_demo_panel_takes_the_dismissal(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        config(['client-area.demo_mode' => true]);
        $sent = count(Http::recorded());

        $this->dismiss($user, $application)->assertOk();

        $this->assertSame(1, AppCredentialsDismissal::query()->count());
        $this->assertCount($sent, Http::recorded(), 'The Engine was asked.');
        $this->assertNotContains('refuse-in-demo', Route::getRoutes()->getByName('client-area.projects.app_credentials.dismiss')?->gatherMiddleware() ?? []);
    }

    public function test_the_dismissal_goes_with_the_project_and_with_the_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $application = $this->project($user);
        $this->dismiss($user, $application)->assertOk();
        AppCredentialsDismissal::query()->create(['user_id' => $other->id, 'application_id' => $application->id]);

        $other->delete();
        $this->assertSame([$user->id], AppCredentialsDismissal::query()->pluck('user_id')->all());

        Application::query()->whereKey($application->id)->delete();
        $this->assertSame(0, AppCredentialsDismissal::query()->count());
    }

    public function test_a_key_never_calls_the_dismissal(): void
    {
        $route = Route::getRoutes()->getByName('client-area.projects.app_credentials.dismiss');
        $this->assertNotNull($route);

        // The login is the MCP tool `app_credentials_get` and a REST key's GET; hiding the browser's popup is no key's business.
        $this->assertArrayHasKey('client-area.projects.app_credentials.dismiss', app(McpToolCatalogue::class)->excludedRoutes());
        $this->assertFalse(app(ClientAreaApiRoutes::class)->offers($route));
        $this->assertTrue(app(ClientAreaApiRoutes::class)->offers(Route::getRoutes()->getByName('client-area.projects.app_credentials') ?? $route));
    }

    public function test_only_a_web_address_passes_as_the_login_page(): void
    {
        $user = User::factory()->create();
        $pointer = ['login_url' => 'javascript:alert(1)'] + self::pointer();
        // Engine: core/app/Http/Resources/UserResource.php:62 -> appCredentials()
        $application = $this->syncedApplication($user, 'site1', ['app_credentials' => $pointer]);

        $this->assertNull(AppCredentials::pointer($application)['login_url']);
        $this->assertTrue(AppCredentials::pointer($application)['available']);
    }
}
