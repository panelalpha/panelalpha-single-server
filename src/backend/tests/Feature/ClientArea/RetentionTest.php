<?php

namespace Tests\Feature\ClientArea;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\GitOperation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Retention: activity_logs, notifications and git_operations are pruned past
 * their TTL. There is no `deploy_logs` retention: the Engine keeps its own
 * deploy logs, and the task tails keep their newest ten (`DeployHistoryTest`).
 */
class RetentionTest extends TestCase
{
    use RefreshDatabase;

    private function application(string $username = 'site1'): Application
    {
        return Application::query()->create([
            'engine_id' => 1,
            'engine_username' => $username,
            'domain' => 'site1.example.com',
            'status' => 'active',
        ]);
    }

    public function test_activity_logs_are_prunable_past_the_ttl(): void
    {
        config(['client-area.activity_retention_days' => 90]);

        $application = $this->application();
        $old = ActivityLog::query()->create(['application_id' => $application->id, 'action' => 'old', 'request_method' => 'POST']);
        $old->forceFill(['created_at' => now()->subDays(120)])->save();
        ActivityLog::query()->create(['application_id' => $application->id, 'action' => 'recent', 'request_method' => 'POST']);

        $this->artisan('model:prune', ['--model' => [ActivityLog::class]])->assertSuccessful();

        $this->assertSame(0, ActivityLog::query()->where('action', 'old')->count());
        $this->assertSame(1, ActivityLog::query()->where('action', 'recent')->count());
    }

    public function test_api_activity_logs_are_pruned_after_30_days(): void
    {
        $user = User::factory()->create();
        $row = static fn (string $name): ApiActivityLog => ApiActivityLog::query()->create([
            'kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'token_id' => 1, 'token_name' => $name,
            'user_id' => $user->id, 'engine_id' => 1, 'method' => 'GET', 'path' => '/projects', 'status' => '200', 'duration_ms' => 5,
        ]);
        $row('old')->forceFill(['created_at' => now()->subDays(31)])->save();
        $row('recent')->forceFill(['created_at' => now()->subDays(29)])->save();

        $this->artisan('model:prune', ['--model' => [ApiActivityLog::class]])->assertSuccessful();

        $this->assertSame(['recent'], ApiActivityLog::query()->pluck('token_name')->all());
    }

    public function test_the_api_activity_retention_follows_its_config(): void
    {
        config(['api-logs.retention_days' => 7]);
        $user = User::factory()->create();
        $row = static fn (string $name): ApiActivityLog => ApiActivityLog::query()->create([
            'kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_MCP, 'token_id' => 1, 'token_name' => $name,
            'user_id' => $user->id, 'engine_id' => 1, 'action' => 'project_list', 'status' => 'success', 'duration_ms' => 5,
        ]);
        $row('old')->forceFill(['created_at' => now()->subDays(8)])->save();
        $row('recent')->forceFill(['created_at' => now()->subDays(6)])->save();

        $this->artisan('model:prune', ['--model' => [ApiActivityLog::class]])->assertSuccessful();

        $this->assertSame(['recent'], ApiActivityLog::query()->pluck('token_name')->all());
    }

