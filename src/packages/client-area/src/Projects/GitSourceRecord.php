<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Git\RepositoryUrl;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Keeps the panel's own record of a git source the onboarding sent to the
 * Engine, the same columns the Git card writes on connect ({@see GitService}):
 * `git_source`, `git_provider` and the provider token (encrypted by the model
 * cast, never returned), so auto-deploy has credentials after a wizard deploy.
 *
 * The first store of a source is also the project's first clone, logged as
 * the `clone` row of the git operation table, as the old panel did.
 */
final class GitSourceRecord
{
    public static function store(Application $application, string $repo, ?string $token, ?string $branch = null): void
    {
        // A project that already follows a repository is being connected again, not cloned.
        $firstSource = $application->gitRepositoryUrl() === null;

        $attributes = [
            'git_source' => $repo,
            'git_provider' => RepositoryUrl::provider($repo),
        ];

        // A public repository has no token to keep; a token already saved is
        // not wiped by an attach that sent none.
        if ($token !== null && $token !== '') {
            $attributes['git_token'] = $token;
        }

        // The mirror learns the branch only from a later sync: until then the
        // project shows the branch the deploy was asked for, not none.
        if ($branch !== null && $branch !== '' && $application->gitBranch() === null) {
            $payload = is_array($application->engine_payload) ? $application->engine_payload : [];
            $payload['details'] = [...Payload::object($payload['details'] ?? null), 'git_branch' => $branch];
            $attributes['engine_payload'] = $payload;
        }

        $application->forceFill($attributes)->save();

        if ($firstSource) {
            app(GitOperationRecorder::class)->recordClone($application);
        }
    }
}
