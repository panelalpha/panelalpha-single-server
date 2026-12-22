<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A key limited to one side of a staging pair reaches only that side: the
 * routes that act on the other side through the pair (a push, its diff, the
 * retry of a staging copy) need the other side in the key's limit too, over
 * REST and MCP. A key limited to the staging copy lists it in the project
 * list, as it reaches it by id. A key limited to some projects makes no
 * staging copy, and `project_list` counts and searches the copies it lists.
 *
 * `site1` is the live project, `site1stg` its staging copy.
 */
final class KeyStagingPairTest extends TestCase
{
    use EngineFixtures;
    use FakesApiAccessEngine;
    use RefreshDatabase;

    private const string OUT_OF_REACH = 'This key may not reach that project.';

    private User $owner;

    private Application $live;

    private Application $staging;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->configureEngine();
        $this->fakeApiAccessEngine();
        $this->owner = User::factory()->create();
        $this->live = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
        $this->staging = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1stg', 'status' => 'active']);
        $this->staging->forceFill(['staging_of_id' => $this->live->id])->save();
        // The mirror is fresh: the list reads these rows, not an Engine sync.
        Cache::put('user-application:engine:1:synced-at', now(), 3600);
    }

    public function test_a_key_limited_to_the_staging_copy_neither_pushes_over_nor_reads_the_live_project(): void
    {
        $plain = $this->key(UserApiKind::REST, ['site1stg']);
        $sent = count(Http::recorded());

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:69 (new: a REST client calls the same route with its key)
        $push = $this->withToken($plain)->putJson("/api/projects/{$this->staging->id}/push-to-live", ['overwrite_files' => true, 'push_db' => true]);
        $this->assertSame([403, self::OUT_OF_REACH], [$push->status(), $push->json('message')]);
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:63 (new: a REST client calls the same route with its key)
        $diff = $this->withToken($plain)->getJson("/api/projects/{$this->staging->id}/push-to-live");
        $this->assertSame([403, self::OUT_OF_REACH], [$diff->status(), $diff->json('message')]);

        Http::assertSentCount($sent);
    }

    public function test_a_key_limited_to_the_live_project_neither_pushes_over_nor_reads_the_staging_copy(): void
    {
        $plain = $this->key(UserApiKind::REST, ['site1']);
        $sent = count(Http::recorded());

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:80 (new: a REST client calls the same route with its key)
        $push = $this->withToken($plain)->putJson("/api/projects/{$this->live->id}/push-to-staging", ['overwrite_files' => true, 'push_db' => false]);
        $this->assertSame([403, self::OUT_OF_REACH], [$push->status(), $push->json('message')]);
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:74 (new: a REST client calls the same route with its key)
        $diff = $this->withToken($plain)->getJson("/api/projects/{$this->live->id}/push-to-staging");
        $this->assertSame([403, self::OUT_OF_REACH], [$diff->status(), $diff->json('message')]);

        Http::assertSentCount($sent);
    }

    public function test_an_mcp_key_limited_to_the_live_project_does_not_push_over_the_staging_copy(): void
    {
        $plain = $this->key(UserApiKind::MCP, ['site1']);
        $sent = count(Http::recorded());

        $answer = $this->rpc($plain, ['name' => 'push_to_staging', 'arguments' => ['name' => 'site1', 'overwrite_files' => true, 'push_db' => false]]);

        $this->assertTrue($answer['result']['isError'] ?? null, (string) json_encode($answer));
        $this->assertStringContainsString(self::OUT_OF_REACH, (string) ($answer['result']['content'][0]['text'] ?? ''));
        Http::assertSentCount($sent);
    }

    public function test_an_mcp_key_limited_to_the_live_project_does_not_read_the_staging_copys_diff(): void
    {
        $plain = $this->key(UserApiKind::MCP, ['site1']);
        $sent = count(Http::recorded());

        $answer = $this->rpc($plain, ['name' => 'project_push_diff', 'arguments' => ['name' => 'site1', 'target' => 'site1stg']]);

        $this->assertTrue($answer['result']['isError'] ?? null, (string) json_encode($answer));
        $this->assertStringContainsString('This token may not reach that project.', (string) ($answer['result']['content'][0]['text'] ?? ''));
        Http::assertSentCount($sent);
    }

    public function test_a_key_limited_to_the_live_project_does_not_retry_its_staging_copy(): void
    {
        $plain = $this->key(UserApiKind::REST, ['site1']);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:169 (new: a REST client calls the same route with its key)
        $retry = $this->withToken($plain)->putJson("/api/projects/{$this->live->id}/retry-staging/{$this->staging->id}", []);

        $this->assertSame([403, self::OUT_OF_REACH], [$retry->status(), $retry->json('message')]);
    }

    public function test_a_key_limited_to_the_staging_copy_lists_it(): void
    {
        foreach ([UserApiKind::REST, UserApiKind::MCP] as $kind) {
            $plain = $this->key($kind, ['site1stg']);

            $ids = $kind === UserApiKind::REST
                // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (new: a REST client lists the projects with its key)
                ? array_column((array) $this->withToken($plain)->getJson('/api/projects')->assertOk()->json('data'), 'id')
                : array_column((array) (json_decode((string) ($this->rpc($plain, ['name' => 'project_list', 'arguments' => []])['result']['content'][0]['text'] ?? ''), true)['data']['data'] ?? []), 'id');

            $this->assertSame([$this->staging->id], $ids, $kind);
            $this->app['auth']->forgetGuards();
        }
    }

    /** A staging copy is a new project, which the limited key could neither reach nor delete afterwards. */
    public function test_a_key_limited_to_some_projects_makes_no_staging_copy(): void
    {
        $this->staging->delete();
        $refusal = 'This key is limited to some projects, so it may not call project_staging.';
        $sent = count(Http::recorded());

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:160 (new: a REST client calls the same route with its key)
        $rest = $this->withToken($this->key(UserApiKind::REST, ['site1']))->postJson("/api/projects/{$this->live->id}/staging", []);
        $this->assertSame([403, $refusal], [$rest->status(), $rest->json('message')]);
        $this->app['auth']->forgetGuards();

        $mcp = $this->rpc($this->key(UserApiKind::MCP, ['site1']), ['name' => 'project_staging', 'arguments' => ['name' => 'site1']]);
        $this->assertTrue($mcp['result']['isError'] ?? null, (string) json_encode($mcp));
        $this->assertStringContainsString($refusal, (string) ($mcp['result']['content'][0]['text'] ?? ''));

        Http::assertSentCount($sent);
        $this->assertSame(['site1'], Application::query()->pluck('engine_username')->all());
    }

    public function test_the_mcp_project_list_searches_and_counts_the_staging_copies_it_lists(): void
    {
        $this->live->forceFill(['name' => 'Shop', 'domain' => 'shop.example.com'])->save();
        $this->staging->forceFill(['name' => '(staging) Shop', 'domain' => 'staging.shop.example.com'])->save();
        $key = $this->key(UserApiKind::MCP, null);

        $all = $this->projectList($key, []);
        $this->assertSame([['site1', null], ['site1stg', 'site1']], array_map(static fn (array $row): array => [$row['username'], $row['staging_of'] ?? null], $all['data']));
        $this->assertSame(2, $all['meta']['total']);

        $found = $this->projectList($key, ['search' => '(staging)']);
        $this->assertSame([['site1stg'], 1], [array_column($found['data'], 'username'), $found['meta']['total']]);

        foreach ([1 => 'site1', 2 => 'site1stg'] as $page => $username) {
            $paged = $this->projectList($key, ['per_page' => 1, 'page' => $page]);
            $this->assertSame([[$username], 2], [array_column($paged['data'], 'username'), $paged['meta']['total']]);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    private function projectList(string $key, array $arguments): array
    {
        $answer = $this->rpc($key, ['name' => 'project_list', 'arguments' => $arguments]);

        return json_decode((string) ($answer['result']['content'][0]['text'] ?? ''), true)['data'];
    }

    /**
     * A key of the owner limited to these projects; its plain text.
     *
     * @param  list<string>|null  $projects  null: every project
     */
    private function key(string $kind, ?array $projects): string
    {
        $key = app(UserApiTokens::class)->create($this->owner, $kind, $kind.' '.implode(',', $projects ?? ['all']), null, null, $projects);

        return (string) $key['plain_text_token'];
    }

    /**
     * One `tools/call` on `<panel>/mcp`, its whole JSON-RPC answer.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function rpc(string $key, array $params): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) json_decode((string) end($lines), true);
    }
}
