<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Vault;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `vault_secret_delete`: the Engine's `DELETE /vault/secrets/{ref}`, only
 * for an entry of the project ({@see VaultTool::entry()} reads it first).
 */
final class VaultSecretDeleteTool extends VaultTool
{
    public const string NAME = 'vault_secret_delete';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete one of a project\'s vault entries',
            'description' => 'Removes the entry and its secret; references to it stop resolving. A project that already used the secret keeps the copy it stored. This is also how a pasted secret is replaced: delete it, then vault_secret_create a new link. Ask the user first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['name' => self::projectName(), 'ref' => self::refArgument()],
                'required' => ['name', 'ref'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    /** The entry must be the project's (a read) before the confirm gate answers. */
    protected function preflight(McpToolCall $call): void
    {
        $this->entry($call, self::project($call));
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);
        $entry = $this->entry($call, $project);
        $ref = Payload::string($entry['ref'] ?? null);

        return new NativeAnswer(['data' => $this->engine(fn (): array => $this->vault($project)->deleteSecret($ref))], 200, $project->engine_id, (string) $project->engine_username);
    }
}
