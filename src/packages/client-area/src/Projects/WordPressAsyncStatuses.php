<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * The panel-owned status rows of a project's queued WordPress actions (plugin
 * and theme installs and updates, the core update): one row per item, which
 * the CA shows while the action's job runs.
 */
final class WordPressAsyncStatuses
{
    public const string ITEM_BUSY = "The %s '%s' is already being %s. Wait until that has finished.";

    public const string CORE_BUSY = 'WordPress is already being updated. Wait until that update has finished.';

    /** Longer than the check and the write of a claim take. */
    private const int CLAIM_LOCK_SECONDS = 10;

    private const int CLAIM_WAIT_SECONDS = 5;

    /**
     * Whether the plugin or theme has a status row (a failed or stale install the list still shows).
     */
    public function exists(Application $application, string $type, string $name): bool
    {
        return $this->of($application, $type, $name)->exists();
    }

    /**
     * A queued or running install of the plugin or theme, younger than the job's own time limit: a row a dead worker
     * left behind does not block the delete for good.
     */
    public function installRunning(Application $application, string $type, string $name): bool
    {
        return $this->runningAction($application, $type, $name, 'install') !== null;
    }

    /**
     * Marks the action pending for its job, unless an action of the same item
     * is still queued or running: a second job would run WP-CLI on the same
     * files again and send its own "finished" notification. The check and the
     * write share a lock, so of two requests at once only one is queued.
     *
     * @return array{action: string, status: string, message: string|null}|null the item's row before, for {@see restore()}
     *
     * @throws EngineRequestException 409
     */
    public function claim(Application $application, string $type, string $name, string $action): ?array
    {
        $lock = Cache::lock('client-area:wordpress-action:'.$application->id.':'.$type.':'.sha1($name), self::CLAIM_LOCK_SECONDS);
        try {
            $lock->block(self::CLAIM_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw self::busy($type, $name, $action);
        }

        try {
            $running = $this->runningAction($application, $type, $name);
            if ($running !== null) {
                throw self::busy($type, $name, $running);
            }
            $row = $this->of($application, $type, $name)->first();
            $this->start($application, $type, $name, $action);

            return $row === null ? null : ['action' => $row->action, 'status' => $row->status, 'message' => $row->message];
        } finally {
            $lock->release();
        }
    }

    /**
     * Puts the item's row back as {@see claim()} found it, for an action that was not queued after all.
     *
     * @param  array{action: string, status: string, message: string|null}|null  $before
     */
    public function restore(Application $application, string $type, string $name, ?array $before): void
    {
        if ($before === null) {
            $this->forget($application, $type, $name);

            return;
        }

        $this->of($application, $type, $name)->update($before);
    }

    private function start(Application $application, string $type, string $name, string $action): void
    {
        if ($name === '') {
            return;
        }

        WordPressAsyncStatus::query()->updateOrCreate(
            ['application_id' => $application->id, 'type' => $type, 'name' => $name],
            ['action' => $action, 'status' => WordPressAsyncStatus::PENDING, 'message' => null],
        );
    }

    public function forget(Application $application, string $type, string $name): void
    {
        $this->of($application, $type, $name)->delete();
    }

    /**
     * The action of the item's queued or running job (only `$action`, when
     * given), younger than the job's own time limit: a row a dead worker left
     * behind blocks nothing for good.
     */
    private function runningAction(Application $application, string $type, string $name, ?string $action = null): ?string
    {
        return Payload::nullableString($this->of($application, $type, $name)
            ->when($action !== null, static fn (Builder $query) => $query->where('action', $action))
            ->whereIn('status', [WordPressAsyncStatus::PENDING, WordPressAsyncStatus::IN_PROGRESS])
            ->where('updated_at', '>=', now()->subSeconds(RunWordPressActionJob::TIMEOUT_SECONDS))
            ->value('action'));
    }

    private static function busy(string $type, string $name, string $action): EngineRequestException
    {
        return new EngineRequestException(409, $type === WordPressAsyncStatus::CORE
            ? self::CORE_BUSY
            : sprintf(self::ITEM_BUSY, $type, $name, $action === 'install' ? 'installed' : 'updated'));
    }

    /**
     * @return Builder<WordPressAsyncStatus>
     */
    private function of(Application $application, string $type, string $name): Builder
    {
        return WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', $type)
            ->where('name', $name);
    }
}
