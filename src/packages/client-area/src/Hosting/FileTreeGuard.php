<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Keeps a file create from bringing back a folder that a delete removed while
 * the create ran: the Engine's write makes every missing folder above the file
 * again. A delete and a create's write take turns under one lock per project,
 * and a create refuses a folder removed after it began.
 */
final class FileTreeGuard
{
    /** Longer than a bulk delete may run. */
    private const int LOCK_SECONDS = 120;

    private const int WAIT_SECONDS = 30;

    /** Longer than a create may run, so a removal it overlapped is still on record. */
    private const int RECORD_SECONDS = 300;

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws LockTimeoutException when another change holds the project's files for too long
     */
    public function inTurn(int $applicationId, callable $change): mixed
    {
        $lock = Cache::lock('file-manager:tree:'.$applicationId, self::LOCK_SECONDS);
        $lock->block($this->waitSeconds());

        try {
            return $change();
        } finally {
            FileNameLock::release($lock);
        }
    }

    /** Records a home-relative path a delete removed; called in turn. */
    public function recordRemoved(int $applicationId, string $path): void
    {
        $now = microtime(true);
        $removed = array_filter($this->removed($applicationId), static fn (float $at): bool => $at > $now - self::RECORD_SECONDS);
        $removed[$path] = $now;
        Cache::put(self::recordKey($applicationId), $removed, self::RECORD_SECONDS);
    }

    /**
     * The folder at or above `$dir` a delete removed after `$since`, if any; called in turn.
     */
    public function removedSince(int $applicationId, string $dir, float $since): ?string
    {
        foreach ($this->removed($applicationId) as $path => $at) {
            $path = (string) $path;
            if ($at >= $since && ($dir === $path || str_starts_with($dir.'/', $path.'/'))) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @return array<string, float> path => when it was removed
     */
    private function removed(int $applicationId): array
    {
        $removed = [];
        foreach (Payload::object(Cache::get(self::recordKey($applicationId))) as $path => $at) {
            if (is_float($at)) {
                $removed[(string) $path] = $at;
            }
        }

        return $removed;
    }

    private static function recordKey(int $applicationId): string
    {
        return 'file-manager:removed:'.$applicationId;
    }

    private function waitSeconds(): int
    {
        $seconds = config('client-area.file_manager_tree_wait_seconds');

        return is_numeric($seconds) ? max(0, (int) $seconds) : self::WAIT_SECONDS;
    }
}
