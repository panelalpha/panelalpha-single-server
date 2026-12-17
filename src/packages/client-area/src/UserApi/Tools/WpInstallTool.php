<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_install`: WordPress installed on a new project.
 */
final class WpInstallTool extends RouteTool
{
    public const string NAME = 'wp_install';

    public const string ROUTE = 'client-area.projects.install';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Install WordPress',
            'description' => 'Finish a new project from service_domain_create by installing WordPress on it; the install runs in the background.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'domain_id' => ['type' => 'integer', 'description' => 'The project the domain step made, as service_domain_create answers it (`id`).'],
                    'install_type' => ['type' => 'string', 'enum' => ['clean', 'template', 'clone'], 'description' => 'A clean install, a template, or a copy of another project. A plan with its own template always installs that one.'],
                    'instance_template_id' => ['type' => 'integer', 'description' => 'With `template`: the template, as wp_template_list answers it.'],
                    'clone_instance_id' => ['type' => 'integer', 'description' => 'With `clone`: the project to copy.'],
                    'version' => ['type' => 'string', 'description' => 'The WordPress version, `latest` or one wp_version_list answers.'],
                    'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The site\'s title.'],
                    'protocol' => ['type' => 'string', 'enum' => ['https://', 'http://']],
                    'dir' => ['type' => 'string', 'maxLength' => 255, 'pattern' => '^(?!\\.\\.?$)[A-Za-z0-9._-]+$', 'description' => 'One directory directly under the domain to install in.'],
                    'language' => ['type' => 'string', 'maxLength' => 32, 'description' => 'The site\'s language, for example `en_US`.'],
                    'db_name' => ['type' => 'string', 'description' => 'The database\'s name.'],
                    'db_prefix' => ['type' => 'string', 'maxLength' => 32, 'description' => 'The table prefix.'],
                    'admin_username' => ['type' => 'string', 'maxLength' => 60, 'description' => 'The admin\'s username.'],
                    'admin_email' => ['type' => 'string', 'description' => 'The admin\'s email address.'],
                    'admin_password' => ['type' => 'string', 'minLength' => 8, 'description' => 'The admin\'s password, at least 8 characters.'],
                    'theme' => ['type' => 'string', 'maxLength' => 255, 'description' => 'A theme to install, as onboarding_theme_list answers it.'],
                    'site_description' => ['type' => 'string', 'description' => 'What the site is about. A plan with a Super Quick Onboarding site builder builds the site from it.'],
                    'shared_access' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Email addresses to share the new project with.'],
                ],
                'required' => ['service_id', 'domain_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
