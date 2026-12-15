<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * Whether a project's data may still be read while its service is suspended or
 * cancelled, so a suspended client cannot download backups, logs, files or
 * database dumps the suspension holds back. A refused read answers 403 with the
 * {@see ServiceStatusGate} message on every channel. A pending service is not
 * refused. Community has no services.
 */
interface ServiceReadGate
{
    /**
     * The 403 message a read of the project is refused with, or null when its
     * service is not suspended or cancelled (or no service owns it).
     */
    public function projectReadRefusal(Application $application): ?string;
}
