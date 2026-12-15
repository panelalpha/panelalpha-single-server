<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Vault;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `vault_secret_list`: the project's entries of the Engine's
 * `GET /vault/secrets`. The Engine lists the whole server's, so the panel
 * keeps only the project's own ({@see VaultTool::belongs()}).
 */
final class VaultSecretListTool extends VaultTool
{
    public const string NAME = 'vault_secret_list';

    public const string ACCESS = 'secret';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s vault entries',
            'description' => 'The project\'s vault entries, newest first. **The secret is never included** and cannot be read back by any tool: this is the inventory, not the values. Each row carries `ref` (`vault:<key>`, what a request passes and what vault_secret_status and vault_secret_delete take), `type`, `purpose`, `status` (pending, filled or abandoned), `verification` and the dates. `purpose` tells entries of the same type apart.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'type' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Only entries of this type.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);
        $type = Payload::nullableString($call->arguments['type'] ?? null);
        $entries = $this->engine(fn (): array => $this->vault($project)->secrets($type, 'project'));

        return new NativeAnswer([
            'data' => array_values(array_filter($entries, static fn (array $entry): bool => self::belongs($entry, $project))),
        ], 200, $project->engine_id, (string) $project->engine_username);
    }
}
