<?php

namespace PanelAlpha\ClientArea\Sync;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\ClientArea\Contracts\EngineAliases;
use PanelAlpha\ClientArea\Contracts\MirrorDeletionScope;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\ClientArea\Events\ProjectMirrored;
use PanelAlpha\ClientArea\Events\ProjectsUnmirrored;
use PanelAlpha\ClientArea\Jobs\Application\WatchStagingJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\EngineSyncState;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Support\NoEngineAliases;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\SelfProject;
use Throwable;

/**
 * Mirrors one Engine's project list into the `applications` table.
 *
 * Shared by every edition. The Engine is the source of truth for what exists;
 * the table adds stable panel ids and panel-only state. Ownership is NOT
 * decided here – Pro/Multi link users to applications in their own tables.
 *
 * Projects that disappeared from the Engine are deleted locally (cascading to
 * panel-only state). /projects/all is a complete list, so this is safe as long
 * as the call succeeded.
 *
 * The project type (`applications.type`) is the Engine's: every list and show
 * answer carries it as `app.type` (a classic project's stored `wordpress`
 * or `php`, a container's template kind). Every
 * mirror copies it: `wordpress` is WordPress, any other kind is custom, and a
 * missing or `null` one (not read yet) leaves the stored type as it is.
 */
final class ApplicationSynchronizer
{
    /** How long one sync may hold the Engine's sync lock. */
    private const SYNC_LOCK_SECONDS = 120;

    /** The status of a staging whose copy failed. */
    private const string STAGING_FAILED = 'failed';

    /**
     * The columns a mirror refreshes on an existing row: `name` / `site_name`
     * are panel-owned (set by the WP site name action), and `panel_created_at`
     * keeps the recording a row has.
     */
    private const array UPSERT_UPDATES = ['engine_project_id', 'domain', 'status', 'engine_payload', 'engine_created_at', 'synced_at', 'updated_at'];

    /**
     * @param  iterable<MirrorDeletionScope>  $deletionScopes  the tagged keep-row scopes
     */
    public function __construct(
        private readonly EngineResolver $engines,
        private readonly Cache $cache,
        private readonly iterable $deletionScopes = [],
        private readonly EngineAliases $aliases = new NoEngineAliases,
    ) {}

    /**
     * Sync now.
     *
     * @return array{upserted: int, deleted: int, inserted: list<string>} `inserted` are
     *         the usernames seen for the first time.
     *
     * @throws EngineException
     */
    public function sync(int $engineId): array
    {
        $listedBefore = self::highestRowId();
        $projects = self::customerProjects($engineId, $this->engines->forEngine($engineId)->listProjects());

        $now = Carbon::now();
        $stillCreating = $this->stillCreating($engineId);
        $stillFinishing = self::stillInstalling($engineId) + self::stillCopying($engineId);

        $result = DB::transaction(fn (): array => $this->mirrorList($engineId, $projects, $now, $stillCreating, $stillFinishing, $listedBefore));

        $this->announceSync($engineId, $result);

        $this->cache->put($this->freshnessKey($engineId), $now->getTimestamp(), $this->ttl());

        return $result;
    }

    /**
     * The highest row id before the Engine is asked for its list. Only rows
     * that existed then can be missing from it: a project created while the
     * list is read and the pending rows are checked gets a row after the list
     * was taken, and deleting it would lose a client's new project. The next
     * sync judges such a row.
     */
    private static function highestRowId(): int
    {
        return Payload::int(Application::query()->max('id')) ?? 0;
    }

    /**
     * Writes one Engine list into its rows, in one transaction.
     *
     * @param  list<array<string, mixed>>  $projects
     * @param  array<string, true>  $stillCreating
     * @param  array<string, true>  $stillFinishing
     * @return array{upserted: int, deleted: int, inserted: list<string>}
     */
    private function mirrorList(int $engineId, array $projects, Carbon $now, array $stillCreating, array $stillFinishing, int $listedBefore): array
    {
        $existing = Payload::strings(Application::query()
            ->where('engine_id', $engineId)
            ->pluck('engine_username')
            ->all());

        [$rows, $types] = $this->listedRows($engineId, $projects, $now, array_flip($existing), $stillCreating, $stillFinishing);

        if ($rows !== []) {
            self::refreshOrInsert($engineId, $rows, $existing);
        }

        self::storeTypes($engineId, $types);

        $deleted = $this->deleteUnlisted($engineId, array_keys($rows), $listedBefore);

        $this->linkStagings($engineId, $projects);
        self::inheritStagingTypes($engineId);
        self::recordSynced($engineId, $now);

        return ['upserted' => count($rows), 'deleted' => $deleted, 'inserted' => self::insertedUsernames($rows, $existing)];
    }

