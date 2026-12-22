<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\AccountsApi;

/**
 * Whether a project's SFTP accounts also open a shell (`ssh`) or only
 * transfer files (`sftp`). An Engine's accounts are SFTP only; a server that
 * can change it does so where the project's plan lets its users.
 */
final class SftpAccessTypes
{
    public const string SFTP = 'sftp';

    /** The Engine has no per-account SFTP access type. */
    public const string ENGINE_REFUSAL = 'Changing the SFTP account access type is not available until the Engine adds a dedicated endpoint.';

    public function __construct(
        private readonly ServerTypes $serverTypes,
        private readonly ServiceDirectory $services,
    ) {}

    public function of(Application $application): string
    {
        if (! $this->serverTypes->changesSftpAccessType($application->engine_id)) {
            return self::SFTP;
        }

        return (new AccountsApi($application->engine()))->sftpAccessType($application->engineProject());
    }

    /**
     * @throws ValidationException the server cannot change it, or the plan does not allow it
     */
    public function change(Application $application, string $accessType): void
    {
        if (! $this->serverTypes->changesSftpAccessType($application->engine_id)) {
            throw ValidationException::withMessages([self::ENGINE_REFUSAL]);
        }
        if (! $this->services->ofApplication($application)->sshAccessAllowed) {
            throw ValidationException::withMessages([Payload::string(__('client-area::general.ssh_access_not_in_plan'))]);
        }

        (new AccountsApi($application->engine()))->setSftpAccessType($application->engineProject(), $accessType);
    }
}
