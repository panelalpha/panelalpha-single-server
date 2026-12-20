<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\OnboardingSharing;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * What the onboarding's create requests (install, deploy, deploy-key, the
 * WordPress import, a copy or a project from a backup) check against the user's service before they start, and
 * the shares they make once the project exists: one of the user's services
 * (else 404), the plan's project types and the onboarding's `shared_access`
 * ({@see OnboardingSharing}). Community allows every type and shares nothing.
 */
final class OnboardingGate
{
    /** Old `api/custom_validation.project_type_not_allowed` (custom_validation.php:104). */
    public const string TYPE_NOT_ALLOWED = 'This project type is not allowed on the selected plan.';

    /** A `domain_id` of one of the user's other services. */
    public const string DOMAIN_OF_ANOTHER_SERVICE = 'This domain belongs to another service.';

    public function __construct(
        private readonly ServiceDirectory $services,
        private readonly ServiceOnboarding $onboarding,
        private readonly OnboardingSharing $sharing,
        private readonly ApplicationRepository $applications,
    ) {}

    /**
     * One of the user's services, or 404 (Community: only the virtual service).
     */
    public function service(Authenticatable $user, int $serviceId): HostingService
    {
        $service = $this->services->findForUser($user, $serviceId);
        // An unknown or foreign service: "Not found", never an empty message.
        abort_if($service === null, 404, 'Not found');

        return $service;
    }

    /**
     * The project a create names in `domain_id` must be one of the service's
     * own, or it would be deployed on a plan the request did not name. A domain
     * the user cannot see is left to the create's own lookup (404).
     *
     * The mirrored rows are enough: the domain step wrote the row it names. An
     * inline Engine refresh mid-create could drop or change that row.
     *
     * @throws ValidationException
     */
    public function assertDomainOfService(Authenticatable $user, HostingService $service, mixed $domainId): void
    {
        $id = Payload::int($domainId);
        if ($id === null) {
            return;
        }

        $application = $this->applications->forUser($user, false)->first(static fn (Application $app): bool => $app->id === $id);
        if ($application === null) {
            return;
        }

        if ($this->services->applicationsOf($service, [$application]) === []) {
            throw ValidationException::withMessages(['domain_id' => [self::DOMAIN_OF_ANOTHER_SERVICE]]);
        }
    }

    /**
     * The old 422 (no field key) for a project type the plan does not allow.
     *
     * @param  ServiceOnboarding::TYPE_*  $type
     *
     * @throws ValidationException
     */
    public function assertProjectType(HostingService $service, string $type): void
    {
        if (! $this->onboarding->allowsProjectType($service, $type)) {
            throw ValidationException::withMessages([self::TYPE_NOT_ALLOWED]);
        }
    }

    /**
     * A project made from another one (a copy, a backup restored into a new
     * project) keeps its type, so the plan must allow that type as a create
     * there would: a WordPress project WordPress, any other one git or files.
     *
     * @throws ValidationException the old 422 of {@see self::assertProjectType()}
     */
    public function assertProjectTypeOf(HostingService $service, Application $project): void
    {
        if (! $this->allowsProjectOf($service, $project)) {
            throw ValidationException::withMessages([self::TYPE_NOT_ALLOWED]);
        }
    }

    /** Whether the plan of `$service` allows a project of `$project`'s type ({@see self::assertProjectTypeOf()}). */
    public function allowsProjectOf(HostingService $service, Application $project): bool
    {
        if ($project->type === Application::TYPE_WORDPRESS) {
            return $this->onboarding->allowsProjectType($service, ServiceOnboarding::TYPE_WORDPRESS);
        }

        return $this->onboarding->allowsProjectType($service, ServiceOnboarding::TYPE_GIT)
            || $this->onboarding->allowsProjectType($service, ServiceOnboarding::TYPE_FILES);
    }

    /**
     * The request's `shared_access` emails, checked before anything is
     * created.
     *
     * @param  array<string, mixed>  $params  the validated request
     * @return list<string>
     *
     * @throws ValidationException
     */
    public function shares(Authenticatable $user, array $params): array
    {
        $emails = Payload::strings($params['shared_access'] ?? null);
        if ($emails !== []) {
            $this->sharing->assertShareable($user, $emails);
        }

        return $emails;
    }

    /**
     * Share the project the request created or set up with the emails
     * {@see self::shares()} accepted.
     *
     * @param  list<string>  $emails
     */
    public function share(Authenticatable $user, Application $application, array $emails): void
    {
        if ($emails !== []) {
            $this->sharing->share($user, $application, $emails);
        }
    }
}
