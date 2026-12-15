<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Engine-client's `WordPressApi::enableItemAutoUpdates()` turns auto-updates
 * on for installed plugins or themes by slug, every other item keeping its own.
 *
 * Engine (develop-2-4-1): an Engine that lists `wp_auto_update_items`
 * (core/app/Lib/Host/ApiFeatures.php:21) takes `PUT /projects/{u}/wp/auto-update
 * {plugin_items|theme_items: {<slug>: on|off}}` (core/routes/api.php:426 ->
 * `WpAutoUpdateController::update`, at most 100 slugs a map); an older one
 * gets one `POST wp/command` per slug (core/routes/api.php:362).
 */
final class WordPressItemAutoUpdateApiTest extends TestCase
{
    use EngineFixtures;

    private function client(): EngineClient
    {
        return new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token'));
    }

    /**
     * @param  list<string>  $features
     */
    private function api(array $features, ?string $path = null): WordPressApi
    {
        EngineFeatures::remember($this->client(), ['features' => $features]);

        return new WordPressApi($this->client(), $path);
    }

    /**
     * @return list<Request>
     */
    private function sent(string $method, string $endpoint): array
    {
        return Http::recorded()
            ->map(static fn (array $pair): Request => $pair[0])
            ->filter(static fn (Request $r): bool => $r->method() === $method
                && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/projects/site1/'.$endpoint))
            ->values()
            ->all();
    }

    public function test_an_engine_with_item_auto_updates_gets_every_slug_in_one_put(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:156 -> AutoUpdate::set, the fields written (AutoUpdate.php:93), in {data} (WordPressController.php:35)
            'engine.example.com/api/projects/site1/wp/auto-update*' => Http::response(['data' => ['plugin_items' => ['akismet' => 'on', 'hello-dolly' => 'on']]]),
        ]);

        $this->api([EngineFeatures::PROJECT_SOURCE, EngineFeatures::WP_AUTO_UPDATE_ITEMS], 'public_html/blog')
            ->enableItemAutoUpdates(new EngineProject(1, 'site1'), 'plugin', ['akismet', 'hello-dolly', 'akismet']);

