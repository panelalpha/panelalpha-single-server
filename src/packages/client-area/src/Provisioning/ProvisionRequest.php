<?php

namespace PanelAlpha\ClientArea\Provisioning;

use Closure;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Input for creating a new application. Maps 1:1 onto the Engine's flat
 * POST /projects body (`ProjectsApi::create()` rewrites it as the typed body
 * for an Engine that takes it); anything not modelled here can go through
 * $extra, in the flat spelling.
 *
 * template: null = classic PHP hosting (Engine default, used for WordPress),
 * 'dind' = container project. A git_repo always makes a container project.
 *
 * copyOf: the project is a copy of that project (its files, databases and
 * settings; the Engine's copy with a `project` source), with
 * `username` and `domain` as its name and domain; the other fields do not go
 * with a copy (`CreateBody::refuseOnCopy`). The provisioner checks the service
 * as for any new project; the caller follows the copy task (`WatchCopyJob`).
 *
 * restoreFrom: the project is made from a backup of another project, live or
 * deleted (the Engine's restore-into, on the backup's Engine), with `username`
 * as its name and `domain` as its domain (or one the Engine allocates). The
 * provisioner checks the service as for any new project and gives it the
 * plan's limits, with the restore where the Engine takes them, else right
 * after; the caller follows the restore (`WatchRestoreIntoJob`).
 *
 * templateFrom: the project is made from a template in the template store
 * (the Engine's `template` source), on the service's own Engine, with
 * `username` as its name, `domain` as its domain (or one the Engine
 * allocates) and the plan's limits. A WordPress template gets
 * `wordpressAdmin` as its administrator. The caller follows the task
 * (`InstallFromTemplateJob`).
 *
 * replaces: the project is the new Engine project of that existing row, made
 * after its Engine project was deleted (the classic-onboarding replacement,
 * `ReplaceClassicOnboardingProjectJob`). It is made on the row's own Engine,
 * in the row's own service, never on the default Engine or in another
 * service, and the row it replaces does not count against the service's
 * project limit: it is the same project.
 *
 * serverCheck: asked with the id of the server a new empty project goes to,
 * once it is chosen and before anything is made there; it throws to refuse
 * the project (a template the site is to be made from is on another server).
 */
final readonly class ProvisionRequest
{
    /**
     * @param  array<string, string|null>  $envVars
     * @param  array<string, mixed>  $extra  passed to the Engine unchanged (limits, recipe, stages…)
     * @param  int|null  $serviceId  the hosting service the project joins (never sent to the Engine; Community has one)
     * @param  array{admin_user: string, admin_email: string, admin_password: string}|null  $wordpressAdmin
     * @param  (Closure(int): void)|null  $serverCheck
     */
    public function __construct(
        public ?string $domain = null,
        public ?string $username = null,
        public ?string $gitRepo = null,
        public ?string $gitBranch = null,
        public ?string $gitToken = null,
        public ?string $template = null,
        public array $envVars = [],
        public array $extra = [],
        public ?int $serviceId = null,
        public ?Application $copyOf = null,
        public ?BackupSource $restoreFrom = null,
        public ?TemplateSource $templateFrom = null,
        public ?array $wordpressAdmin = null,
        public ?Application $replaces = null,
        public ?Closure $serverCheck = null,
    ) {}

    public function assertServer(int $engineId): void
    {
        if ($this->serverCheck !== null) {
            ($this->serverCheck)($engineId);
        }
    }

    /**
     * The Engine restore-into body (`BackupsApi::restoreInto()`): the new
     * project's name, and its domain when the caller chose one.
     *
     * @return array{new_username: string, domain?: string}
     */
    public function restoreParams(): array
    {
        $params = ['new_username' => (string) $this->username];
        if ($this->domain !== null && $this->domain !== '') {
            $params['domain'] = $this->domain;
        }

        return $params;
    }

    /**
     * The Engine copy's `name` and `domain` (`ProjectsApi::copy()`).
     *
     * @return array{name?: string, domain?: string}
     */
    public function copyParams(): array
    {
        return array_filter([
            'name' => $this->username,
            'domain' => $this->domain,
        ], static fn (?string $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return array<string, mixed>
     */
    public function toEnginePayload(): array
    {
        return array_filter([
            'domain' => $this->domain,
            'username' => $this->username,
            'git_repo' => $this->gitRepo,
            'git_branch' => $this->gitBranch,
            'git_token' => $this->gitToken,
            'template' => $this->template,
            'env_vars' => $this->envVars === [] ? null : $this->envVars,
        ], fn ($value) => $value !== null) + $this->extra;
    }
}
