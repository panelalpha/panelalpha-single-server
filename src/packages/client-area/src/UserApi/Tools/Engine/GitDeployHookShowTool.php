<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `git_deploy_hook_show`: show a push-to-deploy hook, the Engine's
 * `GET /projects/{username}/git/deploy-hook`.
 */
final class GitDeployHookShowTool extends EngineTool
{
    public const string NAME = 'git_deploy_hook_show';

    public const string TOOLSET = 'git';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/git/deploy-hook';

    public const array QUERY = [
        'path' => 'path',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Show a push-to-deploy hook',
            'description' => 'Show the Deploy Hook of a checkout: its `url` and when it was created or last rotated. Never includes the secret, which is shown only when the hook is created or rotated. `registered_url` is the address this hook was last created or rotated under; `url_changed_since_registration` is true once the engine\'s own address has moved on from it (an IP a domain certificate replaced), meaning the git host still calls `registered_url` and the hook has to be re-registered at `url`. `tls` reports the same certificate state POST .../deploy-hook does. `registration` is the provider webhook this hook is registered as (`provider_hook_id`, `registered_at`), or null when it was not registered there. `deliveries` lists the 20 most recent accepted Hook Deliveries and the 5 most recent rejected ones, newest first:`outcome` is what the request was answered with (queued, ignored, rejected, coalesced) and `result` is what the queued work then reached (deployed, partial, deploy_failed, pull_refused, superseded), null while still queued or for a delivery that queued nothing. `detail` carries the reason for a refused pull or a failure; `deploy_id` names the deploy a delivery started, whose full build log GET /projects/{username}/deploys/{deploy_id}/log (deploy_log_read) reads while the project keeps it. Optional `path` defaults to `project` on DinD and the document root of the main domain on FPM/LiteSpeed. 404 when the checkout has no hook.',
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
