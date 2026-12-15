<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `git_deploy_hook_rotate`: rotate a push-to-deploy hook, the Engine's
 * `POST /projects/{username}/git/deploy-hook/rotate`.
 */
final class GitDeployHookRotateTool extends EngineTool
{
    public const string NAME = 'git_deploy_hook_rotate';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/git/deploy-hook/rotate';

    public const array BODY = [
        'path' => 'path',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Rotate a push-to-deploy hook',
            'description' => 'Replace the Deploy Hook\'s URL and secret with new ones, for when either leaked. The old URL answers 404 from this moment, so the new `url` and `secret` must be registered in the git host again. The secret is shown ONCE, in this response, and can never be read again. When the hook is registered at the provider, the provider webhook is updated with the new URL and secret in the same request. When the provider refuses or cannot be reached, the hook is rotated anyway and `registration_warning` says why the webhook was not updated; one the provider answers 404 for is forgotten (`registration: null`), so a create with `register: true` can make a new one. Optional `path` defaults to `project` on DinD and the document root of the main domain on FPM/LiteSpeed. 404 when the checkout has no hook; rotating never creates one. On the Deploy-managed checkout every push to the tracked branch force-updates it to match the repository (local changes to tracked files and untracked files that are not engine-managed are discarded before the rebuild); a Site Git checkout is only fast-forwarded.',
            'inputSchema' => self::input([
                'path' => [
                    'description' => 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
