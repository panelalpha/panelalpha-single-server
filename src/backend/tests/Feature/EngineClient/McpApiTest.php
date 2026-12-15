<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\McpApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Engine-client's `McpApi` mints project-scoped MCP tokens and
 * replaces a token's scope.
 *
 * Engine: `POST /mcp-tokens {name, projects[]}` and `PUT /mcp-tokens/{id}/projects
 * {projects[]}` (core/routes/api.php:82, :84). A request without `projects`
 * mints an **unscoped** token that reaches every project
 * (`McpTokenController::store`, `TokenAbilities::build(projects: null)`), so the
 * key is always sent – an empty list included, which the Engine stores as the
 * `project` marker without names (no project). Only a caller that passes
 * null for `projects` leaves the key out (the panel's own admin MCP token).
 */
final class McpApiTest extends TestCase
{
    use EngineFixtures;

    private function api(): McpApi
    {
        return new McpApi(new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token')));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function scopes(): array
    {
        return [
            'some projects' => [['site1', 'site2']],
            'no project' => [[]],
        ];
    }

    /**
     * @param  list<string>  $projects
     */
    #[DataProvider('scopes')]
    public function test_a_token_is_always_minted_with_its_projects(array $projects): void
    {
        // Engine: core/app/Http/Controllers/McpTokenController.php:86 → store(), 201 {data:{…, projects, plain_text_token}}
        Http::fake(['engine.example.com/api/mcp-tokens' => Http::response(['data' => [
            'id' => 6, 'name' => 'Codex', 'projects' => $projects, 'last_used_at' => null, 'revoked_at' => null,
            'created_at' => '2026-10-13T00:00:00+00:00', 'plain_text_token' => '6|plain-secret',
        ]], 201)]);

        $token = $this->api()->createToken('Codex', $projects);

        $this->assertSame(6, $token['id']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::ENGINE.'/mcp-tokens'
            && $request->data() === ['name' => 'Codex', 'projects' => $projects]);
    }

    public function test_no_projects_leaves_the_key_out_for_an_unscoped_token(): void
    {
        // Engine: core/app/Http/Controllers/McpTokenController.php:86 → store() without `projects`: OperatorTokens::mint(projects: null), an unscoped token answering `projects` null
        Http::fake(['engine.example.com/api/mcp-tokens' => Http::response(['data' => [
            'id' => 8, 'name' => 'PanelAlpha admin MCP', 'projects' => null, 'commands' => null, 'expires_at' => null,
            'last_used_at' => null, 'revoked_at' => null, 'created_at' => '2026-11-26T00:00:00+00:00', 'plain_text_token' => '8|plain-secret',
        ]], 201)]);

        $token = $this->api()->createToken('PanelAlpha admin MCP', null);

        $this->assertSame(8, $token['id']);
        $this->assertNull($token['projects']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::ENGINE.'/mcp-tokens'
            && $request->data() === ['name' => 'PanelAlpha admin MCP']);
    }

    public function test_the_scope_is_replaced_with_a_put(): void
    {
        // Engine: core/app/Http/Controllers/McpTokenController.php:130 → updateProjects(), {data:{id,name,projects,…}}
        Http::fake(['engine.example.com/api/mcp-tokens/6/projects' => Http::response(['data' => [
            'id' => 6, 'name' => 'Codex', 'projects' => ['site1'], 'last_used_at' => null, 'revoked_at' => null,
            'created_at' => '2026-10-13T00:00:00+00:00',
        ]])]);

        $token = $this->api()->setTokenProjects(6, ['site1']);

        $this->assertSame(['site1'], $token['projects']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::ENGINE.'/mcp-tokens/6/projects'
            && $request->data() === ['projects' => ['site1']]);
    }

    public function test_a_command_limit_is_sent_only_when_given(): void
    {
        // Engine: core/app/Http/Controllers/McpTokenController.php:98 → store(), 201 {data:{…, projects, commands, plain_text_token}}
        Http::fake(['engine.example.com/api/mcp-tokens' => Http::response(['data' => [
            'id' => 7, 'name' => 'Claude (OAuth)', 'projects' => ['site1'], 'commands' => ['project_get'],
            'last_used_at' => null, 'revoked_at' => null, 'created_at' => '2026-11-18T00:00:00+00:00', 'plain_text_token' => '7|plain-secret',
        ]], 201)]);

        $this->api()->createToken('Claude (OAuth)', ['site1'], ['project_get']);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->data() === ['name' => 'Claude (OAuth)', 'projects' => ['site1'], 'commands' => ['project_get']]);
    }

    public function test_the_command_catalogue_is_read(): void
    {
        // Engine: core/app/Http/Controllers/McpTokenController.php:182 → commands(), {data:[{name,toolset,access,deletes,project_scoped}]}
        Http::fake(['engine.example.com/api/mcp-tokens/commands' => Http::response(['data' => [
            ['name' => 'project_get', 'toolset' => 'projects', 'access' => 'read', 'deletes' => false, 'project_scoped' => true],
        ]])]);

        $this->assertSame('project_get', $this->api()->commandCatalogue()[0]['name'] ?? null);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function missingCatalogue(): array
    {
        return ['no route' => [404], 'the delete route for another verb' => [405]];
    }

    #[DataProvider('missingCatalogue')]
    public function test_an_engine_before_2_3_1_has_no_catalogue(int $status): void
    {
        // Defensive (not an Engine shape): Engine 2.3.0 has no GET mcp-tokens/commands; DELETE mcp-tokens/{id} matches it for another verb
        Http::fake(['engine.example.com/api/mcp-tokens/commands' => Http::response(['message' => 'Not here.'], $status)]);

        $this->assertNull($this->api()->commandCatalogue());
    }

    public function test_the_command_limit_is_replaced_with_a_put(): void
    {
        // Engine: core/app/Http/Controllers/McpTokenController.php:178-188 → formatToken(), the answer of
        // updateCommands() (Engine 2.3.1, which adds `commands` to it)
        Http::fake(['engine.example.com/api/mcp-tokens/6/commands' => Http::response(['data' => [
            'id' => 6, 'name' => 'Codex', 'projects' => ['site1'], 'commands' => null, 'last_used_at' => null,
            'revoked_at' => null, 'created_at' => '2026-10-13T00:00:00+00:00',
        ]])]);

        $this->api()->setTokenCommands(6, null);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::ENGINE.'/mcp-tokens/6/commands'
            && $request->data() === ['commands' => null]);
    }
}
