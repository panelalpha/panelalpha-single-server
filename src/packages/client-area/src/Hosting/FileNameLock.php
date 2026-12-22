<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineException;

/**
 * The lock on one name in a project's home, held from the check of that name
 * until the write that depends on it: the Engine's writes replace what is
 * there, so whatever another request wrote in between would be lost.
 */
final class FileNameLock
{
    /** With the wait for the project's files ({@see FileTreeGuard}) it stays under nginx's 60 s. */
    private const int WAIT_SECONDS = 15;

    /**
     * @param  string  $path  home-relative, normalized
     * @param  int  $seconds  how long the lock outlives a request that died holding it
     */
    public function on(int $applicationId, string $path, int $seconds = 120): Lock
    {
        return Cache::lock('file-manager:rename:'.$applicationId.':'.sha1($path), $seconds);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws LockTimeoutException when another request holds the name for too long
     * @throws EngineException what the change itself throws
     */
    public function inTurn(int $applicationId, string $path, callable $change): mixed
    {
        $lock = $this->on($applicationId, $path);
        $this->wait($lock);

        try {
            return $change();
        } finally {
            self::release($lock);
        }
    }

    /** @throws LockTimeoutException */
    public function wait(Lock $lock): void
    {
        $lock->block(max(0, Payload::int(config('client-area.file_manager_name_wait_seconds')) ?? self::WAIT_SECONDS));
    }

    /**
     * On a full disk the lock cannot be deleted either. The write has its answer by then, which that failure must not
     * replace; the lock runs out by itself.
     */
    public static function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (QueryException) {
        }
    }
}
