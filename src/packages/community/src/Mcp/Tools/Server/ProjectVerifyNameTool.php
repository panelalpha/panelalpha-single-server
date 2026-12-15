<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `project_verify_name`: the Engine's
 * `POST /projects/verify-new-username`, on the panel's own server.
 */
final class ProjectVerifyNameTool extends AccountEngineTool
{
    public const string NAME = 'project_verify_name';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/verify-new-username';

    public const array BODY = [
        'username' => 'name',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check whether a project name is free',
            'description' => 'Answers 200 for every well-formed name: `valid` is true when the name is free. When it is not, `valid` is false and `reason` says why: `taken` (another project uses it) or `unavailable` (reserved on this host). Only a missing name, or one that breaks the naming rules, is refused with 422.',
            'inputSchema' => self::input([
                'name' => [
                    'description' => 'Example: johndoe.',
                    'type' => 'string',
                ],
            ], [
                'name',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
