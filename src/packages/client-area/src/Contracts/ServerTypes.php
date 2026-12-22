<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The type of the server a project or a service is on: `panelalpha` for an
 * Engine, or a control panel (cPanel, DirectAdmin, Plesk, WP Cloud) in Multi
 * Server, which alone offers the control-panel sign-in and, on WP Cloud, SSH
 * for the SFTP accounts.
 */
interface ServerTypes
{
    public const string ENGINE = 'panelalpha';

    /** The page the Engine puts into a new project's document root. */
    public const string ENGINE_PLACEHOLDER = 'index.html';

    /** Its sites come with WordPress installed. */
    public const string WP_CLOUD = 'wp-cloud';

    /** A project whose server is gone is shown as on an Engine. */
    public function ofServer(?int $serverId): string;

    /** Whether projects on the server can sign in to its control panel (never on an Engine or WP Cloud). */
    public function offersControlPanelSso(?int $serverId): bool;

    /** Whether the server can give a project's SFTP accounts a shell and take it back (never an Engine). */
    public function changesSftpAccessType(?int $serverId): bool;

    /**
     * The files and folders the server itself puts into a new project's
     * document root; any other entry is the client's.
     *
     * @return list<string>
     */
    public function newProjectEntries(?int $serverId): array;

    /**
     * A one-time sign-in URL into the project's control panel.
     *
     * @throws ValidationException `control_panel_sso_disabled` or `control_panel_sso_failed`, as the old panel
     */
    public function controlPanelSsoUrl(Application $application): string;
}
