<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * Whether a project's diagnostic mode blocks the user's actions on it with a
 * 422, as the old `HealthCheck::validateEntity()` did. Community has no
 * diagnostic mode and never refuses.
 */
interface DiagnosticMode
{
    /** The project's own instance is in diagnostic mode. */
    public const string INSTANCE = 'instance';

    /** The project's hosting account is in diagnostic mode (the instance inherits it). */
    public const string HOSTING_ACCOUNT = 'hosting_account';

    /**
     * The level whose diagnostic mode blocks actions on the project, or null
     * when the project is not in diagnostic mode.
     *
     * @return self::INSTANCE|self::HOSTING_ACCOUNT|null
     */
    public function blockedEntity(Application $application): ?string;
}
