<?php

namespace App\Support;

use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\QueueRoutes;

/**
 * Queued broadcasts (the broadcast events and the notifications' `broadcast`
 * channel) run on a queue with a worker of their own
 * (src/config/supervisord.conf, `queue-worker-broadcasts`), so a deploy burst
 * of them never holds up the notifications, sync and refresh jobs.
 *
 * That worker takes no job while the websocket server refuses connections: a
 * broadcast queued while Reverb is still starting (a container restart) waits
 * for it instead of failing for good.
 */
final class BroadcastQueue
{
    public const string NAME = 'broadcasts';

    /** How long an answering websocket server is not asked again. */
    private const int UP_SECONDS = 5;

    private const float CONNECT_TIMEOUT_SECONDS = 1.0;

    /** @var array<string, int> when each websocket address last answered */
    private static array $upAt = [];

    /**
     * A broadcast names no queue of its own, so the route decides it.
     */
    public static function route(QueueRoutes $routes): void
    {
        $routes->set(ShouldBroadcast::class, self::NAME);
    }

    /**
     * The worker loop's listener: false pauses the broadcast worker for its
     * `--sleep` while the websocket server does not answer; null lets every
     * worker go on (and the other `Looping` listeners run).
     */
    public static function holdWhileUnreachable(Looping $event): ?bool
    {
        if ($event->queue !== self::NAME) {
            return null;
        }

        $address = self::address();
        if ($address === null) {
            return null;
        }

        $now = time();
        if (isset(self::$upAt[$address]) && $now - self::$upAt[$address] < self::UP_SECONDS) {
            return null;
        }

        $socket = @stream_socket_client('tcp://'.$address, $errno, $error, self::CONNECT_TIMEOUT_SECONDS);
        if ($socket === false) {
            unset(self::$upAt[$address]);

            return false;
        }
        fclose($socket);
        self::$upAt[$address] = $now;

        return null;
    }

    /**
     * The Reverb server the broadcaster posts to (`host:port`); null when the
     * panel broadcasts through anything else.
     */
    private static function address(): ?string
    {
        if (config('broadcasting.default') !== 'reverb') {
            return null;
        }

        $host = config('broadcasting.connections.reverb.options.host');
        $port = config('broadcasting.connections.reverb.options.port');
        if (! is_string($host) || $host === '' || ! is_numeric($port)) {
            return null;
        }

        return (str_contains($host, ':') ? '['.$host.']' : $host).':'.(int) $port;
    }
}
