<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_password_set`: set site password protection for a project, the Engine's
 * `PUT /projects/{username}/password`.
 */
final class ProjectPasswordSetTool extends EngineTool
{
    use RefreshesProjectMirror;

    public const string NAME = 'project_password_set';

    public const string TOOLSET = 'site-password';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/password';

    public const array BODY = [
        'password' => 'password',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set site password protection for a project',
            'description' => 'Protects all domains of the project (nginx-proxy). Username in Basic Auth is ignored; only the password matters. Host-wide UX is SITE_PASSWORD_AUTH_MODE=custom|basic.',
            'inputSchema' => self::input([
                'password' => [
                    'description' => 'Site password. Example: s3cret.',
                    'minLength' => 1,
                    'type' => 'string',
                ],
            ], [
                'password',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
