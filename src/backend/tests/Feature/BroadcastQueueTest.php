<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\SslCertificateInstalled;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectBackupsJob;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Broadcasts run on a queue and a worker of their own (src/config/supervisord.conf),
 * so a deploy burst does not hold up the sync and refresh jobs, and the worker
 * waits for Reverb, which starts after the workers on a container restart.
 */
final class BroadcastQueueTest extends TestCase
{
    public function test_a_broadcast_event_is_queued_on_the_broadcast_queue(): void
    {
        Queue::fake();

        event(new SslCertificateInstalled('user.0123456789abcdef', ['id' => 1]));

        Queue::assertPushedOn('broadcasts', BroadcastEvent::class);
        Queue::assertNotPushed(BroadcastEvent::class, static fn ($job, $queue): bool => $queue !== 'broadcasts');
    }

    public function test_a_notification_broadcast_is_queued_on_the_broadcast_queue(): void
    {
        Queue::fake();
        $user = new User;
        $user->id = 7;

        event(new BroadcastNotificationCreated($user, new class extends Notification {}, ['type' => 'user.instance.redeploy_finished']));

        Queue::assertPushedOn('broadcasts', BroadcastEvent::class);
    }

    public function test_a_job_keeps_its_own_queue(): void
    {
        Queue::fake();

        RefreshProjectBackupsJob::dispatch(1);

        Queue::assertPushedOn(RefreshProjectBackupsJob::QUEUE, RefreshProjectBackupsJob::class);
    }

    public function test_the_broadcast_worker_takes_no_job_while_reverb_does_not_answer(): void
    {
        $this->reverbOn($this->closedPort());

        $this->assertFalse(Event::until(new Looping('database', 'broadcasts')));
    }

    public function test_the_broadcast_worker_takes_jobs_once_reverb_answers(): void
    {
        $server = stream_socket_server('tcp://'.TestNetwork::LOOPBACK.':0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $this->reverbOn($this->portOf($server));

        try {
            $this->assertNull(Event::until(new Looping('database', 'broadcasts')));
        } finally {
            fclose($server);
        }
    }

    public function test_the_other_workers_never_wait_for_reverb(): void
    {
        $this->reverbOn($this->closedPort());

        foreach (['default', 'engine-tasks', 'sync,refresh'] as $queue) {
            $this->assertNotFalse(Event::until(new Looping('database', $queue)), $queue);
        }
    }

    private function reverbOn(int $port): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.options.host' => TestNetwork::LOOPBACK,
            'broadcasting.connections.reverb.options.port' => $port,
        ]);
    }

    /**
     * A local port nothing listens on.
     */
    private function closedPort(): int
    {
        $server = stream_socket_server('tcp://'.TestNetwork::LOOPBACK.':0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $port = $this->portOf($server);
        fclose($server);

        return $port;
    }

    /**
     * @param  resource  $server
     */
    private function portOf($server): int
    {
        $name = (string) stream_socket_get_name($server, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
