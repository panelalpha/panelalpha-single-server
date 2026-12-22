<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Hosting\DocumentRootResolver;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\FilesApi;
use RuntimeException;

/**
 * Whether a project is still the empty one a domain step made for a new site:
 * it carries the domain step's marker ({@see ClassicOnboardingState}) and its
 * document root holds nothing but what the server puts there itself
 * ({@see ServerTypes::newProjectEntries()}). On an Engine that is its
 * placeholder page, the rule it applies to an import target
 * (`project_not_empty`).
 *
 * The marker alone is not enough: files put in through the File Manager, FTP
 * or SSH never clear it. A project found holding a site loses the marker, so it
 * is never read as new again.
 */
final class UntouchedOnboardingProject
{
    public function __construct(
        private readonly DocumentRootResolver $documentRoots,
        private readonly ServerTypes $serverTypes,
    ) {}

    public function isUntouched(Application $application): bool
    {
        if (! ClassicOnboardingState::isUntouchedOnboardingProject($application)) {
            return false;
        }
        if ($this->documentRootHoldsASite($application)) {
            $application->forceFill(['onboarding_at' => null])->save();

            return false;
        }

        return true;
    }

    /**
     * The domain step's project while it is still empty and no import fills
     * it. A failed install's project keeps its retry: what that install left
     * is no site of the client's. A refused install left nothing.
     */
    public function isNewSite(Application $application): bool
    {
        if ($application->wordpressImport !== null) {
            return false;
        }
        $install = $application->wordpressInstall;
        if ($install?->status === WordPressInstall::FAILED && ! RefusedInstall::is($install)) {
            return ClassicOnboardingState::isUntouchedOnboardingProject($application);
        }

        return $this->isUntouched($application);
    }

    /**
     * A document root the Engine cannot list (the project is still being
     * created, or the Engine does not answer) holds nothing the client put
     * there yet.
     */
    private function documentRootHoldsASite(Application $application): bool
    {
        $path = '/'.$this->documentRoots->documentRoot($application);
        try {
            $entries = (new FilesApi($application->engine()))->list($application->engineProject(), $path);
        } catch (RuntimeException) {
            return false;
        }

        return array_diff(self::fileNames($entries), $this->serverTypes->newProjectEntries($application->engine_id)) !== [];
    }

    /**
     * @param  list<array<string, mixed>>  $entries  Engine `FileEntry` rows
     * @return list<string>
     */
    private static function fileNames(array $entries): array
    {
        $names = [];
        foreach ($entries as $entry) {
            $name = Payload::nullableString($entry['name'] ?? null);
            if ($name !== null && $name !== '' && Payload::nullableString($entry['type'] ?? null) !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
