<?php

namespace PanelAlpha\ClientArea\Projects;

use Closure;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\OnboardingTemplate;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\TemplateSource;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * The template a WordPress install is made from ({@see OnboardingTemplate}),
 * or null for a clean WordPress. A server copies only within itself, so the
 * template's copy must be on the project's server, and that server must fill a
 * project with a copy; otherwise the install is refused, as is a template
 * install the edition answers with no template.
 */
final readonly class InstallTemplates
{
    public function __construct(
        private OnboardingTemplate $templates,
        private EngineResolver $engines,
    ) {}

    /**
     * @param  array<string, mixed>  $params  the install form
     *
     * @throws ValidationException
     */
    public function forProject(Application $application, HostingService $service, array $params): Application|TemplateSource|null
    {
        return $this->onServer($application->engine_id, $application->isContainer(), $service, $params);
    }

    /**
     * The refusal of {@see forProject()} for a classic project not made yet
     * ({@see \PanelAlpha\ClientArea\Provisioning\ProvisionRequest::$serverCheck}),
     * so a refused install leaves no empty project behind.
     *
     * @param  array<string, mixed>  $params  the install form
     * @return Closure(int): void
     */
    public function serverCheck(HostingService $service, array $params): Closure
    {
        return function (int $engineId) use ($service, $params): void {
            $this->onServer($engineId, false, $service, $params);
        };
    }

    /**
     * @param  array<string, mixed>  $params  the install form
     *
     * @throws ValidationException
     */
    private function onServer(int $engineId, bool $container, HostingService $service, array $params): Application|TemplateSource|null
    {
        $template = $this->chosen($service, $params);
        if ($template === null) {
            return null;
        }
        $isThere = $template instanceof TemplateSource ? $template->isOn($engineId) : $template->engine_id === $engineId;
        if (! $isThere) {
            throw self::refusal('template_other_server');
        }
        $makesContainer = $template instanceof TemplateSource ? $template->container : $template->isContainer();
        if ($makesContainer !== $container) {
            throw self::refusal('template_other_kind');
        }
        $projects = new ProjectsApi($this->engines->forEngine($engineId));
        if (! ($template instanceof TemplateSource ? $projects->restoresTemplates() : $projects->fillsWithCopy())) {
            throw self::refusal('template_engine_outdated');
        }

        return $template;
    }

    /**
     * A template asked for and not given (none offered, disabled or unknown)
     * is refused in every onboarding mode, never a clean WordPress.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function chosen(HostingService $service, array $params): Application|TemplateSource|null
    {
        $type = Payload::nullableString($params['install_type'] ?? null);
        $template = $this->templates->forInstall($service, $type, Payload::int($params['instance_template_id'] ?? null));
        if ($template === null && $type === 'template') {
            throw self::refusal('template_not_offered');
        }

        return $template;
    }

    private static function refusal(string $key): ValidationException
    {
        return ValidationException::withMessages(['instance_template_id' => [Payload::string(__('client-area::general.'.$key))]]);
    }
}
