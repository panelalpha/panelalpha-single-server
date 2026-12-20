<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Http\Presenters\AccountPresenter;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\AccountsApi;
use PanelAlpha\EngineClient\Api\ContainersApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;

/**
 * The cron jobs of one server account (the Engine project's crontab).
 */
final class CronJobService
{
    /**
     * Prefix of the per-project lock every cron create, update and delete
     * holds (+ the project id). An older Engine rewrites the whole crontab
     * per change without a lock, so parallel writes dropped each other's jobs.
     */
    public const string CRON_WRITE_LOCK = 'client-area:crontab:';

    /** Longer than a change holding it: the Engine call plus the list looks after a slow answer. */
    private const int CRON_WRITE_LOCK_SECONDS = 120;

    /** How long a change waits for the one before it, within the request's time. */
    private const int CRON_WRITE_WAIT_SECONDS = 30;

    public const string CRON_WRITE_BUSY = 'Another change of this project\'s cron jobs is still being saved. Try again in a moment.';

    public function __construct(private readonly AccountPresenter $accounts) {}

    /**
     * `meta.services`: the Compose services a container project's job
     * can run in, which the Add/Edit dialog offers; null on PHP hosting, whose
     * jobs name no service.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{services: list<string>|null}}
     */
    public function cronJobs(Application $application): array
    {
        return [
            'data' => $this->accounts->cronList((new AccountsApi($application->engine()))->cronJobs($application->engineProject())),
            'meta' => ['services' => $application->isContainer() ? $this->composeServices($application) : null],
        ];
    }

    /**
     * The new job as the list shows it (the Engine's `CronJobResource`), so a
     * client has its `hash` without listing again; null when the Engine
     * answers no job.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    public function createCronJob(Application $application, array $params): ?array
    {
        $params = $this->cronParams($params);

        return $this->cronWrite($application, fn (): ?array => $this->createCronJobNow($application, $params));
    }

    /**
     * The job as it is now: the Engine derives its `hash` from the job's line,
     * so an update changes it, and a client that goes on to edit or delete the
     * job needs the new one.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    public function updateCronJob(Application $application, string $hash, array $params): ?array
    {
        $params = $this->cronParams($params);

        return $this->cronWrite($application, fn (): ?array => $this->updateCronJobNow($application, $hash, $params));
    }

    public function deleteCronJob(Application $application, string $hash): void
    {
        $this->cronWrite($application, fn () => $this->deleteCronJobNow($application, $hash));
    }

    /**
     * Runs one change of the project's crontab while no other runs.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function cronWrite(Application $application, callable $change): mixed
    {
        try {
            return Cache::lock(self::CRON_WRITE_LOCK.$application->id, self::CRON_WRITE_LOCK_SECONDS)
                ->block(self::CRON_WRITE_WAIT_SECONDS, $change);
        } catch (LockTimeoutException) {
            abort(409, self::CRON_WRITE_BUSY);
        }
    }

    /**
     * The services of the project's containers (`GET E:/containers`), once
     * each, in the Engine's order. A project not deployed yet has none, and a
     * failed read leaves the list empty instead of failing the cron page.
     *
     * @return list<string>
     */
    private function composeServices(Application $application): array
    {
        try {
            $containers = (new ContainersApi($application->engine()))->list($application->engineProject());
        } catch (EngineRequestException|EngineUnavailableException) {
            return [];
        }

        $services = [];
        foreach ($containers as $container) {
            $service = $container['service'];
            if ($service !== '' && ! in_array($service, $services, true)) {
                $services[] = $service;
            }
        }

        return $services;
    }

