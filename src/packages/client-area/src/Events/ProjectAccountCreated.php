<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * An FTP or SFTP account of a project was created on the Engine (or its create
 * is still running there) through `ServerAccountService::createFtpAccount()` /
 * `createSftpAccount()`. `$login` is the name the account is addressed by:
 * `<user>@<domain>` for FTP, `<project>_<user>` for SFTP. `$creator` is the
 * signed-in user who asked for it, null when the panel made it itself.
 *
 * A paid seam: the paid edition keeps the accounts a collaborator made with
 * their share, so revoking the share removes them.
 */
final class ProjectAccountCreated
{
    use Dispatchable;

    public const string FTP = 'ftp';

    public const string SFTP = 'sftp';

    public function __construct(
        public readonly Application $application,
        public readonly string $kind,
        public readonly string $login,
        public readonly ?Authenticatable $creator,
    ) {}
}
