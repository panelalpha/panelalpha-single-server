<?php

namespace Tests\Feature\ClientArea\UserApi;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * Everything a user can do in the Client Area is an MCP tool: every route
 * behind the Client Area sign-in (`auth`, the default guard; never the
 * Admin Area's `auth:admin`) is one tool's {@see RouteTool::ROUTE}, a route
 * a package excludes with its reason ({@see McpToolCatalogue::exclude()}),
 * or one of the edition's lists: a host route that is never a tool, or one
 * still pending. A new route fails until it is one of those; a listed route
 * that is gone fails too, so the pending list only shrinks.
 *
 * A route is its name, or `uri:<uri>` when it has none.
 */
trait McpRouteCoverage
{
    /**
     * @param  array<string, string>  $excluded  route => why it is never a tool
     * @param  array<string, string>  $pending  route => its area
     */
    private function assertEveryClientAreaRouteIsATool(array $excluded, array $pending): void
    {
        $catalogue = app(McpToolCatalogue::class);
        $routes = self::clientAreaRoutes();

        $covered = $catalogue->routes();
        $reasons = [...$catalogue->excludedRoutes(), ...$excluded];
        $unclassified = array_values(array_diff(array_keys($routes), $covered, array_keys($reasons), array_keys($pending)));
        $this->assertSame([], $unclassified, "A signed-in Client Area route is no MCP tool and has no reason or pending entry:\n"
            .implode("\n", array_map(static fn (string $route): string => "        '{$route}' => '<area>',", $unclassified)));

        $gone = array_values(array_diff([...$covered, ...array_keys($excluded), ...array_keys($pending)], array_keys($routes)));
        $this->assertSame([], $gone, 'A tool or a list names a route that is not a signed-in Client Area route here.');

        $twice = array_values(array_intersect($covered, [...array_keys($reasons), ...array_keys($pending)]));
        $this->assertSame([], $twice, 'A route a tool runs is still excluded or pending.');

        foreach ($catalogue->classes() as $class) {
            if (! is_subclass_of($class, RouteTool::class)) {
                continue;
            }
            $route = $routes[$class::ROUTE] ?? null;
            $this->assertInstanceOf(Route::class, $route, $class::NAME);
            $this->assertContains($class::METHOD, $route->methods(), $class::NAME.' calls '.$class::ROUTE.' with a method it does not take.');
            if ($class::SCOPE === McpTool::PROJECT) {
                $this->assertNotSame([], array_intersect([$class::PROJECT_PARAMETER, ...array_keys($class::FROM_PROJECT)], $route->parameterNames()), $class::NAME.' is a project tool on a route without the project.');
            }

            $schema = $class::definition()['inputSchema'];
            $declared = array_keys((array) ($schema['properties'] ?? []));
            foreach (array_diff($route->parameterNames(), [$class::PROJECT_PARAMETER, ...array_keys($class::FROM_PROJECT), ...array_keys($class::DEFAULTS)]) as $parameter) {
                $argument = $class::PARAMETERS[$parameter] ?? $parameter;
                $this->assertContains($argument, $schema['required'] ?? [], $class::NAME.' must require `'.$argument.'` for the route\'s {'.$parameter.'}.');
            }
            foreach ($class::FIELDS as $argument) {
                $this->assertContains($argument, $declared, $class::NAME.' maps a field from an argument it does not declare.');
            }
            foreach ($class::QUERY as $field) {
                $this->assertContains($class::FIELDS[$field] ?? $field, $declared, $class::NAME.' sends a query field it does not declare.');
            }
        }
    }

    /**
     * @return array<string, Route>
     */
    private static function clientAreaRoutes(): array
    {
        $router = app(Router::class);
        $routes = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (in_array(Authenticate::class, $router->gatherRouteMiddleware($route), true)) {
                $routes[$route->getName() ?? 'uri:'.$route->uri()] = $route;
            }
        }

        return $routes;
    }
}
