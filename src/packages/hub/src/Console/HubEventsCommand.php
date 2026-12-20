<?php

namespace PanelAlpha\Hub\Console;

use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use PanelAlpha\Hub\HubClient;
use PanelAlpha\Hub\HubEvents;
use PanelAlpha\Hub\HubPairing;
use Throwable;

/**
 * Delivers the recorded monitoring events to PanelAlpha Hub (contract §6a),
 * every minute while the panel is paired, oldest first in batches of 200. An
 * event stays until the Hub took it. The Hub refuses a batch whole when one
 * event fails (422): the events it names are dropped so they cannot hold back
 * the ones after them, and the rest go again without them.
 */
final class HubEventsCommand extends Command
{
    /** Batches per run: a long outage drains over a few minutes, not in one burst. */
    private const int MAX_BATCHES = 5;

    protected $signature = 'hub:events';

    protected $description = 'Send the recorded monitoring events to PanelAlpha Hub when the panel is connected';

    public function handle(HubClient $hub, HubPairing $pairing, HubEvents $events): int
    {
        if (! $pairing->isPaired()) {
            $events->pending();
            $this->info('Not connected to PanelAlpha.');

            return self::SUCCESS;
        }

        $sent = 0;
        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $batch = $events->pending();
            if ($batch === []) {
                break;
            }

            $response = $this->send($hub, $batch);
            if ($response === null) {
                return self::FAILURE;
            }
            $stop = $this->stopFor($response, $pairing, $events);
            if ($stop !== null) {
                return $stop;
            }
            if ($response->status() === 422) {
                $this->dropRefused($response, $batch, $events);

                continue;
            }

            $events->forget(array_keys($batch));
            $sent += count($batch);
        }

        $this->info("{$sent} event(s) sent.");

        return self::SUCCESS;
    }

    /**
     * Logs the exception's class only: a transport message may carry the request URL.
     *
     * @param  array<int, array<string, mixed>>  $batch
     */
    private function send(HubClient $hub, array $batch): ?Response
    {
        try {
            return $hub->events(array_values($batch));
        } catch (Throwable $e) {
            Log::warning('PanelAlpha Hub events failed', ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * The exit code when the run must end: a 401 for the server clock leaves
     * the events waiting for a corrected clock, as for a Hub that cannot be
     * reached; any other 401 means the connection was removed. A failure
     * other than a 422 is logged without the body or the headers, which hold
     * the signature.
     */
    private function stopFor(Response $response, HubPairing $pairing, HubEvents $events): ?int
    {
        $skew = $pairing->clockSkew();
        if ($response->status() === 401 && $skew !== null) {
            Log::warning('PanelAlpha Hub refused the events for the server clock', ['clock_skew_seconds' => $skew]);
            $this->warn(HubClient::clockMessage($skew));

            return self::FAILURE;
        }
        if ($response->status() === 401) {
            $events->pending();
            $this->warn('PanelAlpha no longer knows this panel, the connection was removed.');

            return self::SUCCESS;
        }
        if (! $response->successful() && $response->status() !== 422) {
            Log::warning('PanelAlpha Hub rejected the events', [
                'status' => $response->status(),
                'error' => is_string($response->json('error')) ? $response->json('error') : '',
            ]);

            return self::FAILURE;
        }

        return null;
    }

    /**
     * The Hub took none of the batch. The events it names are dropped and the
     * rest go again in the next pass, a body without them; a batch it refuses
     * as a whole is dropped.
     *
     * @param  array<int, array<string, mixed>>  $batch
     */
    private function dropRefused(Response $response, array $batch, HubEvents $events): void
    {
        $fields = HubClient::refusedFields($response);
        $refused = self::refusedRows(array_keys($batch), $fields);
        Log::warning('PanelAlpha Hub refused a batch of events', [
            'count' => count($batch),
            'dropped' => count($refused),
            'fields' => $fields,
        ]);
        $events->forget($refused);
    }

    /**
     * The rows of the events a 422 names (`events.3.event_type` is the batch's
     * fourth); every row when it names none of them, so the same body is never
     * sent again.
     *
     * @param  list<int>  $rows  the batch's row ids, in the order sent
     * @param  list<string>  $fields
     * @return list<int>
     */
    private static function refusedRows(array $rows, array $fields): array
    {
        $refused = [];
        foreach ($fields as $field) {
            if (preg_match('/^events\.(\d+)\./', $field, $m) === 1 && isset($rows[(int) $m[1]])) {
                $refused[$rows[(int) $m[1]]] = $rows[(int) $m[1]];
            }
        }

        return $refused === [] ? $rows : array_values($refused);
    }
}
