<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;

/**
 * Attach a git source to an existing project during onboarding. The default
 * is {@see ClassicOnboardingGitAttacher}.
 *
 * The caller holds the per-application deploy lock around {@see self::attach()}
 * and follows the accepted install from the returned result.
 */
interface GitSourceAttacher
{
    /**
     * Attach the repository. Returns `accepted` with the Engine task id when
     * the Engine accepted synchronously (the caller records and follows the
     * install), or `handled` when a job now owns the attach (classic
     * replacement or a busy project) or the source is already attached.
     *
     * @param  array{git_repo: string, git_branch: string|null, git_token: string|null, env_vars: array<string, string|null>}  $source
     */
    public function attach(Application $application, array $source, string $finishedType, string $failedType): GitSourceAttachResult;

    /**
     * The domain step created this project. `$sourceType` is the CA's
     * `source_type` (null for the plain WordPress `createDomain`, which creates
     * a classic project).
     */
    public function domainStepCreated(Application $application, ?string $sourceType): void;
}
