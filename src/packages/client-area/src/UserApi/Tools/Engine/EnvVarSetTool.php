<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `env_var_set`: set the environment variables the engine holds for a project, the Engine's
 * `PUT /projects/{username}/env-vars`.
 */
final class EnvVarSetTool extends EngineTool
{
    public const string NAME = 'env_var_set';

    public const string TOOLSET = 'env-vars';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const bool CHANGES_ENV_VALUES = true;

    public const string ENGINE_PATH = '/projects/{username}/env-vars';

    public const array BODY = [
        'env_vars' => 'env_vars',
        'replace' => 'replace',
        'apply' => 'apply',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set the environment variables the engine holds for a project',
            'description' => 'Container projects only (`template: dind`, or a git project); a PHP hosting project answers 422. Stores KEY/value pairs for the application. An empty value removes that key: it is unset from the running application at once, and a default the recipe sets for the key returns at the next deploy. `replace: true` replaces the stored map instead of merging onto it, so an empty `env_vars` with `replace: true` clears every key, and a `vault:<key>` value is read as the secret it names. `apply: none` stores them for the next deploy and answers 200 with the stored keys; `apply: recreate` answers 202 with a task and recreates the changed services in place, with no image rebuild. A value read at build time (Vite, Next.js) still needs a rebuild. While a deploy or env var apply of the project is queued or running the answer is 409 with its `task_id`.',
            'inputSchema' => self::input([
                'env_vars' => [
                    'description' => 'KEY => value. An empty value removes that key; an empty object with `replace: true` clears every key. Example: {"APP_ENV":"production","OLD_KEY":""}.',
                    'type' => 'object',
                ],
                'replace' => [
                    'description' => 'True replaces the stored map with this one instead of merging onto it.',
                    'type' => 'boolean',
                ],
                'apply' => [
                    'description' => '`none` stores the values for the next deploy; `recreate` applies them now by recreating the services whose configuration changed, with no image rebuild. One of: none, recreate.',
                    'type' => 'string',
                ],
            ], [
                'env_vars',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