    /**
     * The rows of the listed projects by username, and the usernames by the
     * Engine's type.
     *
     * @param  list<array<string, mixed>>  $projects
     * @param  array<string, int>  $known  the usernames the panel knew before
     * @param  array<string, true>  $stillCreating
     * @param  array<string, true>  $stillFinishing
     * @return array{0: array<int|string, array<string, mixed>>, 1: array<string, list<string>>}
     */
    private function listedRows(int $engineId, array $projects, Carbon $now, array $known, array $stillCreating, array $stillFinishing): array
    {
        $mirroredByAlias = $this->mirroredByAliases($engineId);

        $rows = [];
        $types = [];
        foreach ($projects as $project) {
            $username = Payload::string($project['username'] ?? '');
            if ($username === '' || self::mirroredByAnotherRow($username, $known, $mirroredByAlias)) {
                continue;
            }
            $type = self::engineType($project);
            if ($type !== null) {
                $types[$type][] = $username;
            }
            $rows[$username] = self::holdPending(self::row($engineId, $username, $project, $now), $username, $stillCreating, $stillFinishing);
        }

        return [$rows, $types];
    }

    /**
     * Another server row of the same Engine has this project already: a second
     * row would be an ownerless copy of it.
     *
     * @param  array<string, int>  $known
     * @param  array<string, true>  $mirroredByAlias
     */
    private static function mirroredByAnotherRow(string $username, array $known, array $mirroredByAlias): bool
    {
        return ! isset($known[$username]) && isset($mirroredByAlias[$username]);
    }

    /**
     * A row the panel created stays `pending` while the Engine still runs a
     * task for it (see stillCreating()). Nor is a row `active` yet while the
     * panel still finishes it: a site whose WordPress the panel still installs
     * (the Engine's account is up, but it serves a placeholder until the
     * install ends, settleInstalled()), or a staging its watcher has not
     * finished (the copy may be done while its WordPress does not answer yet).
     * A staging whose copy failed stays `failed` (see copyFailed()).
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $stillCreating
     * @param  array<string, true>  $stillFinishing
     * @return array<string, mixed>
     */
    private static function holdPending(array $row, string $username, array $stillCreating, array $stillFinishing): array
    {
        if (isset($stillCreating[$username]) && $row['status'] !== self::STAGING_FAILED) {
            $row['status'] = 'pending';
        }
        if (isset($stillFinishing[$username]) && $row['status'] === 'active') {
            $row['status'] = 'pending';
        }

        return $row;
    }

    /**
     * @param  array<string, list<string>>  $types  the usernames by type
     */
    private static function storeTypes(int $engineId, array $types): void
    {
        foreach ($types as $type => $usernames) {
            self::storeType(
                Application::query()->where('engine_id', $engineId)->whereIn('engine_username', $usernames),
                $type,
            );
        }
    }

    /**
     * Deletes the rows the Engine no longer lists, except the ones a tagged
     * mirror-deletion scope keeps (the classic-onboarding replace).
     *
     * @param  list<int|string>  $listed
     */
    private function deleteUnlisted(int $engineId, array $listed, int $listedBefore): int
    {
        $delete = self::unlistedRows($engineId, $listed, $listedBefore);

        foreach ($this->deletionScopes as $scope) {
            $scope->apply($delete);
        }

        return Payload::int($delete->delete()) ?? 0;
    }

    /**
     * A staging copy is the live project's type (see inheritStagingType());
     * run after the link, so the Engine's list order cannot matter.
     */
    private static function inheritStagingTypes(int $engineId): void
    {
        self::stagingCopiesOfWordpress(Application::query()->where('engine_id', $engineId))
            ->update(['type' => Application::TYPE_WORDPRESS]);
    }

    /**
     * A successful sync is recorded even when the Engine has zero projects –
     * the persistent "never synced" marker.
     */
    private static function recordSynced(int $engineId, Carbon $now): void
    {
        EngineSyncState::query()->updateOrCreate(
            ['engine_id' => $engineId],
            ['synced_at' => $now],
        );
    }

