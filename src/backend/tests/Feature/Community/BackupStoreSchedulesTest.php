<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\Community\Backups\BackupDefaults;
use PanelAlpha\Community\Jobs\DiscardUnusedBackupStores;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Community backup store and the schedules that use it:
 *
 * - removing the store moves the automatic backup schedules on it to the
 *   store backups go to now, so its container can be deleted;
 * - the hourly cleanup does the same for a store an earlier removal kept;
 * - spellings of one local directory (`/x/`, `/x//y`, `/x/./y`) share one
 *   Engine container;
 * - the defaults for new projects refuse `true` in their number fields.
 */
final class BackupStoreSchedulesTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $containers = [];

    private int $nextId = 10;

    /** @var array<string, array<string, mixed>> schedules by project username */
    private array $schedules = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->configureEngine();
        $this->actingAs(User::factory()->create());
        $this->fakeEngine([['id' => 2, 'name' => 'a-local', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/local', 'default' => true]]);
    }

    public function test_removing_the_store_moves_its_schedules_to_the_engines_default_and_deletes_it(): void
    {
        // CA: src/frontend/client-area/src/views/account/settings/backups/free-backups.api.ts:73 (the 422 messages are shown in the modal)
        $this->putJson('/api/community/backups/store', ['driver' => 'local', 'location' => '/opt/panelalpha/backups/fx27'])->assertOk();
        $this->project('site1', ['container_id' => 11, 'cron' => '15 3 * * 0', 'keep_last' => 9, 'files' => true, 'databases' => false, 'enabled' => true]);
        $this->project('site2', ['container_id' => 2, 'cron' => '0 4 * * *', 'keep_last' => 7, 'files' => true, 'databases' => true, 'enabled' => true]);

        // CA: src/frontend/client-area/src/views/account/settings/backups/free-backups.api.ts:73 (the store card's Remove)
        $response = $this->deleteJson('/api/community/backups/store');

        $response->assertOk();
        $this->assertSame('deleted', $response->json('cleanup.container'));
        $this->assertSame(['container_id' => 2, 'cron' => '15 3 * * 0', 'keep_last' => 9, 'files' => true, 'databases' => false, 'enabled' => true], $this->schedules['site1']);
        $this->assertSame(2, $this->schedules['site2']['container_id']);
        $this->assertCount(1, $this->scheduleWrites(), 'only the schedule on the removed store is written');
        $this->assertSame([2], array_column($this->containers, 'id'));
    }

    public function test_the_cleanup_moves_the_schedules_off_a_store_an_earlier_removal_kept(): void
    {
        $this->containers[] = ['id' => 11, 'name' => 'kept', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/fx27'];
        $defaults = app(BackupDefaults::class);
        $defaults->rememberStore(11, true);
        $defaults->forgetStore();
        $this->project('site1', ['container_id' => 11, 'cron' => '0 3 * * *', 'keep_last' => 7, 'files' => true, 'databases' => true, 'enabled' => true]);

        DiscardUnusedBackupStores::dispatchSync();

        $this->assertSame(2, $this->schedules['site1']['container_id']);
        $this->assertSame([2], array_column($this->containers, 'id'));
        $defaults->reload();
        $this->assertSame([], $defaults->createdStoreIds());
    }

    public function test_spellings_of_one_local_directory_reuse_its_container(): void
    {
        $this->containers[] = ['id' => 5, 'name' => 'x', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/x/'];

        foreach (['/opt/panelalpha/backups/x', '/opt/panelalpha/backups/x/', '/opt/panelalpha//backups/./x//'] as $location) {
            // CA: src/frontend/client-area/src/views/account/settings/backups/free-backups.api.ts:73 (the same directory, typed another way)
            $this->putJson('/api/community/backups/store', ['driver' => 'local', 'location' => $location])->assertOk();
        }
        // CA: src/frontend/client-area/src/views/account/settings/backups/free-backups.api.ts:73 (the default directory with a trailing slash)
        $this->putJson('/api/community/backups/store', ['driver' => 'local', 'location' => '/opt/panelalpha/backups/local/'])->assertOk();

        $this->assertSame([2, 5], array_column($this->containers, 'id'), 'no second container for a directory that has one');
        foreach ($this->containerCreates() as $request) {
            $this->assertStringNotContainsString('//', (string) $request['location']);
            $this->assertStringEndsNotWith('/', (string) $request['location']);
        }
    }

    public function test_the_defaults_refuse_true_in_their_number_fields(): void
    {
        foreach (['hour', 'day_of_week', 'day_of_month', 'keep_last'] as $field) {
            // CA: src/frontend/client-area/src/views/account/settings/backups/free-backups.api.ts:60 (the backups calls are added in Phase 3)
            $response = $this->putJson('/api/community/backups', [
                'auto_enable' => true, 'frequency' => 'weekly', 'hour' => 3, 'day_of_week' => 0, 'day_of_month' => 1, 'keep_last' => 7,
                $field => true,
            ]);

            $response->assertStatus(422);
            $this->assertArrayHasKey($field, (array) $response->json('errors'), $field);
        }
    }

    /**
     * @param  array<string, mixed>  $schedule
     */
    private function project(string $username, array $schedule): void
    {
        Application::query()->create(['engine_id' => 1, 'engine_username' => $username, 'status' => 'active']);
        $this->schedules[$username] = $schedule;
    }

    /**
     * A stateful fake of the Engine's backup containers and project schedules:
     * a container a schedule uses cannot be deleted.
     *
     * @param  list<array<string, mixed>>  $existing
     */
    private function fakeEngine(array $existing): void
    {
        $this->containers = $existing;
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> the schedules and the stores, answered per path by the helpers below
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (preg_match('#/projects/([^/]+)/backup-schedule$#', $path, $match) === 1) {
                return $this->scheduleAnswer($request, $match[1]);
            }

            return $this->containerAnswer($request, $path);
        });
    }

    private function scheduleAnswer(Request $request, string $username): mixed
    {
        if ($request->method() === 'PUT') {
            $this->schedules[$username] = [
                'container_id' => (int) $request['container'],
                'cron' => $request['cron'],
                'keep_last' => $request['keep_last'],
                'files' => $request['files'],
                'databases' => $request['databases'],
                'enabled' => $request['enabled'],
            ];
        }

        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> show / update
        return Http::response(['data' => $this->schedules[$username] ?? null]);
    }

    private function containerAnswer(Request $request, string $path): mixed
    {
        if ($request->method() === 'GET') {
            // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
            return Http::response(['data' => $this->containers]);
        }
        if (str_ends_with($path, '/test')) {
            // Engine: core/app/Http/Controllers/BackupContainerController.php:251 -> BackupContainerController::test
            return Http::response(['data' => ['ok' => true]]);
        }
        if ($request->method() === 'DELETE') {
            $id = (int) basename($path);
            if (in_array($id, array_column($this->schedules, 'container_id'), true)) {
                // Engine: core/app/Http/Controllers/BackupContainerController.php:194 -> BackupContainerController::destroy (a schedule still uses it)
                return Http::response(['message' => 'The backup container is in use.'], 409);
            }
            $this->containers = array_values(array_filter($this->containers, fn (array $c): bool => $c['id'] !== $id));

            // Engine: core/app/Http/Controllers/BackupContainerController.php:194 -> BackupContainerController::destroy
            return Http::response('', 204);
        }

        $container = ['id' => $this->nextId++, 'name' => $request['name'], 'driver' => $request['driver'], 'location' => $request['location']];
        $this->containers[] = $container;

        // Engine: core/app/Http/Controllers/BackupContainerController.php:79 -> BackupContainerController::store
        return Http::response(['data' => $container], 201);
    }

    /**
     * @return list<Request>
     */
    private function scheduleWrites(): array
    {
        return $this->recorded(static fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/backup-schedule'));
    }

    /**
     * The container creates that are a store, not the connection test's probe.
     *
     * @return list<Request>
     */
    private function containerCreates(): array
    {
        return $this->recorded(static fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/backup-containers')
            && ! str_starts_with((string) $request['name'], 'panel-store-test-'));
    }

    /**
     * @param  callable(Request): bool  $matches
     * @return list<Request>
     */
    private function recorded(callable $matches): array
    {
        return array_values(array_map(static fn (array $pair): Request => $pair[0], Http::recorded(static fn (Request $request): bool => $matches($request))->all()));
    }
}
