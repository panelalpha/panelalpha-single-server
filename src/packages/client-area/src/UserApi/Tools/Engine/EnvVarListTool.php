<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `env_var_list`: list the environment variables the engine holds for a project, the Engine's
 * `GET /projects/{username}/env-vars`.
 */
final class EnvVarListTool extends EngineTool
{
    public const string NAME = 'env_var_list';

    public const string TOOLSET = 'env-vars';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/env-vars';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List the environment variables the engine holds for a project',
            'description' => 'Container projects only (`template: dind`, or a git project); a PHP hosting project answers 422. Lists the stored KEY/value pairs with every value masked, and the keys the last deploy applied. This tool never reveals the values. What the application actually sees also carries generated secrets and the recipe\'s own defaults; this is what the account set.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
