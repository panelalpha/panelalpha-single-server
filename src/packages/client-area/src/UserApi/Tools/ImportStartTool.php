<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `import_start`: a WordPress site imported into the project
 * import_domain_create made.
 */
final class ImportStartTool extends RouteTool
{
    public const string NAME = 'import_start';

    public const string ROUTE = 'client-area.projects.import.store';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Import a site',
            'description' => 'Import a WordPress site into the project import_domain_create made, with the old site\'s WordPress admin login; it runs in the background. The Engine installs PanelAlpha Migrator on the old site itself and removes it when the import ends.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['plugin', 'ftp'], 'description' => '`plugin`: the Engine logs into the old site\'s WordPress admin with username and password, installs PanelAlpha Migrator there itself and removes it afterwards. `ftp` (over FTP or SFTP) is not available yet.'],
                    'url' => ['type' => 'string', 'description' => 'The old site\'s address.'],
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'login_url' => ['type' => 'string', 'description' => 'With `plugin`: the old site\'s login address.'],
                    'username' => ['type' => 'string', 'description' => 'With `plugin`, required: the old site\'s WordPress admin user.'],
                    'password' => ['type' => 'string', 'description' => 'With `plugin`, required: its password.'],
                    'using_admin_login_credentials' => ['type' => 'boolean', 'description' => 'Accepted for the old clients; the import always signs in as the admin.'],
                    'ip_address' => ['type' => 'string', 'description' => 'The old server\'s IP address, when the domain already points here.'],
                    'protocol' => ['type' => 'string', 'enum' => ['ftp', 'ftps', 'sftp']],
                    'path' => ['type' => 'string', 'description' => 'With `ftp`: the WordPress directory on the old server.'],
                    'shared_access' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Email addresses to share the new project with.'],
                    'domain_id' => ['type' => 'integer', 'description' => 'The project the domain step made, as service_domain_create answers it (`id`).'],
                ],
                'required' => ['type', 'url', 'service_id', 'domain_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