    /**
     * The usernames this sync saw first. `array_keys()` turns a numeric Engine
     * username into an int key; the fresh names are cast back to strings so
     * `announceMirrored()`'s strict comparison against the string
     * `engine_username` column still marks the row created.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @param  list<string>  $existing
     * @return list<string>
     */
    private static function insertedUsernames(array $rows, array $existing): array
    {
        return array_values(array_map(
            static fn (mixed $username): string => Payload::string($username),
            array_diff(array_keys($rows), $existing),
        ));
    }

    /**
     * Announces every mirrored row (the Connect AI scopes follow a new one).
     * Rows the Engine no longer lists leave their owners' Connect AI scopes,
     * announced after the transaction like the mirror.
     *
     * @param  array{upserted: int, deleted: int, inserted: list<string>}  $result
     */
    private function announceSync(int $engineId, array $result): void
    {
        $this->announceMirrored($engineId, $result['inserted']);

        if ($result['deleted'] > 0) {
            ProjectsUnmirrored::dispatch($engineId);
        }
    }

    /**
     * The usernames the other server rows of this Engine already mirror.
     *
     * @return array<string, true>
     */
    private function mirroredByAliases(int $engineId): array
    {
        $aliases = $this->aliases->aliasesOf($engineId);
        if ($aliases === []) {
            return [];
        }

        $usernames = Application::query()->whereIn('engine_id', $aliases)->pluck('engine_username')->all();

        return array_fill_keys(Payload::strings($usernames), true);
    }

    /**
     * Mirror one Engine project (the response of `POST /projects` or
     * `/projects/{u}/clone`) without a full list sync, so a just-created project
     * has a local row the CA can be answered with.
     *
     * `$panelCreated` records that the panel asked the Engine for this project;
     * a row that exists keeps the recording it has.
     *
     * @param  array<string, mixed>  $project
     */
    public function mirror(int $engineId, array $project, bool $panelCreated = false): ?Application
    {
        $username = Payload::string($project['username'] ?? '');
        if ($username === '') {
            return null;
        }

        $existing = Application::query()
            ->where('engine_id', $engineId)
            ->where('engine_username', $username)
            ->first();
        $exists = $existing !== null;

        $now = Carbon::now();
        $row = self::row($engineId, $username, $project, $now) + ['panel_created_at' => $panelCreated ? $now : null];
        // A staging being copied stays `pending` until its watcher ends (stillCopying()).
        if ($existing?->isStagingCreating() === true && $row['status'] === 'active') {
            $row['status'] = 'pending';
        }

        self::refreshOrInsert($engineId, [$username => $row], $exists ? [$username] : []);

        $type = self::engineType($project);
        if ($type !== null) {
            self::storeType(
                Application::query()->where('engine_id', $engineId)->where('engine_username', $username),
                $type,
            );
        }

        $application = Application::query()
            ->where('engine_id', $engineId)
            ->where('engine_username', $username)
            ->first();

        if ($application !== null) {
            self::inheritStagingType($application);
            ProjectMirrored::dispatch($application->id, ! $exists);
        }

        return $application;
    }

    /**
     * Whether a successful `sync()` was ever recorded for this Engine – not
     * "the user has no projects": the marker
     * is written even for an Engine with zero projects, unlike
     * `applications.synced_at`.
     */
    public function hasSynced(int $engineId): bool
    {
        return EngineSyncState::query()
            ->where('engine_id', $engineId)
            ->whereNotNull('synced_at')
            ->exists();
    }

    /**
     * Sync unless a sync for this Engine happened within config('client-area.sync_ttl').
     *
     * A failed refresh is reported and the cached rows are served, so one
     * flaky Engine does not take the project list down. It is rethrown only
     * when there is nothing cached to fall back to.
     *
     * @return array{upserted: int, deleted: int, inserted: list<string>}|null null when the TTL skipped it
     *
     * @throws EngineException
     */
    public function syncIfStale(int $engineId): ?array
    {
        if ($this->ttl() > 0 && $this->cache->has($this->freshnessKey($engineId))) {
            return null;
        }

        // One sync per Engine at a time, so concurrent reads of a stale mirror
        // do not each run a full sync and hold every web worker. While another
        // request syncs, a mirror that was synced before is served as it is.
        $lock = $this->syncLock($engineId);
        if ($lock !== null && ! $lock->get()) {
            if ($this->hasSynced($engineId)) {
                return null;
            }
            $lock = null;
        }

        try {
            return $this->sync($engineId);
        } catch (EngineException $e) {
            if (! $this->hasSynced($engineId)) {
                throw $e;
            }
            report($e);

            return null;
        } finally {
            $lock?->release();
        }
    }

