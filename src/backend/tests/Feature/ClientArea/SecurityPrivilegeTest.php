<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Client\Request;
use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Http\Controllers\Hosting\DomainsController;
use PanelAlpha\ClientArea\Http\Controllers\Project\WordPressController;
use PanelAlpha\ClientArea\Http\Middleware\ForgetAppHealthAfterWrites;
use PanelAlpha\ClientArea\Http\Middleware\RefuseInactiveServiceWrites;
use PanelAlpha\ClientArea\Http\Middleware\RefuseWhileProjectReplaced;
use PanelAlpha\ClientArea\Models\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Security page's privilege, `wordpress.manage_security` (old
 * `EnsureUserHasPrivilege.php:54`, :121, :162, and the old Client Area's
 * `privilegeMethods.js:175-181`, `AdvancedPagesSidebar.vue:69`,
 * `Security.vue:214`). A plan switches it off through
 * `config.other.disabled_privileges`; the old Client Area then hid the page
 * and sent a direct URL back to Details, while its API still took the page's
 * writes.
 *
 * Contract:
 *  - every edition grants it with the other project privileges, to every
 *    project type (the v1 page also carries the certificate and forced HTTPS
 *    cards, which are not WordPress-only);
 *  - the two settings only that page changes – the forced HTTPS redirect and
 *    search engine indexing – need it besides their own privilege, so a plan
 *    that switches it off is refused with 403 before the Engine is called;
 *    their reads stay open, as in the old panel;
 *  - a domain update carrying `force_https_redirect` needs what the forced
 *    HTTPS route needs ({@see Privileges::FORCED_HTTPS}). A REST key and an
 *    MCP key run these same routes, and `wp_option_set` holds `blog_public`
 *    to {@see Privileges::SEARCH_ENGINE_INDEXING}; the paid suite checks
 *    those ways in against a plan that switches the page off (Community
 *    cannot take a privilege away from its single user).
 */
class SecurityPrivilegeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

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
            $this->engineProject(10, 'site1'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        return Application::query()->where('engine_username', 'site1')->firstOrFail();
    }

    /**
     * The route stacks; `closure` is `WordPressController`'s own WordPress-only
     * guard (422 for another project type), which runs after the privileges.
     * The indexing write also refuses with the busy 409 while a restore or a
     * push replaces the project (`routes/wordpress.php`).
     *
     * @return array<string, array{string, string, string, list<string>}>
     */
    public static function securityRoutes(): array
    {
        return [
            'search engine indexing write' => [
                'client-area.projects.wordpress.indexing.update',
                'PUT',
                WordPressController::class.'@setSearchEngineIndexing',
                ['api', 'auth', 'activity', 'user-action', RefuseInactiveServiceWrites::class, ForgetAppHealthAfterWrites::class, 'privilege:wordpress.manage_search_engine_indexing', 'privilege:wordpress.manage_security', RefuseWhileProjectReplaced::class, 'closure'],
            ],
            'search engine indexing read' => [
                'client-area.projects.wordpress.indexing.show',
                'GET',
                WordPressController::class.'@searchEngineIndexing',
                ['api', 'auth', 'activity', 'user-action', RefuseInactiveServiceWrites::class, ForgetAppHealthAfterWrites::class, 'closure'],
            ],
            'forced HTTPS write' => [
                'client-area.hosting.ssl.settings.update',
                'PUT',
                DomainsController::class.'@setSslSettings',
                ['api', 'auth', 'activity', 'user-action', RefuseInactiveServiceWrites::class, ForgetAppHealthAfterWrites::class, 'privilege:hosting.manage_ssl', 'privilege:wordpress.manage_security'],
            ],
            'forced HTTPS read' => [
                'client-area.hosting.ssl.settings.show',
                'GET',
                DomainsController::class.'@sslSettings',
                ['api', 'auth', 'activity', 'user-action', RefuseInactiveServiceWrites::class, ForgetAppHealthAfterWrites::class],
            ],
        ];
    }

    /**
     * @param  list<string>  $middleware
     */
    #[DataProvider('securityRoutes')]
    public function test_the_security_page_route_has_its_exact_stack(string $name, string $method, string $action, array $middleware): void
    {
        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route, $name.' is not registered');
        $this->assertContains($method, $route->methods());
        $this->assertSame($action, $route->getActionName());
        $this->assertSame($middleware, array_map(
            static fn (mixed $entry): string => is_string($entry) ? $entry : 'closure',
            $route->gatherMiddleware(),
        ));
    }

    public function test_every_project_type_is_given_the_security_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->assertContains('wordpress.manage_security', Privileges::ALL);
        $this->assertContains('wordpress.manage_security', Privileges::PAID);
        $this->assertNotContains('wordpress.manage_security', Privileges::WORDPRESS_ONLY);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:217 (privileges)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}")->assertOk()
            ->assertJsonPath('data.privileges', fn (array $privileges): bool => in_array('wordpress.manage_security', $privileges, true));

        $application->update(['type' => Application::TYPE_WORDPRESS]);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:217 (privileges)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}")->assertOk()
            ->assertJsonPath('data.privileges', fn (array $privileges): bool => in_array('wordpress.manage_security', $privileges, true));
    }

    public function test_the_forced_https_write_answers_403_without_the_security_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->denyPrivilege('wordpress.manage_security');

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:25
        $this->actingAs($user)
            ->putJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com", ['force_https_redirect' => true])
            ->assertForbidden();

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/domains'));
    }

    public function test_the_search_engine_indexing_write_answers_403_without_the_security_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->update(['type' => Application::TYPE_WORDPRESS]);
        $this->denyPrivilege('wordpress.manage_security');

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:39
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/search-engine-indexing", ['status' => true])
            ->assertForbidden();

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/wp/'));
    }

    public function test_a_domain_update_sets_forced_https_only_with_what_the_security_page_needs(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->assertSame(['hosting.manage_ssl', 'wordpress.manage_security'], Privileges::FORCED_HTTPS);
        $this->assertSame(['wordpress.manage_search_engine_indexing', 'wordpress.manage_security'], Privileges::SEARCH_ENGINE_INDEXING);

        foreach (Privileges::FORCED_HTTPS as $privilege) {
            $this->app->forgetInstance(AccessResolver::class);
            $this->denyPrivilege($privilege);

            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80 (new: the field is the Security page's switch, sent by an API client)
                ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", ['force_https_redirect' => true])
                ->assertForbidden();
        }
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/domains'));

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:361 -> update
            'engine.example.com/api/projects/site1/domains/site1.example.com' => Http::response(['data' => ['id' => 1]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:69 -> domains index (the names kept after the change)
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => []]),
        ]);
        // The rest of the domain stays the Domains page's.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", ['document_root' => '/public_html'])
            ->assertOk();
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT' && $request->data() === ['document_root' => '/public_html']);
    }
}
