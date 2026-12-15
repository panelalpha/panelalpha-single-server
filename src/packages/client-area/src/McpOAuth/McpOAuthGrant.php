<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Illuminate\Database\Eloquent\Model;

/**
 * What one user allowed one OAuth client on the consent page.
 *
 * @property int $id
 * @property string $oauth_client_id
 * @property int $user_id
 * @property int|null $user_api_token_id the key the approval made, once the client's first call made it
 * @property list<string>|null $projects Engine usernames; null for every project
 * @property list<string>|null $commands MCP tool names; null for every tool
 * @property string $access one of {@see McpOAuthPermissions::ACCESS}
 * @property list<string>|null $areas the areas picked; null when the approval offered no choice
 */
class McpOAuthGrant extends Model
{
    protected $table = 'mcp_oauth_grants';

    protected $fillable = ['oauth_client_id', 'user_id', 'user_api_token_id', 'projects', 'commands', 'access', 'areas'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'user_api_token_id' => 'integer',
            'projects' => 'array',
            'commands' => 'array',
            'areas' => 'array',
        ];
    }
}