    /**
     * The lock one sync of an Engine holds (null when the cache store has no
     * locks). It expires on its own, so a sync that died cannot block the next.
     */
    private function syncLock(int $engineId): ?Lock
    {
        $store = $this->cache->getStore();

        return $store instanceof LockProvider ? $store->lock("user-application:engine:{$engineId}:syncing", self::SYNC_LOCK_SECONDS) : null;
    }

    /**
     * The Engine's projects without the ones that run a panel: the panel's own
     * project (whoever installed it, see Application::payloadRunsPanel) is
     * never mirrored, so no route can resolve it, and a row a previous version
     * imported for it is deleted as unlisted.
     *
     * @param  list<array<string, mixed>>  $projects
     * @return list<array<string, mixed>>
     */
    private static function customerProjects(int $engineId, array $projects): array
    {
        return array_values(array_filter(
            $projects,
            static fn (array $project): bool => ! SelfProject::matchesOn($engineId, Payload::nullableString($project['username'] ?? null))
                && ! Application::payloadRunsPanel($project),
        ));
    }

    /**
     * Write the mirrored rows: an existing row is updated with the mirror
     * columns, only a project the Engine lists for the first time is inserted.
     *
     * An upsert would do both in one statement, but SQLite's AUTOINCREMENT
     * spends a new id on every row it processes, also when the row only
     * changed, so the ids in the Client Area URLs would keep climbing.
     *
     * @param  array<int|string, array<string, mixed>>  $rows  by Engine username
     * @param  list<string>  $existing  the usernames the panel knew before
     */
    private static function refreshOrInsert(int $engineId, array $rows, array $existing): void
    {
        $known = array_flip($existing);
        $insert = [];

        foreach ($rows as $username => $row) {
            if (isset($known[$username])) {
                Application::query()
                    ->where('engine_id', $engineId)
                    ->where('engine_username', $username)
                    ->update(Arr::only($row, self::UPSERT_UPDATES));

                continue;
            }

            $insert[] = $row;
        }

        if ($insert !== []) {
            // A single-project mirror may have inserted the row between the
            // list and this write: the unique (engine_id, engine_username) keeps
            // the first one, as the upsert did.
            Application::query()->insertOrIgnore($insert);
        }
    }

