<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Vault;

use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `vault_secret_status`: one of the project's entries, the Engine's
 * `GET /vault/secrets/{ref}`. Never the secret: the Engine has no call that
 * answers it.
 */
final class VaultSecretStatusTool extends VaultTool
{
    public const string NAME = 'vault_secret_status';

    public const string ACCESS = 'secret';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get one of a project\'s vault entries',
            'description' => 'One vault entry of the project by its `ref`: whether the customer has pasted the secret yet (`status`: pending, filled or abandoned), whether it was checked (`verification`), where it was used and when it expires. The secret is never included.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['name' => self::projectName(), 'ref' => self::refArgument()],
                'required' => ['name', 'ref'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);

        return new NativeAnswer(['data' => $this->entry($call, $project)], 200, $project->engine_id, (string) $project->engine_username);
    }
}