        $puts = $this->sent('PUT', 'wp/auto-update');
        $this->assertCount(1, $puts);
        $this->assertSame(['plugin_items' => ['akismet' => 'on', 'hello-dolly' => 'on']], $puts[0]->data());
        $this->assertStringContainsString('path=public_html%2Fblog', $puts[0]->url());
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/wp/command'));
    }

    public function test_a_theme_goes_in_theme_items(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:156 -> AutoUpdate::set, the fields written (AutoUpdate.php:93), in {data} (WordPressController.php:35)
            'engine.example.com/api/projects/site1/wp/auto-update*' => Http::response(['data' => ['theme_items' => ['astra' => 'on']]]),
        ]);

        $this->api([EngineFeatures::WP_AUTO_UPDATE_ITEMS])->enableItemAutoUpdate(new EngineProject(1, 'site1'), 'theme', 'astra');

        $puts = $this->sent('PUT', 'wp/auto-update');
        $this->assertCount(1, $puts);
        $this->assertSame(['theme_items' => ['astra' => 'on']], $puts[0]->data());
    }

    public function test_more_slugs_than_one_map_takes_are_split(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:156 -> AutoUpdate::set, the fields written (AutoUpdate.php:93), in {data} (WordPressController.php:35)
            'engine.example.com/api/projects/site1/wp/auto-update*' => Http::response(['data' => ['plugin_items' => []]]),
        ]);
        $slugs = array_map(static fn (int $i): string => 'plugin-'.$i, range(1, 101));

        $this->api([EngineFeatures::WP_AUTO_UPDATE_ITEMS])->enableItemAutoUpdates(new EngineProject(1, 'site1'), 'plugin', $slugs);

        // Engine: core/app/Http/Requests/Wp/WpAutoUpdateSetRequest.php:23 (MAX_ITEMS = 100)
        $puts = $this->sent('PUT', 'wp/auto-update');
        $this->assertCount(2, $puts);
        $this->assertCount(100, $puts[0]->data()['plugin_items']);
        $this->assertSame(['plugin-101' => 'on'], $puts[1]->data()['plugin_items']);
    }

    public function test_digit_only_slugs_echoed_as_a_list_are_a_success(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:156 -> AutoUpdate::set; a map of digit-only keys from 0 encodes as a JSON list
            'engine.example.com/api/projects/site1/wp/auto-update*' => Http::response(['data' => ['plugin_items' => ['on', 'on']]]),
        ]);

        $this->api([EngineFeatures::WP_AUTO_UPDATE_ITEMS])->enableItemAutoUpdates(new EngineProject(1, 'site1'), 'plugin', ['0', '1']);

        $this->assertCount(1, $this->sent('PUT', 'wp/auto-update'));
    }

    public function test_a_slug_that_is_not_installed_is_the_engines_422(): void
    {
        Http::fake([
            // Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:229 refuseMissingItems -> ProblemException::of (ProblemException.php:42), nothing written
            'engine.example.com/api/projects/site1/wp/auto-update*' => Http::response([
                'message' => "No plugin 'akismet' is installed.",
                'errors' => ['plugin_items.akismet' => ["No plugin 'akismet' is installed."]],
                'problems' => [['field' => 'plugin_items.akismet', 'code' => 'plugin_not_installed', 'message' => "No plugin 'akismet' is installed."]],
            ], 422),
        ]);

        try {
            $this->api([EngineFeatures::WP_AUTO_UPDATE_ITEMS])->enableItemAutoUpdate(new EngineProject(1, 'site1'), 'plugin', 'akismet');
            $this->fail('A 422 was taken for a success.');
        } catch (EngineValidationException $e) {
            $this->assertSame('plugin_not_installed', $e->problems[0]['code']);
            $this->assertSame('plugin_items.akismet', $e->problems[0]['field']);
        }
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/wp/command'));
    }

    public function test_an_answer_without_data_is_no_success(): void
    {
        // Defensive (not an Engine shape): a proxy in front of the Engine answers 200 with HTML
        Http::fake(['engine.example.com/api/projects/site1/wp/auto-update*' => Http::response('<html>Welcome</html>', 200)]);

        $this->expectException(EngineRequestException::class);

        $this->api([EngineFeatures::WP_AUTO_UPDATE_ITEMS])->enableItemAutoUpdate(new EngineProject(1, 'site1'), 'plugin', 'akismet');
    }

    public function test_an_older_engine_runs_wp_cli_once_per_slug(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), the bare {exit_code, stdout, stderr}
            'engine.example.com/api/projects/site1/wp/command*' => Http::response(['exit_code' => 0, 'stdout' => 'Success: Enabled 1 of 1 plugin auto-updates.', 'stderr' => '']),
        ]);

        $this->api([EngineFeatures::PROJECT_SOURCE])->enableItemAutoUpdates(new EngineProject(1, 'site1'), 'plugin', ['akismet', 'hello-dolly']);

        $commands = $this->sent('POST', 'wp/command');
        $this->assertSame(
            [['args' => ['plugin', 'auto-updates', 'enable', 'akismet']], ['args' => ['plugin', 'auto-updates', 'enable', 'hello-dolly']]],
            array_map(static fn (Request $r): array => $r->data(), $commands),
        );
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/wp/auto-update'));
    }

    public function test_a_name_that_is_no_slug_is_refused_before_any_call(): void
    {
        Http::fake();
        $api = $this->api([EngineFeatures::WP_AUTO_UPDATE_ITEMS]);

        foreach ([['akismet', '--all'], ['--exec=phpinfo();'], ['a b'], ['../x'], ['.hidden']] as $names) {
            try {
                $api->enableItemAutoUpdates(new EngineProject(1, 'site1'), 'plugin', $names);
                $this->fail(implode(',', $names).' was sent to the Engine.');
            } catch (\InvalidArgumentException) {
                // refused before any call
            }
        }

        $api->enableItemAutoUpdates(new EngineProject(1, 'site1'), 'plugin', []);

        Http::assertNothingSent();
    }
}