    /**
     * One Engine project as its `applications` row.
     *
     * @param  array<string, mixed>  $project
     * @return array<string, mixed>
     */
    private static function row(int $engineId, string $username, array $project, Carbon $now): array
    {
        $createdAt = Payload::nullableString($project['created_at'] ?? null);

        return [
            'engine_id' => $engineId,
            'engine_username' => $username,
            'engine_project_id' => Payload::int($project['id'] ?? null),
            'name' => $project['name'] ?? null,
            'domain' => $project['domain'] ?? null,
            'status' => self::copyFailed($project) ? self::STAGING_FAILED : Payload::string($project['status'] ?? 'active'),
            'engine_payload' => json_encode($project),
            // An Engine `created_at` may carry a UTC offset; store the
            // instant as UTC so the datetime cast cannot drop it.
            'engine_created_at' => $createdAt !== null ? Carbon::parse($createdAt)->utc() : null,
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * A staging copy the Engine recorded failed keeps its `pending` status
     * until the Engine drops it, and the panel keeps the row after that: it is
     * `failed`, as {@see WatchStagingJob} records it, so no later sync turns
     * it back into a pending one.
     *
     * @param  array<string, mixed>  $project
     */
    private static function copyFailed(array $project): bool
    {
        $async = Payload::object(Payload::object($project['details'] ?? null)['async_status'] ?? null);

        return ($async['staging'] ?? null) === 'failed';
    }

    /**
     * The rows of an Engine its list no longer holds, among the ones that
     * existed before the list was read (`$listedBefore`, the highest id then).
     *
     * A staging whose copy is still running or whose creation the Engine
     * confirmed failed stays until the user retries or deletes it, even after
     * the Engine dropped the destination. A creating marker older than the
     * watcher cap plus its maximum backoff is stale (the watcher was lost) and
     * no longer keeps the row; at exactly STALE_AFTER_SECONDS the row goes,
     * matching Application::isStagingCreating.
     *
     * @param  list<int|string>  $listed  the usernames the Engine listed
     * @return Builder<Application>
     */
    private static function unlistedRows(int $engineId, array $listed, int $listedBefore): Builder
    {
        return Application::query()
            ->where('engine_id', $engineId)
            ->whereNotIn('engine_username', $listed)
            ->where('id', '<=', $listedBefore)
            ->where(function (Builder $query): void {
                $query->whereNull('staging_of_id')
                    ->orWhere(function (Builder $query): void {
                        $query->whereNull('staging_create_failed_at')
                            ->where(function (Builder $query): void {
                                $query->whereNull('staging_creating_at')
                                    ->orWhere('staging_creating_at', '<=', now()->subSeconds(WatchStagingJob::STALE_AFTER_SECONDS));
                            });
                    });
            });
    }

    /**
     * @param  list<array<string, mixed>>  $projects
     */
    private function linkStagings(int $engineId, array $projects): void
    {
        $ids = Application::query()->where('engine_id', $engineId)->pluck('id', 'engine_username');

        foreach ($projects as $project) {
            $username = Payload::string($project['username'] ?? '');
            if (! isset($ids[$username])) {
                continue;
            }
            $parent = Payload::nullableString($project['staging_of'] ?? null);
            Application::query()->whereKey($ids[$username])->update([
                'staging_of_id' => $parent !== null && isset($ids[$parent]) ? Payload::int($ids[$parent]) : null,
            ]);
        }
    }

    /**
     * Tell the listeners which rows this sync mirrored, and which are new.
     *
     * @param  list<string>  $inserted
     */
    private function announceMirrored(int $engineId, array $inserted): void
    {
        $mirrored = Application::query()
            ->where('engine_id', $engineId)
            ->get(['id', 'engine_username']);

        foreach ($mirrored as $application) {
            $applicationId = Payload::int($application->getAttribute('id'));
            if ($applicationId === null) {
                continue;
            }

            // A numeric Engine username would arrive as an int array key, so
            // read the column and guard the type instead of casting (the
            // inserted list is a list of strings).
            $username = Payload::nullableString($application->getAttribute('engine_username'));
            $created = $username !== null && in_array($username, $inserted, true);
            ProjectMirrored::dispatch($applicationId, $created);
        }
    }

    /**
     * The usernames of `pending` rows the Engine still runs a task for.
     *
     * A project's Engine `status` is its suspension state (`active` from the
     * start), so it says nothing about the create: calls fail while the create
     * task is still bringing the account up. A panel-created row stays
     * `pending` until the Engine has no queued or running task for it.
     *
     * One read per pending row: the Engine's `username` filter takes one name,
     * and an unfiltered list could cut a project's task off on a later page.
     *
     * A failed first read holds no row back (a permanently failing task read
     * would pin every pending row for ever); after a row was answered, the rows
     * not asked about stay `pending` rather than flip `active` on missing data.
     *
     * Engine: core/app/Http/Controllers/TaskController.php:91-135 -> index
     * (`status=active` = queued+running, `scope=all`, `username` filter,
     * paginated `{data, links, meta}` – `TaskSummaryCollection`).
     *
     * @return array<string, true>
     */
    private function stillCreating(int $engineId): array
    {
        $pending = array_values(array_filter(
            Payload::strings(Application::query()
                ->where('engine_id', $engineId)
                ->where('status', 'pending')
                ->pluck('engine_username')
                ->all()),
            static fn (string $username): bool => $username !== '',
        ));
        if ($pending === []) {
            return [];
        }

        $api = new TasksApi($this->engines->forEngine($engineId));
        $busy = [];
        foreach ($pending as $asked => $username) {
            try {
                $answer = $api->list([
                    'status' => 'active',
                    'scope' => 'all',
                    'username' => $username,
                    'per_page' => 1,
                ]);
            } catch (Throwable $e) {
                report($e);
                if ($asked === 0) {
                    return [];
                }

                // The first answer proved nothing is truncated for the rows it
                // covered; these were never asked about, so they stay pending.
                foreach (array_slice($pending, $asked) as $unconfirmed) {
                    $busy[$unconfirmed] = true;
                }

                return $busy;
            }

            if ($answer['tasks'] !== []) {
                $busy[$username] = true;
            }
        }

        return $busy;
    }

    /**
     * The `pending` rows of the Engine whose WordPress the panel is
     * installing ({@see WordPressInstall::IN_PROGRESS}): they stay `pending`
     * until the install ends, as the project the Engine installs itself does.
     *
     * @return array<string, true>
     */
    private static function stillInstalling(int $engineId): array
    {
        $usernames = Application::query()
            ->where('engine_id', $engineId)
            ->where('status', 'pending')
            ->whereHas('wordpressInstall', static fn (Builder $install): Builder => $install->where('status', WordPressInstall::IN_PROGRESS))
            ->pluck('engine_username')
            ->all();

        return array_fill_keys(Payload::strings($usernames), true);
    }

    /**
     * The stagings whose copy {@see WatchStagingJob} still follows (a creating
     * marker that is not stale): they stay `pending` until the watcher ends,
     * which waits for a copied WordPress to answer with its version, so the
     * staging turns `active` with its version in one step. A control panel's
     * staging reads `active` the moment its copy task ends; an Engine's too.
     *
     * @return array<string, true>
     */
    private static function stillCopying(int $engineId): array
    {
        $usernames = Application::query()
            ->where('engine_id', $engineId)
            ->whereNotNull('staging_creating_at')
            ->where('staging_creating_at', '>', now()->subSeconds(WatchStagingJob::STALE_AFTER_SECONDS))
            ->pluck('engine_username')
            ->all();

        return array_fill_keys(Payload::strings($usernames), true);
    }

    /**
     * A row the panel created, once the panel's own install on it finished:
     * the account is up (the install waited for the project's tasks and then
     * ran WP-CLI and MySQL calls in it), so the row stops being `pending` now,
     * together with `async_status.installation: finished`.
     *
     * A sync keeps the row `pending` while the Engine still lists any task of
     * the project (stillCreating()), so this takes the Engine's own status from
     * the last synced payload without waiting for the next sync.
     */
    public function settleInstalled(Application $application): void
    {
        $application->refresh();
        if ($application->status !== 'pending') {
            return;
        }

        $status = Payload::nullableString(($application->engine_payload ?? [])['status'] ?? null);
        $application->forceFill(['status' => $status !== null && $status !== '' ? $status : 'active'])->save();
    }

    /**
     * The panel type of the Engine's `app.type`: WordPress or custom, or null
     * while the Engine names none.
     *
     * @param  array<string, mixed>  $project
     */
    private static function engineType(array $project): ?string
    {
        $type = Payload::nullableString(Payload::object($project['app'] ?? null)['type'] ?? null);
        if ($type === null || $type === '') {
            return null;
        }

        return $type === Application::TYPE_WORDPRESS ? Application::TYPE_WORDPRESS : Application::TYPE_CUSTOM;
    }

    /**
     * Store the Engine's type, except that a project with a finished install the
     * panel made is `wordpress` whatever the Engine reads there: it detects
     * WordPress in the main domain's document root only, so an install into a
     * subdirectory reads back as `php`.
     *
     * @param  Builder<Application>  $query
     */
    private static function storeType(Builder $query, string $type): void
    {
        if ($type === Application::TYPE_WORDPRESS) {
            $query->update(['type' => $type]);

            return;
        }

        $installed = static fn (Builder $install): Builder => $install->where('status', WordPressInstall::FINISHED);

        (clone $query)->whereHas('wordpressInstall', $installed)->update(['type' => Application::TYPE_WORDPRESS]);
        $query->whereDoesntHave('wordpressInstall', $installed)->update(['type' => $type]);
    }

    /**
     * A staging copy is the live project's files and database, so it is the live
     * project's type too: the Engine reads a project's WordPress in the main
     * domain's document root only, so a copy of a subdirectory install reads
     * back as `php`.
     */
    private static function inheritStagingType(Application $application): void
    {
        if (! $application->isStaging()) {
            return;
        }

        $updated = self::stagingCopiesOfWordpress(Application::query()->whereKey($application->getKey()))
            ->update(['type' => Application::TYPE_WORDPRESS]);

        if ($updated > 0) {
            // The caller answers with this instance, not with a fresh read.
            $application->forceFill(['type' => Application::TYPE_WORDPRESS]);
        }
    }

    /**
     * The rows in `$query` that are a staging copy of a WordPress project.
     *
     * @param  Builder<Application>  $query
     * @return Builder<Application>
     */
    private static function stagingCopiesOfWordpress(Builder $query): Builder
    {
        return $query
            ->where(static function (Builder $copy): void {
                $copy->whereNull('type')->orWhere('type', '!=', Application::TYPE_WORDPRESS);
            })
            ->whereHas('stagingOf', static fn (Builder $live): Builder => $live->where('type', Application::TYPE_WORDPRESS));
    }

    private function freshnessKey(int $engineId): string
    {
        return "user-application:engine:{$engineId}:synced-at";
    }

    private function ttl(): int
    {
        return Payload::int(config('client-area.sync_ttl', 15)) ?? 15;
    }
}
