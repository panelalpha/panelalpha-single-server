<?php

namespace Tests\Feature\ClientArea\UserApi;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ApiKeys\Operation;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Console\OpenApiExportCommand;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use PanelAlpha\ClientArea\UserApi\UserApiDocument;

/**
 * The REST API's OpenAPI export for the website (`api:openapi`), in every
 * edition's suite: for each plan the edition exports, a valid OpenAPI 3.0
 * document of exactly the routes the panel offers to keys, without a caller
 * or an Engine, the same bytes every time.
 */
trait UserApiOpenApiExportChecks
{
    /**
     * The plans this edition's image exports.
     *
     * @return list<string>
     */
    abstract protected static function exportedPlans(): array;

    public function test_each_plan_is_a_valid_openapi_document_of_exactly_the_routes_offered_to_keys(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        foreach (static::exportedPlans() as $plan) {
            $document = $this->exported($plan);

            $this->assertSame([], self::openApiProblems($document), $plan);
            $this->assertSame(self::offeredOperations($plan), self::operations($document), $plan);
            $this->assertSame('{panel}/api', $document['servers'][0]['url']);
            $this->assertSame(UserApiDocument::EXPORT_SERVER, $document['servers'][0]['variables']['panel']['default']);
            $this->assertSame([UserApiDocument::TITLE, UserApiDocument::VERSION], [$document['info']['title'], $document['info']['version']]);
        }
        Http::assertNothingSent();
    }

    public function test_the_export_is_the_same_bytes_every_time_and_on_the_standard_output(): void
    {
        $plan = static::exportedPlans()[0];
        $first = $this->exportedJson($plan);

        $this->assertSame($first, $this->exportedJson($plan));
        $this->assertSame(0, Artisan::call(OpenApiExportCommand::NAME, ['--plan' => $plan]));
        $this->assertSame($first, Artisan::output());
    }

    public function test_an_unknown_plan_is_refused(): void
    {
        $file = $this->exportFile();

        $this->assertSame(1, Artisan::call(OpenApiExportCommand::NAME, ['--plan' => 'single-server-gold', '--output' => $file]));
        $this->assertStringContainsString('Unknown plan single-server-gold', Artisan::output());
        $this->assertFileDoesNotExist($file);
    }

    /**
     * @return array<string, mixed>
     */
    private function exported(string $plan): array
    {
        return (array) json_decode($this->exportedJson($plan), true, flags: JSON_THROW_ON_ERROR);
    }

    private function exportedJson(string $plan): string
    {
        $file = $this->exportFile();
        $this->assertSame(0, Artisan::call(OpenApiExportCommand::NAME, ['--plan' => $plan, '--output' => $file]), Artisan::output());
        $json = (string) file_get_contents($file);
        unlink($file);

        return $json;
    }

    private function exportFile(): string
    {
        $file = sys_get_temp_dir().'/openapi-'.bin2hex(random_bytes(6)).'.json';
        $this->beforeApplicationDestroyed(static fn () => @unlink($file));

        return $file;
    }

    /**
     * Every `METHOD /path` of the document, sorted.
     *
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private static function operations(array $document): array
    {
        $operations = [];
        foreach ((array) $document['paths'] as $path => $item) {
            foreach (array_keys((array) $item) as $method) {
                $operations[] = strtoupper((string) $method).' '.$path;
            }
        }
        sort($operations, SORT_STRING);

        return $operations;
    }

    /**
     * What the router offers to keys on the plan, read off the routes
     * themselves: every route `ClientAreaApiRoutes::offers()`, except the
     * API's own description, and the Reseller Area only on a plan with
     * resellers.
     *
     * @return list<string>
     */
    private static function offeredOperations(string $plan): array
    {
        $routes = app(ClientAreaApiRoutes::class);
        $operations = [];
        foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
            if (! $route instanceof Route || ! $routes->offers($route) || in_array($route->getName(), ClientAreaApiRoutes::DESCRIPTION, true)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $operation = Operation::of($route, $method);
                if (str_contains($operation, ' '.ClientAreaApiRoutes::RESELLER_PATHS) && ! PlanFeature::offers($plan, PlanFeature::MULTI_SERVER)) {
                    continue;
                }
                $operations[$operation] = true;
            }
        }
        $operations = array_keys($operations);
        sort($operations, SORT_STRING);

