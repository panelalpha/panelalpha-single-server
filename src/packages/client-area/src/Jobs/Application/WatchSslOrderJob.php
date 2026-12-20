<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Hosting\SslCertificateService;
use PanelAlpha\ClientArea\Models\Application;
use Throwable;

/**
 * Follows a certificate order whose Engine call did not answer in time
 * ({@see SslCertificateService::requestSslCert()}): the Engine goes on with the
 * HTTP-01 validation and the issuance. Every {@see POLL_SECONDS} it reads the
 * domain's installed certificate; once there is one, the open pages hear
 * `ssl-certificate-installed`, as after an order that finished in its call.
 * After {@see MAX_CHECKS} it stops: the page shows whatever the Engine holds
 * when it is next read.
 */
final class WatchSslOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const int POLL_SECONDS = 15;

    /** About ten minutes: a Let's Encrypt order that takes longer has failed. */
    public const int MAX_CHECKS = 40;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly int $applicationId,
        public readonly string $engineDomain,
        public readonly int $check = 1,
    ) {
        $this->onQueue('engine-tasks');
    }

    public function handle(SslCertificateService $certificates): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        try {
            if ($certificates->announceInstalledCertificate($application, $this->engineDomain)) {
                return;
            }
        } catch (Throwable $e) {
            report($e);
        }

        if ($this->check < self::MAX_CHECKS) {
            self::dispatch($this->applicationId, $this->engineDomain, $this->check + 1)->delay(now()->addSeconds(self::POLL_SECONDS));
        }
    }
}
