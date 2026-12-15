<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `vault_deploy_key_create`: the Engine's
 * `POST /vault/deploy-keys`, on the panel's own server.
 */
final class VaultDeployKeyCreateTool extends AccountEngineTool
{
    public const string NAME = 'vault_deploy_key_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/vault/deploy-keys';

    public const array BODY = [
        'scope' => 'scope',
        'project' => 'project',
        'purpose' => 'purpose',
        'host' => 'host',
        'expires_in' => 'expires_in',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Generate an SSH deploy key in the vault',
            'description' => 'Generates an SSH deploy key in the vault. Show the user `public_key` to add to the repository as a read-only deploy key, then create the project with source {"type": "git", "url": "git@host:owner/repo.git", "auth": {"type": "deploy_key", "key": "<ref>"}}. Pass `host` for a git server other than github.com, gitlab.com or bitbucket.org.',
            'inputSchema' => self::input([
                'scope' => [
                    'description' => 'Who may use the key; `project` when omitted. One of: project, global.',
                    'type' => 'string',
                ],
                'project' => [
                    'description' => 'A `project` key\'s owner from the start; omitted, the first project created with it owns it.',
                    'type' => 'string',
                ],
                'purpose' => [
                    'description' => 'Free text shown in listings, to tell keys apart. Example: shop repository.',
                    'maxLength' => 255,
                    'type' => 'string',
                ],
                'host' => [
                    'description' => 'A git server other than github.com, gitlab.com or bitbucket.org, whose SSH host keys are pinned now. Example: git.example.com:2222.',
                    'maxLength' => 260,
                    'type' => 'string',
                ],
                'expires_in' => [
                    'description' => 'Seconds until the vault entry expires and is deleted; omitted, never. A project already using the key keeps it.',
                    'minimum' => 60,
                    'type' => 'integer',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
