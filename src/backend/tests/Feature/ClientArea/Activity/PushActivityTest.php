<?php

namespace Tests\Feature\ClientArea\Activity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A push replaces the other project's files or database, so both projects' logs tell it: from which project, onto
 * which, and what went over. The replaced project's entry stays when the staging copy is deleted.
 */
final class PushActivityTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function directions(): array
    {
        return ['to live' => ['push-to-live', 'push_to_live'], 'to staging' => ['push-to-staging', 'push_to_staging']];
    }

    #[DataProvider('directions')]
    public function test_a_push_is_in_the_logs_of_both_projects(string $route, string $action): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $live = $this->syncedApplication($user);
        $staging = Application::query()->create([
            'engine_id' => 1, 'engine_username' => 'site1stg', 'status' => 'active', 'domain' => 'staging.site1.example.com', 'name' => 'Copy', 'staging_of_id' => $live->id,
        ]);
        Queue::fake();
        // Engine: core/app/Http/Controllers/User/StagingController.php:253-256 -> StagingController::push answers 202 with the target UserResource and a task_id
        Http::fake(['engine.example.com/api/projects/*/push' => Http::response(['data' => $this->engineProject(10, 'site1'), 'task_id' => 7], 202)]);
        $source = $route === 'push-to-live' ? $staging : $live;

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:69
            ->putJson("/api/projects/{$source->id}/{$route}", ['overwrite_files' => true, 'push_db' => false])
            ->assertOk();

        foreach ([$live, $staging] as $project) {
            $this->assertLogsPush($user, $project, $action, [$live->id, $staging->id]);
        }

        $staging->delete();
        $this->assertLogsPush($user, $live, $action, [$live->id, $staging->id]);
    }

    /**
     * @param  list<int>  $projects  the live project first, as the CA reads the staging copy from the second
     */
    private function assertLogsPush(User $user, Application $project, string $action, array $projects): void
    {
        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:10
        $rows = $this->actingAs($user)->getJson("/api/projects/{$project->id}/logs")->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('user.instance.staging.'.$action, $rows[0]['action']);
        $this->assertSame($projects, array_column(array_filter($rows[0]['payload'], is_array(...)), 'id'));
        $this->assertTrue($rows[0]['payload']['overwrite_files']);
        $this->assertFalse($rows[0]['payload']['push_db']);
    }
}
