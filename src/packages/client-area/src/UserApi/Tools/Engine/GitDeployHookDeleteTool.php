<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `git_deploy_hook_delete`: delete a push-to-deploy hook, the Engine's
 * `DELETE /projects/{username}/git/deploy-hook`.
 */
final class GitDeployHookDeleteTool extends EngineTool
{
    public const string NAME = 'git_deploy_hook_delete';

    public const string TOOLSET = 'git';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/git/deploy-hook';

    public const array QUERY = [
        'path' => 'path',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a push-to-deploy hook',
            'description' => 'Delete the Deploy Hook of a checkout and its delivery history. Its URL answers 404 from then on; remove the webhook in the git host too. Optional `path` defaults to `project` on DinD and the document root of the main domain on FPM/LiteSpeed. 404 when the checkout has no hook. The hook and its delivery history are not kept; this cannot be undone. Ask the operator to confirm first.',
            'inputSchema' => self::input([
                'path' => [
                    'description' => 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
