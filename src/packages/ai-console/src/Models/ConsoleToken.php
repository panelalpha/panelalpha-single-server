<?php

namespace PanelAlpha\AiConsole\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The Connect AI MCP key the console minted for a user
 * (`McpTokenService::mint`, a `user_api_tokens` row). The console calls the
 * panel's MCP server with it, so the secret is kept – encrypted with the app
 * key and never serialised.
 *
 * @property int $id
 * @property int $user_id
 * @property int $user_api_token_id
 * @property string $token
 */
final class ConsoleToken extends Model
{
    protected $table = 'ai_console_tokens';

    protected $guarded = [];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'user_api_token_id' => 'integer',
            'token' => 'encrypted',
        ];
    }
}
