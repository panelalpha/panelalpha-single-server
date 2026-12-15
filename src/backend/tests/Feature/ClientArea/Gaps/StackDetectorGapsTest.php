<?php

namespace Tests\Feature\ClientArea\Gaps;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\StackDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * StackDetector: the label, version and primary image the project page shows
 * for a container project, from the Engine container list.
 */
class StackDetectorGapsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(): Application
    {
        return $this->syncedApplication(User::factory()->create(), 'site1', ['details' => ['template' => 'dind']]);
    }

    /**
     * The containers the Engine lists, each a documented Container with only
     * the fields the test cares about set.
     *
     * @param  list<array<string, mixed>>  $containers
     * @return array<string, mixed>
     */
    private function detect(array $containers): array
    {
        $application = $this->application();
        $rows = array_map(static fn (array $container): array => $container + [
            'name' => '', 'service' => '', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => '', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0,
        ], $containers);

        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => $rows])]);

        return app(StackDetector::class)->detect($application);
    }

    public function test_a_row_without_a_name_and_an_image_is_ignored_and_no_rows_fall_back_to_the_repo_label(): void
    {
        $stack = $this->detect([['status' => 'running']]);

        $this->assertSame('repo_infer', $stack['source']);
        $this->assertSame([], $stack['services']);
    }

    public function test_the_primary_image_skips_the_database_service(): void
    {
        $stack = $this->detect([
            ['service' => 'db', 'image' => 'mariadb:11'],
            ['service' => 'web', 'image' => 'ghcr.io/acme/shop:2.4'],
        ]);

        $this->assertSame('ghcr.io/acme/shop:2.4', $stack['primary_image']);
        $this->assertSame('2.4', $stack['version']);
        $this->assertSame('shop 2.4', $stack['label']);
        $this->assertSame([
            ['name' => 'db', 'image' => 'mariadb:11', 'state' => 'running'],
            ['name' => 'web', 'image' => 'ghcr.io/acme/shop:2.4', 'state' => 'running'],
        ], $stack['services']);
    }

    public function test_a_service_with_a_database_image_is_internal_whatever_its_name(): void
    {
        $stack = $this->detect([
            ['service' => 'store', 'image' => 'postgres:16'],
            ['service' => 'app', 'image' => 'acme/api:1.0'],
        ]);

        $this->assertSame('acme/api:1.0', $stack['primary_image']);
    }

    public function test_when_every_service_is_internal_the_first_image_is_the_primary_one(): void
    {
        $stack = $this->detect([
            ['service' => 'db', 'image' => 'postgres:16'],
            ['service' => 'cache', 'image' => 'redis:7'],
        ]);

        $this->assertSame('postgres:16', $stack['primary_image']);
    }

    public function test_services_without_an_image_have_no_primary_image(): void
    {
        $stack = $this->detect([['service' => 'web']]);

        $this->assertNull($stack['primary_image']);
        $this->assertNull($stack['version']);
    }

    public function test_a_row_without_a_service_takes_the_container_name(): void
    {
        $stack = $this->detect([['name' => 'site1-web-1', 'image' => 'acme/shop:1.0', 'status' => 'exited']]);

        $this->assertSame(['name' => 'site1-web-1', 'image' => 'acme/shop:1.0', 'state' => 'exited'], $stack['services'][0]);
    }

    public function test_a_row_without_a_name_takes_the_image_name_as_its_service_name(): void
    {
        $stack = $this->detect([['image' => 'ghcr.io/acme/shop']]);

        $this->assertSame('shop', $stack['services'][0]['name']);
    }

    public function test_an_image_without_a_tag_has_no_version(): void
    {
        $stack = $this->detect([['service' => 'web', 'image' => 'acme/shop']]);

        $this->assertNull($stack['version']);
        $this->assertSame('shop', $stack['label']);
    }

    /**
     * @return array<string, array{string, ?string, string}>
     */
    public static function tagProvider(): array
    {
        return [
            'a distribution only' => ['nginx:alpine', null, 'Nginx'],
            'a version and a variant' => ['node:22-bookworm-slim', '22', 'Node.js 22'],
            'a dotted version and a variant' => ['nginx:1.27-alpine', '1.27', 'Nginx 1.27'],
            'a v prefix' => ['ghcr.io/acme/shop:v2.4.1', '2.4.1', 'shop 2.4.1'],
            'a channel' => ['acme/shop:stable', null, 'shop'],
        ];
    }

    #[DataProvider('tagProvider')]
    public function test_only_a_tag_that_names_a_version_is_the_version(string $image, ?string $version, string $label): void
    {
        $stack = $this->detect([['service' => 'web', 'image' => $image]]);

        $this->assertSame($version, $stack['version']);
        $this->assertSame($label, $stack['label']);
    }

    public function test_an_older_engines_compose_rows_are_read(): void
    {
        $application = $this->application();

        // Engine: core/app/System/Project/Dind/ContainerOperations.php:58 -> getContainers, `docker compose ps --format json` rows (the containers list before 2.5.0)
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['Name' => 'site1-db-1', 'Service' => 'db', 'Image' => 'mariadb:11', 'State' => 'running', 'Status' => 'Up 2 hours'],
            ['Name' => 'site1-web-1', 'Service' => 'web', 'Image' => 'ghcr.io/acme/shop:2.4', 'State' => 'exited', 'Status' => 'Exited (0) 1 minute ago'],
        ]])]);

        $stack = app(StackDetector::class)->detect($application);

        $this->assertSame('shop 2.4', $stack['label']);
        $this->assertSame(['name' => 'web', 'image' => 'ghcr.io/acme/shop:2.4', 'state' => 'exited'], $stack['services'][1]);
    }

    /**
     * @return array<string, array{?string, ?string, ?string}>
     */
    public static function imageProvider(): array
    {
        return [
            'null' => [null, null, null],
            'empty' => ['', null, null],
            'plain' => ['nginx', 'nginx', null],
            'tag' => ['nginx:1.27', 'nginx', '1.27'],
            'latest' => ['nginx:latest', 'nginx', null],
            'registry and digest' => ['ghcr.io/acme/shop:2.0@sha256:abc', 'shop', '2.0'],
            'a trailing colon' => ['nginx:', 'nginx', null],
            'only a colon' => [':', null, null],
        ];
    }

    #[DataProvider('imageProvider')]
    public function test_image_name_and_tag_are_read_from_the_reference(?string $image, ?string $basename, ?string $tag): void
    {
        $this->assertSame($basename, StackDetector::imageBasename($image));
        $this->assertSame($tag, StackDetector::imageTag($image));
    }
}
