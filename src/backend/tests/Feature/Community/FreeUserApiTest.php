<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PanelAlpha\Community\ApiAccess\ApiAccessSwitches;
use PanelAlpha\Community\ApiAccess\EngineApiToken;
use PanelAlpha\Community\Console\RetireEngineApiTokensCommand;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Community panel's REST API is the user API, as in the paid editions:
 * the owner makes REST and MCP keys (`/api/user-api/*`) and calls
 * the Client Area's own `<panel>/api` routes with a REST key, signed in as
 * the browser is (the key gate). The owner's REST switch refuses every call
 * while it is off. The old `<panel>/api/engine` is gone, and its Engine
 * tokens are deleted on the Engine ({@see RetireEngineApiTokensCommand}).
 */
final class FreeUserApiTest extends TestCase
{
    use EngineFixtures;
    use FakesApiAccessEngine;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->configureEngine();
        $this->fakeApiAccessEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
    }

    /**
     * The activity takes `per_page`, as the panel's other lists do.
     */
    public function test_the_api_activity_takes_a_page_size(): void
    {
        $this->actingAs($this->owner);
        foreach (range(1, 25) as $i) {
            ApiActivityLog::query()->create([
                'kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_USER, 'token_id' => 1, 'token_name' => 'CI',
                'user_id' => $this->owner->id, 'engine_id' => 1, 'action' => 'call_'.$i, 'status' => 'success', 'duration_ms' => 3,
            ]);
        }

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:184 (the API tab's activity list)
        $page = $this->getJson('/api/user-api/activity?kind=rest&per_page=25')->assertOk();
        // CA reads: src/frontend/client-area/src/views/account/api-access/user-api-backend.ts:70 (the rows and `meta`)
        $this->assertCount(25, (array) $page->json('data'));
        $this->assertSame([25, 1], [$page->json('meta.per_page'), $page->json('meta.last_page')]);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:184 (the API tab's activity list)
        $default = $this->getJson('/api/user-api/activity?kind=rest')->assertOk();
        $this->assertSame(ApiActivityLog::PER_PAGE, $default->json('meta.per_page'));

        foreach (['0', '101', 'abc'] as $perPage) {
            // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:184 (the API tab's activity list)
            $this->getJson('/api/user-api/activity?per_page='.$perPage)
                ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:50 (errors group loop)
                ->assertJsonValidationErrors('per_page');
        }
    }

    public function test_the_owner_makes_rest_and_mcp_keys(): void
    {
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:137 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->getJson('/api/user-api/status')->assertOk()
            // CA reads: src/frontend/client-area/src/entities/api-access/connect-ai-access.ts:8 (new: whether each kind is on for the owner)
            ->assertExactJson(['data' => ['rest' => ['enabled' => true], 'mcp' => ['enabled' => true]]]);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $rest = $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'CI', 'permissions' => ['GET /labels']])->assertCreated();
        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: the API tab shows the key once)
        $this->assertMatchesRegularExpression('/^\d+\|[A-Za-z0-9]{48}$/', (string) $rest->json('data.plain_text_token'));
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'Claude'])->assertCreated();

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:142 (new: Settings → API calls the user token routes; its SPA is built against them)
        $listed = $this->getJson('/api/user-api/tokens?kind=rest')->assertOk();
        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:142 (new: the API tab lists the keys)
        $this->assertSame([['CI', ['GET /labels']]], array_map(static fn (array $key): array => [$key['name'], $key['permissions']], (array) $listed->json('data')));
    }

    /**
     * A key's name is the only handle the key list, the revoke picker and the activity log show: one made of
     * control or text-direction characters would show blank or like another key's.
     */
    public function test_a_key_name_with_control_or_direction_characters_is_refused(): void
    {
        $this->actingAs($this->owner);

        foreach (["CI\u{0}byte", "\u{1B}[31mred", "\u{202E}", "a\u{2066}b", "tab\there", "\u{200C}", "d\u{200B}up", "du\u{200C}p", "du\u{200D}p", "d\u{2060}up", "d\u{FEFF}up", "du\u{00AD}p", "a\u{061C}b", "\u{180E}", "d\u{206A}up", "du\u{FFF9}p", "d\u{E0041}up", "d\u{034F}up", "\u{115F}", "du\u{1160}p", "\u{3164}", "d\u{FFA0}up"] as $name) {
            foreach (['rest', 'mcp'] as $kind) {
                // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
                $this->postJson('/api/user-api/tokens', ['kind' => $kind, 'name' => $name])
                    ->assertStatus(422)
                    // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the error under the name field)
                    ->assertJsonValidationErrors('name');
            }
        }

        // Letters of any script, emoji and plain punctuation are names as before.
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => "Zażółć – עברית 🚀 (CI/CD)"])->assertCreated();
        // An emoji joined with a zero-width joiner is one picture.
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => "Dev \u{1F469}\u{200D}\u{1F4BB}"])->assertCreated();
        // A subdivision flag is a black flag followed by tag characters.
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => "Glasgow \u{1F3F4}\u{E0067}\u{E0062}\u{E0073}\u{E0063}\u{E0074}\u{E007F}"])->assertCreated();
        $this->assertSame(3, UserApiToken::query()->count());
    }

    /**
     * Two working keys of one kind with the same name could not be told apart in the key list, the revoke picker
     * or the activity log.
     */
    public function test_a_key_name_the_user_already_has_for_a_working_key_of_the_kind_is_refused(): void
    {
        $this->actingAs($this->owner);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $first = $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'Deploy CI'])->assertCreated()->json('data.id');

        foreach (['Deploy CI', 'deploy ci', '  DEPLOY CI '] as $name) {
            // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
            $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => $name])
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:82 (the error under the name field)
                ->assertJsonPath('errors.name.0', 'You already have a key named "'.trim($name).'". Choose another name.');
        }

        // Another user, or the other kind, may use the name.
        $this->actingAs(User::factory()->create());
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'Deploy CI'])->assertCreated();
        $this->actingAs($this->owner);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'Deploy CI'])->assertCreated();
        // The Connect AI route makes MCP keys of the same list.
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77 (new: the Connect AI route)
        $this->postJson('/api/mcp-tokens', ['name' => 'deploy ci'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:82 (the error under the name field)
            ->assertJsonValidationErrors('name');

        // A revoked key no longer holds its name.
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:174 (new: Revoke)
        $this->putJson("/api/user-api/tokens/{$first}/revoke")->assertOk();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'Deploy CI'])->assertCreated();
    }

    public function test_a_rest_key_calls_the_client_areas_own_routes_as_its_user(): void
    {
        $plain = $this->restKey();

        $this->api('POST', '/labels', $plain, ['title' => 'Shop', 'color' => '#ff0000'])->assertOk();
        $this->assertSame(['Shop'], array_column((array) $this->api('GET', '/labels', $plain)->assertOk()->json('data'), 'title'));
        // Signed in for the call only: the next request without the key is a guest's.
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:15 (new: a REST client that sends no key)
        $this->getJson('/api/labels')->assertUnauthorized();

        $this->assertSame(['POST /labels', 'GET /labels'], ApiActivityLog::query()->orderBy('id')->pluck('action')->all());
        $this->assertSame([ApiActivityLog::TOKEN_USER], ApiActivityLog::query()->distinct()->pluck('token_type')->all());
    }

    public function test_a_key_is_refused_what_it_was_not_given(): void
    {
        $plain = $this->restKey(['GET /labels']);
        $mcp = $this->key('mcp');

        $this->api('GET', '/labels', $plain)->assertOk();
        $this->assertSame('This key may not call POST /labels.', $this->api('POST', '/labels', $plain, ['title' => 'x'])->assertForbidden()->json('message'));
        $this->assertSame(ApiKeyGate::NOT_REST, $this->api('GET', '/labels', $mcp)->assertForbidden()->json('message'));
        // Never by a key: its own keys, the account's security, the Admin Area.
        $this->assertSame(ApiKeyGate::NOT_OFFERED, $this->api('GET', '/user-api/tokens', $this->restKey())->assertForbidden()->json('message'));
        $this->api('PUT', '/user/password', $this->restKey(), ['password' => 'x'])->assertForbidden();

        UserApiToken::query()->update(['revoked_at' => now()]);
        $this->assertSame(ApiKeyGate::REVOKED, $this->api('GET', '/labels', $plain)->assertUnauthorized()->json('message'));
        // A bearer that is no key signs nobody in.
        $this->api('GET', '/labels', '999|not-a-key')->assertUnauthorized();
    }

    public function test_a_key_limited_to_some_projects_reaches_those_and_lists_only_those(): void
    {
        $site2 = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);
        $plain = $this->restKey(null, ['site1']);
        // The mirror is fresh: the list reads these rows, not an Engine sync.
        Cache::put('user-application:engine:1:synced-at', now(), 3600);

        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        $this->assertSame([$site1->id], array_column((array) $this->api('GET', '/projects', $plain)->assertOk()->json('data'), 'id'));
        $this->assertSame('This key may not reach that project.', $this->api('GET', '/projects/'.$site2->id, $plain)->assertForbidden()->json('message'));
        $this->assertStringStartsWith('This key is limited to some projects', (string) $this->api('GET', '/labels', $plain)->assertForbidden()->json('message'));
    }

    public function test_a_key_listing_projects_without_a_page_size_gets_the_documented_100(): void
    {
        Cache::put('user-application:engine:1:synced-at', now(), 3600);
        $plain = $this->restKey();

        // The API document and `project_list` say "100 when left out".
        $this->assertSame(100, $this->api('GET', '/projects', $plain)->assertOk()->json('meta.per_page'));
        $this->assertSame(5, $this->api('GET', '/projects?per_page=5', $plain)->assertOk()->json('meta.per_page'));

        // The Client Area's own list keeps its page of 8 cards.
        $this->app['auth']->forgetGuards();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->assertSame(8, $this->actingAs($this->owner)->getJson('/api/projects')->assertOk()->json('meta.per_page'));
    }

    public function test_a_key_made_for_one_project_reaches_only_that_project(): void
    {
        $site2 = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);
        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        Cache::put('user-application:engine:1:synced-at', now(), 3600);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: a REST client limits a key to a project by its id, as `/projects/{id}` names it)
        $created = $this->actingAs($this->owner)->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'CI', 'projects' => [$site1->id]])
            // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:152 (new: the key's projects, by Engine username)
            ->assertCreated()->assertJsonPath('data.projects', ['site1']);
        $plain = (string) $created->json('data.plain_text_token');

        $this->assertSame([$site1->id], array_column((array) $this->api('GET', '/projects', $plain)->assertOk()->json('data'), 'id'));
        $this->api('GET', '/projects/'.$site1->id, $plain)->assertOk();
        $this->assertSame('This key may not reach that project.', $this->api('GET', '/projects/'.$site2->id, $plain)->assertForbidden()->json('message'));
    }

    public function test_an_mcp_key_is_limited_to_projects_named_by_username_on_both_routes(): void
    {
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: an MCP key limited to a project by the username its tools use)
        $this->actingAs($this->owner)->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'Claude', 'projects' => ['site2']])
            // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:152 (new: the key's projects)
            ->assertCreated()->assertJsonPath('data.projects', ['site2']);
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77 (new: the same limit on the Connect AI route)
        $id = $this->postJson('/api/mcp-tokens', ['name' => 'Codex', 'projects' => ['site1']])->assertCreated()->json('data.id');

        $this->assertSame(['site1'], UserApiToken::query()->findOrFail($id)->projects);
        $this->assertSame(['site2'], UserApiToken::query()->where('name', 'Claude')->firstOrFail()->projects);
    }

    public function test_a_project_limit_naming_a_project_the_user_does_not_have_is_refused_not_dropped(): void
    {
        $this->actingAs($this->owner);
        $other = Application::query()->create(['engine_id' => 2, 'engine_username' => 'elsewhere', 'status' => 'active']);

        $refused = [
            'projects' => [['kind' => 'rest', 'projects' => [999999]], ['kind' => 'mcp', 'projects' => ['nosuchsite']], ['kind' => 'rest', 'projects' => []], ['kind' => 'rest', 'projects' => 'site1']],
            'projects.0' => [['kind' => 'rest', 'projects' => [true]]],
        ];
        foreach ($refused as $field => $bodies) {
            foreach ($bodies as $body) {
                // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: a limit that cannot be kept is a 422, never a key that reaches every project)
                $this->postJson('/api/user-api/tokens', ['name' => 'CI', ...$body])
                    // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the error under the form)
                    ->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77 (new: the same on the Connect AI route)
        $this->postJson('/api/mcp-tokens', ['name' => 'Codex', 'projects' => [$other->engine_username]])
            // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai.store.ts:38 (new: the error under the form)
            ->assertUnprocessable()->assertJsonValidationErrors('projects');

        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_a_file_manager_refusal_is_a_422_for_a_key_and_a_200_for_the_fm_spa(): void
    {
        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        // Engine: core/app/Http/Controllers/User/FileController.php:149 -> files/mkdir, refused with 400
        // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists (the folder is not there yet)
        $this->engineAnswers['GET /api/projects/site1/files/exists'] = [['exists' => false], 200];
        $this->engineAnswers['POST /api/projects/site1/files/mkdir'] = [['message' => 'nope'], 400];
        $body = ['disk' => 'local', 'path' => 'public_html', 'name' => 'assets'];

        // The API answers every refusal with a 4xx and `message`.
        $refused = $this->api('POST', "/file-manager/create-directory/{$site1->id}", $this->restKey(), $body)->assertUnprocessable();
        $this->assertSame(['Cannot create directory.', 'error'], [$refused->json('message'), $refused->json('result.status')]);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner)
            // CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:113
            ->postJson("/api/file-manager/create-directory/{$site1->id}", $body)
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107 (the fm SPA reads a refusal from a 200)
            ->assertJsonPath('result.status', 'error');
    }

    public function test_the_rest_switch_off_refuses_every_call_before_it_runs(): void
    {
        $plain = $this->restKey();
        app(ApiAccessSwitches::class)->saveRestEnabled(false);

        $refused = $this->api('GET', '/labels', $plain);

        $refused->assertForbidden();
        $this->assertSame(ApiAccessSwitches::REST_OFF, $refused->json('message'));
        $this->assertSame([ApiAccessSwitches::REST_OFF], ApiActivityLog::query()->pluck('error_message')->all());

        app(ApiAccessSwitches::class)->saveRestEnabled(true);
        $this->api('GET', '/labels', $plain)->assertOk();
    }

    /**
     * The status the API tab reads follows the owner's switches.
     */
    public function test_the_status_follows_the_owners_switches(): void
    {
        $switches = app(ApiAccessSwitches::class);
        $switches->saveRestEnabled(false);
        $switches->saveMcpEnabled(false);
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:137 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->getJson('/api/user-api/status')->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/api-access/api-access-page.ts:50-51 (new: whether each kind is on for the owner)
            ->assertExactJson(['data' => ['rest' => ['enabled' => false], 'mcp' => ['enabled' => false]]]);

        $switches->saveRestEnabled(true);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:137 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->getJson('/api/user-api/status')->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/api-access/api-access-page.ts:50-51 (new: whether each kind is on for the owner)
            ->assertExactJson(['data' => ['rest' => ['enabled' => true], 'mcp' => ['enabled' => false]]]);
    }

    public function test_the_old_engine_rest_proxy_is_gone(): void
    {
        $plain = $this->restKey();

        $this->getJson('/api/engine/projects', ['Authorization' => 'Bearer '.$plain])->assertNotFound();
        $this->actingAs($this->owner)->getJson('/api/community/api-tokens')->assertNotFound();
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/api/projects'));
    }

    public function test_the_old_engine_tokens_are_deleted_on_the_engine_and_forgotten(): void
    {
        $this->recordedApiToken($this->owner, null, 31);
        $this->recordedApiToken($this->owner, null, 32);
        // Already gone from the Engine: only forgotten.
        [$gone] = $this->recordedApiToken($this->owner, null, 33);
        unset($this->apiTokens[33]);
        // Its Engine fails now: kept for the next run.
        $this->recordedApiToken($this->owner, null, 34);
        $this->failing = [34];

        Artisan::call(RetireEngineApiTokensCommand::NAME);

        $this->assertSame([34], EngineApiToken::query()->pluck('engine_token_id')->all());
        $this->assertSame([34], array_keys($this->apiTokens));
        $this->assertNull(EngineApiToken::query()->find($gone->id));

        $this->failing = [];
        Artisan::call(RetireEngineApiTokensCommand::NAME);
        $this->assertSame(0, EngineApiToken::query()->count());
        $this->assertSame([], $this->apiTokens);
    }

    public function test_a_key_without_a_project_limit_reaches_every_project_as_before(): void
    {
        $site2 = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);
        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        Cache::put('user-application:engine:1:synced-at', now(), 3600);
        $plain = $this->restKey();

        $this->assertNull(UserApiToken::query()->latest('id')->firstOrFail()->projects);
        $this->assertSame([$site1->id, $site2->id], array_column((array) $this->api('GET', '/projects', $plain)->assertOk()->json('data'), 'id'));
        $this->api('GET', '/projects/'.$site2->id, $plain)->assertOk();
        $this->api('GET', '/labels', $plain)->assertOk();
    }

    public function test_the_owner_lists_the_choices_and_changes_or_lifts_a_keys_project_limit(): void
    {
        $site2 = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'domain' => 'site2.example.com', 'name' => 'Shop', 'status' => 'active']);
        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        Cache::put('user-application:engine:1:synced-at', now(), 3600);
        $plain = $this->restKey();
        $id = (int) UserApiToken::query()->latest('id')->value('id');
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:158 (new: the token dialog's project choice, the same for both kinds)
        $choices = $this->getJson('/api/user-api/projects')->assertOk()->json('data');
        $this->assertSame(['site1', 'site2'], array_column((array) $choices, 'username'));
        $this->assertSame(['username' => 'site2', 'name' => 'Shop', 'domain' => 'site2.example.com'], ((array) $choices)[1]);
        // Without a stored name, the name the project list shows (the Engine username), never null.
        $this->assertSame('site1', ((array) $choices)[0]['name']);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: the project limit of a key is changed after it is made)
        $limited = $this->putJson("/api/user-api/tokens/{$id}/projects", ['projects' => [$site2->id]])->assertOk();
        $this->assertSame(['site2'], $limited->json('data.projects'));
        $this->assertSame([$site2->id], array_column((array) $this->api('GET', '/projects', $plain)->assertOk()->json('data'), 'id'));
        $this->assertSame('This key may not reach that project.', $this->api('GET', '/projects/'.$site1->id, $plain)->assertForbidden()->json('message'));
        $this->assertStringStartsWith('This key is limited to some projects', (string) $this->api('GET', '/labels', $plain)->assertForbidden()->json('message'));

        // A body without the field, or a project the owner does not have, changes nothing.
        $this->actingAs($this->owner);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: the field must be sent, so a forgotten one never lifts the limit)
        $missing = $this->putJson("/api/user-api/tokens/{$id}/projects", [])->assertUnprocessable();
        $this->assertArrayHasKey('projects', (array) $missing->json('errors'));
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: a project the user does not reach is a 422, never dropped)
        $unknown = $this->putJson("/api/user-api/tokens/{$id}/projects", ['projects' => ['site2', 'nosuchsite']])->assertUnprocessable();
        $this->assertArrayHasKey('projects', (array) $unknown->json('errors'));
        $this->assertSame(['site2'], UserApiToken::query()->findOrFail($id)->projects);

        // `null` lifts the limit: every project again.
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: every project again)
        $this->assertNull($this->putJson("/api/user-api/tokens/{$id}/projects", ['projects' => null])->assertOk()->json('data.projects'));
        $this->api('GET', '/projects/'.$site1->id, $plain)->assertOk();
        $this->api('GET', '/labels', $plain)->assertOk();
        $this->assertSame([$site1->id, $site2->id], array_column((array) $this->api('GET', '/projects', $plain)->assertOk()->json('data'), 'id'));
    }

    /**
     * `PUT /user-api/tokens/{id}/projects` checks the list's `max:500` before its
     * items (`distinct` against every other one is quadratic): over its cap the
     * list is one refusal and nothing changes.
     */
    public function test_a_project_list_over_its_cap_is_one_refusal(): void
    {
        $this->restKey();
        $id = (int) UserApiToken::query()->latest('id')->value('id');
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: the project limit of a key is changed after it is made)
        $refused = $this->putJson("/api/user-api/tokens/{$id}/projects", ['projects' => array_fill(0, 501, 'site1')])->assertUnprocessable();

        $this->assertSame(['projects' => ['The projects field must not have more than 500 items.']], $refused->json('errors'));
        $this->assertNull(UserApiToken::query()->findOrFail($id)->projects);
    }

    public function test_an_mcp_keys_limit_is_changed_the_same_way_and_an_oauth_keys_is_not(): void
    {
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);
        $this->key('mcp');
        $mcp = (int) UserApiToken::query()->latest('id')->value('id');
        $oauth = (int) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, 'Claude (OAuth)', null, null, ['site1'], 'client-1')['id'];
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: the same limit on an MCP key)
        $this->assertSame(['site2'], $this->putJson("/api/user-api/tokens/{$mcp}/projects", ['projects' => ['site2']])->assertOk()->json('data.projects'));
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: an OAuth connection's key keeps the consent's projects)
        $refused = $this->putJson("/api/user-api/tokens/{$oauth}/projects", ['projects' => ['site2']])->assertUnprocessable();
        $this->assertArrayHasKey('projects', (array) $refused->json('errors'));
        $this->assertSame(['site1'], UserApiToken::query()->findOrFail($oauth)->projects);

        // Another user's key is unknown.
        $other = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:169 (new: another user's key)
        $this->actingAs($other)->putJson("/api/user-api/tokens/{$mcp}/projects", ['projects' => null])->assertNotFound();
        $this->assertSame(['site2'], UserApiToken::query()->findOrFail($mcp)->projects);
    }

    /**
     * A REST key of the owner; its plain text.
     *
     * @param  list<string>|null  $permissions
     * @param  list<string>|null  $projects
     */
    private function restKey(?array $permissions = null, ?array $projects = null): string
    {
        $plain = $this->key('rest', $permissions);
        if ($projects !== null) {
            // A project limit is set by an OAuth approval or in the Admin Area, not on the API tab.
            $token = UserApiToken::query()->latest('id')->firstOrFail();
            $token->forceFill(['abilities' => Abilities::of($token)->withProjects($projects)->list()])->save();
        }

        return $plain;
    }

    /**
     * A key of the owner, under a name of its own; its plain text.
     *
     * @param  list<string>|null  $permissions
     */
    private function key(string $kind, ?array $permissions = null): string
    {
        $name = 'CI '.(UserApiToken::query()->count() + 1);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $created = $this->actingAs($this->owner)->postJson('/api/user-api/tokens', ['kind' => $kind, 'name' => $name, ...($permissions === null ? [] : ['permissions' => $permissions])])->assertCreated();
        $this->app['auth']->forgetGuards();

        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: the API tab shows the key once)
        return (string) $created->json('data.plain_text_token');
    }

    /**
     * A REST client's call to `<panel>/api`, with a key and no session.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function api(string $method, string $path, string $plain, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, '/api'.$path, $body, ['Authorization' => 'Bearer '.$plain]);
    }
}