    /**
     * The Engine writes one crontab change at a time, so a waiting create may
     * finish after the call timeout: a job the list then shows was created.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function createCronJobNow(Application $application, array $params): ?array
    {
        try {
            return $this->presentedCronJob((new AccountsApi($application->engine()))->createCronJob($application->engineProject(), $params));
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly()) {
                throw $e;
            }

            return $this->listedCronJob($application, $params) ?? throw $e;
        } catch (EngineRequestException $e) {
            if (! self::isEngineFault($e)) {
                throw $e;
            }

            return $this->listedCronJob($application, $params, looks: 1) ?? throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function updateCronJobNow(Application $application, string $hash, array $params): ?array
    {
        try {
            return $this->presentedCronJob((new AccountsApi($application->engine()))->updateCronJob($application->engineProject(), $hash, $params));
        } catch (EngineRequestException $e) {
            if (! self::isEngineFault($e)) {
                throw $e;
            }

            return $this->listedCronJob($application, $params, looks: 1) ?? throw $e;
        }
    }

    private function deleteCronJobNow(Application $application, string $hash): void
    {
        try {
            (new AccountsApi($application->engine()))->deleteCronJob($application->engineProject(), $hash);
        } catch (EngineRequestException $e) {
            if (! self::isEngineFault($e) || $this->listsCronJob($application, $hash) !== false) {
                throw $e;
            }
        }
    }

    /**
     * An Engine 5xx on a cron write. An older Engine writes the crontab and
     * then answers 503 "container … is not running" for a change it kept, so
     * the list is read once: a change it shows has succeeded (an edited job
     * is the answer, a deleted one is gone), one it does not keeps the
     * Engine's answer. Otherwise the user would add a duplicate job.
     */
    private static function isEngineFault(EngineRequestException $e): bool
    {
        return $e->engineStatus >= 500;
    }

    /**
     * The job the Engine's list shows with the command, service and five
     * fields of `$params`, as the list presents it; null when no look finds it.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function listedCronJob(Application $application, array $params, int $looks = ServerAccountService::ACCOUNT_LOOKUPS): ?array
    {
        $lookup = new AccountsApi($application->engine()->withTimeout(ServerAccountService::ACCOUNT_LOOKUP_TIMEOUT_SECONDS));

        return EngineLookups::first(
            fn (): ?array => $this->sameCronJob($lookup->cronJobs($application->engineProject()), $params),
            $looks,
            ServerAccountService::ACCOUNT_LOOKUP_PAUSE_SECONDS,
        );
    }

    /**
     * The listed job with the command, service and five fields of `$params`,
     * as the list presents it; null when none matches.
     *
     * @param  list<array<string, mixed>>  $jobs
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function sameCronJob(array $jobs, array $params): ?array
    {
        $fields = ['command', 'minute', 'hour', 'day_of_month', 'month', 'day_of_week'];
        foreach ($jobs as $job) {
            $job = $this->accounts->cron($job);
            $same = ($job['service'] ?? null) === ($params['service'] ?? null);
            foreach ($fields as $field) {
                $same = $same && trim(Payload::string($job[$field] ?? null)) === trim(Payload::string($params[$field] ?? null));
            }
            if ($same) {
                return $job;
            }
        }

        return null;
    }

    /**
     * `CronJobResource` comes wrapped in `data`; the API annotation documents the bare job, so either is taken.
     *
     * @return array<string, mixed>|null
     */
    private function presentedCronJob(Response $response): ?array
    {
        $job = $response->json('data');
        if (! is_array($job) || ! isset($job['hash'])) {
            $job = $response->json();
        }

        return is_array($job) && isset($job['hash']) ? $this->accounts->cron(Payload::object($job)) : null;
    }

    /**
     * A job without a service sends none: the Engine refuses the field on PHP
     * hosting, and on a container project it answers its own `service` 422.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function cronParams(array $params): array
    {
        if (($params['service'] ?? null) === null) {
            unset($params['service']);
        }

        return $params;
    }

    /**
     * Whether the Engine's list holds the job with this hash; null when the
     * list cannot be read.
     */
    private function listsCronJob(Application $application, string $hash): ?bool
    {
        try {
            $jobs = (new AccountsApi($application->engine()->withTimeout(ServerAccountService::ACCOUNT_LOOKUP_TIMEOUT_SECONDS)))->cronJobs($application->engineProject());
        } catch (EngineException) {
            return null;
        }
        foreach ($jobs as $job) {
            if ($this->accounts->cron($job)['hash'] === $hash) {
                return true;
            }
        }

        return false;
    }
}
