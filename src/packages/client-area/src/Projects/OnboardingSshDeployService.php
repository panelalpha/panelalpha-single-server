<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Support\DemoMode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\ProvisionRequest;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * The wizard's "Generate key" step for a private Git repository over SSH:
 * create the container project without a repository, or
 * reuse the one the domain step created, and hand back its deploy key so the
 * customer can add it on the forge while the create task still runs. The
 * connect and the deploy are the project's own `git/connect` and `git/deploy`.
 *
 * A project made here only to hold the key goes again when the key cannot be
 * had (the Engine cannot reach or pin the host, or fails): the request answers
 * its error and leaves nothing behind. A project the Engine is still creating
 * is deleted once it is idle ({@see ProjectService::delete()}).
 */
final class OnboardingSshDeployService
{
    public function __construct(
        private readonly ApplicationRepository $applications,
        private readonly ApplicationProvisioner $provisioner,
        private readonly GitDeployKeyService $deployKeys,
        private readonly DeployState $deployState,
        private readonly ProjectService $projects,
    ) {}

    /**
     * @param  array<string, mixed>  $params  validated ProjectDeployKeyRequest body
     * @return array{application: Application, deploy_key: array{public_key: string, fingerprint: string, created: bool}}
     *
     * @throws ValidationException a non-SSH or blocked `repo_url`, a foreign
     *                             project, a concurrent deploy or a project that
     *                             already has a git source
     */
    public function create(Authenticatable $user, array $params): array
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        $repoUrl = Payload::string($params['repo_url'] ?? null);

        // Fail on the address before a project is created for it: the host is
        // guarded and the URL must be SSH (422 on `repo_url` otherwise).
        $this->deployKeys->pinHost($repoUrl);

        $domainId = Payload::int($params['domain_id'] ?? null);
        if ($domainId === null || $domainId <= 0) {
            return $this->createWithKey($user, Payload::int($params['service_id'] ?? null), $repoUrl);
        }

        $application = $this->applications->findForUser($user, $domainId);

        // The same per-application lock as the other onboarding deploys, so a
        // key request cannot interleave with a deploy starting on the project.
        $lock = Cache::lock(
            OnboardingDeployService::deployLockKey($application->id),
            OnboardingDeployService::deployLockSeconds(),
        );
        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'domain_id' => ['A deploy is already starting for this project. Try again in a moment.'],
            ]);
        }

        try {
            $application = $application->refresh();

            if ($application->gitRepositoryUrl() !== null || $this->deployState->hasGitInstall($application)) {
                throw ValidationException::withMessages([
                    'domain_id' => ['This project already has a Git repository. Use its Git tab instead.'],
                ]);
            }

            return $this->withKey($application, $repoUrl);
        } finally {
            $lock->release();
        }
    }

    /**
     * Makes the project that holds the key under the git create's lock, so a
     * double submit does not make two projects.
     *
     * @return array{application: Application, deploy_key: array{public_key: string, fingerprint: string, created: bool}}
     *
     * @throws ValidationException another create of the service is running
     */
    private function createWithKey(Authenticatable $user, ?int $serviceId, string $repoUrl): array
    {
        $lock = Cache::lock(OnboardingDeployService::createLockKey($user, $serviceId), OnboardingDeployService::deployLockSeconds());
        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'service_id' => ['A project is already being created for this service. Try again in a moment.'],
            ]);
        }

        try {
            $result = $this->provisioner->provision($user, new ProvisionRequest(template: 'dind', serviceId: $serviceId));

            return $this->withKeyOrDiscard($result->application, $repoUrl);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{application: Application, deploy_key: array{public_key: string, fingerprint: string, created: bool}}
     */
    private function withKeyOrDiscard(Application $application, string $repoUrl): array
    {
        try {
            return $this->withKey($application, $repoUrl);
        } catch (Throwable $e) {
            $this->discard($application);

            throw $e;
        }
    }

    /**
     * Delete the project made for a key that could not be had. Best effort:
     * a delete the Engine refuses is reported and the project stays, visible
     * and deletable.
     */
    private function discard(Application $application): void
    {
        try {
            $this->projects->delete($application, deferWhileBusy: true);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return array{application: Application, deploy_key: array{public_key: string, fingerprint: string, created: bool}}
     */
    private function withKey(Application $application, string $repoUrl): array
    {
        $key = $this->deployKeys->show($application, $repoUrl);

        return [
            'application' => $application,
            'deploy_key' => [
                'public_key' => $key['public_key'],
                'fingerprint' => $key['fingerprint'],
                'created' => $key['created'],
            ],
        ];
    }
}
