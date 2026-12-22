<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\NewProjectEngine;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * The Engine that runs a WordPress import, so its source is tested from
 * there: each Engine has its own address, egress policy and reach.
 */
final class WordPressImportEngine
{
    public function __construct(
        private readonly EngineResolver $engines,
        private readonly NewProjectEngine $placement,
        private readonly ApplicationRepository $applications,
    ) {}

    /**
     * The user's project when one is named, else where the service's new
     * project goes.
     *
     * @throws ModelNotFoundException the project is not the user's
     * @throws ValidationException when no server can take the project
     */
    public function idFor(Authenticatable $user, HostingService $service, ?int $projectId): int
    {
        return $projectId === null
            ? $this->placement->engineIdFor($service)
            : $this->applications->findForUser($user, $projectId)->engine_id;
    }

    /**
     * For a source tested before its service is known: the default Engine.
     *
     * @throws ValidationException when no server can take the project
     */
    public function idForService(?HostingService $service): int
    {
        return $service === null
            ? $this->engines->defaultEngineId()
            : $this->placement->engineIdFor($service);
    }
}
