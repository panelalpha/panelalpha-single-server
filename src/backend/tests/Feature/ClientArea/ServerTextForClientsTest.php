<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\ServerTextForClients;
use PanelAlpha\ClientArea\Http\EngineRequestError;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\PluginPresenter;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\VerbatimServerText;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Tests\TestCase;

/**
 * A hosting server's own failure text as the Client Area shows it
 * (`EngineText::forClient()`): through the edition's wording
 * ({@see ServerTextForClients}) on every Client Area surface, the project's
 * failure reason, a failed plugin install and an Engine refusal answered to
 * the client, and as the server gave it on the Admin API. The default wording
 * changes nothing.
 */
final class ServerTextForClientsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string RAW = '(XID p3rxyf) The domain “shop.example.com” may not be created by “root” because a DNS zone already exists for the domain, “example.com”.';

    private const string WORDED = 'The domain shop.example.com cannot be created on this server.';

    public function test_the_default_wording_shows_the_text_as_it_is(): void
    {
        $this->assertInstanceOf(VerbatimServerText::class, app(ServerTextForClients::class));
        $this->assertSame(self::RAW, EngineText::forClient(self::RAW));
    }

    public function test_a_failed_project_reads_the_worded_reason_and_the_admin_api_the_server_s(): void
    {
        $this->wordServerTexts();
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
        Http::fake(['engine.example.com/api/projects/*/deploys*' => Http::response(['data' => []])]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop', [
            'status' => 'failed',
            'details' => ['server_type' => 'cpanel', 'deployment_status' => 'failed', 'error' => self::RAW],
        ]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the project page; `status_warnings` at :19)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.display_status', RunState::FAILED)
            ->assertJsonPath('data.status_warnings', ['The installation failed: '.self::WORDED]);

        $this->app->instance('request', Request::create('/api/admin/services/1/projects'));
        $this->assertSame(['The installation failed: '.self::RAW], RunState::warnings($application->fresh() ?? $application));
    }

    public function test_a_failed_plugin_install_reads_the_worded_reason(): void
    {
        $this->wordServerTexts();
        $application = new Application(['engine_username' => 'shop']);

        $row = app(PluginPresenter::class)->present($application, ['name' => 'hello'], ['install' => WordPressAsyncStatus::FAILED], [], self::RAW);

        $this->assertSame(self::WORDED, $row['async_message']);
    }

    public function test_an_engine_refusal_answered_to_the_client_reads_the_worded_reason(): void
    {
        $this->wordServerTexts();
        $this->app->instance('request', Request::create('/api/server-accounts/1/domains', 'POST'));

        $response = (new EngineRequestError(new EngineRequestException(409, self::RAW, engineMessage: self::RAW)))->render();

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(self::WORDED, $response->getData(true)['message']);
    }

    /** An edition's wording: the server's id and login go, a known refusal reads as one sentence. */
    private function wordServerTexts(): void
    {
        $this->app->instance(ServerTextForClients::class, new class implements ServerTextForClients
        {
            public function forClient(string $text): string
            {
                return str_replace(
                    'The domain “shop.example.com” may not be created by “root” because a DNS zone already exists for the domain, “example.com”.',
                    'The domain shop.example.com cannot be created on this server.',
                    (string) preg_replace('/\(XID \w+\)\s*/', '', $text),
                );
            }
        });
    }
}
