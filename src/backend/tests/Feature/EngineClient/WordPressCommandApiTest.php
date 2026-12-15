<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineProject;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Engine-client's `WordPressApi::command()` runs one WP-CLI argument list on a
 * WordPress install.
 *
 * Engine (develop-2-4-1): `POST /projects/{u}/wp/command {args, path?}`
 * (core/routes/api.php:362 → `WpCliController::run`, `WpCliCommandRunRequest`)
 * answers bare `{exit_code, stdout, stderr}` – a non-zero exit is a 200, not an
 * HTTP error. The install's `path` goes with the call as on every other
 * `wp/*` endpoint.
 */
final class WordPressCommandApiTest extends TestCase
{
    use EngineFixtures;

    private function client(): EngineClient
    {
        return new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token'));
    }

    public function test_a_command_answers_the_bare_wp_cli_result(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 → run(), {exit_code, stdout, stderr}
        Http::fake(['engine.example.com/api/projects/site1/wp/command*' => Http::response(['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: no such command.'])]);

        $result = (new WordPressApi($this->client()))->command(new EngineProject(1, 'site1'), ['redis', 'enable', '--skip-themes']);

        $this->assertSame(['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: no such command.'], $result);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::ENGINE.'/projects/site1/wp/command'
            && $request->data() === ['args' => ['redis', 'enable', '--skip-themes']]);
    }

    public function test_the_install_path_goes_with_the_command(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 → run() with `path`
        Http::fake(['engine.example.com/api/projects/site1/wp/command*' => Http::response(['exit_code' => 0, 'stdout' => 'OK', 'stderr' => ''])]);

        (new WordPressApi($this->client(), 'public_html/blog'))->command(new EngineProject(1, 'site1'), ['eval', 'echo 1;']);

        Http::assertSent(static fn (Request $request): bool => str_starts_with($request->url(), self::ENGINE.'/projects/site1/wp/command?')
            && str_contains($request->url(), 'path=public_html%2Fblog'));
    }
}
