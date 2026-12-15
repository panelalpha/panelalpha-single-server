<?php

namespace PanelAlpha\ClientArea\Containers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\Response;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\EngineClient\Api\ContainersApi;
use PanelAlpha\EngineClient\EngineHealth;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Container operations across the virtual service's accounts.
 * In single-server the service's accounts are the user's projects; every
 * Engine call goes through ContainersApi here, so the controller only
 * orchestrates.
 */
final class ContainerService
{
    public function __construct(
        private readonly ApplicationRepository $applications,
        private readonly EngineHealth $health,
    ) {}

    /**
     * One group per container (DinD) project, each with its containers; with
     * `$accountId` only that project is asked, as each one costs an Engine call. A
     * project the Engine refuses is reported and skipped, never failing the
     * list. An Engine that does not answer is asked
     * once; with no group left the list answers the Engine-down 503.
     *
     * @return list<array{application: Application, containers: list<array<string, mixed>>}>
     *
     * @throws EngineUnavailableException
     */
    public function groupsFor(Authenticatable $user, ?int $accountId = null, ?HostingService $service = null): array
    {
        $groups = [];
        /** @var array<int, true> $unavailable */
        $unavailable = [];
        $timeout = null;

        // Polled every 15 s: read the mirror, never sync.
        $applications = array_values($this->applications->forUser($user, refresh: false)->all());
        if ($service !== null) {
            // Only the service's own projects.
            $applications = app(ServiceDirectory::class)->applicationsOf($service, $applications);
        }

        foreach ($applications as $application) {
            if (! $application->isContainer() || ($accountId !== null && $application->id !== $accountId)) {
                continue;
            }

            $engineId = $application->engine_id;
            $containers = [];

            if (! isset($unavailable[$engineId])) {
                if ($this->health->isDown($engineId)) {
                    $unavailable[$engineId] = true;
                } else {
                    try {
                        $containers = (new ContainersApi($application->engine()))->list($application->engineProject());
                    } catch (EngineUnavailableException $e) {
                        $unavailable[$engineId] = true;
                        $timeout ??= $e;
                    } catch (EngineException $e) {
                        report($e);
                    }
                }
            }

            $groups[] = ['application' => $application, 'containers' => $containers];
        }

        if ($groups !== [] && $this->everyGroupUnavailable($groups, $unavailable)) {
            throw $timeout ?? new EngineUnavailableException('The Engine did not answer; no containers call was made.', transport: true);
        }

        if ($timeout !== null) {
            report($timeout);
        }

        return $groups;
    }

    /**
     * @param  list<array{application: Application, containers: list<array<string, mixed>>}>  $groups
     * @param  array<int, true>  $unavailable
     */
    private function everyGroupUnavailable(array $groups, array $unavailable): bool
    {
        foreach ($groups as $group) {
            if (! isset($unavailable[$group['application']->engine_id])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function projectAction(Application $application, array $params): Response
    {
        return self::refusingNonContainerProject(
            fn (): Response => (new ContainersApi($application->engine()))->projectAction($application->engineProject(), $params),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function serviceAction(Application $application, string $container, array $params): Response
    {
        return self::refusingNonContainerProject(
            fn (): Response => (new ContainersApi($application->engine()))->serviceAction($application->engineProject(), $container, $params),
        );
    }

    /** The answer to an action on a project that does not run in its own containers (as the container logs answer it). */
    public const NOT_A_CONTAINER_PROJECT = 'Container actions are available for container projects only.';

    /**
     * The Engine answers 403 for a container action on a project that is not
     * a container project (`ContainerController::refuseNonContainerProject`).
     * That is the project's state, not an Engine failure, so it is no 502.
     *
     * @param  callable(): Response  $call
     */
    private static function refusingNonContainerProject(callable $call): Response
    {
        try {
            return $call();
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 403) {
                throw ValidationException::withMessages([self::NOT_A_CONTAINER_PROJECT]);
            }

            throw $e;
        }
    }

    public function logs(Application $application, string $container, int $lines): string
    {
        return (new ContainersApi($application->engine()))->logs($application->engineProject(), $container, $lines);
    }
}
