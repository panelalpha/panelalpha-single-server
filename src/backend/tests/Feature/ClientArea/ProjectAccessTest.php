<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\Access\SingleUserProjectSharing;
use PanelAlpha\ClientArea\Contracts\ProjectSharing;
use PanelAlpha\ClientArea\Models\Application;
use Tests\TestCase;

/**
 * @see packages/client-area/src/apis/Instances.js (project list/show)
 */
class ProjectAccessTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['staging' => 'site1stg']),
            $this->engineProject(11, 'site1stg', ['staging_of' => 'site1']),
        ]])]);
    }

    public function test_show_returns_project_by_local_id(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $id = Application::query()->where('engine_username', 'site1')->value('id');

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10,137-139,141
        $this->actingAs($user)
            ->getJson("/api/projects/{$id}")
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.server_account_id', $id)
            // The old InstanceResource has no `username`; the Engine username
            // is panel-internal.
            ->assertJsonPath('data.name', 'Site1')
            ->assertJsonPath('data.type', 'custom')
            ->assertJsonPath('data.service_id', 1)
            ->assertJsonPath('data.staging_apps.0.name', 'Site1stg');
    }

    public function test_a_missing_project_404_never_names_the_model_class(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (a 404 reaches `Api.getErrorMessage`,
        // which reads `response.data.message`).
        $response = $this->actingAs($user)->getJson('/api/projects/999999');

        $response->assertNotFound();
        // The old panel answered a generic message, never the FQCN.
        $this->assertSame('Not found', $response->json('message'));
        $this->assertStringNotContainsString('PanelAlpha\\ClientArea\\Models\\Application', (string) $response->json('message'));
    }

    public function test_community_is_single_user_and_never_grants_shared_access(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        // CA reads: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $privileges = $this->actingAs($user)->getJson('/api/projects')->assertOk()->json('data.0.privileges');

        $this->assertContains('general.manage_labels', $privileges);
        foreach (Privileges::MULTI_USER as $privilege) {
            $this->assertNotContains($privilege, $privileges);
        }

        // The controller's single-user `ProjectSharing` answers
        // what the payload always had – the user owns it, nobody shares it.
        $this->assertInstanceOf(SingleUserProjectSharing::class, app(ProjectSharing::class));
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:501-503 (shared_access, owner, owned)
        $this->actingAs($user)->getJson('/api/projects')->assertOk()
            ->assertJsonPath('data.0.owned', true)
            ->assertJsonPath('data.0.owner', null)
            ->assertJsonPath('data.0.shared_access', [])
            ->assertJsonPath('data.0.staging_apps.0.shared_access', []);
    }

    /**
     * The CA loads `wordpress/maintenance-mode` and `wordpress/debug-mode` on
     * every project page that grants them (views/instance/index.vue:297-298,
     * :441-470) and alerts the answer's message; a project that is not
     * WordPress answers 422 "This project is not a WordPress installation.",
     * so it is not given the WordPress-only privileges. Backups have their
     * own controller and stay; the WordPress error log goes too, as in the old
     * panel. The rename privilege (`wordpress.update_site_name`)
     * is the exception and reaches every project.
     */
    public function test_a_project_that_is_not_wordpress_gets_no_wordpress_only_privileges(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $id = Application::query()->where('engine_username', 'site1')->value('id');

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (privileges)
        $custom = $this->actingAs($user)->getJson("/api/projects/{$id}")->assertOk()->json('data.privileges');
        foreach (Privileges::WORDPRESS_ONLY as $privilege) {
            $this->assertNotContains($privilege, $custom);
        }
        // The rename belongs to every project, so it is not WordPress-only.
        $this->assertContains('wordpress.update_site_name', $custom);
        $this->assertContains('wordpress.manage_backups', $custom);
        $this->assertNotContains('wordpress.view_logs', $custom);
        $this->assertContains('general.manage_users', $custom);

        Application::query()->whereKey($id)->update(['type' => Application::TYPE_WORDPRESS]);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (privileges)
        $wordpress = $this->actingAs($user)->getJson("/api/projects/{$id}")->assertOk()->json('data.privileges');
        foreach (Privileges::WORDPRESS_ONLY as $privilege) {
            $this->assertContains($privilege, $wordpress);
        }
    }

    /**
     * "PHP Logs" reads the host PHP-FPM's log, which a container project never writes.
     */
    public function test_only_a_classic_project_gets_the_php_log(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $application = Application::query()->where('engine_username', 'site1')->firstOrFail();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (hasViewPhpLogsPrivilege, the PHP Logs tab)
        $classic = $this->actingAs($user)->getJson("/api/projects/{$application->id}")->assertOk()->json('data.privileges');
        $this->assertContains('general.view_php_logs', $classic);

        $application->forceFill(['engine_payload' => ['details' => ['git_repo' => 'https://github.com/acme/app.git']]])->save();
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $container = $this->actingAs($user)->getJson("/api/projects/{$application->id}")->assertOk()->json('data.privileges');
        $this->assertNotContains('general.view_php_logs', $container);
        $this->assertContains('general.view_webserver_logs', $container);
    }

    /**
     * Every `WordPressController` route needs a WordPress-only privilege,
     * because the controller refuses any project that is not WordPress. A
     * route may need another one besides (search engine indexing also needs
     * the Security page's `wordpress.manage_security`): the
     * WordPress-only one already keeps the CA off it for another project.
     * The one exception is `setSiteName` (`wordpress.update_site_name`): the
     * guard skips it, since the panel name belongs to every project.
     */
    public function test_every_wordpress_controller_privilege_is_wordpress_only(): void
    {
        $found = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getActionName(), 'PanelAlpha\\ClientArea\\Http\\Controllers\\Project\\WordPressController@')) {
                continue;
            }
            $privileges = [];
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'privilege:')) {
                    $privileges[] = substr($middleware, strlen('privilege:'));
                }
            }
            if ($privileges === []) {
                continue;
            }
            $found[] = $privileges;
            if ($route->getActionMethod() === 'setSiteName') {
                $this->assertSame(['wordpress.update_site_name'], $privileges);
                $this->assertNotContains('wordpress.update_site_name', Privileges::WORDPRESS_ONLY);

                continue;
            }
            // `privilege:a,b` lets in a user with any of them.
            $names = array_merge(...array_map(static fn (string $any): array => explode(',', $any), $privileges));
            $this->assertNotSame([], array_intersect($names, Privileges::WORDPRESS_ONLY), $route->uri().' needs no WordPress-only privilege.');
            // The users list also answers the share dialog's choice of a WordPress user.
            $wordpress = $route->getActionMethod() === 'users' ? array_diff($names, ['general.manage_shared_access']) : $names;
            $this->assertSame([], array_values(array_diff($wordpress, Privileges::WORDPRESS)), $route->uri().' needs a privilege that is not a WordPress one.');
        }

        $this->assertNotEmpty($found);
        $this->assertContains(['wordpress.manage_search_engine_indexing', 'wordpress.manage_security'], $found);
        $this->assertSame([], array_values(array_diff(Privileges::WORDPRESS_ONLY, Privileges::WORDPRESS)));
    }

    public function test_show_unknown_project_is_404(): void
    {
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs(User::factory()->create())
            ->getJson('/api/projects/999')
            ->assertNotFound();
    }

    public function test_show_requires_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->getJson('/api/projects/1')->assertUnauthorized();
    }

    public function test_privilege_middleware_uses_the_access_resolver(): void
    {
        Route::middleware(['api', 'auth', 'privilege:wordpress.manage_plugins'])
            ->get('/api/test/projects/{application}/plugins', fn () => response()->json(['ok' => true]));
        Route::middleware(['api', 'auth', 'privilege:general.manage_cdn'])
            ->get('/api/test/projects/{application}/cdn', fn () => response()->json(['ok' => true]));

        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $id = Application::query()->where('engine_username', 'site1')->value('id');

        $this->actingAs($user)->getJson("/api/test/projects/{$id}/plugins")->assertOk();
        // Community has no CDN provider, so it never grants the CDN privilege (CA hides the page).
        $this->assertNotContains('general.manage_cdn', Privileges::ALL);
        $this->actingAs($user)->getJson("/api/test/projects/{$id}/cdn")->assertForbidden();
    }
}
