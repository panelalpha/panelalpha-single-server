<?php

namespace PanelAlpha\ClientArea\Projects;

use Closure;
use PanelAlpha\ClientArea\Support\DemoMode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Git\RepositoryUrl;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Hosting\HostGuard;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\ProvisionRequest;
use PanelAlpha\ClientArea\Provisioning\ProvisionResult;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\DomainName;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\ProjectName;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineNotConfiguredException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * The onboarding domain step: create the project on the Engine for the chosen
 * domain, after the panel-side checks (syntax, taken, the plan's blacklists). A
 * plan that does not ask for a domain gets one generated. `POST /services/{id}/domains`
 * (`ServiceDomainController::store`) runs it, and so does any other caller that
 * creates a project for a domain, so all follow the same sequence.
 */
final class OnboardingDomainStep
{
    /**
     * A domain step without a domain on a plan that asks for one; it says why,
     * as a plan that generates one takes the step without it.
     */
    public const DOMAIN_REQUIRED = "The domain field is required: this service does not generate one.";

    /** Old `api/custom_validation.domain_name_not_available` (custom_validation.php:12). */
    public const string NOT_AVAILABLE = 'The domain name is not available';

    /** The name derived from the client's label and every suffixed variant of it are taken. */
    public const string NO_FREE_NAME = 'A project with this name already exists. Rename the file and try again.';

    /**
     * Suffixed names tried after the derived name itself was refused, as many
     * as the Engine's own generator tries (Helper::SUFFIX_ATTEMPTS).
     */
    private const int NAME_SUFFIX_ATTEMPTS = 10;

    public const string DOMAIN_BEING_CLAIMED = 'Another project is being created on this domain. Try again in a moment.';

    /** Longer than a project create call may take. */
    private const int DOMAIN_LOCK_SECONDS = 180;

    public function __construct(
        private readonly DomainValidation $validation,
        private readonly ApplicationProvisioner $provisioner,
        private readonly HostGuard $hosts,
        private readonly GitSourceAttacher $attacher,
        private readonly ServiceOnboarding $onboarding,
        private readonly InstallTemplates $templates,
    ) {}

    /**
     * Create the project of the domain step for a domain (or one the plan
     * generates or the Engine allocates). The answer is the project row and
     * the Engine create task to follow (null when the Engine answered none).
     * The files source is {@see self::createFiles()}.
     *
     * @param  array<string, mixed>  $params  the validated ServiceDomainStoreRequest body
     *
     * @throws ValidationException
     */
    public function create(Authenticatable $user, HostingService $service, array $params): ProvisionResult
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        $this->assertPlanOffersStep($service, $params['source_type'] ?? null);
        // Files-source onboarding: the container project for the uploads. It
        // carries the domain the user chose when the CA's domain step asked
        // for one (an upload into the classic project of a plain domain step
        // answers 422 "not in files onboarding"),
        // else the Engine allocates the project's own domain.
        if (($params['source_type'] ?? null) === 'files') {
            return $this->createFiles($user, $service, $params);
        }

        $domain = $this->stepDomain($service, $params);
        if ($domain === '') {
            return $this->provisionAllocated($user, $service, $params);
        }

        return $this->whileDomainIsClaimed($domain, function () use ($user, $service, $params, $domain): ProvisionResult {
            $this->assertDomainAllowed($user, $service, $domain);

            return $this->createOnDomain($user, $service, $params, $domain);
        });
    }

    /**
     * The checks of the step's domain, the ones its `validate` answers too.
     *
     * @throws ValidationException
     */
    public function assertDomainAllowed(Authenticatable $user, HostingService $service, string $domain): void
    {
        $this->validation->assertAvailable($user, $domain);
        // Before the server is asked for its base domains.
        $this->assertPlanAllows($service, $domain);
        $this->validation->assertFreeForNewProject($user, $domain);
    }

    /**
     * Held by the check and the create of a project on the domain, `www.` or not.
     */
    public static function domainClaimLock(string $domain): Lock
    {
        return Cache::lock('client-area:project-domain:'.sha1(DomainName::withoutWww($domain)), self::DOMAIN_LOCK_SECONDS);
    }

    /**
     * Runs the check and the create of a project on a domain under one
     * panel-wide lock of the name. Each Engine refuses a second create only
     * of its own projects, so two creates at once on two servers would both
     * pass the check; under the lock the second one waits and then finds the name in use.
     *
     * @template T
     *
     * @param  callable(): T  $create
     * @return T
     *
     * @throws ValidationException 409 when the other create does not finish in time
     */
    private function whileDomainIsClaimed(string $domain, callable $create): mixed
    {
        $lock = self::domainClaimLock($domain);
        try {
            $lock->block(max(0, Payload::int(config('client-area.domain_claim_wait')) ?? 30));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['domain' => [self::DOMAIN_BEING_CLAIMED]])->status(409);
        }

        try {
            return $create();
        } finally {
            $lock->release();
        }
    }

    /**
     * The domain the step creates the project on. A plan that asks needs the
     * domain; any other generates one, or lets the Engine allocate it (empty).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function stepDomain(HostingService $service, array $params): string
    {
        $domain = trim(Payload::string($params['domain'] ?? ''));
        if ($domain !== '') {
            return $domain;
        }
        if ($this->onboarding->homeFields($service)['ask_for_domain']) {
            throw ValidationException::withMessages(['domain' => [self::DOMAIN_REQUIRED]]);
        }

        return (string) $this->onboarding->generatedDomain($service, Payload::nullableString($params['name'] ?? null));
    }

    /**
     * The project on the step's domain.
     *
     * The domain step creates a container project only when the CA names the
     * source as git; every other domain step (the WordPress `createDomain`,
     * OnboardingModalWrapper.vue:1561-1572, which sends no `source_type`)
     * creates a classic project, so PHP settings, cron and the push diff keep
     * their target. A `git_repo` only makes sense for the git source, so it
     * is read under the same rule (the Engine deploys every git repo into a
     * container). The files source is created by {@see self::createFiles()}.
     *
     * The git source the Engine just accepted is kept on the row like the
     * Git card keeps it, so Advanced > Git shows the token and auto-deploy
     * has its credentials (a provision that throws stores nothing). The plain
     * domain step creates a classic project that a later git deploy may
     * replace. The git-source seam records its `onboarding_at` marker (the
     * controller's default attacher).
     *
     * @param  array<string, mixed>  $params
     */
    private function createOnDomain(Authenticatable $user, HostingService $service, array $params, string $domain): ProvisionResult
    {
        $sourceType = Payload::nullableString($params['source_type'] ?? null);
        $git = $this->gitFields($params);
        $result = $this->provisionOn($user, new ProvisionRequest(
            ...$git,
            domain: $domain,
            username: Payload::nullableString($params['username'] ?? null),
            template: $sourceType === 'git' ? 'dind' : null,
            serviceId: $service->id,
            serverCheck: $this->serverCheck($service, $params),
        ));
        $this->recordSource($result->application, $sourceType, $git);

        return $result;
    }

    /**
     * A step that says a WordPress install follows is refused where the
     * install's template cannot be installed.
     *
     * @param  array<string, mixed>  $params
     * @return (Closure(int): void)|null
     */
    private function serverCheck(HostingService $service, array $params): ?Closure
    {
        $installsWordPress = ($params['install_type'] ?? null) !== null && ($params['source_type'] ?? null) === null;

        return $installsWordPress ? $this->templates->serverCheck($service, $params) : null;
    }

    /**
     * What the create call sends of the step's Git source; no repository for
     * any other source, or while the client has not named one.
     *
     * @param  array<string, mixed>  $params
     * @return array{gitRepo: string|null, gitBranch: string|null, gitToken: string|null}
     *
     * @throws ValidationException
     */
    private function gitFields(array $params): array
    {
        return [
            'gitRepo' => ($params['source_type'] ?? null) === 'git' ? $this->canonicalGitRepo($params) : null,
            'gitBranch' => Payload::nullableString($params['branch'] ?? null),
            'gitToken' => Payload::nullableString($params['token'] ?? null),
        ];
    }

    /**
     * Keep on the row what the step created the project for. The wizard asks
     * for the repository only after this step, so a Git project may have none
     * yet and is marked as waiting for it ({@see Application::waitsForRepository()}).
     *
     * @param  array{gitRepo: string|null, gitBranch: string|null, gitToken: string|null}  $git
     */
    private function recordSource(Application $application, ?string $sourceType, array $git): void
    {
        if ($git['gitRepo'] !== null) {
            GitSourceRecord::store($application, $git['gitRepo'], $git['gitToken']);
        } elseif ($sourceType === 'git') {
            $application->forceFill(['onboarding_git_at' => now()])->save();
        }
        $this->attacher->domainStepCreated($application, $sourceType);
    }

    /**
     * A project created with `git_repo` makes the Engine clone a user URL:
     * guard the host and send a canonical URL; null without one.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function canonicalGitRepo(array $params): ?string
    {
        $repoUrl = Payload::nullableString($params['repo_url'] ?? null);
        if ($repoUrl === null || $repoUrl === '') {
            return null;
        }
        $parsed = RepositoryUrl::parse($repoUrl);
        if ($parsed === null) {
            throw ValidationException::withMessages(['repo_url' => ['Invalid repository URL.']]);
        }
        RepositoryUrl::assertNoCredentials($repoUrl);
        $this->hosts->assertAllowed($parsed['host']);

        return $parsed['canonical'];
    }

    /**
     * The files source's container project of the domain step. With a domain
     * the project is created on it (the CA's domain step of a plan that asks
     * for a domain, when several services or share access come first); without
     * one the Engine allocates the domain ({@see self::createContainer()}).
     * Either way the project must be in files onboarding by the time the CA
     * uploads its archive, which is why the controller has the create task of
     * both followed ({@see \PanelAlpha\ClientArea\Jobs\Application\FollowFilesCreateJob}).
     *
     * @param  array<string, mixed>  $params  the validated request
     *
     * @throws ValidationException
     */
    private function createFiles(Authenticatable $user, HostingService $service, array $params): ProvisionResult
    {
        $domain = trim(Payload::string($params['domain'] ?? ''));
        if ($domain === '') {
            return $this->createContainer($user, $service, Payload::nullableString($params['name'] ?? null));
        }

        // No `domainStepCreated()`: that marker lets a later git deploy replace
        // a *classic* project, and this one is already the container the git
        // source attaches to.
        return $this->whileDomainIsClaimed($domain, function () use ($user, $service, $params, $domain): ProvisionResult {
            $this->assertDomainAllowed($user, $service, $domain);

            return $this->provisionContainerOn($user, $service, $params, $domain);
        });
    }

    /**
     * @param  array<string, mixed>  $params  the validated request
     *
     * @throws ValidationException
     */
    private function provisionContainerOn(Authenticatable $user, HostingService $service, array $params, string $domain): ProvisionResult
    {
        try {
            return $this->provisionOn($user, new ProvisionRequest(
                domain: $domain,
                username: Payload::nullableString($params['username'] ?? null),
                template: 'dind',
                serviceId: $service->id,
            ));
        } catch (EngineUnavailableException|EngineRequestException|EngineNotConfiguredException $e) {
            throw $this->createFailure($e);
        }
    }

    /**
     * The plan's project types hold for the step that creates the project,
     * not only for the install or deploy that follows it. A plain step leads
     * to a WordPress install or a git deploy, the files source to an upload,
     * so the step is refused only when the plan offers none of what it leads to.
     *
     * @throws ValidationException the old 422 of a type the plan does not allow
     */
    private function assertPlanOffersStep(HostingService $service, mixed $sourceType): void
    {
        $types = match ($sourceType) {
            'files' => [ServiceOnboarding::TYPE_FILES],
            'git' => [ServiceOnboarding::TYPE_GIT],
            default => [ServiceOnboarding::TYPE_WORDPRESS, ServiceOnboarding::TYPE_GIT],
        };
        foreach ($types as $type) {
            if ($this->onboarding->allowsProjectType($service, $type)) {
                return;
            }
        }

        throw ValidationException::withMessages([OnboardingGate::TYPE_NOT_ALLOWED]);
    }

    /**
     * The files source's container project: created for the uploads, the
     * Engine allocates its domain. The CA sends the uploaded archive's file
     * name, sanitised like the Engine (ProjectName::suggest) into the name.
     *
     * It answers at once with the create task. The Client Area's domain step
     * has the task followed (`FollowFilesCreateJob`, which sets the
     * files-onboarding marker); a caller that brings the files by other means
     * sets no marker, which would keep the project "waiting for files".
     *
     * @throws ValidationException the Engine cannot be reached, or refused the create
     */
    public function createContainer(Authenticatable $user, HostingService $service, ?string $name): ProvisionResult
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        return $this->provisionFiles($user, ProjectName::suggest(trim((string) $name)), $service, 'dind');
    }

    /**
     * The plan's domain and subdomain blacklists (Community blocks nothing).
     *
     * @throws ValidationException
     */
    public function assertPlanAllows(HostingService $service, string $domain): void
    {
        $name = DomainName::withoutWww($domain);
        if (! $this->onboarding->allowsDomain($service, $name)) {
            throw ValidationException::withMessages(['domain' => [self::NOT_AVAILABLE]]);
        }
        // A zone the DNS server already has for the domain would keep serving it.
        app(PlanDomainGuard::class)->assertZoneFree($service, $domain);
    }

    /**
     * The domain step of a plan that does not ask for a domain and leaves its
     * name to the Engine: the project is created without `domain`, the site
     * name as the project-name hint, and the Engine answers the domain it
     * allocated (`details.domain`).
     *
     * @param  array<string, mixed>  $params  the validated request
     */
    private function provisionAllocated(Authenticatable $user, HostingService $service, array $params): ProvisionResult
    {
        $sourceType = Payload::nullableString($params['source_type'] ?? null);
        $suggested = ProjectName::suggest(trim(Payload::string($params['name'] ?? '')));
        $git = $this->gitFields($params);
        $result = $this->provisionFiles($user, $suggested, $service, $sourceType === 'git' ? 'dind' : null, $git, $this->serverCheck($service, $params));
        $this->recordSource($result->application, $sourceType, $git);

        return $result;
    }

    /**
     * Provision a project without a domain: the container project of a
     * files-source onboarding, or the project of a plan that leaves the domain
     * to the Engine (`$template`). The CA sends the uploaded archive's file
     * name; it is sanitised like the Engine (ProjectName::suggest) or omitted
     * so the Engine generates one.
     *
     * The name and the hostname derived from it are the client's only link
     * between the file they sent and the site, so a taken name
     * (`name_taken`/`name_unavailable`, ProjectCreator.php:400-409,
     * ProvisionChecks.php:40-58) or one whose project is still being deleted
     * ({@see ProjectsApi::isNameBeingDeleted()}) is retried with a random
     * suffix, never without `name`. When every suffix is taken the step
     * answers 422 on `domain`.
     *
     * A create call that cannot reach the Engine (connection error, 5xx) or has
     * no Engine configured answers 422 keyed `domain` with the Engine message,
     * never 502/503/504 the CA would read as a lost response.
     *
     * @param  array{gitRepo?: string|null, gitBranch?: string|null, gitToken?: string|null}  $git
     * @param  (Closure(int): void)|null  $serverCheck
     *
     * @throws ValidationException
     */
    private function provisionFiles(Authenticatable $user, ?string $suggested, HostingService $service, ?string $template, array $git = [], ?Closure $serverCheck = null): ProvisionResult
    {
        if ($suggested === null) {
            // Nothing of the client's label survived: the Engine names it.
            return $this->provisionNamed($user, null, $service, $template, $git, $serverCheck);
        }

        $name = $suggested;
        for ($attempt = 0; $attempt <= self::NAME_SUFFIX_ATTEMPTS; $attempt++) {
            try {
                return $this->provisionNamed($user, $name, $service, $template, $git, $serverCheck);
            } catch (EngineValidationException $e) {
                if (! $this->isProjectNameProblem($e)) {
                    throw $e;
                }
            } catch (EngineRequestException $e) {
                if (! ProjectsApi::isNameBeingDeleted($e)) {
                    throw $this->createFailure($e);
                }
            }
            $name = ProjectName::withSuffix($suggested, random_int(1000, 9999));
        }

        throw ValidationException::withMessages(['domain' => [self::NO_FREE_NAME]]);
    }

    /**
     * One Engine create of a project without a domain, `$name` as its name
     * (null lets the Engine generate one).
     *
     * @param  array{gitRepo?: string|null, gitBranch?: string|null, gitToken?: string|null}  $git
     * @param  (Closure(int): void)|null  $serverCheck
     *
     * @throws EngineValidationException the Engine refused the request
     * @throws EngineRequestException a project named `$name` is still being deleted
     * @throws ValidationException the Engine cannot be reached, is not configured or refused the request
     */
    private function provisionNamed(Authenticatable $user, ?string $name, HostingService $service, ?string $template, array $git, ?Closure $serverCheck): ProvisionResult
    {
        try {
            return $this->provisioner->provision($user, new ProvisionRequest(
                ...$git,
                // The Engine derives the username from `name` (NewProjectRules).
                template: $template,
                extra: $name === null ? [] : ['name' => $name],
                serviceId: $service->id,
                serverCheck: $serverCheck,
            ));
        } catch (EngineRequestException $e) {
            if ($name !== null && ProjectsApi::isNameBeingDeleted($e)) {
                throw $e;
            }

            throw $this->createFailure($e);
        } catch (EngineUnavailableException|EngineNotConfiguredException $e) {
            throw $this->createFailure($e);
        }
    }

    /**
     * The create of a project on the domain the caller named. The panel's own
     * check ({@see DomainValidation::assertAvailable()}) refuses a name a
     * project has; a create running beside another for the same name passes
     * it and meets the Engine's refusal (`hostname_taken`, `domain_taken`),
     * which is the same answer in the check's words.
     *
     * @throws ValidationException the name is already in use
     */
    private function provisionOn(Authenticatable $user, ProvisionRequest $request): ProvisionResult
    {
        try {
            return $this->provisioner->provision($user, $request);
        } catch (EngineValidationException $e) {
            if ($e->hasProblem('hostname_taken', 'domain_taken')) {
                throw ValidationException::withMessages(['domain' => [DomainValidation::IN_USE]]);
            }

            throw $e;
        }
    }

    /**
     * A transport error, 5xx or a not-configured Engine on the create call must
     * not answer 502/503/504 – the CA treats those as a lost response and adopts
     * the half-created project.
     */
    private function createFailure(EngineException $e): ValidationException
    {
        return ValidationException::withMessages(['domain' => [EngineText::forClient(EngineErrors::message($e))]]);
    }

    /**
     * Whether the Engine refused the panel-derived project name. The Engine
     * reports `problems[]` with a stable `code` beside the field errors
     * (`ProblemException`, Engine core/app/Exceptions/Handler.php:159-170).
     */
    private function isProjectNameProblem(EngineValidationException $e): bool
    {
        return $e->hasProblem('name_taken', 'name_unavailable');
    }
}
