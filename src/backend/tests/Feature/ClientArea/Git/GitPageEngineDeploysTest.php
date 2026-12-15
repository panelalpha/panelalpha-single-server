<?php

namespace Tests\Feature\ClientArea\Git;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\GitOperation;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Git page's last deployed commit, its deploy time and its Deployment Log
 * follow the deploys the Engine ran without the panel: the rebuilds of a
 * deploy hook made through the API (the scheduled follower watches only the
 * hooks the panel registered for auto-deploy) and the redeploys. The page read
 * showed "No deployment recorded yet" after four finished hook deploys.
 *
 * Engine `GET /projects/{u}/deploys` lists the kept deploys newest first, ids
 * `Ymd-His-<6 hex>` from their start, `trigger: hook` for a hook delivery's
 * deploy, unix `started_at`; `GET git/deploy-hook` gives the hook's `created_at`.
 */
final class GitPageEngineDeploysTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** 2026-10-14 09:00:00 UTC, before the hook. */
    private const int BEFORE_HOOK = 1791968400;

    /** 2026-10-14 10:15:00 UTC. */
    private const int FIRST_HOOK_DEPLOY = 1791972900;

    /** 2026-10-14 11:15:00 UTC. */
    private const int SECOND_HOOK_DEPLOY = 1791976500;

    private const string HOOK_CREATED = '2026-10-14T10:00:00+00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        return $this->syncedApplication($user, 'site1', [
            'details' => ['git_repo' => 'https://github.com/acme/site', 'git_branch' => 'main'],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $deploys
     * @param  array<string, mixed>  $hook
     */
    private function fakeEngine(array $deploys, array $hook): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/GitController.php:86 -> GitController::status
            'engine.example.com/api/projects/site1/git/status' => Http::response(['data' => [
                'connected' => true, 'repository_exists' => true, 'remote_url' => 'https://github.com/acme/site',
                'branch' => 'main', 'dirty' => false, 'commits_ahead' => 0, 'commits_behind' => 0,
            ]]),
            // Engine: core/app/Http/Controllers/User/DeployHookController.php:158-163 -> show (DeployHookActions.php:54-68)
            'engine.example.com/api/projects/site1/git/deploy-hook' => Http::response(['data' => $hook]),
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
            'engine.example.com/api/projects/site1/deploys' => Http::response(['data' => $deploys]),
            // Engine: core/app/Http/Controllers/User/GitController.php:247-248 -> commits
            'engine.example.com/api/projects/site1/git/commits*' => Http::response(['data' => [
                ['hash' => str_repeat('b', 40), 'short_hash' => 'bbbbbbb', 'subject' => 'Second push', 'author' => 'Dev', 'date' => '2026-10-14T11:10:00+00:00'],
                ['hash' => str_repeat('a', 40), 'short_hash' => 'aaaaaaa', 'subject' => 'First push', 'author' => 'Dev', 'date' => '2026-10-14T10:10:00+00:00'],
            ]]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function hook(): array
    {
        return [
            'url' => 'https://engine.test/api/hooks/deploy/abc',
            'path' => 'project',
            'created_at' => self::HOOK_CREATED,
            'updated_at' => self::HOOK_CREATED,
            'registered_url' => null,
            'url_changed_since_registration' => false,
            'tls' => ['state' => 'valid', 'warning' => null, 'instructions' => null],
            'deliveries' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function deploy(int $startedAt, string $commit, array $overrides = []): array
    {
        return $this->engineDeploy(array_merge([
            'id' => gmdate('Ymd-His', $startedAt).'-'.substr($commit, 0, 6),
            'started_at' => $startedAt,
            'finished_at' => $startedAt + 60,
            'commit' => $commit,
            'source' => 'hook',
            'trigger' => 'hook',
            'action' => null,
            'task_id' => null,
        ], $overrides));
    }

    private function operation(Application $application, string $action, string $createdAt, ?string $commit = null): void
    {
        (new GitOperation)->forceFill([
            'application_id' => $application->id,
            'action' => $action,
            'status' => GitOperation::STATUS_SUCCESS,
            'commit_hash' => $commit,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();
    }

    public function test_the_deploys_of_a_hook_made_through_the_api_show_on_the_git_page(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->operation($application, GitOperation::ACTION_CLONE, '2026-10-14 08:55:00');
        $this->fakeEngine([
            $this->deploy(self::SECOND_HOOK_DEPLOY, str_repeat('b', 40)),
            $this->deploy(self::FIRST_HOOK_DEPLOY, str_repeat('a', 40)),
            $this->deploy(self::BEFORE_HOOK, str_repeat('c', 40), ['source' => 'git', 'trigger' => 'api', 'action' => 'git_pull', 'task_id' => 41]),
        ], $this->hook());

        foreach ([1, 2] as $read) {
            $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:37
                ->getJson("/api/projects/{$application->id}/git")
                ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/GitView.vue:606 (`last_deployed_commit_hash`)
                ->assertJsonPath('data.last_deployed_commit_hash', str_repeat('b', 40))
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/GitView.vue:629 (`last_deployed_commit_message`)
                ->assertJsonPath('data.last_deployed_commit_message', 'Second push')
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/git-status.ts:22 (`last_deployed_at`, shown by GitView.vue:673)
                ->assertJsonPath('data.last_deployed_at', '2026-10-14T11:15:00.000000Z');
        }

        // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:43 (`/instances/{id}/git/logs`)
        $logs = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/git/logs")
            ->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/git-status.ts:45 (`item.commit_hash`, `item.action`, `item.status`)
        $rows = array_map(static fn (array $row): array => [$row['action'], $row['status'], $row['commit_hash']], $logs->json('data'));
        $this->assertSame([
            [GitOperation::ACTION_WEBHOOK_PULL, GitOperation::STATUS_SUCCESS, str_repeat('b', 40)],
            [GitOperation::ACTION_WEBHOOK_PULL, GitOperation::STATUS_SUCCESS, str_repeat('a', 40)],
            [GitOperation::ACTION_CLONE, GitOperation::STATUS_SUCCESS, null],
        ], $rows);
    }

    public function test_a_redeploy_moves_the_deployed_commit_and_time(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->operation($application, GitOperation::ACTION_PULL, '2026-10-14 10:00:00', str_repeat('a', 40));
        $application->forceFill(['git_last_commit_hash' => str_repeat('a', 40), 'git_last_commit_message' => 'First push'])->save();
        $this->fakeEngine([
            $this->deploy(self::SECOND_HOOK_DEPLOY, str_repeat('b', 40), ['source' => 'git', 'trigger' => 'api', 'action' => 'redeploy', 'task_id' => 42]),
        ], []);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:37
            ->getJson("/api/projects/{$application->id}/git")
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/GitView.vue:606 (`last_deployed_commit_hash`)
            ->assertJsonPath('data.last_deployed_commit_hash', str_repeat('b', 40))
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/git-status.ts:22 (`last_deployed_at`, shown by GitView.vue:673)
            ->assertJsonPath('data.last_deployed_at', '2026-10-14T11:15:00.000000Z');
    }

    public function test_a_panel_pull_newer_than_the_engines_last_deploy_keeps_its_commit(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->operation($application, GitOperation::ACTION_PULL, '2026-10-14 12:00:00', str_repeat('d', 40));
        $application->forceFill(['git_last_commit_hash' => str_repeat('d', 40), 'git_last_commit_message' => 'Pulled'])->save();
        $this->fakeEngine([
            $this->deploy(self::SECOND_HOOK_DEPLOY, str_repeat('b', 40), ['source' => 'git', 'trigger' => 'api', 'action' => 'redeploy', 'task_id' => 42]),
        ], []);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:37
            ->getJson("/api/projects/{$application->id}/git")
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/GitView.vue:606 (`last_deployed_commit_hash`)
            ->assertJsonPath('data.last_deployed_commit_hash', str_repeat('d', 40))
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/GitView.vue:629 (`last_deployed_commit_message`)
            ->assertJsonPath('data.last_deployed_commit_message', 'Pulled')
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/git-status.ts:22 (`last_deployed_at`, shown by GitView.vue:673)
            ->assertJsonPath('data.last_deployed_at', '2026-10-14T12:00:00.000000Z');
    }

    public function test_an_auto_deploy_project_leaves_its_hook_deploys_to_the_scheduled_follower(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill([
            'git_token' => 'ghp_token',
            'git_provider' => 'github',
            'git_webhook_id' => '555',
            'git_hook_deploy_id' => gmdate('Ymd-His', self::BEFORE_HOOK).'-cccccc',
        ])->save();
        $this->fakeEngine([
            $this->deploy(self::FIRST_HOOK_DEPLOY, str_repeat('a', 40)),
            $this->deploy(self::BEFORE_HOOK, str_repeat('c', 40)),
        ], $this->hook());

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:37
            ->getJson("/api/projects/{$application->id}/git")
            ->assertOk();

        // Its notification and log row come from the follower's next run.
        $this->assertSame(0, GitOperation::query()->where('application_id', $application->id)->count());
        $this->assertSame(gmdate('Ymd-His', self::BEFORE_HOOK).'-cccccc', $application->fresh()?->git_hook_deploy_id);
    }
}
