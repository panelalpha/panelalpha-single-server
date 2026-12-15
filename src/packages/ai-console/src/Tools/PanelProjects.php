<?php

namespace PanelAlpha\AiConsole\Tools;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\OnboardingGate;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineException;

/**
 * What the panel tools share: the user's services and the checks the Client
 * Area's create requests make before anything is created (the
 * `privilege-user:service.create_instance` route middleware, one of the
 * user's services, the plan's project types), and the console token's reach
 * of the project once it exists.
 */
final class PanelProjects
{
    /** The user-level privilege the onboarding create routes check (`routes/api.php`, `routes/hosting.php`). */
    public const string CREATE_PRIVILEGE = 'service.create_instance';

    public const string NO_PRIVILEGE = 'You do not have permission to create projects.';

    public const string NOT_YOUR_SERVICE = 'This is not one of your hosting services. Call panel_services_list for their ids.';

    public const string NO_SERVICE = 'None of your hosting services allows this project type.';

    public const string SEVERAL_SERVICES = 'Several of your hosting services allow this project type: ask the user which one and pass its service_id.';

    public const string LIMIT_REACHED = 'This hosting service has reached its project limit.';

    public function __construct(
        private readonly AccessResolver $access,
        private readonly ServiceDirectory $services,
        private readonly ServiceOnboarding $onboarding,
        private readonly OnboardingGate $gate,
        private readonly ApplicationRepository $applications,
        private readonly EngineResolver $engines,
    ) {}

    /**
     * The service a create goes to, checked as the Client Area checks it: the
     * privilege, one of the user's services (the named one, else the only one
     * that allows the type), the plan's project type and its project limit.
     *
     * @param  ServiceOnboarding::TYPE_*  $type
     *
     * @throws ValidationException
     */
    public function serviceFor(PanelUser $user, ?int $serviceId, string $type): HostingService
    {
        if (! $this->access->allowsUser($user, self::CREATE_PRIVILEGE)) {
            throw ValidationException::withMessages(['service_id' => [self::NO_PRIVILEGE]]);
        }

        if ($serviceId !== null) {
            $service = $this->services->findForUser($user, $serviceId);
            if ($service === null) {
                throw ValidationException::withMessages(['service_id' => [self::NOT_YOUR_SERVICE]]);
            }
        } else {
            $eligible = array_values(array_filter(
                $this->services->forUser($user),
                fn (HostingService $service): bool => $this->onboarding->allowsProjectType($service, $type),
            ));
            if ($eligible === []) {
                throw ValidationException::withMessages(['service_id' => [self::NO_SERVICE]]);
            }
            if (count($eligible) > 1) {
                throw ValidationException::withMessages(['service_id' => [self::SEVERAL_SERVICES]]);
            }
            $service = $eligible[0];
        }

        $this->gate->assertProjectType($service, $type);

        $limit = $service->projectLimit;
        if ($limit !== null && $this->liveProjectCount($user, $service) >= $limit) {
            throw ValidationException::withMessages(['service_id' => [self::LIMIT_REACHED]]);
        }

        return $service;
    }

    /**
     * The user's services as the agent reads them.
     *
     * @return list<array<string, mixed>>
     */
    public function describeServices(PanelUser $user): array
    {
        $types = [ServiceOnboarding::TYPE_WORDPRESS, ServiceOnboarding::TYPE_GIT, ServiceOnboarding::TYPE_FILES];
        $mayCreate = $this->access->allowsUser($user, self::CREATE_PRIVILEGE);
        $bases = null;

        $answer = [];
        foreach ($this->services->forUser($user) as $service) {
            $home = $this->onboarding->homeFields($service);
            // Community offers a free subdomain of the Engine's sites base; a plan
            // names its own bases (as the `/home` payload the wizard reads).
            $serviceBases = $home['onboarding']['subdomain_bases'] ?? ($bases ??= $this->sitesBaseDomains());

            $answer[] = [
                'service_id' => $service->id,
                'name' => $service->planName,
                'status' => $service->status,
                'is_trial' => $service->isTrial,
                'project_limit' => $service->projectLimit,
                'project_count' => $this->liveProjectCount($user, $service),
                'may_create_projects' => $mayCreate,
                'project_types' => array_values(array_filter($types, fn (string $type): bool => $this->onboarding->allowsProjectType($service, $type))),
                'wordpress' => [
                    'domain_required' => $home['ask_for_domain'],
                    'site_name_required' => $home['ask_for_site_name'],
                    'free_subdomain_bases' => $serviceBases,
                ],
            ];
        }

        return $answer;
    }

    /**
     * The project as the create tools answer it.
     *
     * @return array<string, mixed>
     */
    public static function project(Application $application): array
    {
        return [
            'project_id' => $application->id,
            'name' => $application->engine_username,
            'domain' => $application->presentedDomain(),
            'status' => $application->status,
        ];
    }

    /** The service's live projects, counted as the `/home` payload counts `instance_count`. */
    private function liveProjectCount(PanelUser $user, HostingService $service): int
    {
        $mine = array_values($this->applications->forUser($user, refresh: false)->all());

        return count(array_filter(
            $this->services->applicationsOf($service, $mine),
            static fn (Application $application): bool => ! $application->isStaging(),
        ));
    }

    /**
     * The Engines' sites base domains (`system/info`), as the `/home`
     * payload's fallback names them.
     *
     * @return list<string>
     */
    private function sitesBaseDomains(): array
    {
        $bases = [];
        $read = false;
        foreach ($this->engines->engineIds() as $engineId) {
            try {
                $info = (new SystemApi($this->engines->forEngine($engineId)))->info();
            } catch (EngineException $e) {
                report($e);

                continue;
            }
            $read = true;
            foreach (SystemApi::freeSubdomainBasesFrom($info) as $base) {
                $bases[] = $base;
            }
        }

        // No Engine answered: the default base. An Engine that answered may
        // offer no free name at all (only `local` on its ladder).
        return $read ? array_values(array_unique($bases)) : ['panelalpha.online'];
    }
}