        return $operations;
    }

    /**
     * What makes the document invalid OpenAPI 3.0 for a reader: the required
     * objects, a server variable for each placeholder of its URL, operations
     * with answers and unique ids, each path placeholder declared once as a
     * required path parameter (and no other), known parameter locations, a
     * request body with content, every `$ref` and security scheme found, and
     * 3.0 schemas ({@see walk()}).
     *
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private static function openApiProblems(array $document): array
    {
        $problems = [];
        if (preg_match('/^3\.0\.\d+$/', (string) ($document['openapi'] ?? '')) !== 1) {
            $problems[] = 'openapi: not 3.0.x';
        }
        if (! is_string($document['info']['title'] ?? null) || ! is_string($document['info']['version'] ?? null)) {
            $problems[] = 'info: title and version are required';
        }
        foreach ((array) ($document['servers'] ?? []) as $i => $server) {
            preg_match_all('/\{([^}]+)\}/', (string) ($server['url'] ?? ''), $variables);
            foreach ($variables[1] as $variable) {
                if (! is_string($server['variables'][$variable]['default'] ?? null)) {
                    $problems[] = "servers.{$i}: no default for {{$variable}}";
                }
            }
        }
        $schemes = array_keys((array) ($document['components']['securitySchemes'] ?? []));
        foreach ((array) ($document['security'] ?? []) as $requirement) {
            foreach (array_keys((array) $requirement) as $scheme) {
                if (! in_array($scheme, $schemes, true)) {
                    $problems[] = "security: unknown scheme {$scheme}";
                }
            }
        }
        if (! is_array($document['paths'] ?? null) || $document['paths'] === []) {
            $problems[] = 'paths: none';
        }

        $ids = [];
        foreach ((array) ($document['paths'] ?? []) as $path => $item) {
            if (! str_starts_with((string) $path, '/')) {
                $problems[] = "{$path}: a path starts with /";
            }
            preg_match_all('/\{([^}]+)\}/', (string) $path, $placeholders);
            foreach ((array) $item as $method => $operation) {
                $where = "{$method} {$path}";
                if (! in_array($method, ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'], true)) {
                    $problems[] = "{$where}: not a method";

                    continue;
                }
                $id = $operation['operationId'] ?? null;
                if (! is_string($id) || $id === '' || isset($ids[$id])) {
                    $problems[] = "{$where}: operationId missing or used by ".($ids[$id] ?? '?');
                }
                $ids[(string) $id] = $where;
                if (! is_array($operation['responses'] ?? null) || $operation['responses'] === []) {
                    $problems[] = "{$where}: no responses";
                }
                foreach ((array) ($operation['responses'] ?? []) as $status => $response) {
                    if (preg_match('/^([1-5](\d\d|XX)|default)$/', (string) $status) !== 1 || (! isset($response['description']) && ! isset($response['$ref']))) {
                        $problems[] = "{$where}: response {$status}";
                    }
                }
                $declared = [];
                foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                    $key = ($parameter['in'] ?? '').' '.($parameter['name'] ?? '');
                    if (! in_array($parameter['in'] ?? null, ['path', 'query', 'header', 'cookie'], true) || ! is_string($parameter['name'] ?? null) || ! isset($parameter['schema']) || isset($declared[$key])) {
                        $problems[] = "{$where}: parameter {$key}";
                    }
                    $declared[$key] = true;
                    if (($parameter['in'] ?? null) === 'path' && (($parameter['required'] ?? false) !== true || ! in_array($parameter['name'], $placeholders[1], true))) {
                        $problems[] = "{$where}: path parameter {$parameter['name']}";
                    }
                }
                foreach ($placeholders[1] as $placeholder) {
                    if (! isset($declared['path '.$placeholder])) {
                        $problems[] = "{$where}: {{$placeholder}} undeclared";
                    }
                }
                if (isset($operation['requestBody']) && ((array) ($operation['requestBody']['content'] ?? [])) === []) {
                    $problems[] = "{$where}: request body without content";
                }
            }
        }

        self::walk($document, '', $document, $problems);

        return $problems;
    }

    /**
     * Every `$ref` found, and no schema in the JSON Schema of OpenAPI 3.1: a
     * list of types (3.0 has one type and `nullable`) or an empty `required`.
     *
     * @param  array<string, mixed>  $document
     * @param  list<string>  $problems
     */
    private static function walk(mixed $node, string $at, array $document, array &$problems): void
    {
        if (! is_array($node)) {
            return;
        }
        // Under `properties` and `paths` the keys are names, not keywords.
        $named = str_ends_with($at, '/properties') || $at === '/paths';
        foreach ($node as $key => $value) {
            if (! $named && $key === '$ref') {
                $target = $document;
                foreach (explode('/', substr((string) $value, 2)) as $segment) {
                    $target = is_array($target) && str_starts_with((string) $value, '#/') ? ($target[$segment] ?? null) : null;
                }
                if ($target === null) {
                    $problems[] = "{$at}: \$ref {$value} not found";
                }
            }
            if (! $named && $key === 'type' && is_array($value)) {
                $problems[] = "{$at}: a list of types";
            }
            if (! $named && $key === 'required' && $value === []) {
                $problems[] = "{$at}: an empty required";
            }
            self::walk($value, "{$at}/{$key}", $document, $problems);
        }
    }
}
