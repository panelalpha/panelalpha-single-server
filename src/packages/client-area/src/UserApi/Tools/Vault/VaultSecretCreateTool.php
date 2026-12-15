<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Vault;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `vault_secret_create`: the Engine's `POST /vault/secrets` for one project,
 * always `scope: project` and owned by that project from the start, so no
 * other project can claim it.
 */
final class VaultSecretCreateTool extends VaultTool
{
    public const string NAME = 'vault_secret_create';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Create a place for a secret that you paste in a browser',
            'description' => 'Mints a paste slot in the project\'s vault. Returns `ref` (`vault:<key>`: pass it whole where the secret would go, e.g. the `git_token` of git_connect or an env var value) and `url`, the form the customer opens and pastes the secret into, open for `url_expires_in` seconds (one hour). Give the customer that link; **the secret never passes through you or the panel**. The entry belongs to this project only and is refused to any other. It expires only if `expires_in` is given. Give `purpose` so the entry can be recognised later: the secret is never readable again, so vault_secret_list is all you have. A pasted secret is final: to replace one, delete it with vault_secret_delete and create a new link. The form checks a `git_token` against `verify_with.repo_url` and a `cloudflare_api_token` against its account (and the zone of `verify_with.hostname`) before saving it; vault_secret_status then says whether it was checked.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'type' => [
                        'type' => 'string',
                        'maxLength' => 64,
                        'description' => 'The request field the reference will be passed in, snake_case (e.g. `git_token`, `env_vars`, `cloudflare_api_token`). The paste form shows help for it.',
                    ],
                    'expires_in' => [
                        'type' => 'integer',
                        'minimum' => 60,
                        'description' => 'Seconds until the secret expires and is deleted. Omitted, it never expires. A project that already used the secret keeps the copy it stored.',
                    ],
                    'purpose' => [
                        'type' => 'string',
                        'maxLength' => 255,
                        'description' => 'What this secret is for, in your words ("deploy token for the shop repo"). Shown on the paste form and returned by vault_secret_list.',
                    ],
                    'verify_with' => [
                        'type' => 'object',
                        'description' => 'What the pasted secret is checked against before it is saved: `repo_url` for a `git_token`, `hostname` (optional) for a `cloudflare_api_token`.',
                        'properties' => [
                            'repo_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'Example: https://github.com/acme/shop.'],
                            'hostname' => ['type' => 'string', 'maxLength' => 253, 'description' => 'Example: shop.example.com.'],
                        ],
                    ],
                ],
                'required' => ['name', 'type'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);
        $arguments = $call->arguments;
        $verifyWith = Payload::object($arguments['verify_with'] ?? null);
        $verifyWith = array_filter([
            'repo_url' => Payload::nullableString($verifyWith['repo_url'] ?? null),
            'hostname' => Payload::nullableString($verifyWith['hostname'] ?? null),
        ], static fn (?string $value): bool => $value !== null && $value !== '');
        $entry = $this->engine(fn (): array => $this->vault($project)->createSecret([
            'type' => Payload::string($arguments['type'] ?? null),
            'scope' => 'project',
            'project' => (string) $project->engine_username,
            'purpose' => Payload::nullableString($arguments['purpose'] ?? null),
            'expires_in' => Payload::int($arguments['expires_in'] ?? null),
            'verify_with' => $verifyWith === [] ? null : $verifyWith,
        ]));

        return new NativeAnswer(['data' => $entry], 201, $project->engine_id, (string) $project->engine_username);
    }
}
