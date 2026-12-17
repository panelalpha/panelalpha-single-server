<?php

namespace Tests\Feature\ClientArea\UserApi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PanelAlpha\ClientArea\UserApi\UserApiDocument;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use Tests\TestCase;

/**
 * The REST reference (`GET /api/user-api/openapi.json`) describes the
 * requests the routes take: the acknowledgements a
 * delete requires, a placeholder's constraint (an id, a list of values),
 * and a body the tool reshapes as the route itself takes it.
 */
final class UserApiDocumentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return (array) json_decode(app(UserApiDocument::class)->json(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function operation(string $operationId): array
    {
        foreach ((array) $this->document()['paths'] as $path => $item) {
            foreach ((array) $item as $method => $operation) {
                if (($operation['operationId'] ?? null) === $operationId) {
                    return ['path' => $path, 'method' => $method, ...$operation];
                }
            }
        }

        $this->fail("No operation {$operationId}.");
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, array<string, mixed>>
     */
    private static function parameters(array $operation, string $in): array
    {
        $found = [];
        foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
            if ($parameter['in'] === $in) {
                $found[$parameter['name']] = $parameter;
            }
        }

        return $found;
    }

    public function test_an_operation_no_tool_runs_has_a_readable_title_not_its_route_name(): void
    {
        foreach ((array) $this->document()['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (! is_array($operation) || ! isset($operation['summary'], $operation['operationId'])) {
                    continue;
                }

                if (($operation['tags'] ?? []) === ['other']) {
                    $this->assertDoesNotMatchRegularExpression('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/', (string) $operation['summary'], (string) $operation['operationId']);
                }
            }
        }
    }

    public function test_a_delete_documents_the_acknowledgements_it_requires(): void
    {
        foreach (['mysql_database_delete' => ['confirm'], 'project_delete' => ['confirm']] as $operationId => $names) {
            $query = self::parameters($this->operation($operationId), 'query');

            $this->assertSame($names, array_keys($query), $operationId);
            foreach ($query as $parameter) {
                $this->assertTrue($parameter['required']);
                $this->assertSame(['type' => 'boolean', 'enum' => [true]], $parameter['schema']);
            }
        }
    }

    public function test_a_field_the_route_reads_from_the_query_is_a_query_parameter_on_a_delete(): void
    {
        // The route reads `?domain=` (DomainsController::removeSslCert), not a body field.
        $remove = $this->operation('ssl_cert_remove');

        $this->assertSame('delete', $remove['method']);
        $this->assertArrayNotHasKey('requestBody', $remove);
        $domain = self::parameters($remove, 'query')['domain'] ?? null;
        $this->assertNotNull($domain);
        $this->assertTrue($domain['required']);
        $this->assertSame('string', $domain['schema']['type']);
    }

    public function test_a_placeholder_follows_the_routes_constraint(): void
    {
        $visitors = self::parameters($this->operation('project_visitors_report'), 'path');
        $this->assertSame(['type' => 'integer'], $visitors['application']['schema']);
        $this->assertSame(['type' => 'string', 'enum' => ['last-week', 'last-month', 'last-year']], $visitors['period']['schema']);

        $metrics = self::parameters($this->operation('server_metrics'), 'path');
        $this->assertSame(['current', 'last-5-minutes', 'last-hour', 'last-12-hours'], $metrics['period']['schema']['enum']);

        // Every id the router takes as digits only (the e-mail domains' `{domain}` among them) is an integer.
        $routes = app(ClientAreaApiRoutes::class);
        $numeric = 0;
        foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
            if (! $route instanceof Route || ! $routes->offers($route)) {
                continue;
            }
            $path = '/'.substr($route->uri(), strlen('api/'));
            foreach ($route->wheres as $name => $constraint) {
                if ($constraint !== '[0-9]+' || ! str_contains($path, '{'.$name.'}')) {
                    continue;
                }
                foreach ((array) ($this->document()['paths'][$path] ?? []) as $operation) {
                    $this->assertSame(['type' => 'integer'], self::parameters($operation, 'path')[$name]['schema'], "{$path} {$name}");
                    $numeric++;
                }
            }
        }
        $this->assertGreaterThan(0, $numeric);
    }

    /**
     * `PUT /projects/{id}/wordpress/backups/{backup}/restore` answers 422 "Choose files or databases to restore." for
     * `{}`. The route keeps that refusal (parity: the old BackupController::restore), so the operation must say that one
     * of the two parts is required.
     */
    public function test_the_restore_operation_says_one_of_the_two_parts_is_required(): void
    {
        $restore = $this->operation('backup_restore');
        $body = $restore['requestBody']['content']['application/json']['schema'];

        // No single field is required, so there is no `required` (OpenAPI 3.0 takes no empty one) and the description carries the rule.
        $this->assertArrayNotHasKey('required', $body);
        $this->assertArrayHasKey('restoreDirectory', $body['properties']);
        $this->assertArrayHasKey('restoreDatabase', $body['properties']);
        $this->assertFalse($restore['requestBody']['required']);

        $description = $restore['description'];
        $this->assertStringContainsString('at least one of `restoreDirectory` and `restoreDatabase`', $description);
        $this->assertStringContainsString('Choose files or databases to restore.', $description);
        $this->assertStringContainsString('restoreDirectory', $body['properties']['restoreDatabase']['description']);
        $this->assertStringContainsString('restoreDatabase', $body['properties']['restoreDirectory']['description']);
    }

    /**
     * With `custom` the route (as the old AutomaticBackupController::update) takes a cron expression in
     * `cron_frequency` and refuses a word (daily, weekly, monthly) with 422, so the document must say so. The
     * keep-last count is not a field: it is the plan's or backup container's limit, and `rotation` reads null (1.x
     * had no such column either).
     */
    public function test_the_backup_schedule_operations_say_what_the_route_takes(): void
    {
        $set = $this->operation('backup_schedule_set');
        $body = $set['requestBody']['content']['application/json']['schema'];

        $cron = (string) $body['properties']['cron_frequency']['description'];
        $this->assertStringContainsString('cron expression in UTC', $cron);
        $this->assertStringNotContainsString('With `custom`: daily, weekly or monthly', $cron);
        $this->assertStringContainsString('send that word as `frequency`', $cron);
        $this->assertStringContainsString('The automatic backup frequency settings are invalid.', (string) $set['description']);
        $this->assertStringContainsString('automatic-backup limit', (string) $set['description']);
        $this->assertArrayNotHasKey('rotation', $body['properties']);

        $get = $this->operation('backup_schedule_get');
        $this->assertStringContainsString('`rotation` is always null', (string) $get['description']);
    }

    public function test_the_file_manager_documents_the_bodies_its_routes_take(): void
    {
        $delete = $this->operation('file_delete')['requestBody']['content']['application/json']['schema'];
        $this->assertSame(['items'], $delete['required']);
        $this->assertSame(['path'], $delete['properties']['items']['items']['required']);
        $this->assertSame(['local'], $delete['properties']['disk']['enum']);

        $write = $this->operation('file_write')['requestBody']['content'];
        $this->assertSame(['multipart/form-data'], array_keys($write));
        $this->assertSame('binary', $write['multipart/form-data']['schema']['properties']['file']['format']);
        $this->assertSame(['name', 'file'], $write['multipart/form-data']['schema']['required']);

        // A body taken as it is gains the optional `disk`.
        $mkdir = $this->operation('file_mkdir')['requestBody']['content']['application/json']['schema'];
        $this->assertArrayHasKey('disk', $mkdir['properties']);
        $this->assertNotContains('disk', $mkdir['required']);
        $this->assertArrayHasKey('disk', self::parameters($this->operation('file_list'), 'query'));
    }

    /**
     * `PUT /server-accounts/{id}/domains/{domain}/php-settings` takes the list of `{directive, value}`
     * rows as its whole body (`PhpSettingsRequest`: `*.directive`), not the tool's `{settings: [...]}`.
     */
    public function test_the_php_settings_operation_documents_the_row_list_the_route_takes(): void
    {
        $body = $this->operation('domain_php_directives_set')['requestBody'];
        $schema = $body['content']['application/json']['schema'];

        $this->assertTrue($body['required']);
        $this->assertSame('array', $schema['type']);
        $this->assertSame(['directive'], $schema['items']['required']);
        $this->assertSame(['directive', 'value'], array_keys($schema['items']['properties']));
        $this->assertArrayNotHasKey('properties', $schema);
    }

    /**
     * A controller argument typed `int`, a model
     * bound by its integer key, or a tool input typed `integer` makes the
     * placeholder an integer. Ids the Engine names by strings (a deploy, a
     * WordPress user "login or ID", an Engine upload) and the UUIDs of
     * notifications stay strings.
     */
    public function test_numeric_ids_are_integers_and_engine_names_stay_strings(): void
    {
        $types = [];
        foreach ((array) $this->document()['paths'] as $path => $item) {
            foreach ((array) $item as $operation) {
                foreach (self::parameters((array) $operation, 'path') as $name => $parameter) {
                    $types["{$path} {$name}"] = $parameter['schema']['type'] ?? null;
                }
            }
        }

        $numeric = array_filter($types, static fn (string $key): bool => preg_match('/ (item|zone|record|account|forwarder|invoice)$/', $key) === 1
            || preg_match('#^/projects/\{application\}/(backups|tasks)/\{id\}[^ ]* id$#', $key) === 1, ARRAY_FILTER_USE_KEY);
        $this->assertNotEmpty($numeric);
        $this->assertSame([], array_keys(array_filter($numeric, static fn (?string $type): bool => $type !== 'integer')));

        $this->assertSame('string', $types['/notifications/{id} id']);
        $this->assertSame('string', $types['/projects/{application}/deploys/{deploy}/log deploy']);
        $this->assertSame('string', $types['/projects/{application}/wordpress/users/{userId} userId']);
    }

    public function test_the_ssl_eligibility_check_documents_the_domain_it_requires(): void
    {
        // The route reads `?domain=` (DomainsController::sslEligibility) and answers 422 without it; no tool runs it.
        $eligibility = $this->operation('client-area.hosting.ssl.eligibility');

        $this->assertSame('get', $eligibility['method']);
        $this->assertArrayNotHasKey('requestBody', $eligibility);
        $domain = self::parameters($eligibility, 'query')['domain'] ?? null;
        $this->assertNotNull($domain);
        $this->assertTrue($domain['required']);
        $this->assertSame('string', $domain['schema']['type']);
    }

    public function test_the_profile_names_take_the_length_the_route_takes(): void
    {
        // The route's rule: App\Http\Requests\Account\ProfileUpdateRequest (`max:255`).
        $body = $this->operation('account_update')['requestBody']['content']['application/json']['schema'];

        $this->assertSame(255, $body['properties']['first_name']['maxLength']);
        $this->assertSame(255, $body['properties']['last_name']['maxLength']);
    }
}
