<?php

namespace Tests\Feature;

use App\Http\Middleware\RefuseUnreadableInput;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\Label;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Input no route can read is refused before anything changes: form values
 * and query strings with invalid UTF-8 (422, naming the field), a JSON body
 * that does not decode (400), and a body that is not JSON on a tool route
 * (415), instead of being stored or read as no input.
 */
final class UnreadableInputTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private const array FORM = ['HTTP_ACCEPT' => 'application/json'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->user = User::factory()->create(['company_name' => 'Acme']);
    }

    public function test_a_profile_value_that_is_not_utf8_is_refused_and_not_stored(): void
    {
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46 (form-encoded instead of JSON, which cannot carry the bytes)
        $response = $this->actingAs($this->user)->call('PUT', '/api/user/edit', ['company_name' => "test-\xFF"], [], [], self::FORM);

        $response->assertStatus(422);
        $this->assertSame([sprintf(RefuseUnreadableInput::NOT_UTF8, 'company_name')], $response->json('errors.company_name'));
        $this->assertSame('Acme', $this->user->fresh()?->company_name);
    }

    public function test_a_label_title_that_is_not_utf8_is_refused_and_no_label_is_stored(): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26 (form-encoded instead of JSON)
        $response = $this->actingAs($this->user)->call('POST', '/api/labels', ['title' => "test-\xFF\xFE", 'color' => '#112233'], [], [], self::FORM);

        $response->assertStatus(422);
        $this->assertSame(0, Label::query()->count());
    }

    public function test_a_nested_value_and_a_query_string_that_are_not_utf8_name_their_field(): void
    {
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46 (form-encoded, a nested value)
        $nested = $this->actingAs($this->user)->call('PUT', '/api/user/edit', ['first_name' => 'Jane', 'extra' => ['ok', "\xFF"]], [], [], self::FORM);
        $nested->assertStatus(422);
        $this->assertNotNull($nested->json('errors')['extra.1'] ?? null);

        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:15 (a query string with a raw byte)
        $query = $this->actingAs($this->user)->call('GET', '/api/labels', ['search' => "\xFF"], [], [], self::FORM);
        $query->assertStatus(422);
    }

    public function test_a_json_body_that_does_not_decode_is_refused_before_a_staging_copy_is_made(): void
    {
        $application = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active', 'domain' => 'site1.example.com']);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:160 (the body cut off)
        $response = $this->actingAs($this->user)->call('POST', "/api/projects/{$application->id}/staging", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '{"domain": ');

        $response->assertStatus(400);
        $this->assertSame(RefuseUnreadableInput::BROKEN_JSON, $response->json('message'));
        Http::assertNothingSent();
    }

    public function test_an_mcp_endpoint_answers_a_broken_body_itself(): void
    {
        $request = Request::create('/api/admin/mcp', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{not json');

        $answer = (new RefuseUnreadableInput)->handle($request, static fn (): Response => new Response('parse error'));

        $this->assertSame('parse error', $answer->getContent());
    }

    public function test_an_empty_json_body_is_still_no_input(): void
    {
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46 (an empty JSON body)
        $response = $this->actingAs($this->user)->call('PUT', '/api/user/edit', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '');

        $this->assertNotSame(400, $response->getStatusCode());
    }

    public function test_a_server_tool_route_refuses_a_form_body_instead_of_running_without_it(): void
    {
        $key = (string) app(UserApiTokens::class)->create($this->user, UserApiKind::REST, 'CI', null, null)['plain_text_token'];

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client calls the server tool's route with its key, form-encoded)
        $response = $this->call('PUT', '/api/server/system/backup-settings', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$key,
        ], 'nice=19');

        $response->assertStatus(415);
        $this->assertSame(ProjectToolRoutes::JSON_ONLY, $response->json('message'));
        Http::assertNothingSent();
    }
}
