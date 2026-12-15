<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every route enforces *exactly* the privilege its old
 * counterpart had – no more, no less. Reads the old panel left open must stay
 * open, and reads that had one keep it.
 *
 * The expected map is generated from `packages/api/routes/api.php` through the
 * committed old→v1 path table (`OldRoutePrivileges`) – never curated here.
 */
class PrivilegeAssignmentTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** Routes read once from a throw-away application by the data providers. */
    private static ?RouteCollection $providerRoutes = null;

    /**
     * One case per package route (method × uri): the old→v1 table entry, the
     * old privilege parsed from `packages/api/routes/api.php` and the privilege
     * on the registered route, so one mismatch cannot hide the rest.
     *
     * @return array<string, array{string, string|null, bool, string|null, string|null, bool}>
     */
    public static function packageRoutePrivileges(): array
    {
        $old = OldRoutePrivileges::OLD_PRIVILEGES;

        $cases = [];
        foreach (self::routerForProvider() as $route) {
            if (! self::isPackageRoute($route->getActionName())) {
                continue;
            }
            // A project tool's own route checks the tool's area in its
            // controller, as MCP does (ApiPrivilegeMap), and a server tool's is
            // the single-user panel's owner's; EngineToolsTest covers both.
            if (str_starts_with((string) $route->getName(), ProjectToolRoutes::NAME_PREFIX)
                || str_starts_with((string) $route->getName(), ProjectToolRoutes::SERVER_NAME_PREFIX)) {
                continue;
            }

            // Every `privilege:` of the route, in order: a route needing two
            // (the Security page's writes) reads `a + b`.
            $privileges = [];
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'privilege:')) {
                    $privileges[] = substr($middleware, strlen('privilege:'));
                }
            }
            $privilege = $privileges === [] ? null : implode(' + ', $privileges);

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $key = $method.' '.$route->uri();
                // Service-level routes carry the privilege in the service, because
                // the route has no bound application;
                // test_service_level_writes_check_the_derived_application covers them.
                if (in_array($key, OldRoutePrivileges::SERVICE_LEVEL, true)) {
                    continue;
                }

                $oldKey = OldRoutePrivileges::V1_TO_OLD[$key] ?? null;
                $exists = $oldKey !== null && array_key_exists($oldKey, $old);

                $cases[$key] = [
                    $key,
                    $oldKey,
                    $exists,
                    $exists ? $old[$oldKey] : null,
                    $privilege,
                ];
            }
        }

        return $cases;
    }

    #[DataProvider('packageRoutePrivileges')]
    public function test_a_package_route_carries_the_old_panels_privilege(
        string $key,
        ?string $oldKey,
        bool $oldRouteExists,
        ?string $expected,
        ?string $privilege,
    ): void {
        // Routes the old panel never had carry the privilege listed with them.
        if (array_key_exists($key, OldRoutePrivileges::V1_ONLY)) {
            $this->assertNull($oldKey, "{$key} is in both V1_TO_OLD and V1_ONLY.");
            $this->assertSame(OldRoutePrivileges::V1_ONLY[$key], $privilege, "Wrong privilege on {$key}.");

            return;
        }

        $this->assertNotNull($oldKey, "{$key} is missing from the old→v1 path table.");

        // Old-panel bugs deliberately not copied.
        if (isset(OldRoutePrivileges::OLD_BUG_FIXES[$key])) {
            $this->assertSame(OldRoutePrivileges::OLD_BUG_FIXES[$key], $privilege, "Wrong privilege on {$key}.");

            return;
        }

        // Old routes declared in another old route file (the MCP transport,
        // packages/api/routes/mcp.php) carry the privilege listed with them.
        if (array_key_exists($key, OldRoutePrivileges::OLD_ROUTE_FILE_PRIVILEGES)) {
            $this->assertSame(OldRoutePrivileges::OLD_ROUTE_FILE_PRIVILEGES[$key], $privilege, "Wrong privilege on {$key}.");

            return;
        }

        $this->assertTrue($oldRouteExists, "{$oldKey} is not in packages/api/routes/api.php.");
        $this->assertSame($expected, $privilege, "Wrong privilege on {$key}.");
    }

    public function test_the_privilege_table_provider_covers_every_package_route(): void
    {
        $this->assertGreaterThan(100, count(self::packageRoutePrivileges()), 'Expected the generated check to cover every package route.');
    }

    // Execution: the middleware answers before the controller

    private function syncedApplication(): Application
    {
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> UserCollection
            'engine.example.com/api/projects/all*' => Http::response(['data' => [
                $this->engineProject(10, 'site1'),
            ]]),
        ]);

        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        return Application::query()->where('engine_username', 'site1')->firstOrFail();
    }

    public function test_denied_privileges_answer_403_before_the_engine_is_called(): void
    {
        $application = $this->syncedApplication();
        $this->denyAllPrivileges();
        $id = $application->id;

        // CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:80
        $this->putJson("/api/server-accounts/{$id}/domains/site1.example.com/php-version", ['php_version' => '8.2'])->assertForbidden();
        // CA: src/frontend/client-area/src/views/hosting/ftp/ftp.api.ts:52
        $this->postJson("/api/server-accounts/{$id}/ftp-accounts", ['user' => 'x', 'password' => 'y'])->assertForbidden();
        // CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:47
        $this->postJson("/api/server-accounts/{$id}/mysql/databases", ['name' => 'x'])->assertForbidden();
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76
        $this->putJson("/api/projects/{$id}/wordpress/plugins/akismet/activate")->assertForbidden();
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
        $this->postJson("/api/projects/{$id}/redeploy")->assertForbidden();
        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        $this->putJson("/api/projects/{$id}/change-domain/domain", ['domain' => 'site1.example.com'])->assertForbidden();
    }

    public function test_service_level_writes_check_the_derived_application(): void
    {
        $application = $this->syncedApplication();
        $service = VirtualService::ID;

        // POST /services/{id}/domains -> user-level service.create_instance.
        $this->denyPrivilege('service.create_instance');
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        $this->postJson("/api/services/{$service}/domains", ['domain' => 'new.example.com'])->assertForbidden();

        // Proxy-rule create derives the owner from upstream_host.
        $this->denyPrivilege('hosting.manage_proxy_routing');
        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
        $this->postJson("/api/services/{$service}/proxy-rules", [
            'transport' => 'http',
            'listen_port' => 8080,
            'server_name' => 'site1.example.com',
            'username' => 'site1',
            'upstream_host' => 'site1',
            'upstream_port' => 80,
        ])->assertForbidden();

        // Container actions check the privilege on the account's application.
        $this->denyPrivilege('hosting.manage_containers');
        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:100
        $this->postJson("/api/services/{$service}/containers/{$application->id}/action", ['action' => 'restart'])->assertForbidden();
        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:105
        $this->postJson("/api/services/{$service}/containers/{$application->id}/c1/action", ['action' => 'restart'])->assertForbidden();
    }

    /**
     * Exhaustive, one case per route carrying `privilege:` (per privilege when
     * it carries two): without *its own* privilege each route answers 403
     * before the controller. The provider reads the real router; deny-all
     * would hide a wrong privilege name.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function privilegedRoutes(): array
    {
        $cases = [];
        foreach (self::routerForProvider() as $route) {
            if (! self::isPackageRoute($route->getActionName())) {
                continue;
            }

            // Every `privilege:` of the route: a route needing two (the
            // Security page's writes) is refused without either, one case
            // each.
            $privileges = [];
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'privilege:')) {
                    $privileges[] = substr($middleware, strlen('privilege:'));
                }
            }

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                foreach ($privileges as $privilege) {
                    $suffix = count($privileges) > 1 ? ' ('.$privilege.')' : '';
                    $cases[$method.' /'.$route->uri().$suffix] = [$method, $route->uri(), $privilege];
                }
            }
        }

        return $cases;
    }

    /**
     * The Client Area routes the exhaustive guards cover: the controller's own
     * and every `client-area-legacy` route, so the privilege/403 coverage follows
     * a route into the legacy package.
     */
    private static function isPackageRoute(string $actionName): bool
    {
        return str_starts_with($actionName, 'PanelAlpha\\ClientArea')
            || str_starts_with($actionName, 'PanelAlpha\\ClientAreaLegacy');
    }

    /**
     * Boots the framework from a data provider and hands back the registered
     * routes. Data providers run while PHPUnit builds the suite, before it
     * installs its own error handler: booting the framework registers Laravel's
     * handler and would mark every later test as risky ("tested code removed
     * error handlers other than its own"). Flushing the framework
     * globals before returning keeps the handler stack clean, and the cache
     * keeps a second call (from a test body) from booting and flushing again.
     */
    private static function routerForProvider(): RouteCollection
    {
        if (self::$providerRoutes instanceof RouteCollection) {
            return self::$providerRoutes;
        }

        $app = (new static('route-provider'))->createApplication();
        self::$providerRoutes = $app->make('router')->getRoutes();

        HandleExceptions::flushState();

        return self::$providerRoutes;
    }

    public function test_the_privilege_provider_covers_every_privileged_route(): void
    {
        $this->assertGreaterThan(100, count(self::privilegedRoutes()), 'Expected every privileged route to be checked.');
    }

    #[DataProvider('privilegedRoutes')]
    public function test_a_privileged_route_answers_403_without_its_privilege(string $method, string $uriTemplate, string $privilege): void
    {
        $application = $this->syncedApplication();
        $user = User::query()->firstOrFail();
        // `a,b` lets either in: the route is refused only without both.
        $this->denyPrivilege(...explode(',', $privilege));

        $uri = strtr($uriTemplate, [
            '{application}' => (string) $application->id,
            '{resourceSegment}' => 'instances',
            '{period}' => 'last-month',
            '{type}' => 'visitors',
            '{service}' => '1',
            // An Engine deploy id (the route's constraint).
            '{logId}' => '20261014-101500-a1b2c3',
        ]);
        $uri = preg_replace('/\{[^}]+\}/', (string) $application->id, $uri);

        $this->assertSame(
            403,
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
            $this->actingAs($user)->json($method, '/'.$uri)->status(),
            "{$method} /{$uri} ({$privilege}) did not answer 403.",
        );
    }

    /**
     * Unlike the old panel, a view-only collaborator does not read the hosting
     * lists the Client Area does not show it; one privilege of a showing page is enough.
     */
    public function test_a_hosting_list_needs_a_privilege_of_a_page_that_shows_it(): void
    {
        $application = $this->syncedApplication();
        $user = User::query()->firstOrFail();
        $id = $application->id;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> DomainCollection
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:40 -> MysqlUserCollection
            'engine.example.com/api/projects/site1/mysql/users' => Http::response(['data' => []]),
        ]);

        // The FTP page's Add dialog lists the domains without the Domains page.
        $this->denyPrivilege('hosting.manage_domains', 'hosting.manage_containers');
        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
        $this->actingAs($user)->getJson("/api/server-accounts/{$id}/domains")->assertOk();
        // The Databases page opens with phpMyAdmin SSO alone (denials add up).
        $this->denyPrivilege('hosting.manage_mysql');
        // CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:18
        $this->actingAs($user)->getJson("/api/server-accounts/{$id}/mysql/users")->assertOk();

        $this->denyAllPrivileges();
        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
        $this->actingAs($user)->getJson("/api/server-accounts/{$id}/domains")->assertForbidden();
        // CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:18
        $this->actingAs($user)->getJson("/api/server-accounts/{$id}/mysql/users")->assertForbidden();
    }
}
