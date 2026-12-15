<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Whether the Engine has a queued or running task, for the Client Area's
 * admin-area menu badge (`single_server.has_running_tasks`). `/home` reads the
 * cache only; the scheduler refreshes it from `GET /tasks`, and an unreachable
 * Engine records "not running" so the badge does not stick on a stale value.
 */
final class EngineRunningTasks
{
    /**
     * How long a cached answer counts as fresh. The badge is only advisory, so
     * the scheduler does not re-ask the Engine more than once a minute.
     */
    private const TTL_SECONDS = 30;

    public function __construct(private readonly EngineResolver $engines) {}

    /**
     * Read only the cache – `/home` must never call the Engine. A missing,
     * failed or malformed entry answers false.
     */
    public function get(): bool
    {
        try {
            $engineId = $this->engines->forEngine(EngineConnection::DEFAULT_ID)->connection()->id;
        } catch (EngineException) {
            return false;
        }

        $cached = Payload::object(Cache::get($this->key($engineId)));

        return ($cached['ok'] ?? null) === true && ($cached['running'] ?? null) === true;
    }

    /**
     * Refresh the cache from the Engine (scheduler only). A value younger than
     * the window is not fetched again; a failed refresh records "not running"
     * (the Engine-down answer).
     */
    public function refresh(): void
    {
        try {
            $client = $this->engines->forEngine(EngineConnection::DEFAULT_ID);
        } catch (EngineException) {
            return;
        }

        $key = $this->key($client->connection()->id);
        $cached = Payload::object(Cache::get($key));
        if (is_numeric($cached['fetched_at'] ?? null)
            && now()->getTimestamp() - (int) $cached['fetched_at'] < self::TTL_SECONDS
        ) {
            return;
        }

        try {
            $running = (new TasksApi($client))->hasActiveTasks();
        } catch (EngineException $e) {
            report($e);
            Cache::forever($key, ['ok' => false, 'fetched_at' => now()->getTimestamp()]);

            return;
        }

        Cache::forever($key, [
            'running' => $running,
            'ok' => true,
            'fetched_at' => now()->getTimestamp(),
        ]);
    }

    private function key(int $engineId): string
    {
        return 'host:engine-running-tasks:'.$engineId;
    }
}
