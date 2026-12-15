<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\ContainersApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Support\ContainerRow;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The containers list in the shape the Engine 2.5.0 `Container` schema
 * documents, whichever Engine answered it: 2.5.0 answers that shape, an older
 * Engine compose's `ps --format json` rows, read into it.
 */
final class ContainersApiListTest extends TestCase
{
    use EngineFixtures;

    /**
     * @return list<array<string, mixed>>
     */
    private function list(): array
    {
        $engine = new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token'));

        return (new ContainersApi($engine))->list(new EngineProject(EngineConnection::DEFAULT_ID, 'site1'));
    }

    public function test_the_documented_rows_are_kept_as_the_engine_answers_them(): void
    {
        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index; core/app/Http/Resources/ContainerResource.php:23 (the documented Container)
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 5 hours (healthy)', 'health' => 'healthy', 'image' => 'ghcr.io/acme/app:1.2', 'created_at' => '2026-11-24T07:31:56Z', 'exit_code' => 0],
            ['name' => 'site1-db-1', 'service' => 'db', 'status' => 'exited', 'status_text' => 'Exited (1) 2 minutes ago', 'health' => null, 'image' => 'mariadb:11', 'created_at' => null, 'exit_code' => 1],
        ]])]);

        $this->assertSame([
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 5 hours (healthy)', 'health' => 'healthy', 'image' => 'ghcr.io/acme/app:1.2', 'created_at' => '2026-11-24T07:31:56Z', 'exit_code' => 0],
            ['name' => 'site1-db-1', 'service' => 'db', 'status' => 'exited', 'status_text' => 'Exited (1) 2 minutes ago', 'health' => null, 'image' => 'mariadb:11', 'created_at' => null, 'exit_code' => 1],
        ], $this->list());
    }

    public function test_an_older_engines_compose_rows_are_read_into_the_documented_shape(): void
    {
        // Engine: core/app/System/Project/Dind/ContainerOperations.php:58 -> getContainers, `docker compose ps --format json` rows (the containers list before 2.5.0)
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['Name' => 'site1-app-1', 'Service' => 'app', 'State' => 'running', 'Status' => 'Up 5 hours (healthy)', 'Health' => 'healthy', 'Image' => 'ghcr.io/acme/app:1.2', 'CreatedAt' => '2026-11-24 07:31:56 +0000 UTC', 'ExitCode' => 0, 'Ports' => '80/tcp', 'Labels' => 'a=b'],
            ['Name' => 'site1-db-1', 'Service' => 'db', 'State' => 'exited', 'Status' => 'Exited (137) 3 minutes ago', 'Health' => '', 'Image' => 'mariadb:11', 'CreatedAt' => 'not a time', 'ExitCode' => 137],
        ]])]);

        $this->assertSame([
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 5 hours (healthy)', 'health' => 'healthy', 'image' => 'ghcr.io/acme/app:1.2', 'created_at' => '2026-11-24T07:31:56Z', 'exit_code' => 0],
            ['name' => 'site1-db-1', 'service' => 'db', 'status' => 'exited', 'status_text' => 'Exited (137) 3 minutes ago', 'health' => null, 'image' => 'mariadb:11', 'created_at' => null, 'exit_code' => 137],
        ], $this->list());
    }

    public function test_a_row_missing_fields_reads_them_as_empty(): void
    {
        $empty = ['name' => '', 'service' => '', 'status' => '', 'status_text' => '', 'health' => null, 'image' => '', 'created_at' => null, 'exit_code' => 0];

        $this->assertSame($empty, ContainerRow::of([]));
        $this->assertSame(array_merge($empty, ['service' => 'web']), ContainerRow::of(['service' => 'web', 'health' => '', 'created_at' => '']));
        $this->assertSame(array_merge($empty, ['name' => 'x', 'service' => 'web', 'status' => 'running']), ContainerRow::of(['Name' => 'x', 'Service' => 'web', 'State' => 'running']));
    }

    public function test_a_compose_row_with_publishers_gets_its_ports_in_the_engines_order(): void
    {
        // Engine: core/app/Lib/Deploy/Compose/ComposePsRow.php:79-97 -> publishers (one entry per binding, `PublishedPort` 0 for a port bound to nothing), listed in the row at :58
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['Name' => 'site1-app-1', 'Service' => 'app', 'State' => 'running', 'Status' => 'Up 5 hours', 'Health' => '', 'Image' => 'nginx', 'CreatedAt' => '2026-11-24 07:31:56 +0000 UTC', 'ExitCode' => 0, 'Publishers' => [
                ['URL' => TestNetwork::ANY, 'TargetPort' => 80, 'PublishedPort' => 8080, 'Protocol' => 'tcp'],
                ['URL' => '::', 'TargetPort' => 80, 'PublishedPort' => 8080, 'Protocol' => 'tcp'],
                ['URL' => '', 'TargetPort' => 9000, 'PublishedPort' => 0, 'Protocol' => 'tcp'],
                'not an object',
                ['TargetPort' => 53],
            ]],
        ]])]);

        $this->assertSame([
            ['target_port' => 80, 'published_port' => 8080, 'protocol' => 'tcp', 'host_ip' => TestNetwork::ANY],
            ['target_port' => 80, 'published_port' => 8080, 'protocol' => 'tcp', 'host_ip' => '::'],
            ['target_port' => 9000, 'published_port' => 0, 'protocol' => 'tcp', 'host_ip' => null],
            ['target_port' => 53, 'published_port' => 0, 'protocol' => 'tcp', 'host_ip' => null],
        ], $this->list()[0]['ports'] ?? []);
    }

    public function test_a_documented_row_keeps_the_ports_the_engine_answers(): void
    {
        // Engine: core/app/Http/Resources/ContainerResource.php:32 -> ports (2.5.1: one entry per binding, `published_port` 0 for a port bound to nothing)
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up', 'health' => null, 'image' => 'nginx', 'created_at' => null, 'exit_code' => 0, 'ports' => [
                ['target_port' => 1337, 'published_port' => 3000, 'protocol' => 'tcp', 'host_ip' => TestNetwork::ANY],
                ['target_port' => 9000, 'published_port' => 0, 'protocol' => 'udp', 'host_ip' => null],
            ]],
            ['name' => 'site1-db-1', 'service' => 'db', 'status' => 'running', 'status_text' => 'Up', 'health' => null, 'image' => 'mariadb', 'created_at' => null, 'exit_code' => 0, 'ports' => []],
        ]])]);

        $rows = $this->list();

        $this->assertSame([
            ['target_port' => 1337, 'published_port' => 3000, 'protocol' => 'tcp', 'host_ip' => TestNetwork::ANY],
            ['target_port' => 9000, 'published_port' => 0, 'protocol' => 'udp', 'host_ip' => null],
        ], $rows[0]['ports'] ?? 'missing');
        $this->assertSame([], $rows[1]['ports'] ?? 'missing');
    }

    public function test_publishers_that_is_an_empty_list_gives_no_ports_but_a_missing_one_gives_no_key(): void
    {
        // Engine: core/app/Lib/Deploy/Compose/ComposePsRow.php:79-97 -> publishers (`[]` for a container with no ports); the 2.5.0 row has no ports
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['Name' => 'site1-db-1', 'Service' => 'db', 'State' => 'running', 'Status' => 'Up', 'Image' => 'mariadb', 'Publishers' => []],
            ['Name' => 'site1-app-1', 'Service' => 'app', 'State' => 'running', 'Status' => 'Up', 'Image' => 'nginx'],
            ['name' => 'site1-web-1', 'service' => 'web', 'status' => 'running', 'status_text' => 'Up', 'health' => null, 'image' => 'nginx', 'created_at' => null, 'exit_code' => 0],
        ]])]);

        $rows = $this->list();

        $this->assertSame([], $rows[0]['ports'] ?? 'missing');
        $this->assertArrayNotHasKey('ports', $rows[1]);
        $this->assertArrayNotHasKey('ports', $rows[2]);
    }

    public function test_publishers_null_is_none_and_a_publishers_that_is_no_list_is_unknown(): void
    {
        // Defensive (not an Engine shape): the 2.4.0 Engine always sends a list; compose's own `ps --format json` prints null for a container without ports
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['Name' => 'site1-db-1', 'Service' => 'db', 'State' => 'running', 'Status' => 'Up', 'Image' => 'mariadb', 'Publishers' => null],
            ['Name' => 'site1-app-1', 'Service' => 'app', 'State' => 'running', 'Status' => 'Up', 'Image' => 'nginx', 'Publishers' => 'none'],
        ]])]);

        $rows = $this->list();

        $this->assertSame([], $rows[0]['ports'] ?? 'missing');
        $this->assertArrayNotHasKey('ports', $rows[1]);
    }
}
