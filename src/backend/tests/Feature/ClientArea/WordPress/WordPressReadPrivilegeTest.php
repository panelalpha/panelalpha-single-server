<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The WordPress lists a collaborator reads: wp-config.php, the plugins, the
 * themes, the users and a user's application passwords. Each needs a
 * privilege of a page that shows it, so a view-only share, which has none of
 * them, reads none; the users list also serves the SSO picker
 * (`wordpress.create_sso_link`) and the share dialog's WordPress-user choice
 * (`general.manage_shared_access`).
 */
class WordPressReadPrivilegeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** What a view-only share lacks of the privileges these reads take. */
    private const array VIEW_ONLY_LACKS = [
        'wordpress.manage_config',
        'wordpress.manage_plugins',
        'wordpress.manage_themes',
        'wordpress.manage_users',
        'wordpress.create_sso_link',
        'general.manage_shared_access',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private function fakeUsers(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:75
            'engine.example.com/api/projects/wpsite/wp/users*' => Http::response(['data' => [
                ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.com', 'display_name' => 'Admin', 'roles' => ['administrator'], 'user_registered' => '2026-01-01 00:00:00'],
            ]]),
        ]);
    }

    /**
     * The share privilege as an edition with collaborators grants it: Community
     * has one user and no share dialog, so it never does.
     */
    private function grantSharing(): void
    {
        $inner = $this->app->make(AccessResolver::class);

        $this->app->instance(AccessResolver::class, new class($inner) implements AccessResolver
        {
            private const string SHARE = 'general.manage_shared_access';

            public function __construct(private readonly AccessResolver $inner) {}

            public function privileges(Authenticatable $user, Application $application): array
            {
                return array_values(array_unique([...$this->inner->privileges($user, $application), self::SHARE]));
            }

            public function allows(Authenticatable $user, Application $application, string $privilege): bool
            {
                return $privilege === self::SHARE || $this->inner->allows($user, $application, $privilege);
            }

            public function allowsUser(Authenticatable $user, string $privilege): bool
            {
                return $privilege === self::SHARE || $this->inner->allowsUser($user, $privilege);
            }

            public function usersFor(Application $application): Collection
            {
                return $this->inner->usersFor($application);
            }
        });
    }

    private function assertNoWordPressRead(): void
    {
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/wp/'));
    }

    public function test_a_view_only_share_reads_none_of_the_wordpress_lists(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->denyPrivilege(...self::VIEW_ONLY_LACKS);
        $id = $application->id;

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:20
        $this->actingAs($user)->getJson("/api/projects/{$id}/wordpress/config")->assertForbidden();
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        $this->actingAs($user)->getJson("/api/projects/{$id}/wordpress/plugins")->assertForbidden();
        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:43
        $this->actingAs($user)->getJson("/api/projects/{$id}/wordpress/themes")->assertForbidden();
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:18
        $this->actingAs($user)->getJson("/api/projects/{$id}/wordpress/users")->assertForbidden();

        $this->assertNoWordPressRead();
    }

    public function test_an_application_password_list_needs_the_privilege_that_creates_one(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->denyPrivilege('wordpress.manage_config');
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpApplicationPasswordController.php:58 -> index
            'engine.example.com/api/projects/wpsite/wp/users/1/application-passwords*' => Http::response(['data' => [
                ['uuid' => 'a1b2', 'name' => 'deploy', 'created' => '1767225600'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:74
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wp/users/1/application-passwords")
            ->assertForbidden();

        $this->assertNoWordPressRead();
    }

    public function test_the_sso_picker_lists_the_administrators_with_the_sso_privilege_alone(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->denyPrivilege('wordpress.manage_users', 'general.manage_shared_access');
        $this->fakeUsers();

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:106
        // CA reads: src/frontend/client-area/src/entities/project/wp-admin-sso.ts:22 (`username`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/users?role=administrator&for_sso=1")
            ->assertOk()
            ->assertJsonPath('data.0.username', 'admin');
    }

    public function test_the_share_dialog_lists_the_users_with_the_share_privilege_alone(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->grantSharing();
        $this->denyPrivilege('wordpress.manage_users', 'wordpress.create_sso_link');
        $this->fakeUsers();

        // CA: src/frontend/client-area/src/entities/project/share-instance.api.ts:99
        // CA reads: src/frontend/client-area/src/entities/project/share-instance.api.ts:101 (`data.data`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/users")
            ->assertOk()
            ->assertJsonPath('data.0.id', 1);
    }
}