    public function test_an_api_activity_row_is_kept_for_exactly_its_retention(): void
    {
        Carbon::setTestNow('2026-11-25 12:00:00');
        $this->apiRow('at the limit', now()->subDays(30));
        $this->apiRow('a second past', now()->subDays(30)->subSecond());

        $this->artisan('model:prune', ['--model' => [ApiActivityLog::class]])->assertSuccessful();

        $this->assertSame(['at the limit'], ApiActivityLog::query()->pluck('token_name')->all());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusableRetentions(): array
    {
        return ['zero' => [0], 'negative' => [-5]];
    }

    #[DataProvider('unusableRetentions')]
    public function test_an_api_activity_retention_below_one_day_is_the_default(mixed $days): void
    {
        config(['api-logs.retention_days' => $days]);
        $this->apiRow('old', now()->subDays(ApiActivityLog::RETENTION_DAYS + 1));
        $this->apiRow('recent', now()->subDays(ApiActivityLog::RETENTION_DAYS - 1));

        $this->artisan('model:prune', ['--model' => [ApiActivityLog::class]])->assertSuccessful();

        $this->assertSame(['recent'], ApiActivityLog::query()->pluck('token_name')->all());
    }

    public function test_the_scheduled_api_activity_prune_runs_daily_and_prunes_only_the_old_rows(): void
    {
        config(['api-logs.retention_days' => 7]);
        $this->apiRow('old', now()->subDays(8));
        $this->apiRow('recent', now()->subDays(6));
        $this->apiRow('admin old', now()->subDays(8), ['user_id' => null, 'admin_id' => 3, 'token_type' => ApiActivityLog::TOKEN_ADMIN]);

        $event = collect($this->app->make(Schedule::class)->events())
            ->first(static fn ($event): bool => $event->description === 'prune-api-activity-logs');
        $this->assertNotNull($event, 'prune-api-activity-logs is not scheduled.');
        $this->assertSame('0 0 * * *', $event->expression);
        $this->assertFalse($event->withoutOverlapping);

        // The entry's own command, run in this process.
        $this->assertSame(1, preg_match("/ '?model:prune'? (.+)$/", (string) $event->command, $match), (string) $event->command);
        preg_match_all("/--model='([^']+)'/", $match[1], $models);
        $this->assertSame([ApiActivityLog::class], $models[1]);
        $this->artisan('model:prune', ['--model' => $models[1]])->assertSuccessful();

        $this->assertSame(['recent'], ApiActivityLog::query()->pluck('token_name')->all());
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function apiRow(string $name, \DateTimeInterface $at, array $columns = []): void
    {
        $user = User::query()->first() ?? User::factory()->create();
        ApiActivityLog::query()->create($columns + [
            'kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'token_id' => 1, 'token_name' => $name,
            'user_id' => $user->id, 'engine_id' => 1, 'method' => 'GET', 'path' => '/projects', 'status' => '200', 'duration_ms' => 5,
        ])->forceFill(['created_at' => $at])->save();
    }

    public function test_the_scheduled_prune_event_targets_prunable_models(): void
    {
        // The scheduler registers `model:prune --model=…` in routes/console.php
        // (the host's notifications), in the controller's provider (the
        // activity log and the git-operation log) and in panelalpha/api-logs' (the
        // API activity log), so each package prunes only its own models. `model:prune`
        // silently skips a class it cannot find, so every
        // scheduled model of every entry must exist *and* be prunable – a wrong
        // `App\Models\…` class would stay green otherwise.
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'model:prune'))
            ->values();

        $this->assertCount(3, $events, 'Expected the host, the controller and the API log model:prune entries (legacy has none).');

        $byName = [];
        foreach ($events as $event) {
            preg_match_all("/--model='([^']+)'/", (string) $event->command, $matches);
            $byName[(string) $event->description] = $matches[1];
        }

        $this->assertSame([
            'prune-api-activity-logs' => [ApiActivityLog::class],
            'prune-client-area-tables' => [ActivityLog::class, GitOperation::class],
            'prune-panel-tables' => [Notification::class],
        ], collect($byName)->sortKeys()->all());

        $models = array_merge(...array_values($byName));
        $this->assertNotEmpty($models, 'No --model value found in the scheduled model:prune commands.');

        foreach ($models as $model) {
            $this->assertTrue(class_exists($model), "{$model} does not exist; model:prune silently skips it.");
            $traits = class_uses_recursive($model);
            $this->assertTrue(
                in_array(Prunable::class, $traits, true) || in_array(MassPrunable::class, $traits, true),
                "{$model} is neither Prunable nor MassPrunable.",
            );
        }

        // The package model is the one that exists; the host-app name must not
        // come back.
        $this->assertContains('PanelAlpha\\ClientArea\\Models\\ActivityLog', $models);
        $this->assertContains('PanelAlpha\\ClientArea\\Models\\GitOperation', $models);
        $this->assertNotContains('App\\Models\\ActivityLog', $models);
    }

    public function test_the_scheduler_prunes_failed_jobs(): void
    {
        // failed_jobs is pruned by the scheduler, so a job that
        // somehow lands there does not pile up.
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'queue:prune-failed'));

        $this->assertNotNull($event, 'queue:prune-failed is not scheduled.');
    }

    public function test_notifications_are_prunable_past_the_ttl(): void
    {
        config(['notifications.retention_days' => 90]);

        $user = User::factory()->create();
        $old = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'user.instance.redeploy_finished',
            'data' => ['type' => 'user.instance.redeploy_finished'],
        ]);
        $old->forceFill(['created_at' => now()->subDays(120)])->save();
        $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'user.instance.redeploy_finished',
            'data' => ['type' => 'user.instance.redeploy_finished'],
        ]);

        $this->artisan('model:prune', ['--model' => [Notification::class]])->assertSuccessful();

        $this->assertSame(1, $user->notifications()->count());
    }

    /**
     * The notifications TTL is read from the host's `notifications` key, the
     * activity and git-operation TTLs from the controller's `client-area` key.
     * A non-default TTL proves the reader, which a test at the default cannot.
     *
     * @return array<string, array{string}>
     */
    public static function prunableModels(): array
    {
        return [
            'activity_logs' => ['client-area.activity_retention_days'],
            'notifications' => ['notifications.retention_days'],
            'git_operations' => ['client-area.git_operation_retention_days'],
        ];
    }

    #[DataProvider('prunableModels')]
    public function test_each_ttl_is_read_from_its_retention_config(string $key): void
    {
        config([$key => 10]);

        $application = $this->application();
        $user = User::factory()->create();
        $create = match ($key) {
            'client-area.activity_retention_days' => fn (string $action) => ActivityLog::query()->create(['application_id' => $application->id, 'action' => $action, 'request_method' => 'POST']),
            'notifications.retention_days' => fn (string $action) => $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => $action, 'data' => ['type' => $action]]),
            default => fn (string $action) => GitOperation::query()->create(['application_id' => $application->id, 'action' => $action, 'status' => GitOperation::STATUS_FAILED]),
        };
        $model = match ($key) {
            'client-area.activity_retention_days' => ActivityLog::class,
            'notifications.retention_days' => Notification::class,
            default => GitOperation::class,
        };
        $column = $model === Notification::class ? 'type' : 'action';

        // 20 days is inside every default TTL (90, 90, 30) but past the
        // configured 10, so only the configured value prunes it.
        $create('old')->forceFill(['created_at' => now()->subDays(20)])->save();
        $create('recent')->forceFill(['created_at' => now()->subDays(5)])->save();

        $this->artisan('model:prune', ['--model' => [$model]])->assertSuccessful();

        $this->assertSame(0, $model::query()->where($column, 'old')->count());
        $this->assertSame(1, $model::query()->where($column, 'recent')->count());
    }
}
