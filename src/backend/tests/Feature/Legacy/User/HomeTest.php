<?php

namespace Tests\Feature\Legacy\User;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's `/home` budget: no Engine call on the request path and fewer
 * than 25 queries, each pinned by name.
 */
class HomeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_home_endpoint_execution(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // /home never calls the Engine on the request path, so nothing is sent.
        Http::fake();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $startTime = microtime(true);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->get('/api/home');
        $endTime = microtime(true);

        $executionTime = $endTime - $startTime;

        $response->assertStatus(200);
        Http::assertNothingSent();
        $this->assertLessThan(0.5, $executionTime, 'Response time exceeds 500ms');

        $this->assertLessThan(25, count($queries), 'The number of SQL queries exceeds 25');

        // The settings are one map per request (`Setting::get`). The never-synced
        // check and its SyncEnginesJob dispatch are by design: /home queues the
        // first sync instead of calling the Engine.
        $this->assertSame([
            'select "value", "name" from "settings"',
            // `excludingSelf`: the panel's own project and every project that runs a panel are out (qualified columns).
            'select * from "applications" where "engine_id" = ? and "applications"."is_template" = ? and (json_extract("applications"."engine_payload", \'$."details"."deploy_platform"\') is null or json_extract("applications"."engine_payload", \'$."details"."deploy_platform"\') not in (?, ?)) and (json_extract("applications"."engine_payload", \'$."details"."env_override_keys"\') is null or not exists (select 1 from json_each("applications"."engine_payload", \'$."details"."env_override_keys"\') where "json_each"."value" is ?)) order by "id" asc',
            'select exists(select * from "engine_sync_states" where "engine_id" = ? and "synced_at" is not null) as "exists"',
            'insert into "jobs" ("queue", "attempts", "reserved_at", "available_at", "created_at", "payload") values (?, ?, ?, ?, ?, ?)',
        ], $queries);
    }
}
